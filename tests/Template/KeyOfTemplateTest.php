<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class KeyOfTemplateTest extends TestCase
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
            'itemOfATemplateBoundedByAShapeAtATemplateKeyOfIt' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: string, b: int}
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     * @return T[K]
                     */
                    function at(array $t, string $k) {
                        return $t[$k];
                    }

                    $a = at(["a" => "x", "b" => 1], "a");
                    $b = at(["a" => "x", "b" => 1], "b");
                ',
                'assertions' => [
                    '$a===' => "'x'",
                    '$b===' => '1',
                ],
            ],
            'itemOfAClassTemplateBoundedByAShapeAtAMethodTemplateKeyOfIt' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: string, b: int}
                     */
                    final class Box {
                        /** @var T */
                        public $data;

                        /** @param T $data */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }

                        /**
                         * @template K of key-of<T>
                         * @param K $k
                         * @return T[K]
                         */
                        public function get(string $k) {
                            return $this->data[$k];
                        }
                    }

                    $a = (new Box(["a" => "x", "b" => 1]))->get("a");
                ',
                'assertions' => [
                    '$a===' => "'x'",
                ],
            ],
            'inheritedReturnOfAnItemAtAKeyOfTheMethodIsTheItemOfTheArrayTheClassGives' => [
                'code' => '<?php
                    /** @template TArray of array */
                    interface Response {
                        /** @return TArray */
                        public function toArray(): array;

                        /**
                         * @template K of key-of<TArray>
                         * @param K $offset
                         * @return TArray[K]
                         */
                        public function get($offset);
                    }

                    /** @implements Response<array{id: string, n: int}> */
                    final class Created implements Response {
                        public function toArray(): array {
                            return ["id" => "a", "n" => 1];
                        }

                        public function get($offset) {
                            return $this->toArray()[$offset];
                        }
                    }

                    $id = (new Created())->get("id");
                    $n = (new Created())->get("n");',
                'assertions' => [
                    '$id===' => 'string',
                    '$n===' => 'int',
                ],
                'ignored_issues' => ['MissingParamType'],
            ],
            'inheritedReturnOfAnItemAtAKeyOfTheMethodIsTheItemOfTheTemplateTheClassGives' => [
                'code' => '<?php
                    /** @template TArray of array */
                    interface Response {
                        /** @return TArray */
                        public function toArray(): array;

                        /**
                         * @template K of key-of<TArray>
                         * @param K $offset
                         * @return TArray[K]
                         */
                        public function get($offset);
                    }

                    /**
                     * @template U of array{id: string}
                     * @implements Response<U>
                     */
                    abstract class Middle implements Response {
                        public function get($offset) {
                            return $this->toArray()[$offset];
                        }
                    }

                    /** @extends Middle<array{id: "a"}> */
                    final class Created extends Middle {
                        public function toArray(): array {
                            return ["id" => "a"];
                        }
                    }

                    $id = (new Created())->get("id");',
                'assertions' => [
                    '$id===' => "'a'",
                ],
                'ignored_issues' => ['MissingParamType'],
            ],
            'inheritedReturnOfAnItemAtAKeyOfTheMethodThroughTemplatesOfTheSameName' => [
                'code' => '<?php
                    /** @template T of array */
                    interface Response {
                        /** @return T */
                        public function toArray(): array;

                        /**
                         * @template K of key-of<T>
                         * @param K $offset
                         * @return T[K]
                         */
                        public function get($offset);
                    }

                    /**
                     * @template T of array{id: string}
                     * @extends Response<T>
                     */
                    interface IdResponse extends Response {}

                    /**
                     * @template T of array{id: string}
                     * @implements IdResponse<T>
                     */
                    abstract class Middle implements IdResponse {
                        public function get($offset) {
                            return $this->toArray()[$offset];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingParamType'],
            ],
            'inheritedParamsOfTheKeysAndValuesOfAnArrayAreThoseOfTheTemplateTheClassGives' => [
                'code' => '<?php
                    /** @template TArray of array */
                    interface Store {
                        /**
                         * @param key-of<TArray> $offset
                         * @param value-of<TArray> $value
                         */
                        public function set($offset, $value): void;
                    }

                    /**
                     * @template U of array{id: string}
                     * @implements Store<U>
                     */
                    abstract class Middle implements Store {
                        public function set($offset, $value): void {
                            self::takesId($offset);
                            echo strlen($value);
                        }

                        /** @param "id" $offset */
                        private static function takesId(string $offset): void {
                            echo $offset;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingParamType'],
            ],
            'inheritedParamsOfTheKeysAndValuesOfTwoTemplatesOfTheSameNameKeepBoth' => [
                'code' => '<?php
                    /** @template TArray of array */
                    interface Store {
                        /**
                         * @template T of array{n: int}
                         * @param T $other
                         * @param key-of<T>|key-of<TArray> $offset
                         * @param value-of<T>|value-of<TArray> $value
                         */
                        public function set(array $other, $offset, $value): void;
                    }

                    /**
                     * @template T of array{id: string}
                     * @implements Store<T>
                     */
                    abstract class Middle implements Store {
                        public function set(array $other, $offset, $value): void {
                            self::takesBoth($offset, $value);
                        }

                        /** @param "id"|"n" $offset */
                        private static function takesBoth(string $offset, string|int $value): void {
                            echo $offset, $value;
                        }
                    }

                    /** @param Middle<array{id: string}> $middle */
                    function f(Middle $middle): void {
                        $middle->set(["n" => 1], "id", "a");
                        $middle->set(["n" => 1], "n", 1);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingParamType'],
                'php_version' => '8.0',
            ],
            'issetOfAnItemOfATemplateBoundedByAShapeAtATemplateKeyOfIt' => [
                'code' => '<?php
                    /**
                     * @template T of array{a?: string, b: int}
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     */
                    function has(array $t, string $k): bool {
                        return isset($t[$k]);
                    }
                ',
            ],
            'itemOfATemplateAtATemplateKeyOfItIsWithinTheValuesOfTheBound' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, string|int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     */
                    function scalarReturn(array $t, string $k): string|int {
                        return $t[$k];
                    }

                    /**
                     * @template T of array{a: int, b: string}
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     */
                    function shapeReturn(array $t, string $k): int|string {
                        return $t[$k];
                    }

                    /**
                     * @template T of list<string>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     */
                    function listReturn(array $t, int $k): string {
                        return $t[$k];
                    }

                    /**
                     * @template T of array<string, string|int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     * @return value-of<T>
                     */
                    function valueOfReturn(array $t, string $k) {
                        return $t[$k];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'itemOfATemplateAtATemplateKeyOfItIsNarrowedAsAValueOfTheBound' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, string|int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     */
                    function localUse(array $t, string $k): int {
                        $x = $t[$k];
                        return is_string($x) ? strlen($x) : $x + 1;
                    }

                    /**
                     * @template T of array<string, string|int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     */
                    function cast(array $t, string $k): string {
                        return "x" . (string) $t[$k];
                    }',
            ],
            'itemOfATemplateAtATemplateKeyOfItKeepsItsTypeAfterAConditionOnIt' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, string>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     * @return T[K]
                     */
                    function truthy(array $t, string $k) {
                        $x = $t[$k];
                        if ($x) {
                            echo "set";
                        }

                        return $x;
                    }

                    /**
                     * @template T of array<string, string>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     * @return T[K]
                     */
                    function emptiness(array $t, string $k) {
                        $x = $t[$k];
                        if (empty($x)) {
                            echo "empty";
                        }

                        return $x;
                    }',
            ],
            'offsetOfAnItemOfATemplateAtATemplateKeyOfIt' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, array{x: int}>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     */
                    function nested(array $t, string $k): int {
                        return $t[$k]["x"];
                    }',
            ],
            'itemOfATemplateAtAUnionOfTemplateKeysOfIt' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @template K of key-of<T>
                     * @template L of key-of<T>
                     * @param T $t
                     * @param K|L $k
                     * @return T[K|L]
                     */
                    function ofAnArray(array $t, string $k) {
                        return $t[$k];
                    }

                    /**
                     * @template T of array{a: string, b: int}
                     * @template K of key-of<T>
                     * @template L of key-of<T>
                     * @param T $t
                     * @param K|L $k
                     * @return T[K|L]
                     */
                    function ofAShape(array $t, string $k) {
                        return $t[$k];
                    }',
            ],
            'itemOfATemplateAtANullableTemplateKeyOfIt' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K|null $k
                     * @return T[K]
                     */
                    function f(array $t, ?string $k) {
                        return $t[$k];
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayOffset'],
            ],
            'itemOfATemplateAtATemplateKeyOfItOrAnotherKey' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K|"z" $k
                     */
                    function at(array $t, string $k): int {
                        return $t[$k];
                    }',
            ],
            'itemOfATemplateAtATemplateThatIsAKeyOfItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @template K of string
                     * @param T $t
                     * @param K $k
                     */
                    function at(array $t, string $k): int {
                        return $t[$k];
                    }',
            ],
            'keyOfATemplateNoArgumentBindsIsAKeyOfItsBound' => [
                'code' => '<?php
                    /**
                     * @template A of array<string, mixed>
                     * @template P of A
                     * @param A $arr
                     * @param key-of<P> $key
                     */
                    function pick(array $arr, string $key): void {}

                    pick(["x" => 1], "x");',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfATemplateNoArgumentBindsWhoseBoundNamesItIsKeptInTheBound' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: int, b: value-of<T>}
                     * @param value-of<T> $v
                     */
                    function selfBound(mixed $v): void {
                        echo gettype($v);
                    }

                    selfBound(1);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionOfKeyOfAnArrayTemplateWithSeveralKeyTypesNarrowsTheirUnion' => [
                'code' => '<?php
                    /** @template T of array<int|string, mixed> */
                    final class Keys {
                        /** @param T $values */
                        public function __construct(private array $values) {}

                        /** @psalm-assert-if-true key-of<T> $key */
                        public function has(mixed $key): bool {
                            return (is_int($key) || is_string($key)) && array_key_exists($key, $this->values);
                        }

                        /** @return key-of<T> */
                        public function key(int|string $key): int|string {
                            if ($this->has($key)) {
                                return $key;
                            }
                            throw new RuntimeException();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'typeCheckOfATemplateBoundedByKeyOfNarrowsTheArrayOfTheBound' => [
                'code' => '<?php
                    function takesString(string $s): void {
                        echo $s;
                    }

                    function takesInt(int $i): void {
                        echo $i;
                    }

                    /**
                     * @template T of array<array-key, int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     * @return key-of<T>
                     */
                    function viaIsString(array $t, int|string $k): int|string {
                        if (is_string($k)) {
                            takesString($k);
                            return $k;
                        }
                        echo count($t);
                        takesInt($k);
                        return $k;
                    }

                    /**
                     * @template T of array<array-key, int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K|null $k
                     */
                    function nullable(array $t, int|string|null $k): void {
                        if (is_string($k)) {
                            takesString($k);
                        }
                        echo count($t);
                    }

                    /**
                     * @template T of array<array-key, int>
                     * @template K of key-of<T>
                     * @template L of K
                     * @param T $t
                     * @param L $l
                     */
                    function boundedByAnotherTemplate(array $t, int|string $l): void {
                        if (is_string($l)) {
                            takesString($l);
                        }
                        echo count($t);
                    }

                    /**
                     * @template T of array<array-key, int>
                     * @template K of key-of<T>
                     */
                    final class Entry {
                        /** @param K $k */
                        public function __construct(public int|string $k) {}

                        public function int(): int {
                            return is_int($this->k) ? $this->k : 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'comparisonOfATemplateBoundedByKeyOfWithALiteralKey' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: 1, b: 2}
                     * @template K of key-of<T>
                     * @param K $k
                     */
                    function viaTemplate(string $k): int {
                        return $k === "a" ? 1 : 2;
                    }',
            ],
            'indexedAccessOfATemplateBoundedByKeyOfAfterATruthyCheck' => [
                'code' => '<?php
                    /**
                     * @template T of array<array-key, int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     * @return T[K]
                     */
                    function truthy(array $t, int|string $k): int {
                        if ($k) {
                            return $t[$k];
                        }
                        return $t[$k];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'typeCheckOfATemplateBoundedByKeyOfAfterACombinedCondition' => [
                'code' => '<?php
                    /**
                     * @template T of array<array-key, int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     */
                    function afterACombinedCondition(array $t, int|string $k): void {
                        echo count($t);
                        if (is_int($k) && $k > 3) {
                            return;
                        }
                        if (is_int($k)) {
                            echo $k;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'acceptsArrayKeysFn' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return key-of<T>[]
                     */
                    function getKey($array) {
                        return array_keys($array);
                    }
                ',
            ],
            'mixedKeyOf' => [
                'code' => '<?php
                    /** @var array<int>|mixed */
                    $a = [];

                    /** @psalm-suppress MixedArgument */
                    $a = array_keys($a);',
                'assertions' => [
                    '$a' => 'list<array-key>',
                ],
            ],
            'acceptsArrayKeyFirstFn' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return key-of<T>|null
                     */
                    function getKey($array) {
                        return array_key_first($array);
                    }
                ',
            ],
            'acceptsArrayKeyLastFn' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return key-of<T>|null
                     */
                    function getKey($array) {
                        return array_key_last($array);
                    }
                ',
            ],
            'acceptsIfArrayKeyExistsFn' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return key-of<T>|null
                     */
                    function getKey(string $key, $array) {
                        if (array_key_exists($key, $array)) {
                            return $key;
                        }
                        return null;
                    }
                ',
            ],
            'issetOfAnOffsetOfATemplateArrayNarrowsTheKeyToKeyOf' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return key-of<T>|null
                     */
                    function getKey(string $key, $array) {
                        if (isset($array[$key])) {
                            return $key;
                        }
                        return null;
                    }

                    /**
                     * @template T of array<string, array>
                     * @param T $array
                     * @return key-of<T>|null
                     */
                    function getKeyOfNested(string $key, $array) {
                        if (isset($array[$key]["x"])) {
                            return $key;
                        }
                        return null;
                    }

                    /**
                     * @template T of array
                     * @param T $array
                     * @param key-of<T> $key
                     * @return key-of<T>
                     */
                    function notSetMayStillBeAKey($array, $key) {
                        if (!isset($array[$key])) {
                            return $key;
                        }
                        return $key;
                    }
                ',
            ],
            'useAfterArrayKeyExistsOnTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @param list<int> $other
                     */
                    function f(int $key, $array, array $other): int {
                        if (array_key_exists($key, $array)) {
                            echo $key . "x";
                            return ($other[$key] ?? 0) + $key * 2;
                        }
                        return 0;
                    }
                ',
            ],
            'typeCheckAfterArrayKeyExistsOnTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     */
                    function f(int $key, $array): void {
                        if (array_key_exists($key, $array)) {
                            if ($key === 0) {
                                echo "first";
                            }
                        }
                    }
                ',
            ],
            'arrayKeyExistsOnTemplateKeepsKeyType' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return key-of<T>|null
                     */
                    function getKey(string $key, $array) {
                        if (array_key_exists($key, $array)) {
                            echo strlen($key);
                            return $key;
                        }
                        echo strlen($key);
                        return null;
                    }
                ',
            ],
            'negatedKeyExistsOnShapeTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: int, b: int}
                     * @param T $array
                     * @return key-of<T>
                     */
                    function getKey(int|string $key, $array) {
                        if (!key_exists($key, $array)) {
                            throw new Exception();
                        }
                        return $key;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsOnTemplateWithIntKeysKeepsStringKey' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, string>
                     * @param T $array
                     */
                    function getValue(string $key, $array): string {
                        if (array_key_exists($key, $array)) {
                            return $key;
                        }
                        return "";
                    }
                ',
            ],
            'keyOfUnreplacedTemplateParam' => [
                'code' => '<?php
                    /**
                     * @template T as array<string, bool>
                     */
                    abstract class Foo {
                        /**
                         * @return key-of<T>
                         */
                        abstract public function getRandomKey(): string;
                    }
                ',
            ],
            'keyOfNestedTemplates' => [
                'code' => '<?php
                    /**
                     * @template TKey of int
                     * @template TArray of array<TKey, bool>
                     * @param TArray $array
                     * @return list<TKey>
                     */
                    function toListOfKeys(array $array): array {
                        return array_keys($array);
                    }',
            ],
            'overrideOfAParamThatIsAKeyOfATemplateTheClassBinds' => [
                'code' => '<?php
                    /** @template T of array<string, mixed> */
                    abstract class Repo {
                        /** @param key-of<T> $property */
                        public function by(string $property): void { echo $property; }
                    }

                    /** @extends Repo<array{name: string, age: int}> */
                    final class UserRepo extends Repo {
                        public function by(string $property): void { echo $property; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'overrideOfAParamThatIsAKeyOfATemplateBoundThroughAnotherClass' => [
                'code' => '<?php
                    /** @template T of array<string, mixed> */
                    interface Repo {
                        /** @param key-of<T> $property */
                        public function by(string $property): void;
                    }

                    /**
                     * @template U of array<string, int>
                     * @implements Repo<U>
                     */
                    abstract class IntRepo implements Repo {
                        /** @param key-of<U> $property */
                        public function by(string $property): void { echo $property; }
                    }

                    /** @extends IntRepo<array{age: int}> */
                    final class AgeRepo extends IntRepo {
                        public function by(string $property): void { echo $property; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'implementationOfATraitMethodWithAKeyOfATemplateTheUseBinds' => [
                'code' => '<?php
                    /** @template T of array<string, mixed> */
                    trait Getter {
                        /** @param key-of<T> $key */
                        abstract public function get(string $key): void;
                    }

                    final class UserGetter {
                        /** @use Getter<array{name: string}> */
                        use Getter;

                        public function get(string $key): void { echo $key; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedConstructorSetsAPropertyToAKeyOfATemplateTheClassBinds' => [
                'code' => '<?php
                    /** @template T of array<string, mixed> */
                    abstract class Sort {
                        /** @var key-of<T> */
                        public string $column;

                        /** @param key-of<T> $column */
                        public function __construct(string $column) { $this->column = $column; }
                    }

                    /** @extends Sort<array{name: string, age: int}> */
                    final class UserSort extends Sort {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetOfAKeyOfATemplateBoundedByAShape' => [
                'code' => '<?php
                    /**
                     * @template TMapping of array{a: 1, b: 2}
                     * @template TKey of key-of<TMapping>
                     * @param TKey $key
                     * @return 1|2
                     */
                    function get(string $key): int {
                        $mapping = ["a" => 1, "b" => 2];
                        return $mapping[$key];
                    }',
            ],
            'offsetOfAKeyOfATemplateBoundedByAClassConstant' => [
                'code' => '<?php
                    final class Services {
                        const MAPPING = ["a" => 1, "b" => 2];

                        /**
                         * @template TMapping of Services::MAPPING
                         * @template TKey of key-of<TMapping>
                         * @param TKey $key
                         * @return 1|2
                         */
                        public function get(string $key): int {
                            $mapping = self::MAPPING;
                            return $mapping[$key];
                        }
                    }',
            ],
            'argumentOfAMethodAtAKeyOfATemplateBoundedByAStaticClassConstantIsAKeyOfThatOfTheCalledClass' => [
                'code' => '<?php
                    abstract class Services {
                        /** @var array<string, int> */
                        const MAPPING = [];

                        /**
                         * @template TMapping of static::MAPPING
                         * @template TKey of key-of<TMapping>
                         * @param TKey $key
                         */
                        public function get($key): void {}
                    }

                    final class More extends Services {
                        const MAPPING = ["c" => 3];
                    }

                    (new More())->get("c");
                ',
            ],
            'argumentOfAMethodAtAKeyOfATemplateBoundedByAClassConstant' => [
                'code' => '<?php
                    final class Services {
                        const MAPPING = ["a" => 1, "b" => 2];

                        /**
                         * @template TMapping of self::MAPPING
                         * @template TKey of key-of<TMapping>
                         * @param TKey $key
                         */
                        public function get($key): void {}

                        /**
                         * @template TMapping of self::MAPPING
                         * @template TValue of value-of<TMapping>
                         * @param TValue $value
                         */
                        public function has($value): void {}
                    }

                    (new Services())->get("a");
                    (new Services())->has(2);',
            ],
            'offsetOfAKeyOfATemplateBoundedByATypeAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type Mapping = array{a: 1, b: 2}
                     */
                    final class Services {
                        /**
                         * @template TMapping of Mapping
                         * @template TKey of key-of<TMapping>
                         * @param TKey $key
                         * @return 1|2
                         */
                        public function get(string $key): int {
                            $mapping = ["a" => 1, "b" => 2];
                            return $mapping[$key];
                        }
                    }',
            ],
            'offsetOfAKeyOfATemplateBoundedByPropertiesOf' => [
                'code' => '<?php
                    final class Point {
                        public int $x = 0;
                        public int $y = 0;
                    }

                    /**
                     * @template TProperties of properties-of<Point>
                     * @template TKey of key-of<TProperties>
                     * @param TKey $key
                     * @return 1|2
                     */
                    function get(string $key): int {
                        $mapping = ["x" => 1, "y" => 2];
                        return $mapping[$key];
                    }',
            ],
            'valueOfATemplateIsAValueOfItsBound' => [
                'code' => '<?php
                    /**
                     * @template TMapping of array{a: int, b: string}
                     * @template TValue of value-of<TMapping>
                     * @param TValue $value
                     */
                    function get(int|string $value): int|string {
                        return $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keyOfTemplateNarrowedByIdentity' => [
                'code' => '<?php
                    /** @param "a" $s */
                    function takesA(string $s): void {}

                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param key-of<T> $k
                     * @return key-of<T>
                     */
                    function f(array $array, $k) {
                        if ($k === "a") {
                            takesA($k);
                        }

                        return $k;
                    }',
            ],
            'keyOfTemplateNarrowedByNotIdentical' => [
                'code' => '<?php
                    /** @param "b" $s */
                    function takesB(string $s): void {}

                    /**
                     * @template T of array<"a"|"b", int>
                     * @param T $array
                     * @param key-of<T> $k
                     * @return key-of<T>
                     */
                    function f(array $array, $k) {
                        if ($k !== "a") {
                            takesB($k);
                        }

                        return $k;
                    }',
            ],
            'keyOfTemplateNarrowedByIdentityAlternatives' => [
                'code' => '<?php
                    /** @param "a"|"b" $s */
                    function takesAOrB(string $s): void {}

                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param key-of<T> $k
                     * @return key-of<T>
                     */
                    function f(array $array, $k) {
                        if ($k === "a" || $k === "b") {
                            takesAOrB($k);
                        }

                        return $k;
                    }',
            ],
            'keyOfTemplateNarrowedByIsInt' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @param key-of<T> $k
                     * @return key-of<T>
                     */
                    function f(array $array, $k) {
                        if (is_int($k)) {
                            takesInt($k);
                        } else {
                            takesString($k);
                        }

                        return $k;
                    }

                    function takesInt(int $i): void {}
                    function takesString(string $s): void {}',
            ],
            'keyOfTemplateNarrowedByIsString' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @param key-of<T> $k
                     * @return key-of<T>
                     */
                    function f(array $array, $k) {
                        if (is_string($k)) {
                            takesString($k);
                        } else {
                            takesInt($k);
                        }

                        return $k;
                    }

                    function takesInt(int $i): void {}
                    function takesString(string $s): void {}',
            ],
            'keyOfTemplateNarrowedByIsNumeric' => [
                'code' => '<?php
                    /** @param numeric-string $s */
                    function takesNumericString(string $s): void {}

                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param key-of<T> $k
                     * @return key-of<T>
                     */
                    function f(array $array, $k) {
                        if (is_numeric($k)) {
                            takesNumericString($k);
                        }

                        return $k;
                    }',
            ],
            'keyOfTemplateNarrowedByTruthiness' => [
                'code' => '<?php
                    /** @param non-falsy-string $s */
                    function takesNonFalsyString(string $s): void {}

                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param key-of<T> $k
                     * @return key-of<T>
                     */
                    function f(array $array, $k) {
                        if ($k) {
                            takesNonFalsyString($k);
                        }

                        return $k;
                    }',
            ],
            'keyOfTemplateInUnionNarrowedByIsInt' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param key-of<T>|int $k
                     * @return key-of<T>
                     */
                    function f(array $array, $k) {
                        if (is_int($k)) {
                            takesInt($k);

                            throw new Exception();
                        }

                        return $k;
                    }

                    function takesInt(int $i): void {}',
            ],
            'keyOfTemplateOrNullNarrowedByNotNull' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param key-of<T>|null $k
                     * @return key-of<T>
                     */
                    function f(array $array, $k) {
                        if ($k !== null) {
                            return $k;
                        }

                        throw new Exception();
                    }',
            ],
            'keyOfTemplateInArithmetic' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, string>
                     * @param T $array
                     * @param key-of<T> $k
                     */
                    function f(array $array, $k): int {
                        $r = $k * 2;
                        /** @psalm-check-type-exact $r = int */;
                        return $r;
                    }',
            ],
            'keyOfTemplateIncremented' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, string>
                     * @param T $array
                     * @param key-of<T> $k
                     */
                    function f(array $array, $k): int {
                        $k++;
                        return $k;
                    }',
            ],
            'keyOfTemplateConcatenated' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: int, b: int}
                     * @param T $array
                     * @param key-of<T> $k
                     */
                    function f(array $array, $k): string {
                        $r = $k . "x";
                        /** @psalm-check-type-exact $r = "ax"|"bx" */;
                        return $r;
                    }',
            ],
            'keyOfTemplateCastToString' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, string>
                     * @param T $array
                     * @param key-of<T> $k
                     */
                    function f(array $array, $k): string {
                        return (string) $k;
                    }',
            ],
            'keyOfTemplateAsOffsetOfAnotherArray' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, string>
                     * @param T $array
                     * @param key-of<T> $k
                     * @param array<int, string> $other
                     * @return array<int, string>
                     */
                    function f(array $array, $k, array $other): array {
                        echo $other[$k] ?? "";
                        $other[$k] = "x";
                        return $other;
                    }',
            ],
            'keyOfTemplateStringOffset' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param key-of<T> $k
                     */
                    function f(array $array, $k): string {
                        return $k[0];
                    }',
            ],
            'templateBoundedByKeyOfTemplateConcatenated' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @template K of key-of<T>
                     * @param T $array
                     * @param K $k
                     */
                    function f(array $array, $k): string {
                        return $k . "x";
                    }',
            ],
            'returnTemplateBoundedByKeyOfTemplateInferredFromArgument' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @template TKey of key-of<TArr>
                         * @template TArr of array<string, int>
                         * @param TArr $arr
                         * @return TKey
                         */
                        public function direct(array $arr);

                        /**
                         * @template TKey of key-of<TArr>
                         * @template TArr of TInput
                         * @template TInput of array<string, int>
                         * @param TArr $arr
                         * @return TKey
                         */
                        public function chained(array $arr);

                        /**
                         * @template TKey of key-of<TMid>
                         * @template TMid of TArr
                         * @template TArr of array<string, int>
                         * @param TArr $arr
                         * @return TKey
                         */
                        public function throughUninferred(array $arr);

                        /**
                         * @template TKey of key-of<TArr>
                         * @template TArr of array<string, int>
                         * @param TArr $arr
                         * @return TKey
                         */
                        public static function fromStatic(array $arr);
                    }

                    /**
                     * @template TKey of key-of<TArr>
                     * @template TArr of array<string, int>
                     * @param TArr $arr
                     * @return TKey
                     */
                    function keyOfArg(array $arr) {
                        throw new Exception();
                    }

                    /**
                     * @param array<string, int> $generic
                     * @return array{string, string, string, string, string, string, string}
                     */
                    function t(I $i, array $generic): array {
                        $direct = $i->direct(["a" => 1]);
                        /** @psalm-check-type-exact $direct = \'a\' */
                        $chained = $i->chained(["a" => 1]);
                        /** @psalm-check-type-exact $chained = \'a\' */
                        $through_uninferred = $i->throughUninferred(["a" => 1]);
                        /** @psalm-check-type-exact $through_uninferred = \'a\' */
                        $static = $i::fromStatic(["a" => 1, "b" => 2]);
                        /** @psalm-check-type-exact $static = \'a\'|\'b\' */
                        $function = keyOfArg(["a" => 1, "b" => 2]);
                        /** @psalm-check-type-exact $function = \'a\'|\'b\' */
                        $named = keyOfArg(arr: ["a" => 1]);
                        /** @psalm-check-type-exact $named = \'a\' */
                        $of_generic = keyOfArg($generic);
                        /** @psalm-check-type-exact $of_generic = string */

                        return [$direct, $chained, $through_uninferred, $static, $function, $named, $of_generic];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnTemplateBoundedByKeyOfClassTemplateOfReceiver' => [
                'code' => '<?php
                    /**
                     * @template TArr of array<string, int>
                     */
                    abstract class Base {
                        /**
                         * @template TKey of key-of<TArr>
                         * @return TKey
                         */
                        public function key() {
                            throw new Exception();
                        }

                        /**
                         * @return key-of<TArr>
                         */
                        public function ownKey() {
                            return $this->key();
                        }
                    }

                    /**
                     * @extends Base<array{e: 1}>
                     */
                    final class Child extends Base {}

                    /**
                     * @param Base<array{x: 1, y: 2}> $base
                     * @return array{string, string}
                     */
                    function t(Base $base, Child $child): array {
                        $of_receiver = $base->key();
                        /** @psalm-check-type-exact $of_receiver = \'x\'|\'y\' */
                        $of_extended = $child->key();
                        /** @psalm-check-type-exact $of_extended = \'e\' */

                        return [$of_receiver, $of_extended];
                    }',
            ],
            'returnTemplateBoundedByIndexedAccessOfTemplateBoundToItsBound' => [
                'code' => '<?php
                    /**
                     * @template TArr of array<string, int>
                     * @template TKey of key-of<TArr>
                     * @template TVal of TArr[TKey]
                     * @param TArr $arr
                     * @return TVal
                     */
                    function offsetVal(array $arr) {
                        throw new Exception();
                    }

                    /**
                     * @template TVal of TArr[TKey]
                     * @template TKey of key-of<TArr>
                     * @template TArr of array<string, int>
                     * @param TArr $arr
                     * @return list<TVal>
                     */
                    function offsetValsDeclaredInReverse(array $arr): array {
                        return [];
                    }

                    /**
                     * @template TArr of array<string, int>
                     * @template TKey of key-of<TArr>
                     * @template TVal of TArr[TKey]
                     * @template TOut of list<TVal>
                     * @param TArr $arr
                     * @return TOut
                     */
                    function boundUsingTheIndexedAccess(array $arr) {
                        throw new Exception();
                    }

                    final class C {
                        /**
                         * @template TArr of array<string, int>
                         * @template TKey of key-of<TArr>
                         * @template TVal of TArr[TKey]
                         * @param TArr $arr
                         * @return TVal
                         */
                        public function offsetVal(array $arr) {
                            throw new Exception();
                        }
                    }

                    function useInt(int $_i): void {}

                    function t(C $c): void {
                        $value = offsetVal(["a" => 1, "b" => 2]);
                        /** @psalm-check-type-exact $value = 1|2 */
                        useInt($value);
                        $values = offsetValsDeclaredInReverse(["a" => 1, "b" => 2]);
                        /** @psalm-check-type-exact $values = list<1|2> */
                        $nested = boundUsingTheIndexedAccess(["a" => 1, "b" => 2]);
                        /** @psalm-check-type-exact $nested = list<1|2> */
                        $of_method = $c->offsetVal(["a" => 1]);
                        /** @psalm-check-type-exact $of_method = 1 */
                        useInt($of_method);
                    }',
            ],
            'returnTemplateBoundedByIndexedAccessOfArrayThatIsNotAShape' => [
                'code' => '<?php
                    /**
                     * @template TArr of array<array-key, int>
                     * @template TKey of key-of<TArr>
                     * @template TVal of TArr[TKey]
                     * @param TArr $arr
                     * @return list<TVal>
                     */
                    function offsetVals(array $arr): array {
                        return [];
                    }

                    /**
                     * @param array<string, int> $generic
                     */
                    function t(array $generic): void {
                        $of_generic = offsetVals($generic);
                        /** @psalm-check-type-exact $of_generic = list<int> */
                        $of_list = offsetVals([10, 20]);
                        /** @psalm-check-type-exact $of_list = list<10|20> */
                        $of_empty = offsetVals([]);
                        /** @psalm-check-type-exact $of_empty = array<never, never> */
                    }',
            ],
            'returnTemplateBoundedByKeyOfTemplateTheCallDoesNotInferStaysNever' => [
                'code' => '<?php
                    /**
                     * @template TKey of key-of<TArr>
                     * @template TArr of array<string, int>
                     * @return list<TKey>
                     */
                    function noParam(): array {
                        return [];
                    }

                    /**
                     * @template TKey of key-of<TArr>
                     * @template TArr of array<string, int>
                     * @param TArr $arr
                     * @return list<TKey>
                     */
                    function optionalParam(array $arr = []): array {
                        return [];
                    }

                    /**
                     * @template TA of array-key
                     * @template TB
                     * @template TC of array<TA, TB>
                     * @param TA $a
                     * @return list<TC>
                     */
                    function partlyInferred($a): array {
                        return [];
                    }

                    $no_param = noParam();
                    $omitted = optionalParam();
                    $of_empty = optionalParam([]);
                    $partly_inferred = partlyInferred("a");',
                'assertions' => [
                    '$no_param===' => 'array<never, never>',
                    '$omitted===' => 'array<never, never>',
                    '$of_empty===' => 'array<never, never>',
                    '$partly_inferred===' => 'array<never, never>',
                ],
            ],
            'keyOfClassTemplateInArithmetic' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, string>
                     */
                    final class C {
                        /**
                         * @param key-of<T> $k
                         */
                        public function next($k): int {
                            return $k + 1;
                        }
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
            'itemOfATemplateBoundedByAShapeAtAKeyOfAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: string, b: int}
                     * @template U of array{c: string}
                     * @template K of key-of<U>
                     * @param T $t
                     * @param K $k
                     */
                    function at(array $t, string $k): string {
                        return (string) $t[$k];
                    }
                ',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:41',
            ],
            'itemOfATemplateBoundedByAShapeAtATemplateKeyOfItOrAnotherKey' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: string, b: int}
                     * @template K of key-of<T>|"z"
                     * @param T $t
                     * @param K $k
                     */
                    function at(array $t, string $k): string {
                        return (string) $t[$k];
                    }
                ',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:41',
            ],
            'inheritedReturnOfAnItemAtAKeyOfTheMethodStillChecksTheValue' => [
                'code' => '<?php
                    /** @template TArray of array */
                    interface Response {
                        /** @return TArray */
                        public function toArray(): array;

                        /**
                         * @template K of key-of<TArray>
                         * @param K $offset
                         * @return TArray[K]
                         */
                        public function get($offset);
                    }

                    /** @implements Response<array{id: string, n: int}> */
                    final class Wrong implements Response {
                        public function toArray(): array {
                            return ["id" => "a", "n" => 1];
                        }

                        public function get($offset) {
                            return 1.5;
                        }
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:41 - The declared return type \'int|string\' for Wrong::get is incorrect',
                'error_levels' => ['MissingParamType'],
            ],
            'inheritedReturnOfAnItemAtAKeyOfTheTemplateTheClassGivesStillChecksTheValue' => [
                'code' => '<?php
                    /** @template TArray of array */
                    interface Response {
                        /**
                         * @template K of key-of<TArray>
                         * @param K $offset
                         * @return TArray[K]
                         */
                        public function get($offset);
                    }

                    /**
                     * @template U of array{id: string}
                     * @implements Response<U>
                     */
                    abstract class Wrong implements Response {
                        public function get($offset) {
                            return 1.5;
                        }
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:41 - The declared return type \'U[K]\' for Wrong::get is incorrect',
                'error_levels' => ['MissingParamType'],
            ],
            'offsetOfAKeyOfAnotherTemplateThanTheClassGivesIsInvalid' => [
                'code' => '<?php
                    /** @template TArray of array */
                    interface Response {
                        /**
                         * @template K of key-of<TArray>
                         * @param K $offset
                         * @return TArray[K]
                         */
                        public function get($offset);
                    }

                    /**
                     * @template A of array{id: string}
                     * @template B of array{n: int}
                     * @implements Response<B>
                     */
                    abstract class Two implements Response {
                        /** @return A */
                        abstract public function other(): array;

                        public function get($offset) {
                            return $this->other()[$offset];
                        }
                    }',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:36',
                'error_levels' => ['MissingParamType', 'MixedReturnStatement'],
            ],
            'offsetOfAKeyOfATemplateThatTheArrayMayNotHaveIsPossiblyInvalid' => [
                'code' => '<?php
                    /**
                     * @template TMapping of array{a: 1, b: 2}
                     * @template TKey of key-of<TMapping>
                     * @param TKey $key
                     */
                    function get(string $key): int {
                        $mapping = ["a" => 1];
                        return $mapping[$key];
                    }
                ',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32',
            ],
            'overrideOfAParamThatIsAKeyOfATemplateTakesFewerKeys' => [
                'code' => '<?php
                    /** @template T of array<string, mixed> */
                    abstract class Repo {
                        /** @param key-of<T> $property */
                        public function by(string $property): void { echo $property; }
                    }

                    /** @extends Repo<array{name: string, age: int}> */
                    final class UserRepo extends Repo {
                        /** @param "name" $property */
                        public function by(string $property): void { echo $property; }
                    }',
                'error_message' => "Argument 1 of UserRepo::by has the more specific type ''name'', expecting ''age'|'name'' as defined by Repo::by",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overrideReturnsNoKeyOfTheTemplateTheClassBinds' => [
                'code' => '<?php
                    /** @template T of array<string, mixed> */
                    abstract class Repo {
                        /** @return key-of<T> */
                        abstract public function column(): string;
                    }

                    /** @extends Repo<array{name: string, age: int}> */
                    final class UserRepo extends Repo {
                        public function column(): string { return "id"; }
                    }',
                'error_message' => "InvalidReturnStatement - src" . DIRECTORY_SEPARATOR . "somefile.php:10:67",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'argumentOfAMethodAtAKeyOfATemplateBoundedByAStaticClassConstantIsOneOfTheKeysOfThatOfTheCalledClass' => [
                'code' => '<?php
                    abstract class Services {
                        /** @var array<string, int> */
                        const MAPPING = [];

                        /**
                         * @template TMapping of static::MAPPING
                         * @template TKey of key-of<TMapping>
                         * @param TKey $key
                         */
                        public function get($key): void {}
                    }

                    final class More extends Services {
                        const MAPPING = ["c" => 3];
                    }

                    (new More())->get("a");
                ',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:39 - Argument 1 of More::get expects \'c\', but \'a\' provided',
            ],
            'argumentOfAMethodAtAKeyOfATemplateBoundedByAClassConstantIsOneOfItsKeys' => [
                'code' => '<?php
                    final class Services {
                        const MAPPING = ["a" => 1, "b" => 2];

                        /**
                         * @template TMapping of self::MAPPING
                         * @template TKey of key-of<TMapping>
                         * @param TKey $key
                         */
                        public function get($key): void {}
                    }

                    (new Services())->get("z");
                ',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:43 - Argument 1 of Services::get expects \'a\'|\'b\', but \'z\' provided',
            ],
            'offsetOfAKeyOfATemplateBoundedByAConstantThatIsNotDefinedIsChecked' => [
                'code' => '<?php
                    final class Services {}

                    /**
                     * @template TMapping of Services::MAPPING
                     * @template TKey of key-of<TMapping>
                     * @param TKey $key
                     */
                    function get($key): int {
                        $mapping = ["a" => 1];
                        return $mapping[$key];
                    }
                ',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32',
            ],
            'itemOfATemplateAtATemplateThatIsNoKeyOfItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @template K of int
                     * @param T $t
                     * @param K $k
                     */
                    function at(array $t, int $k): int {
                        return $t[$k];
                    }
                ',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32',
            ],
            'itemOfATemplateAtATemplateKeyOfItIsNoTypeOutsideTheValuesOfTheBound' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, string|int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     */
                    function f(array $t, string $k): string {
                        $x = $t[$k];
                        return $x;
                    }
                ',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
            ],
            'keyOfTemplateIdenticalToImpossibleLiteral' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param key-of<T> $k
                     */
                    function f(array $array, $k): void {
                        if ($k === 5) {}
                    }
                ',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'keyOfTemplateIsImpossibleType' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param key-of<T> $k
                     */
                    function f(array $array, $k): void {
                        if (is_int($k)) {}
                    }
                ',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'typeCheckOfATemplateBoundedByKeyOfAnArrayWithStringKeysIsRedundant' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     */
                    function f(array $t, string $k): void {
                        if (is_string($k)) {}
                        echo count($t);
                    }
                ',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'typeCheckOfATemplateBoundedByKeyOfAnArrayWithIntKeysIsImpossible' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, int>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     */
                    function f(array $t, int $k): void {
                        if (is_string($k)) {}
                        echo count($t);
                    }
                ',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'keyOfTemplateNotIncludesString' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return key-of<T>
                     */
                    function getKey($array) {
                        return "foo";
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'arrayKeyExistsOnTemplateKeepsADecimalIntStringKey' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, int> */
                        public array $p = [];

                        /**
                         * @template T of array
                         * @param T $array
                         */
                        public function f($array): void {
                            $k = (string) rand();
                            if (array_key_exists($k, $array)) {
                                echo $this->p[$k];
                            }
                        }
                    }
                ',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38 - Cannot access value on variable $this->p using a decimal-int-string offset $k, expecting string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsOnTemplateKeepsALiteralDecimalStringKey' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, int> */
                        public array $p = [];

                        /**
                         * @template T of array
                         * @param T $array
                         */
                        public function f($array): void {
                            $k = \'5\';
                            if (array_key_exists($k, $array)) {
                                echo $this->p[$k];
                            }
                        }
                    }
                ',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38 - Cannot access value on variable $this->p using offset $k of value \'5\', expecting string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOnTemplateKeepsADecimalIntStringKey' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, int> */
                        public array $p = [];

                        /**
                         * @template T of array
                         * @param T $array
                         */
                        public function f($array): void {
                            $k = (string) rand();
                            if (isset($array[$k])) {
                                echo $this->p[$k];
                            }
                        }
                    }
                ',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38 - Cannot access value on variable $this->p using a decimal-int-string offset $k, expecting string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'issetOnTemplateKeepsALiteralDecimalStringKey' => [
                'code' => '<?php
                    final class C {
                        /** @var array<string, int> */
                        public array $p = [];

                        /**
                         * @template T of array
                         * @param T $array
                         */
                        public function f($array): void {
                            $k = \'5\';
                            if (isset($array[$k])) {
                                echo $this->p[$k];
                            }
                        }
                    }
                ',
                'error_message' => 'InvalidArrayOffset - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38 - Cannot access value on variable $this->p using offset $k of value \'5\', expecting string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsOnTemplateKeepsUnionKey' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     */
                    function getKey(int|string $key, $array): bool {
                        if (array_key_exists($key, $array)) {
                            return $key;
                        }
                        return false;
                    }
                ',
                'error_message' => "The inferred type 'key-of<T:fn-getkey as array<int|string, mixed",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayKeyExistsOnTemplateWithIntKeysKeepsNumericStringArm' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, string>
                     * @param T $array
                     */
                    function getKey(int|string $key, $array): bool {
                        if (array_key_exists($key, $array)) {
                            return $key;
                        }
                        return false;
                    }
                ',
                'error_message' => "The inferred type 'int|string' does not match",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'keyOfTemplateNotIncludesInt' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return key-of<T>
                     */
                    function getKey($array) {
                        return 0;
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'keyOfATemplateNoArgumentBindsWhoseBoundNamesItIsKeptInTheBound' => [
                'code' => '<?php
                    /**
                     * @template T of array<key-of<T>, int>
                     * @param key-of<T> $k
                     */
                    function selfKeyBound(mixed $k): void {
                        echo gettype($k);
                    }

                    selfKeyBound("a");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:34',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'valueOfTemplatesNoArgumentBindsWhoseBoundsNameEachOtherAreKeptInTheBounds' => [
                'code' => '<?php
                    /**
                     * @template A of array<string, value-of<B>>
                     * @template B of array<string, value-of<A>>
                     * @param value-of<A> $a
                     * @param value-of<B> $b
                     */
                    function mutualBounds(mixed $a, mixed $b): void {
                        echo gettype($a), gettype($b);
                    }

                    mutualBounds(1, 2);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:34',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'keyOfUnresolvedTemplateParamIsStillChecked' => [
                'code' => '<?php
                    /**
                     * @template T as array<int, bool>
                     */
                    abstract class Foo {
                        /**
                         * @return key-of<T>
                         */
                        abstract public function getRandomKey(): string;
                    }
                ',
                'error_message' => 'MismatchingDocblockReturnType',
            ],
            'keyOfTemplateWithStringKeysInArithmetic' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param key-of<T> $k
                     */
                    function f(array $array, $k): void {
                        echo $k * 2;
                    }',
                'error_message' => 'Cannot perform a numeric operation with a non-numeric type string',
            ],
        ];
    }
}
