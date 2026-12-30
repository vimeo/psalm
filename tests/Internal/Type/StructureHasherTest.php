<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Type;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\StructureHasher;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Tests\TestCase;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Union;

use function array_unique;
use function gc_mem_caches;
use function ini_get;
use function ini_set;
use function memory_get_usage;
use function str_repeat;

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

    public function testTellsTypesApart(): void
    {
        $int = Type::getInt();
        $optional = $int->setPossiblyUndefined(true);
        $prefix = str_repeat('x', 80);

        $this->assertDifferentHashes(
            self::shape(['x?' => $int, 'y' => $int]),
            self::shape(['x' => $optional, 'y' => $int]),
        );
        // their ids are cut
        $this->assertDifferentHashes(
            Type::getAtomicStringFromLiteral($prefix . 'a'),
            Type::getAtomicStringFromLiteral($prefix . 'b'),
        );

        $object = new TObjectWithProperties(['x' => $int]);
        $this->assertDifferentHashes($object, new TObjectWithProperties(['x' => Type::getString()]));
        $this->assertDifferentHashes($object, new TObjectWithProperties(['y' => $int]));
        $this->assertDifferentHashes($object, new TObjectWithProperties(['x' => $optional]));
        $this->assertDifferentHashes($object, $object->setMethods(['a' => 'a']));
        $this->assertDifferentHashes($object, $object->setIntersectionTypes(['A' => new TNamedObject('A')]));
    }

    private function assertDifferentHashes(Atomic $first, Atomic $second): void
    {
        $this->assertNotSame(
            StructureHasher::hash(new Union([$first])),
            StructureHasher::hash(new Union([$second])),
        );
    }

    public function testCombiningTypesWithoutARecursiveAliasDoesNotPrintThem(): void
    {
        $combined = TypeCombiner::combine([
            self::shape([
                'a' => new Union([self::shape([new Union([self::getMapOfANestedType()])])]),
                'b' => new Union([new TArray([Type::getString(), Type::getMixed()]), new TMixed()]),
            ]),
            new TArray([Type::getString(), Type::getInt()]),
        ]);

        $this->assertTrue($combined->isArray());
    }

    public function testReadingCallablesOfATypeWithoutARecursiveAliasDoesNotPrintIt(): void
    {
        $this->addFile('somefile.php', '<?php');
        $file_analyzer = new FileAnalyzer($this->project_analyzer, 'somefile.php', 'somefile.php');
        $nodes = FunctionCallReturnTypeFetcher::getCallableByRefOutNodes(
            new StatementsAnalyzer($file_analyzer, new NodeDataProvider(), false),
            new Union([self::shape([new Union([self::getMapOfANestedType()])])]),
        );

        $this->assertSame([], $nodes);
    }

    #[DataProvider('provideArraysHeldManyTimes')]
    public function testArraysHeldManyTimesAreNotPrinted(string $code): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->trackTaintedInputs();
        $this->addFile('somefile.php', $code);
        $memory_limit = ini_get('memory_limit');
        // the limit counts what is reserved, not only what is used
        gc_mem_caches();
        // printing them takes a string of 200 MB, and the analysis 75 MB
        $this->assertNotFalse(
            ini_set('memory_limit', (string) (memory_get_usage(true) + 160 * 1024 * 1024)),
        );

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

        yield 'in an object passed to mixed' => [<<<PHP
            <?php
            function consume(mixed \$_): void {}
            $fill
            \$object = (object) ['a' => \$array];
            consume([\$object]);
            PHP];

        yield 'in an object next to a recursive alias passed to mixed' => [<<<PHP
            <?php
            /** @psalm-type Tree = array{next?: Tree, value: string} */
            final class Trees
            {
                /** @param Tree \$tree */
                public function f(array \$tree): void {
                    $fill
                    \$object = (object) ['a' => \$array];
                    consume([['object' => \$object, 'tree' => \$tree]]);
                }
            }
            function consume(mixed \$_): void {}
            PHP];

        yield 'in an object next to mixed' => [<<<PHP
            <?php
            /**
             * @param array<string, int> \$ints
             * @param array<string, mixed>|mixed \$mixed
             * @psalm-suppress MismatchingDocblockParamType
             */
            function f(array \$ints, mixed \$mixed, bool \$flag): void {
                $fill
                \$object = (object) ['a' => \$array];
                echo count(\$flag ? \$ints : ['a' => [\$object], 'b' => \$mixed]);
            }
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
     * Its id prints the innermost type 2 ** 60 times, also when it is hashed
     *
     * @psalm-pure
     */
    private static function getMapOfANestedType(): TClassStringMap
    {
        return new TClassStringMap('T', null, self::nestTwice(Type::getInt()));
    }

    /**
     * @param non-empty-array<int|string, Union> $properties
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
