<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ValueOfTemplateTest extends TestCase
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
            'looseEqualityOfAStringWithAnIntValueOfATemplateJugglesIt' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @template K of array<int, string>
                     * @param T $a
                     * @param value-of<T> $v
                     * @param key-of<K> $k
                     */
                    function f($a, $v, $k, string $s): void {
                        if ($v == $s) {
                            /** @psalm-check-type-exact $s = numeric-string */;
                        }
                        if ($k == $s) {
                            /** @psalm-check-type-exact $s = numeric-string */;
                        }
                    }',
            ],
            'assertionOfValueOfABackedEnumTemplateNarrowsAnIntOrString' => [
                'code' => '<?php
                    /** @template T of BackedEnum */
                    final class EnumValue {
                        /** @param class-string<T> $enum */
                        public function __construct(private string $enum, private bool $stringBacked) {}

                        /** @psalm-assert-if-true value-of<T> $value */
                        public function matches(mixed $value): bool {
                            return (is_string($value) || is_int($value)) && $this->enum::tryFrom($value) !== null;
                        }

                        /** @return value-of<T> */
                        public function coerce(mixed $value): string|int {
                            $case = $this->stringBacked ? (string) $value : (int) $value;
                            if ($this->matches($case)) {
                                return $case;
                            }
                            throw new RuntimeException();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertionOfValueOfAnArrayTemplateWithSeveralValueTypesNarrowsTheirUnion' => [
                'code' => '<?php
                    /** @template T of array<string, int|string> */
                    final class Values {
                        /** @param T $values */
                        public function __construct(private array $values) {}

                        /** @psalm-assert-if-true value-of<T> $value */
                        public function matches(mixed $value): bool {
                            return in_array($value, $this->values, true);
                        }

                        /** @return value-of<T> */
                        public function coerce(int|string $value): int|string {
                            if ($this->matches($value)) {
                                return $value;
                            }
                            throw new RuntimeException();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'typeCheckOfATemplateBoundedByValueOfNarrowsTheArrayOfTheBound' => [
                'code' => '<?php
                    function takesInt(int $i): void {
                        echo $i;
                    }

                    function takesString(string $s): void {
                        echo $s;
                    }

                    /**
                     * @template T of array{a: int, b: string}
                     * @template V of value-of<T>
                     * @param T $t
                     * @param V $v
                     * @return value-of<T>
                     */
                    function viaIsInt(array $t, int|string $v): int|string {
                        if (is_int($v)) {
                            takesInt($v);
                            return $v;
                        }
                        echo count($t);
                        takesString($v);
                        return $v;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofCheckOfATemplateBoundedByValueOfKeepsTheIntersection' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    class Foo {}

                    /**
                     * @template T of array<string, Foo>
                     * @template V of value-of<T>
                     * @param T $t
                     * @param V $v
                     */
                    function f(array $t, Foo $v): void {
                        echo count($t);
                        if ($v instanceof HasName) {
                            echo $v->name();
                        }
                    }',
            ],
            'identityWithNullOfATemplateBoundedByValueOfKeepsTheTemplate' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /**
                     * @template T of array<string, Foo|Bar|null>
                     * @template V of value-of<T>
                     * @param T $t
                     * @param V $v
                     * @return V
                     */
                    function f(array $t, Foo|Bar|null $v): Foo|Bar|null {
                        echo count($t);
                        if ($v === null) {
                            return $v;
                        }
                        return $v;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfTheCaseOfATemplateOfASpecificEnumIsValueOfTheTemplate' => [
                'code' => '<?php
                    enum EnumA: string {
                        case FOO = "foo";
                        case BAR = "bar";
                    }

                    /**
                     * @template T of EnumA
                     */
                    final class C {
                        /**
                         * @var value-of<T>
                         */
                        private $data;

                        /**
                         * @param T $data
                         */
                        public function __construct($data) {
                            $this->data = $data->value;
                        }

                        /**
                         * @return value-of<T>
                         */
                        public function get() {
                            return $this->data;
                        }
                    }

                    $foo = (new C(EnumA::FOO))->get();',
                'assertions' => [
                    '$foo===' => '\'foo\'',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'overrideReturnsAValueOfATemplateTheClassBinds' => [
                'code' => '<?php
                    /** @template T of array<string, mixed> */
                    abstract class Repo {
                        /** @return value-of<T> */
                        abstract public function value(): mixed;

                        /** @return array{repo: static, value: value-of<T>} */
                        abstract public function pair(): array;
                    }

                    /** @extends Repo<array{name: string, age: int}> */
                    class UserRepo extends Repo {
                        public function value(): mixed { return "n"; }

                        public function pair(): array { return ["repo" => $this, "value" => 1]; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'overrideReturnsAValueOfAnEnumTheClassBinds' => [
                'code' => '<?php
                    enum Suit: string { case Hearts = "h"; case Spades = "s"; }

                    /** @template T of BackedEnum */
                    abstract class Repo {
                        /** @return value-of<T> */
                        abstract public function value(): int|string;
                    }

                    /** @extends Repo<Suit> */
                    final class SuitRepo extends Repo {
                        public function value(): int|string { return "h"; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'overrideDeclaresTheValuesOfATemplateTheClassBinds' => [
                'code' => '<?php
                    /** @template T of array<string, mixed> */
                    interface Repo {
                        /** @return value-of<T> */
                        public function value(): mixed;
                    }

                    /** @implements Repo<array{name: string, age: int}> */
                    final class AgeRepo implements Repo {
                        /** @return int */
                        public function value(): mixed { return 1; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedConstructorConcatenatesAValueOfATemplateTheClassBinds' => [
                'code' => '<?php
                    /** @template T of array<string, int|string> */
                    abstract class Sort {
                        public string $label;

                        /** @param value-of<T> $value */
                        public function __construct(int|string $value) { $this->label = "by " . $value; }
                    }

                    /** @extends Sort<array{name: string, age: int}> */
                    final class UserSort extends Sort {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfATemplateOfBackedEnumKeysAnArray' => [
                'code' => '<?php
                    /**
                     * @template TEnum of BackedEnum
                     * @template TValue
                     * @param class-string<TEnum> $enum
                     * @param callable(TEnum): TValue $getValue
                     * @return array<value-of<TEnum>, TValue>
                     */
                    function buildCasesArray(string $enum, callable $getValue): array {
                        $cases = [];

                        foreach ($enum::cases() as $case) {
                            $cases[$case->value] = $getValue($case);
                        }

                        return $cases;
                    }

                    enum Suit: string {
                        case Hearts = "h";
                        case Spades = "s";
                    }

                    $labels = buildCasesArray(Suit::class, fn(Suit $suit): string => $suit->name);',
                'assertions' => [
                    '$labels' => 'array<string, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'scalarCanBeIdenticalToAKeyOrAValueOfATemplateBoundedByArray' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @param value-of<T> $v
                     */
                    function sameValue($a, $v, string $s): string {
                        if ($v === $s) {
                            return $s;
                        }
                        return "";
                    }

                    /**
                     * @template T of array
                     * @param T $a
                     * @param key-of<T> $k
                     */
                    function sameKey($a, $k, int $i): int {
                        if ($k === $i) {
                            return $i;
                        }
                        return 0;
                    }',
            ],
            'narrowedByIdentityToAValueOrAKeyOfATemplateKeepsTheLinkToTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @param value-of<T> $v
                     * @return value-of<T>
                     */
                    function sameValue($a, $v, string $s) {
                        if ($v === $s) {
                            return $s;
                        }
                        throw new RuntimeException();
                    }

                    /**
                     * @template T of array
                     * @param T $a
                     * @param key-of<T> $k
                     * @return key-of<T>
                     */
                    function sameKey($a, $k, int $i) {
                        if ($k === $i) {
                            return $i;
                        }
                        throw new RuntimeException();
                    }',
            ],
            'itemOfATemplateArrayAtItsKeyIsItsValue' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $arr
                     * @param key-of<T> $k
                     * @return value-of<T>
                     */
                    function item(array $arr, $k) {
                        return $arr[$k];
                    }

                    /**
                     * @template T of array{a: int, b: string}
                     * @param T $arr
                     * @param key-of<T> $k
                     * @return value-of<T>
                     */
                    function shapeItem(array $arr, $k) {
                        return $arr[$k];
                    }

                    /**
                     * @template T of array<string, int>
                     * @param key-of<T> $k
                     * @param value-of<T> $v
                     * @return array<key-of<T>, value-of<T>>
                     */
                    function pair($k, $v): array {
                        return [$k => $v];
                    }',
            ],
            'acceptsArrayValuesFn' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return value-of<T>[]
                     */
                    function getValues($array) {
                        return array_values($array);
                    }
                ',
            ],
            'mixedValueOf' => [
                'code' => '<?php
                    /** @var array<int>|mixed */
                    $a = [];

                    /** @psalm-suppress MixedArgument */
                    $a = array_values($a);',
                'assertions' => [
                    '$a' => 'list<mixed>',
                ],
            ],
            'acceptsIfInArrayFn' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return value-of<T>|null
                     */
                    function getValue(string $value, $array) {
                        if (in_array($value, $array, true)) {
                            return $value;
                        }
                        return null;
                    }
                ',
            ],
            'useAfterInArrayOnTemplate' => [
                'code' => '<?php
                    final class Foo {
                        public function m(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template T of array
                     * @param T $array
                     */
                    function f(Foo $o, string $s, $array): int {
                        if (in_array($o, $array, true) && in_array($s, $array, true)) {
                            echo $s[0];
                            return $o->m();
                        }
                        return 0;
                    }
                ',
            ],
            'keyOfAndValueOfAFunctionTemplateBoundedByAShapeAreThoseOfTheBound' => [
                'code' => '<?php
                    /** @template TArr of array{foo: int, bar: string} */
                    final class Holder {
                        /** @return value-of<TArr> */
                        public function value(): mixed {
                            throw new Exception();
                        }

                        /** @return key-of<TArr> */
                        public function key(): string {
                            throw new Exception();
                        }
                    }

                    function useScalar(int|string $s): void {}

                    /**
                     * @template A of array{foo: int, bar: string}
                     * @param Holder<A> $h
                     */
                    function f(Holder $h): void {
                        useScalar($h->value());
                        echo $h->key() === "foo" ? 1 : 2;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'typeCheckAfterInArrayOnTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     */
                    function f(string $value, $array): void {
                        if (in_array($value, $array, true)) {
                            if ($value === "") {
                                echo "empty";
                            }
                        }
                    }
                ',
            ],
            'inArrayOnTemplateKeepsValueType' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return value-of<T>|null
                     */
                    function getValue(string $value, $array) {
                        if (in_array($value, $array, true)) {
                            echo strlen($value);
                            return $value;
                        }
                        echo strlen($value);
                        return null;
                    }
                ',
            ],
            'inArrayOnTemplateNarrowsMixed' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @return value-of<T>|null
                     */
                    function getValue(mixed $value, $array) {
                        if (in_array($value, $array, true)) {
                            return $value;
                        }
                        return null;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inArrayOnTwoTemplates' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @template U of array
                     * @param T $a
                     * @param U $b
                     */
                    function f(string $value, $a, $b): void {
                        if (in_array($value, $a, true) && in_array($value, $b, true)) {
                            echo strlen($value);
                        }
                        if (in_array($value, $a, true) && !in_array($value, $b, true)) {
                            echo strlen($value);
                        }
                    }
                ',
            ],
            'valueOfUnreplacedTemplateParam' => [
                'code' => '<?php
                    /**
                     * @template T as array<bool>
                     */
                    abstract class Foo {
                        /**
                         * @return value-of<T>
                         */
                        abstract public function getRandomValue(): bool;
                    }
                ',
            ],
            'valueOfNestedTemplates' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @template TArray of array<TValue>
                     * @param TArray $array
                     * @return list<TValue>
                     */
                    function toList(array $array): array {
                        return array_values($array);
                    }',
            ],
            'valueOfTemplatePassedToUnionOfItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int|string>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): void {
                        takesIntOrString($v);
                    }

                    function takesIntOrString(int|string $v): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfTemplateNarrowedByIdentity' => [
                'code' => '<?php
                    /** @param 3 $i */
                    function takesThree(int $i): void {}

                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param value-of<T> $v
                     * @return value-of<T>
                     */
                    function f(array $array, $v) {
                        if ($v === 3) {
                            takesThree($v);
                        }

                        return $v;
                    }',
            ],
            'valueOfTemplateNarrowedByStrictInArray' => [
                'code' => '<?php
                    /** @param 1|2 $i */
                    function takesOneOrTwo(int $i): void {}

                    /** @param 2 $i */
                    function takesTwo(int $i): void {}

                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param value-of<T> $v
                     * @return value-of<T>
                     */
                    function f(array $array, $v) {
                        if (in_array($v, [1, 2], true)) {
                            takesOneOrTwo($v);

                            if ($v !== 1) {
                                takesTwo($v);
                            }
                        }

                        return $v;
                    }',
            ],
            'valueOfTemplateNarrowedByIsInt' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int|string>
                     * @param T $array
                     * @param value-of<T> $v
                     * @return value-of<T>
                     */
                    function f(array $array, $v) {
                        if (is_int($v)) {
                            takesInt($v);
                        } else {
                            takesString($v);
                        }

                        return $v;
                    }

                    function takesInt(int $i): void {}
                    function takesString(string $s): void {}',
            ],
            'valueOfTemplateNarrowedByIsString' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int|string>
                     * @param T $array
                     * @param value-of<T> $v
                     * @return value-of<T>
                     */
                    function f(array $array, $v) {
                        if (is_string($v)) {
                            takesString($v);
                        } else {
                            takesInt($v);
                        }

                        return $v;
                    }

                    function takesInt(int $i): void {}
                    function takesString(string $s): void {}',
            ],
            'valueOfTemplateNarrowedByIsNumeric' => [
                'code' => '<?php
                    /** @param int|numeric-string $n */
                    function takesNumeric($n): void {}

                    /**
                     * @template T of array<string, int|string|bool>
                     * @param T $array
                     * @param value-of<T> $v
                     * @return value-of<T>
                     */
                    function f(array $array, $v) {
                        if (is_numeric($v)) {
                            takesNumeric($v);
                        }

                        return $v;
                    }',
            ],
            'valueOfTemplateNarrowedByInstanceof' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /**
                     * @template T of array<string, A|B>
                     * @param T $array
                     * @param value-of<T> $v
                     * @return value-of<T>
                     */
                    function f(array $array, $v) {
                        if ($v instanceof A) {
                            takesA($v);
                        } else {
                            takesB($v);
                        }

                        return $v;
                    }

                    function takesA(A $a): void {}
                    function takesB(B $b): void {}',
            ],
            'valueOfTemplateNarrowedByNotNull' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int|null>
                     * @param T $array
                     * @param value-of<T> $v
                     * @return value-of<T>
                     */
                    function f(array $array, $v) {
                        if ($v !== null) {
                            takesInt($v);
                        }

                        return $v;
                    }

                    function takesInt(int $i): void {}',
            ],
            'valueOfTemplateInArithmetic' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): int {
                        $r = $v % 3;
                        $v += 1;
                        $v++;
                        /** @psalm-check-type-exact $v = int */;
                        return $r + $v;
                    }',
            ],
            'valueOfTemplateConcatenated' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, "a"|"b">
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): string {
                        $r = $v . "x";
                        /** @psalm-check-type-exact $r = "ax"|"bx" */;
                        return $r;
                    }',
            ],
            'valueOfTemplateCast' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, string>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): float {
                        return (int) $v + (float) $v;
                    }',
            ],
            'valueOfTemplateStringOffset' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, string>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): string {
                        return $v[0];
                    }',
            ],
            'valueOfTemplateAsOffsetOfAnotherArray' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param value-of<T> $v
                     * @param list<string> $other
                     */
                    function f(array $array, $v, array $other): string {
                        return $other[$v] ?? "";
                    }',
            ],
            'valueOfTemplateIterated' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, list<int>>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): int {
                        $sum = 0;
                        foreach ($v as $i) {
                            $sum += $i;
                        }
                        return $sum;
                    }',
            ],
            'valueOfTemplatePropertyFetchAndAssignment' => [
                'code' => '<?php
                    final class Foo {
                        public int $p = 0;
                    }

                    /**
                     * @template T of array<string, Foo>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): int {
                        $v->p = 3;
                        return $v->p;
                    }',
            ],
            'valueOfTemplateMethodCall' => [
                'code' => '<?php
                    final class Foo {
                        public function m(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template T of array<string, Foo>
                     * @param T $array
                     * @param value-of<T> $v
                     * @return value-of<T>
                     */
                    function f(array $array, $v) {
                        echo $v->m();
                        /** @psalm-check-type-exact $v = value-of<T> */;
                        return $v;
                    }',
            ],
            'valueOfNullableTemplateNullsafeMethodCall' => [
                'code' => '<?php
                    final class Foo {
                        public function m(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template T of array<string, ?Foo>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): ?int {
                        $r = $v?->m();
                        /** @psalm-check-type-exact $r = int|null */;
                        return $r;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfTemplateStaticCallAndClone' => [
                'code' => '<?php
                    final class Foo {
                        public static function s(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template T of array<string, Foo>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): Foo {
                        echo $v::s();
                        return clone $v;
                    }',
            ],
            'valueOfTemplateClassFetched' => [
                'code' => '<?php
                    final class Foo {}

                    /**
                     * @template T of array<string, Foo>
                     * @param T $array
                     * @param value-of<T> $v
                     * @return class-string<Foo>
                     */
                    function f(array $array, $v): string {
                        $c = $v::class;
                        /** @psalm-check-type-exact $c = class-string<Foo> */;
                        return $c;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfTemplateCloned' => [
                'code' => '<?php
                    final class Foo {}

                    /**
                     * @template T of array<string, Foo>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): Foo {
                        return clone $v;
                    }',
            ],
            'valueOfTemplateCastToArray' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, list<int>|null>
                     * @param T $array
                     * @param value-of<T> $v
                     * @return list<int>
                     */
                    function f(array $array, $v): array {
                        $r = (array) $v;
                        /** @psalm-check-type-exact $r = list<int> */;
                        return $r;
                    }',
            ],
            'valueOfTemplateClassStringInstantiated' => [
                'code' => '<?php
                    final class Foo {
                        public static function s(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template T of array<string, class-string<Foo>>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): Foo {
                        echo $v::s();
                        return new $v();
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsafeInstantiation'],
            ],
            'valueOfTemplateCalled' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, Closure(): int>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): int {
                        return $v();
                    }',
            ],
            'templateBoundedByValueOfTemplateMethodCall' => [
                'code' => '<?php
                    final class Foo {
                        public function m(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template T of array<string, Foo>
                     * @template V of value-of<T>
                     * @param T $array
                     * @param V $v
                     * @return V
                     */
                    function f(array $array, $v) {
                        echo $v->m();
                        return $v;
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
            'overrideReturnsNoValueOfATemplateTheClassBinds' => [
                'code' => '<?php
                    /** @template T of array<string, mixed> */
                    abstract class Repo {
                        /** @return value-of<T> */
                        abstract public function value(): mixed;
                    }

                    /** @extends Repo<array{name: string, age: int}> */
                    class UserRepo extends Repo {
                        public function value(): mixed { return 1.5; }
                    }',
                'error_message' => "The inferred type 'float(1.5)' does not match the declared return type 'int|string' for UserRepo::value",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overrideReturnsNoValueOfAnEnumTheClassBinds' => [
                'code' => '<?php
                    enum Suit: string { case Hearts = "h"; case Spades = "s"; }

                    /** @template T of BackedEnum */
                    abstract class Repo {
                        /** @return value-of<T> */
                        abstract public function value(): int|string;
                    }

                    /** @extends Repo<Suit> */
                    final class SuitRepo extends Repo {
                        public function value(): int|string { return "zzz"; }
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'traitGeneratorReturnsAnIteratorOfTheValuesOfATemplateTheClassBinds' => [
                'code' => '<?php
                    /** @template T of array<string, mixed> */
                    trait Values {
                        /** @return Iterator<int, value-of<T>> */
                        public function values(): Iterator {
                            yield 1;

                            return "done";
                        }
                    }

                    final class UserValues {
                        /** @use Values<array{name: string, age: int}> */
                        use Values;
                    }',
                'error_message' => 'Iterator<int, int|string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'valueOfATemplateOfUnitEnumIsNoArrayKey' => [
                'code' => '<?php
                    /**
                     * @template TEnum of UnitEnum
                     * @return array<value-of<TEnum>, int>
                     */
                    function cases(): array {
                        return [];
                    }',
                'error_message' => 'MismatchingDocblockReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'intCannotBeIdenticalToAValueOfATemplateBoundedByAStringArray' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, string>
                     * @param T $a
                     * @param value-of<T> $v
                     */
                    function value($a, $v, int $i): void {
                        if ($v === $i) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'writeUnderTheKeyOfATemplateBoundedByAShapeWidensTheArray' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: int, b: string}
                     * @param T $t
                     * @param key-of<T> $k
                     * @return T
                     */
                    function w(array $t, string $k): array {
                        $t[$k] = 1;

                        return $t;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:11:32 - The type 'array{a: int, b: 1|string, ...<key-of<T:fn-w as ",
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'itemOfATemplateArrayAtTheKeyOfAnotherTemplateIsNotItsValue' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @template U of array<string, int>
                     * @param T $arr
                     * @param key-of<U> $k
                     * @return value-of<T>
                     */
                    function item(array $arr, $k) {
                        return $arr[$k];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'valueOfTemplateIdenticalToImpossibleLiteral' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): void {
                        if ($v === "a") {}
                    }
                ',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'valueOfTemplateNotIncludesString' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return value-of<T>
                     */
                    function getValue($array) {
                        return "foo";
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'looseInArrayOnTemplateDoesNotNarrow' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return value-of<T>|null
                     */
                    function getValue(string $value, $array) {
                        if (in_array($value, $array, false)) {
                            return $value;
                        }
                        return null;
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'inArrayOnTemplateKeepsUnionNeedle' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     */
                    function getValue(int|string $value, $array): bool {
                        if (in_array($value, $array, true)) {
                            return $value;
                        }
                        return false;
                    }
                ',
                'error_message' => "The inferred type 'value-of<T:fn-getvalue as array<array-key, int|string",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'valueOfTemplateNotIncludesInt' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $array
                     * @return value-of<T>
                     */
                    function getValue($array) {
                        return 0;
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'valueOfUnresolvedTemplateParamIsStillChecked' => [
                'code' => '<?php
                    /**
                     * @template T as array<bool>
                     */
                    abstract class Foo {
                        /**
                         * @return value-of<T>
                         */
                        abstract public function getRandomValue(): string;
                    }
                ',
                'error_message' => 'MismatchingDocblockReturnType',
            ],
            'valueOfNullableTemplateMethodCall' => [
                'code' => '<?php
                    final class Foo {
                        public function m(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template T of array<string, ?Foo>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): int {
                        return $v->m();
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'valueOfNullableTemplatePropertyAssignment' => [
                'code' => '<?php
                    final class Foo {
                        public int $p = 0;
                    }

                    /**
                     * @template T of array<string, ?Foo>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): void {
                        $v->p = 3;
                    }',
                'error_message' => 'PossiblyNullPropertyAssignment',
            ],
            'valueOfNonObjectTemplatePropertyFetch' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $array
                     * @param value-of<T> $v
                     */
                    function f(array $array, $v): void {
                        echo $v->p;
                    }',
                'error_message' => 'Cannot fetch property on non-object $v of type int',
            ],
        ];
    }
}
