<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class Php82Test extends TestCase
{
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'iterableListConditional' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param iterable<mixed, mixed> $i
                     * @return ($i is list ? 'list' : 'iter')
                     */
                    function describe(iterable $i) {
                        return is_array($i) && array_is_list($i) ? 'list' : 'iter';
                    }

                    /**
                     * @return iterable<mixed, mixed>
                     */
                    function getIterable(): iterable {
                       return new ArrayObject(['x' => 23]);
                    }

                    $value = describe(getIterable()); // Should be 'list' | 'iter'

                    echo $value === 'iter'
                        ? 'Iterable!'
                        : 'List!';
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'anyIterableConvert' => [
                'code' => '<?php
                    function castToArray(iterable $arr): array {
                        return iterator_to_array($arr, false);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'iterator_to_arrayMixedKey' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     * @param iterable<TKey, TValue> $iterable
                     * @return array<TKey, TValue>
                     */
                    function toArray(iterable $iterable): array
                    {
                        return iterator_to_array($iterable);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'iteratorToArrayOfTemplatedArray' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @template V
                     * @param array<K, V> $a
                     * @return array<K, V>
                     */
                    function f(array $a): array {
                        return iterator_to_array($a);
                    }

                    /**
                     * @template T of array<string, int>
                     * @param T $a
                     * @return T
                     */
                    function g(array $a): array {
                        return iterator_to_array($a);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'iteratorToArrayOfArray' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = $GLOBALS["a"];
                    /** @var non-empty-array<string, int> */
                    $b = $GLOBALS["b"];
                    /** @var list<int> */
                    $c = $GLOBALS["c"];
                    /** @var array{foo: int, bar?: string} */
                    $d = $GLOBALS["d"];
                    /** @var bool */
                    $keys = $GLOBALS["keys"];

                    $r = iterator_to_array($a);
                    $t = iterator_to_array($a, true);
                    $l = iterator_to_array($a, false);
                    $u = iterator_to_array($a, $keys);
                    $n = iterator_to_array($b, false);
                    $c2 = iterator_to_array($c);
                    $s = iterator_to_array($d);
                    $v = iterator_to_array($d, false);
                    $e = iterator_to_array([]);
                    $f = iterator_to_array([], false);',
                'assertions' => [
                    '$r===' => 'array<string, int>',
                    '$t===' => 'array<string, int>',
                    '$l===' => 'list<int>',
                    '$u===' => 'array<array-key, int>',
                    '$n===' => 'non-empty-list<int>',
                    '$c2===' => 'list<int>',
                    '$s===' => 'array{bar?: string, foo: int}',
                    '$v===' => 'non-empty-list<int|string>',
                    '$e===' => 'array<never, never>',
                    '$f===' => 'array<never, never>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'iteratorToArrayOfArrayOrTraversable' => [
                'code' => '<?php
                    /** @var array<int, string>|ArrayIterator<string, float> */
                    $a = $GLOBALS["a"];
                    /** @var array{a: int}|Traversable<string, float> */
                    $b = $GLOBALS["b"];

                    $r = iterator_to_array($a);
                    $l = iterator_to_array($a, false);
                    $rb = iterator_to_array($b);
                    $lb = iterator_to_array($b, false);',
                'assertions' => [
                    '$r===' => 'array<int|string, float|string>',
                    '$l===' => 'list<float|string>',
                    '$rb===' => 'array<string, float|int>',
                    '$lb===' => 'list<float|int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'iteratorToArrayOfTwoArrayTemplates' => [
                'code' => '<?php
                    /**
                     * @template A of array<string, int>
                     * @template B of non-empty-array<string, float>
                     * @param A|B $a
                     */
                    function h(array $a): void {
                        $r = iterator_to_array($a, false);
                        /** @psalm-check-type-exact $r = list<float|int> */
                        $_ = $r;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'iteratorToArrayUnpackedArg' => [
                'code' => '<?php
                    /** @var non-empty-list<array<string, int>> */
                    $arrays = $GLOBALS["arrays"];
                    $r = iterator_to_array(...$arrays);',
                'assertions' => [
                    '$r===' => 'array<array-key, mixed>',
                ],
                'ignored_issues' => ['InvalidArgument'],
                'php_version' => '8.2',
            ],
        ];
    }
}
