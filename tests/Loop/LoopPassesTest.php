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
    #[DataProvider('providerLoops')]
    public function testPassesOverTheLoopBodyWithTaintAnalysis(string $code, int $expected_passes): void
    {
        $this->project_analyzer->trackTaintedInputs();

        $this->testPassesOverTheLoopBody($code, $expected_passes);
    }

    public function testReassignedForeachKeyOrValueTakesNoMorePasses(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $cases = '';

        for ($i = 0; $i < 600; ++$i) {
            $cases .= "case C$i = \"v$i\"; ";
        }

        $this->testPassesOverTheLoopBody(
            '<?php
                function counted(): void {}

                /** @return mixed */
                function mixed() { return json_decode(""); }

                enum E: string { ' . $cases . ' }

                /** @param list<string> $list */
                function f(array $list): array {
                    $catalog = [];
                    foreach ($list as $locale) {
                        counted();
                        $locale = E::from($locale)->value;
                        $catalog[$locale] ??= [];
                        foreach ([1, 2] as $i) {
                            $catalog[$locale] = array_merge($catalog[$locale], [$i => mixed()]);
                        }
                    }
                    return $catalog;
                }',
            3,
        );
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
            2,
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
            2,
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
            2,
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
            2,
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
            2,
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
            2,
        ];
        yield 'nestedLoopsWritingThroughAReference' => [
            '<?php
                function counted(): void {}

                /** @param list<list<list<string>>> $lists */
                function f(array $lists): string {
                    $s = "";
                    $r = &$s;
                    foreach ($lists as $list) {
                        foreach ($list as $values) {
                            foreach ($values as $value) {
                                counted();
                                $r = $value;
                            }
                        }
                    }
                    return $s;
                }',
            2,
        ];
        yield 'nestedLoopsForgettingAProperty' => [
            '<?php
                function counted(): void {}

                final class A {
                    public ?string $name = null;
                }

                /** @param list<list<list<int>>> $list */
                function f(array $list, A $p): void {
                    $clear = static function () use ($p): void { $p->name = null; };
                    foreach ($list as $l) {
                        foreach ($l as $m) {
                            $p->name = "a";
                            foreach ($m as $_) {
                                counted();
                                echo $p->name === null ? "b" : "c";
                                $clear();
                            }
                        }
                    }
                }',
            2,
        ];
        yield 'loopInAClosureOfTheBody' => [
            '<?php
                function counted(): void {}

                /** @param Closure(): void $c */
                function run(Closure $c): void { $c(); }

                /** @param list<list<int>> $list */
                function f(array $list): void {
                    foreach ($list as $l) {
                        counted();
                        run(static function () use ($l): void {
                            foreach ($l as $i) {
                                echo $i;
                            }
                        });
                    }
                }',
            1,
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
            2,
        ];
        yield 'nestedLoopWithABreakStartsOver' => [
            '<?php
                function counted(): void {}

                function f(): void {
                    while (rand(0, 1)) {
                        $n = 1;
                        while (rand(0, 1)) {
                            counted();
                            $previous = rand(0, $n);
                            if ($previous) {
                                break;
                            }
                        }
                        unset($previous);
                    }
                }',
            3,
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
        yield 'settledVariablesOfALoopLeftByABreakTakeNoMorePasses' => [
            '<?php
                function counted(): void {}

                /** @param list<string> $list */
                function f(array $list): ?string {
                    $previous = null;
                    foreach ($list as $s) {
                        counted();
                        if ($s === "stop") {
                            break;
                        }
                        if ($s === "previous") {
                            return $previous;
                        }
                        $length = strlen($s);
                        $previous = $length > 3 ? $s : null;
                    }
                    return null;
                }',
            2,
        ];
        yield 'counterWidenedToAnyIntOfALoopLeftByABreakTakesNoMorePasses' => [
            '<?php
                function counted(): void {}

                /** @param list<string> $list */
                function f(array $list): int {
                    $delta = 0;
                    foreach ($list as $s) {
                        counted();
                        if ($s === "stop") {
                            break;
                        }
                        if ($s === "add") {
                            $delta += strlen($s . rand());
                        } else {
                            $delta -= strlen($s . rand());
                        }
                    }
                    return $delta;
                }',
            2,
        ];
        yield 'foreachValueWithNoValueTakesNoMorePasses' => [
            '<?php
                function counted(): void {}
                function takes(int $i): void {}

                /** @param list<int> $list */
                function f(array $list): void {
                    $ids = [];
                    $callback = static function () use (&$ids): void {
                        foreach ($ids as $id) {
                            counted();
                            takes($id);
                        }
                    };
                    foreach ($list as $i) {
                        $ids[] = $i;
                    }
                    $callback();
                }',
            3,
        ];
        yield 'variableStillChangingWhereABreakLeavesTakesOneMorePass' => [
            '<?php
                function counted(): void {}

                function f(): ?string {
                    $x = null;
                    $z = null;
                    while (true) {
                        counted();
                        if (rand(0, 1)) {
                            break;
                        }
                        if (rand(0, 1)) {
                            $x = "a";
                            continue;
                        }
                        $z = $x;
                    }
                    return $z;
                }',
            3,
        ];
        yield 'foreachValueAssignedInTheBody' => [
            '<?php
                function counted(): void {}

                /** @param list<string> $list */
                function f(array $list): void {
                    foreach ($list as $s) {
                        counted();
                        $s = trim($s);
                        $last = $s;
                    }
                }',
            2,
        ];
        yield 'foreachKeyAndDestructuredValueAssignedInTheBody' => [
            '<?php
                function counted(): void {}

                /** @param array<string, array{string, string}> $list */
                function f(array $list): void {
                    foreach ($list as $k => [$a, $b]) {
                        counted();
                        $k = trim($k);
                        $a = trim($a);
                        $b = trim($b);
                        $last = $k . $a . $b;
                    }
                }',
            2,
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
            2,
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
