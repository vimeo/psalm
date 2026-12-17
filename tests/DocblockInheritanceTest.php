<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class DocblockInheritanceTest extends TestCase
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
            'anInheritedParameterTypeBringsTheTemplatesOfTheOverriddenMethod' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $more
                         * @return list<T>
                         */
                        public function wrap($value, array $more): array;
                    }

                    final class Q implements P {
                        /**
                         * @return list<mixed>
                         */
                        #[Override]
                        public function wrap($value, array $more): array {
                            return [$value, ...$more];
                        }
                    }

                    $list = (new Q())->wrap(1, [2]);
                    $closure = (new Q())->wrap(...);
                    $of_closure = $closure("a", []);',
                'assertions' => [
                    '$list' => 'list<mixed>',
                    '$of_closure' => 'list<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'anInheritedParameterTypeBringsTheTemplatesOfTheOverriddenStaticMethod' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $more
                         * @return list<T>
                         */
                        public static function wrap($value, array $more): array;
                    }

                    final class Q implements P {
                        /**
                         * @return list<mixed>
                         */
                        #[Override]
                        public static function wrap($value, array $more): array {
                            return [$value, ...$more];
                        }
                    }

                    $list = Q::wrap(1, [2]);',
                'assertions' => [
                    '$list' => 'list<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'anInheritedParameterTypeBringsTheTemplatesOfTheMethodOverriddenByATrait' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $more
                         * @return list<T>
                         */
                        public function wrap($value, array $more): array;
                    }

                    trait Wraps {
                        /** @return list<mixed> */
                        public function wrap($value, array $more): array {
                            return [$value, ...$more];
                        }
                    }

                    class Q implements P {
                        use Wraps;
                    }

                    final class R extends Q {}

                    $list = (new R())->wrap(1, [2]);',
                'assertions' => [
                    '$list' => 'list<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'anInheritedParameterTypeBringsTheTemplatesBoundedByThoseOfTheClass' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    /** @template C of object */
                    abstract class P {
                        /**
                         * @template T of C
                         * @param C $object
                         * @param T $other
                         * @return C
                         */
                        abstract public function pick(object $object, object $other): object;
                    }

                    /**
                     * @template D of object
                     * @extends P<D>
                     */
                    class Q extends P {
                        /** @return D */
                        #[Override]
                        public function pick(object $object, object $other): object {
                            return $other;
                        }
                    }

                    /** @param Q<A> $q */
                    function pick(Q $q): void {
                        $picked = $q->pick(new A(), new B());
                        /** @psalm-check-type-exact $picked = A */
                        echo $picked::class;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aByReferenceParameterInheritsItsTypeWithTheTemplatesOfTheOverriddenMethod' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param array<array-key, T> $array
                         * @param-out list<T> $array
                         */
                        public function listOf(array &$array): void;
                    }

                    final class Q implements P {
                        /** @return void */
                        #[Override]
                        public function listOf(array &$array): void {
                            $array = array_values($array);
                        }
                    }

                    $array = ["a" => 1];
                    (new Q())->listOf($array);',
                'assertions' => [
                    '$array===' => 'list<1>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'theParameterOfAnOverrideOfAnOverrideInheritsItsTypeWithTheTemplatesOfTheFirstMethod' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param array<array-key, T> $array
                         * @param-out list<T> $array
                         */
                        public function listOf(array &$array): void;
                    }

                    class Q implements P {
                        /** @return void */
                        #[Override]
                        public function listOf(array &$array): void {
                            $array = array_values($array);
                        }
                    }

                    final class R extends Q {
                        /** @return void */
                        #[Override]
                        public function listOf(array &$array): void {
                            $array = array_values($array);
                        }
                    }

                    trait Lists {
                        /** @return void */
                        public function listOf(array &$array): void {
                            $array = array_values($array);
                        }
                    }

                    final class S implements P {
                        use Lists;
                    }

                    $array = ["a" => 1];
                    (new R())->listOf($array);
                    $ofTrait = ["a" => 2];
                    (new S())->listOf($ofTrait);',
                'assertions' => [
                    '$array===' => 'list<1>',
                    '$ofTrait===' => 'list<2>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aMethodWithoutDocblockInheritsTheTypeOfItsByReferenceParameter' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param-out list<T> $value
                         * @return T
                         */
                        public function wrap(&$value);
                    }

                    final class Q implements P {
                        #[Override]
                        public function wrap(&$value) {
                            $result = $value;
                            $value = [$value];
                            return $result;
                        }
                    }

                    $value = 1;
                    $result = (new Q())->wrap($value);',
                'assertions' => [
                    '$value===' => 'list<1>',
                    '$result===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'theInheritedReturnTypeHasTheTemplateTheOverrideRedeclares' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $list
                         * @return T
                         */
                        public function first($value, array $list);
                    }

                    final class AllParams implements P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $list
                         */
                        #[Override]
                        public function first($value, array $list) {
                            return $value;
                        }
                    }

                    final class OneParam implements P {
                        /**
                         * @template T
                         * @param T $value
                         */
                        #[Override]
                        public function first($value, array $list) {
                            return $value;
                        }
                    }

                    final class OtherParam implements P {
                        /** @param list<mixed> $list */
                        #[Override]
                        public function first($value, array $list) {
                            return $value;
                        }
                    }

                    $all = (new AllParams())->first("a", [1]);
                    $one = (new OneParam())->first("a", [1]);
                    $other = (new OtherParam())->first("a", [1]);',
                'assertions' => [
                    '$all===' => "'a'|1",
                    '$one===' => "'a'|1",
                    '$other===' => "'a'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aConditionalReturnTypeOnAParameterOfATemplateOfTheMethod' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T as bool
                         * @param T $many
                         * @return (T is true ? string : array)
                         */
                        public function find(bool $many = true);
                    }

                    final class Q implements P {
                        /** @return ($many is true ? string : list<string>) */
                        #[Override]
                        public function find(bool $many = true): string|array {
                            return $many ? "a" : ["a"];
                        }
                    }

                    final class R implements P {
                        /**
                         * @template T as bool
                         * @param T $many
                         * @return ($many is true ? string : list<string>)
                         */
                        #[Override]
                        public function find(bool $many = true): string|array {
                            return $many ? "a" : ["a"];
                        }
                    }

                    $q = (new Q())->find(false);
                    $r = (new R())->find(false);',
                'assertions' => [
                    '$q===' => 'list<string>',
                    '$r===' => 'list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateIsTheOneOfTheInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    interface P {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function make(string $class): object;
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @return T
                         */
                        #[Override]
                        public function make(string $class): object {
                            return $this->make($class);
                        }
                    }

                    $a = (new Q())->make(A::class);
                    $b = (new Q())->make(B::class);',
                'assertions' => [
                    '$a===' => 'A',
                    '$b===' => 'B',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateWithAWiderBoundIsTheOneOfTheInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    interface P {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function make(string $class): object;
                    }

                    final class Q implements P {
                        /**
                         * @template T
                         * @return T
                         */
                        #[Override]
                        public function make(string $class): object {
                            return $this->make($class);
                        }
                    }

                    $b = (new Q())->make(B::class);',
                'assertions' => [
                    '$b===' => 'B',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateIsTheOneOfTheParametersTheOverrideDocumentsToo' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $more
                         * @return list<T>
                         */
                        public function wrap($value, array $more): array;
                    }

                    final class Q implements P {
                        /**
                         * @template T
                         * @param T $value
                         * @return list<T>
                         */
                        #[Override]
                        public function wrap($value, array $more): array {
                            return [$value, ...$more];
                        }
                    }

                    $list = (new Q())->wrap(1, [2]);',
                'assertions' => [
                    '$list===' => 'list<1|2>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'theClosureOfAMethodWithARedeclaredTemplateInfersIt' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $more
                         * @return list<T>
                         */
                        public function wrap($value, array $more): array;
                    }

                    final class Q implements P {
                        /**
                         * @template T
                         * @return list<T>
                         */
                        #[Override]
                        public function wrap($value, array $more): array {
                            return [$value, ...$more];
                        }
                    }

                    $closure = (new Q())->wrap(...);
                    $list = $closure(1, [2]);',
                'assertions' => [
                    '$list===' => 'list<1|2>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateBoundedByAnotherIsTheOneOfTheInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    interface P {
                        /**
                         * @template T of object
                         * @template U of T
                         * @param Box<T> $box
                         * @param U $object
                         * @return U
                         */
                        public function put(Box $box, object $object): object;
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @template U of T
                         * @return U
                         */
                        #[Override]
                        public function put(Box $box, object $object): object {
                            return $object;
                        }
                    }

                    $b = (new Q())->put(new Box(new A()), new B());',
                'assertions' => [
                    '$b===' => 'B',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateDocumentedForAnotherParameterIsNotTheOneOfTheInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    interface P {
                        /**
                         * @template T of object
                         * @template U of object
                         * @param Box<U> $first
                         * @param Box<T> $second
                         */
                        public function put(Box $first, Box $second): void;
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @param Box<T> $first
                         * @return void
                         */
                        #[Override]
                        public function put(Box $first, Box $second): void {}
                    }

                    (new Q())->put(new Box(new A()), new Box(new B()));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritParentReturnDocbblock' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @return int[]
                         */
                        public function doFoo() {
                            return [1, 2, 3];
                        }
                    }

                    class Bar extends Foo {
                        public function doFoo(): array {
                            return [4, 5, 6];
                        }
                    }

                    $b = (new Bar)->doFoo();',
                'assertions' => [
                    '$b' => 'array<array-key, int>',
                ],
            ],
            'inheritedSelfAnnotation' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @param self $i
                         * @return self
                         */
                        function foo(self $i) : self;
                    }

                    class C implements I {
                        public function foo(I $i) : I {
                            return $i;
                        }
                    }

                    function takeI(I $i) : I {
                        return (new C)->foo($i);
                    }',
            ],
            'inheritTwice' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @return string[]
                         */
                        public function aa() {
                            return [];
                        }
                    }

                    class Bar extends Foo {
                        public function aa() {
                            return [];
                        }
                    }

                    class Baz extends Bar {
                        public function aa() {
                            return [];
                        }
                    }',
            ],
            'inheritTwiceWithArrayType' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @return string[]
                         */
                        public function aa() : array {
                            return [];
                        }
                    }

                    class Bar extends Foo {
                        public function aa() : array {
                            return [];
                        }
                    }

                    class Baz extends Bar {
                        public function aa() : array {
                            return [];
                        }
                    }',
            ],
            'inheritCorrectReturnTypeOnInterface' => [
                'code' => '<?php
                    interface A {
                        /**
                         * @return A
                         */
                        public function map(): A;
                    }

                    interface B extends A {
                        /**
                         * @return B
                         */
                        public function map(): A;
                    }

                    function takesB(B $f) : B {
                        return $f->map();
                    }',
            ],
            'inheritCorrectReturnTypeOnClass' => [
                'code' => '<?php
                    interface A {
                        /**
                         * @return A
                         */
                        public function map(): A;
                    }

                    interface B extends A {
                        /**
                         * @return B
                         */
                        public function map(): A;
                    }

                    class F implements B {
                        public function map(): A {
                            return new F();
                        }
                    }

                    function takesF(F $f) : B {
                        return $f->map();
                    }',
            ],
            'inheritCorrectParamOnTypeChange' => [
                'code' => '<?php
                    class A
                    {
                        /** @param array<int, int>|int $className */
                        public function a(array|int $className): int
                        {
                            return 0;
                        }
                    }

                    class B extends A
                    {
                        /** @param array<int, int>|int|bool $className */
                        public function a(array|int|bool $className): int
                        {
                            return 0;
                        }
                    }

                    print_r((new A)->a(1));
                    print_r((new B)->a(true));
                    ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedReturnTemplateUsedByNoParamIsResolved' => [
                'code' => '<?php
                    class P {
                        /**
                         * @template T
                         * @param positive-int $n
                         * @return list<T>
                         */
                        public function empty(int $n): array { return []; }
                    }

                    final class C extends P {
                        /** @param int $n */
                        public function empty(int $n): array { return []; }
                    }

                    $c = (new C)->empty(1);',
                'assertions' => [
                    '$c===' => 'array<never, never>',
                ],
            ],
            'inheritParentTemplateParamNextToOverrideTemplates' => [
                'code' => '<?php
                    class P {
                        /**
                         * @template T
                         * @param T $a
                         * @param int $b
                         * @return T
                         */
                        public function f($a, $b) { return $a; }
                    }

                    final class C extends P {
                        /**
                         * @template U of int
                         * @param U $b
                         */
                        public function f($a, $b) { return $a; }
                    }

                    $r = (new C)->f("s", 1);',
                'assertions' => [
                    '$r===' => '\'s\'',
                ],
            ],
            'returnUsingTemplateOfRedocumentedParamNotInherited' => [
                'code' => '<?php
                    abstract class Container {
                        /**
                         * @template T of object
                         * @param class-string<T> $id
                         * @return T
                         */
                        abstract public function make(string $id): object;
                    }

                    final class MyContainer extends Container {
                        /** @param string $id service id or class name */
                        public function make(string $id): object { return new stdClass(); }
                    }

                    $x = (new MyContainer)->make(stdClass::class);',
                'assertions' => [
                    '$x===' => 'object',
                ],
                'ignored_issues' => ['ImplementedReturnTypeMismatch'],
            ],
            'inheritParentTemplateParamsWithoutOwnTemplates' => [
                'code' => '<?php
                    class P {
                        /**
                         * @template T
                         * @param T $a
                         * @param list<T> $b
                         * @return T
                         */
                        public function f($a, array $b, int $c) { return $a; }
                    }

                    final class C extends P {
                        /** @param int $c */
                        public function f($a, array $b, int $c) { return $a; }
                    }

                    $r = (new C)->f(1, [2], 3);',
                'assertions' => [
                    '$r===' => '1|2',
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
            'anOverrideMayNotWriteAnotherClassThanTheTemplateOfTheInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    interface P {
                        /**
                         * @template T of object
                         * @param Box<T> $box
                         */
                        public function write(Box $box): void;
                    }

                    final class Q implements P {
                        /**
                         * @return void
                         */
                        #[Override]
                        public function write(Box $box): void {
                            $box->value = new B();
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anOverrideMayNotWriteAnotherClassThanTheTemplateItRedeclares' => [
                'code' => '<?php
                    class A {}

                    final class B {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    interface P {
                        /**
                         * @template T of object
                         * @param Box<T> $box
                         */
                        public function write(Box $box): void;
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @return void
                         */
                        #[Override]
                        public function write(Box $box): void {
                            $box->value = new B();
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anOverrideMayNotCallACallableOfTheTemplateOfTheInheritedParameterTypeWithAnotherType' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param list<T> $list
                         * @param callable(T): bool $callback
                         * @return list<T>
                         */
                        public function filter(array $list, callable $callback): array;
                    }

                    final class Q implements P {
                        /** @return list<mixed> */
                        #[Override]
                        public function filter(array $list, callable $callback): array {
                            return $callback("a") ? $list : [];
                        }
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aCallableOfTheTemplateOfAnInheritedParameterTypeIsComparedWithTheOtherArguments' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param list<T> $list
                         * @param callable(T): bool $callback
                         * @return list<T>
                         */
                        public function filter(array $list, callable $callback): array;
                    }

                    final class Q implements P {
                        /** @return list<mixed> */
                        #[Override]
                        public function filter(array $list, callable $callback): array {
                            return array_values(array_filter($list, $callback));
                        }
                    }

                    (new Q())->filter([1, 2], fn(string $x): bool => $x !== "");',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:47 - Argument 2 of Q::filter expects callable',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anArgumentOutsideTheBoundOfTheTemplateOfAnInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B {}

                    interface P {
                        /**
                         * @template T of A
                         * @param T $value
                         * @param list<T> $more
                         */
                        public function wrap($value, array $more): void;
                    }

                    final class Q implements P {
                        /** @return void */
                        #[Override]
                        public function wrap($value, array $more): void {}
                    }

                    (new Q())->wrap(new B(), []);',
                'error_message' => 'expects A, but B provided',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anOverrideMayNotWriteAnotherTypeToTheByReferenceParameterOfTheInheritedType' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param array<array-key, T> $array
                         */
                        public function add(array &$array): void;
                    }

                    final class Q implements P {
                        /** @return void */
                        #[Override]
                        public function add(array &$array): void {
                            $array[] = "a";
                        }
                    }

                    $array = [1];
                    (new Q())->add($array);',
                'error_message' => 'ReferenceConstraintViolation',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anOverrideMayNotWriteAnotherTypeThanTheOneTheOverriddenMethodLeavesInTheParameter' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param array<array-key, T> $array
                         * @param-out list<T> $array
                         */
                        public function add(array &$array): void;
                    }

                    final class Q implements P {
                        /** @return void */
                        #[Override]
                        public function add(array &$array): void {
                            $array[] = "a";
                        }
                    }

                    $array = [1];
                    (new Q())->add($array);',
                'error_message' => 'ReferenceConstraintViolation',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateWithANarrowerBoundNarrowsTheInheritedParameterType' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    interface P {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function make(string $class): object;
                    }

                    final class Q implements P {
                        /**
                         * @template T of A
                         * @return T
                         */
                        #[Override]
                        public function make(string $class): object {
                            return $this->make($class);
                        }
                    }',
                'error_message' => 'MoreSpecificImplementedParamType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aRedeclaredTemplateDoesNotMakeTheCodeAfterACallUnreachable' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    interface P {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function make(string $class): object;
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @return T
                         */
                        #[Override]
                        public function make(string $class): object {
                            return $this->make($class);
                        }
                    }

                    (new Q())->make(A::class);
                    strlen(1.5);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'anOverrideReturningAnotherTypeThanTheTemplateItRedeclares' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {}

                    interface P {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function make(string $class): object;
                    }

                    final class Q implements P {
                        /**
                         * @template T of object
                         * @return T
                         */
                        #[Override]
                        public function make(string $class): object {
                            return new B();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aTemplateTheOverrideDoesNotDeclareIsNotInItsDocblock' => [
                'code' => '<?php
                    interface P {
                        /**
                         * @template T
                         * @param T $value
                         * @param list<T> $more
                         * @return list<T>
                         */
                        public function wrap($value, array $more): array;
                    }

                    final class Q implements P {
                        /**
                         * @return list<T>
                         */
                        #[Override]
                        public function wrap($value, array $more): array {
                            return [$value, ...$more];
                        }
                    }',
                'error_message' => 'UndefinedDocblockClass',
                'error_levels' => ['ImplementedReturnTypeMismatch'],
                'php_version' => '8.3',
            ],
            'automaticInheritDoc' => [
                'code' => '<?php
                    class Y {
                        /**
                         * @param string[] $arr
                         */
                        public function boo(array $arr) : void {}
                    }

                    class X extends Y {
                        public function boo(array $arr) : void {}
                    }

                    (new X())->boo([1, 2]);',
                'error_message' => 'InvalidArgument',
            ],
            'codeAfterCallReturningTemplateOfRedocumentedParamIsAnalyzed' => [
                'code' => '<?php
                    abstract class Container {
                        /**
                         * @template T of object
                         * @param class-string<T> $id
                         * @return T
                         */
                        abstract public function make(string $id): object;
                    }

                    final class MyContainer extends Container {
                        /** @param string $id service id or class name */
                        public function make(string $id): object { return new stdClass(); }
                    }

                    function test(MyContainer $c): void {
                        $c->make(stdClass::class);
                        echo strlen([]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:37',
                'error_levels' => ['ImplementedReturnTypeMismatch'],
            ],
            'codeAfterCallsReturningTemplateOfRedocumentedParamIsAnalyzedWithoutNativeReturn' => [
                'code' => '<?php
                    abstract class Container {
                        /**
                         * @template T of object
                         * @param class-string<T> $id
                         * @param array<string, mixed> $options
                         * @return T
                         */
                        abstract public function make($id, array $options = []);

                        /**
                         * @template T
                         * @param callable(): T $factory
                         * @param positive-int $n
                         * @return T
                         */
                        abstract public function call(callable $factory, int $n);
                    }

                    final class MyContainer extends Container {
                        /** @param string $id service id or class name */
                        public function make($id, array $options = []) { throw new RuntimeException(); }

                        /** @param callable $factory */
                        public function call(callable $factory, int $n) { throw new RuntimeException(); }
                    }

                    function test(MyContainer $c): void {
                        $c->make(stdClass::class);
                        $c->call(fn() => 1, 1);
                        echo strlen([]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:31:37',
            ],
        ];
    }
}
