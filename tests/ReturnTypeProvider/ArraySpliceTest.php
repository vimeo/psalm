<?php

declare(strict_types=1);

namespace Psalm\Tests\ReturnTypeProvider;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class ArraySpliceTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        yield 'removedElementOfAShapeWithIntAndStringKeysIsUnderZero' => [
            'code' => '<?php
                /** @param array{5: string, name: string} $row */
                function f(array $row): string {
                    $removed = array_splice($row, 0, 1);
                    return $removed[0] ?? "none";
                }',
        ];
        yield 'intKeysOfTheRemovedElementsAreRenumberedNextToStringKeys' => [
            'code' => '<?php
                /** @var array{5: int, name: int} $shape */
                $shape = [5 => 1, "name" => 2];
                /** @var array<int<5, 9>|"name", int> $range */
                $range = [];
                /** @var array<negative-int|string, int> $negative */
                $negative = [];
                /** @var non-empty-array<int|string, int> $nonEmpty */
                $nonEmpty = [1];

                $a = array_splice($shape, 0, 1);
                $b = array_splice($range, 0, 1);
                $c = array_splice($negative, 0, 1);
                $d = array_splice($nonEmpty, 5);',
            'assertions' => [
                '$a===' => 'array<\'name\'|int<0, max>, int>',
                '$b===' => 'array<\'name\'|int<0, max>, int>',
                '$c===' => 'array<int<0, max>|string, int>',
                '$d===' => 'array<int<0, max>|string, int>',
            ],
        ];
        yield 'theOnlyIntKeyOfTheRemovedElementsStaysZero' => [
            'code' => '<?php
                /** @var array{0: int, name: int} $shape */
                $shape = [1, "name" => 2];
                $a = array_splice($shape, 0, 1);',
            'assertions' => [
                '$a===' => 'array<\'name\'|0, int>',
            ],
        ];
        yield 'removedElementsOfAnArrayWithOnlyIntOrOnlyStringKeys' => [
            'code' => '<?php
                /** @var non-empty-array<int<5, 9>, int> $ints */
                $ints = [5 => 1];
                /** @var array{a: int, b: int} $strings */
                $strings = ["a" => 1, "b" => 2];
                $a = array_splice($ints, 0, 1);
                $b = array_splice($strings, 0, 1);',
            'assertions' => [
                '$a===' => 'list<int>',
                '$b===' => 'array<\'a\'|\'b\', int>',
            ],
        ];
    }
}
