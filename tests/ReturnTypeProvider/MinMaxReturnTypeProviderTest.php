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

                /**
                 * @template T of int|float
                 * @param list<T> $numbers
                 * @return ($numbers is non-empty-list<T> ? T : T|null)
                 */
                function smallest(array $numbers) {
                    if ($numbers === []) {
                        return null;
                    }

                    return min($numbers);
                }
            ',
            'assertions' => [],
            // the `=== []` check does not narrow the templated list, unrelated to the return type
            'ignored_issues' => ['ArgumentTypeCoercion'],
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
                '$r===' => 'int<1, 5>',
                '$s===' => 'int<5, 10>',
            ],
        ];
        yield 'unionOfRanges' => [
            'code' => '<?php
                /** @var int<1, 3>|int<8, 10> $a */
                $r = min($a, 5);
                $s = max($a, 5);
            ',
            'assertions' => [
                '$r===' => 'int<1, 5>',
                '$s===' => 'int<5, 10>',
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
                '$r===' => 'int<1, 10>',
                '$s===' => 'int<1, 10>',
                '$t===' => 'int<5, 8>',
            ],
        ];
        yield 'unpackedNonEmptyList' => [
            'code' => '<?php
                /** @var non-empty-list<1|3> $l */
                $r = min(10, ...$l);
                $s = max(0, ...$l);
            ',
            'assertions' => [
                '$r===' => 'int<1, 3>',
                '$s===' => 'int<1, 3>',
            ],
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
                '$r===' => 'int<1, 10>',
                '$s===' => 'int<1, 10>',
            ],
        ];
    }
}
