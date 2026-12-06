<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use Exception;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Class_;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Type\ParseTree\MethodParamTree;
use Psalm\Internal\Type\ParseTree\MethodTree;
use Psalm\Internal\Type\ParseTree\MethodWithReturnTypeTree;
use Psalm\Internal\Type\ParseTreeCreator;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Type\Union;

use function array_shift;
use function count;
use function implode;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_contains;
use function str_replace;
use function strlen;
use function strpos;
use function substr;
use function substr_count;
use function trim;

/**
 * Turns the signature of a `@method` (or `@psalm-overload`) tag into the declaration of a method
 *
 * @internal
 */
final class PseudoMethodParser
{
    /**
     * @param array<string, array<string, Union>> $purity_template_map the purity templates of the class
     * @param Doc $node_doc_comment the docblock of $node
     * @param list<string> $comment_lines the lines of $comment
     * @param int $offset the offset of the tag in the docblock
     * @throws DocblockParseException
     */
    public static function parse(
        Codebase $codebase,
        Aliases $aliases,
        Node $node,
        Doc $node_doc_comment,
        Doc $comment,
        array $comment_lines,
        string $method_entry,
        int $offset,
        array $purity_template_map,
    ): ClassMethod {
        $method_entry = (string) preg_replace('/[ \t]+/', ' ', trim($method_entry));

        $docblock_lines = [];

        $is_static = false;

        $has_return = false;

        $doc_line_parts = CommentAnalyzer::splitDocLine($method_entry);

        if (count($doc_line_parts) > 2
            && $doc_line_parts[0] === 'static'
            && !strpos($doc_line_parts[1], '(')
        ) {
            $is_static = true;
            array_shift($doc_line_parts);
            $method_entry = implode(' ', $doc_line_parts);
            $doc_line_parts = CommentAnalyzer::splitDocLine($method_entry);
        }

        // `static` before the name is either the return type or, if the method has a
        // return type after its parameters (`static foo(): int`), the modifier
        $leading_static = false;

        if (!preg_match('/^([a-z_A-Z][a-z_0-9A-Z]+) *\(/', $method_entry, $matches)) {
            if (count($doc_line_parts) > 1) {
                $leading_static = $doc_line_parts[0] === 'static';
                $docblock_lines[] = '@return ' . array_shift($doc_line_parts);
                $has_return = true;

                $method_entry = implode(' ', $doc_line_parts);
            }
        }

        $method_entry = trim((string) preg_replace('/\/\/.*/', '', $method_entry));

        $method_entry = (string) preg_replace(
            '/array\(([0-9a-zA-Z_\'\" ]+,)*([0-9a-zA-Z_\'\" ]+)\)/',
            '[]',
            $method_entry,
        );

        // Find the method's closing parenthesis by tracking nesting depth,
        // so parenthesized union types like ('a'|'b') don't terminate the scan early.
        $method_open_paren = strpos($method_entry, '(');
        if ($method_open_paren !== false) {
            $depth = 0;
            $method_close_paren = null;
            for ($i = $method_open_paren, $len = strlen($method_entry); $i < $len; ++$i) {
                $char = $method_entry[$i];
                if ($char === "'" || $char === '"') {
                    $close = strpos($method_entry, $char, $i + 1);
                    if ($close !== false) {
                        $i = $close;
                    }
                    continue;
                }
                if ($char === '(') {
                    ++$depth;
                } elseif ($char === ')') {
                    --$depth;
                    if ($depth === 0) {
                        $method_close_paren = $i;
                        break;
                    }
                }
            }

            if ($method_close_paren !== null) {
                $after_paren = substr($method_entry, $method_close_paren + 1);
                $method_entry = substr($method_entry, 0, $method_close_paren + 1);

                // Optionally consume return type annotation after the closing paren, which
                // is a whole type (`: Closure[pure](): int`), and may be followed by a description
                if (preg_match('/^ ?: ?(\S.*)$/s', $after_paren, $return_matches)
                    && isset($return_matches[1])
                ) {
                    $return_type = rtrim(CommentAnalyzer::splitDocLine($return_matches[1])[0], ';');
                    if ($return_type !== '') {
                        $method_entry .= ':' . CommentAnalyzer::sanitizeDocblockType($return_type);
                    }
                }
            }
        }

        $method_entry = str_replace([', ', '( '], [',', '('], $method_entry);
        $method_entry = (string) preg_replace('/ (?!(\$|\.\.\.|&))/', '', trim($method_entry));

        // replace array bracket contents, but not the purity of a type (`Closure[pure]`)
        $method_entry = (string) preg_replace(
            '/(?<!\w)\[([0-9a-zA-Z_\'\" ]+,)*([0-9a-zA-Z_\'\" ]+)\]/',
            '[]',
            $method_entry,
        );

        if (!$method_entry) {
            throw new DocblockParseException('No @method entry specified');
        }

        // the name of the method isn't a type, even when it reads like one (`callable()`)
        $method_name = null;
        $tokenized_entry = $method_entry;

        if (preg_match('/^([a-zA-Z_]\w*)(?= ?\()/', $method_entry, $name_matches)
            && isset($name_matches[1])
        ) {
            $method_name = $name_matches[1];
            $tokenized_entry = 'psalm_method_name' . substr($method_entry, strlen($method_name));
        }

        try {
            $method_tokens = TypeTokenizer::getFullyQualifiedTokens(
                $tokenized_entry,
                $aliases,
                $purity_template_map,
            );

            $parse_tree_creator = new ParseTreeCreator($method_tokens);

            $method_tree = $parse_tree_creator->create();
        } catch (TypeParseTreeException $e) {
            throw new DocblockParseException(
                $method_entry . ' is not a valid method: '
                . $e->getMessage(),
                0,
                $e,
            );
        }

        if (!$method_tree instanceof MethodWithReturnTypeTree
            && !$method_tree instanceof MethodTree) {
            throw new DocblockParseException($method_entry . ' is not a valid method');
        }

        $has_trailing_return = $method_tree instanceof MethodWithReturnTypeTree;

        if ($method_tree instanceof MethodWithReturnTypeTree) {
            if ($leading_static) {
                $is_static = true;
                $has_return = false;
                $docblock_lines = [];
            }

            if (!$has_return) {
                try {
                    TypeParser::getTypeFromTree(
                        $method_tree->children[1],
                        $codebase,
                        null,
                        $purity_template_map,
                    );
                } catch (TypeParseTreeException $e) {
                    throw new DocblockParseException(
                        $method_entry . ' is not a valid method: ' . $e->getMessage(),
                        0,
                        $e,
                    );
                }
            }

            $method_tree = $method_tree->children[0];
        }

        if (!$method_tree instanceof MethodTree) {
            throw new DocblockParseException($method_entry . ' is not a valid method');
        }

        [$param_types, $return_type] = self::getMethodSignatureTypes($tokenized_entry, $method_tree);

        if ($has_trailing_return && !$has_return) {
            $docblock_lines[] = '@return ' . $return_type;
        }

        $args = [];

        foreach ($method_tree->children as $param_index => $method_tree_child) {
            if (!$method_tree_child instanceof MethodParamTree) {
                throw new DocblockParseException($method_entry . ' is not a valid method');
            }

            $args[] = ($method_tree_child->byref ? '&' : '')
                . ($method_tree_child->variadic ? '...' : '')
                . $method_tree_child->name
                . ($method_tree_child->default != '' ? ' = ' . $method_tree_child->default : '');


            if ($method_tree_child->children) {
                try {
                    TypeParser::getTypeFromTree(
                        $method_tree_child->children[0],
                        $codebase,
                        null,
                        $purity_template_map,
                    );
                } catch (Exception $e) {
                    throw new DocblockParseException(
                        'Badly-formatted @method string ' . $method_entry . ' - ' . $e,
                    );
                }

                $docblock_lines[] = '@param ' . $param_types[$param_index] . ' '
                    . ($method_tree_child->variadic ? '...' : '')
                    . $method_tree_child->name;
            }
        }

        $function_string = 'function ' . ($method_name ?? $method_tree->value)
            . '(' . implode(', ', $args) . ')';

        if ($is_static) {
            $function_string = 'static ' . $function_string;
        }

        $function_docblock = $docblock_lines ? "/**\n * " . implode("\n * ", $docblock_lines) . "\n*/\n" : "";

        $php_string = '<?php class A { ' . $function_docblock . ' public ' . $function_string . '{} }';

        try {
            $statements = StatementsProvider::parseStatements(
                $php_string,
                $codebase->analysis_php_version_id,
            );
        } catch (Exception) {
            throw new DocblockParseException('Badly-formatted @method string ' . $method_entry);
        }

        if (!$statements
            || !$statements[0] instanceof Class_
            || !isset($statements[0]->stmts[0])
            || !$statements[0]->stmts[0] instanceof ClassMethod
        ) {
            throw new DocblockParseException('Badly-formatted @method string ' . $method_entry);
        }

        $method_offset = self::getMethodOffset($comment_lines, $method_entry);

        $statements[0]->stmts[0]->setAttribute('startLine', $node_doc_comment->getStartLine() + $method_offset);
        $statements[0]->stmts[0]->setAttribute('startFilePos', $node_doc_comment->getStartFilePos());
        $statements[0]->stmts[0]->setAttribute('endFilePos', $node->getAttribute('startFilePos'));

        if ($doc_comment = $statements[0]->stmts[0]->getDocComment()) {
            $statements[0]->stmts[0]->setDocComment(
                new Doc(
                    $doc_comment->getText(),
                    $comment->getStartLine() + substr_count(
                        $comment->getText(),
                        "\n",
                        0,
                        $offset - $comment->getStartFilePos(),
                    ),
                    $node_doc_comment->getStartFilePos(),
                ),
            );
        }

        return $statements[0]->stmts[0];
    }

    /**
     * The types of a `@method` entry as they are written, for the docblock of its pseudo-method: it is resolved
     * in the scope of the class like any other docblock, so the templates and the imports apply as they do there,
     * and a union of more than three literals is not collapsed to `string` or `int`.
     *
     * @return array{list<string>, string} the type of each parameter ('' if it has none) and the return type
     *                                     ('' if there is none)
     * @psalm-external-mutation-free
     */
    private static function getMethodSignatureTypes(string $entry, MethodTree $method_tree): array
    {
        $tokens = TypeTokenizer::tokenize($entry);
        $name_offsets = [];

        // a `$` token is not necessarily a parameter name: `$this` is also a type
        foreach ($method_tree->children as $param) {
            if ($param instanceof MethodParamTree) {
                $name_offsets[$param->name_offset] = true;
            }
        }

        $param_types = [];
        $type_start = null;
        $depth = 0;
        $after_name = false;

        foreach ($tokens as $i => [$token, $offset]) {
            if ($depth === 1 && $token === ',') {
                $after_name = false;
                $type_start = null;
            } elseif ($depth === 1 && !$after_name) {
                if (isset($name_offsets[$offset])) {
                    // the type ends before the `&` or `...` of the parameter
                    $param_types[] = $type_start === null
                        ? ''
                        : trim((string) preg_replace(
                            '/[\s&.]+$/',
                            '',
                            substr($entry, $type_start, $offset - $type_start),
                        ));
                    $after_name = true;
                } elseif ($type_start === null) {
                    $type_start = $offset;
                }
            }

            // after the name, what follows is the default, where `<` and `>` are operators
            if ($token === '(' || $token === '{' || $token === '[' || ($token === '<' && !$after_name)) {
                ++$depth;
            } elseif ($token === ')' || $token === '}' || $token === ']' || ($token === '>' && !$after_name)) {
                if (--$depth === 0) {
                    $return_type = isset($tokens[$i + 2]) && $tokens[$i + 1][0] === ':'
                        ? substr($entry, $tokens[$i + 2][1])
                        : '';

                    return [$param_types, $return_type];
                }
            }
        }

        return [$param_types, ''];
    }

    /**
     * @param list<string> $lines
     * @psalm-pure
     */
    private static function getMethodOffset(array $lines, string $method_entry): int
    {
        $method_offset = 0;

        foreach ($lines as $i => $line) {
            if (str_contains($line, $method_entry)) {
                $method_offset = $i;
                break;
            }
        }

        return $method_offset;
    }
}
