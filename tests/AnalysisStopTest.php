<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterStatementAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeStatementAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterStatementAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeStatementAnalysisEvent;

use function array_filter;
use function array_map;
use function array_values;
use function str_starts_with;

/**
 * The analysis of a scope stops where the rest of it depends on a value Psalm knows nothing about, as that of a class that
 * is missing. Other issues don't stop it. Each `strlen([])` tells whether the analysis gets to it.
 */
final class AnalysisStopTest extends TestCase
{
    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerCode')]
    public function testWhereTheAnalysisStops(string $code, array $expected_issues, string $php_version = '8.0'): void
    {
        self::assertSame($expected_issues, $this->getIssues($code, $php_version));
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2?: string}>
     * @psalm-pure
     */
    public static function providerCode(): iterable
    {
        return [
            'newOfAMissingClassStops' => [
                '<?php
                    function f(): void {
                        $m = new Missing();
                        $m->run();
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'UnanalyzedCode 4'],
            ],
            'newOfAMissingClassStopsInALoop' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l): void {
                        foreach ($l as $_) {
                            $m = new Missing();
                            $m->run();
                        }
                        echo strlen([]);
                    }',
                ['UndefinedClass 5', 'UnanalyzedCode 6'],
            ],
            'newOfAMissingClassSuppressedDoesNotStop' => [
                '<?php
                    function f(): void {
                        /** @psalm-suppress UndefinedClass */
                        new Missing();
                        echo strlen([]);
                    }',
                ['InvalidArgument 5'],
            ],
            'newOfAClassCheckedToExistDoesNotStop' => [
                '<?php
                    function f(): void {
                        if (class_exists(Missing::class)) {
                            new Missing();
                            echo strlen([]);
                        }
                    }',
                ['InvalidArgument 5'],
            ],
            'argumentsOfNewOfAMissingClassAreAnalysed' => [
                '<?php
                    function f(): void {
                        new Missing(strlen([]));
                    }',
                ['UndefinedClass 3', 'InvalidArgument 3'],
            ],
            'constantOfAMissingClassStops' => [
                '<?php
                    function f(): void {
                        $a = Missing::A;
                        echo $a;
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'UnanalyzedCode 4'],
            ],
            'staticCallOfAMissingClassStopsInALoop' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l): void {
                        foreach ($l as $_) {
                            $a = Missing::a();
                            echo $a;
                        }
                    }',
                ['UndefinedClass 5', 'UnanalyzedCode 6'],
            ],
            'staticPropertyOfAMissingClassSuppressedDoesNotStop' => [
                '<?php
                    function f(): void {
                        $name = "a";
                        /** @psalm-suppress UndefinedClass */
                        $_a = Missing::$$name;
                        echo strlen([]);
                    }',
                ['InvalidArgument 6'],
            ],
            'nameOfAMissingClassDoesNotStop' => [
                '<?php
                    function f(): void {
                        echo Missing::class;
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'InvalidArgument 4'],
            ],
            'instanceofAMissingClassDoesNotStop' => [
                '<?php
                    function f(object $o): void {
                        if ($o instanceof Missing) {
                            echo 1;
                        }
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'InvalidArgument 6'],
            ],
            'methodTheMissingClassOfAnIntersectionMayHaveStops' => [
                '<?php
                    interface I {}
                    function f(I $i): void {
                        if ($i instanceof Missing) {
                            $i->unknown();
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 4', 'UndefinedClass 5', 'UnanalyzedCode 6'],
            ],
            'methodOfAnotherClassOfTheIntersectionDoesNotStop' => [
                '<?php
                    interface I { public function known(): void; }
                    function f(I $i): void {
                        if ($i instanceof Missing) {
                            $i->known();
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 4', 'UndefinedClass 5', 'InvalidArgument 6'],
            ],
            'propertyTheMissingClassOfAnIntersectionMayHaveStops' => [
                '<?php
                    interface I {}
                    function f(I $i): void {
                        if ($i instanceof Missing) {
                            echo $i->unknown;
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 4', 'UndefinedClass 5', 'UnanalyzedCode 6'],
            ],
            'propertyTheMissingClassOfAnIntersectionWithAClassMayHaveStops' => [
                '<?php
                    class A { public int $known = 1; }
                    function f(A $a): void {
                        if ($a instanceof Missing) {
                            echo $a->known;
                            echo $a->unknown;
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 4', 'UndefinedClass 6', 'UnanalyzedCode 7'],
            ],
            'incrementTheAnalysisStopsInDoesNotHideTheOtherIssues' => [
                '<?php
                    function f(): void {
                        for ($i = 0; $i < 3; $i = $i + Missing::a()) {
                            echo $i;
                        }
                        echo strlen([]);
                    }
                    function g(): void { echo strlen([]); }',
                ['UndefinedClass 3', 'UnanalyzedCode 6', 'InvalidArgument 8'],
            ],
            'incrementBeforeTheOneTheAnalysisStopsInIsAnalysed' => [
                '<?php
                    function f(): void {
                        for ($i = 0, $j = 1; $i < 3; $j = 2, $i = $i + Missing::a()) {
                            if ($j === 3) { echo 1; }
                        }
                    }',
                ['UndefinedClass 3', 'TypeDoesNotContainType 4', 'TypeDoesNotContainType 4'],
            ],
            'valueTheAnalysisStopsForReplacedAfterTheStopInALoop' => [
                '<?php
                    final class A {
                        public function __construct(private object $o) {}
                        private function set(): void { $this->o = new ArrayObject(); }
                        public function f(): void {
                            $n = 0;
                            if ($this->o instanceof Missing) {
                                while ($n < 5) {
                                    $n = $n + 1;
                                    $this->o->x();
                                    $this->set();
                                }
                                echo strlen([]);
                            }
                        }
                    }',
                ['UndefinedClass 7', 'UndefinedClass 10', 'UnanalyzedCode 11'],
            ],
            'eachMissingClassOfAUnionIsReportedAtAStopInALoop' => [
                '<?php
                    final class A {
                        public function __construct(private Missing|Missing2 $o) {}
                        public function f(): void {
                            $n = 0;
                            while ($n < 5) {
                                $n = $n + 1;
                                $this->o->scan(1);
                                echo 1;
                            }
                        }
                    }',
                [
                    'UndefinedClass 3',
                    'UndefinedClass 3',
                    'UndefinedClass 8',
                    'UndefinedClass 8',
                    'UnanalyzedCode 9',
                ],
            ],
            'classExcludedBeforeTheLoopIsNotReportedAtAStopInALoop' => [
                '<?php
                    final class A { public function scan(int $i): void { echo $i; } }
                    final class B {
                        public function __construct(private A|Missing|Missing2 $o) {}
                        public function f(): void {
                            if ($this->o instanceof Missing) {
                                $n = 0;
                                while ($n < 5) {
                                    $n = $n + 1;
                                    $this->o->scan("z", "a", 5);
                                    echo 1;
                                }
                            }
                        }
                    }',
                ['UndefinedClass 4', 'UndefinedClass 4', 'UndefinedClass 6', 'UndefinedClass 10', 'UnanalyzedCode 11'],
            ],
            'valueTheFirstIterationKnowsIsNotReportedAtAStopInALoop' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l): void {
                        $previous = null;
                        foreach ($l as $i) {
                            Missing::make($previous ?? 1);
                            $previous = $i;
                        }
                    }
                    /** @param list<int> $l */
                    function g(array $l): void {
                        $first = true;
                        foreach ($l as $_) {
                            if ($first) {
                                $first = false;
                            } elseif (Missing::$p) {
                                echo 1;
                            }
                        }
                    }',
                ['UndefinedClass 6', 'UnanalyzedCode 7', 'UndefinedClass 16', 'UnanalyzedCode 17'],
            ],
            'propertyOfAClassThatClassExistsFoundDoesNotStop' => [
                '<?php
                    final class A { public int $p = 1; }
                    function f(object $o): void {
                        if (class_exists(Missing::class) && ($o instanceof A || $o instanceof Missing)) {
                            if ($o->p) { echo 1; }
                            $o->p = 2;
                            echo strlen([]);
                        }
                    }
                    function g(object $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            if ($o->p) { echo 1; }
                            echo strlen([]);
                        }
                    }
                    function h(Countable $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            if ($o->p) { echo 1; }
                            echo strlen([]);
                        }
                    }',
                ['InvalidArgument 7', 'InvalidArgument 13', 'InvalidArgument 19'],
            ],
            'assertionOfAMethodOfOneOfTheTypesOfAReceiverIsNotThatOfAClassThatClassExistsFound' => [
                '<?php
                    final class A {
                        /** @psalm-assert !null $v */
                        public function check(?string $v): void {
                            if ($v === null) { throw new Exception(); }
                        }
                    }
                    function f(object $o, ?string $v): void {
                        if (class_exists(Missing::class) && ($o instanceof A || $o instanceof Missing)) {
                            $o->check($v);
                            if ($v === null) { echo 1; }
                            echo strlen([]);
                        }
                    }',
                ['InvalidArgument 12'],
            ],
            'valueTheConditionStopsForReplacedInALoop' => [
                '<?php
                    final class A {
                        public function __construct(private object $o) {}
                        private function set(): void { $this->o = new ArrayObject(); }
                        public function f(): void {
                            $n = 0;
                            if ($this->o instanceof Missing) {
                                do {
                                    $n = $n + 1;
                                    if ($n > 3) { $this->set(); }
                                } while ($this->o->x());
                                echo strlen([]);
                            }
                        }
                    }',
                ['UndefinedClass 7', 'UndefinedClass 11', 'MixedMethodCall 11', 'UnanalyzedCode 12'],
            ],
            'globalWrittenByACallAfterAStopInALoop' => [
                '<?php
                    function set(): void { global $g; $g = 1; }
                    /** @param list<int> $l */
                    function f(array $l): void {
                        global $g;
                        $g = null;
                        $n = 0;
                        foreach ($l as $x) {
                            $n = $n + $x;
                            if ($g !== null) { echo 1; }
                            Missing::make();
                            set();
                        }
                    }',
                ['UndefinedClass 11', 'UnanalyzedCode 12'],
            ],
            'variableWrittenByACallAfterAStopInALoop' => [
                '<?php
                    final class A {
                        public ?int $p = null;
                        public function set(): void { $this->p = 1; }
                        /** @param list<int> $l */
                        public function f(array $l): void {
                            $this->p = null;
                            $m = [];
                            $n = 0;
                            foreach ($l as $x) {
                                $n = $n + $x;
                                if ($this->p !== null) { echo 1; }
                                if ($m !== []) { echo 1; }
                                Missing::make();
                                $this->set();
                                preg_match("/a/", "a", $m);
                            }
                        }
                    }',
                ['UndefinedClass 14', 'UnanalyzedCode 15'],
            ],
            'propertyWrittenAfterAStopInALoop' => [
                '<?php
                    final class A {
                        private ?int $t = null;
                        private ?int $u = null;
                        private static ?int $s = null;
                        private function other(): void { $this->u = 1; }
                        /** @param list<int> $l */
                        public function f(array $l): void {
                            $this->t = null;
                            $this->u = null;
                            self::$s = null;
                            foreach ($l as $x) {
                                if ($this->t !== null) { echo 1; }
                                if ($this->u !== null) { echo 1; }
                                if (self::$s !== null) { echo 1; }
                                Missing::make();
                                $this->t = $x;
                                self::$s = $x;
                                $this->other();
                            }
                        }
                    }',
                ['UndefinedClass 16', 'UnanalyzedCode 17'],
            ],
            'propertyWrittenThroughThisAfterAStopInALoop' => [
                '<?php
                    /** @implements ArrayAccess<string, int> */
                    final class A implements ArrayAccess {
                        public ?int $p = null;
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(mixed $offset): int { return 1; }
                        public function offsetSet(mixed $offset, mixed $value): void { $this->p = 1; }
                        public function offsetUnset(mixed $offset): void {}
                        /** @param list<int> $l */
                        public function f(array $l): void {
                            $this->p = null;
                            foreach ($l as $_) {
                                if ($this->p !== null) { echo 1; }
                                echo Missing::$s;
                                $this[""] = 1;
                            }
                        }
                        /** @param list<int> $l */
                        public function g(array $l): void {
                            $this->p = null;
                            foreach ($l as $_) {
                                if ($this->p !== null) { echo 1; }
                                echo Missing::$s;
                                foreach ($this as &$v) { $v = 1; }
                            }
                        }
                    }',
                ['UndefinedClass 14', 'UnanalyzedCode 15', 'UndefinedClass 23', 'UnanalyzedCode 24'],
            ],
            'variableFirstAssignedAfterAStopInALoop' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l): void {
                        foreach ($l as $x) {
                            echo $prev ?? "none";
                            if (isset($prev)) { echo $prev; }
                            Missing::make();
                            $prev = $x;
                        }
                    }
                    /** @param list<int> $l */
                    function g(array $l): void {
                        foreach ($l as $x) {
                            if ($x > 1) { echo $prev; }
                            Missing::make();
                            $prev = $x;
                        }
                    }
                    function h(array $l): void {
                        foreach ($l as $x) {
                            $y = $x;
                            echo $y;
                            Missing::make();
                            $y = 1;
                        }
                    }',
                [
                    'UndefinedClass 7',
                    'UnanalyzedCode 8',
                    'PossiblyUndefinedVariable 14',
                    'UndefinedClass 15',
                    'UnanalyzedCode 16',
                    'MixedAssignment 20',
                    'MixedAssignment 21',
                    'MixedArgument 22',
                    'UndefinedClass 23',
                    'UnanalyzedCode 24',
                ],
            ],
            'matchOfAValueAssignedBeforeAStopInALoop' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l): void {
                        $s = "a";
                        foreach ($l as $_) {
                            echo match ($s) { "a" => 1 };
                            $s = "b";
                            Missing::make();
                        }
                    }',
                ['UnhandledMatchCondition 6', 'UndefinedClass 8'],
            ],
            'endOfALoopWhoseBodyStopsIsNotReported' => [
                '<?php
                    function f(): void {
                        for ($i = 0; $i < 3; $i++) { Missing::make($i); }
                    }
                    function g(): void {
                        $i = 0;
                        do { Missing::make($i); } while ($i + 1 < 3);
                    }
                    function h(): void {
                        for ($i = 0; $i < 3; $i++) { echo strlen($i); Missing::make($i); }
                    }
                    function j(): void {
                        for ($i = 0; $i < 3; $i += $step) { Missing::make(); $step = 1; }
                    }',
                [
                    'UndefinedClass 3',
                    'UndefinedClass 7',
                    'InvalidScalarArgument 10',
                    'UndefinedClass 10',
                    'UndefinedClass 13',
                    'UnanalyzedCode 13',
                ],
            ],
            'endOfALoopWhoseBodyStopsKeepsItsOwnIssues' => [
                '<?php
                    function f(int $n): void {
                        for ($i = 0; $i < 3; $i += strlen([])) {
                            if ($n < $i) { continue; }
                            Missing::make($i);
                        }
                    }
                    function g(): void {
                        do {
                            $i = 1;
                            Missing::make();
                        } while (strlen([]) < $i);
                    }
                    function h(int $n): void {
                        for ($i = 0; $i < 3; $i += $undefined) {
                            for ($j = 0; $j < 3; $j += strlen([])) {
                                if ($n < $j) { continue 2; }
                                Missing::make();
                            }
                        }
                    }',
                [
                    'InvalidArgument 3',
                    'UndefinedClass 5',
                    'UndefinedClass 11',
                    'InvalidArgument 12',
                    'InvalidArgument 16',
                    'UndefinedVariable 15',
                    'UndefinedClass 18',
                ],
            ],
            'branchesNotAnalysedAfterAStopAreReported' => [
                '<?php
                    function catches(): void {
                        try {
                            echo random_int(0, 1);
                        } catch (LogicException $_) {
                            Missing::make();
                        } catch (Exception $_) {
                            echo 1;
                        }
                    }
                    function finallyOfATry(): void {
                        try {
                            Missing::make();
                        } finally {
                            echo 1;
                        }
                    }
                    function elses(int $i): void {
                        if ($i === 1) {
                            echo 1;
                        } elseif ($i === 2) {
                            Missing::make();
                        } elseif ($i === 3) {
                            echo 3;
                        } else {
                            echo 4;
                        }
                    }
                    function condition(int $i): void {
                        if ($i === 1) {
                            echo 1;
                        } elseif (Missing::make()) {
                            echo 2;
                        }
                    }
                    function cases(int $i): void {
                        switch ($i) {
                            case 1:
                                echo 1;
                                break;
                            case Missing::make():
                            default:
                                echo 2;
                        }
                    }
                    function loop(): void {
                        foreach (Missing::make() as $_) {
                            echo 1;
                        }
                    }
                    function nothingLeft(int $i): void {
                        if ($i === 1) {
                            echo 1;
                        } else {
                            Missing::make();
                        }
                    }',
                [
                    'UndefinedClass 6', 'UnanalyzedCode 8',
                    'UndefinedClass 13', 'UnanalyzedCode 15',
                    'UndefinedClass 22', 'UnanalyzedCode 24',
                    'UndefinedClass 32', 'UnanalyzedCode 33',
                    'UndefinedClass 41', 'UnanalyzedCode 43',
                    'UndefinedClass 47', 'UnanalyzedCode 48',
                    'UndefinedClass 55',
                ],
            ],
            'variableWrittenByExtractAfterAStopInALoop' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l, array $vars): void {
                        $a = null;
                        $n = 0;
                        foreach ($l as $x) {
                            $n = $n + $x;
                            if ($a !== null) { echo 1; }
                            Missing::make();
                            extract($vars);
                        }
                    }',
                ['UndefinedClass 9', 'UnanalyzedCode 10'],
            ],
            'variableBoundByReferenceWrittenByExtractAfterAStopInALoop' => [
                '<?php
                    function f(array $a): void {
                        $b = &$a;
                        for ($i = 0; $i < 3; $i++) {
                            new Missing();
                            extract($a);
                        }
                    }',
                ['UndefinedClass 5', 'UnanalyzedCode 6'],
            ],
            'variableBoundByReferenceWrittenByIncludeAfterAStopInALoop' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l, array $a): void {
                        $b = &$a;
                        foreach ($l as $_) {
                            new Missing();
                            include "a.php";
                        }
                    }',
                ['UndefinedClass 6', 'UnanalyzedCode 7'],
            ],
            'variableBoundByReferenceWrittenByAVariableVariableAfterAStopInALoop' => [
                '<?php
                    function f(array $a, string $name): void {
                        $b = &$a;
                        while (rand(0, 1)) {
                            new Missing();
                            $$name = 1;
                        }
                    }',
                ['UndefinedClass 5', 'UnanalyzedCode 6'],
            ],
            'variableBoundByReferenceInAMethodWrittenByExtractAfterAStopInALoop' => [
                '<?php
                    final class A {
                        public ?int $p = null;
                        public function f(array $a): void {
                            $b = null;
                            $c = &$b;
                            for ($i = 0; $i < 3; $i++) {
                                if ($b !== null) { echo 1; }
                                if ($c !== null) { echo 1; }
                                $this->p = 1;
                                new Missing();
                                extract($a);
                            }
                        }
                    }',
                ['UndefinedClass 11', 'UnanalyzedCode 12'],
            ],
            'variableBoundByReferenceWrittenByExtractAfterAStopInTheLastExpressionsOfAFor' => [
                '<?php
                    function f(array $a): void {
                        $b = &$a;
                        for ($i = 0; $i < 3; $i++, new Missing(), extract($a)) {
                            echo $i;
                        }
                        echo 1;
                    }',
                ['UndefinedClass 4', 'UnanalyzedCode 7'],
            ],
            'matchOnAVariableAssignedAfterAStopInALoop' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l): void {
                        $s = "a";
                        $n = 0;
                        foreach ($l as $x) {
                            $n = $n + $x;
                            echo match ($s) { "a" => 1, "b" => 2 };
                            Missing::make();
                            $s = "b";
                        }
                    }',
                ['UndefinedClass 9', 'UnanalyzedCode 10'],
            ],
            'foreachThatIteratesNothingDoesNotStop' => [
                '<?php
                    function f(): void {
                        foreach ([] as $_) {
                            Missing::make();
                            echo 1;
                        }
                        echo strlen([]);
                    }',
                ['InvalidArgument 7'],
            ],
            'classMemberDoesNotStopTheOnesAfterIt' => [
                '<?php
                    final class A {
                        public const int B = Missing::B;
                        public const int C = Missing2::C;
                        public int $d = Missing::D;
                        public int $e = Missing2::E;
                    }
                    interface I {
                        public const int B = Missing::B;
                        public const int C = Missing2::C;
                    }',
                [
                    'UndefinedClass 9',
                    'UndefinedClass 10',
                    'UndefinedClass 3',
                    'UndefinedClass 4',
                    'UndefinedClass 5',
                    'UndefinedClass 6',
                ],
                '8.3',
            ],
            'cloneOfAnObjectOfAMissingClassStops' => [
                '<?php
                    function f(object $o): void {
                        if ($o instanceof Missing) {
                            $c = clone $o;
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 3', 'UndefinedClass 4', 'UnanalyzedCode 5'],
            ],
            'constantOfTheClassOfAnObjectOfAMissingClassStops' => [
                '<?php
                    function f(object $o): void {
                        if ($o instanceof Missing) {
                            $c = $o::A;
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 3', 'UndefinedClass 4', 'UnanalyzedCode 5'],
            ],
            'callableMayBeOfAMissingClass' => [
                '<?php
                    function f(?callable $c): void {
                        if ($c instanceof Missing) {
                            echo 1;
                        }
                    }',
                ['UndefinedClass 3'],
            ],
            'callableMayNotBeOfAMissingClass' => [
                '<?php
                    function f(?callable $c): void {
                        if (!$c instanceof Missing) {
                            echo 1;
                        }
                    }',
                ['UndefinedClass 3'],
            ],
            'callOfAnInvokableOfAMissingClassStops' => [
                '<?php
                    function f(callable $c): void {
                        if ($c instanceof Missing) {
                            $c();
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 3', 'UndefinedClass 4', 'UnanalyzedCode 5'],
            ],
            'issetOfThisOutsideOfAClassDoesNotStop' => [
                '<?php
                    if (isset($this)) {
                        echo 1;
                    }
                    echo strlen([]);',
                ['InvalidScope 2', 'InvalidArgument 5'],
            ],
            'nameOfAMissingClassIsNotCheckedAgainstAType' => [
                '<?php
                    interface I {}
                    /** @param class-string<I> $c */
                    function f(string $c): void { echo $c; }
                    f(Missing::class);',
                ['UndefinedClass 5'],
            ],
            'variableUnusedInAFunctionThatReturnsAMissingClassIsReported' => [
                '<?php
                    function f(int $p, int $unused): int {
                        $used = 2;
                        $dead = 1;
                        return Missing::f($used, $p);
                    }',
                ['UndefinedClass 5', 'UnusedVariable 4', 'UnusedParam 2'],
            ],
            'branchThatGoesOnStopsTheCodeAfterIt' => [
                '<?php
                    function f(bool $b): void {
                        $m = null;
                        if ($b) {
                            $m = Missing::make();
                        }
                        if ($m !== null) {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 5', 'UnanalyzedCode 7'],
            ],
            'throwOfAMissingClassDoesNotStopTheCodeAfterItsBranch' => [
                '<?php
                    function f(bool $b): void {
                        if ($b) {
                            throw Missing::make();
                        }
                        echo strlen([]);
                    }',
                ['UndefinedClass 4', 'InvalidArgument 6'],
            ],
            'nullsafeCallOfAnObjectOfAMissingClassStops' => [
                '<?php
                    /** @return Missing */
                    function m() { throw new Exception(); }

                    function f(): void {
                        $a = m()?->a();
                        echo strlen([]);
                    }',
                [
                    'UndefinedDocblockClass 2',
                    'DocblockTypeContradiction 6',
                    'RedundantConditionGivenDocblockType 6',
                    'UndefinedDocblockClass 6',
                    'UnanalyzedCode 7',
                ],
            ],
            'staticCallOnAnObjectOfAMissingClassStops' => [
                '<?php
                    /** @return Missing */
                    function m() { throw new Exception(); }

                    function f(): void {
                        $a = m()::a();
                        echo strlen([]);
                    }',
                ['UndefinedDocblockClass 2', 'UndefinedClass 6', 'UnanalyzedCode 7'],
            ],
            'staticPropertyOfTheClassOfAnObjectOfAMissingClassStops' => [
                '<?php
                    /** @return Missing */
                    function m() { throw new Exception(); }

                    function f(): void {
                        $a = m()::$a;
                        echo strlen([]);
                    }',
                ['UndefinedDocblockClass 2', 'UndefinedClass 6', 'UnanalyzedCode 7'],
            ],
            'newOfAMissingClassInAnArrayStops' => [
                '<?php
                    function f(): void {
                        $a = [new Missing(), 1];
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'UnanalyzedCode 4'],
            ],
            'newOfAMissingClassInAnArgumentStops' => [
                '<?php
                    function f(): void {
                        var_dump(1, new Missing());
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'ForbiddenCode 3', 'UnanalyzedCode 4'],
            ],
            'callOfAMissingClassInAnArrayStops' => [
                '<?php
                    function f(): void {
                        $a = [Missing::make(), 1];
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'UnanalyzedCode 4'],
            ],
            'callOfAMissingClassInAnArgumentStops' => [
                '<?php
                    function f(): void {
                        var_dump(1, Missing::make());
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'ForbiddenCode 3', 'UnanalyzedCode 4'],
            ],
            'callWithAnArgumentOfAMissingClassIsNotChecked' => [
                '<?php
                    function f(): int {
                        return strlen(Missing::make(), []);
                    }',
                ['UndefinedClass 3'],
            ],
            'callOfACallableWithAnArgumentOfAMissingClassIsNotChecked' => [
                '<?php
                    /** @param callable(string): int $c */
                    function f(callable $c): int {
                        return $c(Missing::make(), []);
                    }',
                ['UndefinedClass 4'],
            ],
            'magicCallWithAnArgumentOfAMissingClassIsNotChecked' => [
                '<?php
                    /**
                     * @method int m(string $s)
                     * @method static int s(string $s)
                     */
                    final class A {
                        public function __call(string $name, array $args): int { return count($args); }
                        public static function __callStatic(string $name, array $args): int { return count($args); }
                    }
                    function f(): int { return (new A())->m(Missing::make(), []); }
                    function g(): int { return A::s(Missing::make(), []); }',
                ['UndefinedClass 10', 'UndefinedClass 11'],
            ],
            'returnOfAnArrayWithAnItemOfAMissingClassIsNotChecked' => [
                '<?php
                    /** @return array<string, int> */
                    function f(): array {
                        return ["a" => Missing::make(), "b" => ""];
                    }',
                ['UndefinedClass 4'],
            ],
            'returnOfAMissingClassDoesNotStopTheCodeAfterItsBranch' => [
                '<?php
                    function f(bool $b): ?object {
                        if ($b) {
                            return Missing::make();
                        }
                        echo strlen([]);
                        return null;
                    }',
                ['UndefinedClass 4', 'InvalidArgument 6'],
            ],
            'argumentsOfACallOnNullAreAnalysed' => [
                '<?php
                    function f(): void {
                        $n = null;
                        $x = random_int(0, 5);
                        $n->a($x, $y = 1, strlen([]));
                        echo $y;
                        $n->a(preg_match("/a/", "a", $m));
                        echo count($m);
                        $n->a(...);
                        echo strlen([]);
                    }',
                [
                    'NullReference 5',
                    'InvalidArgument 5',
                    'NullReference 7',
                    'NullReference 9',
                    'InvalidArgument 10',
                ],
                '8.1',
            ],
            'propertyOfNullIsNull' => [
                '<?php
                    function f(): ?int {
                        $n = null;
                        $x = $n->p;
                        $n->p->m();
                        return $x;
                    }',
                ['NullPropertyFetch 4', 'NullPropertyFetch 5', 'NullReference 5'],
            ],
            'yieldFromNullIsNull' => [
                '<?php
                    function f(): Generator {
                        $n = null;
                        $x = yield from $n;
                        echo strlen([]);
                        return $x;
                    }',
                ['NullIterator 4', 'InvalidArgument 5'],
            ],
            'propertyOfAValueThatCannotExistDoesNotStop' => [
                '<?php
                    function f(int $i): void {
                        if (is_string($i)) {
                            $i->p;
                            echo strlen([]);
                        }
                    }',
                ['TypeDoesNotContainType 3', 'MixedPropertyFetch 4', 'InvalidArgument 5'],
            ],
            'callOnNullDoesNotStop' => [
                '<?php
                    function f(): void {
                        $n = null;
                        $n->a();
                        $n->b;
                        echo strlen([]);
                    }',
                ['NullReference 4', 'NullPropertyFetch 5', 'InvalidArgument 6'],
            ],
            'switchThatDoesNotStop' => [
                '<?php
                    function f(int $i): void {
                        switch ($i) {
                            case 1:
                                echo 1;
                                break;
                            default:
                                echo 2;
                        }
                        echo strlen([]);
                    }',
                ['InvalidArgument 10'],
            ],
            'variableAssignedAfterAStopInALoopIsNotWhatItWasBeforeIt' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l, string $s): void {
                        $previous = null;
                        $n = 0;
                        foreach ($l as $i) {
                            if ($previous !== null) {
                                echo $previous;
                            }
                            if ($s === null) {
                                echo $i;
                            }
                            $n++;
                            Missing::make();
                            $previous = 1;
                            $n = 5;
                        }
                    }',
                ['TypeDoesNotContainNull 10', 'UndefinedClass 14', 'UnanalyzedCode 15'],
            ],
            'variableCapturedByReferenceAssignedAfterAStop' => [
                '<?php
                    $a = null;
                    $f = function () use (&$a): void {
                        if ($a === 1) {
                            echo 1;
                        }
                        Missing::make();
                        $a = 1;
                    };
                    $f();',
                ['UndefinedClass 7', 'UnanalyzedCode 8'],
            ],
            'unanalyzedCodeIsSuppressedWhereItIsReported' => [
                '<?php
                    function f(): void {
                        Missing::make();
                        /** @psalm-suppress UnanalyzedCode */
                        echo strlen([]);
                    }',
                ['UndefinedClass 3'],
            ],
            'classSuppressionIsNotUnusedAfterAStop' => [
                '<?php
                    /** @psalm-suppress InvalidArgument */
                    final class A {
                        public function a(): void {
                            Missing::make();
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 5', 'UnanalyzedCode 6'],
            ],
            'loopTheAnalysisStopsInStopsTheCodeAfterIt' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l): int {
                        $n = 0;
                        foreach ($l as $_) {
                            if (Missing::$debug) {
                                continue;
                            }
                            $n = 5;
                        }
                        if ($n === 5) {
                            return 1;
                        }
                        return 0;
                    }',
                ['UndefinedClass 6', 'UnanalyzedCode 7'],
            ],
            'switchTheAnalysisStopsInStopsTheCodeAfterIt' => [
                '<?php
                    function f(int $i): int {
                        switch ($i) {
                            case 1:
                                $a = Missing::make();
                                $b = 1;
                                break;
                            default:
                                $b = 2;
                        }
                        return $b;
                    }',
                ['UndefinedClass 5', 'UnanalyzedCode 6'],
            ],
            'catchTheAnalysisStopsInStopsTheCodeAfterIt' => [
                '<?php
                    function f(): int {
                        try {
                            $a = random_int(1, 2);
                        } catch (Exception $_) {
                            $m = Missing::make();
                            $a = 3;
                        }
                        return $a;
                    }',
                ['UndefinedClass 6', 'UnanalyzedCode 7'],
            ],
            'variableOnlyReadAfterTheAnalysisStoppedIsNotUnused' => [
                '<?php
                    function f(bool $b): int {
                        $a = random_int(1, 2);
                        $c = 5;
                        if ($b) {
                            $m = Missing::make($a);
                            return $m->run($c);
                        }
                        return 1;
                    }',
                ['UndefinedClass 6', 'UnanalyzedCode 7'],
            ],
            'variableOnlyReadAfterAStopInASwitchOrACatchIsNotUnused' => [
                '<?php
                    function f(int $i): void {
                        $a = random_int(1, 2);
                        switch ($i) {
                            case 1:
                                Missing::go();
                                echo $a;
                        }
                    }
                    function g(): void {
                        $a = random_int(1, 2);
                        try {
                            echo random_int(1, 2);
                        } catch (Exception $e) {
                            Missing::go();
                            echo $a;
                        }
                    }',
                ['UndefinedClass 6', 'UnanalyzedCode 7', 'UndefinedClass 15', 'UnanalyzedCode 16'],
            ],
            'referenceOnlyWrittenAfterAStopIsNotUnused' => [
                '<?php
                    function f(int &$p): void {
                        try {
                            echo random_int(1, 2);
                        } catch (Exception $e) {
                            Missing::go();
                            $p = 5;
                        }
                    }
                    /** @param array<string, int> $p */
                    function g(array &$p): void {
                        $x = &$p["k"];
                        try {
                            echo random_int(1, 2);
                        } catch (Exception $e) {
                            Missing::go();
                            $x = 5;
                        }
                    }
                    function h(): void {
                        global $g;
                        try {
                            echo random_int(1, 2);
                        } catch (Exception $e) {
                            Missing::go();
                            $g = 5;
                        }
                    }',
                [
                    'UndefinedClass 6',
                    'UnanalyzedCode 7',
                    'UndefinedClass 16',
                    'UnanalyzedCode 17',
                    'UndefinedClass 25',
                    'UnanalyzedCode 26',
                ],
            ],
            'codeAfterAStopThatReadsEveryVariable' => [
                '<?php
                    function f(int $i): void {
                        $a = 1;
                        switch ($i) {
                            case 1:
                                Missing::go();
                                include "a.php";
                        }
                    }
                    function g(int $i): void {
                        $a = 1;
                        switch ($i) {
                            case 1:
                                Missing::go();
                                var_dump(get_defined_vars());
                        }
                    }
                    function h(int $i): void {
                        $a = 1;
                        switch ($i) {
                            case 1:
                                Missing::go();
                                eval("echo \$a;");
                        }
                    }
                    function j(int $i): void {
                        $a = 1;
                        $n = "a";
                        switch ($i) {
                            case 1:
                                Missing::go();
                                echo $$n;
                        }
                    }',
                [
                    'UndefinedClass 6',
                    'UnanalyzedCode 7',
                    'UndefinedClass 14',
                    'UnanalyzedCode 15',
                    'UndefinedClass 22',
                    'UnanalyzedCode 23',
                    'UndefinedClass 31',
                    'UnanalyzedCode 32',
                ],
            ],
            'variableReadAfterTheBlockThatStoppedIsNotUnused' => [
                '<?php
                    function f(int $i): void {
                        $a = 1;
                        switch ($i) {
                            case 1:
                                $a = 2;
                                Missing::go();
                            case 2:
                                echo $a;
                        }
                    }
                    function g(int $i, bool $q): void {
                        $a = 1;
                        switch ($i) {
                            case 1:
                                if ($q) {
                                    $a = 2;
                                    Missing::go();
                                }
                        }
                        echo $a;
                    }
                    function h(bool $q): void {
                        $a = 1;
                        try {
                            echo random_int(1, 2);
                        } catch (Exception $e) {
                            if ($q) {
                                $a = 2;
                                Missing::go();
                            }
                        }
                        echo $a;
                    }',
                [
                    'UndefinedClass 7',
                    'UnanalyzedCode 9',
                    'UndefinedClass 18',
                    'UnanalyzedCode 21',
                    'UndefinedClass 30',
                    'UnanalyzedCode 33',
                ],
            ],
            'variableThatTheCodeNotAnalysedDoesNotReadIsUnused' => [
                '<?php
                    function f(int $i, int $unused): int {
                        $never = 1;
                        $written = 2;
                        if ($i) {
                            return Missing::run();
                        }
                        $written = 4;
                        [$destructured] = [5];
                        return 1;
                    }',
                [
                    'UndefinedClass 6',
                    'UnusedVariable 3',
                    'UnusedVariable 4',
                    'UnusedVariable 8',
                    'UnusedVariable 9',
                    'UnusedParam 2',
                ],
            ],
            'variableThatOnlyAnotherScopeReadsIsUnused' => [
                '<?php
                    $outside = 1;
                    if (random_int(0, 1)) {
                        return Missing::go();
                    }
                    function f(int $outside): int {
                        $a = 1;
                        $b = 2;
                        $c = 3;
                        if ($outside) {
                            return Missing::go();
                        }
                        $f = function (int $b) use ($c): void {
                            $a = 2;
                            echo $a, $b, $c;
                        };
                        $f(1);
                        return 1;
                    }',
                [
                    'UndefinedClass 4',
                    'UndefinedClass 11',
                    'UnusedVariable 7',
                    'UnusedVariable 8',
                    'UnusedVariable 2',
                ],
            ],
            'variableReadInAClosureWhoseAnalysisStoppedIsNotUnused' => [
                '<?php
                    function f(int $i): void {
                        $a = 1;
                        $g = function () use ($a, $i): void {
                            $b = 2;
                            switch ($i) {
                                case 1:
                                    Missing::go();
                                    echo $a, $b;
                            }
                        };
                        $g();
                    }
                    function h(): void {
                        $c = 1;
                        $g = fn(): int => Missing::go() + $c;
                        echo $g();
                    }',
                ['UndefinedClass 8', 'UnanalyzedCode 9', 'UndefinedClass 16', 'UnanalyzedCode 16'],
            ],
            'variableOnlyModifiedIsUnused' => [
                '<?php
                    function f(int $i): int {
                        $a = 1;
                        $a++;
                        $b = "";
                        $b .= "x";
                        if ($i) {
                            return Missing::go();
                        }
                        return 1;
                    }',
                [
                    'UndefinedClass 8',
                    'UnusedVariable 3',
                    'UnusedVariable 4',
                    'UnusedVariable 5',
                    'UnusedVariable 6',
                ],
            ],
            'variableThatAReturnOfAMissingClassDoesNotReadIsUnused' => [
                '<?php
                    function f(int $p): int {
                        $a = 2;
                        return Missing::run("a");
                    }',
                ['UndefinedClass 4', 'UnusedVariable 3', 'UnusedParam 2'],
            ],
            'suppressionOfAFunctionWhoseAnalysisStoppedIsNotUnused' => [
                '<?php
                    /** @psalm-suppress InvalidArgument */
                    function f(): void {
                        Missing::go();
                        echo strlen([]);
                    }
                    /** @psalm-suppress InvalidArgument */
                    function g(): void {
                        echo 1;
                    }',
                ['UndefinedClass 4', 'UnanalyzedCode 5', 'UnusedPsalmSuppress 7'],
            ],
            'whatAReturnOfAMissingClassReadsIsNotUnused' => [
                '<?php
                    function f(int $p, bool $b): array {
                        $a = 2;
                        $c = 3;
                        if ($b) {
                            return Missing::run(compact("c")) + $a + $p;
                        }
                        return [];
                    }',
                ['UndefinedClass 6', 'UnanalyzedCode 6'],
            ],
            'variablesThatAReturnOfAMissingClassMayReadByTheirNameAreNotUnused' => [
                '<?php
                    /** @return mixed */
                    function anyName(string $name) {
                        $a = 2;
                        return Missing::run(compact($name));
                    }

                    /** @return mixed */
                    function partOfTheName(string $end) {
                        $b1 = 2;
                        return Missing::run(compact("b" . $end));
                    }',
                ['UndefinedClass 5', 'UndefinedClass 11'],
            ],
            'variablesThatAClosureNotAnalysedOnlyWritesByReferenceAreNotUnused' => [
                '<?php
                    /** @return mixed */
                    function increments() {
                        $n = 0;
                        return Missing::make()->each(function () use (&$n): void { $n++; });
                    }

                    /** @return mixed */
                    function assigns() {
                        $n = 0;
                        return Missing::make()->each(function () use (&$n): void { $n = 1; });
                    }

                    /** @return mixed */
                    function iterates() {
                        $n = 0;
                        return Missing::make()->each(function () use (&$n): void { foreach ([1] as $n) {} });
                    }',
                ['UndefinedClass 5', 'UnanalyzedCode 5', 'UndefinedClass 11', 'UnanalyzedCode 11', 'UndefinedClass 17', 'UnanalyzedCode 17'],
            ],
            'whatAThrowOfAMissingClassReadsIsNotUnused' => [
                '<?php
                    function f(int $p): void {
                        $a = 2;
                        throw Missing::make()->run($a, $p);
                    }',
                ['UndefinedClass 4', 'UnanalyzedCode 4'],
            ],
            'propertySetAfterTheAnalysisStoppedIsNotUninitialized' => [
                '<?php
                    final class A {
                        private int $a;
                        private int $b;
                        private object $m;
                        public function __construct() {
                            $this->m = Missing::make();
                            $this->a = 1;
                            $this->setB();
                        }
                        private function setB(): void { $this->b = 2; }
                        public function get(): array { return [$this->a, $this->b, $this->m]; }
                    }',
                ['UndefinedClass 7', 'UnanalyzedCode 8'],
            ],
            'propertySetInAMethodTheAnalysisStoppedInIsNotUninitialized' => [
                '<?php
                    final class A {
                        private int $a;
                        public function __construct() {
                            $this->setA();
                        }
                        private function setA(): void {
                            Missing::make();
                            $this->a = 2;
                        }
                        public function get(): int { return $this->a; }
                    }',
                ['UndefinedClass 8', 'UnanalyzedCode 9'],
            ],
            'propertyNeverSetIsReported' => [
                '<?php
                    final class A {
                        private int $a;
                        public function __construct() {
                            echo 1;
                        }
                        public function get(): int { return $this->a; }
                    }',
                ['PropertyNotSetInConstructor 3'],
            ],
            'foreachOverNullDoesNotStop' => [
                '<?php
                    function f(): int {
                        $n = null;
                        $sum = 0;
                        foreach ($n as $i) {
                            $sum += $i;
                        }
                        echo strlen([]);
                        return $sum;
                    }',
                ['NullIterator 5', 'InvalidArgument 8'],
            ],
            'yieldFromNullDoesNotStop' => [
                '<?php
                    function f(): Generator {
                        $n = null;
                        yield from $n;
                        echo strlen([]);
                    }',
                ['NullIterator 4', 'InvalidArgument 5'],
            ],
            'invalidThrowDoesNotStopTheCodeAfterItsBranch' => [
                '<?php
                    function f(bool $b): void {
                        if ($b) {
                            throw new stdClass();
                        }
                        echo strlen([]);
                    }',
                ['InvalidThrow 4', 'InvalidArgument 6'],
            ],
            'closureUseWithTheNameOfAParamDoesNotStop' => [
                '<?php
                    function f(int $i): Closure {
                        $c = function (int $i) use ($i): int { return $i; };
                        echo strlen([]);
                        return $c;
                    }',
                ['DuplicateParam 3', 'UnusedVariable 3', 'InvalidArgument 4'],
            ],
            'suppressionOfAStatementThatNeverRunsEndsWithIt' => [
                '<?php
                    function f(bool $b): void {
                        if ($b) {
                            return;
                            /** @psalm-suppress InvalidArgument */
                            echo strlen([]);
                        }
                        echo strlen([]);
                    }',
                ['UnevaluatedCode 6', 'InvalidArgument 8', 'UnusedPsalmSuppress 5'],
            ],
            'branchThatLeavesAlsoStopsTheCodeAfterIt' => [
                '<?php
                    function f(int $i): int {
                        if ($i === 1) {
                            $m = Missing::make();
                            return $m->run();
                        } elseif ($i === 2) {
                            $m = Missing::make();
                            throw $m->getException();
                        } else {
                            $i = 4;
                        }
                        echo $i;
                        return strlen([]);
                    }',
                ['UndefinedClass 4', 'UnanalyzedCode 5'],
            ],
            'elseThatLeavesAlsoStopsTheCodeAfterIt' => [
                '<?php
                    function f(int $i): int {
                        if ($i === 1) {
                            $i = 4;
                        } else {
                            $m = Missing::make();
                            return $m->run();
                        }
                        echo $i;
                        return strlen([]);
                    }',
                ['UndefinedClass 6', 'UnanalyzedCode 7'],
            ],
            'caseThatLeavesAlsoStopsTheCodeAfterTheSwitch' => [
                '<?php
                    function f(int $i): int {
                        switch ($i) {
                            case 1:
                                $m = Missing::make();
                                return $m->run();
                            default:
                                $b = 2;
                        }
                        echo $b;
                        return strlen([]);
                    }',
                ['UndefinedClass 5', 'UnanalyzedCode 6'],
            ],
            'catchThatLeavesAlsoStopsTheCodeAfterIt' => [
                '<?php
                    function f(): int {
                        try {
                            $a = random_int(1, 2);
                        } catch (Exception $_) {
                            $m = Missing::make();
                            return $m->run();
                        }
                        echo $a;
                        return strlen([]);
                    }',
                ['UndefinedClass 6', 'UnanalyzedCode 7'],
            ],
            'callOfAnObjectOfAMissingClassStops' => [
                '<?php
                    function f(object $o): int {
                        if ($o instanceof Missing) {
                            $a = $o->a();
                            return $a->b();
                        }
                        return strlen([]);
                    }',
                ['UndefinedClass 3', 'UndefinedClass 4', 'UnanalyzedCode 5'],
            ],
            'accessToAnObjectThatMayBeOfAMissingClassStops' => [
                '<?php
                    final class A {
                        public const int C = 1;
                        public static int $s = 1;
                        public int $p = 1;
                        public function m(): int { return 1; }
                        public static function n(): int { return 1; }
                    }
                    function call(object $o): void {
                        if ($o instanceof A || $o instanceof Missing) {
                            echo $o->m();
                            echo strlen([]);
                        }
                    }
                    function fetch(object $o): void {
                        if ($o instanceof A || $o instanceof Missing) {
                            echo $o->p;
                            echo strlen([]);
                        }
                    }
                    function staticCall(object $o): void {
                        if ($o instanceof A || $o instanceof Missing) {
                            echo $o::n();
                            echo strlen([]);
                        }
                    }
                    function staticFetch(object $o): void {
                        if ($o instanceof A || $o instanceof Missing) {
                            echo $o::$s;
                            echo strlen([]);
                        }
                    }
                    function constant_(object $o): void {
                        if ($o instanceof A || $o instanceof Missing) {
                            echo $o::C;
                            echo strlen([]);
                        }
                    }
                    function clone_(object $o): void {
                        if ($o instanceof A || $o instanceof Missing) {
                            $c = clone $o;
                            echo strlen([]);
                        }
                    }',
                [
                    'UndefinedClass 10', 'UndefinedClass 11', 'UnanalyzedCode 12',
                    'UndefinedClass 16', 'UndefinedClass 17', 'UnanalyzedCode 18',
                    'UndefinedClass 22', 'UndefinedClass 23', 'UnanalyzedCode 24',
                    'UndefinedClass 28', 'UndefinedClass 29', 'UnanalyzedCode 30',
                    'UndefinedClass 34', 'UndefinedClass 35', 'UnanalyzedCode 36',
                    'UndefinedClass 40', 'UndefinedClass 41', 'UnanalyzedCode 42',
                ],
                '8.3',
            ],
            'callOfAnObjectThatMayBeOfAMissingClassThatIsSuppressedDoesNotStop' => [
                '<?php
                    final class A { public function a(): int { return 1; } }
                    /** @psalm-suppress UndefinedDocblockClass */
                    final class B {
                        /** @var A|Missing */
                        private object $o;
                        public function __construct(A $o) { $this->o = $o; }
                        public function f(): void {
                            echo $this->o->a();
                            echo strlen([]);
                        }
                    }',
                ['InvalidArgument 10'],
            ],
            'loopWithSeveralPassesKeepsItsIssues' => [
                '<?php
                    /** @param list<int> $l */
                    function f(array $l): void {
                        $n = 0;
                        foreach ($l as $x) {
                            echo strlen([]);
                            $n = $n + $x;
                            $m = Missing::make($n);
                            $m->run();
                        }
                        echo strlen([]);
                    }',
                ['InvalidArgument 6', 'UndefinedClass 8', 'UnanalyzedCode 9'],
            ],
            'doLoopWithSeveralPassesKeepsItsIssues' => [
                '<?php
                    function f(int $x): void {
                        $n = 0;
                        do {
                            echo strlen([]);
                            $n = $n + $x;
                            $m = Missing::make($n);
                            $m->run();
                        } while ($n < 10);
                        echo $n;
                    }',
                ['InvalidArgument 5', 'UndefinedClass 7', 'UnanalyzedCode 8'],
            ],
            'loopWhoseConditionWaitsForTheCodeNotAnalysed' => [
                '<?php
                    function f(): void {
                        $found = false;
                        while (!$found) {
                            $m = Missing::make();
                            $found = true;
                        }
                        echo strlen([]);
                    }',
                ['UndefinedClass 5', 'UnanalyzedCode 6'],
            ],
            'loopWhoseConditionStopsTheAnalysis' => [
                '<?php
                    function f(): void {
                        while (Missing::a()) {
                            echo 1;
                        }
                        echo strlen([]);
                    }',
                ['UndefinedClass 3', 'UnanalyzedCode 4'],
            ],
            'caseAfterTheOneTheAnalysisStopsInDoesNotResumeIt' => [
                '<?php
                    function f(int $i): int {
                        switch ($i) {
                            case 1:
                                Missing::make();
                                $b = 1;
                                break;
                            case 2:
                                echo 1;
                                return 0;
                            default:
                                $b = 2;
                        }
                        return $b;
                    }',
                ['UndefinedClass 5', 'UnanalyzedCode 6'],
            ],
            'caseValueStopsTheAnalysis' => [
                '<?php
                    function f(int $i): int {
                        switch ($i) {
                            case Missing::a():
                                $b = 1;
                                break;
                            default:
                                $b = 2;
                        }
                        return $b;
                    }',
                ['UndefinedClass 4', 'UnanalyzedCode 5'],
            ],
            'finallyIsNotAnalysedAfterAStop' => [
                '<?php
                    function f(bool $b): int {
                        $a = null;
                        try {
                            if ($b) {
                                $m = Missing::make();
                                $a = "x";
                                return $m->run();
                            }
                        } finally {
                            if ($a !== null) {
                                echo $a;
                            }
                        }
                        return 1;
                    }',
                ['UndefinedClass 6', 'UnanalyzedCode 7'],
            ],
            'nestedBlockStopsTheCodeAfterIt' => [
                '<?php
                    function f(): void {
                        {
                            $m = Missing::make();
                            $m->run();
                        }
                        echo strlen([]);
                    }',
                ['UndefinedClass 4', 'UnanalyzedCode 5'],
            ],
            'propertyOfAnObjectOfAMissingClassStops' => [
                '<?php
                    function f(object $o): void {
                        if ($o instanceof Missing) {
                            $a = $o->foo;
                            $a->bar();
                        }
                    }',
                ['UndefinedClass 3', 'UndefinedClass 4', 'UnanalyzedCode 5'],
            ],
            'propertyOfAnObjectOfAMissingClassInIssetDoesNotStop' => [
                '<?php
                    function f(object $o): void {
                        if ($o instanceof Missing) {
                            echo isset($o->foo) ? 1 : 2;
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 3', 'UndefinedClass 4', 'InvalidArgument 5'],
            ],
            'writeOfAPropertyOfAnObjectOfAMissingClassDoesNotStop' => [
                '<?php
                    function f(object $o): void {
                        if ($o instanceof Missing) {
                            $o->foo = 1;
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 3', 'UndefinedClass 4', 'InvalidArgument 5'],
            ],
            'argumentsOfACallOnAnObjectOfAMissingClassAreAnalysed' => [
                '<?php
                    function f(object $o): void {
                        if ($o instanceof Missing) {
                            $o->a(strlen([]));
                        }
                    }
                    interface HasMissing {
                        /** @return ?Missing */
                        public function m();
                    }
                    function g(HasMissing $h): void {
                        $h->m()?->a(strlen([]));
                    }
                    function h(object $o): void {
                        if ($o instanceof Missing) {
                            $o::a(strlen([]));
                        }
                    }',
                [
                    'UndefinedClass 3', 'UndefinedClass 4', 'InvalidArgument 4',
                    'UndefinedDocblockClass 12', 'InvalidArgument 12',
                    'UndefinedClass 15', 'UndefinedClass 16', 'InvalidArgument 16',
                    'UndefinedDocblockClass 8',
                ],
            ],
            'classOfAnIntersectionKnownInAnyOrderDoesNotStop' => [
                '<?php
                    class A {
                        public const int C = 1;
                        public static int $s = 1;
                        public int $p = 1;
                        public function m(): int { return 1; }
                        public static function n(): int { return 1; }
                    }
                    /** @return A&Missing */
                    function a() { throw new Exception(); }
                    /** @return Missing&A */
                    function b() { throw new Exception(); }
                    function f0(): void {
                        $o = a();
                        echo $o->m();
                        echo strlen([]);
                    }
                    function f1(): void {
                        $o = b();
                        echo $o->m();
                        echo strlen([]);
                    }
                    function f2(): void {
                        $o = a();
                        echo $o->p;
                        echo strlen([]);
                    }
                    function f3(): void {
                        $o = b();
                        echo $o->p;
                        echo strlen([]);
                    }
                    function f4(): void {
                        $o = a();
                        echo (clone $o)->p;
                        echo strlen([]);
                    }
                    function f5(): void {
                        $o = b();
                        echo (clone $o)->p;
                        echo strlen([]);
                    }',
                [
                    'UndefinedDocblockClass 9', 'UndefinedDocblockClass 11',
                    'UndefinedDocblockClass 15', 'InvalidArgument 16',
                    'UndefinedDocblockClass 20', 'InvalidArgument 21',
                    'InvalidArgument 26', 'InvalidArgument 31', 'InvalidArgument 36', 'InvalidArgument 41',
                ],
                '8.3',
            ],
            'memberTheMissingClassOfAnIntersectionMayHaveInAnyOrderStops' => [
                '<?php
                    class A {
                        public const int C = 1;
                        public static int $s = 1;
                        public int $p = 1;
                        public function m(): int { return 1; }
                        public static function n(): int { return 1; }
                    }
                    /** @return A&Missing */
                    function a() { throw new Exception(); }
                    /** @return Missing&A */
                    function b() { throw new Exception(); }
                    function f0(): void {
                        $o = a();
                        $o->unknown();
                        echo strlen([]);
                    }
                    function f1(): void {
                        $o = b();
                        $o->unknown();
                        echo strlen([]);
                    }
                    function f2(): void {
                        $o = a();
                        echo $o->unknown;
                        echo strlen([]);
                    }
                    function f3(): void {
                        $o = b();
                        echo $o->unknown;
                        echo strlen([]);
                    }
                    function f4(): void {
                        $o = a();
                        $o();
                        echo strlen([]);
                    }
                    function f5(): void {
                        $o = b();
                        $o();
                        echo strlen([]);
                    }',
                [
                    'UndefinedDocblockClass 9', 'UndefinedDocblockClass 11',
                    'UndefinedDocblockClass 15', 'UnanalyzedCode 16',
                    'UndefinedDocblockClass 20', 'UnanalyzedCode 21',
                    'UndefinedDocblockClass 25', 'UnanalyzedCode 26',
                    'UndefinedDocblockClass 30', 'UnanalyzedCode 31',
                    'UndefinedDocblockClass 35', 'UnanalyzedCode 36',
                    'UndefinedDocblockClass 40', 'UnanalyzedCode 41',
                ],
                '8.3',
            ],
            'staticMemberOfAnIntersectionKnownInAnyOrderDoesNotStop' => [
                '<?php
                    class A {
                        public const int C = 1;
                        public static int $s = 1;
                        public int $p = 1;
                        public function m(): int { return 1; }
                        public static function n(): int { return 1; }
                    }
                    /** @return A&Missing */
                    function a() { throw new Exception(); }
                    /** @return Missing&A */
                    function b() { throw new Exception(); }
                    function f0(): void {
                        $o = a();
                        echo $o::n();
                        echo strlen([]);
                    }
                    function f1(): void {
                        $o = b();
                        echo $o::n();
                        echo strlen([]);
                    }
                    function f2(): void {
                        $o = a();
                        echo $o::$s;
                        echo strlen([]);
                    }
                    function f3(): void {
                        $o = b();
                        echo $o::$s;
                        echo strlen([]);
                    }
                    function f4(): void {
                        $o = a();
                        echo $o::C;
                        echo strlen([]);
                    }
                    function f5(): void {
                        $o = b();
                        echo $o::C;
                        echo strlen([]);
                    }',
                [
                    'UndefinedDocblockClass 9', 'UndefinedDocblockClass 11', 'InvalidArgument 16', 'InvalidArgument 21',
                    'InvalidArgument 26', 'InvalidArgument 31', 'InvalidArgument 36', 'InvalidArgument 41',
                ],
                '8.3',
            ],
            'pseudoStaticMethodOfAnIntersectionKnownInAnyOrderDoesNotStop' => [
                '<?php
                    /** @method static int n() */
                    class A {
                        public static function __callStatic(string $name, array $args): int { return 1; }
                    }
                    interface HasMissing {
                        /** @return Missing&A */
                        public function a();
                    }
                    function f(HasMissing $h): void {
                        $o = $h->a();
                        echo $o::n();
                        echo strlen([]);
                    }',
                ['InvalidArgument 13', 'UndefinedDocblockClass 7'],
            ],
            'unsetOfAPropertyOfAnObjectOfAMissingClassDoesNotStop' => [
                '<?php
                    function f(object $o): void {
                        if ($o instanceof Missing) {
                            unset($o->foo);
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 3', 'UndefinedClass 4', 'InvalidArgument 5'],
            ],
            'argumentsOfACallOnAnObjectThatMayBeOfAMissingClassAreAnalysedOnce' => [
                '<?php
                    final class A { public function m(int $i): int { return $i; } }
                    function f(object $o, ?int $i): void {
                        if ($o instanceof A || $o instanceof Missing) {
                            $o->m($i = $i === null ? 1 : $i);
                        }
                    }',
                ['UndefinedClass 4', 'UndefinedClass 5'],
            ],
            'memberTheMissingClassOfAnIntersectionThatIsNotReportedMayHave' => [
                '<?php
                    class A {}
                    /**
                     * @return Missing&A
                     * @psalm-suppress UndefinedDocblockClass
                     */
                    function b() { throw new Exception(); }
                    /** @psalm-suppress UndefinedDocblockClass, UndefinedClass, MixedArgument */
                    function f(): void {
                        $o = b();
                        echo $o->m();
                        echo $o->p;
                        echo $o::n();
                        echo $o::C;
                        echo strlen([]);
                    }
                    function g(object $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing && $o instanceof A) {
                            $o->m();
                            echo strlen([]);
                        }
                    }',
                ['InvalidArgument 15', 'InvalidArgument 20'],
            ],
            'closureTheAnalysisStopsInStopsOnlyItself' => [
                '<?php
                    function f(): void {
                        $v = 1;
                        $c = function () use (&$v): void {
                            $m = Missing::make();
                            $v = 3;
                            $m->run();
                        };
                        $c();
                        if ($v === 3) {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 5', 'UnanalyzedCode 6', 'InvalidArgument 11'],
            ],
            'whatAClosureReturnsOrYieldsAfterAStopIsUnknown' => [
                '<?php
                    $returns = function () {
                        $m = Missing::make();
                        $m->run();
                        return $m->id;
                    };
                    $yields = function () {
                        $m = Missing::make();
                        $m->run();
                        yield $m->id;
                    };
                    echo strlen($returns());
                    foreach ($yields() as $id) {
                        echo strlen($id);
                    }',
                [
                    'UndefinedClass 3',
                    'UnanalyzedCode 4',
                    'MissingClosureReturnType 2',
                    'UndefinedClass 8',
                    'UnanalyzedCode 9',
                    'MissingClosureReturnType 7',
                    'MixedArgument 12',
                    'MixedAssignment 13',
                    'MixedArgument 14',
                ],
            ],
            'returnAfterAnExpressionThatNeverReturns' => [
                '<?php
                    /** @return never */
                    function fail() {
                        throw new LogicException();
                    }

                    function f(): int {
                        echo fail();
                        return 1;
                    }

                    /** @param Closure(): never $_c */
                    function run(Closure $_c): void {}

                    run(function () {
                        echo fail();
                        return 1;
                    });',
                ['NoValue 8', 'UnevaluatedCode 9', 'NoValue 16', 'UnevaluatedCode 17'],
            ],
            'whatAClosureYieldsInAnExpressionThatIsNotAnalysedIsUnknown' => [
                '<?php
                    $returns = function (): iterable {
                        return yield Missing::make();
                    };
                    $throws = function (): iterable {
                        throw Missing::make(yield 1);
                    };
                    $delegates = function (): iterable {
                        yield from MISSING;
                    };
                    foreach ($returns() as $_v) {
                        echo 1;
                    }
                    foreach ($throws() as $_v) {
                        echo 1;
                    }
                    foreach ($delegates() as $_v) {
                        echo 1;
                    }
                    echo strlen([]);',
                ['UndefinedClass 3', 'UndefinedClass 6', 'UndefinedConstant 9', 'InvalidArgument 20'],
            ],
            'whatAFunctionThatIsNotAnalysedReturnsIsUnknown' => [
                '<?php
                    function declared(Missing $_m): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function inferred(Missing $_m) {
                        return strtolower("A");
                    }

                    function throws(Missing $_m): int {
                        throw new LogicException();
                    }',
                [
                    'UndefinedClass 2',
                    'UnanalyzedCode 3',
                    'UndefinedClass 6',
                    'UnanalyzedCode 7',
                    'MissingReturnType 6',
                    'UndefinedClass 10',
                    'UnanalyzedCode 11',
                ],
            ],
            'literalReturnedAfterAStop' => [
                '<?php
                    /** @param Closure(): true $_c */
                    function run(Closure $_c): void {}

                    run(function () {
                        $m = Missing::make();
                        $m->run();
                        return true;
                    });',
                ['UndefinedClass 6', 'UnanalyzedCode 7'],
            ],
            'byRefParamSetAfterAStop' => [
                '<?php
                    /** @param-out int $o */
                    function f(?int &$o): void {
                        $m = Missing::make();
                        $o = 1;
                    }',
                ['UndefinedClass 4', 'UnanalyzedCode 5'],
            ],
            'generatorThatYieldsAfterAStop' => [
                '<?php
                    /** @return Generator<int, int> */
                    function f(): Generator {
                        $m = Missing::make();
                        yield 1;
                    }',
                ['UndefinedClass 4', 'UnanalyzedCode 5'],
            ],
            'functionsDeclaredAfterAStopAreAnalysed' => [
                '<?php
                    $app = Missing::make();
                    $app->run();
                    function f(): void {
                        echo strlen([]);
                    }
                    final class A {
                        public function m(): void { echo strlen([]); }
                    }',
                ['UndefinedClass 2', 'UnanalyzedCode 3', 'InvalidArgument 5', 'InvalidArgument 8'],
            ],
            'classWithAMissingParentIsNotAnalysed' => [
                '<?php
                    final class A extends Missing {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 2', 'UnanalyzedCode 3'],
            ],
            'classWithAMissingParentThatIsSuppressedIsNotAnalysed' => [
                '<?php
                    /** @psalm-suppress UndefinedClass */
                    final class A extends Missing {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['UnanalyzedCode 4'],
            ],
            'classWithAMissingInterfaceIsNotAnalysed' => [
                '<?php
                    final class A implements Missing {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 2', 'UnanalyzedCode 3'],
            ],
            'classWithAMissingAncestorIsNotAnalysed' => [
                '<?php
                    abstract class A extends Missing {}
                    final class B extends A {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 2', 'MissingDependency 3', 'UnanalyzedCode 4'],
            ],
            'methodWritingAPropertyOfAMissingAncestorIsCalled' => [
                '<?php
                    class A extends Missing {
                        public function f(): void {
                            $this->p = [];
                        }
                    }
                    /** @psalm-suppress MissingDependency */
                    function g(): void {
                        $a = new A();
                        $a->f();
                        echo strlen([]);
                    }',
                ['InvalidArgument 11', 'UndefinedClass 2', 'UnanalyzedCode 3'],
            ],
            'staticPropertyOfATraitUsedByATraitOfAClassWithAMissingAncestorIsAssigned' => [
                '<?php
                    trait T {
                        public static ?string $s = null;
                    }
                    trait U {
                        use T;
                    }
                    class A extends Missing {
                        use U;
                    }
                    class B extends A {}
                    /** @psalm-suppress MissingDependency */
                    function g(): void {
                        B::$s = "a";
                        A::$s = "b";
                        echo strlen([]);
                    }',
                ['InvalidArgument 16', 'UndefinedClass 8', 'UnanalyzedCode 9', 'MissingDependency 11'],
            ],
            'magicPropertyOfAClassWithAMissingAncestorIsReadInATrait' => [
                '<?php
                    class A extends Missing {
                        private ?string $p = null;
                        public function __get(string $name): ?string {
                            return $this->p;
                        }
                    }
                    trait T {
                        /** @psalm-suppress MissingDependency */
                        public function f(A $a): void {
                            if ($a->p !== null) {
                                return;
                            }
                            echo strlen([]);
                        }
                    }
                    final class B {
                        use T;
                    }',
                ['UndefinedClass 2', 'UnanalyzedCode 3', 'InaccessibleProperty 11', 'InvalidArgument 14'],
            ],
            'classWithoutAnAbstractMethodIsAnalysed' => [
                '<?php
                    abstract class A {
                        abstract public function f(): void;
                    }
                    final class B extends A {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['UnimplementedAbstractMethod 5', 'InvalidArgument 7'],
            ],
            'classWithoutSeveralAbstractMethodsIsReportedOnce' => [
                '<?php
                    abstract class A {
                        abstract public function f(): int;
                        abstract public function h(): void;
                    }
                    final class B extends A {
                        public function g(): string {
                            $this->h();
                            return $this->f();
                        }
                    }',
                ['UnimplementedAbstractMethod 6', 'InvalidReturnStatement 9', 'InvalidReturnType 7'],
            ],
            'classWithoutSeveralInterfaceMethodsIsReportedOnce' => [
                '<?php
                    interface A {
                        public function f(): int;
                        public function h(): void;
                    }
                    final class B implements A {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['UnimplementedInterfaceMethod 6', 'InvalidArgument 8'],
            ],
            'propertyOfAClassWithoutAnAbstractMethodIsInitialized' => [
                '<?php
                    abstract class A {
                        abstract protected function f(): int;
                    }
                    final class B extends A {
                        private int $a;
                        private int $b;
                        public function __construct() {
                            $this->a = $this->f();
                        }
                        public function g(): int {
                            return $this->a + $this->b;
                        }
                    }',
                ['UnimplementedAbstractMethod 5', 'PropertyNotSetInConstructor 7'],
            ],
            'anonymousClassWithoutAnAbstractMethodIsAnalysed' => [
                '<?php
                    abstract class A {
                        abstract public function f(): int;
                    }
                    $a = new class extends A {
                        public function g(): int {
                            echo strlen([]);
                            return $this->f();
                        }
                    };
                    echo $a->g();',
                ['UnimplementedAbstractMethod 5', 'InvalidArgument 7'],
            ],
            'enumWithoutAnAbstractMethodOfATraitIsAnalysed' => [
                '<?php
                    trait T {
                        abstract public function f(): int;
                        abstract public static function s(): string;
                    }
                    enum E {
                        use T;
                        case A;
                        public function g(): int {
                            echo strlen([]);
                            return $this->f() + strlen(self::s());
                        }
                    }',
                ['UnimplementedAbstractMethod 6', 'InvalidArgument 10', 'AbstractMethodCall 11'],
                '8.1',
            ],
            'classThatDeclaresAnAbstractMethodWithoutBeingAbstractIsAnalysed' => [
                '<?php
                    final class A {
                        abstract public function f(): int;
                        public function g(): int {
                            echo strlen([]);
                            return $this->f();
                        }
                    }',
                ['UnimplementedAbstractMethod 2', 'InvalidArgument 5'],
            ],
            'classWithAMissingTraitIsAnalysedAfterIt' => [
                '<?php
                    final class A {
                        public function f(): void {
                            echo strlen([]);
                        }
                        use Missing;
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['InvalidArgument 4', 'UndefinedTrait 6', 'InvalidArgument 8'],
            ],
            'classWithAMissingTraitThatIsSuppressedIsAnalysed' => [
                '<?php
                    /** @psalm-suppress UndefinedTrait */
                    final class A {
                        use Missing;
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['InvalidArgument 6'],
            ],
            'classWithAMissingParentAndNoMemberHasNothingToReport' => [
                '<?php
                    final class A extends Missing {
                        // nothing
                    }',
                ['UndefinedClass 2'],
            ],
            'unanalyzedClassIsSuppressedOnTheClassOrTheMember' => [
                '<?php
                    /** @psalm-suppress UndefinedClass, UnanalyzedCode */
                    final class A extends Missing {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }
                    final class B extends Missing {
                        /** @psalm-suppress UnanalyzedCode */
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 8'],
            ],
            'classWithAParentAndAnInterfaceTheCodeCheckedIsNotReported' => [
                '<?php
                    if (!class_exists(\Missing\P::class) || !interface_exists(\Missing\I::class)) {
                        return;
                    }
                    final class A extends \Missing\P {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }
                    final class B implements \Missing\I {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                [],
            ],
            'enumWithAMissingInterfaceIsNotAnalysed' => [
                '<?php
                    enum A implements Missing {
                        case B;
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 2', 'UnanalyzedCode 3'],
                '8.1',
            ],
            'anonymousClassWithAMissingParentIsNotAnalysed' => [
                '<?php
                    $a = new class extends Missing {
                        public function g(): void {
                            echo strlen([]);
                        }
                    };
                    echo get_class($a);',
                ['UndefinedClass 2', 'UnanalyzedCode 3', 'MissingDependency 2', 'UnanalyzedCode 7'],
            ],
            'propertyBeforeAMissingTraitIsAnalysed' => [
                '<?php
                    final class A {
                        public int $a = "a";
                        use Missing;
                    }',
                ['UndefinedTrait 4', 'InvalidPropertyAssignmentValue 3'],
            ],
            'propertyBeforeAMissingTraitAndAMethodIsAnalysed' => [
                '<?php
                    final class A {
                        public int $a = "a";
                        use Missing;
                        public function g(): void {}
                    }',
                ['UndefinedTrait 4', 'InvalidPropertyAssignmentValue 3'],
            ],
            'traitUsedBeforeAMissingTraitIsAnalysed' => [
                '<?php
                    trait T {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }
                    final class A {
                        use T, Missing;
                    }',
                ['InvalidArgument 4', 'UndefinedTrait 8'],
            ],
            'hookOfATraitUsedBeforeAMissingTraitIsAnalysed' => [
                '<?php
                    trait T {
                        public int $h { get => strlen([]); }
                    }
                    final class A {
                        use T, Missing;
                    }',
                ['UndefinedTrait 6', 'InvalidArgument 3'],
                '8.4',
            ],
            'traitWithAMissingTraitAtItsEndIsAnalysed' => [
                '<?php
                    trait T {
                        public function g(): void {
                            echo strlen([]);
                        }
                        use Missing;
                    }
                    final class A {
                        use T;
                    }',
                ['InvalidArgument 4', 'UndefinedTrait 6'],
            ],
            'traitUsedAfterAMissingTraitIsAnalysed' => [
                '<?php
                    trait T {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }
                    final class A {
                        use Missing, T;
                    }',
                ['UndefinedTrait 8', 'InvalidArgument 4'],
            ],
            'traitWithAMissingTraitIsAnalysedAfterIt' => [
                '<?php
                    trait T {
                        use Missing;
                        public function g(): void {
                            echo strlen([]);
                        }
                    }
                    final class A {
                        use T;
                    }',
                ['UndefinedTrait 3', 'InvalidArgument 5'],
            ],
            'classWithATraitOfAnotherCasingIsAnalysedAfterIt' => [
                '<?php
                    trait T {}
                    final class A {
                        use t;
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedTrait 4', 'InvalidArgument 6'],
            ],
            'traitUsedInAnotherStatementThanAMissingTraitIsAnalysed' => [
                '<?php
                    trait T {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }
                    final class A {
                        use Missing;
                        use T;
                        public const C = self::UNKNOWN;
                    }',
                ['UndefinedTrait 8', 'InvalidArgument 4', 'UndefinedConstant 10'],
            ],
            'hookAfterAMissingTraitIsAnalysed' => [
                '<?php
                    final class A {
                        use Missing;
                        public int $h { get => strlen([]); }
                    }',
                ['UndefinedTrait 3', 'InvalidArgument 4'],
                '8.4',
            ],
            'hookOfATraitUsedAfterAMissingTraitIsAnalysed' => [
                '<?php
                    trait T {
                        public int $h { get => strlen([]); }
                    }
                    final class A {
                        use Missing, T;
                    }',
                ['UndefinedTrait 6', 'InvalidArgument 3'],
                '8.4',
            ],
            'classUsedAsATraitDoesNotStop' => [
                '<?php
                    class T {}
                    final class A {
                        use T;
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedTrait 3', 'UndefinedTrait 4', 'InvalidArgument 6'],
            ],
            'missingTraitMayHaveTheConstructor' => [
                '<?php
                    trait T {
                        use Missing;
                    }
                    final class A {
                        use Missing;
                        private int $a;
                        public function g(): int {
                            return $this->a;
                        }
                    }
                    final class B {
                        use T;
                        private int $a;
                        public function g(): int {
                            return $this->a;
                        }
                    }',
                ['UndefinedTrait 6', 'UndefinedTrait 3'],
            ],
            'traitOfAnotherCasingIsAnalysed' => [
                '<?php
                    trait T {
                        private int $a;
                        public function __construct() {
                            $this->a = 1;
                        }
                        public function g(): int {
                            echo strlen([]);
                            return $this->a;
                        }
                    }
                    final class A {
                        use t;
                    }',
                ['UndefinedTrait 13', 'InvalidArgument 8'],
            ],
            'traitOfAnotherCasingHasAMethodTheConstructorCalls' => [
                '<?php
                    trait T {
                        private function init(): void {
                            $this->a = 1;
                        }
                    }
                    trait Outer {
                        use t;
                    }
                    final class A {
                        use t;
                        private int $a;
                        public function __construct() {
                            $this->init();
                        }
                        public function g(): int {
                            return $this->a;
                        }
                    }
                    final class B {
                        use Outer;
                        private int $a;
                        public function __construct() {
                            $this->init();
                        }
                        public function g(): int {
                            return $this->a;
                        }
                    }',
                ['UndefinedTrait 11', 'UndefinedTrait 8'],
            ],
            'propertyOfATraitOfAnotherCasingIsReportedOnce' => [
                '<?php
                    trait T {
                        public $untyped;
                    }
                    final class A {
                        use T;
                    }
                    final class B {
                        use t;
                    }',
                ['MissingPropertyType 3', 'UndefinedTrait 9'],
            ],
            'suppressionsOfCodeThatIsNotAnalysedAreNotUnused' => [
                '<?php
                    /** @psalm-suppress InvalidArgument */
                    function f(Missing $m): void {
                        echo strlen([]);
                    }
                    /** @psalm-suppress InvalidArgument */
                    final class A extends Missing {
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 3', 'UnanalyzedCode 4', 'UndefinedClass 7', 'UnanalyzedCode 8'],
            ],
            'functionWithAMissingClassInItsSignatureIsNotAnalysed' => [
                '<?php
                    function f(Missing $m): void {
                        echo strlen([]);
                    }',
                ['UndefinedClass 2', 'UnanalyzedCode 3'],
            ],
            'functionWithAMissingClassInTheDocblockOfAParameterIsAnalysedWithItsNativeType' => [
                '<?php
                    /** @param Missing $d */
                    function f(DateTime $d): void {
                        echo strlen([]);
                        echo $d->format("Y");
                        $d->missing();
                    }
                    /** @param list<Missing> $l */
                    function generic(array $l): void {
                        echo $l[0];
                    }
                    /** @param Missing|string $u */
                    function union(int|string $u): void {
                        echo strlen($u);
                    }
                    /** @param array{a: MISSING_*} $a */
                    function constant_type(array $a): void {
                        echo $a["a"];
                    }
                    final class A {
                        public function __construct(/** @var Missing */ public DateTime $d) {
                            $d->missing();
                        }
                    }
                    $f =
                        /** @param Missing $d */
                        fn(int $d): int => strlen($d);
                    echo $f(1);',
                [
                    'UndefinedDocblockClass 2', 'MismatchingDocblockParamType 2',
                    'InvalidArgument 4', 'UndefinedMethod 6',
                    'UndefinedDocblockClass 8', 'MixedArgument 10',
                    'UndefinedDocblockClass 12', 'MismatchingDocblockParamType 12', 'InvalidScalarArgument 14',
                    'UndefinedConstant 16', 'MixedArgument 18',
                    'UndefinedDocblockClass 26', 'MismatchingDocblockParamType 26', 'InvalidScalarArgument 27',
                    'InvalidArgument 28',
                    'UndefinedDocblockClass 21', 'MismatchingDocblockPropertyType 21',
                    'MismatchingDocblockParamType 21', 'UndefinedMethod 22',
                ],
            ],
            'functionWithAMissingClassInTheDocblockOfAnUntypedParameterIsAnalysedWithMixed' => [
                '<?php
                    /** @param optional $id */
                    function f($id = null): void {
                        echo strlen([]);
                        echo $id;
                    }',
                ['UndefinedDocblockClass 2', 'InvalidArgument 4', 'MixedArgument 5'],
            ],
            'functionWithAClassOfAMissingParentInTheDocblockOfAParameterIsAnalysed' => [
                '<?php
                    final class A extends Missing {}
                    /** @param A $a */
                    function docblock($a): void {
                        echo strlen([]);
                        echo $a;
                    }
                    function native(A $a): void {
                        echo strlen([]);
                    }',
                [
                    'MissingDependency 3', 'InvalidArgument 5', 'MixedArgument 6',
                    'MissingDependency 8', 'UnanalyzedCode 9',
                    'UndefinedClass 2',
                ],
            ],
            'functionWithAMissingClassInTheNativeTypeOfAParameterWithADocblockIsNotAnalysed' => [
                '<?php
                    /** @param Missing $m */
                    function same(Missing $m): void {
                        echo strlen([]);
                    }
                    /** @param Missing $m */
                    function nullable(?Missing $m): void {
                        echo strlen([]);
                    }
                    /** @param Missing $m */
                    function other(Missing2 $m): void {
                        echo strlen([]);
                    }
                    /** @param list<Missing> $l */
                    function another(array $l, Missing2 $m): void {
                        echo strlen([]);
                    }',
                [
                    'UndefinedClass 2', 'UnanalyzedCode 4',
                    'UndefinedClass 6', 'UnanalyzedCode 8',
                    'UndefinedDocblockClass 10', 'MismatchingDocblockParamType 10', 'UndefinedClass 11',
                    'UnanalyzedCode 12',
                    'UndefinedDocblockClass 14', 'UndefinedClass 15', 'UnanalyzedCode 16',
                ],
            ],
            'methodInheritingAParameterTypeWithAMissingClassIsAnalysed' => [
                '<?php
                    class A {
                        /** @param list<Missing> $l */
                        public function m(array $l): void {}
                    }
                    final class B extends A {
                        public function m($l): void {
                            echo strlen([]);
                            echo $l;
                        }
                    }
                    final class C extends A {
                        public function m(array|Missing2 $l): void {
                            echo strlen([]);
                        }
                    }',
                [
                    'UndefinedDocblockClass 3', 'InvalidArgument 8', 'MixedArgument 9',
                    'UndefinedClass 13', 'UnanalyzedCode 14',
                ],
            ],
            'functionWithAMissingClassInTheDocblockOfAVariadicParameterIsAnalysed' => [
                '<?php
                    /** @param Missing ...$d */
                    function f(DateTime ...$d): void {
                        foreach ($d as $date) {
                            $date->missing();
                        }
                    }',
                [
                    'UndefinedDocblockClass 2', 'MismatchingDocblockParamType 2', 'UndefinedMethod 5',
                ],
            ],
            'functionWithAMissingClassInTheDocblockOfAByRefParameterIsLimitedToItsNativeType' => [
                '<?php
                    /** @param list<Missing> $l */
                    function native(array &$l, bool $b): void {
                        if ($b) {
                            $l = [1];
                            return;
                        }
                        $l = 1;
                    }
                    /** @param Missing $m */
                    function untyped(&$m): void {
                        $m = 1;
                    }',
                ['UndefinedDocblockClass 2', 'ReferenceConstraintViolation 3', 'UndefinedDocblockClass 10'],
            ],
            'functionWithAMissingClassInItsReturnTypeIsAnalysed' => [
                '<?php
                    /** @return list<Missing> */
                    function ofADocblock(): array {
                        echo strlen([]);
                        return [];
                    }
                    /** @return Missing|null */
                    function ofBoth(): ?Missing2 {
                        echo strlen([]);
                        return null;
                    }
                    /** @return list<Missing> */
                    function withoutNativeType() {
                        echo strlen([]);
                        return [];
                    }',
                [
                    'UndefinedDocblockClass 2', 'InvalidArgument 4',
                    'UndefinedClass 8', 'InvalidArgument 9',
                    'UndefinedDocblockClass 12', 'InvalidArgument 14',
                ],
            ],
            'returnsOfAFunctionWithAMissingClassInItsReturnTypeAreCheckedAsWithoutANativeType' => [
                '<?php
                    /** @return list<Missing> */
                    function native(array $rows, bool $b): array {
                        if ($b) { return [1]; }
                        return $rows;
                    }
                    /** @return list<Missing> */
                    function docblock(array $rows, bool $b) {
                        if ($b) { return [1]; }
                        return $rows;
                    }',
                [
                    'UndefinedDocblockClass 2',
                    'InvalidReturnStatement 4', 'LessSpecificReturnStatement 5', 'MoreSpecificReturnType 2',
                    'UndefinedDocblockClass 7',
                    'InvalidReturnStatement 9', 'LessSpecificReturnStatement 10', 'MoreSpecificReturnType 7',
                ],
            ],
            'returnsOfAFunctionWhoseMissingClassIsRuledOutByItsNativeTypeAreCheckedAgainstTheNativeType' => [
                '<?php
                    /** @return Missing */
                    function valid(): stdClass {
                        return new stdClass();
                    }
                    /** @return Missing */
                    function invalid(): stdClass {
                        return new ArrayObject();
                    }',
                [
                    'UndefinedDocblockClass 2',
                    'UndefinedDocblockClass 6', 'InvalidReturnStatement 8', 'InvalidReturnType 6',
                ],
            ],
            'methodInheritingAReturnTypeWithAMissingClassIsAnalysed' => [
                '<?php
                    class A {
                        /** @return list<Missing> */
                        public function m(): array { return []; }
                    }
                    final class B extends A {
                        public function m(): array {
                            echo strlen([]);
                            return [];
                        }
                    }',
                ['UndefinedDocblockClass 3', 'InvalidArgument 8'],
            ],
            'generatorWithAMissingClassInItsReturnTypeIsAnalysed' => [
                '<?php
                    /** @return Generator<int, Missing> */
                    function f(array $rows): Generator {
                        echo strlen([]);
                        yield 1 => $rows;
                    }',
                ['UndefinedDocblockClass 2', 'InvalidArgument 4', 'InvalidReturnType 2'],
            ],
            'closuresWithAMissingClassInTheirReturnTypeAreAnalysed' => [
                '<?php
                    $f =
                        /** @return Missing|null */
                        function (): ?Missing {
                            echo strlen([]);
                            return null;
                        };
                    $g =
                        /** @return Missing|int */
                        fn(): Missing|int => strlen([]);
                    $f();
                    $g();',
                ['UndefinedClass 4', 'InvalidArgument 5', 'UndefinedClass 10', 'InvalidArgument 10'],
            ],
            'functionWithAnUndefinedConstantInItsReturnTypeIsAnalysed' => [
                '<?php
                    /** @return array{a: MISSING_*} */
                    function f(): array {
                        echo strlen([]);
                        throw new Exception();
                    }',
                ['UndefinedConstant 2', 'InvalidArgument 4'],
            ],
            'functionWithAMissingClassInItsReturnTypeAndInAParameterIsNotAnalysed' => [
                '<?php
                    /** @return list<Missing> */
                    function f(Missing $m): array {
                        echo strlen([]);
                        return [];
                    }',
                ['UndefinedClass 3', 'UndefinedDocblockClass 2', 'UnanalyzedCode 4'],
            ],
            'methodOfAClassWithAContravariantTemplateAssertingAMissingClassIsAnalysed' => [
                '<?php
                    /** @template-contravariant T */
                    final class A {
                        /** @psalm-assert Missing $o */
                        public function check(object $o): void {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedDocblockClass 5', 'InvalidArgument 6'],
            ],
            'methodOfAClassWithAContravariantTemplateGivingOutAMissingClassIsAnalysed' => [
                '<?php
                    /** @template-contravariant T */
                    final class A {
                        /** @param-out list<Missing> $o */
                        public function out(mixed &$o): void {
                            echo strlen([]);
                            $o = [];
                        }
                    }',
                ['UndefinedDocblockClass 5', 'InvalidArgument 6'],
            ],
            'methodReturningTheParentOfAClassWithoutParentIsAnalysed' => [
                '<?php
                    final class A {
                        public function f(): parent {
                            echo strlen([]);
                            throw new Exception();
                        }
                    }',
                ['InvalidParent 3', 'InvalidArgument 4'],
            ],
            'functionWithAMissingClassThatIsSuppressedIsAnalysed' => [
                '<?php
                    /** @psalm-suppress UndefinedClass */
                    function f(Missing $m): void {
                        echo strlen([]);
                    }',
                ['InvalidArgument 4', 'UnusedParam 3'],
            ],
            'closureWithAMissingClassInItsSignatureIsNotAnalysed' => [
                '<?php
                    $f = function (Missing $m): void {
                        echo strlen([]);
                    };
                    $g = fn(Missing $m): int => strlen([]);
                    echo strlen([]);',
                ['UndefinedClass 2', 'UnanalyzedCode 3', 'UndefinedClass 5', 'UnanalyzedCode 5', 'InvalidArgument 6', 'UnusedVariable 2', 'UnusedVariable 5'],
            ],
            'methodWithAMissingClassInItsSignatureDoesNotStopTheOthers' => [
                '<?php
                    final class A {
                        public function f(Missing $m): void {
                            echo strlen([]);
                        }
                        public function g(): void {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 3', 'UnanalyzedCode 4', 'InvalidArgument 7'],
            ],
            'functionWithAMissingClassInItsSignatureAndNoBodyHasNothingToReport' => [
                '<?php
                    interface I {
                        public function f(Missing $m): void;
                    }
                    function f(Missing $m): void {}',
                ['UndefinedClass 5', 'UndefinedClass 3'],
            ],
            'conditionalFunctionsDeclaredAfterAStopAreAnalysed' => [
                '<?php
                    $app = Missing::make();
                    $app->run();
                    if (!function_exists("f")) {
                        function f(): void {
                            echo strlen([]);
                        }
                    }',
                ['UndefinedClass 2', 'UnanalyzedCode 3', 'InvalidArgument 6'],
            ],
            'functionSuppressionIsNotUnusedAfterAStop' => [
                '<?php
                    /** @psalm-suppress InvalidArgument */
                    function f(): void {
                        $m = Missing::make();
                        echo strlen([]);
                    }',
                ['UndefinedClass 4', 'UnanalyzedCode 5'],
            ],
            'restOfTheLastStatementThatStopsIsReported' => [
                '<?php
                    function echo_(string $a): void {
                        echo Missing::A, $a;
                    }
                    function concat(string $a): void {
                        echo "a" . Missing::make() . "b" . $a;
                    }
                    function arguments(string $a): void {
                        Missing::make()->go($a);
                    }
                    function match_(int $i, string $a): void {
                        echo match ($i) { 1 => Missing::A, default => $a };
                    }
                    function nested(bool $b, string $a): void {
                        if ($b) {
                            echo Missing::A, $a;
                        }
                    }',
                [
                    'UndefinedClass 3', 'UnanalyzedCode 3',
                    'UndefinedClass 6', 'UnanalyzedCode 6',
                    'UndefinedClass 9', 'UnanalyzedCode 9',
                    'UndefinedClass 12', 'UnanalyzedCode 12',
                    'UndefinedClass 16', 'UnanalyzedCode 16',
                ],
            ],
            'restOfAReturnOrAThrowThatStopsIsReported' => [
                '<?php
                    function return_(bool $b, string $a): string {
                        if ($b) {
                            return Missing::make() . $a;
                        }
                        return strlen([]) . "";
                    }
                    function throw_(string $a): void {
                        throw Missing::make(1)->go($a);
                    }
                    function arrow(): Closure {
                        return fn(string $a) => Missing::make() . $a;
                    }',
                [
                    'UndefinedClass 4', 'UnanalyzedCode 4', 'InvalidArgument 6',
                    'UndefinedClass 9', 'UnanalyzedCode 9',
                    'UndefinedClass 12', 'UnanalyzedCode 12', 'MissingClosureReturnType 12',
                ],
            ],
            'restOfTheStatementIsNotReportedTwice' => [
                '<?php
                    function f(string $a): void {
                        echo Missing::A, $a;
                        echo 1;
                    }
                    function g(bool $b, string $a): void {
                        if ($b) {
                            echo Missing::A, $a;
                        }
                        echo 1;
                    }',
                [
                    'UndefinedClass 3', 'UnanalyzedCode 4',
                    'UndefinedClass 8', 'UnanalyzedCode 10',
                ],
            ],
            'nothingLeftInTheLastStatementIsNotReported' => [
                '<?php
                    function f(string $a, object $o): void {
                        echo $a, Missing::A, 1, "b" . PHP_EOL, [1, 2];
                    }
                    function g(string $a): void {
                        $b = [];
                        $b[Missing::A] = $a;
                    }
                    function i(): void {
                        foreach (Missing::make() as $k => $v) {
                        }
                    }
                    function j(string $a): void {
                        Missing::make($a);
                    }',
                ['UndefinedClass 3', 'UndefinedClass 7', 'UndefinedClass 10', 'UndefinedClass 14'],
            ],
            'analysedCodeWithoutATypeIsNotReportedAsNotAnalysed' => [
                '<?php
                    class O {}
                    function a(O $o): void {
                        $_ = [Missing::A, $o->nope()];
                    }
                    function b(): void {
                        $_ = [Missing::A, undefined_f()];
                    }
                    function c(string $s): void {
                        $_ = [Missing::A, $$s];
                    }
                    function d(string $a): void {
                        do {
                            echo Missing::A;
                        } while (undefined_f($a));
                    }',
                [
                    'UndefinedClass 4', 'UndefinedMethod 4',
                    'UndefinedClass 7', 'UndefinedFunction 7',
                    'UndefinedClass 10',
                    'UndefinedClass 14', 'UndefinedFunction 15',
                ],
            ],
            'whereTheValueThatStopsIsAssignedIsReported' => [
                '<?php
                    function a(string $a): void {
                        $l = [];
                        $l[strlen($a)] = Missing::make();
                    }
                    function b(stdClass $o, string $a): void {
                        $o->l[strlen($a)] = Missing::A;
                    }
                    function c(stdClass $o, string $a): void {
                        $o->{$a} = Missing::A;
                    }
                    function d(string $a): void {
                        $l = [];
                        $l[strlen($a)] = &Missing::$a;
                    }',
                [
                    // the keys are evaluated before the value
                    'UndefinedClass 4',
                    'UndefinedClass 7',
                    'UndefinedClass 10', 'UnanalyzedCode 10',
                    'UndefinedClass 14', 'UnsupportedReferenceUsage 14',
                ],
            ],
            'valueAssignedUnderAKeyThatStopsIsReported' => [
                '<?php
                    function a(): void {
                        $l = [];
                        $l[Missing::make()] = strlen(5);
                    }
                    function b(): void {
                        $l = [];
                        $x = $l[Missing::make()] = strlen(5);
                    }',
                ['UndefinedClass 4', 'UnanalyzedCode 4', 'UndefinedClass 8', 'UnanalyzedCode 8'],
            ],
            'targetsAndConstantsAfterTheStopAreNotReported' => [
                '<?php
                    function a(): void {
                        echo Missing::A, -1, +1, !true, (int) "1";
                    }
                    function b(): void {
                        static $a = Missing::A, $b = 2;
                    }
                    function c(int $i): void {
                        [Missing::$x, $z] = [1, $i];
                    }
                    function d(stdClass $o): void {
                        $o->a = Missing::make();
                    }
                    function e(array $l): void {
                        unset(Missing::$x[0], $l[1]);
                    }',
                [
                    'UndefinedClass 3', 'UndefinedClass 6', 'UndefinedClass 9', 'UndefinedClass 12', 'UndefinedClass 15',
                ],
            ],
            'restOfTheStatementIsSuppressedWhereItIsReported' => [
                '<?php
                    function f(bool $b, string $a): void {
                        if ($b) {
                            /** @psalm-suppress UnanalyzedCode */
                            echo Missing::A, $a;
                        }
                    }
                    function g(string $a): string {
                        /** @psalm-suppress UnanalyzedCode */
                        return Missing::make() . $a;
                    }
                    function h(string $a): void {
                        echo /** @psalm-suppress UnanalyzedCode */ Missing::A, $a;
                    }',
                ['UndefinedClass 5', 'UndefinedClass 10', 'UndefinedClass 13'],
            ],
            'restOfTheLastStatementOfALoopIsReported' => [
                '<?php
                    function f(array $l, string $a): void {
                        foreach ($l as $_) {
                            echo Missing::A, $a;
                        }
                    }',
                ['UndefinedClass 4', 'UnanalyzedCode 4'],
            ],
            'restAfterASecondStopOfTheStatementIsReported' => [
                '<?php
                    function a(string $a): void {
                        $_ = [Missing::A, Missing::B . $a];
                    }
                    function b(string $a): void {
                        do {
                            echo Missing::A;
                        } while (Missing::make() . $a);
                    }
                    function c(string $a): array {
                        return [Missing::A, Missing::B . $a];
                    }
                    function d(): void {
                        $_ = [Missing::A, new Missing()];
                    }
                    function e(string $a): void {
                        $_ = Missing::A ?? throw new Exception(Missing::B . $a);
                    }',
                [
                    'UndefinedClass 3', 'UndefinedClass 3', 'UnanalyzedCode 3',
                    'UndefinedClass 7', 'UndefinedClass 8', 'UnanalyzedCode 8',
                    'UndefinedClass 11', 'UndefinedClass 11', 'UnanalyzedCode 11',
                    'UndefinedClass 14', 'UndefinedClass 14',
                    'UndefinedClass 17', 'UndefinedClass 17', 'UnanalyzedCode 17',
                ],
            ],
            'lastStatementThatStopsLeavesNothingToReport' => [
                '<?php
                    function f(): void {
                        echo 1;
                        Missing::make();
                    }',
                ['UndefinedClass 4'],
            ],
        ];
    }

    public function testTaintsOfAFunctionWithAMissingClassInTheDocblockOfAParameterAreReported(): void
    {
        $this->project_analyzer->trackTaintedInputs();

        self::assertSame(
            ['TaintedHtml 4', 'TaintedHtml 10', 'TaintedHtml 17'],
            array_values(array_filter(
                $this->getIssues('<?php
                    /** @param Missing $s */
                    function f(string $s): void {
                        echo $s;
                    }
                    final class A {
                        /** @param Missing $s */
                        public function __construct(public string $s) {}
                        public function show(): void {
                            echo $this->s;
                        }
                    }
                    f((string) $_GET["a"]);
                    (new A((string) $_GET["b"]))->show();
                    array_map(
                        /** @param Missing $s */
                        function (string $s): void { echo $s; },
                        [(string) $_GET["c"]],
                    );'),
                static fn(string $issue): bool => str_starts_with($issue, 'TaintedHtml'),
            )),
        );
    }

    public function testPromotedParameterWithAMissingClassInItsDocblockFitsItsPropertyInTaintAnalysis(): void
    {
        $this->project_analyzer->trackTaintedInputs();

        self::assertSame(
            [
                'UndefinedDocblockClass 3', 'MismatchingDocblockPropertyType 3', 'MismatchingDocblockParamType 3',
                'InvalidArgument 5',
            ],
            $this->getIssues('<?php
                    final class A {
                        /** @param Missing $d */
                        public function __construct(public DateTime $d) {
                            echo strlen([]);
                        }
                    }'),
        );
    }

    public function testNamedArgumentsTypeWithAMissingClassKeepsTheClass(): void
    {
        $this->getIssues('<?php
            /** @param array<int, Missing> $m */
            function f(...$m): void {
                echo count($m);
            }');

        self::assertHasIssue('should be \'array<array-key, Missing');
    }

    public function testOnlyTheThrowablePartsOfAThrownUnionNeedAThrowsTag(): void
    {
        $this->testConfig->check_for_throws_docblock = true;

        self::assertSame(['InvalidThrow 8', 'InvalidThrow 16'], $this->getIssues('<?php
                    /**
                     * @param stdClass|RuntimeException $v
                     *
                     * @throws RuntimeException
                     */
                    function f($v): void {
                        throw $v;
                    }
                    /**
                     * @param RuntimeException|stdClass $v
                     *
                     * @throws RuntimeException
                     */
                    function g($v): void {
                        throw $v;
                    }'));
    }

    public function testACallOfAMethodAPluginMakesVisibleIsAnalysed(): void
    {
        $this->project_analyzer->getCodebase()->methods->visibility_provider->registerClosure(
            'A',
            static fn(): bool => true,
        );

        self::assertSame(
            ['InvalidScalarArgument 7', 'InvalidScalarArgument 8', 'InvalidScalarArgument 9'],
            $this->getIssues(
                '<?php
                    final class A {
                        private function __construct(int $i) { echo $i; }
                        private static function s(int $i): void { echo $i; }
                        private function m(int $i): void { echo $i; }
                    }
                    $a = new A("a");
                    A::s("a");
                    $a->m("a");',
            ),
        );
    }

    public function testWhatTheCodeNotAnalysedDoesNotUseIsUnused(): void
    {
        $this->project_analyzer->getCodebase()->reportUnusedCode();

        $issues = $this->getIssues(
            '<?php
                final class Caller {
                    private int $written = 1;
                    public function run(object $o, string $n): void {
                        Missing::go();
                        $o->load();
                        echo $o->title;
                        $this->written = 2;
                    }
                    private function recursive(): void {
                        Missing::go();
                        $this->recursive();
                    }
                }
                final class Unrelated {
                    private int $title = 1;
                    private function load(): int { return 1; }
                    public function run(): void {}
                }
                final class ReturnValue {
                    private function load(): int { return 1; }
                    public function run(): void { $this->load(); }
                }
                final class DynamicMethod {
                    private int $name = 1;
                    private function method(): void {}
                    public function run(string $n): void { Missing::go(); $this->{"me" . $n}(); }
                }
                final class DynamicProperty {
                    private int $property = 1;
                    private function method(): void {}
                    public function run(string $n): void { Missing::go(); echo $this->{"pr" . $n}; }
                }
                (new Caller())->run(new stdClass(), "a");
                (new Unrelated())->run();
                (new ReturnValue())->run();
                (new DynamicMethod())->run("a");
                (new DynamicProperty())->run("a");',
        );

        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            [
                ...$issues,
                'UnusedMethod 10',
                'UnusedProperty 3',
                'UnusedMethod 17',
                'UnusedProperty 16',
                'UnusedReturnValue 21',
                'UnusedProperty 25',
                'UnusedMethod 31',
            ],
            $this->getReportedIssues(),
        );
    }

    public function testWhatTheCodeOfAFileNotAnalysedUsesIsNotUnused(): void
    {
        $this->project_analyzer->getCodebase()->reportUnusedCode();

        $issues = $this->getIssues(
            '<?php
                final class A { public static function a(): void {} }
                final class B { public function __construct() {} public function b(): void {} }
                final class C { public static function c(): void {} }
                final class D {}
                Missing::go();
                A::a();
                (new B())->b();
                function f(): void { C::c(); }
                f();',
        );

        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame([...$issues, 'UnusedClass 5'], $this->getReportedIssues());
    }

    public function testWhatTheCodeNotAnalysedUsesIsNotUnused(): void
    {
        $this->project_analyzer->getCodebase()->reportUnusedCode();

        $issues = $this->getIssues(
            '<?php
                final class OnlyNew { public function __construct() {} }
                final class Other {
                    public function called(): void { $this->calledByCalled(); }
                    private function calledByCalled(): void {}
                    public static function calledStatically(): void {}
                    public function notCalled(): void {}
                }
                abstract class Base {
                    protected int $inherited = 1;
                    protected function inherited(): void {}
                }
                final class Service extends Base {
                    private int $p = 1;
                    private static int $s = 1;
                    private function m(): void {}
                    private static function s(): void {}
                    private function callback(): void {}
                    private static function staticCallback(): void {}
                    private function neverCalled(): void {}
                    public function run(): void {
                        $m = Missing::make();
                        $m->go();
                        $this->m();
                        self::s();
                        echo $this->p, self::$s;
                        new OnlyNew();
                        $this->inherited();
                        echo $this->inherited;
                        Other::calledStatically();
                        (new Other())->called();
                        usleep(...[$this, \'callback\']);
                        usleep(\'Service::staticCallback\');
                    }
                    public function inReturn(): int { return Missing::go($this->calledInReturn()); }
                    private function calledInReturn(): int { return 1; }
                }
                final class ByName {
                    private const NAME = \'inAConstant\';
                    private int $property = 1;
                    public function run(): void { Missing::make(); $this->{self::NAME}(); }
                    private function inAConstant(): void {}
                }
                final class NotByName {
                    public function run(): void {
                        echo \'neverCalled\';
                        Missing::make();
                        echo count([1, 2]), count([\'a\' => 1, \'b\' => 2]);
                    }
                    private function neverCalled(): void {}
                }
                final class ByAVariable {
                    public function run(object $o): void { $n = \'calledByName\'; Missing::make(); $o->$n(); }
                    private function calledByName(): void {}
                }
                final class OnItsOwnClass {
                    public function run(self $o, string $s): void { Missing::make(); $o->{\'get\' . $s}(); }
                    private function getName(): void {}
                }
                (new Service())->run();
                (new ByName())->run();
                (new NotByName())->run();
                (new ByAVariable())->run(new ByAVariable());
                (new OnItsOwnClass())->run(new OnItsOwnClass(), \'name\');
                echo (new Service())->inReturn();',
        );

        $stops = [
            'UndefinedClass 22',
            'UnanalyzedCode 23',
            'UndefinedClass 35',
            'UndefinedClass 41',
            'UnanalyzedCode 41',
            'UndefinedClass 47',
            'UnanalyzedCode 48',
            'UndefinedClass 53',
            'UnanalyzedCode 53',
            'UndefinedClass 57',
            'UnanalyzedCode 57',
        ];

        self::assertSame($stops, $issues);

        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            [
                ...$stops,
                'PossiblyUnusedMethod 7',
                'UnusedMethod 20',
                'UnusedProperty 40',
                'UnusedMethod 50',
            ],
            $this->getReportedIssues(),
        );
    }

    public function testWhatAnIncludedFileWhoseAnalysisStopsDefinesIsNotUndefined(): void
    {
        $this->addFile(self::$src_dir_path . 'included.php', '<?php
            switch (random_int(1, 2)) {
                case 1:
                    Missing::make();
                    break;
            }
            $included = "a";');

        self::assertSame(['MixedArgument 3'], $this->getIssues('<?php
            require __DIR__ . "/included.php";
            echo $included;'));
    }

    public function testEnumCaseOfAnIntersectionKnownInAnyOrderDoesNotStop(): void
    {
        self::assertSame(['InvalidArgument 10', 'UndefinedDocblockClass 4'], $this->getIssues('<?php
            enum E: string { case X = "x"; }
            interface HasMissing {
                /** @return Missing&E */
                public function e();
            }
            function f(HasMissing $h): void {
                $o = $h->e();
                echo $o::X->value;
                echo strlen([]);
            }', '8.1'));
    }

    public function testCodeAPluginDoesNotWantAnalysedIsNotReported(): void
    {
        $plugin = new class implements BeforeStatementAnalysisInterface, AfterStatementAnalysisInterface {
            /**
             * @psalm-pure
             */
            #[Override]
            public static function beforeStatementAnalysis(BeforeStatementAnalysisEvent $event): ?bool
            {
                return $event->getStmt()->getLine() === 3 ? false : null;
            }

            /**
             * @psalm-pure
             */
            #[Override]
            public static function afterStatementAnalysis(AfterStatementAnalysisEvent $event): ?bool
            {
                return $event->getStmt()->getLine() === 7 ? false : null;
            }
        };
        $this->testConfig->eventDispatcher->registerClass($plugin::class);

        self::assertSame(['InvalidArgument 7'], $this->getIssues('<?php
            function before(): void {
                echo strlen([]);
                echo strlen([]);
            }
            function after(): void {
                echo strlen([]);
                echo strlen([]);
            }'));
    }

    public function testArgumentsOfAMissingAttributeAreSkippedInALoopToo(): void
    {
        self::assertSame(['UndefinedAttributeClass 3', 'UndefinedAttributeClass 5'], $this->getIssues('<?php
            function f(): void {
                echo get_class(new #[Missing(UNDEFINED_CONSTANT)] class {});
                for ($i = 0; $i < 3; $i++) {
                    echo get_class(new #[Missing(UNDEFINED_CONSTANT)] class {});
                }
            }'));
    }

    public function testMissingClassComparedWithTheClassOfAnObjectIsReportedOnce(): void
    {
        self::assertSame(['UndefinedClass 3', 'UndefinedClass 4', 'UndefinedClass 6'], $this->getIssues('<?php
            function f(object $o): void {
                if (get_class($o) === Missing::class) { echo 1; }
                if ($o::class !== Missing::class) { echo 1; }
                switch (get_class($o)) {
                    case Missing::class: echo 1;
                }
            }'));
    }

    public function testTypeOfAPropertyAMissingTraitMayAssignIsNotSuggested(): void
    {
        $this->getIssues('<?php
            final class A {
                use Missing;
                public $a;
                public function __construct() {}
                public function f(): void {
                    $this->a = 1;
                }
            }');

        self::assertSame(
            ['Property A::$a does not have a declared type'],
            array_values(array_map(
                static fn(IssueData $issue): string => $issue->message,
                array_filter(
                    IssueBuffer::getIssuesDataForFile(self::$src_dir_path . 'somefile.php'),
                    static fn(IssueData $issue): bool => $issue->type === 'MissingPropertyType',
                ),
            )),
        );
    }

    public function testWhatSkippedClassesAndFunctionsUseIsNotUnused(): void
    {
        $this->project_analyzer->getCodebase()->reportUnusedCode();

        $this->getIssues('<?php
            final class A {
                public function ofClass(): void {}
                public function ofFunction(): void {}
                public function unused(): void {}
            }
            final class B extends Missing {
                public function f(A $a): void { $a->ofClass(); }
            }
            function f(Missing $m, A $a): void { $a->ofFunction(); }
            f(new B(), new A());
            echo B::class;
            final class D extends Missing {
                private int $read = 1;
                public function f(): void { $this->called(); echo $this->read; }
                private function called(): void {}
                private function unused(): void {}
            }
            echo D::class;');
        $this->project_analyzer->consolidateAnalyzedData();

        $unused_methods = array_filter(
            $this->getReportedIssues(),
            static fn(string $issue): bool => str_starts_with($issue, 'PossiblyUnused')
                || str_starts_with($issue, 'UnusedMethod')
                || str_starts_with($issue, 'UnusedProperty'),
        );
        self::assertSame(
            [
                'PossiblyUnusedMethod 5',
                'PossiblyUnusedMethod 8',
                'PossiblyUnusedMethod 15',
                'UnusedMethod 17',
            ],
            array_values($unused_methods),
        );
    }

    public function testTheBaselineEntryOfASkippedClassDoesNotDependOnItsBody(): void
    {
        $this->getIssues('<?php
            final class A extends Missing {
                public function f(): void {
                    echo strlen([]);
                }
            }');
        $selected_texts = [];

        foreach (IssueBuffer::getIssuesDataForFile(self::$src_dir_path . 'somefile.php') as $issue) {
            $selected_texts[$issue->type] = $issue->selected_text;
        }

        self::assertSame('public function f(): void {', $selected_texts['UnanalyzedCode'] ?? null);
    }

    public function testAnExpressionAPluginDoesNotWantAnalysedIsNotReported(): void
    {
        $plugin = new class implements BeforeExpressionAnalysisInterface, AfterExpressionAnalysisInterface {
            /**
             * @psalm-capabilities read-props
             */
            #[Override]
            public static function beforeExpressionAnalysis(BeforeExpressionAnalysisEvent $event): ?bool
            {
                return self::isString($event->getExpr(), 'before') ? false : null;
            }

            /**
             * @psalm-capabilities read-props
             */
            #[Override]
            public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
            {
                return self::isString($event->getExpr(), 'after') ? false : null;
            }

            /**
             * @psalm-capabilities read-props
             */
            private static function isString(Expr $expr, string $value): bool
            {
                return $expr instanceof String_ && $expr->value === $value;
            }
        };
        $this->testConfig->eventDispatcher->registerClass($plugin::class);

        self::assertSame(['UndefinedClass 9', 'UnanalyzedCode 9'], $this->getIssues('<?php
            function before(string $a): void {
                echo "x" . "before" . $a;
            }
            function after(string $a): string {
                return "x" . "after" . $a;
            }
            function stopped(string $a): void {
                echo Missing::A, $a;
            }'));
    }

    /**
     * @return list<string> the type and the line of each issue
     */
    private function getIssues(string $code, string $php_version = '8.0'): array
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->project_analyzer->getCodebase()->reportUnusedVariables();
        $this->analyzeFile($file_path, new Context());

        return $this->getReportedIssues();
    }

    /**
     * @return list<string>
     */
    private function getReportedIssues(): array
    {
        return array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from,
            IssueBuffer::getIssuesDataForFile(self::$src_dir_path . 'somefile.php'),
        );
    }
}
