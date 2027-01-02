<?php

declare(strict_types=1);

namespace Psalm\Tests\Loop;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;
use function sort;

use const DIRECTORY_SEPARATOR;

final class DoTest extends TestCase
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
            'doWhileOnlyLeftByABreakAfterAnAssignmentDropsTheTypeBeforeTheLoop' => [
                'code' => '<?php
                    $a = 1;
                    do {
                        $a = 2;
                        break;
                    } while (false);',
                'assertions' => [
                    '$a===' => '2',
                ],
            ],
            'doWhileLeftByABreakOrItsConditionAfterAnAssignmentDropsTheTypeBeforeTheLoop' => [
                'code' => '<?php
                    $a = 1;
                    do {
                        if (rand(0, 1)) {
                            $a = 2;
                            break;
                        }
                        $a = 3;
                    } while (rand(0, 1));',
                'assertions' => [
                    '$a===' => '2|3',
                ],
            ],
            'doWhileLeftByABreakOrItsConditionLeavesTheNegatedConditionOnTheConditionExit' => [
                'code' => '<?php
                    function f(int $a): int {
                        do {
                            if (rand(0, 1)) {
                                $a = 0;
                                break;
                            }
                            $a++;
                        } while ($a < 10);

                        if ($a >= 10) {
                            return 1;
                        }

                        return $a;
                    }

                    function g(int $a): bool {
                        do {
                            if (rand(0, 1)) {
                                $a = 0;
                                break;
                            }
                            $a++;
                        } while ($a < 10);

                        if ($a === 0) {
                            return true;
                        }

                        return $a >= 10;
                    }',
            ],
            'doWhileLeftByABreakOrItsConditionExitsWithTheNegatedCondition' => [
                'code' => '<?php
                    /** @var int $a */
                    $a = 5;
                    do {
                        if (rand(0, 1)) {
                            $a = 0;
                            break;
                        }
                        $a++;
                    } while ($a < 10);',
                'assertions' => [
                    '$a===' => '0|int<10, max>',
                ],
            ],
            'doWhileLeftByABreakOrItsConditionOfANullableExitsWithTheNegatedCondition' => [
                'code' => '<?php
                    /** @var int|null $n */
                    $n = null;
                    do {
                        if ($n === null) {
                            $n = 0;
                            break;
                        }
                        $n = $n + 1;
                    } while ($n < 10);',
                'assertions' => [
                    '$n===' => '0|int<10, max>',
                ],
            ],
            'doWhileLeftByABreakBeforeAnAssignmentKeepsTheTypeBeforeTheLoop' => [
                'code' => '<?php
                    $a = 1;
                    do {
                        if (rand(0, 1)) {
                            break;
                        }
                        $a = 2;
                        if (rand(0, 1)) {
                            break;
                        }
                        $a = 3;
                    } while (rand(0, 1));',
                'assertions' => [
                    '$a===' => '1|2|3',
                ],
            ],
            'doWhileWithABreakAndAConditionNeverTrueLeavesWhatTheIterationAssigned' => [
                'code' => '<?php
                    final class P {
                        public int|string $p = 0;
                    }

                    function variable(?int $d, string $c): void {
                        do {
                            if ($c === "stop") {
                                break;
                            }
                            $d = $c;
                        } while ($d === true);
                        /** @psalm-check-type-exact $d = int|null|string */;
                    }

                    function item(string $c): void {
                        $a = ["k" => 5];
                        do {
                            if ($c === "stop") {
                                break;
                            }
                            $a["k"] = $c;
                        } while ($a["k"] === 7);
                        /** @psalm-check-type-exact $a = array{k: 5|string} */;
                    }

                    function property(P $o, string $c): void {
                        $o->p = 5;
                        do {
                            if ($c === "stop") {
                                break;
                            }
                            $o->p = $c;
                        } while ($o->p === 7);
                        /** @psalm-check-type-exact $o->p = 5|string */;
                    }

                    function nested(?int $d, string $c): void {
                        do {
                            do {
                                if ($c === "stop") {
                                    break;
                                }
                                $d = $c;
                            } while ($d === true);
                            /** @psalm-check-type-exact $d = int|null|string */;
                        } while (rand(0, 1));
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'doWhileWithABreakAndAContinueAndAConditionNeverTrueLeavesWhatTheIterationAssigned' => [
                'code' => '<?php
                    function f(?int $d, string $c): void {
                        do {
                            if ($c === "stop") {
                                break;
                            }
                            if ($c === "next") {
                                $d = [];
                                continue;
                            }
                            $d = $c;
                        } while ($d === true);
                        /** @psalm-check-type-exact $d = array<never, never>|int|null|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'doWhileWithABreakAndAConditionThatMaySkipItsAssignmentLeavesWhatTheIterationAssigned' => [
                'code' => '<?php
                    function f(?int $d, string $c, int $i): void {
                        do {
                            if ($c === "stop") {
                                break;
                            }
                            $d = $c;
                        } while (rand(0, 1) && ($d = $i) === 3);
                        /** @psalm-check-type-exact $d = int|null|string */;
                    }',
            ],
            'doWhileWithABreakThroughAFinallyAndAConditionNeverTrueLeavesWhatTheIterationAssigned' => [
                'code' => '<?php
                    function f(?int $d, string $c): void {
                        do {
                            try {
                                if ($c === "stop") {
                                    break;
                                }
                                $d = $c;
                            } finally {
                                echo 1;
                            }
                        } while ($d === true);
                        /** @psalm-check-type-exact $d = int|null|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'doWhileWithABreakAndABodyThatReturnsLeavesWhatTheBreakHolds' => [
                'code' => '<?php
                    function f(?int $d, string $c): void {
                        do {
                            if ($c === "stop") {
                                $d = false;
                                break;
                            }
                            $d = $c;
                            return;
                        } while (rand(0, 1));
                        /** @psalm-check-type-exact $d = false */;
                    }

                    function g(?int $d, string $c): void {
                        do {
                            if ($c === "stop") {
                                break;
                            }
                            $d = $c;
                            return;
                        } while (rand(0, 1));
                        /** @psalm-check-type-exact $d = int|null */;
                    }',
            ],
            'doWhileLeftByABreakOfAnInnerLoopBeforeAnAssignmentKeepsTheTypeBeforeTheLoop' => [
                'code' => '<?php
                    $a = 1;
                    do {
                        while (rand(0, 1)) {
                            if (rand(0, 1)) {
                                break 2;
                            }
                        }
                        $a = 2;
                        break;
                    } while (false);',
                'assertions' => [
                    '$a===' => '1|2',
                ],
            ],
            'doWhileContinuedBeforeAnAssignmentKeepsTheTypeBeforeTheLoop' => [
                'code' => '<?php
                    $a = 1;
                    do {
                        if (rand(0, 1)) {
                            continue;
                        }
                        $a = 2;
                        break;
                    } while (rand(0, 1));',
                'assertions' => [
                    '$a===' => '1|2',
                ],
            ],
            'whileLeftByABreakAfterAnAssignmentKeepsTheTypeBeforeTheLoop' => [
                'code' => '<?php
                    $a = 1;
                    while (rand(0, 1)) {
                        $a = 2;
                        break;
                    }',
                'assertions' => [
                    '$a===' => '1|2',
                ],
            ],
            'arrayAnItemIsWrittenToInADoWhileIsDefinedAfterIt' => [
                'code' => '<?php
                    do {
                        $array[] = "hello";
                    } while (rand(0, 1));',
                'assertions' => [
                    '$array===' => "non-empty-list<'hello'>",
                ],
            ],
            'variableAssignedBeforeEveryBreakOfADoWhileInsideALoopIsDefinedAfterIt' => [
                'code' => '<?php
                    function pick(): void {
                        foreach ([1, 2] as $_) {
                            do {
                                $picked = rand(0, 5);
                                if ($picked > 2) {
                                    break;
                                }
                            } while (rand(0, 1));
                            /** @psalm-check-type-exact $picked = int<0, 5> */;
                        }
                    }',
            ],
            'doWhileConditionSeesWhatTheBodyNarrowed' => [
                'code' => '<?php
                    final class A { public int $n = 0; }
                    function f(?A $a): void {
                        do {
                            if ($a === null) {
                                return;
                            }
                        } while ($a->n < 5);
                    }',
            ],
            'doWhileConditionAfterAContinueThroughAFinallySeesWhatTheFinallyAssigned' => [
                'code' => '<?php
                    final class A { public int $n = 0; }
                    function f(?A $a): void {
                        do {
                            try {
                                if (rand(0, 1)) {
                                    continue;
                                }
                            } finally {
                                $a = new A();
                            }
                        } while ($a->n < 5);
                    }',
            ],
            'doWhileInsideADoWhileKeepsWhatItsVariablesEndWith' => [
                'code' => '<?php
                    function f(): void {
                        do {
                            do {
                                $previous = rand(0, 1);
                                $count = ($count ?? 0) + 1;
                            } while ($previous);
                            /** @psalm-check-type-exact $previous = 0 */;
                            /** @psalm-check-type-exact $count = int<1, max> */;
                        } while (rand(0, 1));
                    }',
            ],
            'doWhileConditionAssigningAVariableKeepsItsValueAfterTheLoop' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function f(array $list): void {
                        foreach ($list as $_) {
                            do {
                                $n = rand(0, 1);
                            } while ($x = $n);
                            /** @psalm-check-type-exact $x = 0 */;
                        }
                    }',
            ],
            'doWhileConditionOnAnOffsetOfAMixedVariableDoesNotHoldAfterTheLoop' => [
                'code' => '<?php
                    function f(mixed $m): void {
                        do {
                            echo "";
                        } while ($m["x"]);

                        if ($m["x"]) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess'],
                'php_version' => '8.0',
            ],
            'doWhileOffsetOfAMixedVariableAssignedByTheBodyKeepsItsTypeAfterTheLoop' => [
                'code' => '<?php
                    function f(mixed $m): void {
                        do {
                            $m["x"] = rand(0, 1);
                        } while ($m["x"]);

                        $z = $m["x"];
                        /** @psalm-check-type-exact $z = int<0, 1> */
                        echo $z;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAssignment', 'MixedArrayAccess'],
                'php_version' => '8.0',
            ],
            'doWhileBarePostDecrementConditionIsMinusOneAfterTheLoop' => [
                'code' => '<?php
                    $c = 3;
                    do {
                        $c = 0;
                    } while ($c--);
                    $afterLoop = $c;',
                'assertions' => [
                    '$afterLoop===' => '-1',
                ],
            ],
            'doCounterIsAnOffsetUntilTheLimitOfItsCondition' => [
                'code' => <<<'PHP'
                    <?php
                    $letters = ["a", "b", "c"];
                    $i = 0;
                    do {
                        echo $letters[$i];
                        $i++;
                    } while ($i < 3);
                    $j = 2;
                    do {
                        echo $letters[$j];
                        $j--;
                    } while ($j >= 0);
                    $k = 0;
                    do {
                        if ($k === 10) {
                            echo "last";
                        }
                        if ($k < 10) {
                            $k++;
                        }
                    } while (rand(0, 1));
                    PHP,
            ],
            'doCounterStopsAtTheLimitOfItsCondition' => [
                'code' => <<<'PHP'
                    <?php
                    $i = $j = $k = 0;
                    do {
                        $i++;
                    } while ($i < 10);
                    do {
                        echo "a";
                    } while (++$j < 10);
                    do {
                        echo "a";
                    } while ($k++ < 10);
                    PHP,
                'assertions' => [
                    '$i===' => '10',
                    '$j===' => '10',
                    '$k===' => '11',
                ],
            ],
            'doCounterIncrementedThroughAReferenceIsWidened' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $i = 0;
                        $r = &$i;
                        do {
                            $r += rand(1, 3);
                        } while (rand(0, 1));
                        /** @psalm-check-type-exact $i = int<1, max> */;
                    }
                    PHP,
            ],
            'doCounterIncrementedThroughAReferenceInTheConditionIsWidened' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $i = 0;
                        $r = &$i;
                        do {
                            echo "a";
                        } while (($r += rand(1, 3)) < 100);
                        /** @psalm-check-type-exact $i = int<100, max> */;
                    }
                    PHP,
            ],
            'doTypeGoingIntoAByReferenceArgumentReachesTheVariablesItFeeds' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $a = [0];
                        $b = [0];
                        $c = 0;
                        do {
                            $z = 1;
                            $a = $b;
                            array_push($b, $c);
                            $c = "s";
                        } while (rand(0, 1));
                        /** @psalm-check-type-exact $a = list{0: 0, 1?: 's'|0, ...<'s'|0>} */;
                    }
                    PHP,
            ],
            'doChainThroughNestedForeachValuesIsAnalysedUntilItReachesTheFirst' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $a = 0;
                        $b = 0;
                        $c = 0;
                        do {
                            foreach ([$b] as $a) {}
                            foreach ([$c] as $b) {}
                            $c = "s";
                        } while (rand(0, 1));
                        /** @psalm-check-type-exact $a = 0|'s' */;
                    }
                    PHP,
            ],
            'doWhileTrueReturnReadsWhatThePreviousIterationLeft' => [
                'code' => <<<'PHP'
                    <?php
                    function r(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): ?string {
                        $x = null;
                        $z = null;
                        do {
                            if (r()) {
                                /** @psalm-check-type-exact $z = 'a'|null */;
                                return $z;
                            }
                            if (r()) {
                                $x = 'a';
                                continue;
                            }
                            $z = $x;
                        } while (true);
                    }
                    PHP,
            ],
            'doWhileTrueBreakLeavesWhatThePreviousIterationLeft' => [
                'code' => <<<'PHP'
                    <?php
                    function r(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): ?string {
                        $x = null;
                        $z = null;
                        do {
                            if (r()) {
                                break;
                            }
                            if (r()) {
                                $x = 'a';
                                continue;
                            }
                            $z = $x;
                        } while (true);
                        /** @psalm-check-type-exact $z = 'a'|null */;
                        return $z;
                    }
                    PHP,
            ],
            'postDecrementInConditionHoldsTheValueTheLoopExitsWith' => [
                'code' => '<?php
                    $i = 5;
                    do {
                        echo $i;
                    } while ($i-- > 0);',
                'assertions' => [
                    '$i===' => '-1',
                ],
            ],
            'whatIsOnlyAddedToHoldsWhatAnyNumberOfIterationsAdd' => [
                'code' => '<?php
                    $flags = 0;
                    $string = "a";
                    $count = 0;
                    do {
                        $flags ^= rand(0, 1) ? 1 : 4;
                        $string .= "b";
                        $count++;
                    } while (rand(0, 1));
                    /** @psalm-check-type $flags = 0|1|4|5 */;
                    if ($string === "abb") {}
                    if ($flags === 0) {}',
                'assertions' => [
                    '$count===' => 'int<1, max>',
                ],
            ],
            'decrementInConditionReachesZero' => [
                'code' => '<?php
                    /** @param int<5, max> $count */
                    function f(int $count, string $hash): string {
                        do {
                            $hash = strrev($hash);
                        } while (--$count);
                        /** @psalm-check-type-exact $count = 0 */;
                        return $hash;
                    }',
            ],
            'postIncrementInConditionHoldsTheValueTheLoopExitsWith' => [
                'code' => '<?php
                    $i = 5;
                    do {
                        echo $i;
                    } while ($i++ < 10);',
                'assertions' => [
                    '$i===' => '11',
                ],
            ],
            'preIncrementInAConditionThatHoldsOnlyForTheFirstValueExitsWithTheNextOne' => [
                'code' => '<?php
                    $i = 8;
                    do {
                        echo $i;
                    } while (++$i < 10);',
                'assertions' => [
                    '$i===' => '10',
                ],
            ],
            'postDecrementOfAFloatInConditionIsNotNarrowed' => [
                'code' => '<?php
                    $f = 5.0;
                    do {
                        echo $f;
                    } while ($f-- > 0);',
                'assertions' => [
                    '$f===' => 'float',
                ],
            ],
            'doWhileNullCoalesceOfAVariableAssignedLaterInTheBody' => [
                'code' => '<?php
                    function f(): string {
                        do {
                            $s = ($s ?? "") . "x";
                        } while (rand(0, 1));

                        return $s;
                    }',
            ],
            'doWhileVariableAssignedInTheBodyIsDefinedAfterTheLoop' => [
                'code' => '<?php
                    function f(): int {
                        do {
                            $line = rand(0, 1) ? "a" : false;
                            $i = isset($i) ? $i + 1 : 0;
                        } while ($line !== false && $i < 5);

                        return $i;
                    }',
            ],
            'doWhileIntRangeShiftedInAnArrayOffsetIsWidened' => [
                'code' => '<?php
                    function f(): int {
                        $a = ["n" => 0];
                        do {
                            $a["n"] += rand(1, 3);
                        } while ($a["n"] <= 10);
                        /** @psalm-check-type-exact $a = array{n: int<11, 13>} */;
                        return $a["n"];
                    }',
            ],
            'doWhileIntRangeShiftedByEveryIterationIsWidened' => [
                'code' => '<?php
                    function f(): int {
                        $i = 0;
                        do {
                            $i = $i + rand(1, 3);
                        } while ($i <= 10);
                        /** @psalm-check-type-exact $i = int<11, 13> */;
                        return $i;
                    }',
            ],
            'doWhileListExtendedByArrayMergeIsWidened' => [
                'code' => '<?php
                    function f(int $n): int {
                        $l = [1, 2];
                        do {
                            $l = array_merge($l, [3, 4]);
                        } while ($n-- > 0);
                        /** @psalm-check-type-exact $l = list{1, 2, ...<3|4>} */;
                        if (count($l) > 8) {
                            return $l[8];
                        }
                        return 0;
                    }',
            ],
            'doWhileTrueVariableIsWhatTheBreaksLeave' => [
                'code' => '<?php
                    function f(): void {
                        do {
                            $x = rand(0, 1) ? "s" : null;
                            if ($x === null) {
                                continue;
                            }
                            if (rand(0, 1)) {
                                break;
                            }
                        } while (true);
                        /** @psalm-check-type-exact $x = "s" */;
                    }',
            ],
            'doWhileFalseBodyRunsOnce' => [
                'code' => '<?php
                    final class A {
                        public int $v = 0;
                    }
                    /** @param 1 $_i */
                    function one(int $_i): void {}
                    function f(): void {
                        $a = new A();
                        $i = 0;
                        do {
                            echo $a->v;
                            $i++;
                            one($i);
                            if (rand(0, 1)) {
                                continue;
                            }
                            echo $a->v;
                            $a = null;
                        } while (false);
                        one($i);
                        /** @psalm-check-type-exact $a = A|null */;
                    }',
            ],
            'doWhileZeroLeftByABreakRunsOnce' => [
                'code' => '<?php
                    function f(): void {
                        $s = 0;
                        do {
                            /** @psalm-check-type-exact $s = 0 */;
                            if (rand(0, 1)) {
                                $s = "a";
                                break;
                            }
                            $s = 5;
                        } while (0);
                        /** @psalm-check-type-exact $s = "a"|5 */;
                    }',
            ],
            'doWhileFalseForgetsACallWhoseArgumentIsAssignedBeforeABreak' => [
                'code' => '<?php
                    function f(string $s, string $o): int {
                        if (strpos($s, "a") === false) {
                            return 0;
                        }
                        do {
                            if (rand(0, 1)) {
                                $s = $o;
                                break;
                            }
                            echo ".";
                        } while (false);
                        $p = strpos($s, "a");
                        if ($p === false) {
                            return 1;
                        }
                        return $p;
                    }',
            ],
            'doWhileFalseWithAGotoBackInItsBodyMayRunItAgain' => [
                'code' => '<?php
                    function f(): void {
                        $a = null;
                        do {
                            again:
                            if ($a !== null) {
                                echo $a;
                            }
                            $a = "x";
                            if (rand(0, 1)) {
                                goto again;
                            }
                        } while (false);
                    }',
            ],
            'doWhileFalseVariableAFinallyAssignsBeforeAContinueMayBeSetAfterIt' => [
                'code' => '<?php
                    function f(): void {
                        do {
                            try {
                                if (rand(0, 1)) {
                                    continue;
                                }
                                echo ".";
                            } finally {
                                $z = 4;
                            }
                        } while (false);
                        if (isset($z)) {
                            echo $z;
                        }
                    }',
            ],
            'doWhileFalseInsideALoopSeesTheNextIterations' => [
                'code' => '<?php
                    function f(): void {
                        $a = null;
                        $i = 0;
                        while (rand(0, 1)) {
                            do {
                                /** @psalm-check-type-exact $a = "x"|null */;
                                if ($a !== null) {
                                    echo $a;
                                }
                                $a = "x";
                                $i++;
                            } while (false);
                        }
                        /** @psalm-check-type-exact $i = int<0, max> */;
                    }',
            ],
            'loopInsideADoWhileFalseIsStillALoop' => [
                'code' => '<?php
                    function f(): void {
                        $a = null;
                        do {
                            while (rand(0, 1)) {
                                if ($a !== null) {
                                    echo $a;
                                }
                                $a = "x";
                            }
                        } while (false);
                        /** @psalm-check-type-exact $a = "x"|null */;
                    }',
            ],
            'doWhileConditionOnUnsetPropertyIsNotRedundant' => [
                'code' => '<?php
                    class Options {
                        public bool $foo = false;
                    }

                    $options = new Options();

                    if (random_int(0, 1)) {
                        $options->foo = true;
                    }

                    $i = 0;
                    do {
                        echo $i;
                        $i++;
                    } while ($options->foo && $i < 3);',
            ],
            'doWhileConditionAfterContinueBeforeAssignment' => [
                'code' => '<?php
                    do {
                        $run = false;

                        if (time() % 3 === 0) {
                            continue;
                        }

                        $run = true;
                    } while ($run);',
            ],
            'doWhileConditionAfterContinueWithSeveralVars' => [
                'code' => '<?php
                    do {
                        $a = false;
                        $b = 0;

                        if (time() % 3 === 0) {
                            continue;
                        }

                        $a = true;
                        $b = 1;
                    } while ($a || $b === 1);',
            ],
            'doWhileTrue' => [
                'code' => '<?php
                    function ret(): int {
                        do {
                            return 1;
                        } while (true);
                    }',
            ],
            'doWhileVar' => [
                'code' => '<?php
                    $worked = false;

                    do {
                        $worked = true;
                    }
                    while (rand(0,100) === 10);',
                'assertions' => [
                    '$worked' => 'true',
                ],
            ],
            'doWhileVarWithPossibleBreak' => [
                'code' => '<?php
                    $a = false;

                    do {
                        if (rand(0, 1)) {
                            break;
                        }
                        if (rand(0, 1)) {
                            $a = true;
                            break;
                        }
                        $a = true;
                    }
                    while (rand(0,100) === 10);',
                'assertions' => [
                    '$a' => 'bool',
                ],
            ],
            'doWhileVarWithPossibleBreakThatSetsToTrue' => [
                'code' => '<?php
                    $a = false;
                    $b = false;

                    do {
                        $b = true;
                        if (rand(0, 1)) {
                            $a = true;
                            break;
                        }
                        $a = true;
                    }
                    while (rand(0,1));',
                'assertions' => [
                    '$a' => 'true',
                    '$b' => 'true',
                ],
            ],
            'doWhileVarWithPossibleBreakThatMaybeSetsToTrue' => [
                'code' => '<?php
                    $a = false;

                    do {
                        if (rand(0, 1)) {
                            if (rand(0, 1)) {
                                $a = true;
                            }

                            break;
                        }
                        $a = true;
                    }
                    while (rand(0,1));',
                'assertions' => [
                    '$a' => 'bool',
                ],
            ],
            'doWhileVarWithPossibleInitialisingBreakNoInitialDefinition' => [
                'code' => '<?php
                    do {
                        if (rand(0, 1)) {
                            $worked = true;
                            break;
                        }
                        $worked = true;
                    }
                    while (rand(0,100) === 10);',
                'assertions' => [
                    '$worked' => 'true',
                ],
            ],
            'doWhileUndefinedVar' => [
                'code' => '<?php
                    do {
                        $result = (bool) rand(0,1);
                    } while (!$result);',
                'assertions' => [
                    '$result' => 'true',
                ],
            ],
            'doWhileVarAndBreak' => [
                'code' => '<?php
                    /** @return void */
                    function foo(string $b) {}

                    do {
                        if (null === ($a = rand(0, 1) ? "hello" : null)) {
                            break;
                        }

                        foo($a);
                    }
                    while (rand(0,100) === 10);',
            ],
            'doWhileWithNotEmptyCheck' => [
                'code' => '<?php
                    class A {
                        /** @var A|null */
                        public $a;

                        public function __construct() {
                            $this->a = rand(0, 1) ? new A : null;
                        }
                    }

                    function takesA(A $a): void {}

                    $a = new A();
                    do {
                        takesA($a);
                        $a = $a->a;
                    } while ($a);',
                'assertions' => [
                    '$a' => 'null',
                ],
            ],
            'doWhileWithMethodCall' => [
                'code' => '<?php
                    class A {
                        public function getParent(): ?A {
                            return rand(0, 1) ? new A() : null;
                        }
                    }

                    $a = new A();

                    do {
                        $a = $a->getParent();
                    } while ($a);',
                'assertions' => [
                    '$a' => 'null',
                ],
            ],
            'doWhileFirstGood' => [
                'code' => '<?php
                    do {
                        $done = rand(0, 1) > 0;
                    } while (!$done);',
            ],
            'doWhileWithIfException' => [
                'code' => '<?php
                    class A
                    {
                        /**
                         * @var null|A
                         */
                        public $parent;

                        public static function foo(A $a) : void
                        {
                            do {
                                if ($a->parent === null) {
                                    throw new \Exception("bad");
                                }

                                $a = $a->parent;
                            } while (rand(0,1));
                        }
                    }',
            ],
            'doWhileWithIfExceptionOutside' => [
                'code' => '<?php
                    class A
                    {
                        /**
                         * @var null|A
                         */
                        public $parent;

                        public static function foo(A $a) : void
                        {
                            if ($a->parent === null) {
                                throw new \Exception("bad");
                            }

                            do {
                                $a = $a->parent;
                            } while ($a->parent && rand(0, 1));
                        }
                    }',
            ],
            'doWhileDefinedVar' => [
                'code' => '<?php
                    $value = null;
                    do {
                        $count = rand(0, 1);
                        $value = 6;
                    } while ($count);',
            ],
            'doWhileDefinedVarWithPossibleBreak' => [
                'code' => '<?php
                    $value = null;
                    do {
                        if (rand(0, 1)) {
                            break;
                        }
                        $count = rand(0, 1);
                        $value = 6;
                    } while ($count);',
            ],
            'invalidateBothByRefAssignmentsInDo' => [
                'code' => '<?php
                    function foo(?string &$i) : void {}
                    function bar(?string &$i) : void {}

                    $c = null;

                    do {
                        if ($c === null || $c === "" || $c === "0") {
                            foo($c);
                        } else {
                            bar($c);
                        }
                    } while (rand(0, 1));',
            ],
            'doParentCall' => [
                'code' => '<?php
                    class A {
                        /** @return A|false */
                        public function getParent() {
                            return rand(0, 1) ? new A : false;
                        }
                    }

                    $a = new A();

                    do {
                        $a = $a->getParent();
                    } while ($a !== false);',
            ],
            'doCallInWhile' => [
                'code' => '<?php
                    class A {
                        public function getParent() : ?A {
                            return rand(0, 1) ? new A : null;
                        }
                    }

                    $a = new A();
                    $i = 0;
                    do {
                        $i++;
                    } while ($a = $a->getParent());',
            ],
            'doWithContinue' => [
                'code' => '<?php
                    do {
                        if (rand(0, 1)) {
                            continue;
                        }
                    } while (rand(0, 1));',
            ],
            'noEmptyArrayAccessComplaintInsideDo' => [
                'code' => '<?php
                    $foo = [];
                    do {
                        if (isset($foo["bar"])) {}
                        $foo["bar"] = "bat";
                    } while (rand(0, 1));',
            ],
            'noRedundantConditionAfterDoWhile' => [
                'code' => '<?php
                    $i = 5;
                    do {} while (--$i > 0);
                    echo $i === 0;',
            ],
            'doWhileNonInfinite' => [
                'code' => '<?php
                    function foo(): int {
                        do {
                            $value = mt_rand(0, 10);
                            if ($value > 5) continue;
                            break;
                        } while (true);

                        return $value;
                    }',
            ],
            'doNoRedundant' => [
                'code' => '<?php
                    class Event {}

                    function fetchEvent(): ?Event {
                        return rand(0, 1) ? new Event() : null;
                    }

                    function nextEvent(bool $c): void {
                        do {
                            $e = fetchEvent();
                        } while ($c && $e);
                    }',
            ],
            'doConditionInWhileAndIfWithSingleVar' => [
                'code' => '<?php
                    $b = !!rand(0, 1);

                    do {
                        if (!$b) {
                           $b = !rand(0, 1);
                        }
                    } while (!$b);',
                'assertions' => [
                    '$b' => 'true',
                ],
            ],
            'doConditionInWhileAndIfWithTwoVars' => [
                'code' => '<?php
                    $b = !!rand(0, 1);

                    do {
                        $s = rand(0, 1);
                        if (!$b && $s) {}
                    } while (!$b && $s);

                    if ($b) {}',
            ],
            'regularAssignmentInsideDo' => [
                'code' => '<?php
                    do {
                        $code = rand(0, 1);
                        echo "here";
                    } while ($code === 1);',
            ],
            'destructuringAssignmentInsideDo' => [
                'code' => '<?php
                    do {
                        [$code] = [rand(0, 1)];
                        echo "here";
                    } while ($code === 1);',
            ],
            'doWhileConditionAssignmentKeepsTheAssignedTypeAfterTheLoop' => [
                'code' => '<?php
                    function fetchError(): ?stdClass {
                        return rand(0, 1) ? new stdClass() : null;
                    }

                    $try = 0;
                    do {
                        $try++;
                    } while ((null !== $error = fetchError()) && $try < 3);

                    $result = $error;

                    if (null !== $error) {
                        echo "failed";
                    }',
                'assertions' => [
                    '$result===' => 'null|stdClass',
                ],
            ],
            'doWhileConditionAssignmentAfterTheFirstOperandMayBeSkipped' => [
                'code' => '<?php
                    function fetchError(): ?stdClass {
                        return rand(0, 1) ? new stdClass() : null;
                    }

                    $try = 0;
                    $error = null;
                    do {
                        $try++;
                    } while ($try < 3 && null !== ($error = fetchError()));

                    $result = $error;',
                'assertions' => [
                    '$result===' => 'null|stdClass',
                ],
            ],
            'doWhileConditionAssignmentIsNarrowedWhenTheLoopEndsOnIt' => [
                'code' => '<?php
                    function fetchError(): ?stdClass {
                        return rand(0, 1) ? new stdClass() : null;
                    }

                    do {
                        $x = 1;
                    } while (null !== ($error = fetchError()));

                    $result = $error;',
                'assertions' => [
                    '$result===' => 'null',
                ],
            ],
            'doWhileConditionAssignmentInAnOrOperandEndsAsFalsy' => [
                'code' => '<?php
                    function fetchError(): ?stdClass {
                        return rand(0, 1) ? new stdClass() : null;
                    }

                    $try = 0;
                    do {
                        $try++;
                    } while (($error = fetchError()) || $try < 3);

                    $result = $error;',
                'assertions' => [
                    '$result===' => 'null',
                ],
            ],
            'doWhileConditionAssignmentInTheRightOperandOfAnOrIsDefinedAfterTheLoop' => [
                'code' => '<?php
                    function g(): string {
                        return "abc";
                    }
                    function f(): string {
                        do {
                            echo ".";
                        } while (rand(0, 1) || strlen($s = g()) > 3);
                        return $s;
                    }',
            ],
            'doWhileContinuedConditionAssignmentIsDefinedAfterTheLoop' => [
                'code' => '<?php
                    function g(): string {
                        return "abc";
                    }
                    function f(): string {
                        do {
                            if (rand(0, 1)) {
                                continue;
                            }
                            echo ".";
                        } while (strlen($s = g()) > 3);
                        return $s;
                    }',
            ],
            'doWhileContinuedConditionAssignmentInTheRightOperandOfAnOrIsDefinedAfterTheLoop' => [
                'code' => '<?php
                    function g(): string {
                        return "abc";
                    }
                    function f(): string {
                        do {
                            if (rand(0, 1)) {
                                continue;
                            }
                            echo ".";
                        } while (rand(0, 1) || strlen($s = g()) > 3);
                        return $s;
                    }',
            ],
            'doWhileConditionAssignmentInInstanceofKeepsTheAssignedType' => [
                'code' => '<?php
                    function fetchError(): ?stdClass {
                        return rand(0, 1) ? new stdClass() : null;
                    }

                    do {
                        $x = 1;
                    } while (($error = fetchError()) instanceof stdClass && rand(0, 1));

                    $result = $error;',
                'assertions' => [
                    '$result===' => 'null|stdClass',
                ],
            ],
            'doWhileConditionAssignmentInAFunctionCallKeepsTheAssignedType' => [
                'code' => '<?php
                    function fetchError(): ?stdClass {
                        return rand(0, 1) ? new stdClass() : null;
                    }

                    $try = 0;
                    do {
                        $try++;
                    } while (!is_null($error = fetchError()) && $try < 3);

                    $result = $error;',
                'assertions' => [
                    '$result===' => 'null|stdClass',
                ],
            ],
            'doWhileConditionAssignmentOfAVariableAssignedInTheBody' => [
                'code' => '<?php
                    function fetchError(): ?stdClass {
                        return rand(0, 1) ? new stdClass() : null;
                    }

                    $error = 5;
                    $try = 0;
                    do {
                        $error = 6;
                        $try++;
                    } while ($try < 3 && null !== ($error = fetchError()));

                    $result = $error;',
                'assertions' => [
                    '$result===' => '6|null|stdClass',
                ],
            ],
            'doWhileConditionAssignmentToAPropertyKeepsTheAssignedType' => [
                'code' => '<?php
                    function fetchError(): ?stdClass {
                        return rand(0, 1) ? new stdClass() : null;
                    }

                    $o = new stdClass();
                    $o->error = null;
                    do {
                        $x = 1;
                    } while ((null !== $o->error = fetchError()) && rand(0, 1));

                    $result = $o->error;',
                'assertions' => [
                    '$result===' => 'null|stdClass',
                ],
            ],
            'doWhileConditionOnVariableIncrementedAfterIt' => [
                'code' => '<?php
                    $v = 0;
                    do {
                        $foo = "a";
                        if ($v > 0) {
                            $foo .= sprintf("_%02d", $v);
                        }
                        $v++;
                    } while (rand(1, 10) < 5);

                    echo $foo;',
            ],
            'doWhileUsesVariableIncrementedAfterTheCondition' => [
                'code' => '<?php
                    $i = 0;
                    do {
                        if ($i > 0) {
                            echo $i;
                        }
                        $i++;
                    } while ($i < 10);',
            ],
            'doWhileBodyWithoutAssignmentRunsBeforeTheCondition' => [
                'code' => '<?php
                    function f(?int $a): void {
                        do {
                            if ($a === null) {
                                echo "null";
                            }
                        } while ($a !== null && rand(0, 1) > 5);
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'doWhileBodyWithoutAssignmentThenNegatedCondition' => [
                'code' => '<?php
                    $a = rand(0, 1) ? null : rand();
                    do {
                        echo (string) $a;
                    } while ($a === null);
                    $b = rand(0, 1) ? null : rand(0, 10);
                    do {
                        echo (string) $b;
                    } while ($b !== null && $b > 5);',
                'assertions' => [
                    '$a===' => 'int<0, max>',
                    '$b===' => 'int<0, 5>|null',
                ],
            ],
            'doWhileConditionOnMixedOffsetSaysNothingOnceNegated' => [
                'code' => '<?php
                    /** @var mixed $m */
                    $m = json_decode("[]");
                    $a = rand(0, 1) ? null : rand();
                    do {
                        echo "";
                    } while ($a !== null && $m["x"]);
                    /** @var mixed $n */
                    $n = json_decode("[]");
                    $b = rand(0, 1) ? null : rand();
                    do {
                        $b = $b;
                    } while ($b !== null && $n["x"]);',
                'assertions' => [
                    '$a===' => 'int<0, max>|null',
                    '$b===' => 'int<0, max>|null',
                ],
                'ignored_issues' => ['MixedArrayAccess'],
            ],
            'doWhileConditionOnAnOffsetOfAVariableMixedBeforeTheLoopHoldsOnceNegated' => [
                'code' => '<?php
                    /** @return array{id: ?string} */
                    function row(): array {
                        return ["id" => null];
                    }
                    function f(mixed $row): string {
                        echo gettype($row);
                        do {
                            $row = row();
                        } while ($row["id"] === null);
                        return $row["id"];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'doWhileConditionOnAnOptionalOffsetHoldsNoMoreOnceTheLoopIsLeft' => [
                'code' => '<?php
                    /** @return array{items: list<int>, next?: string} */
                    function fetchPage(int $page): array {
                        return ["items" => [$page], "next" => "b"];
                    }

                    function import(): void {
                        $pages = 0;
                        do {
                            $page = fetchPage($pages++);
                        } while ($pages < 5 && isset($page["next"]));

                        if (($page["next"] ?? null) === null) {
                            echo "that was the last page";
                        }
                    }',
            ],
            'doWhileConditionOnAnOptionalOffsetKnownBeforeTheLoopHoldsNoMoreOnceTheLoopIsLeft' => [
                'code' => '<?php
                    /** @return array{items: list<int>, next?: string} */
                    function fetchPage(int $page): array {
                        return ["items" => [$page], "next" => "b"];
                    }

                    function import(): void {
                        $pages = 0;
                        $page = fetchPage($pages++);
                        if (!isset($page["next"])) {
                            return;
                        }
                        do {
                            $page = fetchPage($pages++);
                        } while ($pages < 5 && isset($page["next"]));

                        if (($page["next"] ?? null) === null) {
                            echo "that was the last page";
                        }
                    }',
            ],
            'doWhileConditionOnAnOffsetAssignedBeforeTheLoopHoldsNoMoreOnceTheLoopIsLeft' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function fetch(): array {
                        return [];
                    }

                    $a = fetch();
                    $a["k"] = 1;
                    do {
                        $a = fetch();
                    } while (rand(0, 1) && isset($a["k"]));
                    $b = $a["k"] ?? null;',
                'assertions' => [
                    '$b===' => 'int|null',
                ],
            ],
            'doWhileConditionOnAPropertyKnownBeforeTheLoopHoldsNoMoreOnceTheLoopIsLeft' => [
                'code' => '<?php
                    class Node {
                        public ?Node $parent = null;
                        public ?string $name = null;
                    }

                    function f(Node $node, bool $skip): void {
                        if ($node->name === null) {
                            return;
                        }
                        do {
                            $node = $node->parent ?? $node;
                            if ($skip) {
                                continue;
                            }
                            echo "";
                        } while (rand(0, 1) && $node->name !== null);

                        if ($node->name === null) {
                            echo "unnamed";
                        }
                    }',
            ],
            'doWhileConditionThatMayClearAnArrayForgetsItsOffsetOnceTheLoopIsLeft' => [
                'code' => '<?php
                    /** @param-out array<string, int> $a */
                    function clear(array &$a): bool {
                        $a = [];
                        return true;
                    }

                    /** @var array<string, int> */
                    $a = [];
                    $a["k"] = 1;
                    do {
                        $a["k"] = 5;
                        if (rand(0, 1)) {
                            break;
                        }
                    } while (rand(0, 1) && clear($a) && rand(0, 1));
                    $b = $a["k"] ?? null;',
                'assertions' => [
                    '$b===' => 'int|null',
                ],
            ],
            'doWhileConditionOnAnOffsetNotSetHoldsNoMoreOnceTheLoopIsLeft' => [
                'code' => '<?php
                    /** @var array<string, int> */
                    $a = [];
                    do {
                        echo "";
                    } while (!isset($a["k"]) && rand(0, 1));
                    $b = $a["k"] ?? null;',
                'assertions' => [
                    '$b===' => 'int|null',
                ],
            ],
            'doWhileBodyThatAlwaysBreaksNeverEvaluatesTheCondition' => [
                'code' => '<?php
                    function f(string $s): void {
                        do {
                            $s = null;
                            break;
                        } while (strlen($s) === 2);
                    }',
            ],
            'doWhileWithContinueIsLeftWhenItsConditionIsFalse' => [
                'code' => '<?php
                    $a = rand(0, 1) ? null : rand();
                    do {
                        if (rand(0, 1)) {
                            continue;
                        }
                        echo "";
                    } while ($a === null);
                    $b = null;
                    do {
                        if (rand(0, 1)) {
                            $b = 5;
                            continue;
                        }
                        $b = null;
                    } while ($b === null);',
                'assertions' => [
                    '$a===' => 'int<0, max>',
                    '$b===' => '5',
                ],
            ],
            'doWhileConditionAfterAContinueIsNotSettledByWhatTheEndOfTheBodySays' => [
                'code' => '<?php
                    function f(?string $a, ?string $b): void {
                        do {
                            if (rand(0, 1)) {
                                continue;
                            }
                            if ($a === null && $b === null) {
                                throw new Exception();
                            }
                        } while ($a === null && $b === null);
                    }',
            ],
            'doWhileVarAssignedBeforeContinueIsDefinedAfterTheLoop' => [
                'code' => '<?php
                    function f(): void {
                        do {
                            if (rand(0, 1)) { $z = 1; continue; }
                            $z = 2;
                        } while (rand(0, 1));
                        echo $z;
                    }',
            ],
            'doWhileVarAssignedBeforeContinueAndAtTheEndOfTheBody' => [
                'code' => '<?php
                    do {
                        if (rand(0, 1)) {
                            $z = 1;
                            continue;
                        }
                        $z = 2;
                    } while (rand(0, 1));',
                'assertions' => [
                    '$z===' => '1|2',
                ],
            ],
            'doWhileVarAssignedBeforeTheContinueOfABodyEndingInAThrow' => [
                'code' => '<?php
                    function f(): int {
                        do {
                            if (rand(0, 1)) {
                                $z = 1;
                                continue;
                            }
                            throw new Exception();
                        } while (rand(0, 1));

                        return $z;
                    }',
            ],
            'doWhileVarAssignedBeforeContinue2OfANestedLoop' => [
                'code' => '<?php
                    do {
                        foreach ([1, 2] as $_) {
                            if (rand(0, 1)) {
                                $z = 1;
                                continue 2;
                            }
                        }
                        $z = 2;
                    } while (rand(0, 1));',
                'assertions' => [
                    '$z===' => '1|2',
                ],
            ],
            'doWhileVarAssignedBeforeContinueIsNarrowedByTheCondition' => [
                'code' => '<?php
                    do {
                        if (rand(0, 1)) {
                            $z = null;
                            continue;
                        }
                        $z = 2;
                    } while ($z === null);',
                'assertions' => [
                    '$z===' => '2',
                ],
            ],
            'doWhileInALoopVarAssignedBeforeContinue' => [
                'code' => '<?php
                    function f(): int {
                        $sum = 0;
                        foreach ([1, 2] as $_) {
                            do {
                                if (rand(0, 1)) {
                                    $z = 1;
                                    continue;
                                }
                                $z = 2;
                            } while (rand(0, 1));

                            $sum += $z;
                        }

                        return $sum;
                    }',
            ],
            'doWhileVarPossiblyDefinedBeforeIsAssignedBeforeContinue' => [
                'code' => '<?php
                    function f(): int {
                        if (rand(0, 1)) {
                            $z = 0;
                        }
                        do {
                            if (rand(0, 1)) {
                                $z = 1;
                                continue;
                            }
                            $z = 2;
                        } while (rand(0, 1));

                        return $z;
                    }',
            ],
            'doWhileVarDefinedBeforeIsAssignedBeforeContinue' => [
                'code' => '<?php
                    /** @param list<int> $xs */
                    function f(array $xs): int {
                        $v = "s";
                        $i = 0;
                        do {
                            $v = $xs[$i] ?? 0;
                            $i++;
                            if ($v > 2) {
                                continue;
                            }
                            echo $v;
                        } while ($i < 10);

                        return $v;
                    }',
            ],
            'doWhileVarDefinedBeforeIsAssignedBeforeContinueAndAtTheEndOfTheBody' => [
                'code' => '<?php
                    $v = "s";
                    do {
                        if (rand(0, 1)) {
                            $v = 1;
                            continue;
                        }
                        $v = 2;
                    } while (rand(0, 1));',
                'assertions' => [
                    '$v===' => '1|2',
                ],
            ],
            'doWhileVarDefinedBeforeIsAssignedBeforeContinue2OfANestedLoop' => [
                'code' => '<?php
                    $v = "s";
                    do {
                        $v = 1;
                        foreach ([1, 2] as $_) {
                            if (rand(0, 1)) {
                                $v = 2;
                                continue 2;
                            }
                        }
                    } while (rand(0, 1));',
                'assertions' => [
                    '$v===' => '1|2',
                ],
            ],
            'doWhileVarDefinedBeforeIsAssignedBeforeContinueAndNarrowedByTheCondition' => [
                'code' => '<?php
                    $a = null;
                    do {
                        $a = rand(0, 1) ? ["k" => 1] : [];
                        if (rand(0, 1)) {
                            continue;
                        }
                        echo "";
                    } while (!isset($a["k"]));',
                'assertions' => [
                    '$a===' => 'array{k: 1}',
                ],
            ],
            'doWhileReferenceToAVarDefinedBeforeIsAssignedBeforeContinue' => [
                'code' => '<?php
                    $v = "s";
                    $r = &$v;
                    do {
                        $r = 1;
                        if (rand(0, 1)) {
                            continue;
                        }
                        echo "";
                    } while (rand(0, 1));',
                'assertions' => [
                    '$v===' => '1',
                ],
            ],
            'doWhileVarDefinedBeforeIsAssignedAfterContinue' => [
                'code' => '<?php
                    $v = "s";
                    do {
                        if (rand(0, 1)) {
                            continue;
                        }
                        $v = 1;
                    } while (rand(0, 1));',
                'assertions' => [
                    '$v===' => "'s'|1",
                ],
            ],
            'doWhilePropertyNotAssignedBeforeOneOfTheContinuesKeepsItsType' => [
                'code' => '<?php
                    final class C {
                        public ?int $p = null;
                    }

                    function f(C $c): void {
                        do {
                            if (rand(0, 1)) {
                                $c->p = 1;
                                continue;
                            }
                            if (rand(0, 1)) {
                                continue;
                            }
                            $c->p = 2;
                        } while (rand(0, 1));

                        if ($c->p === null) {
                            echo "null";
                        }
                    }',
            ],
            'doWhilePropertyAssignedBeforeContinueAndAtTheEndOfTheBody' => [
                'code' => '<?php
                    final class C {
                        public ?int $p = null;
                    }

                    function f(C $c): int {
                        do {
                            if (rand(0, 1)) {
                                $c->p = 1;
                                continue;
                            }
                            $c->p = 2;
                        } while (rand(0, 1));

                        return $c->p;
                    }',
            ],
        ];
    }

    private const FIRST_ITERATION_CODE = <<<'PHP'
        <?php
        function castFirst(): void {
            $x = new stdClass();
            do {
                echo (string) $x;
                $x = 'a';
            } while (rand(0, 1));
        }

        function callFirst(): void {
            $x = 5;
            do {
                echo $x();
                $x = static fn(): int => 1;
            } while (rand(0, 1));
        }

        /** @param list<string> $l */
        function offsetFirst(array $l): void {
            $i = new stdClass();
            do {
                echo $l[$i];
                $i = 0;
            } while (rand(0, 1));
        }

        function inANestedDo(): void {
            $x = new stdClass();
            do {
                do {
                    echo (string) $x;
                } while (rand(0, 1));
                $x = 'a';
            } while (rand(0, 1));
        }

        function inALoopBody(): void {
            while (rand(0, 1)) {
                $x = new stdClass();
                do {
                    echo (string) $x;
                    $x = 'a';
                } while (rand(0, 1));
            }
        }

        function readBeforeTheAssignment(): void {
            do {
                if (rand(0, 1)) {
                    echo $w;
                }
                $w = 1;
            } while (rand(0, 1));
        }

        /** @param list<string> $existing */
        function impossibleInTheFirstIteration(array $existing): string {
            $counter = 0;
            do {
                $id = rand(0, 1) . ($counter === 0 ? '' : '-' . (string) $counter);
                $counter++;
            } while (in_array($id, $existing, true));
            return $id;
        }

        function impossibleInTheFirstIterationAndInvalidLater(): void {
            $s = null;
            do {
                if ($s !== null) {
                    echo (string) $s;
                }
                $s = new stdClass();
            } while (rand(0, 1));
        }

        final class C {
            public ?C $n = null;
            public int $v = 0;
        }

        function inAChainOfFetches(C $c): void {
            $x = null;
            do {
                echo $x->n->n->v;
                $x = $c;
            } while (rand(0, 1));
        }

        function inAClosureCapturingByReference(): void {
            $x = new stdClass();
            do {
                $f = static function () use (&$x): void {
                    echo (string) $x;
                };
                $x = 'a';
                $f();
            } while (rand(0, 1));
        }

        function inAnArrowFunction(): void {
            $x = new stdClass();
            do {
                $f = static fn(): string => (string) $x;
                $x = 'a';
                if (rand(0, 1)) {
                    echo $f();
                }
            } while (rand(0, 1));
        }

        function inTheArgumentOfAnAnonymousClass(): void {
            $x = new stdClass();
            do {
                $o = new class ((string) $x) {
                    public function __construct(string $_s) {}
                };
                $x = 'a';
            } while (rand(0, 1));
        }

        final class Row {
            public int $id = 0;
        }

        function inABranchOnlyTakenAfterTheFirstIteration(): void {
            $first = true;
            $last = null;
            do {
                if (!$first) {
                    echo $last->id;
                }
                $first = false;
                $last = new Row();
            } while (rand(0, 1));
        }

        function inAnOperandOnlyEvaluatedAfterTheFirstIteration(int $count): void {
            $last = null;
            do {
                echo $count > 1 ? $last->id : 0;
                $last = new Row();
                $count++;
            } while (rand(0, 1));
        }

        function afterAContinueInTheFirstIteration(): void {
            $first = true;
            $last = null;
            do {
                if ($first) {
                    $first = false;
                    $last = new Row();
                    continue;
                }
                echo $last->id;
                $last = new Row();
            } while (rand(0, 1));
        }

        /** @param list<int> $l */
        function afterAContinueOfANestedLoopOrAReturnOfAClosure(array $l): void {
            $x = new stdClass();
            do {
                foreach ($l as $i) {
                    if ($i) {
                        continue;
                    }
                }
                $f = static function (): int {
                    return 1;
                };
                echo (string) $x;
                $x = 'a';
            } while (rand(0, 1));
        }

        function afterAContinueInATry(): void {
            $first = true;
            $last = null;
            do {
                try {
                    if ($first) {
                        $first = false;
                        $last = new Row();
                        continue;
                    }
                    echo $last->id;
                    $last = new Row();
                } finally {
                    echo 1;
                }
            } while (rand(0, 1));
        }

        function inTheArgumentOfANullsafeCall(): void {
            $o = null;
            $x = new stdClass();
            do {
                $o?->format((string) $x);
                $x = 'a';
                $o = new DateTime();
            } while (rand(0, 1));
        }

        function afterAThrowOrABreak(bool $ok): void {
            $x = new stdClass();
            do {
                if (!$ok) {
                    throw new Exception();
                }
                if (rand(0, 1)) {
                    break;
                }
                echo (string) $x;
                $x = 'a';
            } while (rand(0, 1));
        }

        function inTheFirstConditionOfAMatch(): void {
            $x = new stdClass();
            do {
                echo match (true) {
                    (string) $x === 'a' => 1,
                    default => 2,
                };
                $x = 'a';
            } while (rand(0, 1));
        }

        function inTheSecondConditionOfTheFirstMatchArm(): void {
            $c = true;
            $x = new stdClass();
            do {
                echo match (true) {
                    $c, (string) $x === 'a' => 1,
                    default => 2,
                };
                $c = (bool) rand(0, 1);
                $x = 'a';
            } while (rand(0, 1));
        }

        function afterAContinueOrABreakInANestedDo(): void {
            $c = true;
            $x = new stdClass();
            do {
                do {
                    if ($c) {
                        $c = false;
                        continue;
                    }
                    echo (string) $x;
                } while (rand(0, 1));
                do {
                    if (rand(0, 1)) {
                        break;
                    }
                    echo (string) $x;
                } while (rand(0, 1));
                $x = 'a';
            } while (rand(0, 1));
        }

        final class Chain {
            public function next(): Chain {
                return $this;
            }

            public function take(string $_s): void {}

            public static function make(string $_s): void {}
        }

        function inANullsafeChain(): void {
            $c = null;
            $x = new stdClass();
            do {
                $c?->next()->take((string) $x);
                $c?->next()::make((string) $x);
                $x = 'a';
                $c = new Chain();
            } while (rand(0, 1));
        }

        function inTheConditionOfANestedDoItsBodyMayLeave(): void {
            $x = new stdClass();
            do {
                do {
                    if (rand(0, 1)) {
                        break;
                    }
                } while ((string) $x === 'a');
                $x = 'a';
            } while (rand(0, 1));
        }
        PHP;

    public function testAVariableDefinedOnlyAtABreakKeepsItsType(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(int $i): void {
                    do {
                        if ($i === 5) {
                            $found = "a";
                            break;
                        }
                        $i--;
                    } while ($i > 0);
                    /** @psalm-check-type-exact $found? = "a" */;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [],
            array_map(
                static fn(IssueData $issue): string
                    => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testDoWhileFirstIterationIssuesAreDefinite(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->addFile($file_path, self::FIRST_ITERATION_CODE);
        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                [5, 'InvalidCast', 'stdClass cannot be cast to string'],
                [13, 'InvalidFunctionCall', 'Cannot treat type 5 as callable'],
                [
                    22,
                    'InvalidArrayOffset',
                    'Cannot access value on variable $l using a stdClass offset $i, expecting array-key',
                ],
                [31, 'InvalidCast', 'stdClass cannot be cast to string'],
                [41, 'InvalidCast', 'stdClass cannot be cast to string'],
                [50, 'PossiblyUndefinedVariable', 'Possibly undefined variable $w, first seen on line 52'],
                [70, 'InvalidCast', 'stdClass cannot be cast to string'],
                [84, 'NullPropertyFetch', 'Cannot get property on null variable $x'],
                [84, 'NullPropertyFetch', 'Cannot get property on null variable $x->n'],
                [84, 'NullPropertyFetch', 'Cannot get property on null variable $x->n->n'],
                [93, 'PossiblyInvalidCast', 'stdClass cannot be cast to string'],
                [103, 'InvalidCast', 'stdClass cannot be cast to string'],
                [114, 'InvalidCast', 'stdClass cannot be cast to string'],
                [130, 'PossiblyNullPropertyFetch', 'Cannot get property on possibly null variable $last of type Row|null'],
                [140, 'PossiblyNullPropertyFetch', 'Cannot get property on possibly null variable $last of type Row|null'],
                [155, 'PossiblyNullPropertyFetch', 'Cannot get property on possibly null variable $last of type Row|null'],
                [172, 'InvalidCast', 'stdClass cannot be cast to string'],
                [187, 'PossiblyNullPropertyFetch', 'Cannot get property on possibly null variable $last of type Row|null'],
                [199, 'PossiblyInvalidCast', 'stdClass cannot be cast to string'],
                [214, 'InvalidCast', 'stdClass cannot be cast to string'],
                [223, 'InvalidCast', 'stdClass cannot be cast to string'],
                [235, 'PossiblyInvalidCast', 'stdClass cannot be cast to string'],
                [252, 'PossiblyInvalidCast', 'stdClass cannot be cast to string'],
                [258, 'PossiblyInvalidCast', 'stdClass cannot be cast to string'],
                [278, 'PossiblyInvalidCast', 'stdClass cannot be cast to string'],
                [279, 'PossiblyInvalidCast', 'stdClass cannot be cast to string'],
                [292, 'PossiblyInvalidCast', 'stdClass cannot be cast to string'],
            ],
            self::getIssues($file_path),
        );
    }

    public function testDoWhileFirstIterationIssuesAreReportedWhenPossibleIssuesAreNot(): void
    {
        $this->testConfig->throw_exception = false;

        foreach (['PossiblyInvalidCast', 'PossiblyInvalidFunctionCall', 'PossiblyInvalidArrayOffset'] as $issue_type) {
            $this->testConfig->setCustomErrorLevel($issue_type, Config::REPORT_SUPPRESS);
        }

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->addFile($file_path, self::FIRST_ITERATION_CODE);
        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                [5, 'InvalidCast', 'stdClass cannot be cast to string'],
                [13, 'InvalidFunctionCall', 'Cannot treat type 5 as callable'],
                [
                    22,
                    'InvalidArrayOffset',
                    'Cannot access value on variable $l using a stdClass offset $i, expecting array-key',
                ],
                [31, 'InvalidCast', 'stdClass cannot be cast to string'],
                [41, 'InvalidCast', 'stdClass cannot be cast to string'],
                [50, 'PossiblyUndefinedVariable', 'Possibly undefined variable $w, first seen on line 52'],
                [70, 'InvalidCast', 'stdClass cannot be cast to string'],
                [84, 'NullPropertyFetch', 'Cannot get property on null variable $x'],
                [84, 'NullPropertyFetch', 'Cannot get property on null variable $x->n'],
                [84, 'NullPropertyFetch', 'Cannot get property on null variable $x->n->n'],
                [103, 'InvalidCast', 'stdClass cannot be cast to string'],
                [114, 'InvalidCast', 'stdClass cannot be cast to string'],
                [130, 'PossiblyNullPropertyFetch', 'Cannot get property on possibly null variable $last of type Row|null'],
                [140, 'PossiblyNullPropertyFetch', 'Cannot get property on possibly null variable $last of type Row|null'],
                [155, 'PossiblyNullPropertyFetch', 'Cannot get property on possibly null variable $last of type Row|null'],
                [172, 'InvalidCast', 'stdClass cannot be cast to string'],
                [187, 'PossiblyNullPropertyFetch', 'Cannot get property on possibly null variable $last of type Row|null'],
                [214, 'InvalidCast', 'stdClass cannot be cast to string'],
                [223, 'InvalidCast', 'stdClass cannot be cast to string'],
            ],
            self::getIssues($file_path),
        );
    }

    public function testDoWhileIssuesOfAnIncludedFileStayPossible(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $included_file_path = self::$src_dir_path . 'included.php';

        $this->addFile(
            $included_file_path,
            <<<'PHP'
                <?php
                $f = function () use (&$x): void {
                    echo (string) $x;
                };
                PHP,
        );
        $this->addFile(
            $file_path,
            <<<'PHP'
                <?php
                $x = new stdClass();
                do {
                    require __DIR__ . '/included.php';
                    $x = 'a';
                    $f();
                } while (rand(0, 1));
                PHP,
        );
        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [[3, 'PossiblyInvalidCast', 'stdClass cannot be cast to string']],
            self::getIssues($included_file_path),
        );
    }

    /**
     * @return list<array{int, string, string}>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getIssues(string $file_path): array
    {
        $issues = array_map(
            static fn(IssueData $issue): array => [$issue->line_from, $issue->type, $issue->message],
            IssueBuffer::getIssuesDataForFile($file_path),
        );

        sort($issues);

        return $issues;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'doWhileConditionOnAnOffsetOfATypedArrayStillHoldsAfterTheLoop' => [
                'code' => '<?php
                    /** @param array<string, mixed> $m */
                    function f(array $m): void {
                        do {
                            echo "";
                        } while ($m["x"]);

                        if ($m["x"]) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'varAssignedRightOfLogicalAndInTheConditionIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    /** @return int|false */
                    function h() {
                        return rand(0, 1) ? 3 : false;
                    }
                    do {
                        $b = (bool) rand(0, 1);
                    } while ($b and false !== ($j = h()));
                    echo $j;',
                'error_message' => 'PossiblyUndefinedGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:26',
            ],
            'varAssignedRightOfAnOrInTheConditionIsPossiblyUndefinedAfterALoopLeftByABreak' => [
                'code' => '<?php
                    function f(): int {
                        do {
                            if (rand(0, 1)) {
                                break;
                            }
                        } while (rand(0, 1) || ($s = rand(0, 5)) > 3);
                        return $s;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varUnsetBeforeContinueIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    function f(): void {
                        $x = 0;
                        do {
                            if (rand(0, 1)) {
                                unset($x);
                                continue;
                            }
                            $x = 1;
                        } while (rand(0, 1));
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'doWhileConditionReadingAVariableUnsetBeforeAContinueIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): void {
                        $x = 1;
                        do {
                            if (rand(0, 1)) {
                                unset($x);
                                continue;
                            }
                        } while ($x < 5);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'doWhileConditionReadingAVariableUnsetAfterAContinueThatKeptItIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): void {
                        do {
                            $y = 1;
                            if (rand(0, 1)) {
                                continue;
                            }
                            unset($y);
                        } while (print $y);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'doWhilePropertyFetchOnAVariableNullOnlyInTheFirstIteration' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public string $p = "";
                    }

                    function f(): void {
                        $a = null;
                        do {
                            echo $a->p;
                            $a = new A();
                        } while (rand(0, 1));
                    }
                    PHP,
                'error_message' => 'NullPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:14 - '
                    . 'Cannot get property on null variable $a',
            ],
            'doWhileMethodCallAfterACallThatMayThrowInATry' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function foo(): void {}
                    }

                    /** @param callable():void $mayThrow */
                    function f(callable $mayThrow): void {
                        $a = null;
                        do {
                            try {
                                $mayThrow();
                                $a->foo();
                            } catch (Exception $_) {
                                $a = new A();
                            }
                        } while (rand(0, 1));
                    }
                    PHP,
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:17',
            ],
            'doWhileMethodCallAfterACallThatMayThrowInATryFinallyInATry' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function foo(): void {}
                    }

                    /** @param callable():void $mayThrow */
                    function f(callable $mayThrow): void {
                        $a = null;
                        do {
                            try {
                                try {
                                    $mayThrow();
                                    $a->foo();
                                } finally { echo "."; }
                            } catch (Exception $_) {
                                $a = new A();
                            }
                        } while (rand(0, 1));
                    }
                    PHP,
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
            ],
            'doWhileMethodCallAfterACallThatMayThrowInADoWhileInATry' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function foo(): void {}
                    }

                    /** @param callable():void $mayThrow */
                    function f(callable $mayThrow): void {
                        $a = null;
                        do {
                            try {
                                do {
                                    $mayThrow();
                                    $a->foo();
                                } while (rand(0, 1));
                            } catch (Exception $_) {
                                $a = new A();
                            }
                        } while (rand(0, 1));
                    }
                    PHP,
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
            ],
            'doWhileMethodCallAfterACallThatMayThrowInABlockInATry' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function foo(): void {}
                    }

                    /** @param callable():void $mayThrow */
                    function f(callable $mayThrow): void {
                        $a = null;
                        do {
                            try {
                                {
                                    $mayThrow();
                                    $a->foo();
                                }
                            } catch (Exception $_) {
                                $a = new A();
                            }
                        } while (rand(0, 1));
                    }
                    PHP,
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
            ],
            'doWhileMethodCallInAFinallyInATryRunsForSure' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function foo(): void {}
                    }

                    /** @param callable():void $mayThrow */
                    function f(callable $mayThrow): void {
                        $a = null;
                        do {
                            try {
                                try {
                                    $mayThrow();
                                } finally {
                                    $a->foo();
                                }
                            } catch (Exception $_) {
                                $a = new A();
                            }
                        } while (rand(0, 1));
                    }
                    PHP,
                'error_message' => 'NullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:21 - '
                    . 'Cannot call method foo on null',
            ],
            'doWhileFalseVariableAFinallyAssignsBeforeABreakIsPossiblyUndefinedAfterIt' => [
                'code' => '<?php
                    function f(): void {
                        do {
                            try {
                                if (rand(0, 1)) {
                                    break;
                                }
                                echo ".";
                            } finally {
                                $z = 4;
                            }
                        } while (false);
                        echo $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'doWhileOffsetOfAVariableTheBodyMakesMixedIsMixedAfterTheLoop' => [
                'code' => <<<'PHP'
                    <?php
                    function mx(): mixed {
                        return json_decode("[]");
                    }
                    function f(): void {
                        do {
                            /** @var mixed $row */
                            $row = mx();
                        } while (!isset($row["id"]));
                        var_dump($row["id"]);
                    }
                    PHP,
                'error_message' => 'MixedArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'doWhileFirstStatementOfATryRunsForSure' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function foo(): void {}
                    }

                    function f(): void {
                        $a = null;
                        do {
                            try {
                                $a->foo();
                            } catch (Exception $_) {
                            }
                            $a = new A();
                        } while (rand(0, 1));
                    }
                    PHP,
                'error_message' => 'NullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:17 - '
                    . 'Cannot call method foo on null',
            ],
            'doWhileFalseConditionOnAVariableAssignedLaterInTheBody' => [
                'code' => '<?php
                    function f(): void {
                        $a = null;
                        do {
                            if ($a !== null) {
                                echo $a;
                            }
                            $a = "x";
                        } while (false);
                        echo $a;
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:',
            ],
            'doWhileAnonymousClassPropertyNotSetInConstructor' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        do {
                            $o = new class {
                                public int $p;
                                public function __construct() {}
                            };
                            echo $o->p;
                        } while (rand(0, 1));
                    }

                    function g(): void {
                        $a = null;
                        do {
                            echo $a?->p;
                            $a = new A();
                        } while (rand(0, 1));
                    }

                    final class A {
                        public string $p = "";
                    }
                    PHP,
                'error_message' => 'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:24',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'doWhileReadBeforeTheAssignmentInTheBody' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        do {
                            if (rand(0, 1)) {
                                echo $w;
                            }
                            $w = 1;
                        } while (rand(0, 1));
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:18',
            ],
            'doWhileBodyIssueIsReported' => [
                'code' => '<?php
                    $i = 0;
                    do {
                        echo $undefined;
                        $i++;
                    } while ($i < 3);',
                'error_message' => 'Cannot find referenced variable $undefined in global scope',
            ],
            'doWhileBodyIssueInAFunctionIsReported' => [
                'code' => '<?php
                    function f(): void {
                        $i = 0;
                        do {
                            echo $undefined;
                            $i++;
                        } while ($i < 3);
                    }',
                'error_message' => 'Cannot find referenced variable $undefined',
            ],
            'doWhileReadBeforeAReferenceAssignment' => [
                'code' => <<<'PHP'
                    <?php
                    function f(array $arr): void {
                        do {
                            if (rand(0, 1)) {
                                echo $r;
                            }
                            $r = &$arr[rand(0, 9)];
                        } while (rand(0, 1));
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:18',
            ],
            'doWhileBreakBeforeDefinition' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        do {
                            if (rand()) {
                                break;
                            }

                            $v = 1;

                            try {
                                if (rand()) {
                                    break;
                                }
                            } finally {
                                echo "done";
                            }
                        } while (rand());

                        echo $v;
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:10',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'doWhileConditionOnNarrowedPropertyIsRedundant' => [
                'code' => '<?php
                    class Options {
                        public bool $foo = false;
                    }

                    $options = new Options();
                    $options->foo = true;

                    $i = 0;
                    do {
                        $i++;
                    } while ($options->foo && $i < 3);',
                'error_message' => 'RedundantCondition',
            ],
            'doWhileVarWithPossibleBreakWithoutDefining' => [
                'code' => '<?php
                    do {
                        if (rand(0, 1)) {
                            break;
                        }
                        $worked = true;
                    }
                    while (rand(0,1));

                    echo $worked;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'doWhileVarWithPossibleBreakThatMaybeSetsToTrueWithoutDefining' => [
                'code' => '<?php
                    do {
                        if (rand(0, 1)) {
                            if (rand(0, 1)) {
                                $a = true;
                            }

                            break;
                        }
                        $a = true;
                    }
                    while (rand(0,1));

                    echo $a;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'doWhileVarWithPossibleContinueWithoutDefining' => [
                'code' => '<?php
                    do {
                        if (rand(0, 1)) {
                            continue;
                        }
                        $worked = true;
                    }
                    while (rand(0,1));

                    echo $worked;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'doWhileConditionAfterAContinueTheBodyDidNotNarrowBeforeIsPossiblyNull' => [
                'code' => '<?php
                    final class A { public int $n = 0; }
                    function f(?A $a): void {
                        do {
                            if (rand(0, 1)) {
                                continue;
                            }

                            if ($a === null) {
                                return;
                            }
                        } while ($a->n < 5);
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
            ],
            'doWhileConditionAfterAContinueTheBodyDidNotNarrowAPropertyBeforeIsPossiblyNull' => [
                'code' => '<?php
                    final class A { public ?string $s = null; }
                    function f(A $a, int $i): void {
                        do {
                            if (rand(0, 1)) {
                                continue;
                            }

                            if ($a->s === null) {
                                return;
                            }
                        } while (strlen($a->s) > $i);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'doWhileConditionAfterAContinueThatSkippedAClauseOfSeveralVarsIsPossiblyNull' => [
                'code' => '<?php
                    function takesObject(stdClass $o): bool {
                        return $o === new stdClass();
                    }

                    function f(?stdClass $a, ?stdClass $b): void {
                        do {
                            if (rand(0, 1)) {
                                continue;
                            }
                            if (!$a && !$b) {
                                return;
                            }
                        } while (!$a && takesObject($b));
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'doWhileVarNotAssignedBeforeContinue' => [
                'code' => '<?php
                    function f(): int {
                        do {
                            if (rand(0, 1)) {
                                continue;
                            }
                            $z = 2;
                        } while (rand(0, 1));

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'doWhileVarPossiblyAssignedBeforeContinue' => [
                'code' => '<?php
                    function f(): int {
                        do {
                            if (rand(0, 1)) {
                                if (rand(0, 1)) {
                                    $z = 1;
                                }
                                continue;
                            }
                            $z = 2;
                        } while (rand(0, 1));

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'doWhileVarNotAssignedBeforeOneOfTheContinues' => [
                'code' => '<?php
                    function f(): int {
                        do {
                            if (rand(0, 1)) {
                                $z = 1;
                                continue;
                            }
                            if (rand(0, 1)) {
                                continue;
                            }
                            $z = 2;
                        } while (rand(0, 1));

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'doWhileVarUnsetByFinallyAfterContinue' => [
                'code' => '<?php
                    function f(): int {
                        do {
                            try {
                                if (rand(0, 1)) {
                                    $z = 1;
                                    continue;
                                }
                                $z = 2;
                            } finally {
                                unset($z);
                            }
                        } while (rand(0, 1));

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'doWhileVarNotAssignedBeforeContinue2OfANestedLoop' => [
                'code' => '<?php
                    function f(): int {
                        do {
                            foreach ([1, 2] as $_) {
                                if (rand(0, 1)) {
                                    continue 2;
                                }
                            }
                            $z = 2;
                        } while (rand(0, 1));

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'doWhileInALoopVarNotAssignedBeforeContinue' => [
                'code' => '<?php
                    function f(): int {
                        $sum = 0;
                        foreach ([1, 2] as $_) {
                            do {
                                if (rand(0, 1)) {
                                    continue;
                                }
                                $z = 2;
                            } while (rand(0, 1));

                            $sum += $z;
                        }

                        return $sum;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'doWhileVarPossiblyDefinedBeforeIsNotAssignedBeforeContinue' => [
                'code' => '<?php
                    function f(): int {
                        if (rand(0, 1)) {
                            $z = 0;
                        }
                        do {
                            if (rand(0, 1)) {
                                continue;
                            }
                            $z = 2;
                        } while (rand(0, 1));

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'doWhileVarOnlyAssignedBeforeContinue' => [
                'code' => '<?php
                    function f(): int {
                        do {
                            if (rand(0, 1)) {
                                $z = 1;
                                continue;
                            }
                        } while (rand(0, 1));

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
        ];
    }
}
