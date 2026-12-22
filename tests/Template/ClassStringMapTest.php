<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ClassStringMapTest extends TestCase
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
            'literalClassStringOffsetOfAClassStringMap' => [
                'code' => '<?php
                    abstract class Client {}
                    final class StorageClient extends Client {}
                    final class TokenClient extends Client {}

                    final class Factory {
                        /** @var class-string-map<T as Client, T> */
                        private array $cache = [];

                        public function storage(): StorageClient {
                            if (!isset($this->cache[StorageClient::class])) {
                                $this->cache[StorageClient::class] = new StorageClient();
                            }

                            return $this->cache[StorageClient::class];
                        }

                        public function cachedToken(): TokenClient {
                            return $this->cache[TokenClient::class];
                        }
                    }',
            ],
            'basicClassStringMap' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @psalm-consistent-constructor
                     */
                    class Foo {}

                    class A {
                        /** @var class-string-map<T as Foo, T> */
                        public static array $map = [];

                        /**
                         * @template T as Foo
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function get(string $class) : Foo {
                            if (isset(self::$map[$class])) {
                                return self::$map[$class];
                            }

                            self::$map[$class] = new $class();
                            return self::$map[$class];
                        }
                    }',
            ],
            'basicClassStringMapDifferentTemplateName' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @psalm-consistent-constructor
                     */
                    class Foo {}

                    class A {
                        /** @var class-string-map<T as Foo, T> */
                        public static array $map = [];

                        /**
                         * @template U as Foo
                         * @param class-string<U> $class
                         * @return U
                         */
                        public function get(string $class) : Foo {
                            if (isset(self::$map[$class])) {
                                return self::$map[$class];
                            }

                            self::$map[$class] = new $class();
                            return self::$map[$class];
                        }
                    }',
            ],
            'noCrashWithSplatMap' => [
                'code' => '<?php
                    class A {}

                    /** @param array<array-key, mixed> $args */
                    function takesVariadic(...$args): void {
                    }

                    /** @param class-string-map<A, A> $arr */
                    function foo(array $arr) : void {
                        takesVariadic(...$arr);
                    }',
            ],
            'callbacksOfArrayFunctionsAreCalledWithTheBoundOfAClassStringMap' => [
                'code' => '<?php
                    class Foo {}

                    /** @param class-string-map<T as Foo, T> $m */
                    function f(array $m): void {
                        array_find($m, fn(Foo $x): bool => true);
                        array_find_key($m, fn(Foo $x): bool => true);
                        array_any($m, fn(Foo $x): bool => true);
                        array_all($m, fn(Foo $x): bool => true);
                        array_filter($m, fn(Foo $x): bool => true);
                        array_map(fn(Foo $x): int => 1, $m);
                        array_map(fn(Foo $x, Foo $y): int => 1, $m, $m);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'classStringMapBindsArrayAndIterableTemplatesToTheBoundOfItsTemplate' => [
                'code' => '<?php
                    final class Foo {}

                    /**
                     * @template K of array-key
                     * @template V
                     * @param array<K, V> $a
                     * @return V|null
                     */
                    function firstValue(array $a): mixed {
                        foreach ($a as $v) {
                            return $v;
                        }

                        return null;
                    }

                    /**
                     * @template K
                     * @template V
                     * @param iterable<K, V> $a
                     * @return K|null
                     */
                    function firstKey(iterable $a): mixed {
                        foreach ($a as $k => $_) {
                            return $k;
                        }

                        return null;
                    }

                    /** @param iterable<string, Foo> $a */
                    function takesIterable(iterable $a): void {}

                    /** @param class-string-map<T as Foo, T> $m */
                    function f(array $m): void {
                        $value = firstValue($m);
                        /** @psalm-check-type-exact $value = Foo|null */;
                        $key = firstKey($m);
                        /** @psalm-check-type-exact $key = class-string<Foo>|null */;
                        takesIterable($m);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignClassStringMapInConstruct' => [
                'code' => '<?php
                    class A {
                        /** @var class-string-map<T,T> */
                        private array $map;
                        /** @param class-string-map<T,T> $map */
                        public function __construct(array $map) {
                            $this->map = $map;
                        }
                    }',
            ],
            'assignClassStringMapInMethod' => [
                'code' => '<?php
                    class A {
                        /** @var class-string-map<T,T> */
                        private array $map = [];
                        /** @param class-string-map<T,T> $map */
                        public function set(array $map): void {
                            $this->map = $map;
                        }
                    }',
            ],
            'assignClassStringMapWithAnotherTemplateName' => [
                'code' => '<?php
                    interface Service {}

                    final class ServiceLocator {
                        /** @var class-string-map<T as Service, T> */
                        private array $services = [];

                        /** @param class-string-map<S as Service, S> $services */
                        public function replace(array $services): void {
                            $this->services = $services;
                        }
                    }',
            ],
            'assignUnboundedClassStringMapWithAnotherTemplateName' => [
                'code' => '<?php
                    final class A {
                        /** @var class-string-map<T, T> */
                        private array $map = [];

                        /** @param class-string-map<S, S> $map */
                        public function set(array $map): void {
                            $this->map = $map;
                        }
                    }',
            ],
            'passClassStringMapWithAnotherTemplateNameAndANarrowerBound' => [
                'code' => '<?php
                    interface Service {}
                    interface Mailer extends Service {}

                    /** @param class-string-map<T as Service, T> $map */
                    function takesServices(array $map): void {}

                    /** @param class-string-map<T, T> $map */
                    function takesObjects(array $map): void {}

                    /** @param class-string-map<S as Mailer, S> $map */
                    function f(array $map): void {
                        takesServices($map);
                        takesObjects($map);
                    }',
            ],
            'passClassStringMapWithAnotherTemplateNameInsideItsValue' => [
                'code' => '<?php
                    interface Service {}
                    interface Other {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @param class-string-map<T as Service, Box<T>> $map */
                    function takesBoxes(array $map): void {}

                    /** @param class-string-map<T as Service, class-string<T>> $map */
                    function takesNames(array $map): void {}

                    /** @param class-string-map<T as Service, T&Other> $map */
                    function takesIntersections(array $map): void {}

                    /** @param Box<class-string-map<T as Service, T>> $box */
                    function takesBoxedMap(Box $box): void {}

                    /** @param class-string-map<T, class-string-map<S, S>> $map */
                    function takesMaps(array $map): void {}

                    /**
                     * @param class-string-map<S as Service, Box<S>> $boxes
                     * @param class-string-map<S as Service, class-string<S>> $names
                     * @param class-string-map<S as Service, S&Other> $intersections
                     * @param Box<class-string-map<S as Service, S>> $boxed_map
                     * @param class-string-map<S, class-string-map<T, T>> $maps
                     */
                    function f(
                        array $boxes,
                        array $names,
                        array $intersections,
                        Box $boxed_map,
                        array $maps,
                    ): void {
                        takesBoxes($boxes);
                        takesNames($names);
                        takesIntersections($intersections);
                        takesBoxedMap($boxed_map);
                        takesMaps($maps);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'passNestedClassStringMapsWithSwappedTemplateNames' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     */
                    interface Pair {}

                    /** @param class-string-map<T, class-string-map<S, Pair<T, S>>> $map */
                    function takesPairs(array $map): void {}

                    /** @param class-string-map<S, class-string-map<T, Pair<S, T>>> $map */
                    function f(array $map): void {
                        takesPairs($map);
                    }',
            ],
            'passNestedClassStringMapsWhereTheInnerTemplateHidesTheOuterOne' => [
                'code' => '<?php
                    interface Service {}

                    /** @param class-string-map<T as Service, class-string-map<S as Service, S>> $map */
                    function takesMaps(array $map): void {}

                    /** @param class-string-map<S as Service, class-string-map<S as Service, S>> $map */
                    function f(array $map): void {
                        takesMaps($map);
                    }',
            ],
            'returnClassStringMapOfAnItemOfATemplateWithAnotherTemplateName' => [
                'code' => '<?php
                    /**
                     * @template A of array<string, int>
                     * @template K of key-of<A>
                     * @param class-string-map<S, A[K]> $map
                     * @param A $items
                     * @param K $key
                     * @return class-string-map<T, A[K]>
                     */
                    function f(array $map, array $items, string $key): array {
                        return $map;
                    }',
            ],
            'passClassStringMapOfPropertiesWithAnotherTemplateName' => [
                'code' => '<?php
                    interface Service {}

                    /** @param class-string-map<T as Service, properties-of<T>> $map */
                    function takesProperties(array $map): void {}

                    /** @param class-string-map<S as Service, properties-of<S>> $map */
                    function f(array $map): void {
                        takesProperties($map);
                    }',
            ],
            'overrideMethodWithAnotherClassStringMapTemplateName' => [
                'code' => '<?php
                    interface Service {}

                    interface Registry {
                        /**
                         * @param class-string-map<T as Service, T> $map
                         * @return class-string-map<T as Service, T>
                         */
                        public function replace(array $map): array;
                    }

                    final class MemoryRegistry implements Registry {
                        /**
                         * @param class-string-map<S as Service, S> $map
                         * @return class-string-map<S as Service, S>
                         */
                        public function replace(array $map): array {
                            return $map;
                        }
                    }',
            ],
            'simpleSetter' => [
                'code' => '<?php
                    class Container {
                        /** @var class-string-map<T, T> */
                        public array $map = [];
                        /**
                         * @template U of object
                         * @param class-string<U> $key
                         * @param U $obj
                         */
                        public function set(string $key, object $obj): void {
                            $this->map[$key] = $obj;
                        }
                    }'
                    ,
            ],
            'classStringMapCombinedWithAnotherArrayHoldsTheBoundOfItsTemplate' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}

                    /** @return class-string-map<T as Foo, T> */
                    function getFoos(): array {
                        return [];
                    }

                    /** @return class-string-map<T as Bar, T> */
                    function getBars(): array {
                        return [];
                    }

                    /** @return array<int, int> */
                    function getInts(): array {
                        return [];
                    }

                    $a = rand(0, 1) ? getFoos() : getInts();
                    $b = rand(0, 1) ? getFoos() : getBars();
                    $c = rand(0, 1) ? getFoos() : getFoos();',
                'assertions' => [
                    '$a===' => 'array<class-string<Foo>|int, Foo|int>',
                    '$b===' => 'array<class-string<Bar>|class-string<Foo>, Bar|Foo>',
                    '$c===' => 'class-string-map<T as Foo, T:class-string-map as Foo>',
                ],
            ],
            'foreachOverClassStringMapKeepsTheIntersectionOfItsTemplate' => [
                'code' => '<?php
                    class Foo {}
                    interface Bar {
                        public function bar(): int;
                    }

                    /**
                     * @param class-string-map<T as Foo, T&Bar> $m
                     * @param class-string-map<T, T&Bar> $n
                     */
                    function f(array $m, array $n): int {
                        $i = 0;
                        foreach ($m as $v) {
                            $i += $v->bar();
                        }
                        foreach ($n as $v) {
                            $i += $v->bar();
                        }
                        return $i;
                    }',
            ],
            'foreachOverClassStringMapWithItsTemplateLastInAnIntersection' => [
                'code' => '<?php
                    interface Mock {}

                    function takesMock(Mock $_mock): void {}

                    /** @param class-string-map<T, Mock&T> $mocks */
                    function f(array $mocks): void {
                        foreach ($mocks as $mock) {
                            takesMock($mock);
                        }
                    }',
            ],
            'foreachOverClassStringMapWithItsTemplateIntersectedWithTypesThatMayBeNoObjects' => [
                'code' => '<?php
                    function takesObject(object $_o): void {}

                    /**
                     * @template U
                     * @param class-string-map<T, iterable<int, string>&T> $iterableFirst
                     * @param class-string-map<T, T&iterable<int, string>> $iterableLast
                     * @param class-string-map<T, U&T> $templateFirst
                     * @param class-string-map<T, T&U> $templateLast
                     */
                    function f(
                        array $iterableFirst,
                        array $iterableLast,
                        array $templateFirst,
                        array $templateLast
                    ): void {
                        foreach ($iterableFirst as $v) {
                            takesObject($v);
                        }
                        foreach ($iterableLast as $v) {
                            takesObject($v);
                        }
                        foreach ($templateFirst as $v) {
                            takesObject($v);
                        }
                        foreach ($templateLast as $v) {
                            takesObject($v);
                        }
                    }',
            ],
            'classStringMapWithItsTemplateLastInAnIntersectionCombinedWithAnotherArray' => [
                'code' => '<?php
                    interface Mock {}
                    class Foo {}

                    /** @param array<class-string, Mock> $_mocks */
                    function takesMocks(array $_mocks): void {}

                    /**
                     * @param class-string-map<T, Mock&T> $mocks
                     * @param array<class-string<Foo>, Mock&Foo> $fooMocks
                     */
                    function f(array $mocks, array $fooMocks): void {
                        takesMocks(rand(0, 1) ? $mocks : $fooMocks);
                    }',
            ],
            'classStringMapBoundWithOfInANamespace' => [
                'code' => '<?php
                    namespace NS;

                    class Foo {
                        public function foo(): int {
                            return 1;
                        }
                    }

                    /**
                     * @param class-string-map<T of Foo, T> $m
                     * @param class-string-map<T of \NS\Foo, T> $n
                     */
                    function f(array $m, array $n): int {
                        foreach ($m as $v) {
                            return $v->foo();
                        }
                        foreach ($n as $v) {
                            return $v->foo();
                        }
                        return 0;
                    }

                    /** @return class-string-map<T of Foo, T> */
                    function g(): array {
                        return [];
                    }

                    $m = g();',
                'assertions' => [
                    '$m===' => 'class-string-map<T as NS\Foo, T:class-string-map as NS\Foo>',
                ],
            ],
            'classNamedOfInANamespaceIsStillQualified' => [
                'code' => '<?php
                    namespace NS;

                    class of {}

                    /** @return of */
                    function g() {
                        return new of();
                    }

                    $o = g();',
                'assertions' => [
                    '$o===' => 'NS\of',
                ],
            ],
            'classStringMapCombinedWithAnotherArrayKeepsOtherTemplates' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @template Data of array
                     * @template Key of key-of<Data>
                     * @param class-string-map<T as Foo, Data[Key]> $m
                     * @param array<int, int> $a
                     * @return array<class-string<Foo>|int, Data[Key]|int>
                     */
                    function f(array $m, array $a, bool $b): array {
                        return $b ? $m : $a;
                    }',
            ],
            'classNamedOfInsideATypeInANamespaceIsStillQualified' => [
                'code' => '<?php
                    namespace NS;

                    class of {}

                    /**
                     * @param ?of $a
                     * @param list<of> $b
                     * @param array{a: of} $c
                     * @param array<int, (of)> $d
                     * @param null|of $e
                     * @return list{?of, list<of>, array{a: of}, array<int, of>, ?of}
                     */
                    function g($a, $b, $c, $d, $e) {
                        return [$a, $b, $c, $d, $e];
                    }

                    $o = g(null, [], ["a" => new of()], [], null);',
                'assertions' => [
                    '$o===' => 'list{NS\of|null, list<NS\of>, array{a: NS\of}, array<int, NS\of>, NS\of|null}',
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
            'literalClassStringOffsetOfAClassStringMapGivenAnotherClass' => [
                'code' => '<?php
                    abstract class Client {}
                    final class StorageClient extends Client {}
                    final class TokenClient extends Client {}

                    final class Factory {
                        /** @var class-string-map<T as Client, T> */
                        private array $cache = [];

                        public function storage(): void {
                            $this->cache[StorageClient::class] = new TokenClient();
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'callbackOfAnArrayFunctionNotTakingTheBoundOfAClassStringMap' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}

                    /** @param class-string-map<T as Foo, T> $m */
                    function f(array $m): void {
                        array_find($m, fn(Bar $x): bool => true);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:40'
                    . ' - Parameter 1 of closure passed to function array_find expects Bar, but Foo provided',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'passClassStringMapWithAnotherTemplateNameAndAnotherBound' => [
                'code' => '<?php
                    interface Service {}
                    interface Other {}

                    /** @param class-string-map<T as Service, T> $map */
                    function takesServices(array $map): void {}

                    /** @param class-string-map<S as Other, S> $map */
                    function f(array $map): void {
                        takesServices($map);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'passClassStringMapWithAnotherTemplateNameAndAWiderBound' => [
                'code' => '<?php
                    interface Service {}

                    /** @param class-string-map<T as Service, T> $map */
                    function takesServices(array $map): void {}

                    /** @param class-string-map<S, S> $map */
                    function f(array $map): void {
                        takesServices($map);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'passClassStringMapWithAnotherTemplateNameAndAnotherValue' => [
                'code' => '<?php
                    interface Service {}

                    /** @param class-string-map<T as Service, list<T>> $map */
                    function takesLists(array $map): void {}

                    /** @param class-string-map<S as Service, S> $map */
                    function f(array $map): void {
                        takesLists($map);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'passNestedClassStringMapsHoldingTheTemplateOfTheOtherMap' => [
                'code' => '<?php
                    /** @param class-string-map<T, class-string-map<S, S>> $map */
                    function takesInner(array $map): void {}

                    /** @param class-string-map<S, class-string-map<T, S>> $map */
                    function f(array $map): void {
                        takesInner($map);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'classStringMapTemplateInferredForAnotherTemplateKeepsItsName' => [
                'code' => '<?php
                    interface Service {}

                    /** @template V */
                    final class Bag {
                        /** @var list<V> */
                        private array $values = [];

                        /** @param class-string-map<T as Service, V> $map */
                        public function addAll(array $map): void {
                            foreach ($map as $value) {
                                $this->values[] = $value;
                            }
                        }

                        /** @return list<V> */
                        public function all(): array {
                            return $this->values;
                        }
                    }

                    function takesInt(int $i): void {}

                    /** @param class-string-map<S as Service, S> $map */
                    function f(array $map): void {
                        $bag = new Bag();
                        $bag->addAll($map);
                        takesInt($bag->all());
                    }',
                'error_message' => ':S:class-string-map as Service',
            ],
            'classStringMapTemplateRequiredOfAnotherTemplateKeepsItsName' => [
                'code' => '<?php
                    interface Service {}

                    /** @template V */
                    final class Bag {
                        /** @var list<V> */
                        private array $values = [];

                        /** @param V $value */
                        public function add(mixed $value): void {
                            $this->values[] = $value;
                        }

                        /** @return class-string-map<S as Service, V> */
                        public function getMap(): array {
                            return [];
                        }
                    }

                    /** @param class-string-map<T as Service, T> $map */
                    function takesServices(array $map): void {}

                    function f(): void {
                        $bag = new Bag();
                        takesServices($bag->getMap());
                        $bag->add(5);
                    }',
                'error_message' => 'subtype of T:class-string-map as Service',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assignClassStringMapToAnArrayOfAClassTemplate' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Holder {
                        /** @var array<class-string<T>, T> */
                        private array $items = [];

                        /** @param class-string-map<S, S> $map */
                        public function set(array $map): void {
                            $this->items = $map;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'templateBoundOutsideAClassStringMap' => [
                'code' => '<?php
                    namespace NS;

                    final class A {}

                    /** @return list<T of A> */
                    function f(): array {
                        return [new A()];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:21 - A template bound '
                    . 'is only allowed in the first parameter of class-string-map, not in list: declare the template '
                    . 'with @template T of A',
            ],
            'templateBoundInTheValueOfAClassStringMap' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param class-string-map<string, T of Foo> $map */
                    function f(array $map): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Only the first '
                    . 'parameter of class-string-map can declare a template: class-string-map<T of Foo',
            ],
            'assignInvalidClass' => [
                'code' => '<?php
                    namespace Bar;

                    class A {
                        /** @var class-string-map<T, T> */
                        public static array $map = [];

                        /**
                         * @template T
                         * @param class-string<T> $class
                         */
                        public function get(string $class) : void {
                            self::$map[$class] = 5;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'assignInvalidClassDifferentTemplateName' => [
                'code' => '<?php
                    namespace Bar;

                    class A {
                        /** @var class-string-map<T, T> */
                        public static array $map = [];

                        /**
                         * @template U
                         * @param class-string<U> $class
                         */
                        public function get(string $class) : void {
                            self::$map[$class] = 5;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
        ];
    }
}
