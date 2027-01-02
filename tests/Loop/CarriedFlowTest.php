<?php

declare(strict_types=1);

namespace Psalm\Tests\Loop;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;

use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function explode;
use function sort;
use function str_contains;
use function str_starts_with;

/**
 * What an iteration of a loop leaves in a variable reaches the next ones, also through several variables and through
 * the loops around it and in it
 */
final class CarriedFlowTest extends TestCase
{
    /**
     * The taints are expected on the lines marked `// tainted`, and only there
     */
    #[DataProvider('providerCarriedFlows')]
    public function testCarriedFlow(string $body): void
    {
        $code = '<?php
            /** @psalm-taint-source input */
            function src(): string { return (string) rand(0, 9); }
            final class Box { public string $p = ""; }
            /**
             * @param list<list<int>> $rows
             * @param list<int> $l
             */
            function f(array $rows, array $l, Box $o): void {
                ' . $body . '
            }';

        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->trackTaintedInputs();
        $this->analyzeFile($file_path, new Context(), false);

        $lines = array_values(array_unique(array_map(
            static fn(IssueData $issue): int => $issue->line_from,
            array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => str_starts_with($issue->type, 'Tainted'),
            ),
        )));
        sort($lines);

        self::assertSame(
            array_map(
                static fn(int $line): int => $line + 1,
                array_keys(array_filter(
                    explode("\n", $code),
                    static fn(string $line): bool => str_contains($line, '// tainted'),
                )),
            ),
            $lines,
        );
    }

    /**
     * The types the iterations of nested loops settle on
     */
    #[DataProvider('providerCarriedTypes')]
    public function testCarriedType(string $code): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->expectNotToPerformAssertions();
        $this->analyzeFile($file_path, new Context());
    }

    /**
     * The issues are expected on the lines ending with their type, and only there
     */
    #[DataProvider('providerCarriedIssues')]
    public function testCarriedIssue(string $body): void
    {
        $code = '<?php
            final class Box { public ?string $p = null; }
            interface Runner { public function run(Box $o): void; }
            final class NoRunner implements Runner {
                /** @psalm-mutation-free */
                public function run(Box $o): void {}
            }
            final class Clearer implements Runner {
                public function run(Box $o): void { $o->p = null; }
            }
            /** @param list<list<int>> $rows */
            function f(array $rows, Box $o, bool $b): void {
                $nothing = static function (): void {};
                $clear = static function () use ($o): void { $o->p = null; };
                ' . $body . '
            }';

        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        $expected = [];

        foreach (explode("\n", $code) as $i => $line) {
            if (str_contains($line, '; // ')) {
                $expected[] = ($i + 1) . ' ' . explode('; // ', $line)[1];
            }
        }

        $issues = array_map(
            static fn(IssueData $issue): string => $issue->line_from . ' ' . $issue->type,
            IssueBuffer::getIssuesDataForFile($file_path),
        );
        sort($issues);

        self::assertSame($expected, $issues);
    }

    /**
     * @return array<string, array{string}>
     * @psalm-pure
     */
    public static function providerCarriedIssues(): array
    {
        return [
            'propertyForgottenByTheSecondIterationOfTheInnerLoop' => ['
                if ($o->p === null) { return; }
                $f = $nothing;
                foreach ($rows as $row) {
                    foreach ($row as $_) {
                        echo strlen($o->p); // PossiblyNullArgument
                        foreach ($row as $_) { $f(); $f = $clear; }
                        $f = $nothing;
                    }
                }'],
            'propertyForgottenByAMethodCalledInTheSecondIteration' => ['
                if ($o->p === null) { return; }
                foreach ($rows as $row) {
                    echo strlen($o->p); // PossiblyNullArgument
                    $r = new NoRunner();
                    foreach ($row as $_) { $r->run($o); $r = new Clearer(); }
                }'],
            'conditionOnAPropertyForgottenByTheSecondIteration' => ['
                if ($o->p === null && !$b) { return; }
                $f = $nothing;
                foreach ($rows as $row) {
                    if (!$b) {
                        echo strlen($o->p); // PossiblyNullArgument
                    }
                    foreach ($row as $_) { $f(); $f = $clear; }
                    $f = $nothing;
                }'],
            'propertyForgottenByTheFirstIterationOfTheInnerLoop' => ['
                foreach ($rows as $row) {
                    $o->p = "x";
                    foreach ($row as $_) {
                        echo strlen($o->p); // PossiblyNullArgument
                        $clear();
                    }
                }'],
            'conditionOnAPropertyForgottenByTheFirstIteration' => ['
                foreach ($rows as $row) {
                    if ($o->p === null && !$b) { continue; }
                    foreach ($row as $_) {
                        if (!$b) {
                            echo strlen($o->p); // PossiblyNullArgument
                        }
                        $clear();
                    }
                }'],
            'itemsWrittenByAnInnerLoopThatDoesNotSettle' => ['
                $form = ["s" => ["tree" => true, "header" => ["a"]]];
                foreach ($rows as $id => $row) {
                    $form["s"][$id]["o"] = ["p" => 1];
                    for ($i = 0; $i < count($row); $i++) {
                        $form["s"][$id]["tr"][$i] = ["v" => 1];
                    }
                    if ($b) {
                        $form["s"][$id]["tr"][1]["t"] = "p";
                    }
                }'],
            'referenceBoundAgainAfterTheInnerLoop' => ['
                $a = "";
                $c = "";
                $r = &$a;
                foreach ($rows as $row) {
                    echo strlen($c);
                    foreach ($row as $i) {
                        echo strlen($a);
                        $r = $i;
                    }
                    $r = "";
                    unset($r);
                    $r = &$c;
                }'],
        ];
    }

    /**
     * @return array<string, array{string}>
     * @psalm-pure
     */
    public static function providerCarriedTypes(): array
    {
        return [
            'onlyTheIterationsOfTheInnerLoopAssign' => ['<?php
                final class W { public null|int|string|array $p = null; }
                /** @param list<int> $l */
                function f(array $l): void {
                    $d = 1;
                    $x = null;
                    $y = "i";
                    $w = new W;
                    $w->p = null;
                    foreach ($l as $_) {
                        if ($x === 0) {
                            foreach ($l as $x) {
                                $d = 0;
                                /** @psalm-suppress RedundantCondition */
                                if (is_int($d)) {
                                    continue;
                                }
                                $w->p = [$y];
                            }
                        } else {
                            $w->p = $d;
                        }
                        $y = $w->p;
                    }
                    /** @psalm-check-type-exact $y = int|\'i\'|null|list{int|\'i\'|null|list{int|\'i\'|null|list{int|\'i\'|null|array<array-key, mixed>}}} */;
                }'],
            'keyOfAListTheInnerLoopShortens' => ['<?php
                /**
                 * @param list<list<int>> $rows
                 * @param list<string> $l
                 */
                function f(array $rows, array $l): void {
                    foreach ($rows as $row) {
                        foreach ($l as $k => $_) {
                            foreach ($row as $i) {
                                $l[$k] = "b";
                                /** @psalm-check-type-exact $l = non-empty-array<int<0, max>, string> */;
                                if ($i > 3) {
                                    $l = array_slice($l, 2);
                                }
                            }
                        }
                    }
                }'],
            'itemsReadAtTheOffsetsAnotherIterationWrote' => ['<?php
                /** @param list<int> $old */
                function f(int $max, int $n, array $old): int {
                    $v = [1 => 0];
                    $x = 0;
                    for ($d = 0; $d <= $max; $d++) {
                        for ($k = -$d; $k <= $d; $k += 2) {
                            if ($k === -$d || ($k !== $d && $v[$k - 1] < $v[$k + 1])) {
                                $x = $v[$k + 1];
                            } else {
                                $x = $v[$k - 1] + 1;
                            }
                            while ($x < $n && $old[$x] > 0) {
                                $x++;
                            }
                            $v[$k] = $x;
                        }
                    }
                    /** @psalm-check-type-exact $x = int<0, max> */;
                    return $x;
                }'],
        ];
    }

    /**
     * The body of an inherited method is analysed once for each class, here from the first pass of a loop with loops
     */
    public function testAnInheritedMethodFirstCalledInNestedLoopsIsAnalysedWhole(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            class A {
                /** @param list<int> $l */
                public function run(string $v, array $l): void {
                    $a = $b = $c = "";
                    foreach ($l as $_) {
                        echo $a;
                        $a = $b;
                        $b = $c;
                        $c = $v;
                    }
                }
            }
            final class B extends A {
                /** @param list<list<int>> $rows */
                public function runAll(array $rows): void {
                    foreach ($rows as $row) {
                        foreach ($row as $i) {
                            parent::run((string) $_GET["v"], $row);
                            $last = $i;
                        }
                    }
                }
            }');
        $this->project_analyzer->trackTaintedInputs();
        $this->analyzeFile($file_path, new Context(), false);

        self::assertContains(
            'TaintedHtml',
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * An object created before an inner loop is not the one an earlier iteration of the outer loop created
     */
    public function testAnIssueInAnInnerLoopIsReportedOnce(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            /** @param list<string> $l */
            function f(array $l): void {
                foreach ($l as $_) {
                    $o = new SplObjectStorage();
                    foreach ([json_decode("1"), json_decode("2")] as $given) {
                        if ($given !== null) {
                            $o->offsetSet($given);
                        }
                    }
                }
            }');
        $this->project_analyzer->trackTaintedInputs();
        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['MixedAssignment', 'MixedArgument'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAnInnerLoopDoesNotKeepTheMixedOfTheFirstPassAroundIt(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            function f(int $n): void {
                $top = 3;
                for ($c = 0; $c <= $n; ++$c) {
                    if ($c > 5) {
                        /** @psalm-suppress PossiblyInvalidArrayAccess */
                        for ($i = $top["where"]; $i <= $c; ++$i) {
                            echo $i;
                        }
                    }
                    $top = ["where" => $c];
                }
            }');
        $this->project_analyzer->trackTaintedInputs();
        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @return array<string, array{string}>
     * @psalm-pure
     */
    public static function providerCarriedFlows(): array
    {
        return [
            'chainOfAssignments' => ['
                $a = $b = $c = $d = "";
                foreach ($l as $_) {
                    echo $a; // tainted
                    $a = $b;
                    $b = $c;
                    $c = $d;
                    $d = src();
                }
                echo $a; // tainted'],
            'chainOfAssignmentsInInnerLoop' => ['
                $a = $b = $c = "";
                foreach ($rows as $row) {
                    foreach ($row as $_) {
                        echo $a; // tainted
                        $a = $b;
                        $b = $c;
                        $c = src();
                    }
                }
                echo $a; // tainted'],
            'chainThroughThreeLoops' => ['
                $a = $b = $c = "";
                foreach ($rows as $_) {
                    echo $a; // tainted
                    foreach ($rows as $row) {
                        $a = $b;
                        foreach ($row as $_) {
                            $b = $c;
                            $c = src();
                        }
                    }
                }'],
            'innerLoopSwapsWhatTheOuterOneAssigns' => ['
                $a = $b = "";
                foreach ($rows as $row) {
                    foreach ($row as $_) {
                        echo $a; // tainted
                        [$a, $b] = [$b, $a];
                    }
                    $b = src();
                }'],
            'resetBeforeTheInnerLoop' => ['
                foreach ($rows as $row) {
                    $a = "";
                    echo $a;
                    foreach ($row as $_) {
                        echo $a; // tainted
                        $a = src();
                    }
                    echo $a; // tainted
                }'],
            'overwrittenBeforeItIsRead' => ['
                $a = "";
                foreach ($rows as $row) {
                    foreach ($row as $_) {
                        $a = "x";
                        echo $a;
                        $a = src();
                        $a = "y";
                    }
                    echo $a;
                }'],
            'beforeAContinue' => ['
                $a = "";
                foreach ($rows as $row) {
                    foreach ($row as $i) {
                        echo $a; // tainted
                        if ($i > 3) {
                            $a = src();
                            continue;
                        }
                        $a = "x";
                    }
                }'],
            'beforeAContinueOfTheOuterLoop' => ['
                $a = $b = "";
                foreach ($rows as $row) {
                    echo $b; // tainted
                    $b = $a;
                    foreach ($row as $i) {
                        if ($i > 3) {
                            $a = src();
                            continue 2;
                        }
                    }
                    $a = "x";
                }'],
            'beforeABreak' => ['
                $a = $b = "";
                foreach ($rows as $row) {
                    echo $b; // tainted
                    foreach ($row as $i) {
                        $b = $a;
                        if ($i > 3) {
                            $a = src();
                            break;
                        }
                        $a = "x";
                    }
                }
                echo $a; // tainted'],
            'reference' => ['
                $a = $b = "";
                $r = &$a;
                foreach ($rows as $row) {
                    foreach ($row as $_) {
                        echo $a; // tainted
                        $r = $b;
                        $b = src();
                    }
                }'],
            'propertyWrittenByTheSecondIterationOfTheInnerLoop' => ['
                $nothing = static function (string $_v): void {};
                $set = static function (string $v) use ($o): void { $o->p = $v; };
                $o->p = "";
                $f = $nothing;
                foreach ($rows as $row) {
                    echo $o->p; // tainted
                    foreach ($row as $_) { $f(src()); $f = $set; }
                    $f = $nothing;
                }'],
            'propertyAndItem' => ['
                $o->p = "";
                $q = ["k" => ""];
                foreach ($rows as $row) {
                    foreach ($row as $_) {
                        echo $o->p; // tainted
                        $o->p = $q["k"];
                        $q["k"] = src();
                    }
                }'],
            'whileInFor' => ['
                $a = $b = "";
                for ($i = 0; $i < 9; $i++) {
                    $n = 0;
                    while ($n < 3) {
                        echo $a; // tainted
                        $a = $b;
                        $n++;
                    }
                    $b = src();
                }'],
            'doWhileInForeach' => ['
                $a = $b = "";
                foreach ($l as $_) {
                    do {
                        echo $a; // tainted
                        $a = $b;
                        $b = src();
                    } while (rand(0, 1));
                }'],
            'closureCalledInTheInnerLoop' => ['
                $a = $b = "";
                $set = static function (string $v) use (&$b): void { $b = $v; };
                foreach ($rows as $row) {
                    foreach ($row as $_) {
                        echo $a; // tainted
                        $a = $b;
                        $set(src());
                    }
                }'],
            'finallyInTheInnerLoop' => ['
                $a = $b = "";
                foreach ($rows as $row) {
                    foreach ($row as $_) {
                        echo $a; // tainted
                        try {
                            $a = $b;
                            strlen($a);
                        } finally {
                            $b = src();
                        }
                    }
                }'],
        ];
    }
}
