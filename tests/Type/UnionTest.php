<?php

declare(strict_types=1);

namespace Psalm\Tests\Type;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Tests\TestCase;
use Psalm\Type;
use Psalm\Type\Atomic\TAnonymousClassInstance;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

use function get_object_vars;
use function hash;
use function serialize;
use function str_repeat;

final class UnionTest extends TestCase
{

    public function testWillDetectSingleLiteralFloat(): void
    {
        $literalFloat = new TLiteralFloat(1.0);
        $union = new Union([$literalFloat]);

        self::assertTrue($union->isSingleFloatLiteral());
        self::assertTrue($union->hasLiteralFloat());
        self::assertSame($literalFloat, $union->getSingleFloatLiteral());
    }

    public function testWillThrowInvalidArgumentExceptionWhenSingleFloatLiteralIsRequestedButNoneExists(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $union = new Union([new TFloat()]);
        $union->getSingleFloatLiteral();
    }

    public function testPredicatesReadTheBoundOfATemplateBoundByAnotherTemplate(): void
    {
        $nest = static fn(Union $bound): Union => new Union([
            new TTemplateParam('U', new Union([new TTemplateParam('T', $bound, 'fn-f')]), 'fn-f'),
        ]);

        self::assertTrue($nest(Type::getInt())->isInt(true));
        self::assertTrue($nest(Type::getString())->isString(true));
        self::assertTrue($nest(Type::getNonEmptyString())->isNonEmptyString(true));
        self::assertTrue($nest(Type::getMixed())->isMixed(true));

        self::assertFalse($nest(Type::getInt())->isInt());
        self::assertFalse($nest(Type::getString())->isString());
        self::assertFalse($nest(Type::getNonEmptyString())->isNonEmptyString());
        self::assertFalse($nest(Type::getMixed())->isMixed());
        self::assertFalse($nest(Type::getString())->isNonEmptyString(true));
    }

    public function testClassStringIsANonEmptyString(): void
    {
        self::assertTrue(Type::parseString('class-string|non-empty-string')->isNonEmptyString());
        self::assertFalse(Type::parseString('class-string|string')->isNonEmptyString());
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, int, string|null}>
     */
    public static function nativeDeclarations(): iterable
    {
        yield 'single type' => ['int', 7_00_00, 'int'];
        yield 'nullable before PHP 7.1' => ['int|null', 7_00_00, null];
        yield 'nullable' => ['int|null', 7_01_00, '?int'];
        yield 'nullable as of PHP 8' => ['int|null', 8_00_00, 'int|null'];
        yield 'union before PHP 8' => ['int|string', 7_04_00, null];
        yield 'falsable before PHP 8' => ['int|false', 7_04_00, null];
        yield 'falsable' => ['int|false', 8_00_00, 'int|false'];
        yield 'falsable and nullable' => ['null|false|int', 8_00_00, 'int|false|null'];
    }

    #[DataProvider('nativeDeclarations')]
    public function testNativeDeclaration(string $type, int $php_version_id, ?string $declaration): void
    {
        $union = Type::parseString($type);

        self::assertSame($declaration, $union->toPhpString(null, [], null, $php_version_id));
        self::assertSame($declaration !== null, $union->canBeFullyExpressedInPhp($php_version_id));
    }

    public function testTemplateTypesOfABuilder(): void
    {
        $template = new TTemplateParam('T', Type::getMixed(), 'fn-f');

        self::assertSame([], Type::getInt()->getBuilder()->getTemplateTypes());
        self::assertSame([$template], (new Union([$template]))->getBuilder()->getTemplateTypes());
    }

    public function testStaticObjectIsNotEqualToItsClass(): void
    {
        self::assertEquality(
            false,
            new Union([new TNamedObject('Foo')]),
            new Union([new TNamedObject('Foo', true)]),
        );
        self::assertEquality(
            false,
            new Union([new TNamedObject('Foo', true)]),
            new Union([new TNamedObject('Foo')]),
        );
        self::assertEquality(
            true,
            new Union([new TNamedObject('Foo', true)]),
            new Union([new TNamedObject('Foo', true)]),
        );
        self::assertEquality(
            true,
            new Union([new TNamedObject('Foo')]),
            new Union([new TNamedObject('Foo')]),
        );
    }

    public function testNamedObjectIsNotEqualToAnotherKindOfObjectWithTheSameName(): void
    {
        self::assertEquality(
            false,
            new Union([new TNamedObject('Foo')]),
            new Union([new TAnonymousClassInstance('Foo')]),
        );
    }

    public function testStaticGenericObjectIsNotEqualToItsClass(): void
    {
        self::assertEquality(
            false,
            new Union([new TGenericObject('Foo', [Type::getInt()])]),
            new Union([new TGenericObject('Foo', [Type::getInt()], false, true)]),
        );
        self::assertEquality(
            true,
            new Union([new TGenericObject('Foo', [Type::getInt()], false, true)]),
            new Union([new TGenericObject('Foo', [Type::getInt()], false, true)]),
        );
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string}>
     */
    public static function differentIntersections(): iterable
    {
        yield 'iterable and its intersection' => ['iterable&Countable', 'iterable'];
        yield 'object shape and its intersection' => ['object{a: int}&Countable', 'object{a: int}'];
        yield 'iterables with other intersected types' => [
            'iterable<int, string>&Countable',
            'iterable<int, string>&Traversable',
        ];
        yield 'named object and its intersection' => ['Foo&Countable', 'Foo'];
        yield 'generic object and its intersection' => ['Foo<int>&Countable', 'Foo<int>'];
        yield 'intersected iterables with other type parameters' => [
            'Foo&iterable<mixed, int>',
            'Foo&iterable<mixed, string>',
        ];
        yield 'intersected types in another order' => ['Foo&Bar&Countable', 'Foo&Countable&Bar'];
        yield 'other named objects' => ['Foo', 'Bar'];
        yield 'other generic objects' => ['Foo<int>', 'Bar<int>'];
    }

    #[DataProvider('differentIntersections')]
    public function testIntersectionsWithOtherTypesAreNotEqual(string $a, string $b): void
    {
        self::assertEquality(false, Type::parseString($a), Type::parseString($b));
        self::assertEquality(false, Type::parseString($b), Type::parseString($a));
        self::assertFalse(Type::parseString($a)->getSingleAtomic()->equals(Type::parseString($b)->getSingleAtomic(), true));
        self::assertFalse(Type::parseString($b)->getSingleAtomic()->equals(Type::parseString($a)->getSingleAtomic(), true));
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string}>
     */
    public static function intersections(): iterable
    {
        yield 'iterable' => ['iterable&Countable'];
        yield 'object shape' => ['object{a: int}&Countable'];
        yield 'named object' => ['Foo&Bar&Countable'];
        yield 'generic object' => ['Foo<int>&Countable'];
        yield 'intersected iterable' => ['Foo&iterable<mixed, int>'];
    }

    #[DataProvider('intersections')]
    public function testIntersectionIsEqualToTheSameIntersection(string $type): void
    {
        self::assertEquality(true, Type::parseString($type), Type::parseString($type));
        self::assertTrue(Type::parseString($type)->getSingleAtomic()->equals(
            Type::parseString($type)->getSingleAtomic(),
            true,
        ));
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string}>
     */
    public static function callablesDifferingByALongLiteral(): iterable
    {
        $long = str_repeat('a', 80);

        yield 'return type of a closure' => ["Closure(): '{$long}1'", "Closure(): '{$long}2'"];
        yield 'return type of a callable' => ["callable(): '{$long}1'", "callable(): '{$long}2'"];
        yield 'return type of a callable-object' => ["callable-object(): '{$long}1'", "callable-object(): '{$long}2'"];
        yield 'parameter' => ["Closure('{$long}1'): void", "Closure('{$long}2'): void"];
        yield 'bound of a template' => ["Closure<T of '{$long}1'>(T): T", "Closure<T of '{$long}2'>(T): T"];
        yield 'literal with a control character' => ["Closure(): \"{$long}\\n1\"", "Closure(): \"{$long}\\n2\""];
        yield 'element of a list' => ["Closure(): list<'{$long}1'>", "Closure(): list<'{$long}2'>"];
        yield 'callable-object intersected with a class' => [
            "Countable&(callable-object(): '{$long}1')",
            "Countable&(callable-object(): '{$long}2')",
        ];
    }

    #[DataProvider('callablesDifferingByALongLiteral')]
    public function testCallablesDifferingByALongLiteralAreKeptApart(string $a, string $b): void
    {
        $this->assertSame(Type::parseString($a)->getId(), Type::parseString($b)->getId());
        self::assertEquality(false, Type::parseString($a), Type::parseString($b));
        self::assertEquality(false, Type::parseString($b), Type::parseString($a));
        $this->assertCount(2, Type::parseString('(' . $a . ')|(' . $b . ')')->getAtomicTypes());
    }

    public function testCallableObjectsDifferingByALongLiteralAreKeptApartInIntersections(): void
    {
        $long = str_repeat('a', 80);
        $first = Type::parseString("callable-object(): '{$long}1'")->getSingleAtomic();
        $second = Type::parseString("callable-object(): '{$long}2'")->getSingleAtomic();

        $this->assertInstanceOf(TCallableObject::class, $first);
        $this->assertInstanceOf(TCallableObject::class, $second);

        $template = new TTemplateParam('T', Type::getMixed(), 'fn-f');
        $callable_object = new TCallableObject();

        foreach ([$template, $callable_object] as $type) {
            $this->assertCount(2, (new Union([
                $type->setIntersectionTypes([$first->getKey() => $first]),
                $type->setIntersectionTypes([$second->getKey() => $second]),
            ]))->getAtomicTypes());
        }
    }

    public function testCallableWithALongLiteralIsKeptApartFromOneWithTheHashOfTheLiteral(): void
    {
        $long = str_repeat('a', 80) . '1';
        $hash = hash('xxh128', $long);

        $this->assertCount(2, Type::parseString("(callable(): '{$long}')|(callable(): '{$hash}')")->getAtomicTypes());
    }

    public function testCallablesWithTheSameLongLiteralsInAnotherOrderAreEqual(): void
    {
        $long = str_repeat('a', 80);
        $a = "Closure(): ('{$long}1'|'{$long}2'|int)";
        $b = "Closure(): (int|'{$long}2'|'{$long}1')";

        self::assertEquality(true, Type::parseString($a), Type::parseString($b));
        $this->assertCount(1, Type::parseString('(' . $a . ')|(' . $b . ')')->getAtomicTypes());
    }

    public function testTemplateParamIsNotEqualToItsIntersection(): void
    {
        $template = new TTemplateParam('T', Type::getMixed(), 'fn-f');
        $intersection = new TTemplateParam('T', Type::getMixed(), 'fn-f', ['Countable' => new TNamedObject('Countable')]);

        self::assertFalse($template->equals($intersection, true));
        self::assertFalse($intersection->equals($template, true));
        self::assertTrue($intersection->equals(
            new TTemplateParam('T', Type::getMixed(), 'fn-f', ['Countable' => new TNamedObject('Countable')]),
            true,
        ));
        self::assertEquality(false, new Union([$template]), new Union([$intersection]));
    }

    public function testCallableObjectIsNotEqualToItsIntersection(): void
    {
        $callable_object = new TCallableObject();
        $intersection = $callable_object->addIntersectionType(new TNamedObject('Countable'));

        self::assertFalse($callable_object->equals($intersection, true));
        self::assertFalse($intersection->equals($callable_object, true));
        self::assertTrue($intersection->equals(
            (new TCallableObject())->addIntersectionType(new TNamedObject('Countable')),
            true,
        ));
        self::assertEquality(false, new Union([$callable_object]), new Union([$intersection]));
    }

    public function testCasesOfAnEnumAreNotEqual(): void
    {
        self::assertFalse((new TEnumCase('E', 'A'))->equals(new TEnumCase('E', 'B'), true));
        self::assertTrue((new TEnumCase('E', 'A'))->equals(new TEnumCase('E', 'A'), true));
    }

    public function testListIsNotEqualToAnArrayWithTheSameEntries(): void
    {
        $array = TKeyedArray::make(
            [Type::getString()->setPossiblyUndefined(true)],
            null,
            [Type::getListKey(), Type::getString()],
        );

        self::assertEquality(false, Type::getList(Type::getString()), new Union([$array]));
        self::assertEquality(true, Type::getList(Type::getString()), Type::getList(Type::getString()));
    }

    public function testListIdDoesNotDependOnTheDataFlowOfItsFirstElement(): void
    {
        $node = DataFlowNode::getForPropertyFetch('Foo::$bar');
        $list = self::makeList(Type::getString()->setParentNodes([$node->id => $node]), Type::getString());

        self::assertSame('list<string>', $list->getId());
        self::assertEquality(true, $list, Type::getList(Type::getString()));
    }

    public function testListIdDoesNotDependOnWhetherItsFirstElementComesFromADocblock(): void
    {
        $list = self::makeList(Type::getString()->setFromDocblock(), Type::getString());

        self::assertSame('list<string>', $list->getId());
        self::assertEquality(false, $list, Type::getList(Type::getString()));
    }

    public function testListWhoseFirstElementHasAnotherTypeIsNotGeneric(): void
    {
        $list = self::makeList(Type::getInt(), Type::getString());

        self::assertSame('list{0?: int, ...<string>}', $list->getId());
        self::assertEquality(false, $list, Type::getList(Type::getString()));
    }

    public function testDocblockListOfMixedHoldsADocblockMixedNotSetByALoop(): void
    {
        foreach ([Type::getList(null, true), Type::getNonEmptyList(null, true)] as $list) {
            $array = $list->getSingleAtomic();
            self::assertInstanceOf(TKeyedArray::class, $array);
            self::assertNotNull($array->fallback_params);
            $mixed = $array->fallback_params[1]->getSingleAtomic();
            self::assertInstanceOf(TMixed::class, $mixed);
            self::assertFalse($mixed->from_loop_isset);
            self::assertTrue($mixed->from_docblock);
        }
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string}>
     */
    public static function publicFlags(): iterable
    {
        foreach ((new ReflectionClass(Union::class))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            yield $property->getName() => [$property->getName()];
        }
    }

    #[DataProvider('publicFlags')]
    public function testBuilderAndFreezeKeepEveryFlag(string $flag): void
    {
        $union = new Union([new TInt()]);
        $node = DataFlowNode::getForPropertyFetch('Foo::$bar');
        $type = (new ReflectionProperty(Union::class, $flag))->getType();
        $value = match ($type instanceof ReflectionNamedType ? $type->getName() : null) {
            'bool' => !$union->{$flag},
            'array' => [$node->id => $node],
            'int' => 5,
            default => 'Foo',
        };
        /** @psalm-suppress ArgumentTypeCoercion The flag is only known at runtime */
        $union = $union->setProperties([$flag => $value]);

        $builder = $union->getBuilder();
        $frozen = $builder->freeze();

        // the caches of the type are not carried over
        $expected = match ($flag) {
            'checked' => false,
            'expanded_generation' => 0,
            default => $value,
        };
        self::assertSame($expected, $builder->{$flag});
        self::assertSame($expected, $frozen->{$flag});
    }

    public function testConstructorMakesAnUncheckedUnion(): void
    {
        $union = new Union([new TInt()], ['checked' => true, 'from_property' => true]);

        self::assertFalse($union->checked);
        self::assertTrue($union->from_property);
    }

    public function testUnionMadeOfThePropertiesOfAnExpandedOneIsNotExpanded(): void
    {
        $expanded = new Union([new TInt()]);
        $expanded->expanded_generation = 1;

        /** @psalm-suppress InvalidArgument Plugins do it */
        $union = new Union([new TNamedObject('self')], get_object_vars($expanded));

        self::assertSame(0, $union->expanded_generation);
    }

    public function testSerializedUnionIsNotExpanded(): void
    {
        $union = new Union([new TInt()]);
        $serialized = serialize($union);
        $union->expanded_generation = 1;

        self::assertSame($serialized, serialize($union));
    }

    public function testConstructorIsFromDocblockWhenOneTypeIs(): void
    {
        self::assertTrue((new Union([new TInt(true), new TNever()]))->from_docblock);
        self::assertTrue((new Union([new TNever(), new TInt(true)]))->from_docblock);
        self::assertTrue((new Union([new TInt()], ['from_docblock' => true]))->from_docblock);
        self::assertFalse((new Union([new TInt(), new TNever()]))->from_docblock);
    }

    public function testBuilderAndFreezeDeriveTheFlagsOfTheTypes(): void
    {
        self::assertTrue((new Union([new TNever()]))->getBuilder()->freeze()->explicit_never);
        self::assertTrue((new Union([new TInt(true)]))->getBuilder()->freeze()->from_docblock);
        self::assertTrue(Type::getInt()->getBuilder()->setTypes([new TInt(true)])->freeze()->from_docblock);

        $builder = Type::getInt()->getBuilder();
        $builder->from_docblock = true;
        self::assertTrue($builder->freeze()->from_docblock);
        self::assertFalse(Type::getInt()->getBuilder()->freeze()->from_docblock);
        self::assertFalse(Type::getInt()->getBuilder()->freeze()->explicit_never);
    }

    public function testBuilderAndFreezeKeepTheTypesAndTheLiteralsOfTheUnion(): void
    {
        $union = new Union([
            Type::getAtomicStringFromLiteral('a'),
            new TLiteralInt(1),
            new TLiteralFloat(1.5),
            new TClassString('Foo', new TNamedObject('Foo')),
            new TNull(),
        ]);

        foreach ([$union->getBuilder(), $union->getBuilder()->freeze()] as $copy) {
            self::assertSame($union->getAtomicTypes(), $copy->getAtomicTypes());
            self::assertSame($union->getLiteralStrings(), $copy->getLiteralStrings());
            self::assertSame($union->getLiteralInts(), $copy->getLiteralInts());
            self::assertSame($union->getLiteralFloats(), $copy->getLiteralFloats());
            self::assertSame($union->getId(), $copy->getId());
        }
    }

    /**
     * Union::equals() compares cached ids when both sides have them, so its result must not change once they are.
     */
    private static function assertEquality(bool $expected, Union $a, Union $b): void
    {
        self::assertSame($expected, $a->equals($b));

        $ids_match = $a->getId(false) === $b->getId(false) && $a->getId() === $b->getId();
        if ($expected) {
            self::assertTrue($ids_match);
        }

        self::assertSame($expected, $a->equals($b));
    }

    /**
     * @psalm-pure
     */
    private static function makeList(Union $first, Union $rest): Union
    {
        return new Union([TKeyedArray::make(
            [$first->setPossiblyUndefined(true)],
            null,
            [Type::getListKey(), $rest],
            true,
        )]);
    }
}
