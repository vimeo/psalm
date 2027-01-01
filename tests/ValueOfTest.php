<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;
use function implode;
use function range;

use const DIRECTORY_SEPARATOR;

final class ValueOfTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'valueOfListClassConstant' => [
                'code' => '<?php
                    class A {
                        const FOO = [
                            "bar"
                        ];
                        /** @return value-of<A::FOO> */
                        public function getKey() {
                            return "bar";
                        }
                    }
                ',
            ],
            'valueOfAssociativeArrayClassConstant' => [
                'code' => '<?php
                    class A {
                        const FOO = [
                            "bar" => 42
                        ];
                        /** @return value-of<A::FOO> */
                        public function getValue() {
                            return 42;
                        }
                    }
                ',
            ],
            'allValuesOfAssociativeArrayPossible' => [
                'code' => '<?php
                    class A {
                        const FOO = [
                            "bar" => 42,
                            "adams" => 43,
                        ];
                        /** @return value-of<A::FOO> */
                        public function getValue(bool $adams) {
                            if ($adams) {
                                return 42;
                            }
                            return 43;
                        }
                    }
                ',
            ],
            'valueOfWildcardOfArrayConstants' => [
                'code' => '<?php
                    final class S {
                        const M_ONE = ["c" => 1];
                        const M_TWO = ["d" => 2];

                        /** @param value-of<self::M_*> $v */
                        public function values(int $v): void {
                            echo $v;
                        }
                    }

                    (new S())->values(1);
                    (new S())->values(2);
                ',
            ],
            'valueOfWildcardOfConstantsHoldingArrays' => [
                'code' => '<?php
                    final class S {
                        const M_ONE = ["a" => ["x" => 1]];
                        const M_TWO = ["b" => ["y" => 2]];

                        /** @param value-of<self::M_*> $v */
                        public function values(array $v): void {
                            print_r($v);
                        }
                    }

                    (new S())->values(["x" => 1]);
                    (new S())->values(["y" => 2]);
                ',
            ],
            'valueOfAsArray' => [
                'code' => '<?php
                    class A {
                        /** @var array */
                        const FOO = [
                            "bar" => 42,
                            "adams" => 43,
                        ];
                        /** @return value-of<self::FOO>[] */
                        public function getValues() {
                            return array_values(self::FOO);
                        }
                    }
                ',
            ],
            'valueOfArrayLiteral' => [
                'code' => '<?php
                    /**
                     * @return value-of<array<int, string>>
                     */
                    function getKey() {
                        return "42";
                    }
                ',
            ],
            'valueOfUnionArrayLiteral' => [
                'code' => '<?php
                    /**
                     * @return value-of<array<array-key, int>|array<string, float>>
                     */
                    function getValue(bool $asFloat) {
                        if ($asFloat) {
                            return 42.0;
                        }
                        return 42;
                    }
                ',
            ],
            'valueOfStringArrayConformsToString' => [
                'code' => '<?php
                    /**
                     * @return string
                     */
                    function getKey2() {
                        /** @var value-of<array<string>>[] */
                        $keys2 = ["foo"];
                        return $keys2[0];
                    }
                ',
            ],
            'acceptLiteralIntInValueOfUnionLiteralInts' => [
                'code' => '<?php
                    /**
                     * @return value-of<list<0|1|2>|array{0: 3, 1: 4}>
                     */
                    function getValue(int $i) {
                        if ($i >= 0 && $i <= 4) {
                            return $i;
                        }
                        return 0;
                    }
                ',
            ],
            'valueOfExpandsPropertiesOf' => [
                'code' => '<?php
                    class A {
                        /** @var bool */
                        public $foo = false;
                        /** @var string */
                        private $bar = "";
                        /** @var int */
                        protected $adams = 42;
                    }

                    /** @return list<value-of<properties-of<A>>> */
                    function returnPropertyOfA() {
                        return [true, "bar", 42];
                    }
                ',
            ],
            'valueOfStringEnum' => [
                'code' => '<?php
                    enum Foo: string
                    {
                        case Foo = "foo";
                        case Bar = "bar";
                    }

                    /** @param value-of<Foo> $arg */
                    function foobar(string $arg): void
                    {
                        /** @psalm-check-type-exact $arg = "foo"|"bar" */;
                    }

                    /** @var Foo */
                    $foo = Foo::Foo;
                    foobar($foo->value);
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfIntEnum' => [
                'code' => '<?php
                    enum Foo: int
                    {
                        case Foo = 2;
                        case Bar = 3;
                    }

                    /** @param value-of<Foo> $arg */
                    function foobar(int $arg): void
                    {
                        /** @psalm-check-type-exact $arg = 2|3 */;
                    }

                    /** @var Foo */
                    $foo = Foo::Foo;
                    foobar($foo->value);
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfEnumUnion' => [
                'code' => '<?php
                    enum Foo: int
                    {
                        case Foo = 2;
                        case Bar = 3;
                    }

                    enum Bar: string
                    {
                        case Foo = "foo";
                        case Bar = "bar";
                    }

                    /** @param value-of<Foo|Bar> $arg */
                    function foobar(int|string $arg): void
                    {
                        /** @psalm-check-type-exact $arg = 2|3|"foo"|"bar" */;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfInTheTypeArgumentAClassImplementsWith' => [
                'code' => '<?php
                    enum Suit: string {
                        case Hearts = "h";
                        case Spades = "s";
                    }

                    final class Flags {
                        const A = 1;
                        const B = 2;
                    }

                    /** @template-covariant V */
                    interface Collector {}

                    /** @template V */
                    interface Box {}

                    /**
                     * @implements Collector<value-of<Suit>>
                     * @implements Box<value-of<Suit>>
                     */
                    final class Suits implements Collector, Box {}

                    /** @implements Collector<int-mask-of<Flags::*>> */
                    final class Masks implements Collector {}

                    final class Card {
                        public string $name = "";
                    }

                    /** @implements Collector<int-mask<Flags::A, Flags::B>> */
                    final class MasksOfConstants implements Collector {}

                    /** @implements Collector<properties-of<Card>> */
                    final class Cards implements Collector {}

                    /** @implements Collector<array{suit: value-of<Suit>}> */
                    final class Shapes implements Collector {}

                    /**
                     * @template V
                     * @param class-string<Collector<V>> $class
                     * @return V
                     */
                    function get(string $class): mixed {
                        throw new Exception($class);
                    }

                    /** @param Collector<value-of<Suit>> $collector */
                    function takesSuits(Collector $collector): void {}

                    /** @param Collector<"h"|"s"> $collector */
                    function takesLetters(Collector $collector): void {}

                    /** @param Box<value-of<Suit>> $box */
                    function takesBox(Box $box): void {}

                    /** @param Collector<int-mask-of<Flags::*>> $collector */
                    function takesMasks(Collector $collector): void {}

                    /** @param Collector<properties-of<Card>> $collector */
                    function takesCards(Collector $collector): void {}

                    takesCards(new Cards());
                    takesSuits(new Suits());
                    takesLetters(new Suits());
                    takesBox(new Suits());
                    takesMasks(new Masks());
                    takesMasks(new MasksOfConstants());
                    $suit = get(Suits::class);
                    $mask = get(Masks::class);
                    $shape = get(Shapes::class);',
                'assertions' => [
                    '$suit===' => "'h'|'s'",
                    '$mask===' => '0|1|2|3',
                    '$shape===' => "array{suit: 'h'|'s'}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfInTheTypeArgumentAClassImplementsWithStandsForTheTypeOfItsValues' => [
                'code' => '<?php
                    final class Sizes {
                        const ALL = ["s" => 1, "m" => 2];
                        const SMALL = 1;
                        const MEDIUM = 2;
                    }

                    /** @template V */
                    interface Box {}

                    /** @implements Box<key-of<Sizes::ALL>> */
                    final class Names implements Box {}

                    /** @implements Box<list<key-of<Sizes::ALL>>> */
                    final class Lists implements Box {}

                    /** @implements Box<value-of<Sizes::ALL>> */
                    final class Values implements Box {}

                    /** @implements Box<int-mask<Sizes::SMALL, Sizes::MEDIUM>> */
                    final class Masks implements Box {}

                    enum Suit {
                        case Hearts;
                        case Spades;
                    }

                    /** @implements Box<Sizes::SMALL> */
                    final class Constant implements Box {}

                    /** @implements Box<Suit::Hearts> */
                    final class EnumCase implements Box {}

                    /** @param Box<Suit> $box */
                    function takesSuit(Box $box): void {}

                    /** @param Box<string> $box */
                    function takesString(Box $box): void {}

                    /** @param Box<list<string>> $box */
                    function takesStrings(Box $box): void {}

                    /** @param Box<int> $box */
                    function takesInt(Box $box): void {}

                    takesString(new Names());
                    takesStrings(new Lists());
                    takesInt(new Values());
                    takesInt(new Masks());
                    takesInt(new Constant());
                    takesSuit(new EnumCase());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnEnumOfManyCasesInTheTypeArgumentAClassImplementsWith' => [
                'code' => '<?php
                    enum Many: string {' . implode('', array_map(
                    static fn(int $i): string => " case C$i = 'c$i';",
                    range(1, 600),
                )) . '}

                    /** @template V */
                    interface Box {}

                    /** @implements Box<value-of<Many>> */
                    final class Values implements Box {}

                    /** @param Box<value-of<Many>> $box */
                    function takesValues(Box $box): void {}

                    takesValues(new Values());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfTemplatedEnum' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template TValue of string|int
                     * @psalm-require-implements BackedEnum
                     */
                    trait ValuesFromEnumTrait
                    {
                        /**
                         * @return list<TValue>
                         */
                        public static function values(): array
                        {
                            $cases = self::cases();
                            return array_map(
                                static fn (BackedEnum $enum) => $enum->value,
                                $cases
                            );
                        }
                    }

                    enum Bar: string
                    {
                        /**
                         * @use ValuesFromEnumTrait<value-of<self>>
                         */
                        use ValuesFromEnumTrait;

                        case BAZ = "baz";
                    }


                    $values = Bar::values();
                ',
                'assertions' => [
                    '$values===' => 'list<\'baz\'>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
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
            'onlyDefinedValuesOfConstantList' => [
                'code' => '<?php
                    class A {
                        const FOO = [
                            "bar"
                        ];
                        /** @return key-of<A::FOO> */
                        public function getValue() {
                            return "adams";
                        }
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'noIntForValueOfStringArrayLiteral' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return value-of<array<int, string>>
                         */
                        public function getValue() {
                            return 42;
                        }
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'noStringForValueOfIntList' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return value-of<list<int>>
                         */
                        public function getValue() {
                            return "42";
                        }
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'noOtherStringAllowedForValueOfKeyedArray' => [
                'code' => '<?php
                    /**
                     * @return value-of<array{a: "foo", b: "bar"}>
                     */
                    function getValue() {
                        return "adams";
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'noOtherIntAllowedInValueOfUnionLiteralInts' => [
                'code' => '<?php
                    /**
                     * @return value-of<list<0|1|2>|array{0: 3, 1: 4}>
                     */
                    function getValue() {
                        return 5;
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'valueOfUnitEnum' => [
                'code' => '<?php
                    enum Foo
                    {
                        case Foo;
                        case Bar;
                    }

                    /** @param value-of<Foo> $arg */
                    function foobar(string $arg): void {}
                ',
                // TODO turn this into an InvalidDocblock with a better error message. This is difficult because it
                // has to happen after scanning has finished, otherwise the class might not have been scanned yet.
                'error_message' => 'MismatchingDocblockParamType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'valueOfInTheTypeArgumentAClassImplementsWithIsMoreThanTheExpectedOne' => [
                'code' => '<?php
                    enum Suit: string {
                        case Hearts = "h";
                        case Spades = "s";
                    }

                    /** @template-covariant V */
                    interface Collector {}

                    /** @implements Collector<value-of<Suit>> */
                    final class Suits implements Collector {}

                    /** @param Collector<"h"> $collector */
                    function takesHearts(Collector $collector): void {}

                    takesHearts(new Suits());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'keyOfInTheTypeArgumentAClassImplementsWithIsNotTheExpectedType' => [
                'code' => '<?php
                    final class Sizes {
                        const ALL = ["s" => 1, "m" => 2];
                    }

                    /** @template-covariant V */
                    interface Collector {}

                    /** @implements Collector<key-of<Sizes::ALL>> */
                    final class Names implements Collector {}

                    /** @param Collector<"s"|"m"> $collector */
                    function takesNames(Collector $collector): void {}

                    /** @param Collector<int> $collector */
                    function takesInts(Collector $collector): void {}

                    takesNames(new Names());
                    takesInts(new Names());',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:31',
            ],
            'valueOfWithTwoArguments' => [
                'code' => '<?php
                    /**
                     * @return value-of<array<int, string>, int>
                     */
                    function getValue() {
                        return "a";
                    }
                ',
                'error_message' => 'InvalidDocblock',
            ],
        ];
    }
}
