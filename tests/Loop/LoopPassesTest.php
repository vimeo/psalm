<?php

declare(strict_types=1);

namespace Psalm\Tests\Loop;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Tests\TestCase;

use function getcwd;

use const DIRECTORY_SEPARATOR;

final class LoopPassesTest extends TestCase
{
    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        PassCounter::$count = 0;
        $this->project_analyzer->getCodebase()->config->eventDispatcher->registerClass(PassCounter::class);
    }

    #[DataProvider('providerLoops')]
    public function testPassesOverTheLoopBody(string $code, int $expected_passes): void
    {
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        self::assertSame($expected_passes, PassCounter::$count);
    }

    /**
     * The data-flow nodes of a type are new at each pass: they don't count as a change
     */
    #[DataProvider('providerLoopsWithTaintAnalysis')]
    public function testPassesOverTheLoopBodyWithTaintAnalysis(string $code, int $expected_passes): void
    {
        $this->project_analyzer->trackTaintedInputs();

        $this->testPassesOverTheLoopBody($code, $expected_passes);
    }

    /**
     * @return iterable<string, array{string, int}>
     * @psalm-pure
     */
    public static function providerLoopsWithTaintAnalysis(): iterable
    {
        foreach (self::providerLoops() as $name => [$code, $expected_passes]) {
            // the data-flow nodes `$this->name` gets from the call are new at each pass
            yield $name => [$code, $name === 'thisPropertyPassedToACall' ? 2 : $expected_passes];
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     * @psalm-pure
     */
    public static function providerLoops(): iterable
    {
        yield 'thisPropertyPassedToACall' => [
            '<?php
                function counted(): void {}
                function takes(object $a, string $b): void {}

                final class A {
                    public string $name = "";

                    /** @param list<object> $list */
                    public function f(array $list): void {
                        foreach ($list as $a) {
                            counted();
                            takes($a, $this->name);
                            $last = $a;
                        }
                    }
                }',
            1,
        ];
        yield 'staticPropertyPassedToACall' => [
            '<?php
                function counted(): void {}
                function takes(object $a, string $b): void {}

                final class A {
                    public static string $name = "";
                }

                /** @param list<object> $list */
                function f(array $list): void {
                    foreach ($list as $a) {
                        counted();
                        takes($a, A::$name);
                        $last = $a;
                    }
                }',
            1,
        ];
        yield 'propertyOfAVariablePassedToACall' => [
            '<?php
                function counted(): void {}
                function takes(object $a, string $b): void {}

                final class A {
                    public string $name = "";
                }

                /** @param list<object> $list */
                function f(array $list, A $p): void {
                    foreach ($list as $a) {
                        counted();
                        takes($a, $p->name);
                        $last = $a;
                    }
                }',
            1,
        ];
        yield 'propertyPassedToACallInNestedLoops' => [
            '<?php
                function counted(): void {}
                function takes(object $a, string $b): void {}

                final class A {
                    public string $name = "";
                }

                /** @param list<list<list<object>>> $list */
                function f(array $list, A $p): void {
                    foreach ($list as $l) {
                        foreach ($l as $m) {
                            foreach ($m as $a) {
                                counted();
                                takes($a, $p->name);
                                $last = $a;
                            }
                        }
                    }
                }',
            3,
        ];
        yield 'nestedWhileDefiningVariablesByReference' => [
            '<?php
                function counted(): void {}

                function next_el(?int &$el): bool {
                    $el = rand(0, 9);
                    return rand(0, 1) === 1;
                }

                function f(): void {
                    while (next_el($a)) {
                        while (next_el($b)) {
                            while (next_el($c)) {
                                counted();
                            }
                        }
                    }
                }',
            4,
        ];
        yield 'nestedWhileInSwitchCasesDefiningVariablesByReference' => [
            '<?php
                function counted(): void {}

                function next_el(?int &$el): bool {
                    $el = rand(0, 9);
                    return rand(0, 1) === 1;
                }

                function f(): void {
                    while (next_el($a)) {
                        switch ($a) {
                            case 1:
                                while (next_el($b)) {
                                    switch ($b) {
                                        case 2:
                                            while (next_el($c)) {
                                                counted();
                                            }
                                            break;
                                    }
                                }
                                break;
                        }
                    }
                }',
            4,
        ];
        yield 'nestedForeachDefiningAVariable' => [
            '<?php
                function counted(): void {}

                /** @param list<list<list<string>>> $list */
                function f(array $list): void {
                    foreach ($list as $l) {
                        foreach ($l as $m) {
                            foreach ($m as $s) {
                                counted();
                                $previous = $s;
                            }
                        }
                    }
                }',
            3,
        ];
        yield 'variablesOverwrittenBeforeTheyAreRead' => [
            '<?php
                function counted(): void {}

                /** @param list<string> $list */
                function f(array $list): ?int {
                    $last = null;
                    foreach ($list as $s) {
                        counted();
                        $length = strlen($s);
                        $last = $length;
                        echo $length;
                    }
                    return $last;
                }',
            1,
        ];
        yield 'variablesOverwrittenBeforeTheyAreReadInADoWhile' => [
            '<?php
                function counted(): void {}

                function f(): int {
                    do {
                        counted();
                        $n = rand(0, 5);
                        $last = $n;
                    } while (rand(0, 1));
                    return $last;
                }',
            2,
        ];
        yield 'variableReadBeforeItIsOverwritten' => [
            '<?php
                function counted(): void {}

                /** @param list<string> $list */
                function f(array $list): void {
                    $previous = null;
                    foreach ($list as $s) {
                        counted();
                        echo $previous ?? "";
                        $previous = $s;
                    }
                }',
            2,
        ];
        yield 'variableOverwrittenAfterAContinue' => [
            '<?php
                function counted(): void {}

                /** @param list<string> $list */
                function f(array $list): void {
                    $last = null;
                    foreach ($list as $s) {
                        counted();
                        if ($s === "") {
                            continue;
                        }
                        $last = $s;
                    }
                }',
            2,
        ];
        yield 'variableOverwrittenInTheLoopCondition' => [
            '<?php
                function counted(): void {}

                function f(): void {
                    $n = 0;
                    while ($n < 5) {
                        counted();
                        $n = rand(0, 9);
                    }
                }',
            2,
        ];
        yield 'variableOverwrittenInALoopInATry' => [
            '<?php
                function counted(): void {}

                /** @param list<string> $list */
                function f(array $list): void {
                    $last = null;
                    try {
                        foreach ($list as $s) {
                            counted();
                            $last = $s;
                        }
                    } catch (Exception $e) {
                        echo $last ?? "";
                    }
                }',
            2,
        ];
        yield 'nestedLoopWithABreakStartsOver' => [
            '<?php
                function counted(): void {}

                function f(): void {
                    while (rand(0, 1)) {
                        $n ??= 1;
                        while (rand(0, 1)) {
                            counted();
                            $previous = rand(0, $n + ($previous ?? 0));
                            if ($previous) {
                                break;
                            }
                        }
                        unset($previous);
                    }
                }',
            4,
        ];
        yield 'foreachValueNarrowedByABreak' => [
            '<?php
                function counted(): void {}

                /** @param list<int> $list */
                function f(array $list): void {
                    $found = null;
                    foreach ($list as $s) {
                        counted();
                        if ($s > 5) {
                            $found = $s;
                            break;
                        }
                    }
                }',
            1,
        ];
        yield 'nestedSearchLoops' => [
            '<?php
                function counted(): void {}

                /** @param list<list<list<int>>> $list */
                function f(array $list): void {
                    foreach ($list as $l) {
                        foreach ($l as $m) {
                            $found = null;
                            foreach ($m as $s) {
                                counted();
                                if ($s > 5) {
                                    $found = $s;
                                    break;
                                }
                            }
                        }
                    }
                }',
            3,
        ];
        yield 'nestedDoWhileDefiningAVariable' => [
            '<?php
                function counted(): void {}

                function f(): void {
                    do {
                        do {
                            do {
                                counted();
                                $previous = rand(0, 1);
                            } while ($previous);
                        } while (rand(0, 1));
                    } while (rand(0, 1));
                }',
            20,
        ];
        yield 'bitwiseOrOfOneFlagTakesNoMorePasses' => [
            '<?php
                function counted(): void {}

                /** @param list<int> $list */
                function f(array $list): int {
                    $flags = 0;
                    foreach ($list as $_) {
                        counted();
                        $flags |= 1;
                    }
                    return $flags;
                }',
            2,
        ];
        yield 'bitwiseOrOfFlagsInNestedLoopsSettles' => [
            '<?php
                function counted(): void {}

                function f(): int {
                    $flags = 0;
                    while (rand(0, 1)) {
                        while (rand(0, 1)) {
                            counted();
                            if (rand(0, 1)) {
                                $flags |= 1;
                            } elseif (rand(0, 1)) {
                                $flags |= 2;
                            } else {
                                $flags |= 4;
                            }
                        }
                    }
                    return $flags;
                }',
            5,
        ];
    }
}
