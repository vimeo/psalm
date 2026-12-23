<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use Exception;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Scanner\DocblockParser;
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
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function array_filter;
use function count;
use function implode;
use function ltrim;
use function preg_match;
use function preg_replace;
use function rtrim;
use function stripos;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

/**
 * Turns the signature of a `@method` (or `@psalm-overload`) tag into the declaration of a method
 *
 * @internal
 */
final class PseudoMethodParser
{
    private const METHOD_NAME = '[a-zA-Z_\x80-\xff][\w\x80-\xff]*';

    /**
     * @param array<string, array<string, Union>> $purity_template_map the purity templates of the class
     * @param array<string, mixed> $param_template_map the templates the parameter types may use
     * @param array<string, true> $type_alias_names the type aliases of the class, which are known once the class is
     *                                              scanned: they are printed back as written (`Row['id']`), to be
     *                                              read there
     * @param Doc $comment the docblock of $node
     * @param int $offset the position in the file of the text of the tag, in $comment
     * @throws DocblockParseException
     */
    public static function parse(
        Codebase $codebase,
        Aliases $aliases,
        Node $node,
        Doc $comment,
        string $method_entry,
        int $offset,
        array $purity_template_map,
        array $param_template_map,
        array $type_alias_names,
    ): ClassMethod {
        // without its comments, a tag is the same on one line
        $method_entry = trim((string) preg_replace(
            [
                '/' . CommentAnalyzer::QUOTED_LITERAL . '|\/\/[^\n]*/s',
                '/' . CommentAnalyzer::QUOTED_LITERAL . '|[ \t]+/s',
            ],
            ['', ' '],
            $method_entry,
        ));

        $is_static = false;

        if (preg_match('/^static (?!' . self::METHOD_NAME . '\()(?=\S+\s+\S)/', $method_entry)) {
            $is_static = true;
            $method_entry = substr($method_entry, strlen('static '));
        }

        // the type before the name
        $written_return_type = null;

        if (!preg_match('/^' . self::METHOD_NAME . ' *\(/', $method_entry)) {
            $first_type = CommentAnalyzer::splitDocLine($method_entry)[0];
            $after_type = ltrim(substr($method_entry, strlen($first_type)), " \n*");

            if ($after_type !== '') {
                $written_return_type = $first_type;
                $method_entry = $after_type;
            }
        }

        [$signature, $defaults, $after_params] = self::extractDefaults($method_entry);

        $signature = self::removeSpaces($signature);
        // for the error messages
        $method_entry = self::removeSpaces(substr($method_entry, 0, strlen($method_entry) - strlen($after_params)));

        // the return type after the parameters is a whole type (`: Closure[pure](): int`), and may be followed by a
        // description
        if (preg_match('/^ ?: ?(\S.*)$/s', $after_params, $return_matches)) {
            $return_type = rtrim(CommentAnalyzer::splitDocLine($return_matches[1])[0], ';');
            if ($return_type !== '') {
                $return_type = ':' . CommentAnalyzer::sanitizeDocblockType($return_type);
                $signature .= $return_type;
                $method_entry .= $return_type;
            }
        }

        if ($method_entry === '') {
            throw new DocblockParseException('No @method entry specified');
        }

        [$method_name, $method_tree] = self::createTree(
            $signature,
            $method_entry,
            $aliases,
            $node,
            $purity_template_map,
            $param_template_map,
            $type_alias_names,
        );

        $get_type = static fn(ParseTree $tree): Atomic|Union => TypeParser::getTypeFromTree(
            $tree,
            $codebase,
            self::getTemplateMap($tree, $purity_template_map, $param_template_map, $type_alias_names),
        );

        $return_tree = null;

        if ($method_tree instanceof MethodWithReturnTypeTree) {
            $return_tree = $method_tree->children[1] ?? null;
            $method_tree = $method_tree->children[0] ?? null;
        }

        if (!$method_tree instanceof MethodTree) {
            throw new DocblockParseException($method_entry . ' is not a valid method');
        }

        // `static` before the name is the modifier if the method has a return type after its parameters
        // (`static foo(): int`), and its return type otherwise
        if ($return_tree !== null && $written_return_type === 'static') {
            $is_static = true;
            $written_return_type = null;
        }

        if ($return_tree !== null && $written_return_type === null) {
            try {
                $return_type = $get_type($return_tree);
            } catch (TypeParseTreeException $e) {
                throw new DocblockParseException(
                    $method_entry . ' is not a valid method: ' . $e->getMessage(),
                    0,
                    $e,
                );
            }

            $written_return_type = self::printReturnType($return_type, $aliases, $param_template_map);
        }

        $docblock_lines = $written_return_type !== null ? ['@return ' . $written_return_type] : [];
        $args = [];

        foreach ($method_tree->children as $method_tree_child) {
            if (!$method_tree_child instanceof MethodParamTree) {
                throw new DocblockParseException($method_entry . ' is not a valid method');
            }

            $args[] = ($method_tree_child->byref ? '&' : '')
                . ($method_tree_child->variadic ? '...' : '')
                . $method_tree_child->name
                . ($method_tree_child->default !== '' ? ' = ' . $defaults[(int) $method_tree_child->default] : '');

            if ($method_tree_child->children) {
                try {
                    $param_type = $get_type($method_tree_child->children[0]);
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

        $method = self::parseMethod(
            self::getImports($aliases, $defaults)
                . 'class A { '
                . ($docblock_lines !== [] ? "/**\n * " . implode("\n * ", $docblock_lines) . "\n*/\n" : '')
                . ' public ' . ($is_static ? 'static ' : '') . 'function ' . ($method_name ?? $method_tree->value)
                . '(' . implode(', ', $args) . '){} }',
            $codebase->analysis_php_version_id,
        );

        if ($method === null) {
            throw new DocblockParseException('Badly-formatted @method string ' . $method_entry);
        }

        $tag_position = (int) strrpos(substr($comment->getText(), 0, $offset - $comment->getStartFilePos()), '@');
        $tag_line = DocblockParser::getTagLineNumber($comment, $offset);

        foreach ([$method, $method->name, ...$method->params] as $method_part) {
            $method_part->setAttribute('startLine', $tag_line);
            $method_part->setAttribute('startFilePos', $comment->getStartFilePos() + $tag_position);
            $method_part->setAttribute('endFilePos', (int) $node->getAttribute('startFilePos'));
        }

        $doc_comment = $method->getDocComment();

        if ($doc_comment !== null) {
            $method->setDocComment(new Doc($doc_comment->getText(), $tag_line, $comment->getStartFilePos()));
        }

        return $method;
    }

    /**
     * Cuts an entry after its parameters and takes their defaults out of it: they are PHP expressions, which the
     * tokenizer of types can't read. In the signature, a default is its offset in the list of defaults.
     *
     * @return array{string, list<string>, string} the signature, the defaults and the text after the signature
     * @throws DocblockParseException if the parameter list isn't closed
     * @psalm-pure
     */
    private static function extractDefaults(string $entry): array
    {
        $signature = '';
        $defaults = [];
        $default_start = null;
        $copied = 0;
        $parentheses = 0;
        $brackets = 0;

        for ($i = 0, $length = strlen($entry); $i < $length; ++$i) {
            $char = $entry[$i];

            if ($char === "'" || $char === '"') {
                $i = TypeTokenizer::findClosingQuote($entry, $i);
            } elseif ($char === '[' || $char === '{') {
                ++$brackets;
            } elseif ($char === ']' || $char === '}') {
                --$brackets;
            } elseif ($char === '(') {
                ++$parentheses;
            } elseif ($char === ')' && $parentheses > 1) {
                --$parentheses;
            } elseif ($parentheses === 1) {
                if ($char === '=' && $default_start === null) {
                    // the `=` of `callable<T = int>(T)` isn't the one of a default
                    if (preg_match('/\$[\w\x80-\xff]+\s*$/D', substr($entry, 0, $i))) {
                        $default_start = $i + 1;
                        $brackets = 0;
                    }
                } elseif ($char === ')' || ($char === ',' && $brackets === 0)) {
                    if ($default_start !== null) {
                        $default = self::joinLines(substr($entry, $default_start, $i - $default_start));
                        $signature .= substr($entry, $copied, $default_start - $copied);

                        if ($default !== '') {
                            $signature .= count($defaults);
                            $defaults[] = $default;
                        }

                        $copied = $i;
                        $default_start = null;
                    }

                    if ($char === ')') {
                        return [
                            $signature . substr($entry, $copied, $i + 1 - $copied),
                            $defaults,
                            substr($entry, $i + 1),
                        ];
                    }
                }
            }
        }

        if ($parentheses > 0) {
            throw new DocblockParseException(
                self::removeSpaces($entry) . ' is not a valid method: Unterminated method',
            );
        }

        return [$entry, [], ''];
    }

    /**
     * Only the space before the name of a parameter that has a type separates tokens
     *
     * @psalm-pure
     */
    private static function removeSpaces(string $entry): string
    {
        return (string) preg_replace(
            '/' . CommentAnalyzer::QUOTED_LITERAL . '|(?<=[,(]) | (?!\$|\.\.\.|&)/s',
            '',
            self::joinLines($entry),
        );
    }

    /**
     * The text without its line breaks and the `*` margin after them
     *
     * @psalm-pure
     */
    private static function joinLines(string $text): string
    {
        return trim((string) preg_replace(
            '/' . CommentAnalyzer::QUOTED_LITERAL . '|\s*\n[ \t]*\*?\s*/s',
            ' ',
            $text,
        ));
    }

    /**
     * @param string $signature the entry without its defaults, see extractDefaults()
     * @param string $method_entry the entry as the error messages show it
     * @param array<string, array<string, Union>> $purity_template_map
     * @param array<string, mixed> $param_template_map
     * @param array<string, true> $type_alias_names
     * @return array{?string, ParseTree} the name of the method, if it is one PHP accepts, and the tree of the entry
     * @throws DocblockParseException
     */
    private static function createTree(
        string $signature,
        string $method_entry,
        Aliases $aliases,
        Node $node,
        array $purity_template_map,
        array $param_template_map,
        array $type_alias_names,
    ): array {
        // the name of the method isn't a type, even when it reads like one (`callable()`)
        $method_name = null;
        $tokenized_entry = $signature;

        if (preg_match('/^' . self::METHOD_NAME . '(?=\()/', $signature, $name_matches)) {
            $method_name = $name_matches[0];
            $tokenized_entry = 'psalm_method_name' . substr($signature, strlen($method_name));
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

            return [$method_name, (new ParseTreeCreator($method_tokens))->create()];
        } catch (TypeParseTreeException $e) {
            throw new DocblockParseException(
                $method_entry . ' is not a valid method: ' . $e->getMessage(),
                0,
                $e,
            );
        }
    }

    /**
     * The return type written after the parameters, as the docblock of the class would write it: the namespace and
     * the imports apply to it
     *
     * @param array<string, mixed> $param_template_map the templates of the class
     * @psalm-capabilities read-props
     */
    private static function printReturnType(
        Atomic|Union $return_type,
        Aliases $aliases,
        array $param_template_map,
    ): string {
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

        return $return_type->toNamespacedString($aliases->namespace, $aliased_classes, null, false);
    }

    /**
     * The namespace of the docblock and the imports of the classes the defaults may name, for the parser to resolve
     * them as in the defaults of a method. Constants are resolved later, with the aliases.
     *
     * @param list<string> $defaults
     * @psalm-mutation-free
     */
    private static function getImports(Aliases $aliases, array $defaults): string
    {
        if ($defaults === []) {
            return '';
        }

        $imports = $aliases->namespace !== null && $aliases->namespace !== ''
            ? 'namespace ' . $aliases->namespace . '; '
            : '';

        $text = implode(' ', $defaults);

        foreach ($aliases->uses as $alias => $class) {
            if (stripos($text, $alias) !== false) {
                $imports .= 'use ' . $class . ' as ' . $alias . '; ';
            }
        }

        return $imports;
    }

    /**
     * The method of the only class of $code, or null if its syntax is wrong
     */
    private static function parseMethod(string $code, int $php_version_id): ?ClassMethod
    {
        return (new NodeFinder())->findFirstInstanceOf(
            StatementsProvider::parseStatements('<?php ' . $code, $php_version_id),
            ClassMethod::class,
        );
    }

    /**
     * The tokens of a `@method` entry, with the templates of the class left unqualified in its parameter types:
     * those are printed fully qualified into the docblock of a pseudo-method parsed in the class's template scope,
     * where only an unqualified name is read back as the template. The return type (printed against the namespace and
     * the imports) keeps its qualified names, as an unqualified template there would be read as a same-named import
     * alias. A name in the return type that is not imported is read as the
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
        $in_return_type = false;

        foreach ($tokens as $i => [$token]) {
            if ($in_return_type) {
                if (isset($template_map[$template_tokens[$i][0]])
                    && !isset($imports[strtolower($template_tokens[$i][0])])
                ) {
                    $tokens[$i] = $template_tokens[$i];
                }
            } elseif ($token === '(' || $token === '{' || $token === '[' || $token === '<') {
                ++$depth;
            } elseif ($token === ')' || $token === '}' || $token === ']' || $token === '>') {
                // the end of the parameter list
                $in_return_type = --$depth === 0;
            } elseif ($depth > 0) {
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
}
