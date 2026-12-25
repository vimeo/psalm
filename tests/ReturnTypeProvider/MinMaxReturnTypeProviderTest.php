<?php

declare(strict_types=1);

namespace Psalm\Tests\ReturnTypeProvider;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class MinMaxReturnTypeProviderTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        yield 'literalInt' => [
            'code' => '<?php
                $min = min(1, 2);
                $max = max(3, 4);
            ',
            'assertions' => [
                '$min' => 'int',
                '$max' => 'int',
            ],
        ];
        yield 'nonInt' => [
            'code' => '<?php
                $min = min("a", "b");
                $max = max("x", "y");
            ',
            'assertions' => [
                '$min' => 'string',
                '$max' => 'string',
            ],
        ];
        yield 'templatedArray' => [
            'code' => '<?php
                /**
                 * @template T of non-empty-list<int>
                 * @param T $numbers
                 */
                function largest(array $numbers): int {
                    return max($numbers);
                }
            ',
            'assertions' => [],
        ];
        yield 'maxIntRange' => [
            'code' => '<?php
                $headers = fgetcsv(fopen("test.txt", "r"));
                $h0 = $h1 = null;
                foreach($headers as $i => $v) {
                    if ($v === "") $h0 = $i;
                    if ($v === "") $h1 = $i;
                }
                if ($h0 === null || $h1 === null) throw new \Exception();

                $min = min($h0, $h1);
                $max = max($h0, $h1);
            ',
            'assertions' => [
                '$min' => 'int<0, max>',
                '$max' => 'int<0, max>',
            ],
            'ignored_issues' => ['DeprecatedFunction'],
        ];
        yield 'unionOfLiterals' => [
            'code' => '<?php
                /** @param 1|10 $a */
                function f(int $a): void {
                    $r = min($a, 5);
                    if ($r === 5) {
                        echo "five";
                    }
                }
                /** @var 1|10 $a */
                $r = min($a, 5);
                $s = max($a, 5);
            ',
            'assertions' => [
                '$r===' => '1|5',
                '$s===' => '5|10',
            ],
        ];
        yield 'unionOfRanges' => [
            'code' => '<?php
                /** @var int<1, 3>|int<8, 10> $a */
                $r = min($a, 5);
                $s = max($a, 5);
            ',
            'assertions' => [
                '$r===' => '5|int<1, 3>',
                '$s===' => '5|int<8, 10>',
            ],
        ];
        yield 'nonspecificLiteralInt' => [
            'code' => '<?php
                /** @var literal-int $a */
                $r = min($a, 5);
                $s = max($a, 5);
            ',
            'assertions' => [
                '$r===' => 'int<min, 5>',
                '$s===' => 'int<5, max>',
            ],
        ];
        yield 'unpackedPossiblyEmptyListAndTernary' => [
            'code' => '<?php
                /**
                 * @var list<1|10> $l
                 * @var int $x
                 */
                $r = min(10, ...$l);
                $s = max(1, ...$l);
                $t = max($x > 0 ? 3 : 8, 5);
            ',
            'assertions' => [
                '$r===' => '1|10',
                '$s===' => '1|10',
                '$t===' => '5|8',
            ],
        ];
        yield 'unpackedNonEmptyList' => [
            'code' => '<?php
                /** @var non-empty-list<1|3> $l */
                $r = min(10, ...$l);
                $s = max(0, ...$l);
            ',
            'assertions' => [
                '$r===' => '1|3',
                '$s===' => '1|3',
            ],
        ];
        yield 'unpackedClassStringMap' => [
            'code' => '<?php
                /** @param class-string-map<T as Exception, T> $map */
                function f(array $map): void {
                    $r = max(1, ...$map);
                    /** @psalm-check-type-exact $r = mixed */
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['MixedAssignment'],
        ];
        yield 'unpackedTemplatedList' => [
            'code' => '<?php
                /**
                 * @template T of list<int<0, 5>>
                 * @param T $numbers
                 */
                function f(array $numbers): void {
                    $r = min(9, ...$numbers);
                    /** @psalm-check-type-exact $r = int<0, 5> */
                }
            ',
            'assertions' => [],
        ];
        yield 'unpackedPossiblyEmptyListAfterOneOrSeveralInts' => [
            'code' => '<?php
                /**
                 * @var list<int<0, 5>> $low
                 * @var list<int<20, 30>> $high
                 * @var list<int> $any
                 * @var non-empty-list<int<0, 9>> $filled
                 */
                $a = min(9, ...$low);
                $b = min(9, 12, ...$low);
                $c = max(9, ...$high);
                $d = max(9, 7, ...$high);
                $e = min(9, ...$high);
                $f = min(9, ...$low, ...$high);
                $g = min(9, ...$any);
                $h = min(...$filled, ...$low);
            ',
            'assertions' => [
                '$a===' => 'int<0, 5>',
                '$b===' => '9|int<0, 5>',
                '$c===' => 'int<20, 30>',
                '$d===' => '9|int<20, 30>',
                '$e===' => '9',
                '$f===' => '9|int<0, 5>',
                '$g===' => 'int<min, 9>',
                '$h===' => 'int<0, 9>',
            ],
        ];
        yield 'unpackedListOrTraversable' => [
            'code' => '<?php
                /**
                 * @param list<int>|ArrayObject<int, string> $x
                 */
                function f($x): void {
                    $r = max(1, ...$x);
                    /** @psalm-check-type-exact $r = mixed */
                    $s = max(...$x);
                    /** @psalm-check-type-exact $s = mixed */
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['MixedAssignment'],
        ];
        yield 'unpackedListsThatMayAllBeEmpty' => [
            'code' => '<?php
                /**
                 * @var list<int<0, 5>> $a
                 * @var list<int<3, 8>> $b
                 */
                $r = min(...$a, ...$b);
                $s = max(...$a, ...$b);
            ',
            'assertions' => [
                '$r===' => 'int<0, 8>',
                '$s===' => 'int<0, 8>',
            ],
        ];
        yield 'unpackedEmptyArray' => [
            'code' => '<?php
                $r = min(5, 7, ...[]);
            ',
            'assertions' => [
                '$r===' => '5',
            ],
        ];
        yield 'arrayOrFalse' => [
            'code' => '<?php
                /** @var non-empty-list<int<0, 5>>|false $a */
                $r = max($a);
            ',
            'assertions' => [
                '$r===' => 'int<0, 5>',
            ],
            'ignored_issues' => ['PossiblyFalseArgument'],
        ];
        yield 'unpackedKeyedArrayOptionalEntry' => [
            'code' => '<?php
                /**
                 * @var array{0: 10, 1?: 1} $a
                 * @var array{0: 1, 1?: 10} $b
                 */
                $r = min(10, ...$a);
                $s = max(1, ...$b);
            ',
            'assertions' => [
                '$r===' => '1|10',
                '$s===' => '1|10',
            ],
        ];
    }
}
