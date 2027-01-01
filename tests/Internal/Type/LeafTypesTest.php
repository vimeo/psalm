<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Type;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\Type\LeafTypes;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TypeVariableBounds;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Tests\TestCase;
use Psalm\Type;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;

final class LeafTypesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     * @psalm-pure
     */
    public static function providerTypes(): iterable
    {
        yield 'scalars' => ['int|string|float|bool|null', true];
        yield 'literals' => ["1|'a'|1.5|true|false", true];
        yield 'refined scalars' => ['non-empty-string|non-falsy-string|int<0, max>|array-key|numeric|scalar', true];
        yield 'void' => ['void', true];
        yield 'never' => ['never', true];
        yield 'mixed' => ['mixed', true];
        yield 'refined strings' => ['lowercase-string|non-empty-lowercase-string|numeric-string', true];
        yield 'non-falsy lowercase string' => ['lowercase-string&non-falsy-string', true];
        yield 'unspecified literals' => ['literal-string|literal-int', true];
        yield 'non-empty mixed' => ['non-empty-mixed', true];
        yield 'object' => ['object|resource', true];
        yield 'named object' => ['Foo|null', true];
        yield 'intersection' => ['Foo&Bar', false];
        yield 'generic object' => ['Foo<int>', false];
        yield 'shape' => ['array{never}', false];
        yield 'list' => ['list<int>', false];
        yield 'class string' => ['class-string', false];
        yield 'closure' => ['Closure(): int', false];
        yield 'one non-leaf' => ['int|array<int, int>', false];
    }

    #[DataProvider('providerTypes')]
    public function testIsLeafUnion(string $type, bool $is_leaf): void
    {
        $this->assertSame($is_leaf, LeafTypes::isLeafUnion(Type::parseString($type)));
    }

    public function testSubclassOfALeafIsNotALeaf(): void
    {
        $this->assertFalse(LeafTypes::isLeafUnion(new Union([new TEnumCase('Foo', 'A')])));
    }

    public function testResolvingTypeVariablesKeepsALeafUnion(): void
    {
        $type = Type::parseString('Foo|int|null');

        $this->assertSame($type, TypeVariableTracker::resolveTypeVariables($type, null));
    }

    public function testResolvingTypeVariablesStillEmptiesANestedNeverBoundList(): void
    {
        $variable = new TTypeVariable('_0', new TypeVariableBounds([new TemplateBound(Type::getNever())]));
        $list = new Union([TKeyedArray::make([new Union([$variable])], is_list: true)]);
        $type = new Union([new TGenericObject('Foo', [$list]), new TInt()]);

        $this->assertSame(
            'Foo<array<never, never>>|int',
            TypeVariableTracker::resolveTypeVariables($type, null)->getId(),
        );
    }
}
