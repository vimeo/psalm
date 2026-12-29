<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function getcwd;

use const DIRECTORY_SEPARATOR;

final class DeprecatedAnnotationTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * Not cases of providerInvalidCodeParse(), which runs in server mode, where no type is marked as checked
     */
    #[DataProvider('providerTypeInheritedByTheDeprecatedClassItNames')]
    public function testTypeInheritedByTheDeprecatedClassItNames(string $code, string $error_message): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage($error_message);

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return array<string, array{code: string, error_message: string}>
     * @psalm-pure
     */
    public static function providerTypeInheritedByTheDeprecatedClassItNames(): array
    {
        return [
            'param' => [
                'code' => '<?php
                    /** @deprecated */
                    final class Old extends Base {
                        public function link($old): void {}
                    }

                    abstract class Base {
                        /** @param Old|null $old */
                        public function link($old): void {}
                    }',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:36',
            ],
            'property' => [
                'code' => '<?php
                    /** @deprecated */
                    final class Old extends Base {}

                    abstract class Base {
                        /** @var Old|null */
                        public $old = null;
                    }',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34',
            ],
            'return' => [
                'code' => '<?php
                    /** @deprecated */
                    final class Old extends Base {
                        public function old() {
                            return null;
                        }
                    }

                    abstract class Base {
                        /** @return Old|null */
                        public function old() {
                            return null;
                        }
                    }',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:37',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'overrideOfADeprecatedMethodThatIsDeprecatedToo' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        public function foo(): string { return "a"; }
                    }

                    class B extends A {
                        /** @deprecated */
                        public function foo(): string { return "b"; }
                    }',
            ],
            'overrideInADeprecatedClassOfADeprecatedMethod' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        public function foo(): string { return "a"; }
                    }

                    /** @deprecated */
                    class B extends A {
                        public function foo(): string { return "b"; }
                    }',
            ],
            'overrideFromATraitInADeprecatedOrSuppressingClassOfADeprecatedMethod' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        public function foo(): string { return "a"; }
                    }

                    trait T {
                        public function foo(): string { return "t"; }
                    }

                    /** @deprecated */
                    final class B extends A { use T; }

                    /** @psalm-suppress DeprecatedMethod */
                    final class C extends A { use T; }',
            ],
            'implementationOfADeprecatedAbstractOrInterfaceMethod' => [
                'code' => '<?php
                    interface I {
                        /** @deprecated */
                        public function foo(): void;
                    }

                    abstract class A {
                        /** @deprecated */
                        abstract public function bar(): void;
                    }

                    class B extends A implements I {
                        public function foo(): void {}
                        public function bar(): void {}
                    }',
            ],
            'overrideOfAMethodOverridingADeprecatedOne' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        public function foo(): string { return "a"; }
                    }

                    class B extends A {
                        /** @psalm-suppress DeprecatedMethod */
                        public function foo(): string { return "b"; }
                    }

                    class C extends B {
                        public function foo(): string { return "c"; }
                    }',
            ],
            'redeclarationOfADeprecatedPrivateProperty' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        private int $p = 0;
                    }

                    class B extends A {
                        private int $p = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedProperty'],
            ],
            'deprecatedPropertyRedeclaredThroughATraitOnlyWhereTheTraitIsUsed' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        public string $p = "a";
                    }

                    trait T {
                        public string $p = "a";
                    }

                    /** @psalm-suppress DeprecatedProperty */
                    class B extends A { use T; }

                    final class C extends B {}

                    /** @deprecated */
                    final class D extends A { use T; }',
            ],
            'describedDefinedConstantIsNotDeprecated' => [
                'code' => '<?php
                    /** The old name */
                    define("OLD", 1);

                    /** @deprecated */
                    echo "a";
                    define("CURRENT", 2);

                    echo OLD, CURRENT;
                ',
            ],
            'deprecatedParameterNotPassed' => [
                'code' => '<?php
                    function foo(
                        string $f,
                        /** @deprecated */
                        string $t = "",
                        /** Not the @deprecated one */
                        string $u = "",
                    ): string {
                        return $f . $t . $u;
                    }

                    foo("a");
                    foo("a", u: "b");
                    foo(...["a"]);
                    foo(...["f" => "a", "u" => "b"]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'deprecatedParameterMaybePassedByAnUnpackedArray' => [
                'code' => '<?php
                    function foo(
                        string $f,
                        /** @deprecated */
                        string $t = ""
                    ): string {
                        return $f . $t;
                    }

                    /**
                     * @param non-empty-list<string> $list
                     * @param array{0: string, 1?: string} $shape
                     * @param array{f: string, t?: string} $named
                     */
                    function bar(array $list, array $shape, array $named): void {
                        foo(...$list);
                        foo(...$shape);
                        foo(...$named);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'deprecatedPromotedPropertyPassedToTheConstructor' => [
                'code' => '<?php
                    final class A {
                        public function __construct(
                            /** @deprecated */
                            public string $old = "",
                        ) {}
                    }

                    new A("a");',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'deprecatedParameterOfAMethodPhpCallsItself' => [
                'code' => '<?php
                    /**
                     * @property-read string $b
                     * @implements ArrayAccess<string, string>
                     */
                    final class A implements ArrayAccess {
                        public function offsetExists(/** @deprecated */ mixed $offset): bool {
                            return $offset === "a";
                        }

                        public function offsetGet(/** @deprecated */ mixed $offset): string {
                            return $offset === "a" ? "b" : "";
                        }

                        public function offsetSet(/** @deprecated */ mixed $offset, mixed $value): void {}

                        public function offsetUnset(/** @deprecated */ mixed $offset): void {}

                        public function __get(/** @deprecated */ string $name): string {
                            return $name;
                        }
                    }

                    $a = new A();
                    echo $a["a"], $a->b;
                    $a["a"] = "c";
                    unset($a["a"]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'deprecatedVariadicParameterNotFilledByAnUnpackedShape' => [
                'code' => '<?php
                    function foo(string $f, /** @deprecated */ string ...$rest): string {
                        return $f . implode("", $rest);
                    }

                    /** @param array{f: string, legacy?: string} $shape */
                    function bar(array $shape): void {
                        foo(...$shape);
                        foo(...["f" => "a"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'suppressDeprecatedParameter' => [
                'code' => '<?php
                    function foo(/** @deprecated */ string $t = ""): string {
                        return $t;
                    }

                    /** @psalm-suppress DeprecatedParameter */
                    foo("a");',
            ],
            'firstClassCallableOfAMethodHiddenByCallStaticIsNotDeprecated' => [
                'code' => '<?php
                    final class Magic {
                        /** @deprecated */
                        private static function hidden(): void {}

                        public static function __callStatic(string $n, array $a): mixed {
                            return null;
                        }
                    }

                    Magic::hidden();
                    $f = Magic::hidden(...);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfADeprecatedMethodUnderSuppress' => [
                'code' => '<?php
                    final class M {
                        /** @deprecated */
                        public static function d(): void {}
                    }

                    /** @psalm-suppress DeprecatedMethod */
                    $f = M::d(...);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'deprecatedClassUsingATraitWithSelfAndStaticReturnTypes' => [
                'code' => '<?php
                    trait MyTrait {
                        public function foo(): static {
                            return $this;
                        }

                        public function bar(): self {
                            return $this;
                        }
                    }

                    /** @deprecated */
                    final class MyClass {
                        use MyTrait;
                    }',
            ],
            'deprecatedMethod' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @deprecated
                         */
                        public static function barBar(): void {
                        }
                    }',
            ],
            'deprecatedCloneMethod' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @deprecated
                         */
                        public function __clone() {
                        }
                    }',
            ],
            'deprecatedConstructor' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        public function __construct() {}
                    }

                    class B extends A {
                        /** @psalm-suppress DeprecatedMethod */
                        public function __construct() {
                            parent::__construct();
                        }
                    }

                    new B();

                    /** @psalm-suppress DeprecatedMethod */
                    new A();',
            ],
            'deprecatedClassUsedInsideClass' => [
                'code' => '<?php
                    /**
                     * @deprecated
                     */
                    class Foo {
                        public static function barBar(): void {
                            new Foo();
                        }
                    }',
            ],
            'deprecatedClassInItsOwnPropertyCheckedInAChildFirst' => [
                'code' => '<?php
                    final class Child extends Middle {}

                    /** @psalm-suppress DeprecatedClass */
                    abstract class Middle extends Old {}

                    /** @deprecated */
                    abstract class Old {
                        /** @var Old|null */
                        public $previous = null;
                    }',
            ],
            'deprecatedClassInItsOwnParamCheckedInAnOverrideFirst' => [
                'code' => '<?php
                    final class Child extends Middle {
                        public function link($previous): void {}
                    }

                    /** @psalm-suppress DeprecatedClass */
                    abstract class Middle extends Old {}

                    /** @deprecated */
                    abstract class Old {
                        /** @param Old|null $previous */
                        public function link($previous): void {}
                    }',
            ],
            'deprecatedClassInAPropertyOfATraitItUses' => [
                'code' => '<?php
                    trait HasPrevious {
                        /** @var Old|null */
                        public $previous = null;
                    }

                    /** @deprecated */
                    abstract class Old {
                        use HasPrevious;
                    }

                    /** @psalm-suppress DeprecatedClass */
                    abstract class Middle extends Old {}

                    final class Child extends Middle {}',
            ],
            'deprecatedClassInAPropertyOfATraitItUsesCheckedInAChildFirst' => [
                'code' => '<?php
                    final class Child extends Middle {}

                    /** @psalm-suppress DeprecatedClass */
                    abstract class Middle extends Old {}

                    /** @deprecated */
                    abstract class Old {
                        use HasPrevious;
                    }

                    trait HasPrevious {
                        /** @var Old|null */
                        public $previous = null;
                    }',
            ],
            'deprecatedClassUsedInsideClassWithOtherCase' => [
                'code' => '<?php
                    /**
                     * @deprecated
                     */
                    final class Foo {
                        public static int $p = 0;
                        public const C = 1;

                        public static function barBar(): void {
                            new foo();
                            foo::bat();
                            echo foo::C;
                            echo foo::$p;
                            echo foo::class;
                        }

                        public static function bat(): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidClass'],
            ],
            'annotationOnStatement' => [
                'code' => '<?php
                    /** @deprecated */
                    $a = "A";',
            ],
            'noNoticeOnInheritance' => [
                'code' => '<?php
                    /**
                     * @deprecated
                     */
                    class Foo {}

                    interface Iface {
                        /**
                         * @psalm-suppress DeprecatedClass
                         * @return Foo[]
                         */
                        public function getFoos();

                        /**
                         * @psalm-suppress DeprecatedClass
                         * @return Foo[]
                         */
                        public function getDifferentFoos();
                    }

                    class Impl implements Iface {
                        public function getFoos(): array {
                            return [];
                        }

                        public function getDifferentFoos() {
                            return [];
                        }
                    }',
            ],
            'suppressDeprecatedClassOnMember' => [
                    'code' => '<?php

                        /**
                         * @deprecated
                         */
                        class TheDeprecatedClass {}

                        /**
                         * @psalm-suppress MissingConstructor
                         */
                        class A {
                            /**
                             * @psalm-suppress DeprecatedClass
                             * @var TheDeprecatedClass
                             */
                            public $property;
                        }
                '],
            'suppressDeprecatedClassOnTemplateType' => [
                'code' => '<?php
                    /**
                     * @deprecated
                     */
                    class TheDeprecatedClass {}

                    /**
                     * @template T
                     */
                    class TheParentClass {}

                    /**
                     * @extends TheParentClass<TheDeprecatedClass>
                     * @psalm-suppress DeprecatedClass
                     */
                    class TheChildClass extends TheParentClass {}
                '],
            'deprecatedPrivatePropertyHiddenByAMagicPropertyReadTwice' => [
                'code' => '<?php
                    /** @property int $foo */
                    final class Doc {
                        /** @deprecated */
                        private int $foo = 1;

                        public function __get(string $name): int {
                            return $name === "bar" ? 1 : 0;
                        }
                    }

                    function f(Doc $d): int {
                        return $d->foo + $d->foo + $d->{"foo"};
                    }',
            ],
            'suppressDeprecatedTraitOnTheTraitUsingIt' => [
                'code' => '<?php
                    /** @deprecated */
                    trait OldT {}

                    /** @psalm-suppress DeprecatedTrait */
                    trait T {
                        use OldT;
                    }

                    class C {
                        use T;
                    }',
            ],
            'deprecatedPropertyUsedByItsOwnHooks' => [
                'code' => '<?php
                    final class ShortSet {
                        /** @deprecated */
                        public string $declared = "" {
                            set => strtolower($value);
                        }
                    }

                    final class BlockSet {
                        /** @deprecated */
                        public string $declared = "" {
                            set { $this->declared = strtolower($value); }
                        }
                    }

                    final class Get {
                        /** @deprecated */
                        public string $declared = "" {
                            get => $this->declared;
                        }
                    }

                    final class InClosure {
                        /** @deprecated */
                        public string $declared = "" {
                            get {
                                $read = fn(): string => $this->declared;

                                return $read();
                            }
                        }
                    }

                    final class Promoted {
                        public function __construct(
                            /** @deprecated */
                            public string $declared {
                                set => strtolower($value);
                            },
                        ) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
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
            'firstClassCallableOfADeprecatedFunction' => [
                'code' => '<?php
                    /** @deprecated */
                    function dep(): void {}

                    $f = dep(...);',
                'error_message' => 'DeprecatedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:26',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfADeprecatedMethod' => [
                'code' => '<?php
                    final class M {
                        /** @deprecated */
                        public function d(): void {}
                    }

                    $f = (new M())->d(...);',
                'error_message' => 'DeprecatedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfADeprecatedStaticMethod' => [
                'code' => '<?php
                    final class M {
                        /** @deprecated */
                        public static function d(): void {}
                    }

                    $f = M::d(...);',
                'error_message' => 'DeprecatedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:26',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'deprecatedClassReturnedByAMethodOfAnotherTrait' => [
                'code' => '<?php
                    /** @deprecated */
                    final class Old {}

                    trait MyTrait {
                        public function old(): Old {
                            return new Old();
                        }
                    }

                    final class MyClass {
                        use MyTrait;
                    }',
                'error_message' => 'DeprecatedClass',
            ],
            'deprecatedMethodWithCall' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @deprecated
                         */
                        public static function barBar(): void {
                        }
                    }

                    Foo::barBar();',
                'error_message' => 'DeprecatedMethod',
            ],
            'deprecatedMethodWithCallAttr' => [
                'code' => '<?php
                    class Foo {
                        #[\Deprecated]
                        public static function barBar(): void {
                        }
                    }

                    Foo::barBar();',
                'error_message' => 'DeprecatedMethod',
            ],
            'deprecatedReadPreferenceHedgeMethod' => [
                'code' => '<?php
                    $manager = new MongoDB\Driver\Manager("mongodb://localhost:27017");
                    $manager->getReadPreference()->getHedge();',
                'error_message' => 'DeprecatedMethod',
            ],
            'deprecatedReadPreferenceHedgeProperty' => [
                'code' => '<?php
                    $manager = new MongoDB\Driver\Manager("mongodb://localhost:27017");
                    $hedge = $manager->getReadPreference()->hedge;',
                'error_message' => 'DeprecatedProperty',
            ],
            'deprecatedInheritedMethodIsNamedForTheDeclaringClass' => [
                'code' => '<?php
                    class MyConnection extends \AMQPConnection {}

                    (new MyConnection())->getTimeout();',
                'error_message' => 'AMQPConnection::getTimeout',
            ],
            'deprecatedCloneMethodWithCall' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @deprecated
                         */
                        public function __clone() {
                        }
                    }

                    $a = new Foo;
                    $aa = clone $a;',
                'error_message' => 'DeprecatedMethod',
            ],
            'deprecatedConstructorWithNew' => [
                'code' => '<?php
                    class Foo {
                        /** @deprecated */
                        public function __construct() {}
                    }

                    new Foo();',
                'error_message' => 'DeprecatedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:21 - The method Foo::__construct has been marked as deprecated',
            ],
            'deprecatedConstructorWithNewAttr' => [
                'code' => '<?php
                    class Foo {
                        #[\Deprecated]
                        public function __construct() {}
                    }

                    new Foo();',
                'error_message' => 'DeprecatedMethod',
            ],
            'deprecatedInheritedConstructorWithNew' => [
                'code' => '<?php
                    class Foo {
                        /** @deprecated */
                        public function __construct() {}
                    }

                    class Bar extends Foo {}

                    new Bar();',
                'error_message' => 'DeprecatedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:21 - The method Foo::__construct has been marked as deprecated',
            ],
            'deprecatedClassWithStaticCall' => [
                'code' => '<?php
                    /**
                     * @deprecated
                     */
                    class Foo {
                        public static function barBar(): void {
                        }
                    }

                    Foo::barBar();',
                'error_message' => 'DeprecatedClass',
            ],
            'deprecatedClassWithNew' => [
                'code' => '<?php
                    /**
                     * @deprecated
                     */
                    class Foo { }

                    $a = new Foo();',
                'error_message' => 'DeprecatedClass',
            ],
            'deprecatedClassWithNewAttr' => [
                'code' => '<?php
                    #[\Deprecated]
                    class Foo { }

                    $a = new Foo();',
                'error_message' => 'DeprecatedClass',
            ],
            'deprecatedClassWithExtends' => [
                'code' => '<?php
                    /**
                     * @deprecated
                     */
                    class Foo { }

                    class Bar extends Foo {}',
                'error_message' => 'DeprecatedClass',
            ],
            'deprecatedPropertyUsedByTheHookOfAnotherProperty' => [
                'code' => '<?php
                    final class A {
                        /** @deprecated */
                        public string $Old = "";

                        public string $old = "" {
                            get => $this->Old;
                        }
                    }',
                'error_message' => 'DeprecatedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36 - A::$Old is marked deprecated',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'deprecatedPropertyOfAParentReadByALiteralName' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        public int $foo = 1;
                    }

                    final class B extends A {
                        public function get(): int {
                            return $this->{"foo"};
                        }
                    }',
                'error_message' => 'DeprecatedProperty',
            ],
            'deprecatedPropertyUsedByAMethodOfAClassDeclaredInItsHook' => [
                'code' => '<?php
                    final class A {
                        /** @deprecated */
                        public string $old = "" {
                            get {
                                $o = new class {
                                    public function read(A $a): string {
                                        return $a->old;
                                    }
                                };

                                return $o->read($this);
                            }
                        }
                    }',
                'error_message' => 'DeprecatedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:48 - A::$old is marked deprecated',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'deprecatedPropertyUsedOutsideItsOwnHooks' => [
                'code' => '<?php
                    final class A {
                        /** @deprecated */
                        public string $old = "" {
                            set => strtolower($value);
                        }
                    }

                    function f(A $a): void {
                        $a->old = "x";
                    }',
                'error_message' => 'DeprecatedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:25 - A::$old is marked deprecated',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'deprecatedPropertyGet' => [
                'code' => '<?php
                    class A{
                        /**
                         * @deprecated
                         * @var ?int
                         */
                        public $foo;
                    }
                    echo (new A)->foo;',
                'error_message' => 'DeprecatedProperty',
            ],
            'deprecatedPropertyGetAttr' => [
                'code' => '<?php
                    class A{
                        /**
                         * @var ?int
                         */
                        #[\Deprecated]
                        public $foo;
                    }
                    echo (new A)->foo;',
                'error_message' => 'DeprecatedProperty',
            ],
            'deprecatedAttributeOnAPromotedProperty' => [
                'code' => '<?php
                    final class A {
                        public function __construct(
                            #[\Psalm\Deprecated]
                            public int $foo = 0,
                        ) {}
                    }
                    echo (new A)->foo;',
                'error_message' => 'DeprecatedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:26 - A::$foo is marked deprecated',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'deprecatedPropertySet' => [
                'code' => '<?php
                    class A{
                        /**
                         * @deprecated
                         * @var ?int
                         */
                        public $foo;
                    }
                    $a = new A;
                    $a->foo = 5;',
                'error_message' => 'DeprecatedProperty',
            ],
            'deprecatedInheritedPropertySetIsNamedAfterItsDeclaringClass' => [
                'code' => '<?php
                    class P {
                        /** @deprecated */
                        public ?int $d = null;
                    }
                    class C extends P {}
                    (new C)->d = 5;',
                'error_message' => 'DeprecatedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:21 - P::$d is marked deprecated',
            ],
            'deprecatedPropertyGetFromInsideTheClass' => [
                'code' => '<?php
                    class A{
                        /**
                         * @deprecated
                         * @var ?int
                         */
                        public $foo;
                        public function bar(): void
                        {
                            echo $this->foo;
                        }
                    }
                ',
                'error_message' => 'DeprecatedProperty',
            ],
            'deprecatedPropertySetFromInsideTheClass' => [
                'code' => '<?php
                    class A{
                        /**
                         * @deprecated
                         * @var ?int
                         */
                        public $foo;
                        public function bar(int $p): void
                        {
                            $this->foo = $p;
                        }
                    }
                ',
                'error_message' => 'DeprecatedProperty',
            ],
            'deprecatedPromotedPropertyGet' => [
                'code' => '<?php
                    class A {
                        public function __construct(
                            /** @deprecated */
                            public int $foo,
                        ) {}
                    }
                    echo (new A(1))->foo;',
                'error_message' => 'DeprecatedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:26',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'deprecatedPromotedPropertySet' => [
                'code' => '<?php
                    class A {
                        public function __construct(
                            /** @deprecated */
                            public int $foo,
                        ) {}
                    }
                    $a = new A(1);
                    $a->foo = 5;',
                'error_message' => 'DeprecatedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'deprecatedPromotedPropertyGetFromInsideTheClass' => [
                'code' => '<?php
                    class A {
                        public function __construct(
                            /** @deprecated */
                            private int $foo,
                        ) {}

                        public function bar(): int {
                            return $this->foo;
                        }
                    }',
                'error_message' => 'DeprecatedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'deprecatedClassConstant' => [
                'code' => '<?php
                    /**
                     * @deprecated
                     */
                    class Foo {
                        public const FOO = 5;
                    }

                    echo Foo::FOO;',
                'error_message' => 'DeprecatedClass',
            ],
            'deprecatedClassStringConstant' => [
                'code' => '<?php
                    /**
                     * @deprecated
                     */
                    class Foo {}

                    echo Foo::class;',
                'error_message' => 'DeprecatedClass',
            ],
            'deprecatedClassAsParam' => [
                'code' => '<?php
                    /**
                     * @deprecated
                     */
                    class DeprecatedClass{}

                    function foo(DeprecatedClass $deprecatedClass): void {}',
                'error_message' => 'DeprecatedClass',
            ],
            'deprecatedClassAsByRefParamInheritingItsOutType' => [
                'code' => '<?php
                    /** @deprecated */
                    final class Old {}

                    abstract class Base {
                        /**
                         * @param-out int $x
                         * @psalm-suppress DeprecatedClass
                         */
                        abstract public function set(?Old &$x): void;
                    }

                    final class Child extends Base {
                        public function set(?Old &$x): void {
                            $x = 1;
                        }
                    }',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:45',
            ],
            'deprecatedClassInAPropertyOfATraitUsedByAnotherClass' => [
                'code' => '<?php
                    /** @deprecated */
                    final class Old {}

                    trait HasPrevious {
                        /** @var Old|null */
                        public $previous = null;
                    }

                    final class User {
                        use HasPrevious;
                    }',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:34',
            ],
            'deprecatedStaticPropertyFetch' => [
                'code' => '<?php

                    class Bar
                    {
                        /**
                         * @deprecated
                         */
                        public static bool $deprecatedProperty = false;
                    }

                    Bar::$deprecatedProperty;
                    ',
                'error_message' => 'DeprecatedProperty',
            ],
            'deprecatedEnumCaseFetch' => [
                'code' => '<?php
                    enum Foo {
                        case A;

                        /** @deprecated */
                        case B;
                    }

                    Foo::B;
                ',
                'error_message' => 'DeprecatedConstant',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'deprecatedEnumCaseFetchAttr' => [
                'code' => '<?php
                    enum Foo {
                        case A;

                        #[\Deprecated]
                        case B;
                    }

                    Foo::B;
                ',
                'error_message' => 'DeprecatedConstant',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'deprecatedEnumCaseFetchOnAnInstance' => [
                'code' => '<?php
                    enum Foo {
                        case A;

                        /** @deprecated */
                        case B;
                    }

                    function f(Foo $foo): Foo {
                        return $foo::B;
                    }
                ',
                'error_message' => 'DeprecatedConstant',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'deprecatedGlobalConstantByDocblock' => [
                'code' => '<?php
                    /** @deprecated */
                    const OLD = 1;
                    echo OLD;
                ',
                'error_message' => 'DeprecatedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:26 - Constant OLD is deprecated',
            ],
            'overrideOfADeprecatedMethod' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        public function foo(): string { return "a"; }
                    }

                    class B extends A {
                        public function foo(): string { return "b"; }
                    }',
                'error_message' => 'DeprecatedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25 - Method B::foo overrides the deprecated method A::foo',
            ],
            'overrideOfADeprecatedStaticMethodDeclaredInATrait' => [
                'code' => '<?php
                    trait T {
                        /** @deprecated */
                        public static function foo(): void {}
                    }

                    class A {
                        use T;
                    }

                    class B extends A {
                        public static function foo(): void {}
                    }',
                'error_message' => 'DeprecatedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:25 - Method B::foo overrides the deprecated method T::foo',
            ],
            'overrideFromATraitOfADeprecatedMethod' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        public function foo(): string { return "a"; }
                    }

                    trait T {
                        public function foo(): string { return "t"; }
                    }

                    final class B extends A { use T; }',
                'error_message' => 'DeprecatedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25 - Method T::foo overrides the deprecated method A::foo',
            ],
            'overrideOfADeprecatedProperty' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        public int $p = 0;
                    }

                    class B extends A {
                        public int $p = 1;
                    }',
                'error_message' => 'DeprecatedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:36 - Property B::$p overrides the deprecated property A::$p',
            ],
            'overrideOfADeprecatedPropertyByAPromotedOne' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        public int $p = 0;
                    }

                    class B extends A {
                        public function __construct(public int $p = 1) {}
                    }',
                'error_message' => 'Property B::$p overrides the deprecated property A::$p',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overrideOfADeprecatedPropertyFromATrait' => [
                'code' => '<?php
                    class A {
                        /** @deprecated */
                        public string $p = "a";
                    }

                    trait T {
                        public string $p = "a";
                    }

                    final class B extends A { use T; }',
                'error_message' => 'DeprecatedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:39 - Property B::$p overrides the deprecated property A::$p',
            ],
            'deprecatedDefinedConstantByDocblock' => [
                'code' => '<?php
                    /** @deprecated */
                    define("OLD", 1);
                    echo OLD;
                ',
                'error_message' => 'DeprecatedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:26 - Constant OLD is deprecated',
            ],
            'deprecatedDefinedConstantWithAValueNotKnown' => [
                'code' => '<?php
                    $path = (string) getenv("INST_PATH");

                    /**
                     * @deprecated
                     */
                    define("INST_PATH", $path);

                    echo INST_PATH;
                ',
                'error_message' => 'DeprecatedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:26 - Constant INST_PATH is deprecated',
            ],
            'deprecatedDefinedConstantInANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    /** @deprecated */
                    define("Foo\\OLD", 1);
                    echo \Foo\OLD;
                ',
                'error_message' => 'Constant Foo\OLD is deprecated',
            ],
            'deprecatedGlobalConstantByDocblockWithUnrecognisedPsalmAnnotation' => [
                'code' => '<?php
                    /**
                     * @deprecated
                     * @psalm-foo
                     */
                    const OLD = 1;
                    echo OLD;
                ',
                'error_message' => 'DeprecatedConstant',
                'error_levels' => ['InvalidDocblock'],
            ],
            'deprecatedGlobalConstantByAttribute' => [
                'code' => '<?php
                    namespace Foo;

                    #[\\Deprecated(since: "2.0")]
                    const OLD = 1;
                    echo \\Foo\\OLD;
                ',
                'error_message' => 'Constant Foo\\OLD is deprecated',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'deprecatedClassConstFetch' => [
                'code' => '<?php
                    class Foo {
                        const A = 1;

                        /** @deprecated */
                        const B = 2;
                    }
                    Foo::B;
                ',
                'error_message' => 'DeprecatedConstant',
            ],
            'deprecatedClassConstFetchAttr' => [
                'code' => '<?php
                    class Foo {
                        const A = 1;

                        #[\Deprecated]
                        const B = 2;
                    }

                    Foo::B;
                ',
                'error_message' => 'DeprecatedConstant',
            ],
            'deprecatedInterfaceInGenerics' => [
                'code' => '<?php
                    /** @deprecated */
                    interface MyInterface {}

                    /**
                     * @extends ArrayObject<array-key, MyInterface>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class MyClass extends ArrayObject {}
                ',
                'error_message' => 'DeprecatedInterface',
            ],
            'deprecatedTrait' => [
                'code' => '<?php
                    /** @deprecated */
                    trait T {}

                    class C {
                        use T;
                    }
                ',
                'error_message' => 'DeprecatedTrait',
            ],
            'deprecatedFunction' => [
                'code' => '<?php
                    /** @deprecated */
                    function a(): void {}
                    a();
                ',
                'error_message' => 'DeprecatedFunction',
            ],
            'deprecatedParameter' => [
                'code' => '<?php
                    function foo(
                        string $f,
                        /** @deprecated */
                        string $t = ""
                    ): string {
                        return $f . $t;
                    }

                    foo("a", "b");',
                'error_message' => 'DeprecatedParameter - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:30 - Parameter $t of foo has been marked as deprecated',
            ],
            'deprecatedParameterPassedByName' => [
                'code' => '<?php
                    function foo(
                        string $f,
                        /** @deprecated */
                        string $t = ""
                    ): string {
                        return $f . $t;
                    }

                    foo(t: "b", f: "a");',
                'error_message' => 'DeprecatedParameter - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:28',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'deprecatedParameterPassedByAnUnpackedList' => [
                'code' => '<?php
                    function foo(
                        string $f,
                        /** @deprecated */
                        string $t = ""
                    ): string {
                        return $f . $t;
                    }

                    foo(...["a", "b"]);',
                'error_message' => 'DeprecatedParameter - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:28',
            ],
            'deprecatedParameterPassedByAnUnpackedShape' => [
                'code' => '<?php
                    function foo(
                        string $f,
                        /** @deprecated */
                        string $t = ""
                    ): string {
                        return $f . $t;
                    }

                    foo(...["t" => "b", "f" => "a"]);',
                'error_message' => 'DeprecatedParameter - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:28',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'deprecatedRequiredParameter' => [
                'code' => '<?php
                    function foo(
                        /** @deprecated */
                        string $t,
                        string $f
                    ): string {
                        return $f . $t;
                    }

                    foo("a", "b");',
                'error_message' => 'DeprecatedParameter - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:25',
            ],
            'deprecatedVariadicParameter' => [
                'code' => '<?php
                    function foo(string $f, /** @deprecated */ string ...$rest): string {
                        return $f . implode("", $rest);
                    }

                    foo("a", "b");',
                'error_message' => 'DeprecatedParameter',
            ],
            'deprecatedParameterPassedByCallUserFuncArray' => [
                'code' => '<?php
                    function foo(
                        string $f,
                        /** @deprecated */
                        string $t = ""
                    ): string {
                        return $f . $t;
                    }

                    call_user_func_array("foo", ["a", "b"]);',
                'error_message' => 'DeprecatedParameter',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'deprecatedParameterPassedByCallUserFuncArrayWithAReference' => [
                'code' => '<?php
                    function foo(/** @deprecated */ string &$t): void {
                        $t = "b";
                    }

                    $a = "a";
                    call_user_func_array("foo", [&$a]);',
                'error_message' => 'DeprecatedParameter',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'deprecatedParameterPassedByAPipe' => [
                'code' => '<?php
                    function foo(/** @deprecated */ string $t = ""): string {
                        return $t;
                    }

                    "a" |> foo(...);',
                'error_message' => 'DeprecatedParameter',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'deprecatedParameterPassedByAPipeToAPartialApplication' => [
                'code' => '<?php
                    function foo(
                        string $f,
                        /** @deprecated */
                        string $t = ""
                    ): string {
                        return $f . $t;
                    }

                    "b" |> foo("a", ?);',
                'error_message' => 'DeprecatedParameter',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'deprecatedParameterPassedByAPipeToACallable' => [
                'code' => '<?php
                    function foo(/** @deprecated */ string $t = ""): string {
                        return $t;
                    }

                    $foo = foo(...);
                    "a" |> $foo;',
                'error_message' => 'DeprecatedParameter',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'deprecatedVariadicParameterPassedByAnUnpackedName' => [
                'code' => '<?php
                    function foo(string $f, /** @deprecated */ string ...$rest): string {
                        return $f . implode("", $rest);
                    }

                    foo(...["f" => "a", "legacy" => "b"]);',
                'error_message' => 'DeprecatedParameter',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'deprecatedParameterOfAMethod' => [
                'code' => '<?php
                    class A {
                        public function foo(/** @deprecated since 2.0 */ string $t = ""): string {
                            return $t;
                        }
                    }

                    final class B extends A {}

                    (new B())->foo("a");',
                'error_message' => 'DeprecatedParameter',
            ],
            'deprecatedParameterOfAStaticMethod' => [
                'code' => '<?php
                    final class A {
                        public static function foo(/** @deprecated */ string $t = ""): string {
                            return $t;
                        }
                    }

                    A::foo("a");',
                'error_message' => 'DeprecatedParameter',
            ],
            'deprecatedParameterOfAConstructor' => [
                'code' => '<?php
                    final class A {
                        public function __construct(/** @deprecated */ string $t = "") {
                            echo $t;
                        }
                    }

                    new A("a");',
                'error_message' => 'DeprecatedParameter',
            ],
            'deprecatedParameterOfAClosure' => [
                'code' => '<?php
                    $foo = function (/** @deprecated */ string $t = ""): string {
                        return $t;
                    };

                    $foo("a");',
                'error_message' => 'DeprecatedParameter',
            ],
            'deprecatedParameterGivenAMixedValue' => [
                'code' => '<?php
                    function foo(/** @deprecated */ string $t = ""): string {
                        return $t;
                    }

                    /** @psalm-suppress MixedArgument */
                    function bar(mixed $m): void {
                        foo($m);
                    }',
                'error_message' => 'DeprecatedParameter',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'deprecatedFunctionAttr' => [
                'code' => '<?php
                    #[\Deprecated]
                    function a(): void {}
                    a();
                ',
                'error_message' => 'DeprecatedFunction',
            ],
        ];
    }

    public function testDeprecatedClassInTemplateExtendsIsReportedAfterExternalMethodCall(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^DeprecatedClass - tests[\\\\\/]somefile\.php:6:/');

        $this->analyzeCallerBeforeDeclaration(
            '<?php
                /** @template T */
                abstract class ExternalRepository {
                    /** @return T */
                    public function find(): mixed {
                        throw new RuntimeException();
                    }
                }',
            '<?php
                /** @deprecated */
                final class TheDeprecatedClass {}

                /** @extends ExternalRepository<TheDeprecatedClass> */
                final class TheRepository extends ExternalRepository {}',
            '<?php
                function findDeprecated(TheRepository $repository): void {
                    /** @psalm-suppress DeprecatedClass */
                    $repository->find();
                }',
        );
    }

    public function testDeprecatedClassInTemplateExtendsIsReportedAfterExternalStaticMethodCall(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^DeprecatedClass - tests[\\\\\/]somefile\.php:6:/');

        $this->analyzeCallerBeforeDeclaration(
            '<?php
                /** @template T */
                abstract class ExternalRepository {
                    /** @return T */
                    public static function findStatic(): mixed {
                        throw new RuntimeException();
                    }
                }',
            '<?php
                /** @deprecated */
                final class TheDeprecatedClass {}

                /** @extends ExternalRepository<TheDeprecatedClass> */
                final class TheRepository extends ExternalRepository {}',
            '<?php
                function findDeprecated(): void {
                    /** @psalm-suppress DeprecatedClass */
                    TheRepository::findStatic();
                }',
        );
    }

    public function testDeprecatedClassInTemplateExtendsIsReportedAfterSuppressingChildClass(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^DeprecatedClass - tests[\\\\\/]somefile\.php:6:/');

        $this->analyzeCallerBeforeDeclaration(
            '<?php
                /** @template T */
                abstract class ExternalRepository {}',
            '<?php
                /** @deprecated */
                final class TheDeprecatedClass {}

                /** @extends ExternalRepository<TheDeprecatedClass> */
                class TheRepository extends ExternalRepository {}',
            '<?php
                /** @psalm-suppress DeprecatedClass */
                final class TheChildRepository extends TheRepository {}',
        );
    }

    public function testDeprecatedClassInMixinIsReportedAfterExternalMethodCall(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^DeprecatedClass - tests[\\\\\/]somefile\.php:6:/');

        $this->analyzeCallerBeforeDeclaration(
            '<?php
                /** @template T */
                abstract class ExternalRepository {
                    /** @return T */
                    public function find(): mixed {
                        throw new RuntimeException();
                    }
                }',
            '<?php
                /** @deprecated */
                final class TheDeprecatedClass {}

                /** @mixin ExternalRepository<TheDeprecatedClass> */
                final class TheRepository {
                    public function __call(string $name, array $args) {
                        return null;
                    }
                }',
            '<?php
                function findDeprecated(TheRepository $repository): void {
                    /** @psalm-suppress DeprecatedClass */
                    $repository->find();
                }',
        );
    }

    public function testDeprecatedClassInPropertyTypeIsReportedAfterSuppressingChildClass(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^DeprecatedClass - tests[\\\\\/]somefile\.php:6:/');

        $this->analyzeCallerBeforeDeclaration(
            '<?php',
            '<?php
                /** @deprecated */
                final class TheDeprecatedClass {}

                abstract class TheBase {
                    /** @var TheDeprecatedClass|null */
                    public $deprecated;
                }',
            '<?php
                /** @psalm-suppress DeprecatedClass */
                final class TheChild extends TheBase {}',
        );
    }

    public function testClassLevelSuppressionOfDeprecatedClassIsUsedAfterSuppressedExternalMethodCall(): void
    {
        $this->expectNotToPerformAssertions();

        $this->analyzeCallerBeforeDeclaration(
            '<?php
                /** @template T */
                abstract class ExternalRepository {
                    /** @return T */
                    public function find(): mixed {
                        throw new RuntimeException();
                    }
                }',
            '<?php
                /** @deprecated */
                final class TheDeprecatedClass {}

                /**
                 * @psalm-suppress DeprecatedClass
                 * @extends ExternalRepository<TheDeprecatedClass>
                 */
                final class TheRepository extends ExternalRepository {}',
            '<?php
                function findDeprecated(TheRepository $repository): void {
                    /** @psalm-suppress DeprecatedClass */
                    $repository->find();
                }',
        );
    }

    /**
     * Analyzes both project files in one run, so they share class storages.
     * Files are analyzed in path order, so the caller (src/) goes before the declaration (tests/).
     */
    private function analyzeCallerBeforeDeclaration(
        string $external_code,
        string $declaring_code,
        string $caller_code,
    ): void {
        $base_dir = (string) getcwd() . DIRECTORY_SEPARATOR;
        $external_file_path = $base_dir . 'vendor' . DIRECTORY_SEPARATOR . 'somefile.php';
        $caller_file_path = $base_dir . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $declaring_file_path = $base_dir . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile($external_file_path, $external_code);
        $this->addFile($declaring_file_path, $declaring_code);
        $this->addFile($caller_file_path, $caller_code);

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->addFilesToAnalyze([
            $caller_file_path => $caller_file_path,
            $declaring_file_path => $declaring_file_path,
        ]);
        $codebase->scanFiles();
        $this->project_analyzer->trackUnusedSuppressions();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        IssueBuffer::processUnusedSuppressions($codebase->file_provider);
    }
}
