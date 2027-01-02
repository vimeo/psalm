<?php

declare(strict_types=1);

namespace Psalm\Tests\TypeReconciliation;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class TypeTest extends TestCase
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
            'instanceofAnInterfaceKeepsOnlyTheClassesThatMayImplementIt' => [
                'code' => '<?php
                    interface Marker {}
                    final class Implementing implements Marker {}
                    final class Unrelated {}
                    class Open {}

                    function check(Implementing|Unrelated|Open $x): void {
                        if ($x instanceof Marker) {
                            /** @psalm-check-type-exact $x = Implementing|Marker&Open */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'identicalListsOfOtherValueTypesCanBothBeEmpty' => [
                'code' => '<?php
                    /**
                     * @param list<int> $li
                     * @param list<string> $ls
                     */
                    function check(array $li, array $ls): int {
                        if ($li === $ls) {
                            /** @psalm-check-type-exact $li = array<never, never> */;
                        }

                        return match ($li) {
                            $ls => 1,
                            default => 2,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'identicalListsKeepTheValuesOfBothTypes' => [
                'code' => '<?php
                    class Open {}

                    /**
                     * @param list<int|string> $int_or_string
                     * @param list<int|bool> $int_or_bool
                     * @param list<list<int>> $int_lists
                     * @param list<list<string>> $string_lists
                     * @param list<object{foo: int}> $shapes
                     * @param list<Open> $objects
                     */
                    function check(
                        array $int_or_string,
                        array $int_or_bool,
                        array $int_lists,
                        array $string_lists,
                        array $shapes,
                        array $objects,
                    ): void {
                        if ($int_or_string === $int_or_bool) {
                            /** @psalm-check-type-exact $int_or_string = list<int> */;
                        }

                        if ($int_lists === $string_lists) {
                            /** @psalm-check-type-exact $int_lists = list<array<never, never>> */;
                        }

                        if ($shapes === $objects) {
                            /** @psalm-check-type-exact $shapes = list<Open&object{foo:int}> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'identicalArrayShapesWithOptionalKeysAreKept' => [
                'code' => '<?php
                    /**
                     * @param array{x?: int|string} $int_or_string
                     * @param array{x?: int|bool} $int_or_bool
                     */
                    function check(array $int_or_string, array $int_or_bool): void {
                        if ($int_or_string === $int_or_bool) {
                            /** @psalm-check-type-exact $int_or_string = array{x?: int} */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofAFinalClassWithAMagicGetterOrDynamicPropertiesKeepsTheObjectShape' => [
                'code' => '<?php
                    final class Magic {
                        public function __get(string $name): mixed {
                            return $name;
                        }
                    }

                    #[AllowDynamicProperties]
                    final class Dynamic {}

                    /** @param object{foo: int} $shape */
                    function check(object $shape): void {
                        if ($shape instanceof Magic) {
                            /** @psalm-check-type-exact $shape = Magic&object{foo:int} */;
                        }

                        if ($shape instanceof Dynamic) {
                            /** @psalm-check-type-exact $shape = Dynamic&object{foo:int} */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'narrowedPropertyOfAPlainObjectMakesItAnObjectShape' => [
                'code' => '<?php
                    /** @param object{const: string} $something */
                    function takeSpecial(object $something): void {
                        echo $something->const;
                    }

                    function takeObject(object $something): void {
                        if (isset($something->const) && is_string($something->const)) {
                            /** @psalm-check-type-exact $something = object{const:string} */;
                            takeSpecial($something);
                        } else {
                            /** @psalm-check-type-exact $something = object */;
                        }

                        /** @psalm-check-type-exact $something = object */;
                    }',
            ],
            'narrowedPropertiesOfAPlainObjectAreAllInItsShape' => [
                'code' => '<?php
                    /** @param object{a: string, b: int} $o */
                    function takeBoth(object $o): void {
                        echo $o->a, $o->b;
                    }

                    function takeObject(object $o): void {
                        if (is_string($o->a) && is_int($o->b)) {
                            /** @psalm-check-type-exact $o = object{a:string, b:int} */;
                            takeBoth($o);
                        }
                    }',
            ],
            'narrowedPropertyAnObjectShapeDoesNotNameIsAddedToIt' => [
                'code' => '<?php
                    /** @param object{a: string, b: int} $o */
                    function takeBoth(object $o): void {
                        echo $o->a, $o->b;
                    }

                    /** @param object{a: string} $o */
                    function takeShape(object $o): void {
                        if (is_int($o->b)) {
                            takeBoth($o);
                        }

                        /** @psalm-check-type-exact $o = object{a:string} */;
                    }',
            ],
            'narrowedPropertyIsAddedToAnObjectShapeWithAMethodToo' => [
                'code' => '<?php
                    /** @param object{a: string, b: int} $o */
                    function takeBoth(object $o): void {
                        echo $o->a, $o->b;
                    }

                    /** @param object{a: string} $o */
                    function takeShape(object $o): void {
                        if (method_exists($o, "run") && is_int($o->b)) {
                            takeBoth($o);
                            $o->run();
                        }
                    }',
            ],
            'narrowedPropertyOfAPlainObjectIsForgottenWhenAssigned' => [
                'code' => '<?php
                    function takeObject(object $something): void {
                        if (isset($something->const) && is_string($something->const)) {
                            $something->const = 5;
                            /** @psalm-check-type-exact $something = object{const:mixed} */;
                        }
                    }',
            ],
            'instanceofANonFinalClassOrAnInterfaceKeepsTheCallablePartOfACallableObject' => [
                'code' => '<?php
                    /** @param pure-callable(int): string $c */
                    function takesCallable(callable $c): void {}

                    /**
                     * @param object&pure-callable(int): string $c
                     * @param callable-object|int $u
                     */
                    function f(object $c, object|int $u): void {
                        if ($c instanceof Countable) {
                            /** @psalm-check-type-exact $c = Countable&(callable-object[pure](int):string) */;
                            echo $c(1);
                            takesCallable($c);
                        }

                        if ($c instanceof ArrayObject) {
                            echo $c(1);
                        }

                        if ($u instanceof Countable) {
                            /** @psalm-check-type-exact $u = Countable&callable-object */;
                            $u();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedFunctionCall'],
                'php_version' => '8.0',
            ],
            'methodExistsKeepsTheCallablePartOfACallableObject' => [
                'code' => '<?php
                    /**
                     * @param callable(int): string $c
                     * @param callable-object $o
                     */
                    function f(callable $c, object $o): void {
                        if (is_object($c) && method_exists($c, "reset")) {
                            $result = $c(1);
                            /** @psalm-check-type-exact $result = string */;
                        }

                        if (method_exists($o, "reset") && method_exists($o, "close")) {
                            $o();
                            $o->close();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofANonFinalClassOrAnInterfaceKeepsTheObjectShape' => [
                'code' => '<?php
                    class Open {}
                    interface Marker {}
                    class WithPrivateFoo {
                        private string $foo = "";
                    }

                    /**
                     * @param object{foo: int} $shape
                     * @param object{foo: int}|int $shape_or_int
                     */
                    function check(object $shape, object|int $shape_or_int): void {
                        if ($shape instanceof Open) {
                            /** @psalm-check-type-exact $shape = Open&object{foo:int} */;
                        }

                        if ($shape instanceof WithPrivateFoo) {
                            /** @psalm-check-type-exact $shape = WithPrivateFoo&object{foo:int} */;
                        }

                        if ($shape instanceof Marker) {
                            /** @psalm-check-type-exact $shape = Marker&object{foo:int} */;
                        }

                        if ($shape_or_int instanceof Open) {
                            /** @psalm-check-type-exact $shape_or_int = Open&object{foo:int} */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertedObjectShapeOfAFinalClassThatDeclaresThePropertyKeepsTheClass' => [
                'code' => '<?php
                    final class Declared { public int $id = 1; }
                    final class Wider {
                        /** @var int|string */
                        public $id = 1;
                    }
                    final class Magic {
                        public function __get(string $name): mixed { return $name; }
                    }

                    /** @psalm-assert-if-true object{id: int} $value */
                    function hasId(mixed $value): bool {
                        return is_object($value) && isset($value->id) && is_int($value->id);
                    }

                    /** @psalm-assert-if-true object{value: string} $value */
                    function hasValue(mixed $value): bool {
                        return is_object($value) && isset($value->value) && is_string($value->value);
                    }

                    enum Suit: string { case Hearts = "h"; }

                    function check(Declared $declared, Wider $wider, Magic $magic, Suit $suit): void {
                        if (hasId($declared)) {
                            /** @psalm-check-type-exact $declared = Declared */;
                        }

                        if (hasId($wider)) {
                            /** @psalm-check-type-exact $wider = Wider&object{id:int} */;
                        }

                        if (hasId($magic)) {
                            /** @psalm-check-type-exact $magic = Magic&object{id:int} */;
                        }

                        if (hasValue($suit)) {
                            /** @psalm-check-type-exact $suit = Suit */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertedCallableObjectKeepsAFinalInvokableClassAndAClosure' => [
                'code' => '<?php
                    final class Invokable { public function __invoke(): void {} }

                    /** @psalm-assert-if-true callable-object $value */
                    function isCallableObject(mixed $value): bool {
                        return is_object($value) && is_callable($value);
                    }

                    function check(Invokable $invokable, Closure $closure, object $object): void {
                        if (isCallableObject($invokable)) {
                            /** @psalm-check-type-exact $invokable = Invokable */;
                        }

                        if (isCallableObject($closure)) {
                            $closure();
                        }

                        if (isCallableObject($object)) {
                            /** @psalm-check-type-exact $object = callable-object */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traversableOrCountableObjectShapeKeepsItsProperties' => [
                'code' => '<?php
                    /** @param object{a: int} $shape */
                    function check(object $shape): int {
                        if ($shape instanceof Traversable) {
                            return $shape->a;
                        }

                        if (is_iterable($shape)) {
                            return $shape->a;
                        }

                        return is_countable($shape) ? $shape->a + count($shape) : 0;
                    }

                    /** @param iterable<mixed, mixed> $iterable */
                    function takesIterable(iterable $iterable): void {}

                    /** @param object{a: int} $shape */
                    function checkIterable(object $shape): void {
                        if (is_iterable($shape)) {
                            takesIterable($shape);
                        }
                    }',
                'assertions' => [],
            ],
            'assertedShapeOfAFinalClassWithMagicMembersIsPossible' => [
                'code' => '<?php
                    final class Magic {
                        private int $id = 1;

                        public function __get(string $name): int { return $this->id; }
                        public function __call(string $name, array $arguments): int { return 1; }
                    }

                    /** @psalm-assert object{id: int} $value */
                    function assertId(mixed $value): void {}

                    function check(Magic $magic): void {
                        assertId($magic);
                    }

                    function checkCallable(object $object): void {
                        if (is_callable([$object, "run"]) && $object instanceof Magic) {
                            $object->run();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'negatedMethodExistsOfAnEnumThatDeclaresTheMethod' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;

                        public function label(): string { return "x"; }
                    }
                    final class Other {}

                    function check(Suit|Other $value): void {
                        if (!method_exists($value, "label")) {
                            /** @psalm-check-type-exact $value = Other */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableMayBeATraversableObject' => [
                'code' => '<?php
                    /** @param callable():int $callable */
                    function check(callable $callable): void {
                        if ($callable instanceof Traversable) {
                            /** @psalm-check-type-exact $callable = Traversable */;
                        }
                    }',
                'assertions' => [],
            ],
            'isObjectNarrowsATemplateBoundedByAnIterable' => [
                'code' => '<?php
                    /**
                     * @template T of iterable<int, string>|int
                     * @param T $value
                     * @return T|null
                     */
                    function check($value) {
                        if (is_object($value)) {
                            foreach ($value as $item) {
                                echo $item;
                            }

                            return $value;
                        }

                        return null;
                    }',
                'assertions' => [],
            ],
            'negatedChecksKeepTheOtherPartsOfANumeric' => [
                'code' => '<?php
                    /** @param numeric $value */
                    function notInt($value): void {
                        if (!is_int($value)) {
                            /** @psalm-check-type-exact $value = float|numeric-string */;
                        }
                    }

                    /** @param numeric $value */
                    function notFloat($value): void {
                        if (!is_float($value)) {
                            /** @psalm-check-type-exact $value = int|numeric-string */;
                        }
                    }

                    /** @param numeric $value */
                    function notString($value): void {
                        if (!is_string($value)) {
                            /** @psalm-check-type-exact $value = float|int */;
                        }
                    }

                    /**
                     * @param numeric $value
                     * @param numeric-string $other
                     */
                    function notTheSameString($value, string $other): void {
                        if ($value !== $other) {
                            /** @psalm-check-type-exact $value = numeric */;
                        }
                    }',
                'assertions' => [],
            ],
            'negatedIsArrayOfAnIterableKeepsItsIntersection' => [
                'code' => '<?php
                    interface HasName { public function name(): string; }

                    /** @param iterable<int, string>&HasName $value */
                    function check(iterable $value): string {
                        if (is_array($value)) {
                            return "";
                        }

                        foreach ($value as $item) {
                            echo $item;
                        }

                        return $value->name();
                    }',
                'assertions' => [],
            ],
            'negatedIsObjectOfAnIterableWithoutArrayKeysIsTheEmptyArray' => [
                'code' => '<?php
                    /** @param iterable<object, string> $value */
                    function check(iterable $value): void {
                        if (!is_object($value)) {
                            /** @psalm-check-type-exact $value = array<never, never> */;
                        }
                    }',
                'assertions' => [],
            ],
            'notInstanceofTraversableOfAnIterableIsAnArray' => [
                'code' => '<?php
                    /** @param iterable<object, string> $value */
                    function withoutArrayKeys(iterable $value): void {
                        if (!$value instanceof Traversable) {
                            /** @psalm-check-type-exact $value = array<never, never> */;
                        }
                    }

                    /** @param iterable<int, string>|ArrayObject<int, string> $value */
                    function withATraversable(iterable $value): void {
                        if (!$value instanceof Traversable) {
                            /** @psalm-check-type-exact $value = array<int, string> */;
                        }
                    }',
            ],
            'negatedIsCountableOfAnIterableIsATraversable' => [
                'code' => '<?php
                    /** @param iterable<int, string> $value */
                    function check(iterable $value): void {
                        if (!is_countable($value)) {
                            /** @psalm-check-type-exact $value = Traversable<int, string> */;
                        }
                    }',
            ],
            'iterableIntersectedWithAnIterableMayBeAnArray' => [
                'code' => '<?php
                    /** @param iterable<int, object>&iterable<array-key, object> $value */
                    function check(iterable $value): int {
                        return !is_object($value) ? count($value) : 0;
                    }

                    /** @param iterable<int, object>&iterable<array-key, object> $value */
                    function checkTraversable(iterable $value): int {
                        return !$value instanceof Traversable ? count($value) : 0;
                    }',
                'assertions' => [],
            ],
            'negatedEqualityWithAnyBoolOrResourceRemovesTheTypesOfOneValue' => [
                'code' => '<?php
                    /** @psalm-assert !=bool $value */
                    function notBool(mixed $value): void {}
                    /** @psalm-assert !=resource $value */
                    function notResource(mixed $value): void {}

                    /**
                     * @param int|false $number
                     * @param int|resource $stream
                     */
                    function check($number, $stream): int {
                        notBool($number);
                        notResource($stream);

                        return $number + $stream;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedIsStringOfACallableKeepsItsSignature' => [
                'code' => '<?php
                    /** @param callable(int): string $callable */
                    function check(callable $callable): void {
                        if (!is_string($callable) && !is_array($callable)) {
                            /** @psalm-check-type-exact $callable = callable-object(int): string */;
                        }
                    }

                    /** @param pure-callable $callable */
                    function checkPure(callable $callable): void {
                        if (!is_scalar($callable) && !is_array($callable)) {
                            /** @psalm-check-type-exact $callable = callable-object[pure] */;
                        }
                    }',
                'assertions' => [],
            ],
            'negatedIsCallableNarrowsATemplate' => [
                'code' => '<?php
                    /**
                     * @template T of callable|int
                     * @param T $value
                     */
                    function check($value): int {
                        return is_callable($value) ? 0 : $value;
                    }',
                'assertions' => [],
            ],
            'arrayKeyExistsOfAClassNameKeepsTheShape' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}

                    /** @param array{5: string, Foo?: int} $shape */
                    function check(array $shape): void {
                        if (array_key_exists(Foo::class, $shape)) {
                            /** @psalm-check-type-exact $shape = array{5: string, Foo::class: int} */;
                        }
                    }

                    /** @param array{5: string, ...<string, int>} $shape */
                    function checkFallback(array $shape): void {
                        if (array_key_exists(Bar::class, $shape)) {
                            /** @psalm-check-type-exact $shape = array{5: string, Bar::class: int, ...<string, int>} */;
                        }
                    }

                    /** @param class-string $class */
                    function takesClass(string $class): void {
                        echo $class;
                    }

                    /** @param array{Foo: int} $shape */
                    function checkKeyThatIsAlwaysThere(array $shape): void {
                        if (array_key_exists(Foo::class, $shape)) {
                            takesClass(array_key_first($shape));
                        }
                    }',
                'assertions' => [],
            ],
            'closedResourceIsTruthyLikeAnyResource' => [
                'code' => '<?php
                    /** @param resource|closed-resource|null $stream */
                    function check($stream): bool {
                        return $stream ? true : false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'sealArray' => [
                'code' => '<?php
                    /** @var array */
                    $a = [];

                    assert(isset($a["a"]));
                    assert(count($a) === 1);
                    ',
                'assertions' => [
                    '$a===' => 'array{a: mixed}',
                ],
            ],
            'sealedArrayCount' => [
                'code' => '<?php
                    $a = random_int(0,1) ? [] : [0, 1];

                    $b = null;
                    if (count($a) === 2) {
                        $b = $a;
                    }',
                'assertions' => [
                    '$a===' => 'array<never, never>|list{0, 1}',
                    '$b===' => 'list{0, 1}|null',
                ],
            ],
            'sealedArrayMagic' => [
                'code' => '<?php

                /** @var array{invoice?: string, utd?: "utd", cancel_agreement?: "test", installment?: "test"} */
                $b = [];


                $buttons = [];
                foreach ($b as $text) {
                    $buttons[] = $text;
                }
                if (count($buttons) === 0) {
                    echo "Zero";
                }


                /** @var ?string */
                $test = null;
                $urls = array_filter([$test]);

                $mainUrlSet = false;
                foreach ($urls as $_) {
                    if (!$mainUrlSet) {
                        $mainUrlSet = true;
                    }
                }
                if (!$mainUrlSet) {
                    echo "SKIP";
                }


                /**
                 * @param string|list<bool|array{0:string, 1:string}> $time
                 */
                function mapTime($time): void
                {
                    $atime = is_array($time) ? $time : [];
                    if ($time === "24h") {
                        return;
                    }

                    for ($day = 0; $day < 7; ++$day) {
                        if (!array_key_exists($day, $atime) || !is_array($atime[$day])) {
                            continue;
                        }

                        $dayWh = $atime[$day];
                        array_pop($dayWh);
                    }
                }',
                'assertions' => [
                    '$buttons===' => 'list<string>',
                    '$urls===' => 'list{0?: non-falsy-string}',
                    '$mainUrlSet===' => 'bool',
                ],
            ],
            'validSealedArrayAssertions' => [
                'code' => '<?php
                    /** @var array{a: string, b: string, c?: string} */
                    $a = [];

                    if (count($a) > 2) {
                        echo "Have C!";
                    }

                    if (count($a) < 3) {
                        echo "Do not have C!";
                    }
                ',
            ],
            'validSealedArrayAssertions2' => [
                'code' => '<?php
                    /** @var array{a: string, b: string, c?: string} */
                    $a = [];

                    assert(count($a) > 2);
                ',
                'assertions' => [
                    '$a===' => 'array{a: string, b: string, c: string}',
                ],
            ],
            'instanceOfInterface' => [
                'code' => '<?php
                    interface Supplier {
                        public function get(): iterable;
                    }

                    class SomeClass {
                        protected Supplier|iterable $prop;

                        public function __construct(Supplier|iterable $value) {
                            $this->prop = $value;
                        }

                        public function do(): void {
                            $var = $this->prop;

                            if ($var instanceof Supplier) {
                                $var->get();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullableMethodWithTernaryGuard' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(A $a = null) {
                            $b = $a ? $a->fooFoo() : null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithTernaryIfNullGuard' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(A $a = null) {
                            $b = $a === null ? null : $a->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithTernaryEmptyGuard' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(A $a = null) {
                            $b = empty($a) ? null : $a->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithTernaryIsNullGuard' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(A $a = null) {
                            $b = is_null($a) ? null : $a->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithIfGuard' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(A $a = null) {
                            if ($a) {
                                $a->fooFoo();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithTernaryGuardWithThis' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @var A|null */
                        public $a;

                        /** @return void */
                        public function barBar(A $a = null) {
                            $this->a = $a;
                            $b = $this->a ? $this->a->fooFoo() : null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithTernaryIfNullGuardWithThis' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @var A|null */
                        public $a;

                        /** @return void */
                        public function barBar(A $a = null) {
                            $this->a = $a;
                            $b = $this->a === null ? null : $this->a->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithIfGuardWithThis' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @var A|null */
                        public $a;

                        /** @return void */
                        public function barBar(A $a = null) {
                            $this->a = $a;

                            if ($this->a) {
                                $this->a->fooFoo();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithExceptionThrown' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            if (!$one) {
                                throw new Exception();
                            }

                            $one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithRedefinitionAndElse' => [
                'code' => '<?php
                    class One {
                        /** @var int|null */
                        public $two;

                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            if (!$one) {
                                $one = new One();
                            }
                            else {
                                $one->two = 3;
                            }

                            $one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithBooleanIfGuard' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null, Two $two = null) {
                            if ($one && $two) {
                                $two->fooFoo();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithNonNullBooleanIfGuard' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null, Two $two = null) {
                            if ($one !== null && $two) {
                                $one->fooFoo();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithNonNullBooleanIfGuardAndBooleanAnd' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null, Two $two = null) {
                            if ($one !== null && ($two || rand(0, 1))) {
                                $one->fooFoo();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodInConditionWithIfGuardBefore' => [
                'code' => '<?php
                    class One {
                        /** @var string */
                        public $a = "";

                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null, Two $two = null) {
                            if ($one === null) {
                                return;
                            }

                            if (!$one->a && $one->fooFoo()) {
                                // do something
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithBooleanIfGuardBefore' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null, Two $two = null) {
                            if ($one === null || $two === null) {
                                return;
                            }

                            $one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedRedefinition' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            if ($one === null) {
                                $one = new One();
                            }

                            $one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedRedefinitionInElse' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            if ($one) {
                                // do nothing
                            }
                            else {
                                $one = new One();
                            }

                            $one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedNestedRedefinition' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            $a = rand(0, 4);

                            if ($one === null) {
                                if ($a === 4) {
                                    $one = new One();
                                }
                                else {
                                    $one = new One();
                                }
                            }

                            $one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedSwitchRedefinition' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            $a = rand(0, 4);

                            if ($one === null) {
                                switch ($a) {
                                    case 4:
                                        $one = new One();
                                        break;

                                    default:
                                        $one = new One();
                                        break;
                                }
                            }

                            $one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedSwitchRedefinitionDueToException' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /**
                         * @return void
                         */
                        public function barBar(One $one = null) {
                            $a = rand(0, 4);

                            if ($one === null) {
                                switch ($a) {
                                    case 4:
                                        $one = new One();
                                        break;

                                    default:
                                        throw new \Exception("bad");
                                }
                            }

                            $one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedSwitchThatAlwaysReturns' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            $a = rand(0, 4);

                            if ($one === null) {
                                switch ($a) {
                                    case 4:
                                        return;

                                    default:
                                        return;
                                }
                            }

                            $one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedNestedRedefinitionWithReturn' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            $a = rand(0, 4);

                            if ($one === null) {
                                if ($a === 4) {
                                    $one = new One();
                                    return;
                                }
                                else {
                                    $one = new One();
                                }
                            }

                            $one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedNestedRedefinitionWithElseReturn' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            $a = rand(0, 4);

                            if ($one === null) {
                                if ($a === 4) {
                                    $one = new One();
                                }
                                else {
                                    $one = new One();
                                    return;
                                }
                            }

                            $one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedNestedRedefinitionWithElseifReturn' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            $a = rand(0, 4);

                            if ($one === null) {
                                if ($a === 4) {
                                    $one = new One();
                                }
                                else if ($a === 3) {
                                    // do nothing
                                    return;
                                }
                                else {
                                    $one = new One();
                                }
                            }

                            $one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedSwitchBreak' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            $a = 4;

                            switch ($a) {
                                case 4:
                                    if ($one === null) {
                                        break;
                                    }

                                    $one->fooFoo();
                                    break;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedRedefinitionOnThis' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @var One|null */
                        public $one;

                        /** @return void */
                        public function barBar(One $one = null) {
                            $this->one = $one;

                            if ($this->one === null) {
                                $this->one = new One();
                            }

                            $this->one->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'arrayUnionTypeAssertion' => [
                'code' => '<?php
                    $ids = (1 + 1 === 2) ? [] : null;

                    if ($ids === null) {
                        $ids = [];
                    }',
                'assertions' => [
                    '$ids' => 'array<never, never>',
                ],
            ],
            'arrayUnionTypeAssertionWithIsArray' => [
                'code' => '<?php
                    $ids = (1 + 1 === 2) ? [] : null;

                    if (!is_array($ids)) {
                        $ids = [];
                    }',
                'assertions' => [
                    '$ids' => 'array<never, never>',
                ],
            ],
            '2dArrayUnionTypeAssertionWithIsArray' => [
                'code' => '<?php
                    /** @return array<array<string>>|null */
                    function foo() {
                        $ids = rand(0, 1) ? [["hello"]] : null;

                        if (is_array($ids)) {
                            return $ids;
                        }

                        return null;
                    }',
            ],
            'variableReassignment' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function barBar() {}
                    }

                    $one = new One();

                    $one = new Two();

                    $one->barBar();',
            ],
            'variableReassignmentInIf' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function barBar() {}
                    }

                    $one = new One();

                    if (1 + 1 === 2) {
                        $one = new Two();

                        $one->barBar();
                    }',
            ],
            'unionTypeFlow' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function barBar() {}
                    }

                    class Three {
                        /** @return void */
                        public function baz() {}
                    }

                    /** @var One|Two|Three|null */
                    $var = null;

                    if ($var instanceof One) {
                        $var->fooFoo();
                    }
                    else {
                        if ($var instanceof Two) {
                            $var->barBar();
                        }
                        else if ($var) {
                            $var->baz();
                        }
                    }',
            ],
            'unionTypeFlowWithThrow' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    /** @return void */
                    function a(One $var = null) {
                        if (!$var) {
                            throw new \Exception("some exception");
                        }
                        else {
                            $var->fooFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'unionTypeFlowWithElseif' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    /** @var One|null */
                    $var = null;

                    if (rand(0,100) === 5) {

                    }
                    elseif (!$var) {

                    }
                    else {
                        $var->fooFoo();
                    }',
            ],
            'typedAdjustment' => [
                'code' => '<?php
                    $var = 0;

                    if (5 + 3 === 8) {
                        $var = "hello";
                    }

                    echo $var;',
                'assertions' => [
                    '$var' => 'int|string',
                ],
            ],
            'typeMixedAdjustment' => [
                'code' => '<?php
                    $var = 0;

                    $arr = ["hello"];

                    if (5 + 3 === 8) {
                        $var = $arr[0];
                    }

                    echo $var;',
                'assertions' => [
                    '$var' => 'int|string',
                ],
            ],
            'typeAdjustmentIfNull' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    $var = rand(0,10) > 5 ? new A : null;

                    if ($var === null) {
                        $var = new B;
                    }',
                'assertions' => [
                    '$var' => 'A|B',
                ],
            ],
            'whileTrue' => [
                'code' => '<?php
                    class One {
                        /**
                         * @return array|false
                         */
                        public function fooFoo(){
                            return rand(0,100) ? ["hello"] : false;
                        }

                        /** @return void */
                        public function barBar(){
                            while ($row = $this->fooFoo()) {
                                $row[0] = "bad";
                            }
                        }
                    }',
            ],
            'passingParam' => [
                'code' => '<?php
                    class A {}

                    class B {
                        /** @return void */
                        public function barBar(A $a) {}
                    }

                    $b = new B();
                    $b->barBar(new A);',
            ],
            'nullToNullableParam' => [
                'code' => '<?php
                    class A {}

                    class B {
                        /** @return void */
                        public function barBar(A $a = null) {}
                    }

                    $b = new B();
                    $b->barBar(null);',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'objectToNullableObjectParam' => [
                'code' => '<?php
                    class A {}

                    class B {
                        /** @return void */
                        public function barBar(A $a = null) {}
                    }

                    $b = new B();
                    $b->barBar(new A);',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'paramCoercion' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                        /** @return void */
                        public function barBar() {}
                    }

                    class C {
                        /** @return void */
                        function fooFoo(A $a) {
                            if ($a instanceof B) {
                                $a->barBar();
                            }
                        }
                    }',
            ],
            'paramElseifCoercion' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                        /** @return void */
                        public function barBar() {}
                    }
                    class C extends A {
                        /** @return void */
                        public function baz() {}
                    }

                    class D {
                        /** @return void */
                        function fooFoo(A $a) {
                            if ($a instanceof B) {
                                $a->barBar();
                            }
                            elseif ($a instanceof C) {
                                $a->baz();
                            }
                        }
                    }',
            ],
            'plusPlus' => [
                'code' => '<?php
                    $a = 0;
                    $b = $a++;',
                'assertions' => [
                    '$a===' => '1',
                ],
            ],
            'typedValueAssertion' => [
                'code' => '<?php
                    /**
                     * @param array|string $a
                     */
                    function fooFoo($a): void {
                        $b = "aadad";

                        if ($a === $b) {
                            echo substr($a, 1);
                        }
                    }',
            ],
            'identicalNonEmptyListAndListOfNonEmptyString' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<string> $a
                     * @param list<non-empty-string> $b
                     */
                    function foo(array $a, array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = non-empty-list<non-empty-string> */
                            /** @psalm-check-type-exact $b = non-empty-list<non-empty-string> */
                        }
                    }',
            ],
            'identicalNullableNonEmptyListAndListOfNonEmptyString' => [
                'code' => '<?php
                    /**
                     * @param ?non-empty-list<string> $a
                     * @param ?list<non-empty-string> $b
                     */
                    function foo(?array $a, ?array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = non-empty-list<non-empty-string>|null */
                            /** @psalm-check-type-exact $b = non-empty-list<non-empty-string>|null */
                        }
                    }',
            ],
            'identicalNullableListsWithoutACommonValue' => [
                'code' => '<?php
                    /**
                     * @param ?list<int> $a
                     * @param ?list<string> $b
                     * @param ?non-empty-list<int> $c
                     */
                    function foo(?array $a, ?array $b, ?array $c): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = array<never, never>|null */
                        }
                        if ($c === $b) {
                            /** @psalm-check-type-exact $c = null */
                        }
                    }',
            ],
            'identicalNullableListsOfIntAndFloat' => [
                'code' => '<?php
                    /**
                     * @param ?list<int> $a
                     * @param ?list<float> $b
                     */
                    function foo(?array $a, ?array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = array<never, never>|null */
                        }
                    }',
            ],
            'identicalListsOfShapesThatCannotBeIntersected' => [
                'code' => '<?php
                    /**
                     * @param list<array{x: int|string}> $a
                     * @param ?list<array{x: int|bool}> $b
                     */
                    function nestedShapes(array $a, ?array $b): int {
                        if ($a === $b && $a !== []) {
                            return 1;
                        }
                        return 0;
                    }',
            ],
            'identicalListsOfIntersectionsOfTheSameClass' => [
                'code' => '<?php
                    interface I1 {}
                    interface I2 {}
                    class A {}

                    /**
                     * @param list<A&I1> $a
                     * @param ?list<A&I2> $b
                     */
                    function intersections(array $a, ?array $b): void {
                        if ($a === $b && $a !== []) {}
                    }',
            ],
            'identicalListsOfWhichOnlySomeValueTypesCanBeIntersected' => [
                'code' => '<?php
                    /**
                     * @param list<array{x: int|string}|int> $a
                     * @param ?list<array{x: int|bool}|int> $b
                     */
                    function partialOverlap(array $a, ?array $b): void {
                        if ($a === $b && $a !== []) {
                            if (is_array($a[0])) {}
                        }
                    }

                    /**
                     * @param list<(Closure(int): void)|null> $a
                     * @param ?list<(Closure(string): void)|null> $b
                     */
                    function closuresOrNull(array $a, ?array $b): void {
                        if ($a === $b && $a !== []) {
                            if ($a[0] !== null) {}
                        }
                    }

                    /**
                     * @param ?list<list<array{x: int|string}|int>> $a
                     * @param list<list<array{x: int|bool}|int>> $b
                     */
                    function nestedPartialOverlap(?array $a, array $b): void {
                        if ($b === $a && $b !== [] && $b[0] !== []) {
                            if (is_array($b[0][0])) {}
                        }
                    }',
            ],
            'identicalListsOfArraysOfWhichOnlySomeValueTypesCanBeIntersected' => [
                'code' => '<?php
                    /**
                     * @param list<array<string, array{x: int|string}|int>> $a
                     * @param ?list<array<string, array{x: int|bool}|int>> $b
                     */
                    function listOfArrays(array $a, ?array $b): void {
                        if ($a === $b && $a !== []) {
                            foreach ($a[0] as $v) {
                                if (is_array($v)) {}
                            }
                        }
                    }

                    /**
                     * @param list<iterable<string, array{x: int|string}|int>> $a
                     * @param ?list<iterable<string, array{x: int|bool}|int>> $b
                     */
                    function listOfIterables(array $a, ?array $b): void {
                        if ($a === $b && $a !== []) {
                            foreach ($a[0] as $v) {
                                if (is_array($v)) {}
                            }
                        }
                    }

                    /**
                     * @param list<array<string, array{x: int|string}|int>> $a
                     * @param ?list<iterable<string, array{x: int|bool}|int>> $b
                     */
                    function arraysAndIterables(array $a, ?array $b): void {
                        if ($a === $b && $a !== []) {
                            foreach ($a[0] as $v) {
                                if (is_array($v)) {}
                            }
                        }
                    }

                    /**
                     * @param list<list<array{x: int|string}|int>> $a
                     * @param ?list<array<int, array{x: int|bool}|int>> $b
                     */
                    function listsAndArrays(array $a, ?array $b): void {
                        if ($a === $b && $a !== []) {
                            foreach ($a[0] as $v) {
                                if (is_array($v)) {}
                            }
                        }
                    }

                    /**
                     * @param list<array<string, (Closure(int): void)|null>> $a
                     * @param ?list<array<string, (Closure(string): void)|null>> $b
                     */
                    function arraysOfClosures(array $a, ?array $b): void {
                        if ($a === $b && $a !== []) {
                            foreach ($a[0] as $v) {
                                if ($v !== null) {}
                            }
                        }
                    }

                    /**
                     * @param list<array<string, array<string, array{x: int|string}|int>>> $a
                     * @param ?list<array<string, array<string, array{x: int|bool}|int>>> $b
                     */
                    function arraysOfArrays(array $a, ?array $b): void {
                        if ($a === $b && $a !== []) {
                            foreach ($a[0] as $values) {
                                foreach ($values as $v) {
                                    if (is_array($v)) {}
                                }
                            }
                        }
                    }',
            ],
            'identicalListsOfArraysOfSeveralValueTypes' => [
                'code' => '<?php
                    /**
                     * @param list<array<string, int|string>> $a
                     * @param ?list<array<string, int|null>> $b
                     */
                    function foo(array $a, ?array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = list<array<string, int>> */
                        }
                    }',
            ],
            'identicalNullableListsOfSeveralValueTypes' => [
                'code' => '<?php
                    final class B {}

                    /**
                     * @param ?list<int|string|B> $a
                     * @param ?list<int|float|B|null> $b
                     */
                    function foo(?array $a, ?array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = list<B|int>|null */
                        }
                    }',
            ],
            'identicalListsOfOverlappingArrays' => [
                'code' => '<?php
                    /**
                     * @param list<array<array-key, int>> $a
                     * @param ?list<array<int, int|string>> $b
                     */
                    function nestedArrays(array $a, ?array $b): int {
                        if ($a === $b && $a !== []) {
                            return 1;
                        }
                        return 0;
                    }',
            ],
            'identicalListsOfAShapeAndAnOverlappingArray' => [
                'code' => '<?php
                    /**
                     * @param list<array{a: int|string}> $a
                     * @param ?list<array<string, string|bool>> $b
                     */
                    function shapeVsArray(array $a, ?array $b): int {
                        if ($a === $b && $a !== []) {
                            return 1;
                        }
                        return 0;
                    }',
            ],
            'identicalListsOfATemplateIndexedAccessAndStrings' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int|string>
                     * @template K of key-of<T>
                     * @param T $t
                     * @param K $k
                     * @param list<T[K]> $a
                     * @param ?list<string> $b
                     */
                    function indexedAccess(array $t, string $k, array $a, ?array $b): void {
                        if ($a === $b && $a !== []) {
                        }
                    }',
            ],
            'identicalListsOfClosuresOfDifferentParams' => [
                'code' => '<?php
                    /**
                     * @param list<Closure(int):void> $a
                     * @param ?list<Closure(string):void> $b
                     */
                    function closures(array $a, ?array $b): int {
                        if ($a === $b && $a !== []) {
                            return 1;
                        }
                        return 0;
                    }',
            ],
            'identicalListsOfClassStringsOfTwoInterfaces' => [
                'code' => '<?php
                    interface I1 {}
                    interface I2 {}

                    /**
                     * @param list<class-string<I1>> $a
                     * @param ?list<class-string<I2>> $b
                     */
                    function classStrings(array $a, ?array $b): int {
                        if ($a === $b && $a !== []) {
                            return 1;
                        }
                        return 0;
                    }',
            ],
            'identicalListsOfGenericObjectsOfDifferentParams' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /**
                     * @param list<Box<int>> $a
                     * @param ?list<Box<string>> $b
                     */
                    function genericObjects(array $a, ?array $b): int {
                        if ($a === $b && $a !== []) {
                            return 1;
                        }
                        return 0;
                    }',
            ],
            'identicalListsOfOverlappingStringsAndInts' => [
                'code' => '<?php
                    /**
                     * @param list<numeric-string> $a
                     * @param ?list<lowercase-string> $b
                     * @param list<callable-string> $c
                     * @param list<int<0, 5>> $d
                     * @param ?list<int<3, 9>> $e
                     */
                    function scalars(array $a, ?array $b, array $c, array $d, ?array $e): int {
                        if ($a === $b && $a !== []) {
                            return 1;
                        }
                        if ($c === $b && $c !== []) {
                            return 2;
                        }
                        if ($d === $e && $d !== []) {
                            return 3;
                        }
                        return 0;
                    }',
            ],
            'identicalShapesWithOptionalKey' => [
                'code' => '<?php
                    /**
                     * @param array{id: int, name?: string} $a
                     * @param array{id: int|string} $b
                     */
                    function foo(array $a, array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = array{id: int} */
                            /** @psalm-check-type-exact $b = array{id: int} */
                        }
                    }',
            ],
            'identicalShapesWithDifferentOptionalKeys' => [
                'code' => '<?php
                    /**
                     * @param array{id: int, name?: string} $a
                     * @param array{id: int, tags?: list<string>} $b
                     */
                    function foo(array $a, array $b): bool {
                        if ($a === $b) {
                            return true;
                        }

                        return false;
                    }',
            ],
            'identicalListAndShapeWithOptionalKey' => [
                'code' => '<?php
                    /**
                     * @param list<int|string> $a
                     * @param array{0: int, 1?: int} $b
                     */
                    function foo(array $a, array $b): bool {
                        if ($a === $b) {
                            return true;
                        }

                        return false;
                    }',
            ],
            'identicalShapesWithDisjointOptionalKey' => [
                'code' => '<?php
                    /**
                     * @param array{a?: int, b?: int} $a
                     * @param array{a?: string, b?: int} $b
                     */
                    function foo(array $a, array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = array{b?: int} */
                            /** @psalm-check-type-exact $b = array{b?: int} */
                        }
                    }',
            ],
            'identicalShapesWithOnlyDisjointOptionalKeys' => [
                'code' => '<?php
                    /**
                     * @param array{a?: int} $a
                     * @param array{a?: string} $b
                     */
                    function foo(array $a, array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = array<never, never> */
                        }
                    }',
            ],
            'identicalShapesWithFallbackKeepTheirDisjointOptionalKey' => [
                'code' => '<?php
                    /**
                     * @param array{a?: int, ...<string, int|string>} $a
                     * @param array{a?: string, ...<string, int|string>} $b
                     */
                    function foo(array $a, array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = array{a?: int, ...<string, int|string>} */
                        }
                    }',
            ],
            'identicalListsWithDisjointFirstOptionalKeyAreEmpty' => [
                'code' => '<?php
                    /**
                     * @param list{0?: int, 1?: int} $a
                     * @param list{0?: string, 1?: int} $b
                     */
                    function foo(array $a, array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = array<never, never> */
                        }
                    }',
            ],
            'identicalOpenShapesWithDisjointOptionalKeyKeepTheirRequiredKey' => [
                'code' => '<?php
                    /**
                     * @param array{id: int, a?: int, ...<string, int|string>} $a
                     * @param array{id: int|string, a?: string, ...<string, int|string>} $b
                     */
                    function foo(array $a, array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = array{a?: int, id: int, ...<string, int|string>} */
                        }
                    }',
            ],
            'identicalShapesWithOptionalArraysOfOtherValuesKeepThemEmpty' => [
                'code' => '<?php
                    /**
                     * @param array{items?: array<int>, tag?: bool} $a
                     * @param array{items?: array<string>, tag?: bool} $b
                     */
                    function foo(array $a, array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = array{items?: array<never, never>, tag?: bool} */
                        }
                    }',
            ],
            'identicalShapesWithOptionalValuesThatOverlapInAnEmptyArrayKeepIt' => [
                'code' => '<?php
                    /**
                     * @param array{items?: array<int>|string, tag?: bool} $a
                     * @param array{items?: array<string>|string, tag?: bool} $b
                     */
                    function foo(array $a, array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = array{items?: array<never, never>|string, tag?: bool} */
                        }
                    }',
            ],
            'identicalNestedShapesWithOptionalValuesThatOverlapInAnEmptyArrayKeepIt' => [
                'code' => '<?php
                    /**
                     * @param array{o: array{items?: array<int>|string}} $a
                     * @param array{o: array{items?: array<string>|string}} $b
                     */
                    function foo(array $a, array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = array{o: array{items?: array<never, never>|string}} */
                        }
                    }',
            ],
            'identicalArraysOfShapesWithOptionalValuesThatOverlapInAnEmptyArrayKeepIt' => [
                'code' => '<?php
                    /**
                     * @param array<int, array{items?: array<int>|string}> $a
                     * @param array<int, array{items?: array<string>|string}> $b
                     */
                    function foo(array $a, array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = array<int, array{items?: array<never, never>|string}> */
                        }
                    }',
            ],
            'identicalListsWithDisjointOptionalElementExcludeTheNextOnes' => [
                'code' => '<?php
                    /**
                     * @param list{0?: int, 1?: string, 2?: bool} $a
                     * @param list{0?: int, 1?: float, 2?: bool} $b
                     */
                    function foo(array $a, array $b): void {
                        if ($a === $b) {
                            /** @psalm-check-type-exact $a = list{0?: int} */
                        }
                    }',
            ],
            'isIntOnUnaryPlus' => [
                'code' => '<?php
                    $a = +(string) getenv("A");
                    if (!is_int($a)) {
                    }',
            ],
            'suppressOneSuppressesAll' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function fooFoo() {}

                        /** @return void */
                        public function barFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(A $a = null) {
                            /** @psalm-suppress PossiblyNullReference */
                            $a->fooFoo();

                            $a->barFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'trueFalseTest' => [
                'code' => '<?php
                    class A {
                        /** @return true */
                        public function returnsTrue() { return true; }

                        /** @return false */
                        public function returnsFalse() { return false; }

                        /** @return bool */
                        public function returnsBool() {
                            if (rand() % 2 > 0) {
                                return true;
                            }
                            return false;
                        }
                    }',
            ],
            'intersectionTypeAfterInstanceof' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class A {
                      /** @var string|null */
                      public $foo;

                      public static function getFoo(): void {
                        $a = new static();
                        if ($a instanceof I) {}
                        $a->foo = "bar";
                      }
                    }

                    interface I {}',
            ],
            'intersectionTypeInsideInstanceof' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class A {
                      /** @var string|null */
                      public $foo;

                      public static function getFoo(): void {
                        $a = new static();
                        if ($a instanceof I) {
                          takesI($a);
                          takesA($a);
                        }
                      }
                    }

                    interface I {}

                    function takesI(I $i): void {}
                    function takesA(A $i): void {}',
            ],
            'intersectionInNamespace' => [
                'code' => '<?php
                    namespace NS;
                    use Countable;

                    class Item {}
                    /**
                     * @var iterable<Item>&Countable $collection
                     */
                    $collection = [];
                    count($collection);

                    /**
                     * @param iterable<Item>&Countable $collection
                     */
                    function mycount($collection): int {
                        return count($collection);
                    }
                    mycount($collection);',
            ],
            'scalarTypeParam' => [
                'code' => '<?php
                    /**
                     * @param scalar $var
                     */
                    function test($var): void {}

                    test("a");
                    test(1);
                    test(1.1);
                    test(true);
                    test(false);',
            ],
            'assignOpUpdateArray' => [
                'code' => '<?php
                    $optgroup = ["a" => ""];

                    if (rand(0, 1)) {
                        $optgroup["a"] .= "v";
                    }

                    if ($optgroup["a"] !== "") {}',
            ],
            'redefineArrayKeyInsideIsStringConditional' => [
                'code' => '<?php
                    /**
                     * @param string|int $key
                     */
                    function get($key, array $arr) : void {
                        if (!isset($arr[$key])) {
                            if (is_string($key)) {
                                $key = "p" . $key;
                            }

                            if (!isset($arr[$key])) {}
                        }
                    }',
            ],
            'redefineArrayKeyInsideIsStringConditionalElse' => [
                'code' => '<?php
                    /**
                     * @param string|int $key
                     */
                    function get($key, array $arr) : void {
                        if (!isset($arr[$key])) {
                            if (!is_string($key)) {
                                // do nothing
                            } else {
                                $key = "p" . $key;
                            }

                            if (!isset($arr[$key])) {}
                        }
                    }',
            ],
            'redefineArrayKeyInsideIsStringConditionalElseif' => [
                'code' => '<?php
                    /**
                     * @param string|int $key
                     */
                    function get($key, array $arr) : void {
                        if (!isset($arr[$key])) {
                            if (!is_string($key)) {
                                // do nothing
                            } elseif (rand(0, 1)) {
                                $key = "p" . $key;
                            }

                            if (!isset($arr[$key])) {}
                        }
                    }',
            ],
            'redefineArrayKeyInsideIsStringConditionalWhile' => [
                'code' => '<?php
                    /**
                     * @param string|int $key
                     */
                    function get($key, array $arr) : void {
                        if (!isset($arr[$key])) {
                            while (rand(0, 1)) {
                                $key = "p" . $key;
                            }

                            if (!isset($arr[$key])) {}
                        }
                    }',
            ],
            'redefineArrayKeyInsideIsIntConditional' => [
                'code' => '<?php
                    /**
                     * @param string|int $key
                     */
                    function get($key, array $arr) : void {
                        if (!isset($arr[$key])) {
                            if (is_int($key)) {
                                $key++;
                            }

                            if (!isset($arr[$key])) {}
                        }
                    }',
            ],
            'arrayKeyCanBeNumeric' => [
                'code' => '<?php
                    /** @param array<string> $arr */
                    function foo(array $arr) : void {
                        foreach ($arr as $k => $_) {
                            if (is_numeric($k)) {}
                            if (!is_numeric($k)) {}
                        }
                    }',
            ],
            'narrowScalar' => [
                'code' => '<?php
                    /** @var scalar $s */
                    $s = 1;

                    if (!is_int($s) && !is_bool($s) && !is_float($s)) {
                        strlen($s);
                    }',
            ],
            'testIsIntAndAliasesTypeNarrowing' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a;
                    /** @var never $b */
                    $b;
                    /** @var never $c */
                    $c;
                    /** @var never $d */
                    $d;
                    if (is_int($a)) {
                        $b = $a;
                    }
                    if (is_integer($a)) {
                        $c = $a;
                    }
                    if (is_long($a)) {
                        $d = $a;
                    }
                ',
                'assertions' => [
                    '$b===' => 'int',
                    '$c===' => 'int',
                    '$d===' => 'int',
                ],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'narrowWithCountToAllowNonTupleKeyedArray' => [
                'code' => '<?php
                    /**
                     * @param list<string> $arr
                     */
                    function foo($arr): void {
                        if (count($arr) === 2) {
                            consume($arr);
                        }
                    }

                    /**
                     * @param array{0:string, 1: string} $input
                     */
                    function consume($input): void{}',
            ],
            'notDateTimeWithDateTimeInterface' => [
                'code' => '<?php
                    function foo(DateTimeInterface $dateTime): DateTimeInterface {
                        $dateInterval = new DateInterval("P1D");

                        if ($dateTime instanceof DateTime) {
                            $dateTime->add($dateInterval);

                            return $dateTime;
                        } else {
                            return $dateTime->add($dateInterval);
                        }
                    }
                ',
            ],
            'notDateTimeImmutableWithDateTimeInterface' => [
                'code' => '<?php
                    function foo(DateTimeInterface $dateTime): DateTimeInterface {
                        $dateInterval = new DateInterval("P1D");

                        if ($dateTime instanceof DateTimeImmutable) {
                            return $dateTime->add($dateInterval);
                        } else {
                            $dateTime->add($dateInterval);

                            return $dateTime;
                        }
                    }
                ',
            ],
            'CountEqual0MakesNonEmptyArray' => [
                'code' => '<?php
                    function a(array $a): void {
                        if (count($a) === 0) {
                            throw new \LogicException;
                        }
                        expectNonEmptyArray($a);
                    }
                    function b(array $a): void {
                        if (count($a) !== 0) {
                            expectNonEmptyArray($a);
                        }
                    }
                    function c(array $a): void {
                        if (count($a) === 0) {
                            throw new \LogicException;
                        } else {
                            expectNonEmptyArray($a);
                        }
                    }
                    /** @param non-empty-array $a */
                    function expectNonEmptyArray(array $a): array { return $a; }',
            ],
            'isObjectMakesObject' => [
                'code' => '<?php

                    final class test {}

                    /** @var array|int|float|test|null */
                    $a = null;
                    if (\is_object($a)) {
                    }',
            ],
            'multipleComments' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var string $line */
                    /** other comment */
                    echo $line;
                PHP,
                'assertions' => [
                    '$line===' => 'string',
                ],
            ],
            'isArrayNarrowsArithmeticExpressionOffset' => [
                'code' => '<?php
                    function tokenize(string $code, int $i): void {
                        $tokens = \token_get_all($code);
                        if (\is_array($tokens[$i + 1])) {
                            $tokens[$i + 1][2]--;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'isArrayNarrowsArithmeticExpressionOffsetInAndCondition' => [
                'code' => '<?php
                    function tokenize(string $code, int $i): void {
                        $tokens = \token_get_all($code);
                        if (\is_array($tokens[$i + 1]) && $tokens[$i + 1][2] > 0) {
                            $tokens[$i + 1][2]--;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'negatedIssetNarrowsLiteralArithmeticOffset' => [
                'code' => '<?php
                    /** @param string|list{int, int} $foo */
                    function ofListWithLiteralArithmeticOffset($foo): void {
                        if (!isset($foo[0 + 1])) {
                            /** @psalm-check-type-exact $foo = string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'offsetThatIsNoStringNarrowsAwayStringFromItsArray' => [
                'code' => '<?php
                    /** @param list{int, string, int}|string $token */
                    function identical($token): void {
                        if ($token[0] === 393) {
                            /** @psalm-check-type-exact $token = list{393, string, int} */
                        } else {
                            /** @psalm-check-type-exact $token = list{int, string, int}|string */
                        }
                    }

                    /** @param list{int, string, int}|string $token */
                    function isInt($token): void {
                        if (is_int($token[0])) {
                            /** @psalm-check-type-exact $token = list{int, string, int} */
                        }
                    }

                    /** @param array<int, int>|string $token */
                    function genericArray($token): void {
                        if ($token[0] === 5) {
                            /** @psalm-check-type-exact $token = array{0: 5, ...<int, int>} */
                        }
                    }

                    /** @param list{int, string} $token */
                    function takesList(array $token): void {
                        echo $token[1];
                    }

                    /**
                     * @template T of list{int, string}|string
                     * @param T $token
                     */
                    function template($token): void {
                        if ($token[0] === 5) {
                            takesList($token);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'offsetThatIsNoStringNarrowsAwayStringFromAnArrayInAnArray' => [
                'code' => '<?php
                    /** @param array{x: list{int, int}|string} $tokens */
                    function nested(array $tokens): void {
                        if ($tokens["x"][0] === 5) {
                            /** @psalm-check-type-exact $tokens = array{x: list{5, int}} */
                        }
                    }',
            ],
            'offsetThatIsNoStringNarrowsAwayStringFromDisjointShapes' => [
                'code' => '<?php
                    /** @param array{0: 1, a: int}|array{0: 2, b: int}|string|null $token */
                    function disjoint($token): void {
                        if ($token[0] === 1) {
                            /** @psalm-check-type-exact $token = array{0: 1, a: int} */
                        } else {
                            /** @psalm-check-type-exact $token = array{0: 2, b: int}|string|null */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullArrayAccess'],
            ],
            'offsetConditionThatNullPassesKeepsScalarsNextToTheArray' => [
                'code' => '<?php
                    /** @param list{int, int}|false $value */
                    function falsy($value): string {
                        if (!$value[0]) {
                            return $value === false ? "none" : "empty";
                        }

                        return "filled";
                    }

                    /** @param array{0: 1, a: int}|array{0: 2, b: int}|int $value */
                    function disjoint($value): string {
                        if ($value[0] !== 1) {
                            return is_int($value) ? "int" : "shape";
                        }

                        return "first";
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyInvalidArrayAccess'],
            ],
            'offsetThatMayBeAStringKeepsStringNextToItsArray' => [
                'code' => '<?php
                    /** @param list{string, string}|string $token */
                    function looselyEqual($token): void {
                        if ($token[0] == 4) {
                            /** @psalm-check-type-exact $token = list{string, string}|string */
                        }
                    }

                    /** @param list{int, string}|string $token */
                    function notIdentical($token): void {
                        if ($token[0] !== 4) {
                            /** @psalm-check-type-exact $token = list{int, string}|string */
                        }
                    }

                    /** @param list{int, string}|string $token */
                    function negatedIsset($token): void {
                        if (!isset($token[0])) {
                            /** @psalm-check-type-exact $token = string */
                        }
                    }

                    /** @param list{int|null, string}|string $token */
                    function identicalToNull($token): void {
                        if ($token[0] === null) {
                            /** @psalm-check-type-exact $token = list{null, string}|string */
                        }
                    }

                    /** @param list{list{int, int}, int}|string $token */
                    function nestedIsset($token): void {
                        if (!isset($token[0][0])) {
                            /** @psalm-check-type-exact $token = list{list{int, int}, int}|string */
                        }
                    }

                    /** @param array{0?: int, 1?: int}|string $token */
                    function coalesce($token): void {
                        if (($token[0] ?? 5) === 5) {
                            /** @psalm-check-type-exact $token = array{0?: int, 1?: int}|string */
                        }
                    }',
            ],
            'isArrayNarrowsArithmeticExpressionOffsetForNestedWrite' => [
                'code' => '<?php
                    /** @param array<int, array{x: int}|int> $a */
                    function writeNestedArithmeticOffset(array $a, int $i): void {
                        if (\is_array($a[$i + 1])) {
                            $a[$i + 1][\'x\'] = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'isArrayNarrowsNestedArithmeticExpressionOffset' => [
                'code' => '<?php
                    function tokenize(string $code, int $i): void {
                        $tokens = \token_get_all($code);
                        if (\is_array($tokens[($i + 1) * 2])) {
                            $tokens[($i + 1) * 2][2]--;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'isArrayNarrowsArithmeticExpressionOffsetWithTwoVariables' => [
                'code' => '<?php
                    function tokenize(string $code, int $i, int $j): void {
                        $tokens = \token_get_all($code);
                        if (\is_array($tokens[$i + $j])) {
                            $tokens[$i + $j][2]--;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
        ];
    }

    /**
     * @return iterable<string,array{code:string,error_message:string,error_levels?:list<string>,php_version?:string}>
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'instanceofAFinalClassOnAnObjectShapeIsImpossible' => [
                'code' => '<?php
                    final class Closed {}

                    /** @param object{foo: int} $shape */
                    function check(object $shape): void {
                        if ($shape instanceof Closed) {}
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29 - Cannot resolve types for $shape - object{foo:int} does not contain Closed',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertedObjectShapeOfAFinalClassWithoutTheProperty' => [
                'code' => '<?php
                    final class NoId {}

                    /** @psalm-assert object{id: int} $value */
                    function assertId(mixed $value): void {}

                    function check(NoId $value): void {
                        assertId($value);
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'assertedObjectShapeOfAFinalClassWithAnotherPropertyType' => [
                'code' => '<?php
                    final class StringId { public string $id = ""; }

                    /** @psalm-assert object{id: int} $value */
                    function assertId(mixed $value): void {}

                    function check(StringId $value): void {
                        assertId($value);
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'assertedObjectShapeOfAFinalClassWithAPrivateProperty' => [
                'code' => '<?php
                    final class Subject { private int $id = 1; }

                    /** @psalm-assert object{id: int} $value */
                    function assertShape(mixed $value): void {}

                    function check(Subject $value): void {
                        assertShape($value);
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'assertedObjectShapeOfAFinalClassWithAProtectedProperty' => [
                'code' => '<?php
                    final class Subject { protected int $id = 1; }

                    /** @psalm-assert object{id: int} $value */
                    function assertShape(mixed $value): void {}

                    function check(Subject $value): void {
                        assertShape($value);
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'stringableObjectAssertedOfAFinalClassWithoutToString' => [
                'code' => '<?php
                    final class Subject {}

                    /** @psalm-assert stringable-object $value */
                    function assertShape(mixed $value): void {}

                    function check(Subject $value): void {
                        assertShape($value);
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'stringableObjectAssertedOfAFinalClassWithMagicCall' => [
                'code' => '<?php
                    final class Subject {
                        public function __call(string $name, array $arguments): int { return 1; }
                    }

                    /** @psalm-assert stringable-object $value */
                    function assertShape(mixed $value): void {}

                    function check(Subject $value): void {
                        assertShape($value);
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:10',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'stringableObjectAssertedOfAnEnum' => [
                'code' => '<?php
                    enum Subject { case A; }

                    /** @psalm-assert stringable-object $value */
                    function assertShape(mixed $value): void {}

                    function check(Subject $value): void {
                        assertShape($value);
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'instanceofAFinalClassWithAPrivatePropertyOnAnObjectShape' => [
                'code' => '<?php
                    final class Subject { private int $id = 1; }

                    /** @param object{id: int} $shape */
                    function check(object $shape): void {
                        if ($shape instanceof Subject) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'nonEmptyListAssertedOfAnEmptyArray' => [
                'code' => '<?php
                    /** @psalm-assert non-empty-list $value */
                    function assertNonEmptyList(mixed $value): void {}

                    /** @param array<never, never> $value */
                    function check(array $value): void {
                        assertNonEmptyList($value);
                    }',
                'error_message' => 'TypeDoesNotContainType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'instanceofAClassWithAPropertyOfAnotherTypeOnAnObjectShapeIsImpossible' => [
                'code' => '<?php
                    class WithStringFoo {
                        public string $foo = "";
                    }

                    /** @param object{foo: int} $shape */
                    function check(object $shape): void {
                        if ($shape instanceof WithStringFoo) {}
                    }',
                'error_message' => 'Cannot resolve types for $shape - object{foo:int} does not contain WithStringFoo',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assertingAListOfOtherValuesIsImpossible' => [
                'code' => '<?php
                    /** @psalm-assert list<string> $x */
                    function assertStrings(mixed $x): void {}

                    /** @param list<int> $li */
                    function check(array $li): void {
                        assertStrings($li);
                    }',
                'error_message' => 'Cannot resolve types for $li - list<int> does not contain list<string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'identicalNonEmptyListAndListOfOtherValuesIsImpossible' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<int> $a
                     * @param list<string> $b
                     */
                    function foo(array $a, array $b): bool {
                        return $a === $b;
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'possiblyUndefinedVariable' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        $a = 5;
                    }

                    echo $a;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'nullableMethodCall' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(A $a = null) {
                            $a->fooFoo();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'nullableMethodCallWithThis' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @var A|null */
                        protected $a;

                        /** @return void */
                        public function barBar(A $a = null) {
                            $this->a = $a;
                            $this->a->fooFoo();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithIfGuard' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null, Two $two = null) {
                            if ($one) {
                                $two->fooFoo();
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithWrongBooleanIfGuard' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null, Two $two = null) {
                            if ($one || $two) {
                                $two->fooFoo();
                            }
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithWrongIfGuardedBefore' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null, Two $two = null) {
                            if ($two === null) {
                                return;
                            }

                            $one->fooFoo();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithWrongBooleanIfGuardBefore' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null, Two $two = null) {
                            if ($one === null && $two === null) {
                                return;
                            }

                            $one->fooFoo();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedNestedIncompleteRedefinition' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null, Two $two = null) {
                            $a = rand(0, 4);

                            if ($one === null) {
                                if ($a === 4) {
                                    $one = new One();
                                }
                            }

                            $one->fooFoo();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedSwitchRedefinitionNoDefault' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            $a = rand(0, 4);

                            if ($one === null) {
                                switch ($a) {
                                    case 4:
                                        $one = new One();
                                        break;
                                }
                            }

                            $one->fooFoo();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedSwitchRedefinitionEmptyDefault' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            $a = rand(0, 4);

                            if ($one === null) {
                                switch ($a) {
                                    case 4:
                                        $one = new One();
                                        break;

                                    default:
                                        break;
                                }
                            }

                            $one->fooFoo();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'nullableMethodWithGuardedNestedRedefinitionWithUselessElseReturn' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class B {
                        /** @return void */
                        public function barBar(One $one = null) {
                            $a = rand(0, 4);

                            if ($one === null) {
                                if ($a === 4) {
                                    $one = new One();
                                }
                                else if ($a === 3) {
                                    // do nothing
                                }
                                else {
                                    $one = new One();
                                    return;
                                }
                            }

                            $one->fooFoo();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'variableReassignmentInIfWithOutsideCall' => [
                'code' => '<?php
                    class One {
                        /** @return void */
                        public function fooFoo() {}
                    }

                    class Two {
                        /** @return void */
                        public function barBar() {}
                    }

                    $one = new One();

                    if (1 + 1 === 2) {
                        $one = new Two();

                        $one->barBar();
                    }

                    $one->barBar();',
                'error_message' => 'PossiblyUndefinedMethod',
            ],
            'wrongParam' => [
                'code' => '<?php
                    class A {}

                    class B {
                        /** @return void */
                        public function barBar(A $a) {}
                    }

                    $b = new B();
                    $b->barBar(5);',
                'error_message' => 'InvalidArgument',
            ],
            'intToNullableObjectParam' => [
                'code' => '<?php
                    class A {}

                    class B {
                        /** @return void */
                        public function barBar(A $a = null) {}
                    }

                    $b = new B();
                    $b->barBar(5);',
                'error_message' => 'InvalidArgument',
            ],
            'paramCoercionWithBadArg' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                        /** @return void */
                        public function blab() {}
                    }

                    class C {
                        /** @return void */
                        function fooFoo(A $a) {
                            if ($a instanceof B) {
                                $a->barBar();
                            }
                        }
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'nullCheckInsideForeachWithNoLeaveStatement' => [
                'code' => '<?php
                    $a = null;

                    $a->fooBar();',
                'error_message' => 'NullReference',
            ],
            'possiblyUndefinedMethod' => [
                'code' => '<?php
                    class A {
                        public function foo(): void {}
                    }
                    class B {
                        public function other(): void {}
                    }

                    function a(bool $cond): void {
                        if ($cond) {
                            $a = new A();
                        } else {
                            $a = new B();
                        }

                        if ($cond) {
                            $a->foo();
                        }
                    }',
                'error_message' => 'PossiblyUndefinedMethod',
            ],
            'notTrueTest' => [
                'code' => '<?php
                    /** @return true */
                    function returnsTrue() { return rand() % 2 > 0; }
                    ',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'notFalseTest' => [
                'code' => '<?php
                    /** @return false */
                    function returnsFalse() { return rand() % 2 > 0; }
                    ',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'invalidSealedArrayAssertion1' => [
                'code' => '<?php
                    /** @var array{a: string, b: string, c?: string} */
                    $a = [];

                    if (count($a) > 1) {
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'invalidSealedArrayAssertion2' => [
                'code' => '<?php
                    /** @var array{a: string, b: string, c?: string} */
                    $a = [];

                    if (count($a) > 3) {
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'invalidSealedArrayAssertion3' => [
                'code' => '<?php
                    /** @var array{a: string, b: string, c?: string} */
                    $a = [];

                    if (count($a) > 4) {
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'invalidSealedArrayAssertion4' => [
                'code' => '<?php
                    /** @var array{a: string, b: string, c?: string} */
                    $a = [];

                    if (count($a) < 1) {
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'invalidSealedArrayAssertion5' => [
                'code' => '<?php
                    /** @var array{a: string, b: string, c?: string} */
                    $a = [];

                    if (count($a) < 2) {
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'invalidSealedArrayAssertion6' => [
                'code' => '<?php
                    /** @var array{a: string, b: string, c?: string} */
                    $a = [];

                    if (count($a) < 4) {
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'intersectionTypeClassCheckAfterInstanceof' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class A {
                      /** @var string|null */
                      public $foo;

                      public static function getFoo(): void {
                        $a = new static();
                        if ($a instanceof B) {}
                        elseif ($a instanceof C) {}
                        else {}
                        takesB($a);
                      }
                    }

                    class B extends A {}
                    class C extends A {}

                    function takesB(B $i): void {}',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:32 - Argument 1 of takesB expects B,'
                    . ' but parent type A&static provided',
            ],
            'intersectionTypeInterfaceCheckAfterInstanceof' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class A {
                      /** @var string|null */
                      public $foo;

                      public static function getFoo(): void {
                        $a = new static();
                        if ($a instanceof I) {}
                        takesI($a);
                      }
                    }

                    interface I {}

                    function takesI(I $i): void {}',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32 - Argument 1 of takesI expects I, but A&static provided',
            ],
            'finalSubclassCannotSatisfyExistingInterfaceConstraint' => [
                'code' => <<<'PHP'
                    <?php
                    class Association {}
                    interface Many {}
                    final class Other extends Association {}

                    /** @param Association&Many $mapping */
                    function test(Association $mapping): void {
                        if ($mapping instanceof Other) {}
                    }
                    PHP,
                'error_message' => 'DocblockTypeContradiction',
            ],
            'isArrayNarrowingOfArithmeticOffsetForgottenWhenOffsetVariableAssigned' => [
                'code' => '<?php
                    function tokenize(string $code, int $i, int $k): void {
                        $tokens = \token_get_all($code);
                        if (\is_array($tokens[$i + 1])) {
                            $i = $k;
                            $tokens[$i + 1][2]--;
                        }
                    }',
                'error_message' => 'StringIncrement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'isArrayNarrowingOfArithmeticOffsetForgottenWhenSecondVariableAssigned' => [
                'code' => '<?php
                    function tokenize(string $code, int $i, int $j): void {
                        $tokens = \token_get_all($code);
                        if (\is_array($tokens[$i + $j])) {
                            $j = 5;
                            $tokens[$i + $j][2]--;
                        }
                    }',
                'error_message' => 'StringIncrement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'isArrayNarrowingOfArithmeticOffsetDoesNotApplyToADifferentExpression' => [
                'code' => '<?php
                    function tokenize(string $code, int $i): void {
                        $tokens = \token_get_all($code);
                        if (\is_array($tokens[$i + 1])) {
                            $tokens[$i + 2][2]--;
                        }
                    }',
                'error_message' => 'StringIncrement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'isArrayNarrowingOfArithmeticOffsetForgottenWhenElementReplaced' => [
                'code' => '<?php
                    function tokenize(string $code, int $i, string $replacement): void {
                        $tokens = \token_get_all($code);
                        if (\is_array($tokens[$i + 1])) {
                            $tokens[$i + 1] = $replacement;
                            $tokens[$i + 1][2]--;
                        }
                    }',
                'error_message' => 'StringIncrement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'narrowedPropertyOfAPlainObjectIsNotAnotherType' => [
                'code' => '<?php
                    /** @param object{const: int} $something */
                    function takeSpecial(object $something): void {
                        echo $something->const;
                    }

                    function takeObject(object $something): void {
                        if (isset($something->const) && is_string($something->const)) {
                            takeSpecial($something);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'otherPropertyOfAPlainObjectNarrowedByAPropertyIsStillMixed' => [
                'code' => '<?php
                    function f(object $node): void {
                        if ("container" !== $node->type) {
                            return;
                        }

                        echo "x" . $node->id;
                    }',
                'error_message' => 'MixedOperand',
            ],
            'propertyAnObjectShapeDoesNotNameIsFetchedFromItsObjectPart' => [
                'code' => '<?php
                    /** @param array|false|object{response: "upgrade"} $update */
                    function f(array|false|object $update): void {
                        if ($update === false) {
                            return;
                        }

                        echo $update->version;
                    }',
                'error_message' => 'PossiblyInvalidPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
        ];
    }
}
