<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TLiteralInt;

use function array_map;
use function getcwd;

use const DIRECTORY_SEPARATOR;

final class IntRangeTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testComparisonInANegatedOrIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, '<?php
            function f(string $s, bool $b): void {
                if (!(mb_strlen($s) < 0 || $b)) {}
                if (!(mb_strlen($s) < 0 && $b)) {}
            }');
        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            [
                'TypeDoesNotContainType: int<0, max> is never < 0',
                'TypeDoesNotContainType: int<0, max> is never < 0',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testCombineIntRangeDoesntAffectOriginal(): void
    {
        $range = new TIntRange(5, 10);
        TypeCombiner::combine([new TLiteralInt(1), new TLiteralInt(50), $range]);

        $this->assertSame(5, $range->min_bound);
        $this->assertSame(10, $range->max_bound);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'comparisonAndItsNegationNarrowAlike' => [
                'code' => '<?php
                    /**
                     * @param int<0, 10>|null $a
                     * @param int|false $b
                     * @param 3|7|12 $c
                     */
                    function scope(?int $a, int|false $b, int $c): void {
                        if ($a > 4) {
                            /** @psalm-check-type-exact $a = int<5, 10> */;
                        } else {
                            /** @psalm-check-type-exact $a = int<0, 4>|null */;
                        }
                        if (!($a <= 4)) {
                            /** @psalm-check-type-exact $a = int<5, 10> */;
                        }
                        if ($a < 5) {
                            /** @psalm-check-type-exact $a = int<0, 4>|null */;
                        } else {
                            /** @psalm-check-type-exact $a = int<5, 10> */;
                        }
                        if (!($a >= 5)) {
                            /** @psalm-check-type-exact $a = int<0, 4>|null */;
                        }
                        if ($b >= 1) {
                            /** @psalm-check-type-exact $b = int<1, max> */;
                        } else {
                            /** @psalm-check-type-exact $b = false|int<min, 0> */;
                        }
                        if ($c > 3 && $c < 12) {
                            /** @psalm-check-type-exact $c = 7 */;
                        } else {
                            /** @psalm-check-type-exact $c = 12|3 */;
                        }
                    }

                    /**
                     * @template T of int<0, 10>
                     * @param T $n
                     * @return int<5, 10>
                     */
                    function above(int $n): int {
                        return $n > 4 ? $n : 5;
                    }

                    /**
                     * @template T of int<0, 10>
                     * @param T $n
                     * @return int<0, 4>
                     */
                    function notAbove(int $n): int {
                        return $n > 4 ? 0 : $n;
                    }

                    /**
                     * @template T of int<0, 10>
                     * @param T $n
                     * @return int<0, 4>
                     */
                    function below(int $n): int {
                        return $n < 5 ? $n : 0;
                    }

                    /**
                     * @template T of int<0, 10>
                     * @param T $n
                     * @return int<5, 10>
                     */
                    function notBelow(int $n): int {
                        return $n < 5 ? 5 : $n;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'comparisonsNarrowTheRangeNextToItsBounds' => [
                'code' => '<?php
                    /**
                     * @param int<1, 5> $a
                     * @param int<1, 5> $b
                     * @param int<1, 5> $c
                     * @param int<1, 5> $d
                     * @param int<1, 5> $e
                     */
                    function scope(int $a, int $b, int $c, int $d, int $e): void {
                        if ($a > 1) {
                            /** @psalm-check-type-exact $a = int<2, 5> */;
                        }
                        if ($b >= 2) {
                            /** @psalm-check-type-exact $b = int<2, 5> */;
                        }
                        if ($c < 5) {
                            /** @psalm-check-type-exact $c = int<1, 4> */;
                        }
                        if ($d <= 4) {
                            /** @psalm-check-type-exact $d = int<1, 4> */;
                        }
                        if ($e > 1 && $e < 4) {
                            /** @psalm-check-type-exact $e = int<2, 3> */;
                        }
                    }',
            ],
            'comparisonOfCallResultsTheirRangesDoNotDecideIsNotReported' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(string $s, array $list): bool {
                        while (strlen($s) > 3) {
                            $s = substr($s, 1);
                        }

                        if (($n = strlen($s)) < 0) {
                            return $n > 1;
                        }

                        return count($list) < 5 || strlen($s) >= 1;
                    }

                    function loop(): int {
                        $i = 10;
                        while (rand(0, 1)) {
                            if ($i - 1 < 0) {
                                break;
                            }
                            $i--;
                        }
                        return $i;
                    }',
            ],
            'comparisonOfAClassConstantThatDependsOnTheClassIsNotReported' => [
                'code' => '<?php
                    class Settings {
                        public const LEVEL = 0;

                        public static function isHigh(): bool {
                            return static::LEVEL > 1;
                        }
                    }

                    trait HasSettings {
                        public static function isDebug(): bool {
                            return self::DEBUG > 1;
                        }

                        /** @return Closure(): bool */
                        public static function isTrace(): Closure {
                            return static fn(): bool => self::DEBUG > 2;
                        }
                    }

                    final class Service {
                        use HasSettings;

                        public const DEBUG = 0;
                    }',
            ],
            'orOfManyRangesNarrows' => [
                'code' => '<?php
                    function scope(int $cp): void {
                        if ($cp >= 10 && $cp <= 15 || $cp >= 20 && $cp <= 25 || $cp >= 30 && $cp <= 35
                            || $cp >= 40 && $cp <= 45 || $cp >= 50 && $cp <= 55 || $cp >= 60 && $cp <= 65
                            || $cp >= 70 && $cp <= 75 || $cp >= 80 && $cp <= 85 || $cp >= 90 && $cp <= 95
                            || $cp >= 100 && $cp <= 105 || $cp >= 110 && $cp <= 115 || $cp >= 120 && $cp <= 125
                            || $cp >= 130 && $cp <= 135 || $cp >= 140 && $cp <= 145 || $cp >= 150 && $cp <= 155
                            || $cp >= 160 && $cp <= 165 || $cp >= 170 && $cp <= 175
                        ) {
                            /** @psalm-check-type-exact $cp = int<10, 15>|int<20, 25>|int<30, 35>|int<40, 45>|int<50, 55>|int<60, 65>|int<70, 75>|int<80, 175> */;
                        }
                    }',
            ],
            'orOfRangesNarrowsBothBranches' => [
                'code' => '<?php
                    /** @param int|string $c */
                    function scope(int $a, int $b, $c, int $d): void {
                        if ($a >= 50 && $a <= 60 || $a >= 10 && $a <= 20 || $a > 29 && $a < 41) {
                            /** @psalm-check-type-exact $a = int<10, 20>|int<30, 40>|int<50, 60> */;
                        }
                        if ($b < 10 || $b > 20 && $b < 30 || $b > 40) {
                            return;
                        }
                        /** @psalm-check-type-exact $b = int<10, 20>|int<30, 40> */;
                        if ($c >= 10 && $c <= 20 || $c >= 30 && $c <= 40) {
                            /** @psalm-check-type-exact $c = int<10, 20>|int<30, 40>|string */;
                        }
                        if ($d >= 10 && $d <= 20 || $d >= 21 && $d <= 30) {
                            /** @psalm-check-type-exact $d = int<10, 30> */;
                        }
                    }',
            ],
            'disjointIntRangesOfADocblockAreKept' => [
                'code' => '<?php
                    /** @return int<0, 5>|int<10, 20> */
                    function getA(): int {
                        return 0;
                    }
                    /** @return -1|positive-int */
                    function getB(): int {
                        return -1;
                    }
                    $a = getA();
                    $b = getB();',
                'assertions' => [
                    '$a===' => 'int<0, 5>|int<10, 20>',
                    '$b===' => '-1|int<1, max>',
                ],
            ],
            'gapsOfIntRangesAreKeptWhenBranchesMerge' => [
                'code' => '<?php
                    /** @return int<0, 10> */
                    function getA(): int {
                        return 0;
                    }
                    /** @return int<-5, 5> */
                    function getB(): int {
                        return 0;
                    }
                    $a = getA();
                    if ($a === 5) {
                        $a = 0;
                    }
                    $b = getB();
                    if (!$b) {
                        $b = 1;
                    }',
                'assertions' => [
                    '$a===' => 'int<0, 4>|int<6, 10>',
                    '$b===' => 'int<-5, -1>|int<1, 5>',
                ],
            ],
            'literalRemovedFromALiteralBesideAnIntRange' => [
                'code' => '<?php
                    /** @return -1|positive-int */
                    function getInt(): int {
                        return rand(0, 1) ? 234 : -1;
                    }

                    final class C {
                        /** @var positive-int|null */
                        private ?int $p = null;

                        public function doFoo(): void {
                            $i = getInt();
                            if ($i === -1) {
                                $i = null;
                            }
                            $this->p = $i;
                        }
                    }',
            ],
            'truthinessOfIntRangesWithGapsIsNotRisky' => [
                'code' => '<?php
                    /** @param int<0, 5>|int<min, -2> $limit */
                    function f(int $limit): void {
                        if (!$limit) {}
                    }',
            ],
            'additionInALoopToALiteralBesideARangeKeepsTheBound' => [
                'code' => '<?php
                    /** @param int<2, max> $x */
                    function takesAtLeastTwo(int $x): void {}

                    $o = 0;
                    while (rand(0, 1)) {
                        takesAtLeastTwo($o + 2);
                        $o += 6 + rand(0, 10);
                    }',
            ],
            'truthinessOfIntLiteralsAndNullIsNotRisky' => [
                'code' => '<?php
                    /** @param 0|5|null $a */
                    function f(?int $a): void {
                        if ($a) {}
                    }',
            ],
            'orOfBoundsOnABoolKeepsWhatTheOtherOperandSays' => [
                'code' => '<?php
                    /** @param int|bool $x */
                    function scope($x, bool $y): void {
                        if ($x > 19 && $y || $x < 21) {
                        } else {
                            /** @psalm-check-type-exact $y = bool */;
                        }
                    }',
            ],
            'comparisonWithPhpIntMaxAndMinKeepsTheNonIntTypes' => [
                'code' => '<?php
                    /** @param int|string $value */
                    function f($value): string {
                        if ($value > 9223372036854775807 || $value < -9223372036854775807 - 1) {
                            return $value;
                        }

                        return "";
                    }',
            ],
            'comparisonWithPhpIntMaxAndMinConstantsKeepsTheNonIntTypes' => [
                'code' => '<?php
                    /** @param int|string $value */
                    function f($value): string {
                        if ($value > PHP_INT_MAX || $value < PHP_INT_MIN) {
                            return $value;
                        }

                        return "";
                    }',
            ],
            'comparisonWithANamespacedConstantNamedPhpIntMaxNarrows' => [
                'code' => '<?php
                    namespace Limits;

                    const PHP_INT_MAX = 5;

                    function f(int $i): void {
                        if ($i <= PHP_INT_MAX) {
                            /** @psalm-check-type-exact $i = int<min, 5> */;
                        }
                    }',
            ],
            'randOfUnboundedIntsIsInt' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = getInt();
                    $b = rand($a, $a);',
                'assertions' => [
                    '$b===' => 'int',
                ],
            ],
            'intRangeContained' => [
                'code' => '<?php
                    /**
                     * @param int<1,12> $a
                     * @return int<-1, max>
                     */
                    function scope(int $a){
                        return $a;
                    }',
            ],
            'positiveIntRange' => [
                'code' => '<?php
                    /**
                     * @param int<1,12> $a
                     * @return positive-int
                     */
                    function scope(int $a){
                        return $a;
                    }',
            ],
            'nonNegativeIntRange' => [
                'code' => '<?php
                    /**
                     * @param int<0,12> $a
                     * @return non-negative-int
                     */
                    function scope(int $a){
                        return $a;
                    }',
            ],
            'negativeIntRange' => [
                'code' => '<?php
                    /**
                     * @param int<-12,-1> $a
                     * @return negative-int
                     */
                    function scope(int $a){
                        return $a;
                    }',
            ],
            'nonPositiveIntRange' => [
                'code' => '<?php
                    /**
                     * @param int<-12,0> $a
                     * @return non-positive-int
                     */
                    function scope(int $a){
                        return $a;
                    }',
            ],
            'intRangeToInt' => [
                'code' => '<?php
                    /**
                     * @param int<1,12> $a
                     * @return int
                     */
                    function scope(int $a){
                        return $a;
                    }',
            ],
            'intReduced' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = $b = $c = getInt();
                    assert($a >= 500);
                    assert($a < 5000);
                    assert($b >= -5000);
                    assert($b < -501);
                    assert(-60 > $c);
                    assert(-500 < $c);',
                'assertions' => [
                    '$a===' => 'int<500, 4999>',
                    '$b===' => 'int<-5000, -502>',
                    '$c===' => 'int<-499, -61>',
                ],
            ],
            'complexAssertions' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = getInt();
                    assert($a >= 495 + 5);
                    $b = 5000;
                    assert($a < $b);
                    ',
                'assertions' => [
                    '$a===' => 'int<500, 4999>',
                ],
            ],
            'negatedAssertions' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = $b = $c = $d = $e = $f = $g = $h = $i = $j = $k = $l = $m = $n = $o = $p = getInt();
                    //>
                    if($a > 10){
                        die();
                    }

                    if($b > -10){
                        die();
                    }

                    //<
                    if($c < 500){
                        die();
                    }

                    if($d < -500){
                        die();
                    }

                    //>=
                    if($e >= 10){
                        die();
                    }

                    if($f >= -10){
                        die();
                    }

                    //<=
                    if($g <= 500){
                        die();
                    }

                    if($h <= -500){
                        die();
                    }

                    //>
                    if(10 > $i){
                        die();
                    }

                    if(-10 > $j){
                        die();
                    }

                    //<
                    if(500 < $k){
                        die();
                    }

                    if(-500 < $l){
                        die();
                    }

                    //>=
                    if(10 >= $m){
                        die();
                    }

                    if(-10 >= $n){
                        die();
                    }

                    //<=
                    if(500 <= $o){
                        die();
                    }

                    if(-500 <= $p){
                        die();
                    }
                    //inverse
                    ',
                'assertions' => [
                    '$a===' => 'int<min, 10>',
                    '$b===' => 'int<min, -10>',
                    '$c===' => 'int<500, max>',
                    '$d===' => 'int<-500, max>',
                    '$e===' => 'int<min, 9>',
                    '$f===' => 'int<min, -11>',
                    '$g===' => 'int<501, max>',
                    '$h===' => 'int<-499, max>',
                    '$i===' => 'int<10, max>',
                    '$j===' => 'int<-10, max>',
                    '$k===' => 'int<min, 500>',
                    '$l===' => 'int<min, -500>',
                    '$m===' => 'int<11, max>',
                    '$n===' => 'int<-9, max>',
                    '$o===' => 'int<min, 499>',
                    '$p===' => 'int<min, -501>',
                ],
            ],
            'intOperations' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = getInt();
                    assert($a >= 500);
                    assert($a < 5000);
                    $b = $a % 10;
                    $c = $a ** 2;
                    $d = $a - 5;
                    $e = $a * 1;',
                'assertions' => [
                    '$b===' => 'int<0, 9>',
                    '$c===' => 'int<1, max>',
                    '$d===' => 'int<495, 4994>',
                    '$e===' => 'int<500, 4999>',
                ],
            ],
            'mod' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = $b = $c = $d = getInt();
                    assert($a >= 20);//positive range
                    assert($b <= -20);//negative range
                    /** @var int<0, 0> $c */; // 0 range
                    assert($d >= -100);// mixed range
                    assert($d <= 100);// mixed range
                    /** @var int<5, 5> $e */; // 5 range

                    $f = $a % $e;
                    $g = $b % $e;
                    $h = $d % $e;
                    $i = -3 % $a;
                    $j = -3 % $b;
                    /** @psalm-suppress NoValue */
                    $k = -3 % $c;
                    $l = -3 % $d;
                    $m = 3 % $a;
                    $n = 3 % $b;
                    /** @psalm-suppress NoValue */
                    $o = 3 % $c;
                    $p = 3 % $d;
                    /** @psalm-suppress NoValue */
                    $q = $a % 0;
                    $r = $a % 3;
                    $s = $a % -3;
                    /** @psalm-suppress NoValue */
                    $t = $b % 0;
                    $u = $b % 3;
                    $v = $b % -3;
                    /** @psalm-suppress NoValue */
                    $w = $c % 0;
                    $x = $c % 3;
                    $y = $c % -3;
                    /** @psalm-suppress NoValue */
                    $z = $d % 0;
                    $aa = $d % 3;
                    $ab = $d % -3;
                ',
                'assertions' => [
                    '$f===' => 'int<0, 4>',
                    '$g===' => 'int<-4, 0>',
                    '$h===' => 'int<-4, 4>',
                    '$i===' => 'int<min, 0>',
                    '$j===' => 'int<min, 0>',
                    '$k===' => 'mixed',
                    '$l===' => 'int',
                    '$m===' => 'int<0, max>',
                    '$n===' => 'int<0, max>',
                    '$o===' => 'mixed',
                    '$p===' => 'int',
                    '$q===' => 'mixed',
                    '$r===' => 'int<0, 2>',
                    '$s===' => 'int<0, 2>',
                    '$t===' => 'mixed',
                    '$u===' => 'int<-2, 0>',
                    '$v===' => 'int<-2, 0>',
                    '$w===' => 'mixed',
                    '$x===' => 'int<0, 2>',
                    '$y===' => 'int<0, 2>',
                    '$z===' => 'mixed',
                    '$aa===' => 'int<-2, 2>',
                    '$ab===' => 'int<-2, 2>',
                ],
            ],
            'modWithANegativeDivisorTakesTheSignOfTheDividend' => [
                'code' => '<?php
                    /** @var int<0, max> $positive */
                    $positive = 7;
                    /** @var int<min, 0> $negative */
                    $negative = -7;
                    /** @var int<-9, 9> $mixed */
                    $mixed = 1;
                    /** @var int<min, -3> $negativeRange */
                    $negativeRange = -5;
                    /** @var int $anything */
                    $anything = rand();

                    $a = $positive % -5;
                    $b = $negative % -5;
                    $c = $mixed % -5;
                    $d = $anything % -5;
                    $e = $positive % $negativeRange;
                    $f = $negative % $negativeRange;',
                'assertions' => [
                    '$a===' => 'int<0, 4>',
                    '$b===' => 'int<-4, 0>',
                    '$c===' => 'int<-4, 4>',
                    '$d===' => 'int<-4, 4>',
                    '$e===' => 'int<0, max>',
                    '$f===' => 'int<min, 0>',
                ],
            ],
            'modIsLessThanTheLargestDivisor' => [
                'code' => '<?php
                    /** @var int $anything */
                    $anything = 7;
                    /** @var int<min, 0> $negative */
                    $negative = -7;
                    /** @var int<1, 10> $divisor */
                    $divisor = 5;
                    /** @var int<-10, -1> $negativeDivisor */
                    $negativeDivisor = -5;
                    /** @var int<min, -1> $unboundedDivisor */
                    $unboundedDivisor = -5;

                    $a = $anything % $divisor;
                    $b = $negative % $divisor;
                    $c = $anything % $negativeDivisor;
                    $d = $anything % $unboundedDivisor;
                    $e = $anything % (-9223372036854775807 - 1);
                    $f = $anything % 1;',
                'assertions' => [
                    '$a===' => 'int<-9, 9>',
                    '$b===' => 'int<-9, 0>',
                    '$c===' => 'int<-9, 9>',
                    '$d===' => 'int',
                    '$e===' => 'int<-9223372036854775807, 9223372036854775807>',
                    '$f===' => 'int<0, 0>',
                ],
            ],
            'pow' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = $b = $c = $d = getInt();
                    assert($a >= 2);//positive range
                    assert($b <= -2);//negative range
                    /** @var int<0, 0> $c */; // 0 range
                    assert($d >= -100);// mixed range
                    assert($d <= 100);// mixed range

                    $e = 0 ** $a;
                    $f = 0 ** $b;
                    $g = 0 ** $c;
                    $h = 0 ** $d;
                    $i = (-2) ** $a;
                    $j = (-2) ** $b;
                    $k = (-2) ** $c;
                    $l = (-2) ** $d;
                    $m = 2 ** $a;
                    $n = 2 ** $b;
                    $o = 2 ** $c;
                    $p = 2 ** $d;
                    $q = $a ** 0;
                    $r = $a ** 2;
                    $s = $a ** -2;
                    $t = $b ** 0;
                    $u = $b ** 2;
                    $v = $b ** -2;
                    $w = $c ** 0;
                    $x = $c ** 2;
                    $y = $c ** -2;
                    $z = $d ** 0;
                    $aa = $d ** 2;
                    $ab = $d ** -2;
                ',
                'assertions' => [
                    '$e===' => '0',
                    '$f===' => 'float',
                    '$g===' => '1',
                    '$h===' => '0|1|float',
                    '$i===' => 'int',
                    '$j===' => 'float',
                    '$k===' => '1',
                    '$l===' => 'float|int',
                    '$m===' => 'int<1, max>',
                    '$n===' => 'float',
                    '$o===' => '1',
                    '$p===' => 'float|int',
                    '$q===' => '1',
                    '$r===' => 'int<1, max>',
                    '$s===' => 'float',
                    '$t===' => '1',
                    '$u===' => 'int<1, max>',
                    '$v===' => 'float',
                    '$w===' => '1',
                    '$x===' => '0',
                    '$y===' => 'float',
                    '$z===' => '1',
                    '$aa===' => 'int<0, max>',
                    '$ab===' => 'float',
                ],
            ],
            'evenPowerOfARangeContainingZero' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function cells(array $names): int {
                        $cells = count($names) ** 2;
                        if ($cells === 0) {
                            return 0;
                        }
                        return $cells;
                    }

                    /** @var int<0, max> $a */
                    $a = 0;
                    /** @var int<0, 5> $b */
                    $b = 0;
                    /** @var int<-3, 3> $c */
                    $c = 0;
                    /** @var int<-3, 3> $d */
                    $d = 0;

                    $e = $a ** 2;
                    $f = $a ** 4;
                    $g = $b ** 2;
                    $h = $c ** 2;
                    $i = $d ** 3;
                ',
                'assertions' => [
                    '$e===' => 'int<0, max>',
                    '$f===' => 'int<0, max>',
                    '$g===' => 'int<0, max>',
                    '$h===' => 'int<0, max>',
                    '$i===' => 'int',
                ],
            ],
            'multiplications' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = $b = $c = $d = $e = $f = $g = $h = $i = $j = $k = $l = $m = $n = $o = $p = getInt();
                    assert($b <= -2);
                    assert($c <= 2);
                    assert($d >= -2);
                    assert($e >= 2);
                    assert($f >= -2);
                    assert($f <= 2);

                    $g = $a * $b;
                    $h = $a * $c;
                    $i = $a * $d;
                    $j = $a * $e;
                    $k = $a * $f;
                    $l = $b * $b;
                    $m = $b * $c;
                    $n = $b * $d;
                    $o = $b * $e;
                    $p = $b * $f;
                    $q = $c * $c;
                    $r = $c * $d;
                    $s = $c * $e;
                    $t = $c * $f;
                    $u = $d * $d;
                    $v = $d * $e;
                    $w = $d * $f;
                    $x = $e * $e;
                    $y = $d * $f;
                    $z = $f * $f;
                    ',
                'assertions' => [
                    '$g===' => 'int',
                    '$h===' => 'int',
                    '$i===' => 'int',
                    '$j===' => 'int',
                    '$k===' => 'int',
                    '$l===' => 'int<4, max>',
                    '$m===' => 'int',
                    '$n===' => 'int',
                    '$o===' => 'int<min, -4>',
                    '$p===' => 'int',
                    '$q===' => 'int',
                    '$r===' => 'int',
                    '$s===' => 'int',
                    '$t===' => 'int',
                    '$u===' => 'int',
                    '$v===' => 'int',
                    '$w===' => 'int',
                    '$x===' => 'int<4, max>',
                    '$y===' => 'int',
                    '$z===' => 'int<-4, 4>',
                ],
            ],
            'multiplicationOfMixedSignsWithUnboundedSide' => [
                'code' => '<?php
                    /** @return int<min, -1> */
                    function a(): int { return -1; }
                    /** @return int<0, 5> */
                    function b(): int { return 0; }
                    /** @return int<-5, -1> */
                    function c(): int { return -1; }
                    /** @return int<0, max> */
                    function d(): int { return 0; }

                    $x = a() * b();
                    $y = c() * d();
                    ',
                'assertions' => [
                    '$x===' => 'int<min, 0>',
                    '$y===' => 'int<min, 0>',
                ],
            ],
            'multiplicationOfOverflowingBounds' => [
                'code' => '<?php
                    /** @return int<4611686018427387904, 4611686018427387905> */
                    function getHuge(): int { return 4611686018427387904; }
                    /** @return int<-5, 4611686018427387904> */
                    function getUpToHuge(): int { return 0; }
                    /** @return int<2, 3> */
                    function getSmall(): int { return 2; }
                    /** @return int<3074457345618258602, 3074457345618258603> */
                    function getThirdOfMax(): int { return 3074457345618258602; }

                    $a = getHuge() * getSmall();
                    $b = getUpToHuge() * getSmall();
                    $c = getThirdOfMax() * 3;
                    ',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int<-15, max>',
                    '$c===' => 'int<9223372036854775806, max>',
                ],
            ],
            'multiplicationWithAnUnboundedSideMayOverflowToFloat' => [
                'code' => '<?php
                    /** @return int<min, 1> */
                    function getUpToOne(): int { return 1; }
                    /** @return int<-2, 0> */
                    function getSmallNonPositive(): int { return 0; }
                    /** @return positive-int */
                    function getPositive(): int { return 1; }

                    function f(): int {
                        $p = getUpToOne() * getSmallNonPositive();
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }

                    function g(): int {
                        $p = getPositive() * getPositive();
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }',
            ],
            'additionAndSubtractionWithAnUnboundedSideMayOverflowToFloat' => [
                'code' => '<?php
                    /** @return positive-int */
                    function getPositive(): int { return 1; }
                    /** @return int<min, -1> */
                    function getNegative(): int { return -1; }

                    function add(): int {
                        $s = getPositive() + getPositive();
                        if (is_float($s)) {
                            return 0;
                        }
                        return $s;
                    }

                    function subtract(): int {
                        $d = getNegative() - getPositive();
                        if (is_float($d)) {
                            return 0;
                        }
                        return $d;
                    }',
            ],
            'unaryOperatorsKeepTheOverflowToFloatOfTheirOperand' => [
                'code' => '<?php
                    /** @return positive-int */
                    function getPositive(): int { return 1; }

                    function negate(): int {
                        $s = getPositive() + getPositive();
                        $t = -$s;
                        if (is_float($t)) {
                            return 0;
                        }
                        return $t;
                    }

                    function plus(): int {
                        $s = getPositive() + getPositive();
                        $t = +$s;
                        if (is_float($t)) {
                            return 0;
                        }
                        return $t;
                    }',
            ],
            'negationOfAnIntWithoutALowerBoundMayOverflowToFloat' => [
                'code' => '<?php
                    function plainInt(int $i): int {
                        $t = -$i;
                        if (is_float($t)) {
                            return 0;
                        }
                        return $t;
                    }

                    /** @param int<min, 5> $i */
                    function noLowerBound(int $i): int {
                        $t = -$i;
                        if (is_float($t)) {
                            return 0;
                        }
                        return $t;
                    }

                    /** @param literal-int $i */
                    function literalInt(int $i): int {
                        $t = -$i;
                        if (is_float($t)) {
                            return 0;
                        }
                        return $t;
                    }',
            ],
            'castOfANegatedIntWithoutALowerBoundIsNotRedundant' => [
                'code' => '<?php
                    function f(int $i): int {
                        return (int) -$i;
                    }

                    /** @param int<min, 0> $i */
                    function g(int $i): int {
                        return (int) -$i;
                    }',
            ],
            'negationOfAnIntRangeStartingAtPhpIntMinMayOverflowToFloat' => [
                'code' => '<?php
                    /** @param int<-9223372036854775808, 5> $i */
                    function f(int $i): int {
                        $t = -$i;
                        if (is_float($t)) {
                            return 0;
                        }
                        return $t;
                    }',
            ],
            'negationOfAnIntRangeEndingAtPhpIntMinIsAFloat' => [
                'code' => '<?php
                    /** @param int<min, -9223372036854775808> $i */
                    function f(int $i): float {
                        return -$i;
                    }',
            ],
            'powOfPositiveIntsMayOverflowToFloat' => [
                'code' => '<?php
                    /**
                     * @param positive-int $base
                     * @param positive-int $exponent
                     */
                    function variables(int $base, int $exponent): int {
                        $p = $base ** $exponent;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }

                    /** @param positive-int $exponent */
                    function literalBase(int $exponent): int {
                        $p = 2 ** $exponent;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }

                    /** @param positive-int $base */
                    function literalExponent(int $base): int {
                        $p = $base ** 2;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }

                    /** @param positive-int $base */
                    function assignment(int $base): int {
                        $base **= 2;
                        if (is_float($base)) {
                            return 0;
                        }
                        return $base;
                    }',
            ],
            'oddPowOfANegativeIntMayOverflowToFloat' => [
                'code' => '<?php
                    /** @param negative-int $base */
                    function f(int $base): int {
                        $p = $base ** 3;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }',
            ],
            'evenPowOfANegativeIntMayOverflowToFloat' => [
                'code' => '<?php
                    /** @param negative-int $base */
                    function f(int $base): int {
                        $p = $base ** 2;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }',
            ],
            'evenPowOfAnIntRangeOfBothSignsMayOverflowToFloat' => [
                'code' => '<?php
                    /** @param int<-5, max> $base */
                    function noUpperBound(int $base): int {
                        $p = $base ** 2;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }

                    /** @param int<-3037000500, 5> $base */
                    function lowerBoundOverflows(int $base): int {
                        $p = $base ** 2;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }',
            ],
            'powOfABoundOverflowingMayOverflowToFloat' => [
                'code' => '<?php
                    /** @param int<1, 3037000500> $base */
                    function f(int $base): int {
                        $p = $base ** 2;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }',
            ],
            'negatedFloatCheckNarrowsPossiblyOverflowingAddition' => [
                'code' => '<?php
                    /** @return positive-int */
                    function getPositive(): int { return 1; }

                    function f(): int {
                        $sum = getPositive() + getPositive();
                        if (!is_float($sum)) {
                            /** @psalm-check-type-exact $sum = int<2, max> */;
                            return $sum;
                        }

                        /** @psalm-check-type-exact $sum = float */;
                        return 0;
                    }',
            ],
            'castOfAnAdditionWithAnIntRangeIsNotRedundant' => [
                'code' => '<?php
                    function f(int $a, int $b): int {
                        return (int) ($a + ($b & 1));
                    }

                    /** @param int<-1, 1> $b */
                    function negate(int $a, int $b): int {
                        return (int) ($a * $b);
                    }

                    /** @param positive-int $a */
                    function twice(int $a): int {
                        return (int) ($a + $a);
                    }',
            ],
            'multiplicationSignMatrix' => [
                'code' => '<?php
                    /** @return int<0, 0> */
                    function getZero(): int { return 0; }
                    /** @return int<-3, 4> */
                    function getMixed(): int { return 0; }
                    /** @return positive-int */
                    function getPos(): int { return 1; }
                    /** @return negative-int */
                    function getNeg(): int { return -1; }
                    /** @return int<0, max> */
                    function getNonNeg(): int { return 0; }
                    /** @return int<min, 0> */
                    function getNonPos(): int { return 0; }
                    /** @return int<2, 5> */
                    function getPosFinite(): int { return 2; }
                    /** @return int<-5, -2> */
                    function getNegFinite(): int { return -2; }

                    $zero = getZero();
                    $mixed = getMixed();
                    $pos = getPos();
                    $neg = getNeg();
                    $nonNeg = getNonNeg();
                    $nonPos = getNonPos();
                    $posFinite = getPosFinite();
                    $negFinite = getNegFinite();

                    $posPos = $pos * $pos;
                    $posPosFinite = $pos * $posFinite;
                    $posNeg = $pos * $neg;
                    $posNegFinite = $pos * $negFinite;
                    $negNeg = $neg * $neg;
                    $negNegFinite = $neg * $negFinite;
                    $negPosFinite = $neg * $posFinite;
                    $posFiniteNegFinite = $posFinite * $negFinite;
                    $negFiniteNegFinite = $negFinite * $negFinite;
                    $nonNegNeg = $nonNeg * $neg;
                    $negNonNeg = $neg * $nonNeg;
                    $nonPosNonNeg = $nonPos * $nonNeg;
                    $nonNegNonNeg = $nonNeg * $nonNeg;
                    $nonPosNonPos = $nonPos * $nonPos;
                    $nonPosPos = $nonPos * $pos;
                    $nonPosNeg = $nonPos * $neg;
                    $zeroPos = $zero * $pos;
                    $zeroNeg = $zero * $neg;
                    $zeroMixed = $zero * $mixed;
                    $mixedPos = $mixed * $pos;
                    $mixedPosFinite = $mixed * $posFinite;
                    $mixedNegFinite = $mixed * $negFinite;
                    $mixedMixed = $mixed * $mixed;
                    $posLiteral = $pos * 3;
                    $negNegativeLiteral = $neg * -3;
                    $nonNegNegativeLiteral = $nonNeg * -3;
                    $negativeLiteralNonNeg = -3 * $nonNeg;
                    $nonPosLiteral = $nonPos * 3;
                    $negZeroLiteral = $neg * 0;
                    ',
                'assertions' => [
                    '$posPos===' => 'int<1, max>',
                    '$posPosFinite===' => 'int<2, max>',
                    '$posNeg===' => 'int<min, -1>',
                    '$posNegFinite===' => 'int<min, -2>',
                    '$negNeg===' => 'int<1, max>',
                    '$negNegFinite===' => 'int<2, max>',
                    '$negPosFinite===' => 'int<min, -2>',
                    '$posFiniteNegFinite===' => 'int<-25, -4>',
                    '$negFiniteNegFinite===' => 'int<4, 25>',
                    '$nonNegNeg===' => 'int<min, 0>',
                    '$negNonNeg===' => 'int<min, 0>',
                    '$nonPosNonNeg===' => 'int<min, 0>',
                    '$nonNegNonNeg===' => 'int<0, max>',
                    '$nonPosNonPos===' => 'int<0, max>',
                    '$nonPosPos===' => 'int<min, 0>',
                    '$nonPosNeg===' => 'int<0, max>',
                    '$zeroPos===' => 'int<0, 0>',
                    '$zeroNeg===' => 'int<0, 0>',
                    '$zeroMixed===' => 'int<0, 0>',
                    '$mixedPos===' => 'int',
                    '$mixedPosFinite===' => 'int<-15, 20>',
                    '$mixedNegFinite===' => 'int<-20, 15>',
                    '$mixedMixed===' => 'int<-12, 16>',
                    '$posLiteral===' => 'int<3, max>',
                    '$negNegativeLiteral===' => 'int<3, max>',
                    '$nonNegNegativeLiteral===' => 'int<min, 0>',
                    '$negativeLiteralNonNeg===' => 'int<min, 0>',
                    '$nonPosLiteral===' => 'int<min, 0>',
                    '$negZeroLiteral===' => 'int<0, 0>',
                ],
            ],
            'intLoopPositive' => [
                'code' => '<?php
                    for($i = 0; $i < 10; $i++){

                    }',
                'assertions' => [
                    '$i===' => '10',
                ],
            ],
            'intLoopNegative' => [
                'code' => '<?php
                    for($i = 10; $i > 1; $i--){

                    }',
                'assertions' => [
                    '$i===' => '1',
                ],
            ],
            'intRangeGrowingInAGapOfTheStartTypeIsWidened' => [
                'code' => '<?php
                    function a(): void {
                        $j = 0;
                        while (rand(0, 1)) {
                            $j += 10;
                            if (rand(0, 1)) {
                                $j = -5;
                            }
                        }
                        if ($j === 15) {}
                    }

                    function b(): void {
                        $j = 0;
                        foreach ([1, 2, 3, 4, 5] as $_) {
                            $j += 3;
                            if (rand(0, 1)) {
                                $j = -1;
                            }
                        }
                        if ($j === 5) {}
                    }',
            ],
            'loopAlwaysEnteredIsLeftWithTheNegatedCondition' => [
                'code' => '<?php
                    $w = 5;
                    while ($w > 0) {
                        $w--;
                    }

                    $c = 0;
                    for ($i = 0; $i < 10; $i++) {
                        if (rand(0, 1)) {
                            continue;
                        }
                        $c++;
                    }

                    $k = 0;
                    do {} while (++$k < 10);',
                'assertions' => [
                    '$w===' => '0',
                    '$i===' => '10',
                    '$k===' => '10',
                ],
            ],
            'loopLeftByABreakIsNotLeftWithTheNegatedCondition' => [
                'code' => '<?php
                    for ($i = 0; $i < 10; $i++) {
                        if (rand(0, 1)) {
                            break;
                        }
                    }',
                'assertions' => [
                    '$i===' => 'int<0, 10>',
                ],
            ],
            'loopLeftByABreakKeepsWhatItsConditionWrote' => [
                'code' => '<?php
                    $a = 3;
                    while ($a-- > 0) {
                        if (rand(0, 1)) {
                            break;
                        }
                    }

                    $b = 3;
                    do {
                        if (rand(0, 1)) {
                            break;
                        }
                    } while ($b-- > 0);

                    $c = 3;
                    while ($c--) {
                        if (rand(0, 1)) {
                            $c = 7;
                            break;
                        }
                        $c = 1;
                    }',
                'assertions' => [
                    '$a===' => 'int<-1, 2>',
                    '$b===' => 'int<-1, 3>',
                    '$c===' => '7|int<0, 2>',
                ],
            ],
            'loopLeftWithWhatItsConditionWroteWhenTheBodyRestoresIt' => [
                'code' => '<?php
                    final class O {
                        public int $n = 0;
                    }

                    $n = rand(0, 5);
                    while ($n-- > 0) {}

                    $t = rand(0, 5);
                    while ($t-- > 0) {
                        $t = 0;
                    }

                    $o = new O();
                    $o->n = rand(0, 5);
                    while ($o->n-- > 0) {
                        $o->n = 0;
                    }
                    $p = $o->n;',
                'assertions' => [
                    '$n===' => '-1',
                    '$t===' => '-1',
                    '$p===' => '-1',
                ],
            ],
            'comparedVariableWrittenByTheOtherOperand' => [
                'code' => '<?php
                    $i = rand(0, 20);
                    $r = null;
                    if (++$i < ($i = 10)) {
                        $r = $i;
                    }

                    $k = rand(0, 20);
                    $s = null;
                    if (($k = 10) < ++$k) {
                        $s = $k;
                    }

                    final class S {
                        public static int $x = 0;
                        public int $p = 0;
                    }

                    $o = new S();
                    $o->p = rand(0, 20);
                    $u = null;
                    if ($o->p < ($o->p = 10)) {
                        $u = $o->p;
                    }

                    S::$x = rand(0, 20);
                    $v = null;
                    if (S::$x < (S::$x = 10)) {
                        $v = S::$x;
                    }',
                'assertions' => [
                    '$r===' => '10|null',
                    '$s===' => '11|null',
                    '$u===' => '10|null',
                    '$v===' => '10|null',
                ],
            ],
            'loopConditionWriteAfterAShortCircuitKeepsTheValueBefore' => [
                'code' => '<?php
                    $n = rand(0, 5);
                    $flag = false;
                    while (!$flag && $n-- > 0) {
                        $flag = rand(0, 1) === 1;
                    }

                    $b = 5;
                    $c = rand(0, 1);
                    while ($c === 1 && $b-- > 0) {
                        $c = rand(0, 1);
                    }

                    $done = false;
                    for ($m = 3; !$done && $m-- > 0;) {
                        $done = rand(0, 1) === 1;
                    }',
                'assertions' => [
                    '$n===' => 'int<-1, 5>',
                    '$b===' => 'int<-1, 5>',
                    '$m===' => 'int<-1, 3>',
                ],
            ],
            'loopNeverEnteredKeepsTheValueBeforeIt' => [
                'code' => '<?php
                    /** @return int<-5, 5> */
                    function getInt(): int {
                        return rand(-5, 5);
                    }

                    $x = getInt();
                    while ($x > 0) {
                        $x--;
                    }',
                'assertions' => [
                    '$x===' => 'int<-5, 0>',
                ],
            ],
            'loopConditionWithPreIncrementNarrows' => [
                'code' => '<?php
                    /** @param int<1, 4> $i */
                    function takesOneToFour(int $i): void {}

                    $n = 5;
                    while (--$n > 0) {
                        takesOneToFour($n);
                    }',
                'assertions' => [
                    '$n===' => '0',
                ],
            ],
            'loopConditionWithPostIncrementNarrows' => [
                'code' => '<?php
                    /** @param int<1, 10> $i */
                    function takesOneToTen(int $i): void {}

                    /** @param int<0, 9> $i */
                    function takesZeroToNine(int $i): void {}

                    $m = 0;
                    while ($m++ < 10) {
                        takesOneToTen($m);
                    }

                    $d = 10;
                    while ($d-- > 0) {
                        takesZeroToNine($d);
                    }',
                'assertions' => [
                    '$m===' => '11',
                    '$d===' => '-1',
                ],
            ],
            'loopConditionComparedWithAVariableNarrows' => [
                'code' => '<?php
                    /** @param int<0, 9> $i */
                    function takesZeroToNine(int $i): void {}

                    $max = 10;
                    for ($i = 0; $i < $max; $i++) {
                        takesZeroToNine($i);
                    }',
                'assertions' => [
                    '$i===' => '10',
                ],
            ],
            'loopConditionComparedWithAVariableTheBodyChanges' => [
                'code' => '<?php
                    $max = 10;
                    $i = 0;
                    while ($i < $max) {
                        $max = rand(0, 100);
                        $i++;
                    }',
                'assertions' => [
                    '$i===' => 'int<0, 100>',
                ],
            ],
            'intRangeBoundComparisonNarrowsBothOperands' => [
                'code' => '<?php
                    /**
                     * @param int<5, max> $a
                     * @param int<min, 20> $b
                     */
                    function greaterOrEqual(int $a, int $b): void {
                        if ($b >= $a) {
                            /** @psalm-check-type-exact $a = int<5, 20> */;
                            /** @psalm-check-type-exact $b = int<5, 20> */;
                        }
                    }

                    /**
                     * @param int<5, max> $a
                     * @param int<min, 20> $b
                     */
                    function greater(int $a, int $b): void {
                        if ($b > $a) {
                            /** @psalm-check-type-exact $a = int<5, 19> */;
                            /** @psalm-check-type-exact $b = int<6, 20> */;
                        }
                    }

                    /**
                     * @param int<5, max> $a
                     * @param int<min, 20> $b
                     */
                    function lessOrEqual(int $a, int $b): void {
                        if ($a <= $b) {
                            /** @psalm-check-type-exact $a = int<5, 20> */;
                            /** @psalm-check-type-exact $b = int<5, 20> */;
                        }
                    }

                    /**
                     * @param int<5, max> $a
                     * @param int<min, 20> $b
                     */
                    function less(int $a, int $b): void {
                        if ($a < $b) {
                            /** @psalm-check-type-exact $a = int<5, 19> */;
                            /** @psalm-check-type-exact $b = int<6, 20> */;
                        }
                    }

                    /**
                     * @param int<0, max> $min
                     * @return int<0, max>
                     */
                    function asserted(int $min, int $max): int {
                        assert($max >= $min);
                        return $max;
                    }',
            ],
            'intRangeBoundComparisonUsesBoundSetEarlierInCondition' => [
                'code' => '<?php
                    function f(int $a, int $b): void {
                        if ($b > 5 && $a >= $b) {
                            /** @psalm-check-type-exact $a = int<6, max> */;
                        }
                    }',
            ],
            'intRangeBoundComparisonIsNotAppliedToElseBranch' => [
                'code' => '<?php
                    /**
                     * @param int<5, max> $min
                     */
                    function f(int $min, int $max): void {
                        if ($max >= $min) {
                            return;
                        }
                        // $max = 100, $min = 200 ends up here
                        if ($max > 10) {
                            echo "possible";
                        }
                    }',
            ],
            'intRangeBoundComparisonNarrowsBothOperandsWhenFalse' => [
                'code' => '<?php
                    /**
                     * @param int<5, max> $a
                     * @param int<min, 20> $b
                     */
                    function greater(int $a, int $b): void {
                        if ($a > $b) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = int<5, 20> */;
                        /** @psalm-check-type-exact $b = int<5, 20> */;
                    }

                    /**
                     * @param int<5, max> $a
                     * @param int<min, 20> $b
                     */
                    function greaterOrEqual(int $a, int $b): void {
                        if ($a >= $b) {
                        } else {
                            /** @psalm-check-type-exact $a = int<5, 19> */;
                            /** @psalm-check-type-exact $b = int<6, 20> */;
                        }
                    }

                    /**
                     * @param int<5, max> $a
                     * @param int<min, 20> $b
                     */
                    function less(int $a, int $b): void {
                        if ($b < $a) {
                        } else {
                            /** @psalm-check-type-exact $a = int<5, 20> */;
                            /** @psalm-check-type-exact $b = int<5, 20> */;
                        }
                    }

                    /**
                     * @param int<5, max> $a
                     * @param int<min, 20> $b
                     */
                    function lessOrEqual(int $a, int $b): void {
                        if (!($b <= $a)) {
                            /** @psalm-check-type-exact $a = int<5, 19> */;
                            /** @psalm-check-type-exact $b = int<6, 20> */;
                        }
                    }

                    /**
                     * @param int<0, max> $min
                     */
                    function rightSideOfOr(int $min, int $max): void {
                        if ($min > $max || $max === 0) {
                            return;
                        }
                        /** @psalm-check-type-exact $max = int<1, max> */;
                    }

                    /**
                     * @param int<1, 10> $n
                     */
                    function afterLoop(int $n): void {
                        $i = 0;
                        while ($i < $n) {
                            $i++;
                        }
                        /** @psalm-check-type-exact $i = int<1, 10> */;
                    }',
            ],
            'intRangeBoundComparisonWhenFalseKeepsWhatTheBoundCannotFilter' => [
                'code' => '<?php
                    /**
                     * @param int<min, -5> $b
                     */
                    function nullOperand(?int $a, int $b): void {
                        // null <= -5 is true
                        if ($a > $b) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = int<min, -5>|null */;
                    }

                    /**
                     * @param int<0, 5> $b
                     */
                    function floatOperand(float $a, int $b): void {
                        // NAN > $b is false, but so is NAN <= $b
                        if ($a > $b) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = float */;
                    }',
            ],
            'comparisonOfVariablesWithoutBoundsIsUnknownAfterBothBranches' => [
                'code' => '<?php
                    function f(float $a, float $b): void {
                        while (rand(0, 1)) {
                            if ($a > $b) {
                                echo "greater";
                            } else {
                                echo "not greater";
                            }
                        }
                    }

                    function nestedLoops(float $a, float $b): void {
                        while (rand(0, 1)) {
                            while ($a > $b) {
                                $b = (float) rand(0, 10);
                            }
                            if (!($a > $b)) {
                                echo "not greater";
                            }
                            $c = $a > $b ? 1 : 2;
                            echo $c;
                        }
                    }

                    function orWithContinue(float $a, float $b, bool $c): void {
                        while (rand(0, 1)) {
                            if ($a > $b || $c) {
                                continue;
                            }
                            echo "neither";
                        }
                    }

                    function orWithReturn(float $a, float $b, bool $c): void {
                        if ($a > $b || $c) {
                            return;
                        }
                        if ($a > $b) {
                            echo "never, but not known";
                        }
                    }',
            ],
            'intRangeBoundComparisonUsesTheWidestBoundOfAUnion' => [
                'code' => '<?php
                    /**
                     * @param int<5, max>|int<-10, -1> $min
                     */
                    function lowest(int $min, int $max): void {
                        if ($max >= $min) {
                            /** @psalm-check-type-exact $max = int<-10, max> */;
                        }
                    }

                    /**
                     * @param int<min, -5>|int<1, 10> $b
                     */
                    function highest(int $a, int $b): void {
                        if ($a <= $b) {
                            /** @psalm-check-type-exact $a = int<min, 10> */;
                        }
                    }',
            ],
            'intRangeBoundComparisonIgnoresNonIntOperand' => [
                'code' => '<?php
                    /**
                     * @param int<5, max>|null $min
                     */
                    function f(?int $min, int $max): void {
                        if ($max >= $min) {
                            // $max >= null is true for any int
                            if ($max < 0) {
                                echo "possible";
                            }
                        }
                    }',
            ],
            'intRangeBoundComparisonImpliedAssertionIsNotRedundant' => [
                'code' => '<?php
                    /**
                     * @param int<0, max> $a
                     * @param int<1, max> $b
                     */
                    function f(int $a, int $b): void {
                        // implies $b > 0, which is always true, but the condition itself is not
                        if ($a < $b) {
                            echo "possible";
                        }
                    }',
            ],
            'intRangeBoundComparisonFiltersNullOnlyWhenItCannotPass' => [
                'code' => '<?php
                    /**
                     * @param int<5, max> $b
                     */
                    function greater(?int $a, int $b): void {
                        // null > $b is false for any int
                        if ($a > $b) {
                            /** @psalm-check-type-exact $a = int<6, max> */;
                        }
                    }

                    /**
                     * @param int<1, max> $b
                     */
                    function greaterOrEqual(?int $a, int $b): void {
                        // null >= $b is true only for $b = 0
                        if ($a >= $b) {
                            /** @psalm-check-type-exact $a = int<1, max> */;
                        }
                    }

                    /**
                     * @param int<0, max> $b
                     */
                    function greaterOrEqualToZero(?int $a, int $b): void {
                        // null >= 0 is true
                        if ($a >= $b) {
                            /** @psalm-check-type-exact $a = int<0, max>|null */;
                        }
                    }

                    /**
                     * @param int<min, 0> $b
                     */
                    function less(?int $a, int $b): void {
                        // null < -1 is true
                        if ($a < $b) {
                            /** @psalm-check-type-exact $a = int<min, -1>|null */;
                        }
                    }',
            ],
            'intRangeBoundComparisonIsNotATautologyWithComplement' => [
                'code' => '<?php
                    /**
                     * @param int<5, max> $b
                     */
                    function f(int $a, int $b, bool $flag): void {
                        if (($a >= $b || $a < 5) && $flag) {
                            return;
                        }
                        // $a = 10, $b = 20, $flag = true ends up here
                        if ($flag) {
                            echo "reachable";
                        }
                    }',
            ],
            'intRangeBoundComparisonComparedToFalseHasNoComplement' => [
                'code' => '<?php
                    /**
                     * @param int<5, max> $b
                     * @param int<0, max> $c
                     */
                    function inOrClause(int $a, int $b, int $c, bool $flag): void {
                        if (($a >= $b) && (($a >= $c) === false || $flag)) {
                            // $a = 10, $b = 5, $c = 20, $flag = false ends up here
                            if ($flag) {
                                echo "possible";
                            }
                        }
                    }

                    /**
                     * @param int<5, max> $b
                     * @param int<0, max> $c
                     */
                    function inBothClauses(int $a, int $b, int $c, ?string $s): void {
                        if ((($a >= $b) === false || $s !== null) && (!(($a >= $c) === false) || $s !== null)) {
                            // $a = 3, $b = 5, $c = 0, $s = null ends up here
                            /** @psalm-check-type-exact $s = null|string */;
                        }
                    }',
            ],
            'intRangeBoundComparisonWithACallNarrowsTheVariable' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function f(array $names): array {
                        $attrs = ["surname", "firstname", "middlename", "prefix", "suffix"];
                        $pairs = [];

                        for ($i = 0; $i < min(count($names), count($attrs)); $i++) {
                            $pairs[$attrs[$i]] = $names[$i];
                        }

                        $k = rand(0, 10);
                        if (rand(0, 5) > $k) {
                            $smaller = $k;
                        } else {
                            $smaller = null;
                        }

                        return [$pairs, $smaller];
                    }

                    $k = rand(0, 10);
                    $bounded = $k < min(rand(0, 3), 7) ? $k : null;',
                'assertions' => [
                    '$bounded===' => 'int<0, 2>|null',
                ],
            ],
            'intRangeBoundComparisonIgnoresACallThatWritesTheVariable' => [
                'code' => '<?php
                    /** @return int<0, 5> */
                    function change(int &$n): int {
                        $n = 100;
                        return 5;
                    }

                    $j = rand(0, 10);
                    $bounded = $j < change($j) ? $j : null;
                    $k = rand(0, 10);
                    $assigned = $k < ($k = rand(0, 5)) ? $k : null;',
                'assertions' => [
                    '$bounded===' => 'int|null',
                    '$assigned===' => 'int<0, 5>|null',
                ],
            ],
            'intRangeBoundComparisonIgnoresOperandsThatAreNotPlainVariables' => [
                'code' => '<?php
                    /**
                     * @param int<10, 20> $hi
                     * @param int<5, 10> $lo
                     */
                    function assignments(int $hi, int $lo): void {
                        // $hi = 10, $lo = 5 ends up here with $a = 5
                        if (($a = $hi) > ($a = $lo)) {
                            if ($a === 5) {
                                echo "reachable";
                            }
                        }
                    }

                    /** @return int<5, 10> */
                    function change(int &$n): int {
                        $n = -100;
                        return 5;
                    }

                    function byRefCall(int $a): void {
                        $xs = [$a];
                        // byRefCall(20) ends up here with $xs[0] = -100
                        if ($xs[0] > change($xs[0])) {
                            if ($xs[0] < 0) {
                                echo "reachable";
                            }
                        }
                    }

                    /**
                     * @property-read int<5, 10> $magic
                     */
                    final class C {
                        public int $value = 20;

                        public function __get(string $name): int {
                            $this->value = -100;
                            return 5;
                        }
                    }

                    function magicProperty(C $c): void {
                        // reading $c->magic sets $c->value to -100
                        if ($c->value > $c->magic) {
                            if ($c->value < 0) {
                                echo "reachable";
                            }
                        }
                    }',
            ],
            'incrementInComparisonNarrows' => [
                'code' => '<?php
                    /** @param int<1, max> $i */
                    function takesPositive(int $i): void {}

                    /** @param int<min, 0> $i */
                    function takesNonPositive(int $i): void {}

                    /** @param int<6, max> $i */
                    function takesSixOrMore(int $i): void {}

                    /** @param int<min, 5> $i */
                    function takesFiveOrLess(int $i): void {}

                    /** @param int<3, max> $i */
                    function takesThreeOrMore(int $i): void {}

                    function f(int $a, int $b, int $c, int $d): void {
                        if (--$a > 0) {
                            takesPositive($a);
                        } else {
                            takesNonPositive($a);
                        }

                        if (0 < ++$b) {
                            takesPositive($b);
                        }

                        if ($c++ >= 5) {
                            takesSixOrMore($c);
                        } else {
                            takesFiveOrLess($c);
                        }

                        if (3 < $d--) {
                            takesThreeOrMore($d);
                        }
                    }

                    final class A {
                        public int $p = 0;

                        public function inc(): void {
                            if (++$this->p > 0) {
                                takesPositive($this->p);
                            }
                        }
                    }',
            ],
            'postIncrementComparedWithTheLargestInt' => [
                'code' => '<?php
                    function f(int $a, int $b): void {
                        if ($a++ < 9223372036854775807) {}
                        if ($b-- > -9223372036854775807 - 1) {}
                    }',
            ],
            'rangeNarrowedToASingleValueIsThatValue' => [
                'code' => '<?php
                    $i = rand(1, 10);
                    $r = null;
                    if ($i >= 10) {
                        $r = $i;
                    }

                    $j = rand(1, 10);
                    $s = null;
                    if ($j < 2) {
                        $s = $j;
                    }',
                'assertions' => [
                    '$r===' => '10|null',
                    '$s===' => '1|null',
                ],
            ],
            'integrateExistingArrayPositive' => [
                'code' => '<?php
                    /** @return int<5, max> */
                    function getInt()
                    {
                        return 7;
                    }

                    $_arr = ["a", "b", "c"];
                    $a = getInt();
                    $_arr[$a] = 12;',
                'assertions' => [
                    '$_arr===' => "non-empty-array<int<0, 2>|int<5, max>, 'a'|'b'|'c'|12>",
                ],
            ],
            'integrateExistingArrayNegative' => [
                'code' => '<?php
                    /** @return int<min, -1> */
                    function getInt()
                    {
                        return -2;
                    }

                    $_arr = ["a", "b", "c"];
                    $a = getInt();
                    $_arr[$a] = 12;',
                'assertions' => [
                    '$_arr===' => "non-empty-array<int<min, 2>, 'a'|'b'|'c'|12>",
                ],
            ],
            'statementsInLoopAffectsEverything' => [
                'code' => '<?php
                    $remainder = 1;
                    for ($i = 0; $i < 5; $i++) {
                        if ($remainder) {
                            $remainder--;
                        }
                    }',
                'assertions' => [
                    '$remainder===' => 'int<min, 0>',
                ],
            ],
            'IntRangeRestrictWhenUntouched' => [
                'code' => '<?php
                    foreach ([1, 2, 3] as $i) {
                        if ($i > 1) {
                            takesInt($i);
                        }
                    }

                    /** @psalm-param int<2, 3> $i */
                    function takesInt(int $i): void{
                        return;
                    }',
            ],
            'intRangeExpandedByLoop' => [
                'code' => '<?php
                    for ($i = 0; $i < 10; $i++) {
                        takesInt($i);
                    }
                    for (; $i < 20; $i++) {
                        takesInt($i);
                    }

                    /** @psalm-param int<0, 20> $i */
                    function takesInt(int $i): void{
                        return;
                    }',
            ],
            'statementsInLoopPreserveNonNegativeIntRange' => [
                'code' => '<?php
                    $sum = 0;
                    foreach ([-6, 0, 2] as $i) {
                        if ($i > 0) {
                            $sum += $i;
                        }
                    }
                    takesNonNegativeInt($sum);

                    /** @psalm-param int<0, max> $i */
                    function takesNonNegativeInt(int $i): void{
                        return;
                    }',
            ],
            'wrongLoopAssertion' => [
                'code' => '<?php
                    function a(): array {
                        $type_tokens = getArray();

                        for ($i = 0, $l = rand(0,100); $i < $l; ++$i) {
                            if ($i > 0 && rand(0,1)) {
                                continue;
                            }

                            $type_tokens[$i] = "";

                            if ($i > 1) {
                                $type_tokens[$i - 2];
                            }
                        }

                        return [];
                    }

                    /** @return array<int, string> */
                    function getArray(): array {
                        return [];
                    }',
            ],
            'IntRangeContainedInMultipleInt' => [
                'code' => '<?php
                    $_arr = [];

                    foreach ([0, 1] as $i) {
                        $_arr[$i] = 1;
                    }

                    /** @var int<0,1> $j */
                    $j = 0;

                    echo $_arr[$j];',
            ],
            'incrementedIntBelowPhpIntMaxIsContainedInARangeUpToPhpIntMax' => [
                'code' => '<?php
                    /** @param int<2, 9223372036854775807> $i */
                    function takes(int $i): void { echo $i; }

                    function review(int $revision): void {
                        if ($revision < 1 || $revision >= PHP_INT_MAX) {
                            return;
                        }
                        takes($revision + 1);
                    }',
            ],
            'intRangeContainedInARangeUpToPhpIntMaxWithoutALowerBound' => [
                'code' => '<?php
                    /** @param int<min, 9223372036854775807> $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<3, 4> $i */
                    function give(int $i): void { takes($i); }',
            ],
            'intRangeContainedInARangeFromPhpIntMinWithoutAnUpperBound' => [
                'code' => '<?php
                    /** @param int<-9223372036854775808, max> $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<3, 4> $i */
                    function give(int $i): void { takes($i); }',
            ],
            'intRangeContainedInARangeFromPhpIntMin' => [
                'code' => '<?php
                    /** @param int<-9223372036854775808, 10> $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<3, 4> $i */
                    function give(int $i): void { takes($i); }',
            ],
            'intRangeWithoutALowerBoundContainedInARangeFromPhpIntMin' => [
                'code' => '<?php
                    /** @param int<-9223372036854775808, 10> $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<min, 4> $i */
                    function give(int $i): void { takes($i); }',
            ],
            'intRangeWithoutAnUpperBoundContainedInARangeUpToPhpIntMax' => [
                'code' => '<?php
                    /** @param int<3, 9223372036854775807> $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<4, max> $i */
                    function give(int $i): void { takes($i); }',
            ],
            'intContainedInARangeFromPhpIntMinToPhpIntMax' => [
                'code' => '<?php
                    /** @param int<-9223372036854775808, 9223372036854775807> $i */
                    function takes(int $i): void { echo $i; }

                    function give(int $i): void { takes($i); }',
            ],
            'unorderedLiteralsContainAnIntRange' => [
                'code' => '<?php
                    /** @param 5|3|1|4|2|9 $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<2, 5> $i */
                    function give(int $i): void { takes($i); }',
            ],
            'intRangeContainedInLiteralsUpToPhpIntMax' => [
                'code' => '<?php
                    /** @param 9223372036854775806|9223372036854775807 $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<9223372036854775806, 9223372036854775807> $i */
                    function give(int $i): void { takes($i); }',
            ],
            'intRangeWithoutAnUpperBoundContainedInPhpIntMax' => [
                'code' => '<?php
                    /** @param 0|9223372036854775807 $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<9223372036854775807, max> $i */
                    function give(int $i): void { takes($i); }',
            ],
            'intRangeContainedInLiteralsFromPhpIntMin' => [
                'code' => '<?php
                    /** @param -9223372036854775808|-9223372036854775807 $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<-9223372036854775808, -9223372036854775807> $i */
                    function give(int $i): void { takes($i); }',
            ],
            'intRangeWithoutALowerBoundContainedInPhpIntMin' => [
                'code' => '<?php
                    /** @param 0|-9223372036854775808 $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<min, -9223372036854775808> $i */
                    function give(int $i): void { takes($i); }',
            ],
            'modulo' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = getInt();
                    $b = $a % 10;
                    assert($a > 0);
                    $c = $a % 10;
                    $d = $a % $a;',
                'assertions' => [
                    '$b===' => 'int<-9, 9>',
                    '$c===' => 'int<0, 9>',
                    '$d===' => 'int<0, max>',
                ],
            ],
            'minus' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = $b = $d = $e = getInt();
                    assert($a > 5);
                    assert($a <= 10);
                    assert($b > -10);
                    assert($b <= 100);
                    $c = $a - $b;
                    $f = $a - $d;
                    assert($e > 0);
                    $g = $a - $e;
                    ',
                'assertions' => [
                    '$c===' => 'int<-94, 19>',
                    '$f===' => 'int',
                    '$g===' => 'int<min, 9>',
                ],
            ],
            'bits' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = $b = $c = getInt();
                    assert($a > 5);
                    assert($b <= 6);
                    $d = $a ^ $b;
                    $e = $a & $b;
                    $f = $a | $b;
                    $g = $a << $b;
                    $h = $a >> $b;
                    ',
                'assertions' => [
                    '$d===' => 'int',
                    '$e===' => 'int<0, max>',
                    '$f===' => 'int',
                    '$g===' => 'int',
                    '$h===' => 'int',
                ],
            ],
            'UnaryMinus' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = $c = $e = getInt();
                    assert($a > 5);
                    $b = -$a;
                    assert($c > 0);
                    $d = -$c;
                    assert($e > 5);
                    assert($e < 10);
                    $f = -$e;
                    ',
                'assertions' => [
                    '$b===' => 'int<min, -6>',
                    '$d===' => 'int<min, -1>',
                    '$f===' => 'int<-9, -6>',
                ],
            ],
            'countOnKeyedArray' => [
                'code' => '<?php
                    $conf   = [
                       "K",
                       "M",
                       "G",
                    ];
                    $i = count($conf) - 1;
                ',
                'assertions' => [
                    '$i===' => '2',
                ],
            ],
            'intersections' => [
                'code' => '<?php
                    /** @return int<0, 10> */
                    function getInt(): int{ return rand(0, 10); }

                    $a = getInt();
                    $b = -$a;
                    $c = null;
                    if($b === $a){
                        //$b and $a should intersect at 0, so $c should be 0
                        $c = $b;
                    }
                    ',
                'assertions' => [
                    '$c===' => 'int<0, 0>|null',
                ],
            ],
            'minMax' => [
                'code' => '<?php
                    function getInt(): int{return 0;}
                    $a = $b = $c = $d = $e = getInt();
                    assert($b > 10);
                    assert($c < -15);
                    assert($d === 20);
                    assert($e > 0);
                    $f = min($a, $b, $c, $d);
                    $g = min($b, $c, $d);
                    $h = min($d, $e);
                    $i = max($b, $c, $d);
                    $j = max($d, $e);
                    $k = max($e, 40);
                    $l = min($a, ...[$b, $c], $d);
                    $m = max(...[$a, ...[$b, $c]], $d);
                    ',
                'assertions' => [
                    '$f===' => 'int<min, -16>',
                    '$g===' => 'int<min, -16>',
                    '$h===' => 'int<1, 20>',
                    '$i===' => 'int<20, max>',
                    '$j===' => 'int<20, max>',
                    '$k===' => 'int<40, max>',
                    '$l===' => 'int<min, -16>',
                    '$m===' => 'int<20, max>',
                ],
            ],
            'dontCrashOnFalsy' => [
                'code' => '<?php

                    function doAnalysis(): void
                    {
                        /** @var int<3, max> $shuffle_count */
                        $shuffle_count = 1;

                        /** @var list<string> $file_paths */
                        $file_paths = [];

                        /** @var int<0, max> $count */
                        $count = 1;
                        /** @var int<0, max> $middle */
                        $middle = 1;
                        /** @var int<0, max> $remainder */
                        $remainder = 1;


                        for ($i = 0; $i < $shuffle_count; $i++) {
                            for ($j = 0; $j < $middle; $j++) {
                                if ($j * $shuffle_count + $i < $count) {
                                    echo $file_paths[$j * $shuffle_count + $i];
                                }
                            }

                            if ($remainder) {
                                echo $file_paths[$middle * $shuffle_count + $remainder - 1];
                                $remainder--;
                            }
                        }
                    }',
            ],
            'positiveIntToRangeWithInferior' => [
                'code' => '<?php
                    /** @var positive-int $length */
                    $length = 0;

                    if ($length < 8) {
                        throw new \RuntimeException();
                    }',
                'assertions' => [
                    '$length===' => 'int<8, max>',
                ],
            ],
            'nonNegativeIntToRangeWithInferior' => [
                'code' => '<?php
                    /** @var non-negative-int $length */
                    $length = 0;

                    if ($length < 8) {
                        throw new \RuntimeException();
                    }',
                'assertions' => [
                    '$length===' => 'int<8, max>',
                ],
            ],
            'negativeIntToRangeWithSuperior' => [
                'code' => '<?php
                    /** @var negative-int $length */
                    $length = -8;

                    if ($length > -8) {
                        throw new \RuntimeException();
                    }',
                'assertions' => [
                    '$length===' => 'int<min, -8>',
                ],
            ],
            'nonPositiveIntToRangeWithSuperior' => [
                'code' => '<?php
                    /** @var non-positive-int $length */
                    $length = -8;

                    if ($length > -8) {
                        throw new \RuntimeException();
                    }',
                'assertions' => [
                    '$length===' => 'int<min, -8>',
                ],
            ],
            'positiveIntToRangeWithSuperiorOrEqual' => [
                'code' => '<?php
                    /** @var positive-int $length */
                    $length = 0;

                    if ($length >= 8) {
                        throw new \RuntimeException();
                    }',
                'assertions' => [
                    '$length===' => 'int<1, 7>',
                ],
            ],
            'nonNegativeIntToRangeWithSuperiorOrEqual' => [
                'code' => '<?php
                    /** @var non-negative-int $length */
                    $length = 0;

                    if ($length >= 8) {
                        throw new \RuntimeException();
                    }',
                'assertions' => [
                    '$length===' => 'int<0, 7>',
                ],
            ],
            'negativeIntToRangeWithInferiorOrEqual' => [
                'code' => '<?php
                    /** @var negative-int $length */
                    $length = -1;

                    if ($length <= -8) {
                        throw new \RuntimeException();
                    }',
                'assertions' => [
                    '$length===' => 'int<-7, -1>',
                ],
            ],
            'nonPositiveIntToRangeWithInferiorOrEqual' => [
                'code' => '<?php
                    /** @var non-positive-int $length */
                    $length = -1;

                    if ($length <= -8) {
                        throw new \RuntimeException();
                    }',
                'assertions' => [
                    '$length===' => 'int<-7, 0>',
                ],
            ],
            'literalEquality' => [
                'code' => '<?php

                    /** @var string $secret */
                    $length = strlen($secret);
                    if ($length > 16) {
                        throw new Exception("");
                    }

                    assert($length === 1);
                    ',
                'assertions' => [
                    '$length===' => '1',
                ],
            ],
            'PositiveIntCombinedWithIntRange' => [
                'code' => '<?php
                    /** @var positive-int */
                    $int = 1;
                    /** @var array<int<0, max>, int<0, max>> */
                    $_arr = [];

                    $_arr[1] = $int;
                    $_arr[$int] = 2;',
                'assertions' => [
                    '$_arr===' => 'array{1: int<1, max>, ...<int<0, max>, int<0, max>>}',
                ],
            ],
            'nonNegativeIntCombinedWithIntRange' => [
                'code' => '<?php
                    /** @var non-negative-int */
                    $int = 1;
                    /** @var array<int<0, max>, int<0, max>> */
                    $_arr = [];

                    $_arr[0] = 0;
                    $_arr[1] = $int;
                    $_arr[$int] = 2;',
                'assertions' => [
                    '$_arr===' => 'array{0: 0|2, 1: int<0, max>, ...<int<0, max>, int<0, max>>}',
                ],
            ],
            'negativeIntCombinedWithIntRange' => [
                'code' => '<?php
                    /** @var negative-int */
                    $int = -1;
                    /** @var array<int<min, -1>, int<min, -1>> */
                    $_arr = [];

                    $_arr[-1] = $int;
                    $_arr[$int] = -2;',
                'assertions' => [
                    '$_arr===' => 'array{-1: int<min, -1>, ...<int<min, -1>, int<min, -1>>}',
                ],
            ],
            'nonPositiveIntCombinedWithIntRange' => [
                'code' => '<?php
                    /** @var non-positive-int */
                    $int = -1;
                    /** @var array<int<min, 0>, int<min, 0>> */
                    $_arr = [];

                    $_arr[0] = 0;
                    $_arr[-1] = $int;
                    $_arr[$int] = -2;',
                'assertions' => [
                    '$_arr===' => 'array{-1: int<min, 0>, 0: -2|0, ...<int<min, 0>, int<min, 0>>}',
                ],
            ],
            'noErrorPushingBigShapeIntoConstant' => [
                'code' => '<?php
                        class DocComment
                            {
                                private const PSALM_ANNOTATIONS = [
                                    "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "",
                                    "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", "", ""
                                ];
                            }',
                'assertions' => [
                ],
            ],
            'assertionsAndNegationsOnRanges' => [
                'code' => '<?php
                    /** @var int $int */
                    $int = 1;
                    $a = $b = $c = $d = $e = $f = $g = $h = $int;

                    if ($a < 1) {
                        $res1 = $a; //should be int<min, 0>
                        throw new Exception();
                    }

                    $res2 = $a; //should be int<1, max>

                    if ($b > 1) {
                        $res3 = $b; //should be int<2, max>
                        throw new Exception();
                    }

                    $res4 = $b; //should be int<min, 1>

                    if ($c <= 1) {
                        $res5 = $c; //should be int<min, 1>
                        throw new Exception();
                    }

                    $res6 = $c; //should be int<2, max>

                    if ($d >= 1) {
                        $res7 = $d; //should be int<1, max>
                        throw new Exception();
                    }

                    $res8 = $d; //should be int<min, 0>



                    if (1 < $e) {
                        $res9 = $e; //should be int<2, max>
                        throw new Exception();
                    }

                    $res10 = $e; //should be int<min, 1>

                    if (1 > $f) {
                        $res11 = $f; //should be int<min, 0>
                        throw new Exception();
                    }

                    $res12 = $f; //should be int<1, max>

                    if (1 <= $g) {
                        $res13 = $g; //should be int<1, max>
                        throw new Exception();
                    }

                    $res14 = $g; //should be int<min, 0>

                    if (1 >= $h) {
                        $res15 = $h; //should be int<min, 1>
                        throw new Exception();
                    }

                    $res16 = $h; //should be int<2, max>',
                'assertions' => [
                    //'$res1' => 'int<min, 0>',
                    '$res2' => 'int<1, max>',
                    //'$res3' => 'int<2, max>',
                    '$res4' => 'int<min, 1>',
                    //'$res5' => 'int<min, 1>',
                    '$res6' => 'int<2, max>',
                    //'$res7' => 'int<1, max>',
                    '$res8' => 'int<min, 0>',

                    //'$res9' => 'int<2, max>',
                    '$res10' => 'int<min, 1>',
                    //'$res11' => 'int<min, 0>',
                    '$res12' => 'int<1, max>',
                    //'$res13' => 'int<1, max>',
                    '$res14' => 'int<min, 0>',
                    //'$res15' => 'int<min, 1>',
                    '$res16' => 'int<2, max>',

                ],
            ],
            'arraykeyCanBeRange' => [
                'code' => '<?php
                    /**
                     * @param array-key $key
                     * @param positive-int|non-negative-int|negative-int|non-positive-int $expected
                     */
                    function matches($key, int $expected): bool {
                        if ($key !== $expected) {
                            return false;
                        }

                        return true;
                    }',
            ],
            'literalArrayUnpack' => [
                'code' => '<?php
                    /** @var int<0, 5> */
                    $a = 2;
                    /** @var int<6, 10> */
                    $b = 9;

                    /**
                     * @param int<0, 5> $_a
                     * @param int<6, 10> $_b
                     */
                    function foo(int $_a, int $_b): void {}

                    foo(...[$a, $b]);
                ',
            ],
            'minMaxInNamespace' => [
                'code' => '<?php
                    namespace Foo {
                        /**
                         * @param int<0, max> $_a
                         * @param int<min, 0> $_b
                         */
                        function bar(int $_a, int $_b): void {}
                    }
                ',
            ],
            'rangeOverflow' => [
                'code' => '<?php
                    $i = rand(0, 1) ? (int)ceil(1) : "a";
                    if ($i <= 9223372036854775807) {
                        $z = $i;
                    } else {
                        $z = null;
                    }
                ',
                'assertions' => [
                    '$z' => 'int|null|string',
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
            'floatCheckAfterExcludingOverflowIsImpossible' => [
                'code' => '<?php
                    /** @return positive-int */
                    function getPositive(): int { return 1; }

                    function f(): void {
                        $sum = getPositive() + getPositive();
                        if (!is_float($sum)) {
                            if (is_float($sum)) {}
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'negatedFloatCheckOnBoundedAdditionIsRedundant' => [
                'code' => '<?php
                    /** @return int<1, 3> */
                    function getSmall(): int { return 1; }

                    function f(): void {
                        $sum = getSmall() + getSmall();
                        if (!is_float($sum)) {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'truthinessOfIntRangesWithGapsAndNullIsRisky' => [
                'code' => '<?php
                    /** @param int<0, 5>|int<10, 20>|null $limit */
                    function f(?int $limit): void {
                        if (!$limit) {}
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'truthinessOfIntLiteralsAndStringIsRisky' => [
                'code' => '<?php
                    /** @param 0|1|string $a */
                    function f($a): void {
                        if ($a) {}
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison',
            ],
            'comparisonOfAnIntWithPhpIntMaxIsRedundant' => [
                'code' => '<?php
                    final class C {
                        public int $i = 0;
                    }

                    function f(C $c): void {
                        assert($c->i <= PHP_INT_MAX);
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - Type int for $c->i is always <= 9223372036854775807',
            ],
            'comparisonOfAnIntWithPhpIntMinIsRedundant' => [
                'code' => '<?php
                    function f(int $i): void {
                        if (PHP_INT_MIN <= $i) {}
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29 - Type int for $i is always >= -9223372036854775808',
            ],
            'comparisonOfAnIntWithTheValueOfPhpIntMaxIsRedundant' => [
                'code' => '<?php
                    function f(int $i): void {
                        if ($i <= 9223372036854775807) {}
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29 - Type int for $i is always <= 9223372036854775807',
            ],
            'comparisonOfAnIntGreaterThanPhpIntMaxIsImpossible' => [
                'code' => '<?php
                    function f(int $i): void {
                        if ($i > PHP_INT_MAX) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29 - Type int for $i is never > 9223372036854775807',
            ],
            'checkInsideAnOrOfRangesIsRedundant' => [
                'code' => '<?php
                    function f(int $cp): void {
                        if ($cp >= 10 && $cp <= 20 || $cp >= 30 && $cp <= 40 || $cp >= 50 && $cp <= 60) {
                            if ($cp >= 10) {}
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:33 - Type int<10, 20>|int<30, 40>|int<50, 60> for $cp is always >= 10',
            ],
            'checkInsideAnOrOfManyRangesIsImpossible' => [
                'code' => '<?php
                    function f(int $cp): void {
                        if ($cp >= 10 && $cp <= 15 || $cp >= 20 && $cp <= 25 || $cp >= 30 && $cp <= 35
                            || $cp >= 40 && $cp <= 45 || $cp >= 50 && $cp <= 55 || $cp >= 60 && $cp <= 65
                            || $cp >= 70 && $cp <= 75 || $cp >= 80 && $cp <= 85 || $cp >= 90 && $cp <= 95
                            || $cp >= 100 && $cp <= 105 || $cp >= 110 && $cp <= 115 || $cp >= 120 && $cp <= 125
                            || $cp >= 130 && $cp <= 135 || $cp >= 140 && $cp <= 145 || $cp >= 150 && $cp <= 155
                            || $cp >= 160 && $cp <= 165 || $cp >= 170 && $cp <= 175
                        ) {
                            if ($cp > 175) {}
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:33 - Type int<10, 15>|int<20, 25>|int<30, 35>|int<40, 45>|int<50, 55>|int<60, 65>|int<70, 75>|int<80, 175> for $cp is never > 175',
            ],
            'checkInsideAnOrOfManyRangesWithABoundFromAVariableIsImpossible' => [
                'code' => '<?php
                    /**
                     * @param int<10, 15> $lo
                     */
                    function f(int $cp, int $lo): void {
                        if ($cp >= $lo && $cp <= 15 || $cp >= 20 && $cp <= 25 || $cp >= 30 && $cp <= 35
                            || $cp >= 40 && $cp <= 45 || $cp >= 50 && $cp <= 55 || $cp >= 60 && $cp <= 65
                            || $cp >= 70 && $cp <= 75 || $cp >= 80 && $cp <= 85 || $cp >= 90 && $cp <= 95
                            || $cp >= 100 && $cp <= 105 || $cp >= 110 && $cp <= 115 || $cp >= 120 && $cp <= 125
                            || $cp >= 130 && $cp <= 135 || $cp >= 140 && $cp <= 145 || $cp >= 150 && $cp <= 155
                            || $cp >= 160 && $cp <= 165 || $cp >= 170 && $cp <= 175
                        ) {
                            if ($cp > 175) {}
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:33 - Type int<10, 15>|int<20, 25>|int<30, 35>|int<40, 45>|int<50, 55>|int<60, 65>|int<70, 75>|int<80, 175> for $cp is never > 175',
            ],
            'additionOfBoundedRangesCannotOverflowToFloat' => [
                'code' => '<?php
                    /** @return int<1, 3> */
                    function getSmall(): int { return 1; }

                    function f(): int {
                        $s = getSmall() + getSmall();
                        if (is_float($s)) {
                            return 0;
                        }
                        return $s;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'negationOfABoundedSumCannotOverflowToFloat' => [
                'code' => '<?php
                    /** @return int<1, 3> */
                    function getSmall(): int { return 1; }

                    function f(): int {
                        $s = -(getSmall() + getSmall());
                        if (is_float($s)) {
                            return 0;
                        }
                        return $s;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'negationOfANonNegativeIntCannotOverflowToFloat' => [
                'code' => '<?php
                    /** @param int<0, max> $i */
                    function f(int $i): int {
                        $t = -$i;
                        if (is_float($t)) {
                            return 0;
                        }
                        return $t;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'negationOfALowerBoundedIntCannotOverflowToFloat' => [
                'code' => '<?php
                    /** @param int<-5, max> $i */
                    function f(int $i): int {
                        $t = -$i;
                        if (is_float($t)) {
                            return 0;
                        }
                        return $t;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'unaryPlusOfAnIntCannotOverflowToFloat' => [
                'code' => '<?php
                    function f(int $i): int {
                        $t = +$i;
                        if (is_float($t)) {
                            return 0;
                        }
                        return $t;
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'powOfBoundedIntRangesCannotOverflowToFloat' => [
                'code' => '<?php
                    /**
                     * @param int<1, 3> $base
                     * @param int<1, 2> $exponent
                     */
                    function f(int $base, int $exponent): int {
                        $p = $base ** $exponent;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'powOfABoundNotOverflowingCannotOverflowToFloat' => [
                'code' => '<?php
                    /** @param int<1, 3037000499> $base */
                    function f(int $base): int {
                        $p = $base ** 2;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'oddPowOfABoundedNegativeIntRangeCannotOverflowToFloat' => [
                'code' => '<?php
                    /** @param int<-3, -1> $base */
                    function f(int $base): int {
                        $p = $base ** 3;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'evenPowOfABoundedIntRangeOfBothSignsCannotOverflowToFloat' => [
                'code' => '<?php
                    /** @param int<-3, 3> $base */
                    function f(int $base): int {
                        $p = $base ** 2;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'powWithAnExponentOfOneCannotOverflowToFloat' => [
                'code' => '<?php
                    /** @param positive-int $base */
                    function f(int $base): int {
                        $p = $base ** 1;
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'powFunctionWithAnExponentOfOneCannotOverflowToFloat' => [
                'code' => '<?php
                    /** @param positive-int $base */
                    function f(int $base): int {
                        $p = pow($base, 1);
                        if (is_float($p)) {
                            return 0;
                        }
                        return $p;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'castOfANegatedLowerBoundedIntIsRedundant' => [
                'code' => '<?php
                    /** @param int<-5, 5> $i */
                    function f(int $i): int {
                        return (int) -$i;
                    }',
                'error_message' => 'RedundantCastGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Redundant cast',
            ],
            'castOfASubtractionFromAPositiveIntIsRedundant' => [
                'code' => '<?php
                    /** @param positive-int $n */
                    function f(int $n): int {
                        return (int) ($n - 1);
                    }',
                'error_message' => 'RedundantCastGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Redundant cast',
            ],
            'castOfAnAdditionToANonPositiveIntIsRedundant' => [
                'code' => '<?php
                    /** @param int<min, 0> $n */
                    function f(int $n): int {
                        return (int) ($n + 1);
                    }',
                'error_message' => 'RedundantCastGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Redundant cast',
            ],
            'castOfASumOfAPositiveAndANegativeIntIsRedundant' => [
                'code' => '<?php
                    /**
                     * @param positive-int $a
                     * @param negative-int $b
                     */
                    function f(int $a, int $b): int {
                        return (int) ($a + $b);
                    }',
                'error_message' => 'RedundantCastGivenDocblockType',
            ],
            'castOfAProductOfANonNegativeIntAndABitIsRedundant' => [
                'code' => '<?php
                    /**
                     * @param int<0, max> $a
                     * @param int<0, 1> $b
                     */
                    function f(int $a, int $b): int {
                        return (int) ($a * $b);
                    }',
                'error_message' => 'RedundantCastGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Redundant cast',
            ],
            'evenPowerOfANonNegativeIntIsNotPositive' => [
                'code' => '<?php
                    /** @param positive-int $parts */
                    function share(int $parts): int {
                        return intdiv(100, $parts);
                    }

                    function shareOfSquaredLength(string $text): int {
                        return share(strlen($text) ** 2);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:38 - Argument 1 of share expects int<1, max>, but parent type int<0, max> provided',
            ],
            'intRangeOneAboveLiteralsIsNotContained' => [
                'code' => '<?php
                    /** @param 1|2|3|4 $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<1, 5> $i */
                    function give(int $i): void { takes($i); }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'intRangeUpToPhpIntMaxIsNotContainedInPhpIntMax' => [
                'code' => '<?php
                    /** @param 0|9223372036854775807 $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<9223372036854775806, 9223372036854775807> $i */
                    function give(int $i): void { takes($i); }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'intRangeFromPhpIntMinIsNotContainedInPhpIntMin' => [
                'code' => '<?php
                    /** @param 0|-9223372036854775808 $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<-9223372036854775808, -9223372036854775807> $i */
                    function give(int $i): void { takes($i); }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'comparisonBelowTheRangeNamesLessThan' => [
                'code' => '<?php
                    /**
                     * @param int<0, 100> $p
                     */
                    function scope(int $p): void {
                        if ($p < 0) {}
                    }',
                'error_message' => 'never < 0',
            ],
            'comparisonAboveTheRangeNamesGreaterThan' => [
                'code' => '<?php
                    /**
                     * @param int<0, 100> $p
                     */
                    function scope(int $p): void {
                        if ($p > 100) {}
                    }',
                'error_message' => 'never > 100',
            ],
            'comparisonAtMostBelowTheRangeNamesLessThanOrEqualTo' => [
                'code' => '<?php
                    /**
                     * @param int<0, 100> $p
                     */
                    function scope(int $p): void {
                        if ($p <= -1) {}
                    }',
                'error_message' => 'never <= -1',
            ],
            'comparisonAtLeastAboveTheRangeNamesGreaterThanOrEqualTo' => [
                'code' => '<?php
                    /**
                     * @param int<0, 100> $p
                     */
                    function scope(int $p): void {
                        if ($p >= 101) {}
                    }',
                'error_message' => 'never >= 101',
            ],
            'comparisonAtMostBelowAnInferredRangeNamesLessThanOrEqualTo' => [
                'code' => '<?php
                    $p = rand(0, 100);
                    if ($p <= -1) {}',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Type int<0, 100> for $p is never <= -1',
            ],
            'comparisonAtLeastAboveAnInferredRangeNamesGreaterThanOrEqualTo' => [
                'code' => '<?php
                    $p = rand(0, 100);
                    if ($p >= 101) {}',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Type int<0, 100> for $p is never >= 101',
            ],
            'intRangeBoundComparisonImpossible' => [
                'code' => '<?php
                    /**
                     * @param int<5, max> $a
                     * @param int<min, 3> $b
                     */
                    function f(int $a, int $b): void {
                        if ($b >= $a) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'intRangeBoundComparisonImpossibleWhenFalse' => [
                'code' => '<?php
                    function between(int $min, int $max): int {
                        if ($min < 0) {
                            return 0;
                        }
                        if ($min > $max) {
                            return 2;
                        }
                        if ($max < 0) {
                            return 4;
                        }
                        return 5;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Type int<0, max> for $max is never < 0',
            ],
            'comparisonOfACallResultThatNeverHolds' => [
                'code' => '<?php
                    function f(string $s): int {
                        if (strlen($s) < 0) {
                            return 1;
                        }
                        return 2;
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29 - Docblock type int<0, max> is never < 0',
            ],
            'comparisonOfACallResultThatAlwaysHolds' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(array $list): int {
                        if (count($list) >= 0) {
                            return 1;
                        }
                        return 2;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - int<0, max> is always >= 0',
            ],
            'comparisonOfACallResultWithALiteralOnTheLeft' => [
                'code' => '<?php
                    function f(string $s): bool {
                        return 0 > mb_strlen($s);
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - int<0, max> is never < 0',
            ],
            'negatedComparisonOfACallResultThatNeverHolds' => [
                'code' => '<?php
                    function f(string $s): int {
                        if (!(mb_strlen($s) < 0)) {
                            return 1;
                        }
                        return 2;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:31 - int<0, max> is never < 0',
            ],
            'comparisonOfAResultOfAnOperationOnADocblockRangeIsADocblockContradiction' => [
                'code' => '<?php
                    /** @param int<1, 10> $i */
                    function f(int $i): void {
                        if ($i * 2 > 50) {}
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Docblock type int<2, 20> is never > 50',
            ],
            'comparisonOfACallResultWithAClassConstantThatNeverHolds' => [
                'code' => '<?php
                    final class K {
                        const ZERO = 0;

                        public static function f(string $s): bool {
                            return mb_strlen($s) < self::ZERO;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36 - int<0, max> is never < 0',
            ],
            'comparisonOfAClassConstantThatNeverHolds' => [
                'code' => '<?php
                    final class Settings {
                        public const LEVEL = 0;
                    }

                    if (Settings::LEVEL > 1) {
                        echo "c";
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:25 - 0 is never > 1',
            ],
            'comparisonOfAClassConstantThatAlwaysHolds' => [
                'code' => '<?php
                    final class Settings {
                        private const LEVEL = 0;

                        public static function isLow(): bool {
                            return self::LEVEL < 1;
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36 - 0 is always < 1',
            ],
            'comparisonOfAClassConstantOfStaticWithPhpIntMax' => [
                'code' => '<?php
                    final class Settings {
                        public const int LIMIT = 2147483648;

                        public static function check(): void {
                            if (static::LIMIT > PHP_INT_MAX) {}
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33 - Type 2147483648 for static::LIMIT is never > ',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'comparisonOfACallResultWithAVariableThatNeverHolds' => [
                'code' => '<?php
                    function f(string $s): bool {
                        $zero = 0;
                        return mb_strlen($s) < $zero;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - int<0, max> is never < 0',
            ],
            'comparisonOfTwoExpressionsTheirRangesDecide' => [
                'code' => '<?php
                    function f(string $s, string $t): bool {
                        return mb_strlen($s) + 1 > -mb_strlen($t) - 1;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - int<1, max> is always > int<min, -1',
            ],
            'greaterThanPhpIntMaxIsImpossibleForInt' => [
                'code' => '<?php
                    function f(int $value): void {
                        if ($value > 9223372036854775807) {
                            echo $value;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29 - Type int for $value is never > 9223372036854775807',
            ],
            'greaterThanPhpIntMaxIsImpossibleForIntRangeAndLiteral' => [
                'code' => '<?php
                    /** @param int<1, 5>|7 $value */
                    function f(int $value): void {
                        if ($value > 9223372036854775807) {
                            echo $value;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Docblock-defined type 7|int<1, 5> for $value is never > 9223372036854775807',
            ],
            'lessThanPhpIntMinIsImpossibleForInt' => [
                'code' => '<?php
                    function f(int $value): void {
                        if ($value < -9223372036854775807 - 1) {
                            echo $value;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29 - Type int for $value is never < -9223372036854775808',
            ],
            'lessThanPhpIntMinIsImpossibleForIntRangeAndLiteral' => [
                'code' => '<?php
                    /** @param int<-5, 5>|7 $value */
                    function f(int $value): void {
                        if ($value < -9223372036854775807 - 1) {
                            echo $value;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Docblock-defined type 7|int<-5, 5> for $value is never < -9223372036854775808',
            ],
            'notGreaterThanPhpIntMaxIsRedundantForInt' => [
                'code' => '<?php
                    function f(int $value): void {
                        if ($value >= 0) {
                            echo $value;
                        } elseif ($value <= 9223372036854775807) {
                            echo $value;
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:35 - Type int<min, -1> for $value is always <= 9223372036854775807',
            ],
            'intRangeNotContained' => [
                'code' => '<?php
                    /**
                     * @param int<1,12> $a
                     * @return int<-1, 11>
                     * @psalm-suppress LessSpecificReturnStatement
                     */
                    function scope(int $a){
                        return $a;
                    }',
                'error_message' => 'MoreSpecificReturnType',
            ],
            'disjointIntRangeReturned' => [
                'code' => '<?php
                    /**
                     * @param int<-5, 0> $a
                     * @return positive-int
                     */
                    function scope(int $a): int {
                        return $a;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'intRangeAssignedToAPropertyOfAnOverlappingRange' => [
                'code' => '<?php
                    final class Page {
                        /** @var positive-int */
                        public int $size = 10;
                    }

                    /** @param list<string> $items */
                    function resize(Page $page, array $items): void {
                        $page->size = count($items);
                    }',
                'error_message' => 'PropertyTypeCoercion',
            ],
            'intRangeAssignedToAPropertyOfADisjointRange' => [
                'code' => '<?php
                    final class Page {
                        /** @var positive-int */
                        public int $size = 10;
                    }

                    /** @param int<-5, 0> $size */
                    function resize(Page $page, int $size): void {
                        $page->size = $size;
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'intRangeForADisjointRange' => [
                'code' => '<?php
                    /** @param positive-int $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<-5, 0> $i */
                    function give(int $i): void { takes($i); }',
                'error_message' => 'InvalidArgument',
            ],
            'intRangeForLiteralsOutsideOfIt' => [
                'code' => '<?php
                    /** @param 1|2 $i */
                    function takes(int $i): void { echo $i; }

                    /** @param int<3, 9> $i */
                    function give(int $i): void { takes($i); }',
                'error_message' => 'InvalidArgument',
            ],
            'intRangeOrStringForAnOverlappingRange' => [
                'code' => '<?php
                    /** @param positive-int $i */
                    function takes($i): void { echo $i; }

                    /** @param int<0, max>|string $i */
                    function give($i): void { takes($i); }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'returnTypeOfAnOverrideOverlappingTheInheritedRange' => [
                'code' => '<?php
                    interface Sized {
                        /** @return positive-int */
                        public function size(): int;
                    }

                    final class Items implements Sized {
                        /** @return int<0, max> */
                        public function size(): int { return 0; }
                    }',
                'error_message' => 'LessSpecificImplementedReturnType',
            ],
            'arrayKeyOffsetOfAnUnsealedShapeWithLiteralStringKeys' => [
                'code' => '<?php
                    /**
                     * @param array{x: string, ...<literal-string, string>} $names
                     * @param array-key $key
                     */
                    function name(array $names, $key): string { return $names[$key]; }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'literalIntOffsetOfAShape' => [
                'code' => '<?php
                    /**
                     * @param array{0: string, 1: string} $names
                     * @param literal-int $i
                     */
                    function name(array $names, int $i): string { return $names[$i]; }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'intRangeOffsetOverlappingTheKeysOfAnArray' => [
                'code' => '<?php
                    /**
                     * @param array<positive-int, string> $names
                     * @param int<0, max> $i
                     */
                    function name(array $names, int $i): string { return $names[$i]; }',
                'error_message' => 'PossiblyInvalidArrayOffset',
            ],
            'assertOutOfRange' => [
                'code' => '<?php
                    /**
                     * @param int<1, 5> $a
                     */
                    function scope(int $a): void{
                        assert($a === 0);
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'assertRedundantInferior' => [
                'code' => '<?php
                    /**
                     * @param int<min, 5> $a
                     */
                    function scope(int $a): void{
                        assert($a < 10);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'assertRedundantGreaterAtLowerBound' => [
                'code' => '<?php
                    /**
                     * @param int<1, 5> $a
                     */
                    function scope(int $a): void{
                        assert($a > 0);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'assertRedundantGreaterOrEqualAtLowerBound' => [
                'code' => '<?php
                    /**
                     * @param int<1, 5> $a
                     */
                    function scope(int $a): void{
                        assert($a >= 1);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'assertRedundantLessAtUpperBound' => [
                'code' => '<?php
                    /**
                     * @param int<1, 5> $a
                     */
                    function scope(int $a): void{
                        assert($a < 6);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'assertRedundantLessOrEqualAtUpperBound' => [
                'code' => '<?php
                    /**
                     * @param int<1, 5> $a
                     */
                    function scope(int $a): void{
                        assert($a <= 5);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'assertImpossibleInferior' => [
                'code' => '<?php
                    /**
                     * @param int<5, max> $a
                     */
                    function scope(int $a): void{
                        assert($a < 4);
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'maxSpecifiedAsFirst' => [
                'code' => '<?php
                    /**
                     * @param int<max, 0> $a
                     */
                    function scope(int $a){
                        return $a;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'minSpecifiedAsSecond' => [
                'code' => '<?php
                    /**
                     * @param int<0, min> $a
                     */
                    function scope(int $a){
                        return $a;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'unknownConstant' => [
                'code' => '<?php
                    /**
                     * @param int<0, FOO> $a
                     */
                    function scope(int $a){
                        return $a;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'floatAsABoundary' => [
                'code' => '<?php
                    /**
                     * @param int<0, 5.5> $a
                     */
                    function scope(int $a){
                        return $a;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'stringAsABoundary' => [
                'code' => '<?php
                    /**
                     * @param int<0, "bar"> $a
                     */
                    function scope(int $a){
                        return $a;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'minGreaterThanMax' => [
                'code' => '<?php
                    /**
                     * @param int<4, 3> $a
                     */
                    function scope(int $a){
                        return $a;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
        ];
    }
}
