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
use function array_splice;
use function count;
use function end;
use function in_array;
use function is_numeric;
use function min;
use function preg_match;
use function preg_replace;
use function str_contains;
use function str_ends_with;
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
    /**
     * Stands for a local type alias with templates until its arguments are known (see expandGenericTypeAliases())
     */
    private const GENERIC_TYPE_ALIAS_MARKER = "\0psalm-generic-type-alias\0";

    private const SINGLE_BYTE_DELIMITERS = ' <>|?,{}[]()&=';
    private const NAME_DELIMITERS = self::SINGLE_BYTE_DELIMITERS . ":.\"'";

    /**
     * The tokens of `(false|0|0.0|''|'0'|null|array{})`, the values `empty()` is true for
     */
    private const FALSY_TOKENS = [
        '(', 'false', '|', '0', '|', '0.0', '|', "''", '|', "'0'", '|', 'null', '|', 'array', '{', '}', ')',
    ];

    /**
     * @var array<string, bool|int>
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
        ...Capabilities::NAMES,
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
        if ($ignore_space && isset(self::$memoized_tokens[$string_type])) {
            return self::$memoized_tokens[$string_type];
        }

        $tokens = [];
        // the index of the last token, if it is a name or a number that the next characters continue
        $open_name = null;
        $was_space = false;
        $length = strlen($string_type);

        for ($i = 0; $i < $length; ++$i) {
            $char = $string_type[$i];

            if ($char === ' ' && $ignore_space) {
                $was_space = true;
                continue;
            }

            if ($was_space) {
                $was_space = false;
                $last = count($tokens) - 1;

                if ($char === '$' || substr($string_type, $i, 4) === '...$') {
                    if ($char === '.' || self::isParameterName($string_type, $i)) {
                        $tokens[] = [' ', $i - 1];
                    }

                    $open_name = null;
                } elseif ($last >= 0 && ($keyword = self::readKeyword($string_type, $i)) !== null) {
                    $tokens[] = [$keyword[0], $i];
                    // a keyword follows a type: right after a keyword the word is a name, `T is super ? A : B`
                    $i = $keyword[1] + strspn($string_type, ' ', $keyword[1] + 1);
                    $open_name = null;

                    if ($i + 1 === $length || self::isParameterName($string_type, $i + 1)) {
                        throw new TypeParseTreeException('Missing type after ' . $keyword[0]);
                    }

                    continue;
                } elseif ($last >= 0
                    && (in_array($tokens[$last][0], ['covariant', 'contravariant'], true)
                        || self::isInvariantKeyword($tokens, $last))
                ) {
                    $open_name = null;
                } elseif ($open_name !== null) {
                    self::assertNoSpaceInName($tokens, $char);
                }
            }

            if ($char === '"' || $char === '\'') {
                // an escape sequence stays as written, it is read when the literal is parsed
                $literal = substr($string_type, $i, self::findClosingQuote($string_type, $i) - $i + 1);
                $tokens[] = [$literal, $i];
                $i += strlen($literal) - 1;
                $open_name = null;
                continue;
            }

            if ($char === '('
                && $open_name !== null
                && $tokens[$open_name][0] === 'func_num_args'
                && ($string_type[$i + 1] ?? null) === ')'
            ) {
                $tokens[$open_name][0] = 'func_num_args()';
                ++$i;
                continue;
            }

            if ($char === ':' || str_contains(self::SINGLE_BYTE_DELIMITERS, $char)) {
                $token = $char === ':' && ($string_type[$i + 1] ?? null) === ':' ? '::' : $char;
                $tokens[] = [$token, $i];
                $i += strlen($token) - 1;
                $open_name = null;
                continue;
            }

            if ($char === '.'
                && !self::isDecimalPoint($string_type, $i, $open_name !== null ? $tokens[$open_name][0] : '')
            ) {
                if (substr($string_type, $i, 3) !== '...') {
                    throw new TypeParseTreeException('Unexpected token ' . $char);
                }

                $tokens[] = ['...', $i];
                $i += 2;
                $open_name = null;
                continue;
            }

            $name = $char . substr($string_type, $i + 1, strcspn($string_type, self::NAME_DELIMITERS, $i + 1));

            if ($open_name !== null) {
                $tokens[$open_name][0] .= $name;
            } else {
                $open_name = count($tokens);
                $tokens[] = [$name, $i];
            }

            $i += strlen($name) - 1;
        }

        if ($tokens === []) {
            $tokens = [['', 0]];
        }

        if ($ignore_space) {
            self::$memoized_tokens[$string_type] = $tokens;
        }

        return $tokens;
    }

    /**
     * Whether a parameter name starts at $i. `$this` is a type (equivalent to `static`), not a parameter name.
     *
     * @psalm-pure
     */
    private static function isParameterName(string $string_type, int $i): bool
    {
        return preg_match('/\G\$(?!this(?![a-zA-Z0-9_\x7f-\xff]))/', $string_type, $matches, 0, $i) === 1;
    }

    /**
     * Whether the `.` at $i is the point of `1.5`, of a name like `v1.2`, or of the float literals `1.` and `.5`,
     * after the characters $name of the same token
     *
     * @psalm-pure
     */
    private static function isDecimalPoint(string $string_type, int $i, string $name): bool
    {
        $next_char = $string_type[$i + 1] ?? '';

        if (is_numeric($next_char) && preg_match('/^[+-]?$/D', $name) === 1) {
            return true;
        }

        return $i > 0
            && is_numeric($string_type[$i - 1])
            && (is_numeric($next_char)
                || ($next_char !== '.' && preg_match('/^[+-]?[0-9][0-9_]*$/D', $name) === 1));
    }

    /**
     * The offset of the quote that closes the literal opened at $i, or of the last character if none does
     *
     * @psalm-pure
     */
    public static function findClosingQuote(string $string_type, int $i): int
    {
        $last = strlen($string_type) - 1;
        $end_characters = $string_type[$i] . '\\';

        for (++$i; $i < $last; $i += 2) {
            $i += strcspn($string_type, $end_characters, $i);

            if ($i >= $last || $string_type[$i] !== '\\') {
                break;
            }
        }

        return min($i, $last);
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
     * Reads the `as`, `is`, `is not`, `of` or `super` keyword starting at $i, if there is one followed by a space
     *
     * @return array{string, int}|null the keyword, and the offset of its last character
     * @psalm-pure
     */
    private static function readKeyword(string $string_type, int $i): ?array
    {
        // `super` bounds a template of a callable type: `callable<T super int>(T): T`
        if (preg_match('/\G(?:is +not|is|as|of|super)(?= )/', $string_type, $matches, 0, $i) !== 1) {
            return null;
        }

        return [
            str_ends_with($matches[0], 'not') ? 'is not' : $matches[0],
            $i + strlen($matches[0]) - 1,
        ];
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
            default => $analysis_php_version_id !== null ? $type_string : match ($type_string) {
                'boolean' => 'bool',
                'integer' => 'int',
                'double', 'real' => 'float',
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
     * Whether the token at `$i` is a key of a shape, optional or not, as the `a` of `array{a?: int}`
     *
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    public static function isShapeKey(array $type_tokens, int $i): bool
    {
        // a space comes before a key like `$a`
        $before = ($type_tokens[$i - 1][0] ?? null) === ' ' ? $i - 2 : $i - 1;
        $after = ($type_tokens[$i + 1][0] ?? null) === '?' ? $i + 2 : $i + 1;

        return in_array($type_tokens[$before][0] ?? null, ['{', ','], true)
            && ($type_tokens[$after][0] ?? null) === ':';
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
        $generic_type_aliases = [];
        // `parent` is not a class name. Leave it unqualified when the parent
        // is unknown so TypeExpander can resolve it; qualifying it yields `App\parent`.
        $parent_token = $parent_fqcln ?: 'parent';

        for ($i = 0, $l = count($type_tokens); $i < $l; ++$i) {
            $token = $type_tokens[$i][0];
            $previous_token = $type_tokens[$i - 1][0] ?? null;
            $next_token = $type_tokens[$i + 1][0] ?? null;

            if ($token === '<') {
                $opens_int_mask[] = $previous_token === 'int-mask' || $previous_token === 'int-mask-of';
            } elseif ($token === '>') {
                array_pop($opens_int_mask);
            }

            if (in_array(
                $token,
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

            if ($token === '') {
                throw new TypeParseTreeException('Type is empty.');
            }

            if ($token === '\\') {
                throw new TypeParseTreeException("Backslash \"\\\" has to be part of class name.");
            }

            $first_byte = $token[0];
            if ($first_byte === '"' || $first_byte === '\''
                || ($first_byte >= '0' && $first_byte <= '9')
            ) {
                continue;
            }

            if (($first_byte === '-' || $first_byte === '+' || $first_byte === '.')
                && preg_match('/^[+-]?\.?[0-9]/', $token) === 1
            ) {
                continue;
            }

            if ($previous_token === '::' || self::isShapeKey($type_tokens, $i)) {
                continue;
            }

            if (strpos($token, '$') > 0) {
                $token = (string) preg_replace('/(.+)\$.*/', '$1', $token);
            }

            if ($next_token !== '(') {
                $token = self::fixScalarTerms($token);
            }

            // A write copies the memoized token and the list holding it.
            if ($token !== $type_tokens[$i][0]) {
                $type_tokens[$i][0] = $token;
            }

            if ($token === 'self' && $self_fqcln) {
                $type_tokens[$i][0] = $self_fqcln;
                continue;
            }

            if ($token === 'parent') {
                $type_tokens[$i][0] = $parent_token;
                continue;
            }

            if (isset(self::PSALM_RESERVED_WORDS[$token]) || isset($template_type_map[$token])) {
                continue;
            }

            if ($previous_token === '<' && ($type_tokens[$i - 2][0] ?? null) === 'class-string-map') {
                $template_type_map[$token] = true;
                continue;
            }

            // these are not class names either
            if ($next_token === '('
                || str_starts_with($token, '$')
                || $token === ' '
                // the purity of a closure type (`Closure[_](): int`)
                || ($token === PurityWildcard::NAME && $previous_token === '[')
                // the type argument of `Pair<int, *>`
                || $token === StarProjection::NAME
                // `Closure[purity]` and `Closure<T>(...)`, like `Closure(...)`, are the built-in type
                || self::isBuiltinClosure($type_tokens, $i)
                || in_array($token, ['func_num_args()', 'PHP_MAJOR_VERSION', 'PHP_VERSION_ID'], true)
            ) {
                continue;
            }

            // the constant imported with `use const`, unless the name is the class of `Foo::BAR`
            $imported_constant = $next_token !== '::' ? $aliases->constants[$token] ?? null : null;

            // in an `int-mask`, it is as if written fully qualified (no fallback to a global constant)
            if ($imported_constant !== null && end($opens_int_mask) === true) {
                $type_tokens[$i][0] = $imported_constant;
                $type_tokens[$i][2] = '\\' . $imported_constant;
                continue;
            }

            $type_tokens[$i][2] = $token;

            // elsewhere the name is the imported constant only if no class has it, known once every file is scanned
            if ($imported_constant !== null && !isset($aliases->uses[strtolower($token)])) {
                $type_tokens[$i][3] = $imported_constant;
            }

            if (isset($type_aliases[$token])) {
                $type_alias = $type_aliases[$token];

                if ($type_alias instanceof InlineTypeAlias && $type_alias->template_params !== []) {
                    // its arguments are qualified first, then put in its type (see expandGenericTypeAliases())
                    $type_tokens[$i][0] = self::GENERIC_TYPE_ALIAS_MARKER . $token;
                    $generic_type_aliases[$token] = $type_alias;
                } elseif ($type_alias instanceof InlineTypeAlias) {
                    $offset = $type_tokens[$i][1];
                    // the brackets give the name of the alias, whose type is written where the alias is defined
                    $replacement_tokens = [['(', $offset, $token], ...$type_alias->replacement_tokens, [')', $offset]];

                    $diff = count($replacement_tokens) - 1;

                    array_splice($type_tokens, $i, 1, $replacement_tokens);

                    $i += $diff;
                    $l += $diff;
                }
            } else {
                $type_tokens[$i][0] = Type::getFQCLNFromString(
                    $token,
                    $aliases,
                );
            }
        }

        if ($generic_type_aliases !== []) {
            $type_tokens = self::expandGenericTypeAliases($type_tokens, $generic_type_aliases);
        }

        /** @var list<array{0: string, 1: int, 2?: string, 3?: string}> */
        return $type_tokens;
    }

    /**
     * Puts the type of each local `@psalm-type Name<T> = ...` in place of `Name<arg>`, with the arguments in place of
     * its templates, and the bounds of those it isn't given. The last one first, as its arguments may use another.
     *
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @param array<string, InlineTypeAlias> $generic_type_aliases
     * @return array<int, array{0: string, 1: int, 2?: string, 3?: string}>
     * @throws TypeParseTreeException
     * @psalm-pure
     */
    private static function expandGenericTypeAliases(array $type_tokens, array $generic_type_aliases): array
    {
        $marker_length = strlen(self::GENERIC_TYPE_ALIAS_MARKER);

        for ($i = count($type_tokens) - 1; $i >= 0; $i--) {
            if (!str_starts_with($type_tokens[$i][0], self::GENERIC_TYPE_ALIAS_MARKER)) {
                continue;
            }

            $name = substr($type_tokens[$i][0], $marker_length);
            $type_alias = $generic_type_aliases[$name];
            $offset = $type_tokens[$i][1];
            $arguments = [];
            $end = $i;

            if (($type_tokens[$i + 1][0] ?? null) === '<') {
                $depth = 0;
                $argument = [];
                $l = count($type_tokens);

                for ($end = $i + 1; $end < $l; $end++) {
                    $token = $type_tokens[$end][0];

                    if ($token === '<' || $token === '{' || $token === '(' || $token === '[') {
                        $depth++;
                    } elseif ($token === '>' || $token === '}' || $token === ')' || $token === ']') {
                        $depth--;
                    }

                    if ($depth === 0 || ($depth === 1 && $token === ',')) {
                        $arguments[] = $argument;
                        $argument = [];
                    } elseif ($end > $i + 1) {
                        $argument[] = $type_tokens[$end];
                    }

                    if ($depth === 0) {
                        break;
                    }
                }

                if ($depth !== 0) {
                    throw new TypeParseTreeException(
                        'The template arguments of type alias ' . $name . ' are not closed',
                    );
                }
            }

            if (count($arguments) > count($type_alias->template_params) || in_array([], $arguments, true)) {
                throw new TypeParseTreeException(
                    'Type alias ' . $name . ' takes ' . count($type_alias->template_params) . ' template argument'
                    . (count($type_alias->template_params) === 1 ? '' : 's'),
                );
            }

            $template_types = [];
            $k = 0;

            // a bound may use the templates before it
            foreach ($type_alias->template_params as $template_param => $bound_tokens) {
                $template_types[$template_param] = $arguments[$k++]
                    ?? ($bound_tokens !== []
                        ? self::replaceTemplateTokens($bound_tokens, $template_types, $offset)
                        : [['mixed', $offset]]);
            }

            // the brackets give the name of the alias, whose type is written where the alias is defined
            $replacement_tokens = [
                ['(', $offset, $name],
                ...self::replaceTemplateTokens($type_alias->replacement_tokens, $template_types, $offset),
                [')', $offset],
            ];

            array_splice($type_tokens, $i, $end - $i + 1, $replacement_tokens);
        }

        return $type_tokens;
    }

    /**
     * The tokens with the tokens of the type of each template in place of its name
     *
     * @param list<array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @param array<string, array<int, array{0: string, 1: int, 2?: string, 3?: string}>> $template_types
     * @return list<array{0: string, 1: int, 2?: string, 3?: string}>
     * @psalm-pure
     */
    private static function replaceTemplateTokens(array $type_tokens, array $template_types, int $offset): array
    {
        $replaced_tokens = [];

        foreach ($type_tokens as $i => $type_token) {
            if (isset($template_types[$type_token[0]])
                && ($type_tokens[$i - 1][0] ?? null) !== '::'
                && !self::isShapeKey($type_tokens, $i)
            ) {
                $replaced_tokens = [
                    ...$replaced_tokens,
                    ['(', $offset],
                    ...$template_types[$type_token[0]],
                    [')', $offset],
                ];
            } else {
                $replaced_tokens[] = $type_token;
            }
        }

        return $replaced_tokens;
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
                ? self::findTemplateHeaderEnd($type_tokens, $i + 1) !== null
                : $type_tokens[$i + 1][0] === '[' && $type_tokens[$i + 2][0] !== ']');
    }

    /**
     * The `>` that ends the templates of a callable type starting at the `<` at `$i`, if followed by `(`:
     * `Closure<T>(T): T` is the built-in type, while `Closure<int>` may be a class of the namespace
     *
     * @param array<int, array{0: string, 1: int, 2?: string, 3?: string}> $type_tokens
     * @psalm-pure
     */
    public static function findTemplateHeaderEnd(array $type_tokens, int $i): ?int
    {
        $depth = 0;

        for ($count = count($type_tokens); $i < $count; ++$i) {
            $token = $type_tokens[$i][0];

            if ($token === '<' || $token === '(' || $token === '{' || $token === '[') {
                ++$depth;
            } elseif (($token === '>' || $token === ')' || $token === '}' || $token === ']') && --$depth === 0) {
                return $token === '>' && ($type_tokens[$i + 1][0] ?? null) === '(' ? $i : null;
            }
        }

        return null;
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
     * The offset of the first of `$operators` in `$type_string` outside brackets and quoted strings, such as the `|` of
     * `A|B` but not of `array<A|B>` or `array{'a|b': int}`
     *
     * @psalm-pure
     */
    public static function findTopLevelOperator(string $type_string, string $operators): ?int
    {
        $depth = 0;

        for ($i = 0, $length = strlen($type_string); $i < $length; $i++) {
            $char = $type_string[$i];

            switch ($char) {
                case '\'':
                case '"':
                    $i = self::findClosingQuote($type_string, $i);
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
                        return $i;
                    }
            }
        }

        return null;
    }

    /**
     * @psalm-pure
     */
    public static function hasTopLevelOperator(string $type_string, string $operators): bool
    {
        return self::findTopLevelOperator($type_string, $operators) !== null;
    }

    /**
     * @psalm-external-mutation-free
     */
    public static function clearCache(): void
    {
        self::$memoized_tokens = [];
    }
}
