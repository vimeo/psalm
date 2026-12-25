<?php

declare(strict_types=1);

namespace Psalm\Tests\Taint;

use Override;

/**
 * The types the stub of stubs/libraries for webmozart/assert gives the values its assertions return
 */
final class WebmozartAssertLibraryStubTypesTest extends LibraryStubsTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    protected static function getLibraries(): string
    {
        return '<?php
            namespace Webmozart\Assert {
                class InvalidArgumentException extends \InvalidArgumentException {}
                trait Mixin {}
                class Assert {
                    use Mixin;
                }
            }';
    }

    /**
     * @return non-empty-list<string>
     * @psalm-pure
     */
    #[Override]
    protected static function getReportedIssueTypePrefixes(): array
    {
        return ['Invalid', 'PossiblyInvalidArgument', 'Redundant'];
    }

    /**
     * @return array<string, array{string, list<string>}>
     * @psalm-pure
     */
    #[Override]
    public static function providerTaints(): array
    {
        return [
            'allAssertionsReturnTheListOrArrayTheyAreGiven' => [
                '<?php
                    use Webmozart\Assert\Assert;

                    /**
                     * @param list<int|null> $l
                     * @return list<int>
                     */
                    function f(array $l): array {
                        return Assert::allNotNull($l);
                    }

                    /**
                     * @param list<mixed> $l
                     * @return list<stdClass>
                     */
                    function g(array $l): array {
                        return Assert::allIsInstanceOf($l, stdClass::class);
                    }

                    /** @param array<string, mixed> $a */
                    function h(array $a): int {
                        return count(Assert::allString($a));
                    }

                    /** @param array<string, mixed> $a */
                    function i(array $a): array {
                        return Assert::allIsArray($a);
                    }',
                [],
            ],
            'allAssertionsOfOtherParametersReturnTheListOrArrayTheyAreGiven' => [
                '<?php
                    use Webmozart\Assert\Assert;

                    /**
                     * @param list<mixed> $l
                     * @return list<array>
                     */
                    function f(array $l): array {
                        return Assert::allKeyExists($l, "k");
                    }

                    /** @param array<string, mixed> $a */
                    function g(array $a): int {
                        return count(Assert::allUniqueValues($a));
                    }

                    /**
                     * @param list<mixed> $l
                     * @return list<string|object>
                     */
                    function h(array $l): array {
                        return Assert::allPropertyExists($l, "p");
                    }

                    /**
                     * @param list<mixed> $l
                     * @return list<Closure|callable-string>
                     */
                    function i(array $l): array {
                        return Assert::allIsStatic($l);
                    }

                    /**
                     * @param list<mixed> $l
                     * @return list<array|null>
                     */
                    function j(array $l): array {
                        return Assert::allNullOrKeyNotExists($l, "k");
                    }

                    /**
                     * @param iterable<mixed> $i
                     * @return iterable<array>
                     */
                    function k(iterable $i): iterable {
                        return Assert::allKeyExists($i, "k");
                    }',
                [],
            ],
            'allAssertionsReturnAnIterableForAnIterable' => [
                '<?php
                    use Webmozart\Assert\Assert;

                    /**
                     * @param iterable<int|null> $i
                     * @return iterable<int>
                     */
                    function f(iterable $i): iterable {
                        return Assert::allNotNull($i);
                    }

                    /** @param Traversable<int|null> $i */
                    function g(Traversable $i): int {
                        return count(Assert::allNotNull($i));
                    }',
                [
                    'PossiblyInvalidArgument on line 14',
                ],
            ],
            'allNullOrIsNonEmptyMapAssertsTheNonEmptyArraysItChecks' => [
                '<?php
                    use Webmozart\Assert\Assert;

                    /** @param list<array<string, int>|null> $v */
                    function f(array $v): void {
                        Assert::allNullOrIsNonEmptyMap($v);
                    }

                    /** @param list<non-empty-array<string, int>|null> $v */
                    function g(array $v): void {
                        Assert::allNullOrIsNonEmptyMap($v);
                    }',
                [
                    'RedundantConditionGivenDocblockType on line 11',
                ],
            ],
            'emptyAssertionsReturnTheValuesEmptyIsTrueFor' => [
                '<?php
                    use Webmozart\Assert\Assert;

                    function f(mixed $v): object {
                        return Assert::isEmpty($v);
                    }

                    /**
                     * @param list<mixed> $l
                     * @return list<object>
                     */
                    function g(array $l): array {
                        return Assert::allIsEmpty($l);
                    }

                    /**
                     * @param list<mixed> $l
                     * @return list<object>
                     */
                    function h(array $l): array {
                        return Assert::allNullOrIsEmpty($l);
                    }',
                [
                    'InvalidReturnStatement on line 13',
                    'InvalidReturnStatement on line 21',
                    'InvalidReturnStatement on line 5',
                    'InvalidReturnType on line 10',
                    'InvalidReturnType on line 18',
                    'InvalidReturnType on line 4',
                ],
            ],
        ];
    }
}
