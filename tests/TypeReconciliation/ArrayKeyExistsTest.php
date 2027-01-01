<?php

declare(strict_types=1);

namespace Psalm\Tests\TypeReconciliation;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ArrayKeyExistsTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'itemFoundByArrayKeyExistsInAnArrayTheLoopFillsKeepsItsOtherKeys' => [
                'code' => '<?php
                    /** @return list<array{id: string, cnt: int}> */
                    function rows(): array {
                        return [];
                    }

                    $o = new stdClass();
                    $freq = [];
                    foreach (rows() as $row) {
                        $id = $row["id"];
                        if (array_key_exists($id, $freq)) {
                            $freq[$id]["cnt"] += $row["cnt"];
                        } else {
                            $freq[$id] = ["o" => $o, "cnt" => $row["cnt"]];
                        }
                    }',
                'assertions' => [
                    '$freq===' => 'array<string, array{cnt: int, o: stdClass}>',
                ],
            ],
            'offsetOfAnItemFoundByArrayKeyExistsInAnArrayTheLoopFillsKeepsTheItemShape' => [
                'code' => '<?php
                    /** @return list<string> */
                    function names(): array {
                        return [];
                    }

                    $counts = [];
                    foreach (names() as $name) {
                        if (array_key_exists($name, $counts) && array_key_exists("c", $counts[$name])) {
                            if ($counts[$name]["c"]["first"] === "a") {
                                continue;
                            }
                        } else {
                            $counts[$name]["c"] = ["count" => 1, "first" => $name];
                        }
                        $counts[$name]["c"]["count"]++;
                    }',
                'assertions' => [
                    '$counts===' => 'array<string, array{c: array{count: int<2, max>, first: string}}>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetOfAnItemFoundByIssetInAnArrayTheLoopFillsKeepsTheItemShape' => [
                'code' => '<?php
                    /** @return list<string> */
                    function names(): array {
                        return [];
                    }

                    $counts = [];
                    foreach (names() as $name) {
                        if (isset($counts[$name]) && array_key_exists("c", $counts[$name])) {
                            if ($counts[$name]["c"]["first"] === "a") {
                                continue;
                            }
                        } else {
                            $counts[$name]["c"] = ["count" => 1, "first" => $name];
                        }
                        $counts[$name]["c"]["count"]++;
                    }',
                'assertions' => [
                    '$counts===' => 'array<string, array{c: array{count: int<2, max>, first: string}}>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsOfATemplateOfIntOrStringNarrowsItToTheKeys' => [
                'code' => '<?php
                    /**
                     * @template T of int|string
                     * @param T $key
                     */
                    function f($key): string {
                        $items = [971 => "x", 972 => "y"];

                        // the key can also be the string that PHP casts to an int key
                        if (array_key_exists($key, $items) && is_string($key)) {
                            return $items[$key];
                        }

                        return "z";
                    }',
            ],
            'arrayKeyExistsOfAKeyThatIsNotAnIntOrAStringKeepsItsType' => [
                'code' => '<?php
                    function ofMixed(mixed $key): void {
                        $items = [971 => "x", 972 => "y"];

                        if (array_key_exists($key, $items)) {
                            /** @psalm-check-type-exact $key = mixed */
                        }
                    }

                    function ofFloatOrString(float|string $key): void {
                        $items = [971 => "x", 972 => "y"];

                        if (array_key_exists($key, $items)) {
                            /** @psalm-check-type-exact $key = float|numeric-string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'InvalidScalarArgument'],
                'php_version' => '8.1',
            ],
            'arrayKeyExistsOfAStringInAnArrayOfIntKeysNarrowsItToTheKeysAsStrings' => [
                'code' => '<?php
                    final class Codes {
                        public const MAP = ["AA" => "971", "BB" => "972"];
                    }

                    function lookup(string $zip): string {
                        $prefix = substr($zip, 0, 3);
                        $flipped = array_flip(Codes::MAP);

                        if (array_key_exists($prefix, $flipped)) {
                            /** @psalm-check-type-exact $prefix = "971"|"972" */
                            return $flipped[$prefix];
                        }

                        return "XX";
                    }

                    function ofInts(string|int $key): string {
                        $items = [971 => "x", 972 => "y"];

                        if (array_key_exists($key, $items)) {
                            /** @psalm-check-type-exact $key = "971"|"972"|971|972 */
                            return $items[$key];
                        }

                        return "z";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'negatedKeyCheckKeepsWhatTheOtherOffsetsOfAnArrayHold' => [
                'code' => '<?php
                    function f(array $options): string {
                        if (!isset($options["b"]) || !is_string($options["b"])) {
                            return "";
                        }
                        if (isset($options["a"])) {
                            return "a";
                        } else {
                            /** @psalm-check-type-exact $options[\'b\'] = string */;
                            return $options["b"];
                        }
                    }

                    /** @param array<string, int|string> $options */
                    function g(array $options): string {
                        $options["b"] = "x";
                        if (!array_key_exists("a", $options)) {
                            /** @psalm-check-type-exact $options[\'b\'] = \'x\' */;
                            return $options["b"];
                        }
                        return "";
                    }',
            ],
            'negatedArrayKeyExistsRemovesAnOptionalKey' => [
                'code' => '<?php
                    /**
                     * @param array{phone: string, descr?: string} $a
                     * @return array{phone: string}
                     */
                    function withoutDescr(array $a): array {
                        if (array_key_exists("descr", $a)) {
                            throw new \Exception();
                        }
                        return $a;
                    }',
            ],
            'negatedIssetRemovesAnOptionalKeyThatCantBeNull' => [
                'code' => '<?php
                    /**
                     * @param array{phone: string, descr?: string} $a
                     * @return array{phone: string}
                     */
                    function withoutDescr(array $a): array {
                        if (!isset($a["descr"])) {
                            return $a;
                        }
                        throw new \Exception();
                    }',
            ],
            'negatedIssetRemovesAShapeThatAlwaysHasTheKey' => [
                'code' => '<?php
                    /** @param int|array{retry_in: int} $foo */
                    function f($foo): void {
                        if (isset($foo["retry_in"])) {
                            return;
                        }
                        /** @psalm-check-type-exact $foo = int */
                    }

                    /** @param int|array{retry_in: int, ...<string, string>} $foo */
                    function withFallback($foo): void {
                        if (!isset($foo["retry_in"])) {
                            /** @psalm-check-type-exact $foo = int */
                        }
                    }

                    /** @param string|list{int, int} $foo */
                    function ofList($foo): void {
                        if (!isset($foo[1])) {
                            /** @psalm-check-type-exact $foo = string */
                        }
                    }

                    final class C {
                        /** @var int|array{retry_in: int} */
                        public $p = 1;

                        public function m(): void {
                            if (!isset($this->p["retry_in"])) {
                                /** @psalm-check-type-exact $this->p = int */
                            }
                        }
                    }',
            ],
            'negatedIssetKeepsAShapeWhoseKeyMayBeNull' => [
                'code' => '<?php
                    /** @param int|array{retry_in: ?int} $foo */
                    function nullable($foo): void {
                        if (!isset($foo["retry_in"])) {
                            /** @psalm-check-type-exact $foo = array{retry_in: int|null}|int */
                        }
                    }

                    /** @param int|array{retry_in: mixed} $foo */
                    function ofMixed($foo): void {
                        if (!isset($foo["retry_in"])) {
                            /** @psalm-check-type-exact $foo = array{retry_in: mixed}|int */
                        }
                    }

                    /**
                     * @template T of ?int
                     * @param int|array{retry_in: T} $foo
                     */
                    function ofNullableTemplate($foo): int {
                        if (!isset($foo["retry_in"]) && is_array($foo)) {
                            return 0;
                        }
                        return 1;
                    }',
            ],
            'negatedIssetKeepsAKeyOfAnUnboundedTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param int|array{retry_in: T} $foo
                     */
                    function required($foo): int {
                        if (!isset($foo["retry_in"])) {
                            if (is_array($foo)) {
                                return 0;
                            }
                            return $foo;
                        }
                        return 1;
                    }

                    /**
                     * @template T
                     * @param array{retry_in?: T, id: int} $foo
                     */
                    function optional(array $foo): int {
                        if (!isset($foo["retry_in"]) && array_key_exists("retry_in", $foo)) {
                            return 0;
                        }
                        return 1;
                    }',
            ],
            'negatedIssetRemovesAShapeWithAKeyOfANonNullTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param int|array{retry_in: T} $foo
                     */
                    function f($foo): void {
                        if (!isset($foo["retry_in"])) {
                            /** @psalm-check-type-exact $foo = int */
                        }
                    }',
            ],
            'negatedIssetOfAMagicPropertyOffsetKeepsItsShape' => [
                'code' => '<?php
                    /** @property int|array{retry_in: int} $p */
                    final class Bag {
                        public function __get(string $name): mixed {
                            return ["retry_in" => 1];
                        }

                        public function __isset(string $name): bool {
                            return false;
                        }
                    }

                    function f(Bag $bag): void {
                        if (!isset($bag->p["retry_in"])) {
                            /** @psalm-check-type-exact $bag->p = array{retry_in: int}|int */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedIssetKeepsTheTypeWhereNoShapeIsLeft' => [
                'code' => '<?php
                    /** @param array{retry_in: int} $foo */
                    function f(array $foo): void {
                        if (!isset($foo["retry_in"])) {
                            /** @psalm-check-type-exact $foo = array{retry_in: int} */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'negatedIssetOfANestedOffsetKeepsTheOuterShape' => [
                'code' => '<?php
                    /** @param array{a: int|array{b: int}} $foo */
                    function f(array $foo): void {
                        if (!isset($foo["a"]["b"])) {
                            /** @psalm-check-type-exact $foo = array{a: array{b: int}|int} */
                        }
                    }',
            ],
            'arrayKeyExistsOnStringArrayShouldInformArrayness' => [
                'code' => '<?php
                    /**
                     * @param string[] $a
                     * @return array{b: string, ...}
                     */
                    function foo(array $a) {
                        if (array_key_exists("b", $a)) {
                            return $a;
                        }

                        throw new \Exception("bad");
                    }',
            ],
             'arrayKeyExistsThrice' => [
                'code' => '<?php
                    function three(array $a): void {
                        if (!array_key_exists("a", $a)
                            || !array_key_exists("b", $a)
                            || !array_key_exists("c", $a)
                            || (!is_string($a["a"]) && !is_int($a["a"]))
                            || (!is_string($a["b"]) && !is_int($a["b"]))
                            || (!is_string($a["c"]) && !is_int($a["c"]))
                        ) {
                            throw new \Exception();
                        }

                        echo $a["a"];
                        echo $a["b"];
                    }',
            ],
             'arrayKeyExistsNegation' => [
                'code' => '<?php
                    function getMethodName(array $data = []): void {
                        if (\array_key_exists("custom_name", $data) && $data["custom_name"] !== null) {
                        }
                        /** @psalm-check-type-exact $data = array<array-key, mixed> */
                    }
                ',
            ],
            'arrayKeyExistsNoSideEffects' => [
                'code' => '<?php
                    function getMethodName(array $ddata = []): void {
                        if (\array_key_exists("redirect", $ddata)) {
                            return;
                        }
                        if (random_int(0, 1)) {
                            $ddata["type"] = "test";
                        }
                        /** @psalm-check-type-exact $ddata = array<array-key, mixed> */
                    }
                ',
            ],
            'arrayKeyExistsTwice' => [
                'code' => '<?php
                    function two(array $a): void {
                        if (!array_key_exists("a", $a) || !(is_string($a["a"]) || is_int($a["a"])) ||
                            !array_key_exists("b", $a) || !(is_string($a["b"]) || is_int($a["b"]))
                        ) {
                            throw new \Exception();
                        }

                        echo $a["a"];
                        echo $a["b"];
                    }',
            ],
            'assertConstantOffsetsInMethod' => [
                'code' => '<?php
                    class C {
                        public const ARR = [
                            "a" => ["foo" => true],
                            "b" => []
                        ];

                        public function bar(string $key): bool {
                            if (!array_key_exists($key, self::ARR) || !array_key_exists("foo", self::ARR[$key])) {
                                return false;
                            }

                            return self::ARR[$key]["foo"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'assertSelfClassConstantOffsetsInFunction' => [
                'code' => '<?php
                    namespace Ns;

                    class C {
                        public const ARR = [
                            "a" => ["foo" => true],
                            "b" => []
                        ];

                        public function bar(?string $key): bool {
                            if ($key === null || !array_key_exists($key, self::ARR) || !array_key_exists("foo", self::ARR[$key])) {
                                return false;
                            }

                            return self::ARR[$key]["foo"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'assertNamedClassConstantOffsetsInFunction' => [
                'code' => '<?php
                    namespace Ns;

                    class C {
                        public const ARR = [
                            "a" => ["foo" => true],
                            "b" => [],
                        ];
                    }

                    function bar(?string $key): bool {
                        if ($key === null || !array_key_exists($key, C::ARR) || !array_key_exists("foo", C::ARR[$key])) {
                            return false;
                        }

                        return C::ARR[$key]["foo"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'possiblyUndefinedArrayAccessWithArrayKeyExists' => [
                'code' => '<?php
                    if (rand(0,1)) {
                      $a = ["a" => 1];
                    } else {
                      $a = [2, 3];
                    }

                    if (array_key_exists(0, $a)) {
                        echo $a[0];
                    }',
            ],
            'arrayKeyExistsShouldNotModifyIntType' => [
                'code' => '<?php
                    class HttpError {
                        const ERRS = [
                            403 => "a",
                            404 => "b",
                            500 => "c"
                        ];
                    }

                    function init(string $code) : string {
                        if (array_key_exists($code, HttpError::ERRS)) {
                            return $code;
                        }

                        return "";
                    }',
            ],
            'arrayKeyExistsWithClassConst' => [
                'code' => '<?php
                    class C {}
                    class D {}

                    class A {
                        const FLAGS = [
                            0 => [C::class => "foo"],
                            1 => [D::class => "bar"],
                        ];

                        private function foo(int $i) : void {
                            if (array_key_exists(C::class, self::FLAGS[$i])) {
                                echo self::FLAGS[$i][C::class];
                            }
                        }
                    }',
            ],
            'constantArrayKeyExistsWithClassConstant' => [
                'code' => '<?php
                    class Foo {
                        public const F = "key";
                    }

                    /** @param array{key?: string} $a */
                    function one(array $a): void {
                        if (array_key_exists(Foo::F, $a)) {
                            echo $a[Foo::F];
                        }
                    }',
            ],
            'arrayKeyExistsWithAConstant' => [
                'code' => '<?php
                    const K = "key";

                    /** @param array{key?: string, other?: int} $a */
                    function f(array $a): string {
                        if (!array_key_exists(K, $a)) {
                            return "";
                        }

                        return $a["key"];
                    }',
            ],
            'arrayKeyExistsWithTheNameOfTheCalledClassAddsNoKey' => [
                'code' => '<?php
                    class A {
                        /**
                         * @param array{key?: string} $a
                         * @return array{key?: string}
                         */
                        public function f(array $a): array {
                            return array_key_exists(static::class, $a) ? $a : [];
                        }
                    }',
            ],
            'arrayKeyExistsWithAConstantOfTheCalledClassOfAKnownValue' => [
                'code' => '<?php
                    final class A {
                        public const K = "key";

                        /** @param array{key?: string, other?: int} $a */
                        public function f(array $a): string {
                            return array_key_exists(static::K, $a) ? $a["key"] . $a[static::K] : "";
                        }
                    }',
            ],
            'assertTypeNarrowedByNestedIsset' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedMethodCall
                     * @psalm-suppress MixedArgument
                     */
                    function foo(array $array = []): void {
                        if (array_key_exists("a", $array)) {
                            echo $array["a"];
                        }

                        if (array_key_exists("b", $array)) {
                            echo $array["b"]->format("Y-m-d");
                        }
                    }',
            ],
            'assertArrayKeyExistsRefinesType' => [
                'code' => '<?php
                    class Foo {
                        public const DAYS = [
                            1 => "mon",
                            2 => "tue",
                            3 => "wed",
                            4 => "thu",
                            5 => "fri",
                            6 => "sat",
                            7 => "sun",
                        ];

                        /** @param key-of<self::DAYS> $dayNum*/
                        private static function doGetDayName(int $dayNum): string {
                            return self::DAYS[$dayNum];
                        }

                        /** @throws LogicException */
                        public static function getDayName(int $dayNum): string {
                            if (! array_key_exists($dayNum, self::DAYS)) {
                                throw new \LogicException();
                            }
                            return self::doGetDayName($dayNum);
                        }
                    }',
            ],
            'arrayKeyExistsInferString' => [
                'code' => '<?php
                    function foo(mixed $file) : string {
                        /** @psalm-suppress MixedArgument */
                        if (array_key_exists($file, ["a" => 1, "b" => 2])) {
                            return $file;
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsComplex' => [
                'code' => '<?php
                    class A {
                        private const MAP = [
                            "a" => 1,
                            "b" => 2,
                            "c" => 3,
                            "d" => 4,
                            "e" => 5,
                            "f" => 6,
                            "g" => 7,
                            "h" => 8,
                            "i" => 9,
                            "j" => 10,
                            "k" => 11,
                        ];

                        public function doWork(string $a): void {
                            if (!array_key_exists($a, self::MAP)) {}
                        }
                    }',
            ],
            'negatedArrayKeyExistsOfAConstantWithAKeyTheVariableCantBe' => [
                'code' => '<?php
                    final class Units {
                        private const PARENTS = ["gram" => ["kilo", "pound"], "kilo" => ["ton"]];

                        /** @return list<string> */
                        public function withoutParent(): array {
                            $roots = [];
                            foreach (self::PARENTS["gram"] as $unit) {
                                if (!array_key_exists($unit, self::PARENTS)) {
                                    /** @psalm-check-type-exact $unit = "pound" */
                                    $roots[] = $unit;
                                } else {
                                    /** @psalm-check-type-exact $unit = "kilo" */
                                }
                            }

                            return $roots;
                        }
                    }',
            ],
            'negatedArrayKeyExistsOfIntKeysTheVariableCantBe' => [
                'code' => '<?php
                    const NAMES = [1 => "a", 5 => "b"];

                    /** @param 5|7 $key */
                    function ints(int $key): void {
                        if (!array_key_exists($key, NAMES)) {
                            /** @psalm-check-type-exact $key = 7 */
                        }
                    }

                    /** @param 5|"x" $key */
                    function intOrString(int|string $key): void {
                        if (!array_key_exists($key, NAMES)) {
                            /** @psalm-check-type-exact $key = "x" */
                        } else {
                            /** @psalm-check-type-exact $key = 5 */
                        }
                    }

                    /** @param "5"|"x" $key */
                    function numericString(string $key): void {
                        if (!array_key_exists($key, NAMES)) {
                            /** @psalm-check-type-exact $key = "x" */
                        } else {
                            /** @psalm-check-type-exact $key = "5" */
                        }
                    }

                    /** @param int<3, 9> $key */
                    function intRange(int $key): void {
                        if (!array_key_exists($key, NAMES)) {
                            /** @psalm-check-type-exact $key = int<3, 4>|int<6, 9> */
                        } else {
                            /** @psalm-check-type-exact $key = 5 */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'negatedArrayKeyExistsOfANullableKey' => [
                'code' => '<?php
                    /** @param 5|7|null $key */
                    function f(?int $key): void {
                        if (!array_key_exists($key, [1 => "a", 5 => "b"])) {
                            /** @psalm-check-type-exact $key = 7|null */
                        } else {
                            /** @psalm-check-type-exact $key = 5 */
                        }
                    }

                    function g(?int $key): void {
                        if (array_key_exists($key, [0 => "a", 5 => "b"])) {
                            /** @psalm-check-type-exact $key = 0|5 */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArgument'],
            ],
            'negatedArrayKeyExistsOfATemplateWithAKeyItCantBe' => [
                'code' => '<?php
                    /**
                     * @template T of "kilo"|"pound"
                     * @param T $unit
                     */
                    function f(string $unit): void {
                        if (!array_key_exists($unit, ["gram" => 1, "kilo" => 2])) {
                            echo $unit;
                        }
                    }',
            ],
            'arrayKeyExistsOfAClassStringKeepsTheNamesOfNoKnownClass' => [
                'code' => '<?php
                    final class Bar {}
                    final class Foo {}

                    /** @param class-string $class */
                    function ofClassString(string $class): void {
                        if (array_key_exists($class, ["foo" => 1, "Bar" => 2, "Unknown" => 3])) {
                            /** @psalm-check-type-exact $class = "Bar"|"Unknown"|"foo" */
                        }
                    }

                    /**
                     * @template T of class-string
                     * @param T $class
                     */
                    function ofTemplate(string $class): void {
                        if (array_key_exists($class, ["foo" => 1, "Bar" => 2])) {
                            if ($class === "foo") {}
                        }
                    }',
            ],
            'arrayKeyExistsAfterAConditionThatExcludesOneOfTheKeys' => [
                'code' => '<?php
                    /** @param "gram"|"kilo"|"pound" $unit */
                    function f(string $unit): void {
                        if ($unit !== "gram" && array_key_exists($unit, ["gram" => 1, "kilo" => 2])) {
                            /** @psalm-check-type-exact $unit = "kilo" */
                        } else {
                            /** @psalm-check-type-exact $unit = "gram"|"pound" */
                        }
                    }',
            ],
            'arrayKeyExistsOfAVariableALoopChanges' => [
                'code' => '<?php
                    function f(): void {
                        $unit = "kilo";
                        while (array_key_exists($unit, ["gram" => "pound", "kilo" => "gram"])) {
                            /** @psalm-check-type-exact $unit = "gram"|"kilo" */;
                            $unit = $unit === "kilo" ? "gram" : "pound";
                        }
                        /** @psalm-check-type-exact $unit = "pound" */
                    }',
            ],
            'arrayKeyExistsAccess' => [
                'code' => '<?php
                    /** @param array<int, string> $arr */
                    function foo(array $arr) : void {
                        if (array_key_exists(1, $arr)) {
                            $a = ($arr[1] === "b") ? true : false;
                        }
                    }',
            ],
            'arrayKeyExistsVariable' => [
                'code' => '<?php
                    class pony
                    {
                    }
                    /**
                     * @param array{0?: string, test?: string, pony?: string} $params
                     * @return string|null
                     */
                    function a(array $params = [])
                    {
                        foreach ([0, "test", pony::class] as $key) {
                            if (\array_key_exists($key, $params)) {
                                return $params[$key];
                            }
                        }
                    }',
            ],
            'noCrashOnArrayKeyExistsBracket' => [
                'code' => '<?php
                    class MyCollection {
                        /**
                         * @param int $commenter
                         * @param int $numToGet
                         * @return int[]
                         */
                        public function getPosters($commenter, $numToGet=10) {
                            $posters = array();
                            $count = 0;
                            $a = new ArrayObject([[1234]]);
                            $iter = $a->getIterator();
                            while ($iter->valid() && $count < $numToGet) {
                                $value = $iter->current();
                                if ($value[0] != $commenter) {
                                    if (!array_key_exists($value[0], $posters)) {
                                        $posters[$value[0]] = 1;
                                        $count++;
                                    }
                                }
                                $iter->next();
                            }
                            return array_keys($posters);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedArrayAccess', 'MixedAssignment', 'MixedArrayOffset',
                    'MixedArgument', 'PossiblyNullArrayAccess', 'PossiblyNullArgument',
                    'PossiblyNullArrayOffset', 'InvalidReturnStatement', 'InvalidReturnType',
                ],
            ],
            'arrayKeyExistsTwoVars' => [
                'code' => '<?php
                    /**
                     * @param array{a: string, b: string, c?: string} $info
                     */
                    function getReason(array $info, string $key, string $value): bool {
                        if (array_key_exists($key, $info) && $info[$key] === $value) {
                            return true;
                        }

                        return false;
                    }',
            ],
            'allowIntKeysToo' => [
                'code' => '<?php
                    /**
                     * @param array<1|2|3, string> $arr
                     * @return 1|2|3
                     */
                    function checkArrayKeyExistsInt(array $arr, int $int): int
                    {
                        if (array_key_exists($int, $arr)) {
                            return $int;
                        }

                        return 1;
                    }',
            ],
            'comparesStringAndAllIntKeysCorrectly' => [
                'code' => '<?php
                    /**
                     * @param array<1|2|3, string> $arr
                     * @return bool
                     */
                    function checkArrayKeyExistsComparison(array $arr, string $key): bool
                    {
                        if (array_key_exists($key, $arr)) {
                            return true;
                        }
                        return false;
                    }',
            ],
            'comparesStringAndAllIntKeysCorrectlyNegated' => [
                'code' => '<?php
                    /**
                     * @param array<1|2|3, string> $arr
                     * @return bool
                     */
                    function checkArrayKeyExistsComparisonNegated(array $arr, string $key): bool
                    {
                        if (!array_key_exists($key, $arr)) {
                            return false;
                        }
                        return true;
                    }',
            ],
            'arrayKeyExistsAssertBothWays' => [
                'code' => '<?php
                    class a {
                        const STATE_A = 0;
                        const STATE_B = 1;
                        const STATE_C = 2;
                        /**
                         * @return array<self::STATE_*, non-empty-string>
                         * @psalm-pure
                         */
                        public static function getStateLabels(): array {
                            return [
                                self::STATE_A => "A",
                                self::STATE_B => "B",
                                self::STATE_C => "C",
                            ];
                        }
                        /**
                         * @param self::STATE_* $state
                         */
                        public static function getStateLabelIf(int $state): string {
                            $states = self::getStateLabels();
                            if (array_key_exists($state, $states)) {
                                return $states[$state];
                            }
                            return "";
                        }
                    }',
            ],
            'arrayKeyExistsComplex2' => [
                'code' => '<?php
                            /** @var array{
                             *			address_components: list<array{
                             *				long_name: string,
                             *				short_name: string,
                             *				types: list<("accounting"|"administrative_area_level_1"|"administrative_area_level_2"|"administrative_area_level_3"|
                             *		"administrative_area_level_4"|"administrative_area_level_5"|"airport"|"amusement_park"|"art_gallery"|"bar"|"bus_station"|"cafe"|
                             *		"campground"|"car_rental"|"cemetery"|"colloquial_area"|"continent"|"country"|"courthouse"|"embassy"|"establishment"|"finance"|
                             *		"floor"|"food"|"funeral_home"|"general_contractor"|"gym"|"health"|"hospital"|"intersection"|"lawyer"|"light_rail_station"|
                             *		"local_government_office"|"locality"|"lodging"|"moving_company"|"museum"|"natural_feature"|"neighborhood"|"night_club"|"park"|
                             *		"parking"|"plus_code"|"point_of_interest"|"police"|"political"|"post_box"|"post_office"|"postal_code"|"postal_code_prefix"|
                             *		"postal_code_suffix"|"postal_town"|"premise"|"real_estate_agency"|"restaurant"|"route"|"rv_park"|"school"|"spa"|"storage"|"store"|
                             *		"street_address"|"street_number"|"sublocality"|"sublocality_level_1"|"sublocality_level_2"|"sublocality_level_3"|
                             *		"sublocality_level_4"|"sublocality_level_5"|"subpremise"|"subway_station"|"tourist_attraction"|"town_square"|"train_station"|
                             *		"transit_station"|"travel_agency"|"university"|"ward"|"zoo")>
                             *			}>,
                             *			formatted_address: string,
                             *			geometry: array{
                             *				location: array{ lat: float, lng: float },
                             *				location_type: string,
                             *				viewport: array{
                             *					northeast: array{ lat: float, lng: float },
                             *					southwest: array{ lat: float, lng: float }
                             *				}
                             *			},
                             *			partial_match: bool,
                             *			types: list<string>
                             * }
                             */
                            $data = [];
                            $cmp = [];
                            foreach ($data["address_components"] as $component) {
                                foreach ($component["types"] as $type) {
                                    $cmp[$type] = $component["long_name"];
                                }
                            }

                            if (!\array_key_exists("locality", $cmp)) {
                                $cmp["locality"] = "";
                            }

                            if (!\array_key_exists("administrative_area_level_1", $cmp)) {
                                $cmp["administrative_area_level_1"] = "";
                            }
                            if ($cmp["administrative_area_level_1"] === "test") {
                                $cmp["administrative_area_level_1"] = "";
                            }',
            ],
            'arrayKeyExistsPoorPerformance' => [
                'code' => '<?php
                    class A {
                        private const CRITICAL_ERRORS = [
                            "category" => [],
                            "name" => [],
                            "geo" => [],
                            "city" => [],
                            "url" => [],
                            "comment_critical" => [],
                            "place" => [],
                            "price" => [],
                            "robot_error" => [],
                            "manual" => [],
                            "contacts" => [],
                            "not_confirmed_by_other_source" => [],
                        ];


                        public function isCriticalError(int|string $key): bool {
                            if (!\array_key_exists($key, A::CRITICAL_ERRORS)) {
                                return false;
                            }

                            return true;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keyExistsAsAliasForArrayKeyExists' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, string> $arr
                     */
                    function foo(array $arr): void {
                        if (key_exists("a", $arr)) {
                            echo $arr["a"];
                        }
                    }
                PHP,
            ],
            'arrayKeyExistsNegatedAssignInForeachOverLiterals' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function a(): array {
                        $greetings = [];
                        foreach (["a", "b"] as $text) {
                            if (!\array_key_exists($text, $greetings)) {
                                $greetings[$text] = 123;
                            }
                        }
                        return $greetings;
                    }',
            ],
            'arrayKeyExistsOfAUnionOfLiteralKeysDoesNotRequireEachKey' => [
                'code' => '<?php
                    /**
                     * @param array{foo?: "hello", bar?: "world"} $optionalKeys
                     * @param "foo"|"bar"|"baz" $key
                     */
                    function stringKeys(array $optionalKeys, string $key): void {
                        if (array_key_exists($key, $optionalKeys)) {
                            /** @psalm-check-type-exact $optionalKeys = array{bar?: \'world\', baz?: \'hello\'|\'world\', foo?: \'hello\'} */;
                        }
                    }

                    /**
                     * @param array{1?: "a", 2?: "b"} $optionalKeys
                     * @param 1|2 $key
                     */
                    function intKeys(array $optionalKeys, int $key): void {
                        if (array_key_exists($key, $optionalKeys)) {
                            /** @psalm-check-type-exact $optionalKeys = array{1: \'a\', 2?: \'b\'}|array{1?: \'a\', 2: \'b\'} */;
                        }
                    }',
            ],
            'arrayKeyExistsOfASingleLiteralKeyRequiresIt' => [
                'code' => '<?php
                    /**
                     * @param array{foo?: "hello", bar?: "world"} $optionalKeys
                     * @param "foo" $key
                     */
                    function stringKey(array $optionalKeys, string $key): void {
                        if (array_key_exists($key, $optionalKeys)) {
                            /** @psalm-check-type-exact $optionalKeys = array{bar?: \'world\', foo: \'hello\'} */;
                        }
                    }

                    /**
                     * @param array{1?: "a", 2?: "b"} $optionalKeys
                     * @param 2 $key
                     */
                    function intKey(array $optionalKeys, int $key): void {
                        if (array_key_exists($key, $optionalKeys)) {
                            /** @psalm-check-type-exact $optionalKeys = array{1?: \'a\', 2: \'b\'} */;
                        }
                    }',
            ],
            'arrayKeyExistsOfAKeyAnUnsealedShapeDoesNotListKeepsTheShapeAfterTheIf' => [
                'code' => '<?php
                    function g(): array { return []; }

                    /** @var array{foo: string, ...} $a */
                    $a = g();
                    if (array_key_exists("bar", $a) && $a["bar"] === true) {}
                    $after = $a;
                    if (array_key_exists("bar", $a) && $a["bar"] === false) {}',
                'assertions' => [
                    '$after===' => 'array{foo: string, ...<array-key, mixed>}',
                ],
            ],
            'arrayKeyExistsOfAKeyASealedShapeDoesNotListDoesNotAddItAfterTheIf' => [
                'code' => '<?php
                    function g(): array { return []; }

                    /** @var array{foo: string} $a */
                    $a = g();
                    if (array_key_exists("bar", $a) && is_string($a["bar"])) {}
                    $after = $a;',
                'assertions' => [
                    '$after===' => 'array{foo: string}',
                ],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'arrayKeyExistsOfAnOptionalKeyOfASealedShape' => [
                'code' => '<?php
                    /** @param array{foo: string, bar?: bool} $a */
                    function f(array $a): void {
                        if (array_key_exists("bar", $a) && $a["bar"] === true) {}
                        if (array_key_exists("bar", $a) && $a["bar"] === false) {}
                        if (!array_key_exists("bar", $a)) {}
                    }',
            ],
            'arrayKeyExistsOfAKeyOneShapeOfAUnionLists' => [
                'code' => '<?php
                    /** @param array{a: int}|array{b: string} $x */
                    function f(array $x): string {
                        if (array_key_exists("b", $x)) {
                            return $x["b"];
                        }
                        return "";
                    }',
            ],
            'arrayKeyExistsOfAKeyAnAssertionOfTheSameCheckAdds' => [
                'code' => '<?php
                    /**
                     * @psalm-assert-if-true array{bar: int} $a
                     */
                    function hasBar(array $a): bool {
                        return isset($a["bar"]) && is_int($a["bar"]);
                    }

                    /** @param array{foo: string} $a */
                    function f(array $a): int {
                        assert(hasBar($a) && array_key_exists("bar", $a));
                        return $a["bar"];
                    }',
            ],
            'arrayKeyExistsOfAVariableKeyOfASealedShape' => [
                'code' => '<?php
                    /** @param array{foo: string} $a */
                    function f(array $a, string $k): void {
                        if (array_key_exists($k, $a)) {}
                    }',
            ],
            'arrayKeyExistsOfAKeyALoopAddsLater' => [
                'code' => '<?php
                    $a = ["foo" => 0];
                    foreach ([1, 2] as $i) {
                        if (array_key_exists("bar", $a)) {
                            echo $a["bar"];
                        }
                        $a["bar"] = $i;
                    }',
            ],
            'arrayKeyExistsOfAKeyATemplatedShapeDoesNotList' => [
                'code' => '<?php
                    /**
                     * @template T of array{foo: string}
                     * @param T $a
                     */
                    function f(array $a): void {
                        if (array_key_exists("bar", $a)) {}
                    }',
            ],
            'arrayKeyExistsRemovesNullFromANullableArray' => [
                'code' => '<?php
                    /** @return array<string, list<string>>|null */
                    function config(): ?array {
                        return random_int(0, 1) === 1 ? ["SN" => ["a"]] : null;
                    }

                    function hasSn(string $sn): bool {
                        $cfg = config();
                        /** @psalm-suppress PossiblyNullArgument */
                        if (array_key_exists("SN", $cfg)) {
                            /** @psalm-check-type-exact $cfg = array{SN: list<string>, ...<string, list<string>>} */;
                            return in_array($sn, $cfg["SN"], true);
                        }

                        return false;
                    }',
            ],
            'arrayKeyExistsRemovesFalseAndNullFromTheArray' => [
                'code' => '<?php
                    /**
                     * @param array{SN?: int}|false|null $cfg
                     * @psalm-suppress PossiblyNullArgument
                     * @psalm-suppress PossiblyFalseArgument
                     */
                    function f($cfg): void {
                        if (key_exists("SN", $cfg)) {
                            /** @psalm-check-type-exact $cfg = array{SN: int} */;
                        }
                    }',
            ],
            'arrayKeyExistsOfAVariableKeyMakesTheArrayNonEmpty' => [
                'code' => '<?php
                    /**
                     * @param array<string, int>|null $cfg
                     * @psalm-suppress PossiblyNullArgument
                     */
                    function f(?array $cfg, string $key): void {
                        if (array_key_exists($key, $cfg)) {
                            /** @psalm-check-type-exact $cfg = non-empty-array<string, int> */;
                        }
                    }

                    /** @param array<string, int> $cfg */
                    function g(array $cfg, string $key): void {
                        if (array_key_exists($key, $cfg)) {
                            /** @psalm-check-type-exact $cfg = non-empty-array<string, int> */;
                        }
                    }',
            ],
            'arrayKeyExistsOfACallMakesTheArrayNonEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    function getKey(): string {
                        return strtoupper("a");
                    }
                    /** @return array<string, int> */
                    function getItems(): array {
                        return [];
                    }

                    $items = getItems();
                    $set = array_key_exists(getKey(), $items) ? $items : null;
                    $not_set = array_key_exists(getKey(), $items) ? null : $items;
                    PHP,
                'assertions' => [
                    '$set===' => 'non-empty-array<string, int>|null',
                    '$not_set===' => 'array<string, int>|null',
                ],
            ],
            'arrayKeyExistsRemovesNullFromANestedArrayAndAPropertyArray' => [
                'code' => '<?php
                    /**
                     * @param array{a?: array<string, int>|null} $x
                     * @psalm-suppress PossiblyUndefinedArrayOffset
                     * @psalm-suppress PossiblyNullArgument
                     */
                    function f(array $x): void {
                        if (array_key_exists("SN", $x["a"])) {
                            /** @psalm-check-type-exact $x = array{a: array{SN: int, ...<string, int>}} */;
                        }
                    }

                    final class C {
                        /** @var array<string, int>|null */
                        public ?array $p = null;

                        /** @psalm-suppress PossiblyNullArgument */
                        public function m(): void {
                            if (array_key_exists("SN", $this->p)) {
                                /** @psalm-check-type-exact $this->p = array{SN: int, ...<string, int>} */;
                            }
                        }
                    }',
            ],
            'arrayKeyExistsKeepsNullWhereItIsFalseOrOred' => [
                'code' => '<?php
                    /**
                     * @param array<string, int>|null $cfg
                     * @psalm-suppress PossiblyNullArgument
                     */
                    function f(?array $cfg): void {
                        if (!array_key_exists("SN", $cfg)) {
                            /** @psalm-check-type-exact $cfg = array<string, int>|null */;
                        }

                        if (array_key_exists("SN", $cfg) || rand(0, 1)) {
                            /** @psalm-check-type-exact $cfg = array<string, int>|null */;
                        }
                    }',
            ],
            'arrayKeyExistsMakesAnOffsetOfUnknownTypeAnArray' => [
                'code' => '<?php
                    function f(array $content): void {
                        /** @psalm-suppress MixedArgument */
                        if (!array_key_exists("_defaults", $content["services"])) {
                            return;
                        }

                        /** @psalm-check-type-exact $content = array{services: array{_defaults: mixed, ...<array-key, mixed>}, ...<array-key, mixed>} */;
                        $defaults = $content["services"]["_defaults"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsMakesAnOffsetOfUnknownTypeArrayAccessibleBeforePhp8' => [
                'code' => '<?php
                    function f(array $content): void {
                        /** @psalm-suppress MixedArgument */
                        if (!array_key_exists("_defaults", $content["services"])) {
                            return;
                        }

                        /** @psalm-check-type-exact $content = array{services: ArrayAccess|array{_defaults: mixed, ...<array-key, mixed>}, ...<array-key, mixed>} */;
                        $defaults = $content["services"]["_defaults"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '7.4',
            ],
            'arrayKeyExistsOfAnIntOrVariableKeyMakesAnOffsetOfUnknownTypeArrayAccessibleBeforePhp8' => [
                'code' => '<?php
                    /** @psalm-suppress MixedArgument */
                    function f(array $a, string $key): void {
                        if (!array_key_exists(3, $a["x"]) || !array_key_exists($key, $a["y"])) {
                            return;
                        }

                        /** @psalm-check-type-exact $a = array{x: ArrayAccess|array{3: mixed, ...<array-key, mixed>}, y: ArrayAccess|non-empty-array<array-key, mixed>, ...<array-key, mixed>} */;
                        echo (string) $a["x"][3];
                        echo (string) $a["y"][$key];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'issetAfterAFailedArrayKeyExistsCheckStillMakesAMixedArrayAccessible' => [
                'code' => '<?php
                    /**
                     * @param mixed $config
                     * @psalm-suppress MixedArgument
                     */
                    function f($config): void {
                        if (array_key_exists("driver", $config) && $config["driver"] === null) {
                            return;
                        }

                        if (isset($config["driver"]) && $config["driver"] === "file") {
                            echo (string) $config["path"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsLeavesAnOffsetThatCanOnlyBeNullAsItIs' => [
                'code' => '<?php
                    /** @param list<string> $rows */
                    function f(array $rows): void {
                        $u = ["x" => null];
                        foreach ($rows as $_) {
                            /** @psalm-suppress PossiblyNullArgument */
                            if (array_key_exists("a", $u["x"])) {
                                echo "y";
                            } else {
                                $u["x"] = ["a" => 1];
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsKeepsTheTemplateOfTheArrayAnOffsetIsIn' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /**
                     * @template T of array<string, array<string, int>>
                     * @param T $t
                     */
                    function f(array $t): void {
                        if (array_key_exists("k", $t["a"])) {
                            takesInt($t["a"]["k"]);
                        }

                        if (isset($t["a"]["k"])) {
                            takesInt($t["a"]["k"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsKeepsTheOffsetsOfANonEmptyArray' => [
                'code' => '<?php
                    function f(array &$variables, bool $b): void {
                        $variables["image"] = ["#theme" => "image"];
                        if ($b) {
                            $variables["image"]["#uri"] = "x";
                        } else {
                            $variables["image"]["#uri"] = "y";
                        }

                        if (array_key_exists("alt", $variables)) {
                            $variables["image"]["#alt"] = (string) $variables["alt"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsOnTheRightOfAnOrDoesNotReportTheNegatedLeft' => [
                'code' => '<?php
                    /** @param bool|list<string>|array{fields: list<string>} $facets */
                    function f($facets): bool {
                        return $facets === true || (is_array($facets) && array_key_exists("fields", $facets));
                    }

                    function g(bool|array $x): bool {
                        return $x === true || (is_array($x) && array_key_exists("a", $x));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetMakesATemplateOfAnyTypeArrayAccessible' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $t
                     */
                    function f($t): void {
                        if (isset($t["a"])) {
                            echo (string) $t["a"];
                        }

                        echo (string) ($t["z"] ?? 1);
                    }',
            ],
            'arrayKeyExistsLeavesAnOffsetOfAnArrayAccessAsItIs' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, array<string, int>> $o */
                    function f(ArrayAccess $o): void {
                        if (array_key_exists("k", $o["a"])) {
                            $w = $o["a"];
                            /** @psalm-check-type-exact $w = array<string, int>|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsRemovesAStringFromAnOffsetBeforePhp8' => [
                'code' => '<?php
                    /** @param array<string, array<string, int>|string> $o */
                    function f(array $o): void {
                        /** @psalm-suppress PossiblyInvalidArgument */
                        if (array_key_exists("k", $o["a"])) {
                            /** @psalm-check-type-exact $o = array{a: array{k: int, ...<string, int>}, ...<string, array<string, int>|string>} */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayKeyExistsKeepsTheTypeOfANestedArrayFilledInALoop' => [
                'code' => '<?php
                    /** @param list<list<string>> $rows */
                    function f(array $rows): void {
                        $unmerged = [];
                        foreach ($rows as $i => $row) {
                            foreach ($row as $j => $_) {
                                if (!array_key_exists($i, $unmerged) || !array_key_exists($j, $unmerged[$i])) {
                                    $unmerged[$i][$j] = ["a"];
                                }
                                $unmerged[$i][$j][] = "b";
                            }
                        }
                        /** @psalm-check-type-exact $unmerged = array<int<0, max>, non-empty-array<int<0, max>, list{0: "a"|"b", 1?: "b", ...<"b">}>> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsKeepsTheTypeOfANestedArrayFilledInALoopBeforePhp8' => [
                'code' => '<?php
                    /** @param list<list<string>> $rows */
                    function f(array $rows): void {
                        $unmerged = [];
                        foreach ($rows as $i => $row) {
                            foreach ($row as $j => $_) {
                                if (!array_key_exists($i, $unmerged) || !array_key_exists($j, $unmerged[$i])) {
                                    $unmerged[$i][$j] = ["a"];
                                }
                                $unmerged[$i][$j][] = "b";
                            }
                        }
                        /** @psalm-check-type-exact $unmerged = array<int<0, max>, non-empty-array<int<0, max>, list{0: "a"|"b", 1?: "b", ...<"b">}>> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayKeyExistsKeepsTheKnownTypeOfANestedArrayBeforePhp8' => [
                'code' => '<?php
                    /** @param array<int, array<int, list<string>>> $a */
                    function f(array $a, int $i, int $j): void {
                        if (!array_key_exists($i, $a) || !array_key_exists($j, $a[$i])) {
                            return;
                        }

                        /** @psalm-check-type-exact $a = non-empty-array<int, array<int, list<string>>> */;
                        $a[$i][$j][] = "x";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayKeyExistsMakesAnArrayOrArrayAccessAnArrayFromPhp8' => [
                'code' => '<?php
                    /**
                     * @param array<string, int>|ArrayAccess<string, int> $a
                     */
                    function f($a): void {
                        if (array_key_exists("k", $a)) {
                            /** @psalm-check-type-exact $a = array{k: int, ...<string, int>} */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArgument'],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsKeepsAnArrayAccessOfAKnownTypeBeforePhp8' => [
                'code' => '<?php
                    /**
                     * @param array<string, int>|ArrayAccess<string, int> $a
                     */
                    function f($a): void {
                        if (array_key_exists("k", $a)) {
                            /** @psalm-check-type-exact $a = ArrayAccess<string, int>|array{k: int, ...<string, int>} */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArgument'],
                'php_version' => '7.4',
            ],
            'arrayKeyExistsRemovesNullAfterANegatedCheck' => [
                'code' => '<?php
                    /**
                     * @param array<string, int>|null $a
                     * @psalm-suppress PossiblyNullArgument
                     */
                    function f(?array $a): int {
                        if (!array_key_exists("x", $a)) {
                            return 0;
                        }

                        /** @psalm-check-type-exact $a = array{x: int, ...<string, int>} */;
                        return $a["x"];
                    }

                    /**
                     * @param array<string, int>|null $a
                     * @psalm-suppress PossiblyNullArgument
                     */
                    function g(?array $a): int {
                        if (!array_key_exists("x", $a)) {
                            return 0;
                        } else {
                            /** @psalm-check-type-exact $a = array{x: int, ...<string, int>} */;
                            return $a["x"];
                        }
                    }',
            ],
            'arrayKeyExistsAfterNegatedIssetOfAnOptionalNullableKeyLeavesNull' => [
                'code' => '<?php
                    /** @param array{b?: ?string} $a */
                    function f(array $a): void {
                        if (!isset($a["b"]) && array_key_exists("b", $a)) {
                            /** @psalm-check-type-exact $a = array{b: null} */;
                            $b = $a["b"];
                            /** @psalm-check-type-exact $b = null */;
                        }
                    }

                    /** @param array{b?: ?string} $a */
                    function g(array $a): void {
                        if (array_key_exists("b", $a) && !isset($a["b"])) {
                            $b = $a["b"];
                            /** @psalm-check-type-exact $b = null */;
                        }
                    }

                    /** @param array{x: array{b?: ?int}} $a */
                    function j(array $a): void {
                        if (!isset($a["x"]["b"]) && array_key_exists("b", $a["x"])) {
                            $b = $a["x"]["b"];
                            /** @psalm-check-type-exact $b = null */;
                        }
                    }

                    /** @param array{b?: ?string} $a */
                    function i(array $a): void {
                        if (isset($a["b"]) || !array_key_exists("b", $a)) {
                            return;
                        }

                        $b = $a["b"];
                        /** @psalm-check-type-exact $b = null */;
                    }

                    /** @param array{b?: ?string} $a */
                    function k(array $a): void {
                        if (!isset($a["b"])) {
                            /** @psalm-check-type-exact $a = array{b?: null} */;
                        }
                    }

                    /** @param array{b?: ?string} $a */
                    function l(array $a): void {
                        if (!isset($a["b"]) || $a["b"] === "ok") {
                            if (array_key_exists("b", $a)) {
                                $x = $a["b"];
                                /** @psalm-check-type-exact $x = \'ok\'|null */;
                            }
                        }
                    }',
            ],
            'mixedOffsetMayBeNullAfterANegatedIssetAndATypeCheck' => [
                'code' => '<?php
                    /** @param array<string, mixed> $query */
                    function describeLimit(array $query): string
                    {
                        if (isset($query["limit"]) && !is_int($query["limit"])) {
                            return "invalid";
                        }

                        if (array_key_exists("limit", $query)) {
                            return $query["limit"] === null ? "unlimited" : "limited";
                        }

                        return "default";
                    }',
            ],
            'mixedOffsetOfAnyArrayMayBeNullAfterANegatedIssetAndATypeCheck' => [
                'code' => '<?php
                    /** @param non-empty-array<string, mixed> $a */
                    function ofANonEmptyArray(array $a): void {
                        if (isset($a["k"]) && !is_int($a["k"])) {
                            return;
                        }
                        if (array_key_exists("k", $a)) {
                            $v = $a["k"];
                            /** @psalm-check-type-exact $v = int|null */;
                        }
                    }

                    /** @param array{k?: mixed} $a */
                    function ofAShape(array $a): void {
                        if (isset($a["k"]) && !is_int($a["k"])) {
                            return;
                        }
                        if (array_key_exists("k", $a)) {
                            $v = $a["k"];
                            /** @psalm-check-type-exact $v = int|null */;
                        }
                    }

                    /** @param array{a: array<string, mixed>} $a */
                    function ofANestedArray(array $a): void {
                        if (isset($a["a"]["k"]) && !is_int($a["a"]["k"])) {
                            return;
                        }
                        if (array_key_exists("k", $a["a"])) {
                            $v = $a["a"]["k"];
                            /** @psalm-check-type-exact $v = int|null */;
                        }
                    }

                    /** @param array<string, mixed> $a */
                    function underAnUnknownKey(array $a, string $k): void {
                        if (isset($a[$k]) && !is_int($a[$k])) {
                            return;
                        }
                        if (array_key_exists($k, $a)) {
                            $v = $a[$k];
                            /** @psalm-check-type-exact $v = int|null */;
                        }
                    }',
            ],
            'templateOffsetMayBeNullAfterANegatedIssetAndATypeCheck' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array<string, T> $a
                     */
                    function f(array $a): string {
                        if (isset($a["k"]) && !is_int($a["k"])) {
                            return "invalid";
                        }
                        if (array_key_exists("k", $a)) {
                            return $a["k"] === null ? "null" : "int";
                        }

                        return "missing";
                    }',
            ],
            'notNullOffsetIsNotNullAfterANegatedIssetAndATypeCheck' => [
                'code' => '<?php
                    /** @param array<string, int|string> $a */
                    function f(array $a): void {
                        if (isset($a["k"]) && !is_int($a["k"])) {
                            return;
                        }
                        if (array_key_exists("k", $a)) {
                            $v = $a["k"];
                            /** @psalm-check-type-exact $v = int */;
                        }
                    }',
            ],
            'arrayKeyExistsAfterNegatedIssetOfAMixedOffsetLeavesNull' => [
                'code' => '<?php
                    /** @param array<string, mixed> $a */
                    function f(array $a): void {
                        if (!isset($a["k"]) && array_key_exists("k", $a)) {
                            $v = $a["k"];
                            /** @psalm-check-type-exact $v = null */;
                        }
                    }

                    /** @param array<string, mixed> $a */
                    function g(array $a): void {
                        if (!isset($a["k"])) {
                            if (array_key_exists("k", $a)) {
                                $v = $a["k"];
                                /** @psalm-check-type-exact $v = null */;
                            }
                        }
                    }',
            ],
            'issetOfAMixedOffsetLeavesTheArrayAsItWasAfterTheBranches' => [
                'code' => '<?php
                    /**
                     * @param array<string, mixed> $a
                     * @return mixed
                     */
                    function f(array $a) {
                        if (isset($a["x"])) {}
                        /** @psalm-check-type-exact $a = array<string, mixed> */;
                        return $a["x"];
                    }

                    /**
                     * @param array<string, mixed> $a
                     * @return mixed
                     */
                    function g(array $a) {
                        if (isset($a["x"]) && is_int($a["x"])) {}
                        /** @psalm-check-type-exact $a = array<string, mixed> */;
                        return $a["x"];
                    }',
            ],
            'issetOfAnOffsetOfAGenericArrayKeepsNoNullInTheOtherBranch' => [
                'code' => '<?php
                    /** @param array<string, ?int> $a */
                    function f(array $a): ?int {
                        if (isset($a["x"])) {}
                        return $a["x"];
                    }',
            ],
            'issetOfAnOffsetOfAGenericArrayOfANullableTemplateKeepsNoNullInTheOtherBranch' => [
                'code' => '<?php
                    /**
                     * @template T of ?int
                     * @param array<string, T> $a
                     * @return T|null
                     */
                    function f(array $a) {
                        if (isset($a["x"])) {}
                        return $a["x"];
                    }',
            ],
            'notSetOffsetOfAGenericArrayOfNullableValuesCanHoldNull' => [
                'code' => '<?php
                    /** @param array<string, ?int> $a */
                    function f(array $a): ?int {
                        if (!isset($a["k"]) && array_key_exists("k", $a)) {
                            $v = $a["k"];
                            /** @psalm-check-type-exact $v = null */;
                            return $v;
                        }

                        return 1;
                    }

                    /**
                     * @template T of int|null
                     * @param array<string, T> $a
                     */
                    function ofATemplate(array $a): ?int {
                        if (!isset($a["k"]) && array_key_exists("k", $a)) {
                            $v = $a["k"];
                            /** @psalm-check-type-exact $v = null */;
                            return $v;
                        }

                        return 1;
                    }',
            ],
            'notSetOffsetOfAGenericArrayReadBeforeCanHoldOnlyNullWhereItExists' => [
                'code' => '<?php
                    /** @param array<string, ?int> $a */
                    function inIf(array $a): ?int {
                        $seen = $a["k"];

                        if (!isset($a["k"])) {
                            if (array_key_exists("k", $a)) {
                                $v = $a["k"];
                                /** @psalm-check-type-exact $v = null */;
                            }
                        }

                        return $seen;
                    }

                    /** @param array<string, ?int> $a */
                    function inElse(array $a): ?int {
                        $seen = $a["k"];

                        if (!isset($a["k"])) {
                            if (!array_key_exists("k", $a)) {
                                return null;
                            } else {
                                $v = $a["k"];
                                /** @psalm-check-type-exact $v = null */;
                            }
                        }

                        return $seen;
                    }

                    /** @param array<string, ?int> $a */
                    function inElseif(array $a): ?int {
                        $seen = $a["k"];

                        if (!isset($a["k"])) {
                            if (rand(0, 1)) {
                            } elseif (array_key_exists("k", $a)) {
                                $v = $a["k"];
                                /** @psalm-check-type-exact $v = null */;
                            }
                        }

                        return $seen;
                    }',
            ],
            'notSetOffsetOfAPropertyANestedArrayOrAVariableKeyCanHoldOnlyNullWhereItExists' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, ?int> */
                        public array $a = [];

                        public function prop(): ?int {
                            $seen = $this->a["k"];

                            if (!isset($this->a["k"])) {
                                if (array_key_exists("k", $this->a)) {
                                    $v = $this->a["k"];
                                    /** @psalm-check-type-exact $v = null */;
                                }
                            }

                            return $seen;
                        }
                    }

                    /** @param array<string, array<string, ?int>> $a */
                    function nested(array $a): ?int {
                        $seen = $a["x"]["k"];

                        if (!isset($a["x"]["k"])) {
                            if (isset($a["x"]) && array_key_exists("k", $a["x"])) {
                                $v = $a["x"]["k"];
                                /** @psalm-check-type-exact $v = null */;
                            }
                        }

                        return $seen;
                    }

                    /** @param array<string, ?int> $a */
                    function variableKey(array $a, string $k, string $other): ?int {
                        $seen = $a[$other];

                        if (!isset($a[$k])) {
                            if (array_key_exists($k, $a)) {
                                $v = $a[$k];
                                /** @psalm-check-type-exact $v = null */;
                                $w = $a[$other];
                                /** @psalm-check-type-exact $w = int|null */;
                            }
                        }

                        return $seen;
                    }

                    /** @param array<string, null> $a */
                    function ofNulls(array $a): ?string {
                        if ($a["k"] === null) {
                            /** @psalm-check-type-exact $a = array<string, null> */;
                        }

                        return array_key_first($a);
                    }',
            ],
            'offsetOfAListComparedWithAValueLeavesTheOtherOffsetsAsTheyWere' => [
                'code' => '<?php
                    /**
                     * @param list<mixed> $data
                     * @return list{mixed, mixed}
                     */
                    function f(array $data): array {
                        if ($data[4] === "x") {
                            throw new Exception("x");
                        }

                        return [$data[1], $data[4]];
                    }',
            ],
            'nullOffsetOfAGenericArrayMayBeMissing' => [
                'code' => '<?php
                    /** @param array<string, ?string> $a */
                    function f(array $a): ?string {
                        if ($a["k"] === null) {
                            /** @psalm-check-type-exact $a = array{k?: null, ...<string, null|string>} */;
                            $first = array_key_first($a);
                            /** @psalm-check-type-exact $first = null|string */;
                            return $first;
                        }

                        return null;
                    }

                    /** @param array{x?: int, ...<string, ?string>} $b */
                    function g(array $b): void {
                        if ($b["k"] === null) {
                            /** @psalm-check-type-exact $b = array{x?: int, ...<string, null|string>} */;
                        }
                    }

                    /**
                     * @template T of array<string, ?string>
                     * @param T $c
                     */
                    function boundByAGenericArray(array $c): void {
                        if ($c["k"] === null) {
                            $first = array_key_first($c);
                            /** @psalm-check-type-exact $first = key-of<T>|null */;
                            if ($first === null) {
                                echo "empty";
                            }
                        }
                    }

                    /** @param array<string, ?string> $c */
                    function h(array $c): void {
                        if ($c["k"] !== null) {
                            /** @psalm-check-type-exact $c = array{k: string, ...<string, null|string>} */;
                        }
                    }

                    /** @param list<?int> $l */
                    function ofAList(array $l): ?int {
                        if ($l[3] === null) {
                            $first = array_key_first($l);
                            /** @psalm-check-type-exact $first = int<0, max>|null */;
                            return $first;
                        }

                        return null;
                    }

                    /** @param array<string, array{tag?: int, ...<string, ?int>}> $n */
                    function nested(array $n): ?string {
                        if ($n["outer"]["k"] === null) {
                            $first = array_key_first($n);
                            /** @psalm-check-type-exact $first = null|string */;
                            return $first;
                        }

                        return null;
                    }',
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
            'keyOnlySomeBranchesOfTheLoopWriteIsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param list<array{id: string, cnt: int}> $rows */
                    function f(array $rows, stdClass $o): void {
                        $freq = [];
                        foreach ($rows as $row) {
                            $id = $row["id"];
                            if (array_key_exists($id, $freq)) {
                                $freq[$id]["cnt"] += $row["cnt"];
                            } elseif ($row["cnt"] > 0) {
                                $freq[$id] = ["o" => $o, "cnt" => $row["cnt"]];
                            } else {
                                $freq[$id] = ["cnt" => 0];
                            }
                        }
                        foreach ($freq as $item) {
                            echo get_class($item["o"]);
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'offsetOfAnItemFoundByArrayKeyExistsInAnArrayTheLoopFillsHasTheTypeTheLoopAssigns' => [
                'code' => '<?php
                    /** @param list<string> $names */
                    function f(array $names): void {
                        $counts = [];
                        foreach ($names as $name) {
                            if (array_key_exists($name, $counts) && array_key_exists("c", $counts[$name])) {
                                if (strlen($counts[$name]["c"]["first"]) === 1) {
                                    continue;
                                }
                            } else {
                                $counts[$name]["c"] = ["count" => 1, "first" => null];
                            }
                            $counts[$name]["c"]["count"]++;
                        }
                    }',
                'error_message' => 'NullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsOfAStringInAnArrayOfIntKeysDoesNotMakeAnyOffsetValid' => [
                'code' => '<?php
                    function lookup(string $key, string $other): string {
                        $items = [971 => "x", 972 => "y"];

                        if (array_key_exists($key, $items)) {
                            return $items[$other];
                        }

                        return "z";
                    }',
                'error_message' => 'InvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayKeyExistsOfATemplateOfStringInAnArrayOfIntKeysNarrowsItToTheKeysAsStrings' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /**
                     * @template T of string
                     * @param T $key
                     */
                    function ofTemplate(string $key): void {
                        $items = [971 => "x", 972 => "y"];

                        if (array_key_exists($key, $items)) {
                            takesInt($key);
                        }
                    }',
                'error_message' => 'expects int, but T:fn-oftemplate as \'971\'|\'972\' provided',
            ],
            'negatedIssetKeepsAnOptionalKeyThatMayBeNull' => [
                'code' => '<?php
                    /**
                     * @param array{phone: string, descr?: ?string} $a
                     * @return array{phone: string}
                     */
                    function withoutDescr(array $a): array {
                        if (!isset($a["descr"])) {
                            return $a;
                        }
                        throw new \Exception();
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'possiblyUndefinedArrayAccessWithArrayKeyExistsOnWrongKey' => [
                'code' => '<?php
                    if (rand(0,1)) {
                      $a = ["a" => 1];
                    } else {
                      $a = [2, 3];
                    }

                    if (array_key_exists("a", $a)) {
                        echo $a[0];
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'possiblyUndefinedArrayAccessWithArrayKeyExistsOnMissingKey' => [
                'code' => '<?php
                    if (rand(0,1)) {
                      $a = ["a" => 1];
                    } else {
                      $a = [2, 3];
                    }

                    if (array_key_exists("b", $a)) {
                        echo $a[0];
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25 - Type array{a: 1}|list{2, 3} for $a has no key \'b',
            ],
            'arrayKeyExistsOfAKeyASealedShapeDoesNotListIsImpossible' => [
                'code' => '<?php
                    /** @param array{foo: string} $a */
                    function f(array $a): void {
                        if (array_key_exists("bar", $a) && $a["bar"] === true) {}
                        if (array_key_exists("bar", $a) && $a["bar"] === false) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Type array{foo: string} for $a has no key \'bar',
            ],
            'arrayKeyExistsOfAKeyALiteralArrayDoesNotHaveIsImpossible' => [
                'code' => '<?php
                    $a = ["foo" => 1];
                    if (array_key_exists("bar", $a)) {}',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Type array{foo: 1} for $a has no key \'bar',
            ],
            'negatedArrayKeyExistsOfAUnionOfKeysTheArrayCantHaveIsRedundant' => [
                'code' => '<?php
                    foreach (["pound", "ton"] as $unit) {
                        if (!array_key_exists($unit, ["gram" => 1, "kilo" => 2])) {
                            echo $unit;
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'arrayKeyExistsOfTheOnlyKeyTheVariableCanBeIsRedundant' => [
                'code' => '<?php
                    foreach (["kilo"] as $unit) {
                        if (array_key_exists($unit, ["gram" => 1, "kilo" => 2])) {
                            echo $unit;
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'negatedArrayKeyExistsOfAUnionOfKeysTheArrayHasIsImpossible' => [
                'code' => '<?php
                    foreach (["gram", "kilo"] as $unit) {
                        if (!array_key_exists($unit, ["gram" => 1, "kilo" => 2, "ton" => 3])) {
                            echo $unit;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'negatedArrayKeyExistsOfAKeyALiteralArrayDoesNotHaveIsRedundant' => [
                'code' => '<?php
                    $a = ["foo" => 1];
                    if (!array_key_exists("bar", $a)) {}',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:26 - Type array{foo: 1} for $a has no key \'bar',
            ],
            'arrayKeyExistsOfAnIntKeyASealedListDoesNotHaveIsImpossible' => [
                'code' => '<?php
                    /** @param list{int, int} $l */
                    function f(array $l): void {
                        if (array_key_exists(2, $l)) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Type list{int, int} for $l has no key 2',
            ],
            'arrayKeyExistsOfAKeyNoShapeOfAUnionListsIsImpossible' => [
                'code' => '<?php
                    /** @param array{a: int}|array{b: string} $x */
                    function f(array $x): void {
                        if (array_key_exists("c", $x)) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Type array{a: int}|array{b: string} for $x has no key \'c',
            ],
            'arrayKeyExistsOfAKeyAnAssertedSealedShapeDoesNotList' => [
                'code' => '<?php
                    /** @psalm-assert array{foo: string} $v */
                    function someAssert(mixed $v): void {}

                    function f(mixed $arr): void {
                        someAssert($arr);
                        if (array_key_exists("bar", $arr) && $arr["bar"] === true) {}
                        if (array_key_exists("bar", $arr) && $arr["bar"] === false) {}
                    }',
                'error_message' => 'somefile.php:7:29 - Docblock-defined type array{foo: string} for $arr has no key \'bar',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'dontCreateWeirdString' => [
                'code' => '<?php
                    /**
                     * @psalm-param array{inner:string, size?:int} $options
                     */
                    function go(array $options): void {
                        if (!array_key_exists(\'size\', $options)) {
                            throw new Exception(\'bad\');
                        }

                        echo $options[\'\\\'size\\\'\'];
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'notSetOffsetOfAGenericArrayIsStillNeverSet' => [
                'code' => '<?php
                    /** @param array<string, string> $a */
                    function g(array $a): void {
                        if (isset($a["k"])) {
                            exit;
                        }
                        if (isset($a["k"])) {}
                    }',
                'error_message' => 'ParadoxicalCondition',
            ],
        ];
    }

    public function testAllowPropertyFetchAsNeedle(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
            class Foo {
                /** @var self::STATE_* $status */
                public int $status = self::STATE_A;
                public const STATE_A = 0;
                public const STATE_B = 1;
            }

            $foo = new Foo;

            /** @var array<string> $bar */
            $bar = [];

            if (array_key_exists($foo->status, $bar)) {
                echo $bar[$foo->status];
            }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAllowStaticPropertyFetchAsNeedle(): void
    {
        Config::getInstance()->ensure_array_int_offsets_exist = true;

        $this->addFile(
            'somefile.php',
            '<?php
            class Foo {
                /** @var self::STATE_* $status */
                public static int $status = self::STATE_A;
                public const STATE_A = 0;
                public const STATE_B = 1;
            }

            /** @var array<string> $bar */
            $bar = [];

            if (array_key_exists(Foo::$status, $bar)) {
                echo $bar[Foo::$status];
            }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }
}
