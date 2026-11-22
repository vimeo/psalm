<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ClassTemplateCovarianceTest extends TestCase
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
            'covariantTemplateInAParamTypeTakenFromTheOverriddenMethod' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Src {
                        /**
                         * @param list<T> $items
                         * @psalm-suppress InvalidTemplateParam
                         */
                        public function each(array $items): void;
                    }
                    /**
                     * @template-covariant T
                     * @implements Src<T>
                     */
                    final class Impl implements Src {
                        public function each(array $items): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute'],
                'php_version' => '8.0',
            ],
            'covariantTemplateInAnInvariantArgOfAParamTypeTakenFromTheOverriddenMethod' => [
                'code' => '<?php
                    /** @template T */
                    interface Inv {
                        /** @param T $value */
                        public function set(mixed $value): void;
                    }
                    /** @template-covariant T */
                    interface Src {
                        /**
                         * @param Inv<T> $items
                         * @psalm-suppress InvalidTemplateParam
                         */
                        public function merge(Inv $items): void;
                    }
                    /**
                     * @template-covariant T
                     * @implements Src<T>
                     */
                    final class Impl implements Src {
                        public function merge(Inv $items): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute'],
                'php_version' => '8.0',
            ],
            'covariantTemplateInOutputsOtherThanTheReturnType' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface C {
                        /** @param Closure(T): void $callback */
                        public function swap(Closure &$callback): void;
                        /**
                         * @param mixed $value
                         * @param-out T $value
                         */
                        public function fill(mixed &$value): void;
                        /** @psalm-assert-if-true T $value */
                        public function accepts(mixed $value): bool;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'allowBoundedType' => [
                'code' => '<?php
                    class Base {}
                    class Child extends Base {}

                    /**
                     * @template-covariant T
                     */
                    class Foo
                    {
                        /** @param Closure():T $t */
                        public function __construct(Closure $t) {}
                    }

                    /**
                     * @return Foo<Base>
                     */
                    function returnFooBase() : Foo {
                        $f = new Foo(function () { return new Child(); });
                        return $f;
                    }',
            ],
            'allowMoreSpecificArray' => [
                'code' => '<?php
                    /** @template-covariant T */
                    class Foo {
                        /** @param \Closure():T $closure */
                        public function __construct($closure) {}
                    }

                    class Bar {
                        /** @var Foo<array> */
                        private $arrayOfFoo;

                        public function __construct() {
                            $this->arrayOfFoo = new Foo(function(): array { return ["foo" => "bar"]; });
                        }
                    }',
            ],
            'allowPassingToCovariantCollectionWithoutExtends' => [
                'code' => '<?php
                    abstract class Animal {
                        abstract public function getSound() : string;
                    }
                    class Dog extends Animal {
                        public function getSound() : string {
                            return "Woof!";
                        }
                    }

                    /**
                     * @template-covariant TValue
                     * @implements IteratorAggregate<int, TValue>
                     */
                    class Collection implements IteratorAggregate {
                        private $arr;

                        /**
                         * @param array<int,TValue> $arr
                         */
                        public function __construct(array $arr) {
                            $this->arr = $arr;
                        }

                        /** @return Traversable<int, TValue> */
                        public function getIterator() {
                            foreach ($this->arr as $k => $v) {
                                yield $k => $v;
                            }
                        }
                    }

                    /**
                     * @param Collection<Animal> $list
                     */
                    function getSounds(Collection $list) : void {
                        foreach ($list as $l) {
                            $l->getSound();
                        }
                    }

                    /**
                     * @param Collection<Dog> $list
                     */
                    function takesDogList(Collection $list) : void {
                        getSounds($list); // this probably should not be an error
                    }',
            ],
            'allowPassingToCovariantCollectionWithExtends' => [
                'code' => '<?php
                    abstract class Animal {
                        abstract public function getSound() : string;
                    }

                    class Dog extends Animal {
                        public function getSound() : string {
                            return "Woof!";
                        }
                    }

                    /**
                     * @template-covariant TValue
                     * @implements IteratorAggregate<int, TValue>
                     */
                    class Collection implements IteratorAggregate {
                        private $arr;

                        /**
                         * @param array<int,TValue> $arr
                         */
                        public function __construct(array $arr) {
                            $this->arr = $arr;
                        }

                        /** @return Traversable<int, TValue> */
                        public function getIterator() {
                            foreach ($this->arr as $k => $v) {
                                yield $k => $v;
                            }
                        }
                    }

                    /** @template-extends Collection<Dog> */
                    class HardwiredDogCollection extends Collection {}

                    /**
                     * @param Collection<Animal> $list
                     */
                    function getSounds(Collection $list) : void {
                        foreach ($list as $l) {
                            echo $l->getSound();
                        }
                    }

                    getSounds(new HardwiredDogCollection([new Dog]));',
            ],
            'butWithCatInstead' => [
                'code' => '<?php
                    /** @template-covariant T as object **/
                    interface Viewable
                    {
                        /** @psalm-return T **/
                        public function view(): object;
                    }

                    class CatView
                    {
                        /**
                          * @var string
                          * @readonly
                          */
                        public $name;

                        public function __construct(string $name) {
                            $this->name = $name;
                        }
                    }

                    /** @implements Viewable<CatView> */
                    class Cat implements Viewable
                    {
                        public function view(): object {
                            return new CatView("Kittie");
                        }
                    }

                    /** @psalm-param Viewable<object> $viewable */
                    function getView(Viewable $viewable): object {
                        return $viewable->view();
                    }

                    getView(new Cat());',
            ],
            'allowExtendingInterfaceWithExtraParam' => [
                'code' => '<?php
                    usesElementInterfaceCollection(new Collection([ new Element ]));

                    /**
                     * @template TKey as array-key
                     * @template-covariant TValue
                     */
                    interface CollectionInterface {}

                    interface ElementInterface {}

                    /**
                     * @template-covariant T
                     * @template-implements CollectionInterface<int, T>
                     */
                    class Collection implements CollectionInterface
                    {
                      /** @param list<T> $elements */
                      public function __construct(array $elements) {}
                    }

                    class Element implements ElementInterface {}

                    /** @param CollectionInterface<int, ElementInterface> $col */
                    function usesElementInterfaceCollection(CollectionInterface $col) :void {}',
            ],
            'extendsCovariantCoreClassWithSameParamCount' => [
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue
                     * @template-implements IteratorAggregate<TKey,TValue>
                     */
                    class MyArray implements IteratorAggregate {
                        /** @var array<TKey,TValue> */
                        private $values = [];

                        public function __construct() {
                            $this->values = [];
                        }

                        public function getIterator() : Traversable {
                            return new ArrayObject($this->values);
                        }
                    }

                    class A {}
                    class AChild extends A {}

                    /** @param IteratorAggregate<int, A> $i */
                    function takesIteratorAggregate(IteratorAggregate $i) : void {}

                    /** @param MyArray<int, AChild> $a */
                    function takesMyArrayOfException(MyArray $a) : void {
                        takesIteratorAggregate($a);
                    }',
            ],
            'extendsCovariantCoreClassWithSubstitutedParam' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @template-implements IteratorAggregate<int,TValue>
                     */
                    class MyArray implements IteratorAggregate {
                        /** @var array<int,TValue> */
                        private $values = [];

                        public function __construct() {
                            $this->values = [];
                        }

                        public function getIterator() : Traversable {
                            return new ArrayObject($this->values);
                        }
                    }

                    class A {}
                    class AChild extends A {}

                    /** @param IteratorAggregate<int, A> $i */
                    function takesIteratorAggregate(IteratorAggregate $i) : void {}

                    /** @param MyArray<AChild> $a */
                    function takesMyArrayOfException(MyArray $a) : void {
                        takesIteratorAggregate($a);
                    }',
            ],
            'allowImmutableCovariance' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class Animal {}

                    /**
                     * @psalm-immutable
                     */
                    class Dog extends Animal{}

                    /**
                     * @psalm-immutable
                     */
                    class Cat extends Animal{}

                    /**
                      * @psalm-immutable
                      * @template-covariant T
                      */
                    class Collection {

                        /** @var list<T> */
                        private $arr = [];

                        /**
                          * @no-named-arguments
                          * @param T ...$a
                          */
                        public function __construct(...$a) {
                            $this->arr = $a;
                        }

                       /**
                         * @param T $a
                         * @return Collection<T>
                         */
                        public function add($a) : Collection
                        {
                          return new Collection(...$this->arr, $a);
                        }
                    }

                    /**
                      * @template T
                      * @param Collection<Animal> $c
                      * @return Collection<Animal>
                      */
                    function covariant(Collection $c) : Collection
                    {
                      return $c->add(new Cat());
                    }

                    $dogs = new Collection(new Dog(), new Dog());
                    $cats = new Collection(new Cat(), new Cat());
                    $misc = new Collection(new Cat(), new Dog());

                    covariant($dogs);
                    covariant($cats);
                    covariant($misc);',
            ],
            'allowCovariantReferenceToMapToCovariant' => [
                'code' => '<?php
                    /** @template-covariant T */
                    class CovariantReference
                    {
                        /** @var T */
                        private $value;

                        /** @param T $value */
                        public function __construct($value)
                        {
                            $this->value = $value;
                        }

                        /** @return T */
                        public function get()
                        {
                            return $this->value;
                        }
                    }

                    /**
                     * @template-covariant T
                     */
                    class C
                    {
                        /** @var CovariantReference<T> */
                        private $reference;

                        /** @param CovariantReference<T> $reference */
                        public function __construct($reference)
                        {
                            $this->reference = $reference;
                        }

                        /** @return CovariantReference<T> */
                        function getReference()
                        {
                            return $this->reference;
                        }
                    }',
            ],
            'allowCovariantReturnOnArrays' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     */
                    class A {
                        private $arr;

                        /** @psalm-param array<T> $arr */
                        public function __construct(array $arr) {
                            $this->arr = $arr;
                        }

                        /** @psalm-return array<T> */
                        public function foo(): array {
                            return $this->arr;
                        }
                    }',
            ],
            'allowIteratorCovariance' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     */
                    interface ITraversable
                    {
                        /** @psalm-return Traversable<T> */
                        public function foo(): Traversable;
                    }

                    /**
                     * @template-covariant T
                     */
                    interface IArray
                    {
                        /** @psalm-return array<T> */
                        public function foo(): array;
                    }

                    /**
                     * @template-covariant T
                     */
                    interface IIterable
                    {
                        /** @psalm-return iterable<T> */
                        public function foo(): iterable;
                    }',
            ],
            'extendWithArrayTemplate' => [
                'code' => '<?php
                    /**
                     * @template-covariant T1
                     */
                    interface C {
                        /**
                         * @psalm-return self<array<int, T1>>
                         */
                        public function zip();
                    }

                    /**
                     * @template T2
                     * @extends C<T2>
                     */
                    interface AC extends C {
                        /**
                         * @psalm-return self<array<int, T2>>
                         */
                        public function zip();
                    }',
            ],
            'extendsArrayWithCovariant' => [
                'code' => '<?php
                    /**
                     * @template-covariant T1
                     */
                    interface IParentCollection {
                        /**
                         * @return IParentCollection<array<T1>>
                         */
                        public function getNested(): IParentCollection;
                    }

                    /**
                     * @template T2
                     *
                     * @extends IParentCollection<T2>
                     */
                    interface IChildCollection extends IParentCollection {
                        /**
                         * @return IChildCollection<array<T2>>
                         */
                        public function getNested(): IChildCollection;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'extendsTKeyedArrayWithCovariant' => [
                'code' => '<?php
                    /**
                     * @template-covariant T1
                     */
                    interface IParentCollection {
                        /**
                         * @return IParentCollection<array{0: T1}>
                         */
                        public function getNested(): IParentCollection;
                    }

                    /**
                     * @template T2
                     *
                     * @extends IParentCollection<T2>
                     */
                    interface IChildCollection extends IParentCollection {
                        /**
                         * @return IChildCollection<array{0: T2}>
                         */
                        public function getNested(): IChildCollection;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'noNeedForCovarianceWithFunctionTemplate' => [
                'code' => '<?php
                    class SomeParent {}
                    class TypeA extends SomeParent {}
                    class TypeB extends SomeParent {}

                    /** @template T of SomeParent */
                    class Container{
                        /** @var T */
                        public $value;
                        /** @param T $value */
                        public function __construct(SomeParent $value) {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @template T of SomeParent
                     * @param Container<T> $container
                     */
                    function run(Container $container): void{}

                    run(new Container(new TypeA()));',
            ],
            'inlineVarianceOfAReturnType' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     * @template TParent
                     */
                    class Container {}

                    /**
                     * @template T of object
                     * @param class-string<T> $class
                     * @return Container<covariant T, covariant string>
                     */
                    function wrap(string $class): Container
                    {
                        /** @var Container<covariant T, covariant string> */
                        return new Container();
                    }',
            ],
            'inlineContravariantArgumentOfAParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Box {}

                    /**
                     * @param Box<contravariant string> $box
                     */
                    function consume(Box $box): void {}',
            ],
            'covariantTemplateInACovariantParamOfAGenericWithAnInvariantParam' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    final class Pair {}

                    /**
                     * @template-covariant TKey
                     * @template TValue
                     */
                    abstract class Collection {
                        /** @return Collection<TKey, TValue> */
                        abstract public function copy(): Collection;

                        /** @return Pair<TValue, int> */
                        abstract public function pair(): Pair;
                    }',
            ],
            'allowCovariantTemplateInOutputPositionsOfReturnAndCallableParam' => [
                'code' => '<?php
                    /** @template-covariant T */
                    final class Box {}

                    /** @template-covariant T */
                    abstract class C {
                        /** @return Closure(Closure(T): void): void */
                        abstract public function each(): Closure;

                        /** @param Closure(Box<T>): void $f */
                        abstract public function withBox(Closure $f): void;

                        /** @return Box<Closure(): T> */
                        abstract public function producers(): Box;
                    }',
            ],
            'allowCovariantTemplateInCallableParamOfParam' => [
                'code' => '<?php
                    /**
                     * @template-covariant TKey as array-key
                     * @template-covariant TValue
                     */
                    final class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private readonly array $items) {}

                        /**
                         * @template TRet
                         * @param Closure(TValue, TKey): TRet $func
                         * @return list<TRet>
                         */
                        public function map(Closure $func): array {
                            $r = [];
                            foreach ($this->items as $k => $v) {
                                $r[] = $func($v, $k);
                            }
                            return $r;
                        }

                        /**
                         * @template TMappedKey as array-key
                         * @template TKeyCallback as (Closure(TValue, TKey): TMappedKey)|null
                         * @param TKeyCallback $keyCallback
                         */
                        public function keys(?Closure $keyCallback = null): void {}

                        /** @param callable(TKey): void $cb */
                        public function eachKey(callable $cb): void {
                            foreach ($this->items as $k => $_) {
                                $cb($k);
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'allowCovarianceOnlyInTheBoundOfATemplateInAnInvariantArg' => [
                'code' => '<?php
                    /** @template T */
                    abstract class BaseA {
                        /** @param T $v */
                        abstract public function put(mixed $v): void;
                    }

                    /**
                     * @template-covariant U
                     * @template T of list<U>
                     * @extends BaseA<T>
                     */
                    abstract class ChildBound extends BaseA {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'allowCovariantTemplateInAPseudoMethodReturnAndCallableParam' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     * @method T get()
                     * @method void each(Closure(T): void $f)
                     */
                    final class C {
                        public function __call(string $name, array $arguments) {
                            return null;
                        }
                    }',
            ],
            'allowAnInvariantTemplateInAPseudoMethodParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method void set(T $value)
                     */
                    final class C {
                        public function __call(string $name, array $arguments) {
                            return null;
                        }
                    }',
            ],
            'allowAPseudoMethodParamOfAnUnknownClassOfACovariantClass' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     * @method void set(Missing $value)
                     */
                    final class C {
                        public function __call(string $name, array $arguments) {
                            return null;
                        }
                    }',
            ],
            'allowAPseudoMethodParamOfACovariantTemplateTheClassSuppresses' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     * @method void set(T $value)
                     * @psalm-suppress InvalidTemplateParam
                     */
                    final class C {
                        public function __call(string $name, array $arguments) {
                            return null;
                        }
                    }',
            ],
            'allowAPseudoMethodParamOfAParentTemplateInAChild' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method void set(T $value)
                     */
                    abstract class Base {
                        public function __call(string $name, array $arguments) {
                            return null;
                        }
                    }

                    /**
                     * @template-covariant U
                     * @extends Base<int>
                     */
                    final class Child extends Base {}',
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
            'covariantTemplateInTheClassStringParamOfAMethod' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Factory {
                        /** @param class-string<T> $class */
                        public function register(string $class): void;
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36 - Template param T of Factory is marked covariant and cannot be used here',
            ],
            'covariantTemplateInAnInvariantParamOfAGenericWithACovariantParam' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template-covariant TValue
                     */
                    final class Pair {}

                    /**
                     * @template-covariant TKey
                     */
                    abstract class Collection {
                        /** @return Pair<TKey, int> */
                        abstract public function pair(): Pair;
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantParamUsage' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     */
                    class Covariant {
                        /**
                         * @param T $value
                         */
                        public function set($value): void {}
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantTemplateInTheBoundOfAMethodTemplateAfterACallableParam' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface C {
                        /**
                         * @template U of T
                         * @param Closure(U): void $f
                         * @param U $x
                         */
                        public function put(Closure $f, mixed $x): void;
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:35'
                    . ' - Template param T of C is marked covariant and cannot be used here',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'preventCovariantTemplateInTheBoundOfAMethodTemplateInACallableParam' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface C {
                        /**
                         * @template U of T
                         * @param Closure(U): U $f
                         */
                        public function put(Closure $f): void;
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:35'
                    . ' - Template param T of C is marked covariant and cannot be used here',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'preventCovariantTemplateInAnInvariantArgOfASelfOutType' => [
                'code' => '<?php
                    /** @template T */
                    interface Inv {}
                    /** @template-covariant T */
                    final class C {
                        /** @psalm-self-out self<Inv<T>> */
                        public function wrap(): void {}
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29'
                    . ' - Template param T of C is marked covariant and cannot be used here',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'preventExtendingWithCovariance' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class InvariantFoo
                    {
                        /**
                         * @param T $value
                         */
                        public function set($value): void {}
                    }

                    /**
                     * @template-covariant T
                     * @extends InvariantFoo<T>
                     */
                    class CovariantFoo extends InvariantFoo {}',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventExtendingWithCovarianceNestedInAnInvariantArg' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $v */
                        abstract public function put(mixed $v): void;
                    }

                    /**
                     * @template-covariant T
                     * @extends Base<list<T>>
                     */
                    abstract class Child extends Base {}',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:36 - Cannot extend an invariant template param T into a covariant context',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'preventExtendingWithContravarianceNestedInAnInvariantArg' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $v */
                        abstract public function put(mixed $v): void;
                    }

                    /**
                     * @template-contravariant T
                     * @extends Base<array<string, T>>
                     */
                    abstract class Child extends Base {}',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:36 - Cannot extend an invariant template param T into a contravariant context',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'expectsTemplatedObject' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template-implements ArrayAccess<int,T>
                     */
                    class MyArray implements ArrayAccess, IteratorAggregate {
                        /** @var array<int,T> */
                        private $values = [];
                        public function __construct() {
                            $this->values = [];
                        }

                        /**
                         * @param int $offset
                         * @param T $value
                         */
                        public function offsetSet($offset, $value) {
                            $this->values[$offset] = $value;
                        }
                        /**
                         * @param int $offset
                         * @return T
                         */
                        public function offsetGet($offset) {
                            return $this->values[$offset];
                        }
                        /**
                         * @param int $offset
                         * @return bool
                         */
                        public function offsetExists($offset) {
                            return isset($this->values[$offset]);
                        }
                        /**
                         * @param int $offset
                         */
                        public function offsetUnset($offset) {
                            unset($this->values[$offset]);
                        }

                        public function getIterator() : Traversable {
                            return new ArrayObject($this->values);
                        }
                    }

                    class A {}
                    class AChild extends A {}

                    /** @param IteratorAggregate<int, A> $i */
                    function expectsIteratorAggregateOfA(IteratorAggregate $i) : void {}

                    /** @param MyArray<AChild> $m */
                    function takesMyArrayOfAChild(MyArray $m) : void {
                        expectsIteratorAggregateOfA($m);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'preventGeneratorVariance' => [
                'code' => '<?php
                    class Foo {
                        function a(): void {}
                    }

                    class Bar extends Foo {
                      function b(): void {}
                    }

                    /**
                     * @return Generator<int, Bar, Bar, mixed>
                     */
                    function gen() : Generator {
                      $bar = yield new Bar();
                      $bar->b();
                    }

                    /** @param Generator<int,Bar,Foo,mixed> $gen */
                    function sendFoo(Generator $gen): void {
                      $gen->send(new Foo());
                    }

                    $gen = gen();
                    sendFoo($gen);',
                'error_message' => 'InvalidArgument',
            ],
            'preventCovariantParamMappingToInvariant' => [
                'code' => '<?php
                    /** @template T */
                    class InvariantReference
                    {
                        /** @var T */
                        private $value;

                        /** @param T $value */
                        public function __construct($value)
                        {
                            $this->value = $value;
                        }

                        /** @return T */
                        public function get()
                        {
                            return $this->value;
                        }
                    }

                    /**
                     * @template-covariant T
                     */
                    class C
                    {
                        /** @var InvariantReference<T> */
                        private InvariantReference $reference;

                        /** @param InvariantReference<T> $reference */
                        public function __construct(InvariantReference $reference)
                        {
                            $this->reference = $reference;
                        }

                        /** @return InvariantReference<T> */
                        public function getReference() : InvariantReference
                        {
                            return $this->reference;
                        }
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventExtendingCoreWithCovariantParam' => [
                'code' => '<?php
                    /**
                     * @template-covariant TValue
                     * @template-extends \ArrayObject<int,TValue>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Collection extends \ArrayObject {}',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantTemplateInCallableParamOfCallableParam' => [
                'code' => '<?php
                    /** @template-covariant T */
                    final class C {
                        /** @param Closure(Closure(T): void): void $f */
                        public function nested(Closure $f): void {}
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantTemplateInCallableParamOfInvariantTypeParam' => [
                'code' => '<?php
                    /** @template T */
                    final class Inv {}

                    /** @template-covariant T */
                    final class C {
                        /** @param Inv<Closure(T): void> $f */
                        public function f(Inv $f): void {}
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantTemplateInACovariantParamOfAParam' => [
                'code' => '<?php
                    /** @template-covariant T */
                    final class Box {}

                    /** @template-covariant T */
                    abstract class C {
                        /** @param Box<T> $box */
                        abstract public function put(Box $box): void;
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantTemplateInCallableParamOfReturn' => [
                'code' => '<?php
                    /** @template-covariant T */
                    abstract class C {
                        /** @return Closure(T): void */
                        abstract public function consumer(): Closure;
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantTemplateInCallableParamOfACovariantParamOfReturn' => [
                'code' => '<?php
                    /** @template-covariant T */
                    final class Box {}

                    /** @template-covariant T */
                    abstract class C {
                        /** @return Box<Closure(T): void> */
                        abstract public function consumers(): Box;
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantTemplateInCallableReturnOfParam' => [
                'code' => '<?php
                    /** @template-covariant T */
                    final class C {
                        /** @param Closure(): T $f */
                        public function produce(Closure $f): void {}
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantTemplateInAPseudoMethodParam' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     * @method void set(T $value)
                     */
                    final class C {
                        public function __call(string $name, array $arguments) {
                            return null;
                        }
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantTemplateInACallableReturnOfAPseudoMethodParam' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     * @method void produce(Closure(): T $f)
                     */
                    final class C {
                        public function __call(string $name, array $arguments) {
                            return null;
                        }
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantTemplateInAnInvariantParamOfAGenericInAPseudoMethodParam' => [
                'code' => '<?php
                    /** @template U */
                    final class Box {}

                    /**
                     * @template-covariant T
                     * @method void set(Box<T> $box)
                     */
                    final class C {
                        public function __call(string $name, array $arguments) {
                            return null;
                        }
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantTemplateInAnOverloadOfAPseudoMethod' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     * @method void set(int $index)
                     * @method void set(int $index, T $value)
                     */
                    final class C {
                        public function __call(string $name, array $arguments) {
                            return null;
                        }
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'preventCovariantTemplateInAPseudoMethodParamOfAnInterface' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     * @method void set(T $value)
                     */
                    interface I {}',
                'error_message' => 'InvalidTemplateParam',
            ],
        ];
    }
}
