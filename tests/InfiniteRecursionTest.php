<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class InfiniteRecursionTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'callsOfItselfThatOnlySomePathsReach' => [
                'code' => <<<'PHP'
                    <?php
                    class Node {
                        public ?Node $next = null;

                        public function depth(int $n): int {
                            return $n === 0 ? 0 : $this->depth($n - 1);
                        }

                        public function guarded(bool $done): int {
                            if ($done) {
                                return 1;
                            }

                            return $this->guarded(true);
                        }

                        public function afterAThrow(int $n): int {
                            if ($n < 0) {
                                throw new InvalidArgumentException();
                            }

                            return $n === 0 ? 0 : $this->afterAThrow($n - 1);
                        }

                        public function andRight(bool $b): bool {
                            return $b && $this->andRight(false);
                        }

                        public function orRight(bool $b): bool {
                            return $b || $this->orRight(true);
                        }

                        public function coalesceRight(?int $i): int {
                            return $i ?? $this->coalesceRight(1);
                        }

                        public function last(): Node {
                            return $this->next?->last() ?? $this;
                        }

                        public function matched(int $i): int {
                            return match ($i) {
                                0 => 0,
                                default => $this->matched($i - 1),
                            };
                        }

                        public function inALoop(int $i): int {
                            while ($i > 0) {
                                $i = $this->inALoop($i - 1);
                            }

                            return $i;
                        }

                        public function inAClosure(): Closure {
                            return function (): Closure {
                                return $this->inAClosure();
                            };
                        }

                        public function inAnArrowFunction(): Closure {
                            return fn(): Closure => $this->inAnArrowFunction();
                        }

                        public function asAClosure(): Closure {
                            return $this->asAClosure(...);
                        }

                        public function onAnotherObject(Node $other): int {
                            return $other->onAnotherObject($this);
                        }

                        /** @return Generator<int, int> */
                        public function generated(): Generator {
                            yield 1;
                            $this->generated();
                        }
                    }

                    class Child extends Node {
                        #[Override]
                        public function depth(int $n): int {
                            return parent::depth($n);
                        }
                    }

                    trait Runs {
                        public function run(): void {
                            $this->run();
                        }
                    }

                    final class UsesRuns {
                        use Runs {
                            run as runFromTheTrait;
                        }

                        public function run(): void {}
                    }

                    function countDown(int $n): int {
                        return $n > 0 ? countDown($n - 1) : 0;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'callsInAFinallyThatTheTryMayNeverReach' => [
                'code' => <<<'PHP'
                    <?php
                    function stop(): never {
                        exit(1);
                    }

                    final class A {
                        public function exits(): void {
                            try {
                                exit(0);
                            } finally {
                                $this->exits();
                            }
                        }

                        public function loopsForever(): void {
                            try {
                                while (true) {
                                    echo 1;
                                }
                            } finally {
                                $this->loopsForever();
                            }
                        }

                        /** @param iterable<int> $items */
                        public function goesThroughAnIterable(iterable $items): void {
                            try {
                                foreach ($items as $item) {
                                    echo $item;
                                }
                            } finally {
                                $this->goesThroughAnIterable($items);
                            }
                        }

                        /** @param list<int> $items */
                        public function appendsToTheArrayItGoesThroughByReference(array $items): void {
                            try {
                                foreach ($items as &$item) {
                                    $items[] = $item;
                                }
                            } finally {
                                $this->appendsToTheArrayItGoesThroughByReference($items);
                            }
                        }

                        public function callsCodeThatNeverReturns(): void {
                            try {
                                echo 1;
                            } catch (RuntimeException $e) {
                                stop();
                            } finally {
                                $this->callsCodeThatNeverReturns();
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callOfAGlobalFunctionWithTheNameOfANamespacedOne' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Strings;

                    function strlen(string $s): int {
                        return \strlen($s);
                    }
                    PHP,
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
            'methodThatReturnsItsOwnCall' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function name(): string {
                            return $this->name();
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion',
            ],
            'methodOfATraitThatOnlyCallsItself' => [
                'code' => <<<'PHP'
                    <?php
                    trait InteractsWithFiles {
                        protected function assertFileMissing(string $file, ?string $directory = null): void {
                            $this->assertFileMissing($file, $directory);
                        }
                    }

                    final class A {
                        use InteractsWithFiles;
                    }
                    PHP,
                'error_message' => 'Method InteractsWithFiles::assertFileMissing() calls itself on every path',
            ],
            'staticMethodCallingItselfThroughSelf' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public static function count(): int {
                            return self::count() + 1;
                        }
                    }
                    PHP,
                'error_message' => 'Method A::count() calls itself on every path',
            ],
            'staticMethodCallingItselfThroughStatic' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        public static function make(): static {
                            return static::make();
                        }
                    }
                    PHP,
                'error_message' => 'Method A::make() calls itself on every path',
            ],
            'functionThatOnlyCallsItself' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Strings;

                    function strlen(string $s): int {
                        return strlen($s);
                    }
                    PHP,
                'error_message' => 'Function Strings\strlen() calls itself on every path',
            ],
            'callInTheConditionOfAnIf' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function ready(): bool {
                            if ($this->ready()) {
                                return true;
                            }

                            return false;
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion',
            ],
            'callInTheLeftOperandOfAnAnd' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function ready(bool $b): bool {
                            return $this->ready($b) && $b;
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion',
            ],
            'callInATryAfterStatementsThatAlwaysContinue' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function retry(int $attempts): void {
                            $attempts++;
                            echo $attempts;

                            try {
                                $this->retry($attempts);
                            } catch (RuntimeException $e) {
                            }
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion',
            ],
            'callInAFinallyAfterAReturnInTheTry' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function close(): int {
                            try {
                                return 1;
                            } finally {
                                $this->close();
                            }
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion',
            ],
            'callInAFinallyAfterAForeachOverAnArrayInTheTry' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int> $items */
                    function flushItems(array $items): void {
                        try {
                            foreach ($items as $item) {
                                echo $item;
                            }
                        } finally {
                            flushItems($items);
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion',
            ],
            'callInAFinallyAfterACatchThatReturns' => [
                'code' => <<<'PHP'
                    <?php
                    function flushBuffer(): void {
                        try {
                            echo 1;
                        } catch (RuntimeException $e) {
                            return;
                        } finally {
                            flushBuffer();
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion',
            ],
            'callInAnArgument' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function size(): int {
                            return strlen((string) $this->size());
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion',
            ],
        ];
    }
}
