<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Type\ParseTree\CallableParamTree;
use Psalm\Internal\Type\ParseTree\CallableTemplateTree;
use Psalm\Internal\Type\ParseTree\CallableTree;
use Psalm\Internal\Type\ParseTree\CallableWithReturnTypeTree;
use Psalm\Internal\Type\ParseTree\ConditionalTree;
use Psalm\Internal\Type\ParseTree\EncapsulationTree;
use Psalm\Internal\Type\ParseTree\FieldEllipsis;
use Psalm\Internal\Type\ParseTree\GenericTree;
use Psalm\Internal\Type\ParseTree\IndexedAccessTree;
use Psalm\Internal\Type\ParseTree\IntersectionTree;
use Psalm\Internal\Type\ParseTree\KeyedArrayPropertyTree;
use Psalm\Internal\Type\ParseTree\KeyedArrayTree;
use Psalm\Internal\Type\ParseTree\MethodParamTree;
use Psalm\Internal\Type\ParseTree\MethodTree;
use Psalm\Internal\Type\ParseTree\MethodWithReturnTypeTree;
use Psalm\Internal\Type\ParseTree\NullableTree;
use Psalm\Internal\Type\ParseTree\PurityTree;
use Psalm\Internal\Type\ParseTree\Root;
use Psalm\Internal\Type\ParseTree\TemplateAsTree;
use Psalm\Internal\Type\ParseTree\TemplateIsTree;
use Psalm\Internal\Type\ParseTree\UnionTree;
use Psalm\Internal\Type\ParseTree\Value;

use function array_pop;
use function array_slice;
use function count;
use function in_array;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;

/**
 * @internal
 */
final class ParseTreeCreator
{
    /** A set, for isset(): the parser asks at every `<` and `(` that follows a name */
    public const CALLABLE_KEYWORDS = [
        'callable' => true,
        'pure-callable' => true,
        'impure-callable' => true,
        'callable-object' => true,
        'Closure' => true,
        '\\Closure' => true,
        'pure-Closure' => true,
        'impure-Closure' => true,
    ];

    private ParseTree $parse_tree;

    private ParseTree $current_leaf;

    private readonly int $type_token_count;

    private int $t = 0;

    /**
     * @param list<array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-mutation-free
     */
    public function __construct(private array $type_tokens)
    {
        $this->type_token_count = count($type_tokens);
        $this->parse_tree = new Root();
        $this->current_leaf = $this->parse_tree;
    }

    /**
     * Whether the `$name` token at `$i` is the name of a parameter of a callable type, as parseCallableParam() and
     * handleAmpersand() read it: it follows the parameter's type (`int $x`, `int ...$x`, `int... $x`, `int &$x`,
     * `int &...$x`, `int= $x`), or the `(` or `,` before a parameter without a type (`$x`, `&$x`, `...$x`), directly
     * inside the parentheses of a `callable` or `Closure`
     *
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    public static function isCallableParamName(array $type_tokens, int $i): bool
    {
        $j = $i - 1;

        while (in_array($type_tokens[$j][0] ?? null, [' ', '...', '&', '='], true)) {
            --$j;
        }

        $prev = $type_tokens[$j][0] ?? '(';

        if ($prev === '(' || $prev === ',') {
            // `callable($x)`, but not `callable($x is int ? A : B)` or `callable($x $y)`, where `$x` is a type
            if ($type_tokens[$i][0] === '$this'
                || !in_array($type_tokens[$i + 1][0] ?? null, [',', ')', '='], true)
            ) {
                return false;
            }
        } elseif ($j === $i - 1 || in_array($prev, ['|', ':', '?', '<', '{', '[', '::', 'is', 'is not'], true)) {
            // a name follows the end of a type: `(int | $x)` and `(Closure(): $x)` refer to `$x`
            return false;
        }

        // the bracket the name is directly inside
        $depth = 0;

        for (; $j >= 0; --$j) {
            $token = $type_tokens[$j][0] ?? '';

            if ($token === ')' || $token === ']' || $token === '>' || $token === '}') {
                ++$depth;
            } elseif ($token === '(' || $token === '[' || $token === '<' || $token === '{') {
                if ($depth > 0) {
                    --$depth;

                    continue;
                }

                if ($token !== '(') {
                    return false;
                }

                // `Closure[pure]<T>(...)`: the purity and templates stand between the keyword and the parameters
                $k = self::skipBracketsBefore($type_tokens, $j - 1, '<', '>');
                $k = self::skipBracketsBefore($type_tokens, $k, '[', ']');

                return isset(self::CALLABLE_KEYWORDS[$type_tokens[$k][0] ?? '']);
            }
        }

        return false;
    }

    /**
     * The offset of the token before the brackets that end at `$i`, or `$i` if none do
     *
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    private static function skipBracketsBefore(array $type_tokens, int $i, string $open, string $close): int
    {
        if (($type_tokens[$i][0] ?? '') !== $close) {
            return $i;
        }

        for ($depth = 0; $i >= 0; --$i) {
            $token = $type_tokens[$i][0] ?? '';

            if ($token === $close) {
                ++$depth;
            } elseif ($token === $open && --$depth === 0) {
                break;
            }
        }

        return $i - 1;
    }

    public function create(): ParseTree
    {
        try {
            while ($this->t < $this->type_token_count) {
                $type_token = $this->type_tokens[$this->t];

                switch ($type_token[0]) {
                    case '{':
                        throw new TypeParseTreeException('Unexpected token ' . $type_token[0]);

                    case ']':
                        $this->handleClosedSquareBracket();
                        break;

                    case '<':
                        $this->handleLessThan();
                        break;

                    case '[':
                        $this->handleOpenSquareBracket();
                        break;

                    case '(':
                        $this->handleOpenRoundBracket();
                        break;

                    case ')':
                        $this->handleClosedRoundBracket();
                        break;

                    case '>':
                        $generic_leaf = $this->findOpenBracket();

                        if (!$generic_leaf instanceof GenericTree
                            || $generic_leaf->children === []
                            // a variance without its argument: `Foo<A, covariant>`
                            || isset($generic_leaf->projections[count($generic_leaf->children)])
                        ) {
                            throw new TypeParseTreeException('Cannot parse generic type');
                        }

                        $generic_leaf->terminated = true;
                        $this->current_leaf = $generic_leaf;
                        break;

                    case '}':
                        $array_leaf = $this->findOpenBracket();

                        if (!$array_leaf instanceof KeyedArrayTree || $array_leaf->children === []) {
                            throw new TypeParseTreeException('Cannot parse array type');
                        }

                        $array_leaf->terminated = true;
                        $this->current_leaf = $array_leaf;
                        break;

                    case ',':
                        $this->handleComma();
                        break;

                    case '...':
                    case '=':
                        $this->handleEllipsisOrEquals($type_token);
                        break;

                    case ':':
                        $this->handleColon();
                        break;

                    case ' ':
                        $this->handleSpace();
                        break;

                    case '?':
                        $this->handleQuestionMark();
                        break;

                    case '|':
                        $this->handleBar();
                        break;

                    case '&':
                        $this->handleAmpersand();
                        break;

                    case '::':
                        // a `::` that follows a name is read with it, see handleValue()
                        throw new TypeParseTreeException('Unexpected token ::');

                    case 'is':
                    case 'is not':
                    case 'as':
                    case 'of':
                        $this->handleIsOrAs($type_token);
                        break;

                    case 'covariant':
                    case 'contravariant':
                    case 'invariant':
                        // `invariant` is not reserved: it is a class name unless it is a keyword (see the tokenizer)
                        if ($this->isKeyOfKeyedArray()
                            || ($type_token[0] === 'invariant'
                                && !TypeTokenizer::isInvariantKeyword($this->type_tokens, $this->t))
                        ) {
                            $this->handleValue($type_token);
                            break;
                        }

                        // the variance of a type argument, given once before it (`Foo<covariant Bar>`)
                        if (!$this->current_leaf instanceof GenericTree
                            || $this->current_leaf->terminated
                            || isset($this->current_leaf->projections[count($this->current_leaf->children)])
                        ) {
                            throw new TypeParseTreeException(
                                'Unexpected ' . $type_token[0] . ': it only comes once, before a type argument',
                            );
                        }

                        // `invariant` is the argument as it is
                        if ($type_token[0] !== 'invariant') {
                            $this->current_leaf->projections[count($this->current_leaf->children)]
                                = $type_token[0] === 'covariant'
                                    ? TypeArgumentProjection::Covariant
                                    : TypeArgumentProjection::Contravariant;
                        }

                        if ($this->t + 1 < $this->type_token_count
                            && $this->type_tokens[$this->t + 1][0] === ' '
                        ) {
                            $this->t++;
                        }
                        break;

                    default:
                        $this->handleValue($type_token);
                        break;
                }

                $this->t++;
            }

            // a bracket still open is above the last leaf, whatever the type around it is
            for ($open_leaf = $this->current_leaf; $open_leaf !== null; $open_leaf = $open_leaf->parent) {
                if (self::isOpenBracket($open_leaf)
                    && !$open_leaf instanceof MethodTree
                    // TypeParser has its own message for `(int`, `array<` and `list<int>[0`
                    && !$open_leaf instanceof EncapsulationTree
                    && !($open_leaf instanceof GenericTree && $open_leaf->children === [])
                    && !$open_leaf->parent instanceof IndexedAccessTree
                ) {
                    throw new TypeParseTreeException(
                        'Unterminated bracket',
                    );
                }
            }
        } finally {
            // Psalm runs with the GC off, so parent links left by an exception would never be freed.
            $this->parse_tree->cleanParents();
        }

        return $this->parse_tree;
    }

    /**
     * The innermost bracket still open at the current token: the current leaf itself right after the bracket opens or
     * after a comma, else one above it
     *
     * @psalm-capabilities read-props
     */
    private function findOpenBracket(): ?ParseTree
    {
        $leaf = $this->current_leaf;

        while ($leaf !== null && !self::isOpenBracket($leaf)) {
            $leaf = $leaf->parent;
        }

        return $leaf;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isOpenBracket(ParseTree $leaf): bool
    {
        // the parser leaves a PurityTree at its `]`, and nothing but a return type follows the `)` of a method
        return $leaf instanceof PurityTree
            || $leaf instanceof MethodTree
            || (($leaf instanceof GenericTree
                    || $leaf instanceof KeyedArrayTree
                    || $leaf instanceof CallableTree
                    || $leaf instanceof EncapsulationTree)
                && !$leaf->terminated);
    }

    /**
     * Whether the current leaf is a complete type, which only an operator or the end of a bracket may follow
     *
     * @psalm-capabilities read-props
     */
    private function isAfterType(): bool
    {
        return $this->current_leaf instanceof Value
            || (($this->current_leaf instanceof GenericTree
                    || $this->current_leaf instanceof KeyedArrayTree
                    || $this->current_leaf instanceof CallableTree
                    || $this->current_leaf instanceof EncapsulationTree
                    || $this->current_leaf instanceof IndexedAccessTree)
                && $this->current_leaf->terminated);
    }

    /**
     * Adds `$leaf` under the current leaf, or makes it the root, and moves to it
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function appendLeaf(ParseTree $leaf): void
    {
        if ($this->current_leaf instanceof Root) {
            $this->parse_tree = $leaf;
        } else {
            $leaf->parent = $this->current_leaf;
            $this->current_leaf->children[] = $leaf;
        }

        $this->current_leaf = $leaf;
    }

    /**
     * Puts `$leaf` where the current leaf is, the last child of its parent or the root, and moves to it
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function replaceCurrentLeaf(ParseTree $leaf): void
    {
        $parent = $this->current_leaf->parent;
        $this->current_leaf->parent = null;
        $leaf->parent = $parent;

        if ($parent) {
            array_pop($parent->children);
            $parent->children[] = $leaf;
        } else {
            $this->parse_tree = $leaf;
        }

        $this->current_leaf = $leaf;
    }

    /**
     * Makes the current leaf the first child of `$leaf`, which takes its place, and moves to `$leaf`
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function wrapCurrentLeaf(ParseTree $leaf): void
    {
        $child = $this->current_leaf;
        $this->replaceCurrentLeaf($leaf);
        $child->parent = $leaf;
        $leaf->children = [$child];
    }

    /**
     * @param  array{0: string, 1: int, 2?: string, 3?: string} $current_token
     */
    private function createMethodParam(array $current_token, ParseTree $current_parent): void
    {
        $byref = false;
        $variadic = false;
        $has_default = false;
        $default = '';

        if ($current_token[0] === '&') {
            $byref = true;
            $current_token = $this->advance();

            // `&...$args`
            if ($current_token && $current_token[0] === '...') {
                $variadic = true;
                $current_token = $this->advance();
            }
        } elseif ($current_token[0] === '...') {
            $variadic = true;
            $current_token = $this->advance();
        }

        if (!$current_token || !self::isParamName($current_token[0]) || $current_token[0] === '$this') {
            throw new TypeParseTreeException('Invalid method parameter name');
        }

        $next_token = $this->nextSignificantToken();

        $unexpected_token_after_name = $next_token !== null
            && $next_token[0] !== ','
            && $next_token[0] !== ')'
            && $next_token[0] !== '=';

        $new_parent_leaf = new MethodParamTree(
            $current_token[0],
            $byref,
            $variadic,
        );

        for ($j = $this->t + 1; $j < $this->type_token_count; ++$j) {
            $ahead_type_token = $this->type_tokens[$j];

            if ($ahead_type_token[0] === ','
                || ($ahead_type_token[0] === ')' && $this->type_tokens[$j - 1][0] !== '(')
            ) {
                $this->t = $j - 1;
                break;
            }

            if ($has_default) {
                $default .= $ahead_type_token[0];
            }

            if ($ahead_type_token[0] === '=') {
                $has_default = true;
                continue;
            }

            if ($j === $this->type_token_count - 1) {
                throw new TypeParseTreeException('Unterminated method');
            }
        }

        if ($unexpected_token_after_name) {
            throw new TypeParseTreeException('Unexpected token after method parameter name');
        }

        $new_parent_leaf->default = $default;

        if ($this->current_leaf !== $current_parent) {
            $this->wrapCurrentLeaf($new_parent_leaf);
        } else {
            $this->appendLeaf($new_parent_leaf);
        }
    }

    /**
     * @param  array{0: string, 1: int, 2?: string, 3?: string} $current_token
     */
    private function parseCallableParam(array $current_token, ParseTree $current_parent): void
    {
        // the `=` or `...` written right after the type has already made the param: `int= $name`
        if ($this->current_leaf instanceof CallableParamTree
            && $this->current_leaf->name === null
            && str_starts_with($current_token[0], '$')
        ) {
            if (!self::isParamName($current_token[0])) {
                throw new TypeParseTreeException('Invalid callable parameter name');
            }

            // the param has its marker already
            if (!$this->callableParamEnds(false)) {
                throw new TypeParseTreeException('Unexpected token after callable parameter name');
            }

            /** @var non-empty-string $name */
            $name = substr($current_token[0], 1);
            $this->current_leaf->name = $name;

            return;
        }

        $variadic = false;
        $by_ref = false;
        $has_default = false;

        if ($current_token[0] === '&') {
            $by_ref = true;
            // `I1 & $x`
            $current_token = $this->advance(true);

            if ($current_token && $current_token[0] === '...') {
                // `&...$args` and `&... $args`
                $variadic = true;
                $current_token = $this->advance(true);
            } elseif ($current_token && $current_token[0] === '=') {
                // `int&=` and `int&= $x`
                $has_default = true;
                $current_token = $this->advance(true);
            }
        } elseif ($current_token[0] === '...') {
            $variadic = true;
            $current_token = $this->advance();
        } elseif ($current_token[0] === '=') {
            $has_default = true;
            $current_token = $this->advance();
        }

        // `...int&=`
        if ($has_default && $this->current_leaf instanceof CallableParamTree && $this->current_leaf->variadic) {
            throw new TypeParseTreeException('Cannot have variadic param with a default');
        }

        // the param has no type: `&`, or the `...` of `...&`
        $untyped = $current_parent === $this->current_leaf
            || ($this->current_leaf instanceof CallableParamTree && $this->current_leaf->children === []);

        if (!$current_token || !self::isParamName($current_token[0])) {
            // `int&`, `int&...` and `int&=`: a typed param passed by reference, without a name
            if (!$by_ref
                || $untyped
                || !$current_token
                || ($current_token[0] !== ',' && $current_token[0] !== ')')
            ) {
                throw new TypeParseTreeException('Unexpected token after space');
            }

            // the `,` or `)` is handled next
            --$this->t;
            $current_token = null;
        } elseif ($untyped && $current_token[0] === '$this') {
            throw new TypeParseTreeException('Invalid callable parameter name');
        } elseif (!$this->callableParamEnds(!$variadic && !$has_default)) {
            throw new TypeParseTreeException('Unexpected token after callable parameter name');
        }

        $param = $this->callableParam($current_parent);
        $param->has_default = $param->has_default || $has_default;
        $param->variadic = $param->variadic || $variadic;
        $param->by_ref = $param->by_ref || $by_ref;
        $potential_name = $current_token ? substr($current_token[0], 1) : '';
        if ($potential_name !== '') {
            $param->name = $potential_name;
        }
    }

    /**
     * The param of `$callable` that the current leaf is, or that it is the type of. A marker or a name after the
     * `...` of `...int` or the name of `int $x` (`...int &$x`, `int $x=`) goes on the param they already made.
     */
    private function callableParam(ParseTree $callable): CallableParamTree
    {
        if ($this->current_leaf instanceof CallableParamTree) {
            return $this->current_leaf;
        }

        $param = new CallableParamTree();

        if ($callable !== $this->current_leaf) {
            $this->wrapCurrentLeaf($param);
        } else {
            $this->appendLeaf($param);
        }

        return $param;
    }

    private function handleLessThan(): void
    {
        // only a FieldEllipsis of a shape is made, see handleEllipsisOrEquals()
        if (!$this->current_leaf instanceof FieldEllipsis) {
            throw new TypeParseTreeException('Unexpected token <');
        }

        $this->replaceCurrentLeaf(new GenericTree(''));
    }

    private function handleOpenSquareBracket(): void
    {
        // `Name[...]` is handled with the name, see handleValue()
        $next_token = $this->type_tokens[$this->t + 1] ?? null;

        // `[]` and an offset follow a type that has ended: `array{a: int}['a']`, `list<int>[0]`, `(A|B)[K]`
        if (!$next_token
            || !$this->isAfterType()
            // `*[]` would read as `array<*>`, an array of mixed
            || ($this->current_leaf instanceof Value && $this->current_leaf->value === StarProjection::NAME)
        ) {
            throw new TypeParseTreeException('Unexpected token [');
        }

        if ($next_token[0] === ']') {
            $array_leaf = new GenericTree('array');
            $array_leaf->terminated = true;
            $this->wrapCurrentLeaf($array_leaf);
            ++$this->t;

            return;
        }

        if ($this->current_leaf instanceof CallableTree) {
            throw new TypeParseTreeException('Unexpected token [');
        }

        $this->wrapCurrentLeaf(new IndexedAccessTree());
        $this->appendLeaf(new PurityTree());
    }

    /**
     * Ends the purity arguments of `Name[...]`, which may be followed by the type parameters, or the offset of
     * `X[offset]`.
     */
    private function handleClosedSquareBracket(): void
    {
        if ($this->t > 0 && $this->type_tokens[$this->t - 1][0] === ',') {
            throw new TypeParseTreeException('Unexpected token ]');
        }

        $purity_leaf = $this->findOpenBracket();

        if (!$purity_leaf instanceof PurityTree || !$purity_leaf->children) {
            throw new TypeParseTreeException('Unexpected token ]');
        }

        $generic_leaf = $purity_leaf->parent;

        if ($generic_leaf instanceof IndexedAccessTree) {
            $generic_leaf->terminated = true;
            $this->current_leaf = $generic_leaf;

            return;
        }

        if (!$generic_leaf instanceof GenericTree) {
            throw new TypeParseTreeException('Unexpected token ]');
        }

        $this->current_leaf = $generic_leaf;

        $next_token = $this->t + 1 < $this->type_token_count ? $this->type_tokens[$this->t + 1] : null;

        if ($next_token !== null
            && $next_token[0] === '<'
            && isset(self::CALLABLE_KEYWORDS[$generic_leaf->value])
            && ($header_end = $this->findTemplateHeaderEnd($this->t + 1)) !== null
        ) {
            // `Closure[purity]<T>(params): return`
            $callable_leaf = $this->replaceWithCallableTree($generic_leaf);
            $callable_leaf->templates = $this->parseTemplateHeader($this->t + 2, $header_end);
            $this->t = $header_end + 1;
        } elseif ($next_token !== null && $next_token[0] === '<') {
            // `Name[purity]<params>`: the type parameters follow
            ++$this->t;
        } else {
            $generic_leaf->terminated = true;
        }
    }

    /**
     * The `>` that ends the templates of a callable type starting at the `<` at $start, if followed by `(`
     *
     * @psalm-mutation-free
     */
    private function findTemplateHeaderEnd(int $start): ?int
    {
        $depth = 0;

        for ($i = $start; $i < $this->type_token_count; ++$i) {
            $token = $this->type_tokens[$i][0];

            if ($token === '<' || $token === '(' || $token === '{' || $token === '[') {
                ++$depth;
            } elseif ($token === '>' || $token === ')' || $token === '}' || $token === ']') {
                if (--$depth === 0) {
                    return $token === '>' && ($this->type_tokens[$i + 1][0] ?? null) === '(' ? $i : null;
                }
            }
        }

        return null;
    }

    /**
     * Parses the templates a callable type declares, in the tokens from $start up to the `>` at $end
     *
     * @return non-empty-list<CallableTemplateTree>
     */
    private function parseTemplateHeader(int $start, int $end): array
    {
        $declarations = [];
        $names = [];
        $depth = 0;
        $declaration_start = $start;

        for ($i = $start; $i <= $end; ++$i) {
            $token = $this->type_tokens[$i][0];

            if ($token === '<' || $token === '(' || $token === '{' || $token === '[') {
                ++$depth;
            } elseif (($token === '>' && $i !== $end) || $token === ')' || $token === '}' || $token === ']') {
                --$depth;
            } elseif ($depth === 0 && ($token === ',' || $i === $end)) {
                // a trailing comma ends the list
                if ($i === $end && $i === $declaration_start && $declarations !== []) {
                    break;
                }

                $declaration = $this->parseTemplateDeclaration($declaration_start, $i);

                if (isset($names[$declaration->name])) {
                    throw new TypeParseTreeException(
                        'The template ' . $declaration->name . ' of a callable type is declared twice',
                    );
                }

                $names[$declaration->name] = true;
                $declarations[] = $declaration;
                $declaration_start = $i + 1;
            }
        }

        if ($declarations === []) {
            throw new TypeParseTreeException('A callable type must declare a template between < and >');
        }

        return $declarations;
    }

    /**
     * Parses a template declaration, `T`, `T of A`, `T super B`, `T of A super B`, `T = D` or `T of A = D`, in the
     * tokens from $start up to $end (excluded)
     */
    private function parseTemplateDeclaration(int $start, int $end): CallableTemplateTree
    {
        $name_token = $start < $end ? $this->type_tokens[$start] : null;
        // the name as written, not as qualified as a class name
        $name = $name_token === null ? '<empty>' : $name_token[2] ?? $name_token[0];

        if ($name_token !== null
            && ($name_token[0] === 'covariant'
                || $name_token[0] === 'contravariant'
                || TypeTokenizer::isInvariantKeyword($this->type_tokens, $start))
        ) {
            throw new TypeParseTreeException(
                'The template of a callable type has no variance, ' . $name_token[0] . ' is not allowed',
            );
        }

        if ($name_token !== null && $name_token[0] === '(' && isset($name_token[2])) {
            throw new TypeParseTreeException(
                'The template ' . $name . ' of a callable type has the name of a type alias',
            );
        }

        if ($name_token === null
            || !preg_match('/^[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*$/', $name)
            || isset(TypeTokenizer::PSALM_RESERVED_WORDS[strtolower($name)])
        ) {
            throw new TypeParseTreeException(
                'Invalid template name ' . $name . ' in a callable type',
            );
        }

        $clauses = ['as' => null, 'super' => null, 'default' => null];
        $clause = null;
        $clause_start = $start + 1;
        $depth = 0;

        for ($i = $start + 1; $i <= $end; ++$i) {
            $token = $i < $end ? $this->type_tokens[$i][0] : null;

            if ($token === '<' || $token === '(' || $token === '{' || $token === '[') {
                ++$depth;
                continue;
            }

            if ($token === '>' || $token === ')' || $token === '}' || $token === ']') {
                --$depth;
                continue;
            }

            // a class named like a keyword has the name as written: `T of super`
            $next_clause = match ($depth === 0 && !isset($this->type_tokens[$i][2]) ? $token : null) {
                'of', 'as' => 'as',
                'super' => 'super',
                '=' => 'default',
                default => null,
            };

            // a limit after a limit, which the tokenizer reads as a class: `T of int of string`
            if ($depth === 0
                && $token !== null
                && ($this->type_tokens[$i][2] ?? null) === 'of'
                && TypeTokenizer::followsType($this->type_tokens, $i)
            ) {
                throw new TypeParseTreeException('Invalid declaration of the template ' . $name);
            }

            if ($next_clause === null && $token !== null) {
                continue;
            }

            if ($clause === null) {
                if ($i !== $start + 1) {
                    throw new TypeParseTreeException('Unexpected token after the template ' . $name);
                }
            } elseif ($clauses[$clause] !== null || $i === $clause_start) {
                throw new TypeParseTreeException('Invalid declaration of the template ' . $name);
            } else {
                $clauses[$clause] = (new self(
                    array_slice($this->type_tokens, $clause_start, $i - $clause_start),
                ))->create();
            }

            // the bound comes first, the default last
            if (($next_clause === 'as' && $clause !== null)
                || ($next_clause === 'super' && $clause === 'default')
            ) {
                throw new TypeParseTreeException('Invalid declaration of the template ' . $name);
            }

            $clause = $next_clause;
            $clause_start = $i + 1;
        }

        return new CallableTemplateTree(
            $name,
            $clauses['as'],
            $clauses['super'],
            $clauses['default'],
        );
    }

    /**
     * Makes the current leaf, the `Closure[purity]` that starts a callable type, that callable type
     */
    private function replaceWithCallableTree(GenericTree $generic_leaf): CallableTree
    {
        $purity = $generic_leaf->purity;

        if ($generic_leaf->children || $purity === null || count($purity->children) !== 1) {
            throw new TypeParseTreeException(
                $generic_leaf->value . '[...](...) must be given exactly one purity, e.g. '
                . $generic_leaf->value . '[pure](int): void',
            );
        }

        $callable_leaf = new CallableTree($generic_leaf->value);
        $callable_leaf->offset_start = $generic_leaf->offset_start;
        $callable_leaf->offset_end = $generic_leaf->offset_end;
        $callable_leaf->purity = $purity->children[0];
        $callable_leaf->purity->parent = $callable_leaf;
        // out of the tree, it isn't reached by cleanParents()
        $purity->parent = null;

        $this->replaceCurrentLeaf($callable_leaf);

        return $callable_leaf;
    }

    private function handleOpenRoundBracket(): void
    {
        if ($this->current_leaf instanceof GenericTree && $this->current_leaf->terminated) {
            if (isset(self::CALLABLE_KEYWORDS[$this->current_leaf->value])) {
                // `Closure[purity](params): return`: the brackets only carry the purity
                $this->replaceWithCallableTree($this->current_leaf);

                return;
            }

            throw new TypeParseTreeException(
                $this->current_leaf->value . '<...>(...) is not a type: only callable, callable-object and Closure'
                . ' types declare templates before their parameters, e.g. callable<T>(T): T',
            );
        }

        if ($this->isAfterType()) {
            throw new TypeParseTreeException('Unrecognised token (');
        }

        $new_leaf = new EncapsulationTree();
        $new_leaf->alias = $this->type_tokens[$this->t][2] ?? null;
        $this->appendLeaf($new_leaf);
    }

    private function handleClosedRoundBracket(): void
    {
        $bracket = $this->findOpenBracket();

        if ($bracket === null) {
            // a round bracket that closes nothing is ignored
            while ($this->current_leaf->parent !== null) {
                $this->current_leaf = $this->current_leaf->parent;
            }

            return;
        }

        if ($bracket instanceof EncapsulationTree || $bracket instanceof CallableTree) {
            $bracket->terminated = true;
        } elseif (!$bracket instanceof MethodTree) {
            throw new TypeParseTreeException('Unterminated bracket');
        }

        $this->current_leaf = $bracket;
    }

    /**
     * @psalm-external-mutation-free
     */
    private function handleComma(): void
    {
        $bracket = $this->findOpenBracket();

        // right after the bracket opens or after another comma: `array<,` or `array<int,,`
        if ($bracket === $this->current_leaf) {
            throw new TypeParseTreeException('Unexpected token ,');
        }

        if ($bracket === null || $bracket instanceof EncapsulationTree) {
            throw new TypeParseTreeException('Cannot parse comma in non-generic/array type');
        }

        $this->current_leaf = $bracket;
    }

    /** @param array{0: string, 1: int, 2?: string, 3?: string} $type_token */
    private function handleEllipsisOrEquals(array $type_token): void
    {
        $prev_token = $this->t > 0 ? $this->type_tokens[$this->t - 1] : null;

        if ($prev_token && ($prev_token[0] === '...' || $prev_token[0] === '=')) {
            throw new TypeParseTreeException('Cannot have duplicate tokens');
        }

        $current_parent = $this->current_leaf->parent;

        if ($this->current_leaf instanceof MethodTree && $type_token[0] === '...') {
            $this->createMethodParam($type_token, $this->current_leaf);
            return;
        }

        // `(...int` or `, ...int`: the marker comes first in a param of the callable just opened
        $leading_ellipsis = $type_token[0] === '...' && $this->startsCallableParam();

        // `m(I1...$x)`: the ellipsis follows the type of a param, as in `m(I1 ...$x)`
        if ($type_token[0] === '...' && !$leading_ellipsis) {
            $param = self::findParamOf($this->current_leaf);

            if ($param !== null && $param[1] instanceof MethodTree) {
                $this->current_leaf = $param[0];
                $this->createMethodParam($type_token, $param[1]);
                return;
            }
        }

        if ($this->current_leaf instanceof KeyedArrayTree
            && !$this->current_leaf->terminated
            && $type_token[0] === '...'
        ) {
            $this->appendLeaf(new FieldEllipsis());

            return;
        }

        if ($leading_ellipsis) {
            $current_parent = $this->current_leaf;
        }

        while ($current_parent
            && !$current_parent instanceof CallableTree
            && !$current_parent instanceof CallableParamTree
            && !self::isOpenBracket($current_parent)
        ) {
            $this->current_leaf = $current_parent;
            $current_parent = $current_parent->parent;
        }

        if (!$current_parent instanceof CallableTree && !$current_parent instanceof CallableParamTree) {
            throw new TypeParseTreeException('Unexpected token ' . $type_token[0]);
        }

        if ($current_parent instanceof CallableParamTree) {
            throw new TypeParseTreeException('Cannot have variadic param with a default');
        }

        $has_type = $current_parent !== $this->current_leaf;

        if (($type_token[0] === '=' || $has_type)
            && !$this->callableParamEnds(false, !$this->current_leaf instanceof CallableParamTree)
        ) {
            throw new TypeParseTreeException(
                $type_token[0] === '='
                    ? 'Callable parameters cannot have a default value'
                    : 'Unexpected token after a variadic callable parameter',
            );
        }

        $param = $this->callableParam($current_parent);

        if ($type_token[0] === '=') {
            $param->has_default = true;
        } else {
            $param->variadic = true;
        }
    }

    /**
     * Only the end of a callable param may follow its name or its `=` or `...` marker, or the tokens would end up
     * under a non-callable parse tree node. Besides, `=` may follow the name of a param without a marker
     * (`int $name=`), and a name the marker of a param without one (`int= $name`, `int... $name`).
     *
     * @psalm-capabilities read-props
     */
    private function callableParamEnds(bool $equals_may_follow, bool $name_may_follow = false): bool
    {
        $next = $this->nextSignificantToken();

        // end of input is reported as an unterminated bracket
        if ($next === null || $next[0] === ',' || $next[0] === ')') {
            return true;
        }

        if ($next[0] === '=') {
            return $equals_may_follow;
        }

        return $name_may_follow && self::isParamName($next[0]);
    }

    /**
     * @psalm-pure
     */
    private static function isParamName(string $token): bool
    {
        return preg_match('/^\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $token) === 1;
    }

    /**
     * @return ?array{0: string, 1: int, 2?: string, 3?: string}
     * @psalm-capabilities read-props
     */
    private function nextSignificantToken(): ?array
    {
        for ($i = $this->t + 1; $i < $this->type_token_count; ++$i) {
            if (trim($this->type_tokens[$i][0]) !== '') {
                return $this->type_tokens[$i];
            }
        }

        return null;
    }

    /**
     * The token after the current one, past a space if `$skip_space`
     *
     * @return ?array{0: string, 1: int, 2?: string, 3?: string}
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function advance(bool $skip_space = false): ?array
    {
        ++$this->t;

        if ($skip_space && ($this->type_tokens[$this->t][0] ?? null) === ' ') {
            ++$this->t;
        }

        return $this->type_tokens[$this->t] ?? null;
    }

    /**
     * Whether the current token starts a param of the callable that is the current leaf: it follows its `(` or a `,`
     *
     * @psalm-capabilities read-props
     */
    private function startsCallableParam(): bool
    {
        return $this->current_leaf instanceof CallableTree
            && in_array($this->previousSignificantToken()[0] ?? null, ['(', ','], true);
    }

    /**
     * @return ?array{0: string, 1: int, 2?: string, 3?: string}
     * @psalm-capabilities read-props
     */
    private function previousSignificantToken(): ?array
    {
        for ($i = $this->t - 1; $i >= 0; --$i) {
            if (trim($this->type_tokens[$i][0]) !== '') {
                return $this->type_tokens[$i];
            }
        }

        return null;
    }

    /**
     * Whether a type follows the current `|` or `&`
     *
     * @psalm-capabilities read-props
     */
    private function hasOperandAfter(): bool
    {
        $next = $this->nextSignificantToken();

        return $next !== null && !in_array($next[0], ['|', '&', ',', ')', '>', '}', ']'], true);
    }

    /**
     * Whether the token at `$i` is the key of an array shape, as the `$a` of `array{$a: int}`
     *
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    public static function isShapeKeyAt(array $type_tokens, int $i): bool
    {
        $before = $i - 1;

        while (($type_tokens[$before][0] ?? null) === ' ') {
            --$before;
        }

        $after = $i + 1;

        while (in_array($type_tokens[$after][0] ?? null, [' ', '?'], true)) {
            ++$after;
        }

        return in_array($type_tokens[$before][0] ?? null, ['{', ','], true)
            && ($type_tokens[$after][0] ?? null) === ':';
    }

    private function handleColon(): void
    {
        if ($this->current_leaf instanceof Root) {
            throw new TypeParseTreeException('Unexpected token :');
        }

        $current_parent = $this->current_leaf->parent;

        if ($this->current_leaf instanceof CallableTree) {
            if (!$this->current_leaf->terminated) {
                throw new TypeParseTreeException('Unexpected token :');
            }

            $this->wrapCurrentLeaf(new CallableWithReturnTypeTree());

            return;
        }

        if ($this->current_leaf instanceof MethodTree) {
            $this->wrapCurrentLeaf(new MethodWithReturnTypeTree());

            return;
        }

        if ($current_parent instanceof KeyedArrayPropertyTree) {
            return;
        }

        while ($current_parent instanceof UnionTree
            || $current_parent instanceof IntersectionTree
            || $current_parent instanceof NullableTree
            || $current_parent instanceof CallableWithReturnTypeTree
        ) {
            $this->current_leaf = $current_parent;
            $current_parent = $current_parent->parent;
        }

        if ($current_parent instanceof ConditionalTree) {
            if (count($current_parent->children) > 1) {
                throw new TypeParseTreeException('Cannot process colon in conditional twice');
            }

            $this->current_leaf = $current_parent;
            return;
        }

        if (!$current_parent) {
            throw new TypeParseTreeException('Cannot process colon without parent');
        }

        if (!$this->current_leaf instanceof Value) {
            throw new TypeParseTreeException('Unexpected LHS of property');
        }

        if (!$current_parent instanceof KeyedArrayTree) {
            throw new TypeParseTreeException('Saw : outside of object-like array');
        }

        $property_leaf = new KeyedArrayPropertyTree($this->current_leaf->value);
        $property_leaf->possibly_undefined = ($this->type_tokens[$this->t - 1][0] ?? null) === '?';
        $this->replaceCurrentLeaf($property_leaf);
    }

    private function handleSpace(): void
    {
        if ($this->current_leaf instanceof Root) {
            throw new TypeParseTreeException('Unexpected space');
        }

        // a space inside the braces of a shape is not significant, one after it separates a method parameter's type
        // from its name
        if ($this->current_leaf instanceof KeyedArrayTree && !$this->current_leaf->terminated) {
            return;
        }

        // nor is one before a callable param: `callable(int, $x)`, `callable(int, ...$x)`
        if ($this->startsCallableParam()) {
            return;
        }

        $current_parent = $this->current_leaf->parent;

        while ($current_parent && !$current_parent instanceof MethodTree && !$current_parent instanceof CallableTree) {
            // the name of the param can't close a bracket still open before it
            if (self::isOpenBracket($current_parent)) {
                throw new TypeParseTreeException('Unterminated bracket');
            }

            $this->current_leaf = $current_parent;
            $current_parent = $current_parent->parent;
        }

        $next_token = $this->t + 1 < $this->type_token_count ? $this->type_tokens[$this->t + 1] : null;

        if (!($current_parent instanceof MethodTree || $current_parent instanceof CallableTree) || !$next_token) {
            throw new TypeParseTreeException('Unexpected space');
        }

        ++$this->t;

        if ($current_parent instanceof MethodTree) {
            $this->createMethodParam($next_token, $current_parent);
        } else {
            $this->parseCallableParam($next_token, $current_parent);
        }
    }

    /**
     * A `?` right after an operator or an opening bracket starts a nullable type, it is never the `?` of a conditional
     *
     * @psalm-capabilities read-props
     */
    private function isNullablePrefix(): bool
    {
        $prev = $this->previousSignificantToken();

        // a class named like a keyword has the name as written: `T is of ? A : B`
        return $prev === null || (!isset($prev[2]) && in_array($prev[0], [
            '|', '&', '(', '<', '[', ',', '{', ':', '?', '...', 'is', 'is not', 'as', 'of', 'super', 'covariant',
            'contravariant',
        ], true));
    }

    private function handleQuestionMark(): void
    {
        $next_token = $this->type_tokens[$this->t + 1] ?? null;

        // the key of an optional element of a shape: `a?: int`
        if ($next_token !== null && $next_token[0] === ':') {
            return;
        }

        if ($next_token === null || $this->current_leaf instanceof NullableTree) {
            throw new TypeParseTreeException('Unexpected token ?');
        }

        if ($this->isNullablePrefix()) {
            $this->appendLeaf(new NullableTree());

            return;
        }

        // `?` after a type is a condition, as in `T is int ? A : B`
        while (!$this->current_leaf instanceof TemplateIsTree
            && !$this->current_leaf instanceof ConditionalTree
            && !self::isOpenBracket($this->current_leaf)
            && $this->current_leaf->parent
        ) {
            $this->current_leaf = $this->current_leaf->parent;
        }

        if (!$this->current_leaf instanceof TemplateIsTree || !$this->current_leaf->parent) {
            throw new TypeParseTreeException('Unexpected token ? after a type, a nullable type is ?T');
        }

        $this->replaceCurrentLeaf(new ConditionalTree($this->current_leaf));
    }

    private function handleBar(): void
    {
        if ($this->current_leaf instanceof Root || self::isOpenBracket($this->current_leaf)) {
            throw new TypeParseTreeException('Unexpected token |');
        }

        $current_parent = $this->current_leaf->parent;

        if (!$this->hasOperandAfter()) {
            throw new TypeParseTreeException('Missing type after |');
        }

        // `|` ends the return type of a callable: `callable(): ?A|B`, `callable(): A&B|C` and
        // `callable(): callable(): A|B` are unions of `callable(): ?A`, `callable(): A&B` and
        // `callable(): callable(): A` with the last type
        while ($current_parent instanceof CallableWithReturnTypeTree
            || $current_parent instanceof NullableTree
            || $current_parent instanceof IntersectionTree
        ) {
            $this->current_leaf = $current_parent;
            $current_parent = $current_parent->parent;
        }

        if ($this->current_leaf instanceof UnionTree) {
            throw new TypeParseTreeException('Unexpected token |');
        }

        if ($current_parent instanceof UnionTree) {
            $this->current_leaf = $current_parent;
            return;
        }

        $this->wrapCurrentLeaf(new UnionTree());
    }

    /**
     * The type of the method or callable param that $leaf ends, with that method or callable; null inside
     * an unclosed generic, shape or parenthesis, as in `array{a: int, ...}` or the malformed `m(array<int &$x>)`
     *
     * @return array{ParseTree, MethodTree|CallableTree}|null
     * @psalm-capabilities read-props
     */
    private static function findParamOf(ParseTree $leaf): ?array
    {
        $param_parent = $leaf;

        do {
            if (self::isOpenBracket($param_parent)) {
                return null;
            }

            $leaf = $param_parent;
            $param_parent = $param_parent->parent;
        } while ($param_parent && !$param_parent instanceof MethodTree && !$param_parent instanceof CallableTree);

        return $param_parent instanceof MethodTree || $param_parent instanceof CallableTree
            ? [$leaf, $param_parent]
            : null;
    }

    private function handleAmpersand(): void
    {
        if ($this->current_leaf instanceof Root) {
            throw new TypeParseTreeException(
                'Unexpected &',
            );
        }

        $current_parent = $this->current_leaf->parent;

        // a param without a type: `callable(&$x)`, `callable(int, &...$x)`
        if ($this->startsCallableParam()) {
            $this->parseCallableParam($this->type_tokens[$this->t], $this->current_leaf);

            return;
        }

        // `m(I1 &$x)`, `callable(int &$i)` and `callable(int &...$i)`: the tokenizer drops the space before `&`,
        // whereas `I1&I2 $x` is an intersection type
        $next_token = $this->t + 1 < $this->type_token_count ? $this->type_tokens[$this->t + 1] : null;
        $token_after_next = $this->t + 2 < $this->type_token_count ? $this->type_tokens[$this->t + 2] : null;

        $named_param = $next_token !== null
            && (str_starts_with($next_token[0], '$')
                // `m(string & $x)` is rejected as the param it looks like
                || ($next_token[0] === ' ' && ($current_parent instanceof MethodTree
                    || ($token_after_next !== null
                        && (str_starts_with($token_after_next[0], '$') || $token_after_next[0] === '...'))))
                || ($next_token[0] === '...' && ($current_parent instanceof MethodTree
                    || ($token_after_next !== null && str_starts_with($token_after_next[0], '$')))));

        // no type follows `&`, so it is not an intersection: `callable(int&)`, `callable(int&...)`,
        // `callable(int&= $x)`
        $callable_param = $next_token !== null && in_array($next_token[0], [',', ')', '...', '='], true);

        if ($named_param || $callable_param) {
            $param = self::findParamOf($this->current_leaf);

            if ($param !== null && ($named_param || $param[1] instanceof CallableTree)) {
                [$this->current_leaf, $param_parent] = $param;

                if ($param_parent instanceof MethodTree) {
                    $this->createMethodParam($this->type_tokens[$this->t], $param_parent);
                } else {
                    $this->parseCallableParam($this->type_tokens[$this->t], $param_parent);
                }

                return;
            }
        }

        if (self::isOpenBracket($this->current_leaf)) {
            throw new TypeParseTreeException('Unexpected token &');
        }

        if (!$this->hasOperandAfter()) {
            throw new TypeParseTreeException('Missing type after &');
        }

        if ($current_parent instanceof IntersectionTree) {
            $this->current_leaf = $current_parent;
            return;
        }

        $this->wrapCurrentLeaf(new IntersectionTree());
    }

    /**
     * Whether the current token is a key of a shape (`array{as: int}`, `array{of?: int}`), not an operator
     *
     * @psalm-capabilities read-props
     */
    private function isKeyOfKeyedArray(): bool
    {
        if (!$this->current_leaf instanceof KeyedArrayTree) {
            return false;
        }

        $next_token = $this->type_tokens[$this->t + 1][0] ?? null;

        if ($next_token === '?') {
            $next_token = $this->type_tokens[$this->t + 2][0] ?? null;
        }

        return $next_token === ':';
    }

    /** @param array{0: string, 1: int, 2?: string, 3?: string} $type_token */
    private function handleIsOrAs(array $type_token): void
    {
        // a class named `of` has the name as written: `callable(of): void`
        if ($this->t === 0 || isset($type_token[2]) || $this->isKeyOfKeyedArray()) {
            $this->handleValue($type_token);

            return;
        }

        $leaf = $this->current_leaf;

        if ($type_token[0] === 'as' || $type_token[0] === 'of') {
            $generic_leaf = $leaf->parent;
            $next_token = $this->type_tokens[$this->t + 1] ?? null;

            if (!$leaf instanceof Value || !$generic_leaf instanceof GenericTree || !$next_token) {
                throw new TypeParseTreeException('Unexpected token ' . $type_token[0]);
            }

            // only the first parameter of class-string-map declares a template, elsewhere there is none to bind
            if ($generic_leaf->value !== 'class-string-map' || count($generic_leaf->children) !== 1) {
                $bound = ($leaf->text ?? $leaf->value)
                    . ' ' . $type_token[0] . ' ' . ($next_token[2] ?? $next_token[0]);

                throw new TypeParseTreeException(
                    $generic_leaf->value === 'class-string-map'
                        ? 'Only the first parameter of class-string-map can declare a template: '
                            . 'class-string-map<' . $bound . ', ...>'
                        : 'A template bound is only allowed in the first parameter of class-string-map, not in '
                            . ($generic_leaf->text ?? $generic_leaf->value) . ': declare the template with '
                            . '@template ' . $bound,
                );
            }

            $this->replaceCurrentLeaf(new TemplateAsTree($leaf->value, $next_token[0]));
            ++$this->t;

            return;
        }

        if ($leaf instanceof Value) {
            if ($leaf->is_this) {
                throw new TypeParseTreeException('$this cannot be used in a conditional type');
            }

            $condition = new TemplateIsTree($leaf->value);
        } elseif (($leaf instanceof GenericTree
                || $leaf instanceof EncapsulationTree
                || $leaf instanceof IndexedAccessTree)
            && $leaf->terminated
        ) {
            // a condition on a type depending on a template, e.g. `value-of<T> is string`
            $condition = new TemplateIsTree('');
            $condition->subject = $leaf;
        } else {
            throw new TypeParseTreeException('Unexpected token ' . $type_token[0]);
        }

        $condition->negated = $type_token[0] === 'is not';
        $this->replaceCurrentLeaf($condition);
    }

    /** @param array{0: string, 1: int, 2?: string, 3?: string} $type_token */
    private function handleValue(array $type_token): void
    {
        if ($this->isAfterType()) {
            throw new TypeParseTreeException(
                'Unexpected ' . $type_token[0] . ' after '
                . ($this->current_leaf instanceof Value ? $this->current_leaf->value : 'a type')
                . ', an operator is missing',
            );
        }

        if ($this->current_leaf instanceof MethodTree && str_starts_with($type_token[0], '$')) {
            $this->createMethodParam($type_token, $this->current_leaf);
            return;
        }

        // a param without a type: `callable($x)`, `callable(int, $x)`, but not `callable($x is int ? A : B)`,
        // where `$x` is a type, as isCallableParamName() reads it
        if (str_starts_with($type_token[0], '$')
            && $type_token[0] !== '$this'
            && $this->startsCallableParam()
            && self::isParamName($type_token[0])
            && $this->callableParamEnds(true)
        ) {
            $this->parseCallableParam($type_token, $this->current_leaf);
            return;
        }

        // the name of a param that `=` or `...` has just made, with no space: `int=$name`, `...$name`
        if (str_starts_with($type_token[0], '$')
            && $this->current_leaf instanceof CallableParamTree
            && $this->current_leaf->name === null
            && ($this->current_leaf->children !== []
                || ($type_token[0] !== '$this' && $this->callableParamEnds(true)))
            && $this->current_leaf->parent !== null
        ) {
            $this->parseCallableParam($type_token, $this->current_leaf->parent);
            return;
        }

        $offset_end = $type_token[1] + strlen($type_token[0]);
        $next_token = $this->type_tokens[$this->t + 1] ?? null;

        if ($next_token !== null
            && $next_token[0] === '['
            && $this->t + 2 < $this->type_token_count
            && $this->type_tokens[$this->t + 2][0] !== ']'
        ) {
            // `Name[purity, ...]`, optionally followed by `<params>` (or by `(params)` for a
            // Closure/callable): the purity arguments, as in Hack. `T[K]` with templates T and K
            // is an indexed access, told apart when the type is built.
            $new_leaf = new GenericTree($type_token[0]);
            $new_leaf->offset_start = $type_token[1];
            $new_leaf->offset_end = $offset_end;
            $text = $type_token[2] ?? null;
            $new_leaf->text = $text === $type_token[0] ? null : $text;
            $new_leaf->purity = new PurityTree($new_leaf);

            $this->appendLeaf($new_leaf);
            $this->current_leaf = $new_leaf->purity;
            ++$this->t;

            return;
        }

        switch ($next_token[0] ?? null) {
            case '<':
                if (isset(self::CALLABLE_KEYWORDS[$type_token[0]])
                    && ($header_end = $this->findTemplateHeaderEnd($this->t + 1)) !== null
                ) {
                    // `Closure<T>(params): return`
                    $new_leaf = new CallableTree($type_token[0]);
                    $new_leaf->offset_start = $type_token[1];
                    $new_leaf->offset_end = $offset_end;
                    $new_leaf->templates = $this->parseTemplateHeader($this->t + 2, $header_end);
                    $this->t = $header_end + 1;
                    break;
                }

                $new_leaf = new GenericTree($type_token[0]);
                $new_leaf->offset_start = $type_token[1];
                $new_leaf->offset_end = $offset_end;
                ++$this->t;
                break;

            case '{':
                ++$this->t;

                $nexter_token = $this->t + 1 < $this->type_token_count ? $this->type_tokens[$this->t + 1] : null;

                if ($nexter_token
                    && str_contains($nexter_token[0], '@')
                    && $type_token[0] !== 'list'
                    && $type_token[0] !== 'array'
                ) {
                    $this->t = $this->type_token_count;
                    if ($type_token[0] === '$this') {
                        $type_token[0] = 'static';
                    }

                    $new_leaf = new Value(
                        $type_token[0],
                        $type_token[1],
                        $type_token[1] + strlen($type_token[0]),
                        $type_token[2] ?? null,
                    );
                    break;
                }

                $new_leaf = new KeyedArrayTree($type_token[0]);

                if ($nexter_token !== null && $nexter_token[0] === '}') {
                    $new_leaf->terminated = true;
                    ++$this->t;
                } elseif ($nexter_token === null) {
                    throw new TypeParseTreeException('Unclosed bracket in keyed array');
                }

                break;

            case '(':
                if (isset(self::CALLABLE_KEYWORDS[$type_token[0]])) {
                    $new_leaf = new CallableTree($type_token[0]);
                    $new_leaf->offset_start = $type_token[1];
                    $new_leaf->offset_end = $offset_end;
                } elseif (!str_starts_with($type_token[0], '\\')
                    && $this->current_leaf instanceof Root
                ) {
                    $new_leaf = new MethodTree($type_token[0]);
                } else {
                    throw new TypeParseTreeException(
                        'Parenthesis must be preceded by “Closure”, "pure-Closure", "impure-Closure",'
                        . ' "Closure[purity]", "callable”, "pure-callable", "impure-callable",'
                        . ' "callable[purity]", "callable-object" or a valid @method name',
                    );
                }

                ++$this->t;
                break;

            case '::':
                $nexter_token = $this->t + 2 < $this->type_token_count ? $this->type_tokens[$this->t + 2] : null;

                if (!$nexter_token
                    || !preg_match('/^[a-zA-Z_*][a-zA-Z_0-9*]*$/', $nexter_token[0])
                ) {
                    throw new TypeParseTreeException(
                        'Invalid class constant ' . ($nexter_token[0] ?? '<empty>'),
                    );
                }

                if ($type_token[0] === '$this') {
                    throw new TypeParseTreeException(
                        'Use static::' . $nexter_token[0] . ' instead of $this::' . $nexter_token[0],
                    );
                }

                $new_leaf = new Value(
                    $type_token[0] . '::' . $nexter_token[0],
                    $type_token[1],
                    $nexter_token[1] + strlen($nexter_token[0]),
                    $type_token[2] ?? null,
                );

                $this->t += 2;

                break;

            default:
                $is_this = $type_token[0] === '$this';

                if ($is_this) {
                    $type_token[0] = 'static';
                }

                $new_leaf = new Value(
                    $type_token[0],
                    $type_token[1],
                    $type_token[1] + strlen($type_token[0]),
                    $type_token[2] ?? null,
                );
                $new_leaf->is_this = $is_this;
                $new_leaf->imported_constant = $type_token[3] ?? null;
                break;
        }

        $this->appendLeaf($new_leaf);
    }
}
