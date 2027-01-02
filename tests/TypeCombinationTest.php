<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Closure;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\CodeLocation\Raw;
use Psalm\Context;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Perf\Collector;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\TypeVisitor\ClassStringMapBoundReplacer;
use Psalm\Storage\Capabilities;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Union;

use function array_column;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_slice;
use function count;
use function hrtime;
use function implode;
use function in_array;
use function ini_get;
use function ini_set;
use function min;
use function range;

final class TypeCombinationTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;

    /**
     * @param non-empty-list<string> $types
     */
    #[DataProvider('providerTestValidTypeCombination')]
    public function testValidTypeCombination(string $expected, array $types): void
    {
        $converted_types = [];

        foreach ($types as $type) {
            $converted_type = self::getAtomic($type);
            /** @psalm-suppress InaccessibleProperty */
            $converted_type->from_docblock = true;
            $converted_types[] = $converted_type;
        }

        $this->assertSame(
            $expected,
            TypeCombiner::combine($converted_types)->getId(),
        );

        $this->assertSame(
            $expected,
            TypeCombiner::combine(array_reverse($converted_types))->getId(),
        );
    }

    public function testTooManyLiteralStringsAreCombinedIntoTheStringTypeTheyAllAre(): void
    {
        $words = [];
        for ($i = 0; $i < 600; $i++) {
            $words[] = new TLiteralString('w' . $i);
        }

        $this->assertSame('non-falsy-string', TypeCombiner::combine($words)->getId());
        $this->assertSame('non-empty-string', TypeCombiner::combine([new TLiteralString('0'), ...$words])->getId());
        $this->assertSame('non-empty-string', TypeCombiner::combine([...$words, new TLiteralString('0')])->getId());
        $this->assertSame('string', TypeCombiner::combine([new TLiteralString(''), ...$words])->getId());
        $this->assertSame('string', TypeCombiner::combine([...$words, new TLiteralString('')])->getId());
    }

    public function testLiteralsBesideACallableStringAreNotLostWhenTheyReachTheLimit(): void
    {
        foreach ([
            ['a', '', 'b', 'c'],
            ['a', 'b', '', 'c'],
            ['a', 'b', 'c', ''],
            ['', 'a', 'b', 'c'],
            ['a', '', 'b', '0'],
            ['a', 'b', 'c', '0'],
            ['a', '0', 'b', 'c'],
            ['0', 'a', 'b', 'c'],
        ] as $order) {
            $expected = in_array('', $order, true) ? 'string' : 'non-empty-string';
            $literals = array_map(static fn(string $value): TLiteralString => new TLiteralString($value), $order);

            $this->assertSame(
                $expected,
                TypeCombiner::combine([new TCallableString(), ...$literals], literal_limit: 3)->getId(),
                'callable-string first, literals ' . implode(',', $order),
            );
            $this->assertSame(
                $expected,
                TypeCombiner::combine([...$literals, new TCallableString()], literal_limit: 3)->getId(),
                'callable-string last, literals ' . implode(',', $order),
            );
        }
    }

    public function testLiteralStringsAreNotLostWhenAClassNameReachesTheLimit(): void
    {
        $strings = [new TLiteralString('a'), new TLiteralString('b')];
        $class_strings = [new TLiteralClassString('Foo'), new TLiteralClassString('Bar')];

        $this->assertSame(
            'non-falsy-string',
            TypeCombiner::combine([...$strings, $class_strings[0]], literal_limit: 2)->getId(),
        );
        $this->assertSame(
            'non-falsy-string',
            TypeCombiner::combine([$class_strings[0], ...$strings], literal_limit: 2)->getId(),
        );
        $this->assertSame(
            'class-string',
            TypeCombiner::combine([...$class_strings, new TLiteralClassString('Baz')], literal_limit: 2)->getId(),
        );
    }

    public function testClassNamesStayBesideTheClassOfAVariable(): void
    {
        $types = [new TDependentGetClass('$a', Type::getObject()), new TLiteralClassString('Foo')];

        foreach ([$types, array_reverse($types)] as $order) {
            $this->assertEqualsCanonicalizing(
                ['get-class-of<$a>', 'class-string(Foo)'],
                array_keys(TypeCombiner::combine($order)->getAtomicTypes()),
            );
        }
    }

    public function testObjectHoldsTheClosuresAndIntersections(): void
    {
        $codebase = $this->project_analyzer->getCodebase();

        foreach (['Closure(int): int', 'Foo&Bar'] as $type) {
            $types = [self::getAtomic($type), new TObject()];

            $this->assertSame('object', TypeCombiner::combine($types, $codebase)->getId(), $type);
            $this->assertSame('object', TypeCombiner::combine(array_reverse($types), $codebase)->getId(), $type);
        }
    }

    public function testIntersectionsOfTheSameTypesInAnotherOrderAreOneType(): void
    {
        $codebase = $this->project_analyzer->getCodebase();

        foreach ([null, $codebase] as $combining_codebase) {
            foreach ([['Foo&Bar', 'Bar&Foo'], ['Foo&Bar&Baz', 'Foo&Baz&Bar'], ['Foo&Bar', 'Bar&Foo', 'Foo&Bar']] as $ids) {
                $combined = TypeCombiner::combine(array_map(self::getAtomic(...), $ids), $combining_codebase);

                $this->assertCount(1, $combined->getAtomicTypes());
                $this->assertContains($combined->getId(), $ids);
            }

            $types = [self::getAtomic('Foo&Bar'), self::getAtomic('Foo&Baz')];

            $this->assertSame('Foo&Bar|Foo&Baz', TypeCombiner::combine($types, $combining_codebase)->getId());
        }
    }

    public function testClassStringOfATemplateStaysBesideTheScalarsOfADeclaredTypeOnly(): void
    {
        $template = new TTemplateParamClass('T', 'object', null, 'fn-f');

        foreach (['scalar', 'array-key'] as $type) {
            $types = [$template, self::getAtomic($type)];

            foreach ([$types, array_reverse($types)] as $order) {
                $this->assertSame($type, TypeCombiner::combine($order)->getId());

                $atomics = TypeCombiner::combineDeclared($order)->getAtomicTypes();

                $this->assertCount(2, $atomics, $type);
                $this->assertArrayHasKey('class-string<T:fn-f>', $atomics, $type);
            }
        }
    }

    public function testAStringThatMayBePhpBinaryStaysOneInAUnion(): void
    {
        $binary = new TNonFalsyString(is_php_binary: true);

        foreach ([new TLiteralString('php'), new TNonFalsyString(), new TNonEmptyString(), new TString()] as $type) {
            foreach ([[$binary, $type], [$type, $binary]] as $order) {
                $string = TypeCombiner::combine($order)->getAtomicTypes()['string'] ?? null;

                $this->assertInstanceOf(TString::class, $string);
                $this->assertTrue($string->is_php_binary, $type->getId());
            }
        }
    }

    public function testLiteralsBesideAStringTypeArePlacedAgainWithEachNewOne(): void
    {
        $get_class = new TDependentGetClass('$a', Type::getObject());
        $foo = new TLiteralClassString('Foo');
        $a = new TLiteralString('a');

        foreach ([[$get_class, $foo, $a], [$get_class, $a, $foo], [$foo, $a, $get_class], [$a, $get_class, $foo]] as $order) {
            $this->assertSame('non-falsy-string', TypeCombiner::combine($order)->getId());
        }

        $bar = new TLiteralClassString('Bar');
        $atomics = TypeCombiner::combine([$get_class, $foo, $bar], literal_limit: 1)->getAtomicTypes();

        $this->assertEqualsCanonicalizing(['get-class-of<$a>', 'class-string'], array_keys($atomics));
    }

    public function testLiteralsKeepTheirOrderAndTheDocblockFlagOfTheirUnion(): void
    {
        $union = TypeCombiner::combine([
            new TNull(),
            new TLiteralFloat(1.5),
            new TLiteralString('a', true),
            new TLiteralInt(1),
            new TLiteralString('a'),
        ]);

        $this->assertTrue($union->from_docblock);
        $this->assertSame(['string(a)', 'int(1)', 'float(1.5)', 'null'], array_keys($union->getAtomicTypes()));
        $this->assertFalse($union->getAtomicTypes()['string(a)']->from_docblock);
        $this->assertTrue($union->getAtomicTypes()['null']->from_docblock);
    }

    public function testCombiningCountsTheLiteralLimitOnceForEachKindItWidens(): void
    {
        $ints = array_map(static fn(int $i): TLiteralInt => new TLiteralInt($i), range(1, 513));
        $strings = array_map(static fn(int $i): TLiteralString => new TLiteralString('s' . $i), range(1, 513));
        $floats = array_map(static fn(int $i): TLiteralFloat => new TLiteralFloat((float) $i + 0.5), range(1, 513));

        Collector::start(null, []);

        try {
            $this->assertTrue(TypeCombiner::combine([new TLiteralInt(1), ...array_slice($ints, 1, 511)])->allIntLiterals());
            $this->assertSame('int<0, max>', TypeCombiner::combine($ints)->getId());
            $this->assertSame('non-falsy-string', TypeCombiner::combine($strings)->getId());
            $this->assertSame('float', TypeCombiner::combine($floats)->getId());

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $this->assertNotNull($result);
        $this->assertSame(
            ['literals.combine.float' => 1, 'literals.combine.int' => 1, 'literals.combine.string' => 1],
            array_column($result['caps'], 'count', 'name'),
        );
    }

    public function testCombiningTooManyDisjointIntRangesCountsTheCap(): void
    {
        $ints = array_map(static fn(int $i): TLiteralInt => new TLiteralInt($i * 10), range(0, 8));

        Collector::start(null, []);

        try {
            $this->assertSame(
                '0|10|20|30|40|50|int<100, 200>|int<60, 80>',
                TypeCombiner::combine([...$ints, new TIntRange(100, 200)])->getId(),
            );

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $this->assertNotNull($result);
        $this->assertSame(['int_ranges.disjoint' => 1], array_column($result['caps'], 'count', 'name'));
    }

    /**
     * @return iterable<string, array{Closure(Union): Union}>
     */
    public static function providerShapesNestingAType(): iterable
    {
        $nest = static fn(Union $type): Union => new Union([TKeyedArray::make([
            'children' => (new Union([new TNonEmptyArray([Type::getString(), $type])]))->setPossiblyUndefined(true),
            'page' => Type::getInt(),
        ])]);

        yield 'oneShape' => [$nest];
        yield 'shapeOrNull' => [
            static fn(Union $type): Union => Type::combineUnionTypes($nest($type), Type::getNull()),
        ];
        yield 'shapesKeptApart' => [
            static fn(Union $type): Union => Type::combineUnionTypes(
                $nest($type),
                new Union([TKeyedArray::make(['leaf' => $type, 'other' => Type::getInt()])]),
            ),
        ];
    }

    /**
     * @param Closure(Union): Union $nest
     */
    #[DataProvider('providerShapesNestingAType')]
    public function testEachLevelOfNestedShapesIsCombinedOnce(Closure $nest): void
    {
        $type = Type::getInt();
        for ($i = 0; $i < 8; $i++) {
            $type = $nest($type);
        }
        $deeper_type = $nest($type);

        Collector::start(null, []);

        try {
            $combined = Type::combineUnionTypes($type, $deeper_type);

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $this->assertNotNull($result);
        // less than ten for each level: twice the work at each level makes thousands
        $this->assertLessThan(100, $result['work']['type.union_combinations']);
        $this->assertStringContainsString('page: int', $combined->getId());
    }

    public function testALoopPuttingAnArrayIntoItselfCombinesEachLevelOnce(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array<string, int> $pages */
                function buildTree(array $pages): array {
                    $tree = [];
                    foreach ($pages as $id => &$page) {
                        $branch = dirname($id);
                        $tree[$branch][$id]["page"] = &$page;

                        while ($branch) {
                            $parent = dirname($branch);
                            $tree[$parent][$branch]["children"] = &$tree[$branch];
                            $branch = $parent;
                        }
                    }

                    return $tree;
                }',
        );

        Collector::start(null, []);

        try {
            $this->analyzeFile('somefile.php', new Context());

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $this->assertNotNull($result);
        $this->assertLessThan(20_000, $result['work']['type.union_combinations']);
    }

    public function testTheSameArraysCombinedUnderTwoKeysKeepTheFlagsAndNodesOfEach(): void
    {
        $list = new Union([Type::getListAtomic(Type::getInt())]);
        $shape = new Union([TKeyedArray::make(['a' => Type::getInt()])]);
        $node = DataFlowNode::getForAssignment('$v', new Raw('', 'f', 'f', 0, 0));

        $combined = Type::combineUnionTypes(
            new Union([TKeyedArray::make([
                'optional' => $list->setPossiblyUndefined(true),
                'tracked' => $list->setParentNodes([$node->id => $node]),
                'plain' => $list,
            ])]),
            new Union([TKeyedArray::make(['optional' => $shape, 'tracked' => $shape, 'plain' => $shape])]),
        )->getArray();

        $this->assertInstanceOf(TKeyedArray::class, $combined);
        ['optional' => $optional, 'tracked' => $tracked, 'plain' => $plain] = $combined->properties;
        $this->assertSame($plain->getId(), $optional->getId());
        $this->assertSame($plain->getId(), $tracked->getId());
        $this->assertTrue($optional->possibly_undefined);
        $this->assertFalse($tracked->possibly_undefined);
        $this->assertFalse($plain->possibly_undefined);
        $this->assertSame([], $optional->parent_nodes);
        $this->assertSame([$node->id], array_keys($tracked->parent_nodes));
        $this->assertSame([], $plain->parent_nodes);
    }

    public function testCombiningALiteralAlreadyHeldKeepsTheLiteralsAndMergesTheFlags(): void
    {
        $literals = TypeCombiner::combine([new TLiteralString('a'), new TLiteralString('b'), new TLiteralInt(1)]);
        $held = (new Union([new TLiteralString('a')]))->setPossiblyUndefined(true);

        $combined = Type::combineUnionTypes($literals, $held);
        $this->assertSame("'a'|'b'|1", $combined->getId());
        $this->assertTrue($combined->possibly_undefined);

        $this->assertSame('1|non-falsy-string', Type::combineUnionTypes($literals, $held, null, false, true, 2)->getId());

        $with_string = Type::combineUnionTypes(
            new Union([new TLiteralString(''), new TLiteralString('b'), new TNonEmptyString()]),
            new Union([new TLiteralString('b')]),
        );
        $this->assertSame('string', $with_string->getId());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerArraysOfTheSameTypes(): iterable
    {
        yield 'shape' => ["array{a: 'x', b?: array{c: int, d: list<string>}}"];
        yield 'unsealedShape' => ["array{a: true, ...<string, 1|2>}"];
        yield 'shapesKeptApart' => ["array{k: 'a', v: int}|array{k: 'b', w: string}"];
        yield 'shapesKeptApartBesideTheEmptyArray' => ["array<never, never>|array{k: 'a', v: int}|array{k: 'b', w: string}"];
        yield 'array' => ['array<string, array<int, mixed>>'];
        yield 'nonEmptyArray' => ['non-empty-array<string, array{a: float|null}>'];
        yield 'list' => ['list{0: non-empty-string, 1?: bool}'];
    }

    #[DataProvider('providerArraysOfTheSameTypes')]
    public function testArraysOfTheSameTypesAreNotCombinedAgain(string $type): void
    {
        $type_1 = Type::parseString($type);
        $type_2 = Type::parseString($type)->setPossiblyUndefined(true);

        $combined = Type::combineUnionTypes($type_1, $type_2);

        $this->assertSame($type_1->getId(), $combined->getId());
        $this->assertTrue($combined->possibly_undefined);
        $this->assertSame($type_2->getArray(), $combined->getArray());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function providerArraysThatDiffer(): iterable
    {
        yield 'itemThatMayBeMissing' => ['array{a: int}', 'array{a?: int}', 'array{a?: int}'];
        yield 'literal' => ['array{a: 1}', 'array{a: 2}', 'array{a: 1|2}'];
        yield 'typeOfTheItem' => ['array{a: array{b: int}}', 'array{a: array{b: string}}', 'array{a: array{b: int|string}}'];
        yield 'key' => ['array{a: int}', 'array{b: int}', 'array{a: int}|array{b: int}'];
        yield 'list' => ['list{int}', 'array{0: int}', 'array{0: int}'];
        yield 'fallback' => [
            'array{a: int, ...<string, int>}',
            'array{a: int, ...<string, string>}',
            'array{a: int, ...<string, int|string>}',
        ];
        yield 'sealed' => ['array{a: int}', 'array{a: int, ...<string, int>}', 'array{a: int, ...<string, int>}'];
        yield 'shapesKeptApart' => [
            "array{k: 'a', v: int}|array{k: 'b', w: string}",
            "array{k: 'a', v: int}|array{k: 'c', w: string}",
            "array{k: 'a', v: int}|array{k: 'b'|'c', w: string}",
        ];
        yield 'keyOfAnArray' => ['array<int, int>', 'array<string, int>', 'array<int|string, int>'];
        yield 'nonEmptyArray' => ['array<int, int>', 'non-empty-array<int, int>', 'array<int, int>'];
    }

    #[DataProvider('providerArraysThatDiffer')]
    public function testArraysThatDifferAreCombined(string $type_1, string $type_2, string $expected): void
    {
        $this->assertSame(
            $expected,
            Type::combineUnionTypes(Type::parseString($type_1), Type::parseString($type_2))->getId(),
        );
    }

    public function testItemsOfArraysOfTheSameTypesKeepTheNodesAndFlagsOfEach(): void
    {
        $location = new Raw('$a = 1;', 'somefile.php', 'somefile.php', 0, 2);
        $node_1 = DataFlowNode::getForAssignment('$a', $location);
        $node_2 = DataFlowNode::getForAssignment('$b', $location);
        $item = new Union([new TInt()]);

        $combined = Type::combineUnionTypes(
            new Union([TKeyedArray::make(['k' => $item->setParentNodes([$node_1])])]),
            new Union([TKeyedArray::make(['k' => $item->setParentNodes([$node_2])
                ->setProperties(['ignore_nullable_issues' => true])])]),
        )->getArray();

        $this->assertInstanceOf(TKeyedArray::class, $combined);
        $this->assertSame([$node_1->id, $node_2->id], array_keys($combined->properties['k']->parent_nodes));
        $this->assertTrue($combined->properties['k']->ignore_nullable_issues);
    }

    public function testMixedItemsAreANumberOnlyWhenBothArraysHoldNumbers(): void
    {
        $array = static fn(TMixed $item): Union => new Union([new TArray([Type::getInt(), new Union([$item])])]);

        foreach ([
            [TMixed::number(), TMixed::number(), true],
            [TMixed::number(), new TMixed(), false],
            [new TMixed(), TMixed::number(), false],
        ] as [$item_1, $item_2, $is_number]) {
            $combined = Type::combineUnionTypes($array($item_1), $array($item_2))->getArray();

            $this->assertInstanceOf(TArray::class, $combined);
            $this->assertSame($is_number, $combined->type_params[1]->isMixedNumber());
        }
    }

    public function testTwoMixedTypesKeepTheFlagsOfEach(): void
    {
        $flags = Type::getMixed()->setProperties(['from_global_state' => true, 'allow_mutations' => false]);

        foreach ([[$flags, Type::getMixed()], [Type::getMixed(), $flags]] as [$type_1, $type_2]) {
            $combined = Type::combineUnionTypes($type_1, $type_2);
            $this->assertSame('mixed', $combined->getId());
            $this->assertTrue($combined->from_global_state);
            $this->assertFalse($combined->allow_mutations);
        }
    }

    public function testTheSameTypesOfAUnionThatWasNotCombinedAreCombined(): void
    {
        $union = static fn(): Union => new Union([new TLiteralString(''), new TString()]);

        $this->assertSame("''|string", $union()->getId());
        $this->assertSame('string', Type::combineUnionTypes($union(), $union())->getId());
    }

    public function testTheSameLiteralsAreWidenedWhenTheyReachTheLimit(): void
    {
        $literals = static fn(): Union => new Union([new TLiteralString('a'), new TLiteralString('b')]);

        $this->assertSame(
            'non-falsy-string',
            Type::combineUnionTypes($literals(), $literals(), null, false, true, 2)->getId(),
        );
    }

    public function testTheSameTypesWithMixedAreCombinedWhenMixedIsToStandAlone(): void
    {
        $union = static fn(): Union => new Union([new TArray([Type::getInt(), Type::getInt()]), new TMixed()]);

        $this->assertSame('array<int, int>|mixed', Type::combineUnionTypes($union(), $union())->getId());
        $this->assertSame('mixed', Type::combineUnionTypes($union(), $union(), null, false, false)->getId());
    }

    public function testTheSameTypesWithTheEmptyArrayAreCombinedWhenItIsToBeOverwritten(): void
    {
        $empty_array = new TArray([Type::getNever(), Type::getNever()]);
        $union = static fn(): Union => new Union([$empty_array, new TFalse()]);

        $this->assertSame('array<never, never>|false', Type::combineUnionTypes($union(), $union())->getId());
        $this->assertSame('false', Type::combineUnionTypes($union(), $union(), null, true)->getId());
    }

    public function testTheSameTypesFromATypeVariableAreCombined(): void
    {
        $union = static fn(): Union => new Union([
            new TArray([Type::getInt(), Type::getInt()]),
            (new TNull())->setFromTypeVariable(true),
        ]);

        $array = Type::combineUnionTypes($union(), $union())->getArray();

        $this->assertInstanceOf(TArray::class, $array);
        $this->assertTrue($array->from_type_variable);
    }

    /**
     * @return iterable<string, array{Atomic, Atomic}>
     * @psalm-pure
     */
    public static function providerItemsThatDifferByAProperty(): iterable
    {
        yield 'docblock' => [new TInt(), new TInt(true)];
        yield 'typeVariable' => [new TInt(), (new TInt())->setFromTypeVariable(true)];
        yield 'binary' => [new TString(), new TString(is_php_binary: true)];
        yield 'loopIsset' => [new TMixed(), new TMixed(true)];

        $int = Type::getInt();
        $object = new TGenericObject('A', [$int]);
        $static = $object->setIsStatic(true, false);
        yield 'class' => [$object, new TGenericObject('B', [$int])];
        yield 'noTypeArgument' => [$object, new TNamedObject('A')];
        yield 'typeArgument' => [$object, new TGenericObject('A', [Type::getInt(true)])];
        yield 'typeArgumentCount' => [$object, new TGenericObject('A', [$int, $int])];
        yield 'projection' => [$object, $object->setProjections([TypeArgumentProjection::Star])];
        yield 'intersection' => [$object, new TGenericObject('A', [$int], extra_types: ['B' => new TNamedObject('B')])];
        yield 'static' => [$object, $static];
        yield 'boundStatic' => [$static, $object->setIsStatic(true, true)];
        yield 'objectDocblock' => [$object, $object->setFromDocblock(true)];
        yield 'objectTypeVariable' => [$object, $object->setFromTypeVariable(true)];

        // combining drops these flags
        yield 'remapped' => [
            new TGenericObject('A', [$int], remapped_params: true),
            new TGenericObject('A', [$int], remapped_params: true),
        ];
        yield 'fromMixed' => [$object->setFromMixed(true), $object->setFromMixed(true)];
    }

    #[DataProvider('providerItemsThatDifferByAProperty')]
    public function testArraysOfItemsThatDifferByAPropertyAreNotTheSame(Atomic $item_1, Atomic $item_2): void
    {
        $this->assertFalse($item_1->isSameAs($item_2));
        $this->assertFalse(
            TKeyedArray::make(['k' => new Union([$item_1])])->isSameAs(TKeyedArray::make(['k' => new Union([$item_2])])),
        );
    }

    /**
     * @return iterable<string, array{list<Atomic>}>
     * @psalm-pure
     */
    public static function providerTypesNextToAGenericObject(): iterable
    {
        yield 'none' => [[]];
        yield 'string' => [[new TString()]];
    }

    /**
     * @param list<Atomic> $others
     */
    #[DataProvider('providerTypesNextToAGenericObject')]
    public function testArraysOfCopiesOfAGenericObjectAreNotCombinedAgain(array $others): void
    {
        $type_params = [Type::getInt(), Type::getString()];
        $array = static fn(): Union => new Union([
            TKeyedArray::make(['a' => new Union([new TGenericObject('A', $type_params), ...$others])]),
        ]);

        Collector::start(null, []);

        try {
            $combined = Type::combineUnionTypes($array(), $array());

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $this->assertSame($array()->getId(), $combined->getId());
        $this->assertNotNull($result);
        $this->assertSame(1, $result['work']['type.union_combinations']);
    }

    /**
     * @return iterable<string, array{Atomic}>
     * @psalm-pure
     */
    public static function providerTypesCombiningWithAGenericObject(): iterable
    {
        yield 'class' => [new TNamedObject('B')];
        yield 'genericClass' => [new TGenericObject('B', [Type::getInt()])];
        yield 'docblock' => [new TNull(true)];
    }

    #[DataProvider('providerTypesCombiningWithAGenericObject')]
    public function testUnionsOfAGenericObjectAndATypeItCombinesWithAreNotTheSame(Atomic $other): void
    {
        $type_params = [Type::getInt()];
        $union = static fn(): Union => new Union([new TGenericObject('A', $type_params), $other]);

        $this->assertFalse($union()->isSameAs($union()));
    }

    public function testMixedTypeArgumentsOfCopiesAreNoLongerFromADocblock(): void
    {
        $array = static fn(): Union => new Union([
            TKeyedArray::make(['a' => new Union([new TGenericObject('A', [Type::getMixed(false, true)])])]),
        ]);

        $combined = Type::combineUnionTypes($array(), $array())->getArray();

        $this->assertInstanceOf(TKeyedArray::class, $combined);
        $object = $combined->properties['a']->getSingleAtomic();
        $this->assertInstanceOf(TGenericObject::class, $object);
        $this->assertFalse($object->type_params[0]->from_docblock);
    }

    public function testEntriesOfManyKeyedArraysCombineTheirLiteralsOneArrayAtATime(): void
    {
        $location = new Raw('$a = 1;', 'somefile.php', 'somefile.php', 0, 2);
        $node_1 = DataFlowNode::getForAssignment('$a', $location);
        $node_2 = DataFlowNode::getForAssignment('$b', $location);

        $strings = static fn(string $prefix, int $count): array => array_map(
            static fn(int $i): TLiteralString => new TLiteralString($prefix . $i),
            range(0, $count - 1),
        );

        $arrays = [];
        foreach (range(0, 599) as $i) {
            $properties = [
                // any string past 512 literals, even one held, widens them
                'kept' => new Union([new TLiteralString('k' . ($i % 511))]),
                // 600 literals
                'widened' => new Union([new TLiteralString('w' . $i)]),
                // an int that comes first is put after the strings
                'mixed' => new Union($i === 0
                    ? [new TLiteralInt(7), ...$strings('m', 20)]
                    : [new TLiteralString('m' . ($i % 25))]),
                'non_literal' => new Union([$i === 300 ? new TNonEmptyString() : new TLiteralString('n' . $i % 20)]),
            ];

            if ($i < 512) {
                $properties[1000] = new Union([new TLiteralString('l' . $i)]);
            }

            if ($i % 3 === 0) {
                $properties['optional'] = new Union([new TLiteralInt($i % 60)]);
            }

            if ($i === 100) {
                $properties['flags'] = new Union([new TLiteralString('f')], ['from_docblock' => true]);
            } elseif ($i === 200) {
                $properties['flags'] = new Union([new TLiteralString('f')], ['parent_nodes' => [$node_1->id => $node_1]]);
            } else {
                $properties['flags'] = new Union(
                    [new TLiteralString('g' . $i % 20)],
                    $i === 300 ? ['parent_nodes' => [$node_2->id => $node_2]] : [],
                );
            }

            $arrays[] = TKeyedArray::make($properties);
        }

        $arrays[] = TKeyedArray::make(
            ['kept' => new Union([new TLiteralString('k0')])],
            null,
            [Type::getString(), new Union([new TLiteralString('k1')])],
        );

        $combined = TypeCombiner::combine($arrays)->getSingleAtomic();
        $this->assertInstanceOf(TKeyedArray::class, $combined);
        $entries = $combined->properties;

        $this->assertSame(
            array_map(static fn(int $i): string => 'string(k' . $i . ')', range(0, 510)),
            array_keys($entries['kept']->getAtomicTypes()),
        );
        $this->assertFalse($entries['kept']->possibly_undefined);
        $this->assertCount(512, $entries[1000]->getAtomicTypes());
        $this->assertTrue($entries[1000]->allStringLiterals());
        $this->assertTrue($entries[1000]->possibly_undefined);
        $this->assertSame('non-falsy-string', $entries['widened']->getId());
        $this->assertTrue($entries['widened']->possibly_undefined);
        $this->assertSame(
            [
                ...array_map(static fn(int $i): string => 'string(m' . $i . ')', range(0, 24)),
                'string(k1)',
                'int(7)',
            ],
            array_keys($entries['mixed']->getAtomicTypes()),
        );
        $this->assertSame('non-empty-string', $entries['non_literal']->getId());
        $this->assertSame(
            ['string(k1)', ...array_map(static fn(int $i): string => 'int(' . $i . ')', range(0, 57, 3))],
            array_keys($entries['optional']->getAtomicTypes()),
        );
        $this->assertTrue($entries['optional']->possibly_undefined);
        $this->assertSame(
            [
                ...array_map(static fn(int $i): string => 'string(g' . $i . ')', range(0, 19)),
                'string(f)',
                'string(k1)',
            ],
            array_keys($entries['flags']->getAtomicTypes()),
        );
        $this->assertTrue($entries['flags']->from_docblock);
        $this->assertSame([$node_1->id, $node_2->id], array_keys($entries['flags']->parent_nodes));
    }

    public function testEntriesOfManyKeyedArraysCombineTheirParentNodesOneArrayAtATime(): void
    {
        $node = static fn(int $i): DataFlowNode => DataFlowNode::getForAssignment('$v' . $i, new Raw('', 'f', 'f', $i, $i));
        $entries = [];

        for ($i = 0; $i < 60; $i++) {
            // a narrowed node may come before the node it narrows, after it, or without it
            $nodes = match ($i % 5) {
                0 => [$node($i), $node($i + 1)],
                1 => [DataFlowNode::getForNarrowingToScalar($node($i + 7))],
                2 => [DataFlowNode::getForNarrowingToObject($node($i - 2)), $node($i - 1)],
                3 => [],
                4 => [$node(3), DataFlowNode::getForKeyRemoval($node($i + 1), $node(1000))],
            };
            $entry = $i % 3 === 0 ? Type::getInt(false, $i) : ($i % 3 === 1 ? Type::getString() : Type::getNull());
            $entries[] = $entry->setProperties([
                'parent_nodes' => array_column($nodes, null, 'id'),
                'failed_reconciliation' => $i === 42,
                'from_calculation' => $i === 50,
            ]);
        }

        foreach ([$entries, array_slice($entries, 0, 43), array_reverse($entries)] as $combined_entries) {
            $expected = null;
            $arrays = [];

            foreach ($combined_entries as $entry) {
                $expected = Type::combineUnionTypes($expected, $entry);
                $arrays[] = TKeyedArray::make(['k' => $entry]);
            }

            $array = TypeCombiner::combine($arrays)->getArray();
            $this->assertInstanceOf(TKeyedArray::class, $array);
            $this->assertGreaterThan(16, count($expected->parent_nodes));
            $this->assertSame(array_keys($expected->parent_nodes), array_keys($array->properties['k']->parent_nodes));
            $this->assertSame($expected->getId(), $array->properties['k']->getId());
            $this->assertSame($expected->from_calculation, $array->properties['k']->from_calculation);
            $this->assertSame($expected->failed_reconciliation, $array->properties['k']->failed_reconciliation);
        }
    }

    public function testParentNodesOfAnEntryOfThousandsOfKeyedArraysAreCombinedOnce(): void
    {
        $arrays = [];
        $arrays_without_nodes = [];
        $node_ids = [];

        for ($i = 0; $i < 2_000; $i++) {
            $node = DataFlowNode::getForAssignment('$v' . $i, new Raw('', 'f', 'f', $i, $i));
            $node_ids[] = $node->id;
            $arrays[] = TKeyedArray::make(['k' => Type::getString()->setParentNodes([$node->id => $node])]);
            $arrays_without_nodes[] = TKeyedArray::make(['k' => Type::getString()]);
        }

        $nanoseconds = [];
        $nanoseconds_without_nodes = [];

        for ($i = 0; $i < 3; $i++) {
            $start = hrtime(true);
            TypeCombiner::combine($arrays_without_nodes);
            $nanoseconds_without_nodes[] = hrtime(true) - $start;

            $start = hrtime(true);
            $array = TypeCombiner::combine($arrays)->getArray();
            $nanoseconds[] = hrtime(true) - $start;

            $this->assertInstanceOf(TKeyedArray::class, $array);
            $this->assertSame($node_ids, array_keys($array->properties['k']->parent_nodes));
        }

        // going through the nodes held for each of the arrays takes tens of times longer than combining the types
        $this->assertLessThan(10 * min($nanoseconds_without_nodes), min($nanoseconds));
    }

    public function testEntriesOfKeyedArraysHoldingAsManyLiteralsAsTheLimitAreNotWidened(): void
    {
        $strings = new Union(array_map(static fn(int $i): TLiteralString => new TLiteralString("s$i"), range(1, 16)));
        $ints = new Union(array_map(static fn(int $i): TLiteralInt => new TLiteralInt($i), range(1, 512)));

        Collector::start(null, []);

        try {
            $combined = TypeCombiner::combine([
                TKeyedArray::make(['a' => $strings]),
                TKeyedArray::make(['a' => $ints->setPossiblyUndefined(true)]),
            ]);

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $entry = $combined->getSingleAtomic();
        $this->assertInstanceOf(TKeyedArray::class, $entry);
        $this->assertCount(528, $entry->properties['a']->getAtomicTypes());
        $this->assertTrue($entry->properties['a']->allLiterals());
        $this->assertTrue($entry->properties['a']->possibly_undefined);
        $this->assertNotNull($result);
        $this->assertSame([], $result['caps']);
    }

    public function testClassStringKeyOfADocblockShapeCombinedWithAnArrayIsAnIndefiniteDocblockClassString(): void
    {
        $shape = TKeyedArray::make(['Exception' => Type::getInt()], ['Exception' => true], null, false, true);
        $array = new TArray([Type::getInt(), Type::getInt()], true);

        $combined = TypeCombiner::combine([$shape, $array])->getSingleAtomic();

        $this->assertInstanceOf(TArray::class, $combined);
        $key = $combined->type_params[0]->getAtomicTypes()['class-string(Exception)'];
        $this->assertInstanceOf(TLiteralClassString::class, $key);
        $this->assertFalse($key->definite_class);
        $this->assertTrue($key->from_docblock);
    }

    public function testStaticIsKeptOnlyWhenEveryCombinedObjectIsStatic(): void
    {
        $static = new TNamedObject('Exception', true);
        $plain = new TNamedObject('Exception');

        $this->assertSame('Exception', TypeCombiner::combine([$static, $plain])->getId());
        $this->assertSame('Exception', TypeCombiner::combine([$plain, $static])->getId());
        $this->assertSame('Exception', TypeCombiner::combine([$static, $plain, $static])->getId());
        $this->assertSame('Exception&static', TypeCombiner::combine([$static, $static])->getId());
    }

    public function testStaticIsResolvedOnlyWhenEveryCombinedObjectIsResolved(): void
    {
        $resolved = new TNamedObject('Exception', true);
        $unresolved = $resolved->setIsStatic(true, false);

        $combined = TypeCombiner::combine([$resolved, $unresolved])->getSingleAtomic();

        $this->assertInstanceOf(TNamedObject::class, $combined);
        $this->assertTrue($combined->is_static);
        $this->assertFalse($combined->is_static_resolved);
    }

    public function testAClassWithValueTypesIsPlacedAfterThemAndKeptWithACodebase(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $class = new TNamedObject('Exception');
        $null = new TNull();
        $string = new TString(true);

        $combined = TypeCombiner::combine([$class, $null, $string], $codebase);

        $this->assertSame(['null', 'string', 'Exception'], array_keys($combined->getAtomicTypes()));
        $this->assertTrue($combined->from_docblock);
        $this->assertEquals($null->setFromDocblock(true), $combined->getAtomicTypes()['null']);
        $this->assertSame($string, $combined->getAtomicTypes()['string']);
        $this->assertEquals($class->setFromDocblock(true), $combined->getAtomicTypes()['Exception']);
    }

    public function testAnUnknownClassKeepsItsPlaceAmongValueTypesWithACodebase(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $unknown = new TNamedObject('UnknownClassOfTheCombiner');

        $combined = TypeCombiner::combine([$unknown, new TNull()], $codebase);

        $this->assertSame(['UnknownClassOfTheCombiner', 'null'], array_keys($combined->getAtomicTypes()));
        $this->assertSame($unknown, $combined->getAtomicTypes()['UnknownClassOfTheCombiner']);
    }

    public function testEqualTypesKeepTheLastInThePlaceOfTheFirstButTheFirstStringAndClass(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $int_1 = new TInt();
        $int_2 = new TInt();
        $null_1 = new TNull();
        $null_2 = new TNull();
        $string_1 = new TString();
        $string_2 = new TString();
        $class_1 = new TNamedObject('Exception');
        $class_2 = new TNamedObject('Exception');

        foreach ([null, $codebase] as $combiner_codebase) {
            $combined = TypeCombiner::combine(
                [$int_1, $class_1, $null_1, $string_1, $null_2, $string_2, $class_2, $int_2],
                $combiner_codebase,
            )->getAtomicTypes();

            $this->assertSame(['int', 'null', 'string', 'Exception'], array_keys($combined));
            $this->assertSame($int_2, $combined['int']);
            $this->assertSame($null_2, $combined['null']);
            $this->assertSame($string_1, $combined['string']);
            $this->assertSame($class_1, $combined['Exception']);
        }
    }

    public function testAnEqualTypeFromADocblockMakesEveryTypeFromADocblock(): void
    {
        $codebase = $this->project_analyzer->getCodebase();

        foreach ([null, $codebase] as $combiner_codebase) {
            $combined = TypeCombiner::combine(
                [new TNamedObject('Exception'), new TNull(), new TNamedObject('Exception', false, false, [], true)],
                $combiner_codebase,
            );

            $this->assertTrue($combined->from_docblock);

            foreach ($combined->getAtomicTypes() as $atomic) {
                $this->assertTrue($atomic->from_docblock);
            }
        }
    }

    public function testFalseCombinedWithItselfIsANewFalse(): void
    {
        $false = new TFalse(true);
        $combined = TypeCombiner::combine([new TFalse(true), $false]);

        $this->assertSame('false', $combined->getId());
        $this->assertTrue($combined->from_docblock);
        $this->assertNotSame($false, $combined->getSingleAtomic());
    }

    public function testCombiningUnionsPreservesMemberOrderAndDocblockOrigin(): void
    {
        $class = new TNamedObject('Record', true, true);
        $combined = Type::combineUnionTypes(
            new Union([$class]),
            new Union([new TInt(), new TFalse(true)]),
        );

        $members = $combined->getAtomicTypes();
        $this->assertSame(['int', 'false', 'Record'], array_keys($members));
        $this->assertTrue($combined->from_docblock);
        $this->assertTrue($members['int']->from_docblock);
        $this->assertEquals($class->setFromDocblock(true), $members['Record']);
    }

    public function testLegacyNeverClassKeepsExplicitNeverFlag(): void
    {
        $never = Type::parseString('never', 80_000)->getSingleAtomic();
        $combined = TypeCombiner::combine([$never, new TNull()]);

        $this->assertInstanceOf(TNamedObject::class, $combined->getAtomicTypes()['never']);
        $this->assertTrue($combined->explicit_never);
    }

    public function testFloatsThatPrintAlikeAreKeptApart(): void
    {
        $this->assertSame(
            'float(0.3)|float(0.30000000000000004)',
            TypeCombiner::combine([new TLiteralFloat(0.3), new TLiteralFloat(0.1 + 0.2)])->getId(),
        );
    }

    public function testFloatsAreKeptApartWithALowSerializePrecision(): void
    {
        $precision = ini_get('precision');
        $serialize_precision = ini_get('serialize_precision');
        ini_set('precision', '14');
        ini_set('serialize_precision', '3');

        try {
            $this->assertSame(
                'float(1.234567890123456)|float(1.234567890123556)',
                TypeCombiner::combine([
                    new TLiteralFloat(1.234_567_890_123_456),
                    new TLiteralFloat(1.234_567_890_123_556),
                ])->getId(),
            );
        } finally {
            ini_set('precision', $precision);
            ini_set('serialize_precision', (string) $serialize_precision);
        }
    }

    public function testConditionalsOnTheSameTemplateAreKeptApart(): void
    {
        $int_conditional = new TConditional(
            'T',
            'fn-f',
            Type::getMixed(),
            Type::getInt(),
            Type::getString(),
            Type::getBool(),
        );
        $string_conditional = new TConditional(
            'T',
            'fn-f',
            Type::getMixed(),
            Type::getString(),
            Type::getInt(),
            Type::getFloat(),
        );

        $this->assertSame(
            '(T is int ? string : bool)|(T is string ? int : float)',
            TypeCombiner::combine([$int_conditional, $string_conditional])->getId(),
        );
    }

    public function testClassStringMapTemplateInAnIntersectionIsReplacedByEachTypeOfItsBound(): void
    {
        $bound = new TNamedObject('Foo', false, false, ['Countable' => new TNamedObject('Countable')]);
        $template = new TTemplateParam('T', new Union([$bound]), 'class-string-map');
        $map = new TClassStringMap(
            'T',
            $bound,
            new Union([new TNamedObject('Bar', false, false, [$template->getKey() => $template])]),
        );

        $value_type = ClassStringMapBoundReplacer::getValueType($map)->getSingleAtomic();

        $this->assertInstanceOf(TNamedObject::class, $value_type);
        $this->assertSame(['Foo', 'Countable'], array_keys($value_type->extra_types));
    }

    public function testCallableObjectsWithDifferentIntersectionsAreKeptApart(): void
    {
        $countable = (new TCallableObject())->addIntersectionType(new TNamedObject('Countable'));
        $traversable = (new TCallableObject())->addIntersectionType(new TNamedObject('Traversable'));

        $this->assertSame(
            'callable-object&Countable|callable-object&Traversable',
            TypeCombiner::combine([$countable, $traversable])->getId(),
        );
    }

    public function testCallableObjectsOfADifferentPurityAreKeptApart(): void
    {
        $return_type = Type::getString();
        $pure = new TCallableObject(false, new TCallable([], $return_type, Capabilities::NONE));
        $impure = new TCallableObject(false, new TCallable([], $return_type));

        $this->assertSame(
            'callable-object():string|callable-object[pure]():string',
            TypeCombiner::combine([$pure, $impure])->getId(),
        );
    }

    public function testCallableObjectsWhoseIntersectionReadsLikeTheirReturnTypeAreKeptApart(): void
    {
        $iterator_returning_countable = (new TCallableObject(
            false,
            new TCallable([], new Union([new TNamedObject('Countable')])),
        ))->addIntersectionType(new TNamedObject('Iterator'));
        $returning_countable_iterator = new TCallableObject(
            false,
            new TCallable(
                [],
                new Union([(new TNamedObject('Countable'))->addIntersectionType(new TNamedObject('Iterator'))]),
            ),
        );

        $this->assertCount(
            2,
            TypeCombiner::combine([$iterator_returning_countable, $returning_countable_iterator])->getAtomicTypes(),
        );
    }

    public function testCallableAbsorbsCallableObjects(): void
    {
        $countable = (new TCallableObject())->addIntersectionType(new TNamedObject('Countable'));
        $with_signature = new TCallableObject(false, new TCallable([], Type::getInt()));

        $this->assertSame('callable[impure]', TypeCombiner::combine([$countable, new TCallable()])->getId());
        $this->assertSame('callable[impure]', TypeCombiner::combine([new TCallable(), $countable])->getId());
        $this->assertSame('callable[impure]', TypeCombiner::combine([$with_signature, new TCallable()])->getId());
        $this->assertSame('callable[impure]', TypeCombiner::combine([new TCallable(), $with_signature])->getId());
    }

    public function testClassStringsOfTemplatesOfDifferentScopesAreKeptApart(): void
    {
        $function_template = new TTemplateParamClass('T', 'Exception', new TNamedObject('Exception'), 'fn-f');
        $class_template = new TTemplateParamClass('T', 'Exception', new TNamedObject('Exception'), 'Foo');

        $this->assertSame(
            '(class-string<T:Foo as Exception>)|(class-string<T:fn-f as Exception>)',
            TypeCombiner::combine([$function_template, $class_template])->getId(),
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'multipleValuedArray' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    $var = [];
                    $var[] = new A();
                    $var[] = new B();',
            ],
            'preventLiteralAndClassString' => [
                'code' => '<?php
                    /**
                     * @param "array"|class-string $type_name
                     */
                    function foo(string $type_name) : bool {
                        return $type_name === "array";
                    }',
            ],
            'scalarBesideTheClassStringOfATemplateBindsIt' => [
                'code' => '<?php
                    final class A {}

                    /**
                     * @template T of object
                     * @param scalar|class-string<T> $type
                     * @return T|null
                     */
                    function make($type) {
                        return null;
                    }

                    $a = make(A::class);',
                'assertions' => [
                    '$a===' => 'A|null',
                ],
            ],
            'NeverTwice' => [
                'code' => '<?php
                    /** @return no-return */
                    function other() {
                        throw new Exception();
                    }

                    rand(0,1) ? die() : other();',
            ],
            'ArrayAndTraversableNotIterable' => [
                'code' => '<?php declare(strict_types=1);

                    /** @param mixed $identifier */
                    function isNullIdentifier($identifier): bool
                    {
                        if ($identifier instanceof \Traversable || is_array($identifier)) {
                            expectsTraversableOrArray($identifier);
                        }

                        return false;
                    }

                    /** @param Traversable|array<array-key, mixed> $_a */
                    function expectsTraversableOrArray($_a): void
                    {

                    }
                    ',
            ],
            'emptyStringNumericStringDontCombine' => [
                'code' => '<?php
                    /**
                     * @param numeric-string $arg
                     * @return void
                     */
                    function takesNumeric($arg) {}

                    $b = rand(0, 10);
                    $a = $b < 5 ? "" : (string) $b;
                    if ($a !== "") {
                        takesNumeric($a);
                    }

                    /** @var ""|numeric-string $c */
                    if (is_numeric($c)) {
                        takesNumeric($c);
                    }',
            ],
            'emptyStringNumericStringDontCombineNegation' => [
                'code' => '<?php
                    /**
                     * @param ""|"hello" $arg
                     * @return void
                     */
                    function takesLiteralString($arg) {}

                    /** @var ""|numeric-string $c */
                    if (!is_numeric($c)) {
                        takesLiteralString($c);
                    }',
            ],
            'tooLongLiteralShouldBeNonFalsyString' => [
                'code' => '<?php
                    $x = "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa";',
                'assertions' => [
                    '$x===' => 'non-falsy-string',
                ],
            ],
            'loopNonFalsyWithZeroShouldBeNonEmpty' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidReturnType
                     * @return string[]
                     */
                    function getStringArray() {}

                    $x = array();
                    foreach (getStringArray() as $id) {
                        $x[] = "0";
                        $x[] = "some_" . $id;
                    }',
                'assertions' => [
                    '$x===' => "list{0?: '0', ...<non-empty-string>}",
                ],
            ],
            'loopNonLowercaseLiteralWithNonEmptyLowercaseShouldBeNonEmptyAndNotLowercase' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidReturnType
                     * @return int[]
                     */
                    function getIntArray() {}

                    $x = array();
                    foreach (getIntArray() as $id) {
                        $x[] = "TEXT";
                        $x[] = "some_" . $id;
                    }',
                'assertions' => [
                    '$x===' => "list{0?: 'TEXT', ...<non-falsy-string>}",
                ],
            ],
            'loopNonLowercaseLiteralWithPossiblyFalsyNonEmptyLowercaseShouldBeNonEmptyAndNotLowercase' => [
                'code' => '<?php
                    /** @var list<lowercase-string> $strings */
                    $strings = [];

                    $x = array();
                    foreach ($strings as $string) {
                        $x[] = "TEXT";
                        $x[] = "0" . $string;
                    }',
                'assertions' => [
                    '$x===' => "list{0?: 'TEXT', ...<non-empty-string>}",
                ],
            ],
            'literalCombinedWithAStringOffset' => [
                'code' => '<?php
                    function after(string $s, bool $c): string {
                        $x = $c ? $s[0] : "abc";
                        return $x[1];
                    }

                    function before(string $s, bool $c): string {
                        $x = $c ? "abc" : $s[0];
                        return $x[1];
                    }',
            ],
            'literalNamingAFunctionCombinedWithACallableStringIsCallable' => [
                'code' => '<?php
                    /**
                     * @param callable-string $f
                     * @return callable-string
                     */
                    function after(bool $c, string $f): string {
                        return $c ? $f : "strlen";
                    }

                    /**
                     * @param callable-string $f
                     * @return callable-string
                     */
                    function before(bool $c, string $f): string {
                        return $c ? "strlen" : $f;
                    }',
            ],
            'nonemptyliteralstring' => [
                'code' => '<?php
                    /** @var non-empty-literal-string */
                    $instance = "test";
                    $provider = "test";
                    $key = "";
                    if (random_int(0, 1)) {
                        $key = "{$instance}_{$provider}";
                        /** @psalm-check-type-exact $key=literal-string&non-falsy-string */;
                    }
                    /** @psalm-check-type-exact $key=literal-string */;

                    $_ = $key !== "" ? "test{$key}]" : "test";
                ',
            ],
        ];
    }

    /**
     * @return array<string,array{string,non-empty-list<string>}>
     * @psalm-pure
     */
    public static function providerTestValidTypeCombination(): iterable
    {
        return [
            'nonEmptyLowercaseStringAndNonLowercaseLiteral' => [
                'non-empty-string',
                [
                    'non-empty-lowercase-string',
                    '"N/A"',
                ],
            ],
            'nonEmptyLowercaseStringAndLowercaseLiteral' => [
                'non-empty-lowercase-string',
                [
                    'non-empty-lowercase-string',
                    '"abc"',
                ],
            ],
            'nonEmptyLiteralStringAndEmptyLiteral' => [
                'literal-string',
                [
                    'non-empty-literal-string',
                    '""',
                ],
            ],
            'callableStringAndLiteral' => [
                "'no_such_function'|callable-string",
                [
                    'callable-string',
                    '"no_such_function"',
                ],
            ],
            'literalAndCallableString' => [
                "'no_such_function'|callable-string",
                [
                    '"no_such_function"',
                    'callable-string',
                ],
            ],
            'shapeAndNonEmptyArrayOfLiteralKeys' => [
                'non-empty-array{a?: int|string, b?: int}',
                [
                    'array{a: string}',
                    'non-empty-array<"a"|"b", int>',
                ],
            ],
            'shapeAndNonEmptyArrayOfOtherLiteralKeys' => [
                'non-empty-array{a?: int, b?: int, c?: string}',
                [
                    'array{c: string}',
                    'non-empty-array<"a"|"b", int>',
                ],
            ],
            'shapeAndNonEmptyArrayOfClassStringKeys' => [
                'non-empty-array{Exception::class?: int, b?: int, x?: int}',
                [
                    'array{x: int}',
                    'non-empty-array<Exception::class|"b", int>',
                ],
            ],
            'shapeWithAStringKeyAndNonEmptyArrayOfThatKeyAsAClassString' => [
                'non-empty-array{Exception?: int|string, b?: int}',
                [
                    'array{Exception: string}',
                    'non-empty-array<Exception::class|"b", int>',
                ],
            ],
            'shapeAndNonEmptyArrayOfItsOnlyKey' => [
                'array{a: int|string}',
                [
                    'array{a: string}',
                    'non-empty-array<"a", int>',
                ],
            ],
            'shapeWithAnOptionalKeyAndNonEmptyArrayOfThatKey' => [
                'non-empty-array{a?: int|string, c?: string}',
                [
                    'array{a?: string, c: string}',
                    'non-empty-array<"a", int>',
                ],
            ],
            'shapeAndNonEmptyArrayOfAnotherSingleLiteralKey' => [
                'non-empty-array{a?: int, c?: string}',
                [
                    'array{c: string}',
                    'non-empty-array<"a", int>',
                ],
            ],
            'unsealedShapeAndNonEmptyArrayOfAKeyInItsFallback' => [
                'non-empty-array{a?: float|int, c?: string, ...<string, float>}',
                [
                    'array{c: string, ...<string, float>}',
                    'non-empty-array<"a", int>',
                ],
            ],
            'twoShapesAndNonEmptyArrayOfALiteralKey' => [
                'non-empty-array{a?: int|string, b?: float}',
                [
                    'array{a: string}',
                    'array{b: float}',
                    'non-empty-array<"a", int>',
                ],
            ],
            'listAndNonEmptyArrayOfALiteralKey' => [
                'non-empty-array{0?: string, a?: int, ...<int<0, max>, string>}',
                [
                    'non-empty-list<string>',
                    'non-empty-array<"a", int>',
                ],
            ],
            'numericStringAndNonEmptyLiteralString' => [
                'non-empty-string',
                [
                    'numeric-string',
                    'non-empty-literal-string',
                ],
            ],
            'nonEmptyLiteralStringAndNumericString' => [
                'non-empty-string',
                [
                    'non-empty-literal-string',
                    'numeric-string',
                ],
            ],
            'numericStringAndNonEmptyLowercaseString' => [
                'non-empty-string',
                [
                    'numeric-string',
                    'non-empty-lowercase-string',
                ],
            ],
            'nonFalsyStringAndNonEmptyLiteralString' => [
                'non-empty-string',
                [
                    'non-falsy-string',
                    'non-empty-literal-string',
                ],
            ],
            'nonEmptyStringAndNonEmptyLiteralString' => [
                'non-empty-string',
                [
                    'non-empty-string',
                    'non-empty-literal-string',
                ],
            ],
            'numericStringAndLowercaseString' => [
                'string',
                [
                    'numeric-string',
                    'lowercase-string',
                ],
            ],
            'boolAbsorbsFalse' => [
                'bool',
                ['bool', 'false'],
            ],
            'allBuiltinScalarTypesCollapseToScalar' => [
                'scalar',
                ['int', 'float', 'bool', 'string'],
            ],
            'builtinScalarTypesWithNumericStringKeepTheRefinement' => [
                'bool|float|int|numeric-string',
                ['int', 'float', 'bool', 'numeric-string'],
            ],
            'builtinScalarTypesWithNonEmptyStringKeepTheRefinement' => [
                'bool|float|int|non-empty-string',
                ['int', 'float', 'bool', 'non-empty-string'],
            ],
            'builtinScalarTypesWithLiteralStringKeepTheRefinement' => [
                'bool|float|int|literal-string',
                ['int', 'float', 'bool', 'literal-string'],
            ],
            'builtinScalarTypesWithIntRangeKeepTheRefinement' => [
                'bool|float|int<0, max>|string',
                ['int<0, max>', 'float', 'bool', 'string'],
            ],
            'builtinScalarTypesWithComplementaryIntRangesCollapseToScalar' => [
                'scalar',
                ['int<min, 0>', 'int<1, max>', 'float', 'bool', 'string'],
            ],
            'builtinScalarTypesWithLiteralIntKeepTheRefinement' => [
                'bool|float|literal-int|string',
                ['literal-int', 'float', 'bool', 'string'],
            ],
            'builtinScalarTypesInAnotherOrderCollapseToScalar' => [
                'scalar',
                ['string', 'bool', 'float', 'int'],
            ],
            'refinedStringWidenedByStringCollapsesToScalar' => [
                'scalar',
                ['int', 'float', 'bool', 'numeric-string', 'string'],
            ],
            'literalIntIsAbsorbedByInt' => [
                'int|string',
                ['string', '3', 'int'],
            ],
            'unsealedArrayKeyDeclaredInOneAndMissingInTheOtherTakesTheFallback' => [
                'non-empty-array<array-key, mixed>',
                [
                    'array{age: int, ...<array-key, mixed>}',
                    'array{name: string, ...<array-key, mixed>}',
                ],
            ],
            'unsealedArrayKeyDeclaredInOneAndOptionalInTheOtherKeepsItsType' => [
                'array{age?: int, ...<array-key, mixed>}',
                [
                    'array{age: int, ...<array-key, mixed>}',
                    'array{age?: int, ...<array-key, mixed>}',
                ],
            ],
            'unsealedArrayKeyDeclaredOptionalInBothKeepsItsType' => [
                'array{age?: int, name: string, ...<array-key, mixed>}',
                [
                    'array{age?: int, name: string, ...<array-key, mixed>}',
                    'array{age?: int, name: \'x\', ...<array-key, mixed>}',
                ],
            ],
            'objectShapesWithAnExtraPropertyKeepOnlyTheCommonOnes' => [
                'object{a:string}',
                [
                    'object{a: string}',
                    'object{a: string, b: int}',
                ],
            ],
            'objectShapesKeepAnOptionalPropertyBothDeclare' => [
                'object{a:string, b?:int}',
                [
                    'object{a: string, b?: int}',
                    'object{a: string, b: int}',
                ],
            ],
            'objectShapesWithDisjointPropertiesShareNone' => [
                'object{}',
                [
                    'object{a: string}',
                    'object{b: int}',
                ],
            ],
            'objectShapesWithTheSameProperty' => [
                'object{a:int|string}',
                [
                    'object{a: string}',
                    'object{a: int}',
                ],
            ],
            'objectShapesKeepTheirCommonIntersection' => [
                'object{a:string}&Iterator',
                [
                    'object{a: string}&Iterator',
                    'object{a: string, b: int}&Iterator&Countable',
                ],
            ],
            'objectAbsorbsObjectShapes' => [
                'object',
                [
                    'object',
                    'object{a: string}',
                ],
            ],
            'objectWithPropertiesKeepsNamedObjects' => [
                'Error|object{foo:string}',
                [
                    'Error',
                    'object{foo: string}',
                ],
            ],
            'objectWithPropertiesAfterNamedObject' => [
                'Error|object{foo:string}',
                [
                    'object{foo: string}',
                    'Error',
                ],
            ],
            'objectShapesWithOptionalProperty' => [
                'object{bar?:string}',
                [
                    'object{bar: string}',
                    'object{bar?: string}',
                ],
            ],
            'objectShapeInObject' => [
                'object',
                [
                    'object{a: int}',
                    'object',
                ],
            ],
            'complexArrayFallback1' => [
                'array{other_references: list<Psalm\Internal\Analyzer\DataFlowNodeData>|null, taint_trace: list<array<array-key, mixed>>|null, ...<string, mixed>}',
                [
                    'array{other_references: list<Psalm\Internal\Analyzer\DataFlowNodeData>|null, taint_trace: null}&array<string, mixed>',
                    'array{other_references: list<Psalm\Internal\Analyzer\DataFlowNodeData>|null, taint_trace: list<array<array-key, mixed>>}&array<string, mixed>',
                ],
            ],
            'optionalKeyOfAnUnsealedShapeKeepsItsTypeWhenCombinedWithTheSameKeyRequired' => [
                'array{id: string, name?: string, ...<array-key, mixed>}',
                [
                    'array{id: string, name: string, ...<array-key, mixed>}',
                    'array{id: string, name?: string, ...<array-key, mixed>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsTheFallbackWhenAnotherShapeLacksItAndItsFallbackHoldsItsType' => [
                'array{id: string, ...<string, int|string>}',
                [
                    'array{id: string, name: string, ...<string, string>}',
                    'array{id: string, ...<string, int>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsOptionalWhenAnotherShapeLacksItAndItsFallbackHoldsAnotherType' => [
                'array{id: string, name?: int|string, ...<string, int>}',
                [
                    'array{id: string, name: string, ...<string, int>}',
                    'array{id: string, ...<string, int>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsOptionalWhenAnotherShapeLacksItAndItsFallbackCannotHoldIt' => [
                'array{5?: int, id: string, ...<string, int>}',
                [
                    'array{id: string, 5: int, ...<string, int>}',
                    'array{id: string, ...<string, int>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsTheFallbackWhenAnotherShapeLacksItAndAThirdDeclaresIt' => [
                'array{id: string, ...<string, int>}',
                [
                    'array{id: string, name: int, ...<string, int>}',
                    'array{id: string, ...<string, int>}',
                    'array{id: string, name: 5, ...<string, int>}',
                ],
            ],
            'keyOfASealedShapeIsTheFallbackWhenAnUnsealedShapeLacksIt' => [
                'array{id: string, ...<array-key, mixed>}',
                [
                    'array{id: string, ...<array-key, mixed>}',
                    'array{id: string, name: string}',
                ],
            ],
            'keyOfASealedShapeIsTheFallbackWhenAnUnsealedShapeLacksItAndItsFallbackHoldsItsType' => [
                'array{id: string, ...<string, int>}',
                [
                    'array{id: string, ...<string, int>}',
                    'array{id: string, name: 5}',
                ],
            ],
            'keyOfAnUnsealedShapeWithAMixedFallbackIsOptionalWhenASealedShapeLacksIt' => [
                'array{id: string, name?: string, ...<array-key, mixed>}',
                [
                    'array{id: string, name: string, ...<array-key, mixed>}',
                    'array{id: string}',
                ],
            ],
            'keyOfASealedShapeIsOptionalWhenAnUnsealedShapeAndAnotherSealedShapeLackIt' => [
                'array{id: string, name?: mixed|string, ...<array-key, mixed>}',
                [
                    'array{id: string, ...<array-key, mixed>}',
                    'array{id: string, name: string}',
                    'array{id: string}',
                ],
            ],
            'optionalKeyOfASealedShapeStaysOptionalWhenAnUnsealedShapeLacksIt' => [
                'array{id: string, name?: mixed|string, ...<array-key, mixed>}',
                [
                    'array{id: string, ...<array-key, mixed>}',
                    'array{id: string, name?: string}',
                ],
            ],
            'arrayKeyOfAnUnsealedShapeIsOptionalWhenAnotherShapeLacksItAndItsFallbackHoldsAnotherArray' => [
                'array{id: string, name?: array{0?: string, x?: 1, ...<int<0, max>, string>}, ...<string, list<string>>}',
                [
                    'array{id: string, name: array{x: 1}, ...<string, list<string>>}',
                    'array{id: string, ...<string, list<string>>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsOptionalWhenTheShapeLackingItHasANarrowerFallback' => [
                'array{id: string, name?: int, ...<string, int|string>}',
                [
                    'array{id: string, ...<string, int>}',
                    'array{id: string, name: int, ...<string, string>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsOptionalWhenTheShapeLackingItComesLastWithANarrowerFallback' => [
                'array{id: string, name?: int, ...<string, int|string>}',
                [
                    'array{id: string, name: int, ...<string, string>}',
                    'array{id: string, ...<string, int>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsOptionalWhenTheShapeLackingItHasANarrowerFallbackThanMixed' => [
                'array{id: string, name?: int, ...<string, int|mixed>}',
                [
                    'array{id: string, ...<string, int>}',
                    'array{id: string, name: int, ...<string, mixed>}',
                ],
            ],
            'arrayKeyOfAnUnsealedShapeIsOptionalWhenAnotherShapeLacksItAndItsFallbackHoldsOtherElements' => [
                'array{id: string, k?: array<string, int|string>, ...<string, array<string, int>>}',
                [
                    'array{id: string, k: array<string, string>, ...<string, array<string, int>>}',
                    'array{id: string, ...<string, array<string, int>>}',
                ],
            ],
            'emptyKeyOfAnUnsealedShapeIsOptionalWhenAnotherShapeLacksItAndItsFallbackKeyIsNonEmpty' => [
                'array{\'\'?: int, id: string, ...<non-empty-string, int>}',
                [
                    'array{\'\': int, id: string, ...<non-empty-string, int>}',
                    'array{id: string, ...<non-empty-string, int>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsTheFallbackWhenAnotherShapeLacksItAndItsFallbackKeyIsNonEmpty' => [
                'array{id: string, ...<non-empty-string, int>}',
                [
                    'array{id: string, name: int, ...<non-empty-string, int>}',
                    'array{id: string, ...<non-empty-string, int>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsOptionalWhenAnotherShapeLacksItAndItsFallbackKeyIsARefinedString' => [
                'array{id: string, name?: int, ...<numeric-string, int>}',
                [
                    'array{id: string, name: int, ...<numeric-string, int>}',
                    'array{id: string, ...<numeric-string, int>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsOptionalWhenASealedShapeLacksIt' => [
                'array{id: string, name?: int, ...<string, int>}',
                [
                    'array{id: string, name: int, ...<string, int>}',
                    'array{id: string}',
                ],
            ],
            'keyOfAnUnsealedShapeIsOptionalWhenASealedShapeLacksItBeforeUnsealedOnes' => [
                'array{id: string, name?: int, ...<string, int>}',
                [
                    'array{id: string}',
                    'array{id: string, ...<string, int>}',
                    'array{id: string, name: int, ...<string, int>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsOptionalWhenASealedShapeLacksItBetweenUnsealedOnes' => [
                'array{id: string, name?: int, ...<string, int>}',
                [
                    'array{id: string, ...<string, int>}',
                    'array{id: string}',
                    'array{id: string, name: int, ...<string, int>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsOptionalWhenAnotherShapeLacksItAndItsFallbackHasOtherKeys' => [
                'array{id: string, name?: int, ...<int|string, int>}',
                [
                    'array{id: string, name: int, ...<string, int>}',
                    'array{id: string, ...<int, int>}',
                ],
            ],
            'keyOfAnUnsealedShapeIsOptionalWhenAnEmptyArrayLacksIt' => [
                'array{id?: string, name?: int, ...<string, int>}',
                [
                    'array{id: string, name: int, ...<string, int>}',
                    'array{id: string, ...<string, int>}',
                    'array<never, never>',
                ],
            ],
            'keyOfASealedShapeIsOptionalWhenAnotherShapeDeclaresItOptional' => [
                'array{a?: int|string, ...<string, mixed>}',
                [
                    'array{a: int, ...<string, mixed>}',
                    'array{a?: string}',
                ],
            ],
            'keyLackedBySealedShapesKeepsTheTypesOfTheShapesDeclaringIt' => [
                'array{a: int, b?: int|string, c?: int, d?: int, e?: int, f?: int, g?: int, h?: int, i?: int, j?: int}',
                [
                    'array{a: int, b: int}',
                    'array{a: int, c: int}',
                    'array{a: int, d: int}',
                    'array{a: int, e: int}',
                    'array{a: int, f: int}',
                    'array{a: int, g: int}',
                    'array{a: int, h: int}',
                    'array{a: int, i: int}',
                    'array{a: int, j: int}',
                    'array{a: int, b: string}',
                ],
            ],
            'keyLackedBySealedShapesThenByAnUnsealedOneIsOptional' => [
                'non-empty-array{a?: int, b?: int, c?: int, ...<string, int>}',
                [
                    'array{a: int}',
                    'array{b: int}',
                    'array{c: int, ...<string, int>}',
                ],
            ],
            'unsealedShapesWithOnlyOptionalKeysThatAreNonEmptyAreNonEmpty' => [
                'non-empty-array{a?: int, b?: int, ...<int, string>}',
                [
                    'non-empty-array{a?: int, ...<int, string>}',
                    'non-empty-array{b?: int, ...<int, string>}',
                ],
            ],
            'unsealedShapeWithOnlyOptionalKeysThatIsNonEmptyAndOneThatMayBeEmptyMayBeEmpty' => [
                'array{a?: int, ...<string, int>}',
                [
                    'non-empty-array{a?: int, ...<string, int>}',
                    'array{a?: int, ...<string, int>}',
                ],
            ],
            'unsealedShapeWithOnlyOptionalKeysThatIsNonEmptyAndTheEmptyArrayMayBeEmpty' => [
                'array{a?: int, ...<string, int>}',
                [
                    'non-empty-array{a?: int, ...<string, int>}',
                    'array<never, never>',
                ],
            ],
            'complexArrayFallback2' => [
                'list{0?: 0|a, 1?: 0|a, ...<a>}',
                [
                    'list<a>',
                    'list{0, 0}',
                ],
            ],
            'intOrString' => [
                'int|string',
                [
                    'int',
                    'string',
                ],
            ],
            'mixedOrNull' => [
                'mixed|null',
                [
                    'mixed',
                    'null',
                ],
            ],
            'mixedOrNever' => [
                'mixed',
                [
                    'never',
                    'mixed',
                ],
            ],
            'voidOrNever' => [
                'void',
                [
                    'void',
                    'never',
                ],
            ],
            'voidOrNeverOrString' => [
                'null|string',
                [
                    'void',
                    'never',
                    'string',
                ],
            ],
            'voidOrNeverOrLiteralString' => [
                "'hello'|null",
                [
                    'void',
                    'never',
                    "'hello'",
                ],
            ],
            'voidOrNeverOrNull' => [
                'null',
                [
                    'void',
                    'never',
                    'null',
                ],
            ],
            'voidOrNeverOrArray' => [
                'array<array-key, mixed>|null',
                [
                    'void',
                    'never',
                    'array',
                ],
            ],
            'mixedOrObject' => [
                'mixed|object',
                [
                    'mixed',
                    'object',
                ],
            ],
            'mixedOrEmptyArray' => [
                'array<never, never>|mixed',
                [
                    'mixed',
                    'array<never, never>',
                ],
            ],
            'falseTrueToBool' => [
                'bool',
                [
                    'false',
                    'true',
                ],
            ],
            'trueFalseToBool' => [
                'bool',
                [
                    'true',
                    'false',
                ],
            ],
            'trueBoolToBool' => [
                'bool',
                [
                    'true',
                    'bool',
                ],
            ],
            'boolTrueToBool' => [
                'bool',
                [
                    'bool',
                    'true',
                ],
            ],
            'intOrTrueOrFalseToBool' => [
                'bool|int',
                [
                    'int',
                    'false',
                    'true',
                ],
            ],
            'intOrBoolOrTrueToBool' => [
                'bool|int',
                [
                    'int',
                    'bool',
                    'true',
                ],
            ],
            'intOrTrueOrBoolToBool' => [
                'bool|int',
                [
                    'int',
                    'true',
                    'bool',
                ],
            ],
            'arrayOfIntOrString' => [
                'array<array-key, int|string>',
                [
                    'array<int>',
                    'array<string>',
                ],
            ],
            'arrayOfIntOrAlsoString' => [
                'array<array-key, int>|string',
                [
                    'array<int>',
                    'string',
                ],
            ],
            'emptyArrays' => [
                'array<never, never>',
                [
                    'array<never, never>',
                    'array<never, never>',
                ],
            ],
            'arrayStringOrEmptyArray' => [
                'array<array-key, string>',
                [
                    'array<never>',
                    'array<string>',
                ],
            ],
            'arrayMixedOrString' => [
                'array<array-key, mixed|string>',
                [
                    'array<mixed>',
                    'array<string>',
                ],
            ],
            'arrayMixedOrStringKeys' => [
                'array<array-key, string>',
                [
                    'array<int|string,string>',
                    'array<mixed,string>',
                ],
            ],
            'arrayMixedOrEmpty' => [
                'array<array-key, mixed>',
                [
                    'array<never>',
                    'array<mixed>',
                ],
            ],
            'arrayBigCombination' => [
                'array<array-key, float|int|string>',
                [
                    'array<int|float>',
                    'array<string>',
                ],
            ],
            'nonEmptyArrayTraversableStaysApart' => [
                'Traversable<int, int>|non-empty-array<int, int>',
                [
                    'non-empty-array<int, int>',
                    'Traversable<int, int>',
                ],
            ],
            'arrayTraversableToIterable' => [
                'iterable<array-key|mixed, mixed>',
                [
                    'array',
                    'Traversable',
                ],
            ],
            'arrayIterableToIterable' => [
                'iterable<mixed, mixed>',
                [
                    'array',
                    'iterable',
                ],
            ],
            'iterableArrayToIterable' => [
                'iterable<mixed, mixed>',
                [
                    'iterable',
                    'array',
                ],
            ],
            'traversableIterableToIterable' => [
                'iterable<mixed, mixed>',
                [
                    'Traversable',
                    'iterable',
                ],
            ],
            'iterableTraversableToIterable' => [
                'iterable<mixed, mixed>',
                [
                    'iterable',
                    'Traversable',
                ],
            ],
            'arrayTraversableToIterableWithParams' => [
                'iterable<int, bool|string>',
                [
                    'array<int, string>',
                    'Traversable<int, bool>',
                ],
            ],
            'arrayIterableToIterableWithParams' => [
                'iterable<int, bool|string>',
                [
                    'array<int, string>',
                    'iterable<int, bool>',
                ],
            ],
            'iterableArrayToIterableWithParams' => [
                'iterable<int, bool|string>',
                [
                    'iterable<int, string>',
                    'array<int, bool>',
                ],
            ],
            'traversableIterableToIterableWithParams' => [
                'iterable<int, bool|string>',
                [
                    'Traversable<int, string>',
                    'iterable<int, bool>',
                ],
            ],
            'iterableTraversableToIterableWithParams' => [
                'iterable<int, bool|string>',
                [
                    'iterable<int, string>',
                    'Traversable<int, bool>',
                ],
            ],
            'arrayObjectAndParamsWithEmptyArray' => [
                'ArrayObject<int, string>|array<never, never>',
                [
                    'ArrayObject<int, string>',
                    'array<never, never>',
                ],
            ],
            'emptyArrayWithArrayObjectAndParams' => [
                'ArrayObject<int, string>|array<never, never>',
                [
                    'array<never, never>',
                    'ArrayObject<int, string>',
                ],
            ],
            'emptyArrayAndFalse' => [
                'array<never, never>|false',
                [
                    'array<never, never>',
                    'false',
                ],
            ],
            'emptyArrayAndTrue' => [
                'array<never, never>|true',
                [
                    'array<never, never>',
                    'true',
                ],
            ],
            'emptyArrayWithTrueAndFalse' => [
                'array<never, never>|bool',
                [
                    'array<never, never>',
                    'true',
                    'false',
                ],
            ],
            'falseDestruction' => [
                'bool',
                [
                    'false',
                    'bool',
                ],
            ],
            'onlyFalse' => [
                'false',
                [
                    'false',
                ],
            ],
            'onlyTrue' => [
                'true',
                [
                    'true',
                ],
            ],
            'falseFalseDestruction' => [
                'false',
                [
                    'false',
                    'false',
                ],
            ],
            'aAndAOfB' => [
                'A|A<B>',
                [
                    'A',
                    'A<B>',
                ],
            ],
            'combineObjectType1' => [
                'array{a: int}|array{b: string}',
                [
                    'array{a: int}',
                    'array{b: string}',
                ],
            ],
            'combineObjectType2' => [
                'array{a: int}|array{a: string, b: string}',
                [
                    'array{a: int}',
                    'array{a: string,b: string}',
                ],
            ],
            'combineObjectTypeWithIntKeyedArray' => [
                "array<'a'|int, int|string>",
                [
                    'array{a: int}',
                    'array<int, string>',
                ],
            ],
            'combineNestedObjectTypeWithTKeyedArrayIntKeyedArray' => [
                "array{a: array<'a'|int, int|string>}",
                [
                    'array{a: array{a: int}}',
                    'array{a: array<int, string>}',
                ],
            ],
            'combineIntKeyedObjectTypeWithNestedIntKeyedArray' => [
                "array<int, array<'a'|int, int|string>>",
                [
                    'array<int, array{a:int}>',
                    'array<int, array<int, string>>',
                ],
            ],
            'combineNestedObjectTypeWithNestedIntKeyedArray' => [
                "array<'a'|int, array<'a'|int, int|string>>",
                [
                    'array{a: array{a: int}}',
                    'array<int, array<int, string>>',
                ],
            ],
            'combinePossiblyUndefinedKeys' => [
                'array{a: false, b: mixed}|array{a: true, d: mixed}',
                [
                    'array{a: false, b: mixed}',
                    'array{a: true, d: mixed}',
                    'array{a: true, d: mixed}',
                ],
            ],
            'combinePossiblyUndefinedKeysAndString' => [
                'array{a: string, b?: int}|string',
                [
                    'array{a: string, b?: int}',
                    'string',
                ],
            ],
            'combineMixedArrayWithTKeyedArray' => [
                'array<array-key, mixed>',
                [
                    'array{a: int}',
                    'array',
                ],
            ],
            'traversableAorB' => [
                'Traversable<mixed, A|B>',
                [
                    'Traversable<A>',
                    'Traversable<B>',
                ],
            ],
            'iterableAorB' => [
                'iterable<mixed, A|B>',
                [
                    'iterable<A>',
                    'iterable<B>',
                ],
            ],
            'FooAorB' => [
                'Foo<A>|Foo<B>',
                [
                    'Foo<A>',
                    'Foo<B>',
                ],
            ],
            'traversableOfMixed' => [
                'Traversable<mixed, mixed>',
                [
                    'Traversable',
                    'Traversable<mixed, mixed>',
                ],
            ],
            'traversableAndIterator' => [
                'Traversable&Iterator',
                [
                    'Traversable&Iterator',
                    'Traversable&Iterator',
                ],
            ],
            'traversableOfMixedAndIterator' => [
                'Traversable<mixed, mixed>&Iterator',
                [
                    'Traversable<mixed, mixed>&Iterator',
                    'Traversable<mixed, mixed>&Iterator',
                ],
            ],
            'traversableIntersectionsWithDifferentTypesAreKept' => [
                'Traversable&ArrayAccess|Traversable&Countable',
                [
                    'Traversable&Countable',
                    'Traversable&ArrayAccess',
                ],
            ],
            'traversableIntersectionAndPlainTraversableAreKept' => [
                'Traversable|Traversable&Countable',
                [
                    'Traversable&Countable',
                    'Traversable',
                ],
            ],
            'generatorIntersectionAndPlainGeneratorAreKept' => [
                'Generator|Generator&Countable',
                [
                    'Generator&Countable',
                    'Generator',
                ],
            ],
            'iterableIsNotIntersectedWithWhatOnlyAnotherIterableIs' => [
                'iterable<mixed, mixed>',
                [
                    'iterable<int, string>',
                    'iterable&Countable',
                ],
            ],
            'iterablesIntersectedWithDifferentTypesAreNotIntersected' => [
                'iterable<mixed, mixed>',
                [
                    'iterable&Countable',
                    'iterable&Stringable',
                ],
            ],
            'iterablesIntersectedWithTheSameTypeStayIntersected' => [
                'iterable<int, int|string>&Countable',
                [
                    'iterable<int, string>&Countable',
                    'iterable<int, int>&Countable',
                ],
            ],
            'traversableIsNotIntersectedWithWhatOnlyAnotherTraversableIs' => [
                'Traversable<int, int|string>',
                [
                    'Traversable<int, string>&Countable',
                    'Traversable<int, int>',
                ],
            ],
            'genericObjectsIntersectedWithDifferentArgumentsOfAGenericAreKeptApart' => [
                'I<int>&J<array{a: int}>|I<int>&J<array{b: int}>',
                [
                    'I<int>&J<array{a: int}>',
                    'I<int>&J<array{b: int}>',
                ],
            ],
            'genericObjectsIntersectedWithAGenericOfDifferentArgumentsAreKeptApart' => [
                'I<int>&J<int>|I<int>&J<string>',
                [
                    'I<int>&J<string>',
                    'I<int>&J<int>',
                ],
            ],
            'objectLikePlusArrayEqualsArray' => [
                "array<'a'|'b'|'c', 1|2|3>",
                [
                    'array<"a"|"b"|"c", 1|2|3>',
                    'array{a: 1|2, b: 2|3, c: 1|3}',
                ],
            ],
            'combineClosures' => [
                'Closure[impure](A):void|Closure[impure](B):void',
                [
                    'Closure(A):void',
                    'Closure(B):void',
                ],
            ],
            'combineClassStringWithString' => [
                'string',
                [
                    'class-string',
                    'string',
                ],
            ],
            'combineClassStringWithFalse' => [
                'class-string|false',
                [
                    'class-string',
                    'false',
                ],
            ],
            'combineRefinedClassStringWithString' => [
                'string',
                [
                    'class-string<Exception>',
                    'string',
                ],
            ],
            'combineRefinedClassStrings' => [
                'class-string<Exception>|class-string<Iterator>',
                [
                    'class-string<Exception>',
                    'class-string<Iterator>',
                ],
            ],
            'combineClassStringsWithLiteral' => [
                'class-string',
                [
                    'class-string',
                    'Exception::class',
                ],
            ],
            'combineNonFalsyLowercaseStringWithFalsyLiteral' => [
                'non-empty-lowercase-string',
                [
                    'lowercase-string&non-falsy-string',
                    "'0'",
                ],
            ],
            'combineNonFalsyLowercaseStringWithUppercaseLiteral' => [
                'non-falsy-string',
                [
                    'lowercase-string&non-falsy-string',
                    "'Abc'",
                ],
            ],
            'combineNonFalsyLowercaseStringWithEmptyLiteral' => [
                'lowercase-string',
                [
                    'lowercase-string&non-falsy-string',
                    "''",
                ],
            ],
            'combineNonEmptyLowercaseStringWithEmptyLiteral' => [
                'lowercase-string',
                [
                    'non-empty-lowercase-string',
                    "''",
                ],
            ],
            'combineNonEmptyLiteralStringWithDecimalIntString' => [
                'non-empty-string',
                [
                    'non-empty-literal-string',
                    'decimal-int-string',
                ],
            ],
            'combineNonFalsyStringWithClassNameLiteral' => [
                'non-falsy-string',
                [
                    'non-falsy-string',
                    'Foo::class',
                ],
            ],
            'combineLowercaseStringWithClassNameLiteral' => [
                'string',
                [
                    'lowercase-string',
                    'Foo::class',
                ],
            ],
            'combineCallableStringWithClassNameLiteral' => [
                'Foo::class|callable-string',
                [
                    'callable-string',
                    'Foo::class',
                ],
            ],
            'combineNonFalsyLowercaseStringWithNonEmptyLowercaseString' => [
                'non-empty-lowercase-string',
                [
                    'lowercase-string&non-falsy-string',
                    'non-empty-lowercase-string',
                ],
            ],
            'combineNonFalsyLowercaseStringWithNonFalsyString' => [
                'non-falsy-string',
                [
                    'non-falsy-string',
                    'lowercase-string&non-falsy-string',
                ],
            ],
            'combineNonFalsyStringWithNumericString' => [
                'non-empty-string',
                [
                    'non-falsy-string',
                    'numeric-string',
                ],
            ],
            'combineNumericStringWithNonFalsyString' => [
                'non-empty-string',
                [
                    'numeric-string',
                    'non-falsy-string',
                ],
            ],
            'combineNonFalsyNumericStringWithZero' => [
                'numeric-string',
                [
                    'non-falsy-string&numeric-string',
                    "'0'",
                ],
            ],
            'combineNonFalsyNumericStringWithNonNumericLiteral' => [
                'non-falsy-string',
                [
                    'non-falsy-string&numeric-string',
                    "'abc'",
                ],
            ],
            'combineEmptyLiteralWithRepeatedNumericString' => [
                "''|numeric-string",
                [
                    "''",
                    'numeric-string',
                    'numeric-string',
                ],
            ],
            'combineNumericStringWithEmptyLiteral' => [
                "''|numeric-string",
                [
                    'numeric-string',
                    "''",
                ],
            ],
            'combineLowercaseNumericStringWithUppercaseNumericLiteral' => [
                'numeric-string',
                [
                    'lowercase-string&numeric-string',
                    "'1E3'",
                ],
            ],
            'combineLowercaseNumericStringWithLowercaseLiteral' => [
                'non-empty-lowercase-string',
                [
                    "'abc'",
                    'lowercase-string&numeric-string',
                ],
            ],
            'combineLowercaseNumericStringWithNonFalsyLowercaseString' => [
                'non-empty-lowercase-string',
                [
                    'lowercase-string&numeric-string',
                    'lowercase-string&non-falsy-string',
                ],
            ],
            'combineNonFalsyLowercaseNumericStringWithNonFalsyNumericString' => [
                'non-falsy-string&numeric-string',
                [
                    'lowercase-string&non-falsy-string&numeric-string',
                    'non-falsy-string&numeric-string',
                ],
            ],
            'combineNonFalsyNumericStringWithLowercaseNumericString' => [
                'numeric-string',
                [
                    'non-falsy-string&numeric-string',
                    'lowercase-string&numeric-string',
                ],
            ],
            'combineNonFalsyNumericStringWithNumericString' => [
                'numeric-string',
                [
                    'numeric-string',
                    'non-falsy-string&numeric-string',
                ],
            ],
            'combineNonFalsyNumericStringWithString' => [
                'string',
                [
                    'non-falsy-string&numeric-string',
                    'string',
                ],
            ],
            'combineNumericStringWithNonNumericLiteral' => [
                'non-empty-string',
                [
                    'numeric-string',
                    "'a'",
                ],
            ],
            'combineDecimalIntStringWithNonFalsyLowercaseString' => [
                'non-empty-lowercase-string',
                [
                    'decimal-int-string',
                    'lowercase-string&non-falsy-string',
                ],
            ],
            'combineLowercaseNumericStringWithDecimalIntString' => [
                'lowercase-string&numeric-string',
                [
                    'lowercase-string&numeric-string',
                    'decimal-int-string',
                ],
            ],
            'combineDecimalIntStringWithNonFalsyNumericString' => [
                'numeric-string',
                [
                    'decimal-int-string',
                    'non-falsy-string&numeric-string',
                ],
            ],
            'combineNonDecimalIntStringWithNonFalsyLowercaseString' => [
                'string',
                [
                    'non-decimal-int-string',
                    'lowercase-string&non-falsy-string',
                ],
            ],
            'combineDecimalIntStringWithDecimalIntLiteral' => [
                'decimal-int-string',
                [
                    'decimal-int-string',
                    "'123'",
                ],
            ],
            'combineDecimalIntStringWithNumericLiteral' => [
                "'1.5'|decimal-int-string",
                [
                    'decimal-int-string',
                    "'1.5'",
                ],
            ],
            'combineDecimalIntStringWithLiterals' => [
                "'a'|decimal-int-string",
                [
                    "'5'",
                    'decimal-int-string',
                    "'a'",
                ],
            ],
            'combineDecimalIntStringAndLiteralWithNonEmptyString' => [
                'non-empty-string',
                [
                    'decimal-int-string',
                    "'a'",
                    'non-empty-string',
                ],
            ],
            'combineDecimalIntStringAndEmptyLiteralWithNonEmptyString' => [
                'string',
                [
                    'decimal-int-string',
                    "''",
                    'non-empty-string',
                ],
            ],
            'combineDecimalIntStringAndLiteralWithNumericString' => [
                'non-empty-string',
                [
                    'decimal-int-string',
                    "'a'",
                    'numeric-string',
                ],
            ],
            'combineDecimalIntStringWithNumericString' => [
                'numeric-string',
                [
                    'decimal-int-string',
                    'numeric-string',
                ],
            ],
            'combineDecimalIntStringWithNonDecimalIntString' => [
                'string',
                [
                    'decimal-int-string',
                    'non-decimal-int-string',
                ],
            ],
            'combineNonDecimalIntStringWithNonDecimalIntLiteral' => [
                'non-decimal-int-string',
                [
                    'non-decimal-int-string',
                    "'abc'",
                ],
            ],
            'combineNonDecimalIntStringWithDecimalIntLiteral' => [
                "'123'|non-decimal-int-string",
                [
                    'non-decimal-int-string',
                    "'123'",
                ],
            ],
            'combineClassStringWithNumericString' => [
                'class-string|numeric-string',
                [
                    'class-string',
                    'numeric-string',
                ],
            ],
            'combineRefinedClassStringWithNumericString' => [
                'class-string<Exception>|numeric-string',
                [
                    'class-string<Exception>',
                    'numeric-string',
                ],
            ],
            'combineClassStringWithTraitString' => [
                'class-string|trait-string',
                [
                    'class-string',
                    'trait-string',
                ],
            ],
            'combineRefinedClassStringWithTraitString' => [
                'class-string<Exception>|trait-string',
                [
                    'class-string<Exception>',
                    'trait-string',
                ],
            ],
            'combineCallableAndCallableString' => [
                'callable[impure]',
                [
                    'callable',
                    'callable-string',
                ],
            ],
            'combineCallableStringAndCallable' => [
                'callable[impure]',
                [
                    'callable-string',
                    'callable',
                ],
            ],
            'combineCallableAndCallableObject' => [
                'callable[impure]',
                [
                    'callable',
                    'callable-object',
                ],
            ],
            'combineCallableObjectAndCallable' => [
                'callable[impure]',
                [
                    'callable-object',
                    'callable',
                ],
            ],
            'combineCallableAndEveryKindOfCallable' => [
                'callable[impure]',
                [
                    'callable-string',
                    'callable-list',
                    'callable-object',
                    'callable',
                ],
            ],
            'combineCallableObjectAndNamedObjectKeepsBoth' => [
                'Exception|callable-object',
                [
                    'callable-object',
                    'Exception',
                ],
            ],
            'combineCallableObjectNamedObjectAndCallableKeepsTheNamedObject' => [
                'Exception|callable[impure]',
                [
                    'callable-object',
                    'Exception',
                    'callable',
                ],
            ],
            'combineCallableAndCallableArray' => [
                'callable[impure]',
                [
                    'callable',
                    'callable-array',
                ],
            ],
            'combineCallableArrayAndCallable' => [
                'callable[impure]',
                [
                    'callable-array',
                    'callable',
                ],
            ],
            'combineCallableAndCallableList' => [
                'callable[impure]',
                [
                    'callable',
                    'callable-list',
                ],
            ],
            'combineCallableListAndCallable' => [
                'callable[impure]',
                [
                    'callable-list',
                    'callable',
                ],
            ],
            'combineCallableArrayAndArray' => [
                'array<array-key, mixed>',
                [
                    'callable-array{class-string, string}',
                    'array',
                ],
            ],
            'combineGenericArrayAndMixedArray' => [
                'array<array-key, int|mixed>',
                [
                    'array<string, int>',
                    'array<array-key, mixed>',
                ],
            ],
            'combineTKeyedArrayAndArray' => [
                'array<array-key, mixed>',
                [
                    'array{hello: int}',
                    'array<array-key, mixed>',
                ],
            ],
            'combineTKeyedArrayAndNestedArray' => [
                'array<array-key, mixed>',
                [
                    'array{hello: array{goodbye: int}}',
                    'array<array-key, mixed>',
                ],
            ],
            'combineNumericStringWithLiteralString' => [
                'numeric-string',
                [
                    'numeric-string',
                    '"1"',
                ],
            ],
            'combineLiteralStringWithNumericString' => [
                'numeric-string',
                [
                    '"1"',
                    'numeric-string',
                ],
            ],
            'combineNonEmptyListWithTKeyedArrayList' => [
                'list{null|string, ...<string>}',
                [
                    'non-empty-list<string>',
                    'array{null}',
                ],
            ],
            'combineZeroAndPositiveInt' => [
                'int<0, max>',
                [
                    '0',
                    'positive-int',
                ],
            ],
            'combinePositiveIntAndZero' => [
                'int<0, max>',
                [
                    'positive-int',
                    '0',
                ],
            ],
            'combinePositiveIntAndMinusOne' => [
                '-1|int<1, max>',
                [
                    'positive-int',
                    '-1',
                ],
            ],
            'combinePositiveIntZeroAndMinusOne' => [
                'int<-1, max>',
                [
                    '0',
                    'positive-int',
                    '-1',
                ],
            ],
            'combineMinusOneAndPositiveInt' => [
                '-1|int<1, max>',
                [
                    '-1',
                    'positive-int',
                ],
            ],
            'combineZeroMinusOneAndPositiveInt' => [
                'int<-1, max>',
                [
                    '0',
                    '-1',
                    'positive-int',
                ],
            ],
            'combineZeroOneAndPositiveInt' => [
                'int<0, max>',
                [
                    '0',
                    '1',
                    'positive-int',
                ],
            ],
            'combinePositiveIntOneAndZero' => [
                'int<0, max>',
                [
                    'positive-int',
                    '1',
                    '0',
                ],
            ],
            'combinePositiveInts' => [
                'int<1, max>',
                [
                    'positive-int',
                    'positive-int',
                ],
            ],
            'combineDisjointIntRanges' => [
                'int<0, 5>|int<10, 20>',
                [
                    'int<10, 20>',
                    'int<0, 5>',
                ],
            ],
            'combineAdjacentIntRanges' => [
                'int<0, 9>',
                [
                    'int<5, 9>',
                    'int<0, 4>',
                ],
            ],
            'combineIntRangesAndARangeFillingTheirGap' => [
                'int<0, 20>',
                [
                    'int<0, 5>',
                    'int<10, 20>',
                    'int<4, 11>',
                ],
            ],
            'combineIntRangeAndAdjacentLiteral' => [
                'int<0, 5>',
                [
                    'int<0, 4>',
                    '5',
                ],
            ],
            'combineIntRangeAndLiteralsAroundIt' => [
                '-5|9|int<0, 5>',
                [
                    'int<0, 5>',
                    '9',
                    '3',
                    '-5',
                ],
            ],
            'combineIntRangesWithOneIntBetweenThem' => [
                'int<1, max>|int<min, -1>',
                [
                    'negative-int',
                    'positive-int',
                ],
            ],
            'combineIntRangesWithTheIntBetweenThem' => [
                'int<min, max>',
                [
                    'negative-int',
                    'positive-int',
                    '0',
                ],
            ],
            'combineDisjointIntRangesAndInt' => [
                'int',
                [
                    'int<0, 5>',
                    'int<10, 20>',
                    'int',
                ],
            ],
            'combineIntRangesOfOneIntToLiterals' => [
                '0|2',
                [
                    'int<0, 0>',
                    'int<2, 2>',
                ],
            ],
            'combineTooManyDisjointIntRangesClosesTheSmallestGaps' => [
                '0|10|20|30|int<100, 200>|int<40, 42>|int<50, 52>|int<60, 62>',
                [
                    '0',
                    '10',
                    '20',
                    '30',
                    '40',
                    '42',
                    '50',
                    '52',
                    '60',
                    '62',
                    'int<100, 200>',
                ],
            ],
            'combineNonEmptyArrayAndKeyedArray' => [
                'array<int, int>',
                [
                    'non-empty-array<int, int>',
                    'array{0?:int}',
                ],
            ],
            'combineNonEmptyStringAndLiteral' => [
                'non-empty-string',
                [
                    'non-empty-string',
                    '"foo"',
                ],
            ],
            'combineLiteralAndNonEmptyString' => [
                'non-empty-string',
                [
                    '"foo"',
                    'non-empty-string',
                ],
            ],
            'combineTruthyStringAndNonEmptyString' => [
                'non-empty-string',
                [
                    'truthy-string',
                    'non-empty-string',
                ],
            ],
            'combineNonFalsyNonEmptyString' => [
                'non-empty-string',
                [
                    'non-falsy-string',
                    'non-empty-string',
                ],
            ],
            'combineNonEmptyNonFalsyString' => [
                'non-empty-string',
                [
                    'non-empty-string',
                    'non-falsy-string',
                ],
            ],
            'combineNonEmptyStringAndNumericString' => [
                'non-empty-string',
                [
                    'non-empty-string',
                    'numeric-string',
                ],
            ],
            'combineNumericStringAndNonEmptyString' => [
                'non-empty-string',
                [
                    'numeric-string',
                    'non-empty-string',
                ],
            ],
            'combineNumericAndNonEmptyLowercaseString' => [
                'non-empty-string',
                [
                    'numeric-string',
                    'non-empty-lowercase-string',
                ],
            ],
            'combineCallableAndNumericString' => [
                'non-empty-string',
                [
                    'callable-string',
                    'numeric-string',
                ],
            ],
            'combineNonEmptyLowercaseAndNonFalsyString' => [
                'non-empty-string',
                [
                    'non-falsy-string',
                    'non-empty-lowercase-string',
                ],
            ],
            'combineNonEmptyAndEmptyScalar' => [
                'scalar',
                [
                    'non-empty-scalar',
                    'empty-scalar',
                ],
            ],
            'combineNonEmptyScalarAndAFalsyScalar' => [
                'scalar',
                [
                    'non-empty-scalar',
                    '0',
                ],
            ],
            'combineAFalsyScalarAndNonEmptyScalar' => [
                'scalar',
                [
                    'false',
                    'non-empty-scalar',
                ],
            ],
            'combineEmptyScalarAndATruthyScalar' => [
                'scalar',
                [
                    '"yes"',
                    'empty-scalar',
                ],
            ],
            'combineEmptyScalarAndABool' => [
                'scalar',
                [
                    'empty-scalar',
                    'bool',
                ],
            ],
            'combineNonEmptyScalarAndATruthyScalar' => [
                'non-empty-scalar',
                [
                    'non-empty-scalar',
                    '"x"',
                    '5',
                ],
            ],
            'combineEmptyScalarAndAFalsyScalar' => [
                'empty-scalar',
                [
                    '0',
                    'empty-scalar',
                    '""',
                ],
            ],
            'combineScalarAndClassString' => [
                'scalar',
                [
                    'class-string',
                    'scalar',
                ],
            ],
            'combineScalarAndArrayKey' => [
                'scalar',
                [
                    'array-key',
                    'scalar',
                ],
            ],
            'combineScalarAndNumeric' => [
                'scalar',
                [
                    'numeric',
                    'scalar',
                ],
            ],
            'combineScalarAndKeyOf' => [
                'scalar',
                [
                    'key-of<array<string, int>>',
                    'scalar',
                ],
            ],
            'combineEmptyScalarAndClassString' => [
                'scalar',
                [
                    'class-string<Foo>',
                    'empty-scalar',
                ],
            ],
            'combineNonEmptyScalarAndInterfaceString' => [
                'non-empty-scalar',
                [
                    'interface-string',
                    'non-empty-scalar',
                ],
            ],
            'combineArrayKeyAndClassStrings' => [
                'array-key',
                [
                    'class-string<Foo>',
                    'enum-string',
                    'array-key',
                ],
            ],
            'combineArrayKeyAndKeyOf' => [
                'array-key',
                [
                    'key-of<array<string, int>>',
                    'array-key',
                ],
            ],
            'combineLiteralStringAndNonspecificLiteral' => [
                'literal-string',
                [
                    'literal-string',
                    '"foo"',
                ],
            ],
            'combineNonspecificLiteralAndLiteralString' => [
                'literal-string',
                [
                    '"foo"',
                    'literal-string',
                ],
            ],
            'combineLiteralIntAndNonspecificLiteral' => [
                'literal-int',
                [
                    'literal-int',
                    '5',
                ],
            ],
            'combineNonspecificLiteralAndLiteralInt' => [
                'literal-int',
                [
                    '5',
                    'literal-int',
                ],
            ],
            'combineNonspecificLiteralAndPositiveInt' => [
                'int',
                [
                    'positive-int',
                    'literal-int',
                ],
            ],
            'combinePositiveAndLiteralInt' => [
                'int',
                [
                    'literal-int',
                    'positive-int',
                ],
            ],
            'combineNonEmptyStringAndNonEmptyNonSpecificLiteralString' => [
                'non-empty-string',
                [
                    'non-empty-literal-string',
                    'non-empty-string',
                ],
            ],
            'combineNonEmptyNonSpecificLiteralStringAndNonEmptyString' => [
                'non-empty-string',
                [
                    'non-empty-string',
                    'non-empty-literal-string',
                ],
            ],
            'nonFalsyStringAndFalsyLiteral' => [
                'non-empty-string',
                [
                    'non-falsy-string',
                    '"0"',
                ],
            ],
            'unionOfClassStringAndClassStringWithIntersection' => [
                'class-string<IFoo>',
                [
                    'class-string<IFoo>',
                    'class-string<IFoo & IBar>',
                ],
            ],
            'unionNonEmptyLiteralStringAndLiteralString' => [
                'literal-string',
                [
                    'non-empty-literal-string',
                    'literal-string',
                ],
            ],
            'unionLiteralStringAndNonEmptyLiteralString' => [
                'literal-string',
                [
                    'literal-string',
                    'non-empty-literal-string',
                ],
            ],
            'combineNonFalsyLiteralStringWithNonFalsyLiteral' => [
                'literal-string&non-falsy-string',
                [
                    'literal-string&non-falsy-string',
                    "'abc'",
                ],
            ],
            'combineNonFalsyLiteralStringWithFalsyLiteral' => [
                'non-empty-literal-string',
                [
                    'literal-string&non-falsy-string',
                    "'0'",
                ],
            ],
            'combineNonFalsyLiteralStringWithEmptyLiteral' => [
                'literal-string',
                [
                    'literal-string&non-falsy-string',
                    "''",
                ],
            ],
            'combineNonFalsyLiteralStringWithNonEmptyLiteralString' => [
                'non-empty-literal-string',
                [
                    'literal-string&non-falsy-string',
                    'non-empty-literal-string',
                ],
            ],
            'combineNonFalsyLiteralStringWithLiteralString' => [
                'literal-string',
                [
                    'literal-string&non-falsy-string',
                    'literal-string',
                ],
            ],
            'combineNonFalsyLiteralStringWithNonFalsyString' => [
                'non-falsy-string',
                [
                    'literal-string&non-falsy-string',
                    'non-falsy-string',
                ],
            ],
            'combineNonFalsyLiteralStringWithNonFalsyLowercaseString' => [
                'non-falsy-string',
                [
                    'literal-string&non-falsy-string',
                    'lowercase-string&non-falsy-string',
                ],
            ],
            'combineNonFalsyLiteralStringWithNonEmptyString' => [
                'non-empty-string',
                [
                    'literal-string&non-falsy-string',
                    'non-empty-string',
                ],
            ],
            'combineNonFalsyLiteralStringWithNumericString' => [
                'non-empty-string',
                [
                    'literal-string&non-falsy-string',
                    'numeric-string',
                ],
            ],
            'combineNonFalsyLiteralStringWithLowercaseString' => [
                'string',
                [
                    'literal-string&non-falsy-string',
                    'lowercase-string',
                ],
            ],
            'combineNonFalsyLiteralStringWithString' => [
                'string',
                [
                    'string',
                    'literal-string&non-falsy-string',
                ],
            ],
            'classStringMapAndArrayReplaceTheMapTemplateByItsBound' => [
                'array<class-string<Foo>|int, Foo|int>',
                [
                    'class-string-map<T as Foo, T>',
                    'array<int, int>',
                ],
            ],
            'classStringMapAndArrayKeepTheIntersectionOfTheMapTemplate' => [
                'array<class-string<Foo>|int, Foo&Bar|int>',
                [
                    'class-string-map<T as Foo, T&Bar>',
                    'array<int, int>',
                ],
            ],
            'classStringMapWithoutBoundAndArrayKeepTheIntersectionOfTheMapTemplate' => [
                'array<class-string|int, Bar|int>',
                [
                    'class-string-map<T, T&Bar>',
                    'array<int, int>',
                ],
            ],
            'classStringMapWithItsTemplateLastInAnIntersectionAndArrayReplaceItByItsBound' => [
                'array<class-string<Foo>|int, Bar&Foo|int>',
                [
                    'class-string-map<T as Foo, Bar&T>',
                    'array<int, int>',
                ],
            ],
            'classStringMapWithoutBoundWithItsTemplateLastInAnIntersectionAndArray' => [
                'array<class-string|int, Bar|int>',
                [
                    'class-string-map<T, Bar&T>',
                    'array<int, int>',
                ],
            ],
            'classStringMapWithoutBoundWithItsTemplateInsideAnIntersectionAndArray' => [
                'array<class-string|int, Bar&Countable|int>',
                [
                    'class-string-map<T, Bar&T&Countable>',
                    'array<int, int>',
                ],
            ],
            'classStringMapWithoutBoundWithItsTemplateIntersectedWithAShapeAndArray' => [
                'array<class-string|int, int|object{a:int}>',
                [
                    'class-string-map<T, object{a: int}&T>',
                    'array<int, int>',
                ],
            ],
            'classStringMapWithoutBoundWithItsTemplateIntersectedWithACallableObjectAndArray' => [
                'array<class-string|int, callable-object|int>',
                [
                    'class-string-map<T, callable-object&T>',
                    'array<int, int>',
                ],
            ],
            'classStringMapWithItsTemplateInsideATypeItIsIntersectedWithAndArray' => [
                'array<class-string<Foo>|int, Foo&Traversable<int, Foo>|int>',
                [
                    'class-string-map<T as Foo, T&Traversable<int, T>>',
                    'array<int, int>',
                ],
            ],
            'classStringMapWithoutBoundWithItsTemplateInsideATypeItIsIntersectedWithAndArray' => [
                'array<class-string|int, Traversable<int, object>|int>',
                [
                    'class-string-map<T, T&Traversable<int, T>>',
                    'array<int, int>',
                ],
            ],
            'classStringMapsWithDifferentBoundsReplaceEachTemplateByItsBound' => [
                'array<class-string<Bar>|class-string<Foo>, Bar|Foo>',
                [
                    'class-string-map<T as Foo, T>',
                    'class-string-map<T as Bar, T>',
                ],
            ],
            'classStringMapsWithDifferentTemplateNamesReplaceEachTemplateByItsBound' => [
                'array<class-string<Foo>, Foo>',
                [
                    'class-string-map<T as Foo, T>',
                    'class-string-map<U as Foo, U>',
                ],
            ],
            'classStringMapWithoutBoundAndArrayReplaceTheMapTemplateByObject' => [
                'array<class-string|int, int|list<object>>',
                [
                    'class-string-map<T, list<T>>',
                    'array<int, int>',
                ],
            ],
            'classStringMapAndKeyedArrayReplaceTheMapTemplateByItsBound' => [
                'array<\'a\'|class-string<Foo>, Foo|int>',
                [
                    'class-string-map<T as Foo, T>',
                    'array{a: int}',
                ],
            ],
            'classStringMapAndListReplaceTheMapTemplateByItsBound' => [
                'array<class-string<Foo>|int<0, max>, Foo|int>',
                [
                    'class-string-map<T as Foo, T>',
                    'list<int>',
                ],
            ],
            'classStringMapsWithTheSameBoundStayAClassStringMap' => [
                'class-string-map<T as Foo, (T:class-string-map as Foo)|(list<T:class-string-map as Foo>)>',
                [
                    'class-string-map<T as Foo, T>',
                    'class-string-map<T as Foo, list<T>>',
                ],
            ],
            'classStringMapAndEmptyArrayStayAClassStringMap' => [
                'class-string-map<T as Foo, T:class-string-map as Foo>',
                [
                    'class-string-map<T as Foo, T>',
                    'array<never, never>',
                ],
            ],
            'classStringMapAndCallableArrayAreNotACallableArray' => [
                'array<0|1|class-string<Foo>, class-string|non-empty-string|object>',
                [
                    'class-string-map<T as Foo, T>',
                    'callable-array',
                ],
            ],
        ];
    }

    private static function getAtomic(string $string): Atomic
    {
        return Type::parseString($string)->getSingleAtomic();
    }
}
