<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TEmptyMixed;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

final class TypeIntersectionTest extends TestCase
{
    public function testArrayIntersectionPreservesGenericElements(): void
    {
        $value = new Union([new TTemplateParam('T', Type::getMixed(), 'test')]);
        $generic_array = new Union([new TArray([Type::getArrayKey(), $value])]);
        $non_empty_array = new Union([new TNonEmptyArray([Type::getInt(), Type::getMixed()], count: 3)]);

        foreach ([[$generic_array, $non_empty_array], [$non_empty_array, $generic_array]] as [$left, $right]) {
            $intersection = Type::intersectUnionTypes($left, $right, $this->project_analyzer->getCodebase());
            $this->assertInstanceOf(Union::class, $intersection);
            $array = $intersection->getSingleAtomic();
            $this->assertInstanceOf(TNonEmptyArray::class, $array);
            $this->assertSame(3, $array->count);
            $this->assertSame('int', $array->type_params[0]->getId());
            $this->assertSame($value->getId(), $array->type_params[1]->getId());
        }
    }

    public function testIterablesIntersectIntoOneIterable(): void
    {
        $codebase = $this->project_analyzer->getCodebase();

        foreach ([
            ['iterable<string, int>', 'iterable[pure]<mixed, mixed>'],
            ['iterable[pure]<mixed, mixed>', 'iterable<string, int>'],
        ] as [$left, $right]) {
            $intersection = Type::intersectUnionTypes(Type::parseString($left), Type::parseString($right), $codebase);
            $this->assertInstanceOf(Union::class, $intersection);
            $this->assertSame('iterable[pure]<string, int>', $intersection->getId());
        }

        $intersection = Type::intersectUnionTypes(
            Type::parseString('iterable<string, int>&Countable'),
            Type::parseString('iterable<array-key, int>'),
            $codebase,
        );
        $this->assertInstanceOf(Union::class, $intersection);
        $this->assertSame('iterable<string, int>&Countable', $intersection->getId());
    }

    public function testLiteralsIntersectTheSameLiteralAndTheOtherTypes(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $mask = 'int-mask<1, 2, 4, 8, 16, 32, 64, 128, 256>';

        foreach ([
            [$mask, $mask, true, Type::parseString($mask)->getId()],
            [$mask, 'int<500, max>|float', false, '500|501|502|503|504|505|506|507|508|509|510|511'],
            ['1|2|3', '1|2|3|4', true, '1|2|3'],
            ['0|1|2|3|4|5|6|7|8|9', '1|2|3|positive-int', true, '1|2|3|4|5|6|7|8|9'],
            ['0|1|2|3|4|5|6|7|8|9', 'int<2, 4>', true, '2|3|4'],
            ['1|2|3', '1.0|2.0', true, null],
            ['1|2.0', '1.0|2.0', true, 'float(2)'],
            ['1.0|2|float', '1|2|3|4', true, '1|2|3|4'],
            ['1.0|2|float', '1|2|3|4', false, '2'],
            ['1.0|2|float', '1.0|2.0', false, 'float(1)|float(2)'],
            ["'1.0'|1.0|1", 'numeric', true, "'1.0'|1|float(1)"],
            ["'a'|'b'", "'b'|string", true, "'a'|'b'"],
            ["'a'|1|2.0", "'a'|'b'|1|2", true, "'a'|1"],
        ] as [$left, $right, $allow_float_int_equality, $expected]) {
            $intersection = Type::intersectUnionTypes(
                Type::parseString($left),
                Type::parseString($right),
                $codebase,
                false,
                $allow_float_int_equality,
            );
            $this->assertSame($expected, $intersection?->getId(), "$left & $right");
        }
    }

    public function testMixedTypesIntersectIntoTheNarrowestOne(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $mixed = Type::getMixed();
        $non_empty = Type::parseString('non-empty-mixed');
        $empty = new Union([new TEmptyMixed()]);

        foreach ([
            [$mixed, Type::getMixed(), 'mixed'],
            [$mixed, $non_empty, 'non-empty-mixed'],
            [$mixed, $empty, 'empty-mixed'],
            [$non_empty, Type::parseString('non-empty-mixed'), 'non-empty-mixed'],
            [$non_empty, $empty, null],
            [Type::parseString('list<mixed>'), Type::parseString('list<non-empty-mixed>'), 'list<non-empty-mixed>'],
            [
                Type::parseString('array{a: mixed}'),
                Type::parseString('array{a: non-empty-mixed}'),
                'array{a: non-empty-mixed}',
            ],
        ] as [$left, $right, $expected]) {
            foreach ([[$left, $right], [$right, $left]] as [$type_1, $type_2]) {
                $intersection = Type::intersectUnionTypes($type_1, $type_2, $codebase);
                $this->assertSame(
                    $expected,
                    $intersection?->getId(),
                    $type_1->getId() . ' & ' . $type_2->getId(),
                );
            }
        }
    }

    public function testLiteralIntersectionKeepsTheFlagsBothTypesHave(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $docblock = Type::parseString("1|3|'a'|'c'")->setProperties([
            'from_docblock' => true,
            'possibly_undefined' => true,
        ]);

        $intersection = Type::intersectUnionTypes(
            $docblock,
            Type::parseString("3|4|'a'|'b'|non-empty-string")->setProperties(['possibly_undefined' => true]),
            $codebase,
        );
        $this->assertInstanceOf(Union::class, $intersection);
        $this->assertSame("'a'|'c'|3", $intersection->getId());
        $this->assertTrue($intersection->possibly_undefined);
        $this->assertFalse($intersection->from_docblock);

        $intersection = Type::intersectUnionTypes($docblock, Type::parseString("1|'c'|int"), $codebase);
        $this->assertInstanceOf(Union::class, $intersection);
        $this->assertSame("'c'|1|3", $intersection->getId());
        $this->assertFalse($intersection->possibly_undefined);
    }

    public function testLiteralStringAndRefinedStringIntersectIntoTheLiteralString(): void
    {
        $codebase = $this->project_analyzer->getCodebase();

        foreach ([
            ['literal-string', 'lowercase-string', 'literal-string'],
            ['literal-string', 'non-empty-lowercase-string', 'non-empty-literal-string'],
            ['literal-string', 'lowercase-string&non-falsy-string', 'literal-string&non-falsy-string'],
            ['non-empty-literal-string', 'non-falsy-string&numeric-string', 'literal-string&non-falsy-string'],
            ['literal-string', 'numeric-string', 'non-empty-literal-string'],
            ['non-empty-literal-string', 'lowercase-string', 'non-empty-literal-string'],
            ['non-empty-literal-string', 'lowercase-string&numeric-string', 'non-empty-literal-string'],
        ] as [$literal, $refined, $expected]) {
            foreach ([[$literal, $refined], [$refined, $literal]] as [$left, $right]) {
                $intersection = Type::intersectUnionTypes(Type::parseString($left), Type::parseString($right), $codebase);
                $this->assertSame($expected, $intersection?->getId(), "$left & $right");
            }
        }
    }

    public function testStringsWithoutATypeForBothIntersectIntoOneOfThem(): void
    {
        $codebase = $this->project_analyzer->getCodebase();

        foreach ([
            ['callable-string', 'lowercase-string', 'callable-string'],
            ['callable-string', 'literal-string', 'callable-string'],
            ['class-string', 'lowercase-string', 'class-string'],
            ['class-string', 'literal-string', 'class-string'],
            ['trait-string', 'literal-string', 'trait-string'],
            ['class-string', 'numeric-string', null],
            ['decimal-int-string', 'non-falsy-string', 'decimal-int-string'],
            ['decimal-int-string', 'literal-string', 'decimal-int-string'],
            ['decimal-int-string', 'class-string', null],
            ['lowercase-string', "'Abc'", null],
        ] as [$type_1, $type_2, $expected]) {
            foreach ([[$type_1, $type_2], [$type_2, $type_1]] as [$left, $right]) {
                $intersection = Type::intersectUnionTypes(Type::parseString($left), Type::parseString($right), $codebase);
                $this->assertSame($expected, $intersection?->getId(), "$left & $right");
            }
        }
    }

    public function testSingleLetterIntersectsIntoTheRefinedStringThatIsNotEmpty(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $letter = Type::getSingleLetter();

        foreach ([
            'lowercase-string' => 'non-empty-lowercase-string',
            'literal-string' => 'non-empty-literal-string',
            'non-falsy-string' => 'non-falsy-string',
            'numeric-string' => 'numeric-string',
            "'abc'" => null,
            'class-string' => null,
        ] as $string => $expected) {
            $type = Type::parseString($string);

            foreach ([[$letter, $type], [$type, $letter]] as [$left, $right]) {
                $intersection = Type::intersectUnionTypes($left, $right, $codebase);
                $this->assertSame($expected, $intersection?->getId(), $string);
            }
        }
    }

    public function testOverlappingArraysIntersectIntoTheKeysAndValuesOfBoth(): void
    {
        $codebase = $this->project_analyzer->getCodebase();

        foreach ([
            ['array<array-key, int>', 'array<int, scalar>', 'array<int, int>'],
            ['non-empty-array<array-key, int>', 'array<int, scalar>', 'non-empty-array<int, int>'],
            ['array<int, int>', 'array<int, string>', null],
            ['array<int, int>', 'array<string, int>', null],
            ['list<mixed>', 'iterable<int, string>', 'list<string>'],
            ['list<int|string>', 'array<int, bool|string>', 'list<string>'],
            ['list<int|string>', 'non-empty-array<int, bool|string>', 'non-empty-list<string>'],
            ['non-empty-list<int|string>', 'iterable<array-key, bool|string>', 'non-empty-list<string>'],
            ['list<int|string>', 'array<string, bool|string>', null],
            ['list<int>', 'array<int, string>', null],
            ['list<int|string>', 'iterable<int<min, -1>, bool|string>', null],
            ['list<int|string>', 'array<0, bool|string>', null],
            ['list<int|string>', 'non-empty-array<int<1, max>, bool|string>', null],
            ['list<mixed>', 'iterable<int, string>&Countable', null],
            ['array<int, mixed>', 'iterable<array-key, string>&Countable', null],
            ['array<int, mixed>', 'iterable<array-key, string>', 'array<int, string>'],
        ] as [$type_1, $type_2, $expected]) {
            foreach ([[$type_1, $type_2], [$type_2, $type_1]] as [$left, $right]) {
                $intersection = Type::intersectUnionTypes(Type::parseString($left), Type::parseString($right), $codebase);
                $this->assertSame($expected, $intersection?->getId(), "$left & $right");
            }
        }
    }

    public function testShapeIntersectsWithTheValuesOfAnArrayWhoseKeysItHas(): void
    {
        $codebase = $this->project_analyzer->getCodebase();

        foreach ([
            ['list{mixed}', 'array<array-key, int>', 'list{int}'],
            ['list{mixed, mixed}', 'iterable<int, string>', 'list{string, string}'],
            ['array{a: mixed, b?: string, c?: scalar}', 'array<string, int>', 'array{a: int, c?: int}'],
            ['array{a: mixed, ...<string, mixed>}', 'array<string, int>', 'array{a: int, ...<string, int>}'],
            ['array{a: string}', 'array<string, int>', null],
            ['array{a: mixed}', 'array<int, int>', null],
            ['array{a?: mixed}', 'non-empty-array<string, int>', 'array{a: int}'],
            ['array{a?: mixed, b?: mixed}', 'non-empty-array<string, int>', 'non-empty-array<\'a\'|\'b\', int>'],
            ['array{a?: string, ...<int, int|string>}', 'array<array-key, int>', 'array<int, int>'],
            ['array{a?: string}', 'array<string, int>', 'array<never, never>'],
            ['array{a?: string}', 'non-empty-array<string, int>', null],
            ['array{Foo::class: mixed}', 'array<class-string, int>', 'array{Foo::class: int}'],
            ['list{0: mixed, 1?: string, 2?: int}', 'array<int, int>', 'list{int}'],
            ['list{mixed}', 'list<int>', 'list{int}'],
            ['list{0: mixed, 1?: mixed}', 'non-empty-list<int>', 'list{0: int, 1?: int}'],
            ['array{0: mixed, 1: mixed}', 'list<int>', 'list{int, int}'],
            ['array{0: mixed, 2: mixed}', 'list<int>', null],
            ['array{a: mixed}', 'list<int>', null],
        ] as [$type_1, $type_2, $expected]) {
            foreach ([[$type_1, $type_2], [$type_2, $type_1]] as [$left, $right]) {
                $intersection = Type::intersectUnionTypes(Type::parseString($left), Type::parseString($right), $codebase);
                $this->assertSame($expected, $intersection?->getId(), "$left & $right");
            }
        }
    }

    public function testIntersectionWithMixedKeepsTheOtherType(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $type = Type::parseString('int|string')->setProperties([
            'from_docblock' => true,
            'possibly_undefined' => true,
        ]);

        foreach ([[$type, Type::getMixed()], [Type::getMixed(), $type]] as [$left, $right]) {
            $intersection = Type::intersectUnionTypes($left, $right, $codebase);
            $this->assertInstanceOf(Union::class, $intersection);
            $this->assertSame('int|string', $intersection->getId());
            $this->assertTrue($intersection->from_docblock);
            $this->assertFalse($intersection->possibly_undefined);
        }

        $this->assertTrue($type->possibly_undefined);
    }

    public function testArrayIntersectionPreservesNestedGenericElements(): void
    {
        $value = new Union([new TTemplateParam('T', Type::getMixed(), 'test')]);
        $generic_array = new Union([new TArray([
            Type::getInt(),
            new Union([new TArray([Type::getInt(), $value])]),
        ])]);

        $bound = Type::parseString('array<array-key, array<array-key, mixed>>');
        foreach ([[$generic_array, $bound], [$bound, $generic_array]] as [$left, $right]) {
            $intersection = Type::intersectUnionTypes($left, $right, $this->project_analyzer->getCodebase());
            $this->assertInstanceOf(Union::class, $intersection);
            $this->assertSame($generic_array->getId(), $intersection->getId());
        }
    }

    public function testArrayIntersectionRejectsIncompatibleElements(): void
    {
        $integers = Type::parseString('non-empty-array<int, int>');
        $strings = Type::parseString('non-empty-array<int, string>');

        foreach ([[$integers, $strings], [$strings, $integers]] as [$left, $right]) {
            $this->assertNull(Type::intersectUnionTypes($left, $right, $this->project_analyzer->getCodebase()));
        }
    }
}
