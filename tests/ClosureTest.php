<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;
use function array_filter;
use function array_map;
use function str_repeat;

use const DIRECTORY_SEPARATOR;

final class ClosureTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testACapturedByReferenceVariableLeftAsItWasOnAReturnPathStaysMixedAfterTheClosure(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function g(string $style, string $string): string {
                    static $labels = [];

                    $style = preg_replace_callback("/x/", function (array $m) use ($string, &$labels) {
                        if (trim($m[0]) === "a") {
                            if (!isset($labels[$string])) {
                                $labels[$string] = "c" . count($labels);
                            }

                            return $labels[$string];
                        }

                        return $m[0];
                    }, $style);

                    return (string) $style;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        // the closure is analysed again with the type it leaves behind: one report for the mixed `$labels`
        self::assertCount(
            1,
            array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'MixedArgument' && $issue->line_from === 8,
            ),
        );
    }

    public function testRedundantConditionOfAnAnonymousClassIsKeptForEachReceiverTypeWithDiffMethods(): void
    {
        $this->project_analyzer->getCodebase()->diff_methods = true;

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:67');

        $this->addFile(
            self::$src_dir_path . 'somefile.php',
            '<?php
                /** @template T */
                final class Query {
                    /** @param callable(T): object $_cb */
                    public function each(callable $_cb): void {}
                }

                /** @param Query<int>|Query<string> $q */
                function f(Query $q): void {
                    $q->each(fn($_i): object => new class {
                        public function get(int $i): int { return $i ?? 0; }
                    });
                }',
        );

        $this->analyzeFile(self::$src_dir_path . 'somefile.php', new Context());
    }

    public function testAnOffsetOfACapturedByReferenceVariableWrittenByACallIsNotCheckedRedundantly(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @param callable|array $listener
                 */
                function f($listener): Closure {
                    if (is_array($listener) && isset($listener[0]) && $listener[0] instanceof Closure) {
                        return static function () use (&$listener): void {
                            if ($listener[0] instanceof Closure) {
                                $listener[0] = $listener[0]();
                            }
                            $listener(...);
                        };
                    }

                    return static function (): void {};
                }',
        );

        $this->analyzeFile($file_path, new Context());

        // a call may leave anything in the offset: the next one does not start with the closure it was created with
        self::assertCount(
            0,
            array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'RedundantCondition',
            ),
        );
    }

    public function testAFirstClassCallableOfAnUndefinedStaticMethodIsMixedAlsoInALoopOrAFinallyBlock(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class A {}

                function outside(): void {
                    $c = A::undefined(...);
                }

                function inALoop(): void {
                    foreach ([1, 2] as $_) {
                        $c = A::undefined(...);
                    }
                }

                function afterAFinallyBlock(): void {
                    try {
                        echo 1;
                    } finally {
                        $c = A::undefined(...);
                    }
                    $d = $c;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'UndefinedMethod 5',
                'MixedAssignment 5',
                'UndefinedMethod 10',
                'MixedAssignment 10',
                'UndefinedMethod 18',
                'MixedAssignment 18',
                'MixedAssignment 20',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @param list<string> $expected_issue_types
     */
    #[DataProvider('providerUndefinedClosureUse')]
    public function testAnalysisContinuesAfterUndefinedClosureUse(string $code, array $expected_issue_types): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $this->assertSame($expected_issue_types, array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerUndefinedClosureUse(): iterable
    {
        return [
            'undefinedVariable' => [
                '<?php
                    function () use ($missing): void {
                        if (false) {}
                    };

                    if (false) {}',
                ['UndefinedVariable', 'TypeDoesNotContainType', 'TypeDoesNotContainType'],
            ],
            'undefinedVariableByReference' => [
                '<?php
                    function () use (&$missing): void {
                        if (false) {}
                    };

                    if (false) {}',
                ['TypeDoesNotContainType', 'TypeDoesNotContainType'],
            ],
            'possiblyUndefinedVariable' => [
                '<?php
                    if (rand(0, 1)) {
                        $maybe = 1;
                    }

                    function () use ($maybe): void {
                        if (false) {}
                    };

                    if (false) {}',
                ['PossiblyUndefinedVariable', 'TypeDoesNotContainType', 'TypeDoesNotContainType'],
            ],
            'severalUndefinedVariables' => [
                '<?php
                    function () use ($first, $second): void {};',
                ['UndefinedVariable', 'UndefinedVariable'],
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'closureParamIsTypedByAnImportedTypeAliasOfACallable' => [
                'code' => '<?php
                    /** @psalm-type CB = callable(int): void */
                    final class A {
                        /** @param CB $c */
                        public function f(callable $c): void {
                            $c(1);
                        }
                    }

                    /** @psalm-import-type CB from A */
                    final class B {
                        /** @param CB $c */
                        public function f(callable $c): void {
                            $c(1);
                        }

                        /** @param CB $c */
                        public static function g(callable $c): void {
                            $c(1);
                        }
                    }

                    (new B)->f(function ($id): void {
                        $result = $id;
                    });
                    (new B)->f(function ($id): void {
                        echo $id + 1;
                    });',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureParamIsTypedByAnImportedTypeAliasOfACallableInAStaticCall' => [
                'code' => '<?php
                    /** @psalm-type CB = callable(int): void */
                    final class A {
                        /** @param CB $c */
                        public function f(callable $c): void {
                            $c(1);
                        }
                    }

                    /** @psalm-import-type CB from A */
                    final class B {
                        /** @param CB $c */
                        public function f(callable $c): void {
                            $c(1);
                        }

                        /** @param CB $c */
                        public static function g(callable $c): void {
                            $c(1);
                        }
                    }

                    B::g(function ($id): void {
                        echo $id + 1;
                    });',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureWithADeclaredParamTypeIsGivenToAnImportedTypeAliasOfACallable' => [
                'code' => '<?php
                    /** @psalm-type CB = callable(int): void */
                    final class A {
                        /** @param CB $c */
                        public function f(callable $c): void {
                            $c(1);
                        }
                    }

                    /** @psalm-import-type CB from A */
                    final class B {
                        /** @param CB $c */
                        public function f(callable $c): void {
                            $c(1);
                        }

                        /** @param CB $c */
                        public static function g(callable $c): void {
                            $c(1);
                        }
                    }

                    (new B)->f(function (int $id): void {
                        echo $id + 1;
                    });',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nullableClosureParamDefaultWhereTheExpectedCallablePassesNonNull' => [
                'code' => '<?php
                    set_error_handler(static fn(int $t, string $m, ?string $f = null, int $l = 0): bool => false);

                    /** @param callable(string): void $c */
                    function take(callable $c): void {}

                    take(static function (?string $s = null): void {});',
                'assertions' => [],
                'ignored_issues' => ['UnusedClosureParam'],
            ],
            'closureParamDefaultingToNullKeepsNullWhereTheExpectedCallablePassesNonNull' => [
                'code' => '<?php
                    /** @param callable(string): void $c */
                    function take(callable $c): void {}

                    take(static function (?string $s = null): void {
                        echo strlen($s ?? "");
                    });

                    take(static function ($s = null): void {
                        echo strlen($s ?? "");
                    });

                    /** @param list<int> $list */
                    function sum(array $list): void {
                        array_map(static fn(?int $x = null): int => $x ?? 0, $list);
                    }',
            ],
            'closureParamDefaultingToNullStaysMixedWhereTheExpectedCallablePassesMixed' => [
                'code' => '<?php
                    /** @param callable(mixed): void $c */
                    function takeMixed(callable $c): void {}

                    takeMixed(static function ($s = null): void {
                        /** @psalm-check-type-exact $s = mixed */
                        echo $s->foo();
                        echo strlen($s);
                    });',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall', 'MixedArgument'],
            ],
            'closureParamDefaultingToNullStaysMixedInAnArrayMapOverMixed' => [
                'code' => '<?php
                    /** @param list<mixed> $arrayOfMixed */
                    function names(array $arrayOfMixed): void {
                        array_map(static function ($x = null): string {
                            return $x->name;
                        }, $arrayOfMixed);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedPropertyFetch', 'MixedReturnStatement'],
            ],
            'untypedParamOfAClosureInAVariableTakesTheArgumentsOfItsCalls' => [
                'code' => '<?php
                    function closure(): int {
                        $add_one = function ($x) {
                            /** @psalm-check-type-exact $x = 2|3 */
                            return $x + 1;
                        };

                        return $add_one(2) + $add_one(3);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'untypedParamsOfAClosureInAVariableTakeTheDefaultOfAnArgumentLeftOut' => [
                'code' => '<?php
                    function join_all(): string {
                        $join = function ($a, $b = "-") {
                            /** @psalm-check-type-exact $a = "x"|"y" */
                            /** @psalm-check-type-exact $b = "+"|"-" */
                            return $a . $b;
                        };

                        return $join("x") . $join("y", "+");
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'untypedParamOfAnArrowFunctionInAVariableTakesTheArgumentsOfItsCalls' => [
                'code' => '<?php
                    /** @param list<int> $prices */
                    function total(array $prices): int {
                        $double = fn($price) => $price * 2;
                        $total = 0;
                        foreach ($prices as $price) {
                            $total += $double($price);
                        }
                        return $total;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'untypedParamOfAClosureInAVariableInsideAClosure' => [
                'code' => '<?php
                    function outer(): Closure {
                        return function (): string {
                            $greet = function ($name) {
                                return "Hello " . strtoupper($name);
                            };

                            return $greet("a");
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'untypedParamOfAClosureInAVariableInsideAnInferredClosureTakesTheInferredArguments' => [
                'code' => '<?php
                    function run(): void {
                        $outer = function ($x): void {
                            $inner = function ($y): void {
                                /** @psalm-check-type-exact $y = 1 */;
                            };
                            $inner($x);
                        };
                        $outer(1);
                    }',
            ],
            'untypedParamOfAClosureInAClosureWithAByRefCaptureStaysUntyped' => [
                'code' => '<?php
                    function run(): void {
                        $n = 1;
                        $outer = static function () use (&$n): void {
                            $inner = static fn($x) => $x;
                            $inner($n);
                            $n = "s";
                        };
                        $outer();
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType', 'MissingClosureReturnType'],
            ],
            'untypedParamOfAClosureCalledWithAnArgumentHoldingATypeVariableStaysUntyped' => [
                'code' => '<?php
                    final class Maker
                    {
                        /**
                         * @template T
                         * @param T $v
                         * @return ArrayObject<int, T>
                         */
                        public function wrap(mixed $v): ArrayObject {
                            return new ArrayObject([$v]);
                        }
                    }

                    /** @param ArrayObject<int, string> $o */
                    function strings(ArrayObject $o): void {
                        echo count($o);
                    }

                    /** @param ArrayObject<int, int> $o */
                    function ints(ArrayObject $o): void {
                        echo count($o);
                    }

                    function run(Maker $m): void {
                        $first = function ($m): void {
                            ints($m->wrap(1));
                        };
                        $first($m);

                        $b = new ArrayObject();
                        $add = function ($target): void {
                            strings($target);
                        };
                        $add($b);
                        $b->append("x");
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType', 'MixedArgument'],
                'php_version' => '8.0',
            ],
            'closureOnlyReadingAByRefCaptureKeepsTheClausesOnIt' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function created(?Bag $x): void {
                        $has = $x !== null;
                        $reader = function () use (&$x): void {
                            echo $x !== null ? 1 : 0;
                        };
                        if ($has) {
                            echo $x->get();
                        }
                    }

                    function called(?Bag $x): void {
                        $has = $x !== null;
                        $reader = function () use (&$x): void {
                            echo $x !== null ? 1 : 0;
                        };
                        $reader();
                        if ($has) {
                            echo $x->get();
                        }
                    }',
            ],
            'byRefClosureParamReassignedInTheBodyHasItsDeclaredTypeOnEveryCall' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    function f(): int {
                        $count = 0;
                        $c = function (int $x) use (&$count): void {
                            takesInt($x);
                            $x = "done";
                            echo $x;
                            $count++;
                        };
                        $c(1);
                        return $count;
                    }',
            ],
            'byRefClosureCapturedVariableDoesNotGetWhatAPreviousCallLeftInAParam' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    $o = 0;
                    $c = function (int $x) use (&$o): void {
                        takesInt($o);
                        $o = $x;
                        $x = "s";
                    };
                    $c(1);',
                'assertions' => [
                    '$o' => 'int',
                ],
            ],
            'byRefClosureCapturedVariableKeepsWhatAPreviousCallLeftWhereItReturnedInABranch' => [
                'code' => '<?php
                    /**
                     * @return Closure(int): int
                     */
                    function makeDoubler(): Closure
                    {
                        $cached = null;
                        return static function (int $value) use (&$cached): int {
                            if ($value > 0) {
                                if ($cached !== null) {
                                    return $cached($value);
                                }
                                $cached = static fn(int $x): int => $x * 2;
                                return $cached($value);
                            }
                            return 0;
                        };
                    }',
            ],
            'byRefClosureCapturedVariableKeepsWhatAPreviousCallLeftInItsOffsetsAndPropertiesWhereItReturnedInABranch' => [
                'code' => '<?php
                    function cachesInAnOffset(): Closure
                    {
                        $state = [];
                        $state["cached"] = null;
                        return function (int $v) use (&$state): int {
                            if ($state["cached"] !== null) {
                                return $state["cached"];
                            }
                            if ($v > 0) {
                                $state["cached"] = $v;
                                return $v;
                            }
                            return 0;
                        };
                    }

                    function cachesInAProperty(): Closure
                    {
                        $state = new stdClass();
                        $state->cached = null;
                        return function (int $v) use (&$state): int {
                            if ($state->cached !== null) {
                                return 1;
                            }
                            if ($v > 0) {
                                $state->cached = $v;
                                return $v;
                            }
                            return 0;
                        };
                    }',
            ],
            'byRefClosureCapturedVariableKeepsWhatAPreviousCallLeftWhereItReturnedInATryWithFinally' => [
                'code' => '<?php
                    function makeCounter(): Closure
                    {
                        $error = null;
                        return static function (int $value) use (&$error): int {
                            if ($value > 0) {
                                try {
                                    if ($error !== null) {
                                        return strlen($error);
                                    }
                                    $error = "failed";
                                    return 1;
                                } finally {
                                    echo "done";
                                }
                            }
                            return 0;
                        };
                    }',
            ],
            'byRefClosureCapturedVariableKeepsWhatAPreviousCallLeftWhereItThrewWhatACatchMayNotTake' => [
                'code' => '<?php
                    function makeCounter(): Closure
                    {
                        $error = null;
                        return static function (Throwable $e) use (&$error): int {
                            try {
                                if ($error !== null) {
                                    return 1;
                                }
                                $error = "failed";
                                throw $e;
                            } catch (RuntimeException $r) {
                                $error = null;
                            }
                            return 0;
                        };
                    }',
            ],
            'byRefClosureCapturedVariableKeepsWhatAPreviousCallLeftWhereItCalledWhatNeverReturns' => [
                'code' => '<?php
                    /**
                     * @return never
                     */
                    function fail(string $message)
                    {
                        throw new RuntimeException($message);
                    }

                    final class Failer
                    {
                        /**
                         * @return never
                         */
                        public function fail(string $message)
                        {
                            throw new RuntimeException($message);
                        }

                        /**
                         * @return never
                         */
                        public static function failStatically(string $message)
                        {
                            throw new RuntimeException($message);
                        }
                    }

                    function callsAFunction(): Closure
                    {
                        $error = null;
                        return static function (int $value) use (&$error): int {
                            if ($value > 0) {
                                if ($error !== null) {
                                    return strlen($error);
                                }
                                $error = "failed";
                                fail($error);
                            }
                            return 0;
                        };
                    }

                    function callsAMethod(Failer $failer): Closure
                    {
                        $error = null;
                        return static function (int $value) use (&$error, $failer): int {
                            if ($value > 0) {
                                if ($error !== null) {
                                    return strlen($error);
                                }
                                $error = "failed";
                                $failer->fail($error);
                            }
                            return 0;
                        };
                    }

                    function callsAStaticMethod(): Closure
                    {
                        $error = null;
                        return static function (int $value) use (&$error): int {
                            if ($value > 0) {
                                if ($error !== null) {
                                    return strlen($error);
                                }
                                $error = "failed";
                                Failer::failStatically($error);
                            }
                            return 0;
                        };
                    }',
            ],
            'byRefClosureCapturedVariableKeepsWhatAPreviousCallLeftWhereItCalledWhatNeverReturnsInATryWithFinally' => [
                'code' => '<?php
                    /**
                     * @return never
                     */
                    function fail(string $message)
                    {
                        throw new RuntimeException($message);
                    }

                    function makeCounter(): Closure
                    {
                        $error = null;
                        return static function (int $value) use (&$error): int {
                            try {
                                if ($value > 0) {
                                    if ($error !== null) {
                                        return strlen($error);
                                    }
                                    $error = "failed";
                                    fail($error);
                                }
                            } finally {
                                echo "done";
                            }
                            return 0;
                        };
                    }',
            ],
            'byRefClosureCapturedVariableKeepsWhatAPreviousCallLeftWhereItThrewInABranch' => [
                'code' => '<?php
                    function makeCounter(): Closure
                    {
                        $error = null;
                        return static function (int $value) use (&$error): int {
                            if ($value > 0) {
                                if ($error !== null) {
                                    return strlen($error);
                                }
                                $error = "failed";
                                throw new RuntimeException($error);
                            }
                            return 0;
                        };
                    }',
            ],
            'byRefClosureCapturedVariableHoldsWhatTheClosureLeftWhereItThrewInABranch' => [
                'code' => '<?php
                    $error = null;
                    $c = static function (int $value) use (&$error): int {
                        if ($value > 0) {
                            $error = "failed";
                            throw new RuntimeException($error);
                        }
                        return 0;
                    };
                    try {
                        $c(1);
                    } catch (RuntimeException $e) {
                    }',
                'assertions' => [
                    '$error===' => "'failed'|null",
                ],
            ],
            'byRefClosureCapturedVariableHoldsWhatAFinallyLeftWhereTheClosureLeftThroughIt' => [
                'code' => '<?php
                    $thrown = null;
                    $returned = null;
                    $rethrown = null;
                    $c = static function (int $value) use (&$thrown, &$returned, &$rethrown): int {
                        if ($value === 1) {
                            try {
                                $thrown = "transient";
                                throw new RuntimeException();
                            } finally {
                                $thrown = null;
                            }
                        }
                        if ($value === 2) {
                            try {
                                $returned = "transient";
                                return 1;
                            } finally {
                                $returned = null;
                            }
                        }
                        try {
                            if ($value === 3) {
                                throw new LogicException();
                            }
                        } catch (LogicException $e) {
                            $rethrown = "transient";
                            throw $e;
                        } finally {
                            $rethrown = null;
                        }
                        return 0;
                    };
                    try {
                        $c(1);
                    } catch (Exception $e) {
                    }',
                'assertions' => [
                    '$thrown===' => 'null',
                    '$returned===' => 'null',
                    '$rethrown===' => 'null',
                ],
            ],
            'closureParamTypedForOneCallableOfAUnionKeepsItsTypeForEveryReceiver' => [
                'code' => '<?php
                    interface Item {}
                    interface TaggedItem extends Item {
                        public function tag(string $t): void;
                    }
                    interface Cache {
                        /** @param (callable(Item):mixed)|(callable(TaggedItem):mixed) $callback */
                        public function fetch(callable $callback): mixed;
                    }
                    interface TaggedCache {
                        /** @param callable(TaggedItem):mixed $callback */
                        public function fetch(callable $callback): mixed;
                    }

                    function useCache(Cache|TaggedCache $cache): void {
                        $cache->fetch(function (TaggedItem $item): int {
                            $item->tag("t");
                            return 1;
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureParamTypedByOneReceiverOfAnEarlierLoopPassIsNotTypedForAnother' => [
                'code' => '<?php
                    final class A {
                        /** @param Closure(int): void $c */
                        public function run(Closure $c): void {}
                    }

                    final class B {
                        public function run(Closure $c): void {}
                    }

                    function f(bool $flag): void {
                        $x = new A();
                        while ($flag) {
                            $x->run(function ($q): void {
                                if (is_string($q)) {
                                    echo $q;
                                }
                            });
                            $x = new B();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.0',
            ],
            'closureInAnArrayTypedByOneReceiverOfAnEarlierLoopPassIsNotTypedForAnother' => [
                'code' => '<?php
                    final class A {
                        /** @param array<string, Closure(int): void> $c */
                        public function run(array $c): void {}
                    }

                    final class B {
                        /** @param array<string, Closure> $c */
                        public function run(array $c): void {}
                    }

                    function f(bool $flag): void {
                        $x = new A();
                        while ($flag) {
                            $x->run(["k" => function ($q): void {
                                if (is_string($q)) {
                                    echo $q;
                                }
                            }]);
                            $x = new B();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.0',
            ],
            'closureInAnArrayTypedByOneReceiverIsNotTypedForAnother' => [
                'code' => '<?php
                    final class A {
                        /** @param array<string, Closure(int): void> $c */
                        public function run(array $c): void {}
                    }

                    final class B {
                        /** @param array<string, Closure> $c */
                        public function run(array $c): void {}
                    }

                    function f(A|B $x): void {
                        $x->run(["k" => function ($q): void {
                            if (is_string($q)) {
                                echo $q;
                            }
                        }]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.0',
            ],
            'closureInANestedArrayTypedByOneReceiverIsNotTypedForAnother' => [
                'code' => '<?php
                    final class A {
                        /** @param array<string, list<Closure(int): void>> $c */
                        public function run(array $c): void {}
                    }

                    final class B {
                        /** @param array<string, list<Closure>> $c */
                        public function run(array $c): void {}
                    }

                    function f(A|B $x): void {
                        $x->run(["k" => [function ($q): void {
                            if (is_string($q)) {
                                echo $q;
                            }
                        }]]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.0',
            ],
            'closureInAnArrayTypedByOneClassOfAStaticCallIsNotTypedForAnother' => [
                'code' => '<?php
                    final class A {
                        /** @param array<string, Closure(int): void> $c */
                        public static function run(array $c): void {}
                    }

                    final class B {
                        /** @param array<string, Closure> $c */
                        public static function run(array $c): void {}
                    }

                    /** @param class-string<A>|class-string<B> $x */
                    function f(string $x): void {
                        $x::run(["k" => function ($q): void {
                            if (is_string($q)) {
                                echo $q;
                            }
                        }]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.0',
            ],
            'closureInAnArrayTypedByOneCalleeIsNotTypedForAnother' => [
                'code' => '<?php
                    /** @param Closure(array<string, Closure>): void|Closure(array<string, Closure(int): void>): void $f */
                    function f(Closure $f): void {
                        $f(["k" => function ($q): void {
                            if (is_string($q)) {
                                echo $q;
                            }
                        }]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.0',
            ],
            'arrowFunctionInAnArrayGivenToAUnionIsRedundantOnlyIfItIsForEachReceiver' => [
                'code' => '<?php
                    final class A {
                        /** @param array<string, Closure(int): int> $c */
                        public function run(array $c): void {}
                    }

                    final class B {
                        /** @param array<string, Closure(int|null): int> $c */
                        public function run(array $c): void {}
                    }

                    function f(A|B $x): void {
                        $x->run(["k" => fn(?int $i): int => $i ?? 0]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAUnionOfGenericObjectsIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /**
                         * @template R
                         * @param callable(T): R $cb
                         * @return list<R>
                         */
                        public function map(callable $cb): array { return array_map($cb, $this->items); }
                    }

                    /**
                     * @param Query<int>|Query<int|null> $q
                     * @return list<int>
                     */
                    function f(Query $q): array {
                        return $q->map(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAUnionOfGenericObjectsMayBeRedundantForOneAndContradictoryForTheOther' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /**
                         * @template R
                         * @param callable(T): R $cb
                         * @return list<R>
                         */
                        public function map(callable $cb): array { return array_map($cb, $this->items); }
                    }

                    /**
                     * @param Query<int>|Query<null> $q
                     * @return list<bool>
                     */
                    function f(Query $q): array {
                        return $q->map(fn(?int $i): bool => $i === null);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'castInAClosureGivenToAUnionOfGenericObjectsIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /**
                         * @template R
                         * @param callable(T): R $cb
                         * @return list<R>
                         */
                        public function map(callable $cb): array { return array_map($cb, $this->items); }
                    }

                    /**
                     * @param Query<string>|Query<int> $q
                     * @return list<string>
                     */
                    function f(Query $q): array {
                        return $q->map(fn(string|int $s): string => (string) $s);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'functionCallInAClosureGivenToAUnionOfGenericObjectsIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /**
                         * @template R
                         * @param callable(T): R $cb
                         * @return list<R>
                         */
                        public function map(callable $cb): array { return array_map($cb, $this->items); }
                    }

                    /**
                     * @param Query<string> $q
                     * @return list<string>
                     */
                    function f(Query $q, string $s): array {
                        if (strlen($s) > 3) {
                            $q = new Query([strtolower($s)]);
                        }
                        return $q->map(fn(string $s): string => strtolower($s));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueNarrowedToNeverInAClosureGivenToAUnionOfGenericObjectsIsForOneOfThem' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /**
                         * @template R
                         * @param callable(T): R $cb
                         * @return list<R>
                         */
                        public function map(callable $cb): array { return array_map($cb, $this->items); }
                    }

                    /**
                     * @param Query<int>|Query<int|null> $q
                     * @return list<string>
                     */
                    function f(Query $q): array {
                        return $q->map(function (?int $i): string {
                            if ($i === null) {
                                return var_export($i, true);
                            }
                            return (string) $i;
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureNestedInAClosureGivenToAUnionOfGenericObjectsIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /**
                         * @template R
                         * @param callable(T): R $cb
                         * @return list<R>
                         */
                        public function map(callable $cb): array { return array_map($cb, $this->items); }
                    }

                    /**
                     * @param Query<int>|Query<int|null> $q
                     * @return list<list<int>>
                     */
                    function f(Query $q): array {
                        return $q->map(fn(?int $i): array => $q->map(fn(?int $j): int => $j ?? $i ?? 0));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToATemplateBoundedByAUnionIsRedundantOnlyIfItIsForEachOfItsBounds' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /**
                         * @template R
                         * @param callable(T): R $cb
                         * @return list<R>
                         */
                        public function map(callable $cb): array { return array_map($cb, $this->items); }
                    }

                    /**
                     * @template TQuery of Query<int>|Query<int|null>
                     * @template TSame of TQuery
                     * @param TQuery $q
                     * @param TSame $same
                     * @return list<int>
                     */
                    function f(Query $q, Query $same): array {
                        $same->map(fn(?int $i): int => $i ?? 0);
                        return $q->map(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'loopConditionInAClosureGivenToAUnionOfGenericObjectsIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /** @param callable(T): int $cb */
                        public function sum(callable $cb): int { return array_sum(array_map($cb, $this->items)); }
                    }

                    /** @param Query<int>|Query<int|null> $q */
                    function first(Query $q): int {
                        return $q->sum(function (?int $i): int {
                            $n = 0;
                            while ($i !== null && $n < 3) {
                                $n++;
                            }
                            return $n;
                        });
                    }

                    /** @param Query<int|null>|Query<int> $q */
                    function second(Query $q): int {
                        return $q->sum(function (?int $i): int {
                            $n = 0;
                            while ($i !== null && $n < 3) {
                                $n++;
                            }
                            return $n;
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'doConditionInAClosureGivenToAUnionOfGenericObjectsIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /** @param callable(T): int $cb */
                        public function sum(callable $cb): int { return array_sum(array_map($cb, $this->items)); }
                    }

                    /** @param Query<int>|Query<int|null> $q */
                    function first(Query $q): int {
                        return $q->sum(function (?int $i): int {
                            $n = 0;
                            do {
                                $n++;
                            } while ($i !== null && $n < 3);
                            return $n;
                        });
                    }

                    /** @param Query<int|null>|Query<int> $q */
                    function second(Query $q): int {
                        return $q->sum(function (?int $i): int {
                            $n = 0;
                            do {
                                $n++;
                            } while ($i !== null && $n < 3);
                            return $n;
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'suppressedReadOfAnEmptyArrayInAClosureGivenToAUnionOfGenericObjectsIsMixed' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /** @param callable(T): int $cb */
                        public function sum(callable $cb): int { return array_sum(array_map($cb, $this->items)); }
                    }

                    /** @param Query<int>|Query<string> $q */
                    function f(Query $q): int {
                        return $q->sum(function (int|string $_i): int {
                            $items = [];
                            /** @psalm-suppress EmptyArrayAccess, MixedAssignment */
                            $item = $items["a"];
                            return $item === 1 ? 1 : 2;
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAUnionOfClosuresIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    /** @param (Closure(callable(?int): int): int)|(Closure(callable(int): int): int) $f */
                    function f(Closure $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAUnionOfThreeCallablesIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    /**
                     * @param (callable(callable(?int): int): int)|(callable(callable(int): int): int)|(callable(callable(int): int): string) $f
                     */
                    function f(callable $f): int|string {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAUnionOfInvokableObjectsIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }
                    final class B {
                        /** @param callable(?int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(null); }
                    }

                    function f(A|B $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToATemplateBoundedByAUnionOfInvokableObjectsIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }
                    final class B {
                        /** @param callable(?int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(null); }
                    }

                    /**
                     * @template T of A|B
                     * @param T $f
                     */
                    function f(object $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAUnionOfCallableObjectsIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    /** @param (callable-object(callable(?int): int): int)|(callable-object(callable(int): int): int) $f */
                    function f(object $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAClosureOrAnInvokableObjectIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    final class B {
                        /** @param callable(?int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(null); }
                    }

                    /** @param (Closure(callable(int): int): int)|B $f */
                    function f(Closure|B $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAFunctionOrAnInvokableObjectIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    final class B {
                        /** @param callable(?int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(null); }
                    }

                    /** @param callable(int): int $cb */
                    function g(callable $cb): int { return $cb(1); }

                    /** @param "g"|B $f */
                    function f(string|B $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAFunctionOrAClosureIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    /** @param callable(int): int $cb */
                    function g(callable $cb): int { return $cb(1); }

                    /** @param "g"|(Closure(callable(?int): int): int) $f */
                    function f(string|Closure $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToOneOfThreeFunctionsIsRedundantOnlyIfItIsForEachOfThemWhenTheFirstReturnsMixed' => [
                'code' => '<?php
                    /** @param callable(int): int $cb */
                    function g(callable $cb): mixed { return $cb(1); }
                    /** @param callable(?int): int $cb */
                    function h(callable $cb): int { return $cb(null); }
                    /** @param callable(int): int $cb */
                    function i(callable $cb): int { return $cb(1); }

                    /** @param "g"|"h"|"i" $f */
                    function f(string $f): mixed {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToOneOfTwoFunctionsIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    /** @param callable(?int): int $cb */
                    function g(callable $cb): int { return $cb(null); }
                    /** @param callable(int): int $cb */
                    function h(callable $cb): int { return $cb(1); }

                    /** @param "g"|"h" $f */
                    function f(string $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAnInvokableObjectOrOneOfTwoFunctionsIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    /** @param callable(?int): int $cb */
                    function g(callable $cb): int { return $cb(null); }
                    /** @param callable(int): int $cb */
                    function h(callable $cb): int { return $cb(1); }

                    /** @param A|"g"|"h" $f */
                    function f(A|string $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAnInvokableObjectOrACallableArrayIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }
                    final class B {
                        /** @param callable(?int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(null); }
                    }

                    /** @param A|array{B, "__invoke"} $f */
                    function f(A|array $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAnInvokableObjectOrAStaticMethodNameIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    final class C {
                        /** @param callable(?int): int $cb */
                        public static function run(callable $cb): int { return $cb(null); }
                    }

                    /** @param A|"C::run" $f */
                    function f(A|string $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAnInvokableObjectOrACallableIsNotRedundant' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    function f(A|callable $f): void {
                        $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAnInvokableObjectOrAClosureOfUnknownParamsIsNotRedundant' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    function f(A|Closure $f): void {
                        $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAnInvokableObjectOrACallableStringIsNotRedundant' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    /** @param A|callable-string $f */
                    function f(A|string $f): void {
                        $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAnInvokableObjectOrACallableObjectIsNotRedundant' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    /** @param A|callable-object $f */
                    function f(object $f): void {
                        $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAnInvokableObjectOrACallableArrayOfUnknownMethodIsNotRedundant' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    /** @param A|array{object, string} $f */
                    function f(A|array $f): void {
                        $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToACallableArrayOrACallableIsNotRedundant' => [
                'code' => '<?php
                    final class B {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    /** @param array{B, "__invoke"}|callable $f */
                    function f(array|callable $f): void {
                        $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAnInvokableObjectOrATemplateBoundedByACallableObjectIsNotRedundant' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    /**
                     * @template T of callable-object
                     * @param A|T $f
                     */
                    function f(object $f): void {
                        $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAnInvokableObjectOrAnUnboundedTemplateIsNotRedundant' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    /**
                     * @template T
                     * @param A|T $f
                     */
                    function f(mixed $f): void {
                        /** @psalm-suppress MixedFunctionCall */
                        $f(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToCallUserFuncOfAUnionOfClosuresIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    /** @param (Closure(callable(?int): int): int)|(Closure(callable(int): int): int) $f */
                    function f(Closure $f): int {
                        return call_user_func($f, fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'argumentNextToAClosureGivenToAUnionOfClosuresIsEvaluatedOnce' => [
                'code' => '<?php
                    /** @var (Closure(callable(?int): int, int): int)|(Closure(callable(int): int, int): int) $f */
                    $f = fn(callable $_cb, int $_i): int => 1;
                    $i = 1;
                    $f(fn(?int $j): int => $j ?? 0, $i++);',
                'assertions' => ['$i===' => '2'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'argumentNextToAClosureGivenToAUnionOfInvokableObjectsIsEvaluatedOnce' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb, int $_i): int { return $cb(1); }
                    }
                    final class B {
                        /** @param callable(?int): int $cb */
                        public function __invoke(callable $cb, int $_i): int { return $cb(null); }
                    }

                    $f = rand(0, 1) ? new A() : new B();
                    $i = 1;
                    $f(fn(?int $j): int => $j ?? 0, $i++);',
                'assertions' => ['$i===' => '2'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'argumentNextToAClosureGivenToAClosureOrAnInvokableObjectIsEvaluatedOnce' => [
                'code' => '<?php
                    final class B {
                        /** @param callable(?int): int $cb */
                        public function __invoke(callable $cb, int $_i): int { return $cb(null); }
                    }

                    /** @var (Closure(callable(int): int, int): int)|B $f */
                    $f = new B();
                    $i = 1;
                    $f(fn(?int $j): int => $j ?? 0, $i++);',
                'assertions' => ['$i===' => '2'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variablePassedByReferenceToAUnionOfInvokableObjectsHoldsWhatAnyOfThemLeaves' => [
                'code' => '<?php
                    final class A {
                        /** @param-out int $x */
                        public function __invoke(mixed &$x): void { $x = 1; }
                    }
                    final class B {
                        /** @param-out string $x */
                        public function __invoke(mixed &$x): void { $x = "a"; }
                    }

                    $f = rand(0, 1) ? new A() : new B();
                    $x = null;
                    $f($x);',
                'assertions' => ['$x===' => 'int|string'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableGivenToAClosureOrPassedByReferenceToAnInvokableObjectHoldsWhatAnyOfThemLeaves' => [
                'code' => '<?php
                    final class B {
                        /** @param-out string $x */
                        public function __invoke(mixed &$x): void { $x = "a"; }
                    }

                    /** @var (Closure(int): void)|B $f */
                    $f = new B();
                    $x = 2;
                    $f($x);',
                'assertions' => ['$x===' => '2|string'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callOnATemplateBoundedByAUnionAssertsWhatEachOfItsBoundsAsserts' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert !null $value */
                        public function check(?int $value): void {
                            if ($value === null) {
                                throw new Exception();
                            }
                        }
                    }
                    final class B {
                        /** @psalm-assert !null $value */
                        public function check(?int $value): void {
                            if ($value === null) {
                                throw new Exception();
                            }
                        }
                    }

                    /**
                     * @template T of A|B
                     * @param T $checker
                     */
                    function f(object $checker, ?int $value): int {
                        $checker->check($value);
                        return $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAStaticMethodOfSeveralClassesIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    final class Ints {
                        /** @param callable(int): int $cb */
                        public static function map(callable $cb): int { return $cb(1); }
                    }
                    final class NullableInts {
                        /** @param callable(?int): int $cb */
                        public static function map(callable $cb): int { return $cb(null); }
                    }

                    /** @param class-string<Ints>|class-string<NullableInts> $class */
                    function f(string $class): int {
                        return $class::map(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAStaticMethodOfATemplateBoundedByAUnionIsRedundantOnlyIfItIsForEachOfTheBounds' => [
                'code' => '<?php
                    final class Ints {
                        /** @param callable(int): int $cb */
                        public static function map(callable $cb): int { return $cb(1); }
                        public static function onlyHere(): int { return 1; }
                    }
                    final class NullableInts {
                        /** @param callable(?int): int $cb */
                        public static function map(callable $cb): int { return $cb(null); }
                    }

                    /**
                     * @template T of Ints|NullableInts
                     * @param T $object
                     */
                    function f(object $object): int {
                        return $object::map(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticFactoryOfAClassStringOfATemplateBoundedByAUnionReturnsTheTemplate' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    abstract class Base {
                        public static function create(): static {
                            return new static();
                        }
                    }
                    final class A extends Base {}
                    final class B extends Base {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $class
                     * @return T
                     */
                    function make(string $class): Base {
                        return $class::create();
                    }',
            ],
            'classStringOfATemplateBoundedByAUnionNarrowedToOneOfTheBoundsCanBeAnUnnarrowedOne' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /**
                     * @template T of A|B
                     * @template U of A|B
                     * @param class-string<T> $c
                     * @param class-string<T> $d
                     * @param class-string<U> $e
                     */
                    function f(string $c, string $d, string $e): int {
                        if (is_a($c, B::class, true)) {
                            if ($c === $d) {
                                return 1;
                            }

                            if ($c === $e) {
                                return 2;
                            }
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringOfATemplateBoundedByAUnionNarrowedToItsSecondBoundIsReturnedAsOneOfTheTemplate' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     * @return class-string<T>
                     */
                    function f(string $c): string {
                        if (is_a($c, B::class, true)) {
                            return $c;
                        }
                        return $c;
                    }',
            ],
            'classStringOfATemplateBoundedByAUnionNarrowedToItsSecondBoundIsAssignedAndPassedAsOneOfTheTemplate' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @template T of A|B */
                    final class Holder {
                        /** @param class-string<T> $c */
                        public function __construct(public string $c) {}

                        /** @param class-string<T> $c */
                        public function set(string $c): void {
                            if (is_a($c, B::class, true)) {
                                $this->c = $c;
                                $this->take($c);
                            }
                        }

                        /** @param class-string<T> $c */
                        private function take(string $c): void {
                            $this->c = $c;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringOfATemplateBoundedByAUnionNarrowedToItsSecondBoundIsOneOfTheTemplateThroughAGenericFunction' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /**
                     * @template V
                     * @param class-string<V> $c
                     * @return class-string<V>
                     */
                    function id(string $c): string {
                        return $c;
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     * @return class-string<T>
                     */
                    function f(string $c): string {
                        if (is_a($c, B::class, true)) {
                            return id($c);
                        }
                        return $c;
                    }',
            ],
            'staticMethodOfAClassStringOfATemplateBoundedByAUnionNarrowedToAChildClass' => [
                'code' => '<?php
                    class A {
                        public static function a(): void {}
                    }
                    final class B {
                        public static function b(): void {}
                    }
                    final class ChildOfA extends A {
                        public static function onlyOnChild(): void {}
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function f(string $c): void {
                        if (is_a($c, ChildOfA::class, true)) {
                            $c::onlyOnChild();
                        }
                    }',
            ],
            'staticMethodOfAClassStringOfATemplateBoundedByAUnionNarrowedToAnotherOfTheBounds' => [
                'code' => '<?php
                    class A {
                        public static function a(): void {}
                    }
                    class B {
                        public static function b(): void {}
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function f(string $c): void {
                        if (is_a($c, B::class, true)) {
                            $c::b();
                        }
                    }',
            ],
            'staticMethodOfAClassStringOfATemplateBoundedByAUnionNarrowedToTheFirstOfTheBounds' => [
                'code' => '<?php
                    class A {
                        public static function a(): void {}
                    }
                    class B {
                        public static function b(): void {}
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function f(string $c): void {
                        if (is_a($c, A::class, true)) {
                            $c::a();
                        }
                    }',
            ],
            'staticMethodOfAClassStringOfATemplateBoundedByAUnionNarrowedToAParentOfOneBound' => [
                'code' => '<?php
                    class A {
                        public static function a(): void {}
                    }
                    class P {}
                    class B extends P {
                        public static function b(): void {}
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function f(string $c): void {
                        if (is_a($c, P::class, true)) {
                            $c::b();
                        }
                    }',
            ],
            'staticMethodOfEachBoundOfAClassStringOfATemplateBoundedByAUnionNarrowedToAnInterface' => [
                'code' => '<?php
                    class A {
                        public static function foo(): int { return 1; }
                    }
                    class B {
                        public static function foo(): int { return 2; }
                    }
                    interface HasI {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function f(string $c): int {
                        if (is_a($c, HasI::class, true)) {
                            return $c::foo();
                        }

                        return 0;
                    }',
            ],
            'objectOfAClassStringOfATemplateBoundedByAUnionNarrowedToAnInterface' => [
                'code' => '<?php
                    class A {
                        final public function __construct() {}
                        public function name(): string { return "a"; }
                    }
                    class B {
                        final public function __construct() {}
                        public function name(): string { return "b"; }
                    }
                    interface HasI {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function f(string $c): string {
                        if (is_a($c, HasI::class, true)) {
                            return (new $c())->name();
                        }

                        return "";
                    }',
            ],
            'staticMethodOfTheBoundOfAClassStringOfATemplateNarrowedInBranches' => [
                'code' => '<?php
                    abstract class Base {
                        public static function base(): void {}
                    }
                    final class First extends Base {}
                    final class Second extends Base {}

                    /**
                     * @template T of Base
                     * @param class-string<T> $c
                     */
                    function f(string $c, bool $flag): void {
                        if ($flag) {
                            if (!is_a($c, First::class, true)) {
                                return;
                            }
                        } else {
                            if (!is_a($c, Second::class, true)) {
                                return;
                            }
                        }

                        $c::base();
                    }',
            ],
            'staticMethodOfAClassStringOfATemplateBoundedByAUnionNarrowedInOneBranchOnly' => [
                'code' => '<?php
                    class A {
                        public static function name(): string { return "a"; }
                    }
                    class B {
                        public static function name(): string { return "b"; }
                    }
                    final class ChildOfA extends A {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function f(string $c, bool $flag): string {
                        if ($flag && !is_a($c, ChildOfA::class, true)) {
                            return "";
                        }

                        return $c::name();
                    }',
            ],
            'closureGivenToAStaticMethodOfAClassStringOfATemplateBoundedByAUnionIsRedundantOnlyIfItIsForEachOfTheBounds' => [
                'code' => '<?php
                    final class Ints {
                        /** @param callable(int): int $cb */
                        public static function map(callable $cb): int { return $cb(1); }
                        public static function onlyHere(): int { return 1; }
                    }
                    final class NullableInts {
                        /** @param callable(?int): int $cb */
                        public static function map(callable $cb): int { return $cb(null); }
                    }

                    /**
                     * @template T of Ints|NullableInts
                     * @param class-string<T> $class
                     */
                    function f(string $class): int {
                        return $class::map(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfATemplateBoundedByClassStringsReturnsWhatEachReturns' => [
                'code' => '<?php
                    final class Ints {
                        public static function get(int $i): int { return $i; }
                    }
                    final class Strings {
                        public static function get(int $i): string { return (string) $i; }
                        public static function onlyHere(): int { return 1; }
                    }

                    /**
                     * @template T of class-string<Ints>
                     * @template U of class-string<Ints>|class-string<Strings>
                     * @template V of Ints::class|Strings::class
                     * @param T $one
                     * @param U $two
                     * @param V $literal
                     */
                    function f(string $one, string $two, string $literal): void {
                        $a = $one::get(1);
                        /** @psalm-check-type-exact $a = int */
                        $b = $two::get(1);
                        /** @psalm-check-type-exact $b = int|string */
                        $c = $literal::get(1);
                        /** @psalm-check-type-exact $c = int|string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfATemplateOfStringsNarrowedToAClass' => [
                'code' => '<?php
                    class A {
                        public static function get(int $i): int { return $i; }
                    }
                    class SubA extends A {
                        public static function onlyHere(): int { return 1; }
                    }

                    /**
                     * @template T of string
                     * @param T $class
                     */
                    function string(string $class): int {
                        return is_a($class, SubA::class, true) ? $class::onlyHere() : 0;
                    }

                    /**
                     * @template T of string
                     * @param T $class
                     */
                    function subclass(string $class): int {
                        return is_subclass_of($class, SubA::class) ? $class::onlyHere() : 0;
                    }

                    /**
                     * @template T of class-string
                     * @param T $class
                     */
                    function anyClass(string $class): int {
                        return is_a($class, SubA::class, true) ? $class::onlyHere() : 0;
                    }

                    /**
                     * @template T of class-string<A>
                     * @param T $class
                     */
                    function aClass(string $class): int {
                        return is_a($class, SubA::class, true) ? $class::onlyHere() : 0;
                    }

                    /**
                     * @template T of class-string<A>
                     * @param T $class
                     */
                    function aSubclass(string $class): int {
                        return is_subclass_of($class, SubA::class) ? $class::onlyHere() : 0;
                    }

                    /**
                     * @template T of class-string<A>|string
                     * @param T $class
                     */
                    function eitherOne(string $class): int {
                        return is_a($class, SubA::class, true) ? $class::onlyHere() : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfATemplateOfStringsNarrowedToTheClassOfATemplate' => [
                'code' => '<?php
                    class A {
                        public static function get(int $i): int { return $i; }
                    }

                    /**
                     * @template T of string
                     * @template O of A
                     * @param T $class
                     * @param class-string<O> $parent
                     */
                    function f(string $class, string $parent): int {
                        return is_a($class, $parent, true) ? $class::get(1) : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOfStringsNextToWhatMayBeAnObjectCheckedWithIsA' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @template T of string
                     * @template U
                     * @param T|U $value
                     */
                    function besideAnything(mixed $value): string {
                        if (is_a($value, A::class, true)) {
                            return is_object($value) ? "object" : "string";
                        }

                        return "";
                    }

                    /**
                     * @template T of string
                     * @param T|iterable<int> $value
                     */
                    function orIterable(string|iterable $value): string {
                        if (is_a($value, A::class, true)) {
                            return is_object($value) ? "object" : "string";
                        }

                        return "";
                    }

                    /**
                     * @template T of string|iterable<int>
                     * @param T $value
                     */
                    function boundedByIterable(string|iterable $value): string {
                        if (is_a($value, A::class, true)) {
                            return is_object($value) ? "object" : "string";
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticOfAStaticMethodOfATemplateBoundedByATemplateIsTheTemplate' => [
                'code' => '<?php
                    class A {
                        final public function __construct() {}
                        public static function make(): static { return new static(); }
                    }
                    class B {
                        final public function __construct() {}
                        public static function make(): static { return new static(); }
                    }

                    /**
                     * @template T of A
                     * @template U of T
                     * @param T $first
                     * @param U $second
                     * @return U
                     */
                    function one(A $first, A $second): A {
                        $first::make();
                        return $second::make();
                    }

                    /**
                     * @template T of A|B
                     * @template U of T
                     * @param T $first
                     * @param U $second
                     * @return U
                     */
                    function several(A|B $first, A|B $second): A|B {
                        $first::make();
                        return $second::make();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToOneOfSeveralMethodsIsRedundantOnlyIfItIsForEachOfThem' => [
                'code' => '<?php
                    final class Ints {
                        /** @param callable(int): int $cb */
                        public function map(callable $cb): int { return $cb(1); }
                        /** @param callable(?int): int $cb */
                        public function mapNullable(callable $cb): int { return $cb(null); }
                    }

                    function f(Ints $ints, bool $nullable): int {
                        $method = $nullable ? "mapNullable" : "map";
                        return $ints->$method(fn(?int $i): int => $i ?? 0);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unionOfClosuresDifferingAfterTheAbbreviationOfALongLiteralKeepsBoth' => [
                'code' => '<?php
                    /** @param (Closure(): \'' . str_repeat('a', 80) . '1\')|(Closure(): \'' . str_repeat('a', 80) . '2\') $f */
                    function call(Closure $f): bool {
                        return $f() === \'' . str_repeat('a', 80) . '2\';
                    }',
            ],
            'templateInferredFromAUnionOfClosuresDifferingAfterTheAbbreviationOfALongLiteralKeepsBoth' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param Closure(): T $c
                     * @return T
                     */
                    function viaClosure(Closure $c) {
                        return $c();
                    }

                    /**
                     * @template T
                     * @param callable(): T $c
                     * @return T
                     */
                    function viaCallable(callable $c) {
                        return $c();
                    }

                    /** @param (Closure(): \'' . str_repeat('a', 80) . '1\')|(Closure(): \'' . str_repeat('a', 80) . '2\') $f */
                    function closures(Closure $f): bool {
                        return viaClosure($f) === \'' . str_repeat('a', 80) . '1\'
                            || viaClosure($f) === \'' . str_repeat('a', 80) . '2\'
                            || viaCallable($f) === \'' . str_repeat('a', 80) . '1\'
                            || viaCallable($f) === \'' . str_repeat('a', 80) . '2\';
                    }

                    /** @param (callable(): \'' . str_repeat('a', 80) . '1\')|(callable(): \'' . str_repeat('a', 80) . '2\') $f */
                    function callables(callable $f): bool {
                        return viaCallable($f) === \'' . str_repeat('a', 80) . '1\'
                            || viaCallable($f) === \'' . str_repeat('a', 80) . '2\';
                    }

                    /** @param (callable-object(): \'' . str_repeat('a', 80) . '1\')|(callable-object(): \'' . str_repeat('a', 80) . '2\') $f */
                    function callableObjects(object $f): bool {
                        return viaCallable($f) === \'' . str_repeat('a', 80) . '1\'
                            || viaCallable($f) === \'' . str_repeat('a', 80) . '2\';
                    }

                    /**
                     * @template F of (Closure(): \'' . str_repeat('a', 80) . '1\')|(Closure(): \'' . str_repeat('a', 80) . '2\')
                     * @param F $f
                     */
                    function closuresOfATemplate(Closure $f): bool {
                        return viaClosure($f) === \'' . str_repeat('a', 80) . '1\'
                            || viaClosure($f) === \'' . str_repeat('a', 80) . '2\';
                    }',
            ],
            'closureCalledOnAnObjectRunsInItsClassScope' => [
                'code' => '<?php
                    final class Box {
                        /** @var int */
                        protected $value = 1;
                    }

                    function readCaptured(Box $box): int {
                        return (fn (): int => $box->value)->call($box);
                    }

                    function readThis(Box $box): int {
                        return (function (): int {
                            return $this->value;
                        })->call($box);
                    }

                    final class Reader {
                        public function read(Box $box): int {
                            return (function (): int {
                                /** @psalm-check-type-exact $this = Box */;
                                return $this->value;
                            })->call($box);
                        }
                    }',
            ],
            'closureBoundToAClassScopeRunsInIt' => [
                'code' => '<?php
                    final class A {
                        /** @var int */
                        private static $count = 1;

                        /** @var string */
                        private $name = "a";
                    }

                    $byName = Closure::bind(static fn (): int => A::$count, null, "A");
                    $byClass = Closure::bind(static fn (): int => A::$count, null, A::class);

                    function renameA(A $a): void {
                        $byObject = Closure::bind(fn () => $a->name = "b", null, $a);
                        $byThis = (function (): string {
                            return $this->name;
                        })->bindTo($a, A::class);
                    }',
            ],
            'closureBoundToAnObjectOfAnUnknownClassAndAClassScopeHasAThisOfTheScope' => [
                'code' => '<?php
                    class Target {
                        protected int $value = 1;
                    }

                    abstract class Base {
                        protected int $value = 2;
                    }

                    final class Holder extends Base {
                        public function __construct(private Target $target, private ?Target $maybe) {}

                        public function getTarget(): Target {
                            return $this->target;
                        }

                        public function read(): ?Closure {
                            return Closure::bind(function (): int {
                                return $this->value;
                            }, $this->target, Target::class);
                        }

                        public function readBindTo(): ?Closure {
                            return (function (): int {
                                return $this->value;
                            })->bindTo($this->getTarget(), Target::class);
                        }

                        public function readNullable(): ?Closure {
                            $t = $this->maybe;
                            return Closure::bind(function (): int {
                                return $this->value;
                            }, $t, Target::class);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureReboundToItsThisKeepsWhatIsKnownOfTheReadonlyProperties' => [
                'code' => '<?php
                    final class Leaf {
                        public function name(): string {
                            return "a";
                        }
                    }

                    abstract class Base {
                        public function __construct(protected readonly ?Leaf $inherited) {}
                    }

                    final class Narrowed extends Base {
                        public function __construct(private readonly ?Leaf $leaf, ?Leaf $inherited) {
                            parent::__construct($inherited);
                        }

                        public function viaCall(): string {
                            if ($this->leaf === null) {
                                return "";
                            }

                            return (fn (): string => $this->leaf->name())->call($this);
                        }

                        public function viaBind(): string {
                            if ($this->leaf === null) {
                                return "";
                            }

                            return (string) Closure::bind(fn (): string => $this->leaf->name(), $this, Narrowed::class)?->__invoke();
                        }

                        public function viaBindTo(): string {
                            if ($this->leaf === null) {
                                return "";
                            }

                            return (string) (fn (): string => $this->leaf->name())->bindTo($this, $this)?->__invoke();
                        }

                        public function inTheScopeOfTheParent(): string {
                            if ($this->inherited === null) {
                                return "";
                            }

                            return (string) Closure::bind(fn (): string => $this->inherited->name(), $this, Base::class)?->__invoke();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureReboundWithNamedArguments' => [
                'code' => '<?php
                    final class Target {
                        public function __construct(private int $value) {}
                    }

                    function bind(Target $target): ?Closure {
                        return Closure::bind(newScope: Target::class, newThis: $target, closure: function (): int {
                            return $this->value;
                        });
                    }

                    function bindTo(Target $target): ?Closure {
                        return (function (): int {
                            return $this->value;
                        })->bindTo(newScope: Target::class, newThis: $target);
                    }

                    function call(Target $target): int {
                        return (function (): int {
                            return $this->value;
                        })->call(newThis: $target);
                    }

                    function callWithArguments(Target $target): int {
                        return (function (int $a, int $b): int {
                            return $this->value + $a + $b;
                        })->call(newThis: $target, b: 1, a: 2);
                    }

                    function callWithNewThisAssignedByTheArgumentBefore(): mixed {
                        return (fn(Target $a): bool => $a == new Target(1))->call(a: $target = new Target(1), newThis: $target);
                    }

                    $bound = Closure::bind(newThis: null, closure: static fn(): int => 1);
                    $called = (fn(): int => 1)->call(newThis: new stdClass());',
                'assertions' => [
                    '$bound===' => 'Closure[pure]():1|null',
                    '$called===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureCalledOnAnObjectHasItsTypeAsThis' => [
                'code' => '<?php
                    class Fluent {
                        public function viaCall(): static {
                            return (function (): static {
                                return $this;
                            })->call($this);
                        }
                    }

                    /** @template T */
                    final class Gen {
                        /** @var T|null */
                        public mixed $v = null;
                    }

                    /** @param Gen<int> $g */
                    function gen(Gen $g): ?int {
                        return (function (): ?int {
                            return $this->v;
                        })->call($g);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureFromCallableOfAMethodReturningStaticBindsItToThis' => [
                'code' => '<?php
                    class Foo {
                        public function self(): static {
                            return $this;
                        }

                        public function test(): void {
                            $a = box(Closure::fromCallable([$this, "self"])())->same()->same();
                            /** @psalm-check-type-exact $a = Box<Foo&static> */;

                            $b = box($this->self(...)())->same()->same();
                            /** @psalm-check-type-exact $b = Box<Foo&static> */;
                        }
                    }

                    /** @template T */
                    final class Box {
                        /** @return self<T> */
                        public function same(): self {
                            return $this;
                        }
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return Box<T>
                     */
                    function box(mixed $value): Box {
                        return new Box();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureFromAnAssertionOfAClassStringIsAClosure' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param class-string<T> $class
                     * @psalm-assert T $value
                     */
                    function assertInstanceOf(mixed $value, string $class): void {
                        if (!$value instanceof $class) {
                            throw new InvalidArgumentException();
                        }
                    }

                    function makesClosure(mixed $thing): Closure {
                        assertInstanceOf($thing, Closure::class);

                        return $thing;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureFromAnAssertionOfAClassStringIsAClosureAsAnArgument' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param class-string<T> $class
                     * @psalm-assert T $value
                     */
                    function assertInstanceOf(mixed $value, string $class): void {
                        if (!$value instanceof $class) {
                            throw new InvalidArgumentException();
                        }
                    }

                    function takesClosure(Closure $c): void {}
                    function takesObj(object $o): void {}

                    function f(mixed $t): void {
                        assertInstanceOf($t, Closure::class);
                        takesClosure($t);
                        takesObj($t);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofAnInterfaceExcludesTheFinalClosure' => [
                'code' => '<?php
                    interface K {}
                    /** @return K|Closure */
                    function getC() {
                        return function (): void {};
                    }
                    $c = getC();
                    if ($c instanceof K) {
                        $d = $c;
                    } else {
                        $d = null;
                    }',
                'assertions' => [
                    '$d===' => 'K|null',
                ],
            ],
            'closureGetCurrentSinceEightFive' => [
                'code' => '<?php
                    $fib = static function (int $n): int {
                        $self = Closure::getCurrent();
                        return $n < 2 ? $n : $self($n - 1) + $self($n - 2);
                    };
                    $result = $fib(10);',
                'assertions' => [
                    '$result' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'theCurrentClosureHasItsSignature' => [
                'code' => '<?php
                    $factorial = function (int $n): int {
                        $self = Closure::getCurrent();
                        return $n <= 1 ? 1 : $n * $self($n - 1);
                    };
                    $double = fn (int $n): int => $n > 0 ? Closure::getCurrent()($n - 1) + 2 : 0;
                    $outer = function (): string {
                        $inner = function (string $s): string {
                            return Closure::getCurrent()("x") . $s;
                        };
                        return $inner("y");
                    };',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'staticCallOfAMethodNewerThanTheRuntime' => [
                'code' => '<?php
                    $date = DateTime::createFromTimestamp(1);',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.4',
            ],
            'closureFallingOffItsEndReturnsNull' => [
                'code' => '<?php
                    $f = function(int $x) {
                        if ($x > 0) {
                            return "a";
                        }
                    };
                    $r = $f(1);
                    $m = array_map($f, [1, 2]);',
                'assertions' => [
                    '$r===' => '\'a\'|null',
                    '$m===' => 'list{\'a\'|null, \'a\'|null}',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'closureFallingOffALoopReturnsNull' => [
                'code' => '<?php
                    /** @var list<int> */
                    $a = [];
                    $f = function() use ($a) {
                        foreach ($a as $x) {
                            return $x;
                        }
                    };
                    $r = $f();',
                'assertions' => [
                    '$r===' => 'int|null',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'closureFallingOffASwitchWithoutDefaultReturnsNull' => [
                'code' => '<?php
                    $f = function(int $x) {
                        switch ($x) {
                            case 1:
                                return "a";
                            case 2:
                                return "b";
                        }
                    };
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => '\'a\'|\'b\'|null',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'closureWithADocblockReturnTypeFallingOffItsEndReturnsNull' => [
                'code' => '<?php
                    $f =
                        /** @return string|null */
                        function(int $x) {
                            if ($x > 0) {
                                return "a";
                            }
                        };
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => 'null|string',
                ],
            ],
            'closureReturningOnEveryPathDoesNotReturnNull' => [
                'code' => '<?php
                    $f = function(int $x) {
                        if ($x > 0) {
                            return "a";
                        } else {
                            return "b";
                        }
                    };
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => '\'a\'|\'b\'',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'closureEndingWithAThrowDoesNotReturnNull' => [
                'code' => '<?php
                    $f = function(int $x) {
                        if ($x > 0) {
                            return "a";
                        }
                        throw new RuntimeException();
                    };
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => '\'a\'',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'closureEndingWithAnExitDoesNotReturnNull' => [
                'code' => '<?php
                    $f = function(int $x) {
                        if ($x > 0) {
                            return "a";
                        }
                        exit(1);
                    };
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => '\'a\'',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'closureEndingWithANeverReturningCallDoesNotReturnNull' => [
                'code' => '<?php
                    function fail(): never {
                        throw new RuntimeException();
                    }
                    $f = function(int $x) {
                        if ($x > 0) {
                            return "a";
                        }
                        fail();
                    };
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => '\'a\'',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
                'php_version' => '8.1',
            ],
            'closureEndingWithAnExhaustiveSwitchDoesNotReturnNull' => [
                'code' => '<?php
                    $f = function(int $x) {
                        switch ($x) {
                            case 1:
                                return "a";
                            default:
                                return "b";
                        }
                    };
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => '\'a\'|\'b\'',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'closureEndingWithATryReturningOnEveryPathDoesNotReturnNull' => [
                'code' => '<?php
                    $f = function(int $x) {
                        try {
                            if ($x > 0) {
                                return "a";
                            }
                            return "b";
                        } catch (Exception $e) {
                            return "c";
                        }
                    };
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => '\'a\'|\'b\'|\'c\'',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'closureWithoutReturnValueStaysVoid' => [
                'code' => '<?php
                    $f = function(int $x) {
                        if ($x > 0) {
                            echo $x;
                            return;
                        }
                    };',
                'assertions' => [
                    '$f===' => 'Closure[io](int):void',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'generatorClosureFallingOffItsEndIsUnchanged' => [
                'code' => '<?php
                    $f = function(int $x) {
                        if ($x > 0) {
                            yield 1;
                        }
                    };
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => 'Generator[pure]<int, 1, mixed, null>',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'arrowFunctionDoesNotReturnImplicitNull' => [
                'code' => '<?php
                    $f = fn(int $x) => $x > 0 ? "a" : "b";
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => '\'a\'|\'b\'',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'closureEndingWithADoWhileAlwaysReturningDoesNotReturnNull' => [
                'code' => '<?php
                    $f = function() {
                        do {
                            return "a";
                        } while (false);
                    };
                    $r = $f();',
                'assertions' => [
                    '$r===' => '\'a\'',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'closureEndingAfterExhaustiveTypeChecksDoesNotReturnNull' => [
                'code' => '<?php
                    $f = function(int|string $x) {
                        if (is_int($x)) {
                            return 1;
                        }
                        if (is_string($x)) {
                            return 2;
                        }
                    };
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => '1|2',
                ],
                'ignored_issues' => ['MissingClosureReturnType', 'RedundantCondition'],
                'php_version' => '8.0',
            ],
            'closureEndingAfterAnExhaustiveElseifChainDoesNotReturnNull' => [
                'code' => '<?php
                    $f = function(int|string $x) {
                        if (is_int($x)) {
                            return 1;
                        } elseif (is_string($x)) {
                            return 2;
                        }
                    };
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => '1|2',
                ],
                'ignored_issues' => ['MissingClosureReturnType', 'RedundantCondition'],
                'php_version' => '8.0',
            ],
            'closureEndingAfterALoopOfExhaustiveTypeChecksStillReturnsNull' => [
                'code' => '<?php
                    $f = function(int|string $x, array $a) {
                        foreach ($a as $_) {
                            if (is_int($x)) {
                                continue;
                            }
                            if (is_string($x)) {
                                continue;
                            }
                        }
                        if (rand(0, 1)) {
                            return 1;
                        }
                    };
                    $r = $f(1, []);',
                'assertions' => [
                    '$r===' => '1|null',
                ],
                'ignored_issues' => ['MissingClosureReturnType', 'RedundantCondition', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'closureEndingAfterAnImpossibleBranchThatDoesNotLeaveStillReturnsNull' => [
                'code' => '<?php
                    $f = function(int $x) {
                        if (is_string($x)) {
                            echo "never";
                        }
                        if (rand(0, 1)) {
                            return 1;
                        }
                    };
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => '1|null',
                ],
                'ignored_issues' => ['MissingClosureReturnType', 'TypeDoesNotContainType'],
            ],
            'closureEndingWithAForeachOverANonEmptyArrayDoesNotReturnNull' => [
                'code' => '<?php
                    $f = function() {
                        foreach ([1, 2] as $x) {
                            return $x;
                        }
                    };
                    $r = $f();',
                'assertions' => [
                    '$r===' => '1|2',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'propertyOfAVariableCapturedByReferenceMayChangeAfterTheClosureIsCreated' => [
                'code' => '<?php
                    final class Job {
                        public string $state = "idle";
                    }

                    function run(): bool {
                        $job = new Job();
                        $job->state = "idle";

                        $isRunning = function () use (&$job): bool {
                            return $job->state === "running";
                        };

                        $job->state = "running";

                        return $isRunning();
                    }

                    /** @param array<string, int> $data */
                    function offset(array $data): int {
                        if (isset($data["k"])) {
                            $get = function () use (&$data): int {
                                return $data["k"];
                            };

                            return $get();
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'byRefCapturedIntKeepsItsPrecisionInTheEnclosingScopeWhenTheClosureOnlyReadsIt' => [
                'code' => '<?php
                    $i = 0;
                    $cb = function () use (&$i): int {
                        return $i;
                    };',
                'assertions' => [
                    '$i===' => '0',
                ],
            ],
            'byRefCapturedIntKeepsItsRangeInTheEnclosingScopeWhenTheClosureIncrementsIt' => [
                'code' => '<?php
                    $i = 0;
                    $cb = function () use (&$i): void {
                        $i++;
                    };',
                'assertions' => [
                    '$i===' => 'int<0, max>',
                ],
            ],
            'byRefCapturedPossiblyUndefinedIntIsBoundAndWidened' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        $i = 0;
                    }

                    $inside = null;
                    $cb = function () use (&$i): void {
                        $inside = $i;
                        echo $inside;
                    };',
                'assertions' => [
                    '$i===' => '0|null',
                ],
                'ignored_issues' => ['PossiblyUndefinedGlobalVariable'],
            ],
            'byRefCapturedIntIsNotItsCaptureTimeLiteral' => [
                'code' => '<?php
                    function f(): void {
                        $i = -1;
                        $callback = function () use (&$i): void {
                            switch ($i) {
                                case 0:
                                    echo "zero";
                                    break;
                                case 1:
                                    echo "one";
                                    break;
                                default:
                                    echo "other";
                            }
                        };
                        ++$i;
                        $callback();
                    }',
            ],
            'byRefCapturedStringIsNotItsCaptureTimeLiteral' => [
                'code' => '<?php
                    function f(): void {
                        $state = "idle";
                        $callback = function () use (&$state): void {
                            if ($state === "running") {
                                echo "running";
                            }
                        };
                        $state = "running";
                        $callback();
                    }',
            ],
            'byRefCapturedClassStringStaysAClassString' => [
                'code' => '<?php
                    final class Foo {}

                    function f(): void {
                        $c = Foo::class;
                        $cb = function () use (&$c): Foo {
                            return new $c();
                        };
                        $cb();
                    }',
            ],
            'byRefCapturedEnumCaseIsNotItsCaptureTimeLiteral' => [
                'code' => '<?php
                    enum E {
                        case A;
                        case B;
                    }

                    function f(): void {
                        $e = E::A;
                        $cb = function () use (&$e): void {
                            if ($e === E::B) {
                                echo 1;
                            }
                        };
                        $e = E::B;
                        $cb();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'byRefCapturedBoolIsNotItsCaptureTimeLiteral' => [
                'code' => '<?php
                    function f(): void {
                        $done = false;
                        $callback = function () use (&$done): void {
                            if ($done) {
                                echo "done";
                            }
                        };
                        $done = true;
                        $callback();
                    }',
            ],
            'byRefCapturedFloatIsNotItsCaptureTimeLiteral' => [
                'code' => '<?php
                    function f(): void {
                        $ratio = 1.5;
                        $callback = function () use (&$ratio): void {
                            if ($ratio === 2.5) {
                                echo "changed";
                            }
                        };
                        $ratio = 2.5;
                        $callback();
                    }',
            ],
            'byRefCapturedUnionOfLiteralsIsWidened' => [
                'code' => '<?php
                    function f(bool $c): void {
                        $v = $c ? 1 : "a";
                        $callback = function () use (&$v): void {
                            if ($v === 2) {
                                echo "two";
                            }
                        };
                        $v = 2;
                        $callback();
                    }',
            ],
            'emptyArrayCapturedByRefThenAssignedInTheEnclosingScope' => [
                'code' => '<?php
                    function total(): int {
                        $items = [];
                        $count = function () use (&$items): int {
                            if ($items !== []) {
                                return count($items);
                            }

                            return 0;
                        };
                        $items = [1];

                        return $count();
                    }',
            ],
            'emptyArrayCapturedByRefThenGivenAnOffset' => [
                'code' => '<?php
                    function total(): int {
                        $items = [];
                        $count = function () use (&$items): int {
                            if ($items !== []) {
                                return count($items);
                            }

                            return 0;
                        };
                        $items[] = 1;

                        return $count();
                    }',
            ],
            'emptyArrayCapturedByRefThenGivenAnOffsetReference' => [
                'code' => '<?php
                    function total(): int {
                        $items = [];
                        $y = 1;
                        $count = function () use (&$items): int {
                            if ($items !== []) {
                                return count($items);
                            }

                            return 0;
                        };
                        $items["k"] = &$y;

                        return $count();
                    }',
            ],
            'emptyArrayCapturedByRefThenPassedByReference' => [
                'code' => '<?php
                    /** @param-out non-empty-list<int> $out */
                    function fill(array &$out): void {
                        $out = [1];
                    }

                    function total(): int {
                        $items = [];
                        $reset = [];
                        $count = function () use (&$items, &$reset): int {
                            if ($reset !== []) {
                                echo "filled";
                                $reset = [];
                            }

                            if ($items !== []) {
                                return count($items);
                            }

                            return 0;
                        };
                        fill($items);
                        fill($reset);

                        return $count();
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'emptyArrayCapturedByRefThenGivenAnOffsetPassedByReference' => [
                'code' => '<?php
                    function f(string $s): void {
                        $items = [];
                        $show = function () use (&$items): void {
                            if ($items !== []) {
                                echo "filled";
                            }
                        };
                        preg_match("/a/", $s, $items["match"]);
                        $show();
                    }',
            ],
            'emptyArrayCapturedByRefThenGivenAnOffsetAssignedByReference' => [
                'code' => '<?php
                    function f(string $s): void {
                        $items = [];
                        $show = function () use (&$items): void {
                            if ($items !== []) {
                                echo "filled";
                            }
                        };
                        $last = &$items["last"];
                        $last = $s;
                        $show();
                    }',
            ],
            'emptyArrayCapturedByRefThenGivenAnOffsetHeldByReference' => [
                'code' => '<?php
                    function f(string $s): void {
                        $items = [];
                        $show = function () use (&$items): void {
                            if ($items !== []) {
                                echo "filled";
                            }
                        };
                        $holder = [&$items["last"]];
                        $holder[0] = $s;
                        $show();
                    }',
                'assertions' => [],
                'ignored_issues' => ["EmptyArrayAccess"],
            ],
            'emptyArrayCapturedByRefThenGivenTheKeyOfAForeachAsAnOffset' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function f(array $list): void {
                        $items = [];
                        $show = function () use (&$items): void {
                            if ($items !== []) {
                                echo "filled";
                            }
                        };
                        foreach ($list as $items["key"] => $_) {
                        }
                        $show();
                    }',
            ],
            'emptyArrayCapturedByRefThenDestructuredByReference' => [
                'code' => '<?php
                    function f(string $s): void {
                        $items = [];
                        $show = function () use (&$items): void {
                            if ($items !== []) {
                                echo "filled";
                            }
                        };
                        [&$first] = $items;
                        $show();
                    }',
                'assertions' => [],
                'ignored_issues' => ["InvalidArrayOffset"],
            ],
            'nullCapturedByRefThenExtracted' => [
                'code' => '<?php
                    function f(string $s): void {
                        $items = null;
                        $show = function () use (&$items): void {
                            if ($items !== null) {
                                echo "filled";
                            }
                        };
                        extract(["items" => $s]);
                        $show();
                    }',
            ],
            'nullCapturedByRefThenAssignedThroughAVariableVariable' => [
                'code' => '<?php
                    function f(string $s): void {
                        $items = null;
                        $show = function () use (&$items): void {
                            if ($items !== null) {
                                echo "filled";
                            }
                        };
                        $$s = "a";
                        $show();
                    }',
            ],
            'emptyArrayCapturedByRefThenFilledByAForeachOverAVariableVariable' => [
                'code' => '<?php
                    /** @param list<list<string>> $lists */
                    function f(string $s, array $lists): void {
                        $items = [];
                        $show = function () use (&$items): void {
                            if ($items !== []) {
                                echo "filled";
                            }
                        };
                        foreach ($lists as $$s) {
                        }
                        $show();
                    }',
            ],
            'emptyArrayCapturedByRefThenAVariableVariableIsRead' => [
                'code' => '<?php
                    function f(string $name): string {
                        $items = [];
                        $get = function () use (&$items): string {
                            return $items["k"] ?? "d";
                        };
                        echo (string) $$name;
                        return $get();
                    }',
            ],
            'emptyArrayCapturedByRefThenWrittenThroughAnOffsetAlias' => [
                'code' => '<?php
                    function f(): void {
                        $x = [];
                        $c = function () use (&$x): void {
                            if (is_string($x)) {
                                echo $x;
                            }
                        };
                        $holder = [];
                        $holder["k"] = &$x;
                        $holder["k"] = "str";
                        $c();
                    }',
            ],
            'byRefCaptureChangedAfterTheClosureIsMadeGivesTheDeclaredReturnType' => [
                'code' => '<?php
                    function inspect(callable $run): string {
                        $result = null;
                        $getResult = static function () use (&$result): ?string {
                            return $result;
                        };
                        $run(static function () use (&$result): void {
                            $result = "ok";
                        });
                        $settled = $getResult();
                        if ($settled !== null) {
                            return $settled;
                        }
                        return "none";
                    }

                    $count = null;
                    $getCount = static function () use (&$count): ?int {
                        return $count;
                    };
                    $count = 5;
                    $called = $getCount();
                    $invoked = $getCount->__invoke();
                    $mapped = array_map(static fn(int $_): ?int => $getCount(), [1]);',
                'assertions' => [
                    '$called===' => 'int|null',
                    '$invoked===' => 'int|null',
                    '$mapped===' => 'list{int|null}',
                ],
            ],
            'byRefCaptureChangedAfterTheClosureIsMadeGivesTheDeclaredTypeToEveryConsumer' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable():T $f
                     * @return T
                     */
                    function run(callable $f): mixed {
                        return $f();
                    }

                    $count = null;
                    $getCount = static function () use (&$count): ?int {
                        return $count;
                    };
                    $count = 5;
                    $templated = run($getCount);

                    $other = null;
                    $mapped = array_map(static function (int $_) use (&$other): ?int {
                        return $other;
                    }, [1]);
                    $other = 5;',
                'assertions' => [
                    '$templated===' => 'int|null',
                    '$mapped===' => 'list{int|null}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'byRefCaptureTheBodyOnlyAssignsKeepsWhatItsBodyReturns' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param Closure():T $f
                     * @return T
                     */
                    function run(Closure $f): mixed {
                        return $f();
                    }

                    /** @return array{traits: list<string>} */
                    function read(): array {
                        return ["traits" => []];
                    }

                    $done = false;
                    $templated = run(static function () use (&$done): array {
                        $result = read();
                        $done = true;
                        return $result;
                    });

                    $get = static function () use (&$done): array {
                        $done = true;
                        return read();
                    };
                    $done = true;
                    $called = $get();',
                'assertions' => [
                    '$templated===' => 'array{traits: list<string>}',
                    '$called===' => 'array{traits: list<string>}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'byRefCaptureTheBodyOnlyWritesKeepsWhatItsBodyReturns' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param Closure():T $f
                     * @return T
                     */
                    function run(Closure $f): mixed {
                        return $f();
                    }

                    /** @return array{traits: list<string>} */
                    function read(): array {
                        return ["traits" => []];
                    }

                    $last = 0;
                    $destructured = run(static function () use (&$last): array {
                        [$last] = [1];
                        return read();
                    });
                    $iterated = run(static function () use (&$last): array {
                        foreach ([1, 2] as $last) {
                        }
                        return read();
                    });
                    $nested = run(static function () use (&$last): array {
                        $last = 1;
                        (function (): void {
                            $last = 2;
                            echo $last;
                        })();
                        return read();
                    });
                    $compacted = run(static function () use (&$last): array {
                        $last = 1;
                        $other = 2;
                        print_r(compact("other"));
                        return read();
                    });',
                'assertions' => [
                    '$destructured===' => 'array{traits: list<string>}',
                    '$iterated===' => 'array{traits: list<string>}',
                    '$nested===' => 'array{traits: list<string>}',
                    '$compacted===' => 'array{traits: list<string>}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'byRefCaptureTheBodyAppendsToGivesTheDeclaredTypeToEveryConsumer' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param Closure():T $f
                     * @return T
                     */
                    function run(Closure $f): mixed {
                        return $f();
                    }

                    $items = [];
                    $appended = run(static function () use (&$items): array {
                        $items[] = 1;
                        return $items;
                    });

                    $name = "items";
                    $dynamic = run(static function () use (&$items, $name): array {
                        $items = [1];
                        return $$name;
                    });',
                'assertions' => [
                    '$appended===' => 'array<array-key, mixed>',
                    '$dynamic===' => 'array<array-key, mixed>',
                ],
                'ignored_issues' => ['MixedReturnStatement'],
                'php_version' => '8.0',
            ],
            'byRefCaptureUnchangedSinceTheClosureIsMadeKeepsWhatItsBodyReturns' => [
                'code' => '<?php
                    $count = null;
                    $getCount = static function () use (&$count): ?int {
                        return $count;
                    };
                    $called = $getCount();

                    $total = 0;
                    $generate = function () use (&$total): Generator {
                        yield 1;
                    };
                    $total = 2;
                    $generator = $generate();',
                'assertions' => [
                    '$called===' => 'null',
                    '$generator===' => 'Generator[pure]<int, 1, mixed, null>',
                ],
            ],
            'byRefCaptureChangedInAClassGivesTheDeclaredReturnTypeOfThatClass' => [
                'code' => '<?php
                    final class Node {
                        public function first(): self {
                            $first = null;
                            $get = function () use (&$first): ?self {
                                return $first;
                            };
                            $first = new self();
                            $node = $get();
                            if ($node === null) {
                                throw new RuntimeException();
                            }
                            return $node;
                        }
                    }',
            ],
            'nullCapturedByRefThenAssignedInTheEnclosingScope' => [
                'code' => '<?php
                    function import(): string {
                        $failure = null;
                        $summary = function () use (&$failure): string {
                            if ($failure !== null) {
                                return "failed: " . $failure;
                            }

                            return "done";
                        };

                        $failure = "disk full";

                        return $summary();
                    }',
            ],
            'nullCapturedByRefThenAssignedInTheGlobalScope' => [
                'code' => '<?php
                    $failure = null;
                    $summary = function () use (&$failure): string {
                        return $failure !== null ? "failed: " . $failure : "done";
                    };
                    $failure = "disk full";
                    echo $summary();',
            ],
            'nullCapturedByRefThenAssignedAnUnknownValue' => [
                'code' => '<?php
                    function import(string $path): string {
                        $content = null;
                        $get = function () use (&$content): string {
                            return is_string($content) ? $content : "";
                        };
                        $content = file_get_contents($path);

                        return $get();
                    }',
            ],
            'nullCapturedByRefThenAssignedANewObject' => [
                'code' => '<?php
                    final class Foo {
                        public int $v = 1;

                        public static function make(): int {
                            $foo = null;
                            $get = function () use (&$foo): int {
                                return $foo !== null ? $foo->v : 0;
                            };
                            $foo = new Foo();

                            return $get();
                        }
                    }',
            ],
            'nullCapturedByRefThenAssignedAClosure' => [
                'code' => '<?php
                    function f(): void {
                        $cancel = null;
                        $run = function () use (&$cancel): void {
                            if ($cancel !== null) {
                                $cancel();
                            }
                        };
                        $cancel = static function (): void {};
                        $run();
                    }',
            ],
            'nullCapturedByRefThenAssignedAnArrowFunctionIsCalled' => [
                'code' => '<?php
                    function f(): int {
                        $expression = null;
                        $parenthesis = function () use (&$expression): int {
                            /** @var int */
                            return $expression();
                        };
                        $expression = fn(): int => 1;

                        return $parenthesis();
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullFunctionCall'],
            ],
            'nullCapturedByRefInTheValueItIsThenAssigned' => [
                'code' => '<?php
                    /** @param callable():void $callback */
                    function addTimer(callable $callback): string {
                        $callback();

                        return "id";
                    }

                    function f(): string {
                        $timer = null;
                        $timer = addTimer(function () use (&$timer): void {
                            if ($timer !== null) {
                                echo "started";
                            }
                        });

                        return $timer;
                    }',
            ],
            'nullCapturedByRefThatTheClosureDoesNotTestDoesNotBecomeMixed' => [
                'code' => '<?php
                    final class Foo {
                        public function name(): string {
                            return "a";
                        }
                    }

                    /** @param array{string, int} $pair */
                    function show(?string $name, ?array $pair): void {
                        echo $name ?? "", count($pair ?? []);
                    }

                    function f(Foo $foo, string $s, mixed $value): void {
                        $name = null;
                        $param = null;
                        $pair = null;
                        $state = null;
                        $getName = function () use (&$name): ?string {
                            return $name;
                        };
                        $getParam = function () use (&$param): ?string {
                            return $param;
                        };
                        $getState = function () use (&$state): ?array {
                            return $state;
                        };
                        $show = function () use (&$name, &$pair): void {
                            show($name, $pair);
                        };
                        $name = $foo->name();
                        $param = $s;
                        $pair = [$foo->name(), 1];
                        $state = ["value" => $value];
                        $state += ["a" => 1];
                        $show();
                        show($getName() ?? $getParam(), $getState() === null ? null : $pair);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullCapturedByRefThenPassedToTheCallWhoseResultIsUsedDoesNotBecomeMixed' => [
                'code' => '<?php
                    final class Foo {
                        public function name(): string {
                            return "a";
                        }
                    }

                    function make(?string $name): Foo {
                        echo $name ?? "";

                        return new Foo();
                    }

                    function f(Foo $foo): void {
                        $name = null;
                        $show = function () use (&$name): void {
                            echo make($name)->name();
                        };
                        $name = $foo->name();
                        $show();
                    }',
            ],
            'nullCapturedByRefWhoseNameAFunctionInTheClosureUsesForAnotherVariableDoesNotBecomeMixed' => [
                'code' => '<?php
                    final class Foo {
                        public function name(): string {
                            return "a";
                        }
                    }

                    /** @param list<Foo> $list */
                    function f(Foo $foo, array $list): void {
                        $a = null;
                        $arrow = function () use (&$a, $list): ?string {
                            echo implode(",", array_map(fn(Foo $a): string => $a->name(), $list));

                            return $a;
                        };
                        $closure = function () use (&$a, $list): ?string {
                            echo implode(",", array_map(function (Foo $a): string {
                                return $a->name();
                            }, $list));

                            return $a;
                        };
                        $a = $foo->name();
                        echo $arrow() ?? "", $closure() ?? "";
                    }',
            ],
            'nullCapturedByRefThatACallInTheClosureFillsDoesNotBecomeMixed' => [
                'code' => '<?php
                    final class Foo {
                        public function name(): string {
                            return "a";
                        }

                        public function self(): self {
                            return $this;
                        }
                    }

                    /** @param-out Foo $foo */
                    function init(?Foo &$foo): void {
                        $foo ??= new Foo();
                    }

                    function f(Foo $foo): void {
                        $a = null;
                        $run = function () use (&$a): void {
                            init($a);
                            echo $a->name();
                        };
                        $a = $foo->self();
                        $run();
                    }',
            ],
            'nullCapturedByRefThatTheClosureGivesAnOffsetDoesNotBecomeMixed' => [
                'code' => '<?php
                    function f(): void {
                        $errors = null;
                        $run = function () use (&$errors): void {
                            $errors[] = "a";

                            foreach ($errors as $error) {
                                echo $error;
                            }
                        };
                        $errors[] = "b";
                        $run();
                    }',
            ],
            'nullCapturedByRefThatTheClosureOnlyGivesAnOffsetDoesNotBecomeMixed' => [
                'code' => '<?php
                    function f(): void {
                        $errors = null;
                        $add = function () use (&$errors): int {
                            $errors["a"] = 1;

                            return $errors["a"];
                        };
                        $errors = ["b" => 2];
                        echo $add();
                    }',
            ],
            'nullCapturedByRefWhoseOffsetTheClosureUnsetsDoesNotBecomeMixed' => [
                'code' => '<?php
                    final class Foo {
                        /** @return array<string, string> */
                        public function all(): array {
                            return ["a" => "b"];
                        }
                    }

                    function f(Foo $foo): void {
                        $a = null;
                        $run = function () use (&$a): ?array {
                            unset($a["k"], $a["j"]);

                            return $a;
                        };
                        $a = $foo->all();
                        $run();
                    }',
            ],
            'nullCapturedByRefWhoseOffsetACallInTheClosureFillsDoesNotBecomeMixed' => [
                'code' => '<?php
                    final class Foo {
                        /** @return array<string, array<string>> */
                        public function all(): array {
                            return [];
                        }
                    }

                    function f(Foo $foo, string $s): void {
                        $a = null;
                        $run = function () use (&$a, $s): void {
                            preg_match("/x/", $s, $a["m"]);
                        };
                        $a = $foo->all();
                        $run();
                    }',
            ],
            'nullCapturedByRefWhoseCopyIsWrittenBeforeItIsUsedDoesNotBecomeMixed' => [
                'code' => '<?php
                    final class Foo {
                        public function name(): string {
                            return "a";
                        }
                    }

                    /** @param list<Foo> $list */
                    function f(Foo $foo, array $list): void {
                        $a = null;
                        $run = function () use (&$a, $foo, $list): ?string {
                            $assigned = function () use ($a, $foo): string {
                                $a = $foo;

                                return $a->name();
                            };
                            $iterated = function () use ($a, $list): void {
                                foreach ($list as $a) {
                                    echo $a->name();
                                }
                            };
                            $iterated();
                            echo $assigned();

                            return $a;
                        };
                        $a = $foo->name();
                        echo $run() ?? "";
                    }',
            ],
            'nullCapturedByRefThatTheClosureFillsItselfDoesNotBecomeMixed' => [
                'code' => '<?php
                    function load(): string {
                        return "a";
                    }

                    function f(): string {
                        $cached = null;
                        $get = function () use (&$cached): string {
                            if ($cached === null) {
                                $cached = load();
                            }

                            return $cached;
                        };
                        $cached = load();

                        return $get();
                    }',
            ],
            'nullCapturedByRefThatTheClosureAlsoGivesAnotherType' => [
                'code' => '<?php
                    function direct(): void {
                        $value = null;
                        $show = function () use (&$value): void {
                            if (is_int($value)) {
                                echo "int";
                            }
                            $value = "a";
                        };
                        $value = 5;
                        $show();
                    }

                    function nested(): void {
                        $value = null;
                        $show = function () use (&$value): void {
                            if (is_int($value)) {
                                echo "int";
                            }
                            $fill = function () use (&$value): void {
                                $value = "a";
                            };
                            $fill();
                        };
                        $value = 5;
                        $show();
                    }',
            ],
            'nullCapturedByRefThatTheClosureOnlyResetsToNull' => [
                'code' => '<?php
                    function load(): string {
                        return "a";
                    }

                    function f(): void {
                        $timer = null;
                        $stop = function () use (&$timer): void {
                            if ($timer !== null) {
                                echo "stopped";
                                $timer = null;
                            }
                        };
                        $timer = load();
                        $stop();
                    }',
            ],
            'nullCapturedByRefThenAssignedAndPassedByValueKeepsTheAssignedType' => [
                'code' => '<?php
                    function show(DateTimeImmutable $date): void {
                        echo $date->format("Y");
                    }

                    function f(): void {
                        $date = null;
                        $get = function () use (&$date): string {
                            return $date !== null ? $date->format("m") : "";
                        };
                        $date = new DateTimeImmutable();
                        show($date);
                        echo $get();
                    }',
            ],
            'nullCapturedByRefTestedByAMatch' => [
                'code' => '<?php
                    function f(): int {
                        $value = null;
                        $get = function () use (&$value): int {
                            return match (true) {
                                is_string($value) => 1,
                                default => 2,
                            };
                        };
                        $value = "a";

                        return $get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullCapturedByRefTestedByASwitchCase' => [
                'code' => '<?php
                    function f(): int {
                        $value = null;
                        $get = function () use (&$value): int {
                            switch (true) {
                                case is_string($value):
                                    return 1;
                                default:
                                    return 2;
                            }
                        };
                        $value = "a";

                        return $get();
                    }',
            ],
            'nullCapturedByRefTestedByAnAssertion' => [
                'code' => '<?php
                    function f(): int {
                        $value = null;
                        $get = function () use (&$value): int {
                            assert(is_string($value));

                            return strlen($value);
                        };
                        $value = "a";

                        return $get();
                    }',
            ],
            'nullCapturedByRefTestedByAForCondition' => [
                'code' => '<?php
                    function f(): int {
                        $value = null;
                        $get = function () use (&$value): int {
                            for (; is_string($value);) {
                                return 1;
                            }

                            return 2;
                        };
                        $value = "a";

                        return $get();
                    }',
            ],
            'nullCapturedByRefTestedByAMethod' => [
                'code' => '<?php
                    final class Check {
                        /** @psalm-assert-if-true string $value */
                        public static function isString(mixed $value): bool {
                            return is_string($value);
                        }
                    }

                    function f(): int {
                        $value = null;
                        $get = function () use (&$value): int {
                            if (Check::isString($value)) {
                                return 1;
                            }

                            return 2;
                        };
                        $value = "a";

                        return $get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullCapturedByRefThenPassedByReference' => [
                'code' => '<?php
                    /** @param-out int $out */
                    function fill(?int &$out): void {
                        $out = 1;
                    }

                    function f(string $s): int {
                        $matches = null;
                        $filled = null;
                        $get = function () use (&$matches, &$filled): int {
                            return ($matches !== null ? 1 : 0) + ($filled !== null ? 1 : 0);
                        };
                        preg_match("/a/", $s, $matches);
                        fill($filled);

                        return $get();
                    }',
            ],
            'nullCapturedByRefThenWrittenThroughAnAliasMadeBefore' => [
                'code' => '<?php
                    function f(): int {
                        $value = null;
                        $alias = &$value;
                        $get = function () use (&$value): int {
                            return $value !== null ? 1 : 0;
                        };
                        $alias = 5;

                        return $get();
                    }',
            ],
            'nullCapturedByRefThenWrittenThroughAnOffsetAlias' => [
                'code' => '<?php
                    function f(): void {
                        $x = null;
                        $c = function () use (&$x): void {
                            if (is_string($x)) {
                                echo $x;
                            }
                        };
                        $holder = [];
                        $holder["k"] = &$x;
                        $holder["k"] = "str";
                        $c();
                    }',
            ],
            'nullCapturedByRefThenAssignedAnArrayGivenMoreOffsets' => [
                'code' => '<?php
                    function f(bool $b): int {
                        $list = null;
                        $shape = null;
                        $either = null;
                        $counts = null;
                        $get = function () use (&$list, &$shape, &$either, &$counts): int {
                            if ($list) {
                                return 1;
                            }

                            return (isset($shape["b"]) ? 1 : 0)
                                + (is_array($either) ? 1 : 0)
                                + (isset($counts["a"]) ? 1 : 0);
                        };
                        $list = [];
                        $list[] = 1;
                        $shape = ["a" => 1];
                        $shape["b"] = 2;
                        if ($b) {
                            $either = "s";
                        } else {
                            $either[] = 1;
                        }
                        $counts["a"] = 1;
                        $counts["a"]++;

                        return $get();
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'nullCapturedByRefThenCaught' => [
                'code' => '<?php
                    function f(callable $c): string {
                        $error = null;
                        $message = function () use (&$error): string {
                            return $error !== null ? "failed" : "";
                        };

                        try {
                            $c();
                        } catch (RuntimeException | LogicException $error) {
                        }

                        return $message();
                    }',
            ],
            'nullCapturedByRefThenIncrementedConcatenatedOrFilled' => [
                'code' => '<?php
                    function f(): string {
                        $count = null;
                        $total = null;
                        $text = null;
                        $list = null;
                        $default = null;
                        $get = function () use (&$count, &$total, &$text, &$list, &$default): string {
                            return ($count !== null ? "a" : "")
                                . ($total !== null ? "b" : "")
                                . ($text !== null ? "c" : "")
                                . ($list !== null ? "d" : "")
                                . ($default !== null ? strtoupper($default) : "");
                        };
                        $count++;
                        $total += 2;
                        $text .= "a";
                        $list[] = 1;
                        $fill = function () use (&$default): void {
                            $default ??= "b";
                        };
                        $fill();

                        return $get();
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'NullOperand'],
            ],
            'nullCapturedByRefThenAssignedByForeachDestructuringOrReference' => [
                'code' => '<?php
                    /** @param list<string> $xs */
                    function f(array $xs): bool {
                        $item = null;
                        $first = null;
                        $bound = null;
                        $get = function () use (&$item, &$first, &$bound): bool {
                            return $item !== null || is_string($first) || is_string($bound);
                        };
                        foreach ($xs as $item) {
                        }
                        [$first] = ["a"];
                        $alias = &$bound;
                        $alias = "b";

                        return $get();
                    }',
            ],
            'nullCapturedByRefAssignedByAnotherClosureMadeBefore' => [
                'code' => '<?php
                    function f(): int {
                        $value = null;
                        $set = function () use (&$value): void {
                            $value = 5;
                        };
                        $value = null;
                        $get = function () use (&$value): int {
                            return $value !== null ? $value + 1 : 0;
                        };
                        $set();

                        return $get();
                    }',
            ],
            'nullCapturedByRefInANestedClosureThenAssignedInTheOutermostScope' => [
                'code' => '<?php
                    function f(): int {
                        $value = null;
                        $outer = function () use (&$value): int {
                            $inner = function () use (&$value): int {
                                return $value !== null ? $value : 0;
                            };

                            return $inner();
                        };
                        $value = 7;

                        return $outer();
                    }',
            ],
            'nullCapturedByRefAssignedEarlierInTheSameLoop' => [
                'code' => '<?php
                    /** @param list<int> $xs */
                    function f(array $xs): void {
                        $callbacks = [];
                        foreach ($xs as $_) {
                            $value = "a";
                            $value = null;
                            $callbacks[] = function () use (&$value): void {
                                if ($value !== null) {
                                    echo $value;
                                }
                            };
                        }
                        foreach ($callbacks as $callback) {
                            $callback();
                        }
                    }',
            ],
            'nullCapturedByRefThenAssignedStaysNullInTheEnclosingScope' => [
                'code' => '<?php
                    $value = null;
                    $get = function () use (&$value): string {
                        return $value ?? "b";
                    };
                    $before = $value;
                    $value = "a";
                    $after = $value;',
                'assertions' => [
                    '$before===' => 'null',
                    '$after===' => "'a'",
                ],
            ],
            'byRefCapturedArrayShapeLiteralIsNotItsCaptureTimeLiteral' => [
                'code' => '<?php
                    function f(): void {
                        $state = ["k" => "idle"];
                        $callback = function () use (&$state): void {
                            if ($state["k"] === "running") {
                                echo "running";
                            }
                        };
                        $state["k"] = "running";
                        $callback();
                    }',
            ],
            'byRefCapturedListLiteralIsNotItsCaptureTimeLiteral' => [
                'code' => '<?php
                    function f(): void {
                        $flags = [false];
                        $callback = function () use (&$flags): void {
                            if ($flags[0]) {
                                echo "set";
                            }
                        };
                        $flags[0] = true;
                        $callback();
                    }',
            ],
            'byRefCapturedNestedArrayShapeLiteralIsNotItsCaptureTimeLiteral' => [
                'code' => '<?php
                    function f(): void {
                        $state = ["a" => ["b" => 1]];
                        $callback = function () use (&$state): void {
                            if ($state["a"]["b"] === 2) {
                                echo "two";
                            }
                        };
                        $state["a"]["b"] = 2;
                        $callback();
                    }',
            ],
            'byRefCapturedGenericArrayLiteralIsNotItsCaptureTimeLiteral' => [
                'code' => '<?php
                    /** @param array<string, "idle"> $state */
                    function f(array $state): void {
                        $callback = function () use (&$state): void {
                            if (($state["k"] ?? null) === "running") {
                                echo "running";
                            }
                        };
                        $state["k"] = "running";
                        $callback();
                    }',
            ],
            'byRefCapturedDocblockBoolOfAShapeIsNotItsCaptureTimeLiteral' => [
                'code' => '<?php
                    /** @param array{a: false} $flags */
                    function f(array $flags): void {
                        $callback = function () use (&$flags): void {
                            if ($flags["a"]) {
                                echo "set";
                            }
                        };
                        $flags["a"] = true;
                        $callback();
                    }',
            ],
            'byRefCapturedDocblockFalseOfAGenericArrayIsNotItsCaptureTimeLiteral' => [
                'code' => '<?php
                    /** @param array<string, string|false> $env */
                    function f(array $env): void {
                        $callback = function () use (&$env): void {
                            if (($env["k"] ?? null) === true) {
                                echo "set";
                            }
                        };
                        $env["k"] = true;
                        $callback();
                    }',
            ],
            'byRefCapturedArrayShapeKeepsItsLiteralsInTheEnclosingScope' => [
                'code' => '<?php
                    $state = ["k" => "idle"];
                    $callback = function () use (&$state): void {
                        echo $state["k"];
                    };',
                'assertions' => [
                    '$state===' => "array{k: 'idle'}",
                ],
            ],
            'calledClosureWritesAByRefCaptureAssignedAfterItWasCreated' => [
                'code' => '<?php
                    $set = function (int $value) use (&$total): void {
                        $total = $value;
                    };
                    $total = 0;
                    $set(5);

                    $seen = [0];
                    $add = function (int $id) use (&$seen): void {
                        $seen[] = $id;
                    };
                    $seen = [];
                    array_map($add, [1, 2]);',
                'assertions' => [
                    '$total===' => 'int',
                    '$seen===' => 'list{0?: int, 1?: int, ...<int>}',
                ],
            ],
            'calledClosureOrNamedFunctionWritesAByRefCapture' => [
                'code' => <<<'PHP'
                    <?php
                    function f(bool $b): int {
                        $x = 1;
                        $written = false;
                        $c = function (string $s) use (&$x, &$written): int {
                            $x = 2;
                            $written = true;
                            return strlen($s);
                        };
                        $f = $b ? $c : "strlen";
                        if ($x === 1 && !$written) {
                            echo $f("abc");
                            if ($written) {
                                return 3;
                            }
                            return $x === 1 ? 1 : 2;
                        }
                        return 0;
                    }
                    PHP,
            ],
            'calledClosureLeavesAByRefCaptureItOnlyReadsAsAssigned' => [
                'code' => '<?php
                    $get = function () use (&$total): int {
                        return (int) $total;
                    };
                    $total = 0;
                    $get();',
                'assertions' => [
                    '$total===' => '0',
                ],
            ],
            'calledClosureKeepsTheFalseOfADeclaredArrayItWritesAnElementOf' => [
                'code' => '<?php
                    /** @param array<string, string|false> $env */
                    function run(array $env): void {
                        $f = static function () use (&$env): void {
                            $env["k"] = "x";
                        };
                        $f();
                        /** @psalm-check-type-exact $env = array<string, false|string> */
                    }',
            ],
            'calledClosureKeepsTheTrueAndFalseOfADeclaredShapeItWritesAnElementOf' => [
                'code' => '<?php
                    /** @param array{a: false, b: true, c: string} $env */
                    function run(array $env): void {
                        $f = static function () use (&$env): void {
                            $env["c"] = "x";
                        };
                        $f();
                        /** @psalm-check-type-exact $env = array{a: false, b: true, c: string} */
                    }',
            ],
            'calledClosureWidensTheFalseOfAnArrayLiteralItWritesAnElementOf' => [
                'code' => '<?php
                    $env = ["a" => false];
                    $f = static function () use (&$env): void {
                        $env["b"] = "x";
                    };
                    $env["a"] = true;
                    $f();
                    /** @psalm-check-type $env = array{a: bool, b: string}|array{a: true, b?: string} */',
            ],
            'calledClosureKeepsTheStringLiteralsOfADeclaredArrayItWritesAnElementOf' => [
                'code' => '<?php
                    /** @param array<string, "a"|"b"> $env */
                    function run(array $env): void {
                        $f = static function () use (&$env): void {
                            $env["k"] = "a";
                        };
                        $f();
                        $f();
                        /** @psalm-check-type-exact $env = array<string, "a"|"b"> */
                    }',
            ],
            'calledClosureKeepsTheFalseOfADeclaredUnionItWritesOnSomePaths' => [
                'code' => '<?php
                    /** @param false|string $x */
                    function run($x): void {
                        $f = static function () use (&$x): void {
                            if (rand(0, 1)) {
                                $x = "y";
                            }
                        };
                        $f();
                        /** @psalm-check-type-exact $x = false|string */
                    }',
            ],
            'closurePassedAsACallableKeepsTheFalseOfADeclaredArrayItWritesAnElementOf' => [
                'code' => '<?php
                    /** @param array<string, string|false> $env */
                    function run(array $env): void {
                        $f = static function (int $i) use (&$env): void {
                            $env["k"] = (string) $i;
                        };
                        array_map($f, [1, 2]);
                        /** @psalm-check-type-exact $env = array<string, false|string> */
                    }',
            ],
            'calledClosureWidensItsWritesWhenAnotherByRefCaptureWasAssignedSinceItWasCreated' => [
                'code' => '<?php
                    /** @param array<string, "a"|"b"> $env */
                    function run(array $env, string $source): void {
                        $value = "a";
                        $f = static function () use (&$env, &$value): void {
                            $env["k"] = $value;
                        };
                        $value = $source;
                        $f();
                        /** @psalm-check-type-exact $env = array<string, string> */
                    }',
            ],
            'calledClosureWidensItsWritesWhenAPropertyOfACaptureWasNarrowedWhereItWasCreated' => [
                'code' => '<?php
                    final class State {
                        public int $code = 0;
                    }

                    function run(State $state): void {
                        $out = 0;
                        if ($state->code === 5) {
                            $f = static function () use (&$state, &$out): void {
                                $out = $state->code;
                            };
                            $state->code = 7;
                            $f();
                            /** @psalm-check-type-exact $out = int */
                        }
                    }',
            ],
            'closureByRefWriteInABranchBeforeAReturnIsKept' => [
                'code' => '<?php
                    $i = 0;

                    $f = function () use (&$i): int {
                        if (rand(0, 1)) {
                            $i++;
                        }

                        return 1;
                    };',
                'assertions' => [
                    '$i===' => 'int<0, max>',
                ],
            ],
            'closureByRefWriteInALoopIsKept' => [
                'code' => '<?php
                    $i = 0;

                    $f = function (array $xs) use (&$i): void {
                        foreach ($xs as $_) {
                            $i++;
                        }
                    };',
                'assertions' => [
                    '$i===' => 'int<0, max>',
                ],
            ],
            'closureByRefWriteInALoopBeforeAReturnIsKept' => [
                'code' => '<?php
                    $i = 0;

                    $f = function (array $xs) use (&$i): int {
                        foreach ($xs as $_) {
                            $i++;
                        }

                        return 1;
                    };',
                'assertions' => [
                    '$i===' => 'int<0, max>',
                ],
            ],
            'closureByRefWriteInABranchBeforeItsOwnReturnIsKept' => [
                'code' => '<?php
                    $i = 0;

                    $f = function () use (&$i): int {
                        if (rand(0, 1)) {
                            if (rand(0, 1)) {
                                $i++;
                            }

                            return 0;
                        }

                        return 1;
                    };',
                'assertions' => [
                    '$i===' => 'int<0, max>',
                ],
            ],
            'closureByRefWriteInAFinallyIsKept' => [
                'code' => '<?php
                    $i = 0;

                    $f = function () use (&$i): int {
                        try {
                            if (rand(0, 1)) {
                                $i = 5;

                                return 0;
                            }
                        } finally {
                            echo "done";
                        }

                        return 1;
                    };',
                'assertions' => [
                    '$i===' => '0|5',
                ],
            ],
            'closureByRefWriteInANestedClosureIsKept' => [
                'code' => '<?php
                    $i = 0;

                    $f = function () use (&$i): void {
                        $g = function () use (&$i): void {
                            $i++;
                        };
                    };',
                'assertions' => [
                    '$i===' => 'int<0, max>',
                ],
            ],
            'closureByRefWriteThroughAReferenceIsKept' => [
                'code' => '<?php
                    $i = 0;

                    $f = function () use (&$i): void {
                        $j = &$i;
                        $j++;
                    };',
                'assertions' => [
                    '$i===' => 'int<0, max>',
                ],
            ],
            'closureByRefWriteThroughAByRefArgumentInAConditionIsKept' => [
                'code' => '<?php
                    function inc(int &$x): bool {
                        $x++;
                        return true;
                    }

                    $i = 0;

                    $f = function () use (&$i): void {
                        if (inc($i)) {}
                    };',
                'assertions' => [
                    '$i===' => 'int',
                ],
            ],
            'arrayCapturedByReferenceIsNoListAfterAnUnsetAndStaysNonEmpty' => [
                'code' => '<?php
                    function append(): void {
                        $a = [1, 1, 1];
                        unset($a[2]);
                        $f = function () use (&$a): void {
                            $a[] = "x";
                            /** @psalm-check-type-exact $a = array{0: int, 1: int, ...<int<0, max>, "x">} */;
                        };
                        $f();
                    }

                    /** @param non-empty-array{a?: 1, b?: 2} $a */
                    function f(array $a): void {
                        $f = function () use (&$a): void {
                            /** @psalm-check-type-exact $a = non-empty-array{a?: int, b?: int} */;
                        };
                        $f();
                    }',
            ],
            'closureByRefWriteOfAnIntToACapturedLiteralIsKept' => [
                'code' => '<?php
                    $count = 0;

                    $f = static function (int $x) use (&$count): int {
                        if ($x > 1) {
                            $count = $x * 2;

                            return 0;
                        }

                        return 1;
                    };',
                'assertions' => [
                    '$count===' => '0|int<4, max>',
                ],
            ],
            'useByReferenceOfAPossiblyUndefinedVariableDefinesIt' => [
                'code' => '<?php
                    function f(): ?int {
                        if (rand(0, 1)) {
                            $y = 1;
                        }

                        $f = function () use (&$y): ?int {
                            return $y;
                        };

                        return $f();
                    }',
            ],
            'useOfAVariableDefinedInATryBindsItToNullWhenUndefined' => [
                'code' => '<?php
                    function f(): int {
                        try {
                            $y = rand(0, 1);
                            throw new Exception();
                        } catch (Exception $e) {
                        }

                        $f = function () use ($y): int {
                            /** @psalm-check-type-exact $y = int<0, 1>|null */;
                            return (int) $y;
                        };

                        return $f();
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedVariable'],
            ],
            'useOfANonEmptyMixedDefinedByAPreviousIterationBindsItToMixed' => [
                'code' => '<?php
                    /**
                     * @param list<non-empty-mixed> $xs
                     */
                    function f(array $xs): void {
                        foreach ($xs as $x) {
                            $f = function () use ($a): void {
                                /** @psalm-check-type-exact $a = mixed */;
                                if (!isset($a)) {
                                    echo "first";
                                }
                            };
                            $f();
                            $a = $x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedVariable', 'MixedAssignment'],
            ],
            'useOfAMixedDefinedByAPreviousIterationKeepsMixed' => [
                'code' => '<?php
                    function f(array $xs): void {
                        foreach ($xs as $x) {
                            $f = function () use ($a): void {
                                /** @psalm-check-type-exact $a = mixed */;
                                if (!isset($a)) {
                                    echo "first";
                                }
                            };
                            $f();
                            $a = $x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedVariable', 'MixedAssignment'],
            ],
            'useByReferenceOfAVariableDefinedByAPreviousIterationDefinesIt' => [
                'code' => '<?php
                    function f(array $xs): ?int {
                        $r = null;
                        foreach ($xs as $_) {
                            $g = function () use (&$y): ?int {
                                return $y;
                            };
                            $r = $g();
                            $y = 1;
                        }

                        return $r;
                    }',
            ],
            'methodCallableOfATraitMethodResolvesSelfAndParentOfTheParamsToTheUsingClass' => [
                'code' => <<<'PHP'
                    <?php
                    trait T {
                        public function take(self $other): string { return 'x'; }
                        public function adopt(parent $other): string { return 'y'; }
                    }

                    class P {}

                    final class C extends P {
                        use T;
                    }

                    /** @param callable(C): string $f */
                    function run(callable $f, C $c): string { return $f($c); }

                    /** @param callable(P): string $f */
                    function runParent(callable $f, P $p): string { return $f($p); }

                    $c = new C;
                    echo run([$c, 'take'], $c);
                    echo runParent([$c, 'adopt'], $c);
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'closureByRefWriteBeforeAnEarlyReturnIsKept' => [
                'code' => '<?php
                    $hasOne = false;

                    $f = static function (int $x) use (&$hasOne): int {
                        if ($x === 1) {
                            $hasOne = true;

                            return 0;
                        }

                        return $x;
                    };',
                'assertions' => [
                    '$hasOne' => 'bool',
                ],
            ],
            'closureByRefWriteBeforeEachReturnIsKept' => [
                'code' => '<?php
                    $count = 0;

                    $f = static function (int $x) use (&$count): int {
                        if ($x === 1) {
                            $count = 5;

                            return 0;
                        }

                        if ($x === 2) {
                            $count = 7;

                            return 1;
                        }

                        return $x;
                    };',
                'assertions' => [
                    '$count===' => '0|5|7',
                ],
            ],
            'closureByRefVariableNotWrittenBeforeAReturnKeepsItsType' => [
                'code' => '<?php
                    $flag = false;
                    $other = 1;

                    $f = static function (int $x) use (&$flag, &$other): int {
                        if ($x === 1) {
                            $other = 2;

                            return 0;
                        }

                        return $x;
                    };',
                'assertions' => [
                    '$flag' => 'false',
                    '$other' => 'int',
                ],
            ],
            'closureByRefVariablePartlyMixedAtTheReturnKeepsItsKnownPart' => [
                'code' => '<?php
                    final class C {}

                    /** @var mixed $list */
                    $list = json_decode("[]", true);

                    $f = function (string $k) use (&$list): int {
                        if (!$list[$k] instanceof C) {
                            $list = [$k => new C()];
                        }

                        return 0;
                    };',
                'assertions' => [
                    '$list===' => 'mixed|non-empty-array<string, C>',
                ],
                'ignored_issues' => ['MixedArrayAccess', 'MixedArrayAssignment'],
            ],
            'byRefUseOfAVariableThatIsNotDefinedYet' => [
                'code' => '<?php
                    function collect(): int {
                        $add = function (int $i) use (&$total): void {
                            $total = $i;
                        };
                        $add(1);

                        return $total;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'closureCapturingTheVariableItIsAssignedToByReferenceInAnArgument' => [
                'code' => '<?php
                    function verifyNegative(callable $callable): void {
                        $triggered = 0;

                        $prevHandler = set_error_handler(function () use (&$prevHandler, &$triggered): bool {
                            ++$triggered;

                            return $prevHandler === null;
                        });

                        $callable();

                        if ($triggered > 0) {
                            echo "oops";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'closureWithSelfParamCalledInATrait' => [
                'code' => '<?php
                    trait Walks {
                        public function direct(): void {
                            $f = function (self $other): void {};
                            $f($this);
                        }

                        public function recursive(): void {
                            $f = null;
                            $f = function (self $other, int $depth) use (&$f): void {
                                if ($depth > 0) {
                                    $f($other, $depth - 1);
                                }
                            };
                            $f($this, 3);
                        }

                        public function arrow(): int {
                            $f = fn (self $other): int => 1;
                            return $f($this);
                        }
                    }

                    final class Walker {
                        use Walks;
                    }',
            ],
            'closureWithSelfParamFromATraitPassedToAnotherClass' => [
                'code' => '<?php
                    trait Hands {
                        public function handOver(Taker $t): void {
                            $t->take(function (self $other): void {});
                        }
                    }

                    final class Giver {
                        use Hands;
                    }

                    final class Taker {
                        /** @param Closure(Giver): void $f */
                        public function take(Closure $f): void {
                            $f(new Giver());
                        }
                    }',
            ],
            'closureWithSelfReturnInATrait' => [
                'code' => '<?php
                    trait Clones {
                        public function viaClosure(): object {
                            $f = function (): self { return $this; };
                            $g = fn(): self => $this;
                            $f();
                            return $g();
                        }

                        public function fresh(): object {
                            $f = fn(): self => new self();
                            return $f();
                        }

                        public function nullable(): ?object {
                            $f = fn(): ?self => rand(0, 1) ? $this : null;
                            return $f();
                        }

                        public static function viaStaticClosure(): object {
                            $f = static function (): self { return new self(); };
                            return $f();
                        }
                    }

                    final class Sheep {
                        use Clones;
                    }

                    class Goat {
                        use Clones;
                    }',
            ],
            'propertiesInAStaticClosure' => [
                'code' => '<?php
                    /** @template T */
                    abstract class P {
                        /** @var T */
                        public $templated;
                        /** @param T $templated */
                        public function __construct($templated) { $this->templated = $templated; }
                    }

                    final class B {
                        public ?string $name = null;
                    }

                    /** @extends P<int> */
                    final class A extends P {
                        public static int $count = 0;
                        public ?string $name = null;

                        public function __construct(public B $b) { parent::__construct(1); }

                        public function f(): void {
                            $this->name = "a";
                            if ($this->b->name === null) {
                                return;
                            }

                            (static function (): void {
                                $count = self::$count;
                                /** @psalm-check-type-exact $count = int */
                                $name = $this->name;
                                /** @psalm-check-type-exact $name = string|null */
                                $templated = $this->templated;
                                /** @psalm-check-type-exact $templated = int */
                                $b_name = $this->b->name;
                                /** @psalm-check-type-exact $b_name = string|null */

                                (function (): void {
                                    $name = $this->name;
                                    /** @psalm-check-type-exact $name = string|null */
                                })();

                                (static function (): void {
                                    $name = $this->name;
                                    /** @psalm-check-type-exact $name = string|null */
                                })();
                            })();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidScope'],
                'php_version' => '8.0',
            ],
            'propertiesInAStaticClosureOfAStaticMethod' => [
                'code' => '<?php
                    final class A {
                        public ?string $name = null;

                        /** @return Closure():?string */
                        public static function getter(): Closure {
                            return static function (): ?string {
                                $name = $this->name;
                                /** @psalm-check-type-exact $name = string|null */

                                return $name;
                            };
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidScope'],
            ],
            'propertiesInAClosureOfAStaticMethod' => [
                'code' => '<?php
                    final class A {
                        public ?string $name = null;

                        /** @return Closure():?string */
                        public static function getter(): Closure {
                            return function (): ?string {
                                $name = $this->name;
                                /** @psalm-check-type-exact $name = string|null */

                                return $name;
                            };
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidScope'],
            ],
            'closureWithStaticReturnInATrait' => [
                'code' => '<?php
                    trait Chains {
                        public function viaClosure(): object {
                            $f = function (): static { return $this; };
                            $g = fn(): static => $this;
                            $f();
                            return $g();
                        }
                    }

                    final class Link {
                        use Chains;
                    }

                    class OpenLink {
                        use Chains;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureReturningStaticInAFinalClass' => [
                'code' => '<?php
                    final class A {
                        /** @return Closure(): static */
                        public function make(): Closure {
                            return function (): static {
                                return new static();
                            };
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureWithParentReturnInATrait' => [
                'code' => '<?php
                    trait Upcasts {
                        public function viaClosure(): object {
                            $f = function (): parent { return $this; };
                            $g = fn(): parent => $this;
                            $f();
                            return $g();
                        }
                    }

                    class Animal {}

                    final class Dog extends Animal {
                        use Upcasts;
                    }',
            ],
            'closureWithSelfReturnInATraitGivesTheUsingClassToItsCaller' => [
                'code' => '<?php
                    trait Clones {
                        public function viaClosure(): string {
                            $f = fn(): self => $this;
                            return $f()->name();
                        }
                    }

                    final class Sheep {
                        use Clones;

                        public function name(): string {
                            return "Dolly";
                        }
                    }',
            ],
            'closureWithConditionalDocblockAndSelfReturnInATrait' => [
                'code' => '<?php
                    trait Clones {
                        public function viaClosure(): object {
                            $f =
                                /** @return ($x is int ? mixed : self) */
                                fn(int|string $x): self => $this;
                            return $f("a");
                        }
                    }

                    final class Sheep {
                        use Clones;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureWithSelfReturnInATraitOfAnEnum' => [
                'code' => '<?php
                    trait Picks {
                        public function viaClosure(): object {
                            $f = fn(): self => $this;
                            $g = fn(): self => self::Hearts;
                            $f();
                            return $g();
                        }
                    }

                    enum Suit {
                        use Picks;

                        case Hearts;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'docblockClosureParamAndTemplatePreservedAcrossTraitUsers' => [
                'code' => '<?php
                    final class Typed {
                        /** @param Closure(int): int $callback */
                        public function run(Closure $callback): void {}

                        /** @param Closure<T>(T): T $callback */
                        public function runGeneric(Closure $callback): void {}
                    }

                    final class Untyped {
                        public function run(Closure $callback): void {}

                        /** @param Closure<T>(T): T $callback */
                        public function runGeneric(Closure $callback): void {}
                    }

                    trait RunsAnnotatedClosures {
                        public function go(): void {
                            $this->runner()->run(
                                /** @param int $q */
                                function ($q): int {
                                    return $q + 1;
                                },
                            );

                            $this->runner()->runGeneric(
                                /**
                                 * @template T
                                 * @param T $v
                                 * @return T
                                 */
                                function ($v) {
                                    return $v;
                                },
                            );
                        }
                    }

                    final class UsesTyped {
                        use RunsAnnotatedClosures;
                        private function runner(): Typed { return new Typed(); }
                    }

                    final class UsesUntyped {
                        use RunsAnnotatedClosures;
                        private function runner(): Untyped { return new Untyped(); }
                    }',
            ],
            'traitConstructorHelperCallDoesNotResetInFlightClosureParamType' => [
                'code' => '<?php
                    trait InitializesWithClosure {
                        public int $a;

                        public function __construct() {
                            $this->run([
                                "a" => $this->helper(),
                                "b" => function ($q): void {
                                    $_ = $q + 1;
                                },
                            ]);
                        }

                        /** @param array{a: int, b: Closure(int): void} $args */
                        private function run(array $args): void {}

                        private function helper(): int {
                            $this->a = 1;
                            return 1;
                        }
                    }

                    final class UsesInitializesWithClosure {
                        use InitializesWithClosure;
                    }',
            ],
            'byRefUseVarUnsetInClosure' => [
                'code' => '<?php
                    function reserve(): Closure {
                        $reserved = str_repeat("x", 10);
                        return function () use (&$reserved): void {
                            $reserved = "";
                            unset($reserved);
                        };
                    }',
            ],
            'byRefUseVar' => [
                'code' => '<?php
                    $doNotContaminate = 123;

                    $test = 123;

                    $testBefore = $test;

                    $testInsideBefore = null;
                    $testInsideAfter = null;

                    $v = function () use (&$test, &$testInsideBefore, &$testInsideAfter, $doNotContaminate): void {
                        $testInsideBefore = $test;
                        $test = "test";
                        $testInsideAfter = $test;

                        $doNotContaminate = "test";
                    };
                ',
                'assertions' => [
                    '$testBefore===' => '123',
                    '$testInsideBefore===' => "'test'|int|null",
                    '$testInsideAfter===' => "'test'|null",
                    '$test===' => "'test'|123",

                    '$doNotContaminate===' => '123',
                ],
            ],
            'byRefUseSelf' => [
                'code' => '<?php
                    $external = random_int(0, 1);

                    $v = function (bool $callMe) use (&$v, $external): void {
                        echo($external.PHP_EOL);
                        if ($callMe) {
                            $v(false);
                        }
                    };

                    $v(true);',
            ],
            'byRefUseVarChangeType' => [
                'code' => '<?php

                    function a(string $arg): int {
                        $v = function() use (&$arg): void {
                            if (is_int($arg)) {
                                echo $arg;
                            }
                            if (random_bytes(1)) {
                                $arg = 123;
                            }
                        };
                        $v();
                        $v();
                        return 0;
                    }

                    a("test");',
            ],
            'inferredArg' => [
                'code' => '<?php
                    $bar = ["foo", "bar"];

                    $bam = array_map(
                        function(string $a) {
                            return $a . "blah";
                        },
                        $bar
                    );',
            ],
            'inferredArgArrowFunction' => [
                'code' => '<?php
                    $bar = ["foo", "bar"];

                    $bam = array_map(
                        fn(string $a) => $a . "blah",
                        $bar
                    );',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'varReturnType' => [
                'code' => '<?php
                    $add_one = function(int $a) : int {
                        return $a + 1;
                    };

                    $a = $add_one(1);',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'varReturnTypeArray' => [
                'code' => '<?php
                    $add_one = fn(int $a) : int => $a + 1;

                    $a = $add_one(1);',
                'assertions' => [
                    '$a' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'correctParamType' => [
                'code' => '<?php
                    $take_string = function(string $s): string { return $s; };
                    $take_string("string");',
            ],
            'arrayMapClosureVar' => [
                'code' => '<?php
                    $mirror = function(int $i) : int { return $i; };
                    $a = array_map($mirror, [1, 2, 3]);',
                'assertions' => [
                    '$a' => 'list{int, int, int}',
                ],
            ],
            'inlineCallableFunction' => [
                'code' => '<?php
                    class A {
                        function bar(): void {
                            function foobar(int $a, int $b): int {
                                return $a > $b ? 1 : 0;
                            }

                            $arr = [5, 4, 3, 1, 2];

                            usort($arr, "fooBar");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['WrongCaseFunction'],
            ],
            'closureSelf' => [
                'code' => '<?php
                    class A
                    {
                        /**
                         * @var self[]
                         */
                        private $subitems;

                        /**
                         * @param self[] $in
                         */
                        public function __construct(array $in = [])
                        {
                            array_map(function(self $i): self { return $i; }, $in);

                            $this->subitems = array_map(
                              function(self $i): self {
                                return $i;
                              },
                              $in
                            );
                        }
                    }

                    new A([new A, new A]);',
            ],
            'arrayMapVariadicClosureArg' => [
                'code' => '<?php
                    $a = array_map(
                        function(int $type, string ...$args):string {
                            return "hello";
                        },
                        [1, 2, 3]
                    );',
            ],
            'variadicClosureArgTakesEveryArgument' => [
                'code' => '<?php
                    /** @param Closure(int, string): bool $c */
                    function takesTwo(Closure $c): void {
                        $c(1, "a");
                    }

                    /** @param Closure(int...): bool $c */
                    function takesAny(Closure $c): void {
                        $c(1, 2);
                    }

                    takesTwo(function (...$a): bool {
                        return $a !== [];
                    });
                    takesAny(function ($a, $b): bool {
                        return $a > $b;
                    });',
            ],
            'returnsTypedClosure' => [
                'code' => '<?php
                    /**
                     * @param Closure(int):int $f
                     * @param Closure(int):int $g
                     *
                     * @return Closure(int):int
                     */
                    function foo(Closure $f, Closure $g) : Closure {
                        return function (int $x) use ($f, $g) : int {
                            return $f($g($x));
                        };
                    }',
            ],
            'returnsTypedClosureArrow' => [
                'code' => '<?php
                    /**
                     * @param Closure(int):int $f
                     * @param Closure(int):int $g
                     *
                     * @return Closure(int):int
                     */
                    function foo(Closure $f, Closure $g) : Closure {
                        return fn(int $x):int => $f($g($x));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'returnsTypedClosureWithClasses' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    class C {}

                    /**
                     * @param Closure(B):A $f
                     * @param Closure(C):B $g
                     *
                     * @return Closure(C):A
                     */
                    function foo(Closure $f, Closure $g) : Closure {
                        return function (C $x) use ($f, $g) : A {
                            return $f($g($x));
                        };
                    }

                    $a = foo(
                        function(B $b) : A { return new A;},
                        function(C $c) : B { return new B;}
                    )(new C);',
                'assertions' => [
                    '$a' => 'A',
                ],
            ],
            'returnsTypedClosureWithSubclassParam' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    class C {}
                    class C2 extends C {}

                    /**
                     * @param Closure(B):A $f
                     * @param Closure(C):B $g
                     *
                     * @return Closure(C2):A
                     */
                    function foo(Closure $f, Closure $g) : Closure {
                        return function (C $x) use ($f, $g) : A {
                            return $f($g($x));
                        };
                    }

                    $a = foo(
                        function(B $b) : A { return new A;},
                        function(C $c) : B { return new B;}
                    )(new C2);',
                'assertions' => [
                    '$a' => 'A',
                ],
            ],
            'returnsTypedClosureWithParentReturn' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    class C {}
                    class A2 extends A {}

                    /**
                     * @param Closure(B):A2 $f
                     * @param Closure(C):B $g
                     *
                     * @return Closure(C):A
                     */
                    function foo(Closure $f, Closure $g) : Closure {
                        return function (C $x) use ($f, $g) : A2 {
                            return $f($g($x));
                        };
                    }

                    $a = foo(
                        function(B $b) : A2 { return new A2;},
                        function(C $c) : B { return new B;}
                    )(new C);',
                'assertions' => [
                    '$a' => 'A',
                ],
            ],
            'inferArrayMapReturnTypeWithoutTypehints' => [
                'code' => '<?php
                    /**
                     * @param array{0:string,1:string}[] $ret
                     * @return array{0:string,1:int}[]
                     */
                    function f(array $ret) : array
                    {
                        return array_map(
                            /**
                             * @param array{0:string,1:string} $row
                             */
                            function (array $row) {
                                return [
                                    strval($row[0]),
                                    intval($row[1]),
                                ];
                            },
                            $ret
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'inferArrayMapReturnTypeWithTypehints' => [
                'code' => '<?php
                    /**
                     * @param array{0:string,1:string}[] $ret
                     * @return array{0:string,1:int}[]
                     */
                    function f(array $ret): array
                    {
                        return array_map(
                            /**
                             * @param array{0:string,1:string} $row
                             */
                            function (array $row): array {
                                return [
                                    strval($row[0]),
                                    intval($row[1]),
                                ];
                            },
                            $ret
                        );
                    }',
            ],
            'invokableProperties' => [
                'code' => '<?php
                    class A {
                        public function __invoke(): bool { return true; }
                    }

                    class C {
                        /** @var A $invokable */
                        private $invokable;

                        public function __construct(A $invokable) {
                            $this->invokable = $invokable;
                        }

                        public function callTheInvokableDirectly(): bool {
                            return ($this->invokable)();
                        }

                        public function callTheInvokableIndirectly(): bool {
                            $r = $this->invokable;
                            return $r();
                        }
                    }',
            ],
            'mirrorCallableParams' => [
                'code' => '<?php
                    namespace NS;
                    use Closure;
                    /** @param Closure(int):bool $c */
                    function acceptsIntToBool(Closure $c): void {}

                    acceptsIntToBool(Closure::fromCallable(function(int $n): bool { return $n > 0; }));',
            ],
            'singleLineClosures' => [
                'code' => '<?php
                    $a = function() : Closure { return function() : string { return "hello"; }; };
                    $b = $a()();',
                'assertions' => [
                    '$a' => 'Closure[pure]():Closure[pure]():string',
                    '$b' => 'string',
                ],
            ],
            'voidReturningArrayMap' => [
                'code' => '<?php
                    array_map(
                        function(int $i) : void {
                            echo $i;
                        },
                        [1, 2, 3]
                    );',
            ],
            'closureFromCallableInvokableNamedClass' => [
                'code' => '<?php
                    namespace NS;
                    use Closure;

                    /** @param Closure(int):bool $c */
                    function acceptsIntToBool(Closure $c): void {}

                    class NamedInvokable {
                        public function __invoke(int $p): bool {
                            return $p > 0;
                        }
                    }

                    acceptsIntToBool(Closure::fromCallable(new NamedInvokable));',
            ],
            'closureFromCallableInvokableAnonymousClass' => [
                'code' => '<?php
                    namespace NS;
                    use Closure;

                    /** @param Closure(int):bool $c */
                    function acceptsIntToBool(Closure $c): void {}

                    $anonInvokable = new class {
                        public function __invoke(int $p):bool {
                            return $p > 0;
                        }
                    };

                    acceptsIntToBool(Closure::fromCallable($anonInvokable));',
            ],
            'publicCallableFromInside' => [
                'code' => '<?php
                    class Base  {
                        public function publicMethod() : void {}
                    }

                    class Example extends Base {
                        public function test() : Closure {
                            return Closure::fromCallable([$this, "publicMethod"]);
                        }
                    }',
            ],
            'protectedCallableFromInside' => [
                'code' => '<?php
                    class Base  {
                        protected function protectedMethod() : void {}
                    }

                    class Example extends Base {
                        public function test() : Closure {
                            return Closure::fromCallable([$this, "protectedMethod"]);
                        }
                    }',
            ],
            'closureFromCallableNamedFunction' => [
                'code' => '<?php
                    $closure = Closure::fromCallable("strlen");
                ',
                'assertions' => [
                    '$closure' => 'Closure[pure](string):int<0, max>',
                ],
            ],
            'allowClosureWithNarrowerReturn' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    /**
                     * @param Closure():A $x
                     */
                    function accept_closure($x) : void {
                        $x();
                    }
                    accept_closure(
                        function () : B {
                            return new B();
                        }
                    );',
            ],
            'allowCallableWithWiderParam' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    /**
                     * @param Closure(B $a):A $x
                     */
                    function accept_closure($x) : void {
                        $x(new B());
                    }
                    accept_closure(
                        function (A $a) : A {
                            return $a;
                        }
                    );',
            ],
            'allowCallableWithOptionalArg' => [
                'code' => '<?php
                    /**
                     * @param Closure():int $x
                     */
                    function accept_closure($x) : void {
                        $x();
                    }
                    accept_closure(
                        function (int $x = 5) : int {
                            return $x;
                        }
                    );',
            ],
            'refineCallableTypeWithTypehint' => [
                'code' => '<?php
                    /** @param string[][] $arr */
                    function foo(array $arr) : void {
                        array_map(
                            function(array $a) {
                                return reset($a);
                            },
                            $arr
                        );
                    }',
            ],
            'refineCallableTypeWithoutTypehint' => [
                'code' => '<?php
                    /** @param string[][] $arr */
                    function foo(array $arr) : void {
                        array_map(
                            function($a) {
                                return reset($a);
                            },
                            $arr
                        );
                    }',
            ],
            'inferGeneratorReturnType' => [
                'code' => '<?php
                    function accept(Generator $gen): void {}

                    accept(
                        (function() {
                            yield;
                            return 42;
                        })()
                    );',
            ],
            'callingInvokeOnClosureIsSameAsCallingDirectly' => [
                'code' => '<?php
                    class A {
                        /** @var Closure(int):int */
                        private Closure $a;

                        public function __construct() {
                            $this->a = fn(int $a) : int => $a + 5;
                        }

                        public function invoker(int $b) : int {
                            return $this->a->__invoke($b);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'annotateShortClosureReturn' => [
                'code' => '<?php
                    /** @psalm-suppress MissingReturnType */
                    function returnsBool() { return true; }
                    $a = fn() : bool => /** @var bool */ returnsBool();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'rememberParentAssertions' => [
                'code' => '<?php
                    class A {
                        public ?A $a = null;
                        public function foo() : void {}
                    }

                    function doFoo(A $a): void {
                        if ($a->a instanceof A) {
                            function () use ($a): void {
                                $a->a->foo();
                            };
                        }
                    }',
            ],
            'CallableWithArrayMap' => [
                'code' => '<?php
                    /**
                     * @psalm-template T
                     * @param class-string<T> $className
                     * @return callable(...mixed):T
                     */
                    function maker(string $className) {
                       return function(...$args) use ($className) {
                          /** @psalm-suppress MixedMethodCall */
                          return new $className(...$args);
                       };
                    }
                    $maker = maker(stdClass::class);
                    $result = array_map($maker, ["abc"]);',
                'assertions' => [
                    '$result' => 'list{stdClass}',
                ],
            ],
            'templateShenanigans' => [
                'code' => '<?php
                    class inner {}
                    class b {
                        public inner $key;

                        public function __construct() {
                            $this->key = new inner;
                        }
                    }

                    /**
                     * @template-covariant TKey as array-key
                     * @template TValue as b
                     */
                    class a {
                        /**
                         * @template TMappedValue
                         *
                         * @param (\Closure(TValue): TMappedValue)|true $callback Callback or null
                         *
                         * @return list<$callback is true ? array : TMappedValue>
                         */
                        public function toArray1(Closure|true $callback): array {
                            return [];
                        }
                        /**
                         * @template TMappedValue
                         * @template T as (\Closure(TValue): TMappedValue)
                         *
                         * @param T $callback Callback or null
                         *
                         * @return list<TMappedValue>
                         */
                        public function toArray2(Closure $callback): array {
                            return [];
                        }
                        /**
                         * @template TMappedValue
                         *
                         * @param (\Closure(TValue): TMappedValue) $callback Callback or null
                         *
                         * @return list<TMappedValue>
                         */
                        public function toArray3(Closure $callback): array {
                            return [];
                        }
                    }

                    $a = (new a)->toArray1(static fn ($obj) => $obj->key);

                    $b = (new a)->toArray2(static fn ($obj) => $obj->key);

                    $c = (new a)->toArray3(static fn ($obj) => $obj->key);',

                'assertions' => [
                    '$a===' => 'list<inner>',
                    '$b===' => 'list<inner>',
                    '$c===' => 'list<inner>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'CallableWithArrayReduce' => [
                'code' => '<?php
                    /**
                     * @return callable(int, int): int
                     */
                    function maker() {
                       return function(int $sum, int $e) {
                          return $sum + $e;
                       };
                    }
                    $maker = maker();
                    $result = array_reduce([1, 2, 3], $maker, 0);',
                'assertions' => [
                    '$result' => 'int',
                ],
            ],
            'FirstClassCallable:StringStaticMethod' => [
                'code' => '<?php
                    class C {
                        public static function sm(int $i): string {
                            return (string) $i;
                        }

                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        public static function id($value) {
                            return $value;
                        }
                    }

                    $closure = "C::sm"(...);
                    $result = $closure(1);
                    $namespaced = "\\C::sm"(...);
                    $other_case = "c::SM"(...);
                    $generic = "C::id"(...);',
                'assertions' => [
                    '$closure' => 'Closure[impure](int):string',
                    '$result' => 'string',
                    '$namespaced' => 'Closure[impure](int):string',
                    '$other_case' => 'Closure[impure](int):string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:StringStaticMethodOfAliasedClass' => [
                'code' => '<?php
                    class C {
                        public static function sm(int $i): string {
                            return (string) $i;
                        }
                    }

                    class_alias(C::class, "Alias");

                    $closure = "Alias::sm"(...);',
                'assertions' => [
                    '$closure' => 'Closure[impure](int):string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:UndefinedStringStaticMethod' => [
                'code' => '<?php
                    class C {}

                    $closure = "C::missing"(...);',
                'assertions' => [
                    '$closure' => 'Closure[impure]',
                ],
                'ignored_issues' => ['InvalidFunctionCall', 'UndefinedMethod'],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:NamedFunction:is_int' => [
                'code' => '<?php
                    $closure = is_int(...);
                    $result = $closure(1);
                ',
                'assertions' => [
                    '$closure' => 'Closure[pure](mixed):bool',
                    '$result' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:NamedFunction:strlen' => [
                'code' => '<?php
                    $closure = strlen(...);
                    $result = $closure("test");
                ',
                'assertions' => [
                    '$closure' => 'Closure[pure](string):int<0, max>',
                    '$result' => 'int<1, max>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:NamedFunction:SignatureTakingTheArguments' => [
                'code' => '<?php
                    function query(mixed $query): void {
                        $closure = pg_query(...);
                        $closure($query);
                        $closure("SELECT 1");
                    }

                    $compare = version_compare(...);
                    $order = $compare("5.0.0", "7.0.0");
                    $is_equal = $compare("5.0.0", "7.0.0", "==");',
                'assertions' => [
                    '$order' => 'int',
                    '$is_equal' => 'bool',
                ],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:NamedFunction:SignatureTakingTheArgumentsOfACallback' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<string> $versions */
                    function sortVersions(array $versions): void {
                        usort($versions, version_compare(...));
                        usort($versions, 'version_compare');
                        $compare = version_compare(...);
                        usort($versions, $compare);
                    }

                    /** @param callable(string, array<string, string>): string $replacer */
                    function replace(callable $replacer): string {
                        return $replacer("a", ["a" => "b"]);
                    }

                    function replaceAll(): string {
                        $replacer = strtr(...);
                        return replace($replacer) . replace(strtr(...)) . replace('strtr');
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:InheritedReturnType' => [
                'code' => '<?php
                    interface Counter {
                        /** @return positive-int */
                        public function count();
                    }

                    final class Items implements Counter {
                        #[Override]
                        public function count() {
                            return 1;
                        }
                    }

                    $items = new Items();
                    $count = $items->count(...);
                    $result = $count();',
                'assertions' => [
                    '$count===' => 'Closure[impure]():int<1, max>',
                    '$result' => 'int<1, max>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:DynamicMethodName:InheritedReturnType' => [
                'code' => '<?php
                    interface Counter {
                        /** @return positive-int */
                        public function count();

                        /** @return positive-int */
                        public static function total();
                    }

                    final class Items implements Counter {
                        #[Override]
                        public function count() {
                            return 1;
                        }

                        #[Override]
                        public static function total() {
                            return 1;
                        }
                    }

                    $items = new Items();
                    $count = $items->{"count"}(...);
                    $total = Items::{"total"}(...);',
                'assertions' => [
                    '$count===' => 'Closure[impure]():int<1, max>',
                    '$total===' => 'Closure[impure]():int<1, max>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:InheritedStaticReturnType' => [
                'code' => '<?php
                    class Items {
                        /** @return static */
                        public function make() {
                            return $this;
                        }
                    }

                    final class SubItems extends Items {
                        #[Override]
                        public function make() {
                            return $this;
                        }
                    }

                    $items = new SubItems();
                    $make = $items->make(...);
                    $result = $make();',
                'assertions' => [
                    '$make===' => 'Closure[impure]():SubItems',
                    '$result' => 'SubItems',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:InheritedReturnTypeKeepsTheOwnParameters' => [
                'code' => '<?php
                    interface Counter {
                        /** @return positive-int */
                        public function count();
                    }

                    final class Items implements Counter {
                        #[Override]
                        public function count(int $step = 1) {
                            return 1;
                        }
                    }

                    $count = (new Items())->count(...);
                    $result = $count(5);',
                'assertions' => [
                    '$count===' => 'Closure[impure](int=):int<1, max>',
                    '$result' => 'int<1, max>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:InheritedParameterType' => [
                'code' => '<?php
                    interface Sink {
                        /** @param positive-int $count */
                        public function take($count): void;
                    }

                    final class Box implements Sink {
                        #[Override]
                        public function take($count): void {
                        }
                    }

                    $take = (new Box())->take(...);',
                'assertions' => [
                    '$take===' => 'Closure[impure](int<1, max>):void',
                ],
                'ignored_issues' => ['MissingParamType'],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:InheritedTemplate' => [
                'code' => '<?php
                    interface Identity {
                        /**
                         * @template T
                         * @param T $x
                         * @return T
                         */
                        public function id($x);
                    }

                    final class Same implements Identity {
                        #[Override]
                        public function id($x) {
                            return $x;
                        }
                    }

                    $same = new Same();
                    $id = $same->id(...);
                    $result = $id("s");',
                'assertions' => [
                    '$id===' => 'Closure[impure](mixed):mixed',
                    '$result' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:UserDefined' => [
                'code' => '<?php
                    class Test {
                        public function __construct(private readonly string $string) {
                        }

                        public function length(): int {
                            return strlen($this->string);
                        }
                    }
                    $test = new Test("test");
                    $closure = $test->length(...);
                    $length = $closure();
                ',
                'assertions' => [
                    '$length' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:Expr' => [
                'code' => '<?php
                    class Test {
                        public function __construct(private readonly string $string) {
                        }

                        public function length(): int {
                            return strlen($this->string);
                        }
                    }
                    $test = new Test("test");
                    $method_name = "length";
                    $closure = $test->$method_name(...);
                    $length = $closure();
                ',
                'assertions' => [
                    '$length' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:BuiltIn' => [
                'code' => '<?php
                    $queue = new \SplQueue;
                    $closure = $queue->count(...);
                    $count = $closure();
                ',
                'assertions' => [
                    '$count' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:StaticMethod' => [
                'code' => '<?php
                    class Test {
                        public static function length(string $param): int {
                            return strlen($param);
                        }
                    }
                    $closure = Test::length(...);
                    $length = $closure("test");
                ',
                'assertions' => [
                    '$length' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:StaticMethod:Expr' => [
                'code' => '<?php
                    class Test {
                        public static function length(string $param): int {
                            return strlen($param);
                        }
                    }
                    $method_name = "length";
                    $closure = Test::$method_name(...);
                    $length = $closure("test");
                ',
                'assertions' => [
                    '$length' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InvokableObject' => [
                'code' => '<?php
                    class Test {
                        public function __invoke(string $param): int {
                            return strlen($param);
                        }
                    }
                    $test = new Test();
                    $closure = $test(...);
                    $length = $closure("test");
                ',
                'assertions' => [
                    '$length' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:FromClosure' => [
                'code' => '<?php
                    $closure = fn (string $string): int => strlen($string);
                    $closure = $closure(...);
                ',
                'assertions' => [
                    '$closure' => 'Closure[pure](string):int<0, max>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InvokeOfACallable' => [
                'code' => '<?php
                    /**
                     * @param callable-object(int):string $object
                     * @param callable-object $unknown
                     * @param Closure(int):string $closure
                     * @return array{Closure, Closure, Closure}
                     */
                    function f(object $object, object $unknown, Closure $closure): array {
                        $of_object = $object->__invoke(...);
                        /** @psalm-check-type-exact $of_object = Closure(int):string */;
                        $of_unknown = $unknown->__invoke(...);
                        /** @psalm-check-type-exact $of_unknown = Closure */;
                        $of_closure = $closure->__invoke(...);
                        /** @psalm-check-type-exact $of_closure = Closure(int):string */;

                        return [$of_object, $of_unknown, $of_closure];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:MethodOfALaterMemberOfAnIntersection' => [
                'code' => '<?php
                    interface I {}

                    interface A {
                        public function run(int $i): string;
                    }

                    /** @param I&A $a */
                    function f(object $a): Closure {
                        $run = $a->run(...);
                        /** @psalm-check-type-exact $run = Closure(int):string */;

                        return $run;
                    }

                    /** @param I&callable-object(int):string $a */
                    function g(object $a): Closure {
                        $invoke = $a->__invoke(...);
                        /** @psalm-check-type-exact $invoke = Closure(int):string */;

                        return $invoke;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:MethodOfAClassThatClassExistsFound' => [
                'code' => '<?php
                    function f(object $o): ?Closure {
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            $run = $o->run(...);
                            /** @psalm-check-type-exact $run = Closure */;

                            return $run;
                        }

                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:MagicInstanceMethod' => [
                'code' => '<?php
                    /**
                     * @method int length()
                     */
                    class Test {
                        public function __construct(private readonly string $string) {
                        }

                        public function __call(string $name, array $args): mixed {
                            return match ($name) {
                                "length" => strlen($this->string),
                                default => throw new \Error("Undefined method"),
                            };
                        }
                    }
                    $test = new Test("test");
                    $closure = $test->length(...);
                    $length = $closure();
                ',
                'assertions' => [
                    '$length' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:MagicStaticMethod' => [
                'code' => '<?php
                    /**
                     * @method static int length(string $length)
                     */
                    class Test {
                        public static function __callStatic(string $name, array $args): mixed {
                            return match ($name) {
                                "length" => strlen((string) $args[0]),
                                default => throw new \Error("Undefined method"),
                            };
                        }
                    }
                    $closure = Test::length(...);
                    $length = $closure("test");
                ',
                'assertions' => [
                    '$length' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:ParentMagicInstanceMethod' => [
                'code' => '<?php
                    /** @method string has(string $s) */
                    class Base {
                        public function __call(string $name, array $args): string { return "x"; }
                    }
                    final class Child extends Base {
                        public function test(): void {
                            $fcc = parent::has(...);
                            /** @psalm-check-type-exact $fcc = Closure(string):string */;
                        }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InheritedMagicStaticMethod' => [
                'code' => '<?php
                    class ParentClass {
                        public static function __callStatic(string $name, array $args): int { return 1; }
                    }
                    final class Child extends ParentClass {}
                    $c = Child::foo(...);
                ',
                'assertions' => [
                    '$c===' => 'Closure[impure]:int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            // guard: these run on `$this`, or name the class that implements the method
            'FirstClassCallable:InstanceAndAbstractMethodsThroughSelfStaticAndParent' => [
                'code' => '<?php
                    abstract class Base {
                        public function length(): int { return 1; }
                        abstract public static function size(): int;
                        /** @return list<Closure> */
                        public static function sizes(): array { return [static::size(...)]; }
                    }
                    final class Child extends Base {
                        public static function size(): int { return 1; }
                        /** @return list<Closure> */
                        public function all(): array {
                            return [
                                self::length(...),
                                static::length(...),
                                parent::length(...),
                                Base::length(...),
                                self::size(...),
                            ];
                        }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            // guard: the capabilities of an inherited __callStatic are read from its declaring class
            'FirstClassCallable:InheritedPureMagicStaticMethod' => [
                'code' => '<?php
                    abstract class Facade {
                        /** @psalm-pure */
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }
                    }
                    final class Encrypter extends Facade {}

                    $closure = Encrypter::encrypt(...);
                ',
                'assertions' => [
                    '$closure' => 'Closure[pure]:mixed',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InheritedStaticMethod:LiteralExpr' => [
                'code' => '<?php
                    class ParentClass {
                        public static function inherited(string $s): int { return strlen($s); }
                    }
                    final class Child extends ParentClass {}
                    $c = Child::{"inherited"}(...);
                ',
                'assertions' => [
                    '$c===' => 'Closure[impure](string):int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InheritedInstanceMethod:LiteralExpr' => [
                'code' => '<?php
                    class ParentClass {
                        public function inherited(string $s): int { return strlen($s); }
                    }
                    final class Child extends ParentClass {}
                    $c = (new Child)->{"inherited"}(...);
                ',
                'assertions' => [
                    '$c===' => 'Closure[impure](string):int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InheritedStaticMethod' => [
                'code' => '<?php

                    abstract class A
                    {
                        public static function foo(int $i): string
                        {
                            return (string) $i;
                        }
                    }

                    class C extends A {}

                    /** @param \Closure(int):string $_ */
                    function takesIntToString(\Closure $_): void {}

                    takesIntToString(C::foo(...));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InheritedStaticMethodWithStaticTypeParameter' => [
                'code' => '<?php

                    /** @template T */
                    class Holder
                    {
                        /** @param T $value */
                        public function __construct(public $value) {}
                    }

                    abstract class A
                    {
                        final public function __construct(public int $i) {}

                        /** @return Holder<static> */
                        public static function create(int $i): Holder
                        {
                            return new Holder(new static($i));
                        }
                    }

                    class C extends A {}

                    /** @param \Closure(int):Holder<C> $_ */
                    function takesIntToHolder(\Closure $_): void {}

                    takesIntToHolder(C::create(...));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:WithArrayMap' => [
                'code' => '<?php
                    $array = [1, 2, 3];
                    $closure = fn (int $value): int => $value * $value;
                    $result1 = array_map((new \SplQueue())->enqueue(...), $array);
                    $result2 = array_map(strval(...), $array);
                    $result3 = array_map($closure(...), $array);
                ',
                'assertions' => [
                    '$result1' => 'list{null, null, null}',
                    '$result2' => 'list{string, string, string}',
                    '$result3' => 'list{int, int, int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:array_map' => [
                'code' => '<?php call_user_func(array_map(...), intval(...), ["1"]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:AssignmentVisitorMap' => [
                'code' => '<?php
                    class Test {
                        /** @var list<\Closure():void> */
                        public array $handlers = [];

                        public function register(): void {
                            foreach ([1, 2, 3] as $index) {
                                $this->push($this->handler(...));
                            }
                        }

                        /**
                         * @param Closure():void $closure
                         * @return void
                         */
                        private function push(\Closure $closure): void {
                            $this->handlers[] = $closure;
                        }

                        private function handler(): void {
                        }
                    }

                    $test = new Test();
                    $test->register();
                    $handlers = $test->handlers;
                ',
                'assertions' => [
                    '$handlers' => 'list<Closure[impure]():void>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:Method:Asserted' => [
                'code' => '<?php
                    $r = false;
                    /** @var object $o */;
                    /** @var string $m */;
                    if (method_exists($o, $m)) {
                        $r = $o->$m(...);
                    }
                ',
                'assertions' => [
                    '$r===' => 'Closure[impure]|false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:ClassTemplatesAndStatic' => [
                'code' => '<?php
                    class Model {}

                    /** @template TModel of Model */
                    final class Builder {
                        /** @return Builder<TModel> */
                        public function has(string $relation): self { return $this; }

                        /** @param TModel $model */
                        public function save(Model $model): void {}
                    }

                    /** @template T */
                    class Collection {
                        public function filter(): static { return $this; }
                    }

                    /** @extends Collection<int> */
                    final class FinalCollection extends Collection {}

                    /** @var Builder<Model> $builder */;
                    /** @var Collection<int> $collection */;
                    /** @var FinalCollection $final_collection */;
                    $has = $builder->has(...);
                    $save = $builder->save(...);
                    $filter = $collection->filter(...);
                    $final_filter = $final_collection->filter(...);
                ',
                'assertions' => [
                    '$has===' => 'Closure[impure](string):Builder<Model>',
                    '$save===' => 'Closure[impure](Model):void',
                    '$filter===' => 'Closure[impure]():Collection<int>',
                    '$final_filter===' => 'Closure[impure]():FinalCollection',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:MethodTemplatesStandForTheirBounds' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /**
                         * @template U
                         * @param callable(T): U $f
                         * @return list<U>
                         */
                        public function map(callable $f): array { return array_map($f, $this->items); }

                        /**
                         * @template U of T
                         * @param U $u
                         * @return list<U>
                         */
                        public function wrap(mixed $u): array { return [$u]; }

                        /**
                         * @template V
                         * @param V $v
                         * @return list<V>
                         */
                        public static function listOf(mixed $v): array { return [$v]; }
                    }

                    /** @var Coll<int> $coll */;
                    $map = $coll->map(...);
                    $mapped = $map(fn(int $i): string => (string) $i);
                    $wrap = $coll->wrap(...);
                    $wrapped = $wrap(5);
                    $list_of = Coll::listOf(...);
                    $mapped_direct = $coll->map(fn(int $i): string => (string) $i);
                    $wrapped_direct = $coll->wrap(5);
                ',
                'assertions' => [
                    '$map===' => 'Closure[impure](callable[impure](int):mixed):list<mixed>',
                    '$mapped===' => 'list<decimal-int-string>',
                    '$mapped_direct===' => 'list<decimal-int-string>',
                    '$wrap===' => 'Closure[impure](int):list<int>',
                    '$wrapped===' => 'list<5>',
                    '$wrapped_direct===' => 'list<5>',
                    '$list_of===' => 'Closure[impure](mixed):list<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:StaticMethod:PassedToTemplatedCallableParam' => [
                'code' => '<?php
                    final class Util {
                        /**
                         * @template V
                         * @param V $v
                         * @return list<V>
                         */
                        public static function listOf(mixed $v): array { return [$v]; }
                    }

                    /**
                     * @template A
                     * @template B
                     * @param list<A> $list
                     * @param callable(A):B $f
                     * @return list<B>
                     */
                    function mapList(array $list, callable $f): array { return array_map($f, $list); }

                    /** @var list<int> $ints */;
                    $mapped = mapList($ints, Util::listOf(...));
                ',
                'assertions' => [
                    '$mapped===' => 'list<list<int>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:ClassStringMethodTemplateBoundByArrayMap' => [
                'code' => '<?php
                    final class Factory {
                        /**
                         * @template TObj of object
                         * @param class-string<TObj> $cls
                         * @return TObj
                         * @psalm-suppress MixedMethodCall
                         */
                        public function make(string $cls): object {
                            return new $cls();
                        }
                    }

                    /**
                     * @param list<class-string<ArrayObject>> $classes
                     * @return list<ArrayObject>
                     */
                    function makeAll(Factory $factory, array $classes): array {
                        return array_map($factory->make(...), $classes);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:NestedMethodTemplatesBoundByArrayMap' => [
                'code' => '<?php
                    final class Util {
                        /**
                         * @template V
                         * @param array<array-key, V> $elements
                         * @return list<V>
                         */
                        public static function listOf(array $elements): array { return array_values($elements); }

                        /**
                         * @template V
                         * @param list<V> $elements
                         * @return list<V>
                         */
                        public function instanceListOf(array $elements): array { return $elements; }
                    }

                    /** @var list<non-empty-list<int>> $chunks */;
                    $util = new Util();
                    $static_mapped = array_map(Util::listOf(...), $chunks);
                    $instance_mapped = array_map($util->instanceListOf(...), $chunks);
                ',
                'assertions' => [
                    '$static_mapped===' => 'list<list<int>>',
                    '$instance_mapped===' => 'list<list<int>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureWithANestedTemplateOfTheEnclosingFunctionPassedToArrayMap' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<list<T>> $rows
                     * @param T $fallback
                     * @return list<T>
                     */
                    function firsts(array $rows, $fallback): array {
                        $firsts = array_map(
                            /** @param list<T> $row */
                            function (array $row) use ($fallback) {
                                return $row[0] ?? $fallback;
                            },
                            $rows,
                        );
                        /** @psalm-check-type-exact $firsts = list<T> */;

                        return $firsts;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:GenericMethodPassedToACallOfItself' => [
                'code' => '<?php
                    /** @template T */
                    final class Vec {
                        /** @param array<array-key, T> $elements */
                        public function __construct(private array $elements) {}

                        /**
                         * @template Ts
                         * @param array<array-key, Ts> $elements
                         * @return Vec<Ts>
                         * @psalm-mutation-free
                         */
                        public function fromArray(array $elements): Vec { return new self($elements); }

                        /** @return list<T> */
                        public function toArray(): array { return array_values($this->elements); }

                        /**
                         * @param positive-int $size
                         * @return Vec<Vec<T>>
                         */
                        public function chunk(int $size): Vec {
                            return $this->fromArray(
                                array_map($this->fromArray(...), array_chunk($this->toArray(), $size)),
                            );
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:MethodTemplatesBoundByArrayMap' => [
                'code' => '<?php
                    final class Util {
                        /**
                         * @template V
                         * @param V $v
                         * @return list<V>
                         */
                        public static function listOf(mixed $v): array { return [$v]; }

                        /**
                         * @template V
                         * @param V $v
                         * @return list<V>
                         */
                        public function instanceListOf(mixed $v): array { return [$v]; }
                    }

                    /** @var list<int> $ints */;
                    $util = new Util();
                    $static_mapped = array_map(Util::listOf(...), $ints);
                    $instance_mapped = array_map($util->instanceListOf(...), $ints);
                ',
                'assertions' => [
                    '$static_mapped===' => 'list<list<int>>',
                    '$instance_mapped===' => 'list<list<int>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:MethodTemplatesBoundWhenTheArgumentEscapes' => [
                'code' => '<?php
                    final class O {
                        /**
                         * @template T
                         * @param T $t
                         * @return T
                         */
                        public function ident(mixed $t): mixed { return $t; }
                    }

                    /**
                     * @template F
                     * @param F $f
                     * @return F
                     */
                    function tap(mixed $f): mixed { return $f; }

                    $o = new O();
                    $t = tap($o->ident(...));
                    $t(5);
                ',
                'assertions' => [
                    '$t===' => 'Closure[impure](mixed):mixed',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:ChainedMethodTemplateBounds' => [
                'code' => '<?php
                    final class Model {}

                    /** @template T of Model */
                    final class Container {
                        /**
                         * @template U of T
                         * @template V of U
                         * @param V $value
                         * @return V
                         */
                        public function identity(Model $value): Model { return $value; }

                        /**
                         * @template A
                         * @template B of A
                         * @param A $a
                         * @param B $b
                         * @return list<B>
                         */
                        public static function chained(mixed $a, mixed $b): array { return [$b]; }
                    }

                    /** @var Container<Model> $container */;
                    $identity = $container->identity(...);
                    $model = $identity(new Model());
                    $chained = Container::chained(...);
                    $list = $chained(1, 2);
                ',
                'assertions' => [
                    '$identity===' => 'Closure[impure](Model):Model',
                    '$model===' => 'Model',
                    '$chained===' => 'Closure[impure](mixed, mixed):list<mixed>',
                    '$list===' => 'list<2>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:UnresolvedClassTemplates' => [
                'code' => '<?php
                    /** @template T of scalar */
                    final class Box {
                        /** @param T $v */
                        public function __construct(private mixed $v) {}

                        /** @return T */
                        public function get(): mixed { return $this->v; }

                        /** @return Closure():T */
                        public function getter(): Closure { return $this->get(...); }
                    }

                    /**
                     * @template T of scalar
                     * @param Box<T> $box
                     * @return Closure():T
                     */
                    function getter(Box $box): Closure {
                        return $box->get(...);
                    }

                    /** @var Box $raw */;
                    $raw_get = $raw->get(...);
                ',
                'assertions' => [
                    '$raw_get===' => 'Closure[read-props]():scalar',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:InheritedTemplatesAndInterface' => [
                'code' => '<?php
                    /** @template T */
                    class Collection {
                        /** @return T */
                        public function first(): mixed { throw new Exception(); }
                    }

                    /** @extends Collection<string> */
                    final class Strings extends Collection {}

                    /** @template T */
                    interface Repository {
                        /** @return T */
                        public function find(int $id): mixed;

                        public function fresh(): static;
                    }

                    /** @var Strings $strings */;
                    /** @var Repository<int> $repository */;
                    $first = $strings->first(...);
                    $find = $repository->find(...);
                    $fresh = $repository->fresh(...);
                ',
                'assertions' => [
                    '$first===' => 'Closure[impure]():string',
                    '$find===' => 'Closure[impure](int):int',
                    '$fresh===' => 'Closure[impure]():Repository<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:PassedToTemplatedCallableParam' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @return T */
                        public function get(): mixed { throw new Exception(); }

                        /**
                         * @template U
                         * @param U $u
                         * @return list<U>
                         */
                        public function wrap(mixed $u): array { return [$u]; }
                    }

                    /**
                     * @template R
                     * @param callable():R $f
                     * @return R
                     */
                    function call(callable $f): mixed { return $f(); }

                    /**
                     * @template A
                     * @template B
                     * @param list<A> $list
                     * @param callable(A):B $f
                     * @return list<B>
                     */
                    function mapList(array $list, callable $f): array { return array_map($f, $list); }

                    /** @var Box<int> $box */;
                    /** @var list<int> $ints */;
                    $result = call($box->get(...));
                    $lists = mapList($ints, $box->wrap(...));
                ',
                'assertions' => [
                    '$result===' => 'int',
                    '$lists===' => 'list<list<int>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethod:LiteralName' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @return T */
                        public function get(): mixed { throw new Exception(); }
                    }

                    /** @var Box<int> $box */;
                    $get = $box->{"get"}(...);
                ',
                'assertions' => [
                    '$get===' => 'Closure[impure]():int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:StaticMethod:ClassTemplatesAndStatic' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Collection {
                        /** @return T */
                        public static function one(): mixed { throw new Exception(); }

                        public static function make(): static { throw new Exception(); }
                    }

                    /** @extends Collection<int> */
                    class Ints extends Collection {
                        public function test(): void {
                            $static_make = static::make(...);
                            /** @psalm-check-type-exact $static_make = Closure():(Ints&static) */;
                            $self_make = self::make(...);
                            /** @psalm-check-type-exact $self_make = Closure():(Ints&static) */;
                            $parent_one = parent::one(...);
                            /** @psalm-check-type-exact $parent_one = Closure():int */;
                        }
                    }

                    final class FinalInts extends Ints {}

                    $one = Ints::one(...);
                    $literal_one = Ints::{"one"}(...);
                    $make = Ints::make(...);
                    $final_make = FinalInts::make(...);
                ',
                'assertions' => [
                    '$one===' => 'Closure[impure]():int',
                    '$literal_one===' => 'Closure[impure]():int',
                    '$make===' => 'Closure[impure]():Ints',
                    '$final_make===' => 'Closure[impure]():FinalInts',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:MixinAndPseudoMethods' => [
                'code' => '<?php
                    /** @template T */
                    final class Inner {
                        /** @return T */
                        public function get(): mixed { throw new Exception(); }

                        /** @param T $t */
                        public function put(mixed $t): void {}
                    }

                    /**
                     * @template T
                     * @mixin Inner<T>
                     */
                    final class Outer {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /**
                     * @template T
                     * @method T pseudoGet()
                     * @method static T pseudoOne()
                     */
                    class Magic {
                        public function __call(string $name, array $args): mixed { return null; }
                        public static function __callStatic(string $name, array $args): mixed { return null; }
                    }

                    /** @extends Magic<int> */
                    final class IntMagic extends Magic {}

                    /** @var Outer<float> $outer */;
                    /** @var IntMagic $magic */;
                    $mixin_get = $outer->get(...);
                    $mixin_put = $outer->put(...);
                    $pseudo_get = $magic->pseudoGet(...);
                    $pseudo_one = IntMagic::pseudoOne(...);
                ',
                'assertions' => [
                    '$mixin_get===' => 'Closure[impure]():float',
                    '$mixin_put===' => 'Closure[impure](float):void',
                    '$pseudo_get===' => 'Closure[impure]():int',
                    '$pseudo_one===' => 'Closure[impure]():int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InheritedMethodReturningParent' => [
                'code' => '<?php
                    class Base {}

                    class A extends Base {
                        public function m(): parent { return new Base; }

                        /** @return list<parent> */
                        public function l(): array { return [new Base]; }
                    }

                    final class B extends A {}

                    /** @var B $b */;
                    $direct = $b->m();
                    $fcc = $b->m(...);
                    $literal = $b->{"m"}(...);
                    $literal_list = $b->{"l"}(...);
                ',
                'assertions' => [
                    '$direct===' => 'Base',
                    '$fcc===' => 'Closure[impure]():Base',
                    '$literal===' => 'Closure[impure]():Base',
                    '$literal_list===' => 'Closure[impure]():list<Base>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:ComparedToAMixedValue' => [
                'code' => <<<'PHP'
                    <?php
                        function useIt(mixed $x, Closure $callback): void {
                            if ($x === $callback(...)) {
                                $x();
                            }
                        }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'arrowFunctionReturnsNeverImplicitly' => [
                'code' => '<?php
                    $bar = ["foo", "bar"];

                    $bam = array_map(
                        fn(string $a) => throw new Exception($a),
                        $bar
                    );',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrowFunctionReturnsNeverExplicitly' => [
                'code' => '<?php
                    $bar = ["foo", "bar"];

                    $bam = array_map(
                        /** @return never */
                        fn(string $a) => die(),
                        $bar
                    );',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unknownFirstClassCallable' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedFunction */
                    unknown(...);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'reconcileClosure' => [
                'code' => '<?php
                    /**
                    * @param Closure|callable-string $callable
                    */
                    function use_callable($callable) : void
                    {
                    }

                    /**
                    * @param Closure|string $var
                    */
                    function test($var) : void
                    {
                        if (is_callable($var))
                            use_callable($var);
                        else
                            echo $var;  // $var should be string, instead it\'s considered to be Closure|string.
                    }',
            ],
            'classExistsInOuterScopeOfArrowFunction' => [
                'code' => <<<'PHP'
                    <?php
                    if (class_exists(Foo::class)) {
                        /** @return mixed */
                        fn() => Foo::bar(23, []);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'classExistsInOuterScopeOfAClosure' => [
                'code' => <<<'PHP'
                    <?php
                    if (class_exists(Foo::class)) {
                        /** @return mixed */
                        function () {
                            return Foo::bar(23, []);
                        };
                    }
                    PHP,
            ],
            'functionExistsInOuterScopeOfClosures' => [
                'code' => '<?php
                    function f(): void {
                        if (function_exists("guarded_function")) {
                            $arrow = fn(): mixed => guarded_function();
                            $closure = function (): mixed {
                                return guarded_function();
                            };
                            $arrow();
                            $closure();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variableOfExtractInAnArrowFunction' => [
                'code' => '<?php
                    function f(array $values): Closure {
                        extract($values);

                        return fn(): mixed => $extracted;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'superGlobalInAnArrowFunctionAfterExtract' => [
                'code' => '<?php
                    function f(array $values): Closure {
                        extract($values);

                        return fn(): int => count($_GET);
                    }',
            ],
            'returnByReferenceVariableInClosure' => [
                'code' => '<?php
                    function &(): int {
                        /** @var int $x */
                        static $x = 1;
                        return $x;
                    };
                ',
            ],
            'returnByReferenceVariableInShortClosure' => [
                'code' => '<?php
                    fn &(int &$x): int => $x;
                ',
            ],
            'arrowFunctionArg' => [
                'code' => '<?php
                /** @var array<string,array{o:int, s:array<int, string>}> $existingIssue */
                array_reduce(
                    $existingIssue,
                    /**
                     * @param array{o:int, s:array<int, string>} $existingIssue
                     */
                    static fn(int $carry, array $existingIssue): int => $carry + $existingIssue["o"],
                    0,
                );
                ',
            ],
            'closureInArray' => [
                'code' => '<?php
                    $arr = [
                        /**
                         * @param array{last_access: int} $item
                         */
                        static function (array $item): int {
                            return $item["last_access"];
                        },
                    ];

                    $arr[0](["last_access" => 0]);',
            ],
            'FirstClassCallable:StaticReturnTypeResolved' => [
                'code' => '<?php
                    class P {
                        /** @return static */
                        public static function make() { return new static(); }
                    }
                    final class S extends P {}
                    $f = S::make(...);
                    $c = $f();',
                'assertions' => [
                    '$c===' => 'S',
                ],
                'ignored_issues' => ['UnsafeInstantiation'],
                'php_version' => '8.1',
            ],
            'nestedArrowFunctionsTakeTheTypesOfTheClosureTheyAreReturnedFrom' => [
                'code' => '<?php
                    /**
                     * @template TArg1
                     * @template TArg2
                     * @template TArg3
                     * @template TRes
                     *
                     * @psalm-param Closure(TArg1, TArg2, TArg3): TRes $func
                     * @psalm-param TArg1 $arg1
                     *
                     * @psalm-return Closure(TArg2): Closure(TArg3): TRes
                     */
                    function curry3(Closure $func, $arg1): Closure {
                        return fn($arg2) => fn($arg3) => $func($arg1, $arg2, $arg3);
                    }',
            ],
            'nestedClosuresTakeTheTypesOfTheClosureTheyAreReturnedFrom' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @param A $x
                     * @return Closure(): Closure(A): A
                     */
                    function two($x): Closure {
                        return function () {
                            return function ($y) {
                                return $y;
                            };
                        };
                    }',
            ],
            'nestedArrowFunctionsWithDeclaredTypes' => [
                'code' => '<?php
                    /** @return Closure(int): Closure(string): string */
                    function build(): Closure {
                        return fn($number) => fn($text) => $text . $number;
                    }',
            ],
            'narrowedPropertyOfAMutationFreeClassHoldsInAnArrowFunction' => [
                'code' => '<?php
                    /** @psalm-mutation-free */
                    final class Box {
                        public ?string $value = null;
                    }

                    function f(Box $box): void {
                        if ($box->value === null) {
                            return;
                        }

                        $arrow = fn (): string => $box->value;

                        echo $arrow();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'narrowedReadonlyPropertyHoldsInAnArrowFunction' => [
                'code' => '<?php
                    final class Box {
                        public function __construct(public readonly ?string $value = null) {}
                    }

                    function f(Box $box): void {
                        if ($box->value === null) {
                            return;
                        }

                        $arrow = fn (): string => $box->value;

                        echo $arrow();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'narrowedReadonlyPropertyOfThisHoldsInClosures' => [
                'code' => '<?php
                    final class Box {
                        public function __construct(private readonly ?string $value = null) {}

                        public function f(): void {
                            if ($this->value === null) {
                                return;
                            }

                            $arrow = fn(): string => $this->value;
                            $closure = function (): string {
                                return $this->value;
                            };
                            $nested = fn(): Closure => function (): string {
                                return $this->value;
                            };

                            echo $arrow() . $closure();
                            $nested();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyNotInitializedWhereAClosureIsMade' => [
                'code' => '<?php
                    final class Lazy {
                        private readonly int $value;

                        private function init(): void {
                            $this->value = 1;
                        }

                        public function f(): void {
                            if (!isset($this->value)) {
                                $arrow = fn(): int => $this->value;
                                $closure = function (): int {
                                    return $this->value;
                                };

                                $this->init();
                                echo $arrow() + $closure();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InaccessibleProperty', 'MissingConstructor', 'RedundantPropertyInitializationCheck'],
                'php_version' => '8.1',
            ],
            'readonlyPropertyOfAVariableNotInitializedWhereAnArrowFunctionIsMade' => [
                'code' => '<?php
                    final class Lazy {
                        public readonly int $value;

                        public function init(): void {
                            $this->value = 1;
                        }
                    }

                    function f(Lazy $lazy): void {
                        if (!isset($lazy->value)) {
                            $arrow = fn(): int => $lazy->value;

                            $lazy->init();
                            echo $arrow();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InaccessibleProperty', 'MissingConstructor', 'RedundantPropertyInitializationCheck'],
                'php_version' => '8.1',
            ],
            'narrowedThisHoldsInClosures' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    class Item {
                        public function f(): void {
                            if ($this instanceof HasName) {
                                $arrow = fn(): string => $this->name();
                                $closure = function (): string {
                                    return $this->name();
                                };

                                echo $arrow() . $closure();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'narrowedOffsetHoldsInAnArrowFunction' => [
                'code' => '<?php
                    interface ValueObject {}

                    /** @param class-string<ValueObject> $class */
                    function hydrate(string $class): string {
                        return $class;
                    }

                    /** @param array<array-key, string> $matches */
                    function f(array $matches): void {
                        if (!is_subclass_of($matches["generic"], ValueObject::class)) {
                            return;
                        }

                        $arrow = fn (): string => hydrate($matches["generic"]);

                        echo $arrow();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'narrowedOffsetOfANestedArrayHoldsInAnArrowFunction' => [
                'code' => '<?php
                    /** @param array<string, array<int, ?string>> $m */
                    function f(array $m): void {
                        if ($m["a"][0] === null) {
                            return;
                        }

                        $arrow = fn (): string => $m["a"][0];

                        echo $arrow();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'narrowedOffsetOfAVariableKeyHoldsInAnArrowFunction' => [
                'code' => '<?php
                    /** @param array<string, ?string> $m */
                    function f(array $m, string $k): void {
                        if ($m[$k] === null) {
                            return;
                        }

                        $arrow = fn (): string => $m[$k];

                        echo $arrow();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'narrowedOffsetHoldsInANestedArrowFunction' => [
                'code' => '<?php
                    /** @param array<string, ?string> $m */
                    function f(array $m, string $k): void {
                        if ($m[$k] === null) {
                            return;
                        }

                        $arrow = fn (): Closure => fn (): string => $m[$k];

                        echo $arrow()();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'narrowedPropertyOfAnImmutableObjectHoldsInAClosure' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Imm {
                        public function __construct(public ?string $value = null) {}
                    }

                    function f(Imm $imm): void {
                        if ($imm->value === null) {
                            return;
                        }

                        $closure = function () use ($imm): string {
                            return $imm->value;
                        };
                        $arrow = fn (): string => $imm->value;

                        echo $closure() . $arrow();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'recursiveClosureCalledThroughItsByReferenceUseHasItsOwnReturnType' => [
                'code' => '<?php
                    $factorial = function (int $x) use (&$factorial): int {
                        if ($x === 1) {
                            return 1;
                        }

                        return $x * $factorial($x - 1);
                    };

                    $result = $factorial(5);',
                'assertions' => ['$result===' => 'int'],
            ],
            'recursiveClosureOfATemplatedClassPassesTheTemplatedValuesOfItsMethodsToItself' => [
                'code' => '<?php
                    /**
                     * @template TNode
                     */
                    final class Link {
                        /**
                         * @param TNode $to
                         */
                        public function __construct(public mixed $to) {}
                    }

                    /**
                     * @template TNode
                     */
                    final class Graph {
                        /**
                         * @param array<int, list<Link<TNode>>> $links
                         */
                        public function __construct(private array $links = []) {}

                        /**
                         * @param TNode $from
                         * @return list<Link<TNode>>
                         */
                        public function linksFrom(mixed $from): array {
                            return $this->links[(int) $from] ?? [];
                        }

                        public function reaches(): bool {
                            $visit =
                                /**
                                 * @param TNode $node
                                 */
                                function (mixed $node) use (&$visit): bool {
                                    foreach ($this->linksFrom($node) as $link) {
                                        if ($visit($link->to)) {
                                            return true;
                                        }
                                    }

                                    return false;
                                };

                            return false;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'fromCallableOfAClassStringMethodReturningStaticIsTheClassItself' => [
                'code' => '<?php
                    class P {
                        /** @return static */
                        public static function make() {
                            return new static();
                        }
                    }

                    $viaArray = Closure::fromCallable([P::class, "make"]);
                    $viaString = Closure::fromCallable("P::make");
                    $direct = P::make(...);',
                'assertions' => [
                    '$viaArray===' => 'Closure[impure]():P',
                    '$viaString===' => 'Closure[impure]():P',
                    '$direct===' => 'Closure[impure]():P',
                ],
                'ignored_issues' => ['MissingReturnType', 'UnsafeInstantiation'],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfMethodWithParamConditionalReturn' => [
                'code' => <<<'PHP'
                    <?php
                    final class C {
                        /** @return ($x is string ? int : bool) */
                        public function m(string|int $x): int|bool {
                            return is_string($x) ? 1 : true;
                        }

                        /** @return ($x is string ? int : bool) */
                        public static function s(string|int $x): int|bool {
                            return is_string($x) ? 1 : true;
                        }
                    }

                    function check(C $c): void {
                        $method = $c->m(...);
                        $viaMethod = $method('a');
                        /** @psalm-check-type-exact $viaMethod = int */

                        $static = C::s(...);
                        $viaStatic = $static('a');
                        /** @psalm-check-type-exact $viaStatic = int */

                        $fromCallable = Closure::fromCallable([$c, 'm']);
                        $viaFromCallable = $fromCallable('a');
                        /** @psalm-check-type-exact $viaFromCallable = int */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'methodCallableOfAStringAndOfAnArrayWithParamConditionalReturn' => [
                'code' => <<<'PHP'
                    <?php
                    final class C {
                        /** @return ($x is string ? int : bool) */
                        public function m(string|int $x): int|bool {
                            return is_string($x) ? 1 : true;
                        }

                        /** @return ($x is string ? int : bool) */
                        public static function s(string|int $x): int|bool {
                            return is_string($x) ? 1 : true;
                        }
                    }

                    /**
                     * @template A
                     * @template U
                     * @param callable(A): U $c
                     * @param A $a
                     * @return U
                     */
                    function run(callable $c, $a) {
                        return $c($a);
                    }

                    function check(C $c): void {
                        $string = Closure::fromCallable('C::s');
                        $viaString = $string('a');
                        /** @psalm-check-type-exact $viaString = int */

                        $viaArray = run([$c, 'm'], 'a');
                        /** @psalm-check-type-exact $viaArray = bool|int */

                        $viaClassArray = run([C::class, 's'], 'a');
                        /** @psalm-check-type-exact $viaClassArray = bool|int */

                        $viaStringTemplate = run('C::s', 'a');
                        /** @psalm-check-type-exact $viaStringTemplate = bool|int */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'fromCallableOfAMethodWithTemplatesIsGeneric' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template V */
                    final class Box {
                        /** @param V $v */
                        public function __construct(public mixed $v) {}

                        /**
                         * @template U
                         * @param callable(V): U $f
                         * @return Box<U>
                         */
                        public function map(callable $f): Box {
                            return new Box($f($this->v));
                        }
                    }

                    trait Echoes {
                        /**
                         * @template E
                         * @param E $e
                         * @return E
                         */
                        public function echoIt(mixed $e): mixed {
                            return $e;
                        }
                    }

                    class Packer {
                        /**
                         * @template P
                         * @param P $p
                         * @return list{P}
                         */
                        public static function pack(mixed $p): array {
                            return [$p];
                        }
                    }

                    final class Child extends Packer {
                        use Echoes;
                    }

                    /** @param Box<int> $box */
                    function check(Box $box, Child $child): void {
                        $map = Closure::fromCallable([$box, 'map']);
                        /** @psalm-check-type-exact $map = Closure<U>(callable(int): U): Box<U> */
                        $mapped = $map(static fn (int $i): string => (string) $i);
                        /** @psalm-check-type-exact $mapped = Box<decimal-int-string> */

                        $echo = Closure::fromCallable([$child, 'echoIt']);
                        $echoed = $echo(true);
                        /** @psalm-check-type-exact $echoed = true */

                        $pack = Closure::fromCallable('Child::pack');
                        $packed = $pack(2.5);
                        /** @psalm-check-type-exact $packed = list{2.5} */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureWithParamConditionalReturnDeclaresNoTemplateForIt' => [
                'code' => <<<'PHP'
                    <?php
                    $closure =
                        /**
                         * @template T
                         * @param T $t
                         * @return ($flag is true ? T : string)
                         */
                        static function (mixed $t, bool $flag): mixed {
                            return $flag ? $t : 's';
                        };
                    PHP,
                'assertions' => [
                    '$closure===' => 'Closure[pure]<T>(T, bool):(T|string)',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfMethodClosureResolvesSelfAndStatic' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        public function name(): string {
                            return 'a';
                        }
                    }

                    class B extends A {
                        /** @param-out self $out */
                        public function setSelf(?self &$out): void {
                            $out = $this;
                        }

                        /** @param-out static $out */
                        public function setStatic(?self &$out): void {
                            $out = $this;
                        }

                        public function viaMethod(): string {
                            $setSelf = $this->setSelf(...);
                            $self = null;
                            $setSelf($self);

                            $setStatic = $this->setStatic(...);
                            $static = null;
                            $setStatic($static);

                            return $self->name() . $static->name();
                        }
                    }

                    class C extends B {
                        public function viaStaticCall(): string {
                            $setSelf = self::setSelf(...);
                            $self = null;
                            $setSelf($self);

                            $setStatic = self::setStatic(...);
                            $static = null;
                            $setStatic($static);

                            /** @psalm-check-type-exact $self = B */
                            /** @psalm-check-type-exact $static = C&static */

                            return $self->name() . $static->name();
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:MethodForwardedToCallResolvesStaticAndClassTemplates' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    abstract class Base {
                        public function __call(string $name, array $args): static {
                            return $this;
                        }
                    }

                    final class Child extends Base {
                        public function hello(): string {
                            return "";
                        }
                    }

                    /**
                     * @template T
                     * @psalm-no-seal-methods
                     */
                    final class Box {
                        /** @param T $v */
                        public function __construct(private mixed $v) {}

                        /** @return T */
                        public function __call(string $name, array $args): mixed {
                            return $this->v;
                        }
                    }

                    /** @return Box<int> */
                    function intBox(): Box {
                        return new Box(1);
                    }

                    $viaStatic = (new Child())->x(...)();
                    $hello = $viaStatic->hello();
                    $viaTemplate = intBox()->x(...)();',
                'assertions' => [
                    '$viaStatic===' => 'Child',
                    '$hello===' => 'string',
                    '$viaTemplate===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:MethodForwardedToCallOfAnUnsealedClass' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    final class Dynamic {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }

                        private function hidden(): string {
                            return "";
                        }
                    }

                    $d = new Dynamic();
                    $missing = $d->missing(...);
                    $hidden = $d->hidden(...);
                    $direct = $d->missing(1);
                    $viaCallable = $missing(1);
                    $viaHidden = $hidden();',
                'assertions' => [
                    '$direct' => 'int',
                    '$viaCallable' => 'int',
                    '$viaHidden' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureThatFallsThroughAfterAThrowReturnsVoid' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable():T $f
                     * @return T
                     */
                    function wrap(callable $f): mixed {
                        return $f();
                    }

                    $ok = (bool) rand(0, 1);
                    $f = function () use ($ok): void {
                        if (!$ok) {
                            throw new RuntimeException();
                        }
                    };
                    wrap($f);
                    $after = 1;',
                'assertions' => [
                    '$after' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureThatFallsThroughAfterAThrowOrExitIsNotNever' => [
                'code' => '<?php
                    $ok = (bool) rand(0, 1);
                    $declared = function () use ($ok): void {
                        if (!$ok) {
                            throw new RuntimeException();
                        }
                    };
                    $inferred = function () use ($ok) {
                        if (!$ok) {
                            throw new RuntimeException();
                        }
                    };
                    $exits = function () use ($ok): void {
                        if (!$ok) {
                            exit(1);
                        }
                    };
                    $elseBranch = function () use ($ok): void {
                        if (!$ok) {
                            throw new RuntimeException();
                        } else {
                            echo "x";
                        }
                    };
                    $afterwards = function () use ($ok): void {
                        if (!$ok) {
                            throw new RuntimeException();
                        }
                        echo "x";
                    };',
                'assertions' => [
                    '$declared' => 'Closure[pure]():void',
                    '$inferred' => 'Closure[pure]():void',
                    '$exits' => 'Closure[pure]():void',
                    '$elseBranch' => 'Closure[io]():void',
                    '$afterwards' => 'Closure[io]():void',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
                'php_version' => '8.1',
            ],
            'closureThatAlwaysExitsStaysNever' => [
                'code' => '<?php
                    $ok = (bool) rand(0, 1);
                    $throws = function () { throw new RuntimeException(); };
                    $both = function () use ($ok) {
                        if ($ok) {
                            throw new RuntimeException();
                        } else {
                            exit(1);
                        }
                    };',
                'assertions' => [
                    '$throws' => 'Closure[pure]():never',
                    '$both' => 'Closure[pure]():never',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
                'php_version' => '8.1',
            ],
            'closureThatNeverEndsReturnsNever' => [
                'code' => '<?php
                    /** @param Closure(): never $c */
                    function run(Closure $c): void {
                        $c();
                    }

                    $loops = function () { while (true) {} };
                    run($loops);

                    $leaves = function () { while (true) { if (rand(0, 1)) { break; } } };',
                'assertions' => [
                    '$loops' => 'Closure[pure]():never',
                    '$leaves' => 'Closure[read-globals|write-globals]():void',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
                'php_version' => '8.1',
            ],
            'closureLoopingUntilAPropertyChangesMayReturn' => [
                'code' => '<?php
                    final class Runner {
                        private bool $running = false;

                        public function stop(): void {
                            $this->running = false;
                        }

                        public function run(): int {
                            $loop = function () {
                                $this->running = true;
                                while ($this->running) {
                                    sleep(1);
                                }
                            };
                            $loop();

                            return 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType', 'RedundantCondition'],
                'php_version' => '8.1',
            ],
            'closureReturnTypeIgnoresAnUnreachableReturn' => [
                'code' => '<?php
                    /** @param callable(bool): int $c */
                    function run(callable $c): void {
                        $c(true);
                    }

                    $if = function (bool $b) {
                        if ($b) {
                            return 1;
                        } else {
                            return 2;
                        }
                        return null;
                    };
                    run($if);

                    $switch = function (bool $b) {
                        switch ($b) {
                            case true:
                                return 1;
                            default:
                                return 2;
                        }
                        return strtolower("A");
                    };
                    run($switch);

                    $loop = function (bool $b) {
                        while (true) {
                            if ($b) {
                                return 1;
                            }
                        }
                        return;
                    };
                    $throws = function () {
                        throw new LogicException();
                        return strtolower("A");
                    };',
                'assertions' => [
                    '$if===' => 'Closure[pure](bool):(1|2)',
                    '$switch===' => 'Closure[pure](bool):(1|2)',
                    '$loop===' => 'Closure[pure](bool):1',
                    '$throws' => 'Closure[pure]():never',
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
                'php_version' => '8.1',
            ],
            'templateAnnotationOnClosure' => [
                'code' => '<?php
                    $f =
                        /**
                         * @template T
                         * @param T $x
                         * @return T
                         */
                        function ($x) {
                            return $x;
                        };
                    $a = $f(1);
                ',
                'assertions' => [
                    '$f===' => 'Closure[pure]<T>(T):T',
                    '$a===' => '1',
                ],
            ],
            'templateAnnotationOnShortClosure' => [
                'code' => '<?php
                    $f =
                        /**
                         * @template T
                         * @param T $x
                         * @return list<T>
                         */
                        fn($x): array => [$x];
                    $a = $f("a");
                ',
                'assertions' => [
                    '$f===' => 'Closure[pure]<T>(T):list<T>',
                    '$a===' => 'list<\'a\'>',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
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
            'FirstClassCallable:NestedMethodTemplateDoesNotAcceptAnotherElement' => [
                'code' => '<?php
                    final class Util {
                        /**
                         * @template V
                         * @param list<V> $elements
                         * @return list<V>
                         */
                        public static function listOf(array $elements): array { return $elements; }
                    }

                    /** @var list<int> $ints */;
                    $mapped = array_map(Util::listOf(...), $ints);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'closureWithAnotherParamTypeIsGivenToAnImportedTypeAliasOfACallable' => [
                'code' => '<?php
                    /** @psalm-type CB = callable(int): void */
                    final class A {}

                    /** @psalm-import-type CB from A */
                    final class B {
                        /** @param CB $c */
                        public function f(callable $c): void {
                            $c(1);
                        }
                    }

                    (new B)->f(function (array $id): void {
                        echo count($id);
                    });',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAClosureInAVariableTakesAnArgumentOfTheWrongType' => [
                'code' => '<?php
                    function count_chars_of(): int {
                        $length = function ($s) {
                            return strlen($s);
                        };

                        return $length(5);
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAReturnedClosureStaysMixed' => [
                'code' => '<?php
                    function make(): Closure {
                        $add_one = function ($x): int {
                            return $x + 1;
                        };
                        $add_one(2);

                        return $add_one;
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAClosureCalledWithAMixedArgumentStaysMixed' => [
                'code' => '<?php
                    function run(mixed $m): void {
                        $add_one = function ($x): int {
                            return $x + 1;
                        };
                        $add_one(2);
                        $add_one($m);
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAClosureAssignedTwiceStaysMixed' => [
                'code' => '<?php
                    function run(): void {
                        $add_one = function ($x): int {
                            return $x + 1;
                        };
                        $add_one(2);
                        $add_one = function ($x): int {
                            return $x + 2;
                        };
                        $add_one(3);
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAClosureCapturedByAnotherStaysMixed' => [
                'code' => '<?php
                    function run(): void {
                        $add_one = function ($x): int {
                            return $x + 1;
                        };
                        $add_two = function () use ($add_one): int {
                            return $add_one($add_one(0));
                        };
                        $add_one(2);
                        $add_two();
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAClosureCalledInAnArrowFunctionStaysMixed' => [
                'code' => '<?php
                    function run(): int {
                        $add_one = function ($x): int {
                            return $x + 1;
                        };
                        $add_one(1);
                        $add_two = fn(): int => $add_one(2);

                        return $add_two();
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAClosureCalledWithANamedArgumentStaysMixed' => [
                'code' => '<?php
                    function run(): void {
                        $add_one = function ($x): int {
                            return $x + 1;
                        };
                        $add_one(x: 2);
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAClosureTurnedIntoACallableStaysMixed' => [
                'code' => '<?php
                    function run(): Closure {
                        $add_one = function ($x): int {
                            return $x + 1;
                        };
                        $add_one(2);

                        return $add_one(...);
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAClosureInAScopeReadByNameStaysMixed' => [
                'code' => '<?php
                    function run(): array {
                        $add_one = function ($x): int {
                            return $x + 1;
                        };
                        $add_one(2);

                        return compact("add_one");
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAClosureAssignedInsideAnotherAssignmentStaysMixed' => [
                'code' => '<?php
                    function run(): void {
                        $add_one = $f = function ($x): int {
                            return $x + 1;
                        };
                        $f(2);
                        $add_one("a");
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAClosureAssignedToAParameterStaysMixed' => [
                'code' => '<?php
                    function run(Closure $f): int {
                        $f("s");
                        $f = static fn($x): int => $x + 1;

                        return $f(1);
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAClosureAssignedToAByRefParameterStaysMixed' => [
                'code' => '<?php
                    function setup(?Closure &$slot): void {
                        $slot = static fn($x): int => $x + 1;
                        $slot(1);
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedParamOfAClosureAssignedToACapturedVariableStaysMixed' => [
                'code' => '<?php
                    function run(Closure $cb): void {
                        $g = function () use ($cb): int {
                            $cb = static fn($x): int => $x + 1;

                            return $cb(1);
                        };
                        $g();
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'suppressionTheInferredParamTypeMakesUnnecessaryIsUnused' => [
                'code' => '<?php
                    function run(): int {
                        $add_one = function ($x): int {
                            /** @psalm-suppress MixedOperand */
                            return $x + 1;
                        };

                        return $add_one(1);
                    }',
                'error_message' => 'UnusedPsalmSuppress',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'closureParamDefaultOutsideTheDeclaredTypeWhereACallableIsExpected' => [
                'code' => '<?php
                    /** @param callable(string): void $c */
                    function take(callable $c): void {}

                    take(static function (?string $s = 5): void {
                        echo $s ?? "";
                    });',
                'error_message' => 'InvalidParamDefault',
            ],
            'closureWritingAByRefCaptureThroughAByRefArgumentDropsTheClausesOnIt' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    /** @param-out null $v */
                    function nullify(mixed &$v): void {
                        $v = null;
                    }

                    function f(?Bag $x): void {
                        $has = $x !== null;
                        $f = function () use (&$x): void { nullify($x); };
                        $f();
                        if ($has) {
                            echo $x->get();
                        }
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:38',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefCaptureChangedAfterTheClosureIsMadeDropsTheInferredTypeOfAWideDeclaredReturn' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $v
                     * @return T|null
                     */
                    function tpl(mixed $v): mixed {
                        $x = null;
                        $get = static function () use (&$x): mixed {
                            /** @var T|null */
                            return $x;
                        };
                        $x = $v;

                        return $get();
                    }',
                'error_message' => 'MixedReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nullCapturedByRefThatNothingElseWrites' => [
                'code' => '<?php
                    function f(): void {
                        $value = "a";
                        echo $value;
                        $value = null;
                        $get = function () use (&$value): void {
                            if ($value !== null) {
                                echo "set";
                            }
                        };
                        $byValue = function () use ($value): void {
                            $value = "b";
                            echo $value;
                        };
                        $byValue();
                        $get();
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33',
            ],
            'nullCapturedByRefThenAssignedHasAMethodCalled' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 1;

                        public function increment(): void {
                            $this->count++;
                        }
                    }

                    function f(): void {
                        $counter = null;
                        $run = function () use (&$counter): void {
                            $counter->increment();
                        };
                        $counter = new Counter();
                        $run();
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:39',
            ],
            'nullCapturedByRefThenAssignedHasAPropertyRead' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 1;

                        public function increment(): void {
                            $this->count++;
                        }
                    }

                    function f(): void {
                        $counter = null;
                        $run = function () use (&$counter): void {
                            echo $counter->count;
                        };
                        $counter = new Counter();
                        $run();
                    }',
                'error_message' => 'PossiblyNullPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:34',
            ],
            'nullCapturedByRefThatNothingAssignsHasAMethodCalled' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 1;

                        public function increment(): void {
                            $this->count++;
                        }
                    }

                    function f(): void {
                        $counter = null;
                        $run = function () use (&$counter): void {
                            $counter->increment();
                        };
                        $run();
                    }',
                'error_message' => 'NullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:39',
            ],
            'nullCapturedByRefThenAssignedHasAPropertyWritten' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 1;
                    }

                    function f(): void {
                        $counter = null;
                        $run = function () use (&$counter): void {
                            $counter->count = 2;
                        };
                        $counter = new Counter();
                        $run();
                    }',
                'error_message' => 'PossiblyNullPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29',
            ],
            'nullCapturedByRefThenAssignedHasAStaticPropertyRead' => [
                'code' => '<?php
                    final class Foo {
                        public static int $total = 1;
                    }

                    function f(): void {
                        $a = null;
                        $run = function () use (&$a): void {
                            echo $a::$total;
                        };
                        $a = new Foo();
                        $run();
                    }',
                'error_message' => 'PossiblyNullPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34',
            ],
            'nullCapturedByRefThenAssignedIsCloned' => [
                'code' => '<?php
                    final class Foo {
                        public function name(): string {
                            return "a";
                        }
                    }

                    function f(): void {
                        $a = null;
                        $run = function () use (&$a): void {
                            echo (clone $a)->name();
                        };
                        $a = new Foo();
                        $run();
                    }',
                'error_message' => 'PossiblyInvalidClone - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:35',
            ],
            'nullCapturedByRefThenAssignedHasAnOffsetRead' => [
                'code' => '<?php
                    function f(): void {
                        $a = null;
                        $run = function () use (&$a): void {
                            echo $a[0];
                        };
                        $a = ["a"];
                        $run();
                    }',
                'error_message' => 'PossiblyNullArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:34',
            ],
            'nullCapturedByRefThenAssignedIsIterated' => [
                'code' => '<?php
                    function f(): void {
                        $a = null;
                        $run = function () use (&$a): void {
                            foreach ($a as $item) {
                                echo $item;
                            }
                        };
                        $a = ["a"];
                        $run();
                    }',
                'error_message' => 'PossiblyNullIterator - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:38',
            ],
            'nullCapturedByRefThenAssignedHasAMethodCalledInAnArrowFunction' => [
                'code' => '<?php
                    final class Foo {
                        public function name(): string {
                            return "a";
                        }
                    }

                    function f(): void {
                        $a = null;
                        $run = function () use (&$a): void {
                            $name = fn(): string => $a->name();
                            echo $name();
                        };
                        $a = new Foo();
                        $run();
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:57',
            ],
            'nullCapturedByRefThenAssignedHasAMethodCalledInAClosureWithACopy' => [
                'code' => '<?php
                    final class Foo {
                        public function name(): string {
                            return "a";
                        }
                    }

                    function f(): void {
                        $a = null;
                        $run = function () use (&$a): void {
                            $name = function () use ($a): string {
                                return $a->name();
                            };
                            echo $name();
                        };
                        $a = new Foo();
                        $run();
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:44',
            ],
            'nullCapturedByRefThenAssignedAnUnknownValueHasAMethodCalledBeforeItIsPassedByValue' => [
                'code' => '<?php
                    final class Foo {
                        public function name(): string {
                            return "a";
                        }

                        public function self(): self {
                            return $this;
                        }
                    }

                    function show(?Foo $foo): void {
                        echo $foo === null ? "" : $foo->name();
                    }

                    function f(Foo $foo): void {
                        $a = null;
                        $run = function () use (&$a): void {
                            echo $a->name();
                            show($a);
                        };
                        $a = $foo->self();
                        $run();
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:38',
            ],
            'nullCapturedByRefThenAssignedHasAMethodCalledAfterACopyIsWritten' => [
                'code' => '<?php
                    final class Foo {
                        public function name(): string {
                            return "a";
                        }
                    }

                    function f(): void {
                        $a = null;
                        $run = function () use (&$a): void {
                            $copy = fn(): Foo => $a = new Foo();
                            echo $copy()->name();
                            $items = ["a" => 1];
                            unset($items[$a->name()]);
                        };
                        $a = new Foo();
                        $run();
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:46',
            ],
            'nullCapturedByRefOnlyAssignedInTheCopyOfAFunctionHasAMethodCalled' => [
                'code' => '<?php
                    final class Foo {
                        public function name(): string {
                            return "a";
                        }
                    }

                    function f(): void {
                        $a = null;
                        $run = function () use (&$a): void {
                            echo $a->name();
                        };
                        $arrow = fn(): Foo => $a = new Foo();
                        $closure = function () use ($a): Foo {
                            $a = new Foo();

                            return $a;
                        };
                        $run();
                        echo $arrow()->name(), $closure()->name();
                    }',
                'error_message' => 'NullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:38',
            ],
            'nullCapturedByRefOnlyPassedByValueHasAMethodCalled' => [
                'code' => '<?php
                    final class Counter {
                        public function increment(): void {}
                    }

                    function show(?Counter $counter): void {
                        echo $counter === null ? "none" : "some";
                    }

                    function f(): void {
                        $counter = null;
                        $run = function () use (&$counter): void {
                            $counter->increment();
                        };
                        show($counter);
                        $run();
                    }',
                'error_message' => 'NullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:39',
            ],
            'emptyArrayCapturedByRefThatNothingElseWrites' => [
                'code' => '<?php
                    function f(): void {
                        $items = [];
                        $get = function () use (&$items): void {
                            if ($items !== []) {
                                echo "set";
                            }
                        };
                        $get();
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'emptyArrayCapturedByRefWhoseOffsetIsOnlyCopied' => [
                'code' => '<?php
                    function f(string $s): void {
                        $items = [];
                        $show = function () use (&$items): void {
                            if ($items !== []) {
                                echo "filled";
                            }
                        };
                        $copy = [$items["last"] ?? $s];
                        echo $copy[0];
                        $show();
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'nullCapturedByRefWhileAVariableVariableIsOnlyRead' => [
                'code' => '<?php
                    function f(string $s): void {
                        $items = null;
                        $show = function () use (&$items): void {
                            if ($items !== null) {
                                echo "filled";
                            }
                        };
                        echo (string) $$s;
                        $show();
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'emptyArrayCapturedByRefThenAssignedAScalar' => [
                'code' => '<?php
                    function f(): int {
                        $items = [];
                        $count = function () use (&$items): int {
                            if ($items !== []) {
                                return count($items);
                            }

                            return 0;
                        };
                        $items = "x";

                        return $count();
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'nullCapturedByRefThenDecremented' => [
                'code' => '<?php
                    function f(): void {
                        $value = null;
                        $get = function () use (&$value): void {
                            if ($value !== null) {
                                echo "set";
                            }
                        };
                        $value--;
                        $get();
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
            ],
            'nullCapturedByRefInTheBodyOfTheCatchThatDefinesIt' => [
                'code' => '<?php
                    function f(callable $c): void {
                        try {
                            $c();
                        } catch (RuntimeException $e) {
                            $e = null;
                            $get = function () use (&$e): void {
                                echo $e !== null ? "a" : "b";
                                echo $e->getMessage();
                            };
                            $get();
                        }
                    }',
                'error_message' => 'NullReference',
            ],
            'closureWritingAByRefCaptureInANestedClosureDropsTheClausesOnIt' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $x): void {
                        $has = $x !== null;
                        $f = function () use (&$x): void { $g = function () use (&$x): void { $x = null; }; $g(); };
                        $f();
                        if ($has) {
                            echo $x->get();
                        }
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureUnsettingAnElementOfAByRefCaptureDropsTheClausesOnIt' => [
                'code' => '<?php
                    /** @param array{a?: int} $y */
                    function f(array $y): void {
                        $has = isset($y["a"]);
                        $f = function () use (&$y): void { unset($y["a"]); };
                        $f();
                        if ($has) {
                            echo $y["a"];
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:34',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureWritingAByRefCaptureThroughAReferenceDropsTheClausesOnIt' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $x): void {
                        $has = $x !== null;
                        $f = function () use (&$x): void { $y = &$x; $y = null; };
                        $f();
                        if ($has) {
                            echo $x->get();
                        }
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureCatchingIntoAByRefCaptureDropsTheClausesOnIt' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(Bag|Exception $x): void {
                        $has = $x instanceof Bag;
                        $f = function () use (&$x): void { try { throw new RuntimeException(); } catch (Exception $x) {} };
                        $f();
                        if ($has) {
                            echo $x->get();
                        }
                    }',
                'error_message' => 'PossiblyUndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureExtractingIntoAByRefCaptureDropsTheClausesOnIt' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $x): void {
                        $has = $x !== null;
                        $f = function () use (&$x): void { extract(["x" => null]); };
                        $f();
                        if ($has) {
                            echo $x->get();
                        }
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureWritingAVariableVariableDropsTheClausesOnItsByRefCaptures' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $x): void {
                        $has = $x !== null;
                        $f = function () use (&$x): void { $n = "x"; $$n = null; };
                        $f();
                        if ($has) {
                            echo $x->get();
                        }
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureWritingAVariableVariableThroughAByRefArgumentDropsTheClausesOnItsByRefCaptures' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    /** @param-out null $v */
                    function nullify(mixed &$v): void {
                        $v = null;
                    }

                    function f(?Bag $x): void {
                        $has = $x !== null;
                        $f = function () use (&$x): void { $n = "x"; nullify($$n); };
                        $f();
                        if ($has) {
                            echo $x->get();
                        }
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:38',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureUnsettingAnElementOfAVariableVariableDropsTheClausesOnItsByRefCaptures' => [
                'code' => '<?php
                    final class Bag {
                        public function get(): int {
                            return 1;
                        }
                    }

                    function f(?Bag $x): void {
                        $has = $x !== null;
                        $f = function () use (&$x): void { $n = "x"; unset($$n["a"]); };
                        $f();
                        if ($has) {
                            echo $x->get();
                        }
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byRefClosureReportsAnIssueOfItsParamOnceWithItsDeclaredType' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    function f(): void {
                        $o = 0;
                        $c = function ($x) use (&$o): void {
                            takesInt($x);
                            $x = 5;
                            $o++;
                        };
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:38 - Argument 1 of takesInt cannot be mixed, expecting int',
                'error_levels' => ['MissingClosureParamType'],
            ],
            'byRefClosureStillReportsWhatAPreviousCallLeftInTheCapturedVariable' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    function f(): void {
                        $o = 0;
                        $c = function () use (&$o): void {
                            takesInt($o);
                            $o = "a";
                        };
                        $c();
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:38 - Argument 1 of takesInt expects int, but \'a\'|int provided',
            ],
            'byRefClosureReportsWhatAPreviousCallLeftInTheCapturedVariableWhenItIsRead' => [
                'code' => '<?php
                    function g(): void {
                        $o = [];
                        $c = function (string $k) use (&$o): void {
                            echo $o[$k];
                            $o = "x";
                        };
                        $c("a");
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:34',
                'error_levels' => ['EmptyArrayAccess'],
            ],
            'byRefClosureLocalIsNotDefinedByAPreviousCall' => [
                'code' => '<?php
                    function f(): void {
                        $o = 0;
                        $c = function () use (&$o): void {
                            echo $y;
                            $y = 1;
                            $o++;
                        };
                        $c();
                    }',
                'error_message' => 'UndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:34',
            ],
            'byRefClosureCapturedVariableDoesNotKeepWhatACaughtThrowLeft' => [
                'code' => '<?php
                    function f(): Closure
                    {
                        $error = null;
                        return static function (int $value) use (&$error): int {
                            try {
                                if ($value > 0) {
                                    if ($error !== null) {
                                        return 1;
                                    }
                                    $error = "failed";
                                    throw new RuntimeException($error);
                                }
                            } catch (RuntimeException $e) {
                                $error = null;
                            }
                            return 0;
                        };
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:41',
            ],
            'byRefClosureCapturedVariableDoesNotKeepWhatOnlyReachesAFinallyTheClosureLeavesThrough' => [
                'code' => '<?php
                    function f(): Closure
                    {
                        $error = null;
                        return static function (bool $b) use (&$error): int {
                            if ($error !== null) {
                                return 2;
                            }
                            try {
                                try {
                                    if ($b) {
                                        return 1;
                                    }
                                    $error = "failed";
                                    throw new RuntimeException();
                                } finally {
                                    echo "done";
                                }
                            } catch (Exception $e) {
                                $error = null;
                            }
                            return 0;
                        };
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33',
            ],
            'closureFromAnAssertionIsCoercedToASpecificClosure' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param class-string<T> $class
                     * @psalm-assert T $value
                     */
                    function assertInstanceOf(mixed $value, string $class): void {
                        if (!$value instanceof $class) {
                            throw new InvalidArgumentException();
                        }
                    }

                    /** @return Closure(int): int */
                    function makesClosure(mixed $thing): Closure {
                        assertInstanceOf($thing, Closure::class);

                        return $thing;
                    }',
                'error_message' => 'MixedReturnTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureIsFinal' => [
                'code' => '<?php
                    class C extends Closure {}',
                'error_message' => 'InvalidExtendClass',
            ],
            'closureGetCurrentBeforeEightFive' => [
                'code' => '<?php
                    $self = Closure::getCurrent();',
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'theCurrentClosureChecksItsArguments' => [
                'code' => '<?php
                    $countdown = function (int $n): void {
                        if ($n > 0) {
                            Closure::getCurrent()("again");
                        }
                    };',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'resultOfAClosureFallingOffItsEndIsPossiblyNull' => [
                'code' => '<?php
                    /** @param list<string> $rows */
                    function f(array $rows): void {
                        $lengths = array_map(
                            function(string $row) {
                                if (strlen($row) <= 10) {
                                    return $row;
                                }
                            },
                            $rows,
                        );
                        foreach ($lengths as $s) {
                            echo strlen($s);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => ['MissingClosureReturnType'],
            ],
            'functionFallingOffItsEndIsExpectedToReturnNull' => [
                'code' => '<?php
                    function f(int $x) {
                        if ($x > 0) {
                            return "a";
                        }
                    }',
                'error_message' => 'MissingReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:30 - Method f does not have a return type, expecting \'a\'|null',
            ],
            'methodFallingOffItsEndIsExpectedToReturnNull' => [
                'code' => '<?php
                    final class A {
                        public function f(int $x) {
                            if ($x > 0) {
                                return "a";
                            }
                        }
                    }',
                'error_message' => 'expecting \'a\'|null',
            ],
            'functionWithADocblockReturnTypeFallingOffItsEndReturnsNull' => [
                'code' => '<?php
                    /** @return string */
                    function f(int $x) {
                        if ($x > 0) {
                            return "a";
                        }
                    }',
                'error_message' => 'InvalidNullableReturnType',
            ],
            'byRefCapturedTypeFromAnAssertionKeepsItsDocblockOrigin' => [
                'code' => '<?php
                    function f(): void {
                        \assert((bool) ($trace = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS)));
                        $cb = static function () use (&$trace): void {
                            if ($trace ?? false) {
                                echo 1;
                            }
                        };
                        $cb();
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33',
            ],
            'byRefCapturedDocblockLiteralIsWidenedWithItsDocblockOrigin' => [
                'code' => '<?php
                    function f(): void {
                        /** @var "a"|"b" $s */
                        $s = rand(0, 1) ? "a" : "b";
                        $cb = function () use (&$s): void {
                            if (is_int($s)) {
                                echo 1;
                            }
                        };
                        $cb();
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33',
            ],
            'conditionInAClosureRedundantForEachOfAUnionOfGenericObjects' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /**
                         * @template R
                         * @param callable(T): R $cb
                         * @return list<R>
                         */
                        public function map(callable $cb): array { return array_map($cb, $this->items); }
                    }

                    /**
                     * @param Query<int>|Query<string> $q
                     * @return list<int|string>
                     */
                    function f(Query $q): array {
                        return $q->map(fn(int|string|null $i): int|string => $i ?? 0);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:78',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'argumentErrorInAClosureForOneOfAUnionOfGenericObjects' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}
                        /**
                         * @template R
                         * @param callable(T): R $cb
                         * @return list<R>
                         */
                        public function map(callable $cb): array { return array_map($cb, $this->items); }
                    }

                    /**
                     * @param Query<int>|Query<int|null> $q
                     * @return list<int>
                     */
                    function f(Query $q): array {
                        return $q->map(fn(?int $i): int => abs($i));
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:64',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classStringOfAnotherTemplateWithTheSameBoundIsNotOneOfTheTemplate' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /**
                     * @template T of A|B
                     * @template U of A|B
                     * @param class-string<U> $u
                     * @return class-string<T>
                     */
                    function f(string $u): string {
                        if (is_a($u, B::class, true)) {
                            return $u;
                        }
                        return $u;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'staticMethodOfAClassStringOfATemplateBoundedByAUnionNarrowedToAnInterfaceIsLookedUpOnIt' => [
                'code' => '<?php
                    final class A {
                        public static function a(): void {}
                    }
                    final class B {
                        public static function b(): void {}
                    }
                    interface HasI {
                        public static function i(): void;
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function f(string $c): void {
                        if (is_a($c, HasI::class, true)) {
                            $c::i();
                            $c::b();
                        }
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:29 - Method HasI::b does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfAClassStringOfATemplateBoundedByAUnionNarrowedInBranchesIsLookedUpOnEach' => [
                'code' => '<?php
                    class A {
                        public static function a(): void {}
                    }
                    class B {
                        public static function b(): void {}
                    }
                    final class ChildOfA extends A {}
                    final class ChildOfB extends B {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function f(string $c, bool $flag): void {
                        if ($flag) {
                            if (!is_a($c, ChildOfA::class, true)) {
                                return;
                            }
                        } else {
                            if (!is_a($c, ChildOfB::class, true)) {
                                return;
                            }
                        }

                        $c::a();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:26:25 - Method ChildOfB::a does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfAClassStringOfATemplateBoundedByAUnionNarrowedToTheFirstBoundInTheElseBranchOnly' => [
                'code' => '<?php
                    class A {
                        public static function a(): void {}
                    }
                    class B {
                        public static function b(): void {}
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function f(string $c, bool $flag): void {
                        if ($flag) {
                            // not narrowed
                        } else {
                            if (!is_a($c, A::class, true)) {
                                return;
                            }
                        }

                        $c::a();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:25 - Method B::a does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfAClassStringOfATemplateBoundedByAUnionNarrowedToTheFirstBoundInTheIfBranchOnly' => [
                'code' => '<?php
                    class A {
                        public static function a(): void {}
                    }
                    class B {
                        public static function b(): void {}
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function f(string $c, bool $flag): void {
                        if ($flag) {
                            if (!is_a($c, A::class, true)) {
                                return;
                            }
                        } else {
                            // not narrowed
                        }

                        $c::a();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:25 - Method B::a does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfAClassStringOfATemplateNarrowedInBranchesIsLookedUpOnEach' => [
                'code' => '<?php
                    abstract class Base {}
                    final class First extends Base {
                        public static function first(): void {}
                    }
                    final class Second extends Base {
                        public static function second(): void {}
                    }

                    /**
                     * @template T of Base
                     * @param class-string<T> $c
                     */
                    function f(string $c, bool $flag): void {
                        if ($flag) {
                            if (!is_a($c, First::class, true)) {
                                return;
                            }
                        } else {
                            if (!is_a($c, Second::class, true)) {
                                return;
                            }
                        }

                        $c::first();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:25:25 - Method Second::first does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfAClassStringOfATemplateNarrowedInThreeBranchesIsLookedUpOnEach' => [
                'code' => '<?php
                    abstract class Base {}
                    final class First extends Base {}
                    final class Second extends Base {}
                    final class Third extends Base {
                        public static function third(): void {}
                    }

                    /**
                     * @template T of Base
                     * @param class-string<T> $c
                     */
                    function g(string $c, int $n): void {
                        if ($n === 1) {
                            if (!is_a($c, First::class, true)) {
                                return;
                            }
                        } elseif ($n === 2) {
                            if (!is_a($c, Second::class, true)) {
                                return;
                            }
                        } else {
                            if (!is_a($c, Third::class, true)) {
                                return;
                            }
                        }

                        $c::third();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:28:25 - Method Second::third does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfOneBoundOfATemplateBoundedByAUnionIsMissingOnTheOther' => [
                'code' => '<?php
                    final class Ints {
                        /** @param callable(int): int $cb */
                        public static function map(callable $cb): int { return $cb(1); }
                        public static function onlyHere(): int { return 1; }
                    }
                    final class NullableInts {
                        /** @param callable(?int): int $cb */
                        public static function map(callable $cb): int { return $cb(null); }
                    }

                    /**
                     * @template T of Ints|NullableInts
                     * @param T $object
                     */
                    function f(object $object): int {
                        return $object::onlyHere();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:32 - Method NullableInts::onlyhere does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfOneBoundOfAClassStringOfATemplateBoundedByAUnionIsMissingOnTheOther' => [
                'code' => '<?php
                    final class Ints {
                        /** @param callable(int): int $cb */
                        public static function map(callable $cb): int { return $cb(1); }
                        public static function onlyHere(): int { return 1; }
                    }
                    final class NullableInts {
                        /** @param callable(?int): int $cb */
                        public static function map(callable $cb): int { return $cb(null); }
                    }

                    /**
                     * @template T of Ints|NullableInts
                     * @param class-string<T> $class
                     */
                    function f(string $class): int {
                        return $class::onlyHere();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:32 - Method NullableInts::onlyhere does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'argumentOfAStaticMethodOfATemplateBoundedByAClassStringIsChecked' => [
                'code' => '<?php
                    final class Ints {
                        public static function get(int $i): int { return $i; }
                    }
                    final class Strings {
                        public static function get(int $i): string { return (string) $i; }
                        public static function onlyHere(): int { return 1; }
                    }

                    /**
                     * @template T of class-string<Ints>
                     * @param T $class
                     */
                    function f(string $class): int {
                        return $class::get("a");
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:44 - Argument 1 of Ints::get expects int, but \'a\' provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodIsMissingOnOneOfTheClassStringsBoundingATemplate' => [
                'code' => '<?php
                    final class Ints {
                        public static function get(int $i): int { return $i; }
                    }
                    final class Strings {
                        public static function get(int $i): string { return (string) $i; }
                        public static function onlyHere(): int { return 1; }
                    }

                    /**
                     * @template T of class-string<Strings>|class-string<Ints>
                     * @param T $class
                     */
                    function f(string $class): int {
                        return $class::onlyHere();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:32 - Method Ints::onlyhere does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodIsMissingOnOneOfTheLiteralClassStringsBoundingATemplate' => [
                'code' => '<?php
                    final class Ints {
                        public static function get(int $i): int { return $i; }
                    }
                    final class Strings {
                        public static function get(int $i): string { return (string) $i; }
                        public static function onlyHere(): int { return 1; }
                    }

                    /**
                     * @template T of Strings::class|Ints::class
                     * @param T $class
                     */
                    function f(string $class): int {
                        return $class::onlyHere();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:32 - Method Ints::onlyhere does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodIsMissingOnOneBoundOfTheTemplateBoundingATemplate' => [
                'code' => '<?php
                    final class Ints {
                        public static function get(int $i): int { return $i; }
                    }
                    final class Strings {
                        public static function get(int $i): string { return (string) $i; }
                        public static function onlyHere(): int { return 1; }
                    }

                    /**
                     * @template T of Strings|Ints
                     * @template U of T
                     * @param T $first
                     * @param U $second
                     */
                    function f(object $first, object $second): int {
                        return $second::onlyHere() + $first::class;
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:32 - Method Ints::onlyhere does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfATemplateBoundedByANullableClass' => [
                'code' => '<?php
                    final class Ints {
                        public static function get(int $i): int { return $i; }
                    }
                    final class Strings {
                        public static function get(int $i): string { return (string) $i; }
                        public static function onlyHere(): int { return 1; }
                    }

                    /**
                     * @template T of Ints|null
                     * @param T $object
                     */
                    function f(?Ints $object): int {
                        return $object::get(1);
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:32 - Type null cannot be called as a class',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfATemplateBoundedByAString' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T $class
                     */
                    function f(string $class): void {
                        $class::get();
                    }',
                'error_message' => 'InvalidStringClass',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'suppressedNoValueInAClosureGivenToAUnionOfGenericObjectsIsMixed' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param callable(T): int $_cb */
                        public function sum(callable $_cb): void {}
                    }

                    /** @param Query<int>|Query<string> $q */
                    function f(Query $q, int $n): void {
                        $q->sum(function (int|string $_v) use ($n): int {
                            if (is_string($n)) {
                                /** @psalm-suppress NoValue */
                                $copy = $n;
                                return strlen($copy);
                            }
                            return 1;
                        });
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:47',
                'error_levels' => ['TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'redundantArgumentNextToAClosureGivenToAUnionOfGenericObjects' => [
                'code' => '<?php
                    /** @template T */
                    final class Query {
                        /** @param callable(T): int $_cb */
                        public function sum(callable $_cb, int $_offset, ?int $_limit): void {}
                    }

                    /** @param Query<int>|Query<string> $q */
                    function f(Query $q, int $i): void {
                        $q->sum(fn(int|string $_v): int => 1, $i ?? 0, $i = null);
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:63',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'conditionInAClosureRedundantForEachOfAUnionOfClosures' => [
                'code' => '<?php
                    /** @param (Closure(callable(int): int): int)|(Closure(callable(int): int): string) $f */
                    function f(Closure $f): int|string {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:55',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'conditionInAClosureRedundantForEachOfAUnionOfInvokableObjects' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }
                    final class B {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    function f(A|B $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:55',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'conditionInAClosureRedundantForEachOfAUnionOfCallableObjects' => [
                'code' => '<?php
                    /** @param (callable-object(callable(int): int): int)|(callable-object(callable(int): int): string) $f */
                    function f(object $f): int|string {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:55',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'conditionInAClosureRedundantForAClosureAndAnInvokableObject' => [
                'code' => '<?php
                    final class B {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    /** @param (Closure(callable(int): int): int)|B $f */
                    function f(Closure|B $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:55',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'conditionInAClosureRedundantForAFunctionAndAnInvokableObject' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    /** @param callable(int): int $cb */
                    function g(callable $cb): int { return $cb(1); }

                    /** @param "g"|A $f */
                    function f(string|A $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:55',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'conditionInAClosureRedundantForEachOfThreeFunctionsWhenTheFirstReturnsMixed' => [
                'code' => '<?php
                    /** @param callable(int): int $cb */
                    function g(callable $cb): mixed { return $cb(1); }
                    /** @param callable(int): int $cb */
                    function h(callable $cb): int { return $cb(1); }
                    /** @param callable(int): int $cb */
                    function i(callable $cb): int { return $cb(1); }

                    /** @param "g"|"h"|"i" $f */
                    function f(string $f): mixed {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:55',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'conditionInAClosureRedundantForAnInvokableObjectAndACallableArray' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }
                    final class B {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }

                    /** @param A|array{B, "__invoke"} $f */
                    function f(A|array $f): int {
                        return $f(fn(?int $i): int => $i ?? 0);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:55',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'castOfALiteralInAClosureGivenToAnInvokableObjectOrACallableString' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(): int $cb */
                        public function __invoke(callable $cb): int { return $cb(); }
                    }

                    /** @param A|callable-string $f */
                    function f(A|string $f): void {
                        $f(fn(): int => (int) 1);
                    }',
                'error_message' => 'RedundantCast - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:41',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'castOfALiteralInAClosureGivenToAnInvokableObjectOrACallable' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(): int $cb */
                        public function __invoke(callable $cb): int { return $cb(); }
                    }

                    function f(A|callable $f): void {
                        $f(fn(): int => (int) 1);
                    }',
                'error_message' => 'RedundantCast - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:41',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'castInAClosureOfAVariableAssignedByTheNextArgumentOfAUnionOfInvokableObjects' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(): int $cb */
                        public function __invoke(callable $cb, string $_s): int { return $cb(); }
                    }
                    final class B {
                        /** @param callable(): int $cb */
                        public function __invoke(callable $cb, string $_s): int { return $cb(); }
                    }

                    function f(A|B $f): void {
                        $i = 1;
                        $f(fn(): int => (int) $i, $i = "2");
                    }',
                'error_message' => 'RedundantCast - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:41',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'argumentErrorInAClosureForOneOfAUnionOfClosures' => [
                'code' => '<?php
                    /** @param (Closure(callable(?int): int): int)|(Closure(callable(int): int): int) $f */
                    function f(Closure $f): int {
                        return $f(fn(?int $i): int => abs($i));
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:59',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'argumentErrorInAClosureForOneOfAUnionOfInvokableObjects' => [
                'code' => '<?php
                    final class A {
                        /** @param callable(int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(1); }
                    }
                    final class B {
                        /** @param callable(?int): int $cb */
                        public function __invoke(callable $cb): int { return $cb(null); }
                    }

                    function f(A|B $f): int {
                        return $f(fn(?int $i): int => abs($i));
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:59',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'argumentErrorInAClosureForOneOfTwoFunctions' => [
                'code' => '<?php
                    /** @param callable(?int): int $cb */
                    function g(callable $cb): int { return $cb(null); }
                    /** @param callable(int): int $cb */
                    function h(callable $cb): int { return $cb(1); }

                    /** @param "g"|"h" $f */
                    function f(string $f): int {
                        return $f(fn(?int $i): int => abs($i));
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:59',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrowFunctionReadingAVariableDefinedInAnIfIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): ?int {
                        if (rand(0, 1)) {
                            $y = 1;
                        }

                        $f = fn(): ?int => $y;

                        return $f();
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:44',
            ],
            'useOfAVariableDefinedByAPreviousIterationIsPossiblyUndefinedAtTheUse' => [
                'code' => '<?php
                    function f(array $xs): void {
                        foreach ($xs as $_) {
                            $f = function () use ($a): ?string {
                                return $a;
                            };
                            echo (string) $f();
                            $a = "s";
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:51',
            ],
            'useOfAVariableExtractedFromAnOptionalKeyIsPossiblyUndefinedAtTheUse' => [
                'code' => '<?php
                    /** @param array{x?: int} $data */
                    function f(array $data): ?int {
                        extract($data);
                        $f = function () use ($x): ?int {
                            return $x;
                        };
                        return $f();
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:47'
                    . ' - Possibly undefined variable $x',
            ],
            'arrowFunctionReadingAVariableDefinedByAPreviousIterationIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(array $xs): void {
                        foreach ($xs as $_) {
                            $f = fn(): ?string => $a;
                            echo (string) $f();
                            $a = "s";
                        }
                    }',
                'error_message' => 'PossiblyUndefinedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:51',
            ],
            'FirstClassCallable:InstanceMethod:InheritedReturnTypeKeepsTheOwnParameterType' => [
                'code' => '<?php
                    interface Fmt {
                        /** @return non-empty-string */
                        public function fmt($x);
                    }

                    final class F implements Fmt {
                        #[Override]
                        public function fmt(int|string $x) {
                            return "a" . $x;
                        }
                    }

                    $fmt = (new F())->fmt(...);
                    $fmt([]);',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['MissingParamType'],
                'php_version' => '8.1',
            ],
            'byValueUseOfAVariableThatIsNotDefinedYet' => [
                'code' => '<?php
                    $f = function () use ($total): int {
                        return 1;
                    };',
                'error_message' => 'UndefinedVariable',
            ],
            'closureWithSelfParamCalledInATraitRejectsAnotherClass' => [
                'code' => '<?php
                    trait Walks {
                        public function direct(): void {
                            $f = function (self $other): void {};
                            $f(new stdClass());
                        }
                    }

                    final class Walker {
                        use Walks;
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32 - Argument 1 expects Walker',
            ],
            'closureWithSelfParamFromATraitIsTheUsingClassInAnotherClass' => [
                'code' => '<?php
                    trait Hands {
                        public function handOver(Taker $t): void {
                            $t->take(function (self $other): void {});
                        }
                    }

                    final class Giver {
                        use Hands;
                    }

                    final class Taker {
                        /** @param Closure(Taker): void $f */
                        public function take(Closure $f): void {
                            $f($this);
                        }
                    }',
                'error_message' => 'expects Closure[impure](Taker):void, but Closure[pure](Giver):void provided',
            ],
            'closureWithSelfReturnInATraitRejectsAnotherClass' => [
                'code' => '<?php
                    trait Clones {
                        public function viaClosure(): object {
                            $f = fn(): self => new stdClass();
                            return $f();
                        }
                    }

                    final class Sheep {
                        use Clones;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:48'
                    . ' - The inferred type \'stdClass\' does not match the declared return type \'Sheep',
            ],
            'closureWithSelfReturnInATraitRejectsTheParentOfTheUsingClass' => [
                'code' => '<?php
                    trait Clones {
                        public function viaClosure(): object {
                            $f = function (): self { return new Animal(); };
                            return $f();
                        }
                    }

                    class Animal {}

                    final class Sheep extends Animal {
                        use Clones;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:61'
                    . ' - The type \'Animal\' is more general than the declared return type \'Sheep',
            ],
            'closureWithConditionalDocblockAndSelfReturnInATraitRejectsAnotherClass' => [
                'code' => '<?php
                    trait Clones {
                        public function viaClosure(): object {
                            $f =
                                /** @return ($x is int ? mixed : self) */
                                function (int|string $x): self { return new stdClass(); };
                            return $f("a");
                        }
                    }

                    final class Sheep {
                        use Clones;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:73'
                    . ' - The inferred type \'stdClass\' does not match the declared return type \'Sheep',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inferredClosureParamTypeInArrayDoesNotLeakAcrossTraitUsers' => [
                'code' => '<?php
                    final class Typed {
                        /** @param array{x?: Closure(int): mixed} $callbacks */
                        public function run(array $callbacks): void {}
                    }

                    final class Untyped {
                        /** @param array<string, Closure> $callbacks */
                        public function run(array $callbacks): void {}
                    }

                    trait RunsCallbacks {
                        public function go(): void {
                            $this->runner()->run(["x" => function ($q): void {
                                $_ = $q;
                            }]);
                        }
                    }

                    final class UsesTyped {
                        use RunsCallbacks;
                        private function runner(): Typed { return new Typed(); }
                    }

                    final class UsesUntyped {
                        use RunsCallbacks;
                        private function runner(): Untyped { return new Untyped(); }
                    }',
                'error_message' => 'MissingClosureParamType',
            ],
            'inferredClosureParamTypeDoesNotLeakAcrossTraitUsersDirect' => [
                'code' => '<?php
                    final class Typed {
                        /** @param Closure(int): mixed $callback */
                        public function run(Closure $callback): void {}
                    }

                    final class Untyped {
                        public function run(Closure $callback): void {}
                    }

                    trait RunsCallbacks {
                        public function go(): void {
                            $this->runner()->run(function ($q): void {
                                $_ = $q;
                            });
                        }
                    }

                    final class UsesTyped {
                        use RunsCallbacks;
                        private function runner(): Typed { return new Typed(); }
                    }

                    final class UsesUntyped {
                        use RunsCallbacks;
                        private function runner(): Untyped { return new Untyped(); }
                    }',
                'error_message' => 'MissingClosureParamType',
            ],
            'inferredClosureParamTypeDoesNotLeakAcrossTraitUsersToMixed' => [
                'code' => '<?php
                    final class Typed {
                        /** @param Closure(int): mixed $callback */
                        public function run(Closure $callback): void {}
                    }

                    final class AcceptsMixed {
                        /** @param mixed $callback */
                        public function run($callback): void {}
                    }

                    trait RunsCallbacks {
                        public function go(): void {
                            $this->runner()->run(function ($q): void {
                                $_ = $q;
                            });
                        }
                    }

                    final class UsesTyped {
                        use RunsCallbacks;
                        private function runner(): Typed { return new Typed(); }
                    }

                    final class UsesMixed {
                        use RunsCallbacks;
                        private function runner(): AcceptsMixed { return new AcceptsMixed(); }
                    }',
                'error_message' => 'MissingClosureParamType',
            ],
            'narrowedClosureParamTypeDoesNotLeakAcrossTraitUsers' => [
                'code' => '<?php
                    class Base {}
                    final class Sub extends Base {
                        public function onlyOnSub(): void {}
                    }

                    final class NarrowRunner {
                        /** @param Closure(Sub): void $callback */
                        public function run(Closure $callback): void {}
                    }

                    final class UntypedRunner {
                        public function run(Closure $callback): void {}
                    }

                    trait RunsCallbacks {
                        public function go(): void {
                            $this->runner()->run(function (Base $q): void {
                                $q->onlyOnSub();
                            });
                        }
                    }

                    final class UsesNarrow {
                        use RunsCallbacks;
                        private function runner(): NarrowRunner { return new NarrowRunner(); }
                    }

                    final class UsesUntyped {
                        use RunsCallbacks;
                        private function runner(): UntypedRunner { return new UntypedRunner(); }
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'inferredGenericCallableTemplateDoesNotLeakAcrossTraitUsers' => [
                'code' => '<?php
                    final class GenericRunner {
                        /** @param Closure<T>(T): T $callback */
                        public function run(Closure $callback): void {}
                    }

                    final class MixedRunner {
                        /** @psalm-suppress MissingParamType */
                        public function run($callback): void {}
                    }

                    trait RunsCallbacks {
                        public function go(): void {
                            $this->runner()->run(function ($q) {
                                return $q;
                            });
                        }
                    }

                    final class UsesGeneric {
                        use RunsCallbacks;
                        private function runner(): GenericRunner { return new GenericRunner(); }
                    }

                    final class UsesMixed {
                        use RunsCallbacks;
                        private function runner(): MixedRunner { return new MixedRunner(); }
                    }',
                'error_message' => 'MissingClosureParamType',
            ],
            'inferredClosureParamTypeInTraitPropertyHookDoesNotLeakAcrossTraitUsers' => [
                'code' => '<?php
                    final class Typed {
                        /** @param Closure(int): void $callback */
                        public function run(Closure $callback): void {}
                    }

                    final class Untyped {
                        public function run(Closure $callback): void {}
                    }

                    trait RunsInHook {
                        public int $prop {
                            get {
                                $this->runner()->run(function ($q): void {
                                    $_ = $q;
                                });
                                return 1;
                            }
                        }
                    }

                    final class UsesTyped {
                        use RunsInHook;
                        private function runner(): Typed { return new Typed(); }
                    }

                    final class UsesUntyped {
                        use RunsInHook;
                        private function runner(): Untyped { return new Untyped(); }
                    }',
                'error_message' => 'MissingClosureParamType',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'inferredClosureParamTypeDoesNotLeakToTheNextLoopPass' => [
                'code' => '<?php
                    final class A {
                        /** @param Closure(int): void $c */
                        public function run(Closure $c): void {}
                    }

                    final class B {
                        public function run(Closure $c): void {}
                    }

                    function f(bool $flag): void {
                        $x = new A();
                        while ($flag) {
                            $x->run(function ($q): void {
                                $_ = $q;
                            });
                            $x = new B();
                        }
                    }',
                'error_message' => 'MissingClosureParamType',
            ],
            'inferredClosureParamTypeDoesNotLeakToAnotherReceiverOfTheCall' => [
                'code' => '<?php
                    final class A {
                        /** @param Closure(int): void $c */
                        public function run(Closure $c): void {}
                    }

                    final class B {
                        public function run(Closure $c): void {}
                    }

                    function f(B|A $x): void {
                        $x->run(function ($q): void {
                            $_ = $q;
                        });
                    }',
                'error_message' => 'MissingClosureParamType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inferredClosureParamTypeDoesNotLeakToAnotherCalleeOfTheCall' => [
                'code' => '<?php
                    final class A {
                        /** @param Closure(int): void $c */
                        public function run(Closure $c): void {}
                    }

                    final class B {
                        public function run(Closure $c): void {}
                    }

                    /** @param Closure(Closure(int): void): void|Closure(Closure): void $f */
                    function f(Closure $f): void {
                        $f(function ($q): void {
                            $_ = $q;
                        });
                    }',
                'error_message' => 'MissingClosureParamType',
            ],
            'inferredParamTypeOfAClosureInAnArrayDoesNotLeakToTheNextLoopPass' => [
                'code' => '<?php
                    final class A {
                        /** @param array<string, Closure(int): void> $c */
                        public function run(array $c): void {}
                    }

                    final class B {
                        /** @param array<string, Closure> $c */
                        public function run(array $c): void {}
                    }

                    function f(bool $flag): void {
                        $x = new A();
                        while ($flag) {
                            $x->run(["k" => function ($q): void {
                                $_ = $q;
                            }]);
                            $x = new B();
                        }
                    }',
                'error_message' => 'MissingClosureParamType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inferredParamTypeOfAClosureInAnArrayDoesNotLeakToAnotherReceiverOfTheCall' => [
                'code' => '<?php
                    final class A {
                        /** @param array<string, Closure(int): void> $c */
                        public function run(array $c): void {}
                    }

                    final class B {
                        /** @param array<string, Closure> $c */
                        public function run(array $c): void {}
                    }

                    function f(B|A $x): void {
                        $x->run(["k" => function ($q): void {
                            $_ = $q;
                        }]);
                    }',
                'error_message' => 'MissingClosureParamType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inferredParamTypeOfAClosureInAnArrayDoesNotLeakToAnotherCalleeOfTheCall' => [
                'code' => '<?php
                    /** @param Closure(array<string, Closure>): void|Closure(array<string, Closure(int): void>): void $f */
                    function f(Closure $f): void {
                        $f(["k" => function ($q): void {
                            $_ = $q;
                        }]);
                    }',
                'error_message' => 'MissingClosureParamType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'conditionInAClosureInAnArrayIsContradictoryForEachReceiver' => [
                'code' => '<?php
                    final class A {
                        /** @param array<string, Closure(int): void> $c */
                        public function run(array $c): void {}
                    }

                    final class B {
                        /** @param array<string, Closure(float): void> $c */
                        public function run(array $c): void {}
                    }

                    function f(A|B $x): void {
                        $x->run(["k" => function ($q): void {
                            if (is_string($q)) {
                                echo $q;
                            }
                        }]);
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'wrongArg' => [
                'code' => '<?php
                    $bar = ["foo", "bar"];

                    $bam = array_map(
                        function(int $a): int {
                            return $a + 1;
                        },
                        $bar
                    );',
                'error_message' => 'InvalidScalarArgument',
            ],
            'noReturn' => [
                'code' => '<?php
                    $bar = ["foo", "bar"];

                    $bam = array_map(
                        function(string $a): string {
                        },
                        $bar
                    );',
                'error_message' => 'InvalidReturnType',
            ],
            'possiblyNullFunctionCall' => [
                'code' => '<?php
                    /**
                     * @var Closure|null $foo
                     */
                    $foo = null;

                    $foo =
                        /** @param mixed $bar */
                        function ($bar) use (&$foo): string
                        {
                            if (is_array($bar)) {
                                return $foo($bar);
                            }

                            return $bar;
                        };',
                'error_message' => 'MixedReturnStatement',
            ],
            'wrongParamType' => [
                'code' => '<?php
                    $take_string = function(string $s): string { return $s; };
                    $take_string(42);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'missingClosureReturnType' => [
                'code' => '<?php
                    $a = function() {
                        return "foo";
                    };',
                'error_message' => 'MissingClosureReturnType',
            ],
            'missingClosureReturnTypeShowsTheTypeArgumentsOfANewObject' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T ...$items */
                        public function __construct(mixed ...$items) { $this->items = array_values($items); }

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }

                    $box = function() {
                        return new Box(1);
                    };',
                'error_message' => 'Closure does not have a return type, expecting Box<1',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'returnsTypedClosureWithBadReturnType' => [
                'code' => '<?php
                    /**
                     * @param Closure(int):int $f
                     * @param Closure(int):int $g
                     *
                     * @return Closure(int):string
                     */
                    function foo(Closure $f, Closure $g) : Closure {
                        return function (int $x) use ($f, $g) : int {
                            return $f($g($x));
                        };
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'returnsTypedCallableWithBadReturnType' => [
                'code' => '<?php
                    /**
                     * @param Closure(int):int $f
                     * @param Closure(int):int $g
                     *
                     * @return callable(int):string
                     */
                    function foo(Closure $f, Closure $g) : callable {
                        return function (int $x) use ($f, $g) : int {
                            return $f($g($x));
                        };
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'returnsTypedClosureWithBadParamType' => [
                'code' => '<?php
                    /**
                     * @param Closure(int):int $f
                     * @param Closure(int):int $g
                     *
                     * @return Closure(string):int
                     */
                    function foo(Closure $f, Closure $g) : Closure {
                        return function (int $x) use ($f, $g) : int {
                            return $f($g($x));
                        };
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'returnsTypedCallableWithBadParamType' => [
                'code' => '<?php
                    /**
                     * @param Closure(int):int $f
                     * @param Closure(int):int $g
                     *
                     * @return callable(string):int
                     */
                    function foo(Closure $f, Closure $g) : callable {
                        return function (int $x) use ($f, $g) : int {
                            return $f($g($x));
                        };
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'returnsTypedClosureWithBadCall' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    class C {}
                    class D {}

                    /**
                     * @param Closure(B):A $f
                     * @param Closure(C):B $g
                     *
                     * @return Closure(C):A
                     */
                    function foo(Closure $f, Closure $g) : Closure {
                        return function (int $x) use ($f, $g) : int {
                            return $f($g($x));
                        };
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'returnsTypedClosureWithSubclassParam' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    class C {}
                    class C2 extends C {}

                    /**
                     * @param Closure(B):A $f
                     * @param Closure(C):B $g
                     *
                     * @return Closure(C):A
                     */
                    function foo(Closure $f, Closure $g) : Closure {
                        return function (C2 $x) use ($f, $g) : A {
                            return $f($g($x));
                        };
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'returnsTypedClosureWithSubclassReturn' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    class C {}
                    class A2 extends A {}

                    /**
                     * @param Closure(B):A $f
                     * @param Closure(C):B $g
                     *
                     * @return Closure(C):A2
                     */
                    function foo(Closure $f, Closure $g) : Closure {
                        return function (C $x) use ($f, $g) : A {
                            return $f($g($x));
                        };
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'returnsTypedClosureFromCallable' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    class C {}

                    /**
                     * @param Closure(B):A $f
                     * @param Closure(C):B $g
                     *
                     * @return callable(C):A
                     */
                    function foo(Closure $f, Closure $g) : callable {
                        return function (C $x) use ($f, $g) : A {
                            return $f($g($x));
                        };
                    }

                    /**
                     * @param Closure(B):A $f
                     * @param Closure(C):B $g
                     *
                     * @return Closure(C):A
                     */
                    function bar(Closure $f, Closure $g) : Closure {
                        return foo($f, $g);
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'undefinedVariable' => [
                'code' => '<?php
                    $a = function() use ($i) {};',
                'error_message' => 'UndefinedVariable',
            ],
            'voidReturningArrayMap' => [
                'code' => '<?php
                    $arr = array_map(
                        function(int $i) : void {
                            echo $i;
                        },
                        [1, 2, 3]
                    );

                    foreach ($arr as $a) {
                        if ($a) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'closureFromCallableInvokableNamedClassWrongArgs' => [
                'code' => '<?php
                    namespace NS;
                    use Closure;

                    /** @param Closure(string):bool $c */
                    function acceptsIntToBool(Closure $c): void {}

                    class NamedInvokable {
                        public function __invoke(int $p): bool {
                            return $p > 0;
                        }
                    }

                    acceptsIntToBool(Closure::fromCallable(new NamedInvokable));',
                'error_message' => 'InvalidScalarArgument',
            ],
            'undefinedClassForCallable' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(UndefinedClass $o) {}
                    }
                    new Foo(function() : void {});',
                'error_message' => 'UndefinedClass',
            ],
            'useDuplicateName' => [
                'code' => '<?php
                    $foo = "bar";

                    $a = function (string $foo) use ($foo) : string {
                      return $foo;
                    };',
                'error_message' => 'DuplicateParam',
            ],
            'privateCallable' => [
                'code' => '<?php
                    class Base  {
                        private function privateMethod() : void {}
                    }

                    class Example extends Base {
                        public function test() : Closure {
                            return Closure::fromCallable([$this, "privateMethod"]);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'prohibitCallableWithRequiredArg' => [
                'code' => '<?php
                    /**
                     * @param Closure():int $x
                     */
                    function accept_closure($x) : void {
                        $x();
                    }
                    accept_closure(
                      function (int $x) : int {
                        return $x;
                      }
                    );',
                'error_message' => 'InvalidArgument',
            ],
            'useClosureDocblockType' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    function takesA(A $_a) : void {}
                    function takesB(B $_b) : void {}

                    $getAButReallyB = /** @return A */ function() {
                        return new B;
                    };

                    takesA($getAButReallyB());
                    takesB($getAButReallyB());',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:28 - Argument 1 of takesB expects B, but parent type A provided',
            ],
            'noCrashWhenComparingIllegitimateCallable' => [
                'code' => '<?php
                    class C {}

                    function foo() : C {
                        return fn (int $i) => "";
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'detectImplicitVoidReturn' => [
                'code' => '<?php
                    /**
                     * @param Closure():Exception $c
                     */
                    function takesClosureReturningException(Closure $c) : void {
                        echo $c()->getMessage();
                    }

                    takesClosureReturningException(
                        function () {
                            echo "hello";
                        }
                    );',
                'error_message' => 'InvalidArgument',
            ],
            'undefinedVariableInInterpolatedString' => [
                'code' => '<?php
                    fn(): string => "$a";
                ',
                'error_message' => 'UndefinedVariable',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'undefinedVariableInStringCast' => [
                'code' => '<?php
                    fn(): string => (string) $a;
                ',
                'error_message' => 'UndefinedVariable',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'closureInvalidArg' => [
                'code' => '<?php
                    /** @param Closure(int): string $c */
                    function takesClosure(Closure $c): void {}

                    takesClosure(5);',
                'error_message' => 'InvalidArgument',
            ],
            'FirstClassCallable:UndefinedMethod' => [
                'code' => '<?php
                    $queue = new \SplQueue;
                    $closure = $queue->undefined(...);
                    $count = $closure();
                ',
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:UndefinedMagicInstanceMethod' => [
                'code' => '<?php
                    class Test {
                        public function __call(string $name, array $args): mixed {
                            return match ($name) {
                                default => throw new \Error("Undefined method"),
                            };
                        }
                    }
                    $test = new Test();
                    $closure = $test->length(...);
                    $length = $closure();
                ',
                'error_message' => 'UndefinedMagicMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:UndefinedMagicInstanceMethodOfASealedClassWithAnotherUnsealedOne' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    final class Loose {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    final class Strict {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    $loose = (new Loose())->anything(...);
                    $strict = (new Strict())->anything(...);
                ',
                'error_message' => 'UndefinedMagicMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:47 - Magic method Strict::anything does not exist',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:UndefinedMagicStaticMethod' => [
                'code' => '<?php
                    class Test {
                        public static function __callStatic(string $name, array $args): mixed {
                            return match ($name) {
                                default => throw new \Error("Undefined method"),
                            };
                        }
                    }
                    $closure = Test::length(...);
                    $length = $closure();
                ',
                'error_message' => 'MixedAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethodOfAClassName' => [
                'code' => '<?php
                    final class Test {
                        public function length(): int { return 1; }
                    }
                    $closure = Test::length(...);
                ',
                'error_message' => 'InvalidStaticInvocation',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:InstanceMethodThroughSelfInAStaticMethod' => [
                'code' => '<?php
                    final class Test {
                        public function length(): int { return 1; }
                        public static function get(): Closure { return self::length(...); }
                    }
                ',
                'error_message' => 'NonStaticSelfCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:AbstractStaticMethod' => [
                'code' => '<?php
                    abstract class Test {
                        abstract public static function length(): int;
                    }
                    $closure = Test::length(...);
                ',
                'error_message' => 'AbstractMethodCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:StaticMethodOfADeprecatedClass' => [
                'code' => '<?php
                    /** @deprecated */
                    final class Test {
                        public static function length(): int { return 1; }
                    }
                    $closure = Test::length(...);
                ',
                'error_message' => 'DeprecatedClass',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:ParentMagicInstanceMethodInStaticContext' => [
                'code' => '<?php
                    /** @method string has(string $s) */
                    class Base {
                        public function __call(string $name, array $args): string { return "x"; }
                    }
                    final class Child extends Base {
                        public static function test(): void {
                            $fcc = parent::has(...);
                        }
                    }
                ',
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:ParentMagicInstanceMethodWithoutCall' => [
                'code' => '<?php
                    /** @method string has(string $s) */
                    class Base {}
                    final class Child extends Base {
                        public function test(): void {
                            $fcc = parent::has(...);
                        }
                    }
                ',
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'closureCalledOnAnObjectCannotReadThePrivatePropertyOfAnotherClass' => [
                'code' => '<?php
                    final class Box {}

                    final class Secret {
                        /** @var int */
                        private $value = 1;
                    }

                    function read(Box $box, Secret $secret): int {
                        return (fn (): int => $secret->value)->call($box);
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'closureBoundInALoopToAnObjectOfClassesNoLongerKnownIsNotRebound' => [
                'code' => '<?php
                    final class A {
                        private int $a = 1;
                    }

                    final class B {
                        private string $a = "b";
                    }

                    function f(): void {
                        $box = new A();
                        for ($i = 0; $i < 2; $i++) {
                            $r = Closure::bind(function (): mixed {
                                return $this->a;
                            }, $box, $box);
                            $box = $i === 0 ? new B() : $box;
                        }
                    }',
                'error_message' => 'InvalidScope',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureBoundToAnObjectWithoutANewScopeKeepsItsScope' => [
                'code' => '<?php
                    final class Box {
                        /** @var int */
                        private $value = 1;
                    }

                    function read(Box $box): ?Closure {
                        return Closure::bind(fn (): int => $box->value, $box);
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'staticClosureCalledOnAnObjectKeepsItsScope' => [
                'code' => '<?php
                    final class Box {
                        /** @var int */
                        private $value = 1;
                    }

                    function read(Box $box): int {
                        return (static fn (): int => $box->value)->call($box);
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'thisInStaticClosure' => [
                'code' => '<?php
                    class C {
                        public string $a = "zzz";
                        public function f(): void {
                            $f = static function (): void {
                                echo $this->a;
                            };
                            $f();
                        }
                    }
                ',
                'error_message' => 'InvalidScope',
            ],
            'thisInStaticArrowFunction' => [
                'code' => '<?php
                    class C {
                        public int $a = 1;
                        public function f(): int {
                            $f = static fn(): int => $this->a;
                            return $f();;
                        }
                    }
                ',
                'error_message' => 'InvalidScope',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'thisInAnArrowFunctionInAStaticArrowFunction' => [
                'code' => '<?php
                    class C {
                        public int $a = 1;
                        public function f(): Closure {
                            return static fn(): Closure => fn(): int => $this->a;
                        }
                    }
                ',
                'error_message' => 'InvalidScope',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'FirstClassCallable:WithNew' => [
                'code' => <<<'PHP'
                    <?php
                        new stdClass(...);
                    PHP,
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:AsAttributeArgument' => [
                'code' => <<<'PHP'
                    <?php
                        #[Attribute]
                        final class Attr {
                            public function __construct(public mixed $a = null) {}
                        }
                        #[Attr(...)]
                        function f(): void {}
                    PHP,
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:7 - Cannot create Closure as attribute argument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:NamedFunction:SignatureNotTakingTheArguments' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param callable(int): int $cb */
                    function takeInts(callable $cb): void {}

                    function f(): void {
                        takeInts(version_compare(...));
                    }
                    PHP,
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'FirstClassCallable:NamedFunction:SignatureNotTakingExcessArguments' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param callable(string, string, string, string): string $cb */
                    function takes4(callable $cb): void {}

                    function f(): void {
                        takes4(strtr(...));
                    }
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'returnByReferenceNonVariableInClosure' => [
                'code' => '<?php
                    function &(): int {
                        return 45;
                    };
                ',
                'error_message' => 'NonVariableReferenceReturn',
            ],
            'returnByReferenceNonVariableInShortClosure' => [
                'code' => '<?php
                    fn &(): int => 45;
                ',
                'error_message' => 'NonVariableReferenceReturn',
            ],
            'nestedArrowFunctionReturningTheWrongType' => [
                'code' => '<?php
                    /** @return Closure(int): Closure(string): int */
                    function build(): Closure {
                        return fn($number) => fn($text) => $text;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'narrowedMutablePropertyOfThisIsNotKnownInAClosure' => [
                'code' => '<?php
                    final class Box {
                        private ?string $value = null;

                        public function f(): void {
                            if ($this->value === null) {
                                return;
                            }

                            $closure = function (): string {
                                return $this->value;
                            };
                            $this->value = null;

                            echo $closure();
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'callableCheckInTheOuterScopeOfAClosureDoesNotCoverItsCalls' => [
                'code' => '<?php
                    function f(mixed $callback, ArrayObject $object): mixed {
                        return is_callable($callback) ? $callback : function () use ($object): void {
                            $object->unknownMethod();
                        };
                    }',
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'functionCheckOfTheOuterScopeOnlyCoversItsFunction' => [
                'code' => '<?php
                    function f(): void {
                        if (function_exists("guarded_function")) {
                            $arrow = fn(): mixed => other_function();
                            $arrow();
                        }
                    }',
                'error_message' => 'UndefinedFunction',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'narrowedReadonlyPropertyThatAllowsPrivateMutationIsNotKnownInAnArrowFunction' => [
                'code' => '<?php
                    final class Box {
                        /** @psalm-readonly-allow-private-mutation */
                        public ?string $value = null;

                        public function reset(): void {
                            $this->value = null;
                        }
                    }

                    function f(Box $box): void {
                        if ($box->value === null) {
                            return;
                        }

                        $arrow = fn (): string => $box->value;

                        echo $arrow();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedMutablePropertyIsNotKnownInAnArrowFunction' => [
                'code' => '<?php
                    final class Box {
                        public ?string $value = null;
                    }

                    function f(Box $box): void {
                        if ($box->value === null) {
                            return;
                        }

                        $arrow = fn (): string => $box->value;

                        echo $arrow();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedReadonlyPropertyOfAVariableHiddenByAParameterOfAnArrowFunction' => [
                'code' => '<?php
                    final class Box {
                        public function __construct(public readonly ?string $value = null) {}
                    }

                    function f(Box $box): void {
                        if ($box->value === null) {
                            return;
                        }

                        $arrow = fn (Box $box): string => $box->value;

                        echo $arrow(new Box());
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedOffsetOfAVariableHiddenByAParameterOfAnArrowFunction' => [
                'code' => '<?php
                    /** @param array<string, ?string> $m */
                    function f(array $m): void {
                        if ($m["a"] === null) {
                            return;
                        }

                        $arrow =
                            /** @param array<string, ?string> $m */
                            fn (array $m): string => $m["a"];

                        echo $arrow(["a" => null]);
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedOffsetOfAKeyHiddenByAParameterOfAnArrowFunction' => [
                'code' => '<?php
                    /** @param array<string, ?string> $m */
                    function f(array $m, string $k): void {
                        if ($m[$k] === null) {
                            return;
                        }

                        $arrow = fn (string $k): string => $m[$k];

                        echo $arrow("b");
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedOffsetOfAKeyHiddenByAParameterOfANestedArrowFunction' => [
                'code' => '<?php
                    /** @param array<string, ?string> $m */
                    function f(array $m, string $k): void {
                        if ($m[$k] === null) {
                            return;
                        }

                        $arrow = fn (): Closure => fn (string $k): string => $m[$k];

                        echo $arrow()("b");
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedOffsetOfAnArrayAccessObjectIsNotKnownInAnArrowFunction' => [
                'code' => '<?php
                    /** @param ArrayObject<string, ?string> $m */
                    function f(ArrayObject $m): void {
                        if ($m["a"] === null) {
                            return;
                        }

                        $arrow = fn (): string => $m["a"];

                        echo $arrow();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedOffsetOfAnArrayAccessObjectInAnArrayIsNotKnownInAnArrowFunction' => [
                'code' => '<?php
                    /** @param array<string, ArrayObject<string, ?string>> $m */
                    function f(array $m): void {
                        if ($m["o"]["a"] === null) {
                            return;
                        }

                        $arrow = fn (): string => $m["o"]["a"];

                        echo $arrow();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedOffsetOfASuperglobalIsNotKnownInAnArrowFunction' => [
                'code' => '<?php
                    /** @param non-empty-string $k */
                    function f(string $k): void {
                        if (!isset($_GET[$k]) || !is_string($_GET[$k])) {
                            return;
                        }

                        $arrow = fn (): string => $_GET[$k];

                        $_GET[$k] = [];

                        echo strlen($arrow());
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedOffsetBoundToAReferenceIsNotKnownInAnArrowFunction' => [
                'code' => '<?php
                    /** @param array<string, ?string> $m */
                    function f(array $m, string $k): void {
                        $ref = &$m[$k];

                        if ($m[$k] === null) {
                            return;
                        }

                        $arrow = fn (): string => $m[$k];

                        $ref = null;

                        echo $arrow();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedOffsetThatIsAReferenceIsNotKnownInAnArrowFunction' => [
                'code' => '<?php
                    /** @param array<string, ?string> $m */
                    function f(array $m, string $k, ?string $x): void {
                        $m[$k] = &$x;

                        if ($m[$k] === null) {
                            return;
                        }

                        $arrow = fn (): string => $m[$k];

                        $x = null;

                        echo $arrow();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedMutablePropertyOfAnObjectInAnArrayIsNotKnownInAnArrowFunction' => [
                'code' => '<?php
                    final class Box {
                        public ?string $value = null;
                    }

                    /** @param array<string, Box> $m */
                    function f(array $m): void {
                        if ($m["o"]->value === null) {
                            return;
                        }

                        $arrow = fn (): string => $m["o"]->value;

                        echo $arrow();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedPropertyOfAMutableObjectInAnImmutableOneIsNotKnownInAnArrowFunction' => [
                'code' => '<?php
                    final class Child {
                        public ?string $value = null;
                    }

                    /** @psalm-immutable */
                    final class Box {
                        public function __construct(public Child $child) {}
                    }

                    function f(Box $box): void {
                        if ($box->child->value === null) {
                            return;
                        }

                        $arrow = fn (): string => $box->child->value;

                        echo $arrow();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'recursiveClosureCalledThroughItsByReferenceUseChecksItsParams' => [
                'code' => '<?php
                    $factorial = function (int $x) use (&$factorial): int {
                        if ($x === 1) {
                            return 1;
                        }

                        return $factorial("a");
                    };',
                'error_message' => 'InvalidScalarArgument',
            ],
        ];
    }
}
