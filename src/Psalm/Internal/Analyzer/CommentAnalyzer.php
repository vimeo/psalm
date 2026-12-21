<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\IncorrectDocblockException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\FileSource;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\Internal\Scanner\VarDocblockComment;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Internal\TypeVisitor\TypeChecker;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\MissingDocblockType;
use Psalm\IssueBuffer;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use RuntimeException;
use UnexpectedValueException;

use function array_pop;
use function count;
use function is_string;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_split;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function substr_count;
use function trim;

/**
 * @internal
 */
final class CommentAnalyzer
{
    public const TYPE_REGEX = '(\??\\\?[\(\)A-Za-z0-9_&\<\.=,\>\[\]\-\+\{\}:|?\\\\]*|\$[a-zA-Z_0-9_]+)';

    /**
     * A regex part that skips a quoted literal (`\'` and `\\` are escaped in it), for the alternative that follows it
     */
    private const QUOTED_LITERAL = '(?:\'(?:[^\'\\\\]|\\\\.)*+\'?|"(?:[^"\\\\]|\\\\.)*+"?)(*SKIP)(*FAIL)';

    /**
     * @param  array<string, array<string, Union>>|null   $template_type_map
     * @param  array<string, TypeAlias> $type_aliases
     * @throws DocblockParseException if there was a problem parsing the docblock
     * @return list<VarDocblockComment>
     */
    public static function getTypeFromComment(
        Codebase $codebase,
        PhpParser\Comment\Doc $comment,
        FileSource $source,
        Aliases $aliases,
        ?array $template_type_map = null,
        ?array $type_aliases = null,
    ): array {
        $parsed_docblock = DocComment::parsePreservingLength($comment);

        return self::arrayToDocblocks(
            $codebase,
            $comment,
            $parsed_docblock,
            $source,
            $aliases,
            $template_type_map,
            $type_aliases,
        );
    }

    /**
     * @param list<array{0: string, 1: int, 2?: string, 3?: string}> $tokens
     * @psalm-pure
     */
    private static function isFollowedByIs(array $tokens, int $offset): bool
    {
        for ($i = $offset + 1, $count = count($tokens); $i < $count; ++$i) {
            if (trim($tokens[$i][0]) !== '') {
                return $tokens[$i][0] === 'is';
            }
        }

        return false;
    }

    /**
     * The tokens with a reference to a param of the function the comment is in (`$f` in `($f is null ? T : int)`)
     * replaced with the template its conditional return type made of the param, as in the `@return` of the function
     *
     * @param list<array{0: string, 1: int, 2?: string, 3?: string}> $tokens
     * @return list<array{0: string, 1: int, 2?: string, 3?: string}>
     */
    private static function replaceParamReferences(array $tokens, FileSource $source): array
    {
        while ($source instanceof StatementsAnalyzer) {
            $source = $source->getSource();
        }

        try {
            if ($source instanceof MethodAnalyzer) {
                $storage = $source->getFunctionLikeStorage();
            } elseif ($source instanceof FunctionAnalyzer) {
                $storage = $source->getCodebase()->functions->getStorage(
                    null,
                    $source->getFunctionId(),
                    $source->getRootFilePath(),
                    $source->getFilePath(),
                );
            } else {
                return $tokens;
            }
        } catch (UnexpectedValueException) {
            return $tokens;
        }

        $param_templates = [];

        foreach ($storage->params as $param) {
            $param_type = $param->type?->isSingleAtomic() ? $param->type->getSingleAtomic() : null;

            if ($param_type instanceof TTemplateParam
                && str_starts_with($param_type->param_name, 'TGeneratedFromParam')
            ) {
                $param_templates['$' . $param->name] = $param_type->param_name;
            }
        }

        foreach ($tokens as $offset => $token) {
            foreach ($param_templates as $param_reference => $template_name) {
                // only the subject of a conditional (`$f is ...`), not a `$f` that names a param of a callable
                if ($token[0] === $param_reference && self::isFollowedByIs($tokens, $offset)) {
                    $tokens[$offset][0] = $template_name;
                }
            }
        }

        return $tokens;
    }

    /**
     * @param  array<string, array<string, Union>>|null   $template_type_map
     * @param  array<string, TypeAlias> $type_aliases
     * @param  bool $last_only only the last type counts, as for a property or constant
     * @return list<VarDocblockComment>
     * @throws DocblockParseException if there was a problem parsing the docblock
     */
    public static function arrayToDocblocks(
        Codebase $codebase,
        PhpParser\Comment\Doc $comment,
        ParsedDocblock $parsed_docblock,
        FileSource $source,
        Aliases $aliases,
        ?array $template_type_map = null,
        ?array $type_aliases = null,
        bool $last_only = false,
    ): array {
        $var_comments = [];

        if (isset($parsed_docblock->combined_tags['var'])) {
            $var_type_tokens = null;
            $original_type = null;

            $comment_text = $comment->getText();

            $var_line_number = $comment->getStartLine();

            foreach ($parsed_docblock->combined_tags['var'] as $offset => $var_line) {
                $var_line = trim($var_line);

                if (!$var_line) {
                    continue;
                }

                $var_id = null;
                $type_start = null;
                $type_end = null;

                $line_parts = self::splitDocLine($var_line);

                $description = $parsed_docblock->description;

                if ($line_parts[0]) {
                    $type_start = $offset;
                    $type_end = $type_start + strlen($line_parts[0]);

                    $line_parts[0] = self::sanitizeDocblockType($line_parts[0]);

                    if ($line_parts[0] === '' || self::startsWithMisplacedVariable($line_parts[0])) {
                        throw new IncorrectDocblockException('Misplaced variable');
                    }

                    try {
                        $var_type_tokens = self::replaceParamReferences(
                            TypeTokenizer::getFullyQualifiedTokens(
                                $line_parts[0],
                                $aliases,
                                $template_type_map,
                                $type_aliases,
                            ),
                            $source,
                        );
                    } catch (TypeParseTreeException $e) {
                        throw new DocblockParseException($line_parts[0] . ' is not a valid type', 0, $e);
                    }

                    $original_type = $line_parts[0];

                    $line_number = $comment->getStartLine() + substr_count(
                        $comment_text,
                        "\n",
                        0,
                        $offset - $comment->getStartFilePos(),
                    );

                    $var_line_number = $line_number;

                    if (count($line_parts) > 1) {
                        if (str_starts_with($line_parts[1], '$')) {
                            $var_id = $line_parts[1];
                            $description = trim(substr($var_line, $type_end - $type_start + strlen($var_id) + 2));
                        } else {
                            $description = trim(substr($var_line, $type_end - $type_start + 1));
                        }
                        $description = (string) preg_replace('/\\n \\*\\s+/um', ' ', $description);
                    }
                }

                if (!$var_type_tokens || !$original_type) {
                    continue;
                }

                try {
                    $defined_type = TypeParser::parseTokens(
                        $var_type_tokens,
                        null,
                        $template_type_map ?: [],
                        $type_aliases ?: [],
                        true,
                    );
                } catch (TypeParseTreeException $e) {
                    throw new DocblockParseException(
                        $line_parts[0] .
                        ' is not a valid type' .
                        ' ('.$e->getMessage().' in ' .
                        $source->getFilePath() .
                        ':' .
                        $comment->getStartLine() .
                        ')',
                        0,
                        $e,
                    );
                }

                $var_comment = new VarDocblockComment();
                $var_comment->type = $defined_type;
                $var_comment->var_id = $var_id;
                $var_comment->line_number = $var_line_number;
                $var_comment->type_start = $type_start;
                $var_comment->type_end = $type_end;
                $var_comment->from_phpstan = isset($parsed_docblock->tags['phpstan-var'][$offset]);
                $var_comment->description = $description;

                self::decorateVarDocblockComment($codebase, $var_comment, $parsed_docblock);

                $var_comments[] = $var_comment;
            }
        }

        if (!$var_comments
            && (isset($parsed_docblock->tags['deprecated'])
                || isset($parsed_docblock->tags['internal'])
                || isset($parsed_docblock->tags['readonly'])
                || isset($parsed_docblock->tags['psalm-readonly'])
                || isset($parsed_docblock->tags['psalm-readonly-allow-private-mutation'])
                || isset($parsed_docblock->tags['psalm-allow-private-mutation'])
                || isset($parsed_docblock->tags['psalm-taint-escape'])
                || isset($parsed_docblock->tags['psalm-internal'])
                || isset($parsed_docblock->tags['psalm-suppress'])
                || $parsed_docblock->description)
        ) {
            $var_comment = new VarDocblockComment();

            self::decorateVarDocblockComment($codebase, $var_comment, $parsed_docblock);

            $var_comments[] = $var_comment;
        }

        if ($last_only && $var_comments) {
            return [array_pop($var_comments)];
        }

        return $var_comments;
    }

    private static function decorateVarDocblockComment(
        Codebase $codebase,
        VarDocblockComment $var_comment,
        ParsedDocblock $parsed_docblock,
    ): void {
        $var_comment->deprecated = isset($parsed_docblock->tags['deprecated']);
        $var_comment->internal = isset($parsed_docblock->tags['internal']);
        $var_comment->readonly = isset($parsed_docblock->tags['readonly'])
            || isset($parsed_docblock->tags['psalm-readonly'])
            || isset($parsed_docblock->tags['psalm-readonly-allow-private-mutation']);

        $var_comment->allow_private_mutation
            = isset($parsed_docblock->tags['psalm-allow-private-mutation'])
            || isset($parsed_docblock->tags['psalm-readonly-allow-private-mutation']);

        if (!$var_comment->description) {
            $var_comment->description = $parsed_docblock->description;
        }

        if (isset($parsed_docblock->tags['psalm-taint-escape'])) {
            foreach ($parsed_docblock->tags['psalm-taint-escape'] as $param) {
                $param = trim($param);
                if ($param === '') {
                    throw new DocblockParseException('@psalm-taint-escape expects the kind of taint it escapes');
                }
                if ($param[0] === '(') {
                    continue;
                }
                try {
                    $var_comment->removed_taints |= TaintFlowGraph::withSecretKeys(
                        $codebase->getOrRegisterEscapedTaint($param),
                    );
                } catch (RuntimeException $e) {
                    throw new DocblockParseException($e->getMessage(), 0, $e);
                }
            }
        }

        if (count($var_comment->psalm_internal = DocblockParser::handlePsalmInternal($parsed_docblock)) !== 0) {
            $var_comment->internal = true;
        }

        if (isset($parsed_docblock->tags['psalm-suppress'])) {
            foreach ($parsed_docblock->tags['psalm-suppress'] as $offset => $suppress_entry) {
                foreach (DocComment::parseSuppressList($suppress_entry) as $issue_offset => $suppressed_issue) {
                    $var_comment->suppressed_issues[$issue_offset + $offset] = $suppressed_issue;
                }
            }
        }
    }

    /**
     * @psalm-pure
     */
    public static function sanitizeDocblockType(string $docblock_type): string
    {
        // the `*` margin follows a line break, so a type may start with `*`: `*_SUFFIX`
        $docblock_type = (string) preg_replace('/\n[ \t]*\*/', "\n", $docblock_type);

        // a quoted literal keeps the trailing comma of a shape and the runs of spaces that are dropped elsewhere
        $docblock_type = (string) preg_replace(
            ['/' . self::QUOTED_LITERAL . '|,\s+}/s', '/' . self::QUOTED_LITERAL . '|[ \t]+/s'],
            ['}', ' '],
            $docblock_type,
        );

        return trim(str_replace("\n", '', $docblock_type));
    }

    /**
     * Whether a docblock type starts with a variable, as in `@return $x`, rather than with `$this`, which is a
     * type of its own: `$this`, `$this[]`, `$this|null` (and `$this::FOO`, which the type parser rejects)
     *
     * @psalm-pure
     */
    public static function startsWithMisplacedVariable(string $type): bool
    {
        return str_starts_with($type, '$') && preg_match('/^\$this *(?:\[ *\] *)*(?:\||::|$)/', $type) !== 1;
    }

    /**
     * Parses a `<type> $name` docblock line (`@param`, `@property`, `@global`…).
     *
     * `name` loses its `&` markers and trailing `,`/`;` but keeps a leading `...`, which is only
     * accepted when $allow_variadic is set. `type_length` is the length of the type as written.
     *
     * @return array{type: string, name: string, type_length: int, has_description: bool}|false|null
     *     false when the line is a single word other than `$name`; null when it is a lone `$name`
     *     or isn't in the `<type> $name` shape
     * @throws DocblockParseException if an invalid string is found
     * @throws IncorrectDocblockException when the type is missing or is a variable
     * @psalm-pure
     */
    public static function parseVariableDocLine(string $line, bool $allow_variadic): array|false|null
    {
        $line_parts = self::splitDocLine($line);

        if (!isset($line_parts[1])) {
            return isset($line_parts[0][0]) && $line_parts[0][0] === '$' ? null : false;
        }

        $name_pattern = $allow_variadic
            ? '/^&?(\.\.\.)?&?\$[A-Za-z0-9_\x80-\xff]+[,;]?$/'
            : '/^&?\$[A-Za-z0-9_\x80-\xff]+[,;]?$/';

        if (!preg_match($name_pattern, $line_parts[1])
            || ($line_parts[0] !== '' && $line_parts[0][0] === '{')
        ) {
            return null;
        }

        $type = self::sanitizeDocblockType($line_parts[0]);

        if ($type === '' || self::startsWithMisplacedVariable($type)) {
            throw new IncorrectDocblockException('Misplaced variable');
        }

        return [
            'type' => $type,
            'name' => trim((string) preg_replace('/[,;]$/', '', str_replace('&', '', $line_parts[1]), 1)),
            'type_length' => strlen($line_parts[0]),
            'has_description' => isset($line_parts[2]),
        ];
    }

    /**
     * @throws DocblockParseException if an invalid string is found
     * @return non-empty-list<string>
     * @psalm-pure
     */
    public static function splitDocLine(string $return_block): array
    {
        $brackets = '';

        $type = '';

        $expects_callable_return = false;

        $return_block = str_replace("\t", ' ', $return_block);

        $quote_char = null;
        $escaped = false;

        for ($i = 0, $l = strlen($return_block); $i < $l; ++$i) {
            $char = $return_block[$i];
            $next_char = $i < $l - 1 ? $return_block[$i + 1] : null;
            $last_char = $i > 0 ? $return_block[$i - 1] : null;

            if ($quote_char) {
                if ($char === $quote_char && !$escaped) {
                    $quote_char = null;

                    $type .= $char;

                    continue;
                }

                if ($char === '\\' && !$escaped && ($next_char === $quote_char || $next_char === '\\')) {
                    $escaped = true;

                    $type .= $char;

                    continue;
                }

                $escaped = false;

                $type .= $char;

                continue;
            }

            if ($char === '"' || $char === '\'') {
                $quote_char = $char;

                $type .= $char;

                continue;
            }

            if ($char === ':' && $last_char === ')') {
                $expects_callable_return = true;

                $type .= $char;

                continue;
            }

            if ($char === '/' && $next_char === '/') {
                // Ignore the rest of the current line
                $i = strpos($return_block, "\n", $i);
                if ($i === false) {
                    throw new IncorrectDocblockException(
                        'Comment lines must be terminated with a new line character (\\n).',
                    );
                }

                // Remove trailing whitespaces (needed for `sanitizeDocblockType`)
                $type = rtrim($type);
                $type .= "\n";

                continue;
            }

            if ($char === '[' || $char === '{' || $char === '(' || $char === '<') {
                $brackets .= $char;
            } elseif ($char === ']' || $char === '}' || $char === ')' || $char === '>') {
                $last_bracket = substr($brackets, -1);
                $brackets = substr($brackets, 0, -1);

                if (($char === ']' && $last_bracket !== '[')
                    || ($char === '}' && $last_bracket !== '{')
                    || ($char === ')' && $last_bracket !== '(')
                    || ($char === '>' && $last_bracket !== '<')
                ) {
                    throw new DocblockParseException('Invalid string ' . $return_block);
                }
            } elseif (($char === ' ' || $char === "\n")
                && !$brackets
                && ($whitespace = self::getWhitespaceNextToTypeOperator($return_block, $i)) !== ''
            ) {
                // the whitespace before and after a union or intersection operator is part of the type, kept as
                // it is, so that the type is the text it spans and splits into itself again: `A |null`
                $type .= $whitespace;
                $i += strlen($whitespace) - 1;

                continue;
            } elseif ($char === ' ') {
                if ($brackets) {
                    $expects_callable_return = false;
                    $type .= ' ';
                    continue;
                }

                if ($next_char === '{' && !self::isHashNotation($return_block, $i + 1)) {
                    $type .= ' ';
                    continue;
                }

                // a description may start with `<` or `[` too, so the space stays a break unless the brackets
                // hold only type syntax and are followed, after any more `[]` (`int [] []`), by the end of the type or
                // by the name of the parameter.
                // `<p>` at the end of a line is the tag of an HTML description if a later `</p>` closes it
                if (($next_char === '<' || $next_char === '[')
                    && preg_match(
                        '/(?:(<(?:[\w\\\\,|&?:*\- \[\]]++|(?1))*+>)|\[ ?\])(?: ?\[ ?\])*+'
                        . '(?: *(?:[|&]|\n|$)| +(?:&|\.\.\.)*\$\w+(?: |\n|$))/A',
                        $return_block,
                        $matches,
                        0,
                        $i + 1,
                    )
                    && !(preg_match('/<(\w+)> *\n/A', $return_block, $tag, 0, $i + 1)
                        && preg_match_all('/<\/' . $tag[1] . '>/i', $return_block, $tags, 0, $i + 1)
                            >= preg_match_all('/<' . $tag[1] . '\b[^>]*+(?<!\/)>/i', $return_block, $tags, 0, $i + 1)
                    )
                ) {
                    $type .= ' ';

                    continue;
                }

                if ($next_char === ':') {
                    ++$i;
                    $type .= ' :';
                    $expects_callable_return = true;
                    continue;
                }

                if ($expects_callable_return) {
                    $type .= ' ';
                    $expects_callable_return = false;
                    continue;
                }

                $remaining = trim((string) preg_replace('@^[ \t]*\* *@m', ' ', substr($return_block, $i + 1)));

                if ($remaining) {
                    // the by-reference marker that the type stopped at stays with its parameter: `A & $x`
                    $remaining = (string) preg_replace('/^&\s+/', '&', $remaining);

                    return [rtrim($type), ...preg_split('/\s+/', $remaining) ?: []];
                }

                return [$type];
            }

            $expects_callable_return = false;

            $type .= $char;
        }

        return [$type];
    }

    /**
     * The whitespace at $offset if a union or intersection operator is next to it, or ''
     *
     * @psalm-pure
     */
    private static function getWhitespaceNextToTypeOperator(string $doc_line, int $offset): string
    {
        $whitespace = self::getWhitespace($doc_line, $offset);

        return self::isTypeOperator($doc_line, $offset - 1)
            || self::isTypeOperator($doc_line, $offset + strlen($whitespace))
            ? $whitespace
            : '';
    }

    /**
     * The whitespace at $offset: spaces, and line breaks with the `*` margin of the next docblock line
     * (`A\n *     |null`)
     *
     * @psalm-pure
     */
    private static function getWhitespace(string $doc_line, int $offset): string
    {
        preg_match('/(?: |\n *\*?)*/A', $doc_line, $matches, 0, $offset);

        return $matches[0] ?? '';
    }

    /**
     * Whether the character at $offset is a union `|` or an intersection `&`, rather than the by-reference
     * marker of the parameter whose name follows it (`A &$x`, `A & ...$x`)
     *
     * @psalm-pure
     */
    private static function isTypeOperator(string $doc_line, int $offset): bool
    {
        $char = $offset >= 0 ? $doc_line[$offset] ?? '' : '';

        if ($char === '&') {
            $operand = $doc_line[$offset + 1 + strlen(self::getWhitespace($doc_line, $offset + 1))] ?? '';

            return $operand !== '$' && $operand !== '.';
        }

        return $char === '|';
    }

    /**
     * Whether the braces opening at $offset hold a description in the WordPress hash notation
     * (`@return array {` followed by `@type` entries) rather than an array shape: the entries of the
     * hash are tags of their own lines, so its braces hold a tag at the start of a line or are left
     * unclosed, while an array shape is closed and holds no tag (quoted keys and comments of a shape
     * may hold anything).
     *
     * @psalm-pure
     */
    private static function isHashNotation(string $docblock, int $offset): bool
    {
        $depth = 0;
        $line_start = false;

        for ($i = $offset, $l = strlen($docblock); $i < $l; ++$i) {
            $char = $docblock[$i];

            if ($char === "\n") {
                $line_start = true;

                continue;
            }

            if ($line_start && ($char === ' ' || $char === "\t" || $char === '*')) {
                continue;
            }

            if ($line_start && $char === '@') {
                return true;
            }

            $line_start = false;

            if ($char === '"' || $char === "'") {
                for (++$i; $i < $l && $docblock[$i] !== $char; ++$i) {
                    if ($docblock[$i] === '\\') {
                        ++$i;
                    }
                }

                continue;
            }

            if ($char === '/' && ($docblock[$i + 1] ?? '') === '/') {
                $newline = strpos($docblock, "\n", $i);
                if ($newline === false) {
                    break;
                }

                $i = $newline - 1;

                continue;
            }

            if ($char === '{') {
                ++$depth;
            } elseif ($char === '}' && --$depth === 0) {
                return false;
            }
        }

        return true;
    }

    /** @return list<VarDocblockComment> */
    public static function getVarComments(
        PhpParser\Comment\Doc $doc_comment,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $var,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $parsed_docblock = $statements_analyzer->getParsedDocblock();

        if (!$parsed_docblock) {
            return [];
        }

        $var_comments = [];

        try {
            $file_path = $statements_analyzer->getFilePath();
            $file_storage_provider = $codebase->file_storage_provider;
            $file_storage = $file_storage_provider->get($file_path);

            $var_comments = $codebase->config->disable_var_parsing
                ? []
                : self::arrayToDocblocks(
                    $codebase,
                    $doc_comment,
                    $parsed_docblock,
                    $statements_analyzer->getSource(),
                    $statements_analyzer->getSource()->getAliases(),
                    $statements_analyzer->getSource()->getTemplateTypeMap(),
                    $file_storage->type_aliases,
                );
        } catch (IncorrectDocblockException $e) {
            IssueBuffer::maybeAdd(
                new MissingDocblockType(
                    $e->getMessage(),
                    new CodeLocation($statements_analyzer, $var),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        } catch (DocblockParseException $e) {
            IssueBuffer::maybeAdd(
                new InvalidDocblock(
                    $e->getMessage(),
                    new CodeLocation($statements_analyzer, $var),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        return $var_comments;
    }

    /**
     * @param list<VarDocblockComment> $var_comments
     */
    public static function populateVarTypesFromDocblock(
        array $var_comments,
        PhpParser\Node\Expr\Variable $var,
        Context $context,
        StatementsAnalyzer $statements_analyzer,
    ): ?Union {
        if (!is_string($var->name)) {
            return null;
        }
        $codebase = $statements_analyzer->codebase;
        $comment_type = null;
        $var_id = '$' . $var->name;

        foreach ($var_comments as $var_comment) {
            if (!$var_comment->type) {
                continue;
            }

            try {
                TypeChecker::checkDeferredIntersections(
                    $var_comment->type,
                    $statements_analyzer,
                    new CodeLocation($statements_analyzer, $var),
                    $statements_analyzer->getSuppressedIssues(),
                    $context,
                );

                $var_comment_type = TypeExpander::expandUnion(
                    $codebase,
                    $var_comment->type,
                    $context->self,
                    $context->self,
                    $statements_analyzer->getParentFQCLN(),
                );

                $var_comment_type = TypeParser::narrowIntersectedTemplates($var_comment_type, $codebase)
                    ->setFromDocblock();

                /** @psalm-suppress UnusedMethodCall */
                $var_comment_type->check(
                    $statements_analyzer,
                    new CodeLocation($statements_analyzer, $var),
                    $statements_analyzer->getSuppressedIssues(),
                );

                if ($codebase->alter_code
                    && $var_comment->type_start
                    && $var_comment->type_end
                    && $var_comment->line_number
                ) {
                    $type_location = new DocblockTypeLocation(
                        $statements_analyzer,
                        $var_comment->type_start,
                        $var_comment->type_end,
                        $var_comment->line_number,
                    );

                    $codebase->classlikes->handleDocblockTypeInMigration(
                        $codebase,
                        $statements_analyzer,
                        $var_comment_type,
                        $type_location,
                        $context->calling_method_id,
                    );
                }

                if (!$var_comment->var_id || $var_comment->var_id === $var_id) {
                    $comment_type = $var_comment_type;
                    continue;
                }

                $context->vars_in_scope[$var_comment->var_id] = $var_comment_type;
            } catch (UnexpectedValueException $e) {
                IssueBuffer::maybeAdd(
                    new InvalidDocblock(
                        $e->getMessage(),
                        new CodeLocation($statements_analyzer, $var),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        return $comment_type;
    }
}
