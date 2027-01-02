<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class FunctionClassStringTemplateTest extends TestCase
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
            'classStringOfATemplateBoundedByATemplateIsForwardedToAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param class-string<T> $class
                     * @return class-string<T>
                     */
                    function same(string $class): string {
                        return $class;
                    }

                    /** @template U of object */
                    abstract class Factory {
                        /**
                         * @template C of U
                         * @param class-string<C> $class
                         * @return C
                         */
                        public function direct(string $class): object {
                            return $this->build($class);
                        }

                        /**
                         * @template C of U
                         * @param class-string<C> $class
                         * @return C
                         */
                        public function throughAFunction(string $class): object {
                            return $this->build(same($class));
                        }

                        /**
                         * @template C2 of U
                         * @param class-string<C2> $class
                         * @return C2
                         */
                        abstract public function build(string $class): object;
                    }',
            ],
            'classStringOfATemplateBoundedByAnotherTemplateNamesItsOwnTemplate' => [
                'code' => '<?php
                    class Animal {
                        /** @return static */
                        public static function make(): static {
                            return new static();
                        }
                    }

                    final class Dog extends Animal {}

                    /**
                     * @template U of Animal
                     * @template C of U
                     * @param class-string<C> $class
                     * @return C
                     */
                    function create(string $class): Animal {
                        return new $class();
                    }

                    /**
                     * @template U of Animal
                     * @template C of U
                     * @param class-string<C> $class
                     * @return U
                     */
                    function createAsTheBound(string $class): Animal {
                        return new $class();
                    }

                    /**
                     * @template U of Animal
                     * @template C of U
                     * @param class-string<C> $class
                     * @return C
                     */
                    function make(string $class): Animal {
                        return $class::make();
                    }

                    /**
                     * @template U of object
                     * @template C of U
                     * @param class-string<C> $class
                     * @return array{C, U}
                     */
                    function both(string $class): array {
                        throw new RuntimeException();
                    }

                    $dog = create(Dog::class);
                    $animal = createAsTheBound(Dog::class);
                    $both = both(Dog::class);
                    $made = make(Dog::class);',
                'assertions' => [
                    '$dog===' => 'Dog',
                    '$animal===' => 'Dog',
                    '$both===' => 'list{Dog, Dog}',
                    '$made===' => 'Dog',
                ],
                'ignored_issues' => ['UnsafeInstantiation'],
            ],
            'classStringOfAMethodTemplateBoundedByAClassTemplateOfTheReceiver' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T of Animal */
                    interface Shelter {
                        /**
                         * @template C of T
                         * @param class-string<C> $class
                         * @return C
                         */
                        public function adopt(string $class): Animal;
                    }

                    /** @param Shelter<Dog> $shelter */
                    function test(Shelter $shelter): Dog {
                        $adopted = $shelter->adopt(Dog::class);
                        /** @psalm-check-type-exact $adopted = Dog */;

                        return $adopted;
                    }',
            ],
            'classStringOfAMethodTemplateBoundedByAClassTemplateOfAReceiverOfSeveralClassesTakesTheClassGiven' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}
                    final class Cat extends Animal {}

                    /** @template T of Animal */
                    interface Shelter {
                        /**
                         * @template C of T
                         * @param class-string<C> $class
                         * @return C
                         */
                        public function adopt(string $class): Animal;
                    }

                    /** @param Shelter<Dog|Cat> $shelter */
                    function test(Shelter $shelter): Dog {
                        $adopted = $shelter->adopt(Dog::class);
                        /** @psalm-check-type-exact $adopted = Dog */;

                        return $adopted;
                    }',
            ],
            'genericChildRedeclaringAMethodTemplateBoundedByTheClassTemplate' => [
                'code' => '<?php
                    class Animal {}

                    /** @template T of Animal */
                    abstract class Base {
                        /**
                         * @template C of T
                         * @param class-string<C> $c
                         */
                        abstract public function register(string $c): void;

                        /**
                         * @template C of T
                         * @param list<class-string<C>> $cs
                         */
                        abstract public function registerAll(array $cs): void;
                    }

                    /**
                     * @template T of Animal
                     * @extends Base<T>
                     */
                    final class Generic extends Base {
                        /**
                         * @template C of T
                         * @param class-string<C> $c
                         */
                        #[Override]
                        public function register(string $c): void {}

                        /**
                         * @template C of T
                         * @param list<class-string<C>> $cs
                         */
                        #[Override]
                        public function registerAll(array $cs): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'objectOfAClassStringOfATemplateBoundedByAnotherTemplateIsOfThatTemplate' => [
                'code' => '<?php
                    class Animal {}

                    /**
                     * @template U of object
                     * @template C of U
                     * @param class-string<C> $class
                     * @return array{C, U}
                     */
                    function both(string $class): array {
                        throw new RuntimeException();
                    }

                    /**
                     * @template U of Animal
                     * @template C of U
                     * @param class-string<C> $class
                     * @return U
                     */
                    function passedOn(string $class): Animal {
                        [, $u] = both($class);
                        return $u;
                    }

                    /**
                     * @template U of Animal
                     * @template C of U
                     * @param class-string<C> $class
                     * @return U|null
                     */
                    function checkedByInstanceof(object $o, string $class): ?Animal {
                        return $o instanceof $class ? $o : null;
                    }

                    /**
                     * @template U of Animal
                     * @template C of U
                     * @param class-string<C> $class
                     * @return U|null
                     */
                    function checkedByClassName(object $o, string $class): ?Animal {
                        return $o::class === $class ? $o : null;
                    }

                    /**
                     * @template U of Animal
                     * @template C of U
                     * @param class-string-map<T of Animal, T> $map
                     * @param class-string<C> $class
                     * @return U
                     */
                    function fetchedFromAClassStringMap(array $map, string $class): Animal {
                        return $map[$class];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getClassOfAUnionFitsWhatEveryMemberFits' => [
                'code' => '<?php
                    class P {}
                    final class C extends P {}
                    final class D {}

                    /** @param class-string<P> $c */
                    function takesP(string $c): void {}
                    /** @param class-string<P|D> $c */
                    function takesPD(string $c): void {}
                    /** @param class-string $c */
                    function takesAny(string $c): void {}
                    function takesString(string $c): void {}

                    /** @param P|C $x */
                    function ofSubtypes(object $x): void {
                        takesP(get_class($x));
                        takesPD(get_class($x));
                        takesAny(get_class($x));
                        takesString(get_class($x));
                    }

                    /** @param D|P $x */
                    function ofBoth(object $x): void {
                        takesPD(get_class($x));
                        takesAny(get_class($x));
                    }',
            ],
            'getClassNotIdenticalToATemplateClassStringNarrowsAfterTheEarlyReturn' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param class-string<T> $t
                     * @return T
                     */
                    function cast(object $o, string $t): object {
                        if (get_class($o) !== $t) {
                            throw new InvalidArgumentException();
                        }

                        return $o;
                    }',
            ],
            'templateBoundFromGetClassOfAnObjectOfAKnownClass' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param class-string<T> $className
                     * @return T|null
                     */
                    function find(string $className): ?object {
                        return null;
                    }

                    $object = new stdClass();

                    $viaGetClass = find(get_class($object));
                    $viaClassConstant = find($object::class);',
                'assertions' => [
                    '$viaGetClass===' => 'null|stdClass',
                    '$viaClassConstant===' => 'null|stdClass',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateBoundFromGetClassOfAnObjectOfAnUnknownClass' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param class-string<T> $className
                     * @return T|null
                     */
                    function find(string $className): ?object {
                        return null;
                    }

                    function check(object $object): ?object {
                        return find(get_class($object));
                    }',
            ],
            'callStaticMethodOnTemplatedClassName' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param class-string<T> $class
                     */
                    function foo(string $class, array $args) : void {
                        $class::bar($args);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'returnTemplatedClassClassName' => [
                'code' => '<?php
                    class I {
                        /**
                         * @template T as Foo
                         * @param class-string<T> $class
                         * @return T|null
                         */
                        public function loader(string $class) {
                            return $class::load();
                        }
                    }

                    /**
                     * @psalm-consistent-constructor
                     */
                    class Foo {
                        /** @return static */
                        public static function load() {
                            return new static();
                        }
                    }

                    class FooChild extends Foo{}

                    $a = (new I)->loader(FooChild::class);',
                'assertions' => [
                    '$a' => 'FooChild|null',
                ],
            ],
            'upcastIterableToTraversable' => [
                'code' => '<?php
                    /**
                     * @template T as iterable
                     * @param class-string<T> $class
                     */
                    function foo(string $class) : void {
                        $a = new $class();

                        foreach ($a as $b) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'upcastGenericIterableToGenericTraversable' => [
                'code' => '<?php
                    /**
                     * @template T as iterable<int>
                     * @param T::class $class
                     */
                    function foo(string $class) : void {
                        $a = new $class();

                        foreach ($a as $b) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'understandTemplatedCalculationInOtherFunction' => [
                'code' => '<?php
                    /**
                     * @template T as Exception
                     * @param T::class $type
                     * @return T
                     * @psalm-suppress UnsafeInstantiation
                     */
                    function a(string $type): Exception {
                        return new $type;
                    }

                    /**
                     * @template T as InvalidArgumentException
                     * @param T::class $type
                     * @return T
                     */
                    function b(string $type): InvalidArgumentException {
                        return a($type);
                    }',
            ],
            'objectReturn' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     *
                     * @param class-string<T> $foo
                     *
                     * @return T
                     *
                     * @psalm-suppress MixedMethodCall
                     */
                    function Foo(string $foo) : object {
                      return new $foo;
                    }

                    echo Foo(DateTime::class)->format("c");',
            ],
            'templateOfAClassStringIsAnObjectWhateverTheOrderOfTheParams' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $object
                     * @param class-string<T> $_class
                     */
                    function classLast($object, string $_class): object {
                        return clone $object;
                    }

                    /**
                     * @template T
                     * @param class-string< T > $_class
                     * @param T $object
                     */
                    function withSpaces(string $_class, $object): object {
                        return clone $object;
                    }

                    /**
                     * @template T
                     * @param interface-string<T> $_class
                     * @param T $object
                     */
                    function ofAnInterface(string $_class, $object): object {
                        return clone $object;
                    }

                    /**
                     * @template T
                     * @param T $object
                     * @param enum-string<T> $_class
                     */
                    function ofAnEnum($object, string $_class): object {
                        return $object;
                    }',
            ],
            'templateOfANullableClassStringMayBeNoObject' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param class-string<T>|null $_class
                     * @param T $default
                     * @return T
                     */
                    function orDefault(?string $_class, $default) {
                        return $default;
                    }

                    $int = orDefault(null, 5);',
                'assertions' => [
                    '$int===' => '5',
                ],
            ],
            'templatedClassStringParamAsClass' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class C {
                        public function foo() : void{}
                    }

                    class E {
                        /**
                         * @template T as C
                         * @param class-string<T> $c_class
                         *
                         * @return C
                         * @psalm-return T
                         */
                        public static function get(string $c_class) : C {
                            $c = new $c_class;
                            $c->foo();
                            return $c;
                        }
                    }

                    /**
                     * @param class-string<C> $c_class
                     */
                    function bar(string $c_class) : void {
                        $c = E::get($c_class);
                        $c->foo();
                    }

                    /**
                     * @psalm-suppress ArgumentTypeCoercion
                     */
                    function bat(string $c_class) : void {
                        $c = E::get($c_class);
                        $c->foo();
                    }',
            ],
            'templatedClassStringParamAsObject' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class C {
                        public function foo() : void{}
                    }

                    class E {
                        /**
                         * @template T as object
                         * @param class-string<T> $c_class
                         *
                         * @psalm-return T
                         * @psalm-suppress MixedMethodCall
                         */
                        public static function get(string $c_class) {
                            return new $c_class;
                        }
                    }

                    /**
                     * @psalm-suppress ArgumentTypeCoercion
                     */
                    function bat(string $c_class) : void {
                        $c = E::get($c_class);
                        $c->bar = "bax";
                    }',
            ],
            'templatedClassStringParamMoreSpecific' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class C {
                        public function foo() : void{}
                    }

                    class D extends C {
                        public function faa() : void{}
                    }

                    class E {
                        /**
                         * @template T as C
                         * @param class-string<T> $c_class
                         *
                         * @return C
                         * @psalm-return T
                         */
                        public static function get(string $c_class) : C {
                            $c = new $c_class;
                            $c->foo();
                            return $c;
                        }
                    }

                    /**
                     * @param class-string<D> $d_class
                     */
                    function moreSpecific(string $d_class) : void {
                        $d = E::get($d_class);
                        $d->foo();
                        $d->faa();
                    }',
            ],
            'templateFilterArrayWithIntersection' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     * @template S as object
                     * @param array<T> $a
                     * @param interface-string<S> $type
                     * @return array<T&S>
                     */
                    function filter(array $a, string $type): array {
                        $result = [];
                        foreach ($a as $item) {
                            if (is_a($item, $type)) {
                                $result[] = $item;
                            }
                        }
                        return $result;
                    }

                    interface A {}
                    interface B {}

                    /** @var array<A> */
                    $x = [];
                    $y = filter($x, B::class);',
                'assertions' => [
                    '$y' => 'array<array-key, A&B>',
                ],
            ],
            'templateFilterWithIntersection' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     * @template S as object
                     * @param T $item
                     * @param interface-string<S> $type
                     * @return T&S
                     */
                    function filter($item, string $type) {
                        if (is_a($item, $type)) {
                            return $item;
                        };

                        throw new \UnexpectedValueException("bad");
                    }

                    interface A {}
                    interface B {}

                    /** @var A */
                    $x = null;

                    $y = filter($x, B::class);',
                'assertions' => [
                    '$y' => 'A&B',
                ],
            ],
            'interfaceStringOfATemplateTakesAnInterfaceAndKeepsItsKind' => [
                'code' => '<?php
                    interface Payable {}
                    interface Refundable extends Payable {}

                    /**
                     * @template T of Payable
                     * @param interface-string<T> $name
                     * @return T
                     */
                    function make(string $name): object {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T
                     * @param interface-string<T> $name
                     * @return interface-string<T>
                     */
                    function same(string $name): string {
                        return $name;
                    }

                    /** @template T of object */
                    final class Registry {
                        /** @var interface-string<T> */
                        private string $name;

                        /** @param interface-string<T> $name */
                        public function __construct(string $name) {
                            $this->name = $name;
                        }

                        /** @return interface-string<T> */
                        public function name(): string {
                            return $this->name;
                        }
                    }

                    /** @return interface-string */
                    function anyName(): string {
                        return Payable::class;
                    }

                    $object = make(Refundable::class);
                    $name = same(Refundable::class);
                    $any_name = same(anyName());
                    $registered = (new Registry(Refundable::class))->name();',
                'assertions' => [
                    '$object===' => 'Refundable',
                    '$name===' => 'interface-string<Refundable>',
                    '$any_name===' => 'interface-string',
                    '$registered===' => 'interface-string<Refundable>',
                ],
            ],
            'interfaceStringOfAnInheritedTemplateKeepsItsKind' => [
                'code' => '<?php
                    interface Payable {}

                    /**
                     * @template T of object
                     * @property interface-string<T>|null $magic_name
                     */
                    abstract class Repo {
                        /** @var interface-string<T>|null */
                        public $name = null;

                        /** @return mixed */
                        public function __get(string $name) {
                            return null;
                        }
                    }

                    /** @extends Repo<Payable> */
                    final class PayableRepo extends Repo {}

                    /** @extends Repo<object> */
                    final class AnyRepo extends Repo {}

                    $payable_name = (new PayableRepo())->name;
                    $any_name = (new AnyRepo())->name;
                    $magic_name = (new PayableRepo())->magic_name;',
                'assertions' => [
                    '$payable_name===' => 'interface-string<Payable>|null',
                    '$any_name===' => 'interface-string|null',
                    '$magic_name===' => 'interface-string<Payable>|null',
                ],
            ],
            'enumStringOfATemplateTakesAnEnumAndKeepsItsKind' => [
                'code' => '<?php
                    interface HasLabel {}
                    enum Suit implements HasLabel {}

                    /**
                     * @template T of HasLabel
                     * @param enum-string<T> $name
                     * @return T
                     */
                    function make(string $name): object {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T
                     * @param enum-string<T> $name
                     * @return enum-string<T>
                     */
                    function same(string $name): string {
                        return $name;
                    }

                    $object = make(Suit::class);
                    $name = same(Suit::class);',
                'assertions' => [
                    '$object===' => 'Suit',
                    '$name===' => 'enum-string<Suit>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intersectionWithTemplateKeptAfterAMixedClassString' => [
                'code' => '<?php
                    interface Stub {}
                    interface A {}

                    /**
                     * @template T of object
                     * @param class-string<T> $className
                     * @return T&Stub
                     */
                    function createStub(string $className): Stub {
                        throw new RuntimeException();
                    }

                    /** @psalm-suppress MixedArgument */
                    $x = createStub($GLOBALS["className"]);
                    $y = createStub(A::class);',
                'assertions' => [
                    '$x' => 'Stub',
                    '$y' => 'A&Stub',
                ],
            ],
            'unionTOrClassStringTPassedClassString' => [
                'code' => '<?php
                    /**
                     * @psalm-template T of object
                     * @psalm-param T|class-string<T> $someType
                     * @psalm-return T
                     * @psalm-suppress MixedMethodCall
                     */
                    function getObject($someType) {
                        if (is_object($someType)) {
                            return $someType;
                        }

                        return new $someType();
                    }

                    class C {
                        function sayHello() : string {
                            return "hi";
                        }
                    }

                    getObject(C::class)->sayHello();',
            ],
            'unionTOrClassStringTPassedObject' => [
                'code' => '<?php
                    /**
                     * @psalm-template T of object
                     * @psalm-param T|class-string<T> $someType
                     * @psalm-return T
                     * @psalm-suppress MixedMethodCall
                     */
                    function getObject($someType) {
                        if (is_object($someType)) {
                            return $someType;
                        }

                        return new $someType();
                    }

                    class C {
                        function sayHello() : string {
                            return "hi";
                        }
                    }

                    getObject(new C())->sayHello();',
            ],
            'dontModifyByRefTemplatedArray' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /**
                     * @template T of object
                     * @param class-string<T> $className
                     * @param array<T> $map
                     * @param-out array<T> $map
                     * @param int $id
                     * @return T
                     * @psalm-suppress MixedMethodCall
                     */
                    function get(string $className, array &$map, int $id) {
                        if(!array_key_exists($id, $map)) {
                            $map[$id] = new $className();
                        }
                        return $map[$id];
                    }

                    /**
                     * @param array<A> $mapA
                     */
                    function getA(int $id, array $mapA): A {
                        return get(A::class, $mapA, $id);
                    }

                    /**
                     * @param array<B> $mapB
                     */
                    function getB(int $id, array $mapB): B {
                        return get(B::class, $mapB, $id);
                    }',
            ],
            'unionClassStringTWithTReturnsObjectWhenCoerced' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     * @param T|class-string<T> $s
                     * @return T
                     * @psalm-suppress MixedMethodCall
                     */
                    function bar($s) {
                        if (is_object($s)) {
                            return $s;
                        }

                        return new $s();
                    }

                    function foo(string $s) : object {
                        /** @psalm-suppress ArgumentTypeCoercion */
                        return bar($s);
                    }',
            ],
            'classStringOutsideTheBoundTakenByStringInConditionalReturn' => [
                'code' => '<?php
                    interface I {}
                    final class Impl implements I {}

                    interface Container {
                        /**
                         * @template T of I
                         * @param class-string<T>|string $id
                         * @return ($id is class-string<T> ? T : I)
                         */
                        public function get(string $id): mixed;
                    }

                    final class Other {}

                    function container(): Container {
                        throw new RuntimeException();
                    }

                    $outside = container()->get(Other::class);
                    $inside = container()->get(Impl::class);
                    $name = container()->get("foo");',
                'assertions' => [
                    '$outside===' => 'I',
                    '$inside===' => 'Impl',
                    '$name===' => 'I',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringOutsideTheBoundTakenByStringBindsNothing' => [
                'code' => '<?php
                    interface I {}
                    final class Impl implements I {}
                    final class Other {}

                    /**
                     * @template T of I
                     * @param class-string<T>|string $id
                     * @return list<T>
                     */
                    function f(string $id): array {
                        return [];
                    }

                    /** @var class-string $class_string */
                    $class_string = Impl::class;

                    $outside = f(Other::class);
                    $any_class = f($class_string);
                    $either = f(rand(0, 1) ? Impl::class : Other::class);',
                'assertions' => [
                    '$outside===' => 'list<I>',
                    '$any_class===' => 'list<I>',
                    '$either===' => 'list<Impl>',
                ],
            ],
            'classStringInsideAUnionBoundTakenByStringStillBinds' => [
                'code' => '<?php
                    interface A {}
                    interface B {}
                    final class Bc implements B {}

                    /**
                     * @template T of A|B
                     * @param class-string<T>|string $id
                     * @return list<T>
                     */
                    function f(string $id): array {
                        return [];
                    }

                    $inside = f(Bc::class);',
                'assertions' => [
                    '$inside===' => 'list<Bc>',
                ],
            ],
            'classStringOfABoundWithANestedTemplateTakenByStringStillBinds' => [
                'code' => '<?php
                    final class Payload {}

                    /** @template X of object */
                    final class Box {}

                    /**
                     * @template U of object
                     * @template T of Box<U>
                     * @param class-string<T>|string $id
                     * @return list{list<T>, list<U>}
                     */
                    function f(string $id): array {
                        return [[], []];
                    }

                    /** @var class-string<Box<Payload>> $class_string */
                    $class_string = Box::class;

                    $inside = f($class_string);',
                'assertions' => [
                    '$inside===' => 'list{list<Box<Payload>>, list<Payload>}',
                ],
            ],
            'classStringOutsideABoundWithANestedTemplateTakenByStringBindsNothing' => [
                'code' => '<?php
                    final class Other {}

                    /** @template X of object */
                    final class Box {}

                    /**
                     * @template U of object
                     * @template T of Box<U>
                     * @param class-string<T>|string $id
                     * @return list<T>
                     */
                    function f(string $id): array {
                        return [];
                    }

                    $outside = f(Other::class);',
                'assertions' => [
                    '$outside===' => 'list<Box<U:fn-f as object>>',
                ],
            ],
            'classStringOutsideANullableBoundTakenByStringBindsNothing' => [
                'code' => '<?php
                    interface I {}
                    final class Other {}

                    /**
                     * @template T of I|null
                     * @param class-string<T>|string $id
                     * @return list<T>
                     */
                    function f(string $id): array {
                        return [];
                    }

                    $outside = f(Other::class);',
                'assertions' => [
                    '$outside===' => 'list<I>',
                ],
            ],
            'classStringOutsideTheBoundOfANonFinalClassTakenByStringBindsNothing' => [
                'code' => '<?php
                    interface I {}
                    class Base {}

                    /**
                     * @template T of I
                     * @param class-string<T>|string $id
                     * @return list<T>
                     */
                    function f(string $id): array {
                        return [];
                    }

                    /** @var class-string<Base> $class_string */
                    $class_string = Base::class;

                    $outside = f($class_string);',
                'assertions' => [
                    '$outside===' => 'list<I>',
                ],
            ],
            'classStringOutsideTheBoundTakenByStringInAnArrayBindsNothing' => [
                'code' => '<?php
                    interface I {}
                    final class Other {}

                    /**
                     * @template T of I
                     * @param array<class-string<T>|string> $ids
                     * @return list<T>
                     */
                    function f(array $ids): array {
                        return [];
                    }

                    $outside = f([Other::class]);',
                'assertions' => [
                    '$outside===' => 'list<I>',
                ],
            ],
            'classStringOutsideTheBoundTakenByStringLeavesTheOtherArgumentsBinding' => [
                'code' => '<?php
                    interface I {}
                    final class Impl implements I {}
                    final class Other {}

                    /**
                     * @template T of I
                     * @param T $object
                     * @param class-string<T>|string $id
                     * @return list<T>
                     */
                    function f(I $object, string $id): array {
                        return [];
                    }

                    $outside = f(new Impl(), Other::class);',
                'assertions' => [
                    '$outside===' => 'list<Impl>',
                ],
            ],
            'classStringOutsideTheBoundTakenByAnotherClassStringTemplate' => [
                'code' => '<?php
                    interface I {}
                    interface J {}
                    final class OtherJ implements J {}

                    /**
                     * @template T of I
                     * @template U of J
                     * @param class-string<T>|class-string<U> $id
                     * @return list{list<T>, list<U>}
                     */
                    function f(string $id): array {
                        return [[], []];
                    }

                    $outside = f(OtherJ::class);',
                'assertions' => [
                    '$outside===' => 'list{list<I>, list<OtherJ>}',
                ],
            ],
            'classLiteralOutsideTheKindTakenByAnotherClassString' => [
                'code' => '<?php
                    interface Payable {}
                    interface Refundable extends Payable {}
                    final class Invoice implements Payable {}

                    /**
                     * @template T of Payable
                     * @param interface-string<T>|class-string<Invoice> $id
                     * @return list<T>
                     */
                    function bounded(string $id): array {
                        return [];
                    }

                    /**
                     * @template T of object
                     * @param interface-string<T>|class-string<Invoice> $id
                     * @return list<T>
                     */
                    function ofObject(string $id): array {
                        return [];
                    }

                    /**
                     * @template T
                     * @param interface-string<T>|class-string<Invoice> $id
                     * @return list<T>
                     */
                    function unbounded(string $id): array {
                        return [];
                    }

                    $class = bounded(Invoice::class);
                    $interface = bounded(Refundable::class);
                    $object = ofObject(Invoice::class);
                    $either = unbounded(rand(0, 1) ? Invoice::class : Refundable::class);',
                'assertions' => [
                    '$class===' => 'list<Payable>',
                    '$interface===' => 'list<Refundable>',
                    '$object===' => 'list<object>',
                    '$either===' => 'list<Refundable>',
                ],
            ],
            'classStringOutsideTheBoundTakenByAnotherBareTemplate' => [
                'code' => '<?php
                    interface I {}
                    final class Other {}

                    /**
                     * @template T of I
                     * @template U
                     * @param class-string<T>|U $id
                     * @return list<T>
                     */
                    function f($id): array {
                        return [];
                    }

                    $outside = f(Other::class);',
                'assertions' => [
                    '$outside===' => 'list<I>',
                ],
            ],
            'classStringOutsideTheBoundTakenByStringBindsNoClassTemplate' => [
                'code' => '<?php
                    interface I {}
                    final class Impl implements I {}
                    final class Other {}

                    /**
                     * @template T of I
                     * @psalm-immutable
                     */
                    final class Box {
                        /** @param class-string<T>|string $id */
                        public function __construct(string $id) {}
                    }

                    $outside = new Box(Other::class);
                    $inside = new Box(Impl::class);',
                'assertions' => [
                    '$outside' => 'Box<I>',
                    '$inside===' => 'Box<Impl>',
                ],
            ],

            'allowTemplatedIntersectionFirst' => [
                'code' => '<?php
                    class MockObject
                    {
                        public function checkExpectations() : void
                        {
                        }
                    }

                    /**
                     * @psalm-template RequestedType
                     * @psalm-param class-string<RequestedType> $className
                     * @psalm-return RequestedType&MockObject
                     * @psalm-suppress MixedReturnStatement
                     */
                    function mockHelper(string $className)
                    {
                        eval(\'"there be dragons"\');

                        return $instance;
                    }

                    class A {
                        public function foo() : void {}
                    }

                    /**
                     * @psalm-template UnknownType
                     * @psalm-param class-string<UnknownType> $className
                     */
                    function useMockTemplated(string $className) : void
                    {
                        mockHelper($className)->checkExpectations();
                    }

                    mockHelper(A::class)->foo();',
            ],
            'allowTemplatedIntersectionFirstTemplatedMock' => [
                'code' => '<?php
                    class MockObject
                    {
                        public function checkExpectations() : void
                        {
                        }
                    }

                    /**
                     * @psalm-template RequestedType
                     * @psalm-param class-string<RequestedType> $className
                     * @psalm-return RequestedType&MockObject
                     * @psalm-suppress MixedReturnStatement
                     */
                    function mockHelper(string $className)
                    {
                        eval(\'"there be dragons"\');

                        return $instance;
                    }

                    class A {
                        public function foo() : void {}
                    }

                    /**
                     * @psalm-template UnknownType
                     * @psalm-param class-string<UnknownType> $className
                     */
                    function useMockTemplated(string $className) : void
                    {
                        mockHelper($className)->checkExpectations();
                    }

                    mockHelper(A::class)->foo();',
            ],
            'allowTemplatedIntersectionSecond' => [
                'code' => '<?php
                    class MockObject
                    {
                        public function checkExpectations() : void
                        {
                        }
                    }

                    /**
                     * @psalm-template RequestedType
                     * @psalm-param class-string<RequestedType> $className
                     * @psalm-return MockObject&RequestedType
                     * @psalm-suppress MixedReturnStatement
                     */
                    function mockHelper(string $className)
                    {
                        eval(\'"there be dragons"\');

                        return $instance;
                    }

                    class A {
                        public function foo() : void {}
                    }

                    /**
                     * @psalm-param class-string $className
                     */
                    function useMock(string $className) : void {
                        mockHelper($className)->checkExpectations();
                    }

                    /**
                     * @psalm-template UnknownType
                     * @psalm-param class-string<UnknownType> $className
                     */
                    function useMockTemplated(string $className) : void
                    {
                        mockHelper($className)->checkExpectations();
                    }

                    mockHelper(A::class)->foo();',
            ],
            'returnClassString' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T::class $s
                     * @return T::class
                     */
                    function foo(string $s) : string {
                        return $s;
                    }

                    /**
                     * @param  A::class $s
                     */
                    function bar(string $s) : void {
                    }

                    class A {}

                    bar(foo(A::class));',
            ],
            'returnClassStringFromUnionTemplate' => [
                'code' => '<?php
                    /**
                     * @template T as array|object
                     * @param T::class $s
                     * @return T::class
                     */
                    function foo(string $s) : string {
                        return $s;
                    }

                    /**
                     * @param  A::class $s
                     */
                    function bar(string $s) : void {
                    }

                    class A {}

                    bar(foo(A::class));',
            ],
            'templateAsUnionClassStringPassingValidClass' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {}

                    /**
                     * @psalm-consistent-constructor
                     */
                    class B {}

                    /**
                     * @template T1 as A
                     * @template T2 as B
                     * @param class-string<T1>|class-string<T2> $type
                     * @return T1|T2
                     */
                    function f(string $type) {
                        return new $type();
                    }

                    f(A::class);
                    f(B::class);',
            ],
            'compareToExactClassString' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     */
                    class Type
                    {
                        /** @var class-string<T> */
                        private $typeName;

                        /**
                         * @param class-string<T> $typeName
                         */
                        public function __construct(string $typeName) {
                            $this->typeName = $typeName;
                        }

                        /**
                         * @param mixed $value
                         * @return T
                         */
                        public function cast($value) {
                            if (is_object($value) && get_class($value) === $this->typeName) {
                                return $value;
                            }
                            throw new RuntimeException();
                        }
                    }',
            ],
            'compareGetClassTypeString' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param class-string<T> $typeName
                     * @param mixed $value
                     * @return T
                     */
                    function cast($value, string $typeName) {
                        if (is_object($value) && get_class($value) === $typeName) {
                            return $value;
                        }

                        throw new RuntimeException();
                    }',
            ],
            'instanceofTemplatedClassStringOnMixed' => [
                'code' => '<?php
                    interface Foo {}

                    /**
                     * @template T as Foo
                     * @param class-string<T> $fooClass
                     * @param mixed $foo
                     * @return T
                     */
                    function get($fooClass, $foo) {
                        if ($foo instanceof $fooClass) {
                            return $foo;
                        }

                        throw new \Exception();
                    }',
            ],
            'instanceofTemplatedClassStringOnObjectType' => [
                'code' => '<?php
                    interface Foo {}

                    /**
                     * @template T as Foo
                     * @param class-string<T> $fooClass
                     * @return T
                     */
                    function get($fooClass, Foo $foo) {
                        if ($foo instanceof $fooClass) {
                            return $foo;
                        }

                        throw new \Exception();
                    }',
            ],
            'templateFromDifferentClassStrings' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {}

                    class B extends A {}
                    class C extends A {}

                    /**
                     * @template T of A
                     * @param class-string<T> $a1
                     * @param class-string<T> $a2
                     * @return T
                     */
                    function test(string $a1, string $a2) {
                        if (rand(0, 1)) return new $a1();

                        return new $a2();
                    }

                    $b_or_c = test(B::class, C::class);',
                'assertions' => [
                    '$b_or_c' => 'B|C',
                ],
            ],
            'allowComparisonWithoutCrash' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     *
                     * @param T::class $e
                     * @param T::class $expected
                     */
                    function bar(string $e, string $expected) : void {
                        if ($e !== $expected) {}
                    }',
            ],
            'refineByArrayFilterIntersection' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array<Bar> $bars
                     * @psalm-param class-string<T> $class
                     * @return array<T&Bar>
                     */
                    function getBarsThatAreInstancesOf(array $bars, string $class): array
                    {
                        return \array_filter(
                            $bars,
                            function (Bar $bar) use ($class): bool {
                                return $bar instanceof $class;
                            }
                        );
                    }

                    interface Bar {}',
            ],
            'classStringSatisfiesTemplateWithConstraint' => [
                'code' => '<?php
                    /** @template T of string */
                    class Foo {}

                    /** @param class-string<Foo> $_fooClass */
                    function bar(string $_fooClass): void {}

                    bar(Foo::class);
                ',
            ],
            'classStringWithGenericChildSatisfiesGenericParentWithDifferentConstraint' => [
                'code' => '<?php
                    /** @template T of string */
                    class Foo {}
                    /**
                    * @template T of non-empty-string
                    * @extends Foo<T>
                    */
                    class Bar extends Foo {}

                    /** @param class-string<Foo> $_fooClass */
                    function bar(string $_fooClass): void {}

                    bar(Bar::class);
                ',
            ],
            'classStringsOfTwoTemplatesCanBeIdentical' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @template T of Foo
                     * @template U of Foo
                     * @param class-string<T> $t
                     * @param class-string<U> $u
                     */
                    function f(string $t, string $u): bool {
                        return $t === $u || $t == $u;
                    }',
            ],
            'identicalClassStringsOfTwoTemplatesAreOfBoth' => [
                'code' => '<?php
                    class Foo {
                        public static function make(): void {}
                    }

                    /**
                     * @template T of Foo
                     * @template U of Foo
                     */
                    final class Pair {
                        /**
                         * @param class-string<T> $t
                         * @param class-string<U> $u
                         * @param list<class-string<U>> $list
                         */
                        public function __construct(public string $t, public string $u, public array $list) {}

                        /** @return class-string<T> */
                        public function identical(): string {
                            $t = $this->t;
                            $u = $this->u;
                            if ($t === $u) {
                                $t::make();
                                return rand(0, 1) ? $t : $u;
                            }
                            throw new Exception();
                        }

                        /** @return class-string<U> */
                        public function equal(): string {
                            $t = $this->t;
                            $u = $this->u;
                            if ($t == $u) {
                                return rand(0, 1) ? $t : $u;
                            }
                            throw new Exception();
                        }

                        /** @return class-string<T> */
                        public function inArray(): string {
                            $t = $this->t;
                            if (in_array($t, $this->list, true)) {
                                return $t;
                            }
                            throw new Exception();
                        }

                        /** @return class-string<T> */
                        public function inSwitch(): string {
                            $t = $this->t;
                            switch ($t) {
                                case $this->u:
                                    return $t;
                            }
                            throw new Exception();
                        }

                        /** @return class-string<T> */
                        public function isA(): string {
                            $t = $this->t;
                            if (is_a($t, $this->u, true)) {
                                return $t;
                            }
                            throw new Exception();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'identicalClassStringsOfTemplatesOfDifferentBoundsKeepTheMembersOfBoth' => [
                'code' => '<?php
                    class Foo {
                        public static function make(): void {}
                    }
                    interface Bar {}

                    /**
                     * @template T of Foo
                     * @template W of T
                     * @template U of Bar
                     * @param class-string<T> $t
                     * @param class-string<W> $w
                     * @param class-string<U> $u
                     * @return class-string<Bar>
                     */
                    function f(string $t, string $w, string $u): string {
                        if ($t === $u) {
                            $t::make();
                            return $t;
                        }
                        if ($w === $u) {
                            $w::make();
                            return $w;
                        }
                        throw new Exception();
                    }',
            ],
            'classStringOfATemplateBoundedByAnotherIsItsClassString' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @template T of Foo
                     * @template U of T
                     * @param class-string<T> $t
                     * @param class-string<U> $u
                     * @return class-string<T>
                     */
                    function f(string $t, string $u): string {
                        return $u;
                    }',
            ],
            'classStringNestedTemplate' => [
                'code' => '<?php

                /**
                 * @template T as MyMapper
                 */
                abstract class MyObject {}
                /**
                 * @template T as MyObject
                 */
                abstract class MyMapper {}

                /**
                 * @extends MyObject<AMapper>
                 */
                final class AObject extends MyObject {}
                /**
                 * @extends MyMapper<AObject>
                 */
                final class AMapper extends MyMapper {}


                /**
                 * @extends MyObject<BMapper>
                 */
                final class BObject extends MyObject {}
                /**
                 * @extends MyMapper<BObject>
                 */
                final class BMapper extends MyMapper {}


                /**
                 * Get source, asserting class type
                 *
                 * @template T as MyObject
                 *
                 * @param class-string<T> $class
                 * @param AObject|BObject $source
                 *
                 * @return T
                 */
                function getSourceAssertType(string $class, MyObject $source): MyObject {
                    if (!$source instanceof $class) {
                        throw new RuntimeException("Invalid class!");
                    }
                    return $source;
                }',
            ],
            'compareClassStringOfUnionBoundedTemplateWithSecondBoundLiteral' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function literal(string $c): int {
                        if ($c === B::class) {
                            return 1;
                        }
                        return 0;
                    }',
            ],
            'compareClassStringOfUnionBoundedTemplateWithSecondBoundVariable' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     * @param class-string<B> $d
                     */
                    function variable(string $c, string $d): int {
                        if ($c === $d) {
                            return 2;
                        }
                        if ($d === $c) {
                            return 3;
                        }
                        return 0;
                    }',
            ],
            'compareClassStringOfUnionBoundedTemplateWithOverlappingTemplate' => [
                'code' => '<?php
                    final class A {}
                    final class B {}
                    final class C {}

                    /**
                     * @template T of A|B
                     * @template U of B|C
                     * @param class-string<T> $c
                     * @param class-string<U> $d
                     */
                    function overlapping(string $c, string $d): int {
                        if ($c === $d) {
                            return 1;
                        }
                        return 0;
                    }',
            ],
            'passClassStringOfUnionBoundedTemplateToUnionClassString' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @param class-string<A|B> $x */
                    function takesAB(string $x): void {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function forward(string $c): void {
                        takesAB($c);
                    }',
            ],
            'unionBoundedTemplateClassStringPropertyAndMethodForwarding' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /** @template T of A|B */
                    final class Repo {
                        /** @var class-string<T> */
                        private string $c;
                        /** @param class-string<T> $c */
                        public function __construct(string $c) {
                            $this->c = $c;
                        }
                        /** @param class-string<T> $c */
                        public function other(string $c): void {
                            $this->last($c);
                        }
                        /** @param class-string<T> $c */
                        private function last(string $c): void {
                            echo $c . $this->c;
                        }
                    }',
            ],
            'unionBoundedTemplateClassStringInterfaceImplementation' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    interface P {
                        /**
                         * @template T of A|B
                         * @param class-string<T> $c
                         */
                        public function get(string $c): void;
                    }
                    final class Q implements P {
                        /**
                         * @template T of A|B
                         * @param class-string<T> $c
                         */
                        #[Override]
                        public function get(string $c): void {
                            echo $c;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'unionBoundedTemplateClassStringInstantiation' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class A {}
                    /** @psalm-consistent-constructor */
                    class B {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     * @return T
                     */
                    function create(string $c): object {
                        return new $c();
                    }',
            ],
            'unionBoundedTemplateClassStringStaticPropertyFetch' => [
                'code' => '<?php
                    class A { public static int $count = 0; }
                    class B { public static int $count = 0; }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function staticProperty(string $c): int {
                        return $c::$count;
                    }',
            ],
            'classStringBoundTemplateStaticPropertyFetch' => [
                'code' => '<?php
                    final class A {
                        public static int $property = 1;
                        public static function run(): void {}
                    }

                    /**
                     * @template T of class-string<A>
                     * @param T $k
                     */
                    function templated(string $k): int {
                        $k::run();
                        return $k::$property;
                    }',
            ],
            'keyOfBoundTemplateClassStringStaticPropertyFetch' => [
                'code' => '<?php
                    final class A {
                        public static int $property = 1;
                    }

                    /**
                     * @template T of array<class-string<A>, int>
                     * @param key-of<T> $k
                     */
                    function templated(string $k): int {
                        return $k::$property;
                    }',
            ],
            'unionBoundedTemplateClassStringIsANarrowing' => [
                'code' => '<?php
                    interface I {}
                    class A {}
                    class B {}

                    /** @param class-string<A|B> $x */
                    function takesAB(string $x): void { echo $x; }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function isa(string $c): void {
                        if (is_a($c, I::class, true)) {
                            takesAB($c);
                        }
                    }',
            ],
            'unionBoundedTemplateClassStringEqualTemplatesForwarding' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /** @param class-string<A|B> $x */
                    function takesAB(string $x): void { echo $x; }

                    /**
                     * @template T of A|B
                     * @template U of A|B
                     * @param class-string<T> $c
                     * @param class-string<U> $d
                     */
                    function same(string $c, string $d): void {
                        if ($c === $d) {
                            takesAB($c);
                        }
                    }',
            ],
            'unionBoundedTemplateClassStringStaticBoundExpansion' => [
                'code' => '<?php
                    class B {}

                    class S {
                        /**
                         * @template T of static|B
                         * @param class-string<T> $c
                         */
                        public function test(string $c): void {
                            $this->takesSB($c);
                        }

                        /** @param class-string<S|B> $x */
                        public function takesSB(string $x): void { echo $x; }
                    }',
            ],
            'unionBoundedTemplateClassStringArrayCallable' => [
                'code' => '<?php
                    class A {
                        public static function make(): int { return 1; }
                        public static function twice(int $i): int { return $i * 2; }
                    }
                    class B {
                        public static function make(): int { return 2; }
                        public static function twice(int $i): int { return $i * 2; }
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     * @return list<int>
                     */
                    function mapped(string $c): array {
                        return array_map([$c, \'twice\'], [1, 2]);
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function called(string $c): int {
                        return call_user_func([$c, \'make\']);
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function invoked(string $c): int {
                        return [$c, \'make\']();
                    }',
            ],
            'unionBoundedTemplateClassStringNestedTemplateStaticCall' => [
                'code' => '<?php
                    class A {
                        public static function make(): int { return 1; }
                    }
                    class B {
                        public static function make(): int { return 2; }
                    }

                    /**
                     * @template V of A
                     * @template T of V|B
                     * @param class-string<T> $c
                     */
                    function nested(string $c): int {
                        return $c::make();
                    }',
            ],
            'unionBoundedTemplateClassStringNarrowedArrayCallable' => [
                'code' => '<?php
                    interface I {}
                    class A {
                        public static function make(): int { return 1; }
                    }
                    class B {
                        public static function make(): int { return 2; }
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function narrowed(string $c): int {
                        return is_a($c, I::class, true) ? call_user_func([$c, \'make\']) : 0;
                    }',
            ],
            'unionBoundedTemplateClassStringArrayCallableOptionalParam' => [
                'code' => '<?php
                    class A {
                        public static function add(int $i): int { return $i; }
                    }
                    class B {
                        public static function add(int $i, int $j = 0): int { return $i + $j; }
                    }

                    /** @param callable(int): int $f */
                    function takesCallable(callable $f): int {
                        return $f(1);
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function optional(string $c): int {
                        return takesCallable([$c, \'add\']);
                    }',
            ],
            'unionBoundedTemplateClassStringArrayCallableVariadicParam' => [
                'code' => '<?php
                    final class A {
                        public static function rest(int $i): int { return $i; }
                        public static function restFirst(int ...$i): int { return count($i); }
                    }
                    final class B {
                        public static function rest(int ...$i): int { return count($i); }
                        public static function restFirst(int $i): int { return $i; }
                    }

                    /** @param callable(int): int $f */
                    function takesCallable(callable $f): int {
                        return $f(1);
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function variadic(string $c): int {
                        return takesCallable([$c, \'rest\']) + takesCallable([$c, \'restFirst\']);
                    }',
            ],
            'unionBoundedTemplateClassStringArrayCallableOverlappingParamTypes' => [
                'code' => '<?php
                    final class A {
                        public static function overlap(int|string $i): int { return (int) $i; }
                    }
                    final class B {
                        public static function overlap(int|float $i): int { return (int) $i; }
                    }

                    /** @param callable(int): int $f */
                    function takesCallable(callable $f): int {
                        return $f(1);
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function overlapping(string $c): int {
                        return takesCallable([$c, \'overlap\']);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unionBoundedTemplateClassStringArrayCallableIntAndFloatParam' => [
                'code' => '<?php
                    final class A {
                        public static function number(int $i): int { return $i; }
                        public static function numberFirst(float $i): int { return (int) $i; }
                    }
                    final class B {
                        public static function number(float $i): int { return (int) $i; }
                        public static function numberFirst(int $i): int { return $i; }
                    }

                    /** @param callable(int): int $f */
                    function takesCallable(callable $f): int {
                        return $f(1);
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function number(string $c): int {
                        return takesCallable([$c, \'number\']) + takesCallable([$c, \'numberFirst\']);
                    }',
            ],
            'unionBoundedTemplateClassStringArrayCallableIncompatibleOptionalParams' => [
                'code' => '<?php
                    final class A {
                        public static function extra(int $i, string $s = \'\'): int { return $i + strlen($s); }
                        public static function extraVariadic(int $i, string $s = \'\'): int { return $i + strlen($s); }
                    }
                    final class B {
                        public static function extra(int $i, int $j = 0): int { return $i + $j; }
                        public static function extraVariadic(int ...$i): int { return count($i); }
                    }

                    /** @param callable(int): int $f */
                    function takesCallable(callable $f): int {
                        return $f(1);
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function extra(string $c): int {
                        return takesCallable([$c, \'extra\']) + takesCallable([$c, \'extraVariadic\']);
                    }',
            ],
            'unionBoundedTemplateClassStringMethodExists' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class A {}
                    /** @psalm-consistent-constructor */
                    class B {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     * @return mixed
                     */
                    function withMethodExists(string $c) {
                        if (method_exists($c, \'extra\')) {
                            return $c::extra();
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
            'getClassOfAUnionOfTheFirstClassIsPossiblyInvalid' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @param class-string<A> $c */
                    function takesA(string $c): void {}

                    /** @param A|B $x */
                    function f(object $x): void {
                        takesA(get_class($x));
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'getClassOfAUnionOfTheLastClassIsPossiblyInvalid' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @param class-string<B> $c */
                    function takesB(string $c): void {}

                    /** @param A|B $x */
                    function f(object $x): void {
                        takesB(get_class($x));
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'getClassOfAUnionInTheOppositeOrderIsPossiblyInvalid' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @param class-string<A> $c */
                    function takesA(string $c): void {}

                    /** @param B|A $x */
                    function f(object $x): void {
                        takesA(get_class($x));
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'copyScopedClassInFunction' => [
                'code' => '<?php
                    /**
                     * @template Throwable as DOMNode
                     *
                     * @param class-string<Throwable> $foo
                     */
                    function Foo(string $foo) : string {
                        return $foo;
                    }',
                'error_message' => 'ReservedWord',
            ],
            'copyScopedClassInNamespacedFunction' => [
                'code' => '<?php
                    namespace Foo;

                    class Bar {}

                    /**
                     * @template Bar as DOMNode
                     *
                     * @param class-string<Bar> $foo
                     */
                    function Foo(string $foo) : string {
                        return $foo;
                    }',
                'error_message' => 'ReservedWord',
            ],
            'constrainTemplateTypeWhenClassStringUsed' => [
                'code' => '<?php
                    class GenericObjectFactory {
                       /**
                        * @psalm-template T
                        * @psalm-param class-string<T> $type
                        * @psalm-return T
                        */
                        public function getObject(string $type)
                        {
                            return 3;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'forbidLossOfInformationWhenCoercing' => [
                'code' => '<?php
                    /**
                     * @template T as iterable<int>
                     * @param T::class $class
                     */
                    function foo(string $class) : void {}

                    function bar(Traversable $t) : void {
                        foo(get_class($t));
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'templateAsUnionClassStringPassingInvalidClass' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {}

                    /**
                     * @psalm-consistent-constructor
                     */
                    class B {}

                    class C {}

                    /**
                     * @template T1 as A
                     * @template T2 as B
                     * @param class-string<T1>|class-string<T2> $type
                     * @return T1|T2
                     */
                    function f(string $type) {
                        return new $type();
                    }

                    f(C::class);',
                'error_message' => 'InvalidArgument',
            ],
            'stringBoundTemplateStaticPropertyFetch' => [
                'code' => '<?php
                    final class A {
                        public static int $property = 1;
                    }

                    /**
                     * @template T of string
                     * @param T $k
                     */
                    function templated(string $k): void {
                        echo $k::$property;
                    }',
                'error_message' => 'InvalidStringClass',
            ],
            'classLiteralForInterfaceStringOfATemplate' => [
                'code' => '<?php
                    interface Payable {}
                    final class Invoice implements Payable {}

                    /**
                     * @template T of Payable
                     * @param interface-string<T> $name
                     * @return T
                     */
                    function make(string $name): object {
                        throw new RuntimeException();
                    }

                    make(Invoice::class);',
                'error_message' => 'Argument 1 of make expects interface-string<Payable>, but Invoice::class provided',
            ],
            'classLiteralForInterfaceStringOfAnUnboundedTemplate' => [
                'code' => '<?php
                    final class Invoice {}

                    /**
                     * @template T
                     * @param interface-string<T> $name
                     * @return T
                     */
                    function make(string $name): object {
                        throw new RuntimeException();
                    }

                    make(Invoice::class);',
                'error_message' => 'Argument 1 of make expects interface-string, but Invoice::class provided',
            ],
            'classLiteralForInterfaceStringOfAClassTemplate' => [
                'code' => '<?php
                    interface Payable {}
                    final class Invoice implements Payable {}

                    /** @template T of Payable */
                    final class Registry {
                        /** @param interface-string<T> $name */
                        public function __construct(string $name) {}
                    }

                    new Registry(Invoice::class);',
                'error_message' => 'Argument 1 of Registry::__construct expects interface-string<Payable>, but Invoice::class provided',
            ],
            'classLiteralForInterfaceStringOfAnInheritedMethod' => [
                'code' => '<?php
                    interface Payable {}
                    final class Invoice implements Payable {}

                    /** @template T of object */
                    abstract class Repo {
                        /** @param interface-string<T> $name */
                        public function take(string $name): void {}
                    }

                    /** @extends Repo<Payable> */
                    final class PayableRepo extends Repo {}

                    (new PayableRepo())->take(Invoice::class);',
                'error_message' => 'Argument 1 of PayableRepo::take expects interface-string<Payable>, but Invoice::class provided',
            ],
            'classLiteralForAnInheritedInterfaceStringPropertyOfObject' => [
                'code' => '<?php
                    final class Invoice {}

                    /** @template T of object */
                    abstract class Repo {
                        /** @var interface-string<T>|null */
                        public $name = null;
                    }

                    /** @extends Repo<object> */
                    final class AnyRepo extends Repo {}

                    (new AnyRepo())->name = Invoice::class;',
                'error_message' => 'AnyRepo::$name with declared type \'interface-string|null\' cannot be assigned type \'Invoice::class',
            ],
            'classLiteralForAnInheritedInterfaceStringPropertyOfATemplate' => [
                'code' => '<?php
                    interface Payable {}
                    final class Invoice implements Payable {}

                    /** @template T of object */
                    abstract class Repo {
                        /** @var interface-string<T>|null */
                        public $name = null;
                    }

                    /**
                     * @template U of Payable
                     * @extends Repo<U>
                     */
                    final class PayableRepo extends Repo {}

                    /** @param PayableRepo<Payable> $repo */
                    function name(PayableRepo $repo): void {
                        $repo->name = Invoice::class;
                    }',
                'error_message' => 'name with declared type \'interface-string<Payable>|null\' cannot be assigned type \'Invoice::class',
            ],
            'classLiteralForInterfaceStringOfAnOverridingMethod' => [
                'code' => '<?php
                    interface Payable {}
                    final class Invoice implements Payable {}

                    interface Factory {
                        /**
                         * @template T of Payable
                         * @param interface-string<T> $name
                         * @return T
                         */
                        public function make(string $name): object;
                    }

                    final class InvoiceFactory implements Factory {
                        public function make(string $name): object {
                            throw new RuntimeException();
                        }
                    }

                    (new InvoiceFactory())->make(Invoice::class);',
                'error_message' => 'Argument 1 of InvoiceFactory::make expects interface-string<Invoice>, but Invoice::class provided',
            ],
            'classLiteralForInterfaceStringOfAnOverridingMethodWithItsOwnTemplate' => [
                'code' => '<?php
                    interface Payable {}
                    final class Invoice implements Payable {}

                    interface Factory {
                        /**
                         * @template T of Payable
                         * @param interface-string<T> $name
                         * @return T
                         */
                        public function make(string $name): object;
                    }

                    final class InvoiceFactory implements Factory {
                        /**
                         * @template T of Payable
                         * @return T
                         */
                        public function make(string $name): object {
                            throw new RuntimeException();
                        }
                    }

                    (new InvoiceFactory())->make(Invoice::class);',
                'error_message' => 'Argument 1 of InvoiceFactory::make expects interface-string<Invoice>, but Invoice::class provided',
            ],
            'classStringOfACallersTemplateForInterfaceStringOfATemplate' => [
                'code' => '<?php
                    interface Payable {}

                    final class Maker {
                        /**
                         * @template T
                         * @param interface-string<T> $name
                         * @return T
                         */
                        public function make(string $name): object {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template U of Payable
                     * @param class-string<U>|int $name
                     */
                    function makeIt($name): void {
                        (new Maker())->make($name);
                    }',
                'error_message' => 'Argument 1 of Maker::make expects interface-string<U:fn-makeit as Payable>, but',
            ],
            'nonClassStringForInterfaceStringOfATemplate' => [
                'code' => '<?php
                    final class Maker {
                        /**
                         * @template T
                         * @param interface-string<T> $name
                         * @return T
                         */
                        public function make(string $name): object {
                            throw new RuntimeException();
                        }
                    }

                    /** @param interface-string|int $name */
                    function makeIt($name): void {
                        (new Maker())->make($name);
                    }',
                'error_message' => 'Argument 1 of Maker::make expects interface-string, but int|interface-string provided',
            ],
            'stringForInterfaceStringOfATemplateOfAUnion' => [
                'code' => '<?php
                    interface Payable {}

                    /**
                     * @template T of Payable|Countable
                     * @param interface-string<T> $name
                     */
                    function take(string $name): void {}

                    function takeString(string $name): void {
                        take($name);
                    }',
                'error_message' => 'Argument 1 of take expects interface-string<Countable>|interface-string<Payable>, but parent type string provided',
            ],
            'classLiteralForInterfaceStringOfAnIterableTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of iterable
                     * @param interface-string<T> $name
                     */
                    function take(string $name): void {}

                    /** @implements IteratorAggregate<int, int> */
                    final class Numbers implements IteratorAggregate {
                        public function getIterator(): Iterator {
                            return new ArrayIterator([]);
                        }
                    }

                    take(Numbers::class);',
                'error_message' => 'Argument 1 of take expects interface-string<Traversable<mixed, mixed>>, but Numbers::class provided',
            ],
            'classLiteralForInterfaceStringOfATemplateBoundedByATemplate' => [
                'code' => '<?php
                    interface Payable {}
                    final class Invoice implements Payable {}

                    /**
                     * @template U of Payable
                     * @template T of U
                     * @param interface-string<T> $name
                     */
                    function take(string $name): void {}

                    take(Invoice::class);',
                'error_message' => 'Argument 1 of take expects interface-string<Payable>, but Invoice::class provided',
            ],
            'classLiteralForInterfaceStringOfATemplateBoundedByItself' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Money> */
                    final class Money implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param interface-string<T> $name
                     */
                    function take(string $name): void {}

                    take(Money::class);',
                'error_message' => 'Argument 1 of take expects interface-string<Comparable<Money>>, but Money::class provided',
            ],
            'interfaceStringOfATemplateStaysApartFromItsClassString' => [
                'code' => '<?php
                    interface Payable {}
                    final class Invoice implements Payable {}

                    /**
                     * @template T of Payable
                     * @param interface-string<T> $interface
                     * @param class-string<T> $class
                     * @return class-string<Invoice>
                     */
                    function either(string $interface, string $class): string {
                        return rand(0, 1) ? $interface : $class;
                    }',
                'error_message' => 'The type \'(class-string<T:fn-either as Payable>)|(interface-string<T:fn-either as Payable>)\' is more general',
            ],
            'interfaceStringOfATemplateKeepsItsKindWhenNarrowed' => [
                'code' => '<?php
                    interface Payable {}
                    interface Refundable extends Payable {}
                    final class Invoice implements Payable {}

                    /** @param class-string<Invoice> $name */
                    function takeInvoice(string $name): void {}

                    /**
                     * @template T of Payable
                     * @param interface-string<T> $name
                     */
                    function take(string $name): void {
                        if (is_a($name, Refundable::class, true)) {
                            takeInvoice($name);
                        }
                    }',
                'error_message' => 'but interface-string<T:fn-take is Refundable> provided',
            ],
            'interfaceStringOfATemplateKeepsItsKindForACallersTemplate' => [
                'code' => '<?php
                    interface Payable {}
                    final class Invoice implements Payable {}

                    /**
                     * @template T
                     * @param interface-string<T> $name
                     * @return interface-string<T>
                     */
                    function same(string $name): string {
                        return $name;
                    }

                    /**
                     * @template U of Payable
                     * @param class-string<U> $name
                     * @return class-string<Invoice>
                     */
                    function outer(string $name): string {
                        return same($name);
                    }',
                'error_message' => 'The type \'interface-string<U:fn-outer as Payable>\' is more general',
            ],
            'interfaceStringOfStaticKeepsItsKindForATemplateReceiver' => [
                'code' => '<?php
                    final class Invoice {}

                    abstract class Model {
                        /** @return interface-string<static> */
                        public static function kind(): string {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template T of Model
                     * @param T $model
                     * @return class-string<Invoice>
                     */
                    function kindOf(Model $model): string {
                        return $model::kind();
                    }',
                'error_message' => 'The inferred type \'interface-string<T:fn-kindof as Model>\' does not match',
            ],
            'classLiteralForEnumStringOfATemplate' => [
                'code' => '<?php
                    interface HasLabel {}
                    final class Plain implements HasLabel {}

                    /**
                     * @template T of HasLabel
                     * @param enum-string<T> $name
                     * @return T
                     */
                    function make(string $name): object {
                        throw new RuntimeException();
                    }

                    make(Plain::class);',
                'error_message' => 'Argument 1 of make expects enum-string<HasLabel>, but Plain::class provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classLiteralForEnumStringOfAnUnboundedTemplate' => [
                'code' => '<?php
                    final class Plain {}

                    /**
                     * @template T
                     * @param enum-string<T> $name
                     * @return T
                     */
                    function make(string $name): object {
                        throw new RuntimeException();
                    }

                    make(Plain::class);',
                'error_message' => 'Argument 1 of make expects enum-string, but Plain::class provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classStringOutsideTheBoundNotTakenByAnotherAtom' => [
                'code' => '<?php
                    interface I {}
                    final class Other {}

                    /**
                     * @template T of I
                     * @param class-string<T>|null $id
                     * @return list<T>
                     */
                    function f(?string $id): array {
                        return [];
                    }

                    f(Other::class);',
                'error_message' => 'InvalidArgument',
            ],
            'classStringOutsideTheBoundNotTakenByItsOwnBareTemplate' => [
                'code' => '<?php
                    interface I {}
                    final class Other {}

                    /**
                     * @template T of I
                     * @param class-string<T>|T $id
                     * @return list<T>
                     */
                    function f($id): array {
                        return [];
                    }

                    f(Other::class);',
                'error_message' => 'InvalidArgument',
            ],
            'bindToClassString' => [
                'code' => '<?php
                    /**
                     * @template TClass as object
                     *
                     * @param class-string<TClass> $className
                     * @param TClass $realInstance
                     *
                     * @return Closure(TClass) : void
                     * @psalm-suppress InvalidReturnType
                     */
                    function createInitializer(string $className, object $realInstance) : Closure {}

                    function foo(object $realInstance) : void {
                        $className = get_class($realInstance);
                        /** @psalm-trace $i */
                        $i = createInitializer($className, $realInstance);
                    }',
                'error_message' => 'Closure[impure](object):void',
            ],
            'classStringOfATemplateInPlaceOfTheClassStringOfAnother' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @template T of Foo
                     * @template U of Foo
                     * @param class-string<T> $t
                     * @param class-string<U> $u
                     * @return class-string<T>
                     */
                    function f(string $t, string $u): string {
                        return $u;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'classStringOfATemplateOfTheMethodInPlaceOfTheOneOfTheClass' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Box {
                        /** @var class-string<T> */
                        public string $class;

                        /** @param class-string<T> $class */
                        public function __construct(string $class) {
                            $this->class = $class;
                        }

                        /**
                         * @template U of object
                         * @param class-string<U> $class
                         */
                        public function set(string $class): void {
                            $this->class = $class;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'preventClassStringInPlaceOfTemplatedClassString' => [
                'code' => '<?php
                    class ImageFile {}
                    class MusicFile {}

                    /**
                     * @template T of object
                     */
                    interface FileManager {
                        /**
                         * @param class-string<T> $instance
                         * @return T
                         */
                        public function create(string $instance) : object;
                    }

                    /** @param FileManager<ImageFile> $m */
                    function foo(FileManager $m) : void {
                        $m->create(MusicFile::class);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'classStringOfAMethodTemplateBoundedByAClassTemplateTakesTheClassOfTheReceiver' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T of Animal */
                    interface Shelter {
                        /**
                         * @template C of T
                         * @param class-string<C> $class
                         * @return C
                         */
                        public function adopt(string $class): Animal;
                    }

                    /** @param Shelter<Dog> $shelter */
                    function test(Shelter $shelter): void {
                        $shelter->adopt(Animal::class);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'classStringOfAMethodTemplateBoundedByAClassTemplateOfAReceiverOfSeveralClassesTakesOneOfThem' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}
                    final class Cat extends Animal {}
                    final class Fish {}

                    /** @template T of Animal */
                    interface Shelter {
                        /**
                         * @template C of T
                         * @param class-string<C> $class
                         * @return C
                         */
                        public function adopt(string $class): Animal;
                    }

                    /** @param Shelter<Dog|Cat> $shelter */
                    function test(Shelter $shelter): void {
                        $shelter->adopt(Fish::class);
                    }',
                'error_message' => 'Argument 1 of Shelter::adopt expects class-string<Cat>|class-string<Dog>, but Fish::class',
            ],
            'classStringOfAMethodTemplateBoundedByAClassTemplateExtendedWithSeveralClassesTakesOneOfThem' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}
                    final class Cat extends Animal {}
                    final class Fish {}

                    /** @template T of Animal */
                    abstract class Shelter {
                        /**
                         * @template C of T
                         * @param class-string<C> $class
                         */
                        abstract public function adopt(string $class): void;
                    }

                    /** @extends Shelter<Dog|Cat> */
                    final class PetShelter extends Shelter {
                        #[Override]
                        public function adopt(string $class): void {}
                    }

                    (new PetShelter())->adopt(Fish::class);',
                'error_message' => 'Argument 1 of PetShelter::adopt expects class-string<Cat>|class-string<Dog>, but Fish::class',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'compareClassStringOfUnionBoundedTemplateWithUnrelatedLiteral' => [
                'code' => '<?php
                    final class A {}
                    final class B {}
                    final class C {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function literalUnrelated(string $c): int {
                        if ($c === C::class) {
                            return 1;
                        }
                        return 0;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'compareClassStringOfUnionBoundedTemplateWithUnrelatedVariable' => [
                'code' => '<?php
                    final class A {}
                    final class B {}
                    final class C {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     * @param class-string<C> $d
                     */
                    function variableUnrelated(string $c, string $d): int {
                        if ($c === $d) {
                            return 1;
                        }
                        return 0;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'passClassStringOfUnionBoundedTemplateToSingleMemberClassString' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @param class-string<A> $x */
                    function takesA(string $x): void {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function forwardToA(string $c): void {
                        takesA($c);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'unionBoundedTemplateClassStringUnsafeInstantiation' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class A {}
                    class B {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     * @return T
                     */
                    function createUnsafe(string $c): object {
                        return new $c();
                    }',
                'error_message' => 'UnsafeInstantiation',
            ],
            'unionBoundedTemplateClassStringArrayCallableMissingMethod' => [
                'code' => '<?php
                    class A {
                        public static function twice(int $i): int { return $i * 2; }
                    }
                    class B {}

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function mapped(string $c): void {
                        array_map([$c, \'twice\'], [1, 2]);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'unionBoundedTemplateClassStringArrayCallableDifferentReturnType' => [
                'code' => '<?php
                    class A {
                        public static function make(): int { return 1; }
                    }
                    class B {
                        public static function make(): string { return \'x\'; }
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function called(string $c): int {
                        return call_user_func([$c, \'make\']);
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unionBoundedTemplateClassStringArrayCallableNonStaticSecondMember' => [
                'code' => '<?php
                    class A {
                        public static function twice(int $i): int { return $i * 2; }
                    }
                    class B {
                        public function twice(int $i): int { return $i * 2; }
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function asCallable(string $c): callable {
                        return [$c, \'twice\'];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'unionBoundedTemplateClassStringArrayCallableNonPublic' => [
                'code' => '<?php
                    class A {
                        private static function hidden(int $i): int { return $i; }
                        public static function useHidden(): int { return self::hidden(1); }
                    }
                    class B {
                        public static function hidden(int $i): int { return $i; }
                    }

                    /** @param callable(int): int $f */
                    function takesCallable(callable $f): int {
                        return $f(1);
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function notPublic(string $c): int {
                        return takesCallable([$c, \'hidden\']);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'unionBoundedTemplateClassStringArrayCallableVariadicExtraArgMismatch' => [
                'code' => '<?php
                    class A {
                        public static function rest(int $i): int { return $i; }
                    }
                    class B {
                        public static function rest(int ...$i): int { return $i[0] ?? 0; }
                    }

                    /** @param callable(int, string): int $f */
                    function takesTwo(callable $f): int {
                        return $f(1, \'x\');
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function variadicMismatch(string $c): int {
                        return takesTwo([$c, \'rest\']);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'unionBoundedTemplateClassStringArrayCallableIncompatibleOptionalSecondArgMismatch' => [
                'code' => '<?php
                    final class A {
                        public static function extra(int $i, string $s = \'\'): int { return $i + strlen($s); }
                    }
                    final class B {
                        public static function extra(int $i, int $j = 0): int { return $i + $j; }
                    }

                    /** @param callable(int, string): int $f */
                    function takesTwo(callable $f): int {
                        return $f(1, \'x\');
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function extraMismatch(string $c): int {
                        return takesTwo([$c, \'extra\']);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'unionBoundedTemplateClassStringArrayCallableIncompatibleOptionalVariadicSecondArgMismatch' => [
                'code' => '<?php
                    final class A {
                        public static function extraVariadic(int $i, string $s = \'\'): int { return $i + strlen($s); }
                    }
                    final class B {
                        public static function extraVariadic(int ...$i): int { return count($i); }
                    }

                    /** @param callable(int, string): int $f */
                    function takesTwo(callable $f): int {
                        return $f(1, \'x\');
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T> $c
                     */
                    function extraVariadicMismatch(string $c): int {
                        return takesTwo([$c, \'extraVariadic\']);
                    }',
                'error_message' => 'InvalidArgument',
            ],
        ];
    }
}
