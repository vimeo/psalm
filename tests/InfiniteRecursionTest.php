<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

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
            'callAfterAThrowOrAnExitInAnExpression' => [
                'code' => <<<'PHP'
                    <?php
                    final class EndReached extends Exception {}

                    final class Item {
                        public ?Item $parent = null;
                    }

                    final class Walker {
                        public function up(Item $item): never {
                            $parent = $item->parent ?? throw new EndReached();
                            $this->up($parent);
                        }

                        public function down(int $n): never {
                            $n > 0 || throw new EndReached();
                            $this->down($n - 1);
                        }

                        public function downOrExit(int $n): never {
                            $n > 0 or exit(0);
                            $this->downOrExit($n - 1);
                        }

                        public function downInATernary(int $n): never {
                            $n > 0 ? null : throw new EndReached();
                            $this->downInATernary($n - 1);
                        }

                        public function downInAMatch(int $n): never {
                            match (true) {
                                $n > 0 => null,
                                default => throw new EndReached(),
                            };
                            $this->downInAMatch($n - 1);
                        }

                        public function downInAnArgument(?int $n): never {
                            $this->downInAnArgument($n ?? throw new EndReached());
                        }

                        private function stop(): never {
                            exit(0);
                        }

                        public function downOrACallThatNeverReturns(int $n): never {
                            $n > 0 || $this->stop();
                            $this->downOrACallThatNeverReturns($n - 1);
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callInATryWhoseCatchMayReturn' => [
                'code' => <<<'PHP'
                    <?php
                    final class EndReached extends Exception {}

                    final class Numbers {
                        public function sum(int $sum): int {
                            try {
                                return $this->sum($sum + $this->next());
                            } catch (EndReached) {
                                return $sum;
                            }
                        }

                        public function next(): int {
                            throw new EndReached();
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callInACatchThatTheThrowOfTheTryMayNotReach' => [
                'code' => <<<'PHP'
                    <?php
                    final class Retry extends RuntimeException {}

                    function retryOnLogic(): void {
                        try {
                            throw new Retry();
                        } catch (LogicException $e) {
                            retryOnLogic();
                        }
                    }

                    function retryTimes(int $times): void {
                        try {
                            throw new Retry();
                        } catch (Retry $e) {
                            if ($times > 0) {
                                retryTimes($times - 1);
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callInATryAfterWhatMayThrowWithoutACall' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        /** @param Generator<int, int> $items */
                        public function sumItems(Generator $items): int {
                            try {
                                foreach ($items as $item) {
                                    echo $item;
                                }

                                return $this->sumItems($items);
                            } catch (Exception) {
                                return 0;
                            }
                        }

                        public function divide(int $n): int {
                            try {
                                echo 10 % $n;

                                return $this->divide($n);
                            } catch (DivisionByZeroError) {
                                return 0;
                            }
                        }

                        public function quotient(int $n): int {
                            try {
                                $q = 10;
                                $q /= $n;

                                return $this->quotient($n);
                            } catch (DivisionByZeroError) {
                                return 0;
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callInTheRestOfANullsafeChain' => [
                'code' => <<<'PHP'
                    <?php
                    final class Chain {
                        public ?Chain $parent = null;

                        public function self(): self {
                            return $this;
                        }

                        public function merge(int $i): int {
                            return $i;
                        }

                        public function m(): ?int {
                            return $this->parent?->self()->merge($this->m() ?? 0);
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callSuppressedOnItsStatement' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function loop(): never {
                            /** @psalm-suppress InfiniteRecursion */
                            $this->loop();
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
            'callInTheCatchOfTheThrowOfTheTry' => [
                'code' => <<<'PHP'
                    <?php
                    final class Retry extends RuntimeException {}

                    function retry(): void {
                        try {
                            throw new Retry();
                        } catch (RuntimeException $e) {
                            retry();
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:9',
            ],
            'callInAnEchoBeforeAThrowInALaterExpression' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function m(?int $i): int {
                            echo $this->m($i), $i ?? throw new RuntimeException();

                            return 0;
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:14',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callInTheInitOfAForBeforeAThrowInItsCondition' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function m(?int $i): int {
                            for ($j = $this->m($i); $j < ($i ?? throw new RuntimeException()); $j++) {}

                            return 0;
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:19',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callInTheInitOfAForInATryBeforeACallInItsCondition' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function m(string $s): int {
                            try {
                                for ($j = $this->m($s); $j < strlen($s); $j++) {}
                            } catch (Exception) {
                                return 0;
                            }

                            return 1;
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:23',
            ],
            'callInTheConditionOfADoWhile' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function m(int $i): bool {
                            do {
                                echo $i;
                            } while ($this->m($i));

                            return true;
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:18',
            ],
            'callInTheBodyOfADoWhile' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function loop(): void {
                            do {
                                $this->loop();
                            } while (false);
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:13',
            ],
            'callInATryWithACatchThatNothingBeforeItMayThrowTo' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function sum(int $sum): int {
                            try {
                                return $this->sum($sum + 1);
                            } catch (Exception) {
                                return $sum;
                            }
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:20',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callInTheOperandOfAThrow' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function loop(): never { throw $this->loop(); }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:43',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callInTheOperandOfAnExit' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function loop(): int { exit($this->loop()); }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:40',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callOnTheLeftOfAnOrWithAThrowOnTheRight' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function loop(): bool { return $this->loop() || throw new Exception(); }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:43',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callOnTheLeftOfACoalesceWithAThrowOnTheRight' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function loop(): ?int { return $this->loop() ?? throw new Exception(); }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:43',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callAfterAClosureThatThrows' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        public function loop(int $n): never {
                            $f = fn(): never => throw new RuntimeException();
                            $this->loop($n - 1);
                        }
                    }
                    PHP,
                'error_message' => 'InfiniteRecursion - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:9',
                'error_levels' => [],
                'php_version' => '8.1',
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
