<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_filter;
use function array_map;
use function array_values;

use const DIRECTORY_SEPARATOR;

final class GeneratorTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function provideYieldFromAnUndefinedClass(): iterable
    {
        yield 'of a call' => [
            '<?php
                namespace P1293;

                function inner(): Generator {
                    yield 1;
                }

                function outer(): Generator {
                    yield from inner();
                }',
            [
                'UndefinedClass 4:35',
                'UndefinedClass 8:35',
                'UndefinedClass 9:32',
            ],
        ];
        yield 'whose result is used' => [
            '<?php
                namespace P1293;

                function inner(): Generator {
                    yield 1;
                }

                function outer(): \Generator {
                    $r = yield from inner();
                    return $r;
                }',
            [
                'UndefinedClass 4:35',
                'UndefinedClass 9:37',
            ],
        ];
        yield 'in a function returning iterable' => [
            '<?php
                namespace P1293;

                function inner(): Missing {
                    return new Missing();
                }

                /**
                 * @return iterable<int>
                 */
                function outer(): iterable {
                    yield from inner();
                }',
            [
                'UndefinedClass 4:35',
                'UndefinedClass 5:32',
                'UndefinedClass 12:32',
            ],
        ];
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('provideYieldFromAnUndefinedClass')]
    public function testYieldFromAnUndefinedClassReportsIt(string $code, array $expected_issues): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            $expected_issues,
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                array_values(array_filter(
                    IssueBuffer::getIssuesDataForFile($file_path),
                    static fn(IssueData $issue): bool => $issue->type === 'UndefinedClass',
                )),
            ),
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2?: bool}>
     * @psalm-pure
     */
    public static function provideWhatSuspendingForgets(): iterable
    {
        yield 'Fiber::suspend() forgets properties' => [
            '<?php
                final class Cache {
                    public static ?string $last = null;
                    private ?string $value = null;
                    public function set(string $value): void { $this->value = $value; self::$last = $value; }

                    public function load(): void {
                        if ($this->value !== null || self::$last !== null) {
                            return;
                        }
                        Fiber::suspend();
                        if ($this->value !== null) {
                            echo $this->value;
                        }
                        if (self::$last !== null) {
                            echo self::$last;
                        }
                    }
                }',
            [],
        ];
        yield 'Fiber::suspend() may leave null in a property' => [
            '<?php
                final class Cache {
                    public ?string $value = null;

                    public function load(): string {
                        if ($this->value === null) {
                            return "";
                        }
                        Fiber::suspend();
                        return $this->value;
                    }
                }',
            ['NullableReturnStatement', 'InvalidNullableReturnType'],
        ];
        yield 'Fiber::suspend() in a loop waiting for a property' => [
            '<?php
                final class Deferred {
                    private ?string $value = null;
                    public function resolve(string $value): void { $this->value = $value; }

                    public function wait(): string {
                        while ($this->value === null) {
                            Fiber::suspend();
                        }
                        return $this->value;
                    }
                }',
            [],
        ];
        yield 'Fiber::suspend() keeps local variables and readonly properties' => [
            '<?php
                final class Node {
                    public function __construct(public readonly ?string $name) {}

                    public function load(?string $alias): string {
                        if ($this->name === null || $alias === null) {
                            return "";
                        }
                        Fiber::suspend();
                        return $this->name . $alias;
                    }
                }',
            [],
        ];
        yield 'Fiber::suspend() forgets the results of methods, even when properties are remembered after calls' => [
            '<?php
                final class Job {
                    private ?string $result = null;
                    public function finish(string $result): void { $this->result = $result; }
                    public function getResult(): ?string { return $this->result; }

                    public function wait(): string {
                        if ($this->getResult() === null) {
                            return "";
                        }
                        Fiber::suspend();
                        return $this->getResult();
                    }
                }',
            ['NullableReturnStatement', 'InvalidNullableReturnType'],
            true,
        ];
        yield 'yield forgets properties' => [
            '<?php
                final class Cache {
                    public static ?string $last = null;
                    private ?string $value = null;
                    public function set(string $value): void { $this->value = $value; self::$last = $value; }

                    /** @return Generator<int, int, mixed, void> */
                    public function load(): Generator {
                        if ($this->value !== null || self::$last !== null) {
                            return;
                        }
                        yield 1;
                        if ($this->value !== null) {
                            echo $this->value;
                        }
                        if (self::$last !== null) {
                            echo self::$last;
                        }
                    }
                }',
            [],
        ];
        yield 'yield may leave null in a property' => [
            '<?php
                final class Cache {
                    public ?string $value = null;

                    /** @return Generator<int, int, mixed, string> */
                    public function load(): Generator {
                        if ($this->value === null) {
                            return "";
                        }
                        yield 1;
                        return $this->value;
                    }
                }',
            ['NullableReturnStatement', 'InvalidReturnType'],
        ];
        yield 'yield in a loop waiting for a property' => [
            '<?php
                final class Deferred {
                    private ?string $value = null;
                    public function resolve(string $value): void { $this->value = $value; }

                    /** @return Generator<int, int, mixed, string> */
                    public function wait(): Generator {
                        while ($this->value === null) {
                            yield 1;
                        }
                        return $this->value;
                    }
                }',
            [],
        ];
        yield 'yield keeps local variables and readonly properties' => [
            '<?php
                final class Node {
                    public function __construct(public readonly ?string $name) {}

                    /** @return Generator<int, int, mixed, string> */
                    public function load(?string $alias): Generator {
                        if ($this->name === null || $alias === null) {
                            return "";
                        }
                        yield 1;
                        return $this->name . $alias;
                    }
                }',
            [],
        ];
        yield 'yield forgets the results of methods, even when properties are remembered after calls' => [
            '<?php
                final class Job {
                    private ?string $result = null;
                    public function finish(string $result): void { $this->result = $result; }
                    public function getResult(): ?string { return $this->result; }

                    /** @return Generator<int, int, mixed, string> */
                    public function wait(): Generator {
                        if ($this->getResult() === null) {
                            return "";
                        }
                        yield 1;
                        return $this->getResult();
                    }
                }',
            ['NullableReturnStatement', 'InvalidReturnType'],
            true,
        ];
        yield 'yield from forgets properties' => [
            '<?php
                final class Cache {
                    public static ?string $last = null;
                    private ?string $value = null;
                    public function set(string $value): void { $this->value = $value; self::$last = $value; }

                    /** @return Generator<int, int, mixed, void> */
                    public function load(): Generator {
                        if ($this->value !== null || self::$last !== null) {
                            return;
                        }
                        yield from [1, 2];
                        if ($this->value !== null) {
                            echo $this->value;
                        }
                        if (self::$last !== null) {
                            echo self::$last;
                        }
                    }
                }',
            [],
        ];
        yield 'yield from may leave null in a property' => [
            '<?php
                final class Cache {
                    public ?string $value = null;

                    /** @return Generator<int, int, mixed, string> */
                    public function load(): Generator {
                        if ($this->value === null) {
                            return "";
                        }
                        yield from [1, 2];
                        return $this->value;
                    }
                }',
            ['NullableReturnStatement', 'InvalidReturnType'],
        ];
        yield 'yield from in a loop waiting for a property' => [
            '<?php
                final class Deferred {
                    private ?string $value = null;
                    public function resolve(string $value): void { $this->value = $value; }

                    /** @return Generator<int, int, mixed, string> */
                    public function wait(): Generator {
                        while ($this->value === null) {
                            yield from [1, 2];
                        }
                        return $this->value;
                    }
                }',
            [],
        ];
        yield 'yield from keeps local variables and readonly properties' => [
            '<?php
                final class Node {
                    public function __construct(public readonly ?string $name) {}

                    /** @return Generator<int, int, mixed, string> */
                    public function load(?string $alias): Generator {
                        if ($this->name === null || $alias === null) {
                            return "";
                        }
                        yield from [1, 2];
                        return $this->name . $alias;
                    }
                }',
            [],
        ];
        yield 'yield from forgets the results of methods, even when properties are remembered after calls' => [
            '<?php
                final class Job {
                    private ?string $result = null;
                    public function finish(string $result): void { $this->result = $result; }
                    public function getResult(): ?string { return $this->result; }

                    /** @return Generator<int, int, mixed, string> */
                    public function wait(): Generator {
                        if ($this->getResult() === null) {
                            return "";
                        }
                        yield from [1, 2];
                        return $this->getResult();
                    }
                }',
            ['NullableReturnStatement', 'InvalidReturnType'],
            true,
        ];
        yield 'a callable of Fiber::suspend() forgets nothing' => [
            '<?php
                final class Job {
                    private ?string $result = null;
                    public function finish(string $result): void { $this->result = $result; }
                    public function getResult(): ?string { return $this->result; }

                    public function load(): string {
                        if ($this->getResult() === null) {
                            return "";
                        }
                        $suspend = Fiber::suspend(...);
                        $result = $this->getResult();
                        $suspend();
                        return $result;
                    }
                }',
            [],
            true,
        ];
        yield 'a while condition calling something after its test of a property' => [
            '<?php
                function tick(): bool { return (bool) rand(0, 1); }

                final class Deferred {
                    private ?string $value = null;
                    public function resolve(string $value): void { $this->value = $value; }

                    public function wait(): string {
                        while ($this->value === null || tick()) {
                            tick();
                        }
                        return $this->value;
                    }
                }',
            ['NullableReturnStatement', 'InvalidNullableReturnType'],
        ];
        yield 'a for condition calling something after its test of a property' => [
            '<?php
                function tick(): bool { return (bool) rand(0, 1); }

                final class Deferred {
                    private ?string $value = null;
                    public function resolve(string $value): void { $this->value = $value; }

                    public function wait(): string {
                        for (; $this->value === null || tick();) {
                            tick();
                        }
                        return $this->value;
                    }
                }',
            ['NullableReturnStatement', 'InvalidNullableReturnType'],
        ];
        yield 'a while condition suspending after its test of a property' => [
            '<?php
                function tick(): bool { return (bool) rand(0, 1); }

                final class Deferred {
                    private ?string $value = null;
                    public function resolve(string $value): void { $this->value = $value; }

                    public function wait(): string {
                        while ($this->value === null || Fiber::suspend() === 1) {
                            tick();
                        }
                        return $this->value;
                    }
                }',
            ['NullableReturnStatement', 'InvalidNullableReturnType'],
        ];
        yield 'a loop waiting for a property with a continue' => [
            '<?php
                function tick(): bool { return (bool) rand(0, 1); }

                final class Deferred {
                    private ?string $value = null;
                    public function resolve(string $value): void { $this->value = $value; }

                    public function wait(): string {
                        while ($this->value === null) {
                            if (tick()) {
                                continue;
                            }
                            tick();
                        }
                        return $this->value;
                    }
                }',
            [],
        ];
        yield 'a static property tested before a call in a while condition' => [
            '<?php
                function tick(): bool { return (bool) rand(0, 1); }

                final class Deferred {
                    public static ?string $value = null;

                    public static function wait(): string {
                        while (self::$value === null || tick()) {
                            tick();
                        }
                        return self::$value;
                    }
                }',
            ['NullableReturnStatement', 'InvalidNullableReturnType'],
        ];
        yield 'a method tested before a suspension in a while condition' => [
            '<?php
                final class Job {
                    private ?string $result = null;
                    public function finish(string $result): void { $this->result = $result; }
                    public function getResult(): ?string { return $this->result; }

                    public function wait(): string {
                        while ($this->getResult() === null || Fiber::suspend() === 1) {
                            echo "waiting";
                        }
                        return $this->getResult();
                    }
                }',
            ['NullableReturnStatement', 'InvalidNullableReturnType'],
            true,
        ];
        yield 'Fiber::suspend() forgets superglobals' => [
            '<?php
                function load(): void {
                    if (isset($_SESSION["user"])) {
                        return;
                    }
                    Fiber::suspend();
                    if (isset($_SESSION["user"])) {
                        echo "logged in";
                    }
                }',
            [],
        ];
        yield 'yield forgets a global bound in the function' => [
            '<?php
                /** @return Generator<int, int, mixed, void> */
                function load(): Generator {
                    /** @var ?string $last */
                    global $last;
                    if ($last !== null) {
                        return;
                    }
                    yield 1;
                    if ($last !== null) {
                        echo $last;
                    }
                }',
            [],
        ];
        yield 'yield from forgets a global bound in the function' => [
            '<?php
                /** @return Generator<int, int, mixed, void> */
                function load(): Generator {
                    /** @var ?string $last */
                    global $last;
                    if ($last !== null) {
                        return;
                    }
                    yield from [1];
                    if ($last !== null) {
                        echo $last;
                    }
                }',
            [],
        ];
        yield 'Fiber::suspend() forgets a global bound in the function' => [
            '<?php
                function load(): void {
                    /** @var ?string $last */
                    global $last;
                    if ($last !== null) {
                        return;
                    }
                    Fiber::suspend();
                    if ($last !== null) {
                        echo $last;
                    }
                }',
            [],
        ];
        yield 'Fiber::suspend() may leave null in a global bound in the function' => [
            '<?php
                function load(): string {
                    /** @var ?string $last */
                    global $last;
                    if ($last === null) {
                        return "";
                    }
                    Fiber::suspend();
                    return $last;
                }',
            ['NullableReturnStatement', 'InvalidNullableReturnType'],
        ];
        yield 'a global bound in the function keeps its narrowing without a suspension' => [
            '<?php
                function load(): void {
                    /** @var ?string $last */
                    global $last;
                    if ($last !== null) {
                        return;
                    }
                    if ($last !== null) {
                        echo $last;
                    }
                }',
            ['TypeDoesNotContainType', 'NoValue'],
        ];
        yield 'another call in a loop waiting for a property' => [
            '<?php
                function tick(): void { echo "tick"; }

                final class Deferred {
                    private ?string $value = null;
                    private static ?string $last = null;
                    public function resolve(string $value): void { $this->value = $value; self::$last = $value; }

                    public function wait(): string {
                        while ($this->value === null) {
                            tick();
                        }
                        return $this->value;
                    }

                    public static function waitForLast(): string {
                        for (; self::$last === null;) {
                            tick();
                        }
                        return self::$last;
                    }

                    public function waitOrGiveUp(): string {
                        while ($this->value === null) {
                            tick();
                            if (rand(0, 1)) {
                                break;
                            }
                        }
                        return $this->value;
                    }
                }',
            ['NullableReturnStatement', 'InvalidNullableReturnType'],
        ];
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('provideWhatSuspendingForgets')]
    public function testWhatSuspendingForgets(
        string $code,
        array $expected_issues,
        bool $remember_property_assignments = false,
    ): void {
        $config = $this->project_analyzer->getConfig();
        $config->throw_exception = false;
        $config->remember_property_assignments_after_call = $remember_property_assignments;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            $expected_issues,
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'theValueOfAYieldIsWhatIsSentToTheGenerator' => [
                'code' => '<?php
                    $f = fn() => yield 1;

                    function noDeclaredGenerator() {
                        $x = yield 1;
                        /** @psalm-check-type-exact $x = mixed */;
                    }

                    /** @return Generator<int, int, string, void> */
                    function sendsString(): Generator {
                        $x = yield 1;
                        /** @psalm-check-type-exact $x = string */;
                    }

                    /** @return Generator<int, int, void, void> */
                    function sendsNothing(): Generator {
                        $x = yield 1;
                        /** @psalm-check-type-exact $x = null */;
                    }',
                'assertions' => [
                    '$f===' => 'Closure[pure]():Generator[pure]<int, 1, mixed, mixed>',
                ],
                'ignored_issues' => ['MissingReturnType', 'MissingClosureReturnType', 'MixedAssignment'],
            ],
            'theValueOfAYieldOfAGeneratorSentStatic' => [
                'code' => '<?php
                    class A {
                        const NAME = "a";

                        /** @return Generator<int, int, static, void> */
                        public function sentStatic(): Generator {
                            $x = yield 1;
                            echo $x->name();
                        }

                        /** @return Generator<int, int, self::NAME, void> */
                        public function sentConstant(): Generator {
                            $x = yield 1;
                            /** @psalm-check-type-exact $x = "a" */;
                        }

                        public function name(): string {
                            return "a";
                        }
                    }

                    trait T1 {
                        /** @return Generator<int, int, static, void> */
                        public function inTrait(): Generator {
                            $x = yield 1;
                            echo $x->inUser();
                        }
                    }

                    final class B {
                        use T1;

                        public function inUser(): string {
                            return "b";
                        }
                    }',
            ],
            'theValueOfAYieldOfAGeneratorSentStaticHasTheTemplatesOfTheClass' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public $value) {}

                        /** @return Generator<int, int, static, T> */
                        public function next(): Generator {
                            $sent = yield 1;
                            return $sent->value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'theValueOfAYieldInATraitMethodIsWhatIsSentToTheGenerator' => [
                'code' => '<?php
                    trait T1 {
                        /** @return Generator<int, int, string, void> */
                        public function a(): Generator {
                            $x = yield 1;
                            if ($x === "sent") {}
                        }

                        public function b() {
                            $x = yield 1;
                            if ($x === null) {}
                        }
                    }

                    final class C {
                        use T1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType', 'MixedAssignment'],
            ],
            'voidTReturnReadThroughATemplateOrAFirstClassCallableIsNull' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, void> */
                    function gv(): Generator { yield "a"; }

                    /** @return Generator<int, string, mixed, int> */
                    function gi(): Generator { yield "a"; return 1; }

                    /**
                     * @template T
                     * @param Generator<int, string, mixed, T> $g
                     * @return T
                     */
                    function tpl(Generator $g) { return $g->getReturn(); }

                    $t = tpl(gv());
                    $i = tpl(gi());

                    $c = gv()->getReturn(...);
                    $r = $c();',
                'assertions' => [
                    '$t===' => 'null',
                    '$i===' => 'int',
                    '$c===' => 'Closure[pure]():null',
                    '$r===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'generatorWhoseEndIsUnreachableNeverReturns' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, never> */
                    function forever(): Generator {
                        while (true) {
                            yield 1;
                        }
                    }

                    $a = function () {
                        while (true) {
                            yield 1;
                        }
                    };

                    $c = function (bool $x) {
                        if ($x) {
                            return 1;
                        }

                        yield 2;
                    };',
                'assertions' => [
                    '$a===' => 'Closure[pure]():Generator[pure]<int, 1, mixed, never>',
                    '$c===' => 'Closure[pure](bool):Generator[pure]<int, 2, mixed, 1|null>',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'generatorInAnInfiniteDoWhileOrForNeverReturns' => [
                'code' => '<?php
                    $a = function () {
                        do {
                            yield 1;
                        } while (true);
                    };

                    $b = function () {
                        for (;;) {
                            yield 1;
                        }
                    };',
                'assertions' => [
                    '$a===' => 'Closure[pure]():Generator[pure]<int, 1, mixed, never>',
                    '$b===' => 'Closure[pure]():Generator[pure]<int, 1, mixed, never>',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'generatorWhoseExhaustiveIfElseIfBranchesAllReturnDoesNotReturnNull' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, int> */
                    function g(bool $b): Generator {
                        yield 0;
                        if ($b === true) {
                            return 10;
                        } elseif ($b === false) {
                            return 20;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'writingAnObjectAClosureOnlyRead' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                    }

                    /** @psalm-pure */
                    function look(): int {
                        $counter = new Counter();
                        $read = static fn(Counter $counter): int => $counter->count;
                        $read($counter);
                        $counter->count = 4;
                        return 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'handingOverObjectsIsNoEffect' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function parameterYield(Counter $counter): Generator {
                        yield $counter;
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     */
                    function parameterSuspend(Counter $counter): int {
                        Fiber::suspend($counter);
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function freshYield(): Generator {
                        yield new Counter();
                        $counter = new Counter();
                        yield [$counter];
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     */
                    function freshSuspend(): int {
                        Fiber::suspend(new Counter());
                        $counter = new Counter();
                        Fiber::suspend([$counter]);
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function beforeYield(): Generator {
                        $counter = new Counter();
                        $counter->count = 4;
                        yield $counter;
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     */
                    function beforeSuspend(): int {
                        $counter = new Counter();
                        $counter->count = 4;
                        Fiber::suspend($counter);
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function otherYield(): Generator {
                        $counter = new Counter();
                        $own = new Counter();
                        foreach ([1, 2] as $i) {
                            $own->count += $i;
                            look($own);
                            yield $counter;
                            yield $own->count;
                            yield Suit::Hearts;
                        }
                        $own->count = 4;
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     */
                    function otherSuspend(): int {
                        $counter = new Counter();
                        $own = new Counter();
                        foreach ([1, 2] as $i) {
                            $own->count += $i;
                            look($own);
                            Fiber::suspend($counter);
                            Fiber::suspend($own->count);
                            Fiber::suspend(Suit::Hearts);
                        }
                        $own->count = 4;
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function anewYield(): Generator {
                        foreach ([1, 2] as $i) {
                            $counter = new Counter();
                            $counter->count = $i;
                            yield $counter;
                        }
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     */
                    function anewSuspend(): int {
                        foreach ([1, 2] as $i) {
                            $counter = new Counter();
                            $counter->count = $i;
                            Fiber::suspend($counter);
                        }
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @param Generator[pure]<int, int, mixed, void> $to
                     */
                    function parameterSend(Generator $to, Counter $counter): int {
                        $to->send($counter);
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @param Generator[pure]<int, int, mixed, void> $to
                     */
                    function freshSend(Generator $to): int {
                        $counter = new Counter();
                        $counter->count = 4;
                        $to->send($counter);
                        $to->send(new Counter());
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @param Generator[pure]<int, int, mixed, void> $to
                     */
                    function parameterThrowIntoGenerator(Generator $to, Counter $counter): int {
                        $to->throw(new CounterException($counter));
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @param Generator[pure]<int, int, mixed, void> $to
                     */
                    function freshThrowIntoGenerator(Generator $to): int {
                        $counter = new Counter();
                        $counter->count = 4;
                        $to->throw(new CounterException($counter));
                        $to->throw(new CounterException(new Counter()));
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @param Fiber[pure] $to
                     */
                    function parameterStart(Fiber $to, Counter $counter): int {
                        $to->start(1, $counter);
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @param Fiber[pure] $to
                     */
                    function freshStart(Fiber $to): int {
                        $counter = new Counter();
                        $counter->count = 4;
                        $to->start(1, $counter);
                        $to->start(1, new Counter());
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @param Fiber[pure] $to
                     */
                    function parameterResume(Fiber $to, Counter $counter): int {
                        $to->resume($counter);
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @param Fiber[pure] $to
                     */
                    function freshResume(Fiber $to): int {
                        $counter = new Counter();
                        $counter->count = 4;
                        $to->resume($counter);
                        $to->resume(new Counter());
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @param Fiber[pure] $to
                     */
                    function parameterThrowIntoFiber(Fiber $to, Counter $counter): int {
                        $to->throw(new CounterException($counter));
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     * @param Fiber[pure] $to
                     */
                    function freshThrowIntoFiber(Fiber $to): int {
                        $counter = new Counter();
                        $counter->count = 4;
                        $to->throw(new CounterException($counter));
                        $to->throw(new CounterException(new Counter()));
                        return 1;
                    }

                    /** @psalm-pure */
                    function handOver(Counter $counter): int {
                        Fiber::suspend($counter);
                        return 1;
                    }

                    /** @psalm-pure */
                    function handOverFresh(): int {
                        $counter = new Counter();
                        $counter->count = 4;
                        return handOver($counter);
                    }

                    /**
                     * @psalm-pure
                     * @param Closure[pure](): void $fiber
                     * @param Closure[pure](): Generator<int, Counter> $generator
                     */
                    function closures(Closure $fiber, Closure $generator): int { return 1; }

                    closures(
                        static function (): void { Fiber::suspend(new Counter()); },
                        static function (): Generator { yield new Counter(); },
                    );',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'varAnnotationOfAYieldSeesTheTemplatesOfTheFunction' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $data
                     * @return Generator<int, mixed, mixed, void>
                     */
                    function gen(array $data): Generator {
                        /** @psalm-suppress MixedAssignment */
                        $x = /** @var T $data */ yield $data;
                        /** @psalm-check-type $data = array<array-key, mixed> */;
                        echo (int) $x;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnnecessaryVarAnnotation'],
            ],
            'varAnnotationOfAYieldSeesTheTypeAliasesOfTheFile' => [
                'code' => '<?php
                    /**
                     * @psalm-type Pair = array{int, int}
                     */
                    final class Holder {
                        /** @return Generator<int, mixed, mixed, void> */
                        public function gen(): Generator {
                            $data = [1, 2];
                            /** @psalm-suppress MixedAssignment */
                            $x = /** @var Pair $data */ yield $data;
                            /** @psalm-check-type-exact $data = list{int, int} */;
                            echo (int) $x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnnecessaryVarAnnotation'],
            ],
            'varAnnotationOfAYieldDropsKnownElementsOfPreviousType' => [
                'code' => '<?php
                    /** @return Generator<int, mixed, mixed, void> */
                    function gen(): Generator {
                        $a = [];
                        $a["i"] = [1, 2];
                        /** @psalm-suppress MixedAssignment */
                        $x = /** @var array{i: list<string>} $a */ yield 1;
                        $b = $a["i"];
                        /** @psalm-check-type-exact $b = list<string> */;
                        echo (int) $x;
                    }',
            ],
            'yieldFromOfAnOuterGeneratorWithoutASendTypeToAnInnerOneSentNull' => [
                'code' => '<?php
                    /** @return Generator<int, string, null, void> */
                    function lines(): Generator {
                        yield "a";
                    }

                    /** @return Generator<int, string> */
                    function allLines(): Generator {
                        yield from lines();
                    }

                    /** @return Generator<int, string, mixed, mixed> */
                    function allLinesWithMixedSend(): Generator {
                        yield from lines();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'yieldFromOfAnOuterGeneratorWithoutASendTypeToAnInnerOneTakingNull' => [
                'code' => '<?php
                    /** @return Generator<int, string, ?int, void> */
                    function inner(): Generator {
                        yield "a";
                    }

                    /** @return Generator<int, string> */
                    function outer(): Generator {
                        yield from inner();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'yieldFromOfAnOuterGeneratorWithANarrowerSendType' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x + 1;
                    }

                    /** @return Generator<int, string, positive-int, void> */
                    function outer(): Generator {
                        yield from inner();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'yieldFromOfAnOuterGeneratorSentStatic' => [
                'code' => '<?php
                    class A {
                        /** @return Generator<int, string, A, void> */
                        public function inner(): Generator {
                            yield "a";
                        }

                        /** @return Generator<int, string, static, void> */
                        public function outer(): Generator {
                            yield from $this->inner();
                        }
                    }',
            ],
            'yieldFromInAFunctionWithoutADeclaredReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x + 1;
                    }

                    function outer() {
                        yield from inner();
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType'],
                'php_version' => '8.0',
            ],
            'yieldFromForwardsTheSendTypeOfTheInnerGenerator' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x;
                    }

                    /** @return Generator<int, string, int, void> */
                    function outer(): Generator {
                        yield from inner();
                    }

                    /** @return Generator<int, string, int, string> */
                    function innerWithResult(): Generator {
                        $x = yield "a";
                        return (string) $x;
                    }

                    /** @return Generator<int, string, int, void> */
                    function outerWithResult(): Generator {
                        $result = yield from innerWithResult();
                        echo $result;
                    }',
            ],
            'generator' => [
                'code' => '<?php
                    /**
                     * @param  int  $start
                     * @param  int  $limit
                     * @param  int  $step
                     * @return Generator<int>
                     */
                    function xrange($start, $limit, $step = 1) {
                        for ($i = $start; $i <= $limit; $i += $step) {
                            yield $i;
                        }
                    }

                    $a = null;

                    /*
                     * Note that an array is never created or returned,
                     * which saves memory.
                     */
                    foreach (xrange(1, 9, 2) as $number) {
                        $a = $number;
                    }',
                'assertions' => [
                    '$a' => 'int|null',
                ],
            ],
            'generatorOfYieldsAndYieldFromsHasTheTypesOfAll' => [
                'code' => '<?php
                    /** @return ArrayIterator<string, int> */
                    function ints(): ArrayIterator { return new ArrayIterator(["a" => 1]); }
                    /** @return ArrayObject<int, bool> */
                    function bools(): ArrayObject { return new ArrayObject([true]); }

                    $a = (function () { yield from ["a", "b"]; yield 1.5; })();
                    $b = (function () { yield 1.5; yield from ints(); yield from bools(); })();
                    foreach ($b as $key => $value) {}',
                'assertions' => [
                    '$a===' => "Generator[pure]<int, 'a'|'b'|float(1.5), mixed, null>",
                    '$key===' => 'int|string',
                    '$value===' => 'bool|float(1.5)|int',
                ],
                'ignored_issues' => ['MissingClosureReturnType', 'PossiblyUndefinedGlobalVariable'],
            ],
            'generatorReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, stdClass> */
                    function g():Generator { yield new stdClass; }

                    $g = g();',
                'assertions' => [
                    '$g' => 'Generator<int, stdClass, mixed, mixed>',
                ],
            ],
            'generatorSend' => [
                'code' => '<?php
                    /** @return Generator<int, string, DateTimeInterface, void> */
                    function g(): Generator {
                        $date = yield 1 => "string";
                        $date->format("m");
                    }
                    g()->send(new \DateTime("now"));
                ',
            ],
            'generatorSendInvalidArgument' => [
                'code' => '<?php
                    /** @return Generator<int, string, DateTimeInterface, void> */
                    function g(): Generator {
                        yield 1 => "string";
                    }
                    g()->send(1);
                ',
                'assertions' => [],
                'ignored_issues' => ['InvalidArgument'],
            ],
            'generatorDelegation' => [
                'code' => '<?php
                    /**
                     * @return Generator<int, int, mixed, int>
                     */
                    function count_to_ten(): Generator {
                        yield 1;
                        yield 2;
                        yield from [3, 4];
                        yield from new ArrayIterator([5, 6]);
                        yield from seven_eight();
                        return yield from nine_ten();
                    }

                    /**
                     * @return Generator<int, int>
                     */
                    function seven_eight(): Generator {
                        yield 7;
                        yield from eight();
                    }

                    /**
                     * @return Generator<int,int>
                     */
                    function eight(): Generator {
                        yield 8;
                    }

                    /**
                     * @return Generator<int,int, mixed, int>
                     */
                    function nine_ten(): Generator {
                        yield 9;
                        return 10;
                    }

                    $gen = count_to_ten();
                    foreach ($gen as $num) {
                        echo "$num ";
                    }
                    $gen2 = $gen->getReturn();',
                'assertions' => [
                    '$gen' => 'Generator<int, int, mixed, int>',
                    '$gen2' => 'int',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'yieldFromArray' => [
                'code' => '<?php
                    /**
                     * @return Generator<int, int, mixed, void>
                     */
                    function Bar() : Generator {
                        yield from [1];
                    }',
            ],
            'generatorWithNestedYield' => [
                'code' => '<?php
                    function other_generator(): Generator {
                      yield "traffic";
                      return 1;
                    }
                    function foo(): Generator {
                      /** @var int */
                      $value = yield from other_generator();
                      var_export($value);
                    }',
            ],
            'yieldOfANestedClosureDoesNotMakeTheOuterOneAGenerator' => [
                'code' => '<?php
                    $outer = function () {
                        $inner = function () {
                            yield 1;
                        };
                        return 5;
                    };
                    $r = $outer();

                    $arrow = fn() => yield 1;
                    $g = $arrow();',
                'assertions' => [
                    '$r===' => '5',
                    // what `yield` gives is what is sent to the generator
                    '$g===' => 'Generator[pure]<int, 1, mixed, mixed>',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'generatorMethodOfATrait' => [
                'code' => '<?php
                    trait T {
                        /** @return Generator<int, int|bool, mixed, void> */
                        public function gen(bool $b): Generator {
                            if (rand(0, 1)) {
                                yield 1;
                            } elseif (yield $b) {
                                return;
                            }
                        }
                    }
                    final class A {
                        use T;
                    }',
            ],
            'generatorVoidReturn' => [
                'code' => '<?php
                    /**
                     * @return Generator
                     */
                    function generator2() : Generator {
                        if (rand(0,1)) {
                            return;
                        }
                        yield 2;
                    }',
            ],
            'returnType' => [
                'code' => '<?php
                    function takesInt(int $i) : void {
                        echo $i;
                    }

                    function takesString(string $s) : void {
                        echo $s;
                    }

                    /**
                     * @return Generator<int, string, mixed, int>
                     */
                    function other_generator() : Generator {
                        yield "traffic";
                        return 1;
                    }

                    /**
                     * @return Generator<int, string>
                     */
                    function foo() : Generator {
                        $a = yield from other_generator();
                        takesInt($a);
                    }

                    foreach (foo() as $s) {
                        takesString($s);
                    }',
            ],
            'returnTypeArr' => [
                'code' => '<?php
                    function foo() : Generator {
                        $result = yield from [2];
                        /** @psalm-check-type-exact $result = null */;
                    }
                    function foo2() : Generator {
                        $result = yield from [];
                        /** @psalm-check-type-exact $result = null */;
                    }',
            ],
            'expectNonNullableTypeWithYield' => [
                'code' => '<?php
                    function example() : Generator {
                        yield from [2];
                        return null;
                    }',
            ],
            'yieldFromIterable' => [
                'code' => '<?php
                    /**
                     * @param iterable<int, string> $s
                     * @return Generator<int, string>
                     */
                    function foo(iterable $s) : Traversable {
                        yield from $s;
                    }',
            ],
            'yieldWithReturn' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, int> */
                    function gen(): Generator {
                        yield 3 => "abc";

                        $foo = 4;

                        return $foo;
                    }',
            ],
            'echoYield' => [
                'code' => '<?php
                    /** @return Generator<int, null, string, void> */
                    function gen(): Generator {
                        echo yield;
                    }',
            ],
            'yieldInsideElseifCondition' => [
                'code' => '<?php
                    /** @return Generator<int, int, string, int> */
                    function gen(): Generator {
                        if (rand(0, 1)) {
                            return 1;
                        } elseif ((yield 1) === "a") {
                            return 2;
                        }
                        return 5;
                    }',
            ],
            'yieldInsideCaseCondition' => [
                'code' => '<?php
                    /** @return Generator<int, int, string, int> */
                    function gen(): Generator {
                        switch ("a") {
                            case yield 1:
                                return 1;
                        }
                        return 5;
                    }',
            ],
            'yieldInsideExitAfterReturn' => [
                'code' => '<?php
                    /** @return Generator<int, int, string, int> */
                    function gen(): Generator {
                        if (rand(0, 1)) {
                            return 5;
                        }
                        exit(yield 1);
                    }',
            ],
            'yieldInsideBlock' => [
                'code' => '<?php
                    /** @return Generator<int, int, string, int> */
                    function gen(): Generator {
                        {
                            echo yield 1;
                        }
                        return 5;
                    }',
            ],
            'unreachableYieldInEmptyGenerator' => [
                'code' => '<?php
                    /** @return Generator<int, string> */
                    function gen(): Generator {
                        return;
                        yield;
                    }',
            ],
            'unreachableYieldAfterAReturnedValue' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, int> */
                    function gen(): Generator {
                        return 1;
                        yield "a";
                    }',
            ],
            'unreachableYieldOfAnotherTypeOrAfterAThrow' => [
                'code' => '<?php
                    /** @return Generator<int, string> */
                    function returns(): Generator {
                        return;
                        yield 1;
                    }

                    /** @return Generator<int, string, mixed, never> */
                    function throws(): Generator {
                        if (rand(0, 1)) {
                            throw new LogicException();
                        } else {
                            throw new RuntimeException();
                        }
                        yield;
                    }',
            ],
            'closureWhoseYieldIsUnreachableIsAGenerator' => [
                'code' => '<?php
                    /** @param iterable<int, string> $_strings */
                    function take(iterable $_strings): void {}

                    $empty = function () { return; yield; };
                    take($empty());

                    $value = function () { return 5; yield 1; };
                    $throws = function () { throw new LogicException(); yield 1; };
                    $partly = function (bool $b) {
                        yield "a";
                        if ($b) {
                            return 1;
                        } else {
                            return 2;
                        }
                        yield 3;
                    };',
                'assertions' => [
                    '$empty' => 'Closure[pure]():Generator[pure]<never, never, mixed, null>',
                    '$value===' => 'Closure[pure]():Generator[pure]<never, never, mixed, 5>',
                    '$throws' => 'Closure[pure]():Generator[pure]<never, never, mixed, never>',
                    '$partly===' => 'Closure[pure](bool):Generator[pure]<int, \'a\', mixed, 1|2>',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'keyOfAGenerator' => [
                'code' => '<?php
                    /** @param Generator<string, int> $g */
                    function key_of(Generator $g): string {
                        return $g->key();
                    }

                    $empty = (function () { return; yield; })();
                    $key = $empty->key();',
                'assertions' => [
                    '$key' => 'null',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'yieldFromAGeneratorThatYieldsNothing' => [
                'code' => '<?php
                    /**
                     * @param Generator<never, never, mixed, null> $g
                     * @return Generator<int, string>
                     */
                    function delegate(Generator $g): Generator {
                        yield from $g;
                        yield 1 => "a";
                    }

                    $empty = function () { return; yield; };
                    $outer = function () use ($empty) { yield from $empty(); };
                    foreach ($empty() as $k => $v) {
                        echo $k ?? $v;
                    }
                    $array = iterator_to_array($empty());',
                'assertions' => [
                    '$outer' => 'Closure[pure]():Generator[pure]<never, never, mixed, null>',
                    '$array' => 'array<never, never>',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'foreachOverAGeneratorOfVoid' => [
                'code' => '<?php
                    /** @param Generator<int, void> $g */
                    function last(Generator $g): ?string {
                        $last = "x";
                        foreach ($g as $v) {
                            $last = $v;
                        }
                        /** @psalm-check-type-exact $last = "x"|null */;
                        return $last;
                    }',
            ],
            'yieldFromTwiceWithVoidSend' => [
                'code' => '<?php
                    /**
                     * @return \Generator<int, string, void, string>
                     */
                    function test(): \Generator {
                        yield "value";
                        return "value";
                    }

                    function load(string $rsa_key): \Generator {
                        echo (yield from test()) . (yield from test());
                        return 5;
                    }',
            ],
            'iteratorUnion' => [
                'code' => '<?php
                    /** @return Iterator|IteratorAggregate */
                    function getIteratorOrAggregate() {
                        yield 2;
                    }
                    echo json_encode(iterator_to_array(getIteratorOrAggregate()));',
            ],
            'yieldNonExistentClass' => [
                'code' => '<?php
                    class T {
                        private const FACTORIES = [
                            ClassNotExisting::class,
                        ];

                        function f() : Generator {
                            foreach (self::FACTORIES as $f) {
                                if (class_exists($f)) {
                                    yield new $f();
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
            ],
            'fillTemplatesForIteratorFromGenerator' => [
                'code' => '<?php
                    /**
                     * @return Generator<int, string>
                     */
                    function generator(): Generator
                    {
                        yield "test";
                    }

                    $iterator = new NoRewindIterator(generator());
                    ',
                'assertions' => [
                    '$iterator' => 'NoRewindIterator[impure]<int, string, Generator<int, string, mixed, mixed>>',
                ],
            ],
            'detectYieldInNew' => [
                'code' => '<?php
                    /** @psalm-suppress MissingClosureReturnType */
                    $_a = function() { return new RuntimeException(yield "a"); };
                    ',
                'assertions' => [
                    '$_a' => 'Closure[pure]():Generator[pure]<int, string, mixed, RuntimeException>',
                ],
                // what `yield` gives is what is sent to the generator
                'ignored_issues' => ['MixedArgument'],
            ],
            'detectYieldInArray' => [
                'code' => '<?php
                    /** @psalm-suppress MissingClosureReturnType */
                    $_a = function() { return [yield "a"]; };
                    ',
                'assertions' => [
                    // what `yield` gives is what is sent to the generator
                    '$_a' => 'Closure[pure]():Generator[pure]<int, string, mixed, list{mixed}>',
                ],
            ],
            'generatorReturnNullOrNothingWithIterableReturnType' => [
                'code' => '<?php
                    /** @return iterable<int, string> */
                    function a(): iterable {
                        if (rand(0, 1)) {
                            return;
                        }
                        if (rand(0, 1)) {
                            return null;
                        }
                        yield "a";
                    }',
            ],
            'generatorBareReturnMatchesNullReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, null> */
                    function a(): Generator {
                        yield 1 => "a";
                        return;
                    }',
            ],
            'generatorEndingWithoutReturnMatchesNullReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, null> */
                    function a(): Generator {
                        yield 1 => "a";
                    }',
            ],
            'generatorBareReturnOrValueMatchesNullableReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, int|null> */
                    function a(): Generator {
                        yield 1 => "a";
                        if (rand(0, 1)) {
                            return;
                        }
                        return 1;
                    }',
            ],
            'generatorBareReturnInfersNullReturnType' => [
                'code' => '<?php
                    /** @psalm-suppress MissingClosureReturnType */
                    $_a = function(bool $b) {
                        yield "a";
                        if ($b) {
                            return;
                        }
                        return 1;
                    };
                    /** @psalm-suppress MissingClosureReturnType */
                    $_b = function() { yield "a"; };
                    ',
                'assertions' => [
                    '$_a' => 'Closure[pure](bool):Generator[pure]<int, string, mixed, int|null>',
                    '$_b' => 'Closure[pure]():Generator[pure]<int, string, mixed, null>',
                ],
            ],
            'generatorVoidAndNullReturnTypesAreInterchangeable' => [
                'code' => '<?php
                    /** @param Generator<int, string, mixed, null> $g */
                    function takesNull(Generator $g): void {}
                    /** @param Generator<int, string, mixed, void> $g */
                    function takesVoid(Generator $g): void {}
                    /** @return Generator<int, string, mixed, void> */
                    function returnsVoid(): Generator { yield "a"; }
                    /** @return Generator<int, string, mixed, null> */
                    function returnsNull(): Generator { yield "a"; }

                    takesNull(returnsVoid());
                    takesVoid(returnsNull());',
            ],
            'generatorReturnTemplateBoundedByVoidOrNull' => [
                'code' => '<?php
                    /** @param Generator<int, string, mixed, null> $g */
                    function takesNull(Generator $g): void {}
                    /** @param Generator<int, string, mixed, void> $g */
                    function takesVoid(Generator $g): void {}

                    /**
                     * @template T of void
                     * @param Generator<int, string, mixed, T> $g
                     */
                    function forwardVoid(Generator $g): void {
                        takesVoid($g);
                        takesNull($g);
                    }

                    /**
                     * @template T of null
                     * @param Generator<int, string, mixed, T> $g
                     */
                    function forwardNull(Generator $g): void {
                        takesVoid($g);
                        takesNull($g);
                    }',
            ],
            'generatorReturnNullMatchesVoidReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, void> */
                    function a(): Generator {
                        yield "a";
                        return null;
                    }',
            ],
            'generatorGetReturnAfterEndingWithoutValueIsNull' => [
                'code' => '<?php
                    /** @psalm-suppress MissingClosureReturnType */
                    $f = function() { yield "a"; };
                    $r = $f()->getReturn();',
                'assertions' => [
                    '$r===' => 'null',
                ],
            ],
            'generatorDeclaredVoidReturnTypeReadsAsNull' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, void> */
                    function inner(): Generator { yield "a"; }

                    /** @return Generator<int, string, mixed, null> */
                    function outer(): Generator {
                        $x = yield from inner();
                        /** @psalm-check-type-exact $x = null */;
                        return $x;
                    }

                    $r = inner()->getReturn();',
                'assertions' => [
                    '$r===' => 'null',
                ],
            ],
            'generatorReturnWithIntersectionReturnType' => [
                'code' => '<?php
                    /** @return Traversable&Generator<int, int, mixed, int> */
                    function a(): Traversable {
                        yield 1;
                        return 2;
                    }',
            ],
            'generatorReturnWithUnionOfGeneratorAndIterator' => [
                'code' => '<?php
                    /** @return Generator<int, string, mixed, int>|Iterator<int, string> */
                    function a(): Iterator {
                        yield "a";
                        return new ArrayIterator([]);
                    }',
            ],
            'generatorReturnWithTemplateBoundedByGenerator' => [
                'code' => '<?php
                    /**
                     * @template T of Generator<int, int, mixed, int>
                     * @return T
                     */
                    function a(): Generator {
                        yield 1;
                        return 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidReturnType'],
            ],
            'generatorReturnMatchingDeclaredReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, string> */
                    function a(): Generator {
                        yield 1;
                        return "a";
                    }',
            ],
            'arrowFunctionGeneratorWithIterableReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, int> */
                    function withResult(): Generator {
                        yield 1;
                        return 3;
                    }

                    $a = fn(): iterable => yield 1;
                    $b = fn(): Generator => yield 1;
                    $c = fn(): Generator => yield from [1, 2];
                    $e = fn(): iterable => yield from withResult();
                    $d = function (): iterable {
                        yield 1;
                        return;
                    };',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'yieldFromReturnedByGenerator' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, int> */
                    function inner(): Generator {
                        yield 1;
                        return 3;
                    }

                    /** @return Generator<int, int, mixed, int> */
                    function outer(): Generator {
                        return yield from inner();
                    }',
            ],
            'generatorReturnInTraitMethodMatchingDeclaredReturnType' => [
                'code' => '<?php
                    trait T {
                        /** @return Generator<int, int, mixed, int> */
                        public function values(): Generator {
                            yield 1;
                            return 42;
                        }

                        public function nothing(): iterable {
                            yield 1;
                            return;
                        }
                    }

                    final class C {
                        use T;
                    }',
            ],
            'generatorReturnInTraitMethodWithTemplatedReturnTypeSpecializedToGenerator' => [
                'code' => '<?php
                    /** @template T of Traversable */
                    trait GenericGenerator {
                        /** @return T */
                        public function gen(): Traversable {
                            yield 1;
                            return 42;
                        }
                    }

                    final class ConcreteGenerator {
                        /** @use GenericGenerator<Generator<int, int, mixed, int>> */
                        use GenericGenerator;
                    }',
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
            'writingAnObjectYielded' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function handYield(bool $b): Generator {
                        $counter = new Counter();
                        yield $counter;
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectAFiberWasSuspendedWith' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     */
                    function handSuspend(bool $b): int {
                        $counter = new Counter();
                        Fiber::suspend($counter);
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectInAnArrayYielded' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function handYield(bool $b): Generator {
                        $counter = new Counter();
                        yield [$counter];
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectInAnArrayAFiberWasSuspendedWith' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     */
                    function handSuspend(bool $b): int {
                        $counter = new Counter();
                        Fiber::suspend([$counter]);
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectWithAnAliasYielded' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function handYield(bool $b): Generator {
                        $counter = new Counter();
                        $alias = $counter;
                        yield $alias;
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectWithAnAliasAFiberWasSuspendedWith' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     */
                    function handSuspend(bool $b): int {
                        $counter = new Counter();
                        $alias = $counter;
                        Fiber::suspend($alias);
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectHeldByAnotherYielded' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function handYield(bool $b): Generator {
                        $counter = new Counter();
                        $counter->next = new Counter();
                        yield $counter;
                        $counter->next->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyFetch',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectHeldByAnotherAFiberWasSuspendedWith' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     */
                    function handSuspend(bool $b): int {
                        $counter = new Counter();
                        $counter->next = new Counter();
                        Fiber::suspend($counter);
                        $counter->next->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyFetch',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectOfAnArrayYielded' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function handYield(bool $b): Generator {
                        $counters = [new Counter()];
                        yield $counters;
                        $counters[0]->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectOfAnArrayAFiberWasSuspendedWith' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     */
                    function handSuspend(bool $b): int {
                        $counters = [new Counter()];
                        Fiber::suspend($counters);
                        $counters[0]->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectInABranchYielded' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function handYield(bool $b): Generator {
                        $counter = new Counter();
                        if ($b) {
                            yield $counter;
                        }
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectInABranchAFiberWasSuspendedWith' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     */
                    function handSuspend(bool $b): int {
                        $counter = new Counter();
                        if ($b) {
                            Fiber::suspend($counter);
                        }
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectInTheLastIterationYielded' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function handYield(bool $b): Generator {
                        $counter = new Counter();
                        foreach ([1, 2] as $i) {
                            $counter->count = $i;
                            yield $counter;
                        }
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectInTheLastIterationAFiberWasSuspendedWith' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     */
                    function handSuspend(bool $b): int {
                        $counter = new Counter();
                        foreach ([1, 2] as $i) {
                            $counter->count = $i;
                            Fiber::suspend($counter);
                        }
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectInALoopYielded' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function handYield(bool $b): Generator {
                        $counter = new Counter();
                        foreach ([1, 2] as $_) {
                            yield $counter;
                        }
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectInALoopAFiberWasSuspendedWith' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     */
                    function handSuspend(bool $b): int {
                        $counter = new Counter();
                        foreach ([1, 2] as $_) {
                            Fiber::suspend($counter);
                        }
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectThatMayBeYielded' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function handYield(bool $b): Generator {
                        $counter = new Counter();
                        yield $b ? $counter : 1;
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectThatMayBeAFiberWasSuspendedWith' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     */
                    function handSuspend(bool $b): int {
                        $counter = new Counter();
                        Fiber::suspend($b ? $counter : 1);
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readingAnObjectYieldedInTheLastIteration' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function handYield(bool $b): Generator {
                        $counter = new Counter();
                        while ($b) {
                            if ($counter->count > 1) {
                                return 1;
                            }
                            yield $counter;
                        }
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyFetch',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readingAnObjectAFiberWasSuspendedWithInTheLastIteration' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     */
                    function handSuspend(bool $b): int {
                        $counter = new Counter();
                        while ($b) {
                            if ($counter->count > 1) {
                                return 1;
                            }
                            Fiber::suspend($counter);
                        }
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyFetch',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectAfterSend' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @param Generator[pure]<int, int, mixed, void> $to
                     */
                    function hand(Generator $to): int {
                        $counter = new Counter();
                        $to->send($counter);
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectAfterThrowIntoGenerator' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @param Generator[pure]<int, int, mixed, void> $to
                     */
                    function hand(Generator $to): int {
                        $counter = new Counter();
                        $to->throw(new CounterException($counter));
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectAfterStart' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @param Fiber[pure] $to
                     */
                    function hand(Fiber $to): int {
                        $counter = new Counter();
                        $to->start(1, $counter);
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectAfterResume' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @param Fiber[pure] $to
                     */
                    function hand(Fiber $to): int {
                        $counter = new Counter();
                        $to->resume($counter);
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectAfterThrowIntoFiber' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @param Fiber[pure] $to
                     */
                    function hand(Fiber $to): int {
                        $counter = new Counter();
                        $to->throw(new CounterException($counter));
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectYieldedFromAnArray' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function hand(): Generator {
                        $counter = new Counter();
                        yield from [$counter];
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectYieldedAsAKey' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     * @return Generator<mixed, mixed, mixed, int>
                     */
                    function hand(): Generator {
                        $counter = new Counter();
                        yield $counter => 1;
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectAFunctionHandedOver' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /** @psalm-pure */
                    function suspend(Counter $counter): int {
                        Fiber::suspend($counter);
                        return 1;
                    }

                    /** @psalm-pure */
                    function relay(Counter $counter): int {
                        return suspend($counter);
                    }

                    /**
                     * @psalm-pure
                     */
                    function hand(): int {
                        $counter = new Counter();
                        relay($counter);
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectASecondCallOfAFunctionHandedOver' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                    }

                    /** @psalm-pure */
                    function suspend(Counter $counter): int {
                        Fiber::suspend($counter);
                        return 1;
                    }

                    /** @psalm-pure */
                    function relay(Counter $counter): int {
                        return suspend($counter);
                    }

                    /** @psalm-pure */
                    function hand(): int {
                        $first = new Counter();
                        relay($first);
                        $second = new Counter();
                        relay($second);
                        $second->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectAFirstClassCallableOfSuspendHandedOver' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                    }

                    /** @psalm-pure */
                    function hand(): int {
                        $counter = new Counter();
                        $suspend = Fiber::suspend(...);
                        $suspend($counter);
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectAFirstClassCallableOfResumeHandedOver' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                    }

                    /**
                     * @psalm-pure
                     * @param Fiber[pure] $fiber
                     */
                    function hand(Fiber $fiber): int {
                        $counter = new Counter();
                        $resume = $fiber->resume(...);
                        $resume($counter);
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectAFirstClassCallableOfAFunctionHandedOver' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                    }

                    /** @psalm-pure */
                    function suspend(Counter $counter): int {
                        Fiber::suspend($counter);
                        return 1;
                    }

                    /** @psalm-pure */
                    function hand(): int {
                        $counter = new Counter();
                        $suspend = suspend(...);
                        $suspend($counter);
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectAClosureHandedOver' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                    }

                    /** @psalm-pure */
                    function hand(): int {
                        $counter = new Counter();
                        $suspend = static function (Counter $counter): void {
                            Fiber::suspend($counter);
                        };
                        $suspend($counter);
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectAClosureCapturedAndHandedOver' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                    }

                    /** @psalm-pure */
                    function hand(): int {
                        $counter = new Counter();
                        $suspend = static function () use ($counter): void {
                            Fiber::suspend($counter);
                        };
                        $suspend();
                        $counter->count = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writingAnObjectThatHandedItselfOver' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    final class Task {
                        public int $uses = 0;

                        /** @psalm-capabilities read-props */
                        public function suspend(): int {
                            Fiber::suspend($this);
                            return 1;
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function hand(): int {
                        $task = new Task();
                        $task->suspend();
                        $task->uses = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callingAMethodThatWritesTheObjectItHandedOver' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    final class Task {
                        public int $uses = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function run(): int {
                            Fiber::suspend($this);
                            $this->uses++;
                            return 1;
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function hand(): int {
                        $task = new Task();
                        $task->run();
                        return 1;
                    }',
                'error_message' => 'method Task::run requires write-props',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'convertingAnObjectWhoseToStringWritesItAfterHandingItOver' => [
                'code' => '<?php
                    final class Task {
                        public int $uses = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function __toString(): string {
                            Fiber::suspend($this);
                            $this->uses++;
                            return "x";
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function hand(): string {
                        return (string) new Task();
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:41 - The context is pure but possibly-mutating method Task::__toString requires write-props',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'mutatingAnObjectWhoseToStringHandedItOver' => [
                'code' => '<?php
                    final class Task {
                        public int $uses = 0;

                        /** @psalm-capabilities read-props */
                        public function __toString(): string {
                            Fiber::suspend($this);
                            return "x";
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function use(): void {
                            $this->uses++;
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function hand(): string {
                        $task = new Task();
                        $name = "$task";
                        $task->use();
                        return $name;
                    }',
                'error_message' => 'method Task::use requires write-props',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callingAgainAMethodThatWritesTheObjectItHandsOverThroughAFunction' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function suspend(object $object): int {
                        Fiber::suspend($object);
                        return 1;
                    }

                    final class Task {
                        public int $uses = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function run(): int {
                            suspend($this);
                            $this->uses++;
                            return 1;
                        }
                    }

                    function warmUp(): int {
                        return (new Task())->run();
                    }

                    /**
                     * @psalm-pure
                     */
                    function hand(): int {
                        $task = new Task();
                        $task->run();
                        return 1;
                    }',
                'error_message' => 'method Task::run requires write-props',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'creatingAnObjectWhoseConstructorHandedItOver' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    final class Task {
                        public int $uses = 0;

                        /** @psalm-pure */
                        public function __construct() {
                            Fiber::suspend($this);
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function hand(): int {
                        $task = new Task();
                        $task->uses = 4;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callingAClosureThatWritesTheStateItHandedOver' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;
                        public ?Counter $next = null;
                    }

                    final class CounterException extends Exception {
                        /** @psalm-pure */
                        public function __construct(public Counter $counter) {}
                    }

                    enum Suit { case Hearts; }

                    /** @psalm-pure */
                    function look(Counter $counter): int { return spl_object_id($counter); }

                    /**
                     * @psalm-pure
                     */
                    function hand(): int {
                        $counter = new Counter();
                        $run = static function () use ($counter): void {
                            Fiber::suspend($counter);
                            $counter->count = 4;
                        };
                        $run();
                        return 1;
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'yieldInsideEchoWithWrongValueType' => [
                'code' => '<?php
                    /** @return Generator<int, string, string, int> */
                    function gen(): Generator {
                        echo yield 1;
                        return 5;
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33 - The declared return type \'Generator<int, string, string, int>\' for gen is incorrect, got \'Generator<int, 1, mixed, 5',
            ],
            'returningTheValueOfAYieldOfAGeneratorWithAVoidSendType' => [
                'code' => '<?php
                    /** @return Generator<int, string, void, string> */
                    function test(): Generator {
                        return yield "value";
                    }',
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The declared return type \'string\' for test is not nullable, but the function returns \'null',
            ],
            'returningTheValueOfAYieldOfAGeneratorWithAVoidSendTypeInATrait' => [
                'code' => '<?php
                    trait T1 {
                        /** @return Generator<int, string, void, string> */
                        public function test(): Generator {
                            return yield "value";
                        }
                    }

                    final class C {
                        use T1;
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:37 - The declared return type \'Generator<int, string, void, string>\' for T1::test is incorrect, got \'Generator<int, \'value\', mixed, null',
            ],
            'yieldFromOfAnOuterGeneratorWithoutASendTypeToAnInnerOneExpectingInt' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x + 1;
                    }

                    /** @return Generator<int, string> */
                    function outer(): Generator {
                        yield from inner();
                    }',
                'error_message' => 'InvalidIterator - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - yield from forwards send() values of type null to Generator<int, string, int, void',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'yieldFromOfAnOuterGeneratorSendingNullToAnInnerOneExpectingInt' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x + 1;
                    }

                    /** @return Generator<int, string, null, void> */
                    function outer(): Generator {
                        yield from inner();
                    }',
                'error_message' => 'InvalidIterator - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - yield from forwards send() values of type null to Generator<int, string, int, void',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'yieldFromOfAnOuterGeneratorSendingStringToAnInnerOneExpectingInt' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x + 1;
                    }

                    /** @return Generator<int, string, string, void> */
                    function outer(): Generator {
                        yield from inner();
                    }',
                'error_message' => 'InvalidIterator - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - yield from forwards send() values of type string to Generator<int, string, int, void',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'yieldFromOfAnOuterIterableSendingNullToAnInnerOneExpectingInt' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x + 1;
                    }

                    /** @return iterable<int, string> */
                    function outer(): iterable {
                        yield from inner();
                    }',
                'error_message' => 'InvalidIterator - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - yield from forwards send() values of type null to Generator<int, string, int, void',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'codeAfterAForeachOverAnEmptyGeneratorIsAnalysed' => [
                'code' => '<?php
                    /** @param Generator<never, never, mixed, null> $g */
                    function f(Generator $g): void {
                        foreach ($g as $_v) {
                            echo 1;
                        }
                        echo strlen([]);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'shouldWarnAboutNoGeneratorReturn' => [
                'code' => '<?php
                    function generator2() : Generator {
                        if (rand(0,1)) {
                            return;
                        }
                        yield 2;
                    }

                    function notagenerator() : Generator {
                        if (rand(0, 1)) {
                            return;
                        }
                        return generator2();
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'expectNonNullableTypeWithNullReturn' => [
                'code' => '<?php
                    function example() : Generator {
                        yield from [2];
                        return null;
                    }

                    function example2() : Generator {
                        if (rand(0, 1)) {
                            return example();
                        }
                        return null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'invalidIterator' => [
                'code' => '<?php
                    function example() : int {
                        return 0;
                    }

                    function example2() : Generator {
                        yield from example();
                    }',
                'error_message' => 'InvalidIterator',
            ],
            'foreachOverAGeneratorWithASendTypeIsInvalid' => [
                'code' => '<?php
                    /** @return Generator<int, string, int, void> */
                    function inner(): Generator {
                        $x = yield "a";
                        echo $x;
                    }

                    foreach (inner() as $value) {
                        echo $value;
                    }',
                'error_message' => 'InvalidIterator',
            ],
            'rawObjectIteration' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        public $foo;
                    }
                    function example() : Generator {
                        $arr = new A;

                        yield from $arr;
                    }',
                'error_message' => 'RawObjectIteration',
            ],
            'possibleRawObjectIteration' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        public $foo;
                    }

                    class B extends A {}

                    function bar(A $a): void {}

                    function gen() : Generator {
                        $arr = [];

                        if (rand(0, 10) > 5) {
                            $arr[] = new A;
                        } else {
                            $arr = new B;
                        }

                        yield from $arr;
                    }',
                'error_message' => 'PossibleRawObjectIteration',
            ],
            'possibleRawObjectIterationFromIsset' => [
                'code' => '<?php
                    function foo(array $a) : Generator {
                        if (isset($a["a"]["b"])) {
                            yield from $a["a"];
                        }
                    }',
                'error_message' => 'PossibleRawObjectIteration',
            ],
            'hiddenGeneratorReturnWithIterable' => [
                'code' => '<?php
                    /** @return iterable<int, string> */
                    function a(): iterable {
                        yield "a";
                        return 1;
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32',
            ],
            'hiddenGeneratorReturnWithIterator' => [
                'code' => '<?php
                    function a(): Iterator {
                        yield "a";
                        return 1;
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
            ],
            'hiddenGeneratorReturnWithTraversable' => [
                'code' => '<?php
                    function a(): Traversable {
                        yield "a";
                        return 1;
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
            ],
            'hiddenGeneratorReturnInClosure' => [
                'code' => '<?php
                    $a = function (): iterable {
                        yield "a";
                        return 1;
                    };',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
            ],
            'hiddenGeneratorReturnWithYieldFrom' => [
                'code' => '<?php
                    function inner(): Generator {
                        yield 1;
                        return 3;
                    }

                    function outer(): iterable {
                        return yield from inner();
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32',
            ],
            'generatorReturnDoesNotMatchDeclaredReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, string> */
                    function a(): Generator {
                        yield 1;
                        return 1;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32',
            ],
            'generatorBareReturnDoesNotMatchNonNullableReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, int> */
                    function a(): Generator {
                        yield 1;
                        return;
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33',
            ],
            'generatorReturnValueDoesNotMatchVoidReturnType' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, void> */
                    function a(): Generator {
                        yield 1;
                        return 1;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32'
                    . ' - No return values are expected',
            ],
            'generatorReturnDoesNotMatchIntersectionWithGeneratorFirst' => [
                'code' => '<?php
                    /** @return Traversable&Generator<int, int, mixed, int> */
                    function a(): Traversable {
                        yield 1;
                        return "not an int";
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32'
                    . ' - The inferred type \'\'not an int\'\' does not match the declared return type \'int\' for a',
            ],
            'generatorReturnDoesNotMatchIntersectionWithGeneratorLast' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, int>&Traversable */
                    function a(): Generator {
                        yield 1;
                        return "not an int";
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32'
                    . ' - The inferred type \'\'not an int\'\' does not match the declared return type \'int\' for a',
            ],
            'hiddenGeneratorReturnOfAnExplicitYield' => [
                'code' => '<?php
                    function a(): iterable {
                        return yield "hello";
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
            ],
            'hiddenGeneratorReturnOfAnExplicitYieldInClosure' => [
                'code' => '<?php
                    $a = function (): iterable {
                        return yield "hello";
                    };',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
            ],
            'hiddenGeneratorReturnInTraitMethod' => [
                'code' => '<?php
                    trait T {
                        public function values(): iterable {
                            yield 1;
                            return 42;
                        }
                    }

                    final class C {
                        use T;
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36',
            ],
            'hiddenGeneratorReturnInTraitMethodWithTemplatedReturnTypeSpecializedToIterator' => [
                'code' => '<?php
                    /** @template T of Traversable */
                    trait GenericGenerator {
                        /** @return T */
                        public function gen(): Traversable {
                            yield 1;
                            return 42;
                        }
                    }

                    final class ConcreteGenerator {
                        /** @use GenericGenerator<Iterator<int, int>> */
                        use GenericGenerator;
                    }',
                'error_message' => 'HiddenGeneratorReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36',
            ],
        ];
    }
}
