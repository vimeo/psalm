<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class MissingStrictParameterTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'strictPassedByPosition' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): void {
                        in_array($n, $h, true);
                        array_search($n, $h, true);
                        array_keys($h, $n, true);
                    }',
            ],
            'looseComparisonRequestedExplicitly' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(int $n, array $h): void {
                        in_array($n, $h, false);
                        array_search($n, $h, false);
                        array_keys($h, $n, false);
                    }',
            ],
            'strictPassedByName' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): void {
                        in_array(haystack: $h, needle: $n, strict: true);
                        array_search($n, $h, strict: false);
                        array_keys($h, filter_value: $n, strict: true);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'strictPassedByNameFirst' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        return in_array(strict: true, haystack: $h, needle: $n);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayKeysWithoutSearchValue' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(array $h): void {
                        array_keys($h);
                    }',
            ],
            'unpackedArgumentsMayHoldStrict' => [
                'code' => '<?php
                    /** @param array{string, list<string>, bool} $args */
                    function f(array $args): void {
                        in_array(...$args);
                    }
                    /** @param array{list<string>, bool} $rest */
                    function g(string $n, array $rest): void {
                        in_array($n, ...$rest);
                    }',
            ],
            'unpackedListOfUnknownLength' => [
                'code' => '<?php
                    /** @param non-empty-list<mixed> $args */
                    function f(array $args): void {
                        in_array(...$args);
                        call_user_func_array("in_array", $args);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'callUserFuncArrayWithStrict' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        return call_user_func_array("in_array", [$n, $h, true]);
                    }',
            ],
            'callUserFuncArrayWithStrictUnderAnotherKeyBeforePhp8' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        return call_user_func_array("in_array", ["needle" => $n, "haystack" => $h, "flag" => true]);
                    }',
            ],
            'callUserFuncArrayOfAShapeWithStrictUnderAnotherKeyBeforePhp8' => [
                'code' => '<?php
                    /** @param array{needle: string, haystack: list<string>, flag: bool} $args */
                    function f(array $args): bool {
                        return call_user_func_array("in_array", $args);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'callUserFuncArrayWithStrictByName' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        return call_user_func_array("in_array", ["haystack" => $h, "needle" => $n, "strict" => true]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureOfInArrayCalledWithStrict' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        $search = in_array(...);
                        return $search($n, $h, true);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackedLiteralArrayWithStrict' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        return in_array(...[$n, $h, true]);
                    }',
            ],
            'firstClassCallable' => [
                'code' => '<?php
                    $f = in_array(...);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'namespacedFunctionWithTheSameName' => [
                'code' => '<?php
                    namespace Foo;

                    /** @param list<string> $h */
                    function in_array(string $n, array $h): bool {
                        return \in_array($n, $h, true);
                    }

                    in_array("a", ["a"]);',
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
            'inArrayWithoutStrict' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        return in_array($n, $h);
                    }',
                'error_message' => 'MissingStrictParameter - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - in_array() is called without $strict',
            ],
            'arraySearchWithoutStrict' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): int|false {
                        return array_search($n, $h);
                    }',
                'error_message' => 'MissingStrictParameter',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayKeysWithSearchValueWithoutStrict' => [
                'code' => '<?php
                    /**
                     * @param list<string> $h
                     * @return list<int>
                     */
                    function f(string $n, array $h): array {
                        return array_keys($h, $n);
                    }',
                'error_message' => 'MissingStrictParameter',
            ],
            'arrayKeysWithNamedSearchValueWithoutStrict' => [
                'code' => '<?php
                    /**
                     * @param list<string> $h
                     * @return list<int>
                     */
                    function f(string $n, array $h): array {
                        return array_keys($h, filter_value: $n);
                    }',
                'error_message' => 'MissingStrictParameter',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedLiteralArrayWithoutStrict' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        return in_array(...[$n, $h]);
                    }',
                'error_message' => 'MissingStrictParameter',
            ],
            'callUserFuncWithoutStrict' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        return call_user_func("in_array", $n, $h);
                    }',
                'error_message' => 'MissingStrictParameter',
            ],
            'callUserFuncArrayWithoutStrict' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        return call_user_func_array("in_array", [$n, $h]);
                    }',
                'error_message' => 'MissingStrictParameter',
            ],
            'callUserFuncArrayWithoutStrictUnderOtherKeysBeforePhp8' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        return call_user_func_array("in_array", ["a" => $n, "b" => $h]);
                    }',
                'error_message' => 'MissingStrictParameter',
            ],
            'callUserFuncArrayOfASealedListWithoutStrict' => [
                'code' => '<?php
                    /** @param list{string, list<string>} $args */
                    function f(array $args): bool {
                        return call_user_func_array("in_array", $args);
                    }',
                'error_message' => 'MissingStrictParameter',
            ],
            'closureOfInArrayCalledWithoutStrict' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        $search = in_array(...);
                        return $search($n, $h);
                    }',
                'error_message' => 'MissingStrictParameter',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'namedArgumentsWithoutStrict' => [
                'code' => '<?php
                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        return in_array(haystack: $h, needle: $n);
                    }',
                'error_message' => 'MissingStrictParameter',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'globalFunctionCalledFromANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    /** @param list<string> $h */
                    function f(string $n, array $h): bool {
                        return in_array($n, $h);
                    }',
                'error_message' => 'MissingStrictParameter',
            ],
        ];
    }
}
