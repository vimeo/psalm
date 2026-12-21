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
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Type\ParseTree;
use Psalm\Internal\Type\ParseTree\GenericTree;
use Psalm\Internal\Type\ParseTree\MethodParamTree;
use Psalm\Internal\Type\ParseTree\MethodTree;
use Psalm\Internal\Type\ParseTree\MethodWithReturnTypeTree;
use Psalm\Internal\Type\ParseTree\Value;
use Psalm\Internal\Type\ParseTreeCreator;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Type;
use Psalm\Type\Union;

use function array_filter;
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
use function strtolower;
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
     * @param array<string, mixed> $param_template_map the templates the parameter types may use
     * @param array<string, true> $type_alias_names the type aliases of the class, which are known once the class is
     *                                              scanned: they are printed back as written (`Row['id']`), to be
     *                                              read there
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
        array $param_template_map,
        array $type_alias_names = [],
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
                if (preg_match('/^ ?: ?(\S.*)$/s', $after_paren, $return_matches)) {
                    $return_type = rtrim(CommentAnalyzer::splitDocLine($return_matches[1])[0], ';');
                    if ($return_type !== '') {
                        $method_entry .= ':' . CommentAnalyzer::sanitizeDocblockType($return_type);
                    }
                }
            }
        }

        $method_entry = str_replace([', ', '( '], [',', '('], $method_entry);
        $method_entry = (string) preg_replace('/ (?!(\$|\.\.\.|&))/', '', trim($method_entry));

        // empty the arrays of defaults, whose commas would end the parameter, but not the brackets after the end of a
        // type: purity (`Closure[pure]`) or an offset (`array{a: int}['a']`, `list<int>[0]`)
        $method_entry = (string) preg_replace(
            '/(?<![\w)}\]])(?<![^=]>)\[([0-9a-zA-Z_\'\" ]+,)*([0-9a-zA-Z_\'\" ]+)\]/',
            '[]',
            $method_entry,
        );

        if (!$method_entry) {
            throw new DocblockParseException('No @method entry specified');
        }

        // the name of the method isn't a type, even when it reads like one (`callable()`)
        $method_name = null;
        $tokenized_entry = $method_entry;

        if (preg_match('/^([a-zA-Z_]\w*)(?= ?\()/', $method_entry, $name_matches)) {
            $method_name = $name_matches[1];
            $tokenized_entry = 'psalm_method_name' . substr($method_entry, strlen($method_name));
        }

        $parent_fqcln = $node instanceof Class_ && $node->extends !== null
            ? ClassLikeAnalyzer::getFQCLNFromNameObject($node->extends, $aliases)
            : null;

        try {
            $method_tokens = TypeTokenizer::getFullyQualifiedTokens(
                $tokenized_entry,
                $aliases,
                $purity_template_map + $type_alias_names,
                parent_fqcln: $parent_fqcln,
            );

            if ($param_template_map !== $purity_template_map) {
                $method_tokens = self::keepTemplatesInParamTypes(
                    $method_tokens,
                    TypeTokenizer::getFullyQualifiedTokens(
                        $tokenized_entry,
                        $aliases,
                        $param_template_map + $type_alias_names,
                        parent_fqcln: $parent_fqcln,
                    ),
                    $param_template_map,
                    $aliases->uses,
                );
            }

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

        if ($method_tree instanceof MethodWithReturnTypeTree) {
            if ($leading_static) {
                $is_static = true;
                $has_return = false;
                $docblock_lines = [];
            }

            if (!$has_return) {
                try {
                    $return_type = TypeParser::getTypeFromTree(
                        $method_tree->children[1],
                        $codebase,
                        null,
                        self::getTemplateMap(
                            $method_tree->children[1],
                            $purity_template_map,
                            $param_template_map,
                            $type_alias_names,
                        ),
                    );
                } catch (TypeParseTreeException $e) {
                    throw new DocblockParseException(
                        $method_entry . ' is not a valid method: ' . $e->getMessage(),
                        0,
                        $e,
                    );
                }

                // an import named like a template of the class stays the imported class here, and a class that would be
                // written as the name of a template is written in full
                $aliased_classes = array_filter(
                    $aliases->uses_flipped,
                    static fn(string $alias): bool => !isset($param_template_map[$alias]),
                );

                foreach ($param_template_map as $template_name => $_) {
                    $aliased_classes[strtolower($template_name)] = '\\' . $template_name;

                    $class_name = $aliases->namespace !== null && $aliases->namespace !== ''
                        ? $aliases->namespace . '\\' . $template_name
                        : $template_name;
                    $aliased_classes[strtolower($class_name)] = '\\' . $class_name;
                }

                $docblock_lines[] = '@return '
                    . $return_type->toNamespacedString($aliases->namespace, $aliased_classes, null, false);
            }

            $method_tree = $method_tree->children[0];
        }

        if (!$method_tree instanceof MethodTree) {
            throw new DocblockParseException($method_entry . ' is not a valid method');
        }

        $args = [];

        foreach ($method_tree->children as $method_tree_child) {
            if (!$method_tree_child instanceof MethodParamTree) {
                throw new DocblockParseException($method_entry . ' is not a valid method');
            }

            $args[] = ($method_tree_child->byref ? '&' : '')
                . ($method_tree_child->variadic ? '...' : '')
                . $method_tree_child->name
                . ($method_tree_child->default !== '' ? ' = ' . $method_tree_child->default : '');


            if ($method_tree_child->children) {
                try {
                    $param_type = TypeParser::getTypeFromTree(
                        $method_tree_child->children[0],
                        $codebase,
                        null,
                        self::getTemplateMap(
                            $method_tree_child->children[0],
                            $purity_template_map,
                            $param_template_map,
                            $type_alias_names,
                        ),
                    );
                } catch (Exception $e) {
                    throw new DocblockParseException(
                        'Badly-formatted @method string ' . $method_entry . ' - ' . $e->getMessage(),
                        0,
                        $e,
                    );
                }

                $param_type_string = $param_type->toNamespacedString('\\', [], null, false);
                $docblock_lines[] = '@param ' . $param_type_string . ' '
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
        } catch (Exception $e) {
            throw new DocblockParseException('Badly-formatted @method string ' . $method_entry, 0, $e);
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
        $statements[0]->stmts[0]->setAttribute('endFilePos', (int) $node->getAttribute('startFilePos'));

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
     * The tokens of a `@method` entry, with the templates of the class left unqualified in its parameter types:
     * those are printed fully qualified into the docblock of a pseudo-method parsed in the class's template scope,
     * where only an unqualified name is read back as the template. The defaults (PHP expressions) and the return
     * type (printed against the namespace and the imports) keep their qualified names, as an unqualified template
     * there would be read as a same-named import alias. A name in the return type that is not imported is read as the
     * template it names, as the return type is parsed with them and prints a template by its name.
     *
     * @param list<array{0: string, 1: int, 2?: string, 3?: string}> $tokens
     * @param list<array{0: string, 1: int, 2?: string, 3?: string}> $template_tokens the same entry, tokenized with the
     *                                                                   class's templates in scope
     * @param array<string, mixed> $template_map the templates of the class
     * @param array<lowercase-string, string> $imports the classes the docblock imports, by their aliases
     * @return list<array{0: string, 1: int, 2?: string, 3?: string}>
     * @psalm-pure
     */
    private static function keepTemplatesInParamTypes(
        array $tokens,
        array $template_tokens,
        array $template_map,
        array $imports,
    ): array {
        $depth = 0;
        $in_default = false;
        $in_return_type = false;

        // in a default, `<` and `>` are operators
        foreach ($tokens as $i => [$token]) {
            if ($in_return_type) {
                if (isset($template_map[$template_tokens[$i][0]])
                    && !isset($imports[strtolower($template_tokens[$i][0])])
                ) {
                    $tokens[$i] = $template_tokens[$i];
                }
            } elseif ($token === '(' || $token === '{' || $token === '[' || ($token === '<' && !$in_default)) {
                ++$depth;
            } elseif ($token === ')' || $token === '}' || $token === ']' || ($token === '>' && !$in_default)) {
                // the end of the parameter list
                $in_return_type = --$depth === 0;
            } elseif ($depth === 1 && ($token === '=' || $token === ',')) {
                $in_default = $token === '=';
            } elseif ($depth > 0 && !$in_default) {
                $tokens[$i] = $template_tokens[$i];
            }
        }

        return $tokens;
    }

    /**
     * The templates to parse a type of the entry with: the purity templates, and the templates of the class the
     * type reads at an offset (`T['a']`) or names in such an offset (`T[K]`), for the offset to be one. Any other
     * name stays what it was, as `T` of `class-string-map<T, T>` in another type declares a template of its own.
     * A type alias of the class is parsed as a template too, which prints by its name, as in `Row['id']`.
     *
     * @param array<string, array<string, Union>> $template_map
     * @param array<string, mixed> $param_template_map the templates of the class
     * @param array<string, true> $type_alias_names the type aliases of the class
     * @return array<string, array<string, Union>>
     */
    private static function getTemplateMap(
        ParseTree $tree,
        array $template_map,
        array $param_template_map,
        array $type_alias_names,
        bool $in_offset = false,
    ): array {
        $reads_offset = false;

        // a name an import resolves to a template is not the template
        if (($tree instanceof GenericTree || $tree instanceof Value) && $tree->text === null) {
            $is_offset_base = $tree instanceof GenericTree && $tree->purity !== null && $tree->children === [];

            if (isset($param_template_map[$tree->value])) {
                $reads_offset = $is_offset_base;

                if ($reads_offset || $in_offset) {
                    $template_map[$tree->value] ??= ['' => Type::getMixed()];
                }
            } elseif (isset($type_alias_names[$tree->value])) {
                $reads_offset = $is_offset_base;
                $template_map[$tree->value] ??= ['' => Type::getMixed()];
            }
        }

        if ($tree instanceof GenericTree && $tree->purity !== null) {
            $template_map = self::getTemplateMap(
                $tree->purity,
                $template_map,
                $param_template_map,
                $type_alias_names,
                $in_offset || $reads_offset,
            );
        }

        foreach ($tree->children as $child_tree) {
            $template_map = self::getTemplateMap(
                $child_tree,
                $template_map,
                $param_template_map,
                $type_alias_names,
                $in_offset,
            );
        }

        return $template_map;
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
