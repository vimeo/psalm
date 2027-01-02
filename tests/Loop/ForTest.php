<?php

declare(strict_types=1);

namespace Psalm\Tests\Loop;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ForTest extends TestCase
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
            'forFromAnIntBelowEveryValueOfTheEndIsEntered' => [
                'code' => '<?php
                    /**
                     * @param int<1, max> $size
                     * @return non-empty-list<int>
                     */
                    function reproduce(int $size): array {
                        $result = [];
                        for ($i = 1; $i <= $size; $i++) {
                            $result[] = $i;
                        }

                        return $result;
                    }

                    /** @param int<min, 9> $n */
                    function countDown(int $n): int {
                        for ($i = 10; $i > $n; $i--) {
                            $last = $i;
                        }

                        return $last;
                    }

                    /** @param non-empty-list<int> $a */
                    function lastItem(array $a): int {
                        for ($i = 0; $i < count($a); $i++) {
                            $item = $a[$i];
                        }

                        return $item;
                    }',
            ],
            'varAssignedRightOfAndInTheConditionIsDefinedInTheBodyAndStep' => [
                'code' => '<?php
                    function f(string $s): void {
                        for ($i = 0; $i < 9 && false !== $j = strpos($s, ":"); $i = $j) {
                            echo $j;
                        }
                    }',
            ],
            'varAssignedRightOfAndInTheLastOfTheCommaSeparatedConditionsIsDefinedInTheBody' => [
                'code' => '<?php
                    function f(string $s): void {
                        for ($i = 0; $k = $i, $i < 9 && false !== $j = strpos($s, ":", $k); $i = $j + 1) {
                            echo $j;
                        }
                    }',
            ],
            'operandOfTheAndOfTheConditionNarrowsTheNextOnes' => [
                'code' => '<?php
                    function g(): ?string {
                        return rand(0, 1) ? "abcd" : null;
                    }
                    for ($x = g(); $x !== null && strlen($x) > 3 && $x[0] === "a"; $x = g()) {
                        echo $x;
                    }',
            ],
            'varAssignedAndNarrowedInTheConditionIsNotRedundantlyNarrowedAgain' => [
                'code' => '<?php
                    function f(bool $b, int $n): void {
                        for (; $b && ($x = rand(0, 1) ? "a" : null) !== null && strlen($x) > $n;) {
                            echo $x;
                        }
                    }',
            ],
            'clauseOfTheLeftOperandOfTheAndOfTheConditionHoldsInTheBody' => [
                'code' => '<?php
                    function f(?string $a, ?string $b, bool $more): void {
                        for (; ($a !== null || $b !== null) && $more;) {
                            if ($a === null) {
                                echo strlen($b);
                            }
                            $more = (bool) rand(0, 1);
                        }
                    }',
            ],
            'codeAfterASwitchWhoseCasesContinueAfterANestedSwitchLeavingItselfIsUnreachable' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int> $xs */
                    function f(array $xs, int $y): void {
                        foreach ($xs as $x) {
                            switch ($x) {
                                case 0:
                                    switch ($y) {
                                        case 1:
                                            break;
                                    }
                                    continue 2;
                                default:
                                    continue 2;
                            }

                            echo $undefined;
                        }
                    }
                    PHP,
            ],
            'varAssignedBeforeAContinueOfALoopFromASwitchWhoseOtherCaseReturnsIsDefinedAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $k): string {
                        for ($i = 0; $i < 3; $i++) {
                            switch ($k) {
                                case 1:
                                    $s = "a";
                                    continue 2;
                                default:
                                    return "x";
                            }
                        }

                        return $s;
                    }

                    function g(int $k): string {
                        foreach ([1, 2] as $i) {
                            switch ($k) {
                                case 1:
                                    $s = "a";
                                    continue 2;
                                default:
                                    return "x";
                            }
                        }

                        return $s;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'varAssignedInTheElseOfAnIfWhoseBranchLeavesThroughASwitchIsDefinedAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $k, bool $c): void {
                        for ($i = 0; $i < 3; $i++) {
                            if ($c) {
                                switch ($k) {
                                    case 1:
                                        continue 2;
                                    default:
                                        return;
                                }
                            } else {
                                $s = "b";
                            }

                            echo $s;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'switchVarIsNarrowedAfterASwitchWhoseCasesContinueTheLoopOrThrow' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param 1|2|3 $k
                     * @return 3
                     */
                    function f(int $k): int {
                        while (true) {
                            switch ($k) {
                                case 1:
                                    continue 2;
                                case 2:
                                    throw new Exception();
                            }

                            return $k;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'varUnsetBeforeContinueAndAssignedByThePostExpressionStaysDefined' => [
                'code' => '<?php
                    function f(): int {
                        $x = 0;
                        for ($i = 0; $i < 3; $i++, $x = 1) {
                            if ($i) {
                                unset($x);
                                continue;
                            }
                        }
                        return $x;
                    }',
            ],
            'forWithoutAConditionIsOnlyLeftByABreak' => [
                'code' => '<?php
                    function withInit(): string {
                        for ($i = 0;; $i++) {
                            echo $i;

                            if (rand(0, 1)) {
                                $x = "s";
                                break;
                            }
                        }

                        return $x;
                    }

                    function withATrueCondition(): string {
                        for ($i = 0; true; $i++) {
                            echo $i;

                            if (rand(0, 1)) {
                                $x = "s";
                                break;
                            }
                        }

                        return $x;
                    }',
            ],
            'postExpressionSeesWhatTheBodyNarrowed' => [
                'code' => '<?php
                    final class A { public int $n = 0; }
                    function f(?A $a): void {
                        for (; ; print $a->n) {
                            if ($a === null) {
                                return;
                            }
                        }
                    }',
            ],
            'postExpressionSeesWhatTheBodyAndItsContinuesNarrowed' => [
                'code' => '<?php
                    final class A { public int $n = 0; }
                    function f(?A $a): void {
                        for (; ; print $a->n) {
                            if ($a === null) {
                                return;
                            }

                            if (rand(0, 1)) {
                                continue;
                            }

                            echo "x";
                        }
                    }',
            ],
            'postExpressionOfALoopAssigningSeesWhatTheBodyNarrowedBeforeAContinue' => [
                'code' => '<?php
                    final class A { public int $n = 0; }
                    function f(?A $a): void {
                        for ($i = 0; ; $i++, print $a->n) {
                            if ($a === null) {
                                return;
                            }

                            if (rand(0, 1)) {
                                continue;
                            }

                            echo $i;
                        }
                    }',
            ],
            'postExpressionOfABodyThatAlwaysBreaksSeesTheVariablesBeforeTheLoop' => [
                'code' => '<?php
                    final class A { public int $n = 0; }
                    function f(A $a): void {
                        for (; ; print $a->n) {
                            $a = null;
                            break;
                        }
                    }',
            ],
            'postExpressionOfABodyThatAlwaysReturnsIsNotReached' => [
                'code' => '<?php
                    final class A { public int $n = 0; }
                    function f(?A $a): void {
                        for (; ; print $a->n) {
                            if ($a === null) {
                                throw new Exception();
                            }

                            return;
                        }
                    }',
            ],
            'forCounterIncrementedThroughAReferenceIsWidened' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $i = 0;
                        $r = &$i;
                        for (; rand(0, 1);) {
                            $r += rand(1, 3);
                        }
                        /** @psalm-check-type-exact $i = int<0, max> */;
                    }
                    PHP,
            ],
            'forTypeGoingIntoAByReferenceArgumentReachesTheVariablesItFeeds' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $a = [0];
                        $b = [0];
                        $c = 0;
                        for (; rand(0, 1); $c = "s") {
                            $z = 1;
                            $a = $b;
                            array_push($b, $c);
                        }
                        /** @psalm-check-type-exact $a = list{0: 0, 1?: 's'|0, ...<'s'|0>} */;
                    }
                    PHP,
            ],
            'forVariableBoundByReferenceInTheConditionIsDefinedAfterTheLoop' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, ?int> $arr */
                    function f(array $arr, string $k): void {
                        for (; ($v = &$arr[$k]) !== null;) {
                            $arr[$k] = null;
                        }
                        /** @psalm-check-type-exact $v = null */;
                    }
                    PHP,
            ],
            'forChainReadByThePostExpressionAfterAContinueIsAnalysedUntilItReachesTheFirst' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $a = 0;
                        $b = 0;
                        $c = 0;
                        $d = 0;
                        for (; rand(0, 1); $a = $b) {
                            $z = 1;
                            if (rand(0, 1)) {
                                continue;
                            }
                            $b = $c;
                            $c = $d;
                            $d = "s";
                        }
                        /** @psalm-check-type-exact $a = 0|'s' */;
                    }
                    PHP,
            ],
            'forEverReturnReadsWhatThePreviousIterationLeft' => [
                'code' => <<<'PHP'
                    <?php
                    function r(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): ?string {
                        $x = null;
                        $z = null;
                        for (;;) {
                            if (r()) {
                                /** @psalm-check-type-exact $z = 'a'|null */;
                                return $z;
                            }
                            if (r()) {
                                $x = 'a';
                                continue;
                            }
                            $z = $x;
                        }
                    }
                    PHP,
            ],
            'forEverBreakLeavesWhatThePreviousIterationLeft' => [
                'code' => <<<'PHP'
                    <?php
                    function r(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): ?string {
                        $x = null;
                        $z = null;
                        for (;;) {
                            if (r()) {
                                break;
                            }
                            if (r()) {
                                $x = 'a';
                                continue;
                            }
                            $z = $x;
                        }
                        /** @psalm-check-type-exact $z = 'a'|null */;
                        return $z;
                    }
                    PHP,
            ],
            'forChainThroughNestedForeachValuesIsAnalysedUntilItReachesTheFirst' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): void {
                        $a = 0;
                        $b = 0;
                        $c = 0;
                        for (; rand(0, 1);) {
                            foreach ([$b] as $a) {}
                            foreach ([$c] as $b) {}
                            $c = "s";
                        }
                        /** @psalm-check-type-exact $a = 0|'s' */;
                    }
                    PHP,
            ],
            'preIncrementInAConditionThatHoldsOnlyForTheFirstValueExitsWithTheNextOne' => [
                'code' => '<?php
                    for ($try = 8; ++$try < 10;) {
                        echo $try;
                    }',
                'assertions' => [
                    '$try===' => '10',
                ],
            ],
            'forIntRangeShiftedByEveryIterationIsWidened' => [
                'code' => '<?php
                    function f(): int {
                        $total = 0;
                        for ($i = 0; $i < 100; $i++) {
                            $total += rand(1, 3);
                        }
                        /** @psalm-check-type-exact $total = int<1, max> */;
                        return $total;
                    }',
            ],
            'forIntRangeShiftedInAnArrayOffsetIsWidened' => [
                'code' => '<?php
                    function f(stdClass $o): int {
                        $a = ["n" => 0, "o" => $o];
                        for ($i = 0; $i < 100; $i++) {
                            $a["n"] -= rand(1, 3);
                        }
                        /** @psalm-check-type-exact $a = array{n: int<min, -1>, o: stdClass} */;
                        return $a["n"];
                    }',
            ],
            'forIntRangeComputedFromTheCounterIsNotWidened' => [
                'code' => '<?php
                    function f(): int {
                        $x = 0;
                        for ($i = 0; $i < 10; $i++) {
                            $x = $i * 2;
                        }
                        /** @psalm-check-type-exact $x = int<0, 18> */;
                        return $x;
                    }',
            ],
            'forListNestedOnEveryIterationIsWidened' => [
                'code' => '<?php
                    function f(int $n): bool {
                        $f = [1];
                        for ($i = 0; $i < $n; $i++) {
                            $f = [$f];
                        }
                        return is_array($f[0][0][0] ?? null);
                    }',
            ],
            'forShapeWrappedOnEveryIterationIsWidened' => [
                'code' => '<?php
                    function f(Exception $e, int $n): bool {
                        $wrapped = ["e" => $e];
                        for ($i = 0; $i < $n; $i++) {
                            $wrapped = ["inner" => $wrapped];
                        }
                        return isset($wrapped["inner"]["inner"]["inner"]);
                    }',
            ],
            'forShapeWrappedUnderAlternatingKeysIsWidened' => [
                'code' => '<?php
                    function f(int $n): bool {
                        $t = ["a" => 1];
                        for ($i = 0; $i < $n; $i++) {
                            $t = $i % 2 ? ["x" => $t] : ["y" => $t];
                        }
                        return isset($t["x"]["y"]["x"]["y"]);
                    }',
            ],
            'forShapeWrappedUnderAKeyOfAnInnerArrayIsWidened' => [
                'code' => '<?php
                    function f(int $n): bool {
                        $t = ["a" => ["b" => 0], "c" => 1];
                        for ($i = 0; $i < $n; $i++) {
                            $t = ["a" => ["next" => $t], "c" => 1];
                        }
                        return isset($t["a"]["next"]["a"]["next"]["a"]["next"]["a"]["b"]);
                    }',
            ],
            'forIntRangeShiftedByThePostExpressionOfABodyEndingInAReturnIsWidened' => [
                'code' => '<?php
                    function f(): void {
                        for ($i = 0; ; $i += rand(1, 3)) {
                            if ($i > 10) {
                                echo "reachable";
                            }
                            if (rand(0, 1)) {
                                continue;
                            }
                            return;
                        }
                    }',
            ],
            'forIntRangeShiftedByThePostExpressionBeforeAReturnIsWidened' => [
                'code' => '<?php
                    function f(): int {
                        for ($i = 0; ; $i += rand(1, 3)) {
                            if ($i < 10) {
                                continue;
                            }
                            /** @psalm-check-type-exact $i = int<10, max> */;
                            return $i;
                        }
                    }',
            ],
            'forIntRangeGrowingByACalculationIsWidenedPastTheLiteralsItIsNotComparedWith' => [
                'code' => '<?php
                    function f(int $n): int {
                        $i = 0;
                        for ($j = 0; $j <= $n; ++$j) {
                            /** @psalm-check-type-exact $i = int */;
                            $i = (int) $i;
                            $i += rand(0, 1) & 1;
                            $a = array_slice([1, 2, 3], 1, 2);
                        }
                        return $i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCast'],
            ],
            'forEverVariableIsWhatTheBreaksLeave' => [
                'code' => '<?php
                    function f(): void {
                        for (;;) {
                            $x = rand(0, 1) ? "s" : null;
                            if ($x === null) {
                                continue;
                            }
                            break;
                        }
                        /** @psalm-check-type-exact $x = "s" */;
                    }',
            ],
            'mixedConditionVariableOfAForLoopIsNotNonEmptyAfterIt' => [
                'code' => '<?php
                    function check(mixed $m): void {
                        for ($i = 0; $i < 3 && $m; $i++) {
                        }

                        $after = $m;
                        /** @psalm-check-type-exact $after = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'variableNarrowedAndReassignedByAnIfKeepsTheTypesOfBothBranches' => [
                'code' => '<?php
                    function normalize(array|string|int $raw): array {
                        if (!is_array($raw)) {
                            $raw = [];
                        }

                        /** @psalm-check-type-exact $raw = array<array-key, mixed> */
                        return $raw;
                    }

                    function toggle(): void {
                        $flag = true;

                        while (rand(0, 1)) {
                            if ($flag) {
                                $flag = false;
                            } else {
                                $flag = true;
                            }
                        }

                        /** @psalm-check-type-exact $flag = bool */
                        echo 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'flagToggledByAnIfAndAnElseifKeepsBothValuesAfterTheLoop' => [
                'code' => '<?php
                    function toggle(): void {
                        $flag = false;

                        for ($i = 0; $i < 10; $i++) {
                            if ($flag) {
                                $flag = false;
                            } elseif ($i > 8) {
                                $flag = true;
                            }
                        }

                        /** @psalm-check-type-exact $flag = bool */;

                        if ($flag) {
                            echo "Flag set";
                        }
                    }

                    class Config {}

                    /** @param mixed $raw */
                    function defaulted(?Config $config, $raw): void {
                        if ($config === null) {
                            $config = new Config();
                        }

                        /** @psalm-check-type-exact $config = Config */;

                        if (!is_array($raw)) {
                            $raw = [];
                        }

                        /** @psalm-check-type-exact $raw = array<array-key, mixed> */;
                    }

                    function pick(bool $flag, int $i): void {
                        if ($flag) {
                            $flag = false;
                        } elseif ($i > 8) {
                            $flag = true;
                        }

                        /** @psalm-check-type-exact $flag = bool */;
                    }',
            ],
            'variableAssignedSeveralTimesInTheForConditionHasTheLastAssignedType' => [
                'code' => '<?php
                    for (; $value = 42, $value = rand(0, 1) === 1;) {
                        break;
                    }',
                'assertions' => [
                    '$value===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'variableAssignedByTwoForConditionsBeforeTheDecidingOneHasTheLastAssignedType' => [
                'code' => '<?php
                    /** @param resource $h */
                    function f($h): string {
                        for (; $line = fgets($h), $line = trim((string) $line), $line !== "";) {
                            if (rand(0, 1)) {
                                break;
                            }
                        }

                        return $line;
                    }',
            ],
            'variableDefinedBeforeAForAndAssignedSeveralTimesInItsConditionHasWhatTheLastConditionLeaves' => [
                'code' => '<?php
                    $value = "a";
                    for (; $value = 42, $value = rand(0, 1) === 1;) {
                        echo "again";
                    }',
                'assertions' => [
                    '$value===' => 'false',
                ],
            ],
            'variableDefinedBeforeAForAndAssignedInALaterConditionHasWhatTheLastConditionLeaves' => [
                'code' => '<?php
                    $value = "a";
                    for (; print("x"), $value = random_int(0, 3);) {
                        echo "again";
                    }',
                'assertions' => [
                    '$value===' => '0',
                ],
            ],
            'variableAssignedInALaterCommaSeparatedForConditionIsDefinedAfterTheLoop' => [
                'code' => '<?php
                    function next_int(): int {
                        return 1;
                    }

                    function f(): int {
                        for ($i = 0; $first = next_int(), $second = next_int(); ++$i) {
                            echo $first;
                        }

                        return $second;
                    }',
            ],
            'variableAssignedInTheForConditionIsDefinedAfterTheLoop' => [
                'code' => '<?php
                    function next_int(): int {
                        return 1;
                    }

                    function f(): int {
                        for (; $value = next_int(); ) {
                            echo $value;
                        }

                        return $value;
                    }',
            ],
            'variableAssignedAfterAnInnerLoopThatOnlyBreaksItself' => [
                'code' => '<?php
                    function f(): int {
                        $foo = 0;

                        for ($i = 0; $i < 10; ++$i) {
                            for ($j = 0; $j < 10; ++$j) {
                                break;
                            }

                            $foo = 1;
                        }

                        return $foo;
                    }',
            ],
            'narrowedPropertyOfLoopVariableIsKeptWhenTheVariableIsReassigned' => [
                'code' => '<?php
                    final class Node {
                        public ?Node $next = null;
                    }

                    function f(Node $node): void {
                        if ($node->next !== null) {
                            for ($i = 0; $i < 2; $i++) {
                                $node = $node->next ?? new Node();
                            }
                            if ($node->next === null) {
                                echo "end";
                            }
                        }
                    }',
            ],
            'forTrue' => [
                'code' => '<?php
                    function ret(): int {
                        for (;;) {
                            return 1;
                        }
                    }',
            ],
            'implicitFourthLoop' => [
                'code' => '<?php
                    function test(): int {
                      $x = 0;
                      $y = 1;
                      $z = 2;
                      for ($i = 0; $i < 3; $i++) {
                        $x = $y;
                        $y = $z;
                        $z = 5;
                      }
                      return $x;
                    }',
            ],
            'falseToBoolInContinueAndBreak' => [
                'code' => '<?php
                    $a = false;

                    for ($i = 0; $i < 4; $i++) {
                      $j = rand(0, 10);

                      if ($j === 2) {
                        $a = true;
                        continue;
                      }

                      if ($j === 3) {
                        $a = true;
                        break;
                      }
                    }',
                'assertions' => [
                    '$a' => 'bool',
                ],
            ],
            'forLoopwithOKChange' => [
                'code' => '<?php
                    $j = 5;
                    for ($i = $j; $i < 4; $i++) {
                      $j = 9;
                    }',
            ],
            'preventNegativeZeroScrewingThingsUp' => [
                'code' => '<?php
                    function foo() : void {
                      /** @var array<int, int> $v */
                      $v = [1 => 0];
                      for ($d = 0; $d <= 10; $d++) {
                        for ($k = -$d; $k <= $d; $k += 2) {
                          if ($k === -$d || ($k !== $d && $v[$k-1] < $v[$k+1])) {
                            $x = $v[$k+1];
                          } else {
                            $x = $v[$k-1] + 1;
                          }

                          $v[$k] = $x;
                        }
                      }
                    }',
            ],
            'whileTrueWithBreak' => [
                'code' => '<?php
                    for (;;) {
                        $a = "hello";
                        break;
                    }
                    for (;;) {
                        $b = 5;
                        break;
                    }',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'int',
                ],
            ],
            'continueOutsideLoop' => [
                'code' => '<?php
                    class Node {
                        /** @var Node|null */
                        public $next;
                    }

                    /** @return void */
                    function test(Node $head) {
                        for ($node = $head; $node; $node = $next) {
                            $next = $node->next;
                            $node->next = null;
                        }
                    }',
            ],
            'echoAfterFor' => [
                'code' => '<?php
                    for ($i = 0; $i < 5; $i++);
                    echo $i;',
            ],
            'nestedEchoAfterFor' => [
                'code' => '<?php
                    for ($i = 1; $i < 2; $i++) {
                        for ($j = 1; $j < 2; $j++) {}
                    }

                    echo $i * $j;',
            ],
            'reconcileOuterVars' => [
                'code' => '<?php
                    for ($i = 0; $i < 2; $i++) {
                        if ($i === 0) {
                            continue;
                        }
                    }',
            ],
            'noException' => [
                'code' => '<?php
                    /**
                     * @param list<int> $arr
                     */
                    function cartesianProduct(array $arr) : void {
                        for ($i = 20; $i > 0 && $arr[$i] === 5 ; $i--) {}
                    }',
            ],
            'noCrashOnLongThing' => [
                'code' => '<?php
                    /**
                     * @param list<array{a: array{int, int}}> $data
                     */
                    function makeData(array $data) : array {
                        while (rand(0, 1)) {
                            while (rand(0, 1)) {
                                while (rand(0, 1)) {
                                    if (rand(0, 1)) {
                                        continue;
                                    }

                                    /** @psalm-suppress PossiblyUndefinedArrayOffset */
                                    $data[0]["a"] = array_merge($data[0]["a"], $data[0]["a"]);
                                }
                            }
                        }

                        return $data;
                    }',
            ],
            'InfiniteForLoop' => [
                'code' => '<?php
                    /**
                     * @return int
                     */
                    function g() {
                        for (;;) {
                            return 1;
                        }
                    }

                    /**
                     * @return int
                     */
                    function h() {
                        for (;1;) {
                            return 1;
                        }
                    }',
            ],
            'forLoopWithAlwaysTruthyLastConditionIsInfinite' => [
                'code' => '<?php
                    function g(): int {
                        for ($i = 0; $i < 5, true; $i++) {
                            if (rand(0, 1)) {
                                return $i;
                            }
                        }
                    }',
            ],
            'forLoopBodyOnlyGetsTheLastCondition' => [
                'code' => '<?php
                    function f(?int $a, int $n): void {
                        for ($i = 0; $a !== null, $i < $n; $i++) {
                            if ($a === null) {
                                echo "null";
                            }
                        }
                    }',
            ],
            'forLoopIsOnlyLeftByTheLastCondition' => [
                'code' => '<?php
                    $a = rand(0, 1) ? null : rand();
                    for (; rand(0, 1), $a !== null;) {
                        echo "";
                    }
                    $n = rand();
                    for ($i = 0, $j = 0; $i < 10, $j < $n; $i++, $j++) {
                        echo "";
                    }',
                'assertions' => [
                    '$a===' => 'null',
                    '$i===' => 'int<0, max>',
                ],
            ],
            'forStringConcatenatedOnEveryIteration' => [
                'code' => '<?php
                    $s = "";
                    for ($i = 0; $i < 3; $i++) {
                        $s .= "a";
                    }
                    $is_three = $s === "aaa";',
                'assertions' => [
                    '$s===' => 'literal-string&non-falsy-string',
                ],
            ],
            'forStringWithAStartConcatenatedWithItself' => [
                'code' => '<?php
                    $v = "x";
                    for ($i = 0; $i < 5; $i++) {
                        $v = $v . "a";
                    }',
                'assertions' => [
                    '$v===' => 'literal-string&non-falsy-string',
                ],
            ],
            'forStringPrefixedOnEveryIteration' => [
                'code' => '<?php
                    $p = "";
                    foreach (["x", "y"] as $w) {
                        $p = $w . $p;
                    }',
                'assertions' => [
                    '$p===' => 'literal-string&non-falsy-string',
                ],
            ],
            'forStringThatMayBeZeroConcatenatedOnEveryIteration' => [
                'code' => '<?php
                    $z = "";
                    for ($i = 0; $i < 3; $i++) {
                        $z .= "0";
                    }',
                'assertions' => [
                    '$z===' => 'non-empty-literal-string',
                ],
            ],
            'forLiteralStringOfSqlPlaceholdersIsAcceptedWhereALiteralStringIsRequired' => [
                'code' => '<?php
                    /** @param literal-string $sql */
                    function query(string $sql): void {}

                    /** @param list<int> $ids */
                    function f(array $ids): void {
                        $sql = "SELECT * FROM t WHERE id IN (?";
                        for ($i = 1; $i < count($ids); $i++) {
                            $sql .= ", ?";
                        }
                        $sql .= ")";
                        query($sql);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'doWhileLiteralStringOfSqlPlaceholdersIsAcceptedWhereALiteralStringIsRequired' => [
                'code' => '<?php
                    /** @param literal-string $sql */
                    function query(string $sql): void {}

                    function f(int $n): void {
                        $sql = "SELECT * FROM t WHERE id IN (?";
                        $i = 1;
                        do {
                            $sql .= ", ?";
                            $i++;
                        } while ($i < $n);
                        query($sql . ")");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'nestedLoopsLiteralStringOfPlaceholdersIsAcceptedWhereALiteralStringIsRequired' => [
                'code' => '<?php
                    /** @param literal-string $sql */
                    function query(string $sql): void {}

                    function f(int $rows, int $cols): void {
                        $sql = "INSERT INTO t VALUES ";
                        for ($r = 0; $r < $rows; $r++) {
                            $sql .= "(";
                            for ($c = 0; $c < $cols; $c++) {
                                $sql .= "?, ";
                            }
                            $sql .= "), ";
                        }
                        query($sql);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'forStringTransformedAndExtendedOnEveryIteration' => [
                'code' => '<?php
                    $d = "a";
                    for ($i = 0; $i < 3; $i++) {
                        $d = strtoupper($d) . "x";
                    }
                    $is_it = $d === "AXXx";',
                'assertions' => [
                    '$d===' => 'non-falsy-string',
                ],
            ],
            'forStringReassignedToALongerLiteralKeepsBoth' => [
                'code' => '<?php
                    $m = "a";
                    for ($i = 0; $i < 2; $i++) {
                        $m = "ab";
                    }',
                'assertions' => [
                    '$m===' => '\'ab\'',
                ],
            ],
            'forStringStateExtendedByAnotherLiteralKeepsBoth' => [
                'code' => '<?php
                    $state = "init";
                    while (rand(0, 1)) {
                        if (rand(0, 1)) {
                            $state = "initialized";
                        }
                    }',
                'assertions' => [
                    '$state===' => '\'init\'|\'initialized\'',
                ],
            ],
            'forVarAssignedBeforeContinueAndAtTheEndOfTheBody' => [
                'code' => '<?php
                    for ($i = 0; $i < 10; $i++) {
                        if (rand(0, 1)) {
                            $z = 1;
                            continue;
                        }
                        $z = 2;
                    }',
                'assertions' => [
                    '$z===' => '1|2',
                ],
            ],
            'countClauseOnAPropertyAMethodCalledInANestedLoopAppendsTo' => [
                'code' => '<?php
                    final class C {
                        public $props = [];

                        private function add(int $j): void {
                            $this->props[] = $j;
                        }

                        public function run(int $n, int $m): void {
                            for ($i = 0; $i < $n; ++$i) {
                                if (count($this->props) >= 32) {
                                    break;
                                }
                                for ($j = 0; $j < $m; ++$j) {
                                    if (count($this->props) >= 32) {
                                        break;
                                    }
                                    $this->add($j);
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPropertyType', 'MixedArgument', 'MixedArrayAssignment'],
            ],
            'propertyNarrowedInALoopWithoutACallWritingItKeepsWhatWasKnownOfIt' => [
                'code' => '<?php
                    final class C {
                        /** @var list<int>|null */
                        public ?array $items = null;

                        public ?string $s = null;

                        public function nestedForeach(): void {
                            if ($this->items === null || $this->s === null) {
                                return;
                            }
                            for ($i = 0; $i < 3; $i++) {
                                if ($this->s === "") {
                                    continue;
                                }
                                foreach ($this->items as $it) {
                                    echo $it;
                                }
                                echo strlen($this->s);
                                echo count($this->items);
                            }
                        }

                        public function passedToACallable(callable $c): void {
                            if ($this->s === null) {
                                return;
                            }
                            while (rand(0, 1)) {
                                $c($this->s);
                                echo strlen($this->s);
                            }
                        }
                    }',
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInAReturn' => [
                'code' => '<?php
                    function fetch(string $url): string {
                        for ($attempt = 1; $attempt <= 3; $attempt++) {
                            $body = file_get_contents($url);
                            if ($body === false) {
                                $error = "attempt $attempt failed";
                                continue;
                            }

                            return $body;
                        }

                        throw new RuntimeException($error);
                    }',
            ],
            'codeAfterAnInfiniteForWithoutABreakIsNotReached' => [
                'code' => '<?php
                    for (;;) {
                        $a = "hello";
                    }

                    echo $a;',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInAnInfiniteFor' => [
                'code' => <<<'PHP'
                    <?php
                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            for (;;) {
                                if (check()) {
                                    return 1;
                                }
                            }
                        }

                        return $z;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInAnInnerForThatIsAlwaysEnteredAndReturns' => [
                'code' => <<<'PHP'
                    <?php
                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            for ($j = 0; $j < 3; $j++) {
                                return 1;
                            }
                        }

                        return $z;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInAnInnerWhileThatIsAlwaysEnteredAndReturns' => [
                'code' => <<<'PHP'
                    <?php
                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            $j = 0;
                            while ($j < 3) {
                                return 1;
                            }
                        }

                        return $z;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInAWhileTrue' => [
                'code' => <<<'PHP'
                    <?php
                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            while (true) {
                                if (check()) {
                                    return 1;
                                }
                            }
                        }

                        return $z;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInADoWhileTrue' => [
                'code' => <<<'PHP'
                    <?php
                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            do {
                                if (check()) {
                                    return 1;
                                }
                            } while (true);
                        }

                        return $z;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInAForeachWhoseBodyCallsAFunctionThatNeverReturns' => [
                'code' => <<<'PHP'
                    <?php
                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    function stop(int $value): never {
                        exit($value);
                    }

                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            foreach ([1, 2] as $value) {
                                stop($value);
                            }
                        }

                        return $z;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInADoWhileTrueWhoseBodyContinuesToTheCondition' => [
                'code' => <<<'PHP'
                    <?php
                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            do {
                                if (check()) {
                                    return 1;
                                }

                                continue;
                            } while (true);
                        }

                        return $z;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInADoWhileThatReturns' => [
                'code' => <<<'PHP'
                    <?php
                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            do {
                                return 1;
                            } while (check());
                        }

                        return $z;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInAForeachOverItemsThatReturns' => [
                'code' => <<<'PHP'
                    <?php
                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            foreach ([1, 2] as $value) {
                                return $value;
                            }
                        }

                        return $z;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInAnExhaustiveSwitchOfAnEnum' => [
                'code' => <<<'PHP'
                    <?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                    }

                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(Suit $suit): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            switch ($suit) {
                                case Suit::Hearts:
                                    return 1;
                                case Suit::Spades:
                                    return 2;
                            }
                        }

                        return $z;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'forExceptionCaughtBeforeAContinueIsDefinedAfterTheLoop' => [
                'code' => '<?php
                    function send(): string {
                        return "ok";
                    }

                    function retry(): string {
                        for ($attempt = 1; $attempt <= 3; $attempt++) {
                            try {
                                return send();
                            } catch (RuntimeException $e) {
                                continue;
                            }
                        }

                        throw $e;
                    }',
            ],
            'forVarsHoldWhatTheContinuesOfABodyEndingInAThrowLeft' => [
                'code' => '<?php
                    $before = rand(0, 1) ? "x" : null;
                    for ($i = 0; $i < 3; $i++) {
                        $reassigned = 1;
                        if (rand(0, 1)) {
                            $before = "a";
                            $reassigned = "a";
                            continue;
                        }
                        if (rand(0, 1)) {
                            $before = "b";
                            $reassigned = "b";
                            continue;
                        }
                        throw new Exception();
                    }',
                'assertions' => [
                    '$before===' => "'a'|'b'",
                    '$reassigned===' => "'a'|'b'",
                ],
            ],
            'forVarAssignedBeforeContinue2OfABodyEndingInAThrow' => [
                'code' => '<?php
                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            foreach ([1, 2] as $j) {
                                if (rand(0, 1)) {
                                    $z = $j;
                                    continue 2;
                                }
                            }
                            throw new Exception();
                        }

                        return $z;
                    }',
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInACallThatNeverReturns' => [
                'code' => '<?php
                    function fail(): never {
                        throw new Exception();
                    }

                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (rand(0, 1)) {
                                $z = 1;
                                continue;
                            }
                            fail();
                        }

                        return $z;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'forPropertyAndOffsetAssignedBeforeTheContinueOfABodyEndingInAReturn' => [
                'code' => '<?php
                    final class A {
                        public ?string $error = null;
                    }

                    /** @param array{k?: int} $options */
                    function f(A $a, array $options): string {
                        for ($i = 0; $i < 3; $i++) {
                            if (rand(0, 1)) {
                                $a->error = "x";
                                $options["k"] = 1;
                                continue;
                            }
                            return "y";
                        }

                        return $a->error . $options["k"];
                    }',
            ],
            'forVarsBoundTogetherOnlyBeforeTheReturnKeepTheirTypesAfterTheLoop' => [
                'code' => '<?php
                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            $a = 1;
                            $b = "x";
                            if (rand(0, 1)) {
                                continue;
                            }
                            $a = &$b;
                            return 1;
                        }

                        return $b === "x" ? 2 : 3;
                    }',
            ],
            'forListPrependedWithALiteralKeepsItsLiterals' => [
                'code' => '<?php
                    /** @param list<"switch"|"outer"> $types */
                    function takesTypes(array $types): void { echo count($types); }

                    /** @param list<string> $around */
                    function f(array $around): void {
                        $types = ["switch"];
                        for ($i = count($around) - 1; $i >= 0 && $around[$i] === "switch"; $i--) {
                            $types = ["outer", ...$types];
                        }
                        takesTypes($types);
                    }',
            ],
            'forVarsBoundTogetherBeforeTheLoopHoldWhatTheContinueLeft' => [
                'code' => '<?php
                    $b = "s";
                    $a = &$b;
                    for ($i = 0; $i < 3; $i++) {
                        if (rand(0, 1)) {
                            $b = "c";
                            continue;
                        }
                        throw new Exception();
                    }',
                'assertions' => [
                    '$a===' => "'c'",
                    '$b===' => "'c'",
                ],
            ],
            'postExpressionReadsAVarAssignedBeforeTheContinueOfABodyEndingInAReturn' => [
                'code' => '<?php
                    function f(): void {
                        for ($i = 0; $i < 3; $i++, print $z) {
                            if (rand(0, 1)) {
                                $z = 1;
                                continue;
                            }
                            return;
                        }
                    }',
            ],
            'forAlwaysEnteredVarDefinedBeforeIsAssignedBeforeContinue' => [
                'code' => '<?php
                    $v = "s";
                    for ($i = 0; $i < 3; $i++) {
                        $v = $i;
                        if (rand(0, 1)) {
                            continue;
                        }
                        echo $v;
                    }',
                'assertions' => [
                    '$v===' => 'int<0, 2>',
                ],
            ],
            'forPossiblyNotEnteredVarDefinedBeforeIsAssignedBeforeContinue' => [
                'code' => '<?php
                    $v = "s";
                    for ($i = rand(0, 3); $i < 3; $i++) {
                        $v = 1;
                        if (rand(0, 1)) {
                            continue;
                        }
                        echo $v;
                    }',
                'assertions' => [
                    '$v===' => "'s'|1",
                ],
            ],
            'countClauseOnMixedPropertyAppendedToInNestedLoop' => [
                'code' => '<?php
                    final class Features {
                        public $props = [];
                    }

                    final class Parser {
                        public $features;

                        public function __construct() {
                            $this->features = new Features();
                        }

                        private function other(): void {
                            $this->features->props = [];
                        }

                        public function parse(int $n, int $m): void {
                            $this->other();
                            for ($i = 0; $i < $n; ++$i) {
                                if ($i >= 32 || count($this->features->props) >= 32) {
                                    break;
                                }
                                for ($j = 0; $j < $m; ++$j) {
                                    if ($j >= 32 || count($this->features->props) >= 32) {
                                        break;
                                    }
                                    $c = count($this->features->props);
                                    $this->features->props[$c] = $j;
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPropertyType', 'MixedPropertyAssignment', 'MixedPropertyFetch', 'MixedArgument', 'MixedArrayAssignment'],
            ],
            'countClauseOnMixedVariableWrittenInNestedLoop' => [
                'code' => '<?php
                    /** @param mixed $props */
                    function f($props, int $n, int $m): void {
                        for ($i = 0; $i < $n; ++$i) {
                            if (count($props) >= 32) {
                                break;
                            }
                            for ($j = 0; $j < $m; ++$j) {
                                if (count($props) >= 32) {
                                    break;
                                }
                                $c = count($props);
                                $props[$c] = $j;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedArrayAssignment'],
            ],
            'countClauseOnMixedVariableWrittenThroughReferenceInNestedLoop' => [
                'code' => '<?php
                    /** @param mixed $props */
                    function f($props, int $n, int $m): void {
                        for ($i = 0; $i < $n; ++$i) {
                            if (count($props) >= 32) {
                                break;
                            }
                            for ($j = 0; $j < $m; ++$j) {
                                if (count($props) >= 32) {
                                    break;
                                }
                                $r = &$props;
                                $c = count($r);
                                $r[$c] = $j;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedArrayAssignment'],
            ],
            'countClauseOnMixedVariableWrittenInClosureUsingItByReference' => [
                'code' => '<?php
                    /** @param mixed $props */
                    function f($props, int $n, int $m): void {
                        for ($i = 0; $i < $n; ++$i) {
                            if (count($props) >= 32) {
                                break;
                            }
                            for ($j = 0; $j < $m; ++$j) {
                                if (count($props) >= 32) {
                                    break;
                                }
                                $f = function () use (&$props, $j): void {
                                    $props[] = $j;
                                };
                                $f();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedArrayAssignment'],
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
            'varAssignedBeforeAContinueOfALoopFromASwitchWithoutADefaultMayBeUndefinedAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $k): string {
                        for ($i = 0; $i < 3; $i++) {
                            switch ($k) {
                                case 1:
                                    $s = "a";
                                    continue 2;
                                case 2:
                                    return "x";
                            }
                        }

                        return $s;
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedBeforeAContinueOfALoopFromASwitchWhoseOtherCaseBreaksMayBeUndefinedAfterIt' => [
                'code' => <<<'PHP'
                    <?php
                    function f(int $k): string {
                        for ($i = 0; $i < 3; $i++) {
                            switch ($k) {
                                case 1:
                                    $s = "a";
                                    continue 2;
                                default:
                                    break;
                            }
                        }

                        return $s;
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'codeAfterASwitchWhoseContinuingCaseHasANestedSwitchLeavingItIsReachable' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int> $xs */
                    function f(array $xs, int $y): void {
                        foreach ($xs as $x) {
                            switch ($x) {
                                case 0:
                                    switch ($y) {
                                        case 1:
                                            break 2;
                                    }
                                    continue 2;
                                default:
                                    continue 2;
                            }

                            echo $undefined;
                        }
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
            ],
            'codeAfterASwitchWhoseContinuingCaseHasANestedSwitchContinuingItIsReachable' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int> $xs */
                    function f(array $xs, int $y): void {
                        foreach ($xs as $x) {
                            switch ($x) {
                                case 0:
                                    switch ($y) {
                                        case 1:
                                            continue 2;
                                    }
                                    continue 2;
                                default:
                                    continue 2;
                            }

                            echo $undefined;
                        }
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
                'error_levels' => ['ContinueTargetingSwitch'],
            ],
            'codeAfterASwitchWhoseContinuingCaseHasTwoNestedSwitchesLeavingItIsReachable' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int> $xs */
                    function f(array $xs, int $y, int $z): void {
                        foreach ($xs as $x) {
                            switch ($x) {
                                case 0:
                                    switch ($y) {
                                        case 1:
                                            switch ($z) {
                                                case 2:
                                                    break 3;
                                            }
                                            continue 3;
                                    }
                                    continue 2;
                                default:
                                    continue 2;
                            }

                            echo $undefined;
                        }
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
            ],
            'codeAfterASwitchWhoseContinuingCaseHasALoopWithASwitchLeavingItIsReachable' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param list<int> $xs
                     * @param list<int> $ys
                     */
                    function f(array $xs, array $ys): void {
                        foreach ($xs as $x) {
                            switch ($x) {
                                case 0:
                                    foreach ($ys as $y) {
                                        switch ($y) {
                                            case 1:
                                                break 3;
                                        }
                                    }
                                    continue 2;
                                default:
                                    continue 2;
                            }

                            echo $undefined;
                        }
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
            ],
            'countClauseOnAPropertyAMethodCalledInANestedLoopOnlyReadsIsStillParadoxical' => [
                'code' => '<?php
                    final class C {
                        public $props = [];

                        /** @psalm-capabilities read-props */
                        private function size(): int {
                            return count($this->props);
                        }

                        public function run(int $n, int $m): void {
                            for ($i = 0; $i < $n; ++$i) {
                                if (count($this->props) >= 32) {
                                    break;
                                }
                                for ($j = 0; $j < $m; ++$j) {
                                    if (count($this->props) >= 32) {
                                        break;
                                    }
                                    echo $this->size();
                                }
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition',
                'error_levels' => ['MissingPropertyType', 'MixedArgument'],
            ],
            'forToAnEndItsStartMayExceedMayNotBeEntered' => [
                'code' => '<?php
                    /**
                     * @param int<0, max> $size
                     * @return non-empty-list<int>
                     */
                    function reproduce(int $size): array {
                        $result = [];
                        for ($i = 1; $i <= $size; $i++) {
                            $result[] = $i;
                        }

                        return $result;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'forToAnEndTheBodyLowersMayNotBeEntered' => [
                'code' => '<?php
                    function f(): int {
                        $n = 1;
                        for ($i = 0; $i < $n; $i++) {
                            $n = 0;
                            $x = 1;
                        }

                        return $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'varAssignedRightOfAndInTheConditionIsPossiblyUndefinedAfterTheLoop' => [
                'code' => '<?php
                    function f(string $s, bool $b): void {
                        for (; $b && false !== $j = strpos($s, ":");) {
                            echo $j;
                        }
                        echo $j;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:30',
            ],
            'operandOfTheAndOfTheConditionIsRiskyTruthyFalsy' => [
                'code' => '<?php
                    function f(string $s): void {
                        for ($i = 0; $i < 9 && ($j = strpos($s, ":")); $i++) {
                            echo $j;
                        }
                    }',
                'error_message' => 'RiskyTruthyFalsyComparison - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:49',
            ],
            'varAssignedRightOfAndInACommaSeparatedConditionBeforeTheLastIsPossiblyUndefinedInTheBody' => [
                'code' => '<?php
                    function f(string $s, bool $b): void {
                        for ($i = 0; $b && false !== $j = strpos($s, ":"), $i < 3; $i++) {
                            echo $j;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:34',
            ],
            'varAssignedInTheBodyIsPossiblyUndefinedAfterALoopWhoseLastConditionIsAnAnd' => [
                'code' => '<?php
                    function f(bool $a, bool $b): void {
                        for (; true, $a && $b;) {
                            $x = 1;
                            break;
                        }
                        echo $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:30',
            ],
            'classCheckedMissingOnTheLeftOfAndInTheConditionIsUndefinedOnTheRight' => [
                'code' => '<?php
                    for (; class_exists(Optional::class) === false && Optional::available();) {}',
                'error_message' => 'UndefinedClass',
            ],
            'forBreakBeforeDefinitionAndBreakAfter' => [
                'code' => '<?php
                    for ($i = 0; $i < 4; $i++) {
                        if (rand(0, 1)) {
                            break;
                        }

                        $car = "Volvo";

                        if (rand(0, 1)) {
                            break;
                        }
                    }

                    echo $car;',
                'error_message' => 'PossiblyUndefinedGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:26',
            ],
            'flagFalseInEveryBranchThatChangesItIsStillAlwaysFalsy' => [
                'code' => '<?php
                    function check(bool $flag, int $i): void {
                        if ($flag) {
                            $flag = false;
                        } elseif ($i > 8) {
                            $flag = false;
                        }

                        if ($flag) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'variableAssignedAfterAnInnerLoopBreakingTheOuterOneIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(int $n): void {
                        for ($i = 0; $i < 10; ++$i) {
                            for ($j = 0; $j < $n; ++$j) {
                                break 2;
                            }

                            $foo = 1;
                        }

                        echo $foo;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableAssignedAfterAnInnerLoopAlwaysBreakingTheOuterOneIsUndefined' => [
                'code' => '<?php
                    function f(): void {
                        for ($i = 0; $i < 10; ++$i) {
                            for ($j = 0; $j < 10; ++$j) {
                                break 2;
                            }

                            $foo = 1;
                        }

                        echo $foo;
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'variableAssignedAfterASwitchAndALoopBreakingTheOuterLoopIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): void {
                        for ($i = 0; $i < 10; ++$i) {
                            switch (true) {
                                case true:
                                    for ($j = 0; $j < 10; ++$j) {
                                        break 3;
                                    }
                            }

                            $foo = 1;
                        }

                        echo $foo;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'possiblyUndefinedArrayInWhileAndForeach' => [
                'code' => '<?php
                    for ($i = 0; $i < 4; $i++) {
                        while (rand(0,10) === 5) {
                            $array[] = "hello";
                        }
                    }

                    echo $array;',
                'error_message' => 'PossiblyUndefinedGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:26 - Possibly undefined ' .
                    'global variable $array, first seen on line 4',
            ],
            'forLoopInvalidation' => [
                'code' => '<?php
                    for ($i = 0; $i < 4; $i++) {
                      foreach ([1, 2, 3] as $i) {}
                    }',
                'error_message' => 'LoopInvalidation',
            ],
            'nestedEchoAfterFor' => [
                'code' => '<?php
                    for ($i = 1; $i < 2; $i++) {
                        if (rand(0, 1)) break;
                        for ($j = 1; $j < 2; $j++) {}
                    }

                    echo $i * $j;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'countClauseOnMixedVariableNotWrittenInNestedLoop' => [
                'code' => '<?php
                    /** @param mixed $props */
                    function f($props, int $n, int $m): void {
                        for ($i = 0; $i < $n; ++$i) {
                            if (count($props) >= 32) {
                                break;
                            }
                            for ($j = 0; $j < $m; ++$j) {
                                if (count($props) >= 32) {
                                    break;
                                }
                                echo $j;
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition',
                'error_levels' => ['MixedArgument'],
            ],
            'countClauseOnMixedVariableWrittenInClosureUsingItByValue' => [
                'code' => '<?php
                    /** @param mixed $props */
                    function f($props, int $n, int $m): void {
                        for ($i = 0; $i < $n; ++$i) {
                            if (count($props) >= 32) {
                                break;
                            }
                            for ($j = 0; $j < $m; ++$j) {
                                if (count($props) >= 32) {
                                    break;
                                }
                                $f = function () use ($props, $j): void {
                                    $props[] = $j;
                                };
                                $f();
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition',
                'error_levels' => ['MixedArgument', 'MixedArrayAssignment'],
            ],
            'countClauseOnMixedVariableWrittenInArrowFunction' => [
                'code' => '<?php
                    /** @param mixed $props */
                    function f($props, int $n, int $m): void {
                        for ($i = 0; $i < $n; ++$i) {
                            if (count($props) >= 32) {
                                break;
                            }
                            for ($j = 0; $j < $m; ++$j) {
                                if (count($props) >= 32) {
                                    break;
                                }
                                $f = fn(): int => $props[] = $j;
                                $f();
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition',
                'error_levels' => ['MixedArgument', 'MixedArrayAssignment'],
            ],
            'countClauseOnMixedPropertyWrittenByAnonymousClassMethodToItsOwnProperty' => [
                'code' => '<?php
                    final class A {
                        /** @var mixed */
                        public $props = [];

                        public function f(int $n, int $m): void {
                            for ($i = 0; $i < $n; ++$i) {
                                if (count($this->props) >= 32) {
                                    break;
                                }
                                for ($j = 0; $j < $m; ++$j) {
                                    if (count($this->props) >= 32) {
                                        break;
                                    }
                                    $o = new class {
                                        /** @var mixed */
                                        public $props = [];

                                        public function add(): void {
                                            $this->props[] = 1;
                                        }
                                    };
                                    $o->add();
                                }
                            }
                        }
                    }',
                'error_message' => 'ParadoxicalCondition',
                'error_levels' => ['MixedArgument', 'MixedArrayAssignment'],
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInASwitchThatMayMatchNoCase' => [
                'code' => <<<'PHP'
                    <?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                    }

                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    /** @param list<int> $values */
                    function f(Suit $suit, array $values): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            switch ($suit) {
                                case Suit::Hearts:
                                    return 1;
                            }
                        }

                        return $z;
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInAForeachOverItemsThatMayBeNone' => [
                'code' => <<<'PHP'
                    <?php
                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    /** @param list<int> $values */
                    function f(array $values): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            foreach ($values as $value) {
                                return $value;
                            }
                        }

                        return $z;
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInAWhileTrueLeftByABreak' => [
                'code' => <<<'PHP'
                    <?php
                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    /** @param list<int> $values */
                    function f(array $values): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            while (true) {
                                if (check()) {
                                    break;
                                }
                            }
                        }

                        return $z;
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
            ],
            'forVarAssignedBeforeTheContinueOfABodyEndingInADoWhileTrueLeftByABreakAfterAContinue' => [
                'code' => <<<'PHP'
                    <?php
                    function check(): bool {
                        return (bool) rand(0, 1);
                    }

                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            if (check()) {
                                $z = 1;
                                continue;
                            }

                            do {
                                if (check()) {
                                    continue;
                                }

                                break;
                            } while (true);
                        }

                        return $z;
                    }
                    PHP,
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
            ],
            'codeAtTheLabelAForEverLoopGotoLeavesIsReached' => [
                'code' => <<<'PHP'
                    <?php
                    function f(): int {
                        for (;;) {
                            goto end;
                        }

                        end:
                        echo $undefined;
                        return 1;
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
            ],
            'codeAtTheLabelAWhileTrueGotoLeavesIsReached' => [
                'code' => <<<'PHP'
                    <?php
                    function f(bool $b): int {
                        while (true) {
                            if ($b) {
                                goto end;
                            }
                        }

                        end:
                        echo $undefined;
                        return 1;
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
            ],
            'codeAtTheLabelAForeachThatReturnsGotoLeavesIsReached' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param non-empty-list<int> $values */
                    function f(array $values, bool $b): int {
                        foreach ($values as $value) {
                            if ($b) {
                                goto end;
                            }

                            return $value;
                        }

                        end:
                        echo $undefined;
                        return 1;
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
            ],
            'codeAtTheLabelADoWhileTrueGotoLeavesIsReached' => [
                'code' => <<<'PHP'
                    <?php
                    function f(bool $b): int {
                        do {
                            if ($b) {
                                goto end;
                            }
                        } while (true);

                        end:
                        echo $undefined;
                        return 1;
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
            ],
            'forPossiblyNotEnteredVarAssignedBeforeContinue' => [
                'code' => '<?php
                    function f(int $n): int {
                        for ($i = 0; $i < $n; $i++) {
                            if (rand(0, 1)) {
                                $z = 1;
                                continue;
                            }
                            $z = 2;
                        }

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'forPossiblyNotEnteredVarAssignedBeforeTheContinueOfABodyEndingInAReturn' => [
                'code' => '<?php
                    function f(int $n): int {
                        for ($i = 0; $i < $n; $i++) {
                            if (rand(0, 1)) {
                                $z = 1;
                                continue;
                            }
                            return 2;
                        }

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'forVarNotAssignedBeforeOneOfTheContinuesOfABodyEndingInAReturn' => [
                'code' => '<?php
                    function f(): int {
                        for ($i = 0; $i < 10; $i++) {
                            if (rand(0, 1)) {
                                continue;
                            }
                            if (rand(0, 1)) {
                                $z = 1;
                                continue;
                            }
                            return 2;
                        }

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'forVarNotAssignedBeforeABreakOfABodyEndingInAReturn' => [
                'code' => '<?php
                    function f(): int {
                        for ($i = 0; $i < 10; $i++) {
                            if (rand(0, 1)) {
                                $z = 1;
                                continue;
                            }
                            if (rand(0, 1)) {
                                break;
                            }
                            return 2;
                        }

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'forVarAssignedBeforeAContinueIsUndefinedInTheFirstIterationOfABodyEndingInAReturn' => [
                'code' => '<?php
                    function f(): void {
                        for ($i = 0; $i < 10; $i++) {
                            echo $z;
                            if (rand(0, 1)) {
                                $z = 1;
                                continue;
                            }
                            return;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'postExpressionAfterAContinueTheBodyDidNotNarrowBeforeIsPossiblyNull' => [
                'code' => '<?php
                    final class A { public int $n = 0; }
                    function f(?A $a): void {
                        for (; ; print $a->n) {
                            if (rand(0, 1)) {
                                continue;
                            }

                            if ($a === null) {
                                return;
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
            ],
            'postExpressionOfALoopAssigningAfterAContinueTheBodyDidNotNarrowBeforeIsPossiblyNull' => [
                'code' => '<?php
                    final class A { public int $n = 0; }
                    function f(?A $a): void {
                        for ($i = 0; ; $i++, print $a->n) {
                            if (rand(0, 1)) {
                                continue;
                            }

                            if ($a === null) {
                                return;
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
            ],
            'postExpressionAfterAContinueTheBodyDidNotNarrowAPropertyBeforeIsPossiblyNull' => [
                'code' => '<?php
                    final class A { public ?string $s = null; }
                    function f(A $a): void {
                        for ($i = 0; ; $i++, print strlen($a->s)) {
                            if (rand(0, 1)) {
                                continue;
                            }

                            if ($a->s === null) {
                                return;
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'postExpressionReadingAVariableUnsetBeforeAContinueIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): void {
                        $x = 1;
                        for ($i = 0; ; $i++, print $x) {
                            if (rand(0, 1)) {
                                unset($x);
                                continue;
                            }
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'postExpressionReadingAVariableUnsetAfterAContinueOfAnInnerLoopIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): void {
                        for ($i = 0; $i < 10; $i++, print $x) {
                            $x = "a";
                            foreach ([1, 2] as $_) {
                                if (rand(0, 1)) {
                                    continue 2;
                                }
                            }
                            unset($x);
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'postExpressionReadingAVariableUnsetAfterAContinueOfASwitchIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(int $k): void {
                        for ($i = 0; $i < 10; $i++, print $x) {
                            $x = "a";
                            switch ($k) {
                                case 1:
                                    continue 2;
                                default:
                                    break;
                            }
                            unset($x);
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'postExpressionReadingAVariableUnsetAfterAContinueThatKeptItIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): void {
                        for ($i = 0; $i < 10; $i++, print $x) {
                            $x = 1;
                            if (rand(0, 1)) {
                                continue;
                            }
                            unset($x);
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'postExpressionReadingAVariableUnsetBeforeTheLastContinueIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): void {
                        for ($i = 0; $i < 10; $i++, print $x) {
                            $x = 1;
                            if (rand(0, 1)) {
                                continue;
                            }
                            unset($x);
                            continue;
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'forVarNotAssignedBeforeContinue' => [
                'code' => '<?php
                    function f(): int {
                        for ($i = 0; $i < 10; $i++) {
                            if (rand(0, 1)) {
                                continue;
                            }
                            $z = 2;
                        }

                        return $z;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
        ];
    }
}
