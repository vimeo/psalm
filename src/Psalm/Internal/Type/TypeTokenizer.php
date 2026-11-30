<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Aliases;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Type\TypeAlias\InlineTypeAlias;
use Psalm\Type;

use function array_pop;
use function array_slice;
use function array_splice;
use function array_unshift;
use function count;
use function end;
use function implode;
use function in_array;
use function is_numeric;
use function preg_match;
use function preg_replace;
use function str_contains;
use function str_split;
use function strcspn;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

/**
 * @internal
 * @psalm-external-mutation-free
 */
final class TypeTokenizer
{
    private const SINGLE_BYTE_DELIMITERS = ' <>|?,{}[]()&=';
    private const NAME_DELIMITERS = self::SINGLE_BYTE_DELIMITERS . ":.\"'";

    /**
     * @var array<string, bool>
     */
    public const PSALM_RESERVED_WORDS = [
        'int' => true,
        'string' => true,
        'float' => true,
        'bool' => true,
        'false' => true,
        'true' => true,
        'object' => true,
        'empty' => true,
        'callable' => true,
        'array' => true,
        'non-empty-array' => true,
        'non-empty-string' => true,
        'non-falsy-string' => true,
        'truthy-string' => true,
        'iterable' => true,
        'null' => true,
        'mixed' => true,
        'numeric-string' => true,
        'decimal-int-string' => true,
        'non-decimal-int-string' => true,
        'class-string' => true,
        'interface-string' => true,
        'enum-string' => true,
        'trait-string' => true,
        
        'callable-string' => true,

        'callable-array' => true,
        
        'callable-list' => true,

        'callable-object' => true,
        
        'stringable-object' => true,
        'pure-callable' => true,
        'pure-Closure' => true,
        'impure-callable' => true,
        'impure-Closure' => true,
        'pure' => true,
        'impure' => true,
        'read-props' => true,
        'write-this-props' => true,
        'write-props' => true,
        'read-globals' => true,
        'write-globals' => true,
        'write-refs' => true,
        'io' => true,
        'time' => true,
        'literal-string' => true,
        'non-empty-literal-string' => true,
        'lowercase-string' => true,
        'non-empty-lowercase-string' => true,
        'uppercase-string' => true,
        'non-empty-uppercase-string' => true,
        'positive-int' => true,
        'non-negative-int' => true,
        'negative-int' => true,
        'non-positive-int' => true,
        'literal-int' => true,
        'boolean' => true,
        'integer' => true,
        'double' => true,
        'real' => true,
        'resource' => true,
        'void' => true,
        'self' => true,
        'static' => true,
        'scalar' => true,
        'non-empty-scalar' => true,
        'empty-scalar' => true,
        'non-empty-mixed' => true,
        'numeric' => true,
        'no-return' => true,
        'never-return' => true,
        'never-returns' => true,
        'never' => true,
        'array-key' => true,
        'key-of' => true,
        'value-of' => true,
        'properties-of' => true,
        'public-properties-of' => true,
        'protected-properties-of' => true,
        'private-properties-of' => true,
        'non-empty-countable' => true,
        'list' => true,
        'non-empty-list' => true,
        'class-string-map' => true,
        'open-resource' => true,
        'closed-resource' => true,
        'associative-array' => true,
        'arraylike-object' => true,
        'int-mask' => true,
        'int-mask-of' => true,
    ];

    /**
     * @var array<string, list<array{0: string, 1: int}>>
     */
    private static array $memoized_tokens = [];

    /**
     * Tokenises a type string into an array of tuples where the first element
     * contains the string token and the second element contains its offset,
     *
     * @return list<array{0: string, 1: int}>
     * @psalm-external-mutation-free
     */
    public static function tokenize(string $string_type, bool $ignore_space = true): array
    {
        $type_tokens = [['', 0]];
        $was_char = false;
        $quote_char = null;
        $escaped = false;

        if (isset(self::$memoized_tokens[$string_type])) {
            return self::$memoized_tokens[$string_type];
        }

        // index of last type token
        $rtc = 0;

        $chars = str_split($string_type);
        $was_space = false;

        for ($i = 0, $c = count($chars); $i < $c; ++$i) {
            $char = $chars[$i];

            if (!$quote_char && $char === ' ' && $ignore_space) {
                $was_space = true;
                continue;
            }

            if ($was_space
                && ($char === '$'
                    || ($char === '.'
                        && ($chars[$i + 1] ?? null) === '.'
                        && ($chars[$i + 2] ?? null) === '.'
                        && ($chars[$i + 3] ?? null) === '$'))
            ) {
                // "$this" in a type context is a type token (equivalent to "static"), not a parameter name
                if ($char === '$'
                    && substr($string_type, $i, 5) === '$this'
                    && !preg_match('/[a-zA-Z0-9_\x7f-\xff]/', $chars[$i + 5] ?? '')
                ) {
                    if ($type_tokens[$rtc][0] !== '') {
                        $type_tokens[++$rtc] = ['', $i];
                    }
                } else {
                    $type_tokens[++$rtc] = [' ', $i - 1];
                    $type_tokens[++$rtc] = ['', $i];
                }
            } elseif ($was_space
                && (in_array(implode('', array_slice($chars, $i, 3)), ['as ', 'is ', 'of '])
                    || ($char === 's' && substr($string_type, $i, 6) === 'super '))
            ) {
                [$keyword, $keyword_end] = self::readKeyword($string_type, $i);
                $type_tokens[++$rtc] = [$keyword, $i - 1];
                $type_tokens[++$rtc] = ['', $i = $keyword_end];
                $was_char = false;
                continue;
            } elseif ($was_space
                && in_array($type_tokens[$rtc][0], ['covariant', 'contravariant'], true)
            ) {
                $type_tokens[++$rtc] = ['', $i];
            } elseif ($was_char) {
                $type_tokens[++$rtc] = ['', $i];
            }

            if ($quote_char) {
                if ($char === $quote_char && $i > 0 && !$escaped) {
                    $quote_char = null;

                    $type_tokens[$rtc][0] .= $char;
                    $was_char = true;

                    continue;
                }

                $was_char = false;

                // an escape sequence stays as written, it is read when the literal is parsed
                $escaped = $char === '\\'
                    && !$escaped
                    && $i < $c - 1
                    && ($chars[$i + 1] === $quote_char || $chars[$i + 1] === '\\');

                $type_tokens[$rtc][0] .= $char;

                continue;
            }

            if ($char === '"' || $char === '\'') {
                if ($type_tokens[$rtc][0] === '') {
                    $type_tokens[$rtc] = [$char, $i];
                } else {
                    $type_tokens[++$rtc] = [$char, $i];
                }

                $quote_char = $char;

                $was_char = false;
                $was_space = false;

                continue;
            }

            if (str_contains(self::SINGLE_BYTE_DELIMITERS, $char)) {
                if ($char === '('
                    && $type_tokens[$rtc][0] === 'func_num_args'
                    && isset($chars[$i + 1])
                    && $chars[$i + 1] === ')'
                ) {
                    $type_tokens[$rtc][0] = 'func_num_args()';
                    ++$i;

                    continue;
                }

                if ($type_tokens[$rtc][0] === '') {
                    $type_tokens[$rtc] = [$char, $i];
                } else {
                    $type_tokens[++$rtc] = [$char, $i];
                }

                $was_char = true;
                $was_space = false;

                continue;
            }

            if ($char === ':') {
                if ($i + 1 < $c && $chars[$i + 1] === ':') {
                    if ($type_tokens[$rtc][0] === '') {
                        $type_tokens[$rtc] = ['::', $i];
                    } else {
                        $type_tokens[++$rtc] = ['::', $i];
                    }

                    $was_char = true;
                    $was_space = false;

                    ++$i;

                    continue;
                }

                if ($type_tokens[$rtc][0] === '') {
                    $type_tokens[$rtc] = [':', $i];
                } else {
                    $type_tokens[++$rtc] = [':', $i];
                }

                $was_char = true;
                $was_space = false;

                continue;
            }

            if ($char === '.') {
                if ($i + 1 < $c
                    && is_numeric($chars[$i + 1])
                    && $i > 0
                    && is_numeric($chars[$i - 1])
                ) {
                    $type_tokens[$rtc][0] .= $char;
                    $was_char = false;
                    $was_space = false;

                    continue;
                }

                if ($i + 2 >= $c || $chars[$i + 1] !== '.' || $chars[$i + 2] !== '.') {
                    throw new TypeParseTreeException('Unexpected token ' . $char);
                }

                if ($type_tokens[$rtc][0] === '') {
                    $type_tokens[$rtc] = ['...', $i];
                } else {
                    $type_tokens[++$rtc] = ['...', $i];
                }

                $was_char = true;
                $was_space = false;

                $i += 2;

                continue;
            }

            if ($was_space) {
                self::assertNoSpaceInName($type_tokens, $char);
            }

            // Stop at the next byte that needs its own token or changes lexer state.
            $name_length = 1 + strcspn($string_type, self::NAME_DELIMITERS, $i + 1);
            $type_tokens[$rtc][0] .= substr($string_type, $i, $name_length);
            $i += $name_length - 1;
            $was_char = false;
            $was_space = false;
        }

        /** @var list<array{0: string, 1: int}> $type_tokens */
        self::$memoized_tokens[$string_type] = $type_tokens;

        return $type_tokens;
    }

    /**
     * A space can't be inside a name within `<>`, `{}` or `()`: `array<int string>` is a missing comma, not `intstring`
     *
     * @param array<int, array{0: string, 1: int}> $type_tokens
     * @throws TypeParseTreeException
     * @psalm-pure
     */
    private static function assertNoSpaceInName(array $type_tokens, string $next_char): void
    {
        $token = $type_tokens[count($type_tokens) - 1][0] ?? '';

        if (!preg_match('/[a-zA-Z0-9_\x7f-\xff\\\\]$/', $token)
            || !preg_match('/[a-zA-Z0-9_\x7f-\xff\\\\]/', $next_char)
        ) {
            return;
        }

        $depth = 0;

        foreach ($type_tokens as $i => [$type_token]) {
            // the text of an inline tag like `{@see ...}` is no type, ParseTreeCreator skips it
            if ($type_token === '{' && str_contains($type_tokens[$i + 1][0] ?? '', '@')) {
                return;
            }

            if ($type_token === '<' || $type_token === '{' || $type_token === '(') {
                ++$depth;
            } elseif ($type_token === '>' || $type_token === '}' || $type_token === ')') {
                --$depth;
            }
        }

        if ($depth > 0) {
            throw new TypeParseTreeException('Unexpected space after ' . $token . ', in a type name');
        }
    }

    /**
     * Reads the `as`, `is`, `is not`, `of` or `super` keyword starting at $i.
     *
     * @return array{string, int} the keyword, and the offset of its last character
     * @psalm-pure
     */
    private static function readKeyword(string $string_type, int $i): array
    {
        // `super` bounds a template of a callable type: `callable<T super int>(T): T`
        $keyword = substr($string_type, $i, 5) === 'super' ? 'super' : substr($string_type, $i, 2);

        if ($keyword === 'is') {
            $j = $i + 2;

            while (($string_type[$j] ?? null) === ' ') {
                ++$j;
            }

            if (substr($string_type, $j, 4) === 'not ') {
                return ['is not', $j + 2];
            }
        }

        return [$keyword, $i + strlen($keyword) - 1];
    }

    /**
     * @psalm-pure
     */
    public static function fixScalarTerms(
        string $type_string,
        ?int $analysis_php_version_id = null,
    ): string {
        $type_string_lc = strtolower($type_string);
        return match ($type_string_lc) {
            'int', 'void', 'float', 'string', 'bool',
            'callable', 'iterable', 'array', 'object',
            'true', 'false', 'null', 'mixed' => $type_string_lc,
            default => match ($type_string) {
                'boolean' => $analysis_php_version_id !== null ? $type_string : 'bool',
                'integer' => $analysis_php_version_id !== null ? $type_string : 'int',
                'double', 'real' => $analysis_php_version_id !== null ? $type_string : 'float',
                default => $type_string,
            },
        };
    }

    /**
     * @param array<string, mixed>|null       $template_type_map
     * @param array<string, TypeAlias>|null   $type_aliases
     * @return list<array{0: string, 1: int, 2?: string}>
     * @psalm-external-mutation-free
     */
    public static function getFullyQualifiedTokens(
        string $string_type,
        Aliases $aliases,
        ?array $template_type_map = null,
        ?array $type_aliases = null,
        ?string $self_fqcln = null,
        ?string $parent_fqcln = null,
        bool $allow_assertions = false,
    ): array {
        $type_tokens = self::tokenize($string_type);

        // for each open `<`, whether it starts the arguments of an `int-mask` or `int-mask-of`
        $opens_int_mask = [];

        // how far the tokens were searched for a `<` opening the templates of a callable type, and those found
        $callable_binders = [1, []];

        for ($i = 0, $l = count($type_tokens); $i < $l; ++$i) {
            $string_type_token = $type_tokens[$i];

            if ($string_type_token[0] === '<') {
                $opens_int_mask[] = $i > 0 && self::isIntMaskKeyword($type_tokens[$i - 1][0]);
            } elseif ($string_type_token[0] === '>') {
                array_pop($opens_int_mask);
            }

            if (in_array(
                $string_type_token[0],
                [
                    '<', '>', '|', '?', ',', '{', '}', ':', '::', '[', ']', '(', ')', '&', '=', '...', 'as', 'is',
                    'is not', 'covariant', 'contravariant',
                ],
                true,
            ) || (($string_type_token[0] === 'of' || $string_type_token[0] === 'super')
                && self::isTemplateBoundOf($type_tokens, $i))
            ) {
                continue;
            }

            if ($string_type_token[0] === '') {
                throw new TypeParseTreeException('Type is empty.');
            }

            if ($string_type_token[0][0] === '\\'
                && strlen($string_type_token[0]) === 1
            ) {
                throw new TypeParseTreeException("Backslash \"\\\" has to be part of class name.");
            }

            $first_byte = $string_type_token[0][0];
            if ($first_byte === '"' || $first_byte === '\''
                || ($first_byte >= '0' && $first_byte <= '9')
            ) {
                continue;
            }

            if ($first_byte === '-' && is_numeric($string_type_token[0])) {
                continue;
            }

            // a key of a shape, optional or not
            if (isset($type_tokens[$i + 1])
                && $i > 0
                && ($type_tokens[$i - 1][0] === '{' || $type_tokens[$i - 1][0] === ',')
                && ($type_tokens[$i + 1][0] === ':'
                    || ($type_tokens[$i + 1][0] === '?'
                        && isset($type_tokens[$i + 2])
                        && $type_tokens[$i + 2][0] === ':'))
            ) {
                continue;
            }

            if ($i > 0 && $type_tokens[$i - 1][0] === '::') {
                continue;
            }

            if (strpos($string_type_token[0], '$')) {
                $string_type_token[0] = (string) preg_replace('/(.+)\$.*/', '$1', $string_type_token[0]);
            }

            $fixed_token = !isset($type_tokens[$i + 1]) || $type_tokens[$i + 1][0] !== '('
                ? self::fixScalarTerms($string_type_token[0])
                : $string_type_token[0];

            // A write copies the memoized token and the list holding it.
            if ($fixed_token !== $type_tokens[$i][0]) {
                $type_tokens[$i][0] = $fixed_token;
            }

            if ($fixed_token !== $string_type_token[0]) {
                $string_type_token[0] = $fixed_token;
            }

            if ($string_type_token[0] === 'self' && $self_fqcln) {
                $type_tokens[$i][0] = $self_fqcln;
                continue;
            }

            if ($string_type_token[0] === 'parent' && $parent_fqcln) {
                $type_tokens[$i][0] = $parent_fqcln;
                continue;
            }

            if (isset(self::PSALM_RESERVED_WORDS[$string_type_token[0]])) {
                continue;
            }

            if (isset($template_type_map[$string_type_token[0]])) {
                continue;
            }

            // the `_` purity of a closure type (`Closure[_](): int`) is not a class name
            if ($string_type_token[0] === PurityWildcard::NAME
                && $i > 0
                && $type_tokens[$i - 1][0] === '['
            ) {
                continue;
            }

            // the `*` type argument (`Pair<int, *>`) is not a class name
            if ($string_type_token[0] === StarProjection::NAME) {
                continue;
            }

            if ($i > 1
                && ($type_tokens[$i - 2][0] === 'class-string-map')
                && ($type_tokens[$i - 1][0] === '<')
            ) {
                $template_type_map[$string_type_token[0]] = true;
                continue;
            }

            if ($string_type_token[0][0] === '$' || $string_type_token[0][0] === ' ') {
                continue;
            }

            if (isset($type_tokens[$i + 1]) && $type_tokens[$i + 1][0] === '(') {
                continue;
            }

            // `Closure[purity]` and `Closure<T>(...)`, like `Closure(...)`, are the built-in type
            if (($string_type_token[0] === 'Closure' || $string_type_token[0] === '\\Closure')
                && isset($type_tokens[$i + 2])
                && ($type_tokens[$i + 1][0] === '<'
                    || ($type_tokens[$i + 1][0] === '[' && $type_tokens[$i + 2][0] !== ']'))
            ) {
                continue;
            }

            if ($allow_assertions && $string_type_token[0] === 'falsy') {
                $type_tokens[$i][0] = 'false-y';
                continue;
            }

            if ($string_type_token[0] === 'func_num_args()'
                || $string_type_token[0] === 'PHP_MAJOR_VERSION'
                || $string_type_token[0] === 'PHP_VERSION_ID'
            ) {
                continue;
            }

            // a constant of an `int-mask` imported with `use const` is the imported one, as if written fully
            // qualified (no fallback to a global constant); `Foo::BAR` class constants are left alone
            if (end($opens_int_mask) === true
                && isset($aliases->constants[$string_type_token[0]])
                && self::isBareConstantName($type_tokens, $i)
            ) {
                $type_tokens[$i][0] = $aliases->constants[$string_type_token[0]];
                $type_tokens[$i][2] = '\\' . $aliases->constants[$string_type_token[0]];
                continue;
            }

            $type_tokens[$i][2] = $string_type_token[0];

            if (isset($type_aliases[$string_type_token[0]])) {
                [$replacement_tokens, $callable_binders] = self::getAliasTokens(
                    $type_tokens,
                    $i,
                    $type_aliases[$string_type_token[0]],
                    $callable_binders,
                );

                if ($replacement_tokens !== null) {
                    $diff = count($replacement_tokens) - 1;

                    array_splice($type_tokens, $i, 1, $replacement_tokens);

                    $i += $diff;
                    $l += $diff;
                }
            } else {
                $type_tokens[$i][0] = Type::getFQCLNFromString(
                    $string_type_token[0],
                    $aliases,
                );
            }
        }

        /** @var list<array{0: string, 1: int, 2?: string}> */
        return $type_tokens;
    }

    /**
     * The tokens the inline type alias at `$i` stands for, in brackets that give the name of the alias: its type is
     * written where the alias is defined. Null for another alias, or where the name is a template of a callable type.
     *
     * The tokens before `$i` stay as they are from here on, so the `<` that open the templates of a callable type
     * (`Closure<T>(T): T`) are searched for once: `$callable_binders` is how far, and those found.
     *
     * @param array<int, array{0: string, 1: int, 2?: string}> $type_tokens
     * @param array{int, list<int>} $callable_binders
     * @return array{list<array{0: string, 1: int, 2?: string}>|null, array{int, list<int>}}
     * @psalm-pure
     */
    private static function getAliasTokens(
        array $type_tokens,
        int $i,
        TypeAlias $type_alias,
        array $callable_binders,
    ): array {
        if (!$type_alias instanceof InlineTypeAlias) {
            return [null, $callable_binders];
        }

        [$next, $binders] = $callable_binders;

        for (; $next < $i; ++$next) {
            if ($type_tokens[$next][0] === '<' && self::endsCallableKeyword($type_tokens, $next - 1)) {
                $binders[] = $next;
            }
        }

        $name = $type_tokens[$i][0];

        if ($binders !== [] && self::isCallableTemplateName($type_tokens, $i, $name, $binders)) {
            return [null, [$next, $binders]];
        }

        $replacement_tokens = $type_alias->replacement_tokens;
        array_unshift($replacement_tokens, ['(', $i, $name]);
        $replacement_tokens[] = [')', $i];

        return [$replacement_tokens, [$next, $binders]];
    }

    /**
     * Whether the name at `$i` is a template that a callable type it is in declares, as `T` in `Closure<T>(T): T`,
     * or the declaration itself: an alias of the name doesn't apply there. A template is in scope after its
     * declaration, so its own bound and default may use the alias.
     *
     * @param array<int, array{0: string, 1: int, 2?: string}> $type_tokens
     * @param non-empty-list<int> $callable_binders the `<` before `$i` that open the templates of a callable type
     * @psalm-pure
     */
    private static function isCallableTemplateName(
        array $type_tokens,
        int $i,
        string $name,
        array $callable_binders,
    ): bool {
        foreach ($callable_binders as $binder) {
            $scope = self::getCallableTemplateScope($type_tokens, $binder, $name);

            if ($scope !== null && ($i === $scope[0] || ($i > $scope[1] && $i < $scope[2]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the token at `$j` ends a callable keyword with its purity, as `Closure`, `pure-callable` or
     * `Closure[pure]`
     *
     * @param array<int, array{0: string, 1: int, 2?: string}> $type_tokens
     * @psalm-pure
     */
    private static function endsCallableKeyword(array $type_tokens, int $j): bool
    {
        if ($type_tokens[$j][0] === ']') {
            for ($depth = 0; $j >= 0; $j--) {
                if ($type_tokens[$j][0] === ']') {
                    $depth++;
                } elseif ($type_tokens[$j][0] === '[' && --$depth === 0) {
                    break;
                }
            }

            $j--;
        }

        return $j >= 0 && isset(ParseTreeCreator::CALLABLE_KEYWORDS[$type_tokens[$j][0]]);
    }

    /**
     * Where the template `$name` that the callable type of the template list opening at `$binder` declares is: the
     * offset of its declaration, of the end of the declaration (its bound and default are out of its scope), and of
     * the end of its scope, after the return type. Null if the callable declares no such template.
     *
     * @param array<int, array{0: string, 1: int, 2?: string}> $type_tokens
     * @return array{int, int, int}|null
     * @psalm-pure
     */
    private static function getCallableTemplateScope(array $type_tokens, int $binder, string $name): ?array
    {
        $declaration = null;
        $declaration_end = null;
        $expects_name = true;
        $depth = 0;
        $l = count($type_tokens);

        // the declarations, `<T of Bound = Default, ...>`
        for ($j = $binder + 1; $j < $l; $j++) {
            $token = $type_tokens[$j][0];

            if ($token === ' ') {
                continue;
            }

            if ($depth === 0 && ($token === '>' || $token === ',')) {
                if ($declaration !== null) {
                    $declaration_end ??= $j;
                }

                if ($token === '>') {
                    break;
                }

                $expects_name = true;

                continue;
            }

            if ($expects_name) {
                if ($token === $name && $declaration === null) {
                    $declaration = $j;
                }

                $expects_name = false;
            }

            if ($token === '<' || $token === '(' || $token === '[' || $token === '{') {
                $depth++;
            } elseif ($token === '>' || $token === ')' || $token === ']' || $token === '}') {
                $depth--;
            }
        }

        if ($declaration === null || $declaration_end === null || ($type_tokens[$j + 1][0] ?? null) !== '(') {
            return null;
        }

        // the parameters, then the return type up to what closes the type the callable is in
        $in_return_type = false;

        for ($j++; $j < $l; $j++) {
            $token = $type_tokens[$j][0];

            if ($token === '<' || $token === '(' || $token === '[' || $token === '{') {
                $depth++;
            } elseif ($token === '>' || $token === ')' || $token === ']' || $token === '}') {
                $depth--;

                if ($depth < 0) {
                    return [$declaration, $declaration_end, $j];
                }

                if ($depth === 0 && !$in_return_type && $token === ')') {
                    if (($type_tokens[$j + 1][0] ?? null) !== ':') {
                        return [$declaration, $declaration_end, $j + 1];
                    }

                    $in_return_type = true;
                }
            } elseif ($depth === 0
                && $in_return_type
                // the return type ends before a union or an intersection with it, as ParseTreeCreator reads it
                && ($token === ',' || $token === '|' || $token === '&')
            ) {
                return [$declaration, $declaration_end, $j];
            }
        }

        return [$declaration, $declaration_end, $l];
    }

    /**
     * Whether the token at `$i` is the `of` of a template bound (`<T of Foo`, `, T of Foo`), or the `super` of the
     * bound of a template of a callable type (`callable<T super Foo>`, which follows a name or a closing bracket,
     * where no type can start), where ParseTreeCreator reads it as a keyword; elsewhere it is a class name
     *
     * @param array<int, array{0: string, 1: int, 2?: string}> $type_tokens
     * @psalm-pure
     */
    private static function isTemplateBoundOf(array $type_tokens, int $i): bool
    {
        if ($type_tokens[$i][0] === 'super') {
            return $i > 0
                && isset($type_tokens[$i + 1])
                && preg_match('/^[a-zA-Z0-9_\\\\>)}\]]/', $type_tokens[$i - 1][0]) === 1;
        }

        return $type_tokens[$i][0] === 'of'
            && $i > 1
            && ($type_tokens[$i - 2][0] === '<' || $type_tokens[$i - 2][0] === ',')
            && preg_match('/^[a-zA-Z_\\\\]/', $type_tokens[$i - 1][0]) === 1;
    }

    /**
     * @psalm-pure
     */
    private static function isIntMaskKeyword(string $token): bool
    {
        return $token === 'int-mask' || $token === 'int-mask-of';
    }

    /**
     * Whether the token at `$i` stands on its own, rather than being the class or the constant name of `Foo::BAR`
     *
     * @param array<int, array{0: string, 1: int, 2?: string}> $type_tokens
     * @psalm-pure
     */
    private static function isBareConstantName(array $type_tokens, int $i): bool
    {
        return ($type_tokens[$i + 1][0] ?? null) !== '::'
            && ($i === 0 || $type_tokens[$i - 1][0] !== '::');
    }

    /**
     * Whether one of `$operators` appears in `$type_string` outside brackets and quoted strings, such as the `|` of
     * `A|B` but not of `array<A|B>` or `array{'a|b': int}`
     *
     * @psalm-pure
     */
    public static function hasTopLevelOperator(string $type_string, string $operators): bool
    {
        $depth = 0;

        for ($i = 0, $length = strlen($type_string); $i < $length; $i++) {
            $char = $type_string[$i];

            switch ($char) {
                case '\'':
                case '"':
                    for ($i++; $i < $length && $type_string[$i] !== $char; $i++) {
                        if ($type_string[$i] === '\\') {
                            $i++;
                        }
                    }
                    break;
                case '(':
                case '<':
                case '{':
                case '[':
                    $depth++;
                    break;
                case ')':
                case '>':
                case '}':
                case ']':
                    $depth--;
                    break;
                default:
                    if ($depth === 0 && str_contains($operators, $char)) {
                        return true;
                    }
            }
        }

        return false;
    }

    /**
     * @psalm-external-mutation-free
     */
    public static function clearCache(): void
    {
        self::$memoized_tokens = [];
    }
}
