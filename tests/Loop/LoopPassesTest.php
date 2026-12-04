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
                            }
                        }
                    }
                }',
            6,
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
            6,
        ];
    }
}
