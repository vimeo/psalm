<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Type;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Type\StructureHasher;
use Psalm\Tests\TestCase;
use Psalm\Type;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_unique;
use function ini_get;
use function ini_set;
use function memory_get_usage;

final class StructureHasherTest extends TestCase
{
    public function testReadsAnArrayHeldManyTimesOnce(): void
    {
        // the ids of these print the innermost type 2 ** 60 times
        $this->assertSame(
            StructureHasher::hash(self::nestTwice(Type::getInt())),
            StructureHasher::hash(self::nestTwice(Type::getInt())),
        );
        $this->assertNotSame(
            StructureHasher::hash(self::nestTwice(Type::getInt())),
            StructureHasher::hash(self::nestTwice(Type::getString())),
        );
    }

    public function testTellsClosuresOfTheSameSignatureApart(): void
    {
        $first = new Union([new TClosure([], Type::getString(), callable_id: 'first')]);
        $second = new Union([new TClosure([], Type::getString(), callable_id: 'second')]);
        $this->assertSame($first->getId(), $second->getId());

        $one = self::shape(['a' => Type::getInt()]);
        $hashes = [];

        foreach ([$first, $second] as $closure) {
            $other = self::shape(['b' => $closure]);
            $either = self::shape(['a' => Type::getInt()->setPossiblyUndefined(true)]);
            $hashes[] = StructureHasher::hash(new Union([$other]));
            $hashes[] = StructureHasher::hash(new Union([$either->setDisjointShapes([$one, $other])]));
        }

        $this->assertCount(4, array_unique($hashes));
    }

    #[DataProvider('provideArraysHeldManyTimes')]
    public function testArraysHeldManyTimesAreNotPrinted(string $code): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->trackTaintedInputs();
        $this->addFile('somefile.php', $code);
        $memory_limit = ini_get('memory_limit');
        // printing them takes a string of 200 MB, and the analysis 75 MB
        ini_set('memory_limit', (string) (memory_get_usage() + 160 * 1024 * 1024));

        try {
            $this->analyzeFile('somefile.php', new Context());
        } finally {
            ini_set('memory_limit', $memory_limit);
        }
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideArraysHeldManyTimes(): iterable
    {
        $fill = <<<'PHP'
            $array = [str_repeat('x', 768) => true];
            $array = array_fill(0, 64, $array);
            $array = array_fill(0, 64, $array);
            $array = array_fill(0, 64, $array);
            PHP;

        yield 'passed to mixed' => [<<<PHP
            <?php
            function consume(mixed \$_): void {}
            $fill
            consume([\$array]);
            PHP];

        yield 'next to mixed' => [<<<PHP
            <?php
            /**
             * @param array<string, int> \$ints
             * @param array<string, mixed>|mixed \$mixed
             * @psalm-suppress MismatchingDocblockParamType
             */
            function f(array \$ints, mixed \$mixed, bool \$flag): void {
                $fill
                echo count(\$flag ? \$ints : ['a' => \$array, 'b' => \$mixed]);
            }
            PHP];
    }

    /**
     * @param non-empty-array<string, Union> $properties
     */
    private static function shape(array $properties): TKeyedArray
    {
        $shape = TKeyedArray::make($properties);
        self::assertInstanceOf(TKeyedArray::class, $shape);

        return $shape;
    }

    /**
     * @psalm-pure
     */
    private static function nestTwice(Union $type): Union
    {
        for ($i = 0; $i < 60; $i++) {
            $type = new Union([TKeyedArray::make([$type, $type], null, null, true)]);
        }

        return $type;
    }
}
