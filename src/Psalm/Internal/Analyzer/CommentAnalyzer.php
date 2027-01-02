<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Closure;
use PhpParser;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\IncorrectDocblockException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\FileSource;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\PhpVisitor\Reflector\FunctionLikeDocblockParser;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\Internal\Scanner\VarDocblockComment;
use Psalm\Internal\Type\ParseTreeCreator;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Internal\TypeVisitor\ClassConstantReferenceCollector;
use Psalm\IssueBuffer;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use RuntimeException;
use UnexpectedValueException;

use function array_slice;
use function count;
use function implode;
use function min;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_split;
use function rtrim;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strspn;
use function substr;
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
    public const QUOTED_LITERAL = '(?:\'(?:[^\'\\\\]|\\\\.)*+\'?|"(?:[^"\\\\]|\\\\.)*+"?)(*SKIP)(*FAIL)';

    private const OPENING_BRACKETS = [']' => '[', '}' => '{', ')' => '(', '>' => '<'];

    /**
     * The `@var` tags of a docblock, or one comment without a type when it has none: every comment holds what the
     * other tags of the docblock say.
     *
     * A malformed tag is given to $on_error, and the others are still read.
     *
     * @param  array<string, array<string, Union>>|null   $template_type_map
     * @param  array<string, TypeAlias>|null $type_aliases
     * @param  (Closure(DocblockParseException): void)|null $on_error the first error is thrown without it
     * @throws DocblockParseException if there was a problem parsing the docblock and $on_error is null
     * @return non-empty-list<VarDocblockComment>
     */
    public static function getTypeFromComment(
        Codebase $codebase,
        PhpParser\Comment\Doc $comment,
        FileSource $source,
        Aliases $aliases,
        ?array $template_type_map = null,
        ?array $type_aliases = null,
        ?Closure $on_error = null,
    ): array {
        $on_error ??= static function (DocblockParseException $e): never {
            throw $e;
        };

        try {
            $parsed_docblock = DocComment::parsePreservingLength($comment);
        } catch (DocblockParseException $e) {
            $on_error($e);
            $parsed_docblock = DocComment::parsePreservingLength($comment, true);
        }

        return self::readDocblock(
            $codebase,
            $comment,
            $parsed_docblock,
            $source,
            $aliases,
            $template_type_map ?? [],
            $type_aliases ?? [],
            $on_error,
        );
    }

    /**
     * For a scan that does not report what is wrong with the docblock
     *
     * @psalm-capabilities read-props
     */
    public static function ignoreError(DocblockParseException $_): void
    {
    }

    /**
     * @param list<array{0: string, 1: int, 2?: string, 3?: string, 4?: string}> $tokens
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
     * @param list<array{0: string, 1: int, 2?: string, 3?: string, 4?: string}> $tokens
     * @return list<array{0: string, 1: int, 2?: string, 3?: string, 4?: string}>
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
                $storage = $source->getCodebase()->functions->getStorage($source, $source->getFunctionId());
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
            $template_name = $param_templates[$token[0]] ?? null;

            // only the subject of a conditional (`$f is ...`), not a `$f` that names a param of a callable
            if ($template_name !== null && self::isFollowedByIs($tokens, $offset)) {
                $tokens[$offset][0] = $template_name;
            }
        }

        return $tokens;
    }

    /**
     * @param  array<string, array<string, Union>> $template_type_map
     * @param  array<string, TypeAlias> $type_aliases
     * @param  Closure(DocblockParseException): void $on_error
     * @return non-empty-list<VarDocblockComment>
     */
    private static function readDocblock(
        Codebase $codebase,
        PhpParser\Comment\Doc $comment,
        ParsedDocblock $parsed_docblock,
        FileSource $source,
        Aliases $aliases,
        array $template_type_map,
        array $type_aliases,
        Closure $on_error,
    ): array {
        $docblock_comment = self::readTagsOtherThanVar($codebase, $parsed_docblock, $on_error);
        $var_comments = [];

        foreach ($parsed_docblock->combined_tags['var'] ?? [] as $offset => $var_line) {
            $var_line = trim($var_line);

            if ($var_line === '') {
                continue;
            }

            try {
                $line_parts = self::splitDocLine($var_line);

                $var_comment = clone $docblock_comment;
                $var_comment->type = self::parseVarType(
                    self::sanitizeTagType($line_parts[0]),
                    $comment,
                    $source,
                    $aliases,
                    $template_type_map,
                    $type_aliases,
                );
            } catch (DocblockParseException $e) {
                $on_error($e);

                continue;
            }

            $name = $line_parts[1] ?? '';

            if (str_starts_with($name, '$')) {
                // `@var int $a, the count`
                $var_comment->var_id = rtrim($name, ',;');
            }

            $var_comment->line_number = DocblockParser::getTagLineNumber($comment, $offset);
            $var_comment->type_start = $offset;
            $var_comment->type_end = $offset + strlen($line_parts[0]);
            $var_comment->from_phpstan = isset($parsed_docblock->tags['phpstan-var'][$offset]);

            $description = implode(' ', array_slice($line_parts, $var_comment->var_id === null ? 1 : 2));

            if ($description !== '') {
                $var_comment->description = $description;
            }

            $var_comments[] = $var_comment;
        }

        return $var_comments ?: [$docblock_comment];
    }

    /**
     * @param  array<string, array<string, Union>> $template_type_map
     * @param  array<string, TypeAlias> $type_aliases
     * @throws DocblockParseException
     */
    private static function parseVarType(
        string $type,
        PhpParser\Comment\Doc $comment,
        FileSource $source,
        Aliases $aliases,
        array $template_type_map,
        array $type_aliases,
    ): Union {
        try {
            $type_tokens = self::replaceParamReferences(
                TypeTokenizer::getFullyQualifiedTokens($type, $aliases, $template_type_map, $type_aliases),
                $source,
            );
        } catch (TypeParseTreeException $e) {
            throw new DocblockParseException($type . ' is not a valid type', 0, $e);
        }

        try {
            return TypeParser::parseTokens($type_tokens, null, $template_type_map, $type_aliases, true);
        } catch (TypeParseTreeException $e) {
            throw new DocblockParseException(
                $type . ' is not a valid type (' . $e->getMessage() . ' in ' . $source->getFilePath() . ':'
                    . $comment->getStartLine() . ')',
                0,
                $e,
            );
        }
    }

    /**
     * @param  Closure(DocblockParseException): void $on_error
     */
    private static function readTagsOtherThanVar(
        Codebase $codebase,
        ParsedDocblock $parsed_docblock,
        Closure $on_error,
    ): VarDocblockComment {
        $tags = $parsed_docblock->tags;

        $var_comment = new VarDocblockComment();
        $var_comment->description = $parsed_docblock->description;
        $var_comment->deprecated = isset($tags['deprecated']);
        $var_comment->readonly = isset($tags['readonly'])
            || isset($tags['psalm-readonly'])
            || isset($tags['psalm-readonly-allow-private-mutation']);
        $var_comment->allow_private_mutation = isset($tags['psalm-allow-private-mutation'])
            || isset($tags['psalm-readonly-allow-private-mutation']);
        $var_comment->suppressed_issues = DocblockParser::getSuppressedIssues($tags['psalm-suppress'] ?? []);

        foreach ($tags['psalm-taint-escape'] ?? [] as $taint) {
            try {
                $var_comment->removed_taints |= self::readEscapedTaint($codebase, $taint);
            } catch (DocblockParseException $e) {
                $on_error($e);
            }
        }

        try {
            $var_comment->psalm_internal = DocblockParser::handlePsalmInternal($parsed_docblock);
        } catch (DocblockParseException $e) {
            $on_error($e);
        }

        $var_comment->internal = isset($tags['internal']) || $var_comment->psalm_internal !== [];

        return $var_comment;
    }

    /**
     * @throws DocblockParseException
     */
    private static function readEscapedTaint(Codebase $codebase, string $tag): int
    {
        $taint = DocblockParser::getFirstWord($tag);

        if ($taint === '') {
            throw new DocblockParseException('@psalm-taint-escape expects the kind of taint it escapes');
        }

        if ($taint[0] === '(') {
            return 0;
        }

        try {
            return TaintFlowGraph::withSecretKeys($codebase->getOrRegisterEscapedTaint($taint));
        } catch (RuntimeException $e) {
            throw new DocblockParseException($e->getMessage(), 0, $e);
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
     * The type a tag starts with, sanitized
     *
     * @throws IncorrectDocblockException when it is missing or is a variable
     * @psalm-pure
     */
    private static function sanitizeTagType(string $written_type): string
    {
        $type = self::sanitizeDocblockType($written_type);

        if ($type === '' || self::startsWithMisplacedVariable($type)) {
            throw new IncorrectDocblockException('Misplaced variable');
        }

        return $type;
    }

    /**
     * Parses a `<type> $name` docblock line (`@param`, `@property`, `@global`…).
     *
     * `name` loses its `&` markers and trailing `,`/`;` but keeps a leading `...`, which is only
     * accepted when $allow_variadic is set. `type_length` is the length of the type as written.
     *
     * @return array{type: string, name: string, type_length: int, description: ?string}|false|null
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
            return str_starts_with($line_parts[0], '$') ? null : false;
        }

        $name_pattern = $allow_variadic
            ? '/^&?(\.\.\.)?&?\$[A-Za-z0-9_\x80-\xff]+[,;]?$/'
            : '/^&?\$[A-Za-z0-9_\x80-\xff]+[,;]?$/';

        if (!preg_match($name_pattern, $line_parts[1])
            || str_starts_with($line_parts[0], '{')
        ) {
            return null;
        }

        return [
            'type' => self::sanitizeTagType($line_parts[0]),
            'name' => trim((string) preg_replace('/[,;]$/', '', str_replace('&', '', $line_parts[1]), 1)),
            'type_length' => strlen($line_parts[0]),
            'description' => isset($line_parts[2]) ? implode(' ', array_slice($line_parts, 2)) : null,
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

        $return_block = str_replace("\t", ' ', $return_block);

        for ($i = 0, $l = strlen($return_block); $i < $l; ++$i) {
            $char = $return_block[$i];
            $next_char = $i < $l - 1 ? $return_block[$i + 1] : null;

            if ($char === '"' || $char === '\'') {
                $quote_end = self::findQuoteEnd($return_block, $i);
                $type .= substr($return_block, $i, $quote_end - $i + 1);
                $i = $quote_end;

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

                if ($last_bracket !== self::OPENING_BRACKETS[$char]) {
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
                if ($brackets
                    || $next_char === ':'
                    // the return type of a callable after a run of spaces: `callable(int)  : void`
                    || (str_ends_with($type, ')') && preg_match('/ +:(?!:)/A', $return_block, $_, 0, $i) === 1)
                    || ($next_char === '{' && !self::isHashNotation($return_block, $i + 1))
                    || (($next_char === '<' || $next_char === '[') && self::isTypeSuffix($return_block, $i + 1))
                    // `? int`, `Foo:: BAR`, `callable(): int`, `callable() : int`
                    || preg_match('/(?:^\?|::|[ )]:) *$/D', $type) === 1
                    || self::isCallableParamList($return_block, $i, $type)
                ) {
                    $type .= ' ';
                    continue;
                }

                $remaining = trim((string) preg_replace('@^ *\* *@m', ' ', substr($return_block, $i + 1)));

                if ($remaining) {
                    // the by-reference marker that the type stopped at stays with its parameter: `A & $x`
                    $remaining = (string) preg_replace('/^&\s+/', '&', $remaining);

                    return [rtrim($type), ...preg_split('/\s+/', $remaining) ?: []];
                }

                return [$type];
            }

            $type .= $char;
        }

        return [$type];
    }

    /**
     * Whether the `<` or `[` at $offset, after a space, is still part of the type. A description may start with them
     * too, so the brackets must hold only type syntax and be followed, after any more `[]` (`int [] []`), by the end of
     * the type or by the name of the parameter.
     * `<p>` at the end of a line is the tag of an HTML description if a later `</p>` closes it
     *
     * @psalm-pure
     */
    private static function isTypeSuffix(string $doc_line, int $offset): bool
    {
        return preg_match(
            '/(?:(<(?:[\w\\\\,|&?:*\- \[\]]++|(?1))*+>)|\[ ?\])(?: ?\[ ?\])*+'
                . '(?: *(?:[|&]|\n|$)| +(?:&|\.\.\.)*\$\w+(?: |\n|$))/A',
            $doc_line,
            $matches,
            0,
            $offset,
        ) === 1
            && !(preg_match('/<(\w+)> *\n/A', $doc_line, $tag, 0, $offset)
                && preg_match_all('/<\/' . $tag[1] . '>/i', $doc_line, $tags, 0, $offset)
                    >= preg_match_all('/<' . $tag[1] . '\b[^>]*+(?<!\/)>/i', $doc_line, $tags, 0, $offset)
            );
    }

    /**
     * Whether the space at $offset separates a callable keyword from its parameters: `callable (int): void`, but
     * not `callable (see the docs)`
     *
     * @psalm-pure
     */
    private static function isCallableParamList(string $doc_line, int $offset, string $type): bool
    {
        if (preg_match('/(?:^|[\s|&(?])([\w\\\\-]++)(?:\[[^\]]*+\])?(?:<[^<>]*+>)?$/', rtrim($type), $keyword) !== 1
            || !isset(ParseTreeCreator::CALLABLE_KEYWORDS[$keyword[1]])
        ) {
            return false;
        }

        $offset += strspn($doc_line, ' ', $offset);

        if (($doc_line[$offset] ?? '') !== '(') {
            return false;
        }

        $params = [];
        $depth = 0;
        $param_offset = $offset + 1;

        for ($i = $offset, $l = strlen($doc_line); $i < $l; ++$i) {
            $char = $doc_line[$i];

            if ($char === '"' || $char === '\'') {
                $i = self::findQuoteEnd($doc_line, $i);
            } elseif ($char === '(' || $char === '[' || $char === '{' || $char === '<') {
                ++$depth;
            } elseif (($char === ')' || $char === ']' || $char === '}' || $char === '>') && --$depth === 0) {
                if ($char !== ')') {
                    return false;
                }

                $params[] = substr($doc_line, $param_offset, $i - $param_offset);

                break;
            } elseif ($char === ',' && $depth === 1) {
                $params[] = substr($doc_line, $param_offset, $i - $param_offset);
                $param_offset = $i + 1;
            }
        }

        if ($depth !== 0 || preg_match('/ *+:(?!:)/A', $doc_line, $colon, 0, $i + 1) !== 1) {
            return false;
        }

        // each parameter is a type, optionally followed by its variable
        foreach ($params as $param) {
            try {
                $parts = self::splitDocLine(trim($param));
            } catch (DocblockParseException) {
                return false;
            }

            if (preg_match('/^(?:& *)?(?:\.\.\. *)?(?:\$\w+ *)?=?$/', implode(' ', array_slice($parts, 1))) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * The offset of the end of the quoted literal that starts at $offset, or of the last character if it is unclosed
     *
     * @psalm-pure
     */
    private static function findQuoteEnd(string $doc_line, int $offset): int
    {
        $last_offset = strlen($doc_line) - 1;

        for ($i = $offset + 1; $i < $last_offset && $doc_line[$i] !== $doc_line[$offset]; ++$i) {
            if ($doc_line[$i] === '\\') {
                ++$i;
            }
        }

        return min($i, $last_offset);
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

            if ($line_start && ($char === ' ' || $char === '*')) {
                continue;
            }

            if ($line_start && $char === '@') {
                return true;
            }

            $line_start = false;

            if ($char === '"' || $char === "'") {
                $i = self::findQuoteEnd($docblock, $i);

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

    /**
     * What the docblock of a statement or an expression says of variables. Its errors are reported on $issue_node, and
     * the class constants its types name are used by the code of $context.
     *
     * @return list<VarDocblockComment>
     */
    public static function getVarComments(
        PhpParser\Comment\Doc $doc_comment,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node $issue_node,
        Context $context,
    ): array {
        $codebase = $statements_analyzer->codebase;

        if ($codebase->config->disable_var_parsing) {
            return [];
        }

        $on_error = static function (DocblockParseException $e) use ($statements_analyzer, $issue_node): void {
            IssueBuffer::maybeAdd(
                FunctionLikeDocblockParser::getDocblockIssue(
                    $e,
                    null,
                    new CodeLocation($statements_analyzer, $issue_node),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        };

        $aliases = $statements_analyzer->getAliases();
        $template_type_map = $statements_analyzer->getTemplateTypeMap() ?? [];
        // the type aliases of the file the docblock is in, which an inherited method is not analysed as part of
        $type_aliases = $statements_analyzer->getTypeAliases();

        // the unknown tags of the docblock of the statement are already reported
        $parsed_docblock = $statements_analyzer->getParsedDocblock($doc_comment);

        $var_comments = $parsed_docblock !== null
            ? self::readDocblock(
                $codebase,
                $doc_comment,
                $parsed_docblock,
                $statements_analyzer->getSource(),
                $aliases,
                $template_type_map,
                $type_aliases,
                $on_error,
            )
            : self::getTypeFromComment(
                $codebase,
                $doc_comment,
                $statements_analyzer->getSource(),
                $aliases,
                $template_type_map,
                $type_aliases,
                $on_error,
            );

        foreach ($var_comments as $var_comment) {
            if ($var_comment->type !== null) {
                ClassConstantReferenceCollector::addReferences(
                    $codebase,
                    $var_comment->type,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer->getParentFQCLN(),
                    new CodeLocation($statements_analyzer, $issue_node),
                    $context,
                );
            }
        }

        return $var_comments;
    }
}
