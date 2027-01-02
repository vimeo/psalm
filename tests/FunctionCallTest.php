<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;

use const DIRECTORY_SEPARATOR;

final class FunctionCallTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        $month_names = "'April'|'August'|'December'|'February'|'January'|'July'|'June'|'March'|'May'|'November'"
            . "|'October'|'September'";

        return [
            'filterInputDefaultIsNotUsedForAValueOfTheWrongShape' => [
                'code' => '<?php
                    $page = filter_input(INPUT_GET, "page", FILTER_VALIDATE_INT, ["options" => ["default" => 1]]);
                    $both_shapes = filter_input(
                        INPUT_GET,
                        "page",
                        FILTER_VALIDATE_INT,
                        ["options" => ["default" => 1], "flags" => FILTER_REQUIRE_ARRAY | FILTER_REQUIRE_SCALAR],
                    );
                    $server = filter_input(
                        INPUT_SERVER,
                        "page",
                        FILTER_VALIDATE_INT,
                        ["options" => ["default" => 1], "flags" => FILTER_REQUIRE_ARRAY],
                    );
                    $server_or_null = filter_input(
                        INPUT_SERVER,
                        "page",
                        FILTER_VALIDATE_INT,
                        ["options" => ["default" => 1], "flags" => FILTER_REQUIRE_ARRAY | FILTER_NULL_ON_FAILURE],
                    );',
                'assertions' => [
                    '$page===' => 'false|int',
                    '$both_shapes===' => '1|false',
                    '$server===' => '1|false',
                    '$server_or_null===' => '1|null',
                ],
                'ignored_issues' => ['RedundantFlag'],
                'php_version' => '8.0',
            ],
            'filterInputNullOnFailureWithADefaultIsUsedForAValueOfTheWrongShape' => [
                'code' => '<?php
                    $page = filter_input(
                        INPUT_GET,
                        "page",
                        FILTER_VALIDATE_INT,
                        ["options" => ["default" => 1], "flags" => FILTER_NULL_ON_FAILURE],
                    );',
                'assertions' => [
                    '$page===' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'filterVarDefaultIsNotUsedForAValueOfTheWrongShape' => [
                'code' => '<?php
                    /** @return array<string> */
                    function getArray(): array { return ["2"]; }
                    function getString(): string { return "2"; }
                    function getNullable(): ?string { return null; }
                    function getMixed(): mixed { return 2; }
                    /** @return string|array<string> */
                    function getEither() { return "2"; }

                    $from_array = filter_var(getArray(), FILTER_VALIDATE_INT, ["options" => ["default" => 1]]);
                    $from_string = filter_var(getString(), FILTER_VALIDATE_INT, ["options" => ["default" => 1]]);
                    $from_nullable = filter_var(getNullable(), FILTER_VALIDATE_INT, ["options" => ["default" => 1]]);
                    $from_mixed = filter_var(getMixed(), FILTER_VALIDATE_INT, ["options" => ["default" => 1]]);
                    $from_either = filter_var(getEither(), FILTER_VALIDATE_INT, ["options" => ["default" => 1]]);
                    $null_on_failure = filter_var(
                        getArray(),
                        FILTER_VALIDATE_BOOL,
                        ["options" => ["default" => true], "flags" => FILTER_NULL_ON_FAILURE],
                    );
                    $required_array_from_string = filter_var(
                        getString(),
                        FILTER_VALIDATE_INT,
                        ["options" => ["default" => 1], "flags" => FILTER_REQUIRE_ARRAY],
                    );
                    $required_array_from_nullable = filter_var(
                        getNullable(),
                        FILTER_VALIDATE_INT,
                        ["options" => ["default" => 1], "flags" => FILTER_REQUIRE_ARRAY],
                    );
                    $required_array_from_either = filter_var(
                        getEither(),
                        FILTER_VALIDATE_INT,
                        ["options" => ["default" => 1], "flags" => FILTER_REQUIRE_ARRAY],
                    );
                    $required_scalar_from_array = filter_var(
                        getArray(),
                        FILTER_VALIDATE_INT,
                        ["options" => ["default" => 1], "flags" => FILTER_REQUIRE_SCALAR],
                    );
                    $forced_array = filter_var(
                        getEither(),
                        FILTER_VALIDATE_INT,
                        ["options" => ["default" => 1], "flags" => FILTER_FORCE_ARRAY],
                    );
                    $required_array_from_array = filter_var(
                        getArray(),
                        FILTER_VALIDATE_INT,
                        ["options" => ["default" => 1], "flags" => FILTER_REQUIRE_ARRAY],
                    );
                    $required_array_from_array_without_default = filter_var(
                        getArray(),
                        FILTER_VALIDATE_INT,
                        FILTER_REQUIRE_ARRAY,
                    );
                    $required_array_from_either_null_on_failure = filter_var(
                        getEither(),
                        FILTER_VALIDATE_INT,
                        ["options" => ["default" => 1], "flags" => FILTER_REQUIRE_ARRAY | FILTER_NULL_ON_FAILURE],
                    );',
                'assertions' => [
                    '$from_array===' => 'false',
                    '$from_string===' => 'int',
                    '$from_nullable===' => 'int',
                    '$from_mixed===' => 'false|int',
                    '$from_either===' => 'false|int',
                    '$null_on_failure===' => 'null',
                    '$required_array_from_string===' => 'false',
                    '$required_array_from_nullable===' => 'false',
                    '$required_array_from_either===' => 'array<array-key, int>|false',
                    '$required_scalar_from_array===' => 'false',
                    '$forced_array===' => 'array<array-key, int>',
                    '$required_array_from_array===' => 'array<array-key, int>',
                    '$required_array_from_array_without_default===' => 'array<array-key, false|int>',
                    '$required_array_from_either_null_on_failure===' => 'array<array-key, int>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'filterVarRegexpAppliesTheArrayFlags' => [
                'code' => '<?php
                    /** @return array<string> */
                    function getArray(): array { return ["ab", "b"]; }
                    /** @return array{x: string, y: int} */
                    function getShape(): array { return ["x" => "ab", "y" => 1]; }
                    function getString(): string { return "ab"; }
                    /** @return array<string, array<string>> */
                    function getNested(): array { return ["k" => ["ab", "b"]]; }

                    $required_array = filter_var(
                        getArray(),
                        FILTER_VALIDATE_REGEXP,
                        ["options" => ["regexp" => "/^a/"], "flags" => FILTER_REQUIRE_ARRAY],
                    );
                    $required_array_from_shape = filter_var(
                        getShape(),
                        FILTER_VALIDATE_REGEXP,
                        ["options" => ["regexp" => "/^a/"], "flags" => FILTER_REQUIRE_ARRAY],
                    );
                    $required_array_from_string = filter_var(
                        getString(),
                        FILTER_VALIDATE_REGEXP,
                        ["options" => ["regexp" => "/^a/"], "flags" => FILTER_REQUIRE_ARRAY],
                    );
                    $forced_array = filter_var(
                        getArray(),
                        FILTER_VALIDATE_REGEXP,
                        ["options" => ["regexp" => "/^a/"], "flags" => FILTER_FORCE_ARRAY],
                    );
                    $forced_array_from_string = filter_var(
                        getString(),
                        FILTER_VALIDATE_REGEXP,
                        ["options" => ["regexp" => "/^a/"], "flags" => FILTER_FORCE_ARRAY],
                    );
                    $nested = filter_var(
                        getNested(),
                        FILTER_VALIDATE_REGEXP,
                        ["options" => ["regexp" => "/^a/"], "flags" => FILTER_REQUIRE_ARRAY],
                    );
                    $non_literal_regexp = filter_var(
                        getArray(),
                        FILTER_VALIDATE_REGEXP,
                        ["options" => ["regexp" => getString()], "flags" => FILTER_REQUIRE_ARRAY],
                    );
                    $without_flags = filter_var(getArray(), FILTER_VALIDATE_REGEXP, ["options" => ["regexp" => "/^a/"]]);',
                'assertions' => [
                    '$required_array===' => 'array<array-key, false|string>',
                    '$required_array_from_shape===' => 'array{x: false|string, y: false|string}',
                    '$required_array_from_string===' => 'false',
                    '$forced_array===' => 'array<array-key, false|string>',
                    '$forced_array_from_string===' => 'list{false|string}',
                    '$nested===' => 'array<string, array<array-key, false|string>>',
                    '$non_literal_regexp===' => 'array<array-key, false|string>',
                    '$without_flags===' => 'false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'filterVarOfAnArrayKeyATemplateOrAStringableObject' => [
                'code' => '<?php
                    /** @param array<array-key, string> $hosts */
                    function firstIp(array $hosts): ?string {
                        foreach ($hosts as $ip => $_) {
                            $valid = filter_var($ip, FILTER_VALIDATE_IP);
                            /** @psalm-check-type-exact $valid = false|non-falsy-string */;
                            $default = filter_var($ip);
                            /** @psalm-check-type-exact $default = string */;
                            $float = filter_var($ip, FILTER_VALIDATE_FLOAT);
                            /** @psalm-check-type-exact $float = false|float */;
                            if ($valid !== false) {
                                return $valid;
                            }
                        }

                        return null;
                    }

                    function isValidUrl(Stringable $uri): bool {
                        $valid = filter_var($uri, FILTER_VALIDATE_URL);
                        /** @psalm-check-type-exact $valid = false|non-falsy-string */;

                        return $valid !== false;
                    }

                    final class NotAString {}

                    function ofAnObject(NotAString $o): void {
                        $valid = filter_var($o, FILTER_VALIDATE_URL);
                        /** @psalm-check-type-exact $valid = false */;
                    }

                    /**
                     * @template T of string|int
                     * @param T $value
                     */
                    function toInt($value): int {
                        $int = filter_var($value, FILTER_VALIDATE_INT);
                        if ($int === false) {
                            throw new InvalidArgumentException("not an int");
                        }

                        return $int;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertImportedUnderAnotherName' => [
                'code' => '<?php
                    namespace App;

                    use function assert as check;

                    function text(int|string $value): string {
                        check(\is_string($value));

                        return $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertInAnotherCase' => [
                'code' => '<?php
                    function f(?string $s): int {
                        Assert($s !== null);
                        return strlen($s);
                    }',
                'assertions' => [],
                'ignored_issues' => ['WrongCaseFunction'],
            ],
            'sodiumSecretstreamPushTagIsAnIntBelowPhp80' => [
                'code' => '<?php
                    function f(string $state): string {
                        return sodium_crypto_secretstream_xchacha20poly1305_push(
                            $state,
                            "m",
                            "",
                            3,
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'fscanfWithOutputVariablesReturnsTheCountPhp74' => [
                'code' => '<?php
                    $file = fopen("php://memory", "r+");
                    if ($file === false) {
                        exit;
                    }
                    $count = fscanf($file, "%d %d", $a, $b);
                    $list = fscanf($file, "%d");',
                'assertions' => [
                    '$count===' => 'false|int',
                    '$list===' => 'false|list<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'fscanfWithOutputVariablesReturnsTheCount' => [
                'code' => '<?php
                    $file = fopen("php://memory", "r+");
                    if ($file === false) {
                        exit;
                    }
                    $count = fscanf($file, "%d %d", $a, $b);
                    $list = fscanf($file, "%d");',
                'assertions' => [
                    '$count===' => 'false|int',
                    '$list===' => 'false|list<mixed>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'filterVarOfAnArrayKeepsItsOptionalKeysAndItsListShape' => [
                'code' => '<?php
                    /** @param array{a?: array-key, b: array-key} $arr */
                    function shaped(array $arr): void {
                        $r = filter_var($arr, FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY);
                        /** @psalm-check-type-exact $r = array{a?: false|int, b: false|int} */;
                    }

                    /** @param list<array-key> $keys */
                    function listed(array $keys): void {
                        $r = filter_var($keys, FILTER_VALIDATE_INT, FILTER_FORCE_ARRAY);
                        /** @psalm-check-type-exact $r = list<false|int> */;
                    }

                    enum Suit {
                        case Hearts;
                    }

                    function ofAnEnum(Suit $s): void {
                        $valid = filter_var($s, FILTER_VALIDATE_URL);
                        /** @psalm-check-type-exact $valid = false */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'filterVarOfANonEmptyShapeIsNonEmpty' => [
                'code' => '<?php
                    /** @param non-empty-array{a?: string, b?: string} $a */
                    function f(array $a): void {
                        $r = filter_var($a, FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY);
                        /** @psalm-check-type-exact $r = non-empty-array{a?: false|int, b?: false|int} */;
                    }',
            ],
            'filterVarOfAnArrayOnlyFailsForItsElements' => [
                'code' => '<?php
                    /**
                     * @param array{a: int, b: list<int>} $shape
                     * @param list<list<int>> $nested
                     * @param non-empty-list<string> $strings
                     * @param int|list<int> $either
                     */
                    function f(array $shape, array $nested, array $strings, $either): void {
                        $forced = filter_var($shape, FILTER_VALIDATE_INT, FILTER_FORCE_ARRAY);
                        /** @psalm-check-type-exact $forced = array{a: int, b: list<int>} */
                        $required = filter_var($nested, FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY);
                        /** @psalm-check-type-exact $required = list<list<int>> */
                        $forced_list = filter_var($strings, FILTER_VALIDATE_INT, FILTER_FORCE_ARRAY);
                        /** @psalm-check-type-exact $forced_list = non-empty-list<false|int> */
                        $wrong_shape = filter_var($either, FILTER_VALIDATE_INT, ["options" => ["default" => "x"]]);
                        /** @psalm-check-type-exact $wrong_shape = false|int */
                    }',
            ],
            'filterVarOfATemplateBoundToAnArrayHasTheShapeOfAnArray' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     */
                    function f(array $array): void {
                        $required = filter_var($array, FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY);
                        /** @psalm-check-type-exact $required = array<string, int> */
                        $default = filter_var($array, FILTER_VALIDATE_INT, ["options" => ["default" => "x"]]);
                        /** @psalm-check-type-exact $default = false */
                    }',
            ],
            'filterVarOfATemplateIntersectedWithAStringableType' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @template T of Foo
                     * @param T&Stringable $x
                     */
                    function ofATemplate(Foo $x): void {
                        $default = filter_var($x);
                        /** @psalm-check-type-exact $default = string */;
                        $valid = filter_var($x, FILTER_VALIDATE_URL);
                        /** @psalm-check-type-exact $valid = false|non-falsy-string */;
                    }

                    final class Bar {}

                    /**
                     * @template T of Bar
                     * @param T $x
                     */
                    function ofATemplateWithoutIt(Bar $x): void {
                        $default = filter_var($x);
                        /** @psalm-check-type-exact $default = false */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'filterVarOfAnObjectThatMayHaveToStringMayBeAString' => [
                'code' => '<?php
                    interface HasName {}

                    class Plain {}

                    final class FinalPlain {}

                    /** @param object{a: int} $shape */
                    function filter(
                        object $o,
                        HasName&Stringable $stringable_name,
                        Plain $plain,
                        HasName $name,
                        object $shape,
                        FinalPlain $final,
                        Closure $closure
                    ): void {
                        $object = filter_var($o);
                        /** @psalm-check-type-exact $object = false|string */;
                        $stringable_intersection = filter_var($stringable_name);
                        /** @psalm-check-type-exact $stringable_intersection = string */;
                        $non_final_class = filter_var($plain);
                        /** @psalm-check-type-exact $non_final_class = false|string */;
                        $interface = filter_var($name, FILTER_VALIDATE_INT);
                        /** @psalm-check-type-exact $interface = false|int */;
                        $object_shape = filter_var($shape);
                        /** @psalm-check-type-exact $object_shape = false|string */;
                        $final_class = filter_var($final);
                        /** @psalm-check-type-exact $final_class = false */;
                        $closure_object = filter_var($closure);
                        /** @psalm-check-type-exact $closure_object = false */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
                'php_version' => '8.1',
            ],
            'hashOptionsTakeASeedOrASecret' => [
                'code' => '<?php
                    $secret = str_repeat("a", 136);

                    echo hash("xxh3", "data", false, ["secret" => $secret]);
                    echo hash("xxh3", "data", false, ["seed" => 42]);
                    echo hash("xxh3", "data", false, []);
                    echo hash_file("xxh3", __FILE__, false, ["secret" => $secret]);

                    $context = hash_init("xxh3", 0, "", ["secret" => $secret]);
                    hash_update($context, "data");
                    echo hash_final($context);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayIsListOfAnArrayKeyedByATemplateIsAListOfItsValues' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param array<TKey, TValue> $a
                     * @return list<TValue>
                     */
                    function values(array $a): array {
                        if (array_is_list($a)) {
                            return $a;
                        }

                        return array_values($a);
                    }

                    /**
                     * @template TI of int
                     * @template TValue
                     * @param array<TI, TValue> $a
                     * @return list<TValue>
                     */
                    function intValues(array $a): array {
                        return array_is_list($a) ? $a : array_values($a);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayIsListOfAPossiblyEmptyArrayOfStringKeysIsTheEmptyArray' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function f(array $a): void {
                        if (array_is_list($a)) {
                            /** @psalm-check-type-exact $a = array<never, never> */;
                        }
                    }

                    /**
                     * @template T
                     * @param array<string, T> $a
                     * @return list<T>
                     */
                    function g(array $a): array {
                        if (array_is_list($a)) {
                            return $a;
                        }
                        return [];
                    }

                    /** @param array{a?: int, ...<string, int>} $a */
                    function shape(array $a): void {
                        if (array_is_list($a)) {
                            /** @psalm-check-type-exact $a = array<never, never> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'strtolowerAndStrtoupperOfLiterals' => [
                'code' => '<?php
                    $lower = strtolower("Hello");
                    $upper = strtoupper(rand(0, 1) ? "get" : "Post");
                    $accented = strtolower("ÄRGER");',
                'assertions' => [
                    '$lower===' => "'hello'",
                    '$upper===' => "'GET'|'POST'",
                    '$accented===' => "'Ärger'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'strtolowerOfANonAsciiLiteralBeforePhp82' => [
                'code' => '<?php
                    $accented = strtolower("ÄRGER");',
                'assertions' => [
                    '$accented===' => 'lowercase-string&non-falsy-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'strtolowerOfANonFalsyStringIsNonFalsy' => [
                'code' => '<?php
                    /**
                     * @param non-falsy-string $non_falsy
                     * @param non-empty-string $non_empty
                     */
                    function f(string $non_falsy, string $non_empty, string $any): void {
                        $from_non_falsy = strtolower($non_falsy);
                        /** @psalm-check-type-exact $from_non_falsy = lowercase-string&non-falsy-string */
                        $from_non_empty = strtolower($non_empty);
                        /** @psalm-check-type-exact $from_non_empty = non-empty-lowercase-string */
                        $from_any = strtolower($any);
                        /** @psalm-check-type-exact $from_any = lowercase-string */
                    }',
            ],
            'mb_strtolowerOfANonFalsyStringIsNonFalsy' => [
                'code' => '<?php
                    /**
                     * @param non-falsy-string $non_falsy
                     * @param non-empty-string $non_empty
                     */
                    function f(string $non_falsy, string $non_empty): void {
                        $from_non_falsy = mb_strtolower($non_falsy);
                        /** @psalm-check-type-exact $from_non_falsy = lowercase-string&non-falsy-string */
                        $from_non_empty = mb_strtolower($non_empty);
                        /** @psalm-check-type-exact $from_non_empty = non-empty-lowercase-string */
                    }',
            ],
            'trimKeepsALowercaseStringOrAClassString' => [
                'code' => '<?php
                    /**
                     * @param non-falsy-string $name
                     * @param class-string $class
                     */
                    function f(string $name, string $class, string $any): void {
                        $both = trim(strtolower($name));
                        /** @psalm-check-type-exact $both = lowercase-string */
                        $left = ltrim(strtolower($name), "\\\\");
                        /** @psalm-check-type-exact $left = lowercase-string */
                        $class_name = ltrim($class, "\\\\");
                        /** @psalm-check-type-exact $class_name = class-string */
                        $trimmed_class = trim($class);
                        /** @psalm-check-type-exact $trimmed_class = string */
                        $trimmed = trim($any);
                        /** @psalm-check-type-exact $trimmed = string */
                    }',
            ],
            'negatedArrayIsListKeepsAnArrayThatMayBeAList' => [
                'code' => '<?php
                    /** @param array<int, int> $a */
                    function f(array $a): void {
                        if (!array_is_list($a)) {
                            /** @psalm-check-type-exact $a = array<int, int> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayIsListKeepsAShapeNonEmpty' => [
                'code' => '<?php
                    /** @param non-empty-array{0?: int, 1?: int} $a */
                    function f(array $a): void {
                        if (array_is_list($a)) {
                            /** @psalm-check-type-exact $a = list{0: int, 1?: int} */;
                        }
                    }

                    /** @param non-empty-array{0?: int, 1?: int, x?: int} $a */
                    function withAStringKey(array $a): void {
                        if (array_is_list($a)) {
                            /** @psalm-check-type-exact $a = list{0: int, 1?: int} */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'urlencodeOfANonEmptyStringIsNonEmpty' => [
                'code' => '<?php
                    /** @param non-empty-string $input */
                    function encode(string $input, string $any): void {
                        /** @psalm-check-type-exact $encoded = non-empty-string */
                        $encoded = urlencode($input);
                        /** @psalm-check-type-exact $rawEncoded = non-empty-string */
                        $rawEncoded = rawurlencode($input);
                        /** @psalm-check-type-exact $maybeEmpty = string */
                        $maybeEmpty = urlencode($any);
                        /** @psalm-check-type-exact $decoded = non-empty-string */
                        $decoded = urldecode($input);
                        /** @psalm-check-type-exact $rawDecoded = non-empty-string */
                        $rawDecoded = rawurldecode($input);
                        /** @psalm-check-type-exact $maybeEmptyDecoded = string */
                        $maybeEmptyDecoded = urldecode($any);
                        /** @psalm-check-type-exact $maybeEmptyRawDecoded = string */
                        $maybeEmptyRawDecoded = rawurldecode($any);
                    }',
            ],
            'filterVarPossiblyUndefinedOptionsKeys' => [
                'code' => '<?php
                    $value = (string) rand();

                    $flagsOptions = [];
                    if (rand(0, 1)) {
                        $flagsOptions["flags"] = FILTER_NULL_ON_FAILURE;
                    }
                    $withFlags = filter_var($value, FILTER_VALIDATE_INT, $flagsOptions);

                    $defaultOptions = [];
                    if (rand(0, 1)) {
                        $defaultOptions["default"] = 0;
                    }
                    $withDefault = filter_var($value, FILTER_VALIDATE_INT, ["options" => $defaultOptions]);

                    $rangeOptions = ["max_range" => 100];
                    if (rand(0, 1)) {
                        $rangeOptions["min_range"] = 10;
                    }
                    $ranged = filter_var($value, FILTER_VALIDATE_INT, ["options" => $rangeOptions]);',
                'assertions' => [
                    '$withFlags===' => 'mixed',
                    '$withDefault===' => 'false|int',
                    '$ranged===' => 'false|int',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'filterInputPossiblyUndefinedDefault' => [
                'code' => '<?php
                    /** @param array{default?: 0} $options */
                    function f(array $options): void {
                        $res = filter_input(INPUT_GET, "a", FILTER_VALIDATE_INT, ["options" => $options]);
                        $nullOnFailure = filter_input(INPUT_GET, "a", FILTER_VALIDATE_INT, [
                            "options" => $options,
                            "flags" => FILTER_NULL_ON_FAILURE,
                        ]);

                        /** @psalm-check-type-exact $res = false|int|null */
                        /** @psalm-check-type-exact $nullOnFailure = false|int|null */
                    }',
            ],
            'filterInputCookieCanBeAnArray' => [
                'code' => '<?php
                    $scalar = filter_input(INPUT_COOKIE, "x", FILTER_VALIDATE_INT);
                    $array = filter_input(INPUT_COOKIE, "x", FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY);',
                'assertions' => [
                    '$scalar===' => 'false|int|null',
                    '$array===' => 'array<int|non-empty-string, array<int|non-empty-string, array<int|non-empty-string, mixed>|false|int>|false|int>|false|null',
                ],
            ],
            'filterVarPossiblyUndefinedBoundWithLiteralInput' => [
                'code' => '<?php
                    /**
                     * @param array{max_range: 100, min_range?: 10} $min
                     * @param array{min_range: 1, max_range?: 3} $max
                     */
                    function f(array $min, array $max): void {
                        $optionalMin = filter_var("5", FILTER_VALIDATE_INT, ["options" => $min]);
                        $optionalMax = filter_var(5, FILTER_VALIDATE_INT, ["options" => $max]);
                        $float = filter_var(5.0, FILTER_VALIDATE_FLOAT, ["options" => $min]);

                        /** @psalm-check-type-exact $optionalMin = false|int */
                        /** @psalm-check-type-exact $optionalMax = false|int */
                        /** @psalm-check-type-exact $float = false|float */
                    }',
            ],
            'filterVarPossiblyUndefinedOuterOptionsKey' => [
                'code' => '<?php
                    $options = [];
                    if (rand(0, 1)) {
                        $options["options"] = ["default" => 0];
                    }
                    $res = filter_var((string) rand(), FILTER_VALIDATE_INT, $options);',
                'assertions' => ['$res===' => 'mixed'],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'filterVarThrowOnFailureHasNoFailureValue' => [
                'code' => '<?php
                    $input = (string) rand();

                    $int = filter_var($input, FILTER_VALIDATE_INT, FILTER_THROW_ON_FAILURE);
                    $bool = filter_var($input, FILTER_VALIDATE_BOOLEAN, FILTER_THROW_ON_FAILURE);
                    $ignoredDefault = filter_var(
                        $input,
                        FILTER_VALIDATE_INT,
                        ["flags" => FILTER_THROW_ON_FAILURE, "options" => ["default" => "x"]],
                    );
                    $failureValue = filter_var($input, FILTER_VALIDATE_INT);
                    $fromInput = filter_input(INPUT_GET, "x", FILTER_VALIDATE_INT, FILTER_THROW_ON_FAILURE);',
                'assertions' => [
                    '$fromInput===' => 'int',
                    '$int===' => 'int',
                    '$bool===' => 'bool',
                    '$ignoredDefault===' => 'int',
                    '$failureValue===' => 'false|int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'filterVarThrowOnFailureKeepsTheFalseOfABoolean' => [
                'code' => '<?php
                    $off = filter_var("off", FILTER_VALIDATE_BOOLEAN, FILTER_THROW_ON_FAILURE);
                    $null = filter_var(null, FILTER_VALIDATE_BOOLEAN, FILTER_THROW_ON_FAILURE);
                    $default = ["flags" => FILTER_THROW_ON_FAILURE, "options" => ["default" => "x"]];
                    $offWithDefault = filter_var("off", FILTER_VALIDATE_BOOLEAN, $default);
                    $boolWithDefault = filter_var((bool) rand(0, 1), FILTER_VALIDATE_BOOLEAN, $default);
                    $stringWithDefault = filter_var((string) rand(), FILTER_VALIDATE_BOOLEAN, $default);',
                'assertions' => [
                    '$offWithDefault===' => "'x'",
                    '$boolWithDefault===' => "'x'|true",
                    '$stringWithDefault===' => "'x'|true",
                    '$off===' => 'false',
                    '$null===' => 'false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'filterVarGlobalRangeBeforePhp85KeepsTheFailureValue' => [
                'code' => '<?php
                    /** @var string */
                    $input = $_GET["ip"];
                    $ip = filter_var($input, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE);
                    $fromInput = filter_input(INPUT_GET, "x", FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE);',
                'assertions' => [
                    '$ip===' => 'false|non-falsy-string',
                    '$fromInput===' => 'false|non-falsy-string|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'filterVarGlobalRangeFromPhp85KeepsTheFailureValue' => [
                'code' => '<?php
                    /** @var string */
                    $input = $_GET["ip"];
                    $ip = filter_var($input, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE);
                    $fromInput = filter_input(INPUT_GET, "x", FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE);

                    function ip(string $s): string {
                        $ip = filter_var($s, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE);

                        if ($ip === false) {
                            return "not global";
                        }

                        return $ip;
                    }',
                'assertions' => [
                    '$ip===' => 'false|non-falsy-string',
                    '$fromInput===' => 'false|non-falsy-string|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'filterVarWithMixedFilterIsNotNever' => [
                'code' => '<?php
                    /** @param mixed $filter */
                    function f(string $value, $filter): void {
                        $filtered = filter_var($value, $filter);
                        /** @psalm-check-type-exact $filtered = mixed */
                        $after = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedAssignment'],
                'php_version' => '8.2',
            ],
            'filterVarWithAFilterThatMayBeAnIntIsNotNever' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $template
                     * @param scalar $scalar
                     */
                    function f(string $value, int $template, $scalar): void {
                        $with_template = filter_var($value, $template);
                        /** @psalm-check-type-exact $with_template = mixed */
                        $with_scalar = filter_var($value, $scalar);
                        /** @psalm-check-type-exact $with_scalar = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['ArgumentTypeCoercion', 'MixedAssignment'],
                'php_version' => '8.2',
            ],
            'filterInputWithATypeThatMayBeAnIntIsNotNever' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $template
                     */
                    function f(mixed $mixed, int|string $union, int $template): void {
                        $with_mixed = filter_input($mixed, "a");
                        /** @psalm-check-type-exact $with_mixed = mixed */
                        $with_union = filter_input($union, "a");
                        /** @psalm-check-type-exact $with_union = mixed */
                        $with_template = filter_input($template, "a");
                        /** @psalm-check-type-exact $with_template = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'ArgumentTypeCoercion',
                    'MixedArgument',
                    'MixedAssignment',
                    'PossiblyInvalidArgument',
                ],
                'php_version' => '8.2',
            ],
            'filterInputWithANameThatMayBeAStringIsNotNull' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @template TInt of int
                     * @param T $template
                     * @param scalar $scalar
                     * @param TInt $int_template
                     */
                    function f(mixed $mixed, string $template, $scalar, int $int_template): void {
                        $with_mixed = filter_input(INPUT_GET, $mixed, FILTER_VALIDATE_INT);
                        /** @psalm-check-type-exact $with_mixed = mixed */
                        $with_scalar = filter_input(INPUT_GET, $scalar, FILTER_VALIDATE_INT);
                        /** @psalm-check-type-exact $with_scalar = mixed */
                        $with_template = filter_input(INPUT_GET, $template, FILTER_VALIDATE_INT);
                        /** @psalm-check-type-exact $with_template = false|int|null */
                        $with_int = filter_input(INPUT_GET, 1, FILTER_VALIDATE_INT);
                        /** @psalm-check-type-exact $with_int = null */
                        $with_int_template = filter_input(INPUT_GET, $int_template, FILTER_VALIDATE_INT);
                        /** @psalm-check-type-exact $with_int_template = null */
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'ArgumentTypeCoercion',
                    'InvalidScalarArgument',
                    'MixedArgument',
                    'MixedAssignment',
                ],
                'php_version' => '8.2',
            ],
            'filterInputOfAServerVariableThatIsNotListedIsAString' => [
                'code' => '<?php
                    $listed = filter_input(INPUT_SERVER, "HTTP_HOST", FILTER_DEFAULT, FILTER_FORCE_ARRAY);
                    $other = filter_input(INPUT_SERVER, "HTTP_X_OTHER", FILTER_DEFAULT, FILTER_FORCE_ARRAY);',
                'assertions' => [
                    '$listed===' => 'list{string}|null',
                    '$other===' => 'list{string}|null',
                ],
            ],
            'filterVarWithMixedOptionsIsNotNever' => [
                'code' => '<?php
                    /** @param mixed $options */
                    function f(string $value, $options): void {
                        $filtered = filter_var($value, FILTER_VALIDATE_INT, $options);
                        /** @psalm-check-type-exact $filtered = mixed */
                        $after = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedAssignment'],
                'php_version' => '8.2',
            ],
            'filterVarWithAnOptionsOrFlagsKeyThatIsNotKnown' => [
                'code' => '<?php
                    /**
                     * @param array{min_range: 1, ...<string, mixed>} $unsealed_options
                     * @param array{flags: 0, ...<string, mixed>} $unsealed
                     */
                    function f(string $s, mixed $mixed, array $unsealed_options, array $unsealed): void {
                        $options = filter_var($s, FILTER_VALIDATE_INT, ["options" => $mixed]);
                        /** @psalm-check-type-exact $options = mixed */
                        $flags = filter_var($s, FILTER_VALIDATE_INT, ["flags" => $mixed]);
                        /** @psalm-check-type-exact $flags = mixed */
                        $callback = filter_var($s, FILTER_CALLBACK, ["options" => $mixed]);
                        /** @psalm-check-type-exact $callback = mixed */
                        $maybe_default = filter_var(5, FILTER_VALIDATE_INT, ["options" => $unsealed_options]);
                        /** @psalm-check-type-exact $maybe_default = mixed */
                        $maybe_options = filter_var(5, FILTER_VALIDATE_INT, $unsealed);
                        /** @psalm-check-type-exact $maybe_options = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'filterVarWithIntOrShapeOptionsIsNotNever' => [
                'code' => '<?php
                    /** @param int|array{flags?: int, options?: array<string, mixed>} $options */
                    function f(string $value, $options): ?int {
                        $int = filter_var($value, FILTER_VALIDATE_INT, $options);
                        /** @psalm-check-type-exact $int = mixed */
                        echo 1;
                        if (!is_int($int)) {
                            return null;
                        }

                        return $int;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.2',
            ],
            'filterVarWithStringRegexpOptionIsNotNever' => [
                'code' => '<?php
                    function f(string $value, string $pattern): bool {
                        $match = filter_var($value, FILTER_VALIDATE_REGEXP, ["options" => ["regexp" => $pattern]]);

                        /** @psalm-check-type-exact $match = false|string */
                        return $match !== false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'filterVarWithMixedRegexpOptionIsNotNever' => [
                'code' => '<?php
                    /** @param mixed $pattern */
                    function f(string $value, $pattern): bool {
                        $match = filter_var($value, FILTER_VALIDATE_REGEXP, ["options" => ["regexp" => $pattern]]);

                        /** @psalm-check-type-exact $match = false|string */
                        return $match !== false;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.2',
            ],
            'filterVarWithStringOrIntRegexpOptionIsNotNever' => [
                'code' => '<?php
                    /** @param string|int $pattern */
                    function f(string $value, $pattern): bool {
                        $match = filter_var($value, FILTER_VALIDATE_REGEXP, ["options" => ["regexp" => $pattern]]);

                        /** @psalm-check-type-exact $match = false|string */
                        return $match !== false;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.2',
            ],
            'ignoredNullableReturnInAnExtraEntryOfAnUnsealedShape' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function maybeName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    /** @param array{id: int, ...<string, string>} $a */
                    function takesShape(array $a): void {}

                    takesShape(["id" => 1, "name" => maybeName()]);
                ',
            ],
            'ignoredFalsableReturnInAnExtraEntryOfAnUnsealedShape' => [
                'code' => '<?php
                    /** @psalm-ignore-falsable-return */
                    function maybeName(): string|false {
                        return rand(0, 1) ? "a" : false;
                    }

                    /** @param array{id: int, ...<string, string>} $a */
                    function takesShape(array $a): void {}

                    takesShape(["id" => 1, "name" => maybeName()]);
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ignoredFalsableReturnIsNotADocblockReturnType' => [
                'code' => '<?php
                    $f = /** @psalm-ignore-falsable-return */ function (): string|false { return "abc"; };
                    $a = $f();
                ',
                'assertions' => ['$a===' => "'abc'"],
                'ignored_issues' => ['LessSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'containedEntriesOfAnUnsealedShape' => [
                'code' => '<?php
                    /** @param array{id: int, ...<string, int>} $a */
                    function takesShape(array $a): void {}

                    /** @param array{id: positive-int, ...<non-empty-string, positive-int>} $b */
                    function passesShape(array $b): void {
                        takesShape($b);
                        takesShape(["id" => 1, "a" => 2, "b" => 3]);
                    }
                ',
            ],
            'strtolowerOfStringLiteralsIsTheLoweredLiterals' => [
                'code' => '<?php
                    /** @return \'Interface\'|\'Trait\'|\'Enum\'|\'Class\' */
                    function kind(): string {
                        return \'Class\';
                    }

                    /** @param \'interface\'|\'trait\'|\'enum\'|\'class\' $kind */
                    function check(string $kind): void {}

                    check(strtolower(kind()));
                    check(mb_strtolower(kind()));

                    $literal = strtolower("ABC");
                    $multibyte = mb_strtolower("ÄBC");
                    $other = strtolower(rand() ? "ABC" : (string) rand());
                    $encoding = mb_strtolower("ABC", "UTF-8");',
                'assertions' => [
                    '$literal===' => '\'abc\'',
                    '$multibyte===' => '\'äbc\'',
                    '$other===' => 'non-empty-lowercase-string',
                    '$encoding===' => 'non-empty-string',
                ],
            ],
            'pathinfoWithAllElementsReturnsTheArray' => [
                'code' => '<?php
                    /** @param non-empty-string $path */
                    function f(string $path, int $flags): void {
                        $all = pathinfo($path, PATHINFO_ALL);
                        $default = pathinfo($path);
                        $mask = pathinfo($path, 15);
                        $extension = pathinfo($path, PATHINFO_EXTENSION);
                        $unknown = pathinfo($path, $flags);

                        /** @psalm-check-type-exact $all = array{dirname: string, basename: string, extension?: string, filename: string} */
                        /** @psalm-check-type-exact $default = array{dirname: string, basename: string, extension?: string, filename: string} */
                        /** @psalm-check-type-exact $mask = array{dirname: string, basename: string, extension?: string, filename: string} */
                        /** @psalm-check-type-exact $extension = string */
                        /** @psalm-check-type-exact $unknown = array{dirname: string, basename: string, extension?: string, filename: string}|string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'aStubWithoutAReturnTypeKeepsTheCallMapOne' => [
                'code' => '<?php
                    function postgres(): PgSql\\Connection {
                        throw new RuntimeException();
                    }
                    $mysql = mysqli_real_escape_string(new mysqli(), "a\'b");
                    $postgres = pg_escape_literal(postgres(), "a\'b");',
                'assertions' => [
                    '$mysql===' => 'string',
                    '$postgres===' => 'false|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'quoteStringReturnsANonEmptyString' => [
                'code' => '<?php
                    $m = new mysqli();
                    $method = $m->quote_string("");
                    $function = mysqli_quote_string($m, "");',
                'assertions' => [
                    '$method===' => 'non-empty-string',
                    '$function===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'functionImportedWithAnAliasIsCalledWithoutAWrongCaseIssue' => [
                'code' => '<?php
                    namespace App;

                    use function json_encode as encode;
                    use function strtoupper as up;

                    $json = encode([1]);
                    $upper = up("x");',
                'assertions' => [
                    '$upper===' => "'X'",
                ],
            ],
            'fullyQualifiedCallOfAFunctionWhoseNameAnotherIsImportedAs' => [
                'code' => '<?php
                    namespace App;

                    use function App\\encode as json_encode;

                    function encode(int $value): string {
                        return (string) $value;
                    }

                    $local = json_encode(1);
                    $global = \\json_encode(1);
                    $relative = namespace\\encode(1);',
            ],
            'functionCalledWithItsDeclaredCasing' => [
                'code' => '<?php
                    namespace Foo;

                    function fooBar(): int {
                        return 1;
                    }

                    /** @param callable $callable */
                    function runThis($callable): void {
                        $callable();
                    }

                    $a = fooBar();
                    $b = \\Foo\\fooBar();
                    $c = ucfirst("foo");
                    $d = \\ucfirst("foo");
                    runThis("Foo\\\\fooBar");',
                'assertions' => [
                    '$a===' => 'int',
                    '$c===' => "'Foo'",
                ],
            ],
            'psalmOverloadIsChosenByTheTypeOfTheArgument' => [
                'code' => '<?php
                    interface Query {}
                    final class LimitedQuery implements Query {}
                    final class UnlimitedQuery implements Query {}
                    final class PagedResult {}
                    final class PlainResult {}

                    /**
                     * @psalm-overload (LimitedQuery $query): PagedResult
                     * @psalm-overload (UnlimitedQuery $query): PlainResult
                     */
                    function search(Query $query): object {
                        return new PlainResult();
                    }

                    $paged = search(new LimitedQuery());
                    $plain = search(new UnlimitedQuery());',
                'assertions' => [
                    '$paged===' => 'PagedResult',
                    '$plain===' => 'PlainResult',
                ],
            ],
            'psalmOverloadIsChosenByTheNumberOfArguments' => [
                'code' => '<?php
                    /**
                     * @param string|int $a
                     * @return int|string|float
                     * @psalm-overload (string $a): int
                     * @psalm-overload (int $a, int $b): string
                     * @psalm-overload (int $a, int $b, int $c, int ...$more): float
                     */
                    function pick($a, ?int $b = null, ?int $c = null, int ...$more) {
                        return 0;
                    }

                    $one = pick("a");
                    $two = pick(1, 2);
                    $many = pick(1, 2, 3, 4, 5);',
                'assertions' => [
                    '$one===' => 'int',
                    '$two===' => 'string',
                    '$many===' => 'float',
                ],
            ],
            'psalmOverloadIsChosenByTheNamesOfTheArguments' => [
                'code' => '<?php
                    /**
                     * @param string $name
                     * @param int $id
                     * @return int|string
                     * @psalm-overload (string $name): int
                     * @psalm-overload (string $name = "", int $id = 0): string
                     */
                    function pick($name = "", $id = 0) {
                        return 0;
                    }

                    $byName = pick(name: "a");
                    $byId = pick(id: 5);',
                'assertions' => [
                    '$byName===' => 'int',
                    '$byId===' => 'string',
                ],
            ],
            'psalmOverloadWithAnArrayAsDefault' => [
                'code' => '<?php
                    /**
                     * @param mixed $a
                     * @param int $b
                     * @return int|string
                     * @psalm-overload (string $a): int
                     * @psalm-overload (array $a = ["k" => 1, "l" => [2, 3]], int $b = 1): string
                     */
                    function pickArray($a = [], $b = 0) {
                        return 0;
                    }

                    $string = pickArray("a");
                    $array = pickArray([], 5);',
                'assertions' => [
                    '$string===' => 'int',
                    '$array===' => 'string',
                ],
            ],
            'psalmOverloadKeepsTheByReferenceOfTheRealParameter' => [
                'code' => '<?php
                    /**
                     * @param-out list<int> $a
                     * @psalm-overload (array $a): void
                     * @psalm-overload (array $a, int $n): void
                     */
                    function fill(array &$a, int $n = 1): void {
                        $a = [$n];
                    }

                    $x = ["a" => "b"];
                    fill($x);',
                'assertions' => [
                    '$x===' => 'list<int>',
                ],
            ],
            'psalmOverloadOfAVariadicParameterNamesItsParametersFreely' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (int $first): int
                     * @psalm-overload (int $first, int $second, int ...$others): string
                     */
                    function total(int ...$numbers): int|string {
                        return 0;
                    }

                    $one = total(1);
                    $many = total(1, 2, 3);',
                'assertions' => [
                    '$one===' => 'int',
                    '$many===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmOverloadOfNestedCallsOfTheSameFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (int $x): int
                     * @psalm-overload (string $x): string
                     */
                    function pick(int|string $x): int|string {
                        return $x;
                    }

                    $nested = pick(pick(pick(1)));
                    $text = pick(pick(pick("a")));',
                'assertions' => [
                    '$nested===' => 'int',
                    '$text===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmOverloadOfAFunctionWithATemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-overload (T $x): T
                     * @psalm-overload (T $x, int $n): list<T>
                     */
                    function dup(mixed $x, int $n = 0): mixed {
                        return $x;
                    }

                    $one = dup("a");
                    $many = dup(5, 2);',
                'assertions' => [
                    '$one===' => "'a'",
                    '$many===' => 'list<5>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmOverloadOfAUnionArgumentFallsBackToTheRealSignature' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (int $x): int
                     * @psalm-overload (string $x): string
                     */
                    function pick(int|string $x): int|string {
                        return $x;
                    }

                    /** @var int|string $v */
                    $either = pick($v);
                    $int = pick(1);',
                'assertions' => [
                    '$either===' => 'int|string',
                    '$int===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmOverloadWithoutAReturnTypeKeepsTheRealOne' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (string $x)
                     * @psalm-overload (int $x, int $y)
                     */
                    function pick(string|int $x, int $y = 0): int {
                        return 0;
                    }

                    $a = pick("a");
                    $b = pick(1, 2);',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmOverloadSkipsAnOptionalParameterWithANamedArgument' => [
                'code' => '<?php
                    /**
                     * @return int|string
                     * @psalm-overload (string $a, int $b = 0): int
                     * @psalm-overload (string $a, int|string $b = 0, string $c = ""): string
                     */
                    function pick(string $a, int|string $b = 0, string $c = "") {
                        return 0;
                    }

                    $first = pick("x", b: 1);
                    $second = pick("x", c: "y");',
                'assertions' => [
                    '$first===' => 'int',
                    '$second===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadWithAnUnpackedArgumentChecksTheArgumentsBeforeIt' => [
                'code' => '<?php
                    /**
                     * @param string|int $a
                     * @param string|int ...$rest
                     * @return int|string
                     * @psalm-overload (string $a, string ...$rest): int
                     * @psalm-overload (int $a, int ...$rest): string
                     */
                    function pick($a, ...$rest) {
                        return 0;
                    }

                    /** @var list<string> $strings */
                    $strings = [];

                    /** @var list<int> $numbers */
                    $numbers = [];

                    $byString = pick("a", ...$strings);
                    $byInt = pick(1, ...$numbers);',
                'assertions' => [
                    '$byString===' => 'int',
                    '$byInt===' => 'string',
                ],
            ],
            'psalmOverloadOfAFunctionInANamespaceUsesTheImports' => [
                'code' => '<?php
                    namespace Domain {
                        final class Order {}
                        final class Invoice {}
                    }

                    namespace Api {
                        use Domain\Invoice;
                        use Domain\Order;

                        /**
                         * @psalm-overload (Order $document): int
                         * @psalm-overload (Invoice $document): string
                         */
                        function number(object $document): int|string {
                            return 0;
                        }

                        $order = number(new Order());
                        $invoice = number(new Invoice());
                    }',
                'assertions' => [
                    '$order===' => 'int',
                    '$invoice===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'functionWithOverloadsAsAFirstClassCallableKeepsItsOwnSignature' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (string $a): int
                     * @psalm-overload (int $a): string
                     */
                    function pick(string|int $a): int|string {
                        return 0;
                    }

                    $callable = pick(...);
                    $result = $callable("a");',
                'assertions' => [
                    '$result===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'fileTestFunctionsKeepAMixedArgument' => [
                'code' => <<<'PHP'
                    <?php
                    function f(mixed $a, mixed $b, mixed $c): void {
                        if (is_link($a)) {
                            /** @psalm-check-type-exact $a = mixed */
                        }

                        if (file_exists($b)) {
                            /** @psalm-check-type-exact $b = mixed */
                        }

                        if (is_dir($c) || is_readable($c)) {
                            /** @psalm-check-type-exact $c = mixed */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.1',
            ],
            'fileTestFunctionsKeepAnArgumentContainingMixed' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $a, string $s): void {
                        $x = $a['k'];
                        if ($x === null) {
                            $x = $s;
                        }

                        if (is_link($x)) {
                            /** @psalm-check-type-exact $x = mixed|string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
                'php_version' => '8.1',
            ],
            'fileTestFunctionsKeepAnSplFileInfoArgument' => [
                'code' => <<<'PHP'
                    <?php
                    function f(SplFileInfo $a, SplFileInfo $b): void {
                        if (is_link($a)) {
                            /** @psalm-check-type-exact $a = SplFileInfo */
                        }

                        if (is_file($b) || file_exists($b)) {
                            /** @psalm-check-type-exact $b = SplFileInfo */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.1',
            ],
            'fileTestFunctionsStillNarrowAStringArgument' => [
                'code' => <<<'PHP'
                    <?php
                    function f(string $a, string $b): void {
                        if (is_link($a)) {
                            /** @psalm-check-type-exact $a = non-empty-string */
                        }

                        if (file_exists($b)) {
                            /** @psalm-check-type-exact $b = non-empty-string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'fileTestFunctionsAssertANonEmptyString' => [
                'code' => '<?php
                    /** @param non-empty-string $path */
                    function takesNonEmptyString(string $path): void {}

                    function check(string $path): void {
                        if (file_exists($path)) {
                            takesNonEmptyString($path);
                        }
                        if (is_file($path)) {
                            takesNonEmptyString($path);
                        }
                        if (is_dir($path)) {
                            takesNonEmptyString($path);
                        }
                        if (is_link($path)) {
                            takesNonEmptyString($path);
                        }
                        if (is_readable($path)) {
                            takesNonEmptyString($path);
                        }
                        if (is_writable($path)) {
                            takesNonEmptyString($path);
                        }
                        if (is_writeable($path)) {
                            takesNonEmptyString($path);
                        }
                        if (is_executable($path)) {
                            takesNonEmptyString($path);
                        }
                    }',
            ],
            'fileTestFunctionsKeepAPossiblyEmptyStringWhenFalse' => [
                'code' => '<?php
                    function check(string $path): void {
                        if (!file_exists($path)) {
                            $a = $path;
                        } else {
                            $a = "x";
                        }
                        if (is_dir($path)) {
                            $b = "x";
                        } else {
                            $b = $path;
                        }
                    }

                    /** @var string $path */
                    $path = "";
                    if (is_file($path)) {
                        $c = "x";
                    } else {
                        $c = $path;
                    }',
                'assertions' => [
                    '$c===' => 'string',
                ],
            ],
            'filterVarEmptyStringNullOnlyForAnEmptyInput' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param string $s
                     * @param non-empty-string $non_empty
                     */
                    function filter(string $s, string $non_empty, bool $flag): void {
                        $stripped = filter_var($s, FILTER_DEFAULT, FILTER_FLAG_EMPTY_STRING_NULL | FILTER_FLAG_STRIP_LOW);
                        $stripped_non_empty = filter_var(
                            $non_empty,
                            FILTER_DEFAULT,
                            FILTER_FLAG_EMPTY_STRING_NULL | FILTER_FLAG_STRIP_LOW,
                        );
                        $literal = filter_var('abc', FILTER_DEFAULT, FILTER_FLAG_EMPTY_STRING_NULL);
                        $false = filter_var(false, FILTER_DEFAULT, FILTER_FLAG_EMPTY_STRING_NULL);
                        $bool = filter_var($flag, FILTER_DEFAULT, FILTER_FLAG_EMPTY_STRING_NULL);
                        $unsafe_raw = filter_var($s, FILTER_UNSAFE_RAW, FILTER_FLAG_EMPTY_STRING_NULL);
                        $encoded_literal = filter_var(
                            'a&b',
                            FILTER_DEFAULT,
                            FILTER_FLAG_EMPTY_STRING_NULL | FILTER_FLAG_ENCODE_AMP,
                        );
                        $stripped_literal = filter_var('abc', FILTER_DEFAULT, FILTER_FLAG_EMPTY_STRING_NULL | FILTER_FLAG_STRIP_LOW);
                        $null = filter_var(null, FILTER_DEFAULT, FILTER_FLAG_EMPTY_STRING_NULL);

                        /** @psalm-check-type-exact $stripped = string|null */
                        /** @psalm-check-type-exact $stripped_non_empty = string */
                        /** @psalm-check-type-exact $literal = 'abc' */
                        /** @psalm-check-type-exact $false = null */
                        /** @psalm-check-type-exact $bool = '1'|null */
                        /** @psalm-check-type-exact $unsafe_raw = non-empty-string|null */
                        /** @psalm-check-type-exact $encoded_literal = non-empty-string */
                        /** @psalm-check-type-exact $stripped_literal = string */
                        /** @psalm-check-type-exact $null = null */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'filterVarEmptyStringNullOfTheDefaultFilter' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param string $s
                     * @param non-empty-string $non_empty
                     */
                    function filter(string $s, string $non_empty): void {
                        $maybe_empty = filter_var($s, options: FILTER_FLAG_EMPTY_STRING_NULL);
                        $empty = filter_var('', options: FILTER_FLAG_EMPTY_STRING_NULL);
                        $filled = filter_var($non_empty, options: FILTER_FLAG_EMPTY_STRING_NULL);

                        /** @psalm-check-type-exact $maybe_empty = non-empty-string|null */
                        /** @psalm-check-type-exact $empty = null */
                        /** @psalm-check-type-exact $filled = non-empty-string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'filterVarSanitizesNullAsAnEmptyString' => [
                'code' => <<<'PHP'
                    <?php
                    $default = filter_var(null);
                    $special = filter_var(null, FILTER_SANITIZE_SPECIAL_CHARS);
                    $full_special = filter_var(null, FILTER_SANITIZE_FULL_SPECIAL_CHARS);
                    $encoded = filter_var(null, FILTER_SANITIZE_ENCODED);
                    $slashes = filter_var(null, FILTER_SANITIZE_ADD_SLASHES);
                    $email = filter_var(null, FILTER_SANITIZE_EMAIL);
                    $url = filter_var(null, FILTER_SANITIZE_URL);
                    $number_int = filter_var(null, FILTER_SANITIZE_NUMBER_INT);
                    $number_float = filter_var(null, FILTER_SANITIZE_NUMBER_FLOAT);
                    $unsafe_raw = filter_var(null, FILTER_UNSAFE_RAW);
                    $stripped = filter_var(null, FILTER_DEFAULT, FILTER_FLAG_STRIP_LOW);
                    $sanitize_string = filter_var(null, FILTER_SANITIZE_STRING);
                    $forced_array = filter_var(null, FILTER_DEFAULT, FILTER_FORCE_ARRAY);

                    /** @psalm-check-type-exact $default = '' */
                    /** @psalm-check-type-exact $special = '' */
                    /** @psalm-check-type-exact $full_special = '' */
                    /** @psalm-check-type-exact $encoded = '' */
                    /** @psalm-check-type-exact $slashes = '' */
                    /** @psalm-check-type-exact $email = '' */
                    /** @psalm-check-type-exact $url = '' */
                    /** @psalm-check-type-exact $number_int = '' */
                    /** @psalm-check-type-exact $number_float = '' */
                    /** @psalm-check-type-exact $unsafe_raw = '' */
                    /** @psalm-check-type-exact $stripped = '' */
                    /** @psalm-check-type-exact $sanitize_string = string */
                    /** @psalm-check-type-exact $forced_array = list{''} */
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['DeprecatedConstant'],
            ],
            'filterVarSanitizesANullableInputWithoutFailing' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param ?string $s
                     * @param ?non-empty-string $non_empty
                     * @param ?int $i
                     * @param array<?string> $array
                     */
                    function filter(?string $s, ?string $non_empty, ?int $i, array $array): void {
                        $default = filter_var($s);
                        $special = filter_var($non_empty, FILTER_SANITIZE_SPECIAL_CHARS);
                        $email = filter_var($s, FILTER_SANITIZE_EMAIL);
                        $number = filter_var($i, FILTER_SANITIZE_NUMBER_INT);
                        $elements = filter_var($array, FILTER_DEFAULT, FILTER_REQUIRE_ARRAY);

                        /** @psalm-check-type-exact $default = string */
                        /** @psalm-check-type-exact $special = string */
                        /** @psalm-check-type-exact $email = string */
                        /** @psalm-check-type-exact $number = ''|numeric-string */
                        /** @psalm-check-type-exact $elements = array<array-key, string> */
                    }
                    PHP,
            ],
            'filterVarValidatesNullAsAnEmptyString' => [
                'code' => <<<'PHP'
                    <?php
                    $bool = filter_var(null, FILTER_VALIDATE_BOOLEAN);
                    $bool_null_on_failure = filter_var(null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    $int = filter_var(null, FILTER_VALIDATE_INT);
                    $int_null_on_failure = filter_var(null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
                    $domain = filter_var(null, FILTER_VALIDATE_DOMAIN);
                    $hostname = filter_var(null, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
                    $regexp = filter_var(null, FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^$/']]);

                    /** @psalm-check-type-exact $bool = false */
                    /** @psalm-check-type-exact $bool_null_on_failure = false */
                    /** @psalm-check-type-exact $int = false */
                    /** @psalm-check-type-exact $int_null_on_failure = null */
                    /** @psalm-check-type-exact $domain = '' */
                    /** @psalm-check-type-exact $hostname = false */
                    /** @psalm-check-type-exact $regexp = ''|false */
                    PHP,
            ],
            'filterVarValidatesABoolAsAString' => [
                'code' => <<<'PHP'
                    <?php
                    function f(bool $b): void {
                        $true_domain = filter_var(true, FILTER_VALIDATE_DOMAIN);
                        $false_hostname = filter_var(false, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
                        $domain = filter_var($b, FILTER_VALIDATE_DOMAIN);
                        $hostname = filter_var($b, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
                        $regexp = filter_var($b, FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^1?$/']]);

                        /** @psalm-check-type-exact $true_domain = '1' */
                        /** @psalm-check-type-exact $false_hostname = false */
                        /** @psalm-check-type-exact $domain = ''|'1' */
                        /** @psalm-check-type-exact $hostname = '1'|false */
                        /** @psalm-check-type-exact $regexp = ''|'1'|false */
                    }
                    PHP,
            ],
            'filterVarValidatesABooleanAsPhpDoes' => [
                'code' => <<<'PHP'
                    <?php
                    function f(bool $b, string $s): void {
                        $spaces = filter_var(' yes ', FILTER_VALIDATE_BOOLEAN);
                        $false = filter_var(false, FILTER_VALIDATE_BOOLEAN, ['options' => ['default' => 'x']]);
                        $bool = filter_var($b, FILTER_VALIDATE_BOOLEAN, ['options' => ['default' => 'x']]);
                        $string = filter_var($s, FILTER_VALIDATE_BOOLEAN, ['options' => ['default' => 'x']]);
                        $off = filter_var(
                            'off',
                            FILTER_VALIDATE_BOOLEAN,
                            ['options' => ['default' => 'x'], 'flags' => FILTER_NULL_ON_FAILURE],
                        );
                        $without_default = filter_var($b, FILTER_VALIDATE_BOOLEAN);

                        /** @psalm-check-type-exact $spaces = true */
                        /** @psalm-check-type-exact $false = 'x' */
                        /** @psalm-check-type-exact $bool = 'x'|true */
                        /** @psalm-check-type-exact $string = 'x'|true */
                        /** @psalm-check-type-exact $off = false */
                        /** @psalm-check-type-exact $without_default = bool */
                    }
                    PHP,
            ],
            'filterVarValidatesANumericAsADomain' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param numeric $n */
                    function f($n): void {
                        $domain = filter_var($n, FILTER_VALIDATE_DOMAIN);
                        /** @psalm-check-type-exact $domain = string|false */
                    }
                    PHP,
            ],
            'filterVarValidatesABoolOrAFloatAsTheNumberOfItsString' => [
                'code' => <<<'PHP'
                    <?php
                    function f(bool $b): void {
                        $int = filter_var($b, FILTER_VALIDATE_INT);
                        $exponent = filter_var(1.0E+15, FILTER_VALIDATE_INT);
                        $integral = filter_var(5.0, FILTER_VALIDATE_INT);

                        /** @psalm-check-type-exact $int = 1|false */
                        /** @psalm-check-type-exact $exponent = false */
                        /** @psalm-check-type-exact $integral = 5 */
                    }
                    PHP,
            ],
            'filterVarSanitizesAnEmptyLiteralToTheEmptyString' => [
                'code' => <<<'PHP'
                    <?php
                    $special = filter_var('', FILTER_SANITIZE_SPECIAL_CHARS);
                    $full = filter_var('', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
                    $encoded = filter_var('', FILTER_SANITIZE_ENCODED);
                    $slashes = filter_var('', FILTER_SANITIZE_ADD_SLASHES);
                    $email = filter_var('', FILTER_SANITIZE_EMAIL);
                    $url = filter_var('', FILTER_SANITIZE_URL);
                    $stripped = filter_var('', FILTER_DEFAULT, FILTER_FLAG_STRIP_LOW);

                    /** @psalm-check-type-exact $special = '' */
                    /** @psalm-check-type-exact $full = '' */
                    /** @psalm-check-type-exact $encoded = '' */
                    /** @psalm-check-type-exact $slashes = '' */
                    /** @psalm-check-type-exact $email = '' */
                    /** @psalm-check-type-exact $url = '' */
                    /** @psalm-check-type-exact $stripped = '' */
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'filterVarSanitizeStringWithEmptyStringNull' => [
                'code' => <<<'PHP'
                    <?php
                    function f(string $s): void {
                        $empty = filter_var('', FILTER_SANITIZE_STRING, FILTER_FLAG_EMPTY_STRING_NULL);
                        $string = filter_var($s, FILTER_SANITIZE_STRING, FILTER_FLAG_EMPTY_STRING_NULL);

                        /** @psalm-check-type-exact $empty = null */
                        /** @psalm-check-type-exact $string = null|string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['DeprecatedConstant'],
                'php_version' => '8.0',
            ],
            'filterVarSanitizeNumberKeepsOnlyAnIntANumber' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param numeric-string $numeric */
                    function f(string $s, int $i, float $f, string $numeric, mixed $m): void {
                        $string = filter_var($s, FILTER_SANITIZE_NUMBER_INT);
                        $int = filter_var($i, FILTER_SANITIZE_NUMBER_INT);
                        $float = filter_var($f, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
                        $numeric_int = filter_var($numeric, FILTER_SANITIZE_NUMBER_INT);
                        $mixed = filter_var($m, FILTER_SANITIZE_NUMBER_INT);
                        $all_of_a_numeric = filter_var($numeric, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_SCIENTIFIC);
                        $all_of_a_float = filter_var(
                            $f,
                            FILTER_SANITIZE_NUMBER_FLOAT,
                            FILTER_FLAG_ALLOW_FRACTION | FILTER_FLAG_ALLOW_SCIENTIFIC,
                        );

                        /** @psalm-check-type-exact $string = string */
                        /** @psalm-check-type-exact $int = numeric-string */
                        /** @psalm-check-type-exact $float = string */
                        /** @psalm-check-type-exact $numeric_int = non-empty-string */
                        /** @psalm-check-type-exact $mixed = false|string */
                        /** @psalm-check-type-exact $all_of_a_numeric = numeric-string */
                        /** @psalm-check-type-exact $all_of_a_float = string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'filterVarSanitizeFullSpecialCharsMayEmptyAString' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param non-empty-string $s
                     * @param numeric-string $numeric
                     */
                    function f(string $s, string $numeric): void {
                        $full = filter_var($s, FILTER_SANITIZE_FULL_SPECIAL_CHARS);
                        $full_numeric = filter_var($numeric, FILTER_SANITIZE_FULL_SPECIAL_CHARS);
                        $special = filter_var($s, FILTER_SANITIZE_SPECIAL_CHARS);

                        /** @psalm-check-type-exact $full = string */
                        /** @psalm-check-type-exact $full_numeric = numeric-string */
                        /** @psalm-check-type-exact $special = non-empty-string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'filterVarEncodingANumericStringMayGiveANonNumericString' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param numeric-string $n */
                    function f(string $n): void {
                        $encoded = filter_var($n, FILTER_SANITIZE_ENCODED);
                        $special_chars = filter_var($n, FILTER_SANITIZE_SPECIAL_CHARS);
                        $slashes = filter_var($n, FILTER_SANITIZE_ADD_SLASHES);
                        $unsafe_raw = filter_var('a', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR);

                        /** @psalm-check-type-exact $encoded = non-empty-string */
                        /** @psalm-check-type-exact $special_chars = non-empty-string */
                        /** @psalm-check-type-exact $slashes = numeric-string */
                        /** @psalm-check-type-exact $unsafe_raw = 'a' */
                    }
                    PHP,
            ],
            'filterVarSanitizingAFloatMayGiveANonNumericString' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param numeric $n */
                    function f(float $f, int $i, $n): void {
                        $float = filter_var($f, FILTER_SANITIZE_FULL_SPECIAL_CHARS);
                        $default = filter_var($f);
                        $encoded = filter_var($f, FILTER_SANITIZE_ENCODED);
                        $email = filter_var($f, FILTER_SANITIZE_EMAIL);
                        $url = filter_var($f, FILTER_SANITIZE_URL);
                        $numeric = filter_var($n, FILTER_SANITIZE_ADD_SLASHES);
                        $int = filter_var($i, FILTER_SANITIZE_FULL_SPECIAL_CHARS);
                        $literal = filter_var(1.5, FILTER_SANITIZE_SPECIAL_CHARS);
                        $literal_email = filter_var(1.5, FILTER_SANITIZE_EMAIL);
                        $infinite = filter_var(1e400, FILTER_SANITIZE_SPECIAL_CHARS);
                        $not_a_number = filter_var(NAN, FILTER_SANITIZE_SPECIAL_CHARS);
                        $not_a_number_email = filter_var(NAN, FILTER_SANITIZE_EMAIL);
                        $exponent = filter_var(1e25, FILTER_SANITIZE_ENCODED);
                        $exponent_special = filter_var(1e25, FILTER_SANITIZE_SPECIAL_CHARS);

                        /** @psalm-check-type-exact $float = non-empty-string */
                        /** @psalm-check-type-exact $default = non-empty-string */
                        /** @psalm-check-type-exact $encoded = non-empty-string */
                        /** @psalm-check-type-exact $email = non-empty-string */
                        /** @psalm-check-type-exact $url = non-empty-string */
                        /** @psalm-check-type-exact $numeric = non-empty-string */
                        /** @psalm-check-type-exact $int = numeric-string */
                        /** @psalm-check-type-exact $literal = numeric-string */
                        /** @psalm-check-type-exact $literal_email = numeric-string */
                        /** @psalm-check-type-exact $infinite = non-empty-string */
                        /** @psalm-check-type-exact $not_a_number = non-empty-string */
                        /** @psalm-check-type-exact $not_a_number_email = non-empty-string */
                        /** @psalm-check-type-exact $exponent = non-empty-string */
                        /** @psalm-check-type-exact $exponent_special = numeric-string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classExistsComparedWithTrueGuardsTheRightOperandOfAnd' => [
                'code' => '<?php
                    function check(): bool {
                        return class_exists(Optional::class) === true && Optional::available();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classExistsComparedWithFalseGuardsTheOperandsOfAndAndOr' => [
                'code' => '<?php
                    function check(): bool {
                        return false !== class_exists(Optional::class) && Optional::available();
                    }

                    function checkOr(): bool {
                        return class_exists(Optional::class) === false || Optional::available();
                    }

                    function checkLoose(): bool {
                        return class_exists(Optional::class) == true && Optional::available();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'lvaluesCanBePassedToByRefParams' => [
                'code' => '<?php
                    class A {
                        public int $p = 1;
                        public static int $s = 1;
                    }
                    function fooFoo(int &$v): void {}
                    $a = ["k" => 1];
                    $o = new A();
                    $v = 1;
                    fooFoo($v);
                    fooFoo($a["k"]);
                    fooFoo($o->p);
                    fooFoo(A::$s);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classExistsInAFormTheOperandsDoNotFollowGuardsTheRightOperandAsBefore' => [
                'code' => '<?php
                    function check(): bool {
                        return (bool) class_exists(Optional::class) && Optional::available();
                    }

                    function checkOr(): bool {
                        return !(bool) class_exists(Optional::class) || Optional::available();
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCast'],
                'php_version' => '8.1',
            ],
            'classExistsInAFormTheOperandsDoNotFollowGuardsALaterOperandOfAnd' => [
                'code' => '<?php
                    function castInTheMiddle(bool $b): bool {
                        return $b && (bool) class_exists("Missing\\Klass") && \Missing\Klass::run();
                    }

                    function castFirst(bool $b): bool {
                        return (bool) class_exists("Missing\\Klass") && $b && \Missing\Klass::run();
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCast'],
            ],
            'negatedClassExistsInAFormTheOperandsDoNotFollowGuardsTheRightOperandOfOrInAnIf' => [
                'code' => '<?php
                    function check(bool $a, bool $b, bool $c, bool $d): void {
                        if (!(bool) class_exists(Optional::class) || Optional::available()) {
                            echo "short";
                        }

                        if ($a || $b || $c || !(bool) class_exists(Optional::class) || Optional::available()) {
                            echo "deep";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCast'],
                'php_version' => '8.1',
            ],
            'classExistsAfterUnrelatedAndOperand' => [
                'code' => <<<'PHP'
                    <?php
                    if (rand(0, 1) && class_exists(Foo::class)) {
                        new Foo();
                    }
                    PHP,
            ],
            'classExistsBeforeUnrelatedAndOperand' => [
                'code' => <<<'PHP'
                    <?php
                    if (class_exists(Foo::class) && rand(0, 1)) {
                        new Foo();
                    }
                    PHP,
            ],
            'classExistsBetweenUnrelatedAndOperands' => [
                'code' => <<<'PHP'
                    <?php
                    if (rand(0, 1) && class_exists(Foo::class) && rand(0, 1)) {
                        new Foo();
                    }
                    PHP,
            ],
            'classExistsInElseifAnd' => [
                'code' => <<<'PHP'
                    <?php
                    if (rand(0, 1)) {
                        echo 1;
                    } elseif (rand(0, 1) && class_exists(Foo::class)) {
                        new Foo();
                    }
                    PHP,
            ],
            'classExistsInAndChainExpression' => [
                'code' => <<<'PHP'
                    <?php
                    echo rand(0, 1) && class_exists(Foo::class) && new Foo();
                    PHP,
            ],
            'classExistsInAndTernary' => [
                'code' => <<<'PHP'
                    <?php
                    echo rand(0, 1) && class_exists(Foo::class) ? json_encode(new Foo()) : '';
                    PHP,
            ],
            'internalFunctionsPreferringRefsAcceptAnAssignment' => [
                'code' => '<?php
                    $read = [STDIN];
                    $r = stream_select($read, $w = null, $e = null, 0);',
                'assertions' => [],
            ],
            'socketSelectKeepsOnlyTheReadySockets' => [
                'code' => '<?php
                    function isReadable(Socket $peer): bool {
                        $ready = [$peer];
                        $write = null;
                        $except = null;
                        if (socket_select($ready, $write, $except, 2) === false) {
                            return false;
                        }

                        /** @psalm-check-type-exact $write = null */
                        /** @psalm-check-type-exact $except = null */
                        return $ready !== [];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'socketSelectKeepsTheKeysOfTheSockets' => [
                'code' => '<?php
                    /**
                     * @param array<string, Socket> $read
                     * @param non-empty-list<Socket> $write
                     * @param array{a: Socket, b: Socket}|null $except
                     */
                    function select(array $read, array $write, ?array $except): void {
                        socket_select($read, $write, $except, null);
                        /** @psalm-check-type-exact $read = array<string, Socket> */
                        /** @psalm-check-type-exact $write = array<int<0, max>, Socket> */
                        /** @psalm-check-type-exact $except = array<"a"|"b", Socket>|null */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'socketSelectKeepsAnEmptyArrayEmpty' => [
                'code' => '<?php
                    /** @param list<Socket> $sockets */
                    function takesList(array $sockets): void {}

                    function waitFor(Socket $peer): void {
                        $ready = [$peer];
                        $write = [];
                        $except = null;
                        socket_select($ready, $write, $except, 2);
                        takesList($write);
                        $write[] = $peer;
                        takesList($write);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'socketSelectTakesResourcesBeforePhp80' => [
                'code' => '<?php
                    /** @param resource $peer */
                    function isReadable($peer): bool {
                        $ready = ["peer" => $peer];
                        $write = null;
                        $except = null;
                        socket_select($ready, $write, $except, 2);

                        /** @psalm-check-type-exact $ready = array<"peer", resource> */
                        /** @psalm-check-type-exact $write = null */
                        return $ready !== [];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'socketSelectSetsTheUndefinedVariablesToNull' => [
                'code' => '<?php
                    function waitFor(Socket $peer): void {
                        $ready = [$peer];
                        socket_select($ready, $write, $except, 2);
                        /** @psalm-check-type-exact $write = null */
                        /** @psalm-check-type-exact $except = null */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'socketSelectTypesAMixedArgument' => [
                'code' => '<?php
                    function waitFor(mixed $read): void {
                        $write = null;
                        $except = null;
                        socket_select($read, $write, $except, 2);
                        /** @psalm-check-type-exact $read = array<array-key, Socket>|null */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'socketSelectWritesAPropertyAndAnArrayItem' => [
                'code' => '<?php
                    final class Loop {
                        /** @var array<int, Socket> */
                        public array $read = [];
                    }

                    function isReady(Loop $loop, Socket $peer): bool {
                        $loop->read = [$peer];
                        $sets = ["write" => [$peer]];
                        $except = null;
                        socket_select($loop->read, $sets["write"], $except, 2);

                        return $loop->read !== [] || $sets["write"] !== [];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'existenceChecksOfALowercaseOrLiteralStringKeepTheNameType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param non-empty-lowercase-string $function */
                    function functionOf(string $function): void {
                        if (function_exists($function)) {
                            /** @psalm-check-type-exact $function = callable-string */
                        }
                    }

                    /** @param lowercase-string $class */
                    function classOf(string $class): void {
                        if (class_exists($class)) {
                            /** @psalm-check-type-exact $class = class-string */
                        }
                    }

                    /** @param literal-string $name */
                    function interfaceOf(string $name): void {
                        if (interface_exists($name)) {
                            /** @psalm-check-type-exact $name = interface-string */
                        }
                    }

                    /** @param non-empty-lowercase-string $name */
                    function callableOf(string $name): void {
                        if (is_callable($name)) {
                            /** @psalm-check-type-exact $name = callable-string */
                        }
                    }

                    /** @param non-empty-literal-string $name */
                    function literalCallableOf(string $name): void {
                        if (is_callable($name)) {
                            /** @psalm-check-type-exact $name = callable-string */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'zeroIsANonEmptyLowercaseString' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param non-empty-lowercase-string $s */
                    function takesNonEmptyLowercase(string $s): void {}

                    takesNonEmptyLowercase('0');
                    takesNonEmptyLowercase('a');
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyExistsOfAnUnknownOrDynamicPropertyIsNotReported' => [
                'code' => '<?php
                    class Page {
                        public string $title = "";
                    }

                    function check(Page $page, object $object, string $name): void {
                        if (property_exists($page, "missing")) {
                            echo "dynamic";
                        }

                        if (property_exists($page, $name)) {
                            echo "named";
                        }

                        if (property_exists($object, "title")) {
                            echo "object";
                        }

                        if (property_exists(Page::class, "title") || property_exists("Other", "title")) {
                            echo "class name";
                        }
                    }',
            ],
            'arrayFilterWithAStringCallableNarrowsTheResultOfACall' => [
                'code' => '<?php
                    /** @return list<object|null> */
                    function objects(): array {
                        return [];
                    }

                    /** @return list<int|string|null> */
                    function scalars(): array {
                        return [];
                    }

                    $objects = array_values(array_filter(objects(), "is_object"));
                    $ints = array_filter(scalars(), "is_int");
                    $unchanged = array_filter(objects(), "boolval");',
                'assertions' => [
                    '$objects===' => 'list<object>',
                    '$ints===' => 'array<int<0, max>, int>',
                    '$unchanged===' => 'array<int<0, max>, null|object>',
                ],
            ],
            'fcloseTakesTheStandardStreamConstants' => [
                'code' => '<?php
                    fclose(STDIN);
                    fclose(STDOUT);
                    fclose(STDERR);',
            ],
            'domXPathEvaluateReturnsATypedResult' => [
                'code' => '<?php
                    $xpath = new DOMXPath(new DOMDocument());
                    $value = $xpath->evaluate("count(//a)");

                    if (is_numeric($value)) {
                        echo "number";
                    }

                    if (is_string($value)) {
                        echo "string";
                    }

                    if ($value instanceof DOMNodeList) {
                        echo "nodes";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'domXPathQueryOfAnExpressionWithoutTheNamespaceAxisReturnsNoNamespaceNodes' => [
                'code' => '<?php
                    final class Path extends DOMXPath {}

                    function texts(DOMXPath $xpath, Path $path, string $any, bool $flag): void {
                        foreach ($xpath->query("//a") as $node) {
                            echo $node->textContent;
                        }

                        $nodes = $xpath->query($flag ? "//a" : "//b");
                        $ofASubclass = $path->query("//a");
                        $namespaces = $xpath->query("//namespace::*");
                        $namespaceUri = $xpath->query("//*[namespace-uri()=\'urn:x\']");
                        $spacedAxis = $xpath->query("//namespace :: *");
                        $unknown = $xpath->query($any);
                        /** @psalm-check-type-exact $nodes = DOMNodeList<DOMNode>|false */
                        /** @psalm-check-type-exact $ofASubclass = DOMNodeList<DOMNode>|false */
                        /** @psalm-check-type-exact $namespaces = DOMNodeList<DOMNameSpaceNode|DOMNode>|false */
                        /** @psalm-check-type-exact $namespaceUri = DOMNodeList<DOMNode>|false */
                        /** @psalm-check-type-exact $spacedAxis = DOMNodeList<DOMNameSpaceNode|DOMNode>|false */
                        /** @psalm-check-type-exact $unknown = DOMNodeList<DOMNameSpaceNode|DOMNode>|false */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'filterVarIntWithFloatLiteralsOutsideTheRangeOfAnInt' => [
                'code' => '<?php
                    $big = filter_var(1e30, FILTER_VALIDATE_INT);
                    $notANumber = filter_var(NAN, FILTER_VALIDATE_INT);
                    $whole = filter_var(5.0, FILTER_VALIDATE_INT);
                    $bigMin = filter_var(5, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1e30]]);
                    $notANumberMax = filter_var(5, FILTER_VALIDATE_INT, ["options" => ["max_range" => NAN]]);
                    $knownMinAndNotANumberMax = filter_var(
                        5,
                        FILTER_VALIDATE_INT,
                        ["options" => ["min_range" => 0, "max_range" => NAN]],
                    );
                    $bigMinAndKnownMax = filter_var(
                        5,
                        FILTER_VALIDATE_INT,
                        ["options" => ["min_range" => 1e30, "max_range" => 10]],
                    );
                    $knownRange = filter_var(5, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0, "max_range" => 10]]);',
                'assertions' => [
                    '$big===' => 'false',
                    '$notANumber===' => 'false',
                    '$whole===' => '5',
                    '$bigMin===' => 'false|int',
                    '$notANumberMax===' => 'false|int',
                    '$knownMinAndNotANumberMax===' => 'false|int',
                    '$bigMinAndKnownMax===' => 'false|int',
                    '$knownRange===' => '5',
                ],
            ],
            'filterVarWithANonLiteralBound' => [
                'code' => '<?php
                    function f(int $min): void {
                        $int = filter_var("3", FILTER_VALIDATE_INT, ["options" => ["min_range" => $min, "max_range" => 10]]);
                        /** @psalm-check-type-exact $int = false|int<min, 10> */
                    }',
            ],
            'filterVarFloatWithANonLiteralBound' => [
                'code' => '<?php
                    function f(float $max): void {
                        $float = filter_var(3.5, FILTER_VALIDATE_FLOAT, ["options" => ["min_range" => 1, "max_range" => $max]]);
                        /** @psalm-check-type-exact $float = false|float */
                    }',
            ],
            'filterVarWithANonLiteralBoundKeepsTheOtherOne' => [
                'code' => '<?php
                    function f(string $raw, int $bound): void {
                        $min = filter_var($raw, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => $bound]]);
                        $default = filter_var($raw, FILTER_VALIDATE_INT, ["options" => ["default" => 1, "min_range" => 1, "max_range" => $bound]]);
                        $out = filter_var("20", FILTER_VALIDATE_INT, ["options" => ["min_range" => $bound, "max_range" => 10]]);
                        $float_out = filter_var(0.5, FILTER_VALIDATE_FLOAT, ["options" => ["min_range" => 1, "max_range" => $bound]]);
                        /** @psalm-check-type-exact $min = false|int<1, max> */
                        /** @psalm-check-type-exact $default = int<1, max> */
                        /** @psalm-check-type-exact $out = false */
                        /** @psalm-check-type-exact $float_out = false */
                    }',
            ],
            'filterVarOfAnIntRangeKeepsWhatIsInTheRange' => [
                'code' => '<?php
                    /**
                     * @param int<2, 5> $int
                     */
                    function f(int $int, int $bound): void {
                        $inside = filter_var($int, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1, "max_range" => 9]]);
                        $across = filter_var($int, FILTER_VALIDATE_INT, ["options" => ["min_range" => 3]]);
                        $outside = filter_var($int, FILTER_VALIDATE_INT, ["options" => ["min_range" => 6]]);
                        $unknown = filter_var($int, FILTER_VALIDATE_INT, ["options" => ["min_range" => $bound]]);
                        $float = filter_var($int, FILTER_VALIDATE_FLOAT, ["options" => ["min_range" => 1.5]]);
                        /** @psalm-check-type-exact $inside = int<2, 5> */
                        /** @psalm-check-type-exact $across = false|int<3, 5> */
                        /** @psalm-check-type-exact $outside = false */
                        /** @psalm-check-type-exact $unknown = false|int<2, 5> */
                        /** @psalm-check-type-exact $float = float */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'filterVarOnALiteralUsesTheFlagsOfTheCall' => [
                'code' => '<?php
                    $hex = filter_var("0x1A", FILTER_VALIDATE_INT, FILTER_FLAG_ALLOW_HEX);
                    $octal = filter_var("0755", FILTER_VALIDATE_INT, ["flags" => FILTER_FLAG_ALLOW_OCTAL]);
                    $hexWithOctalFlag = filter_var("0x1A", FILTER_VALIDATE_INT, FILTER_FLAG_ALLOW_OCTAL);
                    $notOctal = filter_var(
                        "0799",
                        FILTER_VALIDATE_INT,
                        FILTER_FLAG_ALLOW_OCTAL | FILTER_NULL_ON_FAILURE,
                    );
                    $hexOutOfRange = filter_var(
                        "0x1A",
                        FILTER_VALIDATE_INT,
                        ["flags" => FILTER_FLAG_ALLOW_HEX, "options" => ["min_range" => 0, "max_range" => 10]],
                    );
                    $hexInArray = filter_var("0x1A", FILTER_VALIDATE_INT, FILTER_FLAG_ALLOW_HEX | FILTER_FORCE_ARRAY);
                    $thousand = filter_var("1,000.5", FILTER_VALIDATE_FLOAT, FILTER_FLAG_ALLOW_THOUSAND);
                    $fraction = filter_var("12.50 EUR", FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
                    $fractionOfFloat = filter_var(1.5, FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
                    $scientific = filter_var("1e3x", FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_SCIENTIFIC);
                    $thousandKept = filter_var("1,000.5", FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_THOUSAND);
                    $hexWithoutFlag = filter_var("0x1A", FILTER_VALIDATE_INT);
                    $thousandWithoutFlag = filter_var("1,000.5", FILTER_VALIDATE_FLOAT);
                    $fractionWithoutFlag = filter_var("12.50 EUR", FILTER_SANITIZE_NUMBER_FLOAT);',
                'assertions' => [
                    '$hex===' => '26',
                    '$octal===' => '493',
                    '$hexWithOctalFlag===' => 'false',
                    '$notOctal===' => 'null',
                    '$hexOutOfRange===' => 'false',
                    '$hexInArray===' => 'list{26}',
                    '$thousand===' => 'float(1000.5)',
                    '$fraction===' => "'12.50'",
                    '$fractionOfFloat===' => "'1.5'",
                    '$scientific===' => "'1e3'",
                    '$thousandKept===' => "'1,0005'",
                    '$hexWithoutFlag===' => 'false',
                    '$thousandWithoutFlag===' => 'false',
                    '$fractionWithoutFlag===' => "'1250'",
                ],
            ],
            'filterVarFloatUsesTheDecimalOption' => [
                'code' => '<?php
                    $separator = rand(0, 1) ? "." : ",";
                    $float = (float) rand();
                    /** @var list<"1,5"|"2,5"> $list */
                    $list = [];
                    /** @var array<string, "1,5"> $map */
                    $map = [];
                    /** @var list{"1,5", ...<"2,5">} $unsealedList */
                    $unsealedList = ["1,5"];
                    $maybeMin = ["decimal" => ","];
                    if (rand(0, 1)) {
                        $maybeMin["min_range"] = 1;
                    }

                    $comma = filter_var("1,5", FILTER_VALIDATE_FLOAT, ["options" => ["decimal" => ","]]);
                    $dot = filter_var("1.5", FILTER_VALIDATE_FLOAT, ["options" => ["decimal" => ","]]);
                    $thousand = filter_var(
                        "1.000,5",
                        FILTER_VALIDATE_FLOAT,
                        ["flags" => FILTER_FLAG_ALLOW_THOUSAND, "options" => ["decimal" => ","]],
                    );
                    $belowMin = filter_var(
                        "1,5",
                        FILTER_VALIDATE_FLOAT,
                        ["options" => ["decimal" => ",", "min_range" => 2]],
                    );
                    $unknown = filter_var("1,5", FILTER_VALIDATE_FLOAT, ["options" => ["decimal" => $separator]]);
                    $floatLiteral = filter_var(1.5, FILTER_VALIDATE_FLOAT, ["options" => ["decimal" => ","]]);
                    $wholeFloatLiteral = filter_var(2.0, FILTER_VALIDATE_FLOAT, ["options" => ["decimal" => ","]]);
                    $floatLiteralUnknown = filter_var(
                        1.5,
                        FILTER_VALIDATE_FLOAT,
                        ["options" => ["decimal" => $separator]],
                    );
                    $anyFloat = filter_var($float, FILTER_VALIDATE_FLOAT, ["options" => ["decimal" => ","]]);
                    $anyFloatWithDot = filter_var($float, FILTER_VALIDATE_FLOAT, ["options" => ["decimal" => "."]]);
                    $shape = filter_var(
                        ["a" => "1,5"],
                        FILTER_VALIDATE_FLOAT,
                        ["flags" => FILTER_REQUIRE_ARRAY, "options" => ["decimal" => ","]],
                    );
                    $filteredList = filter_var(
                        $list,
                        FILTER_VALIDATE_FLOAT,
                        ["flags" => FILTER_REQUIRE_ARRAY, "options" => ["decimal" => ","]],
                    );
                    $filteredMap = filter_var(
                        $map,
                        FILTER_VALIDATE_FLOAT,
                        ["flags" => FILTER_REQUIRE_ARRAY, "options" => ["decimal" => ","]],
                    );
                    $filteredUnsealedList = filter_var(
                        $unsealedList,
                        FILTER_VALIDATE_FLOAT,
                        ["flags" => FILTER_REQUIRE_ARRAY, "options" => ["decimal" => ","]],
                    );
                    $unknownRange = filter_var("1,5", FILTER_VALIDATE_FLOAT, ["options" => $maybeMin]);
                    $fromInput = filter_input(
                        INPUT_SERVER,
                        "REQUEST_TIME_FLOAT",
                        FILTER_VALIDATE_FLOAT,
                        ["options" => ["decimal" => ","]],
                    );',
                'assertions' => [
                    '$comma===' => 'float(1.5)',
                    '$dot===' => 'false',
                    '$thousand===' => 'float(1000.5)',
                    '$belowMin===' => 'false',
                    '$unknown===' => 'false|float',
                    '$floatLiteral===' => 'false',
                    '$wholeFloatLiteral===' => 'float(2)',
                    '$floatLiteralUnknown===' => 'false|float',
                    '$anyFloat===' => 'false|float',
                    '$anyFloatWithDot===' => 'float',
                    '$shape===' => 'array{a: float(1.5)}',
                    '$filteredList===' => 'list<float(1.5)|float(2.5)>',
                    '$filteredMap===' => 'array<string, float(1.5)>',
                    '$filteredUnsealedList===' => 'list{float(1.5), ...<float(2.5)>}',
                    '$unknownRange===' => 'false|float',
                    '$fromInput===' => 'false|float|null',
                ],
            ],

            'multibyteLiteralArgument' => [
                'code' => '<?php
                    function startsWithGreeting(string $s): bool {
                        return str_starts_with($s, "здравствуй");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classHierarchyFunctionsOfAnObjectNeverReturnFalse' => [
                'code' => '<?php
                    /** @var mixed $mixed */
                    $mixed = null;
                    /** @var object $object */
                    $object = new stdClass();
                    /** @var string $string */
                    $string = "";
                    /** @var object|string $either */
                    $either = "";
                    /** @var bool $autoload */
                    $autoload = true;

                    if (!is_object($mixed)) {
                        throw new Exception();
                    }

                    $parents = class_parents($mixed);
                    $interfaces = class_implements($object, $autoload);
                    $traits = class_uses(object_or_class: $object, autoload: false);
                    $parents_of_name = class_parents($string);
                    $interfaces_of_name = class_implements($string, false);
                    $traits_of_name = class_uses($string);
                    $parents_of_either = class_parents($either);',
                'assertions' => [
                    '$parents===' => 'array<class-string, class-string>',
                    '$interfaces===' => 'array<interface-string, interface-string>',
                    '$traits===' => 'array<trait-string, trait-string>',
                    '$parents_of_name===' => 'array<class-string, class-string>|false',
                    '$interfaces_of_name===' => 'array<interface-string, interface-string>|false',
                    '$traits_of_name===' => 'array<trait-string, trait-string>|false',
                    '$parents_of_either===' => 'array<class-string, class-string>|false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classHierarchyFunctionsOfAClassNameAreNotPossiblyFalseArguments' => [
                'code' => '<?php
                    interface I {}

                    /** @param class-string $class */
                    function f(string $class): bool {
                        return in_array(I::class, class_implements($class), true)
                            || in_array(I::class, class_parents($class), true)
                            || in_array(I::class, class_uses($class), true);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'substrOfANonEmptyStringFromItsStart' => [
                'code' => '<?php
                    /** @var non-empty-string $in */
                    $in = "a";
                    /** @var string $any */
                    $any = "";
                    /** @var int $int */
                    $int = 1;
                    /** @var int<1, max> $positive */
                    $positive = 1;
                    /** @var int<min, -1> $negative */
                    $negative = -1;
                    /** @var int<0, max> $not_negative */
                    $not_negative = 0;
                    /** @var int<min, 0> $not_positive */
                    $not_positive = 0;

                    $prefix = substr($in, 0, 4);
                    $tail = substr($in, -3);
                    $whole = substr($in, 0);
                    $explicit_null = substr($in, 0, null);
                    $dynamic_length = substr($in, 0, $positive);
                    $dynamic_offset = substr($in, $not_positive, 2);
                    $literal = substr("abc", 0, 2);

                    $zero_length = substr($in, 0, 0);
                    $unknown_length = substr($in, 0, $int);
                    $not_negative_length = substr($in, 0, $not_negative);
                    $negative_length = substr($in, 0, $negative);
                    $later_offset = substr($in, 1, 4);
                    $unknown_offset = substr($in, $int, 4);
                    $positive_offset = substr($in, $positive, 4);
                    $maybe_empty_input = substr($any, 0, 4);
                    $empty_literal = substr("", 0, 4);',
                'assertions' => [
                    '$prefix===' => 'non-empty-string',
                    '$tail===' => 'non-empty-string',
                    '$whole===' => 'non-empty-string',
                    '$explicit_null===' => 'non-empty-string',
                    '$dynamic_length===' => 'non-empty-string',
                    '$dynamic_offset===' => 'non-empty-string',
                    '$literal===' => "'ab'",
                    '$zero_length===' => 'string',
                    '$unknown_length===' => 'string',
                    '$not_negative_length===' => 'string',
                    '$negative_length===' => 'string',
                    '$later_offset===' => 'string',
                    '$unknown_offset===' => 'string',
                    '$positive_offset===' => 'string',
                    '$maybe_empty_input===' => 'string',
                    '$empty_literal===' => "''",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'substrBeforePhp8CanReturnFalse' => [
                'code' => '<?php
                    /** @var non-empty-string $in */
                    $in = "a";
                    $prefix = substr($in, 0, 4);',
                'assertions' => [
                    '$prefix===' => 'false|string',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'errorGetLastHasBacktraceSincePhp85' => [
                'code' => '<?php
                    $error = error_get_last();',
                'assertions' => [
                    '$error===' => 'array{file: string, line: int, message: string, trace?: list<array{args?: list<mixed>, class?: class-string, file?: string, function: string, line?: int, object?: object, type?: string}>, type: int}|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'errorGetLastHasNoBacktraceBeforePhp85' => [
                'code' => '<?php
                    $error = error_get_last();',
                'assertions' => [
                    '$error===' => 'array{file: string, line: int, message: string, type: int}|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'peclFunctionsOfExtensionsThePhp86ImageLacks' => [
                'code' => '<?php
                    $session = ssh2_connect("example.com", 22);
                    $version = swoole_version();
                    $string = _string("abc");
                    $serialized = igbinary_serialize([1]);',
                'assertions' => [
                    '$version===' => 'string',
                    '$string===' => 'Swoole\StringObject',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.6',
            ],
            'clampOfIntegers' => [
                'code' => '<?php
                    /** @var int $i */;
                    $result = clamp($i, 0, 100);',
                'assertions' => [
                    '$result===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'clampOfFloats' => [
                'code' => '<?php
                    /** @var float $f */;
                    $result = clamp($f, 0.0, 1.0);',
                'assertions' => [
                    '$result===' => 'float',
                ],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'clampOfMixedIntAndFloat' => [
                'code' => '<?php
                    /** @var int $i */;
                    /** @var float $f */;
                    $result = clamp($i, 0.5, $f);',
                'assertions' => [
                    '$result===' => 'float|int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'clampOfObjects' => [
                'code' => '<?php
                    $d = new DateTimeImmutable();
                    $min = new DateTimeImmutable("yesterday");
                    $max = new DateTimeImmutable("tomorrow");
                    $result = clamp($d, $min, $max);',
                'assertions' => [
                    '$result===' => 'DateTimeImmutable',
                ],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'clampOfStrings' => [
                'code' => '<?php
                    /** @var string $s */;
                    $result = clamp($s, "a", "z");',
                'assertions' => [
                    '$result===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'callTemplatedFunctionWithUnionArgument' => [
                'code' => '<?php
                    /** @template T */
                    interface Message {}

                    /** @implements Message<int> */
                    final class FirstMessage implements Message {}

                    /** @implements Message<int> */
                    final class SecondMessage implements Message {}

                    /**
                     * @template T
                     * @param Message<T> $msg
                     */
                    function test(Message $msg): void {}

                    /** @var FirstMessage|SecondMessage $message */;
                    test($message);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callFunctionWithTemplateClassStringWillNotFail' => [
                'code' => '<?php
                    /** @param class-string<SplFixedArray<string>> $classString */
                    function acceptTemplatedClassString(string $classString): void
                    {
                    }

                    /** @param class-string<SplFixedArray<string>> $classString */
                    function app(string $classString): void
                    {
                        acceptTemplatedClassString($classString);
                    }',
            ],
            'inferGenericListFromTuple' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @param list<A> $list
                     * @return list<A>
                     */
                    function testList(array $list): array { return $list; }
                    /**
                     * @template A
                     * @param non-empty-list<A> $list
                     * @return non-empty-list<A>
                     */
                    function testNonEmptyList(array $list): array { return $list; }
                    /**
                     * @template A of list<mixed>
                     * @param A $list
                     * @return A
                     */
                    function testGenericList(array $list): array { return $list; }
                    $list = testList([1, 2, 3]);
                    $nonEmptyList = testNonEmptyList([1, 2, 3]);
                    $genericList = testGenericList([1, 2, 3]);',
                'assertions' => [
                    '$list===' => 'list<1|2|3>',
                    '$nonEmptyList===' => 'non-empty-list<1|2|3>',
                    '$genericList===' => 'list{1, 2, 3}',
                ],
            ],
            'inferIterableFromTraversable' => [
                'code' => '<?php
                    /**
                     * @return SplFixedArray<string>
                     */
                    function getStrings(): SplFixedArray
                    {
                        return SplFixedArray::fromArray(["fst", "snd", "thr"]);
                    }
                    /**
                     * @return SplFixedArray<int>
                     */
                    function getIntegers(): SplFixedArray
                    {
                        return SplFixedArray::fromArray([1, 2, 3]);
                    }
                    /**
                     * @template K
                     * @template A
                     * @template B
                     * @param iterable<K, A> $lhs
                     * @param iterable<K, B> $rhs
                     * @return iterable<K, A|B>
                     */
                    function mergeIterable(iterable $lhs, iterable $rhs): iterable
                    {
                        foreach ($lhs as $k => $v) { yield $k => $v; }
                        foreach ($rhs as $k => $v) { yield $k => $v; }
                    }
                    $iterable = mergeIterable(getStrings(), getIntegers());',
                'assertions' => [
                    '$iterable===' => 'iterable<int, int|string>',
                ],
            ],
            'inferTypeFromAnonymousObjectWithTemplatedProperty' => [
                'code' => '<?php
                    /** @template T */
                    final class Value
                    {
                        /** @param T $value */
                        public function __construct(public readonly mixed $value) {}
                    }
                    /**
                     * @template T
                     * @param object{value: T} $object
                     * @return T
                     */
                    function getValue(object $object): mixed
                    {
                        return $object->value;
                    }
                    /**
                     * @template T
                     * @param object{value: object{value: T}} $object
                     * @return T
                     */
                    function getNestedValue(object $object): mixed
                    {
                        return $object->value->value;
                    }
                    $object = new Value(new Value(42));
                    $value = getValue($object);
                    $nestedValue = getNestedValue($object);',
                'assertions' => [
                    '$value===' => 'Value<42>',
                    '$nestedValue===' => '42',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'paramDefaultNewObjectImplementingInterface' => [
                'code' => '<?php
                    function f(Traversable $p = new ArrayObject()): void {}
                    function g(Countable&Traversable $p = new ArrayObject()): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'paramDefaultNonFinalClassMayImplementInterface' => [
                'code' => '<?php
                    interface I {}
                    class Foo {}
                    class Impl extends Foo implements I {}
                    /** @var Foo */
                    const C = new Impl();
                    function f(I $p = C): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inferTypeFromAnonymousObjectWithTemplatedPropertyFromTemplatedAncestor' => [
                'code' => '<?php
                    /** @template T */
                    abstract class AbstractValue
                    {
                        /** @param T $value */
                        public function __construct(public readonly mixed $value) {}
                    }
                    /**
                     * @template TValue
                     * @extends AbstractValue<TValue>
                     */
                    final class ConcreteValue extends AbstractValue
                    {
                        /**
                         * @param TValue $value
                         */
                        public function __construct(mixed $value)
                        {
                            parent::__construct($value);
                        }
                    }
                    /**
                     * @template T
                     * @param object{value: T} $object
                     * @return T
                     */
                    function getValue(object $object): mixed
                    {
                        return $object->value;
                    }
                    /**
                     * @template T
                     * @param object{value: object{value: T}} $object
                     * @return T
                     */
                    function getNestedValue(object $object): mixed
                    {
                        return $object->value->value;
                    }
                    $object = new ConcreteValue(new ConcreteValue(42));
                    $value = getValue($object);
                    $nestedValue = getNestedValue($object);',
                'assertions' => [
                    '$value===' => 'ConcreteValue<42>',
                    '$nestedValue===' => '42',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inferTypeFromAnonymousObjectWithTemplatedPropertyFromConcreteAncestor' => [
                'code' => '<?php
                    /** @template T */
                    abstract class AbstractValue
                    {
                        /** @param T $value */
                        public function __construct(public readonly mixed $value) {}
                    }
                    /** @extends AbstractValue<int> */
                    final class IntValue extends AbstractValue {}
                    final class Nested
                    {
                        public function __construct(public readonly IntValue $value) {}
                    }
                    /**
                     * @template T
                     * @param object{value: T} $object
                     * @return T
                     */
                    function getValue(object $object): mixed
                    {
                        return $object->value;
                    }
                    /**
                     * @template T
                     * @param object{value: object{value: T}} $object
                     * @return T
                     */
                    function getNestedValue(object $object): mixed
                    {
                        return $object->value->value;
                    }
                    $object = new Nested(new IntValue(42));
                    $value = getValue($object);
                    $nestedValue = getNestedValue($object);',
                'assertions' => [
                    '$value===' => 'IntValue',
                    '$nestedValue===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'countShapedArrays' => [
                'code' => '<?php
                    /** @var array{a?: int} */
                    $a = [];
                    $aCount = count($a);

                    /** @var array{a: int} */
                    $b = [];
                    $bCount = count($b);

                    /** @var array{a: int, b?: int} */
                    $c = [];
                    $cCount = count($c);

                    /** @var array{a: int}&array */
                    $d = [];
                    $dCount = count($d);

                    /** @var list{0?: int} */
                    $e = [];
                    $eCount = count($e);

                    /** @var list{int} */
                    $f = [];
                    $fCount = count($f);

                    /** @var list{0: int, 1?: int} */
                    $g = [];
                    $gCount = count($g);

                    /** @var list{0: int, 1?: int}&array */
                    $h = [];
                    $hCount = count($h);',
                'assertions' => [
                    '$aCount===' => 'int<0, 1>',
                    '$bCount===' => '1',
                    '$cCount===' => 'int<1, 2>',
                    '$dCount===' => 'int<1, max>',
                    '$eCount===' => 'int<0, 1>',
                    '$fCount===' => '1',
                    '$gCount===' => 'int<1, 2>',
                    '$hCount===' => 'int<1, max>',
                ],
            ],
            'preg_grep' => [
                'code' => '<?php
                  /**
                   * @param array<int,string> $strings
                   * @return array<int,string>
                   */
                  function filter(array $strings): array {
                     return preg_grep("/search/", $strings, PREG_GREP_INVERT);
                  }
                ',
            ],
            'pregGrepCanReturnFalse' => [
                'code' => '<?php
                    $rc = preg_grep("/^foo/i", ["foobar", "toobar"]);

                    if ($rc === false) {
                        $r = null;
                    } else {
                        $r = $rc;
                    }',
                'assertions' => [
                    '$rc===' => 'array<int<0, 1>, string>|false',
                    '$r===' => 'array<int<0, 1>, string>|null',
                ],
            ],
            'callMapFunctionsThatFailCanReturnFalse' => [
                'code' => '<?php
                    $usage = getrusage();
                    if ($usage === false) {
                        exit(1);
                    }

                    $hash = hash_hmac_file("sha256", "missing-file", "key");
                    if ($hash === false) {
                        exit(1);
                    }

                    $protocol = getprotobynumber(999);
                    if ($protocol === false) {
                        exit(1);
                    }

                    $extension = image_type_to_extension(5000);
                    if ($extension === false) {
                        exit(1);
                    }

                    $file = fopen("php://memory", "r+");
                    if ($file !== false && fscanf($file, "%d") === false) {
                        exit(1);
                    }

                    $decoded = convert_uudecode("not uuencoded");
                    if ($decoded === false) {
                        exit(1);
                    }

                    function download(FTP\Connection $ftp): int {
                        $status = ftp_nb_get($ftp, "local", "remote");
                        if ($status === false) {
                            exit(1);
                        }
                        return $status;
                    }

                    function upload(FTP\Connection $ftp): int {
                        $status = ftp_nb_put($ftp, "remote", "local");
                        if ($status === false) {
                            exit(1);
                        }
                        return $status;
                    }',
                'assertions' => [
                    '$usage===' => 'array<array-key, mixed>',
                    '$hash===' => 'non-empty-string',
                    '$protocol===' => 'string',
                    '$extension===' => 'string',
                    '$decoded===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'callMapFunctionsThatFailCanReturnFalseBeforePhp8' => [
                'code' => '<?php
                    $usage = getrusage();
                    $year = idate("Y");
                    $document = tidy_parse_string("<p>");
                    $file = fopen("php://memory", "r+");
                    $values = $file === false ? null : fscanf($file, "%d");',
                'assertions' => [
                    '$usage===' => 'array<array-key, mixed>|false',
                    '$year===' => 'false|int',
                    '$document===' => 'false|tidy',
                    '$values===' => 'false|list<mixed>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'callMapFunctionReturnsFalseFromThePhpVersionThatAddsIt' => [
                'code' => '<?php
                    function f(XMLParser $parser): void {
                        $count = xml_parse_into_struct($parser, "<a/>", $values);
                        /** @psalm-check-type-exact $count = int */
                        $option = xml_parser_get_option($parser, XML_OPTION_SKIP_WHITE);
                        /** @psalm-check-type-exact $option = int|string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callMapFunctionReturnsFalseOnThePhpVersionsThatHaveIt' => [
                'code' => '<?php
                    function f(XMLParser $parser): void {
                        $count = xml_parse_into_struct($parser, "<a/>", $values);
                        /** @psalm-check-type-exact $count = false|int */
                        $option = xml_parser_get_option($parser, XML_OPTION_SKIP_WHITE);
                        /** @psalm-check-type-exact $option = bool|int|string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'typedArrayWithDefault' => [
                'code' => '<?php
                    class A {}

                    /** @param array<A> $a */
                    function fooFoo(array $a = []): void {

                    }',
            ],
            'abs' => [
                'code' => '<?php
                    $a = abs(-5);
                    $b = abs(-7.5);
                    $c = $_GET["c"];
                    $c = is_numeric($c) ? abs($c) : null;',
                'assertions' => [
                    '$a===' => '5',
                    '$b===' => 'float(7.5)',
                    '$c' => 'float|int<0, max>|null',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
            ],
            'validDocblockParamDefault' => [
                'code' => '<?php
                    /**
                     * @param  int|false $p
                     * @return void
                     */
                    function f($p = false) {}',
            ],
            'byRefNewString' => [
                'code' => '<?php
                    function fooFoo(?string &$v): void {}
                    fooFoo($a);',
            ],
            'byRefVariableFunctionExistingArray' => [
                'code' => '<?php
                    $arr = [];
                    function fooFoo(array &$v): void {}
                    $function = "fooFoo";
                    $function($arr);
                    if ($arr) {}',
            ],
            'byRefProperty' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public $foo = "hello";
                    }

                    $a = new A();

                    function fooFoo(string &$v): void {}

                    fooFoo($a->foo);',
            ],
            'namespaced' => [
                'code' => '<?php
                    namespace A;

                    /** @return void */
                    function f(int $p) {}
                    f(5);',
            ],
            'namespacedRootFunctionCall' => [
                'code' => '<?php
                    namespace {
                        /** @return void */
                        function foo() { }
                    }
                    namespace A\B\C {
                        foo();
                    }',
            ],
            'namespacedAliasedFunctionCall' => [
                'code' => '<?php
                    namespace Aye {
                        /** @return void */
                        function foo() { }
                    }
                    namespace Bee {
                        use Aye as A;

                        A\foo();
                    }',
            ],
            'noRedundantConditionAfterArrayObjectCountCheck' => [
                'code' => '<?php
                    /** @var ArrayObject<int, int> */
                    $a = [];
                    $b = 5;
                    if (count($a)) {}',
            ],
            'noRedundantConditionAfterMixedOrEmptyArrayCountCheck' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        $a = $GLOBALS["s"] ?: [];
                        if (count($a)) {}
                        if (!count($a)) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
            ],
            'noRedundantErrorForCallableStrToLower' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var callable-string */
                    $function = "strlen";
                    strtolower($function);
                PHP,
            ],
            'objectLikeArrayAssignmentInConditional' => [
                'code' => '<?php
                    $a = [];

                    if (rand(0, 1)) {
                        $a["a"] = 5;
                    }

                    if (count($a)) {}
                    if (!count($a)) {}',
            ],
            'noRedundantConditionAfterCheckingExplodeLength' => [
                'code' => '<?php
                    /** @var string */
                    $s = "hello";
                    $segments = explode(".", $s);
                    if (count($segments) === 1) {}',
            ],
            'arrayPopNonEmptyAfterThreeAssertions' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                        /** @var array<int, string> */
                        public $arr = [];
                    }

                    /** @var array<A> */
                    $replacement_stmts = [];

                    if (!$replacement_stmts
                        || !$replacement_stmts[0] instanceof B
                        || count($replacement_stmts[0]->arr) > 1
                    ) {
                        return null;
                    }

                    $b = $replacement_stmts[0]->arr;',
                'assertions' => [
                    '$b' => 'array<int, string>',
                ],
            ],
            'countMoreThan0CanBeInverted' => [
                'code' => '<?php
                    $a = [];

                    if (rand(0, 1)) {
                        $a[] = "hello";
                    }

                    if (count($a) > 0) {
                        exit;
                    }',
                    'assertions' => [
                        '$a' => 'array<never, never>',
                    ],
            ],
            'countCheckOnNonEmptyArray' => [
                'code' => '<?php
                    /** @param non-empty-array<string> $arr */
                    function foo(array $arr): void {
                        if (count($arr) > 5) {}
                    }',
            ],
            'byRefAfterCallable' => [
                'code' => '<?php
                    /**
                     * @param callable $callback
                     * @return void
                     */
                    function route($callback) {
                      if (!is_callable($callback)) {  }
                      $a = preg_match("//", "", $b);
                      if ($b[0]) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedAssignment',
                    'MixedArrayAccess',
                    'RedundantConditionGivenDocblockType',
                ],
            ],
            'ignoreNullablePregReplace' => [
                'code' => '<?php
                    function foo(string $s): string {
                        $s = preg_replace("/hello/", "", $s);
                        if ($s === null) {
                            return "hello";
                        }
                        return $s;
                    }
                    function bar(string $s): string {
                        $s = preg_replace("/hello/", "", $s);
                        return $s;
                    }
                    function bat(string $s): ?string {
                        $s = preg_replace("/hello/", "", $s);
                        return $s;
                    }',
            ],
            'pregReplaceArrayValueType' => [
                'code' => '<?php
                    /**
                     * @param string[] $s
                     * @return string[]
                     */
                    function foo($s): array {
                        return preg_replace("/hello/", "", $s);
                    }',
            ],
            'extractVarCheck' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidReturnType
                     * @return array{a: 15, ...}
                     */
                    function getUnsealedArray() {}
                    function takesString(string $str): void {}

                    $foo = "foo";
                    $a = getUnsealedArray();
                    extract($a);
                    takesString($foo);',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedArgument',
                ],
            ],
            'extractVarCheckValid' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    $foo = "foo";
                    $a = [$foo => 15];
                    extract($a);
                    takesInt($foo);',
            ],
            'possiblyUndefinedVariableAfterExtractCheckedWithIsset' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    /** @param array<string, mixed> $vars */
                    function f(array $vars): void {
                        extract($vars);
                        if (rand(0, 1)) {
                            $a = 1;
                        }
                        if (isset($a)) {
                            takesInt($a);
                        }
                        takesInt($a ?? 0);
                    }',
            ],
            'variableReadAfterAWriteToAVariableVariableMayBeDefined' => [
                'code' => '<?php
                    /** @param array<string> $row */
                    function assigned(array $row): bool {
                        foreach ($row as $column => $value) {
                            $$column = $value;
                        }

                        return isset($id);
                    }

                    function item(string $name): bool {
                        $$name["x"] = 1;

                        return isset($id);
                    }

                    function destructured(string $name): bool {
                        [$$name] = [1];

                        return isset($id);
                    }

                    /** @param list<string> $values */
                    function foreachValue(array $values, string $name): bool {
                        foreach ($values as $$name) {}

                        return isset($id);
                    }

                    function byReference(string $name): bool {
                        preg_match("/a/", "a", $$name);

                        return isset($id);
                    }

                    function itemByReference(string $name): bool {
                        preg_match("/a/", "a", $$name["x"]);

                        return isset($id);
                    }

                    function globalVariable(string $name): bool {
                        global $$name;

                        return isset($id);
                    }

                    function concatenated(string $name): bool {
                        $$name .= "a";

                        return isset($id);
                    }

                    function incremented(string $name): bool {
                        $$name++;

                        return isset($id);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedOperand'],
            ],
            'variableNamedByTheLiteralNameOfAVariableVariableIsDefined' => [
                'code' => '<?php
                    function assigned(string $v): string {
                        $name = "id";
                        $$name = $v;

                        return $id;
                    }

                    function bound(): bool {
                        $name = "id";
                        global $$name;

                        return isset($id);
                    }',
            ],
            'variableReadAfterAReferenceToAVariableVariableMayBeDefined' => [
                'code' => '<?php
                    function f(string $name): bool {
                        $alias = &$$name;

                        return isset($id);
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsupportedReferenceUsage', 'MixedAssignment'],
            ],
            'variableReadInACatchAfterAWriteToAVariableVariableInTheTryMayBeDefined' => [
                'code' => '<?php
                    function f(string $name): bool {
                        try {
                            $$name = 1;
                            throw new RuntimeException();
                        } catch (RuntimeException $e) {
                            return isset($id);
                        }
                    }',
            ],
            'globalOfAVariableVariableInAClosureDoesNotWriteItsReferences' => [
                'code' => '<?php
                    /**
                     * @param array<int> $shared
                     * @psalm-capabilities read-globals
                     */
                    function f(array &$shared, string $name): int {
                        $g = function () use (&$shared, $name): void {
                            global $$name;
                        };
                        $g();

                        return 1;
                    }',
            ],
            'extractKeepsConstants' => [
                'code' => '<?php
                    /** @param array<string, mixed> $vars */
                    function f(array $vars): int {
                        define("STEP", 3);
                        extract($vars);
                        return STEP;
                    }',
            ],
            'extractDefinesAVariableWithANonAsciiName' => [
                'code' => '<?php
                    extract(["été" => 1, "2nd" => 2, "a-b" => 3, 4 => 5]);
                    $summer = $été;',
                'assertions' => [
                    '$summer===' => '1',
                ],
            ],
            'extractSkipExtr' => [
                'code' => '<?php
                    $a = 1;

                    extract(["a" => "x", "b" => "y"], EXTR_SKIP);',
                'assertions' => [
                    '$a===' => '1',
                    '$b===' => '\'y\'',
                ],
            ],
            'extractSkipDefinesAPossiblyUndefinedVariable' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        $a = 1;
                    }

                    extract(["a" => 2], EXTR_SKIP);

                    $b = $a;',
                'assertions' => [
                    '$b===' => '1|2',
                ],
            ],
            'extractInIfDefinesVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string>|null $vars */
                    function inIf(?array $vars): string {
                        if (is_array($vars)) {
                            extract($vars, EXTR_SKIP);
                        }

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractInElseDefinesVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function inElse(bool $flag, array $vars): string {
                        if ($flag) {
                            echo 1;
                        } else {
                            extract($vars);
                        }

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractInElseIfDefinesVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function inElseIf(int $flag, array $vars): string {
                        if ($flag === 1) {
                            echo 1;
                        } elseif ($flag === 2) {
                            extract($vars);
                        }

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractInForeachDefinesVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function inForeach(array $vars): string {
                        foreach ([1, 2] as $_) {
                            extract($vars, EXTR_SKIP);
                        }

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractInWhileDefinesVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function inWhile(array $vars): string {
                        while (rand(0, 1)) {
                            extract($vars, EXTR_SKIP);
                        }

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractInDoWhileDefinesVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function inDoWhile(array $vars): string {
                        do {
                            extract($vars, EXTR_SKIP);
                        } while (rand(0, 1));

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractInSwitchDefinesVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function inSwitch(int $flag, array $vars): string {
                        switch ($flag) {
                            case 1:
                                extract($vars);
                                break;
                            default:
                                echo 1;
                        }

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractInTernaryDefinesVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function inTernary(bool $flag, array $vars): string {
                        $flag ? extract($vars) : 0;

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractInTheOnlyBranchOfATernaryThatCompletesDefinesVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function inTernary(bool $flag, array $vars): string {
                        $flag ? extract($vars) : throw new RuntimeException();

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractInCatchDefinesVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function inCatch(array $vars): string {
                        try {
                            echo rand(0, 1);
                        } catch (Exception $e) {
                            extract($vars, EXTR_SKIP);
                        }

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractInTryDefinesVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function inTry(array $vars): string {
                        try {
                            extract($vars, EXTR_SKIP);
                        } catch (Exception $e) {
                            echo 1;
                        }

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractInFinallyDefinesVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function inFinally(array $vars): string {
                        try {
                            echo 1;
                        } finally {
                            extract($vars, EXTR_SKIP);
                        }

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractInABranchThatLeavesTheIterationDefinesVariablesAfterTheLoop' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function afterBreak(array $vars): string {
                        while (rand(0, 1)) {
                            if (rand(0, 1)) {
                                extract($vars, EXTR_SKIP);
                                break;
                            }
                        }

                        return isset($title) ? (string) $title : 'none';
                    }

                    /** @param array<string, string> $vars */
                    function afterContinue(array $vars): string {
                        foreach ([1, 2] as $_) {
                            if (rand(0, 1)) {
                                extract($vars, EXTR_SKIP);
                                continue;
                            }
                        }

                        return isset($title) ? (string) $title : 'none';
                    }

                    /** @param array<string, string> $vars */
                    function afterSwitchContinue(array $vars, int $flag): string {
                        foreach ([1, 2] as $_) {
                            switch ($flag) {
                                case 1:
                                    extract($vars, EXTR_SKIP);
                                    continue 2;
                                default:
                                    break;
                            }
                        }

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'extractSkipDefinesAVariableOfAPreviousIteration' => [
                'code' => '<?php
                    function f(array $xs): void {
                        foreach ($xs as $_) {
                            extract(["a" => 2], EXTR_SKIP);
                            /** @psalm-check-type-exact $a = 1|2 */;
                            echo $a;
                            $a = 1;
                        }
                    }',
            ],
            'compact' => [
                'code' => '<?php
                    /**
                     * @return array<string, mixed>
                     */
                    function test(): array {
                        return compact(["val"]);
                    }',
            ],
            'compactOfNestedNames' => [
                'code' => '<?php
                    /**
                     * @param list<string> $names
                     * @return array<string, mixed>
                     */
                    function test(array $names): array {
                        return compact("a", ["b", ["c", ["d"]]], [$names, "e"]);
                    }',
            ],
            'objectLikeKeyChecksAgainstGeneric' => [
                'code' => '<?php
                    /**
                     * @param array<string, string> $b
                     */
                    function a($b): string
                    {
                      return $b["a"];
                    }

                    a(["a" => "hello"]);',
            ],
            'objectLikeKeyChecksAgainstTKeyedArray' => [
                'code' => '<?php
                    /**
                     * @param array{a: string} $b
                     */
                    function a($b): string
                    {
                      return $b["a"];
                    }

                    a(["a" => "hello"]);',
            ],
            'getenvCalledWithOtherCasing' => [
                'code' => '<?php
                    $a = getEnv("some_key");
                    $b = GETENV();
                    $c = getenv("some_key", true);',
                'assertions' => [
                    '$a===' => 'false|string',
                    '$b===' => 'array<string, string>',
                    '$c===' => 'false|string',
                ],
                'ignored_issues' => ['WrongCaseFunction'],
            ],
            'functionExistsGuardsTheRightOperandInsideAnotherNarrowingCondition' => [
                'code' => '<?php
                    function a(int $arg): void {
                        if ($arg) {
                            if (function_exists("do_something_a") && rand(0, 1)) {
                                do_something_a("hello");
                            }
                        }
                    }

                    function b(int $arg): void {
                        if (!empty($arg)) {
                            if (function_exists("do_something_b") && do_something_b("hello")) {
                                echo 1;
                            }
                        }
                    }

                    function c(int $arg): void {
                        if ($arg) {
                            if (defined("SOME_MISSING_CONSTANT") && SOME_MISSING_CONSTANT) {
                                echo 1;
                            }
                        }
                    }',
            ],
            'functionExistsGuardsTheLaterOperandsOutsideAnIf' => [
                'code' => '<?php
                    function last_check(?string $s): bool {
                        return $s !== null && function_exists("do_something_a") && do_something_a($s);
                    }

                    function first_check(bool $b): bool {
                        return function_exists("do_something_b") && $b && do_something_b();
                    }

                    function callable_check(bool $b): bool {
                        return is_callable("do_something_c") && $b && do_something_c();
                    }

                    function negated_flag(bool $b, bool $c): bool {
                        return !$b && function_exists("do_something_d") && $c && do_something_d();
                    }

                    function negated_chain(?string $s): bool {
                        return !($s !== null && function_exists("do_something_e") && do_something_e($s));
                    }

                    function unrelated_negated_check(): bool {
                        return !function_exists("do_something_f") && function_exists("do_something_g") && do_something_g();
                    }

                    function constant_check(?string $s): bool {
                        return $s !== null && defined("SOME_MISSING_CONSTANT") && SOME_MISSING_CONSTANT === 1;
                    }',
            ],
            'functionExistsGuardsOnlyTheFunctionsItNames' => [
                'code' => '<?php
                    function callable_string(int $arg): void {
                        if (function_exists("guarded_callback")) {
                            array_map("guarded_callback", [1]);
                        }
                    }

                    function namespaced_name(int $arg): void {
                        if ($arg) {
                            if (function_exists("\\guarded_root") && \guarded_root()) {
                                echo 1;
                            }
                        }
                    }

                    function guarded_class(int $arg): void {
                        if ($arg) {
                            if (class_exists("GuardedClass") && GuardedClass::run()) {
                                echo 1;
                            }
                        }
                    }

                    function guarded_class_body(): void {
                        if (class_exists("GuardedBodyClass") && rand(0, 1)) {
                            GuardedBodyClass::run();
                        }
                    }',
            ],
            'functionExistsAndIsCallableGuardTheFunctionsTheVariableNames' => [
                'code' => '<?php
                    /** @param "guarded_a"|"guarded_b" $name */
                    function by_name(string $name): void {
                        if (rand(0, 1)) {
                            /** @psalm-suppress DocblockTypeContradiction */
                            if (function_exists($name)) {
                                guarded_a();
                                guarded_b();
                            }
                        }
                    }

                    function early_return(): void {
                        if (!is_callable("guarded_c")) {
                            return;
                        }

                        guarded_c();
                    }

                    function in_a_branch(): void {
                        if (is_callable("guarded_d")) {
                            guarded_d();
                            array_map("guarded_d", [1]);
                        }

                        echo is_callable("guarded_e") ? (string) guarded_e() : "";
                    }

                    function kept_in_a_variable(): void {
                        $exists = is_callable("guarded_f");

                        if ($exists) {
                            guarded_f();
                        }
                    }

                    function loaded_when_missing(): void {
                        if (!is_callable("guarded_g")) {
                            echo "missing";
                        }

                        guarded_g();
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '7.4',
            ],
            'functionExistsGuardsTheCodeAfterTheIfWhenTheOtherBranchesLeave' => [
                'code' => '<?php
                    function returning(): void {
                        if (function_exists("guarded_a")) {
                            echo "exists";
                        } else {
                            return;
                        }

                        guarded_a();
                    }

                    function throwing(bool $b): void {
                        if (is_callable("guarded_a")) {
                            echo "exists";
                        } elseif ($b) {
                            return;
                        } else {
                            throw new Exception();
                        }

                        guarded_a();
                    }

                    function continuing(): void {
                        foreach ([1, 2] as $_) {
                            if (function_exists("guarded_a")) {
                                echo "exists";
                            } else {
                                continue;
                            }

                            guarded_a();
                        }
                    }

                    function in_a_ternary(): void {
                        echo is_callable("guarded_a") ? "exists" : throw new Exception();
                        guarded_a();
                    }

                    function in_an_elseif(bool $b): void {
                        if ($b) {
                            return;
                        } elseif (function_exists("guarded_a")) {
                            echo "exists";
                        } else {
                            return;
                        }

                        guarded_a();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'functionExistsOfOneOfTwoFunctions' => [
                'code' => '<?php
                    function run(): void {
                        if (function_exists("guarded_a") || function_exists("guarded_b")) {
                            if (function_exists("guarded_a")) {
                                guarded_a();
                            } else {
                                guarded_b();
                            }
                        }
                    }

                    function early_return(): void {
                        if (!is_callable("guarded_a") && !is_callable("guarded_b")) {
                            return;
                        }

                        if (is_callable("guarded_a")) {
                            guarded_a();
                        } else {
                            guarded_b();
                        }
                    }

                    function in_two_branches(): void {
                        if (is_callable("guarded_a")) {
                            echo "a";
                        } elseif (is_callable("guarded_b")) {
                            echo "b";
                        } else {
                            return;
                        }

                        if (is_callable("guarded_a")) {
                            guarded_a();
                        } else {
                            guarded_b();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'getenv' => [
                'code' => '<?php
                    $a = getenv();
                    $b = getenv("some_key");',
                'assertions' => [
                    '$a' => 'array<string, string>',
                    '$b' => 'false|string',
                ],
            ],
            'backtickOperatorIsACallToTheNativeShellExec' => [
                'code' => '<?php
                    namespace Foo;

                    function shell_exec(int $i): int {
                        return $i;
                    }

                    $file = "a";
                    $a = `ls $file`;
                    $b = \shell_exec("ls $file");
                    $c = shell_exec(1);',
                'assertions' => [
                    '$a===' => 'false|null|string',
                    '$b===' => 'false|null|string',
                    '$c===' => 'int',
                ],
                'ignored_issues' => ['DeprecatedSyntax', 'ForbiddenCode'],
            ],
            'ignoreFalsableFileGetContents' => [
                'code' => '<?php
                    function foo(string $s): string {
                        return file_get_contents($s);
                    }
                    function bar(string $s): string {
                        $a = file_get_contents($s);
                        if ($a === false) {
                            return "hello";
                        }
                        return $a;
                    }
                    /**
                     * @return false|string
                     */
                    function bat(string $s) {
                        return file_get_contents($s);
                    }',
            ],
            'fileFunctionsAcceptANullContext' => [
                'code' => '<?php
                    /**
                     * @param resource|null $context
                     * @param resource $finfo
                     *
                     * @psalm-suppress DeprecatedFunction the context of finfo_buffer() is deprecated since PHP 8.5
                     */
                    function f($context, $finfo): void {
                        file_put_contents("a", "b", LOCK_EX, null);
                        copy("a", "b", $context);
                        rename("a", "b", $context);
                        unlink("a", $context);
                        rmdir("a", $context);
                        readfile("a", false, $context);
                        file("a", 0, $context);
                        scandir("a", SCANDIR_SORT_ASCENDING, $context);
                        opendir("a", $context);
                        dir("a", $context);
                        stream_socket_server("tcp://0", $code, $message, STREAM_SERVER_BIND, $context);
                        finfo_file($finfo, "a", 0, $context);
                        finfo_buffer($finfo, "a", 0, $context);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'fileFunctionsAcceptANullContextSincePhp73' => [
                'code' => '<?php
                    /** @param resource|null $context */
                    function f($context): void {
                        copy("a", "b", $context);
                        rename("a", "b", $context);
                        unlink("a", $context);
                        rmdir("a", $context);
                        readfile("a", false, $context);
                        fopen("a", "r", false, $context);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.3',
            ],
            'fileGetContentsParametersBeforePhp80' => [
                'code' => '<?php
                    $a = file_get_contents("foo", false, null, 0, 8);
                    $b = file_get_contents("foo", true);
                    $c = file_get_contents("foo", false, stream_context_create());',
                'assertions' => [
                    '$a' => 'false|string',
                    '$b' => 'false|string',
                    '$c' => 'false|string',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'dateTimeSetParametersBeforePhp80' => [
                'code' => '<?php
                    $date = new DateTime();
                    $a = date_time_set($date, 10, 30);
                    $b = date_time_set($date, 10, 30, 15, 500);',
                'assertions' => [
                    '$a===' => 'DateTime|false',
                    '$b===' => 'DateTime|false',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'gdFunctionsAcceptALoadedFont' => [
                'code' => '<?php
                    $image = imagecreate(10, 10);
                    $font = imageloadfont("a");
                    if ($image && $font) {
                        imagechar($image, $font, 0, 0, "a", 0);
                        imagecharup($image, $font, 0, 0, "a", 0);
                        imagestring($image, $font, 0, 0, "a", 0);
                        imagestringup($image, $font, 0, 0, "a", 0);
                        imagestring($image, 5, 0, 0, "a", 0);
                        echo imagefontwidth($font) + imagefontheight($font) + imagefontwidth(5);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enchantBrokerFreeDictTakesDictionary' => [
                'code' => '<?php
                    function f(EnchantDictionary $dictionary): void {
                        enchant_broker_free_dict($dictionary);
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass', 'DeprecatedFunction'],
                'php_version' => '8.0',
            ],
            'numberFormatterSetSymbolTakesStringBeforePhp80' => [
                'code' => '<?php
                    function euro(NumberFormatter $formatter): void {
                        numfmt_set_symbol($formatter, NumberFormatter::CURRENCY_SYMBOL, "EUR");
                        $formatter->setSymbol(NumberFormatter::CURRENCY_SYMBOL, "EUR");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'functionsReturningAResourceMayFail' => [
                'code' => '<?php
                    $dba = dba_open("a", "c");
                    if ($dba === false) {
                        echo "failed";
                    }
                    $persistent = dba_popen("a", "c");

                    /**
                     * @param resource $odbc
                     * @param resource $zip
                     */
                    function f($odbc, $zip, PDO $pdo): void {
                        $exec = odbc_exec($odbc, "select 1");
                        /** @psalm-check-type-exact $exec = resource|false */;
                        $do = odbc_do($odbc, "select 1");
                        /** @psalm-check-type-exact $do = resource|false */;
                        $types = odbc_gettypeinfo($odbc);
                        /** @psalm-check-type-exact $types = resource|false */;
                        $entry = zip_read($zip);
                        /** @psalm-check-type-exact $entry = resource|false */;
                        $lob = $pdo->pgsqlLOBOpen("1", "r");
                        /** @psalm-check-type-exact $lob = resource|false */;
                    }',
                'assertions' => [
                    '$persistent===' => 'false|resource',
                ],
                'ignored_issues' => ['DeprecatedFunction', 'DeprecatedMethod'],
                'php_version' => '8.3',
            ],
            'socketAndXmlParserFunctionsMayFailBeforePhp80' => [
                'code' => '<?php
                    /** @param resource $address */
                    function f($address): void {
                        $bound = socket_addrinfo_bind($address);
                        /** @psalm-check-type-exact $bound = resource|false */;
                        $connected = socket_addrinfo_connect($address);
                        /** @psalm-check-type-exact $connected = resource|false */;
                    }

                    $parser = xml_parser_create("UTF-7");
                    $ns_parser = xml_parser_create_ns("UTF-7");
                    // only an unsupported encoding fails: an unchecked parser is not reported
                    xml_parse(xml_parser_create(), "<a/>");',
                'assertions' => [
                    '$parser===' => 'false|resource',
                    '$ns_parser===' => 'false|resource',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'pdoPgsqlMethodsMayFailAndHaveOptionalParameters' => [
                'code' => '<?php
                    function f(PDO $pdo): void {
                        $oid = $pdo->pgsqlLOBCreate();
                        /** @psalm-check-type-exact $oid = string|false */;
                        if ($oid === false) {
                            echo "failed";
                        }

                        $rows = $pdo->pgsqlCopyToArray("t");
                        /** @psalm-check-type-exact $rows = array<array-key, mixed>|false */;
                        if ($rows === false) {
                            echo "failed";
                        }

                        $pdo->pgsqlCopyToArray(tableName: "t", separator: ",", nullAs: "", fields: null);
                        $pdo->pgsqlCopyFromArray("t", ["1"]);
                        $pdo->pgsqlCopyFromArray(tableName: "t", rows: ["1"], fields: null);
                        $pdo->pgsqlCopyFromFile("t", "file");
                        $pdo->pgsqlCopyFromFile(tableName: "t", filename: "file", fields: null);
                        $pdo->pgsqlCopyToFile("t", "file");
                        $pdo->pgsqlCopyToFile(tableName: "t", filename: "file", fields: null);
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '8.3',
            ],
            'pdoPgsqlMethodsMayFailAndHaveOptionalParametersBeforePhp80' => [
                'code' => '<?php
                    function f(PDO $pdo): void {
                        $oid = $pdo->pgsqlLOBCreate();
                        /** @psalm-check-type-exact $oid = string|false */;
                        $rows = $pdo->pgsqlCopyToArray("t");
                        /** @psalm-check-type-exact $rows = array<array-key, mixed>|false */;
                        $pdo->pgsqlCopyFromArray("t", ["1"]);
                        $pdo->pgsqlCopyFromFile("t", "file");
                        $pdo->pgsqlCopyToFile("t", "file");
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '7.4',
            ],
            'intlParseFunctionsTakeANullOffset' => [
                'code' => '<?php
                    $number = new NumberFormatter("en", NumberFormatter::DECIMAL);
                    $parse = null;
                    numfmt_parse($number, "1", NumberFormatter::TYPE_DOUBLE, $parse);
                    $parseCurrency = null;
                    numfmt_parse_currency($number, "$1", $currency, $parseCurrency);

                    $date = new IntlDateFormatter("en");
                    $dateParse = null;
                    datefmt_parse($date, "1/1/26", $dateParse);
                    $localtime = null;
                    datefmt_localtime($date, "1/1/26", $localtime);',
                'assertions' => [
                    '$parse===' => 'int',
                    '$parseCurrency===' => 'int',
                    '$dateParse===' => 'int',
                    '$localtime===' => 'int',
                ],
            ],
            'ociLobAndCollectionParametersBeforePhp80' => [
                'code' => '<?php
                    function lob(OCILob $lob, OCILob $other): void {
                        oci_lob_append($lob, $other);
                        oci_lob_erase($lob, 0, 8);
                        oci_lob_export($lob, "file", 0, 8);
                        oci_lob_flush($lob, 1);
                        oci_lob_import($lob, "file");
                        oci_lob_read($lob, 8);
                        oci_lob_save($lob, "data", 0);
                        oci_lob_seek($lob, 0, 1);
                        oci_lob_truncate($lob, 8);
                        oci_lob_write($lob, "data", 4);
                        ocisetbufferinglob($lob, true);
                    }

                    function collection(OCICollection $collection, OCICollection $other): void {
                        oci_collection_append($collection, "value");
                        oci_collection_assign($collection, $other);
                        oci_collection_element_assign($collection, 0, "value");
                        oci_collection_element_get($collection, 0);
                        oci_collection_trim($collection, 1);
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
                'php_version' => '7.4',
            ],
            'validCallables' => [
                'code' => '<?php
                    class A {
                        public static function b() : void {}
                    }

                    function c() : void {}

                    ["a", "b"]();
                    "A::b"();
                    "c"();',
            ],
            'noInvalidOperandForCoreFunctions' => [
                'code' => '<?php
                    function foo(string $a, string $b) : int {
                        $aTime = strtotime($a);
                        $bTime = strtotime($b);

                        return $aTime - $bTime;
                    }',
            ],
            'functionCallInGlobalScope' => [
                'code' => '<?php
                    $a = function() use ($argv) : void {};',
            ],
            'varExport' => [
                'code' => '<?php
                    $a = var_export(["a"], true);',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'varExportConstFetch' => [
                'code' => '<?php
                    class Foo {
                        const BOOL_VAR_EXPORT_RETURN = true;

                        /**
                         * @param mixed $mixed
                         */
                        public static function Baz($mixed) : string {
                            return var_export($mixed, self::BOOL_VAR_EXPORT_RETURN);
                        }
                    }',
            ],
            'explode' => [
                'code' => '<?php
                    /** @var string $string */
                    $elements = explode(" ", $string);',
                'assertions' => [
                    '$elements' => 'non-empty-list<string>',
                ],
            ],
            'pathinfoOfStringMayLackDirname' => [
                'code' => '<?php
                    /** @var string $path */
                    $info = pathinfo($path);',
                'assertions' => [
                    '$info===' => 'array{basename: string, dirname?: string, extension?: string, filename: string}',
                ],
            ],
            'pathinfoOfEmptyStringMayLackDirname' => [
                'code' => '<?php
                    $info = pathinfo("");',
                'assertions' => [
                    '$info===' => 'array{basename: string, dirname?: string, extension?: string, filename: string}',
                ],
            ],
            'pathinfoOfNonEmptyStringHasDirname' => [
                'code' => '<?php
                    /** @var non-empty-string $path */
                    $info = pathinfo($path);
                    $dir = $info["dirname"];',
                'assertions' => [
                    '$info===' => 'array{basename: string, dirname: string, extension?: string, filename: string}',
                    '$dir===' => 'string',
                ],
            ],
            'pathinfoOfLiteralPathHasDirname' => [
                'code' => '<?php
                    $dir = pathinfo("a/b.c")["dirname"];',
                'assertions' => [
                    '$dir===' => 'string',
                ],
            ],
            'pathinfoOfStringWithFlagReturnsString' => [
                'code' => '<?php
                    /** @var string $path */
                    $dir = pathinfo($path, PATHINFO_DIRNAME);',
                'assertions' => [
                    '$dir===' => 'string',
                ],
            ],
            'explodeWithPositiveLimit' => [
                'code' => '<?php
                    /** @var string $string */
                    $elements = explode(" ", $string, 5);',
                'assertions' => [
                    '$elements' => 'non-empty-list<string>',
                ],
            ],
            'explodeWithNegativeLimit' => [
                'code' => '<?php
                    /** @var string $string */
                    $elements = explode(" ", $string, -5);',
                'assertions' => [
                    '$elements===' => 'list<string>',
                ],
            ],
            'explodeWithMinusOneLimit' => [
                'code' => '<?php
                    $elements = explode("-", "", -1);',
                'assertions' => [
                    '$elements===' => 'list<lowercase-string>',
                ],
            ],
            'explodeWithMinusOneLimitOnString' => [
                'code' => '<?php
                    /** @var string $string */
                    $elements = explode(" ", $string, -1);',
                'assertions' => [
                    '$elements===' => 'list<string>',
                ],
            ],
            'explodeWithPossiblyNegativeLimit' => [
                'code' => '<?php
                    /**
                     * @var string $string
                     * @var int<-1, 1> $limit
                     */
                    $elements = explode(" ", $string, $limit);',
                'assertions' => [
                    '$elements===' => 'list<string>',
                ],
            ],
            'explodeWithNamedNegativeLimit' => [
                'code' => '<?php
                    /** @var string $string */
                    $elements = explode(limit: -1, string: $string, separator: " ");',
                'assertions' => [
                    '$elements===' => 'list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'explodeWithNegativeLimitAccessFirst' => [
                'code' => '<?php
                    function first(string $string): string {
                        return explode(" ", $string, -2)[0] ?? "";
                    }',
            ],
            'explodeWithZeroLimit' => [
                'code' => '<?php
                    /** @var string $string */
                    $elements = explode(" ", $string, 0);',
                'assertions' => [
                    '$elements===' => 'list{string}',
                ],
            ],
            'explodeWithIntMaxLimit' => [
                'code' => '<?php
                    /**
                     * @return non-empty-list<string>
                     */
                    function exploder(string $string): array {
                        return explode(" ", $string, PHP_INT_MAX);
                    }',
            ],
            'explodeLowercaseWithoutLimit' => [
                'code' => '<?php
                    /** @var lowercase-string $string */
                    $elements = explode(" ", $string);',
                'assertions' => [
                    '$elements===' => 'non-empty-list<lowercase-string>',
                ],
            ],
            'explodeWithDynamicLimit' => [
                'code' => '<?php
                    /**
                     * @var string $string
                     * @var int $limit
                     */
                    $elements = explode(" ", $string, $limit);',
                'assertions' => [
                    '$elements' => 'list{0?: string, 1?: string, 2?: string, ...<string>}',
                ],
            ],
            'explodeWithDynamicDelimiter' => [
                'code' => '<?php
                    /**
                     * @var non-empty-string $delim
                     * @var string $string
                     */
                    $elements = explode($delim, $string);',
                'assertions' => [
                    '$elements' => 'non-empty-list<string>',
                ],
            ],
            'explodeWithDynamicDelimiterAndSmallPositiveLimit' => [
                'code' => '<?php
                    /**
                     * @var non-empty-string $delim
                     * @var string $string
                     */
                    $elements = explode($delim, $string, 2);',
                'assertions' => [
                    '$elements' => 'list{0: string, 1?: string}',
                ],
            ],
            'explodeWithDynamicDelimiterAndPositiveLimit' => [
                'code' => '<?php
                    /**
                     * @var non-empty-string $delim
                     * @var string $string
                     */
                    $elements = explode($delim, $string, 5);',
                'assertions' => [
                    '$elements' => 'non-empty-list<string>',
                ],
            ],
            'explodeWithDynamicDelimiterAndNegativeLimit' => [
                'code' => '<?php
                    /**
                     * @var non-empty-string $delim
                     * @var string $string
                     */
                    $elements = explode($delim, $string, -5);',
                'assertions' => [
                    '$elements===' => 'list<string>',
                ],
            ],
            'explodeWithDynamicDelimiterAndLimit' => [
                'code' => '<?php
                    /**
                     * @var non-empty-string $delim
                     * @var string $string
                     * @var int $limit
                     */
                    $elements = explode($delim, $string, $limit);',
                'assertions' => [
                    '$elements' => 'list{0?: string, 1?: string, 2?: string, ...<string>}',
                ],
            ],
            'explodeWithDynamicNonEmptyDelimiter' => [
                'code' => '<?php
                    /**
                     * @var non-empty-string $delim
                     * @var string $string
                     */
                    $elements = explode($delim, $string);',
                'assertions' => [
                    '$elements' => 'non-empty-list<string>',
                ],
            ],
            'explodeOfStringFoundToContainTheSeparatorHasTwoParts' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Ns;

                    /** @param list{string, string} $pair */
                    function pair(array $pair): void {
                        echo $pair[1];
                    }

                    function contains(string $line): void {
                        if (!str_contains($line, ":")) {
                            return;
                        }

                        pair(explode(":", $line, 2));
                    }

                    function position(string $line): void {
                        if (strpos($line, ":") === false) {
                            return;
                        }

                        [, $value] = explode(":", $line, 2);
                        echo $value;
                    }

                    function truthyPosition(string $line): string {
                        return strpos($line, ":") ? explode(":", $line, 2)[1] : "";
                    }

                    function falsyPosition(string $line): string {
                        if (!strpos($line, ":")) {
                            return "";
                        }

                        return explode(":", $line, 2)[1];
                    }

                    function positionOnTheRight(string $line): string {
                        if (false === strpos($line, ":", 1) || rand(0, 1)) {
                            return "";
                        }

                        return explode(":", $line, 2)[1];
                    }

                    function asserted(string $line): string {
                        assert(str_contains($line, ":"));

                        return explode(":", $line, 2)[1];
                    }

                    function remembered(string $line): string {
                        $has_value = str_contains($line, ":");

                        return $has_value ? explode(":", $line, 2)[1] : "";
                    }

                    function explodedBefore(string $line): string {
                        echo explode(":", $line, 2)[0];

                        return str_contains($line, ":") ? explode(":", $line, 2)[1] : "";
                    }

                    function eachBranch(string $line): string {
                        if (rand(0, 1)) {
                            assert(str_contains($line, ":"));
                        } else {
                            assert(strpos($line, ":") !== false);
                        }

                        return explode(":", $line, 2)[1];
                    }

                    function loop(string $line): string {
                        while (str_contains($line, ":")) {
                            [, $line] = explode(":", $line, 2);
                        }

                        return $line;
                    }

                    function namedArguments(string $line): string {
                        return str_contains(needle: ":", haystack: $line) ? explode(":", $line, 2)[1] : "";
                    }

                    function checkedInTheTry(string $line): string {
                        try {
                            if (!str_contains($line, ":")) {
                                throw new \RuntimeException();
                            }
                        } catch (\RuntimeException $_) {
                            return "";
                        }

                        return explode(":", $line, 2)[1];
                    }

                    abstract class Plugin {
                        const SEPARATOR = ":";

                        public function constantOfTheCalledClass(string $line): string {
                            return str_contains($line, static::SEPARATOR) ? explode(static::SEPARATOR, $line, 2)[1] : "";
                        }
                    }

                    function changedInACatchThatLeaves(string $line, string $other): string {
                        assert(str_contains($line, ":"));

                        try {
                            echo random_int(0, 1);
                        } catch (\Exception $e) {
                            $line = $other;
                            throw $e;
                        } finally {
                            echo "done";
                        }

                        return explode(":", $line, 2)[1];
                    }

                    function checkedBeforeTheTry(string $line): string {
                        assert(str_contains($line, ":"));

                        try {
                            echo random_int(0, 1);
                        } catch (\Exception $_) {
                            echo explode(":", $line, 2)[1];
                        } finally {
                            echo explode(":", $line, 2)[1];
                        }

                        return explode(":", $line, 2)[1];
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'RiskyTruthyFalsyComparison'],
                'php_version' => '8.0',
            ],
            'explodeOfStringFoundToContainTheSeparatorKeepsTheTypeOfTheParts' => [
                'code' => <<<'PHP'
                    <?php
                    final class Reference {
                        public const SEPARATOR = "::";
                        public string $symbol = "";
                    }

                    /**
                     * @param lowercase-string $lowercase
                     * @param non-empty-string $separator
                     * @param int<2, 5> $limit
                     * @param array{line: string} $item
                     */
                    function f(
                        string $s,
                        string $lowercase,
                        string $separator,
                        int $limit,
                        array $item,
                        Reference $reference,
                    ): void {
                        if (str_contains($s, ":")) {
                            $parts = explode(":", $s);
                            /** @psalm-check-type-exact $parts = list{string, string, ...<string>} */;
                            $named = explode(string: $s, separator: ":");
                            /** @psalm-check-type-exact $named = list{string, string, ...<string>} */;
                            $three = explode(":", $s, 3);
                            /** @psalm-check-type-exact $three = list{0: string, 1: string, 2?: string} */;
                            $limited = explode(":", $s, $limit)[1];
                            /** @psalm-check-type-exact $limited = string */;
                        }

                        if (str_contains($lowercase, ":")) {
                            $two = explode(":", $lowercase, 2);
                            /** @psalm-check-type-exact $two = list{lowercase-string, lowercase-string} */;
                        }

                        if (str_contains($s, $separator)) {
                            $variable = explode($separator, $s, 2);
                            /** @psalm-check-type-exact $variable = list{string, string} */;
                        }

                        if (str_contains($item["line"], ":")) {
                            $of_item = explode(":", $item["line"], 2);
                            /** @psalm-check-type-exact $of_item = list{string, string} */;
                        }

                        if (str_contains($reference->symbol, Reference::SEPARATOR)) {
                            $of_property = explode("::", $reference->symbol, 2);
                            /** @psalm-check-type-exact $of_property = list{string, string} */;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'explodeMayHaveOnePartWhereTheCheckSaysNothingOfTheString' => [
                'code' => <<<'PHP'
                    <?php
                    function objectCastToAnotherStringEachTime(string $s, Stringable $separator): void {
                        if (str_contains($s, (string) $separator) && str_contains($s, $separator)) {
                            $parts = explode($separator, $s, 2);
                            /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                        }
                    }

                    function checks(string $s): void {
                        if (str_contains($s, ":")) {
                            $negative_limit = explode(":", $s, -1);
                            /** @psalm-check-type-exact $negative_limit = list<string> */;
                            $limit_of_one = explode(":", $s, 1);
                            /** @psalm-check-type-exact $limit_of_one = list{string} */;
                            $other_separator = explode(";", $s, 2);
                            /** @psalm-check-type-exact $other_separator = list{0: string, 1?: string} */;
                        } else {
                            $not_contained = explode(":", $s, 2);
                            /** @psalm-check-type-exact $not_contained = list{0: string, 1?: string} */;
                        }

                        $after = explode(":", $s, 2);
                        /** @psalm-check-type-exact $after = list{0: string, 1?: string} */;

                        if (stripos($s, "a") !== false) {
                            $other_case = explode("a", $s, 2);
                            /** @psalm-check-type-exact $other_case = list{0: string, 1?: string} */;
                        }

                        if (str_contains($s, "a") || str_contains($s, "b")) {
                            $one_of_two = explode("a", $s, 2);
                            /** @psalm-check-type-exact $one_of_two = list{0: string, 1?: string} */;
                        }

                        if (strpos($s, ":") === false && rand(0, 1)) {
                            return;
                        }

                        $not_always_checked = explode(":", $s, 2);
                        /** @psalm-check-type-exact $not_always_checked = list{0: string, 1?: string} */;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ArgumentTypeCoercion', 'ImplicitToStringCast'],
                'php_version' => '8.0',
            ],
            'explodeMayHaveOnePartAfterTheStringOrTheSeparatorChanged' => [
                'code' => <<<'PHP'
                    <?php
                    final class Reference {
                        public string $symbol = "";

                        public function reset(): void {
                            $this->symbol = "";
                        }
                    }

                    function replace(string &$s): void {
                        $s = "";
                    }

                    function assigned(string $s, string $other): void {
                        assert(str_contains($s, ":"));
                        $s = $other;
                        $parts = explode(":", $s, 2);
                        /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                    }

                    /**
                     * @param non-empty-string $separator
                     * @param non-empty-string $other
                     */
                    function separatorAssigned(string $s, string $separator, string $other): void {
                        $contains = str_contains($s, $separator);

                        if ($contains) {
                            $separator = $other;
                            $parts = explode($separator, $s, 2);
                            /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                        }
                    }

                    /**
                     * @param non-empty-string $separator
                     * @param non-empty-string $other
                     */
                    function separatorAssignedBeforeTheResultIsTested(
                        string $s,
                        string $separator,
                        string $other,
                    ): void {
                        $contains = str_contains($s, $separator);
                        $separator = $other;

                        if ($contains) {
                            $parts = explode($separator, $s, 2);
                            /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                        }
                    }

                    function assignedInTheCondition(string $s, string $other): void {
                        if (str_contains($s, ":") && ($s = $other) !== "") {
                            $parts = explode(":", $s, 2);
                            /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                        }
                    }

                    function assignedInABranch(string $s, string $other): void {
                        assert(str_contains($s, ":"));

                        if (rand(0, 1)) {
                            $s = $other;
                        }

                        $parts = explode(":", $s, 2);
                        /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                    }

                    function assignedByReference(string $s, string $other): void {
                        assert(str_contains($s, ":"));
                        $reference = &$s;
                        $reference = $other;
                        $parts = explode(":", $s, 2);
                        /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                    }

                    function passedByReference(string $s): void {
                        assert(str_contains($s, ":"));
                        replace($s);
                        $parts = explode(":", $s, 2);
                        /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                    }

                    function assignedLaterInTheLoop(string $s, string $other): void {
                        assert(str_contains($s, ":"));

                        while (rand(0, 1)) {
                            $parts = explode(":", $s, 2);
                            /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                            $s = $other;
                        }
                    }

                    function assignedInATry(string $s, string $other): void {
                        assert(str_contains($s, ":"));

                        try {
                            $s = $other;
                            echo random_int(0, 1);
                        } catch (Exception $_) {
                            $parts = explode(":", $s, 2);
                            /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                        }
                    }

                    /**
                     * @param non-empty-string $separator
                     * @param non-empty-string $other
                     */
                    function separatorAssignedInATry(string $s, string $separator, string $other): void {
                        assert(str_contains($s, $separator));

                        try {
                            $separator = $other;
                            echo random_int(0, 1);
                        } catch (Exception $_) {
                            $parts = explode($separator, $s, 2);
                            /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                        }
                    }

                    function assignedInACatchThatLeaves(string $s, string $other): void {
                        assert(str_contains($s, ":"));

                        try {
                            echo random_int(0, 1);
                        } catch (Exception $e) {
                            $s = $other;
                            throw $e;
                        } finally {
                            $parts = explode(":", $s, 2);
                            /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                        }
                    }

                    function assignedInACatchOfANestedTry(string $s, string $other): void {
                        assert(str_contains($s, ":"));

                        try {
                            try {
                                echo random_int(0, 1);
                            } catch (Exception $e) {
                                $s = $other;
                                throw $e;
                            }
                        } catch (Exception $_) {
                            $parts = explode(":", $s, 2);
                            /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                        }
                    }

                    function assignedBeforeAReturn(string $s, string $other): void {
                        assert(str_contains($s, ":"));

                        try {
                            switch (rand(0, 3)) {
                                case 1:
                                    $s = $other;
                                    return;
                                default:
                                    echo "other";
                            }
                        } finally {
                            $parts = explode(":", $s, 2);
                            /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                        }
                    }

                    function assignedInACatch(string $s, string $other): void {
                        assert(str_contains($s, ":"));

                        try {
                            echo random_int(0, 1);
                        } catch (Exception $_) {
                            $s = $other;
                        }

                        $parts = explode(":", $s, 2);
                        /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                    }

                    function extracted(string $s, array $values): void {
                        assert(str_contains($s, ":"));
                        extract($values);
                        $parts = explode(":", $s, 2);
                        /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                    }

                    function changedByAMethod(Reference $reference): void {
                        assert(str_contains($reference->symbol, ":"));
                        $reference->reset();
                        $parts = explode(":", $reference->symbol, 2);
                        /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'explodeMayHaveOnePartWhereATryWasLeftBeforeTheCheck' => [
                'code' => <<<'PHP'
                    <?php
                    function caught(string $s): void {
                        try {
                            if (!str_contains($s, ":")) {
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $_) {
                            $parts = explode(":", $s, 2);
                            /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                        }
                    }

                    function afterACatchThatGoesOn(string $s): void {
                        try {
                            if (!str_contains($s, ":")) {
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $_) {
                        }

                        $parts = explode(":", $s, 2);
                        /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                    }

                    function inTheFinally(string $s): void {
                        try {
                            if (!str_contains($s, ":")) {
                                throw new RuntimeException();
                            }
                        } finally {
                            $parts = explode(":", $s, 2);
                            /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                        }
                    }

                    function explodedInTheTry(string $s): void {
                        try {
                            if (!str_contains($s, ":")) {
                                throw new RuntimeException();
                            }

                            echo explode(":", $s, 2)[1];
                        } catch (RuntimeException $_) {
                            $caught = explode(":", $s, 2);
                            /** @psalm-check-type-exact $caught = list{0: string, 1?: string} */;
                        } finally {
                            $in_the_finally = explode(":", $s, 2);
                            /** @psalm-check-type-exact $in_the_finally = list{0: string, 1?: string} */;
                        }

                        $after = explode(":", $s, 2);
                        /** @psalm-check-type-exact $after = list{0: string, 1?: string} */;
                    }

                    function afterANestedTry(string $s): void {
                        try {
                            try {
                                if (!str_contains($s, ":")) {
                                    throw new RuntimeException();
                                }
                            } catch (RuntimeException $_) {
                            }

                            echo random_int(0, 1);
                        } catch (Exception $_) {
                            return;
                        }

                        $parts = explode(":", $s, 2);
                        /** @psalm-check-type-exact $parts = list{0: string, 1?: string} */;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'stringsCheckedForSeveralNeedlesAreNotContradictory' => [
                'code' => <<<'PHP'
                    <?php
                    function f(string $s): int {
                        if (str_contains($s, "a")) {
                            return str_contains($s, "b") && str_contains($s, "c") ? 1 : 2;
                        } elseif (str_contains($s, "b")) {
                            return 3;
                        }

                        return strpos($s, "c") === false && strpos($s, "d") === false ? 4 : 5;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'explodeWithLiteralNonEmptyDelimiter' => [
                'code' => '<?php
                    /**
                     * @var string $string
                     */
                    $elements = explode(" ", $string);',
                'assertions' => [
                    '$elements' => 'non-empty-list<string>',
                ],
            ],
            'explodeWithPossiblyFalse' => [
                'code' => '<?php
                    /**
                     * @param non-empty-string $d
                     * @return non-empty-list<string>
                     */
                    function exploder(string $d, string $s) : array {
                        return explode($d, $s);
                    }',
            ],
            'assertAcceptsObjectAndNarrowsIt' => [
                'code' => '<?php
                    function f(?DateTime $d): DateTime {
                        assert($d);
                        return $d;
                    }
                    /** @var DateTime|null $foo */
                    $foo = null;
                    assert($foo);',
                'assertions' => [
                    '$foo===' => 'DateTime',
                ],
            ],
            'assertAcceptsArrayAndFloat' => [
                'code' => '<?php
                    function f(array $a, float $f): void {
                        assert($a);
                        assert($f);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'allowPossiblyUndefinedClassInClassExists' => [
                'code' => <<<'PHP'
                    <?php
                    if (class_exists(Foo::class)) {}
                    PHP,
            ],
            'allowPossiblyUndefinedClassInInterfaceExists' => [
                'code' => <<<'PHP'
                    <?php
                    if (interface_exists(Foo::class)) {}
                    PHP,
            ],
            'allowPossiblyUndefinedClassInTraitExists' => [
                'code' => <<<'PHP'
                    <?php
                    if (trait_exists(Foo::class)) {}
                    PHP,
            ],
            'allowPossiblyUndefinedClassInEnumExists' => [
                'code' => <<<'PHP'
                    <?php
                    if (enum_exists(Foo::class)) {}
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'allowConstructorAfterClassExists' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        if (class_exists($s)) {
                            new $s();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'next' => [
                'code' => '<?php
                    $arr = ["one", "two", "three"];
                    $n = next($arr);',
                'assertions' => [
                    '$n' => 'false|string',
                ],
            ],
            'iteratorToArray' => [
                'code' => '<?php
                    /**
                     * @return Generator<stdClass>
                     */
                    function generator(): Generator {
                        yield new stdClass;
                    }

                    $a = iterator_to_array(generator());',
                'assertions' => [
                    '$a' => 'array<array-key, stdClass>',
                ],
            ],
            'iteratorToArrayWithGetIterator' => [
                'code' => '<?php
                    /**
                     * @implements IteratorAggregate<int, string>
                     */
                    class C implements IteratorAggregate {
                        /**
                         * @return Traversable<int,string>
                         */
                        public function getIterator() {
                            yield 1 => "1";
                        }
                    }
                    $a = iterator_to_array(new C);',
                'assertions' => [
                    '$a' => 'array<int, string>',
                ],
            ],
            'iteratorToArrayWithGetIteratorReturningList' => [
                'code' => '<?php
                    /**
                     * @implements IteratorAggregate<int, string>
                     */
                    class C implements IteratorAggregate {
                        /**
                         * @return Traversable<int, string>
                         */
                        public function getIterator() {
                            yield 1 => "1";
                        }
                    }
                    $a = iterator_to_array(new C, false);',
                'assertions' => [
                    '$a' => 'list<string>',
                ],
            ],
            'iteratorToArrayOfAnArrayOrAnIteratorTakesTheArrayToo' => [
                'code' => '<?php
                    /**
                     * @param array<string, int>|Generator<string, string> $map_or_generator
                     * @param array{x: int}|ArrayIterator<int, string> $shape_or_iterator
                     * @param list<int> $list
                     * @param array<string, int>|iterable<int, string> $map_or_iterable
                     */
                    function f($map_or_generator, $shape_or_iterator, $list, $map_or_iterable): void {
                        $from_a_map_or_a_generator = iterator_to_array($map_or_generator);
                        $renumbered = iterator_to_array($map_or_generator, false);
                        $from_a_shape_or_an_iterator = iterator_to_array($shape_or_iterator);
                        $from_a_list = iterator_to_array($list);
                        $from_a_map_or_an_iterable = iterator_to_array($map_or_iterable);
                        /** @psalm-check-type-exact $from_a_map_or_a_generator = array<string, int|string> */
                        /** @psalm-check-type-exact $renumbered = list<int|string> */
                        /** @psalm-check-type-exact $from_a_shape_or_an_iterator = array<"x"|int, int|string> */
                        /** @psalm-check-type-exact $from_a_list = array<int<0, max>, int> */
                        /** @psalm-check-type-exact $from_a_map_or_an_iterable = array<int|string, int|string> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'iteratorToArrayOfAnArrayOrAnIteratorKeepsWhatTheIteratorGives' => [
                'code' => '<?php
                    /**
                     * @param array<string, int>|Iterator<string, string> $map_or_iterator
                     * @param array<string, int>|Iterator $map_or_untyped_iterator
                     * @param Iterator<int, string>|IteratorAggregate<string, float> $two_iterators
                     */
                    function f($map_or_iterator, $map_or_untyped_iterator, $two_iterators): void {
                        $from_a_map_or_an_iterator = iterator_to_array($map_or_iterator);
                        $from_a_map_or_an_untyped_iterator = iterator_to_array($map_or_untyped_iterator);
                        $from_two_iterators = iterator_to_array($two_iterators);
                        /** @psalm-check-type-exact $from_a_map_or_an_iterator = array<string, int|string> */
                        /** @psalm-check-type-exact $from_a_map_or_an_untyped_iterator = array<array-key, mixed> */
                        /** @psalm-check-type-exact $from_two_iterators = array<int|string, float|string> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'iteratorToArrayOfAnArrayOrAnIteratorBeforePhp82TakesOnlyTheIterator' => [
                'code' => '<?php
                    /**
                     * @param array<string, int>|Generator<string, string> $map_or_generator
                     */
                    function f($map_or_generator): void {
                        $from_the_generator = iterator_to_array($map_or_generator);
                        /** @psalm-check-type-exact $from_the_generator = array<string, string> */
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArgument'],
                'php_version' => '8.1',
            ],
            'strtrWithPossiblyFalseFirstArg' => [
                'code' => '<?php
                    /**
                     * @param false|string $str
                     * @param array<string, string> $replace_pairs
                     * @return string
                     */
                    function strtr_wrapper($str, array $replace_pairs) {
                        /** @psalm-suppress PossiblyFalseArgument */
                        return strtr($str, $replace_pairs);
                    }',
            ],
            'versionCompare' => [
                'code' => '<?php
                    /** @return "="|"==" */
                    function getString() : string {
                        return rand(0, 1) ? "==" : "=";
                    }

                    $a = version_compare("5.0.0", "7.0.0");
                    $b = version_compare("5.0.0", "7.0.0", "==");
                    $c = version_compare("5.0.0", "7.0.0", getString());
                ',
                'assertions' => [
                    '$a===' => '-1',
                    '$b===' => 'false',
                    '$c===' => 'bool',
                ],
            ],
            'binarySafeStringComparisonReturnsAnyInt' => [
                'code' => '<?php
                    function test(string $a, string $b): void {
                        $cmp = strcmp($a, $b);
                        if ($cmp === -2) {} // strcmp("apple", "cherry")

                        $case_cmp = strcasecmp($a, $b);
                        if ($case_cmp === -2) {}

                        $n_cmp = strncmp($a, $b, 5);
                        if ($n_cmp === -2) {}

                        $n_case_cmp = strncasecmp($a, $b, 5);
                        if ($n_case_cmp === -2) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'getTimeOfDay' => [
                'code' => '<?php
                    $a = gettimeofday(true) - gettimeofday(true);
                    $b = gettimeofday();
                    $c = gettimeofday(false);',
                'assertions' => [
                    '$a' => 'float',
                    '$b===' => 'array{dsttime: int, minuteswest: int, sec: int, usec: int}',
                    '$c===' => 'array{dsttime: int, minuteswest: int, sec: int, usec: int}',
                ],
            ],
            'localtime' => [
                'code' => '<?php
                    $year = localtime(null, true)["tm_year"] + 1900;
                    $hour = localtime()[2];
                    $list = localtime(0, false);
                    $shape = localtime(associative: true);

                    function either(bool $associative): array {
                        $either = localtime(0, $associative);
                        /** @psalm-check-type-exact $either = array{tm_sec: int, tm_min: int, tm_hour: int, tm_mday: int, tm_mon: int, tm_year: int, tm_wday: int, tm_yday: int, tm_isdst: int}|list{int, int, int, int, int, int, int, int, int} */
                        return $either;
                    }',
                'assertions' => [
                    '$year===' => 'int',
                    '$hour===' => 'int',
                    '$list===' => 'list{int, int, int, int, int, int, int, int, int}',
                    '$shape===' => 'array{tm_hour: int, tm_isdst: int, tm_mday: int, tm_min: int, tm_mon: int, tm_sec: int, tm_wday: int, tm_yday: int, tm_year: int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'localtimeBeforePhp80' => [
                'code' => '<?php
                    $hour = localtime()[2];
                    $year = localtime(0, true)["tm_year"];',
                'assertions' => [
                    '$hour===' => 'int',
                    '$year===' => 'int',
                ],
            ],
            'localeconv' => [
                'code' => '<?php
                    $conv = localeconv();
                    $decimal_point = $conv["decimal_point"];
                    $frac_digits = $conv["frac_digits"];
                    $grouping = $conv["mon_grouping"];',
                'assertions' => [
                    '$decimal_point===' => 'string',
                    '$frac_digits===' => 'int',
                    '$grouping===' => 'list<int>',
                ],
            ],
            'passwordGetInfoAndAlgos' => [
                'code' => '<?php
                    $info = password_get_info("hash");
                    $algos = password_algos();',
                'assertions' => [
                    '$info===' => 'array{algo: null|string, algoName: string, options: array<string, mixed>}',
                    '$algos===' => 'list<string>',
                ],
            ],
            'passwordGetInfoAlgoIsAnIntBeforePhp74' => [
                'code' => '<?php
                    $info = password_get_info("hash");
                    $is_bcrypt = $info["algo"] === PASSWORD_BCRYPT;
                    $is_default = $info["algo"] === PASSWORD_DEFAULT;
                    $hash = password_hash("password", PASSWORD_BCRYPT);
                    $rehash = password_needs_rehash("hash", PASSWORD_DEFAULT);',
                'assertions' => [
                    '$info===' => 'array{algo: int, algoName: string, options: array<string, mixed>}',
                    '$is_bcrypt===' => 'bool',
                    '$is_default===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '7.3',
            ],
            'statusFunctionsReturnKnownInts' => [
                'code' => '<?php
                    $session = session_status();
                    $aborted = connection_aborted();
                    $connection = connection_status();',
                'assertions' => [
                    '$session===' => '0|1|2',
                    '$aborted===' => '0|1',
                    '$connection===' => 'int<0, 3>',
                ],
            ],
            'randWithoutArgumentsIsNotNegative' => [
                'code' => '<?php
                    $rand = rand();
                    $mt_rand = mt_rand();
                    $with_bounds = mt_rand(-5, 5);',
                'assertions' => [
                    '$rand===' => 'int<0, max>',
                    '$mt_rand===' => 'int<0, max>',
                    '$with_bounds===' => 'int<-5, 5>',
                ],
            ],
            'randWithMaxBelowMin' => [
                'code' => '<?php
                    /**
                     * @param int<10, 20> $high
                     * @param int<1, 5> $low
                     * @param int<10, max> $unbounded
                     * @param int<0, 7> $from_zero
                     */
                    function f(int $high, int $low, int $unbounded, int $from_zero): void {
                        $literals = rand(10, 1);
                        $ranges = rand($high, $low);
                        $open = rand($unbounded, $low);
                        $touching = rand($from_zero, 0);
                        $same = rand(5, 5);
                        if ($literals === 5) {
                            echo "five";
                        }
                        /** @psalm-check-type-exact $literals = int<1, 10> */
                        /** @psalm-check-type-exact $ranges = int<1, 20> */
                        /** @psalm-check-type-exact $open = int<1, max> */
                        /** @psalm-check-type-exact $touching = int<0, 7> */
                        /** @psalm-check-type-exact $same = int<5, 5> */
                    }',
            ],
            'randWithNamedArguments' => [
                'code' => '<?php
                    /**
                     * @param int<0, 5> $min
                     * @param int<3, 10> $max
                     */
                    function f(int $min, int $max): void {
                        $rand = rand(max: $max, min: $min);
                        $random_int = random_int(max: $max, min: $min);
                        /** @psalm-check-type-exact $rand = int<0, 10> */
                        /** @psalm-check-type-exact $random_int = int<0, 10> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'randWithUnionBounds' => [
                'code' => '<?php
                    /**
                     * @param 1|2 $min
                     * @param int<3, 5>|int<10, 20> $max
                     * @param int<3, 5>|float $int_or_float
                     */
                    function f(int $min, int $max, int|float $int_or_float): void {
                        $union = random_int($min, $max);
                        /** @psalm-check-type-exact $union = int<1, 20> */
                        /** @psalm-suppress InvalidScalarArgument */
                        $not_only_int = random_int($min, $int_or_float);
                        /** @psalm-check-type-exact $not_only_int = int<1, max> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'stringFunctionsKeepANonEmptyString' => [
                'code' => '<?php
                    /** @param non-empty-string $s */
                    function f(string $s): void {
                        $ucfirst = ucfirst($s);
                        $lcfirst = lcfirst($s);
                        $ucwords = ucwords($s);
                        $strrev = strrev($s);
                        $rot13 = str_rot13($s);
                        $slashes = addslashes($s);
                        $br = nl2br($s);
                        /** @psalm-check-type-exact $ucfirst = non-empty-string */;
                        /** @psalm-check-type-exact $lcfirst = non-empty-string */;
                        /** @psalm-check-type-exact $ucwords = non-empty-string */;
                        /** @psalm-check-type-exact $strrev = non-empty-string */;
                        /** @psalm-check-type-exact $rot13 = non-empty-string */;
                        /** @psalm-check-type-exact $slashes = non-empty-string */;
                        /** @psalm-check-type-exact $br = non-empty-string */;
                    }
                    $literal = ucfirst("abc");',
                'assertions' => [
                    '$literal===' => '\'Abc\'',
                ],
            ],
            'stringFunctionsOfAPossiblyEmptyStringStayStrings' => [
                'code' => '<?php
                    function f(string $s): void {
                        $ucfirst = ucfirst($s);
                        $strrev = strrev($s);
                        $slashes = addslashes($s);
                        $br = nl2br($s);
                        /** @psalm-check-type-exact $ucfirst = string */;
                        /** @psalm-check-type-exact $strrev = string */;
                        /** @psalm-check-type-exact $slashes = string */;
                        /** @psalm-check-type-exact $br = string */;
                    }
                    $empty = ucfirst("");',
                'assertions' => [
                    '$empty===' => '\'\'',
                ],
            ],
            'stringFunctionsKeepANonFalsyString' => [
                'code' => '<?php
                    /** @param non-falsy-string $s */
                    function f(string $s): void {
                        $ucfirst = ucfirst($s);
                        $lcfirst = lcfirst($s);
                        $ucwords = ucwords($s);
                        $strrev = strrev($s);
                        $rot13 = str_rot13($s);
                        $slashes = addslashes($s);
                        $br = nl2br($s);
                        /** @psalm-check-type-exact $ucfirst = non-falsy-string */;
                        /** @psalm-check-type-exact $lcfirst = non-falsy-string */;
                        /** @psalm-check-type-exact $ucwords = non-falsy-string */;
                        /** @psalm-check-type-exact $strrev = non-falsy-string */;
                        /** @psalm-check-type-exact $rot13 = non-falsy-string */;
                        /** @psalm-check-type-exact $slashes = non-falsy-string */;
                        /** @psalm-check-type-exact $br = non-falsy-string */;
                    }',
                'assertions' => [],
            ],
            'strlenOfALiteralStringIsItsLength' => [
                'code' => '<?php
                    $n = strlen("abc");
                    $empty = strlen("");
                    $bytes = strlen("é");
                    $last = "abc"[strlen("abc") - 1];',
                'assertions' => [
                    '$n===' => '3',
                    '$empty===' => '0',
                    '$bytes===' => '2',
                ],
            ],
            'strlenOfSeveralLiteralStringsIsOneOfTheirLengths' => [
                'code' => '<?php
                    $s = rand(0, 1) ? "a" : "bcd";
                    $n = strlen($s);',
                'assertions' => [
                    '$n===' => '1|3',
                ],
            ],
            'strlenOfANonLiteralStringIsStillARange' => [
                'code' => '<?php
                    function f(string $s, string $t): void {
                        $a = strlen($s);
                        /** @psalm-check-type-exact $a = int<0, max> */;
                        if ($t !== "") {
                            $b = strlen($t);
                            /** @psalm-check-type-exact $b = int<1, max> */;
                        }
                    }',
                'assertions' => [],
            ],
            'strlenOfALiteralStringInALoopIsNotNegative' => [
                'code' => '<?php
                    /** @param int<0, max> $n */
                    function takesNonNegative(int $n): void {}

                    foreach (["a", "bcd", "efgh"] as $op) {
                        takesNonNegative(strlen($op) - 1);
                    }',
            ],
            'strlenOfALiteralStringSummedInALoopStaysNonNegative' => [
                'code' => '<?php
                    /** @return int<0, max> */
                    function accumulate(): int {
                        $total = 0;
                        foreach (["ab", "cde"] as $w) {
                            $total += strlen($w);
                        }
                        return $total;
                    }',
            ],
            'strlenOfALiteralAndANonLiteralStringStaysARange' => [
                'code' => '<?php
                    function f(string $s, bool $b): void {
                        $u = $b ? "a" : $s;
                        $n = strlen($u);
                        /** @psalm-check-type-exact $n = int<0, max> */;
                    }',
                'assertions' => [],
            ],
            'parseUrlArray' => [
                'code' => '<?php
                    function foo(string $s) : string {
                        $parts = parse_url($s);
                        return $parts["host"] ?? "";
                    }

                    function hereisanotherone(string $s) : string {
                        $parsed = parse_url($s);

                        if (isset($parsed["host"])) {
                            return $parsed["host"];
                        }

                        return "";
                    }

                    function hereisthelastone(string $s) : string {
                        $parsed = parse_url($s);

                        if (isset($parsed["host"])) {
                            return $parsed["host"];
                        }

                        return "";
                    }

                    function portisint(string $s) : int {
                        $parsed = parse_url($s);

                        if (isset($parsed["port"])) {
                            return $parsed["port"];
                        }

                        return 80;
                    }

                    function portismaybeint(string $s) : ? int {
                        $parsed = parse_url($s);

                        return $parsed["port"] ?? null;
                    }

                    $porta = parse_url("", PHP_URL_PORT);
                    $porte = parse_url("localhost:443", PHP_URL_PORT);',
                'assertions' => [
                    '$porta' => 'false|int|null',
                    '$porte' => 'false|int|null',
                ],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'parseUrlComponent' => [
                'code' => '<?php
                    function foo(string $s) : string {
                        return parse_url($s, PHP_URL_HOST) ?? "";
                    }

                    function bar(string $s) : string {
                        return parse_url($s, PHP_URL_HOST);
                    }

                    function bag(string $s) : string {
                        $host = parse_url($s, PHP_URL_HOST);

                        if (is_string($host)) {
                            return $host;
                        }

                        return "";
                    }',
            ],
            'parseUrlTypes' => [
                'code' => '<?php
                    $url = "foo";
                    $components = parse_url($url);
                    $scheme = parse_url($url, PHP_URL_SCHEME);
                    $host = parse_url($url, PHP_URL_HOST);
                    $port = parse_url($url, PHP_URL_PORT);
                    $user = parse_url($url, PHP_URL_USER);
                    $pass = parse_url($url, PHP_URL_PASS);
                    $path = parse_url($url, PHP_URL_PATH);
                    $query = parse_url($url, PHP_URL_QUERY);
                    $fragment = parse_url($url, PHP_URL_FRAGMENT);',
                'assertions' => [
                    '$components' => 'array{fragment?: string, host?: string, pass?: string, path?: string, port?: int, query?: string, scheme?: string, user?: string}|false',
                    '$scheme' => 'false|null|string',
                    '$host' => 'false|null|string',
                    '$port' => 'false|int|null',
                    '$user' => 'false|null|string',
                    '$pass' => 'false|null|string',
                    '$path' => 'false|null|string',
                    '$query' => 'false|null|string',
                    '$fragment' => 'false|null|string',
                ],
            ],
            'parseUrlDefaultComponent' => [
                'code' => '<?php
                    $component = -1;
                    $url = "foo";
                    $a = parse_url($url, -1);
                    $b = parse_url($url, -42);
                    $c = parse_url($url, $component);',
                'assertions' => [
                    '$a' => 'array{fragment?: string, host?: string, pass?: string, path?: string, port?: int, query?: string, scheme?: string, user?: string}|false',
                    '$b' => 'array{fragment?: string, host?: string, pass?: string, path?: string, port?: int, query?: string, scheme?: string, user?: string}|false',
                    '$c' => 'array{fragment?: string, host?: string, pass?: string, path?: string, port?: int, query?: string, scheme?: string, user?: string}|false',
                ],
            ],
            'parseUrlComponentNotKnownMayBeFalseOrAllOfThem' => [
                'code' => '<?php
                    /** @param int<0, 7> $component */
                    function part(string $url, int $component): string|int|null {
                        $value = parse_url($url, $component);
                        if ($value === false) {
                            throw new InvalidArgumentException("Malformed URL: $url");
                        }
                        return $value;
                    }

                    function f(string $url, bool $port, int $component): void {
                        $host_or_port = parse_url($url, $port ? PHP_URL_PORT : PHP_URL_HOST);
                        /** @psalm-check-type-exact $host_or_port = false|int|null|string */;
                        $any = parse_url($url, $component);
                        /** @psalm-check-type-exact $any = array{fragment?: string, host?: string, pass?: string, path?: string, port?: int, query?: string, scheme?: string, user?: string}|false|int|null|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'curlGetinfoOption' => [
                'code' => '<?php
                    function status(CurlHandle $handle): int
                    {
                        return curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                    }

                    function duration(CurlHandle $handle): float
                    {
                        return curl_getinfo($handle, CURLINFO_TOTAL_TIME);
                    }

                    function effectiveUrl(CurlHandle $handle): string
                    {
                        return curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
                    }

                    function contentType(CurlHandle $handle): ?string
                    {
                        $type = curl_getinfo($handle, CURLINFO_CONTENT_TYPE);

                        return is_string($type) ? $type : null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'curlGetinfoOptionTypes' => [
                'code' => '<?php
                    $h = curl_init();
                    assert($h !== false);
                    /** @var int $unknown */
                    $unknown = 0;

                    $redirects = curl_getinfo($h, CURLINFO_REDIRECT_COUNT);
                    $microseconds = curl_getinfo($h, CURLINFO_TOTAL_TIME_T);
                    $seconds = curl_getinfo($h, CURLINFO_CONNECT_TIME);
                    $ip = curl_getinfo($h, CURLINFO_PRIMARY_IP);
                    $local_ip = curl_getinfo($h, CURLINFO_LOCAL_IP);
                    $method = curl_getinfo($h, CURLINFO_EFFECTIVE_METHOD);
                    $url = curl_getinfo($h, CURLINFO_EFFECTIVE_URL);
                    $content_type = curl_getinfo($h, CURLINFO_CONTENT_TYPE);
                    $redirect_url = curl_getinfo($h, option: CURLINFO_REDIRECT_URL);
                    $headers = curl_getinfo($h, CURLINFO_HEADER_OUT);
                    $cookies = curl_getinfo($h, CURLINFO_COOKIELIST);
                    $certificates = curl_getinfo($h, CURLINFO_CERTINFO);
                    $int_or_float = curl_getinfo($h, rand(0, 1) ? CURLINFO_HTTP_CODE : CURLINFO_TOTAL_TIME);
                    $private = curl_getinfo($h, CURLINFO_PRIVATE);
                    $int_or_private = curl_getinfo($h, rand(0, 1) ? CURLINFO_HTTP_CODE : CURLINFO_PRIVATE);
                    $any = curl_getinfo($h, $unknown);
                    $all = curl_getinfo($h);
                    $null = curl_getinfo($h, null);
                    $reordered = curl_getinfo(option: CURLINFO_HTTP_CODE, handle: $h);',
                'assertions' => [
                    '$redirects===' => 'int',
                    '$microseconds===' => 'int',
                    '$seconds===' => 'float',
                    '$ip===' => 'string',
                    '$local_ip===' => 'string',
                    '$method===' => 'string',
                    '$url===' => 'false|string',
                    '$content_type===' => 'false|string',
                    '$redirect_url===' => 'false|string',
                    '$headers===' => 'false|string',
                    '$cookies===' => 'list<string>',
                    '$certificates===' => 'list<array<string, string>>',
                    '$int_or_float===' => 'float|int',
                    '$private===' => 'mixed',
                    '$int_or_private===' => 'mixed',
                    '$any===' => 'mixed',
                    '$all===' => 'mixed',
                    '$null===' => 'mixed',
                    '$reordered===' => 'int',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.2',
            ],
            'curlGetinfoOptionOfAResource' => [
                'code' => '<?php
                    $h = curl_init();
                    assert($h !== false);
                    $code = curl_getinfo($h, CURLINFO_HTTP_CODE);',
                'assertions' => [
                    '$code===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'triggerUserError' => [
                'code' => '<?php
                    function mightLeave() : string {
                        if (rand(0, 1)) {
                            trigger_error("bad", E_USER_ERROR);
                        } else {
                            return "here";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'getParentClass' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    $b = get_parent_class(new A());
                    if ($b === false) {}
                    $c = new $b();',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'suppressError' => [
                'code' => '<?php
                    $a = @file_get_contents("foo");',
                'assertions' => [
                    '$a' => 'false|string',
                ],
            ],
            'echo' => [
                'code' => '<?php
                echo false;',
            ],
            'printrOutput' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        echo $s;
                    }

                    foo(print_r(1, true));',
            ],
            'microtime' => [
                'code' => '<?php
                    $a = microtime(true);
                    $b = microtime();
                    /** @psalm-suppress InvalidScalarArgument */
                    $c = microtime(1);
                    $d = microtime(false);',
                'assertions' => [
                    '$a' => 'float',
                    '$b===' => 'non-falsy-string',
                    '$c===' => 'float|non-falsy-string',
                    '$d===' => 'non-falsy-string',
                ],
            ],
            'filterWithUnpackedArguments' => [
                'code' => '<?php
                    $input = filter_input(...[INPUT_GET, "a", FILTER_VALIDATE_INT]);
                    $input_filter = filter_input(INPUT_GET, "a", ...[FILTER_VALIDATE_INT]);
                    $var = filter_var(...["1", FILTER_VALIDATE_INT]);
                    $var_filter = filter_var("1", ...[FILTER_VALIDATE_INT]);
                    $reached = 1;',
                'assertions' => [
                    '$input===' => 'false|int|null',
                    '$input_filter===' => 'false|int|null',
                    '$var===' => '1',
                    '$var_filter===' => '1',
                    '$reached===' => '1',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'filterWithAnUnknownNamedArgumentDoesNotCrash' => [
                'code' => '<?php
                    $var = filter_var(value: "1", filtre: FILTER_VALIDATE_INT);
                    $input = filter_input(INPUT_GET, "a", filtre: FILTER_VALIDATE_INT);
                    $reached = 1;',
                'assertions' => [
                    '$var===' => 'mixed',
                    '$input===' => 'false|mixed|null',
                    '$reached===' => '1',
                ],
                'ignored_issues' => ['InvalidNamedArgument', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'filterInput' => [
                'code' => '<?php
                    $a = filter_input(INPUT_GET, "foo", options: FILTER_FORCE_ARRAY);
                    assert(is_array($a));

                    function filterInt(string $s) : int {
                        $filtered = filter_var($s, FILTER_VALIDATE_INT);
                        if ($filtered === false) {
                            return 0;
                        }
                        return $filtered;
                    }
                    function filterNullableInt(string $s) : ?int {
                        return filter_var($s, FILTER_VALIDATE_INT, ["options" => ["default" => null]]);
                    }
                    function filterIntWithDefault(string $s) : int {
                        return filter_var($s, FILTER_VALIDATE_INT, ["options" => ["default" => 5]]);
                    }
                    function filterBool(string $s) : bool {
                        return filter_var($s, FILTER_VALIDATE_BOOLEAN);
                    }
                    function filterNullableBool(string $s) : ?bool {
                        return filter_var($s, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    }
                    function filterNullableBoolWithFlagsArray(string $s) : ?bool {
                        return filter_var($s, FILTER_VALIDATE_BOOLEAN, ["flags" => FILTER_NULL_ON_FAILURE]);
                    }
                    function filterFloat(string $s) : float {
                        $filtered = filter_var($s, FILTER_VALIDATE_FLOAT);
                        if ($filtered === false) {
                            return 0.0;
                        }
                        return $filtered;
                    }
                    function filterFloatWithDefault(string $s) : float {
                        return filter_var($s, FILTER_VALIDATE_FLOAT, ["options" => ["default" => 5.0]]);
                    }',
            ],
            'filterVar' => [
                'code' => '<?php
                    function namedArgs(): string {
                        $a = filter_var("a", options: FILTER_FORCE_ARRAY);
                        return $a[0];
                    }

                    function filterInt(string $s) : int {
                        $filtered = filter_var($s, FILTER_VALIDATE_INT);
                        if ($filtered === false) {
                            return 0;
                        }
                        return $filtered;
                    }
                    function filterNullableInt(string $s) : ?int {
                        return filter_var($s, FILTER_VALIDATE_INT, ["options" => ["default" => null]]);
                    }
                    function filterIntWithDefault(string $s) : int {
                        return filter_var($s, FILTER_VALIDATE_INT, ["options" => ["default" => 5]]);
                    }
                    function filterBool(string $s) : bool {
                        return filter_var($s, FILTER_VALIDATE_BOOLEAN);
                    }
                    function filterNullableBool(string $s) : ?bool {
                        return filter_var($s, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    }
                    function filterNullableBoolWithFlagsArray(string $s) : ?bool {
                        return filter_var($s, FILTER_VALIDATE_BOOLEAN, ["flags" => FILTER_NULL_ON_FAILURE]);
                    }
                    function filterFloat(string $s) : float {
                        $filtered = filter_var($s, FILTER_VALIDATE_FLOAT);
                        if ($filtered === false) {
                            return 0.0;
                        }
                        return $filtered;
                    }
                    function filterFloatWithDefault(string $s) : float {
                        return filter_var($s, FILTER_VALIDATE_FLOAT, ["options" => ["default" => 5.0]]);
                    }

                    /**
                     * @param mixed $c
                     * @return int<1, 100>|stdClass|array<never, never>
                     */
                    function filterNumericIntWithDefault($c) {
                        if (is_numeric($c)) {
                            return filter_var($c, FILTER_VALIDATE_INT, [
                             "options" => [
                                "default"   => new stdClass(),
                                "min_range" => 1,
                                "max_range" => 100,
                            ],
                            ]);
                        }

                        return array();
                    }',
            ],
            'filterVarArrayGivesTheShapeOfTheDefinition' => [
                'code' => '<?php
                    /** @return array{id: int|false|null, email: string|false|null} */
                    function readForm(array $data): array
                    {
                        return filter_var_array($data, [
                            "id" => FILTER_VALIDATE_INT,
                            "email" => FILTER_VALIDATE_EMAIL,
                        ]);
                    }

                    function id(array $data): int
                    {
                        $values = filter_var_array($data, ["id" => FILTER_VALIDATE_INT]);
                        $id = $values["id"] ?? 0;

                        return $id === false ? 0 : $id;
                    }

                    /** @var array $data */
                    $data = [];
                    $required = filter_var_array($data, ["id" => FILTER_VALIDATE_INT]);
                    $optional = filter_var_array($data, ["id" => FILTER_VALIDATE_INT], false);
                    $named = filter_var_array(add_empty: false, options: ["id" => FILTER_VALIDATE_INT], array: $data);
                    $unknown_add_empty = filter_var_array($data, ["id" => FILTER_VALIDATE_INT], rand(0, 1) === 1);',
                'assertions' => [
                    '$required===' => 'array{id: false|int|null}',
                    '$optional===' => 'array{id?: false|int}',
                    '$named===' => 'array{id?: false|int}',
                    '$unknown_add_empty===' => 'array{id?: false|int|null}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'filterVarArrayUsesTheTypesOfTheValues' => [
                'code' => '<?php
                    /** @var array{id: string, page?: string, ids: list<string>} $data */
                    $data = [];
                    $definition = [
                        "id" => FILTER_VALIDATE_INT,
                        "page" => FILTER_VALIDATE_INT,
                        "ids" => ["filter" => FILTER_VALIDATE_INT, "flags" => FILTER_REQUIRE_ARRAY],
                        "other" => FILTER_VALIDATE_INT,
                    ];
                    $with_empty = filter_var_array($data, $definition);
                    $without_empty = filter_var_array($data, $definition, false);
                    $nothing = filter_var_array(["a" => "1"], ["b" => FILTER_VALIDATE_INT], false);
                    $no_filter = filter_var_array(["a" => "1"], []);

                    /** @var array<string, string> $strings */
                    $strings = [];
                    $sanitized = filter_var_array($strings, ["a" => FILTER_DEFAULT]);',
                'assertions' => [
                    '$with_empty===' => 'array{id: false|int, ids: list<false|int>, other: null, page: false|int|null}',
                    '$without_empty===' => 'array{id: false|int, ids: list<false|int>, page?: false|int}',
                    '$nothing===' => 'array<never, never>',
                    '$no_filter===' => 'array<never, never>',
                    '$sanitized===' => 'array{a: null|string}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'filterVarArrayUsesTheFlagsAndOptions' => [
                'code' => '<?php
                    /** @var array{a: string} $data */
                    $data = ["a" => ""];
                    /** @var array $unknown */
                    $unknown = [];
                    $null = filter_var_array($data, ["a" => ["filter" => FILTER_VALIDATE_INT, "flags" => FILTER_NULL_ON_FAILURE]]);
                    $default = filter_var_array($data, ["a" => ["filter" => FILTER_VALIDATE_INT, "options" => ["default" => 3, "min_range" => 1]]]);
                    $forced = filter_var_array($data, ["a" => ["filter" => FILTER_VALIDATE_INT, "flags" => FILTER_FORCE_ARRAY]]);
                    $default_filter = filter_var_array($data, ["a" => ["flags" => FILTER_FLAG_STRIP_LOW]]);
                    // a missing value is null, whatever the flags and the default
                    $missing = filter_var_array($unknown, ["a" => [
                        "filter" => FILTER_VALIDATE_INT,
                        "flags" => FILTER_FORCE_ARRAY,
                        "options" => ["default" => 3],
                    ]]);',
                'assertions' => [
                    '$null===' => 'array{a: int|null}',
                    '$default===' => 'array{a: int<1, max>}',
                    '$forced===' => 'array{a: list{false|int}}',
                    '$default_filter===' => 'array{a: string}',
                    '$missing===' => 'array{a: array<array-key, mixed>|null}',
                ],
            ],
            'filterVarArrayIsMixedForAFilterThatIsNotKnown' => [
                'code' => '<?php
                    /**
                     * @param array{a: string} $data
                     * @param array{filter: int, flags?: int} $open
                     * @param array{filter: 257, flags?: 33554432} $optional
                     * @return list<mixed>
                     */
                    function filtered(array $data, int $filter, mixed $any, array $open, array $optional, array $array): array {
                        return [
                            filter_var_array($data, ["a" => $filter]),
                            filter_var_array($data, ["a" => $any]),
                            filter_var_array($data, ["a" => $open]),
                            filter_var_array($data, ["a" => $optional]),
                            filter_var_array($data, ["a" => $array]),
                            filter_var_array($data, ["a" => ["filter" => FILTER_VALIDATE_INT, "flags" => $any]]),
                            filter_var_array($data, ["a" => ["filter" => FILTER_VALIDATE_INT, "options" => $any]]),
                            filter_var_array($data, ["a" => ["filter" => FILTER_CALLBACK, "options" => "strrev"]]),
                            filter_var_array($data, ["a" => 99999]),
                        ];
                    }

                    /** @var array{a: string} $data */
                    $data = ["a" => ""];
                    /** @var int $filter */
                    $filter = 257;
                    /** @var array{filter: 257, flags?: 33554432} $optional */
                    $optional = ["filter" => 257];
                    $int = filter_var_array($data, ["a" => $filter, "b" => FILTER_VALIDATE_INT]);
                    $optional_flags = filter_var_array($data, ["a" => $optional]);
                    $callback = filter_var_array($data, ["a" => ["filter" => FILTER_CALLBACK, "options" => "strrev"]]);
                    $invalid = filter_var_array($data, ["a" => 99999]);',
                'assertions' => [
                    '$int===' => 'array{a: mixed, b: null}',
                    '$optional_flags===' => 'array{a: mixed}',
                    '$callback===' => 'array{a: mixed}',
                    '$invalid===' => 'array{a: mixed}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'filterVarArrayIsGenericForADefinitionThatIsNotKnown' => [
                'code' => '<?php
                    /** @var array<string, int> $definition */
                    $definition = [];
                    /** @var array{a: 257, ...<string, int>} $open */
                    $open = ["a" => 257];
                    /** @var array{a: 257, b?: 257} $optional */
                    $optional = ["a" => 257];
                    $all = filter_var_array(["a" => "1"]);
                    $same = filter_var_array(["a" => "1"], FILTER_VALIDATE_INT);
                    $unknown = filter_var_array(["a" => "1"], $definition);
                    $unsealed = filter_var_array(["a" => "1"], $open);
                    /** @var list<mixed> $args */
                    $args = [];
                    $unpacked = filter_var_array(["a" => "1"], ...$args);
                    $optional_key = filter_var_array(["a" => "1", "b" => "2"], $optional);',
                'assertions' => [
                    '$all===' => 'array<array-key, mixed>|false|null',
                    '$same===' => 'array<array-key, mixed>|false|null',
                    '$unknown===' => 'array<array-key, mixed>|false|null',
                    '$unsealed===' => 'array<array-key, mixed>|false|null',
                    '$unpacked===' => 'array<array-key, mixed>|false|null',
                    '$optional_key===' => 'array{a: 1, b?: 2}',
                ],
                'ignored_issues' => ['MixedArgument'],
            ],
            'filterVarArrayThrowsOnFailure' => [
                'code' => '<?php
                    /** @var array{a: string, b?: string} $data */
                    $data = ["a" => ""];
                    $filter = ["filter" => FILTER_VALIDATE_INT, "flags" => FILTER_THROW_ON_FAILURE];
                    $values = filter_var_array($data, ["a" => $filter, "b" => $filter]);

                    /** @var array{b?: "x"} $invalid */
                    $invalid = [];
                    $missing = filter_var_array($invalid, ["b" => $filter]);

                    /** @return never */
                    function fails(): void {
                        filter_var_array(["a" => "x"], ["a" => ["filter" => FILTER_VALIDATE_INT, "flags" => FILTER_THROW_ON_FAILURE]]);
                    }',
                'assertions' => [
                    '$values===' => 'array{a: int, b: int|null}',
                    '$missing===' => 'array{b: null}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'filterInputArrayGivesTheShapeOfTheDefinition' => [
                'code' => '<?php
                    function page(): int
                    {
                        $input = filter_input_array(INPUT_GET, ["page" => FILTER_VALIDATE_INT]);

                        return is_array($input) && is_int($input["page"]) ? $input["page"] : 1;
                    }

                    /** @var 0|1 $type */
                    $type = INPUT_GET;
                    $get = filter_input_array(INPUT_GET, ["id" => FILTER_VALIDATE_INT, "name" => FILTER_DEFAULT]);
                    $optional = filter_input_array(INPUT_POST, ["id" => FILTER_VALIDATE_INT], false);
                    $server = filter_input_array(INPUT_SERVER, ["REQUEST_TIME" => FILTER_VALIDATE_INT]);
                    $any = filter_input_array($type, ["id" => FILTER_VALIDATE_INT]);
                    $all = filter_input_array(INPUT_GET);
                    $default = filter_input_array(INPUT_POST, FILTER_DEFAULT);
                    $ints = filter_input_array(INPUT_GET, FILTER_VALIDATE_INT);
                    $allOfServer = filter_input_array(INPUT_SERVER);
                    $allOfAny = filter_input_array($type);',
                'assertions' => [
                    '$get===' => 'array{id: false|int|null, name: false|null|string}|null',
                    '$optional===' => 'array{id?: false|int}|null',
                    '$server===' => 'array{REQUEST_TIME: int<1, max>|null}|null',
                    '$any===' => 'array{id: false|int|null}|null',
                    '$all===' => 'array<int|non-empty-string, Psalm\RecursiveTypes::RequestInput>|null',
                    '$default===' => 'array<int|non-empty-string, Psalm\RecursiveTypes::RequestInput>|null',
                    '$ints===' => 'array<array-key, mixed>|false|null',
                    '$allOfServer===' => 'array<array-key, mixed>|false|null',
                    '$allOfAny===' => 'array<array-key, mixed>|false|null',
                ],
            ],
            'parseStrGivesStringsAtAnyDepth' => [
                'code' => '<?php
                    parse_str("a[b][]=1", $query);
                    mb_parse_str("a[b][]=1", $mb_query);
                    $deep = $query["a"]["b"][0] ?? null;',
                'assertions' => [
                    '$query===' => 'array<array-key, array<int|non-empty-string, Psalm\RecursiveTypes::RequestInput>|string>',
                    '$mb_query===' => 'array<array-key, array<int|non-empty-string, Psalm\RecursiveTypes::RequestInput>|string>',
                    '$deep===' => 'array<int|non-empty-string, Psalm\RecursiveTypes::RequestInput>|null|string',
                ],
            ],
            'parseStrWithNamedArguments' => [
                'code' => '<?php
                    parse_str(string: "a=1", result: $query);
                    $a = $query["a"] ?? null;',
                'assertions' => [
                    '$a===' => 'array<int|non-empty-string, Psalm\RecursiveTypes::RequestInput>|null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'parseStrWithoutAResultBeforePhp80' => [
                'code' => '<?php
                    parse_str("a=1");
                    mb_parse_str("a=1");',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'callVariableVar' => [
                'code' => '<?php
                    class Foo
                    {
                        public static function someInt(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @return int
                     */
                    function makeInt()
                    {
                        $fooClass = Foo::class;
                        return $fooClass::someInt();
                    }',
            ],
            'expectsIterable' => [
                'code' => '<?php
                    function foo(iterable $i) : void {}
                    function bar(array $a) : void {
                        foo($a);
                    }',
            ],
            'getTypeHasValues' => [
                'code' => '<?php
                    /**
                     * @param mixed $maybe
                     */
                    function matchesTypes($maybe) : void {
                        $t = gettype($maybe);
                        if ($t === "object") {}
                    }',
            ],
            'getTypeSwitchClosedResource' => [
                'code' => '<?php
                    $data = "foo";
                    switch (gettype($data)) {
                        case "resource (closed)":
                        case "unknown type":
                            return "foo";
                    }',
            ],
            'getTypeSwitchFallingThroughAnImpossibleCase' => [
                'code' => '<?php
                    function f(int $data): string {
                        switch (gettype($data)) {
                            case "string":
                                echo "string";
                            case "unknown type":
                                return "s";
                        }

                        return "";
                    }',
            ],
            'functionResolutionInNamespace' => [
                'code' => '<?php
                    namespace Foo;
                    function sort(int $_) : void {}
                    sort(5);',
            ],
            'rangeWithIntStep' => [
                'code' => '<?php

                    function foo(int $bar) : string {
                        return (string) $bar;
                    }

                    foreach (range(1, 10, 1) as $x) {
                        foo($x);
                    }',
            ],
            'rangeWithNoStep' => [
                'code' => '<?php

                    function foo(int $bar) : string {
                        return (string) $bar;
                    }

                    foreach (range(1, 10) as $x) {
                        foo($x);
                    }',
            ],
            'rangeWithNoStepAndString' => [
                'code' => '<?php

                    function foo(string $bar) : void {}

                    foreach (range("a", "z") as $x) {
                        foo($x);
                    }',
            ],
            'rangeWithNumericOrNonNumericStrings' => [
                'code' => '<?php
                    function months(string $from, string $to): void {
                        foreach (range($from, $to) as $m) {
                            if (is_int($m)) {
                                echo "int";
                            }
                        }
                    }

                    $letters = range("a", "z");
                    $numbers = range("1", "12");
                    $lettersWithFloatStep = range("a", "c", 1.5);',
                'assertions' => [
                    '$letters===' => 'non-empty-list<string>',
                    '$numbers===' => 'non-empty-list<float|int|string>',
                    '$lettersWithFloatStep===' => 'non-empty-list<float|int|string>',
                ],
            ],
            'rangeWithFloatStep' => [
                'code' => '<?php

                    function foo(float $bar) : string {
                        return (string) $bar;
                    }

                    foreach (range(1, 10, .3) as $x) {
                        foo($x);
                    }',
            ],
            'rangeWithFloatStart' => [
                'code' => '<?php

                    function foo(float $bar) : string {
                        return (string) $bar;
                    }

                    foreach (range(1.5, 10) as $x) {
                        foo($x);
                    }',
            ],
            'rangeWithFloatBoundAndIntStep' => [
                'code' => '<?php
                    $start = range(1.5, 10);
                    $end = range(0, 2.5, 1);
                    $named = range(end: 2.5, start: 0);
                    $string = range("a", 2.5);',
                'assertions' => [
                    '$start===' => 'non-empty-list<float>',
                    '$end===' => 'non-empty-list<float>',
                    '$named===' => 'non-empty-list<float>',
                    '$string===' => 'non-empty-list<float>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'rangeWithIntOrFloatStep' => [
                'code' => '<?php
                    /** @var int|float */
                    $step = 1;
                    $a = range(1, 10, $step);

                    /** @var int */
                    $step = 1;
                    $b = range(1, 10, $step);

                    /** @var float */
                    $step = 1.;
                    $c = range(1, 10, $step);
                ',
                'assertions' => [
                    '$a' => 'non-empty-list<float|int>',
                    '$b' => 'non-empty-list<int>',
                    '$c' => 'non-empty-list<float>',
                ],
            ],
            'rangeWithFloatStepCanGiveIntsSincePhp83' => [
                'code' => '<?php
                    /** @return list<int> */
                    function wholeMarks(float $step): array {
                        $marks = [];
                        foreach (range(0, 20, $step) as $mark) {
                            if (is_int($mark)) {
                                $marks[] = $mark;
                            }
                        }

                        return $marks;
                    }

                    /** @var float */
                    $step = 1.;
                    $unknown = range(0, 3, $step);
                    $named = range(step: $step, start: 0, end: 3);
                    $unpacked = range(...[0, 3, $step]);
                    $range = range(...);
                    $callable = $range(0, 3, $step);
                    $floatBound = range(0.5, 3, $step);
                    $intStep = range(0, 3, 1);',
                'assertions' => [
                    '$unknown===' => 'non-empty-list<float|int>',
                    '$named===' => 'non-empty-list<float|int>',
                    '$unpacked===' => 'non-empty-list<float|int>',
                    '$callable===' => 'non-empty-list<float|int>',
                    '$floatBound===' => 'non-empty-list<float>',
                    '$intStep===' => 'non-empty-list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'rangeWithLiteralFloatStepSincePhp83' => [
                'code' => '<?php
                    $whole = range(0, 3, 1.0);
                    $negative = range(3, 0, -1.0);
                    $fraction = range(0, 3, 0.5);
                    $named = range(step: 0.5, start: 0, end: 3);
                    $tooBigForAnInt = range(PHP_INT_MIN, PHP_INT_MAX, 1e19);
                    $either = range(0, 3, rand(0, 1) ? 1.0 : 0.5);
                    $floatStart = range(0.0, 3, 1.0);
                    $floatEnd = range(0, 3.0, 1.0);
                    /** @var int|float */
                    $start = 0;
                    $intOrFloatBound = range($start, 3, 1.0);
                    $intOrFloatBoundWithFraction = range($start, 3, 0.5);
                    $stringEnd = range(0, "3", 1.0);
                    $stringsWithFraction = range("1", "3", 0.5);',
                'assertions' => [
                    '$whole===' => 'non-empty-list<int>',
                    '$negative===' => 'non-empty-list<int>',
                    '$fraction===' => 'non-empty-list<float>',
                    '$named===' => 'non-empty-list<float>',
                    '$tooBigForAnInt===' => 'non-empty-list<float>',
                    '$either===' => 'non-empty-list<float|int>',
                    '$floatStart===' => 'non-empty-list<float>',
                    '$floatEnd===' => 'non-empty-list<float>',
                    '$intOrFloatBound===' => 'non-empty-list<float|int>',
                    '$intOrFloatBoundWithFraction===' => 'non-empty-list<float>',
                    '$stringEnd===' => 'non-empty-list<float|int|string>',
                    '$stringsWithFraction===' => 'non-empty-list<float>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'rangeWithFloatStepGivesFloatsBeforePhp83' => [
                'code' => '<?php
                    /** @var float */
                    $step = 1.;
                    $unknown = range(0, 3, $step);
                    $whole = range(0, 3, 1.0);',
                'assertions' => [
                    '$unknown===' => 'non-empty-list<float>',
                    '$whole===' => 'non-empty-list<float>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'duplicateNamespacedFunction' => [
                'code' => '<?php
                    namespace Bar;

                    function sort() : void {}',
            ],
            'arrayMapAfterFunctionMissingFile' => [
                'code' => '<?php
                    require_once(FOO);
                    $urls = array_map("strval", [1, 2, 3]);',
                'assertions' => [],
                'ignored_issues' => ['UndefinedConstant', 'UnresolvableInclude'],
            ],
            'noNamespaceClash' => [
                'code' => '<?php
                    namespace FunctionNamespace {
                        function foo() : void {}
                    }

                    namespace ClassNamespace {
                        class Foo {}
                    }

                    namespace {
                        use ClassNamespace\Foo;
                        use function FunctionNamespace\foo;

                        new Foo();

                        foo();
                    }',
            ],
            'hashInit70' => [
                'code' => '<?php
                    $h = hash_init("sha256");',
                'assertions' => [
                    '$h' => 'resource',
                ],
                'ignored_issues' => [],
                'php_version' => '7.1',
            ],
            'hashInit71' => [
                'code' => '<?php
                    $h = hash_init("sha256");',
                'assertions' => [
                    '$h' => 'resource',
                ],
                'ignored_issues' => [],
                'php_version' => '7.1',
            ],
            'hashInit72' => [
                'code' => '<?php
                    $h = hash_init("sha256");',
                'assertions' => [
                    '$h' => 'HashContext|false',
                ],
                'ignored_issues' => [],
                'php_version' => '7.2',
            ],
            'hashInit73' => [
                'code' => '<?php
                    $h = hash_init("sha256");',
                'assertions' => [
                    '$h' => 'HashContext|false',
                ],
                'ignored_issues' => [],
                'php_version' => '7.3',
            ],
            'hashInit80' => [
                'code' => '<?php
                    $h = hash_init("sha256");',
                'assertions' => [
                    '$h' => 'HashContext',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullableByRef' => [
                'code' => '<?php
                    function foo(?string &$s) : void {}

                    function bar() : void {
                        foo($bar);
                    }',
            ],
            'getClassNewInstance' => [
                'code' => '<?php
                    interface I {}
                    class C implements I {}

                    class Props {
                        /** @var class-string<I>[] */
                        public $arr = [];
                    }

                    (new Props)->arr[] = get_class(new C);',
            ],
            'getClassVariable' => [
                'code' => '<?php
                    interface I {}
                    class C implements I {}
                    $c_instance = new C;

                    class Props {
                        /** @var class-string<I>[] */
                        public $arr = [];
                    }

                    (new Props)->arr[] = get_class($c_instance);',
            ],
            'getClassAnonymousNewInstance' => [
                'code' => '<?php
                    interface I {}

                    class Props {
                        /** @var class-string<I>[] */
                        public $arr = [];
                    }

                    (new Props)->arr[] = get_class(new class implements I{});',
            ],
            'getClassAnonymousVariable' => [
                'code' => '<?php
                    interface I {}
                    $anon_instance = new class implements I {};

                    class Props {
                        /** @var class-string<I>[] */
                        public $arr = [];
                    }

                    (new Props)->arr[] = get_class($anon_instance);',
            ],
            'mktime' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidScalarArgument */
                    $a = mktime("foo");
                    /** @psalm-suppress MixedArgument */
                    $b = mktime($GLOBALS["foo"]);
                    $c = mktime(1, 2, 3);',
                'assertions' => [
                    '$a' => 'false|int',
                    '$b' => 'false|int',
                    '$c' => 'int',
                ],
            ],
            'gmmktime' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidScalarArgument */
                    $a = gmmktime("foo");
                    /** @psalm-suppress MixedArgument */
                    $b = gmmktime($GLOBALS["foo"]);
                    $c = gmmktime(1, 2, 3);',
                'assertions' => [
                    '$a' => 'false|int',
                    '$b' => 'false|int',
                    '$c' => 'int',
                ],
            ],
            'strtotimeLiteral' => [
                'code' => '<?php
                    $a = strtotime("-6 month");
                    $b = strtotime("2020-01-01", 100);
                    $c = strtotime("not a date at all");
                    /** @var string $s */
                    $d = strtotime($s);
                    /** @var "now"|"garbage xx" $u */
                    $e = strtotime($u);',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                    '$c===' => 'false|int',
                    '$d===' => 'false|int',
                    '$e===' => 'false|int',
                ],
            ],
            'dateCreateLiteral' => [
                'code' => '<?php
                    $a = date_create("2020-01-01");
                    $b = date_create_immutable("-6 month");
                    $c = date_create();
                    $d = date_create("not a date at all");
                    $e = date_create_immutable("not a date at all");
                    /** @var string $s */
                    $f = date_create($s);
                    $g = date_create_immutable($s);
                    /** @var "now"|"garbage xx" $u */
                    $h = date_create($u);
                    /** @var DateTimeZone $tz */
                    $i = date_create("2020-01-01", $tz);
                    $k = \DATE_CREATE_IMMUTABLE("2020-01-01");
                    /** @var array{string} $args */
                    $l = date_create(...$args);
                    /** @var array{DateTimeZone} $rest */
                    $m = date_create("2020-01-01", ...$rest);
                    $n = date_create("not a date at all", ...$rest);',
                'assertions' => [
                    '$a===' => 'DateTime',
                    '$b===' => 'DateTimeImmutable',
                    '$c===' => 'DateTime',
                    '$d===' => 'DateTime|false',
                    '$e===' => 'DateTimeImmutable|false',
                    '$f===' => 'DateTime|false',
                    '$g===' => 'DateTimeImmutable|false',
                    '$h===' => 'DateTime|false',
                    '$i===' => 'DateTime',
                    '$k===' => 'DateTimeImmutable',
                    '$l===' => 'DateTime|false',
                    '$m===' => 'DateTime',
                    '$n===' => 'DateTime|false',
                ],
            ],
            'dateCreateNamedArguments' => [
                'code' => '<?php
                    /** @var DateTimeZone $tz */
                    $a = date_create(timezone: $tz, datetime: "2020-01-01");
                    $b = date_create(timezone: $tz);
                    $c = date_create(timezone: $tz, datetime: "not a date at all");
                    $d = date_create_immutable(datetime: "garbage xx");',
                'assertions' => [
                    '$a===' => 'DateTime',
                    '$b===' => 'DateTime',
                    '$c===' => 'DateTime|false',
                    '$d===' => 'DateTimeImmutable|false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'hrtime' => [
                'code' => '<?php
                    $a = hrtime(true);
                    $b = hrtime();
                    /** @psalm-suppress InvalidScalarArgument */
                    $c = hrtime(1);
                    $d = hrtime(false);',
                'assertions' => [
                    '$a' => 'int',
                    '$b' => 'list{int, int}',
                    '$c' => 'int|list{int, int}',
                    '$d' => 'list{int, int}',
                ],
            ],
            'builtinReturnTypeProvidersOnLessCommonCalls' => [
                'code' => '<?php
                    /** @return non-empty-list<int> */
                    function getList(): array {
                        return [1];
                    }
                    /** @return array{a: int, b?: int} */
                    function getShape(): array {
                        return ["a" => 1];
                    }
                    $a = sizeof(getList());
                    $b = COUNT(getShape());
                    $c = get_called_class();
                    $d = get_parent_class();
                    $e = count(...);
                    $f = hrtime(...);
                    $g = mb_strtolower(...);',
                'assertions' => [
                    '$a===' => 'int<1, max>',
                    '$b===' => 'int<1, 2>',
                    '$c===' => 'class-string',
                    '$d===' => 'class-string|false',
                    '$e===' => 'Closure[pure](Countable|array<array-key, mixed>, int=):int<0, max>',
                    '$f===' => 'Closure[time](false=):(array{0: int, 1: int}|false)',
                    '$g===' => 'Closure[pure](string, null|string=):lowercase-string',
                ],
                'ignored_issues' => ['DeprecatedFunction'],
                'php_version' => '8.1',
            ],
            'cryptIsAStringWhateverItsArguments' => [
                'code' => '<?php
                    /** @param mixed $mixed */
                    function test($mixed, ?string $nullable): void {
                        $a = crypt($mixed, "salt");
                        /** @psalm-check-type-exact $a = string */
                        $b = crypt($nullable, "salt");
                        /** @psalm-check-type-exact $b = string */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'PossiblyNullArgument'],
            ],
            'mbInternalEncoding' => [
                'code' => '<?php
                    final class Encoding {
                        public function __toString(): string {
                            return "UTF-8";
                        }
                    }

                    /**
                     * @template T as ?string
                     * @template TString as string
                     * @param T $template
                     * @param TString $string_template
                     * @param list<string> $list
                     */
                    function test(
                        mixed $mixed,
                        ?string $nullable,
                        string $string,
                        array $list,
                        Encoding $stringable,
                        ?string $template,
                        string $string_template,
                        int $int,
                    ): void {
                        $a = mb_internal_encoding();
                        /** @psalm-check-type-exact $a = string */
                        $b = mb_internal_encoding($string);
                        /** @psalm-check-type-exact $b = true */
                        $c = mb_internal_encoding(null);
                        /** @psalm-check-type-exact $c = string */
                        $d = mb_internal_encoding($nullable);
                        /** @psalm-check-type-exact $d = string|true */
                        $e = mb_internal_encoding($mixed);
                        /** @psalm-check-type-exact $e = string|true */
                        $f = mb_internal_encoding(...$list);
                        /** @psalm-check-type-exact $f = string|true */
                        $g = mb_internal_encoding($stringable);
                        /** @psalm-check-type-exact $g = true */
                        $h = mb_internal_encoding($template);
                        /** @psalm-check-type-exact $h = string|true */
                        $i = mb_internal_encoding($string_template);
                        /** @psalm-check-type-exact $i = true */
                        $j = mb_internal_encoding($int);
                        /** @psalm-check-type-exact $j = true */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'ImplicitToStringCast', 'InvalidScalarArgument'],
                'php_version' => '8.1',
            ],
            'mbInternalEncodingBeforePhp80' => [
                'code' => '<?php
                    /**
                     * @param mixed $mixed
                     * @param list<string> $list
                     */
                    function test($mixed, string $string, array $list): void {
                        $a = mb_internal_encoding();
                        /** @psalm-check-type-exact $a = string */
                        $b = mb_internal_encoding($string);
                        /** @psalm-check-type-exact $b = bool */
                        $c = mb_internal_encoding($mixed);
                        /** @psalm-check-type-exact $c = bool */
                        $d = mb_internal_encoding(null);
                        /** @psalm-check-type-exact $d = false */
                        $e = mb_internal_encoding(...$list);
                        /** @psalm-check-type-exact $e = bool|string */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'NullArgument'],
                'php_version' => '7.4',
            ],
            'hrtimePolyfillBeforePhp73KeepsItsDeclaredType' => [
                'code' => '<?php
                    function hrtime(bool $as_number = false): string {
                        return "polyfill";
                    }
                    $a = hrtime(true);',
                'assertions' => [
                    '$a===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '7.2',
            ],
            'hrtimeCanBeFloat' => [
                'code' => '<?php
                    $a = hrtime(true);

                    if (is_int($a)) {}
                    if (is_float($a)) {}',
            ],
            'min' => [
                'code' => '<?php
                    $a = min(0, 1);
                    $b = min([0, 1]);
                    $c = min("a", "b");
                    $d = min(1, 2, 3, 4);
                    $e = min(1, 2, 3, 4, 5);
                    $f = min(...[1, 2, 3]);',
                'assertions' => [
                    '$a' => 'int',
                    '$b' => 'int',
                    '$c' => 'string',
                    '$d' => 'int',
                    '$e' => 'int',
                    '$f' => 'int',
                ],
            ],
            'minUnpackedArg' => [
                'code' => '<?php
                    $f = min(...[1, 2, 3]);',
                'assertions' => [
                    '$f' => 'int',
                ],
            ],
            'sscanf' => [
                'code' => '<?php
                    sscanf("10:05:03", "%d:%d:%d", $hours, $minutes, $seconds);',
                'assertions' => [
                    '$hours' => 'float|int|null|string',
                    '$minutes' => 'float|int|null|string',
                    '$seconds' => 'float|int|null|string',
                ],
            ],
            'noImplicitAssignmentToStringFromMixedWithDocblockTypes' => [
                'code' => '<?php
                    /** @param string $s */
                    function takesString($s) : void {}
                    function takesInt(int $i) : void {}

                    /**
                     * @param mixed $s
                     * @psalm-suppress MixedArgument
                     */
                    function bar($s) : void {
                        takesString($s);
                        takesInt($s);
                    }',
            ],
            'ignoreNullableIssuesAfterMixedCoercion' => [
                'code' => '<?php
                    function takesNullableString(?string $s) : void {}
                    function takesString(string $s) : void {}

                    /**
                     * @param mixed $s
                     * @psalm-suppress MixedArgument
                     */
                    function bar($s) : void {
                        takesNullableString($s);
                        takesString($s);
                    }',
            ],
            'countableSimpleXmlElement' => [
                'code' => '<?php
                    $xml = new SimpleXMLElement("<?xml version=\"1.0\"?><a><b></b><b></b></a>");
                    echo count($xml);',
            ],
            'countableCallableArray' => [
                'code' => '<?php
                    /** @param callable|false $x */
                    function example($x) : void {
                        if (is_array($x)) {
                            echo "Count is: " . count($x);
                        }
                    }',
            ],
            'countNonEmptyArrayShouldBePositiveInt' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param non-empty-list $x
                     * @return positive-int
                     */
                    function example($x) : int {
                        return count($x);
                    }',
            ],
            'countListShouldBeZeroOrPositive' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param list $x
                     * @return positive-int|0
                     */
                    function example($x) : int {
                        return count($x);
                    }',
            ],
            'countArrayShouldBeZeroOrPositive' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param array $x
                     * @return positive-int|0
                     */
                    function example($x) : int {
                        return count($x);
                    }',
            ],
            'countEmptyArrayShouldBeZero' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param array<never, never> $x
                     * @return 0
                     */
                    function example($x) : int {
                        return count($x);
                    }',
            ],
            'countConstantSizeArrayShouldBeConstantInteger' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param array{int, int, string} $x
                     * @return 3
                     */
                    function example($x) : int {
                        return count($x);
                    }',
            ],
            'countCallableArrayShouldBe2' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @return 2
                     */
                    function example(callable $x) : int {
                        assert(is_array($x));
                        return count($x);
                    }',
            ],
            'countOnObjectShouldBePositive' => [
                'code' => '<?php
                    /** @return positive-int|0 */
                    function example(\Countable $x) : int {
                        return count($x);
                    }',
            ],
            'countOnPureObjectIsPure' => [
                'code' => '<?php
                    class PureCountable implements \Countable {
                        /** @psalm-pure */
                        public function count(): int { return 1; }
                    }
                    /** @psalm-pure */
                    function example(PureCountable $x) : int {
                        return count($x);
                    }',
            ],
            'refineWithTraitExists' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        if (trait_exists($s)) {
                            new ReflectionClass($s);
                        }
                    }',
            ],
            'refineWithClassExistsOrTraitExists' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        if (trait_exists($s) || class_exists($s)) {
                            new ReflectionClass($s);
                        }
                    }

                    function bar(string $s) : void {
                        if (class_exists($s) || trait_exists($s)) {
                            new ReflectionClass($s);
                        }
                    }

                    function baz(string $s) : void {
                        if (class_exists($s) || interface_exists($s) || trait_exists($s)) {
                            new ReflectionClass($s);
                        }
                    }',
            ],
            'minSingleArg' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidArgument */
                    min(0);',
            ],
            'allowIsCountableToInformType' => [
                'code' => '<?php
                    function getObject() : iterable{
                       return [];
                    }

                    $iterableObject = getObject();

                    if (is_countable($iterableObject)) {
                       if (count($iterableObject) === 0) {}
                    }',
            ],
            'unpackedShapeOfAnOverloadedBuiltinSelectsTheOverloadByItsElements' => [
                'code' => '<?php
                    /** @return array{string, array<string, int>} */
                    function replacements(): array {
                        return ["a", ["a" => 1]];
                    }

                    /** @return list{string, 0} */
                    function modeOfCount(): array {
                        return ["a", 0];
                    }

                    $pairs = strtr(...replacements());
                    $counts = count_chars(...modeOfCount());',
                'assertions' => [
                    '$pairs===' => 'string',
                    '$counts===' => 'array<int, int>|false',
                ],
            ],
            'unpackedListWithAnOptionalElementOfAnOverloadedBuiltinSelectsTheOverloadByItsElements' => [
                'code' => '<?php
                    /** @return list{0: string, 1?: 0} */
                    function modeOfCount(): array {
                        return ["a"];
                    }

                    $counts = count_chars(...modeOfCount());',
                'assertions' => [
                    '$counts===' => 'array<int, int>|false',
                ],
            ],
            'unpackedListWithAnOptionalElementOfAnOverloadedBuiltinReturnsWhatTheOverloadOfEachLengthReturns' => [
                'code' => '<?php
                    /** @return list{0: string, 1?: 3} */
                    function stringAndMaybeMode(): array {
                        return ["a"];
                    }

                    $counts = count_chars(...stringAndMaybeMode());',
                'assertions' => [
                    '$counts===' => 'array<int, int>|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unpackedListsWithOptionalElementsOfAnOverloadedBuiltinReturnWhatTheOverloadOfEachLengthReturns' => [
                'code' => '<?php
                    /** @return list{string} */
                    function aString(): array {
                        return ["a"];
                    }

                    /** @return list{0?: 4} */
                    function maybeMode(): array {
                        return [4];
                    }

                    $counts = count_chars("a", ...maybeMode());
                    $more_counts = count_chars(...aString(), ...maybeMode());',
                'assertions' => [
                    '$counts===' => 'array<int, int>|string',
                    '$more_counts===' => 'array<int, int>|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackedShapesOfAnOverloadedBuiltinAreBoundFromTheParametersTheEarlierOnesTake' => [
                'code' => '<?php
                    /** @return array{string, string} */
                    function stringAndFrom(): array {
                        return ["a", "b"];
                    }

                    /** @return array{string} */
                    function to(): array {
                        return ["c"];
                    }

                    $replaced = strtr(...stringAndFrom(), ...to());',
                'assertions' => [
                    '$replaced===' => 'string',
                ],
            ],
            'isIterableOfANonFinalClassOrAnInterfaceThatIsNotTraversable' => [
                'code' => '<?php
                    class Command {}
                    interface Cmd {}

                    function size(Command $c): void {
                        if (is_iterable($c)) {
                            /** @psalm-check-type-exact $c = Command&Traversable */
                            foreach ($c as $_) {}
                        }
                    }

                    function size2(Cmd $c): void {
                        if (is_iterable($c)) {
                            /** @psalm-check-type-exact $c = Cmd&Traversable */
                            foreach ($c as $_) {}
                        }
                    }

                    function negated(Command $c): void {
                        if (!is_iterable($c)) {
                            /** @psalm-check-type-exact $c = Command */
                            echo get_class($c);
                        }
                    }',
            ],
            'versionCompareAsCallable' => [
                'code' => '<?php
                    $a = ["1.0", "2.0"];
                    usort($a, "version_compare");',
            ],
            'coerceToObjectAfterBeingCalled' => [
                'code' => '<?php
                    class Foo {
                        public function bar() : void {}
                    }

                    function takesFoo(Foo $foo) : void {}

                    /** @param mixed $f */
                    function takesMixed($f) : void {
                        if (rand(0, 1)) {
                            $f = new Foo();
                        }
                        /** @psalm-suppress MixedArgument */
                        takesFoo($f);
                        $f->bar();
                    }',
            ],
            'functionExists' => [
                'code' => '<?php
                    if (!function_exists("in_array")) {
                        function in_array($a, $b) {
                            return true;
                        }
                    }',
            ],
            'callableArgumentWithFunctionExists' => [
                'code' => <<<'PHP'
                    <?php
                    if (function_exists('foo')) {
                        register_shutdown_function('foo');
                    }
                    PHP,
            ],
            'pregMatch' => [
                'code' => '<?php
                    function takesInt(int $i) : void {}

                    takesInt(preg_match("{foo}", "foo"));',
            ],
            'pregMatch2' => [
                'code' => '<?php
                    $r = preg_match("{foo}", "foo");',
                'assertions' => [
                    '$r===' => '0|1|false',
                ],
            ],
            'pregMatchWithMatches' => [
                'code' => '<?php
                    /** @param string[] $matches */
                    function takesMatches(array $matches) : void {}

                    preg_match("{foo}", "foo", $matches);

                    takesMatches($matches);',
            ],
            'pregMatchWithMatches2' => [
                'code' => '<?php
                    $r = preg_match("{foo}", "foo", $matches);',
                'assertions' => [
                    '$r===' => '0|1|false',
                    '$matches===' => 'array<array-key, string>',
                ],
            ],
            'pregMatchWithOffset' => [
                'code' => '<?php
                    /** @param string[] $matches */
                    function takesMatches(array $matches) : void {}

                    preg_match("{foo}", "foo", $matches, 0, 10);

                    takesMatches($matches);',
            ],
            'pregMatchWithOffset2' => [
                'code' => '<?php
                    $r = preg_match("{foo}", "foo", $matches, 0, 10);',
                'assertions' => [
                    '$r===' => '0|1|false',
                    '$matches===' => 'array<array-key, string>',
                ],
            ],
            'pregMatchWithFlags' => [
                'code' => '<?php
                    function takesInt(int $i) : void {}

                    if (preg_match("{foo}", "this is foo", $matches, PREG_OFFSET_CAPTURE)) {
                        takesInt($matches[0][1]);
                    }',
            ],
            'pregMatchWithFlagOffsetCapture' => [
                'code' => '<?php
                    $r = preg_match("{foo}", "foo", $matches, PREG_OFFSET_CAPTURE);',
                'assertions' => [
                    '$r===' => '0|1|false',
                    '$matches===' => "array<array-key, list{'', -1}|list{string, int<0, max>}>",
                ],
            ],
            'pregMatchWithMatchesAndNamedArguments' => [
                'code' => '<?php
                    preg_match("{foo}", "foo", $offset, offset: 1);
                    preg_match("{foo}", "foo", $flags, offset: 0, flags: PREG_OFFSET_CAPTURE);
                    preg_match_all("{foo}", "foo", $all, offset: 1);',
                'assertions' => [
                    '$offset===' => 'array<array-key, string>',
                    '$flags===' => "array<array-key, list{'', -1}|list{string, int<0, max>}>",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pregMatchWithFlagUnmatchedAsNull' => [
                'code' => '<?php
                    $r = preg_match("{foo}", "foo", $matches, PREG_UNMATCHED_AS_NULL);',
                'assertions' => [
                    '$r===' => '0|1|false',
                    '$matches===' => 'array<array-key, null|string>',
                ],
            ],
            'pregMatchWithFlagOffsetCaptureAndUnmatchedAsNull' => [
                'code' => '<?php
                    $r = preg_match("{foo}", "foo", $matches, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);',
                'assertions' => [
                    '$r===' => '0|1|false',
                    '$matches===' => 'array<array-key, list{null, -1}|list{string, int<0, max>}>',
                ],
            ],
            'pregMatchGroupsOfALiteralPattern' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function firstGroup(string $s): string {
                        if (preg_match("/([a-z]+)/", $s, $matches)) {
                            return $matches[1];
                        }

                        return "none";
                    }

                    $s = (string) getenv("S");

                    preg_match("/(a)/", $s, $all) === 1 || exit;
                    preg_match("/(a*)-(b|)(c?)(d{0,2})(\\b)/", $s, $empty) || exit;
                    preg_match("/a?/", $s, $nothing) || exit;
                    preg_match("/(a)?(b)/", $s, $optionalFirst) || exit;
                    preg_match("/(a)(b)?(c)*/", $s, $optionalLast) || exit;
                    preg_match("/(a)|(b)/", $s, $alternatives) || exit;
                    preg_match("/(?:(a)(b)|(c)(d)?(e)?)|(a)(f)/", $s, $groupInEachAlternative) || exit;
                    preg_match("/(a)|b/", $s, $alternativeWithoutGroup) || exit;
                    preg_match("{(a{2})}", $s, $delimiters) || exit;
                    preg_match("/(?<!(a))(?<=(b))(?i)(?>(c))(?i-s:(d))/", $s, $groupKinds) || exit;
                    preg_match("/(?:(a)|b)+(c){0}(d)/", $s, $nested) || exit;
                    preg_match("/(?<year>\d+)-(?P<month>\d*)(?\'day\'x)?/", $s, $named) || exit;
                    preg_match("/(?=(a))(?!(b))(c)/", $s, $lookaround) || exit;
                    preg_match("~([]()]+)([^]]*)\((?#(x)([[:alpha:](]+)~", $s, $notGroups) || exit;
                    preg_match("/ (a) # (b)
                        (c) [#(] /x", $s, $extended) || exit;
                    preg_match("/(é?)(\x{41}?)(\\\\101?)/u", $s, $multibyte) || exit;
                    preg_match("/(a)\\\\1(\\\\1)/", $s, $reference) || exit;
                    preg_match("/(a)/", $s, $offset, 0, 3) || exit;
                    preg_match(subject: $s, matches: $namedArgs, pattern: "/(a)/") || exit;',
                'assertions' => [
                    '$all===' => 'list{non-empty-string, non-empty-string}',
                    '$empty===' => 'list{non-empty-string, string, string, string, string, string}',
                    '$nothing===' => 'list{string}',
                    '$optionalFirst===' => 'list{non-empty-string, string, non-empty-string}',
                    '$optionalLast===' => 'list{0: non-empty-string, 1: non-empty-string, 2?: string, 3?: non-empty-string}',
                    '$alternatives===' => 'list{0: non-empty-string, 1: string, 2?: non-empty-string}',
                    '$groupInEachAlternative===' => 'list{0: non-empty-string, 1: string, 2: string, 3?: string, 4?: string, 5?: string, 6?: string, 7?: non-empty-string}',
                    '$alternativeWithoutGroup===' => 'list{0: non-empty-string, 1?: non-empty-string}',
                    '$delimiters===' => 'list{non-empty-string, non-empty-string}',
                    '$groupKinds===' => 'list{non-empty-string, string, non-empty-string, non-empty-string, non-empty-string}',
                    '$nested===' => 'list{non-empty-string, string, string, non-empty-string}',
                    '$named===' => 'array{0: non-empty-string, 1: non-empty-string, 2: string, 3: non-empty-string, day: non-empty-string, month: string, year: non-empty-string}|array{0: non-empty-string, 1: non-empty-string, 2: string, month: string, year: non-empty-string}',
                    '$lookaround===' => 'list{non-empty-string, non-empty-string, string, non-empty-string}',
                    '$notGroups===' => 'list{non-empty-string, non-empty-string, string, non-empty-string}',
                    '$extended===' => 'list{non-empty-string, non-empty-string, non-empty-string}',
                    '$multibyte===' => 'list{string, string, string, string}',
                    '$reference===' => 'list{non-empty-string, non-empty-string, string}',
                    '$offset===' => 'list{non-empty-string, non-empty-string}',
                    '$namedArgs===' => 'list{non-empty-string, non-empty-string}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pregMatchNamedGroupSetImpliesTheEarlierGroupsAreSet' => [
                'code' => '<?php
                    function named(string $s): string {
                        if (preg_match("/a(?<x>b)?(?<y>c)?/", $s, $m) !== 1 || !isset($m["y"])) {
                            return "";
                        }
                        /** @psalm-check-type-exact $m = array{0: non-empty-string, 1: string, 2: non-empty-string, x: string, y: non-empty-string} */;
                        return $m["x"] . $m[1];
                    }',
            ],
            'pregMatchGroupsOfALiteralPatternWithFlags' => [
                'code' => '<?php
                    $s = (string) getenv("S");

                    preg_match("/\\A0*([0-9]+)(?:\\.([0-9]{1,2})0{0,4})?\\z/", $s, $sum, PREG_UNMATCHED_AS_NULL) === 1 || exit;
                    [, $rubles, $kopecks] = $sum;
                    preg_match("/(a)(b)?(c*)?/", $s, $null, PREG_UNMATCHED_AS_NULL) || exit;
                    preg_match("/(a)(b)?(c)?/", $s, $offset, PREG_OFFSET_CAPTURE) || exit;
                    preg_match("/(a)(b)?/", $s, $both, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) || exit;
                    preg_match("/(?<x>a)?b/", $s, $named, PREG_UNMATCHED_AS_NULL) || exit;',
                'assertions' => [
                    '$sum===' => 'list{non-empty-string, non-empty-string, non-empty-string|null}',
                    '$rubles===' => 'non-empty-string',
                    '$kopecks===' => 'non-empty-string|null',
                    '$null===' => 'list{non-empty-string, non-empty-string, non-empty-string|null, string}',
                    '$offset===' => "list{0: list{non-empty-string, int<0, max>}, 1: list{non-empty-string, int<0, max>}, 2?: list{'', -1}|list{non-empty-string, int<0, max>}, 3?: list{non-empty-string, int<0, max>}}",
                    '$both===' => 'list{list{non-empty-string, int<0, max>}, list{non-empty-string, int<0, max>}, list{non-empty-string, int<0, max>}|list{null, -1}}',
                    '$named===' => 'array{0: non-empty-string, 1: non-empty-string|null, x: non-empty-string|null}',
                ],
            ],
            'pregMatchGroupsAfterAnExitWhereItDoesNotReturnOne' => [
                'code' => '<?php
                    $s = (string) getenv("S");

                    if (preg_match("/\\A0*([0-9]+)(?:\\.([0-9]{1,2})0{0,4})?\\z/", $s, $sum, PREG_UNMATCHED_AS_NULL) !== 1) {
                        exit;
                    }
                    [, $rubles, $kopecks] = $sum;',
                'assertions' => [
                    '$sum===' => 'list{non-empty-string, non-empty-string, non-empty-string|null}',
                    '$rubles===' => 'non-empty-string',
                    '$kopecks===' => 'non-empty-string|null',
                ],
            ],
            'pregMatchOptionalGroupThatCanBeEmptyIsAlwaysThere' => [
                'code' => '<?php
                    function more(string $post): string {
                        if (preg_match("/<!--more(.*?)?-->/", $post, $matches)) {
                            return $matches[1];
                        }

                        return "";
                    }

                    $s = (string) getenv("S");

                    preg_match("/a(b*)*/", $s, $star) || exit;
                    preg_match("/a(b*){0,2}/", $s, $range) || exit;
                    preg_match("/a(b*){0,}/", $s, $openRange) || exit;
                    preg_match("/a(b*)?+/", $s, $possessive) || exit;
                    preg_match("/a(b|)?/", $s, $emptyAlternative) || exit;
                    preg_match("/a(b?c{0}(?i)d??)?/", $s, $sequence) || exit;
                    preg_match("/a((?:b*)+)?/", $s, $repeated) || exit;
                    preg_match("/a(?:(b*)c*)?/", $s, $nested) || exit;
                    preg_match("/a(?<x>b*)?/", $s, $named) || exit;
                    preg_match("/a(b*) ? +/x", $s, $spacedPossessive) || exit;',
                'assertions' => [
                    '$star===' => 'list{non-empty-string, string}',
                    '$range===' => 'list{non-empty-string, string}',
                    '$openRange===' => 'list{non-empty-string, string}',
                    '$possessive===' => 'list{non-empty-string, string}',
                    '$emptyAlternative===' => 'list{non-empty-string, string}',
                    '$sequence===' => 'list{non-empty-string, string}',
                    '$repeated===' => 'list{non-empty-string, string}',
                    '$nested===' => 'list{non-empty-string, string}',
                    '$named===' => 'array{0: non-empty-string, 1: string, x: string}',
                    '$spacedPossessive===' => 'list{non-empty-string, string}',
                ],
            ],
            'pregMatchCreatesTheOffsetOfItsMatchesNamedFirst' => [
                'code' => '<?php
                    /** @param array{x?: string} $a */
                    function f(array $a, string $s): array {
                        preg_match(matches: $a["m"], pattern: "/a/", subject: $s);

                        return $a["m"];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pregMatchOptionalGroupThatCanBeSkipped' => [
                'code' => '<?php
                    $s = (string) getenv("S");

                    preg_match("/a(b)?/", $s, $notEmpty) || exit;
                    preg_match("/a(b*c)?/", $s, $notEmptySequence) || exit;
                    preg_match("/a(b*)??/", $s, $lazy) || exit;
                    preg_match("/a(b*){0,2}?/", $s, $lazyRange) || exit;
                    preg_match("/a(b*){0}/", $s, $never) || exit;
                    preg_match("/a(b*){0,0}/", $s, $neverRange) || exit;
                    preg_match("/a(b*)?/U", $s, $ungreedy) || exit;
                    preg_match("/a(?U)(b*)?/", $s, $inlineUngreedy) || exit;
                    preg_match("/a(?i-s:(?U:(b*)?))/", $s, $groupUngreedy) || exit;
                    preg_match("/(a?+)?ab/", $s, $possessive) || exit;
                    preg_match("/((?:a*)++)?ab/", $s, $possessiveGroup) || exit;
                    preg_match("/((?>a?))?ab/", $s, $atomic) || exit;
                    preg_match("/a(\\b)?b/", $s, $boundary) || exit;
                    preg_match("/a($)?b/", $s, $anchor) || exit;
                    preg_match("/a((?=b)c*)?d/", $s, $lookahead) || exit;
                    preg_match("/a((?!d)c*)?d/", $s, $negativeLookahead) || exit;
                    preg_match("/(a*)?(?!\\\\1)b/", $s, $reference) || exit;
                    preg_match("/a(?:b(c*))?d/", $s, $nested) || exit;
                    preg_match("/a(b*)? ?b/x", $s, $spacedLazy) || exit;
                    preg_match("/a(b*)?(?#c)?b/", $s, $commentedLazy) || exit;
                    preg_match("/(a? +)?ab/x", $s, $spacedPossessive) || exit;
                    preg_match("/(a?(?#c)+)?ab/", $s, $commentedPossessive) || exit;',
                'assertions' => [
                    '$notEmpty===' => 'list{0: non-empty-string, 1?: non-empty-string}',
                    '$notEmptySequence===' => 'list{0: non-empty-string, 1?: non-empty-string}',
                    '$lazy===' => 'list{0: non-empty-string, 1?: string}',
                    '$lazyRange===' => 'list{0: non-empty-string, 1?: string}',
                    '$never===' => 'list{0: non-empty-string, 1?: string}',
                    '$neverRange===' => 'list{0: non-empty-string, 1?: string}',
                    '$ungreedy===' => 'list{0: non-empty-string, 1?: string}',
                    '$inlineUngreedy===' => 'list{0: non-empty-string, 1?: string}',
                    '$groupUngreedy===' => 'list{0: non-empty-string, 1?: string}',
                    '$possessive===' => 'list{0: non-empty-string, 1?: string}',
                    '$possessiveGroup===' => 'list{0: non-empty-string, 1?: string}',
                    '$atomic===' => 'list{0: non-empty-string, 1?: string}',
                    '$boundary===' => 'list{0: non-empty-string, 1?: string}',
                    '$anchor===' => 'list{0: non-empty-string, 1?: string}',
                    '$lookahead===' => 'list{0: non-empty-string, 1?: string}',
                    '$negativeLookahead===' => 'list{0: non-empty-string, 1?: string}',
                    '$reference===' => 'list{0: non-empty-string, 1?: string}',
                    '$nested===' => 'list{0: non-empty-string, 1?: string}',
                    '$spacedLazy===' => 'list{0: non-empty-string, 1?: string}',
                    '$commentedLazy===' => 'list{0: non-empty-string, 1?: string}',
                    '$spacedPossessive===' => 'list{0: non-empty-string, 1?: string}',
                    '$commentedPossessive===' => 'list{0: non-empty-string, 1?: string}',
                ],
            ],
            'pregMatchGroupsOfAPatternPsalmCannotTell' => [
                'code' => '<?php
                    $s = (string) getenv("S");
                    $flags = $s === "" ? PREG_UNMATCHED_AS_NULL : 0;

                    preg_match("/" . $s . "(a)/", $s, $dynamic) || exit;
                    preg_match("/(a)/", $s, $withFlags, $flags) || exit;
                    preg_match("/(?|(a)|(b))/", $s, $branchReset) || exit;
                    preg_match("/(?(?=a)(a)|(b))/", $s, $condition) || exit;
                    preg_match("/(a)(*ACCEPT)(b)/", $s, $verb) || exit;
                    preg_match("/a\K(b)/", $s, $startReset) || exit;
                    preg_match("/(a)(?1)/", $s, $subroutine) || exit;
                    preg_match("/\Q(\E(a)/", $s, $quoted) || exit;
                    preg_match("/(?x) (a) #(b)/", $s, $inlineExtended) || exit;
                    preg_match("/(a{,3})/", $s, $ambiguousQuantifier) || exit;
                    preg_match("/(?J)(?<x>a)(?<x>b)/", $s, $sameName) || exit;
                    preg_match("/(a)/n", $s, $notCapturing) || exit;
                    preg_match("/(a/", $s, $invalid) || exit;
                    preg_match("/(a)/", $s, $comparedToZero) > -1 || exit;
                    $result = preg_match("/(a)/", $s, $mayNotMatch);',
                'assertions' => [
                    '$dynamic===' => 'array<array-key, string>',
                    '$withFlags===' => 'array<array-key, null|string>',
                    '$branchReset===' => 'array<array-key, string>',
                    '$condition===' => 'array<array-key, string>',
                    '$verb===' => 'array<array-key, string>',
                    '$startReset===' => 'array<array-key, string>',
                    '$subroutine===' => 'array<array-key, string>',
                    '$quoted===' => 'array<array-key, string>',
                    '$inlineExtended===' => 'array<array-key, string>',
                    '$ambiguousQuantifier===' => 'array<array-key, string>',
                    '$sameName===' => 'array<array-key, string>',
                    '$notCapturing===' => 'array<array-key, string>',
                    '$invalid===' => 'array<array-key, string>',
                    '$comparedToZero===' => 'array<array-key, string>',
                    '$mayNotMatch===' => 'array<array-key, string>',
                ],
            ],
            'importedPregMatchComparedToOne' => [
                'code' => '<?php
                    namespace App;

                    use function preg_match as matches;

                    function f(string $s): void {
                        if (matches("/^(a)(b)$/", $s, $m) === 1) {
                            /** @psalm-check-type-exact $m = list{non-empty-string, non-empty-string, non-empty-string} */
                        }
                    }',
            ],
            'pregMatchOfTheNamespaceComparedToOneIsNotTheBuiltinOne' => [
                'code' => '<?php
                    namespace App;

                    /** @param-out list<int> $m */
                    function preg_match(string $pattern, string $s, mixed &$m): int {
                        $m = [strlen($pattern . $s)];

                        return 1;
                    }

                    function f(string $s): void {
                        if (preg_match("/^(a)(b)$/", $s, $m) === 1) {
                            /** @psalm-check-type-exact $m = list<int> */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pregMatchGroupsInAnAndWhoseVariableWasAssignedBefore' => [
                'code' => '<?php
                    /** @param non-empty-string $s */
                    function accepts(string $s): bool {
                        return $s !== "x";
                    }

                    function emptyArray(string $s): bool {
                        $m = [];

                        return preg_match("/a:([a-z]+)/", $s, $m) === 1 && accepts($m[1]);
                    }

                    function null(string $s): bool {
                        $m = null;

                        return preg_match("/a:([a-z]+)/", $s, $m) && accepts($m[1]);
                    }

                    function otherShape(string $s): bool {
                        preg_match("/(a)(b)(c)/", $s, $m) === 1 || exit;
                        $result = preg_match("/a:([a-z]+)/", $s, $m) === 1 && accepts($m[1]);

                        return $result;
                    }

                    function nested(?string $s): bool {
                        $m = [];

                        return $s !== null && preg_match("/a:([a-z]+)/", $s, $m) === 1 && accepts($m[1]);
                    }

                    function subject(string $m): bool {
                        return preg_match("/a:([a-z]+)/", $m, $m) === 1 && accepts($m[1]);
                    }',
            ],
            'byRefArgumentInANestedAndReplacesTheEmptyArray' => [
                'code' => '<?php
                    /** @param non-empty-string $pattern */
                    function f(?string $s, string $pattern): bool {
                        $m = [];

                        return $s !== null && preg_match($pattern, $s, $m) === 1 && strlen($m[1]) > 1;
                    }',
            ],
            'pregMatchGroupsAreThoseOfTheLastPatternMatched' => [
                'code' => '<?php
                    /** @return list{non-empty-string, non-empty-string} */
                    function both(string $s): array {
                        if (preg_match("/(a)(b)/", $s, $m) && preg_match("/(c)/", $s, $m)) {
                            return $m;
                        }
                        if (!preg_match("/(?<x>a)/", $s, $m) || !preg_match("/(c)/", $s, $m)) {
                            return ["", ""] === $m ? ["a", "a"] : ["b", "b"];
                        }

                        return $m;
                    }

                    /** @return list{0: non-empty-string, 1: non-empty-string, 2?: non-empty-string} */
                    function either(string $s): array {
                        if (preg_match("/(a)(b)/", $s, $m) || preg_match("/(c)/", $s, $m)) {
                            return $m;
                        }
                        if (!preg_match("/(d)(e)/", $s, $m) && !preg_match("/(f)/", $s, $m)) {
                            return ["a", "a"];
                        }

                        return $m;
                    }

                    /** @return non-empty-string */
                    function sameShapeTwice(string $s): string {
                        if (preg_match("/(a)/", $s, $m)) {
                            return $m[1];
                        } elseif (preg_match("/(b)/", $s, $m) === 1) {
                            return $m[1];
                        }
                        if (!preg_match("/(c)/", $s, $m)) {
                            if (!preg_match("/(d)/", $s, $m)) {
                                return "none";
                            }
                        }

                        return $m[1];
                    }',
            ],
            'theCountOfAReplacementIsAnIntAndItsOldValueIsNotChecked' => [
                'code' => '<?php
                    $text = "abca";
                    $changes = -1;
                    $a = str_replace("a", "b", $text, $changes);
                    $c1 = $changes;
                    $changes = -1;
                    $b = str_ireplace("a", "b", $text, $changes);
                    $c2 = $changes;
                    $changes = -1;
                    $c = preg_replace("/a/", "b", $text, -1, $changes);
                    $c3 = $changes;
                    $changes = -1;
                    $d = preg_replace_callback("/a/", static fn(array $m): string => "b", $text, -1, $changes);
                    $c4 = $changes;
                    $changes = -1;
                    $e = preg_filter("/a/", "b", $text, -1, $changes);
                    $c5 = $changes;
                    $changes = -1;
                    $f = preg_replace_callback_array(["/a/" => static fn(array $m): string => "b"], $text, -1, $changes);
                    $c6 = $changes;
                    str_replace("a", "b", $text, $fresh);',
                'assertions' => [
                    '$c1===' => 'int<0, max>',
                    '$c2===' => 'int<0, max>',
                    '$c3===' => 'int<0, max>',
                    '$c4===' => 'int<0, max>',
                    '$c5===' => 'int<0, max>',
                    '$c6===' => 'int<0, max>',
                    '$fresh===' => 'int<0, max>',
                ],
            ],
            'pregReplaceCallback' => [
                'code' => '<?php
                    function foo(string $s) : string {
                        return preg_replace_callback(
                            \'/<files (psalm-version="[^"]+") (?:php-version="(.+)">\n)/\',
                            /** @param string[] $matches */
                            function (array $matches) : string {
                                return $matches[1];
                            },
                            $s
                        );
                    }',
            ],
            'pregReplaceCallbackWithArray' => [
                'code' => '<?php
                    /**
                     * @param string[] $ids
                     */
                    function(array $ids): array {
                        return \preg_replace_callback(
                            "/(a)(b)(c)(d)/",
                            fn (array $matches) => $matches[4],
                            $ids
                        );
                    };',
                    'assertions' => [],
                    'ignored_issues' => [],
                    'php_version' => '7.4',
            ],
            'replaceCallbacksMayReturnWhatPhpConvertsToAString' => [
                'code' => '<?php
                    function countMatches(string $text): ?string {
                        return preg_replace_callback("/a+/", static fn(array $match): int => count($match), $text);
                    }

                    function halfMatches(string $text): ?string {
                        return preg_replace_callback("/a+/", static fn(array $match): float => count($match) / 2, $text);
                    }

                    function describeMatches(string $text): ?string {
                        return preg_replace_callback("/a+/", static fn(array $match): Stringable => new Exception(), $text);
                    }

                    function countEachMatch(string $text): ?string {
                        return preg_replace_callback_array(["/a+/" => static fn(array $match): int => count($match)], $text);
                    }

                    function halfEachMatch(string $text): ?string {
                        return preg_replace_callback_array(
                            ["/a+/" => static fn(array $match): float => count($match) / 2],
                            $text,
                        );
                    }

                    function describeEachMatch(string $text): ?string {
                        return preg_replace_callback_array(
                            ["/a+/" => static fn(array $match): Stringable => new Exception()],
                            $text,
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'compactDefinedVariable' => [
                'code' => '<?php
                    /**
                     * @return array<string, mixed>
                     */
                    function foo(int $a, string $b, bool $c) : array {
                        return compact("a", "b", "c");
                    }',
            ],
            'setCookiePhp73' => [
                'code' => '<?php
                    setcookie(
                        "name",
                        "value",
                        [
                            "path"     => "/",
                            "expires"  => 0,
                            "httponly" => true,
                            "secure"   => true,
                            "samesite" => "Lax"
                        ]
                    );',
            ],
            'printrBadArg' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidScalarArgument */
                    $a = print_r([], 1);
                    echo $a;',
            ],
            'dontCoerceCallMapArgs' => [
                'code' => '<?php
                    function getStr() : ?string {
                        return rand(0,1) ? "test" : null;
                    }

                    function test() : void {
                        $g = getStr();
                        /** @psalm-suppress PossiblyNullArgument */
                        $x = strtoupper($g);
                        $c = "prefix " . (strtoupper($g ?? "") === "x" ? "xa" : "ya");
                        echo "$x, $c\n";
                    }',
            ],
            'mysqliRealConnectFunctionAllowsNullParameters' => [
                'code' => '<?php
                    $mysqli = mysqli_init();
                    mysqli_real_connect($mysqli, null, \'test\', null);',
            ],
            'callUserFunc' => [
                'code' => '<?php
                    $func = function(int $arg1, int $arg2) : int {
                        return $arg1 * $arg2;
                    };

                    $a = call_user_func($func, 2, 4);',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'callUserFuncArray' => [
                'code' => '<?php
                    $func = function(int $arg1, int $arg2) : int {
                        return $arg1 * $arg2;
                    };

                    $a = call_user_func_array($func, [2, 4]);',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'callUserFuncOfTheNamespaceIsNotTheBuiltin' => [
                'code' => '<?php
                    namespace App;

                    $a = call_user_func("strlen", []);
                    $b = call_user_func_array("strlen", 1);
                    $c = namespace\call_user_func("strlen", []);

                    /** @param list<int> $values */
                    function call_user_func(string $name, array $values): string {
                        return $name . count($values);
                    }

                    function call_user_func_array(string $name, int $value): string {
                        return $name . $value;
                    }',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'string',
                    '$c' => 'string',
                ],
            ],
            'callUserFuncImportedFromAnotherNamespaceIsNotTheBuiltin' => [
                'code' => '<?php
                    namespace Lib {
                        /** @param list<int> $values */
                        function run(string $name, array $values): string {
                            return $name . count($values);
                        }
                    }

                    namespace App {
                        use function Lib\run as call_user_func;

                        echo call_user_func("strlen", []);
                    }',
            ],
            'callUserFuncImportedUnderAnotherNameIsTheBuiltin' => [
                'code' => '<?php
                    namespace App;

                    use function call_user_func as call;
                    use function call_user_func_array as callWithArray;

                    function length(string $s): int { return \strlen($s); }

                    $a = call("App\length", "a");
                    $b = callWithArray("App\length", ["a"]);',
                'assertions' => [
                    '$a' => 'int',
                    '$b' => 'int',
                ],
            ],
            'missingImportedFunctionIsNotTheGlobalOne' => [
                'code' => '<?php
                    namespace App;

                    use function Missing\is_string;

                    /** @var int|string $value */
                    $value = 1;
                    $kept = is_string($value) ? $value : 0;

                    /** @var list<int|string> $values */
                    $values = [];
                    $filtered = \array_filter($values, is_string(...));',
                'assertions' => [
                    '$kept' => 'int|string',
                    '$filtered' => 'array<int<0, max>, int|string>',
                ],
                'ignored_issues' => ['UndefinedFunction', 'MixedArgument'],
                'php_version' => '8.1',
            ],
            'callUserFuncArrayPassesAReferenceOfAListWithAReference' => [
                'code' => '<?php
                    /** @param array<int> $items */
                    function add(array &$items, int $item): int {
                        $items[] = $item;

                        return count($items);
                    }

                    $items = [1];
                    $count = call_user_func_array("add", [&$items, 2]);

                    $add = add(...);
                    call_user_func_array($add, [&$items, 3]);

                    $closure = static function (array &$list): void {
                        $list[] = 4;
                    };
                    call_user_func_array($closure, [&$items]);',
                'assertions' => [
                    '$count' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callUserFuncArrayKeepsTheTypeOfAVariableItTakesByReference' => [
                'code' => '<?php
                    /** @param array<int> $items */
                    function add(array &$items, int $item): void {
                        $items[] = $item;
                    }

                    $items = [1];
                    call_user_func_array("add", [&$items, 2]);',
                'assertions' => [
                    '$items===' => 'array<array-key, int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callUserFuncArrayForgetsAVariableACallableMayTakeByReference' => [
                'code' => '<?php
                    function emit(callable $listener): string
                    {
                        $stopped = false;
                        call_user_func_array($listener, [\'event\', &$stopped]);

                        return $stopped ? \'stopped\' : \'done\';
                    }

                    emit(static function (string $_event, bool &$stopped): void {
                        $stopped = true;
                    });',
            ],
            'callUserFuncArrayForgetsAVariableItPassesByReferenceToAByValueCallableParam' => [
                'code' => '<?php
                    /** @return callable(string, int): void */
                    function getCallback(): callable {
                        return static function (string $_event, int $_i): void {};
                    }

                    $event = "event";
                    $n = 1;
                    call_user_func_array(getCallback(), [$event, &$n]);',
                'assertions' => [
                    '$n===' => 'mixed',
                    '$event===' => '\'event\'',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callUserFuncArrayForgetsAnArrayItemItPassesByReferenceToACallable' => [
                'code' => '<?php
                    /** @return callable(bool): void */
                    function getCallback(): callable {
                        return static function (bool $_b): void {};
                    }

                    $items = [false];
                    call_user_func_array(getCallback(), [&$items[0]]);',
                'assertions' => [
                    '$items===' => 'list{mixed}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callUserFuncArrayTypesAVariableItPassesToAByReferenceCallableParam' => [
                'code' => '<?php
                    /** @return callable(int&): void */
                    function getCallback(): callable {
                        return static function (int &$i): void {
                            $i++;
                        };
                    }

                    $n = 1;
                    call_user_func_array(getCallback(), [&$n]);',
                'assertions' => [
                    '$n===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callUserFuncArrayKeepsTheTypeOfAVariableAFunctionTakesByValue' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    $n = 1;
                    call_user_func_array("takesInt", [&$n]);

                    $s = "x";
                    call_user_func_array("ord", [&$s]);',
                'assertions' => [
                    '$n===' => '1',
                    '$s===' => '\'x\'',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callUserFuncArrayTypesAVariableItPassesToAByReferenceParamOfInvoke' => [
                'code' => '<?php
                    final class Counter {
                        public function __invoke(int &$n): void {
                            ++$n;
                        }
                    }

                    $n = 1;
                    call_user_func_array(new Counter(), [&$n]);',
                'assertions' => [
                    '$n===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'dateTest' => [
                'code' => '<?php
                    $y = date("Y");
                    $ym = date("Ym");
                    $y_m = date("Y-m");
                    $m = date("m");
                    $F = date("F");
                    $y2 = date("Y", 10000);
                    $F2 = date("F", 10000);
                    /** @psalm-suppress MixedArgument */
                    $F3 = date("F", $GLOBALS["F3"]);
                    $gm_y = gmdate("Y");
                    $gm_ym = gmdate("Ym");
                    $gm_m = gmdate("m");
                    $gm_F = gmdate("F");
                    $gm_y2 = gmdate("Y", 10000);
                    $gm_F2 = gmdate("F", 10000);
                    /** @psalm-suppress MixedArgument */
                    $gm_F3 = gmdate("F", $GLOBALS["F3"]);',
                'assertions' => [
                    '$y===' => 'numeric-string',
                    '$ym===' => 'numeric-string',
                    '$y_m===' => 'non-empty-string',
                    '$m===' => 'numeric-string',
                    '$F===' => $month_names,
                    '$y2===' => 'numeric-string',
                    '$F2===' => $month_names,
                    '$F3===' => $month_names,
                    '$gm_y===' => 'numeric-string',
                    '$gm_ym===' => 'numeric-string',
                    '$gm_m===' => 'numeric-string',
                    '$gm_F===' => $month_names,
                    '$gm_y2===' => 'numeric-string',
                    '$gm_F2===' => $month_names,
                    '$gm_F3===' => $month_names,
                ],
            ],
            'sscanfReturnTypeWithTwoParameters' => [
                'code' => '<?php
                    $data = sscanf("42 psalm road", "%s %s");',
                'assertions' => [
                    '$data' => 'list<float|int|null|string>|null',
                ],
            ],
            'sscanfReturnTypeWithMoreThanTwoParameters' => [
                'code' => '<?php
                    $n = sscanf("42 psalm road", "%s %s", $p1, $p2);',
                'assertions' => [
                    '$n' => 'int',
                    '$p1' => 'float|int|null|string',
                    '$p2' => 'float|int|null|string',
                ],
            ],
            'strGetCsvOfABlankLineIsAListOfNull' => [
                'code' => '<?php
                    /** @var non-empty-string $line */
                    $line = "\\r";
                    $row = str_getcsv($line, ",", "\\"", "");
                    $blank = $row === [null];
                    $empty = str_getcsv("", ",", "\\"", "");
                    $crlf = str_getcsv("\\r\\n", ",", "\\"", "");
                    $fields = str_getcsv("a,b", ",", "\\"", "");',
                'assertions' => [
                    '$row===' => 'list{null|string, ...<string>}',
                    '$blank===' => 'bool',
                    '$empty===' => 'list{null}',
                    '$crlf===' => 'list{null}',
                    '$fields===' => 'non-empty-list<string>',
                ],
            ],
            'writeArgsAllowed' => [
                'code' => '<?php
                    /**
                     * @param non-empty-string $pattern
                     * @param 0|256|512|768 $flags
                     * @return false|int
                     */
                    function safeMatch(string $pattern, string $subject, ?array $matches = null, int $flags = 0) {
                        return \preg_match($pattern, $subject, $matches, $flags);
                    }

                    safeMatch("/a/", "b");',
            ],
            'fgetcsv' => [
                'code' => '<?php
                    $headers = fgetcsv(fopen("test.txt", "r"));
                    if (empty($headers)) {
                        throw new Exception("invalid headers");
                    }
                    print_r(array_map("strval", $headers));',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'allowListEqualToRange' => [
                'code' => '<?php
                    /** @param array<int, int> $two */
                    function collectCommit(array $one, array $two) : void {
                        if ($one && array_values($one) === array_values($two)) {}
                    }',
            ],
            'pregMatchAll' => [
                'code' => '<?php
                    /**
                     * @return array<list<string>>
                     */
                    function extractUsernames(string $input): array {
                        preg_match_all(\'/([a-zA-Z])*/\', $input, $matches);

                        return $matches;
                    }',
            ],
            'pregMatchAllOffsetCapture' => [
                'code' => '<?php
                    function foo(string $input): array {
                        preg_match_all(\'/([a-zA-Z])*/\', $input, $matches, PREG_OFFSET_CAPTURE);

                        return $matches[0];
                    }',
            ],
            'pregMatchAllReturnsFalse' => [
                'code' => '<?php
                    /**
                     * @return int|false
                     */
                    function badpattern() {
                        return @preg_match_all("foo", "foo", $matches);
                    }',
            ],
            'strposAllowDictionary' => [
                'code' => '<?php
                    function sayHello(string $format): void {
                        if (strpos("abcdefghijklmno", $format) !== false) {}
                    }',
            ],
            'curlInitIsResourceAllowedIn7x' => [
                'code' => '<?php
                    $ch = curl_init();
                    if (!is_resource($ch)) {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'pregSplit' => [
                'code' => '<?php
                    /** @return non-empty-list */
                    function foo(string $s) {
                        return preg_split("/ /", $s);
                    }',
            ],
            'pregSplitWithFlags' => [
                'code' => '<?php
                    /** @return list<string> */
                    function foo(string $s) {
                        return preg_split("/ /", $s, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE);
                    }',
            ],
            'mbConvertEncodingWithArray' => [
                'code' => '<?php
                    /**
                     * @param array<int, string> $str
                     * @return array<int, string>
                     */
                    function test2(array $str): array {
                        return mb_convert_encoding($str, "UTF-8", "UTF-8");
                    }',
            ],
            'getDebugType' => [
                'code' => '<?php
                    function foo(mixed $var) : void {
                        switch (get_debug_type($var)) {
                            case "string":
                                echo "a string";
                                break;

                            case Exception::class;
                                echo "an Exception with message " . $var->getMessage();
                                break;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
                'php_version' => '8.0',
            ],
            'getDebugTypeOfATemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return T
                     */
                    function id(mixed $x): mixed {
                        return $x;
                    }

                    /**
                     * @template T
                     * @param T|int $x
                     */
                    function any(mixed $x): void {
                        $type = get_debug_type(id($x));
                        if ($type !== "int") {
                            echo "not an int";
                        }
                    }

                    /**
                     * @template T of int
                     * @param T|string $x
                     */
                    function intOrString(int|string $x): void {
                        $type = get_debug_type(id($x));
                        if ($type === "int") {
                            echo "int";
                        }
                    }

                    /**
                     * @template T
                     * @param T $x
                     * @return non-falsy-string
                     */
                    function nonFalsy(mixed $x): string {
                        return get_debug_type(id($x));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ksortOfAListWithFlags' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(array $list): void {
                        ksort($list, SORT_STRING);
                        foreach ($list as $key => $value) {
                            echo $key, $value;
                        }
                    }',
            ],
            'getTypeAndGetDebugTypeAreNonFalsy' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function a(mixed $x): string {
                        $t = gettype($x);
                        return $t;
                    }
                    /** @return non-falsy-string */
                    function b(mixed $x): string {
                        $t = gettype($x);
                        return $t;
                    }
                    /** @return non-empty-string */
                    function c(mixed $x): string {
                        $t = get_debug_type($x);
                        return $t;
                    }
                    /** @return non-falsy-string */
                    function d(mixed $x): string {
                        $t = get_debug_type($x);
                        return $t;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getTypeDoubleThenInt' => [
                'code' => '<?php
                    function safe_float(mixed $val): bool {
                        switch (gettype($val)) {
                            case "double":
                            case "integer":
                                return true;
                            // ... more cases omitted
                            default:
                                return false;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'maxWithFloats' => [
                'code' => '<?php
                    function foo(float $_float): void
                    {}

                    foo(max(1.1, 1.2));',
            ],
            'maxWithObjects' => [
                'code' => '<?php
                    function foo(DateTimeImmutable $fooDate): string
                    {
                        return $fooDate->format("Y");
                    }

                    foo(max(new DateTimeImmutable(), new DateTimeImmutable()));',
            ],
            'maxWithMisc' => [
                'code' => '<?php
                    $a = max(new DateTimeImmutable(), 1.2);',
                'assertions' => [
                    '$a' => 'DateTimeImmutable|float',
                ],
            ],
            'maxUnpackArray' => [
                'code' => '<?php
                    $files = [
                        __FILE__,
                        __FILE__,
                        __FILE__,
                        __FILE__,
                    ];

                    $a = array_map("filemtime", $files);
                    $b = array_map(
                        function (string $file): int {
                            return filemtime($file);
                        },
                        $files,
                    );
                    $A = max(filemtime(__FILE__), ...$a);
                    $B = max(filemtime(__FILE__), ...$b);

                    echo date("c", $A), "\n", date("c", $B);
                ',
            ],
            'maxUnpackArrayWithNonInt' => [
                'code' => '<?php
                    $max = max(1, 2, ...[new DateTime(), 3, 4]);
                ',
                'assertions' => [
                    '$max===' => '1|2|3|4|DateTime',
                ],
            ],
            'strtolowerEmptiness' => [
                'code' => '<?php
                    /** @param non-empty-string $s */
                    function foo(string $s) : void {
                        $s = strtolower($s);

                        foo($s);
                    }',
            ],
            'htmlspecialcharsOfInvalidUtf8WithoutEntSubstituteIsEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param non-empty-string $input */
                    function escape(string $input): string {
                        $escaped = htmlspecialchars($input, ENT_QUOTES);
                        if ($escaped === '') {
                            throw new RuntimeException('invalid UTF-8');
                        }
                        return $escaped;
                    }

                    /**
                     * @param non-empty-string $s
                     * @param 11|9 $substituting_flags
                     */
                    function f(string $s, int $substituting_flags): void {
                        $default = htmlspecialchars($s);
                        $substitute = htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE);
                        $substituting = htmlspecialchars($s, $substituting_flags);
                        $ignore = htmlspecialchars($s, ENT_QUOTES | ENT_IGNORE);
                        $named = htmlspecialchars(flags: ENT_QUOTES, string: $s);
                        $ascii = htmlspecialchars('<a>', ENT_QUOTES);
                        $single_byte = htmlspecialchars($s, ENT_QUOTES, 'ISO-8859-1');
                        $named_single_byte = htmlspecialchars($s, ENT_QUOTES, encoding: 'windows-1252');
                        $utf8 = htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
                        $unsupported = htmlspecialchars($s, ENT_QUOTES, 'latin1');

                        /** @psalm-check-type-exact $default = non-empty-string */
                        /** @psalm-check-type-exact $substitute = non-empty-string */
                        /** @psalm-check-type-exact $substituting = non-empty-string */
                        /** @psalm-check-type-exact $ignore = string */
                        /** @psalm-check-type-exact $named = string */
                        /** @psalm-check-type-exact $ascii = non-empty-string */
                        /** @psalm-check-type-exact $single_byte = non-empty-string */
                        /** @psalm-check-type-exact $named_single_byte = non-empty-string */
                        /** @psalm-check-type-exact $utf8 = string */
                        /** @psalm-check-type-exact $unsupported = string */
                    }

                    /**
                     * @param non-empty-string $s
                     * @param 11|9 $substituting_flags
                     */
                    function ignoring(string $s, int $substituting_flags): void {
                        $ignore_and_substitute = htmlspecialchars($s, ENT_QUOTES | ENT_IGNORE | ENT_SUBSTITUTE);

                        /** @psalm-check-type-exact $ignore_and_substitute = string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'htmlspecialcharsOfAClassStringOrANumericStringIsNonEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param class-string $class
                     * @param numeric-string $number
                     * @param non-empty-string|class-string $either
                     */
                    function f(object $o, string $class, string $number, string $either): void {
                        $of_class_of_object = htmlspecialchars($o::class);
                        $of_class = htmlspecialchars($class);
                        $of_literal_class = htmlspecialchars(stdClass::class, ENT_QUOTES);
                        $of_number = htmlspecialchars($number, ENT_QUOTES);
                        $of_either = htmlspecialchars($either);

                        /** @psalm-check-type-exact $of_class_of_object = non-empty-string */
                        /** @psalm-check-type-exact $of_class = non-empty-string */
                        /** @psalm-check-type-exact $of_literal_class = non-empty-string */
                        /** @psalm-check-type-exact $of_number = non-empty-string */
                        /** @psalm-check-type-exact $of_either = non-empty-string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'htmlspecialcharsBefore81DoesNotSubstituteByDefault' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param non-empty-string $s */
                    function f(string $s): void {
                        $default = htmlspecialchars($s);
                        $ascii = htmlspecialchars('<a>');

                        /** @psalm-check-type-exact $default = string */
                        /** @psalm-check-type-exact $ascii = non-empty-string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'preventObjectLeakingFromCallmapReference' => [
                'code' => '<?php
                    function one(): void
                    {
                        try {
                            exec("", $output);
                        } catch (Exception $e){
                        }
                    }

                    function two(): array
                    {
                        exec("", $lines);
                        return $lines;
                    }',
            ],
            'execOutputEmptyArrayIsListOfStrings' => [
                'code' => '<?php
                    $bar = array();
                    exec("pwd", $bar);

                    $baz = [];
                    exec("pwd", $baz, $code);

                    $foo = null;
                    exec("pwd", $foo);

                    /** @var array<string> $existing */
                    $existing = [];
                    exec("pwd", $existing);',
                'assertions' => [
                    '$bar===' => 'list<string>',
                    '$baz===' => 'list<string>',
                    '$foo===' => 'list<string>',
                    '$existing===' => 'array<array-key, mixed>',
                ],
            ],
            'execReplacesWhatIsNoArray' => [
                'code' => '<?php
                    $string = "";
                    exec("ls", $string);
                    $false = false;
                    exec("ls", $false);
                    $empty = [];
                    exec("ls", $empty);
                    exec("ls", $undefined);
                    $filled = ["a" => 1];
                    exec("ls", $filled);
                    /** @var array<string> */
                    $maybe_empty = $_GET["lines"];
                    exec("ls", $maybe_empty);

                    $code = "";
                    exec("ls", $lines, $code);
                    $other_code = false;
                    exec("ls", $lines, $other_code);

                    echo $string[0] ?? "";',
                'assertions' => [
                    '$string' => 'list<string>',
                    '$false' => 'list<string>',
                    '$empty' => 'list<string>',
                    '$undefined' => 'list<string>',
                    '$filled' => 'array<array-key, mixed>',
                    '$code' => 'int',
                    '$other_code' => 'int',
                    '$maybe_empty' => 'array<array-key, mixed>',
                ],
            ],
            'array_is_list' => [
                'code' => '<?php
                    function getArray() : array {
                        return [];
                    }
                    $s = getArray();
                    assert(array_is_list($s));
                    ',
                'assertions' => [
                    '$s' => 'list<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'trimOfALiteralStringIsALiteralString' => [
                'code' => '<?php
                    $a = trim("  abc \n");
                    $b = ltrim("  abc  ");
                    $c = rtrim("  abc  ");
                    $d = chop("abc \n");
                    $e = trim("xxabcxx", "x");
                    $f = trim("abc", "");
                    $g = trim("");
                    $h = trim("\0\x0B\t abc \r");
                    $i = ltrim("0012", "0");

                    /** @param "string"|"int"|"float" $type */
                    function takesAType(string $type): void {}

                    takesAType(trim("string "));',
                'assertions' => [
                    '$a===' => '\'abc\'',
                    '$b===' => '\'abc  \'',
                    '$c===' => '\'  abc\'',
                    '$d===' => '\'abc\'',
                    '$e===' => '\'abc\'',
                    '$f===' => '\'abc\'',
                    '$g===' => '\'\'',
                    '$h===' => '\'abc\'',
                    '$i===' => '\'12\'',
                ],
            ],
            'trimOfALiteralStringIgnoresTheCaseOfTheCall' => [
                'code' => '<?php
                    $a = LTRIM("  abc  ");
                    $b = \\rtrim("  abc  ");
                    $c = Chop("  abc  ");
                    $d = \\TRIM("  abc  ");',
                'assertions' => [
                    '$a===' => '\'abc  \'',
                    '$b===' => '\'  abc\'',
                    '$c===' => '\'  abc\'',
                    '$d===' => '\'abc\'',
                ],
                'ignored_issues' => ['WrongCaseFunction'],
            ],
            'trimThatIsNotOfOneLiteralKeepsTheStubType' => [
                'code' => '<?php
                    /** @var string $s */
                    $s = getenv("X");
                    /** @var "a "|"b " $union */
                    $union = rand(0, 1) ? "a " : "b ";
                    /** @var string $chars */
                    $chars = getenv("Y");

                    $a = trim($s);
                    $b = trim($union);
                    $c = trim("abc ", $chars);
                    $d = trim("abc", "a..c");
                    $e = trim(string: " abc ");
                    $f = trim(...["abc "]);
                    $g = trim(" abc ", " ", "extra");',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'lowercase-string',
                    '$c===' => 'lowercase-string',
                    '$d===' => 'lowercase-string',
                    '$e===' => 'lowercase-string',
                    '$f===' => '\'abc\'',
                ],
                'ignored_issues' => ['TooManyArguments'],
            ],
            'strtolowerOfAStringableObjectIsNotRedundant' => [
                'code' => '<?php
                    class Test {
                        public function __toString(): string {
                            return "AAA";
                        }
                    }

                    function lower(Test $test, Stringable $stringable): string {
                        return strtolower($test) . strtolower($stringable);
                    }',
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.1',
            ],
            'objectWithRefinedToStringReturnMatchesStringParameter' => [
                'code' => '<?php
                    final class LowercaseText {
                        /** @return lowercase-string */
                        public function __toString(): string {
                            return "lowercase";
                        }
                    }

                    /** @param lowercase-string $value */
                    function acceptsLowercase(string $value): void {}

                    /** @psalm-suppress ImplicitToStringCast */
                    acceptsLowercase(new LowercaseText());',
                'php_version' => '8.1',
            ],
            'genericObjectWithRefinedToStringReturnMatchesStringParameter' => [
                'code' => '<?php
                    /** @template T of string */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private string $value) {}

                        /** @return T */
                        public function __toString(): string {
                            return $this->value;
                        }
                    }

                    /** @param lowercase-string $value */
                    function acceptsLowercase(string $value): void {}

                    /** @var Box<lowercase-string> $box */
                    $box = new Box("lowercase");

                    /** @psalm-suppress ImplicitToStringCast */
                    acceptsLowercase($box);',
                'php_version' => '8.1',
            ],
            'stringConditionOnObjectPreservesObjectType' => [
                'code' => '<?php
                    final class Path {
                        public function __toString(): string {
                            return "path";
                        }

                        public function getElement(): string {
                            return "element";
                        }
                    }

                    function getElement(Path $path): string {
                        if (str_starts_with($path, "p")) {
                            return $path->getElement();
                        }

                        return "";
                    }',
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.1',
            ],
            'failedNestedStringCastDoesNotLeakFromArray' => [
                'code' => '<?php
                    final class Join {
                        public function __toString(): string {
                            return "join";
                        }
                    }

                    /**
                     * @param string|object|list<string>|array{join: array<int|string, object>} $part
                     */
                    function add(string|object|array $part): void {}

                    add(["root" => new Join()]);',
                'ignored_issues' => ['InvalidScalarArgument'],
                'php_version' => '8.1',
            ],
            'strReplaceWithAsManyReplacementsAsSearches' => [
                'code' => '<?php
                    /** @var string $subject */
                    $subject = getenv("X");
                    /** @var list<string> $searches */
                    $searches = [];
                    /** @var list<string> $replacements */
                    $replacements = [];
                    /** @var list{0?: string, 1?: string} $optional */
                    $optional = [];

                    $a = str_replace(["a", "b"], ["x", "y"], $subject);
                    $b = str_replace(["a", "b"], ["x", "y", "z"], $subject);
                    $c = str_replace(["a", "b"], "x", $subject);
                    $d = str_replace(["a", "b"], [], $subject);
                    $e = str_replace($searches, ["x"], $subject);
                    $f = str_replace(["a", "b"], $replacements, $subject);
                    $g = str_replace(["a", "b"], $optional, $subject);
                    $h = str_replace("a", "x", $subject);
                    $i = str_replace(...["a", "x", $subject]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'array_is_list_on_empty_array' => [
                'code' => '<?php
                    $a = [];
                    if(array_is_list($a)) {
                        //$a is still empty array
                    }
                    ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'array_is_list_keeps_keyed_array_shape' => [
                'code' => '<?php
                    /** @param array{0: string, 1: string[]} $arr */
                    function f(array $arr): string {
                        if (!array_is_list($arr)) {
                            throw new Exception();
                        }
                        [$a0, $a1] = $arr;
                        return $a0 . implode("", $a1);
                    }

                    /** @var array{0: string, 1: int} $s */
                    $s = [];
                    assert(array_is_list($s));
                    ',
                'assertions' => [
                    '$s===' => 'list{string, int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'array_is_list_keeps_optional_keys_of_keyed_array' => [
                'code' => '<?php
                    /** @var array{0: string, 1?: int} $s */
                    $s = [];
                    assert(array_is_list($s));

                    /** @var array{0?: string, 1: int} $t */
                    $t = [];
                    assert(array_is_list($t));
                    ',
                'assertions' => [
                    '$s===' => 'list{0: string, 1?: int}',
                    '$t===' => 'list{string, int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'array_is_list_keeps_callable_keyed_array' => [
                'code' => '<?php
                    /** @var array $c */
                    $c = [];
                    assert(is_callable($c));
                    assert(array_is_list($c));
                    ',
                'assertions' => [
                    '$c===' => 'callable-list{class-string|object, non-empty-string}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'array_is_list_on_keyed_array_with_extra_keys' => [
                'code' => '<?php
                    /** @var array{0: string, ...<int, bool>} $s */
                    $s = [];
                    assert(array_is_list($s));
                    ',
                'assertions' => [
                    '$s===' => 'non-empty-list<bool|string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'possiblyUndefinedArrayDestructurationOnOptionalArg' => [
                'code' => '<?php
                    class A
                    {
                    }

                    function foo(A $a1, A $a2 = null): void
                    {
                    }

                    $arguments = [new A()];
                    if (mt_rand(1, 10) > 5) {
                        // when this is done outside if - no errors
                        $arguments[] = new A();
                    }

                    foo(...$arguments);
                    ',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'is_aWithStringableClass' => [
                'code' => '<?php
                    /**
                     * @psalm-var class-string<Throwable> $exceptionType
                     */
                    if (\is_a(new Exception(), $exceptionType)) {}
                    ',
            ],
            'strposFirstParamAllowClassString' => [
                'code' => '<?php
                    function sayHello(string $needle): void {
                        if (strpos(DateTime::class, $needle) !== false) {}
                    }',
            ],
            'mb_strtolowerProducesStringWithSecondArgument' => [
                'code' => '<?php
                    /** @var non-empty-string $a */
                    $a = "École";
                    $r = mb_strtolower($a, "BASE64");
                    /** @var string $b */
                    $b = "";
                    $s = mb_strtolower($b, "BASE64");
                    $t = mb_strtolower("ABC", "BASE64");
                    $u = mb_strtolower("", "BASE64");
                ',
                'assertions' => [
                    '$r===' => 'non-empty-string',
                    '$s===' => 'string',
                    '$t===' => 'non-empty-string',
                    '$u===' => 'string',
                ],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'mb_strtolowerProducesLowercaseStringWithNullOrAbsentEncoding' => [
                'code' => '<?php
                    /** @var non-empty-string $i */
                    $i = "École";
                    /** @var string $j */
                    $j = "";
                    $a = mb_strtolower($i);
                    $b = mb_strtolower($i, null);
                    $c = mb_strtolower($j);
                    $d = mb_strtolower($j, null);
                    $e = mb_strtolower("AAA");
                    $f = mb_strtolower("AAA", null);
                    $g = mb_strtolower("");
                    $h = mb_strtolower("", null);
                ',
                'assertions' => [
                    '$a===' => 'non-empty-lowercase-string',
                    '$b===' => 'non-empty-lowercase-string',
                    '$c===' => 'lowercase-string',
                    '$d===' => 'lowercase-string',
                    '$e===' => '\'aaa\'',
                    '$f===' => '\'aaa\'',
                    '$g===' => "''",
                    '$h===' => "''",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'mb_strtolowerOfAStringThatIsNeverEmptyIsNonEmpty' => [
                'code' => '<?php
                    /** @var class-string $a */
                    $a = stdClass::class;
                    /** @var class-string<Countable>|non-empty-string $b */
                    $b = Countable::class;
                    /** @var class-string|string $c */
                    $c = "";
                    $d = mb_strtolower($a);
                    $e = mb_strtolower($b);
                    $f = mb_strtolower($c);
                    $g = mb_strtolower(get_class(new stdClass()));

                    /**
                     * @template C of class-string
                     * @template S of non-empty-string
                     * @param C $class
                     * @param S $string
                     * @param trait-string $trait
                     * @return list<non-empty-lowercase-string>
                     */
                    function lower(string $class, string $string, string $trait): array {
                        return [mb_strtolower($class), mb_strtolower($string), mb_strtolower($trait)];
                    }
                ',
                'assertions' => [
                    '$d===' => 'lowercase-string&non-falsy-string',
                    '$e===' => 'non-empty-lowercase-string',
                    '$f===' => 'lowercase-string',
                    '$g===' => 'lowercase-string&non-falsy-string',
                ],
            ],
            'count_charsProducesArrayOrString' => [
                'code' => '<?php
                    $a = count_chars("foo");
                    $b = count_chars("foo", 1);
                    $c = count_chars("foo", 2);
                    $d = count_chars("foo", 3);
                    $e = count_chars("foo", 4);
                ',
                'assertions' => [
                    '$a===' => 'array<int, int>',
                    '$b===' => 'array<int, int>',
                    '$c===' => 'array<int, int>',
                    '$d===' => 'string',
                    '$e===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'argumentSplitBetweenTheSignaturesOfABuiltinReturnsWhatAnyOfThemDoes' => [
                'code' => '<?php
                    /** @param 0|3 $mode */
                    function literals(int $mode): void {
                        $chars = count_chars("foo", $mode);
                        /** @psalm-check-type-exact $chars = array<int, int>|string */
                    }

                    /** @psalm-suppress ArgumentTypeCoercion */
                    function anyInt(int $mode): void {
                        $chars = count_chars("foo", $mode);
                        /** @psalm-check-type-exact $chars = array<int, int>|string */
                        if (is_array($chars)) {
                            echo count($chars);
                        }
                    }

                    /** @psalm-suppress PossiblyInvalidArgument */
                    function twoArguments(bool $b): void {
                        $chars = count_chars($b ? "foo" : [], $b ? 1 : 3);
                        /** @psalm-check-type-exact $chars = array<int, int>|string */
                    }

                    /** @param 3|4 $mode */
                    function oneSignature(int $mode): void {
                        $chars = count_chars("foo", $mode);
                        /** @psalm-check-type-exact $chars = string */
                    }

                    /** @param list{0: string, 1?: 0|3} $args */
                    function unpacked(array $args): void {
                        $chars = count_chars(...$args);
                        /** @psalm-check-type-exact $chars = array<int, int>|string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'argumentSplitBetweenTheSignaturesOfABuiltinIsAccepted' => [
                'code' => '<?php
                    function time_(bool $as_number): void {
                        hrtime($as_number);
                    }

                    function cookie(bool $session): void {
                        setcookie("name", "value", $session ? 0 : ["expires" => 3, "secure" => true]);
                        setcookie("name", "value", expires_or_options: $session ? 0 : 3);
                    }

                    /** @param "C"|list<string> $locales */
                    function locale(string|array $locales): void {
                        setlocale(LC_ALL, $locales);
                    }

                    /**
                     * @param array<int>|ArrayObject<int, int> $values
                     * @psalm-suppress DeprecatedFunction, RawObjectIteration
                     */
                    function walk(array|ArrayObject $values): void {
                        array_walk($values, function (int $_value): void {});
                    }

                    /** @param mysqli_result<array<string, string>> $result */
                    function rows(mysqli_result $result, bool $assoc): void {
                        $result->fetch_all($assoc ? MYSQLI_ASSOC : MYSQLI_NUM);
                    }',
                'assertions' => [],
                'ignored_issues' => ['InsecureCookie'],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfABuiltinWithSeveralSignatures' => [
                'code' => '<?php
                    $max = max(...);
                    $max(1, 2);

                    $min = Closure::fromCallable("min");
                    $min(1, 2);

                    array_map(max(...), [1], [2]);

                    /** @param resource $file */
                    function scan($file): void {
                        $scan = fscanf(...);
                        $scan($file, "%d", $number);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'UnusedFunctionCall'],
                'php_version' => '8.1',
            ],
            'unpackedArgumentOfABuiltinWithSeveralSignatures' => [
                'code' => '<?php
                    /** @param class-string-map<T, T> $map */
                    function classStringMap(array $map): void {
                        /** @psalm-suppress MixedArgument */
                        count_chars("foo", ...$map);
                    }

                    /** @param Traversable<int, 1|2> $modes */
                    function traversable(Traversable $modes): void {
                        $chars = count_chars("foo", ...$modes);
                        /** @psalm-check-type-exact $chars = array<int, int> */
                    }

                    /** @param non-empty-list<int> $ints */
                    function ints(array $ints): int {
                        return max(...$ints);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'functionsThatNeverReturnAnEmptyString' => [
                'code' => '<?php
                    /**
                     * @var int $n
                     * @var float $x
                     * @var mixed $m
                     */
                    $a = dechex($n);
                    $b = decbin($n);
                    $c = decoct($n);
                    $d = number_format($x);
                    $e = serialize($m);
                    $h = spl_object_hash(new stdClass());
                    $i = sha1("a");
                    $j = sha1("a", true);',
                'assertions' => [
                    '$a===' => 'non-empty-string',
                    '$b===' => 'non-empty-string',
                    '$c===' => 'non-empty-string',
                    '$d===' => 'non-empty-string',
                    '$e===' => 'non-empty-string',
                    '$h===' => 'non-falsy-string',
                    '$i===' => 'non-falsy-string',
                    '$j===' => 'non-falsy-string',
                ],
                'ignored_issues' => ['DeprecatedFunction', 'WeakHash'],
            ],
            'strSplitOfANonEmptyStringIsANonEmptyList' => [
                'code' => '<?php
                    /**
                     * @var non-empty-string $ne
                     * @var string $s
                     * @var non-falsy-string $nf
                     */
                    $a = str_split($ne);
                    $b = str_split($ne, 2);
                    $c = str_split($s);
                    $d = str_split("abc");
                    $e = str_split($nf, 3);',
                'assertions' => [
                    '$a===' => 'non-empty-list<non-empty-string>',
                    '$b===' => 'non-empty-list<non-empty-string>',
                    '$c===' => 'list<non-empty-string>',
                    '$d===' => 'non-empty-list<non-empty-string>',
                    '$e===' => 'non-empty-list<non-empty-string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'positionsAndWrittenBytesAreNotNegative' => [
                'code' => '<?php
                    /**
                     * @var string $s
                     * @var resource $stream
                     */
                    $strrpos = strrpos($s, "b");
                    $strripos = strripos($s, "b");
                    $mb_strpos = mb_strpos($s, "b");
                    $mb_stripos = mb_stripos($s, "b");
                    $mb_strrpos = mb_strrpos($s, "b");
                    $mb_strripos = mb_strripos($s, "b");
                    $grapheme_strpos = grapheme_strpos($s, "b");
                    $grapheme_stripos = grapheme_stripos($s, "b");
                    $grapheme_strrpos = grapheme_strrpos($s, "b");
                    $grapheme_strripos = grapheme_strripos($s, "b");
                    $iconv_strpos = iconv_strpos($s, "b");
                    $iconv_strrpos = iconv_strrpos($s, "b");
                    $fwrite = fwrite($stream, "abc");
                    $fputs = fputs($stream, "abc");
                    $gzwrite = gzwrite($stream, "abc");
                    $gzputs = gzputs($stream, "abc");
                    $fputcsv = fputcsv($stream, ["abc"], ",", "\"", "");
                    $file = (new SplFileObject("a", "w"))->fwrite("abc");
                    $temp_file = (new SplTempFileObject())->fwrite("abc");
                    $file_csv = (new SplFileObject("a", "w"))->fputcsv(["abc"], ",", "\"", "");
                    $temp_file_csv = (new SplTempFileObject())->fputcsv(["abc"], ",", "\"", "");',
                'assertions' => [
                    '$strrpos===' => 'false|int<0, max>',
                    '$strripos===' => 'false|int<0, max>',
                    '$mb_strpos===' => 'false|int<0, max>',
                    '$mb_stripos===' => 'false|int<0, max>',
                    '$mb_strrpos===' => 'false|int<0, max>',
                    '$mb_strripos===' => 'false|int<0, max>',
                    '$grapheme_strpos===' => 'false|int<0, max>',
                    '$grapheme_stripos===' => 'false|int<0, max>',
                    '$grapheme_strrpos===' => 'false|int<0, max>',
                    '$grapheme_strripos===' => 'false|int<0, max>',
                    '$iconv_strpos===' => 'false|int<0, max>',
                    '$iconv_strrpos===' => 'false|int<0, max>',
                    '$fwrite===' => 'false|int<0, max>',
                    '$fputs===' => 'false|int<0, max>',
                    '$gzwrite===' => 'false|int<0, max>',
                    '$gzputs===' => 'false|int<0, max>',
                    '$file===' => 'false|int<0, max>',
                    '$temp_file===' => 'false|int<0, max>',
                    '$fputcsv===' => 'false|int<0, max>',
                    '$file_csv===' => 'false|int<0, max>',
                    '$temp_file_csv===' => 'false|int<0, max>',
                ],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '8.5',
            ],
            'positionsAndWrittenBytesAreNotNegativeBeforePhp80' => [
                'code' => '<?php
                    /**
                     * @var string $s
                     * @var resource $stream
                     */
                    $strrpos = strrpos($s, "b");
                    $strripos = strripos($s, "b");
                    $mb_strpos = mb_strpos($s, "b");
                    $mb_stripos = mb_stripos($s, "b");
                    $mb_strrpos = mb_strrpos($s, "b");
                    $mb_strripos = mb_strripos($s, "b");
                    $grapheme_strpos = grapheme_strpos($s, "b");
                    $grapheme_stripos = grapheme_stripos($s, "b");
                    $grapheme_strrpos = grapheme_strrpos($s, "b");
                    $grapheme_strripos = grapheme_strripos($s, "b");
                    $iconv_strpos = iconv_strpos($s, "b");
                    $iconv_strrpos = iconv_strrpos($s, "b");
                    $fwrite = fwrite($stream, "abc");
                    $fputs = fputs($stream, "abc");
                    $gzwrite = gzwrite($stream, "abc");
                    $gzputs = gzputs($stream, "abc");
                    $fputcsv = fputcsv($stream, ["abc"], ",", "\"", "");
                    $file = (new SplFileObject("a", "w"))->fwrite("abc");
                    $temp_file = (new SplTempFileObject())->fwrite("abc");
                    $file_csv = (new SplFileObject("a", "w"))->fputcsv(["abc"], ",", "\"", "");
                    $temp_file_csv = (new SplTempFileObject())->fputcsv(["abc"], ",", "\"", "");',
                'assertions' => [
                    '$strrpos===' => 'false|int<0, max>',
                    '$strripos===' => 'false|int<0, max>',
                    '$mb_strpos===' => 'false|int<0, max>',
                    '$mb_stripos===' => 'false|int<0, max>',
                    '$mb_strrpos===' => 'false|int<0, max>',
                    '$mb_strripos===' => 'false|int<0, max>',
                    '$grapheme_strpos===' => 'false|int<0, max>',
                    '$grapheme_stripos===' => 'false|int<0, max>',
                    '$grapheme_strrpos===' => 'false|int<0, max>',
                    '$grapheme_strripos===' => 'false|int<0, max>',
                    '$iconv_strpos===' => 'false|int<0, max>',
                    '$iconv_strrpos===' => 'false|int<0, max>',
                    '$fwrite===' => 'false|int<0, max>',
                    '$fputs===' => 'false|int<0, max>',
                    '$gzwrite===' => 'false|int<0, max>',
                    '$gzputs===' => 'false|int<0, max>',
                    '$file===' => 'false|int<0, max>',
                    '$temp_file===' => 'false|int<0, max>',
                    '$fputcsv===' => 'false|int<0, max>',
                    '$file_csv===' => 'false|int<0, max>',
                    '$temp_file_csv===' => 'false|int<0, max>',
                ],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '7.4',
            ],
            'bytesWrittenByAFileObjectBeforePhp74' => [
                'code' => '<?php
                    $bytes = (new SplFileObject("a", "w"))->fwrite("abc");',
                'assertions' => ['$bytes===' => 'int<0, max>'],
                'ignored_issues' => [],
                'php_version' => '7.3',
            ],
            'sizesAndOffsetsOfFilesMayBeNegativeOn32Bits' => [
                'code' => '<?php
                    /** @var resource $stream */
                    $size = filesize("a");
                    $offset = ftell($stream);
                    $is_over_2_gb = $size !== false && $size < 0;',
                'assertions' => [
                    '$size===' => 'false|int',
                    '$offset===' => 'false|int',
                    '$is_over_2_gb===' => 'bool',
                ],
            ],
            'overriddenFwriteOfAFileObjectReturningAnyInt' => [
                'code' => '<?php
                    class Log extends SplFileObject {
                        /** @psalm-capabilities read-props|write-this-props|io */
                        public function fwrite(string $data, ?int $length = null): int|false {
                            return parent::fwrite($data, $length);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'namesAndVersionsOfTheRuntimeAreNotEmpty' => [
                'code' => '<?php
                    $zend = zend_version();
                    $sapi = php_sapi_name();
                    $sapi_constant = PHP_SAPI;
                    $extensions = get_loaded_extensions();
                    $zend_extensions = get_loaded_extensions(true);
                    $either = get_loaded_extensions((bool) rand(0, 1));',
                'assertions' => [
                    '$zend===' => 'non-empty-string',
                    '$sapi===' => 'non-empty-string',
                    '$sapi_constant===' => 'non-empty-string',
                    '$extensions===' => 'non-empty-list<non-empty-string>',
                    '$zend_extensions===' => 'list<non-empty-string>',
                    '$either===' => 'list<non-empty-string>',
                ],
            ],
            'zendVersionIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function engine(): string {
                        return zend_version();
                    }',
            ],
            'graphemesOfAStringAreNotEmpty' => [
                'code' => '<?php
                    $graphemes = grapheme_str_split("abc");',
                'assertions' => ['$graphemes===' => 'false|list<non-empty-string>'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'charactersOfAnInvalidStringMayBeEmpty' => [
                'code' => '<?php
                    mb_substitute_character("none");
                    $characters = mb_str_split("\xD8\x00", 1, "UTF-16");',
                'assertions' => ['$characters===' => 'list<string>'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'number_formatNamedArgument' => [
                'code' => '<?php
                    echo number_format(10.363, 1, thousands_separator: " ");
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'round_literalValue' => [
                'code' => '<?php
                    $a = round(10.363, 2);
                ',
                'assertions' => [
                    '$a===' => 'float(10.36)',
                ],
            ],
            'roundOfAUnionOfFloatLiterals' => [
                'code' => '<?php
                    $a = round(rand(0, 1) ? 1.5 : 2.5);
                ',
                'assertions' => [
                    '$a===' => 'float',
                ],
            ],
            'roundIsALiteralOnlyWhenThePrecisionAndModeAreKnown' => [
                'code' => '<?php
                    function getInt(): int {
                        return 2;
                    }

                    $a = round(1.234, getInt());
                    $b = round(1.234, rand(0, 1) ? 1 : 2);
                    $c = round(1.25, 1, PHP_ROUND_HALF_DOWN);
                    $d = round(1.25, 1);
                ',
                'assertions' => [
                    '$a===' => 'float',
                    '$b===' => 'float',
                    '$c===' => 'float(1.2)',
                    '$d===' => 'float(1.3)',
                ],
            ],
            'roundWithAnInvalidModeFallsBackToFloat' => [
                'code' => '<?php
                    $a = round(1.5, 0, 0);
                    $b = round(1.5, 0, 99);
                    $c = round(1.5, 0, PHP_ROUND_HALF_EVEN);
                ',
                'assertions' => [
                    '$a===' => 'float',
                    '$b===' => 'float',
                    '$c===' => 'float(2)',
                ],
                'ignored_issues' => ['InvalidArgument'],
            ],
            'roundWithEachRoundingMode' => [
                'code' => '<?php
                    /** @param int<1, 4> $mode */
                    function f(float $f, int $mode): float {
                        return round($f, 0, $mode)
                            + round($f, 0, PHP_ROUND_HALF_UP)
                            + round($f, 0, PHP_ROUND_HALF_DOWN)
                            + round($f, 0, PHP_ROUND_HALF_EVEN)
                            + round($f, 0, PHP_ROUND_HALF_ODD)
                            + round($f, 0, RoundingMode::TowardsZero);
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'randWithAUnionOfIntLiteralsAsMinimum' => [
                'code' => '<?php
                    $a = rand(rand(0, 1) ? 5 : 1, 10);
                ',
                'assertions' => [
                    '$a===' => 'int<1, 10>',
                ],
            ],
            'getClassMethodsIsAListOfNonFalsyStrings' => [
                'code' => '<?php
                    class A {}

                    $a = get_class_methods(new A);
                    $b = get_class_methods(A::class);
                    /** @var class-string $s */
                    $c = get_class_methods($s);
                ',
                'assertions' => [
                    '$a===' => 'list<non-falsy-string>',
                    '$b===' => 'list<non-falsy-string>',
                    '$c===' => 'list<non-falsy-string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getClassMethodsBeforePhp8IsNullableOnlyForAClassName' => [
                'code' => '<?php
                    class A {}

                    $a = get_class_methods(new A);
                    /** @var class-string $s */
                    $b = get_class_methods($s);
                    /** @var object $o */
                    $c = get_class_methods($o);
                    $d = get_class_methods("A");
                    $e = get_class_methods(A::class);
                    $f = get_class_methods("Unknown\\Foo");

                    /**
                     * @template T of object
                     * @param T $t
                     * @return list<non-falsy-string>
                     */
                    function foo(object $t): array {
                        return get_class_methods($t);
                    }
                ',
                'assertions' => [
                    '$a===' => 'list<non-falsy-string>',
                    '$b===' => 'list<non-falsy-string>|null',
                    '$c===' => 'list<non-falsy-string>',
                    '$d===' => 'list<non-falsy-string>',
                    '$e===' => 'list<non-falsy-string>',
                    '$f===' => 'list<non-falsy-string>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'dirnameIsALiteralOnlyWhenTheLevelIsKnown' => [
                'code' => '<?php
                    /** @return positive-int */
                    function getLevel(): int {
                        return 2;
                    }

                    $a = dirname("/a/b/c/d", rand(0, 1) ? 1 : 3);
                    $b = dirname("/a/b/c/d", getLevel());
                ',
                'assertions' => [
                    '$a===' => 'non-falsy-string',
                    '$b===' => 'non-falsy-string',
                ],
            ],
            'allowConstructorAfterEnumExists' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        if (enum_exists($s)) {
                            new $s();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall'],
                'php_version' => '8.1',
            ],
            'refineWithEnumExists' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        if (enum_exists($s)) {
                            new ReflectionClass($s);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'refineWithClassExistsOrEnumExists' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        if (trait_exists($s) || enum_exists($s)) {
                            new ReflectionClass($s);
                        }
                    }

                    function bar(string $s) : void {
                        if (enum_exists($s) || trait_exists($s)) {
                            new ReflectionClass($s);
                        }
                    }

                    function baz(string $s) : void {
                        if (enum_exists($s) || interface_exists($s) || trait_exists($s)) {
                            new ReflectionClass($s);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'trimSavesLowercaseAttribute' => [
                'code' => '<?php
                    $a = random_bytes(2);
                    $b = trim(strtolower($a));
                ',
                'assertions' => [
                    '$b===' => 'lowercase-string',
                ],
            ],
            'ltrimSavesLowercaseAttribute' => [
                'code' => '<?php
                    $a = random_bytes(2);
                    $b = ltrim(strtolower($a));
                ',
                'assertions' => [
                    '$b===' => 'lowercase-string',
                ],
            ],
            'rtrimSavesLowercaseAttribute' => [
                'code' => '<?php
                    $a = random_bytes(2);
                    $b = rtrim(strtolower($a));
                ',
                'assertions' => [
                    '$b===' => 'lowercase-string',
                ],
            ],
            'passingStringableObjectToStringableParam' => [
                'code' => '<?php
                    function acceptsStringable(Stringable $_p): void {}
                    /** @param stringable-object $p */
                    function f(object $p): void
                    {
                        f($p);
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'passingStringableToStringableObjectParam' => [
                'code' => '<?php
                    /** @param stringable-object $_o */
                    function acceptsStringableObject(object $_o): void {}

                    function f(Stringable $o): void
                    {
                        acceptsStringableObject($o);
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'passingImplicitStringableObjectToStringableObjectParam' => [
                'code' => '<?php
                    /** @param stringable-object $o */
                    function acceptsStringableObject(object $o): void {}

                    class C { public function __toString(): string { return __CLASS__; }}

                    acceptsStringableObject(new C);
                ',
            ],
            'filePutContentsCastsItsDataUnderStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class Page {
                        public function __toString(): string {
                            return "page";
                        }
                    }

                    /** @param list<string|int|float|Page> $lines */
                    function f(Page $page, Stringable $stringable, array $lines): void {
                        file_put_contents("a.txt", $page);
                        file_put_contents("a.txt", $stringable);
                        file_put_contents("a.txt", 5);
                        file_put_contents("a.txt", 1.5);
                        file_put_contents("a.txt", $lines);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'filePutContentsCastsAnObjectWithToStringBeforePhp80' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class Page {
                        public function __toString(): string {
                            return "page";
                        }
                    }

                    file_put_contents("a.txt", new Page);
                    file_put_contents("a.txt", [new Page, 1]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'passingExplicitStringableObjectToStringableObjectParam' => [
                'code' => '<?php
                    /** @param stringable-object $o */
                    function acceptsStringableObject(object $o): void {}

                    class C implements Stringable { public function __toString(): string { return __CLASS__; }}

                    acceptsStringableObject(new C);
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'noNeverReturnError' => [
                'code' => '<?php
                    /**
                     * @return string
                     */
                    function foo() {
                        if (random_int(0, 1)) {
                            exit;
                        }

                        return "foobar";
                    }
                ',
            ],
            'noNeverReturnErrorOnlyThrows' => [
                'code' => '<?php
                    /**
                     * https://3v4l.org/vCSF4#v8.1.12
                     */
                    function foo(): string {
                         throw new \Exception("foo");
                    }
                ',
            ],
            'noNeverReturnErrorNativeTypeBeforePhp81' => [
                'code' => '<?php
                    function foo(): string {
                        exit;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'noNeverReturnErrorNativeTypeOverridableMethod' => [
                'code' => '<?php
                    class A {
                        public function foo(): string {
                            exit;
                        }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'noNeverReturnErrorTraitMethodUsedByFinalClass' => [
                'code' => '<?php
                    trait T {
                        /**
                         * @return string
                         */
                        public function foo() {
                            exit;
                        }
                    }

                    final class A {
                        use T;
                    }

                    class B {
                        use T;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'noNeverReturnErrorNativeTraitMethodUsedByFinalClass' => [
                'code' => '<?php
                    trait T {
                        public function foo(): string {
                            exit;
                        }
                    }

                    final class A {
                        use T;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'noInvalidReturnTypeVoidNeverExplicit' => [
                'code' => '<?php
                    /**
                     * @return void|never
                     */
                    function foo() {
                        if ( rand( 0, 10 ) > 5 ) {
                            exit;
                        }
                    }
                ',
            ],
            'getHeadersAssociativeIn8x' => [
                'code' => '<?php
                    $a = get_headers("https://psalm.dev", true);',
                'assertions' => [
                    '$a===' => 'array{0: string, ...<int|string, list<string>|string>}|false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getHeadersAssociativeIn7x' => [
                'code' => '<?php
                    $a = get_headers("https://psalm.dev", 0);',
                'assertions' => [
                    '$a===' => 'false|non-empty-list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '7.0',
            ],
            'getHeadersAssociativeStatusLine' => [
                'code' => '<?php
                    function isFound(string $url): bool
                    {
                        $headers = get_headers($url, true);
                        if ($headers === false) {
                            return false;
                        }

                        return strpos($headers[0], "200") !== false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getHeadersAssociativeStatusLineIn7x' => [
                'code' => '<?php
                    function isFound(string $url): bool
                    {
                        $headers = get_headers($url, 1);
                        if ($headers === false) {
                            return false;
                        }

                        return strpos($headers[0], "200") !== false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'getHeadersAssociativeRedirectStatusLineAndHeader' => [
                'code' => '<?php
                    $headers = get_headers("https://psalm.dev", true);
                    assert($headers !== false);
                    $redirected = $headers[1] ?? null;
                    $location = $headers["Location"] ?? null;',
                'assertions' => [
                    '$redirected===' => 'list<string>|null|string',
                    '$location===' => 'list<string>|null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getHeadersStatusLineWithUnknownAssociative' => [
                'code' => '<?php
                    function statusLine(string $url, bool $associative): string
                    {
                        $headers = get_headers($url, $associative);

                        return $headers === false ? "" : $headers[0];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'hashCanReturnFalseIn7x' => [
                'code' => '<?php
                    /** @return void */
                    function f(string $algo) {
                        $a = hash($algo, "data");
                        $b = hash_hmac($algo, "data", "key");
                        /** @psalm-check-type-exact $a = false|non-empty-string */
                        /** @psalm-check-type-exact $b = false|non-empty-string */
                    }
                    $c = hash("unknown", "data");
                    $d = hash("sha3-256", "data");',
                'assertions' => [
                    '$c===' => 'false|non-empty-string',
                    '$d===' => 'false|non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '7.0',
            ],
            'hashOfAKnownAlgorithmCannotReturnFalseIn7x' => [
                'code' => '<?php
                    /** @param "md5"|"SHA256" $algo */
                    function f(string $algo): void {
                        $a = hash($algo, "data");
                        /** @psalm-check-type-exact $a = non-empty-string */
                    }
                    $b = hash("SHA3-512", "data");
                    $c = hash_hmac("sha256", "data", "key");
                    $d = hash("crc32c", "data");
                    $e = HASH("crc32", "data");',
                'assertions' => [
                    '$b===' => 'non-empty-string',
                    '$c===' => 'non-empty-string',
                    '$d===' => 'non-empty-string',
                    '$e===' => 'non-empty-string',
                ],
                'ignored_issues' => ['WeakHash', 'WrongCaseFunction'],
                'php_version' => '7.4',
            ],
            'hashHmacAcceptsNonCryptographicAlgorithmsBeforePhp72' => [
                'code' => '<?php
                    $a = hash_hmac("crc32", "data", "key");
                    $b = hash_pbkdf2("crc32", "password", "salt", 1000);',
                'assertions' => [
                    '$a===' => 'non-empty-string',
                    '$b===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '7.1',
            ],
            'hashHmacRejectsNonCryptographicAlgorithmsFromPhp72' => [
                'code' => '<?php
                    $a = hash_hmac("crc32", "data", "key");',
                'assertions' => [
                    '$a===' => 'false|non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '7.2',
            ],
            'hashPbkdf2CanReturnFalseIn7x' => [
                'code' => '<?php
                    function f(string $algo, int $iterations, int $length): void {
                        $a = hash_pbkdf2($algo, "password", "salt", 1000);
                        $b = hash_pbkdf2("sha256", "password", "salt", $iterations);
                        $c = hash_pbkdf2("sha256", "password", "salt", 1000, $length);
                        /** @psalm-check-type-exact $a = false|non-empty-string */
                        /** @psalm-check-type-exact $b = false|non-empty-string */
                        /** @psalm-check-type-exact $c = false|non-empty-string */
                    }
                    $d = hash_pbkdf2("crc32", "password", "salt", 1000);
                    $e = hash_pbkdf2("sha256", "password", "salt", 0);',
                'assertions' => [
                    '$d===' => 'false|non-empty-string',
                    '$e===' => 'false|non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'hashPbkdf2OfAKnownAlgorithmCannotReturnFalseIn7x' => [
                'code' => '<?php
                    /** @param positive-int $iterations */
                    function f(int $iterations): void {
                        $a = hash_pbkdf2("SHA256", "password", "salt", $iterations, 0, true);
                        /** @psalm-check-type-exact $a = non-empty-string */
                    }
                    $b = hash_pbkdf2("sha512", "password", "salt", 1000);
                    $c = hash_pbkdf2("sha256", "password", "salt", 1000, 32);',
                'assertions' => [
                    '$b===' => 'non-empty-string',
                    '$c===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'hashPbkdf2CannotReturnFalseIn8x' => [
                'code' => '<?php
                    function f(string $algo, int $iterations): void {
                        $a = hash_pbkdf2($algo, "password", "salt", $iterations);
                        /** @psalm-check-type-exact $a = non-empty-string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'hashCannotReturnFalseIn8x' => [
                'code' => '<?php
                    $a = hash("sha256", "data");
                    $b = hash_hmac("sha256", "data", "key");',
                'assertions' => [
                    '$a===' => 'non-empty-string',
                    '$b===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'hashWithOptionsIn81' => [
                'code' => '<?php
                    $a = hash("murmur3f", "data", false, ["seed" => 42]);',
                'assertions' => [
                    '$a===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unserializeWithMaxDepthOption' => [
                'code' => '<?php
                    unserialize("", ["allowed_classes" => false, "max_depth" => 1]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'pureFunctionCalledWithLiteralsRemembersWhatTheConditionTold' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function lookup(string $name): ?string {
                        return $name === "test" ? "found" : null;
                    }

                    $a = "";
                    if (lookup("test") !== null) {
                        $a = lookup("test");
                    }',
                'assertions' => [
                    '$a===' => 'string',
                ],
            ],
            'builtinCalledWithNamedArgumentsRemembersWhatTheConditionTold' => [
                'code' => '<?php
                    function f(string $s): void {
                        if (strpos(haystack: $s, needle: "a") !== false) {
                            $position = strpos(haystack: $s, needle: "a");
                            $reordered = strpos(needle: "a", haystack: $s);
                            /** @psalm-check-type-exact $position = int<0, max> */;
                            /** @psalm-check-type-exact $reordered = int<0, max> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pureFunctionCalledWithNamedArgumentsRemembersWhatTheConditionTold' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function lookup(string $name, string $prefix = ""): ?string {
                        return $prefix . $name === "test" ? "found" : null;
                    }

                    function f(string $name, string $prefix): void {
                        if (lookup(name: $name, prefix: $prefix) !== null) {
                            $same = lookup(name: $name, prefix: $prefix);
                            $reordered = lookup(prefix: $prefix, name: $name);
                            $positional = lookup($name, $prefix);
                            $swapped = lookup(name: $prefix, prefix: $name);
                            /** @psalm-check-type-exact $same = string */;
                            /** @psalm-check-type-exact $reordered = string */;
                            /** @psalm-check-type-exact $positional = string */;
                            /** @psalm-check-type-exact $swapped = string|null */;
                            $name = "other";
                            $changed = lookup(name: $name, prefix: $prefix);
                            /** @psalm-check-type-exact $changed = string|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionOnAPureMethodThenOnABuiltinThatLeaves' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class A {
                        public function __construct(private ?string $s) {}
                        public function has(): bool { return $this->s !== null; }
                    }

                    function f(A $a, string $s): string {
                        if (!$a->has() || !preg_match("/a/", $s, $m)) {
                            return "";
                        }

                        return $m[0];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pureVariadicFunctionCalledWithOtherNamesIsNotTakenForTheSameCall' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function lookup(string ...$names): ?string {
                        return $names["a"] ?? null;
                    }

                    if (lookup(a: "test") !== null) {
                        $b = lookup(b: "test");
                        /** @psalm-check-type-exact $b = string|null */;
                    }

                    if (lookup("test") === null) {
                        $names = lookup(names: "test");
                        /** @psalm-check-type-exact $names = string|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pureFunctionCalledWithoutAnOptionalParameterBeforeANamedOneIsNotTakenForAnotherCall' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function lookup(string $name = "", string $prefix = ""): ?string {
                        return $prefix . $name === "test" ? "found" : null;
                    }

                    if (lookup("test") !== null) {
                        $a = lookup(prefix: "test");
                        $b = lookup(name: "test");
                        /** @psalm-check-type-exact $a = string|null */;
                        /** @psalm-check-type-exact $b = string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pureFunctionCalledWithLiteralsRemembersAnEarlyReturnGuard' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function lookup(string $name): ?string {
                        return $name === "test" ? "found" : null;
                    }

                    function guarded(): string {
                        if (lookup("test") === null) {
                            return "";
                        }

                        return lookup("test");
                    }',
            ],
            'pureFunctionCalledWithLiteralsInALoopIsNotPossiblyUndefined' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function lookup(string $name): ?string {
                        return $name === "test" ? "found" : null;
                    }

                    function loop(int $times): void {
                        for ($i = 0; $i < $times; $i++) {
                            $found = lookup("test");
                            echo $found;
                        }
                    }',
            ],
            'pureFunctionCalledWithAnIntAndAFloatIsAnotherCall' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @return ($x is int ? "int" : "float")
                     */
                    function kind(int|float $x): string {
                        return is_int($x) ? "int" : "float";
                    }

                    $a = kind(1);
                    $b = kind(1.0);',
                'assertions' => [
                    '$a===' => '\'int\'',
                    '$b===' => '\'float\'',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'pureFunctionCalledWithOtherBytesIsAnotherCall' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function bad(string $s): ?string {
                        return $s === "\xff" ? null : $s;
                    }

                    if (bad("\xff") !== null) {
                        $x = bad("\xfe");
                        /** @psalm-check-type-exact $x = null|string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'pureFunctionCalledWithOtherArgumentsIsAnotherCall' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function lookup(string $name): ?string {
                        return $name === "test" ? "found" : null;
                    }

                    $other = "";
                    if (lookup("test") !== null) {
                        $other = lookup("other");
                    }',
                'assertions' => [
                    '$other===' => 'null|string',
                ],
            ],
            'pureFunctionCalledWithVariablesRemembersWhatTheConditionTold' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function lookup(string $name): ?string {
                        return $name === "test" ? "found" : null;
                    }

                    function find(string $name): string {
                        if (lookup($name) === null) {
                            return "";
                        }

                        return lookup($name);
                    }',
            ],
            'pureFunctionCalledInATraitWithAnObjectOfOneClassIsNotRemembered' => [
                'code' => '<?php
                    final class Box {
                        public ?int $n = null;
                    }

                    /** @psalm-pure */
                    function lookup(Box|string $v): ?int {
                        return $v instanceof Box ? null : 1;
                    }

                    trait T {
                        public function run(): void {
                            $v = $this->data();

                            if (lookup($v) === null) {
                                return;
                            }

                            $this->change($v);

                            if (lookup($v) === null) {
                                echo "changed";
                            }
                        }
                    }

                    final class A {
                        use T;

                        private function data(): string {
                            return "a";
                        }

                        private function change(string &$v): void {
                            $v .= "b";
                        }
                    }

                    final class B {
                        use T;

                        private function data(): Box {
                            return new Box();
                        }

                        private function change(Box $box): void {
                            $box->n = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pureFunctionCalledInALoopConditionOfATraitWithAnObjectOfOneClassIsNotRemembered' => [
                'code' => '<?php
                    final class Box {
                        public ?int $n = null;
                    }

                    /** @psalm-pure */
                    function lookup(Box|string $v): ?int {
                        return $v instanceof Box ? null : 1;
                    }

                    trait T {
                        public function run(): void {
                            $v = $this->data();

                            while (lookup($v) === null) {
                                $this->change($v);

                                if (lookup($v) === null) {
                                    echo "still";
                                }
                            }
                        }
                    }

                    final class A {
                        use T;

                        private function data(): string {
                            return "a";
                        }

                        private function change(string &$v): void {
                            $v .= "b";
                        }
                    }

                    final class B {
                        use T;

                        private function data(): Box {
                            return new Box();
                        }

                        private function change(Box $box): void {
                            $box->n = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'builtinCalledWithVariablesRemembersWhatTheConditionTold' => [
                'code' => '<?php
                    function before(string $haystack, string $needle): int {
                        if (is_int(strpos($haystack, $needle))) {
                            return strpos($haystack, $needle) - 1;
                        }

                        return 0;
                    }',
            ],
            'builtinCalledWithVariablesInTheConditionOfAnEarlyReturnIsCheckedOnceByAnAssert' => [
                'code' => '<?php
                    function identical(string $text): void {
                        if (stristr($text, "<x") === false) {
                            return;
                        }

                        assert(true);
                    }

                    function negated(string $text): void {
                        if (!(stristr($text, "<x") !== false)) {
                            return;
                        }

                        assert(true);
                    }

                    function rememberedAfterAnOr(string $text, bool $skip): string {
                        if (stristr($text, "<x") === false || $skip) {
                            return "";
                        }

                        return stristr($text, "<x");
                    }',
            ],
            'typeCheckOfARememberedCallReturningAnIntThatMayOverflowIsNotRedundant' => [
                'code' => '<?php
                    function isInt(int $i): void {
                        if (is_int(pow($i, 2))) {}
                    }

                    function isFloat(int $i): void {
                        if (is_float(pow($i, 2))) {}
                    }',
            ],
            'builtinCalledWithVariablesIsRememberedWhileAnotherVariableChanges' => [
                'code' => '<?php
                    function before(string $haystack, string $needle, string $other, bool $change): int {
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        $other = "x";
                        $hay = "y";
                        if ($change) {
                            $needles = strrev($needle);
                            echo $needles;
                        }
                        $read = function () use (&$haystack): void {
                            echo $haystack;
                        };
                        $read();

                        return strpos($haystack, $needle) - strlen($other . $hay);
                    }',
            ],
            'symbolCheckIsNotRemembered' => [
                'code' => '<?php
                    function check(): void {
                        if (!defined("FOO")) {
                            define("FOO", 1);

                            if (defined("FOO")) {
                                echo FOO;
                            }
                        }
                    }',
            ],
            'callWritingAnArgumentByReferenceIsNotRemembered' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function second(array $list): void {
                        if (next($list) === false) {
                            return;
                        }

                        $next = next($list);
                        /** @psalm-check-type-exact $next = false|int */
                    }',
            ],
            'rememberedCallIsForgottenWhenAnItemOfAnArgumentIsAssigned' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function check(array $list): void {
                        if (!is_int(array_search("y", $list, true))) {
                            return;
                        }

                        $list[0] = "z";

                        if (is_int(array_search("y", $list, true))) {
                            echo "found";
                        }
                    }',
            ],
            'rememberedCallIsForgottenWhenAnItemOfAnArgumentIsUnset' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function check(array $list): void {
                        if (!is_int(array_search("y", $list, true))) {
                            return;
                        }

                        unset($list[0]);

                        if (is_int(array_search("y", $list, true))) {
                            echo "found";
                        }
                    }',
            ],
            'rememberedCallIsForgottenWhenAnItemOfAnArgumentIsAssignedInABranch' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function check(array $list, bool $change): void {
                        if (!is_int(array_search("y", $list, true))) {
                            return;
                        }

                        if ($change) {
                            $list[0] = "z";
                        }

                        if (is_int(array_search("y", $list, true))) {
                            echo "found";
                        }
                    }',
            ],
            'rememberedCallIsForgottenWhenAnItemOfAnArgumentIsWrittenByReference' => [
                'code' => '<?php
                    function change(string &$s): void {
                        $s = "z";
                    }

                    /** @param list<string> $list */
                    function check(array $list): void {
                        if (!is_int(array_search("y", $list, true))) {
                            return;
                        }

                        change($list[0]);

                        if (is_int(array_search("y", $list, true))) {
                            echo "found";
                        }
                    }',
            ],
            'rememberedCallIsForgottenWhenAnItemOfAnArgumentIsWrittenThroughAReference' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function check(array $list): void {
                        $item = &$list[0];
                        if (!is_int(array_search("y", $list, true))) {
                            return;
                        }

                        $item = "z";

                        if (is_int(array_search("y", $list, true))) {
                            echo "found";
                        }
                    }',
            ],
            'rememberedCallIsForgottenWhenAnItemOfAnArgumentIsWrittenThroughAPossibleReference' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function check(array $list, bool $bind): void {
                        $item = "";
                        if ($bind) {
                            $item = &$list[0];
                        }
                        if (!is_int(array_search("y", $list, true))) {
                            return;
                        }

                        $item = "z";

                        if (is_int(array_search("y", $list, true))) {
                            echo "found";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ReferenceReusedFromConfusingScope'],
            ],
            'rememberedCallKeepsWhatTheFunctionAssertsOfItsArguments' => [
                'code' => '<?php
                    /** @param non-empty-string $needle */
                    function check(string $haystack, string $needle): void {
                        if (strpos($haystack, $needle)) {
                            /** @psalm-check-type-exact $haystack = non-empty-string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'builtinAssertingItsArgumentIsNotRememberedInAnotherCase' => [
                'code' => '<?php
                    function check(string $text): void {
                        if (StrLen($text) === 3) {
                            /** @psalm-check-type-exact $text = non-empty-string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['WrongCaseFunction'],
            ],
            'rememberedCallKeepsWhatAConditionToldAboutItsArguments' => [
                'code' => '<?php
                    /** @param array<string, int> $a */
                    function firstKey(array $a): string {
                        echo (string) array_key_first($a);
                        if ($a === []) {
                            return "";
                        }

                        return array_key_first($a);
                    }',
            ],
            'rememberedCallIsKeptInALoopWritingAnotherVariable' => [
                'code' => '<?php
                    function inside(string $haystack, string $needle): void {
                        if (!is_int(strpos($haystack, $needle))) {
                            return;
                        }

                        $i = 0;
                        while (rand(0, 1)) {
                            echo strpos($haystack, $needle) - 1;
                            $i++;
                        }
                    }',
            ],
            'callGivenAnObjectIsNotRemembered' => [
                'code' => '<?php
                    function fill(stdClass $object): void {
                        if (get_object_vars($object) !== []) {
                            return;
                        }

                        $object->name = "x";

                        if (get_object_vars($object) === []) {
                            echo "empty";
                        }
                    }',
            ],
            'scopeReadingBuiltinIsNotRemembered' => [
                'code' => '<?php
                    function fill(): void {
                        if (get_defined_vars() !== []) {
                            return;
                        }

                        $name = "x";

                        if (get_defined_vars() === []) {
                            echo "empty";
                        }
                    }',
            ],
            'pregReplaceCallbackWithNamedUnmatchedAsNullFlag' => [
                'code' => '<?php
                    preg_replace_callback(
                        pattern: "#^([a-z]+)$|^([0-9]+)$#",
                        callback: fn (array $m): string => $m[1] === null ? "1" : "a",
                        subject: "1234567890",
                        flags: PREG_UNMATCHED_AS_NULL,
                    );',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'pregReplaceCallbackWithUnmatchedAsNullFlagInAVariable' => [
                'code' => '<?php
                    $flags = PREG_UNMATCHED_AS_NULL;
                    preg_replace_callback(
                        "#^([a-z]+)$|^([0-9]+)$#",
                        fn (array $m): string => $m[1] === null ? "1" : "a",
                        "1234567890",
                        -1,
                        $count,
                        $flags,
                    );',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'pregReplaceCallbackWithFlagsThatAreNotKnown' => [
                'code' => '<?php
                    function spread(): void {
                        $args = ["#(a)#", fn (array $m): string => "x", "a", -1, null, PREG_UNMATCHED_AS_NULL];
                        preg_replace_callback(...$args);
                    }

                    function variable(int $flags): void {
                        preg_replace_callback(
                            "#(a)#",
                            fn (array $m): string => "x",
                            "a",
                            -1,
                            $count,
                            $flags,
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'ArgumentTypeCoercion', 'PossiblyInvalidArgument', 'InvalidArgument'],
            ],
            'pregReplaceCallbackGetsTheGroupsOfAMatch' => [
                'code' => '<?php
                    /** @param list{0: string, 1: string, 2: string} $m */
                    function takesThreeGroups(array $m): string {
                        return $m[2];
                    }

                    /** @param non-empty-string $pattern */
                    function f(string $s, string $pattern): void {
                        $link = "~\\[([^[|]+)\\|([^]]+)\\]~";
                        preg_replace_callback($link, "takesThreeGroups", $s);

                        preg_replace_callback("/a(b)?/", function ($m): string {
                            /** @psalm-check-type-exact $m = list{0: non-empty-string, 1?: non-empty-string} */
                            [$whole] = $m;
                            return $whole;
                        }, $s);

                        preg_replace_callback("/(a)?b/", function ($m): string {
                            /** @psalm-check-type-exact $m = list{non-empty-string, non-empty-string|null} */
                            return "";
                        }, $s, flags: PREG_UNMATCHED_AS_NULL);

                        preg_replace_callback("/(a)?b/", function ($m): string {
                            /** @psalm-check-type-exact $m = list{list{non-empty-string, int<0, max>}, list{non-empty-string, int<0, max>}|list{null, -1}} */
                            return "";
                        }, $s, flags: PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

                        preg_replace_callback($pattern, function ($m): string {
                            /** @psalm-check-type-exact $m = array{0: string, ...<array-key, string>} */
                            [$whole] = $m;
                            return $whole;
                        }, $s);

                        preg_replace_callback($pattern, function ($m): string {
                            /** @psalm-check-type-exact $m = array{0: list{string, int<0, max>}, ...<array-key, list{\'\', -1}|list{string, int<0, max>}>} */
                            return "";
                        }, $s, flags: PREG_OFFSET_CAPTURE);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pregReplaceCallbackWithUnmatchedAsNullFlag' => [
                'code' => '<?php
                    $a = preg_replace_callback(
                        "#^([a-z]+)$|^([0-9]+)$#",
                        fn ($m) => null === $m[1] ? "1" : "a",
                        "1234567890",
                        1,
                        $count,
                        PREG_UNMATCHED_AS_NULL,
                    );

                    $b = preg_replace_callback(
                        "#^([a-z]+)$|^([0-9]+)$#",
                        function (array $m): string {
                            return $m[1][0] === null ? "1" : "a";
                        },
                        "1234567890",
                        -1,
                        $count,
                        PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
                    );

                    $c = preg_replace_callback(
                        "#^([a-z]+)$|^([0-9]+)$#",
                        function (array $m): string {
                            return $m[1][0] . $m[1][1];
                        },
                        "1234567890",
                        -1,
                        $count,
                        PREG_OFFSET_CAPTURE,
                    );',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedIntArrayOffset'],
            ],
            'filterVarIpGlobalRangeFlag' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-pure */
                    function isGlobalIp(string $ip): bool
                    {
                        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'arrayIsListOfAShapeWithAGapInItsListKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{0?: string, 2?: int} $gap */
                    function gap(array $gap): void {
                        if (array_is_list($gap)) {
                            /** @psalm-check-type-exact $gap = list{0?: string} */
                        }
                    }

                    /** @param array{0?: string, 1: int} $requiredLast */
                    function requiredLast(array $requiredLast): void {
                        if (array_is_list($requiredLast)) {
                            /** @psalm-check-type-exact $requiredLast = list{string, int} */
                        }
                    }

                    /** @param array{1?: int, 0: string} $outOfOrder */
                    function outOfOrder(array $outOfOrder): void {
                        if (array_is_list($outOfOrder)) {
                            /** @psalm-check-type-exact $outOfOrder = list{0: string, 1?: int} */
                        }
                    }

                    /** @param array{2?: bool, 0?: string, 1: int} $outOfOrderWithRequiredKey */
                    function outOfOrderWithRequiredKey(array $outOfOrderWithRequiredKey): void {
                        if (array_is_list($outOfOrderWithRequiredKey)) {
                            /** @psalm-check-type-exact $outOfOrderWithRequiredKey = list{0: string, 1: int, 2?: bool} */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayIsListOfASealedShapeWithOptionalKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a?: string} $onlyAString */
                    function stringKey(array $onlyAString): void {
                        if (array_is_list($onlyAString)) {
                            /** @psalm-check-type-exact $onlyAString = array<never, never> */
                        }
                    }

                    /** @param array{0?: string, 1?: int} $listKeys */
                    function listKeys(array $listKeys): void {
                        if (array_is_list($listKeys)) {
                            /** @psalm-check-type-exact $listKeys = list{0?: string, 1?: int} */
                        }
                    }

                    /** @param array{0?: string, a?: int} $mixedKeys */
                    function mixedKeys(array $mixedKeys): void {
                        if (array_is_list($mixedKeys)) {
                            /** @psalm-check-type-exact $mixedKeys = list{0?: string} */
                        }
                    }

                    /** @param array{0?: string, 1?: int} $listKeys */
                    function nonEmpty(array $listKeys): void {
                        assert(array_is_list($listKeys) && $listKeys !== []);
                        /** @psalm-check-type-exact $listKeys = list{0: string, 1?: int} */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'curlMultiGetHandlesReturnsAListOfCurlHandles' => [
                'code' => '<?php
                    $mh = curl_multi_init();
                    $handles = curl_multi_get_handles($mh);',
                'assertions' => ['$handles===' => 'list<CurlHandle>'],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'procOpenOnlyWritesPipes' => [
                'code' => <<<'PHP'
                    <?php
                    $pipes = null;
                    $process = proc_open('ls', [1 => ['pipe', 'w']], $pipes);
                    PHP,
                'assertions' => ['$pipes===' => 'array<array-key, resource>'],
            ],
            'procOpenOnlyWritesPipesOnPhp80' => [
                'code' => <<<'PHP'
                    <?php
                    $pipes = 'not an array';
                    $process = proc_open(['ls'], [1 => ['pipe', 'w']], $pipes);
                    PHP,
                'assertions' => ['$pipes===' => 'array<array-key, resource>'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'streamSocketPairReturnsTwoStreams' => [
                'code' => <<<'PHP'
                    <?php
                    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                    if ($pair !== false) {
                        fwrite($pair[0], 'a');
                        echo fgets($pair[1]);
                    }
                    PHP,
                'assertions' => ['$pair===' => 'false|list{resource, resource}'],
            ],
            'splFileObjectFscanfOnlyWritesVars' => [
                'code' => <<<'PHP'
                    <?php
                    function f(SplFileObject $file, SplTempFileObject $temp): void {
                        $hours = [];
                        $file->fscanf('%d', $hours);
                        /** @psalm-check-type-exact $hours = float|int|string */
                        $minutes = [];
                        $temp->fscanf('%d', $minutes);
                        /** @psalm-check-type-exact $minutes = float|int|string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intltzOnlyWritesOutParams' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $tz = intltz_get_gmt();
                        $raw = null;
                        $dst = null;
                        intltz_get_offset($tz, 0.0, false, $raw, $dst);
                        /** @psalm-check-type-exact $raw = int */
                        /** @psalm-check-type-exact $dst = int */
                        $is_system = 'unknown';
                        intltz_get_canonical_id('Europe/Paris', $is_system);
                        /** @psalm-check-type-exact $is_system = bool */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intltzGetCanonicalIdOnlyWritesIsSystemIdOnPhp74' => [
                'code' => <<<'PHP'
                    <?php
                    $is_system = 'unknown';
                    intltz_get_canonical_id('Europe/Paris', $is_system);
                    PHP,
                'assertions' => ['$is_system===' => 'bool'],
            ],
            'opensslSealOnlyWritesIv' => [
                'code' => <<<'PHP'
                    <?php
                    function f(OpenSSLAsymmetricKey $key): void {
                        $iv = null;
                        openssl_seal('data', $sealed, $keys, [$key], 'aes-256-cbc', $iv);
                        /** @psalm-check-type-exact $iv = string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'socketAddrinfoLookupTakesAnErrorCodeOnPhp86' => [
                'code' => <<<'PHP'
                    <?php
                    $error_code = null;
                    $info = socket_addrinfo_lookup('localhost', null, [], $error_code);
                    PHP,
                'assertions' => [
                    '$error_code===' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'socketCmsgSpaceReturnsIntOnPhp86' => [
                'code' => <<<'PHP'
                    <?php
                    $space = socket_cmsg_space(1, 1);
                    PHP,
                'assertions' => [
                    '$space===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'ldapSearchReturnsAnArrayOnlyForSeveralConnections' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param \LDAP\Connection|list<\LDAP\Connection> $either */
                    function f(\LDAP\Connection $ldap, ?\LDAP\Connection $nullable, $either, array $args): void {
                        $one = ldap_search($ldap, 'dc=example', 'cn=*');
                        /** @psalm-check-type-exact $one = \LDAP\Result|false */;

                        $connected = ldap_search(ldap_connect('ldap://example.com'), 'dc=example', 'cn=*');
                        /** @psalm-check-type-exact $connected = \LDAP\Result|false */;

                        $from_nullable = ldap_search($nullable, 'dc=example', 'cn=*');
                        /** @psalm-check-type-exact $from_nullable = \LDAP\Result|false */;

                        $read = ldap_read(base: 'dc=example', filter: 'cn=*', sizelimit: 1, ldap: $ldap);
                        /** @psalm-check-type-exact $read = \LDAP\Result|false */;

                        $several = ldap_list([$ldap, $ldap], 'dc=example', ['cn=*', 'cn=a']);
                        /** @psalm-check-type-exact $several = list<\LDAP\Result|false>|false */;

                        $unknown = ldap_search($either, 'dc=example', 'cn=*');
                        /** @psalm-check-type-exact $unknown = \LDAP\Result|list<\LDAP\Result|false>|false */;

                        $spread = ldap_search(...$args);
                        /** @psalm-check-type-exact $spread = \LDAP\Result|list<\LDAP\Result|false>|false */;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'PossiblyFalseArgument', 'PossiblyNullArgument'],
                'php_version' => '8.1',
            ],
            'ldapSearchReturnsAnArrayOnlyForSeveralConnectionsBeforePhp81' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param resource $ldap */
                    function f($ldap): void {
                        $one = ldap_search($ldap, 'dc=example', 'cn=*');
                        /** @psalm-check-type-exact $one = resource|false */;

                        $several = ldap_read([$ldap], 'dc=example', 'cn=*');
                        /** @psalm-check-type-exact $several = list<resource|false>|false */;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ldapFreeResultReturnsTrueOnPhp86' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var mixed $result */
                    $freed = ldap_free_result($result);
                    PHP,
                'assertions' => [
                    '$freed===' => 'true',
                ],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.6',
            ],
            'streamGetMetaDataOnlyAlwaysSetsModeSeekableStreamTypeAndUnreadBytes' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param resource $stream */
                    function f($stream): void {
                        $meta = stream_get_meta_data($stream);
                        $mode = $meta['mode'];
                        $seekable = $meta['seekable'];
                        $stream_type = $meta['stream_type'];
                        $unread_bytes = $meta['unread_bytes'];
                        $uri = $meta['uri'] ?? null;
                        $wrapper_type = isset($meta['wrapper_type']) ? $meta['wrapper_type'] : null;
                        $timed_out = $meta['timed_out'] ?? false;
                        $mediatype = $meta['mediatype'] ?? null;
                        $charset = $meta['charset'] ?? null;
                        $base64 = $meta['base64'] ?? false;
                        /** @psalm-check-type-exact $mode = string */
                        /** @psalm-check-type-exact $seekable = bool */
                        /** @psalm-check-type-exact $stream_type = string */
                        /** @psalm-check-type-exact $unread_bytes = int */
                        /** @psalm-check-type-exact $uri = string|null */
                        /** @psalm-check-type-exact $wrapper_type = string|null */
                        /** @psalm-check-type-exact $timed_out = bool */
                        /** @psalm-check-type-exact $mediatype = string|null */
                        /** @psalm-check-type-exact $charset = string|null */
                        /** @psalm-check-type-exact $base64 = bool */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'aliasesOfStreamFunctionsNamedAfterSocketsTakeAStream' => [
                'code' => '<?php
                    $stream = fsockopen("localhost", 80);
                    if ($stream !== false) {
                        socket_set_blocking($stream, false);
                        $status = socket_get_status($stream);
                        echo count($status);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'streamGetMetaDataShapeOnPhp85' => [
                'code' => <<<'PHP'
                    <?php
                    $stream = fopen('php://memory', 'r+');
                    if ($stream === false) {
                        exit;
                    }
                    $meta = stream_get_meta_data($stream);
                    PHP,
                'assertions' => [
                    '$meta===' => 'array{base64?: bool, blocked?: bool, charset?: string, crypto?: array{cipher_bits: int, cipher_name: string, cipher_version: string, protocol: string}, eof?: bool, mediatype?: string, mode: string, seekable: bool, stream_type: string, timed_out?: bool, unread_bytes: int, uri?: string, wrapper_data?: mixed, wrapper_type?: string}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'nativeConditionalUsesStringableArgument' => [
                'code' => <<<'PHP'
                    <?php
                    function test(Throwable $error): void {
                        $result = mb_convert_encoding($error, 'UTF-8');
                        /** @psalm-check-type-exact $result = false|string */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
            ],
            'arrayWalkWithNamedArgumentsInAnotherOrder' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $values */
                    function named(array $values): void {
                        array_walk(callback: static function (string $v): void { echo $v; }, array: $values);
                        array_walk_recursive(callback: static function (string $v): void { echo $v; }, array: $values);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classAliasWithNamedArgumentsInAnotherOrder' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {}
                    class_alias(alias: 'FooAlias', class: Foo::class);
                    function useAlias(): FooAlias {
                        return new FooAlias();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classExistsWithNamedArgumentsInAnotherOrder' => [
                'code' => <<<'PHP'
                    <?php
                    if (class_exists(autoload: false, class: MaybeThere::class)) {
                        new MaybeThere();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'defineWithNamedArgumentsInAnotherOrder' => [
                'code' => <<<'PHP'
                    <?php
                    define(value: 1, constant_name: 'MY_CONST');
                    function useConst(): int {
                        return MY_CONST;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodExistsWithNamedArgumentsInAnotherOrder' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {}
                    function f(A $a): void {
                        if (method_exists(method: 'foo', object_or_class: $a)) {
                            $a->foo();
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'isANarrowsWithNamedArgumentsInAnotherOrder' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {}
                    function asFoo(object $o): Foo {
                        if (is_a(class: Foo::class, object_or_class: $o)) {
                            return $o;
                        }
                        throw new RuntimeException('not a Foo');
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'extractWithNamedArgumentsInAnotherOrder' => [
                'code' => <<<'PHP'
                    <?php
                    function answer(): int {
                        $vars = ['answer' => 42];
                        extract(flags: EXTR_OVERWRITE, array: $vars);
                        return $answer;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsWithNamedArgumentsInAnotherOrder' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, int> $a
                     * @return array{x: int, ...<string, int>}
                     */
                    function g(array $a): array {
                        if (array_key_exists(array: $a, key: 'x')) {
                            return $a;
                        }
                        return ['x' => 0];
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'customAssertionWithNamedArgumentsInAnotherOrder' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return non-empty-string */
                    function f(string $s): string {
                        if (str_contains(needle: 'a', haystack: $s)) {
                            return $s;
                        }
                        return 'x';
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'isAWithNamedArgumentsAllowingStrings' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {}
                    function isFoo(string $name): bool {
                        return is_a(allow_string: true, class: Foo::class, object_or_class: $name);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'isAWithAStringSuppressedInTheDocblock' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-suppress RedundantFunctionCall */
                    function f(string $name): bool {
                        return is_a($name, Exception::class);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'isAWithADocblockStringSuppressedInTheDocblock' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param string $name
                     * @psalm-suppress RedundantFunctionCallGivenDocblockType
                     */
                    function f($name): bool {
                        return is_a($name, Exception::class);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'propertyPassedToAnUnknownCallableKeepsItsDeclaredType' => [
                'code' => '<?php
                    final class Box {
                        public ?int $n = null;
                    }

                    function getCallable(): callable {
                        return "strlen";
                    }

                    $c = getCallable();
                    $o = new Box();
                    $c($o->n);
                    $w = $o->n;',
                'assertions' => [
                    '$w===' => 'int|null',
                ],
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'pgFieldPrtlenRejectsANullRowBeforePhp83' => [
                'code' => '<?php
                    function f(PgSql\Result $result, int $i): int|false {
                        return pg_field_prtlen($result, null, $i);
                    }',
                'error_message' => 'NullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:57',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'pgExecuteTakesTheValuesAfterTheConnectionAndTheName' => [
                'code' => '<?php
                    function execute(PgSql\Connection $connection): void {
                        pg_execute($connection, "name");
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'strReplaceSubjectOfAFloatIsInvalidScalarArgument' => [
                'code' => '<?php
                    function f(float $price): string { return (string) str_replace(".", ",", $price); }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'pregReplaceSubjectOfAnIntIsInvalidScalarArgument' => [
                'code' => '<?php
                    function f(int $page): void { preg_replace("/a/", "b", $page); }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'pregMatchSubjectOfAnIntIsInvalidScalarArgument' => [
                'code' => '<?php
                    function f(int $page): void { preg_match("/a/", $page); }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'pregMatchMissingNamedGroupCanStillBeUndefined' => [
                'code' => '<?php
                    function f(string $s): string {
                        if (preg_match("/a(?<x>b)?(?<y>c)?/", $s, $m) !== 1) {
                            return "";
                        }
                        return $m["x"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'pregMatchAllSubjectOfAnIntIsInvalidScalarArgument' => [
                'code' => '<?php
                    function f(int $page): void { preg_match_all("/a/", $page); }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'pregGrepPatternOfAnIntIsInvalidScalarArgument' => [
                'code' => '<?php
                    preg_grep(1, ["a"]);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'exceptionMessageOfAnIntIsInvalidScalarArgument' => [
                'code' => '<?php
                    function f(int $page): Exception { return new Exception($page); }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'errorMessageOfAnIntIsInvalidScalarArgument' => [
                'code' => '<?php
                    function f(int $page): Error { return new Error($page); }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'dateDiffAbsoluteOfAnIntIsInvalidScalarArgument' => [
                'code' => '<?php
                    function f(DateTimeImmutable $date): DateInterval { return $date->diff($date, 1); }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'dateFormatOfAnIntIsInvalidScalarArgument' => [
                'code' => '<?php
                    function f(DateTimeImmutable $date): string { return $date->format(1); }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'pregMatchSubjectOfAnArrayIsInvalidArgument' => [
                'code' => '<?php
                    /** @param list<string> $pages */
                    function f(array $pages): void { preg_match("/a/", $pages); }',
                'error_message' => 'InvalidArgument',
            ],
            'templatedDocblockParamOfANativeUnionIsInvalidScalarArgument' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @param array<TKey, string>|string $v
                     */
                    function g(array|string $v): void {}
                    g(1);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'roundWithAModeThatIsNotARoundingMode' => [
                'code' => '<?php
                    function f(float $f): float {
                        return round($f, 0, 99);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:45',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'roundWithModeZeroBeforePhp84' => [
                'code' => '<?php
                    function f(float $f): float {
                        return round($f, 0, 0);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:45',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'roundWithAnyNonNegativeMode' => [
                'code' => '<?php
                    /** @param positive-int|0 $mode */
                    function f(float $f, int $mode): float {
                        return round($f, 0, $mode);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:45 - Argument 3 of round expects RoundingMode|int<1, 4>, but parent type int<0, max> provided',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'strReplaceSubjectOfAnObjectIsInvalidArgument' => [
                'code' => '<?php
                    function f(stdClass $o): void { str_replace("a", "b", $o); }',
                'error_message' => 'InvalidArgument',
            ],
            'hashOptionsSeedIsAnInt' => [
                'code' => '<?php
                    echo hash("xxh3", "data", false, ["seed" => "42"]);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'iteratorToArrayOfAnArrayOrAGeneratorKeepsTheValuesOfTheArray' => [
                'code' => '<?php
                    /**
                     * @param array<string, int>|Generator<string, string> $a
                     */
                    function f($a): int {
                        foreach (iterator_to_array($a) as $v) {
                            return strlen($v);
                        }

                        return 0;
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'localtimeDoesNotTakeANullTimestampBeforePhp80' => [
                'code' => '<?php
                    echo localtime(null, true)["tm_year"];',
                'error_message' => 'NullArgument',
            ],
            'filterVarPossiblyUndefinedOptionsKeyOfWrongType' => [
                'code' => '<?php
                    /** @param array{options?: string} $options */
                    function f(string $value, array $options): void {
                        filter_var($value, FILTER_VALIDATE_INT, $options);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'filterVarPossiblyUndefinedFlagsKeyOfWrongType' => [
                'code' => '<?php
                    /** @param array{flags?: string} $options */
                    function f(string $value, array $options): void {
                        filter_var($value, FILTER_VALIDATE_INT, $options);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'possiblyFalseArgumentMessageNamesTheFalseValue' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    /** @return string|false */
                    function maybeString() {
                        return rand(0, 1) ? "a" : false;
                    }

                    takesString(maybeString());',
                'error_message' => 'PossiblyFalseArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:33 - '
                    . 'Argument 1 of takesString cannot be false, possibly false value provided',
            ],
            'filterVarKeepsTheDocblockOriginOfAValue' => [
                'code' => '<?php
                    /** @param 5 $five */
                    function f(int $five): void {
                        $int = filter_var($five, FILTER_VALIDATE_INT);
                        if ($int === false) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'filterVarGivesABooleanWhateverTheDocblockSays' => [
                'code' => '<?php
                    /** @param string $string */
                    function f($string): void {
                        $filtered = filter_var($string, FILTER_VALIDATE_BOOLEAN);
                        if ($filtered === null) {}
                    }',
                'error_message' => 'TypeDoesNotContainNull',
            ],
            'filterVarKeepsTheDocblockOriginOfABoolean' => [
                'code' => '<?php
                    /** @param bool $bool */
                    function f($bool): void {
                        $filtered = filter_var($bool, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                        if ($filtered === null) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'filterVarOfAnArrayThrowsWhenAnElementAlwaysFails' => [
                'code' => '<?php
                    function f(): void {
                        $ints = filter_var(["a" => "x"], FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY | FILTER_THROW_ON_FAILURE);
                        echo $ints["a"];
                    }',
                'error_message' => 'NoValue',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'filterVarMinRangeLargerThanMaxRange' => [
                'code' => '<?php
                    function f(string $value): mixed {
                        return filter_var($value, FILTER_VALIDATE_INT, ["options" => ["min_range" => 5, "max_range" => 1]]);
                    }',
                'error_message' => 'min_range cannot be larger than max_range',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'filterVarInvalidMinRangeIsStillReported' => [
                'code' => '<?php
                    function f(string $value): mixed {
                        return filter_var($value, FILTER_VALIDATE_INT, ["options" => ["min_range" => "abc"]]);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'filterVarSanitizeNumberOfAStringIsNotANumericString' => [
                'code' => '<?php
                    /** @param numeric-string $n */
                    function takesNumeric(string $n): void {}

                    function pass(string $s): void {
                        $clean = filter_var($s, FILTER_SANITIZE_NUMBER_INT);
                        if ($clean !== "") {
                            takesNumeric($clean);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'falseArgumentMessageNamesTheFalseValue' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    takesString(false);',
                'error_message' => 'Argument 1 of takesString cannot be false, false value provided to parameter '
                    . 'with type string',
            ],
            'possiblyUndefinedVariableAfterExtractIsMixed' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    /** @param array<string, mixed> $vars */
                    function f(array $vars): void {
                        extract($vars);
                        if (rand(0, 1)) {
                            $a = 1;
                        }
                        takesInt($a);
                    }',
                'error_message' => 'MixedArgument',
            ],
            'variableReadAfterOnlyAReadOfAVariableVariableIsUndefined' => [
                'code' => '<?php
                    function f(string $name): bool {
                        echo (string) $$name;

                        return isset($id);
                    }',
                'error_message' => 'UndefinedVariable',
                'error_levels' => ['MixedArgument'],
            ],
            'otherVariableThanTheLiteralNameOfAVariableVariableIsUndefined' => [
                'code' => '<?php
                    function f(string $v): string {
                        $name = "id";
                        $$name = $v;

                        return $typo;
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32 - Cannot find referenced variable $typo',
            ],
            'otherVariableThanTheLiteralNameOfAGlobalVariableVariableIsUndefined' => [
                'code' => '<?php
                    function f(): bool {
                        $name = "id";
                        global $$name;

                        return isset($typo);
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'variableReadAfterUnsettingAnItemOfAVariableVariableIsUndefined' => [
                'code' => '<?php
                    function f(string $name): bool {
                        unset($$name["x"]);

                        return isset($id);
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'undefinedNameOfAReferencedVariableVariableIsReported' => [
                'code' => '<?php
                    function f(): void {
                        $alias = &$$missing;
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:36',
            ],
            'variableReadBeforeAWriteToAVariableVariableIsUndefined' => [
                'code' => '<?php
                    function f(string $name): bool {
                        $known = isset($id);
                        $$name = 1;

                        return $known;
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'negatedArrayIsListOfAList' => [
                'code' => '<?php
                    function f(): void {
                        $ids = [1, 2];
                        if (!array_is_list($ids)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'is always list<mixed>, so its negation can never be true',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'negatedArrayIsListOfADocblockListOverANativeArrayContradictsTheDocblock' => [
                'code' => '<?php
                    /** @param list<string> $items */
                    function guardList(array $items): void {
                        if (!array_is_list($items)) {
                            throw new InvalidArgumentException("Expected a list.");
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:30 - Docblock-defined type list<string> for $items is always list',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'negatedArrayIsListOfANullableDocblockListOverANativeArrayContradictsTheDocblock' => [
                'code' => '<?php
                    /** @param list<string>|null $items */
                    function nullableList(?array $items): void {
                        if ($items === null) {
                            return;
                        }
                        if (!array_is_list($items)) {}
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:30',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unpackedShapeOfAnOverloadedBuiltinWithAnElementOfNoOverloadIsStillReported' => [
                'code' => '<?php
                    /** @return array{string, int} */
                    function pair(): array {
                        return ["a", 1];
                    }

                    echo strtr(...pair());',
                'error_message' => 'InvalidArgument',
            ],
            'isIterableOfAFinalClassThatIsNotTraversableIsImpossible' => [
                'code' => '<?php
                    final class Fin {}

                    function f(Fin $c): void {
                        if (is_iterable($c)) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'isIterableOfAnAnonymousClassThatIsNotTraversableIsImpossible' => [
                'code' => '<?php
                    function f(): void {
                        $object = new class {};

                        if (is_iterable($object)) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'negatedArrayIsListOfADocblockListInAUnionOverANativeArrayContradictsTheDocblock' => [
                'code' => '<?php
                    /** @param list<string>|string $items */
                    function unionNative(array|string $items): void {
                        if (is_string($items)) {
                            return;
                        }
                        if (!array_is_list($items)) {}
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:30',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayIsListOfADocblockListOverANativeArrayIsRedundantGivenTheDocblock' => [
                'code' => '<?php
                    /** @param list<string> $items */
                    function guardList(array $items): void {
                        if (array_is_list($items)) {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'negatedArrayIsListOfADocblockListWithAClassConstantContradictsTheDocblock' => [
                'code' => '<?php
                    final class A {
                        const FOO = 1;

                        /** @param list{int, self::FOO} $items */
                        public function guardList(array $items): void {
                            if (!array_is_list($items)) {
                                throw new InvalidArgumentException("Expected a list.");
                            }
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34 - Docblock-defined type list{int, 1} for $items is always list',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'negatedArrayIsListOfADocblockListWithStaticContradictsTheDocblock' => [
                'code' => '<?php
                    final class A {
                        /** @param list{int, static} $items */
                        public function guardList(array $items): void {
                            if (!array_is_list($items)) {
                                throw new InvalidArgumentException("Expected a list.");
                            }
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:34 - Docblock-defined type list{int, A} for $items is always list',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'negatedIsArrayOfADocblockListOverANativeArrayContradictsTheSignature' => [
                'code' => '<?php
                    /** @param list<string> $items */
                    function guardArray(array $items): void {
                        if (!is_array($items)) {
                            throw new InvalidArgumentException("Expected an array.");
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:30',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'negatedDocblockShapeAssertionOfAShapeIsImpossible' => [
                'code' => '<?php
                    /** @psalm-assert-if-true array{a: int} $x */
                    function isA(array $x): bool { return isset($x["a"]); }

                    /** @param array{a: int} $x */
                    function f(array $x): void {
                        if (!isA($x)) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'negatedDocblockArrayAssertionOfAnArrayIsImpossible' => [
                'code' => '<?php
                    /** @psalm-assert !array<string, int> $x */
                    function notMap(mixed $x): void {}

                    /** @param array<string, int> $x */
                    function g(array $x): void { notMap($x); }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'getTypeSwitchFallingThroughAnImpossibleCaseOfTheSameVariable' => [
                'code' => '<?php
                    function f(int $data): string {
                        switch (gettype($data)) {
                            case "string":
                            case "integer":
                                return "s";
                        }

                        return "";
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'strtolowerOfDocblockLiteralsKeepsFromDocblock' => [
                'code' => '<?php
                    /** @param \'A\'|\'B\' $k */
                    function f(string $k): void {
                        $l = strtolower($k);
                        if ($l === \'c\') {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'strtoupperOfDocblockLiteralsKeepsFromDocblock' => [
                'code' => '<?php
                    /** @param \'a\'|\'b\' $k */
                    function f(string $k): void {
                        $u = strtoupper($k);
                        if ($u === \'C\') {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'mbStrtolowerOfDocblockLiteralsKeepsFromDocblock' => [
                'code' => '<?php
                    /** @param \'A\'|\'B\' $k */
                    function f(string $k): void {
                        $l = mb_strtolower($k);
                        if ($l === \'c\') {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'strtolowerOfNativeLiteralsIsStillATypeContradiction' => [
                'code' => '<?php
                    function f(): void {
                        $l = strtolower(rand() ? \'A\' : \'B\');
                        if ($l === \'c\') {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'callUserFuncWithADifferentCase' => [
                'code' => '<?php
                    function takesInt(int $i): string {
                        return (string) $i;
                    }

                    echo CALL_USER_FUNC(\'takesInt\', \'x\');',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:53',
            ],
            'callUserFuncArrayWithADifferentCase' => [
                'code' => '<?php
                    function takesInt(int $i): string {
                        return (string) $i;
                    }

                    echo Call_User_Func_Array(\'takesInt\', [\'x\']);',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:59',
            ],
            'fullyQualifiedCallUserFuncIsTheBuiltinInANamespaceWithItsOwn' => [
                'code' => '<?php
                    namespace App;

                    function call_user_func(string $name): string {
                        return $name;
                    }

                    echo \call_user_func(fn(int $i): string => (string) $i, "x");',
                'error_message' => 'InvalidScalarArgument',
            ],
            'callUserFuncInANamespaceWithoutItsOwnIsTheBuiltin' => [
                'code' => '<?php
                    namespace App;

                    echo call_user_func(fn(int $i): string => (string) $i, "x");',
                'error_message' => 'InvalidScalarArgument',
            ],
            'aliasOfAUserFunctionImportedWithAnotherCasingIsReported' => [
                'code' => '<?php
                    namespace Lib {
                        function fooBar(): int {
                            return 1;
                        }
                    }

                    namespace App {
                        use function Lib\FOOBAR as run;

                        echo run();
                    }',
                'error_message' => 'WrongCaseFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:30 - Function FOOBAR is declared as fooBar and has wrong casing',
            ],
            'tooManyArgumentsForANativeFunctionWithAVariadicPolyfill' => [
                'code' => '<?php
                    if (!function_exists("ctype_alnum")) {
                        function ctype_alnum(): bool {
                            return func_get_args() !== [];
                        }
                    }

                    echo ctype_alnum("a", "b") ? 1 : 2;',
                'error_message' => 'TooManyArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:26',
            ],
            'wrongCaseOfAFunctionCall' => [
                'code' => '<?php
                    function fooBar(): void {}

                    foobar();',
                'error_message' => 'WrongCaseFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:21 - '
                    . 'Function foobar is declared as fooBar and has wrong casing',
            ],
            'wrongCaseOfAFunctionCallInANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    function fooBar(): void {}

                    FOOBAR();',
                'error_message' => 'WrongCaseFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21',
            ],
            'wrongCaseOfAFunctionPassedAsACallableString' => [
                'code' => '<?php
                    function abc(): void {}

                    /** @param callable $callable */
                    function runThis(string $string, $callable): void {
                        $callable($string);
                    }

                    runThis("foo", "aBc");',
                'error_message' => 'WrongCaseFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36',
            ],
            'wrongCaseOfAFunctionImportedWithAnAlias' => [
                'code' => '<?php
                    namespace App;

                    use function StrToUpper as up;

                    echo up("x");',
                'error_message' => 'WrongCaseFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:26 - '
                    . 'Function StrToUpper is declared as strtoupper and has wrong casing',
            ],
            'wrongCaseOfABuiltinFunctionCall' => [
                'code' => '<?php
                    echo STRLEN("foo");',
                'error_message' => 'WrongCaseFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:26 - '
                    . 'Function STRLEN is declared as strlen and has wrong casing',
            ],
            'psalmOverloadReportsAMethodOfTheOtherResult' => [
                'code' => '<?php
                    final class PagedResult {
                        public function getPageCount(): int {
                            return 1;
                        }
                    }

                    final class PlainResult {
                        public function getAllRecords(): array {
                            return [];
                        }
                    }

                    /**
                     * @psalm-overload (int $argument): PagedResult
                     * @psalm-overload (string $argument): PlainResult
                     */
                    function search(int|string $argument): object {
                        return new PlainResult();
                    }

                    search(1)->getAllRecords();',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:32 - '
                    . 'Method PagedResult::getAllRecords does not exist',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadWithoutAMatchingOneReportsTheLastDeclared' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (string $a): int
                     * @psalm-overload (int $a): string
                     */
                    function pick(string|int $a): int|string {
                        return 0;
                    }

                    pick(1.5);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:26',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadSelectionKeepsTheIssuesOfTheArguments' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (string $a): int
                     * @psalm-overload (int $a): string
                     */
                    function pick(string|int $a): int|string {
                        return 0;
                    }

                    /** @param array<int, string> $arr */
                    function f(array $arr, mixed $k): void {
                        pick($arr[$k]);
                    }',
                'error_message' => 'MixedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:30',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadWithANamedArgumentOfAWrongTypeReportsTheLastDeclared' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (string $name): int
                     * @psalm-overload (string $name = "", int $id = 0): string
                     */
                    function pick(string|int $name = "", int $id = 0): int|string {
                        return 0;
                    }

                    pick(id: "a");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:30',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadRenamingARealParameter' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (int $page): int
                     * @psalm-overload (string $query): string
                     */
                    function find(int|string $argument): int|string {
                        return $argument;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21 - '
                    . 'Parameter $page of an @psalm-overload of find is at the position of $argument in its signature',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadWithARealParameterAtAnotherPosition' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (string $name): int
                     * @psalm-overload (int $id): string
                     */
                    function pick(string $name = "", int $id = 0): int|string {
                        return 0;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21 - '
                    . 'Parameter $id of an @psalm-overload of pick is at the position of $name in its signature',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadWithoutTheAmpersandStillNeedsAVariable' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (array $a): void
                     */
                    function fill(array &$a): void {
                        $a = [];
                    }

                    fill([1]);',
                'error_message' => 'InvalidPassByReference',
            ],
            'psalmOverloadVariadicWithATypeACoveredParameterRejects' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (int ...$values): int
                     */
                    function pick(int $a = 0, string $b = ""): int {
                        return 0;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:21 - '
                    . 'The type int of parameter $values of an @psalm-overload of pick is not accepted by its '
                    . 'signature, which declares string',
            ],
            'psalmOverloadWithAParameterTypeTheSignatureDoesNotAccept' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (int $x): int
                     */
                    function pick(string $x): int {
                        return 0;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:21 - '
                    . 'The type int of parameter $x of an @psalm-overload of pick is not accepted by its '
                    . 'signature, which declares string',
            ],
            'psalmOverloadWithAParameterTheSignatureDoesNotHave' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (string $x, int $extra): int
                     */
                    function pick(string $x): int {
                        return 0;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:21 - '
                    . 'Parameter $extra of an @psalm-overload of pick is not a parameter of its signature',
            ],
            'psalmOverloadMakingARequiredParameterOptional' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (int $a = 0): int
                     * @psalm-overload (string $a): string
                     */
                    function f(int|string $a): int|string {
                        return $a;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21 - '
                    . 'Parameter $a of an @psalm-overload of f is optional, but $a is required in its signature',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'psalmOverloadMakingRequiredParametersVariadic' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (int ...$values): int
                     */
                    function g(int $a, int $b = 0): int {
                        return $a + $b;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:21 - '
                    . 'Parameter $values of an @psalm-overload of g is optional, but $a is required in its signature',
            ],
            'psalmOverloadLeavingOutARequiredParameter' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (string $x): int
                     */
                    function pick(string $x, int $y): int {
                        return $y;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:21 - '
                    . 'An @psalm-overload of pick leaves out $y, which is required in its signature',
            ],
            'psalmOverloadWithAReturnTypeTheSignatureDoesNotDeclare' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (string $x): string
                     */
                    function pick(string $x): int {
                        return 0;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:21 - '
                    . 'The return type string of an @psalm-overload of pick is not contained by the declared '
                    . 'one, int',
            ],
            'psalmOverloadWithAnInvalidSignature' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (string $a: int
                     */
                    function pick(string $a): int {
                        return 0;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:21 - '
                    . '@psalm-overload (string $a: int is not a valid overload: Unterminated method '
                    . 'in docblock for pick',
            ],
            'psalmOverloadWithAnInvalidParamType' => [
                'code' => '<?php
                    /**
                     * @psalm-overload (list<int, string, bool> $a): int
                     */
                    function pick(array $a): int {
                        return 0;
                    }',
                'error_message' => 'is not a valid overload: Too many template parameters for list',
            ],
            'fileTestFunctionOnAnEmptyStringIsAlwaysFalse' => [
                'code' => '<?php
                    $path = "";
                    if (is_file($path)) {
                        echo "never";
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'fileTestFunctionsStayImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function exists(string $path): bool {
                        return file_exists($path);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'impureBuiltinCallIsNotRemembered' => [
                'code' => '<?php
                    function home(): int {
                        if (getenv("HOME") === false) {
                            return 0;
                        }

                        return strlen(getenv("HOME"));
                    }',
                'error_message' => 'PossiblyFalseArgument',
            ],
            'typeCheckOfARememberedBuiltinCallWithAVariableIsRedundant' => [
                'code' => '<?php
                    function f(float $f): void {
                        if (is_float(round($f))) {}
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29',
            ],
            'typeCheckOfARememberedBuiltinCallWithLiteralsIsRedundant' => [
                'code' => '<?php
                    function f(): void {
                        if (is_float(round(3.5))) {}
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29',
            ],
            'typeCheckOfACallRememberedBeforeTheConditionIsRedundant' => [
                'code' => '<?php
                    function f(float $f): void {
                        echo round($f);

                        if (is_float(round($f))) {}
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
            ],
            'isFloatOfARememberedCallThatIsNotAnIntIsRedundant' => [
                'code' => '<?php
                    function f(int $i): float {
                        if (is_int(pow($i, 2))) {
                            return 0.0;
                        }

                        if (is_float(pow($i, 2))) {
                            return pow($i, 2);
                        }

                        return 1.0;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsAssigned' => [
                'code' => '<?php
                    function before(string $haystack, string $needle): int {
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        $haystack = strrev($haystack);

                        return strpos($haystack, $needle) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsAssignedInTheConditionOfAnEarlyReturn' => [
                'code' => '<?php
                    function before(string $haystack, string $needle): int {
                        if (!is_int(strpos($haystack, $needle)) || ($haystack = strrev($haystack)) === "") {
                            return 0;
                        }

                        return strpos($haystack, $needle) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenTheLastArgumentIsAppendedTo' => [
                'code' => '<?php
                    function before(string $haystack, string $needle): int {
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        $needle .= "x";

                        return strpos($haystack, $needle) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnItemOfAnArgumentIsAssignedAtAComputedOffset' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function before(array $list, int $i): int {
                        if (!is_int(array_search(0, $list, true))) {
                            return 0;
                        }

                        $list[$i + 1] = 5;

                        return array_search(0, $list, true) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnItemOfAnArgumentIsUnsetAtAComputedOffset' => [
                'code' => '<?php
                    /** @param array<int, int> $map */
                    function before(array $map, int $i): int {
                        if (!is_int(array_search(0, $map, true))) {
                            return 0;
                        }

                        unset($map[$i + 1]);

                        return array_search(0, $map, true) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnItemIsPushedToAnArgument' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function before(array $list): int {
                        if (!is_int(array_search(0, $list, true))) {
                            return 0;
                        }

                        array_push($list, 5);

                        return array_search(0, $list, true) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsWrittenByReference' => [
                'code' => '<?php
                    function change(string &$s): void {
                        $s = strrev($s);
                    }

                    function before(string $haystack, string $needle): int {
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        change($haystack);

                        return strpos($haystack, $needle) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsWrittenThroughAReference' => [
                'code' => '<?php
                    function before(string $haystack, string $needle): int {
                        $ref = &$haystack;
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        $ref = strrev($ref);

                        return strpos($haystack, $needle) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAClosureWritesAnArgument' => [
                'code' => '<?php
                    function before(string $haystack, string $needle): int {
                        $reverse = function () use (&$haystack): void {
                            $haystack = strrev($haystack);
                        };
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        $reverse();

                        return strpos($haystack, $needle) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'offsetIsForgottenWhenAClosureWritesItsKey' => [
                'code' => '<?php
                    /** @param array<string, int|null> $values */
                    function before(array $values, string $key): int {
                        $reverse = function () use (&$key): void {
                            $key = strrev($key);
                        };
                        if (!is_int($values[$key])) {
                            return 0;
                        }

                        $reverse();

                        return $values[$key] - 1;
                    }',
                'error_message' => 'PossiblyNullOperand',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsAssignedInABranch' => [
                'code' => '<?php
                    function before(string $haystack, string $needle, bool $change): int {
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        if ($change) {
                            $haystack = strrev($haystack);
                        }

                        return strpos($haystack, $needle) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsAssignedInAnElseBranch' => [
                'code' => '<?php
                    function before(string $haystack, string $needle, bool $change): int {
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        if ($change) {
                            echo $haystack;
                        } else {
                            $needle = strrev($needle);
                        }

                        return strpos($haystack, $needle) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsAssignedInASwitchCase' => [
                'code' => '<?php
                    function before(string $haystack, string $needle, int $mode): int {
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        switch ($mode) {
                            case 1:
                                $haystack = strrev($haystack);
                                break;
                            default:
                                echo $mode;
                        }

                        return strpos($haystack, $needle) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsAssignedInALoop' => [
                'code' => '<?php
                    function before(string $haystack, string $needle, int $times): int {
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        while ($times-- > 0) {
                            $haystack = strrev($haystack);
                        }

                        return strpos($haystack, $needle) - 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenInALoopWhenAnArgumentIsAssignedTheSameType' => [
                'code' => '<?php
                    function inside(string $haystack, string $needle): void {
                        if (!is_int(strpos($haystack, $needle))) {
                            return;
                        }

                        while (rand(0, 1)) {
                            echo strpos($haystack, $needle) - 1;
                            $haystack = strrev($haystack);
                        }
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenInALoopWhenAnItemIsAppendedToAnArgument' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function inside(array $list): void {
                        if (!is_int(array_search(0, $list, true))) {
                            return;
                        }

                        foreach ([1, 2] as $_) {
                            echo array_search(0, $list, true) - 1;
                            $list[] = 5;
                        }
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenInALoopWhenAnItemOfAnArgumentIsUnset' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function inside(array $list): void {
                        if (!is_int(array_search(0, $list, true))) {
                            return;
                        }

                        while (rand(0, 1)) {
                            echo array_search(0, $list, true) - 1;
                            unset($list[0]);
                        }
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsAForeachValue' => [
                'code' => '<?php
                    /** @param list<string> $needles */
                    function before(string $haystack, string $needle, array $needles): int {
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        $total = 0;
                        foreach ($needles as $needle) {
                            $total += strpos($haystack, $needle) - 1;
                        }

                        return $total;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'extractAfterARememberedCallMakesItsArgumentsMixed' => [
                'code' => '<?php
                    function before(string $haystack, string $needle, array $vars): int {
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        extract($vars);

                        return strpos($haystack, $needle) - 1;
                    }',
                'error_message' => 'MixedArgument',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsAssignedAfterTheConditionWasStored' => [
                'code' => '<?php
                    function before(string $haystack, string $needle): int {
                        $found = is_int(strpos($haystack, $needle));
                        $haystack = strrev($haystack);
                        if ($found) {
                            return strpos($haystack, $needle) - 1;
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsAssignedAfterAStoredConditionAndCalledAgain' => [
                'code' => '<?php
                    function before(string $haystack, string $needle): int {
                        $found = is_int(strpos($haystack, $needle));
                        $haystack = strrev($haystack);
                        $position = strpos($haystack, $needle);
                        if ($found) {
                            return strpos($haystack, $needle) - 1;
                        }

                        return $position === false ? 0 : 1;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsAssignedInAStoredCondition' => [
                'code' => '<?php
                    function before(string $haystack, string $needle): int {
                        $found = is_int(strpos($haystack, $needle)) && ($haystack = strrev($haystack)) !== "";
                        if ($found) {
                            return strpos($haystack, $needle) - 1;
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsAssignedInTheLeftOperandOfAnAnd' => [
                'code' => '<?php
                    function before(string $haystack, string $needle, bool $change): int {
                        if (!is_int(strpos($haystack, $needle))) {
                            return 0;
                        }

                        if (($haystack = strrev($haystack)) !== "" && $change) {
                            return strpos($haystack, $needle) - 1;
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'rememberedCallIsForgottenWhenAnArgumentIsAssignedInTheCondition' => [
                'code' => '<?php
                    function before(string $haystack, string $needle): int {
                        if (is_int(strpos($haystack, $needle)) && ($haystack = strrev($haystack)) !== $needle) {
                            return strpos($haystack, $needle) - 1;
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyFalseOperand',
            ],
            'filterVarEmptyStringNullIsRedundantForAFilterWithoutIt' => [
                'code' => <<<'PHP'
                    <?php
                    function filter(string $s): void {
                        filter_var($s, FILTER_VALIDATE_INT, FILTER_FLAG_EMPTY_STRING_NULL);
                    }
                    PHP,
                'error_message' => 'RedundantFlag',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'filterInputReportsAFlagOfAnotherFilterWhateverTheType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param INPUT_GET|INPUT_POST $type */
                    function filter(int $type, string $name): void {
                        filter_input($type, $name, FILTER_VALIDATE_INT, FILTER_FLAG_IPV4);
                    }
                    PHP,
                'error_message' => 'RedundantFlag - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:5 - Not all flags used are supported by the filter used',
            ],
            'filterInputReportsAFlagOfAnotherFilterWhateverTheName' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-suppress MixedArgument */
                    function filter(mixed $name): void {
                        filter_input(INPUT_GET, $name, FILTER_VALIDATE_INT, FILTER_FLAG_IPV4);
                    }
                    PHP,
                'error_message' => 'RedundantFlag - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:5 - Not all flags used are supported by the filter used',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'filterInputOfAnArrayIsNever' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidArgument */
                    $filtered = filter_input([], "a");
                    echo $filtered;',
                'error_message' => 'NoValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'filterVarNullOnFailureWithADefaultIsRedundantForAValueOfTheRightShape' => [
                'code' => <<<'PHP'
                    <?php
                    function filter(string $s): int {
                        return filter_var($s, FILTER_VALIDATE_INT, [
                            'options' => ['default' => 1],
                            'flags' => FILTER_NULL_ON_FAILURE,
                        ]);
                    }
                    PHP,
                'error_message' => 'RedundantFlag - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:12 - Redundant flag FILTER_NULL_ON_FAILURE when using the "default" option',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'filterVarArrayFlagIsRedundantForAFilterWithoutIt' => [
                'code' => '<?php
                    filter_var_array(["a" => "1"], ["a" => ["filter" => FILTER_VALIDATE_INT, "flags" => FILTER_FLAG_IPV4]]);',
                'error_message' => 'RedundantFlag',
            ],
            'filterVarNullOnFailureWithThrowOnFailureIsAValueError' => [
                'code' => <<<'PHP'
                    <?php
                    function filter(string $s): void {
                        filter_var($s, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE | FILTER_THROW_ON_FAILURE);
                    }
                    PHP,
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:5 - FILTER_NULL_ON_FAILURE cannot be combined with FILTER_THROW_ON_FAILURE, it is a ValueError',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'filterVarGlobalRangeBeforePhp85IsNotAFlagOfEveryFilter' => [
                'code' => <<<'PHP'
                    <?php
                    function filter(string $s): void {
                        filter_var($s, FILTER_VALIDATE_INT, 268435456); // FILTER_FLAG_GLOBAL_RANGE up to PHP 8.4
                    }
                    PHP,
                'error_message' => 'RedundantFlag - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:5 - Not all flags used are supported by the filter used',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'callUserFuncArrayReferenceOfTheWrongTypeIsStillReported' => [
                'code' => '<?php
                    /** @param array<int> $items */
                    function add(array &$items, int $item): void {
                        $items[] = $item;
                    }

                    $items = "x";
                    call_user_func_array("add", [&$items, 2]);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:51',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callUserFuncArrayWithAReferenceAndTooManyArguments' => [
                'code' => '<?php
                    /** @param array<int> $items */
                    function add(array &$items, int $item): void {
                        $items[] = $item;
                    }

                    $items = [1];
                    call_user_func_array("add", [&$items, 2, 3]);',
                'error_message' => 'TooManyArguments',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classExistsIdenticalToFalseDoesNotGuardTheRightOperandOfAnd' => [
                'code' => '<?php
                    function check(): bool {
                        return class_exists(Optional::class) === false && Optional::available();
                    }',
                'error_message' => 'UndefinedClass',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classExistsInAndDoesNotLeakAfterTheCondition' => [
                'code' => <<<'PHP'
                    <?php
                    if (rand(0, 1) && class_exists(Foo::class)) {
                    }
                    new Foo();
                    PHP,
                'error_message' => 'UndefinedClass',
            ],
            'pregReplaceCallbackWithOffsetCaptureGivesPairsNotStrings' => [
                'code' => '<?php
                    preg_replace_callback(
                        "#^([a-z]+)$|^([0-9]+)$#",
                        fn ($m) => strtoupper($m[1]),
                        "1234567890",
                        1,
                        $count,
                        PREG_OFFSET_CAPTURE,
                    );',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['PossiblyUndefinedIntArrayOffset'],
            ],
            'copyWithANullContextBeforePhp73' => [
                'code' => '<?php
                    copy("a", "b", null);',
                'error_message' => 'NullArgument',
                'error_levels' => [],
                'php_version' => '7.2',
            ],
            'fopenWithANullContextBeforePhp73' => [
                'code' => '<?php
                    fopen("a", "r", false, null);',
                'error_message' => 'NullArgument',
                'error_levels' => [],
                'php_version' => '7.2',
            ],
            'dirWithANullContextBeforePhp80' => [
                'code' => '<?php
                    dir("a", null);',
                'error_message' => 'NullArgument',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'pdoPgsqlCopyToArrayDoesNotTakeNullFieldsBeforePhp80' => [
                'code' => '<?php
                    function f(PDO $pdo): void {
                        /** @psalm-suppress DeprecatedMethod */
                        $pdo->pgsqlCopyToArray("t", ",", "", null);
                    }',
                'error_message' => 'NullArgument',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'fileGetContentsContextIsNotTheSecondParameterBeforePhp80' => [
                'code' => '<?php
                    file_get_contents("foo", stream_context_create());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'socketSelectMayNotLeaveAList' => [
                'code' => '<?php
                    final class Loop {
                        /** @var list<Socket> */
                        public array $read = [];

                        public function wait(): void {
                            $write = null;
                            $except = null;
                            socket_select($this->read, $write, $except, 2);
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'streamSelectDoesNotTakeAContextBeforePhp86' => [
                'code' => '<?php
                    $read = [STDIN];
                    $write = null;
                    $except = null;

                    stream_select($read, $write, $except, 0, 0, null);',
                'error_message' => 'TooManyArguments',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'hashDoesNotTakeOptionsBeforePhp81' => [
                'code' => '<?php
                    hash("murmur3f", "data", false, ["seed" => 42]);',
                'error_message' => 'TooManyArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callableAndScalarUnionIsPossiblyInvalidForInt' => [
                'code' => '<?php
                    /** @param int $i */
                    function takesInt($i): void {}

                    /** @param callable|scalar $x */
                    function f($x): void {
                        takesInt($x);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'scalarAndCallableUnionIsPossiblyInvalidForInt' => [
                'code' => '<?php
                    /** @param int $i */
                    function takesInt($i): void {}

                    /** @param scalar|callable $x */
                    function f($x): void {
                        takesInt($x);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'arrayAndScalarUnionIsAPlainMismatchForString' => [
                'code' => '<?php
                    function takesString(string $s): void {}

                    /** @param array<mixed>|scalar $x */
                    function f($x): void {
                        takesString($x);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'stringableAndArrayAndScalarUnionIsPossiblyInvalidForStringable' => [
                'code' => '<?php
                    function takesStringable(Stringable $s): void {}

                    /** @param Stringable|UnitEnum|array<mixed>|int|null|string $x */
                    function g($x): void {
                        takesStringable($x);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'floatAndIntUnionIsAPossiblyInvalidOffsetOfAConstantArray' => [
                'code' => '<?php
                    final class A {
                        const S = [1 => "a", 1024 => "b"];

                        /** @param float|int $x */
                        public static function f($x): string {
                            return self::S[$x];
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36',
            ],
            'intAndFloatUnionIsAPossiblyInvalidOffsetOfAConstantArray' => [
                'code' => '<?php
                    final class A {
                        const S = [1 => "a", 1024 => "b"];

                        /** @param int|float $x */
                        public static function f($x): string {
                            return self::S[$x];
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36',
            ],
            'emptyStringIsNotANonEmptyLowercaseString' => [
                'code' => '<?php
                    /** @param non-empty-lowercase-string $s */
                    function takesNonEmptyLowercase(string $s): void {}

                    takesNonEmptyLowercase("");',
                'error_message' => 'InvalidArgument',
            ],
            'propertyExistsOfADeclaredPropertyIsAlwaysTrue' => [
                'code' => '<?php
                    class Page {
                        public string $title = "";
                    }

                    function check(Page $page): void {
                        if (property_exists($page, "title")) {
                            echo "has title";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - Operand of type true is always truthy',
            ],
            'negatedPropertyExistsOfAnInheritedPropertyIsAlwaysFalse' => [
                'code' => '<?php
                    class Page {
                        public string $title = "";
                    }

                    final class Post extends Page {}

                    function check(Post $post): void {
                        if (!property_exists($post, "title")) {
                            echo "no title";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Operand of type false is always falsy',
            ],
            'propertyExistsOfAnUndeclaredPropertyInsideItsNegationIsAParadox' => [
                'code' => '<?php
                    function check(object $o): void {
                        if (!property_exists($o, "p")) {
                            if (property_exists($o, "p")) {
                                echo "p";
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:33',
            ],
            'functionExistsDoesNotGuardAnotherFunctionInsideAnotherNarrowingCondition' => [
                'code' => '<?php
                    function run(int $arg): void {
                        if ($arg) {
                            if (function_exists("strlen") && unknown_function()) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:62 - Function unknown_function does not exist',
            ],
            'functionNamedAssertAssertsNothing' => [
                'code' => '<?php
                    namespace App;

                    function assert(bool $condition): void { echo $condition ? "yes" : "no"; }

                    function text(int|string $value): string {
                        assert(\is_string($value));

                        return $value;
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'functionNamedFunctionExistsDoesNotGuardAFunction' => [
                'code' => '<?php
                    namespace App;

                    function function_exists(string $name): bool { return $name !== ""; }

                    if (!function_exists("missing")) {
                        exit(1);
                    }

                    \missing();',
                'error_message' => 'UndefinedFunction',
            ],
            'functionExistsDoesNotGuardAnotherFunctionInTheSameCondition' => [
                'code' => '<?php
                    function run(): void {
                        if (function_exists("strlen") && unknown_function()) {
                            echo 1;
                        }
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:58 - Function unknown_function does not exist',
            ],
            'functionExistsDoesNotGuardAnotherFunctionInALaterOperandOutsideAnIf' => [
                'code' => '<?php
                    function run(?string $s): bool {
                        return $s !== null && function_exists("strlen") && unknown_function();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:76 - Function unknown_function does not exist',
            ],
            'negatedFunctionExistsDoesNotGuardALaterOperandOutsideAnIf' => [
                'code' => '<?php
                    function run(bool $a): bool {
                        return $a && !function_exists("missing") && missing();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:69 - Function missing does not exist',
            ],
            'negatedFunctionExistsDoesNotGuardTheOperandAfterTheNextOneOutsideAnIf' => [
                'code' => '<?php
                    function run(bool $a): bool {
                        return !function_exists("missing") && $a && missing();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:69 - Function missing does not exist',
            ],
            'functionExistsInANegatedAndDoesNotGuardALaterOperandOutsideAnIf' => [
                'code' => '<?php
                    function run(bool $a): bool {
                        return !(function_exists("missing") && $a) && missing();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:71 - Function missing does not exist',
            ],
            'negatedDefinedDoesNotGuardALaterOperandOutsideAnIf' => [
                'code' => '<?php
                    function run(bool $a): bool {
                        return $a && !defined("MISSING") && MISSING === 1;
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:61 - Const MISSING is not defined',
            ],
            'functionExistsDoesNotGuardTheFunctionAfterTheExpression' => [
                'code' => '<?php
                    function run(?string $s): bool {
                        $_ran = $s !== null && function_exists("do_something") && do_something();

                        return do_something();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32 - Function do_something does not exist',
            ],
            'functionExistsDoesNotGuardAnotherFunctionInItsBody' => [
                'code' => '<?php
                    function run(): void {
                        if (function_exists("guarded_function")) {
                            guarded_function();
                            unknown_function();
                        }
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29 - Function unknown_function does not exist',
            ],
            'functionExistsDoesNotGuardAnotherCallableString' => [
                'code' => '<?php
                    function run(): void {
                        if (function_exists("guarded_callback")) {
                            array_map("unknown_callback", [1]);
                        }
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'functionExistsOfAVariableDoesNotGuardAnotherFunctionInItsBody' => [
                'code' => '<?php
                    function run(string $name): void {
                        if (function_exists($name)) {
                            unknown_function();
                        }
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Function unknown_function does not exist',
            ],
            'functionExistsOfAVariableDoesNotGuardTheCodeAfterTheIf' => [
                'code' => '<?php
                    function run(string $name): void {
                        if (function_exists($name)) {
                            echo "exists";
                        }

                        unknown_function();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Function unknown_function does not exist',
            ],
            'functionExistsOfAVariableDoesNotGuardTheCodeAfterAnEarlyReturn' => [
                'code' => '<?php
                    function run(string $name): void {
                        if (!function_exists($name)) {
                            return;
                        }

                        unknown_function();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Function unknown_function does not exist',
            ],
            'functionExistsDoesNotGuardTheFunctionAfterTheIf' => [
                'code' => '<?php
                    function run(): void {
                        if (function_exists("guarded_function")) {
                            guarded_function();
                        }

                        guarded_function();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Function guarded_function does not exist',
            ],
            'functionExistsDoesNotGuardTheFunctionInTheElse' => [
                'code' => '<?php
                    function run(): void {
                        if (function_exists("guarded_function")) {
                            guarded_function();
                        } else {
                            guarded_function();
                        }
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29 - Function guarded_function does not exist',
            ],
            'functionExistsDoesNotGuardTheFunctionAfterATernary' => [
                'code' => '<?php
                    function run(): void {
                        echo function_exists("guarded_function") ? "yes" : "no";
                        guarded_function();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - Function guarded_function does not exist',
            ],
            'isCallableDoesNotGuardAnotherFunctionInItsBody' => [
                'code' => '<?php
                    function run(callable|string $value): void {
                        if (is_callable($value)) {
                            unknown_function();
                        }
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Function unknown_function does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'isCallableDoesNotGuardTheCodeAfterAnEarlyReturn' => [
                'code' => '<?php
                    function run(string $value): void {
                        if (!is_callable($value)) {
                            return;
                        }

                        unknown_function();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Function unknown_function does not exist',
            ],
            'isCallableDoesNotGuardTheFunctionAfterTheIf' => [
                'code' => '<?php
                    function run(): void {
                        if (is_callable("guarded_function")) {
                            guarded_function();
                        }

                        guarded_function();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Function guarded_function does not exist',
            ],
            'builtInByReferenceParameterRejectsAConstant' => [
                'code' => '<?php
                    const NUMBERS = [3, 1, 2];
                    sort(NUMBERS);',
                'error_message' => 'InvalidPassByReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:26 - Parameter 1 of sort expects a variable',
            ],
            'mysqliBindResultRequiresOutputVariable' => [
                'code' => '<?php
                    function bind(mysqli_stmt $statement): void {
                        mysqli_stmt_bind_result($statement);
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invalidScalarArgument' => [
                'code' => '<?php
                    function fooFoo(int $a): void {}
                    fooFoo("string");',
                'error_message' => 'InvalidScalarArgument',
            ],
            'invalidArgumentCallableWithoutArgsUnion' => [
                'code' => '<?php
                    function foo(int $a): void {}

                    /**
                     * @param callable()|float $callable
                     * @return void
                     */
                    function acme($callable) {}
                    acme("foo");',
                'error_message' => 'InvalidArgument',
            ],
            'invalidArgumentWithDeclareStrictTypes' => [
                'code' => '<?php declare(strict_types=1);
                    function fooFoo(int $a): void {}
                    fooFoo("string");',
                'error_message' => 'InvalidArgument',
            ],
            'invalidArgumentFalseTrueExpected' => [
                'code' => '<?php
                    /**
                     * @param true|string $arg
                     * @return void
                     */
                    function foo($arg) {}

                    foo(false);',
                'error_message' => 'InvalidArgument',
            ],
            'builtinFunctioninvalidArgumentWithWeakTypes' => [
                'code' => '<?php
                    $s = substr(5, 4);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'builtinFunctioninvalidArgumentWithDeclareStrictTypes' => [
                'code' => '<?php declare(strict_types=1);
                    $s = substr(5, 4);',
                'error_message' => 'InvalidArgument',
            ],
            'builtinFunctioninvalidArgumentWithDeclareStrictTypesInClass' => [
                'code' => '<?php declare(strict_types=1);
                    class A {
                        public function foo() : void {
                            $s = substr(5, 4);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'clearIssetContext' => [
                'code' => '<?php
                    function greet(bool $arg): ?string
                    {
                        return $arg ? "hi" : null;
                    }

                    echo greet($undef) ?? "bye";',
                'error_message' => 'UndefinedGlobalVariable',
            ],
            'mixedArgument' => [
                'code' => '<?php
                    function fooFoo(int $a): void {}
                    /** @var mixed */
                    $a = "hello";
                    fooFoo($a);',
                'error_message' => 'MixedArgument',
            ],
            'nullArgument' => [
                'code' => '<?php
                    function fooFoo(int $a): void {}
                    fooFoo(null);',
                'error_message' => 'NullArgument',
            ],
            'tooFewArguments' => [
                'code' => '<?php
                    function fooFoo(int $a): void {}
                    fooFoo();',
                'error_message' => 'TooFewArguments',
            ],
            'tooManyArguments' => [
                'code' => '<?php
                    function fooFoo(int $a): void {}
                    fooFoo(5, "dfd");',
                'error_message' => 'TooManyArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Too many arguments for fooFoo '
                    . '- expecting 1 but saw 2',
            ],
            'tooManyArgumentsForConstructor' => [
                'code' => '<?php
                  class A { }
                  new A("hello");',
                'error_message' => 'TooManyArguments',
            ],
            'typeCoercion' => [
                'code' => '<?php
                    class A {}
                    class B extends A{}

                    function fooFoo(B $b): void {}
                    fooFoo(new A());',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arrayTypeCoercion' => [
                'code' => '<?php
                    class A {}
                    class B extends A{}

                    /**
                     * @param  B[]  $b
                     * @return void
                     */
                    function fooFoo(array $b) {}
                    fooFoo([new A()]);',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'duplicateParam' => [
                'code' => '<?php
                    /**
                     * @return void
                     */
                    function f($p, $p) {}',
                'error_message' => 'DuplicateParam',
                'error_levels' => ['MissingParamType'],
            ],
            'invalidParamDefault' => [
                'code' => '<?php
                    function f(int $p = false) {}',
                'error_message' => 'InvalidParamDefault',
            ],
            'invalidParamDefaultNewObjectNotImplementingInterface' => [
                'code' => '<?php
                    function f(Traversable $p = new stdClass()): void {}',
                'error_message' => 'InvalidParamDefault',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invalidParamDefaultNewObjectNotInUnion' => [
                'code' => '<?php
                    function f(Countable|int $p = new stdClass()): void {}',
                'error_message' => 'InvalidParamDefault',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invalidDocblockParamDefault' => [
                'code' => '<?php
                    /**
                     * @param  int $p
                     * @return void
                     */
                    function f($p = false) {}',
                'error_message' => 'InvalidParamDefault',
            ],
            'badByRef' => [
                'code' => '<?php
                    function fooFoo(string &$v): void {}
                    fooFoo("a");',
                'error_message' => 'InvalidPassByReference',
            ],
            'badByRefWithAssignArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo($s = "a");',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithAssignOpArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo($t .= "a");',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithBooleanNotArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo(!$t);',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithUnaryMinusArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo(-$n);',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithPostIncArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo($n++);',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithPreIncArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo(++$n);',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithIssetArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo(isset($t));',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithEmptyArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo(empty($t));',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithInstanceofArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo($t instanceof stdClass);',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithCloneArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo(clone $o);',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithClosureArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo(function (): void {});',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithArrowFunctionArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo(fn(): int => 1);',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithMatchArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $t = "a";
                    $n = 1;
                    $o = new stdClass();
                    fooFoo(match (1) { default => 2 });',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithErrorSuppressArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    $a = 1;
                    fooFoo(@$a);',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithPrintArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    fooFoo(print "a");',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithNewArgument' => [
                'code' => '<?php
                    function fooFoo(mixed &$v): void {}
                    fooFoo(new stdClass());',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithAssignArgumentOfAMethod' => [
                'code' => '<?php
                    class A {
                        public function m(mixed &$v): void {}
                    }
                    (new A())->m($s = "a");',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithAssignArgumentOfAStaticMethod' => [
                'code' => '<?php
                    class A {
                        public static function m(mixed &$v): void {}
                    }
                    A::m($s = "a");',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badByRefWithAssignArgumentOfAVariadicParam' => [
                'code' => '<?php
                    function fooFoo(mixed &...$v): void {}
                    $a = 1;
                    fooFoo($a, $s = "a");',
                'error_message' => 'InvalidPassByReference',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badArrayByRef' => [
                'code' => '<?php
                    function fooFoo(array &$a): void {}
                    fooFoo([1, 2, 3]);',
                'error_message' => 'InvalidPassByReference',
            ],
            'invalidArgAfterCallable' => [
                'code' => '<?php
                    /**
                     * @param callable $callback
                     * @return void
                     */
                    function route($callback) {
                      if (!is_callable($callback)) {  }
                      takes_int("string");
                    }

                    function takes_int(int $i) {}',
                'error_message' => 'InvalidScalarArgument',
            ],
            'objectToStringReturnDoesNotMatchLowercaseStringParameter' => [
                'code' => '<?php
                    final class UppercaseText {
                        /** @return "AAA" */
                        public function __toString(): string {
                            return "AAA";
                        }
                    }

                    /** @param lowercase-string $value */
                    function acceptsLowercase(string $value): void {}

                    /** @psalm-suppress ImplicitToStringCast */
                    acceptsLowercase(new UppercaseText());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectToStringReturnCoercesToLowercaseStringParameter' => [
                'code' => '<?php
                    final class Text {
                        public function __toString(): string {
                            return "text";
                        }
                    }

                    /** @param lowercase-string $value */
                    function acceptsLowercase(string $value): void {}

                    /** @psalm-suppress ImplicitToStringCast */
                    acceptsLowercase(new Text());',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectToStringReturnCoercionReportsImplicitCast' => [
                'code' => '<?php
                    final class Text {
                        public function __toString(): string {
                            return "text";
                        }
                    }

                    /** @param lowercase-string $value */
                    function acceptsLowercase(string $value): void {}

                    /** @psalm-suppress ArgumentTypeCoercion */
                    acceptsLowercase(new Text());',
                'error_message' => 'ImplicitToStringCast',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'stringableUnionWithNonStringableObjectDoesNotCoerce' => [
                'code' => '<?php
                    final class Text {
                        public function __toString(): string {
                            return "text";
                        }
                    }

                    final class Other {}

                    /** @param lowercase-string $value */
                    function acceptsLowercase(string $value): void {}

                    /** @param Text|Other $value */
                    function passObject($value): void {
                        /** @psalm-suppress ImplicitToStringCast */
                        acceptsLowercase($value);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'filePutContentsOfFalse' => [
                'code' => '<?php
                    file_put_contents("a.txt", false);',
                'error_message' => 'InvalidArgument',
            ],
            'filePutContentsOfAnObjectWithoutToString' => [
                'code' => '<?php
                    file_put_contents("a.txt", new ArrayObject([]));',
                'error_message' => 'InvalidArgument',
            ],
            'untypedObjectToStringReturnCoercesToLowercaseStringParameter' => [
                'code' => '<?php
                    final class Text {
                        public function __toString() {
                            return "text";
                        }
                    }

                    /** @param lowercase-string $value */
                    function acceptsLowercase(string $value): void {}

                    /** @psalm-suppress ImplicitToStringCast */
                    acceptsLowercase(new Text());',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'objectToStringReturnCoercesToClassStringParameter' => [
                'code' => '<?php
                    final class Text {
                        public function __toString(): string {
                            return "text";
                        }
                    }

                    /** @param class-string $value */
                    function acceptsClassString(string $value): void {}

                    /** @psalm-suppress ImplicitToStringCast */
                    acceptsClassString(new Text());',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectToStringReturnCoercesToNumericStringParameter' => [
                'code' => '<?php
                    final class Text {
                        public function __toString(): string {
                            return "text";
                        }
                    }

                    /** @param numeric-string $value */
                    function acceptsNumericString(string $value): void {}

                    /** @psalm-suppress ImplicitToStringCast */
                    acceptsNumericString(new Text());',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectToStringReturnDoesNotMatchLiteralStringParameter' => [
                'code' => '<?php
                    final class Text {
                        /** @return "AAA" */
                        public function __toString(): string {
                            return "AAA";
                        }
                    }

                    /** @param "BBB"|"CCC" $value */
                    function acceptsOtherLiterals(string $value): void {}

                    /** @psalm-suppress ImplicitToStringCast */
                    acceptsOtherLiterals(new Text());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectToStringReturnDoesNotMatchNonEmptyStringParameter' => [
                'code' => '<?php
                    final class EmptyText {
                        /** @return "" */
                        public function __toString(): string {
                            return "";
                        }
                    }

                    /** @param non-empty-string $value */
                    function acceptsNonEmpty(string $value): void {}

                    /** @psalm-suppress ImplicitToStringCast */
                    acceptsNonEmpty(new EmptyText());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectToStringReturnCoercesToNonEmptyStringParameter' => [
                'code' => '<?php
                    final class Text {
                        public function __toString(): string {
                            return "text";
                        }
                    }

                    /** @param non-empty-string $value */
                    function acceptsNonEmpty(string $value): void {}

                    /** @psalm-suppress ImplicitToStringCast */
                    acceptsNonEmpty(new Text());',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'clampIsUndefinedBeforePhp86' => [
                'code' => '<?php
                    $result = clamp(5, 0, 10);',
                'error_message' => 'UndefinedFunction',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'undefinedFunctionInArrayMap' => [
                'code' => '<?php
                    array_map(
                        "undefined_function",
                        [1, 2, 3]
                    );',
                'error_message' => 'UndefinedFunction',
            ],
            'undefinedFunctionHeldByAVariableInArrayMap' => [
                'code' => '<?php
                    $callback = "undefined_function";
                    array_map($callback, [1, 2, 3]);',
                'error_message' => 'UndefinedFunction',
            ],
            'undefinedFunctionHeldByAVariableInUsort' => [
                'code' => '<?php
                    $list = [2, 1];
                    $callback = "undefined_function";
                    usort($list, $callback);',
                'error_message' => 'UndefinedFunction',
            ],
            'argumentOfAMethodHeldByAVariableInArrayMap' => [
                'code' => '<?php
                    final class A {
                        public static function m(int $i): int { return $i; }
                    }

                    $callback = [A::class, "m"];
                    array_map($callback, ["x"]);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'objectLikeKeyChecksAgainstDifferentGeneric' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $b
                     */
                    function a($b): int
                    {
                      return $b["a"];
                    }

                    a(["a" => "hello"]);',
                'error_message' => 'InvalidArgument',
            ],
            'objectLikeKeyChecksAgainstDifferentTKeyedArray' => [
                'code' => '<?php
                    /**
                     * @param array{a: int} $b
                     */
                    function a($b): int
                    {
                      return $b["a"];
                    }

                    a(["a" => "hello"]);',
                'error_message' => 'InvalidArgument',
            ],
            'possiblyNullFunctionCall' => [
                'code' => '<?php
                    $a = rand(0, 1) ? function(): void {} : null;
                    $a();',
                'error_message' => 'PossiblyNullFunctionCall',
            ],
            'possiblyInvalidFunctionCall' => [
                'code' => '<?php
                    $a = rand(0, 1) ? function(): void {} : 23515;
                    $a();',
                'error_message' => 'PossiblyInvalidFunctionCall',
            ],
            'possiblyInvalidFunctionCallOnAnInvokableObjectOrInt' => [
                'code' => '<?php
                    final class Invokable {
                        public function __invoke(): void {}
                    }

                    function f(Invokable|int $f): void {
                        $f();
                    }',
                'error_message' => 'PossiblyInvalidFunctionCall',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyPassedToAnUnknownCallableDoesNotDefineAVariableNamedAfterIt' => [
                'code' => '<?php
                    function f(callable $c, stdClass $o): void {
                        $c($o->foo);
                        echo $foo;
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'assignmentOfVoidOrNeverReturn' => [
                'code' => '<?php
                    /**
                     * @return void|never
                     */
                    function foo() {
                        if (rand(0, 1)) {
                            exit;
                        }
                    }

                    $a = foo();',
                'error_message' => 'AssignmentToVoid',
            ],
            'assignmentOfVoidOrNeverTernary' => [
                'code' => '<?php
                    function foo(): void {}

                    /**
                     * @return never
                     */
                    function bar() {
                        exit;
                    }

                    $a = rand(0, 1) ? foo() : bar();',
                'error_message' => 'AssignmentToVoid',
            ],
            'voidOrNeverParam' => [
                'code' => '<?php
                    /**
                     * @param void|never $i
                     */
                    function foo($i): void {}',
                'error_message' => 'ParadoxicalCondition',
            ],
            'assignmentOfConditionalVoidOrNeverReturn' => [
                'code' => '<?php
                    /**
                     * @return ($ok is true ? void : never)
                     */
                    function check(bool $ok) {
                        if (!$ok) {
                            exit(1);
                        }
                    }

                    $a = check((bool) rand(0, 1));',
                'error_message' => 'AssignmentToVoid',
            ],
            'varExportAssignmentToVoid' => [
                'code' => '<?php
                    $a = var_export(["a"]);',
                'error_message' => 'AssignmentToVoid',
            ],
            'explodeWithNegativeLimitIsPossiblyEmpty' => [
                'code' => '<?php
                    /**
                     * @return non-empty-list<string>
                     */
                    function exploder(string $s): array {
                        return explode("-", $s, -1);
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'explodeWithEmptyString' => [
                'code' => '<?php
                    function exploder(string $s) : array {
                        return explode("", $s);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'complainAboutArrayToIterable' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    /**
                     * @param iterable<mixed,A> $p
                     */
                    function takesIterableOfA(iterable $p): void {}

                    takesIterableOfA([new B]); // should complain',
                'error_message' => 'InvalidArgument',
            ],
            'complainAboutArrayToIterableSingleParam' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    /**
                     * @param iterable<A> $p
                     */
                    function takesIterableOfA(iterable $p): void {}

                    takesIterableOfA([new B]); // should complain',
                'error_message' => 'InvalidArgument',
            ],
            'putInvalidTypeMessagesFirst' => [
                'code' => '<?php
                    $q = rand(0,1) ? new stdClass : false;
                    strlen($q);',
                'error_message' => 'InvalidArgument',
            ],
            'getTypeInvalidValue' => [
                'code' => '<?php
                    /**
                     * @param mixed $maybe
                     */
                    function matchesTypes($maybe) : void {
                        $t = gettype($maybe);
                        if ($t === "bool") {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'rangeWithFloatStep' => [
                'code' => '<?php

                    function foo(int $bar) : string {
                        return (string) $bar;
                    }

                    foreach (range(1, 10, .3) as $x) {
                        foo($x);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'rangeWithFloatStart' => [
                'code' => '<?php

                    function foo(int $bar) : string {
                        return (string) $bar;
                    }

                    foreach (range(1.4, 10) as $x) {
                        foo($x);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'rangeWithDocblockFloatStartIsNotCertain' => [
                'code' => '<?php
                    /** @param float $from */
                    function f($from): void {
                        foreach (range($from, 3) as $x) {
                            if (is_int($x)) {}
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
            ],
            'rangeWithDocblockIntEndAndWholeFloatStepIsNotCertain' => [
                'code' => '<?php
                    /** @param int $to */
                    function f($to): void {
                        foreach (range(0, $to, 1.0) as $x) {
                            if (is_float($x)) {}
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'rangeWithDocblockFractionalStepIsNotCertain' => [
                'code' => '<?php
                    /** @param 0.5 $step */
                    function f($step): void {
                        foreach (range(0, 3, $step) as $x) {
                            if (is_int($x)) {}
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'duplicateFunction' => [
                'code' => '<?php
                    function f() : void {}
                    function f() : void {}',
                'error_message' => 'DuplicateFunction',
            ],
            'duplicateCoreFunction' => [
                'code' => '<?php
                    function sort() : void {}',
                'error_message' => 'DuplicateFunction',
            ],
            'functionCallOnMixed' => [
                'code' => '<?php
                    /** @var mixed $s */
                    $s = 1;
                    $s();',
                'error_message' => 'MixedFunctionCall',
            ],
            'iterableOfObjectCannotAcceptIterableOfInt' => [
                'code' => '<?php
                    /** @param iterable<string,object> $_p */
                    function accepts(iterable $_p): void {}

                    /** @return iterable<int,int> */
                    function iterable() { yield 1; }

                    accepts(iterable());',
                'error_message' => 'InvalidArgument',
            ],
            'iterableOfObjectCannotAcceptTraversableOfInt' => [
                'code' => '<?php
                    /** @param iterable<string,object> $_p */
                    function accepts(iterable $_p): void {}

                    /** @return Traversable<int,int> */
                    function traversable() { yield 1; }

                    accepts(traversable());',
                'error_message' => 'InvalidArgument',
            ],
            'iterableOfObjectCannotAcceptGeneratorOfInt' => [
                'code' => '<?php
                    /** @param iterable<string,object> $_p */
                    function accepts(iterable $_p): void {}

                    /** @return Generator<int,int,mixed,void> */
                    function generator() { yield 1; }

                    accepts(generator());',
                'error_message' => 'InvalidArgument',
            ],
            'iterableOfObjectCannotAcceptArrayOfInt' => [
                'code' => '<?php
                    /** @param iterable<string,object> $_p */
                    function accepts(iterable $_p): void {}

                    /** @return array<int,int> */
                    function arr() { return [1]; }

                    accepts(arr());',
                'error_message' => 'InvalidArgument',
            ],
            'nonNullableByRef' => [
                'code' => '<?php
                    function foo(string &$s) : void {}

                    function bar() : void {
                        foo($bar);
                    }',
                'error_message' => 'NullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
            ],
            'newVariableForAByRefParamWithOnlyADocblockTypeIsANullArgument' => [
                'code' => '<?php
                    /** @param string $error */
                    function check(string $value, &$error): bool {
                        $error = "bad " . $value;
                        return false;
                    }

                    function f(): void {
                        check("a", $error);
                    }',
                'error_message' => 'NullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36 - Argument 2 of check cannot be null, undefined variable passed by reference to parameter with type string',
            ],
            'newVariableForAByRefParamOfAMethodWithOnlyADocblockTypeIsANullArgument' => [
                'code' => '<?php
                    final class C {
                        /** @param string $error */
                        public static function check(&$error): void {
                            $error = "bad";
                        }
                    }

                    function f(): void {
                        C::check($error);
                    }',
                'error_message' => 'NullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:34 - Argument 1 of C::check cannot be null, undefined variable passed by reference to parameter with type string',
            ],
            'newVariableForANativeMixedByRefParamWithADocblockTypeIsANullArgument' => [
                'code' => '<?php
                    /** @param string $error */
                    function check(mixed &$error): void {
                        $error = "bad";
                    }

                    function f(): void {
                        check($error);
                    }',
                'error_message' => 'NullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:31 - Argument 1 of check cannot be null, undefined variable passed by reference to parameter with type string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'intCastByRef' => [
                'code' => '<?php
                    function foo(int &$i) : void {}

                    $a = rand(0, 1) ? null : 5;
                    foo((int) $a);',
                'error_message' => 'InvalidPassByReference',
            ],
            'implicitAssignmentToStringFromMixed' => [
                'code' => '<?php
                    /** @param "a"|"b" $s */
                    function takesString(string $s) : void {}
                    function takesInt(int $i) : void {}

                    /**
                     * @param mixed $s
                     * @psalm-suppress MixedArgument
                     */
                    function bar($s) : void {
                        takesString($s);
                        takesInt($s);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'tooFewArgsAccurateCount' => [
                'code' => '<?php
                    preg_match(\'/adsf/\');',
                'error_message' => 'TooFewArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:21 - Too few arguments for preg_match - expecting subject to be passed',
            ],
            'tooFewArgsForCallableNamesTheCallable' => [
                'code' => '<?php
                    /** @param callable(mixed): bool $c */
                    function f(callable $c): void {
                        $c();
                    }',
                'error_message' => 'TooFewArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - Too few arguments for callable(mixed) - expecting parameter #1 to be passed',
            ],
            'tooFewArgsForCallableCountsTheMissingParameterFromTheStart' => [
                'code' => '<?php
                    /** @param callable(int, string): void $c */
                    function f(callable $c): void {
                        $c(1);
                    }',
                'error_message' => 'TooFewArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - Too few arguments for callable(int, string) - expecting parameter #2 to be passed',
            ],
            'tooFewArgsForCallableWithNamedParametersNamesTheParameter' => [
                'code' => '<?php
                    /** @param callable(int $a, string $b): void $c */
                    function f(callable $c): void {
                        $c(1);
                    }',
                'error_message' => 'TooFewArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - Too few arguments for callable(int, string) - expecting b to be passed',
            ],
            'tooManyArgsForCallableNamesTheCallable' => [
                'code' => '<?php
                    /** @param callable(int, string): void $c */
                    function f(callable $c): void {
                        $c(1, "a", 3);
                    }',
                'error_message' => 'TooManyArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - Too many arguments for callable(int, string) - expecting 2 but saw 3',
            ],
            'parseStrWithoutAResultSincePhp80' => [
                'code' => '<?php
                    parse_str("a=1");',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'parseStrMayGiveIntKeys' => [
                'code' => '<?php
                    /** @param array<string, mixed> $query */
                    function show(array $query): void {
                        echo count($query);
                    }

                    parse_str("a=1", $query);
                    show($query);',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'compactOfNestedNamesHoldingAnInt' => [
                'code' => '<?php
                    /** @return array<string, mixed> */
                    function test(): array {
                        return compact("a", ["b", ["c", [1]]]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:45 - Argument 2 of compact',
                'error_levels' => ['UndefinedVariable'],
            ],
            'compactUndefinedVariable' => [
                'code' => '<?php
                    /**
                     * @return array<string, mixed>
                     */
                    function foo() : array {
                        return compact("a", "b", "c");
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'countCallableArrayShouldBeTwo' => [
                'code' => '<?php
                    /** @param callable|false $x */
                    function example($x) : void {
                        if (is_array($x)) {
                            $c = count($x);
                            if ($c !== 2) {}
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'countOnUnknownObjectCannotBePure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function example(\Countable $x) : int {
                        return count($x);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'coerceCallMapArgsInStrictMode' => [
                'code' => '<?php
                    declare(strict_types=1);

                    function getStr() : ?string {
                        return rand(0,1) ? "test" : null;
                    }

                    function test() : void {
                        $g = getStr();
                        /** @psalm-suppress PossiblyNullArgument */
                        $x = strtoupper($g);
                        $c = "prefix " . (strtoupper($g ?? "") === "x" ? "xa" : "ya");
                        echo "$x, $c\n";
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'noCrashOnEmptyArrayPush' => [
                'code' => '<?php
                    array_push();',
                'error_message' => 'TooFewArguments',
            ],
            'printOnlyString' => [
                'code' => '<?php
                    print [];',
                'error_message' => 'InvalidArgument',
            ],
            'printReturns1' => [
                'code' => '<?php
                    (print "test") === 2;',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'sodiumMemzeroNullifyString' => [
                'code' => '<?php
                    function returnsStr(): string {
                        $str = "x";
                        sodium_memzero($str);
                        return $str;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'noCrashWithPattern' => [
                'code' => '<?php
                    echo !\is_callable($loop_callback)
                        || (\is_array($loop_callback)
                            && !\method_exists(...$loop_callback));',
                'error_message' => 'UndefinedGlobalVariable',
            ],
            'parseUrlPossiblyUndefined' => [
                'code' => '<?php
                    function bar(string $s) : string {
                        $parsed = parse_url($s);

                        return $parsed["host"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'parseUrlPossiblyUndefined2' => [
                'code' => '<?php
                    function bag(string $s) : string {
                        $parsed = parse_url($s);

                        if (is_string($parsed["scheme"] ?? false)) {
                            return $parsed["host"];
                        }

                        return "";
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'pathinfoDirnamePossiblyUndefined' => [
                'code' => '<?php
                    function dir_of(string $s) : string {
                        return pathinfo($s)["dirname"];
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'strposNoSetFirstParam' => [
                'code' => '<?php
                    function sayHello(string $format): void {
                        if (strpos("u", $format)) {}
                    }',
                'error_message' => 'InvalidLiteralArgument',
            ],
            'strposMultibyteLiteralFirstParam' => [
                'code' => '<?php
                    function sayHello(string $format): void {
                        if (strpos("здравствуй мир", $format)) {}
                    }',
                'error_message' => 'InvalidLiteralArgument',
            ],
            'curlInitIsResourceFailsIn8x' => [
                'code' => '<?php
                    $ch = curl_init();
                    if (!is_resource($ch)) {}',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'maxCallWithArray' => [
                'code' => '<?php
                    function foo(array $a) {
                        max($a);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'pregSplitNoEmpty' => [
                'code' => '<?php
                    /** @return non-empty-list */
                    function foo(string $s) {
                        return preg_split("/ /", $s, -1, PREG_SPLIT_NO_EMPTY);
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'maxWithMixed' => [
                'code' => '<?php
                    /** @var mixed $b */;
                    /** @var mixed $c */;
                    $a = max($b, $c);',
                'error_message' => 'MixedAssignment',
            ],
            'literalFalseArgument' => [
                'code' => '<?php
                    function takesAString(string $s): void{
                        echo $s;
                    }

                    takesAString(false);',
                'error_message' => 'InvalidArgument',
            ],
            'getClassWithoutArgsOutsideClass' => [
                'code' => '<?php

                    echo get_class();',
                'error_message' => 'TooFewArguments',
            ],
            'count_charsWithInvalidMode' => [
                'code' => '<?php
                    function scope(int $mode){
                        $a = count_chars("foo", $mode);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'argumentOfNoSignatureOfABuiltin' => [
                'code' => '<?php
                    /** @param 0|3|7 $mode */
                    function scope(int $mode): void {
                        count_chars("foo", $mode);
                    }',
                'error_message' => 'Argument 2 of count_chars expects 0|1|2|3|4, but possibly different type 0|3|7',
            ],
            'maxOfASingleValue' => [
                'code' => '<?php
                    echo max("a");',
                'error_message' => 'InvalidArgument',
            ],
            'getObjectVarsOfAStdClassIsAMixedCoercion' => [
                'code' => '<?php
                    /** @param array{i: int} $array */
                    function takesAnArray(array $array): void {
                        echo $array["i"];
                    }

                    $obj = new stdClass();

                    takesAnArray(get_object_vars($obj));',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'strReplaceWithFewerReplacementsThanSearches' => [
                'code' => '<?php
                    $subject = "Hello";
                    $search = ["a", "b", "c"];
                    $replace = ["x", "y"];
                    echo str_replace($search, $replace, $subject);',
                'error_message' => 'InvalidArgument',
            ],
            'strReplaceWithFewerReplacementsThanSearchesInNamedArguments' => [
                'code' => '<?php
                    echo str_replace(subject: "Hello", replace: ["x"], search: ["a", "b"]);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'strIreplaceWithFewerReplacementsThanSearches' => [
                'code' => '<?php
                    echo str_ireplace(["a", "b"], ["x"], "Hello");',
                'error_message' => 'InvalidArgument',
            ],
            'array_is_list_literal_array' => [
                'code' => '<?php
                    $list = [1 => 0, 0 => 1];
                    assert(array_is_list($list));',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayIsListOfALiteralArrayOutOfOrderWithAnOptionalKey' => [
                'code' => '<?php
                    $list = [1 => 0, 0 => 1];
                    if (rand(0, 1)) {
                        $list[2] = 2;
                    }
                    assert(array_is_list($list));',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'array_is_list_on_list_shape' => [
                'code' => '<?php
                    /** @param list{string, int} $arr */
                    function f(array $arr): void {
                        assert(array_is_list($arr));
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'array_is_list_keyed_array_with_string_keys' => [
                'code' => '<?php
                    /** @param array{a: string, b: int} $arr */
                    function f(array $arr): void {
                        assert(array_is_list($arr));
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'array_is_list_keyed_array_without_first_key' => [
                'code' => '<?php
                    /** @param array{1: string, 2: int} $arr */
                    function f(array $arr): void {
                        assert(array_is_list($arr));
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'array_is_list_keyed_array_with_required_key_after_gap' => [
                'code' => '<?php
                    /** @param array{0: string, 2: int} $arr */
                    function f(array $arr): void {
                        assert(array_is_list($arr));
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'keyed_array_asserted_as_list_of_other_values' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @psalm-assert list<int> $value
                     */
                    function assertIntList($value): void {}

                    /** @param array{0: string} $arr */
                    function f(array $arr): void {
                        assertIntList($arr);
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'passingObjectToStringableObjectParam' => [
                'code' => '<?php
                    /** @param stringable-object $o */
                    function acceptsStringableObject(object $o): void {}

                    acceptsStringableObject((object)[]);
                ',
                'error_message' => 'InvalidArgument',
            ],
            'passingNonStringableObjectToStringableObjectParam' => [
                'code' => '<?php
                    /** @param stringable-object $o */
                    function acceptsStringableObject(object $o): void {}

                    class C {}
                    acceptsStringableObject(new C);
                ',
                'error_message' => 'InvalidArgument',
            ],
            'passingStdClassToStringableObjectParam' => [
                'code' => '<?php
                    /** @param stringable-object $o */
                    function acceptsStringableObject(object $o): void {}

                    acceptsStringableObject(new stdClass);
                ',
                'error_message' => 'InvalidArgument',
            ],
            'shouldReturnNeverNotString' => [
                'code' => '<?php
                    /**
                     * @return string
                     */
                    function finalFunc() {
                        exit;
                    }

                    finalFunc();',
                'error_message' => 'InvalidReturnType',
            ],
            'shouldReturnNeverNotStringCaller' => [
                'code' => '<?php
                    /**
                     * @return string
                     */
                    function foo() {
                       finalFunc();
                    }

                    /**
                     * @return never
                     */
                    function finalFunc() {
                        exit;
                    }

                    foo();',
                'error_message' => 'InvalidReturnType',
            ],
            'shouldReturnNeverNotStringNoDocblockCaller' => [
                'code' => '<?php
                    /**
                     * @return string
                     */
                    function foo() {
                       finalFunc();
                    }

                    function finalFunc() {
                        exit;
                    }

                    foo();',
                'error_message' => 'InvalidReturnType',
            ],
            'shouldReturnNeverNotNativeString' => [
                'code' => '<?php
                    function finalFunc(): string {
                        exit;
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'shouldReturnNeverNotNativeStringFinalMethod' => [
                'code' => '<?php
                    final class A {
                        public function foo(): string {
                            exit;
                        }
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'shouldReturnNeverNotNativeStringClosure' => [
                'code' => '<?php
                    $f = function (): string {
                        exit;
                    };',
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'shouldReturnNeverNotNativeStringPrivateTraitMethod' => [
                'code' => '<?php
                    trait T {
                        private function foo(): string {
                            exit;
                        }
                    }

                    class A {
                        use T;
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'DontAcceptArrayWithShapesNotContained' => [
                'code' => '<?php

                    /** @param array{bar: 0|positive-int} $foo */
                    function takesArrayShapeWithZeroOrPositiveInt(array $foo): void
                    {
                    }

                    /** @var int $mayBeInt */
                    $mayBeInt = -1;

                    takesArrayShapeWithZeroOrPositiveInt(["bar" => $mayBeInt]);
                ',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'implicitToStringCastOfAnExtraEntryOfAnUnsealedShape' => [
                'code' => '<?php
                    final class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    /** @param array{id: int, ...<string, string>} $a */
                    function takesShape(array $a): void {}

                    takesShape(["id" => 1, "name" => new S()]);
                ',
                'error_message' => 'ImplicitToStringCast',
            ],
            'implicitToStringCastOfTheFallbackOfAnUnsealedShape' => [
                'code' => '<?php
                    final class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    /** @param array{id: int, ...<string, string>} $a */
                    function takesShape(array $a): void {}

                    /** @param array{id: int, ...<string, S>} $b */
                    function passesShape(array $b): void {
                        takesShape($b);
                    }
                ',
                'error_message' => 'ImplicitToStringCast',
            ],
            'implicitToStringCastOfAnExtraEntryOfAnUnsealedList' => [
                'code' => '<?php
                    final class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    /** @param list{int, ...<string>} $a */
                    function takesList(array $a): void {}

                    takesList([1, new S()]);
                ',
                'error_message' => 'ImplicitToStringCast',
            ],
            'parentTypeOfAnEntryDoesNotHideAnInvalidEntry' => [
                'code' => '<?php
                    class P {}
                    final class C extends P {}

                    /** @param array{a: int, b: C} $a */
                    function takesShape(array $a): void {}

                    function passesParent(P $p): void {
                        takesShape(["a" => "str", "b" => $p]);
                    }
                ',
                'error_message' => 'InvalidArgument',
            ],
            'parentTypeOfAnExtraEntryDoesNotHideAnInvalidEntry' => [
                'code' => '<?php
                    class P {}
                    final class C extends P {}

                    /** @param array{a: int, ...<string, C>} $a */
                    function takesShape(array $a): void {}

                    function passesParent(P $p): void {
                        takesShape(["a" => "str", "x" => $p]);
                    }
                ',
                'error_message' => 'InvalidArgument',
            ],
            'parentTypeAndInvalidTypeArgument' => [
                'code' => '<?php
                    final class Foo {}
                    function takesFoo(Foo $_f): void {}

                    function passes(object|int $o): void {
                        takesFoo($o);
                    }
                ',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'invalidTypeAndParentTypeArgument' => [
                'code' => '<?php
                    final class Foo {}
                    function takesFoo(Foo $_f): void {}

                    function passes(int|object $o): void {
                        takesFoo($o);
                    }
                ',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'parentScalarTypeAndInvalidTypeArgument' => [
                'code' => '<?php
                    /** @param non-empty-string $_s */
                    function takesNonEmptyString(string $_s): void {}

                    function passes(string|int $s): void {
                        takesNonEmptyString($s);
                    }
                ',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'curlHandleArgumentGivenObjectOrResource' => [
                'code' => '<?php
                    /** @param object|resource $h */
                    function g($h): void {
                        curl_getinfo($h, CURLINFO_HTTP_CODE);
                    }
                ',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:38'
                    . ' - Argument 1 of curl_getinfo expects CurlHandle, but possibly different type'
                    . ' object|resource provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'sealedShapeWithAMixedValueMissingARequiredKeyArgument' => [
                'code' => '<?php
                    /** @param array{a: int, b: int} $_a */
                    function takesShape(array $_a): void {}

                    /** @param array{a: mixed} $a */
                    function passes(array $a): void {
                        takesShape($a);
                    }
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'sealedShapeMissingARequiredKeyArgument' => [
                'code' => '<?php
                    /** @param array{a: non-empty-string, b: int} $_a */
                    function takesShape(array $_a): void {}

                    /** @param array{a: string} $a */
                    function passes(array $a): void {
                        takesShape($a);
                    }
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'sealedShapeWithAPossiblyUndefinedRequiredKeyArgument' => [
                'code' => '<?php
                    /** @param array{a: non-empty-string, b: int} $_a */
                    function takesShape(array $_a): void {}

                    /** @param array{a: string, b?: int} $a */
                    function passes(array $a): void {
                        takesShape($a);
                    }
                ',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'shapeMissingARequiredKeyAndInvalidTypeArgument' => [
                'code' => '<?php
                    /** @param array{a: non-empty-string, b: int} $_a */
                    function takesShape(array $_a): void {}

                    /** @param array{a: string}|int $a */
                    function passes(array|int $a): void {
                        takesShape($a);
                    }
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noMemberFitsArgument' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}
                    function takesFoo(Foo $_f): void {}

                    function passes(Bar|int $o): void {
                        takesFoo($o);
                    }
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'implementedInterfaceAndInvalidTypeArgument' => [
                'code' => '<?php
                    interface I {}
                    final class Foo implements I {}
                    function takesFoo(Foo $_f): void {}

                    function passes(I|int $o): void {
                        takesFoo($o);
                    }
                ',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unimplementedInterfaceAndInvalidTypeArgument' => [
                'code' => '<?php
                    interface I {}
                    final class Foo {}
                    function takesFoo(Foo $_f): void {}

                    function passes(I|int $o): void {
                        takesFoo($o);
                    }
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'possiblyInvalidEntryOfAList' => [
                'code' => '<?php
                    /** @param scalar|list<scalar> $value */
                    function takesValue(string|int|float|bool|array $value): void {}

                    /** @param list{0: list{0: string, ...<string>}|string, 1?: string, ...<string>}|string $v */
                    function passesValue(array|string $v): void {
                        takesValue($v);
                    }
                ',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'extraKeyOutsideTheFallbackKeyType' => [
                'code' => '<?php
                    /** @param array{a: int, ...<non-empty-string, int>} $a */
                    function takesShape(array $a): void {}

                    takesShape(["a" => 1, "" => 2]);
                ',
                'error_message' => 'InvalidArgument',
            ],
            'extraEntryOfASealedShape' => [
                'code' => '<?php
                    /** @param array{id: int} $a */
                    function takesShape(array $a): void {}

                    takesShape(["id" => 1, "name" => "a"]);
                ',
                'error_message' => 'InvalidArgument',
            ],
            'strtolowerOfALowercaseString' => [
                'code' => '<?php
                    echo strtolower("abc");',
                'error_message' => 'The call to strtolower is unnecessary',
            ],
            'is_a_withAStringAndNoThirdArg' => [
                'code' => '<?php
                    is_a("Foo", Exception::class);
                ',
                'error_message' => 'RedundantFunctionCall',
                'error_levels' => ['DeprecatedFunction'],
            ],
            'is_a_withAStringAndFalseThirdArg' => [
                'code' => '<?php
                    is_a("Foo", Exception::class, false);
                ',
                'error_message' => 'RedundantFunctionCall',
                'error_levels' => ['DeprecatedFunction'],
            ],
            'is_a_withNamedArgumentsInAnotherOrder' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {}
                    function isFoo(string $name): bool {
                        return is_a(allow_string: false, class: Foo::class, object_or_class: $name);
                    }
                    PHP,
                'error_message' => 'RedundantFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:12 - Call to is_a always return false',
                'error_levels' => ['DeprecatedFunction'],
                'php_version' => '8.0',
            ],
            'is_a_withAUnionOfStringsAndNoThirdArg' => [
                'code' => '<?php
                    is_a(rand(0, 1) ? "Foo" : "Bar", Exception::class);
                ',
                'error_message' => 'RedundantFunctionCall',
                'error_levels' => ['DeprecatedFunction'],
            ],
            'is_a_withAUnionOfStringsAndFalseThirdArg' => [
                'code' => '<?php
                    is_a(rand(0, 1) ? "Foo" : "Bar", Exception::class, false);
                ',
                'error_message' => 'RedundantFunctionCall',
                'error_levels' => ['DeprecatedFunction'],
            ],
            'is_a_withAClassStringAndNoThirdArg' => [
                'code' => '<?php
                    is_a(InvalidArgumentException::class, Exception::class);
                ',
                'error_message' => 'RedundantFunctionCall',
                'error_levels' => ['DeprecatedFunction'],
            ],
            'is_a_withAClassStringAndFalseThirdArg' => [
                'code' => '<?php
                    is_a(InvalidArgumentException::class, Exception::class, false);
                ',
                'error_message' => 'RedundantFunctionCall',
                'error_levels' => ['DeprecatedFunction'],
            ],
            'is_a_withAUnionOfClassStringsAndNoThirdArg' => [
                'code' => '<?php
                    is_a(rand(0, 1) ? InvalidArgumentException::class : RuntimeException::class, Exception::class);
                ',
                'error_message' => 'RedundantFunctionCall',
                'error_levels' => ['DeprecatedFunction'],
            ],
            'is_a_withAUnionOfClassStringsAndFalseThirdArg' => [
                'code' => '<?php
                    is_a(rand(0, 1) ? InvalidArgumentException::class : RuntimeException::class, Exception::class, false);
                ',
                'error_message' => 'RedundantFunctionCall',
                'error_levels' => ['DeprecatedFunction'],
            ],
            'incorrectCallableParamDefault' => [
                'code' => '<?php
                    function foo(callable $_a = "strlen"): void {}
                ',
                'error_message' => 'InvalidParamDefault',
            ],
            'disallowStrposIntSecondParam' => [
                'code' => '<?php
                    function hasZeroByteOffset(string $s) : bool {
                        return strpos($s, 0) !== false;
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'disallowNeverTypeForParam' => [
                'code' => '<?php
                    function foo(never $_): void
                    {
                        return;
                    }
                    ',
                'error_message' => 'ParadoxicalCondition',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'functionExistsOfANumericString' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param numeric-string $function */
                    function check(string $function): bool {
                        if (function_exists($function)) {
                            return true;
                        }

                        return false;
                    }
                    PHP,
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'extractInABranchThatReturnsDoesNotDefineVariablesAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function f(bool $flag, array $vars): string {
                        if ($flag) {
                            extract($vars);

                            return 'extracted';
                        }

                        return isset($title) ? (string) $title : 'none';
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'extractInABranchThatContinuesDoesNotDefineVariablesLaterInTheIteration' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function f(array $vars): void {
                        foreach ([1, 2] as $i) {
                            if ($i === 1) {
                                extract($vars);
                                continue;
                            }

                            echo $title;
                        }
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
                'error_levels' => ['MixedArgument'],
                'php_version' => '8.3',
            ],
            'extractInABranchThatBreaksDoesNotDefineVariablesLaterInTheIteration' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function f(array $vars, int $i): void {
                        while (true) {
                            if ($i) {
                                extract($vars);
                                break;
                            }

                            echo $title;
                        }
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
                'error_levels' => ['MixedArgument'],
                'php_version' => '8.3',
            ],
            'extractInASwitchCaseThatContinuesDoesNotDefineVariablesAfterTheSwitch' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string> $vars */
                    function f(array $vars, int $i): void {
                        foreach ([1, 2] as $_) {
                            switch ($i) {
                                case 1:
                                    extract($vars);
                                    continue 2;
                                case 2:
                                    break;
                            }

                            echo $title;
                        }
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
                'error_levels' => ['MixedArgument'],
                'php_version' => '8.3',
            ],
            'extractVarCheckInvalid' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    $foo = "123hello";
                    $a = [$foo => 15];
                    extract($a);
                    takesInt($foo);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'extractForgetsTheOffsetsOfAVariableItOverwrites' => [
                'code' => '<?php
                    /** @param array{a?: int} $arr */
                    function f(array $arr): int {
                        $x = $arr;
                        if (!isset($x["a"])) {
                            return 0;
                        }
                        extract(["x" => []]);
                        return $x["a"];
                    }',
                'error_message' => 'EmptyArrayAccess',
            ],
            'unserializeWithInvalidMaxDepthType' => [
                'code' => '<?php
                    unserialize("", ["max_depth" => "foo"]);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'languageConstructUnsetCalledAsAQualifiedFunction' => [
                'code' => '<?php
                    $what = 5;
                    \unset($what);',
                'error_message' => 'UndefinedFunction',
            ],
            'languageConstructIssetCalledAsAQualifiedFunction' => [
                'code' => '<?php
                    $what = 5;
                    if (\isset($what)) {
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'languageConstructEmptyCalledAsAQualifiedFunction' => [
                'code' => '<?php
                    if (\empty("")) {
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'languageConstructPrintCalledAsAQualifiedFunction' => [
                'code' => '<?php
                    \print("word");',
                'error_message' => 'UndefinedFunction',
            ],
            'languageConstructEvalCalledAsAQualifiedFunction' => [
                'code' => '<?php
                    \eval("return 1;");',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:21',
            ],
            'undefinedFunctionInTheNameOfAVariableAfterExtract' => [
                'code' => '<?php
                    /** @param array<string, mixed> $vars */
                    function f(array $vars): mixed {
                        extract($vars);
                        return ${undefinedFunction()};
                    }',
                'error_message' => 'UndefinedFunction',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'possiblyUndefinedNameOfAnUnsetVariable' => [
                'code' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $name = "x";
                        }
                        unset($$name);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'languageConstructsCalledWithoutALeadingBackslashAreNotUndefinedFunctions' => [
                'code' => '<?php
                    $what = 5;
                    unset($what);
                    print("word");
                    $other = [];
                    if (isset($other["a"]) || empty($other)) {
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'pregReplaceCallbackWithoutUnmatchedAsNullFlag' => [
                'code' => '<?php
                    preg_replace_callback(
                        "#^([a-z]+)$|^([0-9]+)$#",
                        fn ($m) => null === $m[1] ? "1" : "a",
                        "1234567890",
                        1,
                        $count,
                        0,
                    );',
                'error_message' => 'TypeDoesNotContainNull',
            ],
            'pregReplaceCallbackWithUnmatchedAsNullFlagMayGiveNull' => [
                'code' => '<?php
                    preg_replace_callback(
                        "#^([a-z]+)$|^([0-9]+)$#",
                        fn ($m) => strtoupper($m[1]),
                        "1234567890",
                        1,
                        $count,
                        PREG_UNMATCHED_AS_NULL,
                    );',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => ['PossiblyUndefinedIntArrayOffset'],
            ],
            'strReplaceWithAnArrayItem' => [
                'code' => '<?php
                    function replaceItems(string $text): string {
                        return str_replace(["a"], [["b"]], $text);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'strReplaceWithABoolItem' => [
                'code' => '<?php
                    function replaceItems(bool $b, string $text): string {
                        return str_replace(["a"], [$b], $text);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'strReplaceWithANullItem' => [
                'code' => '<?php
                    function replaceItems(?string $a, string $text): string {
                        return str_replace(["a"], [$a], $text);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'pregReplaceCallbackReturningNull' => [
                'code' => '<?php
                    function replace(string $text): ?string {
                        return preg_replace_callback("/a+/", static fn(array $m): ?string => $m[0] === "a" ? null : "b", $text);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'pregReplaceCallbackWithoutReturn' => [
                'code' => '<?php
                    function replace(string $text): ?string {
                        return preg_replace_callback("/a+/", static function (array $m): void {
                            strtoupper($m[0]);
                        }, $text);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'pregReplaceCallbackReturningAnArray' => [
                'code' => '<?php
                    function matches(string $text): ?string {
                        return preg_replace_callback("/a+/", static fn(array $match): array => $match, $text);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'arrayIsListOfAShapeWithARequiredKeyAfterAGapInItsListKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{0?: string, 2: int} $a */
                    function f(array $a): void {
                        if (array_is_list($a)) {}
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:9 - Type array{0?: string, 2: int} for $a is never list',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayIsListOfAShapeWithARequiredStringKey' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array{a: string} $a */
                    function f(array $a): void {
                        if (array_is_list($a)) {}
                    }
                    PHP,
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'streamGetMetaDataUriIsNotAlwaysSet' => [
                'code' => <<<'PHP'
                    <?php
                    $stream = popen('echo x', 'r');
                    if ($stream === false) {
                        exit;
                    }
                    $uri = stream_get_meta_data($stream)['uri'];
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'streamGetMetaDataTimedOutIsNotAlwaysSet' => [
                'code' => <<<'PHP'
                    <?php
                    $stream = fopen('data:,hi', 'r');
                    if ($stream === false) {
                        exit;
                    }
                    $timed_out = stream_get_meta_data($stream)['timed_out'];
                    PHP,
                'error_message' => 'PossiblyUndefinedArrayOffset',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'socketGetStatusDoesNotTakeASocket' => [
                'code' => '<?php
                    function status(Socket $socket): void {
                        socket_get_status($socket);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:43 - Argument 1 of socket_get_status expects resource, but Socket provided',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'redundantAssertInAnotherCaseIsReportedForTheAssertionOnly' => [
                'code' => '<?php
                    function f(int $i): int {
                        Assert(is_int($i));
                        return $i;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
                'error_levels' => ['WrongCaseFunction'],
            ],
            'streamGetMetaDataUnknownKey' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param resource $stream */
                    function f($stream): void {
                        $uri = stream_get_meta_data($stream)['uir'];
                    }
                    PHP,
                'error_message' => 'InvalidArrayOffset',
            ],
        ];
    }

    public function testAdditionalFieldsOfANestedShapeInAnExtraEntryAreNamedByTheirPath(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array{id: int, ...<string, array{name: string}>} $a */
                function takesShape(array $a): void {}

                takesShape(["id" => 1, "child" => ["name" => 1, "age" => 2]]);',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Argument 1 of takesShape expects array{id: int, ...<string, array{name: string}>},'
                    . ' but array{child: array{age: 2, name: 1}, id: 1} provided'
                    . "\n  offset ['child']['name'] expects string, 1 provided"
                    . "\n  extra key ['child']['age']",
            ],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    public function testArgumentsAfterAnInvalidPassByReferenceAreStillChecked(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                function f(int &$a, int $b, string $c): void {}

                /**
                 * @template T
                 * @param list<T> $list
                 * @param T $item
                 * @param-out list<T> $list
                 */
                function append(array &$list, $item, int $times): void {}

                f(1);
                f(1, "x", "y");
                append([], 1);

                function increment(int &...$numbers): void {}

                increment(1, "x");
                array_walk([1], static function (string $value): void {});',
        );

        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                '12: InvalidPassByReference - Parameter 1 of f expects a variable',
                '12: TooFewArguments - Too few arguments for f - expecting b to be passed',
                '12: TooFewArguments - Too few arguments for f - expecting c to be passed',
                '13: InvalidPassByReference - Parameter 1 of f expects a variable',
                '13: InvalidScalarArgument - Argument 2 of f expects int, but \'x\' provided',
                '14: InvalidPassByReference - Parameter 1 of append expects a variable',
                '14: TooFewArguments - Too few arguments for append - expecting times to be passed',
                '18: InvalidPassByReference - Parameter 1 of increment expects a variable',
                '18: InvalidPassByReference - Parameter 2 of increment expects a variable',
                '19: InvalidPassByReference - Parameter 1 of array_walk expects a variable',
                '19: InvalidScalarArgument - Parameter 1 of closure passed to function array_walk expects string, but 1 provided',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->line_from . ': ' . $issue->type . ' - ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testFilterInputArrayThatAlwaysThrowsIsNullWithoutInput(): void
    {
        $this->testConfig->globals = ['$_GET' => 'array{a: "x"}'];
        $this->project_analyzer->setPhpVersion('8.5', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                $input = filter_input_array(INPUT_GET, [
                    "a" => ["filter" => FILTER_VALIDATE_INT, "flags" => FILTER_THROW_ON_FAILURE],
                ]);',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        self::assertSame('null', $context->vars_in_scope['$input']->getId());
    }

    public function testArrayArgumentWhoseAnalysisStopsIsNotCounted(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                function replace(string $name): string {
                    return str_replace(["a", "b", "c"], [$name, Missing::camel($name), "d"], $name);
                }
                function replaceSpread(string $name): string {
                    return str_replace(["a", "b"], ["d", ...Missing::all()], $name);
                }
                function replaceKeys(string $name): string {
                    return str_replace(["a", "b"], [Missing::key() => "c", "z" => "d"], $name);
                }
                function combine(): array {
                    return array_combine(["a", "b"], [1, Missing::go()]);
                }
                function thrown(string $name): void {
                    throw new Exception(str_replace(["a", "b"], ["c", Missing::camel($name)], $name));
                }
                function analyzed(string $name): string {
                    echo str_replace(["a", "b"], ["c"], $name);
                    return Missing::camel($name);
                }
                /** @param non-empty-list<string> $list */
                function siblingOfAStoppedItem(string $name, array $list): array {
                    return [
                        Missing::camel($name),
                        strtoupper(array_shift($list)),
                        str_replace(["a", "b"], ["c"], $name),
                    ];
                }
                function replaceAfterAStoppedItem(string $name): array {
                    return [
                        str_replace(["a", "b"], ["c", Missing::camel($name)], $name),
                        str_replace(["a", "b"], ["c", Missing::camel($name)], $name),
                    ];
                }
                function combineAfterAStoppedItem(): array {
                    return [
                        Missing::go(),
                        array_combine(["a", "b"], [1, Missing::go()]),
                    ];
                }
                function eitherFunction(string $name): void {
                    $function = rand(0, 1) ? "str_replace" : "str_ireplace";
                    $function(["a", "b"], ["c", Missing::camel($name)], $name);
                }
            ',
        );
        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): string => "$issue->type $issue->line_from",
            array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type !== 'UnanalyzedCode',
            ),
        );

        $this->assertSame(
            [
                'UndefinedClass 3',
                'UndefinedClass 6',
                'UndefinedClass 9',
                'UndefinedClass 12',
                'UndefinedClass 15',
                'InvalidArgument 18',
                'UndefinedClass 19',
                'UndefinedClass 24',
                'InvalidArgument 26',
                'UndefinedClass 31',
                'UndefinedClass 32',
                'UndefinedClass 37',
                'UndefinedClass 38',
                'UndefinedClass 43',
            ],
            array_values($issues),
        );
    }

    public function testCurlGetinfoReportsFalseExceptForTheEffectiveUrl(): void
    {
        $this->testConfig->throw_exception = false;
        $this->testConfig->ignore_internal_falsable_issues = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                function effectiveUrl(CurlHandle $handle): string {
                    return curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
                }

                function contentType(CurlHandle $handle): string {
                    return curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
                }

                function requestHeaders(CurlHandle $handle): string {
                    return curl_getinfo($handle, CURLINFO_HEADER_OUT);
                }

                function urlOrContentType(CurlHandle $handle, bool $url): string {
                    return curl_getinfo($handle, $url ? CURLINFO_EFFECTIVE_URL : CURLINFO_CONTENT_TYPE);
                }

                function urlOrStatus(CurlHandle $handle, bool $url): string|int {
                    return curl_getinfo($handle, $url ? CURLINFO_EFFECTIVE_URL : CURLINFO_HTTP_CODE);
                }',
        );

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                '7: FalsableReturnStatement',
                '6: InvalidFalsableReturnType',
                '11: FalsableReturnStatement',
                '10: InvalidFalsableReturnType',
                '15: FalsableReturnStatement',
                '14: InvalidFalsableReturnType',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->line_from . ': ' . $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testParseUrlFollowsTheConfigOfEachAnalysis(): void
    {
        foreach ([true, false] as $ignored) {
            $this->testConfig->ignore_internal_falsable_issues = $ignored;
            $this->testConfig->ignore_internal_nullable_issues = $ignored;
            $file_path = self::$src_dir_path . 'somefile' . (int) $ignored . '.php';
            $this->addFile(
                $file_path,
                '<?php
                    $host = parse_url("https://psalm.dev/r/1", PHP_URL_HOST);
                    $parts = parse_url("https://psalm.dev/r/1");',
            );

            $context = new Context();
            $this->analyzeFile($file_path, $context);

            self::assertSame($ignored, $context->vars_in_scope['$host']->ignore_falsable_issues);
            self::assertSame($ignored, $context->vars_in_scope['$host']->ignore_nullable_issues);
            self::assertSame($ignored, $context->vars_in_scope['$parts']->ignore_falsable_issues);
        }
    }

    public function testTriggerErrorDefault(): void
    {
        $config = Config::getInstance();
        $config->trigger_error_exits = 'default';

        // E_USER_ERROR is deprecated, but still exits
        $config->setCustomErrorLevel('DeprecatedFunction', Config::REPORT_SUPPRESS);

        $this->addFile(
            'somefile.php',
            '<?php
                /** @return true */
                function returnsTrue(): bool {
                    return trigger_error("", E_USER_NOTICE);
                }
                /** @return never */
                function returnsNever(): void {
                    trigger_error("", E_USER_ERROR);
                }
                /**
                 * @psalm-suppress ArgumentTypeCoercion
                 * @return mixed
                 */
                function returnsNeverOrBool(int $i) {
                    return trigger_error("", $i);
                }',
        );

        //will only pass if no exception is thrown
        $this->assertTrue(true);

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testTriggerErrorAlways(): void
    {
        $config = Config::getInstance();
        $config->trigger_error_exits = 'always';

        // E_USER_ERROR is deprecated, but still exits
        $config->setCustomErrorLevel('DeprecatedFunction', Config::REPORT_SUPPRESS);

        $this->addFile(
            'somefile.php',
            '<?php
                /** @return never */
                function returnsNever1(): void {
                    trigger_error("", E_USER_NOTICE);
                }
                /** @return never */
                function returnsNever2(): void {
                    trigger_error("", E_USER_ERROR);
                }',
        );

        //will only pass if no exception is thrown
        $this->assertTrue(true);

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testTriggerErrorNever(): void
    {
        $config = Config::getInstance();
        $config->trigger_error_exits = 'never';

        // E_USER_ERROR is deprecated, but still exits
        $config->setCustomErrorLevel('DeprecatedFunction', Config::REPORT_SUPPRESS);

        $this->addFile(
            'somefile.php',
            '<?php
                /** @return true */
                function returnsTrue1(): bool {
                    return trigger_error("", E_USER_NOTICE);
                }
                /** @return true */
                function returnsTrue2(): bool {
                    return trigger_error("", E_USER_ERROR);
                }',
        );

        //will only pass if no exception is thrown
        $this->assertTrue(true);

        $this->analyzeFile('somefile.php', new Context());
    }
}
