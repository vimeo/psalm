<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Aliases;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Type\TypeAlias\InlineTypeAlias;
use Psalm\Storage\Capabilities;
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
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function strspn;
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
     * The tokens of `(false|0|0.0|''|'0'|null|array{})`, the values `empty()` is true for
     */
    private const FALSY_TOKENS = [
        '(', 'false', '|', '0', '|', '0.0', '|', "''", '|', "'0'", '|', 'null', '|', 'array', '{', '}', ')',
    ];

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
                // a keyword follows a type: right after a keyword the word is a name, `T is super ? A : B`
                && $type_tokens[$rtc][0] !== ''
                && (in_array(implode('', array_slice($chars, $i, 3)), ['as ', 'is ', 'of '], true)
                    || ($char === 's' && substr($string_type, $i, 6) === 'super '))
            ) {
                [$keyword, $keyword_end] = self::readKeyword($string_type, $i);
                $type_tokens[++$rtc] = [$keyword, $i - 1];
                $type_tokens[++$rtc] = ['', $i = $keyword_end];
                $was_char = false;
                continue;
            } elseif ($was_space
                && (in_array($type_tokens[$rtc][0], ['covariant', 'contravariant'], true)
                    || self::isInvariantKeyword($type_tokens, $rtc))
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
                // the point of `1.5`, or of a name like `v1.2`, or of the float literals `1.` and `.5`
                $next_char = $chars[$i + 1] ?? '';
                $is_next_digit = is_numeric($next_char);
                $token = $type_tokens[$rtc][0];

                if ((is_numeric($chars[$i - 1] ?? '')
                        && ($is_next_digit
                            || ($next_char !== '.' && preg_match('/^[+-]?[0-9][0-9_]*$/D', $token) === 1)))
                    || ($is_next_digit && preg_match('/^[+-]?$/D', $token) === 1)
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

        if (!preg_match('/(?:[a-zA-Z0-9_\x7f-\xff\\\\]|[0-9]\.)$/', $token)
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
            'int', 'float', 'string', 'bool',
            'callable', 'array',
            'true', 'false', 'null' => $type_string_lc,
            // a class name in the PHP versions before the type
            'void', 'iterable', 'object', 'mixed' => $analysis_php_version_id !== null
                && $analysis_php_version_id < ClassLikeAnalyzer::RESERVED_CLASS_NAMES[$type_string_lc]
                ? $type_string
                : $type_string_lc,
            default => match ($type_string) {
                'boolean' => $analysis_php_version_id !== null ? $type_string : 'bool',
                'integer' => $analysis_php_version_id !== null ? $type_string : 'int',
                'double', 'real' => $analysis_php_version_id !== null ? $type_string : 'float',
                default => $type_string,
            },
        };
    }

    /**
     * Replaces each `empty` or `falsy` of an assertion with the values `empty()` is true for, instead of `never`
     *
     * @param list<array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @return list<array{0: string, 1: int, 2?: string, 3?: string}>
     * @psalm-pure
     */
    private static function replaceFalsyKeywords(array $type_tokens): array
    {
        $replaced_tokens = [];

        foreach ($type_tokens as $i => $type_token) {
            if (($type_token[0] === 'empty' || $type_token[0] === 'falsy')
                && !self::isShapeKey($type_tokens, $i)
                && ($i === 0 || $type_tokens[$i - 1][0] !== '::')
            ) {
                foreach (self::FALSY_TOKENS as $falsy_token) {
                    $replaced_tokens[] = [$falsy_token, $type_token[1]];
                }
            } else {
                $replaced_tokens[] = $type_token;
            }
        }

        return $replaced_tokens;
    }

    /**
     * Whether the token at `$i` is the `invariant` keyword before a type argument (`Foo<invariant Bar>`), not a
     * class named `invariant` (`Foo<invariant>`, `Foo<invariant|Bar>`)
     *
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    public static function isInvariantKeyword(array $type_tokens, int $i): bool
    {
        return $type_tokens[$i][0] === 'invariant'
            && in_array($type_tokens[$i - 1][0] ?? '', ['<', ','], true)
            && !in_array(
                $type_tokens[$i + 1][0] ?? '',
                [',', '>', '|', '&', '<', '[', ')', '}', '=', 'of', 'as', 'super', 'covariant', 'contravariant'],
                true,
            );
    }

    /**
     * Whether the token at `$i` is a key of a shape, optional or not
     *
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    public static function isShapeKey(array $type_tokens, int $i): bool
    {
        return isset($type_tokens[$i + 1])
            && $i > 0
            && ($type_tokens[$i - 1][0] === '{' || $type_tokens[$i - 1][0] === ',')
            && ($type_tokens[$i + 1][0] === ':'
                || ($type_tokens[$i + 1][0] === '?'
                    && isset($type_tokens[$i + 2])
                    && $type_tokens[$i + 2][0] === ':'));
    }

    /**
     * @param array<string, mixed>|null       $template_type_map
     * @param array<string, TypeAlias>|null   $type_aliases
     * @return list<array{0: string, 1: int, 2?: string, 3?: string}>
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

        if ($allow_assertions) {
            $type_tokens = self::replaceFalsyKeywords($type_tokens);
        }

        // for each open `<`, whether it starts the arguments of an `int-mask` or `int-mask-of`
        $opens_int_mask = [];
        // `parent` is not a class name. Leave it unqualified when the parent
        // is unknown so TypeExpander can resolve it; qualifying it yields `App\parent`.
        $parent_token = $parent_fqcln ?: 'parent';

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
            ) || self::isTemplateBoundOf($type_tokens, $i)
                || self::isInvariantKeyword($type_tokens, $i)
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

            // literals and the capabilities a set excludes (`!io`) are no names
            if (strspn($string_type_token[0], '"\'!0123456789', 0, 1) === 1
                || (strspn($string_type_token[0], '+-.', 0, 1) === 1
                    && preg_match('/^[+-]?\.?[0-9]/', $string_type_token[0]) === 1)
            ) {
                continue;
            }

            if (self::isShapeKey($type_tokens, $i)) {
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

            if ($string_type_token[0] === 'parent') {
                $type_tokens[$i][0] = $parent_token;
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

            if (str_starts_with($string_type_token[0], '$') || str_starts_with($string_type_token[0], ' ')) {
                continue;
            }

            if (isset($type_tokens[$i + 1]) && $type_tokens[$i + 1][0] === '(') {
                continue;
            }

            // `Closure[purity]` and `Closure<T>(...)`, like `Closure(...)`, are the built-in type
            if (self::isBuiltinClosure($type_tokens, $i)) {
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

            // elsewhere the name is the imported constant only if no class has it, known once every file is scanned
            if (isset($aliases->constants[$string_type_token[0]])
                && !isset($aliases->uses[strtolower($string_type_token[0])])
                && self::isBareConstantName($type_tokens, $i)
            ) {
                $type_tokens[$i][3] = $aliases->constants[$string_type_token[0]];
            }

            if (isset($type_aliases[$string_type_token[0]])) {
                $type_alias = $type_aliases[$string_type_token[0]];

                if ($type_alias instanceof InlineTypeAlias) {
                    $replacement_tokens = $type_alias->replacement_tokens;

                    // the brackets give the name of the alias, whose type is written where the alias is defined
                    array_unshift($replacement_tokens, ['(', $i, $string_type_token[0]]);
                    $replacement_tokens[] = [')', $i];

                    $diff = count($replacement_tokens) - 1;

                    array_splice($type_tokens, $i, 1, $replacement_tokens);

                    $i += $diff;
                    $l += $diff;
                }
            } elseif (!isset(Capabilities::NAMES[$string_type_token[0]])) {
                // a capability is no class name, unless a type alias has its name
                $type_tokens[$i][0] = Type::getFQCLNFromString(
                    $string_type_token[0],
                    $aliases,
                );
            }
        }

        /** @var list<array{0: string, 1: int, 2?: string, 3?: string}> */
        return $type_tokens;
    }

    /**
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    private static function isBuiltinClosure(array $type_tokens, int $i): bool
    {
        return ($type_tokens[$i][0] === 'Closure' || $type_tokens[$i][0] === '\\Closure')
            && isset($type_tokens[$i + 2])
            && ($type_tokens[$i + 1][0] === '<'
                ? self::isFollowedByParameters($type_tokens, $i + 1)
                : $type_tokens[$i + 1][0] === '[' && $type_tokens[$i + 2][0] !== ']');
    }

    /**
     * Whether the brackets opening at `$i` are followed by `(`: `Closure<T>(T): T` is the built-in type, while
     * `Closure<int>` may be a class of the namespace
     *
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    private static function isFollowedByParameters(array $type_tokens, int $i): bool
    {
        $depth = 0;

        for ($count = count($type_tokens); $i < $count; ++$i) {
            $token = $type_tokens[$i][0];

            if ($token === '<' || $token === '(' || $token === '{' || $token === '[') {
                ++$depth;
            } elseif (($token === '>' || $token === ')' || $token === '}' || $token === ']') && --$depth === 0) {
                return ($type_tokens[$i + 1][0] ?? null) === '(';
            }
        }

        return false;
    }

    /**
     * Whether the token at `$i` is the `of` of a template bound (`<T of Foo`, `, T of Foo`), or the `super` of the
     * bound of a template of a callable type (`callable<T super Foo>`, which follows a type, where no type can
     * start), where ParseTreeCreator reads it as a keyword; elsewhere it is a class name
     *
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    private static function isTemplateBoundOf(array $type_tokens, int $i): bool
    {
        if ($type_tokens[$i][0] === 'super') {
            return isset($type_tokens[$i + 1]) && self::followsType($type_tokens, $i);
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
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    private static function isBareConstantName(array $type_tokens, int $i): bool
    {
        return ($type_tokens[$i + 1][0] ?? null) !== '::'
            && ($i === 0 || $type_tokens[$i - 1][0] !== '::');
    }

    /**
     * Whether the token at `$i` follows a type, a name or a closing bracket, where a keyword like `super` can stand.
     * A keyword is no type, while a class named like one has the name as written: `T of super` bounds `T` by the
     * class `super`.
     *
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    public static function followsType(array $type_tokens, int $i): bool
    {
        $previous = $type_tokens[$i - 1] ?? null;

        return $previous !== null
            && preg_match('/^[a-zA-Z0-9_\\\\>)}\]]/', $previous[0]) === 1
            && (isset($previous[2]) || !in_array($previous[0], ['as', 'is', 'is not', 'of', 'super'], true));
    }

    /**
     * Whether `$name` has a hyphen that no class name can have: only the `OCI-*` classes of oci8 are hyphenated
     *
     * @psalm-pure
     */
    public static function hasInvalidHyphen(string $name): bool
    {
        return str_contains($name, '-') && !str_starts_with($name, 'OCI-');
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
