<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class AsymmetricVisibilityTest extends TestCase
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
            'privateSetWrittenInsideClass' => [
                'code' => '<?php
                    final class A {
                        public private(set) string $foo = "a";

                        public function set(string $s): void {
                            $this->foo = $s;
                        }
                    }

                    $a = new A();
                    $a->set("b");
                    echo $a->foo;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'privateSetCompoundAndArrayWritesInsideClass' => [
                'code' => '<?php
                    final class A {
                        public private(set) string $foo = "a";
                        public private(set) int $count = 0;
                        /** @var list<int> */
                        public private(set) array $items = [];

                        public function mutate(): void {
                            $this->foo .= "b";
                            $this->count++;
                            $this->items[] = 1;
                        }
                    }

                    $a = new A();
                    $a->mutate();
                    echo $a->foo;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'protectedSetWrittenFromChild' => [
                'code' => '<?php
                    class A {
                        public protected(set) int $foo = 1;
                    }

                    final class B extends A {
                        public function bump(): void {
                            $this->foo = 2;
                        }
                    }

                    $b = new B();
                    $b->bump();
                    echo $b->foo;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'protectedSetWrittenFromParentOnChildInstance' => [
                'code' => '<?php
                    class A {
                        public protected(set) int $foo = 1;

                        public function set(B $b): void {
                            $b->foo = 2;
                        }
                    }

                    final class B extends A {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'privateSetPromotedProperty' => [
                'code' => '<?php
                    final class A {
                        public function __construct(
                            public private(set) string $foo,
                            public protected(set) int $bar = 1,
                        ) {}
                    }

                    $a = new A("x");
                    echo $a->foo;
                    echo $a->bar;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'privateSetReadonlySetInConstructor' => [
                'code' => '<?php
                    final class A {
                        public private(set) readonly string $foo;

                        public function __construct() {
                            $this->foo = "a";
                        }
                    }

                    echo (new A())->foo;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'explicitPublicSet' => [
                'code' => '<?php
                    final class A {
                        public public(set) string $foo = "a";
                    }

                    $a = new A();
                    $a->foo = "b";
                    echo $a->foo;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'privateSetInTraitWrittenByUsingClass' => [
                'code' => '<?php
                    trait T {
                        public private(set) string $foo = "a";
                    }

                    final class A {
                        use T;

                        public function set(): void {
                            $this->foo = "b";
                        }
                    }

                    echo (new A())->foo;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'overrideWithWiderSetVisibility' => [
                'code' => '<?php
                    class A {
                        public protected(set) int $foo = 1;
                    }

                    final class B extends A {
                        public int $foo = 2;
                    }

                    $b = new B();
                    $b->foo = 3;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'inheritAbstractPropertyImplementedWithoutItsSetHook' => [
                'code' => '<?php
                    abstract class A {
                        abstract public int $foo { get; set; }
                    }

                    abstract class B extends A {
                        public int $foo {
                            get => 1;
                        }
                    }

                    final class C extends B {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'implementGetOnlyAbstractPropertyWithNarrowerSetVisibility' => [
                'code' => '<?php
                    abstract class A {
                        abstract public int $foo { get; }
                    }

                    final class B extends A {
                        public protected(set) int $foo = 2;
                    }

                    final class C extends A {
                        public private(set) int $foo = 2;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'unsetPrivateSetInsideClass' => [
                'code' => '<?php
                    final class A {
                        public private(set) ?string $foo = "a";

                        public function clear(): void {
                            unset($this->foo);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'finalPropertyNotOverridden' => [
                'code' => '<?php
                    class A {
                        final public string $foo = "a";
                    }

                    final class B extends A {
                        public function get(): string {
                            return $this->foo;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'reflectionPropertySetVisibilityMethods' => [
                'code' => '<?php
                    final class A {
                        public private(set) string $foo = "a";
                    }

                    $p = new ReflectionProperty(A::class, "foo");
                    $a = $p->isPrivateSet();
                    $b = $p->isProtectedSet();
                    $c = $p->isPublicSet();',
                'assertions' => [
                    '$a' => 'bool',
                    '$b' => 'bool',
                    '$c' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'staticPrivateSetWrittenInsideClassOnPhp85' => [
                'code' => '<?php
                    final class A {
                        public private(set) static ?string $model = null;

                        /** @var array<int, int> */
                        public private(set) static array $list = [];

                        public static function set(string $model): void {
                            self::$model = $model;
                            self::$list[] = 1;
                            sort(self::$list);
                            unset(self::$list[0]);
                        }
                    }

                    A::set("b");
                    echo A::$model ?? "";',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'staticPrivateSetObjectUnsetOffsetFromOutsideOnPhp85' => [
                'code' => '<?php
                    final class A {
                        /** @var ArrayObject<int, int> */
                        public private(set) static ArrayObject $list;

                        public static function init(): void {
                            self::$list = new ArrayObject([1]);
                        }
                    }

                    A::init();
                    unset(A::$list[0]);
                    echo count(A::$list);
                    unset(A::$list[1]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'staticPrivateSetNamingWhatIsUnsetOnPhp85' => [
                'code' => '<?php
                    final class Items {
                        /** @var array<int, int> */
                        public static array $list = [1];
                        /** @var array<int, int> */
                        public array $own = [1];
                    }

                    final class Registry {
                        /** @var class-string<Items> */
                        public private(set) static string $class = Items::class;
                        public private(set) static string $name = "list";
                        /** @var "own" */
                        public private(set) static string $own = "own";
                    }

                    unset(Registry::$class::$list[0]);
                    unset(Registry::$class::$list[1]);
                    unset(Items::${Registry::$name}[0]);
                    unset(Items::${Registry::$name}[1]);
                    $items = new Items();
                    unset($items->{Registry::$own}[0]);
                    unset($items->{Registry::$own}[1]);',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedArrayOffset'],
                'php_version' => '8.5',
            ],
            'privateStaticInTraitPassedByReference' => [
                'code' => '<?php
                    trait Registry {
                        /** @var list<int> */
                        private static array $queue = [];

                        public static function push(int $i): void {
                            self::$queue[] = $i;
                            sort(self::$queue);
                        }
                    }

                    final class C { use Registry; }
                    C::push(1);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'staticProtectedSetWrittenFromChildOnPhp85' => [
                'code' => '<?php
                    abstract class A {
                        public protected(set) static int $count = 0;
                    }

                    final class B extends A {
                        public static function bump(): void {
                            self::$count++;
                            parent::$count += 2;
                        }
                    }

                    B::bump();
                    echo A::$count;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'promotedReadonlyWithPublicSet' => [
                'code' => '<?php
                    final class A {
                        public function __construct(
                            public public(set) readonly string $name,
                        ) {}
                    }

                    echo (new A("x"))->name;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'readonlyWithPublicSetInitialisedFromOutside' => [
                'code' => '<?php
                    final class A {
                        public public(set) readonly string $name;
                    }

                    final class Hydrator {
                        public function hydrate(A $a): void {
                            $a->name = "x";
                        }
                    }

                    $a = new A();
                    $a->name = "x";',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor', 'PropertyNotSetInConstructor'],
                'php_version' => '8.4',
            ],
            'readonlyWithPublicSetInitialisedInAnyMethod' => [
                'code' => '<?php
                    final class A {
                        public public(set) readonly string $name;

                        public function init(): void {
                            $this->name = "x";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor', 'PropertyNotSetInConstructor'],
                'php_version' => '8.4',
            ],
            'readonlyClassPropertyWithPublicSetInitialisedFromOutside' => [
                'code' => '<?php
                    final readonly class A {
                        public public(set) string $name;

                        public function __construct(
                            public public(set) int $id = 0,
                        ) {}
                    }

                    $a = new A();
                    $a->name = "x";',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor', 'PropertyNotSetInConstructor'],
                'php_version' => '8.4',
            ],
            'redeclaredReadonlyWithPublicSetInitialisedFromOutside' => [
                'code' => '<?php
                    abstract class P {
                        public readonly int $v;
                    }

                    final class C extends P {
                        public public(set) readonly int $v;
                    }

                    $c = new C();
                    $c->v = 3;',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor', 'PropertyNotSetInConstructor'],
                'php_version' => '8.4',
            ],
            'readonlyWithPublicSetConstrainsTemplateAfterConstruction' => [
                'code' => '<?php
                    /** @template T of int|string */
                    final class Box {
                        /** @var T */
                        public public(set) readonly int|string $value;

                        /** @param T $first */
                        public function __construct(private int|string $first) {}
                    }

                    $box = new Box(1);
                    $box->value = "two";',
                'assertions' => ['$box===' => 'Box<`_0:\'two\'|1>'],
                'ignored_issues' => ['MissingConstructor', 'PropertyNotSetInConstructor'],
                'php_version' => '8.4',
            ],
            'readonlyWithPublicSetCoalesceAssignedFromOutside' => [
                'code' => '<?php
                    final class A {
                        public public(set) readonly ?string $name;
                    }

                    $a = new A();
                    $a->name ??= "x";',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor'],
                'php_version' => '8.4',
            ],
            'promotedReadonlyWithPublicSetPinsTemplateAtConstruction' => [
                'code' => '<?php
                    /** @template T of int|string */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public public(set) readonly int|string $value) {}
                    }

                    $box = new Box(1);',
                'assertions' => ['$box===' => 'Box<1>'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'readonlyWithPublicSetUnsetOrDestructuredFromOutside' => [
                'code' => '<?php
                    final class A {
                        public public(set) readonly string $name;
                    }

                    $a = new A();
                    unset($a->name);
                    [$a->name] = ["x"];',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor'],
                'php_version' => '8.4',
            ],
            'immutableChildRedeclaresReadonlyWithPublicSet' => [
                'code' => '<?php
                    abstract class P {
                        public public(set) readonly int $v;
                    }

                    /** @psalm-immutable */
                    final class C extends P {
                        public public(set) readonly int $v;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor', 'MutableDependency'],
                'php_version' => '8.4',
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
            'privateSetWrittenFromOutside' => [
                'code' => '<?php
                    final class A {
                        public private(set) string $foo = "a";
                    }

                    $a = new A();
                    $a->foo = "b";',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:21 - '
                    . 'Cannot modify private(set) property A::$foo',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'privateSetWrittenFromChild' => [
                'code' => '<?php
                    class A {
                        public private(set) string $foo = "a";
                    }

                    final class B extends A {
                        public function set(): void {
                            $this->foo = "b";
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - '
                    . 'Cannot modify private(set) property B::$foo from context B',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'protectedSetWrittenFromOutside' => [
                'code' => '<?php
                    final class A {
                        public protected(set) int $foo = 1;
                    }

                    $a = new A();
                    $a->foo = 2;',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:21 - '
                    . 'Cannot modify protected(set) property A::$foo',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'protectedSetWrittenFromUnrelatedClass' => [
                'code' => '<?php
                    final class A {
                        public protected(set) int $foo = 1;
                    }

                    final class C {
                        public function set(A $a): void {
                            $a->foo = 2;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - '
                    . 'Cannot modify protected(set) property A::$foo from context C',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'privateSetCompoundAssignmentFromOutside' => [
                'code' => '<?php
                    final class A {
                        public private(set) string $foo = "a";
                    }

                    $a = new A();
                    $a->foo .= "b";',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'privateSetIncrementFromOutside' => [
                'code' => '<?php
                    final class A {
                        public private(set) int $foo = 1;
                    }

                    $a = new A();
                    $a->foo++;',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'privateSetArrayPushFromOutside' => [
                'code' => '<?php
                    final class A {
                        /** @var list<int> */
                        public private(set) array $foo = [];
                    }

                    $a = new A();
                    $a->foo[] = 1;',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'privateSetUnsetFromOutside' => [
                'code' => '<?php
                    final class A {
                        public private(set) ?string $foo = "a";
                    }

                    $a = new A();
                    unset($a->foo);',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'privateSetPromotedPropertyWrittenFromOutside' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public private(set) string $foo) {}
                    }

                    $a = new A("a");
                    $a->foo = "b";',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'privateSetReadonlyWrittenFromChildConstructor' => [
                'code' => '<?php
                    class A {
                        public private(set) readonly string $foo;

                        public function __construct() {
                            $this->foo = "a";
                        }
                    }

                    final class B extends A {
                        public function __construct() {
                            $this->foo = "b";
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'overrideWithNarrowerSetVisibility' => [
                'code' => '<?php
                    class A {
                        public protected(set) int $foo = 1;
                    }

                    final class B extends A {
                        public private(set) int $foo = 2;
                    }',
                'error_message' => 'OverriddenPropertyAccess',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'implementAbstractPropertyWithSetHookAsReadonly' => [
                'code' => '<?php
                    abstract class A {
                        abstract public int $foo { get; set; }
                    }

                    final class B extends A {
                        public function __construct(public readonly int $foo) {}
                    }',
                'error_message' => 'Property B::$foo is readonly',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'implementAbstractPropertyWithSetHookAsPublicSetReadonlyInImmutableClass' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    abstract class A {
                        abstract public int $foo { get; set; }
                    }

                    /** @psalm-immutable */
                    final class B extends A {
                        public function __construct(public public(set) readonly int $foo) {}
                    }',
                'error_message' => 'Property B::$foo does not implement the set hook of A::$foo',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'implementAbstractPropertyWithoutItsSetHook' => [
                'code' => '<?php
                    abstract class A {
                        abstract public int $foo { get => 1; set; }
                    }

                    final class B extends A {
                        public int $foo {
                            get => 2;
                        }
                    }',
                'error_message' => 'Property B::$foo does not implement the set hook of A::$foo',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'overrideImplicitlyFinalPrivateSetProperty' => [
                'code' => '<?php
                    class A {
                        public private(set) int $foo = 1;
                    }

                    final class B extends A {
                        public int $foo = 2;
                    }',
                'error_message' => 'OverriddenFinalProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'overrideExplicitlyFinalProperty' => [
                'code' => '<?php
                    class A {
                        final public int $foo = 1;
                    }

                    final class B extends A {
                        public int $foo = 2;
                    }',
                'error_message' => 'OverriddenFinalProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'asymmetricVisibilityRequiresType' => [
                'code' => '<?php
                    final class A {
                        public private(set) $foo;
                    }',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'asymmetricVisibilityOnStaticPropertyBeforePhp85' => [
                'code' => '<?php
                    final class A {
                        public static private(set) int $foo = 1;
                    }',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - '
                    . 'Asymmetric visibility on static properties is only available in PHP 8.5 and later, '
                    . 'but A::$foo uses it',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'staticPrivateSetWrittenFromOutsideOnPhp85' => [
                'code' => '<?php
                    final class A {
                        public private(set) static ?string $model = null;
                    }

                    A::$model = "b";',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21 - '
                    . 'Cannot modify private(set) property A::$model',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'staticProtectedSetIncrementFromOutsideOnPhp85' => [
                'code' => '<?php
                    final class A {
                        public protected(set) static int $count = 0;
                    }

                    A::$count++;',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'staticPrivateSetArrayPushFromOutsideOnPhp85' => [
                'code' => '<?php
                    final class A {
                        /** @var list<int> */
                        public private(set) static array $list = [];
                    }

                    A::$list[] = 1;',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'staticPrivateSetPassedByReferenceFromOutsideOnPhp85' => [
                'code' => '<?php
                    final class A {
                        /** @var list<int> */
                        public private(set) static array $list = [];
                    }

                    sort(A::$list);',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'staticPrivateSetUnsetElementFromOutsideOnPhp85' => [
                'code' => '<?php
                    final class A {
                        /** @var array<int, int> */
                        public private(set) static array $list = [];
                    }

                    unset(A::$list[0]);',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'staticPrivateSetUnsetElementFromOutsideAfterAReadOnPhp85' => [
                'code' => '<?php
                    final class A {
                        /** @var array<int, int> */
                        public private(set) static array $list = [];
                    }

                    echo count(A::$list);
                    unset(A::$list[0]);',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'setVisibilityWiderThanGetVisibility' => [
                'code' => '<?php
                    final class A {
                        protected public(set) int $foo = 1;
                    }',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'readonlyWithWiderPublicSet' => [
                'code' => '<?php
                    final class A {
                        protected public(set) readonly int $foo;
                    }',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'readonlyWithoutPublicSetWrittenFromOutside' => [
                'code' => '<?php
                    final class A {
                        public readonly string $name;
                    }

                    $a = new A();
                    $a->name = "x";',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:21 - A::$name is marked readonly',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'readonlyWithPublicSetInitialisedInMutationFreeMethod' => [
                'code' => '<?php
                    final class A {
                        public public(set) readonly string $name;

                        /** @psalm-mutation-free */
                        public function init(): void {
                            $this->name = "x";
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => ['MissingConstructor'],
                'php_version' => '8.4',
            ],
            'readonlyWithPublicSetPassedByReference' => [
                'code' => '<?php
                    final class A {
                        public public(set) readonly string $name;
                    }

                    function fill(string &$s): void {
                        $s = "x";
                    }

                    $a = new A();
                    fill($a->name);',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:26 - A::$name is marked readonly',
                'error_levels' => ['MissingConstructor'],
                'php_version' => '8.4',
            ],
            'readonlyWithPublicSetElementAppended' => [
                'code' => '<?php
                    final class A {
                        /** @var list<int> */
                        public public(set) readonly array $list;
                    }

                    $a = new A();
                    $a->list[] = 1;',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:21 - A::$list is marked readonly',
                'error_levels' => ['MissingConstructor'],
                'php_version' => '8.4',
            ],
            'readonlyWithPublicSetElementUnset' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, int> */
                        public public(set) readonly array $map;
                    }

                    $a = new A();
                    unset($a->map["k"]);',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:27 - A::$map is marked readonly',
                'error_levels' => ['MissingConstructor'],
                'php_version' => '8.4',
            ],
            'immutableReadonlyWithPublicSetWrittenFromOutside' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class A {
                        public public(set) readonly string $name;
                    }

                    $a = new A();
                    $a->name = "x";',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:21 - A::$name is marked readonly',
                'error_levels' => ['MissingConstructor'],
                'php_version' => '8.4',
            ],
            'readonlyRedeclaredWithoutPublicSet' => [
                'code' => '<?php
                    abstract class P {
                        public public(set) readonly int $v;
                    }

                    final class C extends P {
                        public readonly int $v;
                    }',
                'error_message' => 'OverriddenPropertyAccess',
                'error_levels' => ['MissingConstructor'],
                'php_version' => '8.4',
            ],
            'readonlyWithPublicSetIncrementedFromOutside' => [
                'code' => '<?php
                    final class A {
                        public public(set) readonly int $count;
                    }

                    $a = new A();
                    $a->count++;',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:21 - A::$count is marked readonly',
                'error_levels' => ['MissingConstructor'],
                'php_version' => '8.4',
            ],
            'readonlyWithPublicSetConcatenatedFromOutside' => [
                'code' => '<?php
                    final class A {
                        public public(set) readonly string $name;
                    }

                    $a = new A();
                    $a->name .= "x";',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:21 - A::$name is marked readonly',
                'error_levels' => ['MissingConstructor'],
                'php_version' => '8.4',
            ],
            'promotedReadonlyWithPublicSetWrittenFromOutside' => [
                'code' => '<?php
                    final class A {
                        public function __construct(
                            public public(set) readonly int $id = 0,
                        ) {}
                    }

                    $a = new A();
                    $a->id = 1;',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:21 - A::$id is marked readonly',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'readonlyWithProtectedSetWrittenFromOutside' => [
                'code' => '<?php
                    final class A {
                        public protected(set) readonly string $name;
                    }

                    $a = new A();
                    $a->name = "x";',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'docblockReadonlyWithPublicSetWrittenFromOutside' => [
                'code' => '<?php
                    final class A {
                        /** @readonly */
                        public public(set) string $name = "";
                    }

                    $a = new A();
                    $a->name = "x";',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:21 - A::$name is marked readonly',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'asymmetricVisibilityBeforePhp84' => [
                'code' => '<?php
                    final class A {
                        public private(set) int $foo = 1;
                    }',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
        ];
    }
}
