<?php

declare(strict_types=1);

namespace Psalm\Tests\Type;

use Psalm\Internal\Type\DerivedTypeCache;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Tests\TestCase;
use Psalm\Type;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;

use function serialize;

final class DerivedTypeCacheTest extends TestCase
{
    public function testShapeKeepsWhatItDerives(): void
    {
        $shape = TKeyedArray::make(['a' => Type::getInt(), 'b' => Type::getString()]);
        $this->assertInstanceOf(TKeyedArray::class, $shape);

        $value_type = $shape->getGenericValueType();
        $this->assertSame($value_type, $shape->getGenericValueType());
        $this->assertSame($shape->getGenericValueType(true), $shape->getGenericValueType(true));
        $this->assertNotSame($value_type, $shape->getGenericValueType(true));

        $array_type = $shape->getGenericArrayType();
        $this->assertSame($array_type, $shape->getGenericArrayType());

        DerivedTypeCache::clear();
        $this->assertNotSame($value_type, $shape->getGenericValueType());
        $this->assertNotSame($array_type, $shape->getGenericArrayType());
    }

    public function testShapeHoldingATypeVariableDoesNotKeepWhatItDerives(): void
    {
        $box = new TGenericObject('Box', [new Union([new TTypeVariable('`_0')])]);
        $shape = TKeyedArray::make(['a' => Type::getInt(), 'b' => new Union([$box])]);
        $this->assertInstanceOf(TKeyedArray::class, $shape);

        $this->assertNotSame($shape->getGenericValueType(), $shape->getGenericValueType());
        $this->assertNotSame($shape->getGenericArrayType(), $shape->getGenericArrayType());
    }

    public function testShapeVariantsDeriveTheirOwnTypes(): void
    {
        $shape = TKeyedArray::make(['a' => Type::getInt(), 'b' => Type::getInt(true)], null, [
            Type::getString(),
            Type::getInt(),
        ]);
        $this->assertInstanceOf(TKeyedArray::class, $shape);

        $this->assertSame('int', $shape->getGenericValueType()->getId());
        $this->assertFalse($shape->getGenericValueType()->possibly_undefined);
        $this->assertTrue($shape->getGenericValueType(true)->possibly_undefined);
        $this->assertSame('non-empty-array<string, int>', $shape->getGenericArrayType()->getId());

        $other_values = $shape->setProperties(['a' => Type::getString(), 'b' => Type::getInt(true)]);
        $this->assertInstanceOf(TKeyedArray::class, $other_values);
        $this->assertSame('int|string', $other_values->getGenericValueType()->getId());
        $this->assertSame('non-empty-array<string, int|string>', $other_values->getGenericArrayType()->getId());

        $sealed = $shape->makeSealed();
        $this->assertSame("non-empty-array<'a'|'b', int>", $sealed->getGenericArrayType()->getId());

        $from_type_variable = $shape->setFromTypeVariable(true);
        $this->assertFalse($shape->getGenericArrayType()->from_type_variable);
        $this->assertTrue($from_type_variable->getGenericArrayType()->from_type_variable);
        $this->assertTrue($from_type_variable->getGenericArrayType()->type_params[0]->getSingleAtomic()->from_type_variable);
    }

    public function testListVariableIsKeptInTheKeyOfTheGenericArray(): void
    {
        $list = TKeyedArray::make([Type::getInt()], null, [Type::getListKey(), Type::getInt()], true);
        $this->assertInstanceOf(TKeyedArray::class, $list);

        $this->assertSame('non-empty-array<int<0, max>, int>', $list->getGenericArrayType()->getId());

        $with_list_variable = $list->getGenericArrayType('$list')->type_params[0]->getSingleAtomic();
        $this->assertInstanceOf(TIntRange::class, $with_list_variable);
        $this->assertSame('$list', $with_list_variable->dependent_list_key);

        $without_list_variable = $list->getGenericArrayType()->type_params[0]->getSingleAtomic();
        $this->assertInstanceOf(TIntRange::class, $without_list_variable);
        $this->assertNull($without_list_variable->dependent_list_key);
    }

    public function testGenericObjectVariantsHaveTheirOwnKey(): void
    {
        $box = new TGenericObject('Box', [Type::getInt()]);

        $this->assertSame('Box<int>', $box->getKey());

        $this->assertSame('Box<string>', $box->setTypeParams([Type::getString()])->getKey());
        $this->assertSame('Box<*>', $box->setProjections([TypeArgumentProjection::Star])->getKey());

        $intersection = $box->setIntersectionTypes(['Countable' => new TNamedObject('Countable')]);
        $this->assertSame('Box<int>&Countable', $intersection->getKey());
        $this->assertSame('Box<int>', $intersection->getKey(false));
    }

    public function testDerivedTypesAreNeitherSerializedNorCompared(): void
    {
        $shape = TKeyedArray::make(['a' => Type::getInt()]);
        $this->assertInstanceOf(TKeyedArray::class, $shape);
        $box = new TGenericObject('Box', [Type::getInt()]);
        $serialized_shape = serialize($shape);
        $serialized_box = serialize($box);

        $value_type = $shape->getGenericValueType();
        $array_type = $shape->getGenericArrayType();
        $key = $box->getKey();

        $this->assertSame($serialized_shape, serialize($shape));
        $this->assertSame($serialized_box, serialize($box));
        $this->assertEquals(TKeyedArray::make(['a' => Type::getInt()]), $shape);
        $this->assertEquals(new TGenericObject('Box', [Type::getInt()]), $box);
        $this->assertSame('int', $value_type->getId());
        $this->assertSame("non-empty-array<'a', int>", $array_type->getId());
        $this->assertSame('Box<int>', $key);
    }
}
