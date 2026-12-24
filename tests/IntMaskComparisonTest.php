<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class IntMaskComparisonTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    private const FLAG = '
        final class Flag {
            public const A = 1;
            public const B = 2;
            public const C = 4;
            public const AB = self::A | self::B;
            public const ALL = self::A | self::B | self::C;
        }
    ';

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'previousFlagsAreComparedWithTheNewOnes' => [
                'code' => '<?php
                    final class Decoder {
                        /** @var int-mask<JSON_BIGINT_AS_STRING, JSON_OBJECT_AS_ARRAY, JSON_THROW_ON_ERROR>|null */
                        private $previous;

                        /**
                         * @param int-mask<JSON_BIGINT_AS_STRING, JSON_OBJECT_AS_ARRAY, JSON_THROW_ON_ERROR> $flags
                         */
                        public function changed(int $flags): bool {
                            if ($this->previous !== $flags) {
                                $this->previous = $flags;

                                return true;
                            }

                            return false;
                        }
                    }',
            ],
            'twoMasksAreComparedToTellIfTheyAreTheSameSet' => [
                'code' => '<?php' . self::FLAG . '
                    /**
                     * @param int-mask-of<Flag::*> $a
                     * @param int-mask-of<Flag::*> $b
                     */
                    function same(int $a, int $b): bool {
                        return $a !== $b;
                    }',
            ],
            'twoMasksAreSearchedInAListOfMasks' => [
                'code' => '<?php' . self::FLAG . '
                    /**
                     * @param int-mask-of<Flag::*> $a
                     * @param list<int-mask-of<Flag::*>> $masks
                     */
                    function search(int $a, array $masks): bool {
                        $found = array_search($a, $masks, true);

                        return in_array($a, $masks, true) && $found !== false;
                    }',
            ],
            'twoMasksAreComparedLoosely' => [
                'code' => '<?php' . self::FLAG . '
                    /**
                     * @param int-mask-of<Flag::*> $a
                     * @param int-mask-of<Flag::*> $b
                     */
                    function looselySame(int $a, int $b): bool {
                        return $a == $b || $a != $b;
                    }',
            ],
            'twoMasksAreMatchedAndSwitched' => [
                'code' => '<?php' . self::FLAG . '
                    /**
                     * @param int-mask-of<Flag::*> $a
                     * @param int-mask-of<Flag::*> $b
                     */
                    function arms(int $a, int $b): string {
                        $matched = match ($a) {
                            $b => "same",
                            default => "other",
                        };

                        switch ($a) {
                            case $b:
                                return $matched . "!";
                            default:
                                return $matched;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'narrowedMaskIsComparedWithAnotherMask' => [
                'code' => '<?php' . self::FLAG . '
                    /**
                     * @param int-mask-of<Flag::*> $a
                     * @param int-mask-of<Flag::*> $b
                     * @param int-mask-of<Flag::*> $c
                     */
                    function check(int $a, int $b, int $c): bool {
                        return ($a & $b) === $c;
                    }',
            ],
            'compareWithEmptySet' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function isEmpty(int $m): bool {
                        return $m === 0;
                    }

                    /** @param int-mask-of<Flag::*> $m */
                    function isNotEmpty(int $m): bool {
                        return $m !== 0;
                    }

                    /** @param int-mask-of<Flag::*> $m */
                    function isLooselyNotEmpty(int $m): bool {
                        return $m != 0;
                    }

                    /** @param int-mask-of<Flag::*> $m */
                    function isPositive(int $m): bool {
                        return $m > 0;
                    }

                    /** @param int-mask-of<Flag::*> $m */
                    function isPositiveToo(int $m): bool {
                        return 0 < $m;
                    }',
            ],
            'compareWithFullSet' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function isFull(int $m): bool {
                        return $m === Flag::ALL;
                    }

                    /** @param int-mask-of<Flag::*> $m */
                    function isNotFull(int $m): bool {
                        return 7 !== $m;
                    }',
            ],
            'testAllBitsOfConstant' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function hasAB(int $m): bool {
                        return ($m & Flag::AB) === Flag::AB;
                    }',
            ],
            'testAnyBitOfConstant' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function hasAOrB(int $m): bool {
                        return ($m & Flag::AB) !== 0;
                    }',
            ],
            'testSubsetOfConstant' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function isWithinAB(int $m): bool {
                        return ($m & ~Flag::AB) === 0;
                    }',
            ],
            'testSubsetOfVariable' => [
                'code' => '<?php' . self::FLAG . '
                    /**
                     * @param int-mask-of<Flag::*> $available
                     * @param int-mask-of<Flag::*> $required
                     */
                    function allows(int $available, int $required): bool {
                        return ($available & $required) === $required;
                    }

                    /**
                     * @param int-mask-of<Flag::*> $available
                     * @param int-mask-of<Flag::*> $required
                     */
                    function allowsToo(int $available, int $required): bool {
                        return ($required & ~$available) === 0;
                    }',
            ],
            'narrowedMaskInVariable' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function hasA(int $m): bool {
                        $a = $m & Flag::A;

                        return $a === Flag::A;
                    }',
            ],
            'bitwiseOrKeepsMask' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function isFullWithA(int $m): bool {
                        return ($m | Flag::A) === Flag::ALL;
                    }',
            ],
            'combineMasksInLoop' => [
                'code' => '<?php' . self::FLAG . '
                    /**
                     * @param list<int-mask-of<Flag::*>> $masks
                     * @return int-mask-of<Flag::*>
                     */
                    function union(array $masks): int {
                        $all = 0;

                        foreach ($masks as $mask) {
                            $all |= $mask;
                        }

                        return $all;
                    }',
            ],
            'plainIntIsNotAMask' => [
                'code' => '<?php' . self::FLAG . '
                    function check(int $flags): bool {
                        return $flags === Flag::A
                            || ($flags & Flag::AB) === Flag::B
                            || in_array($flags, [Flag::B, Flag::C], true)
                            || match ($flags) {
                                Flag::AB => true,
                                default => false,
                            };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'maskComparedWithAValueOfNoKnownType' => [
                'code' => '<?php' . self::FLAG . '
                    /**
                     * @param int-mask-of<Flag::*> $m
                     * @param array<string, int-mask-of<Flag::*>> $properties
                     * @param array<string, mixed> $defaults
                     */
                    function isDefault(int $m, mixed $default, array $properties, array $defaults): bool {
                        foreach ($defaults as $key => $value) {
                            if (($properties[$key] ?? null) === $value) {
                                unset($properties[$key]);
                            }
                        }

                        return $m === $default || in_array($m, $defaults, true);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'matchOnEmptyAndFullSets' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function describe(int $m): string {
                        return match ($m) {
                            0 => "none",
                            Flag::ALL => "all",
                            default => "some",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'searchEmptyAndFullSets' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function isEmptyOrFull(int $m): bool {
                        return in_array($m, [0, Flag::ALL], true);
                    }',
            ],
            'compareNullableMaskWithNull' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*>|null $m */
                    function isNull(?int $m): bool {
                        return $m === null;
                    }',
            ],
            'intMaskOfLiterals' => [
                'code' => '<?php
                    /** @param int-mask<1, 2, 4> $m */
                    function isEmptyOrFull(int $m): bool {
                        return $m === 0 || $m === 7 || ($m & 2) === 2;
                    }',
            ],
            'intMaskOfManyFlagsIsTheirRange' => [
                'code' => '<?php
                    final class Flag {
                        public const A = 1;
                        public const B = 2;
                        public const C = 4;
                        public const D = 8;
                        public const E = 16;
                        public const F = 32;
                        public const G = 64;
                        public const H = 128;
                        public const I = 256;
                        public const J = 512;
                        public const K = 1024;
                    }

                    /** @return int-mask-of<Flag::*> */
                    function maskOf(): int {
                        return 0;
                    }

                    /** @return int-mask<Flag::A, Flag::B, Flag::C, Flag::D, Flag::E, Flag::F, Flag::G, Flag::H, Flag::I, Flag::J> */
                    function maskOfConstants(): int {
                        return 0;
                    }

                    /** @var int-mask<1, 2, 4, 8, 16, 32, 64, 128, 256, 512, 1024, 2048> $literals */
                    $literals = 0;
                    $of = maskOf();
                    $constants = maskOfConstants();
                    $combined = $of | maskOf();
                    /** @var int-mask<-1, 2, 4, 8, 16, 32, 64, 128, 256, 512> $negative */
                    $negative = 0;
                    /** @var int-mask<-6, -3, 1, 2, 4, 8, 16, 32, 64, 128, 256, 512> $several_negative */
                    $several_negative = 0;',
                'assertions' => [
                    '$literals===' => 'int<0, 4095>',
                    '$of===' => 'int<0, 2047>',
                    '$constants===' => 'int<0, 1023>',
                    '$combined===' => 'int<0, 2047>',
                    '$negative===' => 'int<-1, 1022>',
                    '$several_negative===' => 'int<-6, 1023>',
                ],
            ],
            'intMaskWithAllBitsConstantAndAWideValueStayListed' => [
                'code' => '<?php
                    final class F {
                        public const A = 1;
                        public const B = 2;
                        public const ALL = -1;
                    }

                    /** @var int-mask-of<F::*> $flags */
                    $flags = 0;
                    /** @var int-mask<1023> $wide */
                    $wide = 0;',
                'assertions' => [
                    '$flags===' => '-1|0|1|2|3',
                    '$wide===' => '0|1023',
                ],
            ],
            'intMaskOfValuesSharingBitsListsTheirSets' => [
                'code' => '<?php
                    /** @var int-mask<1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 31> $m */
                    $m = 0;',
                'assertions' => [
                    '$m===' => '0|1|2|3|4|5|6|7|8|9|10|11|12|13|14|15|16|17|18|19|20|21|22|23|24|25|26|27|28|29|30|31',
                ],
            ],
            'intMaskOfLiteralUnionIsIntMask' => [
                'code' => '<?php
                    /** @var int-mask-of<1|2|4> $m */
                    $m = 0;',
                'assertions' => [
                    '$m===' => '0|1|2|3|4|5|6|7',
                ],
            ],
            'intMaskOfGlobalConstantUnionIsIntMask' => [
                'code' => '<?php
                    /** @var int-mask-of<E_ERROR|E_WARNING|E_PARSE> $m */
                    $m = 0;

                    /** @var int-mask<E_ERROR, E_WARNING, E_PARSE> $n */
                    $n = 0;',
                'assertions' => [
                    '$m===' => '0|1|2|3|4|5|6|7',
                    '$n===' => '0|1|2|3|4|5|6|7',
                ],
            ],
            'intMaskOrATemplateResolvedToAnInt' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void {
                            $this->value = $value;
                        }

                        /** @return int-mask<1, 2>|T */
                        public function mask() {
                            return $this->value;
                        }

                        /** @var int-mask<1, 2>|T */
                        public mixed $flags = 1;
                    }

                    function isEight(int $i): bool {
                        $box = new Box($i);
                        return $box->mask() === 8 || $box->flags === 8;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyThatIsAnIntMaskOrATemplateReplacedByAnInt' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var int-mask<1, 2>|T */
                        public mixed $flags = 1;
                    }

                    /** @param Box<int> $box */
                    function isEight(Box $box): bool {
                        return $box->flags === 8;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intMaskOrATemplateResolvedToAnIntInAnArray' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void {
                            $this->value = $value;
                        }

                        /** @return array{int-mask<1, 2>|T} */
                        public function shape(): array {
                            return [$this->value];
                        }

                        /** @return list<int-mask<1, 2>|T> */
                        public function all(): array {
                            return [$this->value];
                        }
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return Box<T>
                     */
                    function box(mixed $value): Box {
                        return new Box($value);
                    }

                    function isEight(int $i): bool {
                        $box = new Box($i);
                        foreach ($box->all() as $item) {
                            if ($item === 8) {
                                return true;
                            }
                        }
                        return $box->shape()[0] === 8 || box($i)->shape()[0] === 8;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intMaskOfUseConstImportsAreResolved' => [
                'code' => '<?php
                    namespace N;

                    use const E_ERROR as SORT_ASC;
                    use const E_WARNING as SORT_DESC;

                    /** @var int-mask-of<SORT_ASC|SORT_DESC> $m */
                    $m = 0;',
                'assertions' => [
                    '$m===' => '0|1|2|3',
                ],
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
            'matchOnAMaskWithAnAllBitsConstant' => [
                'code' => '<?php
                    final class F {
                        public const A = 1;
                        public const B = 2;
                        public const ALL = -1;
                    }

                    /** @param int-mask-of<F::*> $f */
                    function f(int $f): bool {
                        return $f === 5;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'identical' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function hasA(int $m): bool {
                        return $m === Flag::A;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'notIdentical' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function lacksAB(int $m): bool {
                        return Flag::AB !== $m;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'equal' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function hasA(int $m): bool {
                        return $m == Flag::A;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'notEqual' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function lacksA(int $m): bool {
                        return $m <> Flag::A;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'greaterOrEqual' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function hasMoreThanA(int $m): bool {
                        return $m >= Flag::B;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'smallerThanFullSet' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function isNotFull(int $m): bool {
                        return $m < Flag::ALL;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'spaceship' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function isA(int $m): bool {
                        return ($m <=> Flag::A) === 0;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'twoMasksComparedByOrder' => [
                'code' => '<?php' . self::FLAG . '
                    /**
                     * @param int-mask-of<Flag::*> $a
                     * @param int-mask-of<Flag::*> $b
                     */
                    function before(int $a, int $b): bool {
                        return $a < $b;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'maskAndPlainInt' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function same(int $m, int $n): bool {
                        return $m === $n;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'narrowedMaskWithOtherConstant' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function hasAButNotB(int $m): bool {
                        return ($m & Flag::AB) === Flag::A;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'narrowedMaskInVariableWithOtherConstant' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function hasBButNotA(int $m): bool {
                        $ab = $m & Flag::AB;

                        return $ab === Flag::B;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'inArray' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function isAOrB(int $m): bool {
                        return in_array($m, [Flag::A, Flag::B], true);
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'inArrayOfMasks' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param list<int-mask-of<Flag::*>> $masks */
                    function hasA(array $masks): bool {
                        return in_array(Flag::A, $masks, true);
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'arraySearch' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function isAOrB(int $m): bool {
                        return array_search($m, [Flag::A, Flag::B], true) !== false;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'arrayKeysWithSearchValue' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function isAOrB(int $m): bool {
                        return array_keys([Flag::A, Flag::B], $m) !== [];
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'matchArm' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function describe(int $m): string {
                        return match ($m) {
                            Flag::A => "a",
                            0 => "none",
                            default => "other",
                        };
                    }',
                'error_message' => 'IntMaskComparison',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchArmWithSeveralConditions' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function describe(int $m): string {
                        return match ($m) {
                            Flag::A, Flag::B => "a or b",
                            default => "other",
                        };
                    }',
                'error_message' => 'IntMaskComparison',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'switchCase' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask-of<Flag::*> $m */
                    function describe(int $m): string {
                        switch ($m) {
                            case Flag::A:
                                return "a";
                            default:
                                return "other";
                        }
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'intMaskOfLiterals' => [
                'code' => '<?php
                    /** @param int-mask<1, 2, 4> $m */
                    function isTwo(int $m): bool {
                        return $m === 2;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'nullableIntMaskOfLiterals' => [
                'code' => '<?php
                    /** @param int-mask<1, 2, 4>|null $m */
                    function isTwo(?int $m): bool {
                        return $m === 2;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'intMaskOfClassConstants' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask<Flag::A, Flag::B, Flag::C> $m */
                    function isB(int $m): bool {
                        return $m === Flag::B;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'importedTypeAlias' => [
                'code' => '<?php
                    /** @psalm-type FlagSet = int-mask<Flag::A, Flag::B> */
                    final class Flag {
                        public const A = 1;
                        public const B = 2;
                    }

                    /** @psalm-import-type FlagSet from Flag */
                    final class User {
                        /** @param FlagSet $m */
                        public static function isA(int $m): bool {
                            return $m === Flag::A;
                        }
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'importedTypeAliasOfLiterals' => [
                'code' => '<?php
                    /** @psalm-type Flags = int-mask<1, 2, 4> */
                    final class Foo {}

                    /** @psalm-import-type Flags from Foo */
                    final class UsesImport {
                        /** @param Flags $f */
                        public static function isTwo(int $f): bool {
                            return $f === 2;
                        }
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'importedTypeAliasOfLiteralsThroughAClassAlias' => [
                'code' => '<?php
                    /** @psalm-type Flags = int-mask<1, 2, 4> */
                    final class Foo {}
                    class_alias(Foo::class, "FooAlias");

                    /** @psalm-import-type Flags from FooAlias */
                    final class ViaClassAlias {
                        /** @param Flags $f */
                        public static function isTwo(int $f): bool {
                            return $f === 2;
                        }
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'importedNullableTypeAliasOfLiterals' => [
                'code' => '<?php
                    /** @psalm-type Flags = int-mask<1, 2, 4>|null */
                    final class Foo {}

                    /** @psalm-import-type Flags from Foo */
                    final class UsesImport {
                        /** @param Flags $f */
                        public static function isTwo(?int $f): bool {
                            return $f === 2;
                        }
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'byReferenceParameter' => [
                'code' => '<?php' . self::FLAG . '
                    /** @param int-mask<Flag::A, Flag::B> $m */
                    function takesFlags(int &$m): void {}

                    function isA(): bool {
                        $m = 0;
                        takesFlags($m);

                        return $m === Flag::A;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
            'property' => [
                'code' => '<?php' . self::FLAG . '
                    final class Holder {
                        /** @param int-mask-of<Flag::*> $flags */
                        public function __construct(private readonly int $flags) {}

                        public function isA(): bool {
                            return $this->flags === Flag::A;
                        }
                    }',
                'error_message' => 'IntMaskComparison',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'intMaskOrATemplateResolvedToAnObject' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void {
                            $this->value = $value;
                        }

                        /** @return int-mask<1, 2>|T */
                        public function mask() {
                            return $this->value;
                        }
                    }

                    function isOne(): bool {
                        return (new Box(new stdClass()))->mask() === 1;
                    }',
                'error_message' => 'IntMaskComparison',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'masksTooLargeToCombinePairwise' => [
                'code' => '<?php
                    final class Bit {
                        public const A = 1;
                        public const B = 2;
                        public const C = 4;
                        public const D = 8;
                        public const E = 16;
                    }

                    /**
                     * @param int-mask-of<Bit::*> $a
                     * @param int-mask-of<Bit::*> $b
                     */
                    function check(int $a, int $b): bool {
                        $c = $a & $b;

                        return $c === Bit::A;
                    }',
                'error_message' => 'IntMaskComparison',
            ],
        ];
    }
}
