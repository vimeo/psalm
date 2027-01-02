<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\PropertyTypeProviderEvent;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;
use Psalm\Type\Union;

use const DIRECTORY_SEPARATOR;

final class InterfaceTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testPropertyBreakingTheContractOfAParentClassAndItsInterfaceIsReportedOnce(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.4', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                interface I {
                    public int $v { get; set; }
                }

                interface J extends I {
                    public int $v { get; set; }
                }

                abstract class AbstractParent implements I {
                    abstract public int $v { get; set; }
                }

                class StoredParent implements I {
                    public int $v = 1;
                }

                class ReadonlyParent implements I {
                    public function __construct(public public(set) readonly int $v) {}
                }

                final class A extends AbstractParent {
                    public private(set) int $v = 1;
                }

                final class B extends StoredParent {
                    protected int $v = 1;
                }

                final class C extends StoredParent {
                    public private(set) int $v = 1;
                }

                final class D extends StoredParent {
                    public function __construct(public readonly int $v) {}
                }

                final class E extends ReadonlyParent {
                    public function __construct(public readonly int $v) {}
                }

                final class F implements J {
                    public private(set) int $v = 1;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'OverriddenPropertyAccess') {
                $messages[] = $issue->message;
            }
        }

        $this->assertSame([
            'Property ReadonlyParent::$v does not implement the set hook of I::$v',
            'Property A::$v has a more restrictive set visibility (private(set)) than AbstractParent::$v (public(set))',
            'Property B::$v has different access level than StoredParent::$v',
            'Property C::$v has a more restrictive set visibility (private(set)) than StoredParent::$v (public(set))',
            'Property D::$v cannot redeclare the non-readonly property StoredParent::$v as readonly',
            'Property E::$v is readonly, so implicitly protected(set), a more restrictive set visibility than '
                . 'ReadonlyParent::$v (public(set))',
            'Property F::$v has a more restrictive set visibility (private(set)) than J::$v (public(set))',
        ], $messages);
    }

    public function testHookedInterfacePropertyProvider(): void
    {
        $this->project_analyzer->getCodebase()->properties->property_type_provider->registerClosure(
            'I',
            static fn(PropertyTypeProviderEvent $event): Union => $event->isReadMode()
                ? Type::getBool()
                : Type::getInt(),
        );
        $this->testValidCode(
            '<?php
                interface I {
                    public bool $value { get; set; }
                }
                function make(): I {
                    throw new RuntimeException();
                }
                $i = make();
                $i->value = 123;
                $read = $i->value;',
            ['$read' => 'bool'],
            [],
            '8.4',
        );
    }

    public function testEveryAccessOfAnUndeclaredPropertyOfAnInterfaceIsReported(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                interface Shape {}

                function readThenWrite(Shape $shape): void {
                    echo $shape->name;
                    $shape->name = "renamed";
                }

                function issetThenWrite(Shape $shape): void {
                    if (isset($shape->name)) {
                        $shape->name = "renamed";
                    }
                }

                function negatedIssetThenWrite(Shape $shape): void {
                    if (!isset($shape->name)) {
                        $shape->name = "renamed";
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $lines = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'NoInterfaceProperties') {
                $lines[] = $issue->line_from;
            }
        }

        // the read and the assignment after it, and the assignment where the isset() did not find the property;
        // nothing in the function that checks with isset() first
        $this->assertSame([5, 6, 17], $lines);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'hookedSetterDocblockKeepsNativeInputType' => [
                'code' => '<?php
                    interface I {
                        public string $value {
                            get;
                            /** @param non-empty-string|list<string> $value */
                            set(string|array $value);
                        }
                    }
                    function make(): I {
                        throw new RuntimeException();
                    }
                    $i = make();
                    $i->value = [123];
                    $read = $i->value;',
                'assertions' => ['$read' => 'string'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedSetterDocblockKeepsPropertyTypeFallback' => [
                'code' => '<?php
                    interface I {
                        public string $value {
                            get;
                            /** @param non-empty-string $value */
                            set;
                        }
                    }
                    function make(): I {
                        throw new RuntimeException();
                    }
                    $i = make();
                    $i->value = "";
                    $read = $i->value;',
                'assertions' => ['$read' => 'string'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedGenericReadRoot' => [
                'code' => '<?php

                    class Animal {
                    }
                    final class Dog extends Animal {
                    }
                    /** @template T */
                    interface Marker {
                    }
                    /** @template T of Animal */
                    interface Sink {
                        /** @var T */
                        public Animal $value {
                            get;
                            set;
                        }
                    }
                    /** @return Marker<int>&Sink<Animal> */
                    function make() {
                        throw new RuntimeException();
                    }
                    $i = make();
                    $i->value = new Dog();
                    $read = $i->value;',
                'assertions' => ['$read' => 'Animal'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedGenericReadReverse' => [
                'code' => '<?php

                    class Animal {
                    }
                    final class Dog extends Animal {
                    }
                    /** @template T */
                    interface Marker {
                    }
                    /** @template T of Animal */
                    interface Sink {
                        /** @var T */
                        public Animal $value {
                            get;
                            set;
                        }
                    }
                    /** @return Sink<Animal>&Marker<int> */
                    function make() {
                        throw new RuntimeException();
                    }
                    $i = make();
                    $i->value = new Dog();
                    $read = $i->value;',
                'assertions' => ['$read' => 'Animal'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedUnionReadState' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            get;
                            set;
                        }
                    }
                    interface J {
                        public bool $value {
                            get;
                            set;
                        }
                    }
                    function make(): I|J {
                        throw new RuntimeException();
                    }
                    $i = make();
                    $i->value = true;
                    $read = $i->value;',
                'assertions' => ['$read' => 'bool'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedClassMagicControl' => [
                'code' => '<?php

                    /** @property-write bool $unknown */
                    class C {
                        public function __set(string $name, mixed $value): void {
                        }
                    }
                    function run(C $c): void {
                        $c->unknown = true;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedWriteDoesNotNarrowRead' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            get;
                            set;
                        }
                    }
                    function make(): I {
                        throw new RuntimeException();
                    }
                    $i = make();
                    assert($i->value === false);
                    $i->value = true;
                    $read = $i->value;',
                'assertions' => ['$read' => 'bool'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedLiteralDynamicWrite' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            get;
                            set;
                        }
                    }
                    function make(): I {
                        throw new RuntimeException();
                    }
                    $i = make();
                    $i->{"value"} = true;
                    $read = $i->value;',
                'assertions' => ['$read' => 'bool'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedExplicitSetterInput' => [
                'code' => '<?php

                    interface I {
                        public string $value {
                            get;
                            set(string|array $value);
                        }
                    }
                    function make(): I {
                        throw new RuntimeException();
                    }
                    $i = make();
                    $i->value = ["ok"];
                    $read = $i->value;',
                'assertions' => ['$read' => 'string'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedContravariantSetterRedeclaration' => [
                'code' => '<?php

                    interface P {
                        public string $value {
                            set;
                        }
                    }
                    interface I extends P {
                        public string $value {
                            set(string|array $value);
                        }
                    }
                    function run(I $i): void {
                        $i->value = ["ok"];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedGenericComparatorReadState' => [
                'code' => '<?php

                    class Animal {
                    }
                    final class Dog extends Animal {
                    }
                    /** @template-covariant T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public readonly mixed $value) {
                        }
                    }
                    interface I {
                        /** @var Box<Animal> */
                        public Box $value {
                            get;
                            set;
                        }
                    }
                    function make(): I {
                        throw new RuntimeException();
                    }
                    $i = make();
                    $i->value = new Box(new Dog());
                    $read = $i->value;',
                'assertions' => ['$read' => 'Box<Animal>'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedValidDirectWrite' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            set;
                        }
                    }
                    function run(I $i): void {
                        $i->value = true;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedGenericRootValid' => [
                'code' => '<?php

                    class Animal {
                    }
                    final class Dog extends Animal {
                    }
                    final class Cat extends Animal {
                    }
                    /** @template T */
                    interface Marker {
                    }
                    /** @template T of Animal */
                    interface Sink {
                        /** @var T */
                        public Animal $value {
                            set;
                        }
                    }
                    /** @param Marker<int>&Sink<Dog> $i */
                    function run($i): void {
                        $i->value = new Dog();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedGenericReverseValid' => [
                'code' => '<?php

                    class Animal {
                    }
                    final class Dog extends Animal {
                    }
                    final class Cat extends Animal {
                    }
                    /** @template T */
                    interface Marker {
                    }
                    /** @template T of Animal */
                    interface Sink {
                        /** @var T */
                        public Animal $value {
                            set;
                        }
                    }
                    /** @param Sink<Dog>&Marker<int> $i */
                    function run($i): void {
                        $i->value = new Dog();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hookedInheritedGenericValid' => [
                'code' => '<?php

                    class Animal {
                    }
                    final class Dog extends Animal {
                    }
                    final class Cat extends Animal {
                    }
                    /** @template T */
                    interface Marker {
                    }
                    /** @template T of Animal */
                    interface Sink {
                        /** @var T */
                        public Animal $value {
                            set;
                        }
                    }
                    /** @extends Sink<Dog> */
                    interface ChildSink extends Sink {
                    }
                    function run(ChildSink $i): void {
                        $i->value = new Dog();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'assignmentToAPropertyOfAnInterfaceAfterIsset' => [
                'code' => '<?php
                    interface Shape {}

                    function renameShape(Shape $shape): void {
                        if (!isset($shape->name)) {
                            return;
                        }

                        $shape->name = "renamed";
                    }

                    function renameShapeIfNamed(Shape $shape): void {
                        if (isset($shape->name)) {
                            $shape->name = "renamed";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'propertyOfAnInterfaceThatAnIntersectedInterfaceDeclaresIsRemembered' => [
                'code' => '<?php
                    final class Address {
                        public function __construct(public string $email) {}
                    }

                    interface MailerConfig {}

                    interface ProvidesDefaultSender {
                        public ?Address $defaultSender { get; }
                    }

                    final class Mapper {
                        public function __construct(private MailerConfig $mailerConfig) {}

                        public function email(): string {
                            if ($this->mailerConfig instanceof ProvidesDefaultSender
                                && $this->mailerConfig->defaultSender
                            ) {
                                return $this->mailerConfig->defaultSender->email;
                            }

                            return "";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyOfAnInterfaceGivenByAShapeOrAMixinIsRemembered' => [
                'code' => '<?php
                    interface I {}

                    /** @param I&object{foo: ?int} $x */
                    function f($x): int {
                        if ($x->foo !== null) {
                            return $x->foo;
                        }

                        return 0;
                    }

                    final class Data {
                        public ?int $foo = null;
                    }

                    /** @mixin Data */
                    interface J {}

                    function g(J $x): int {
                        if ($x->foo !== null) {
                            return $x->foo;
                        }

                        return 0;
                    }',
            ],
            'propertyOfAnIntersectedInterfaceReadByALiteralName' => [
                'code' => '<?php
                    interface I {}

                    /** @param I&object{foo: int} $x */
                    function shape(object $x): int {
                        return $x->{"foo"};
                    }

                    class WithoutFoo {}

                    class WithFoo {
                        public int $foo = 0;
                    }

                    /** @param I&WithoutFoo&WithFoo $x */
                    function declaringClass(object $x): int {
                        return $x->{"foo"};
                    }',
            ],
            'propertyDeclaredByAnInterfaceWinsOverItsMixinWhenRemembered' => [
                'code' => '<?php
                    final class Data {
                        /** @deprecated */
                        public int $foo = 0;
                    }

                    /** @mixin Data */
                    interface J {
                        public int $foo { get; }
                    }

                    function f(J $x): int {
                        $a = $x->foo;

                        return $a + $x->foo;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyOfAShapeWinsOverTheMixinOfTheInterfaceWhenRemembered' => [
                'code' => '<?php
                    final class Data {
                        /** @deprecated */
                        public int $foo = 0;
                    }

                    /** @mixin Data */
                    interface J {}

                    /** @param J&object{foo: int} $x */
                    function f($x): int {
                        $a = $x->foo;

                        return $a + $x->foo;
                    }',
            ],
            'unsetOfAPropertyOfAnInterfaceAnIssetFound' => [
                'code' => '<?php
                    interface I {}

                    function f(I $x): void {
                        if (isset($x->foo)) {
                            unset($x->foo);
                        }
                    }

                    function g(I $x): void {
                        if (isset($x->foo)) {
                            unset($x->{"foo"});
                        }
                    }',
            ],
            'unsetOfAPropertyOfAClassAnIssetFound' => [
                'code' => '<?php
                    class A {}

                    function f(A $x): void {
                        if (isset($x->foo)) {
                            unset($x->foo);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
            ],
            'issetOfAPropertyOfAnInterfaceIsNotAnInterfaceProperty' => [
                'code' => '<?php
                    interface Shape {}

                    function check(Shape $shape): string {
                        if (isset($shape->name)) {
                            return "named";
                        }

                        return empty($shape->label) ? "none" : "labelled";
                    }

                    function fallback(Shape $shape): mixed {
                        return $shape->name ?? null;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement', 'RiskyTruthyFalsyComparison'],
                'php_version' => '8.2',
            ],
            'interfaceDeclaredInAConditional' => [
                'code' => '<?php
                    if (PHP_VERSION_ID < 80000) {
                        interface Stringy
                        {
                            public function __toString(): string;
                        }
                    }',
            ],
            'extendsAndImplements' => [
                'code' => '<?php
                    interface A
                    {
                        /**
                         * @return string
                         */
                        public function fooFoo();
                    }

                    interface B
                    {
                        /**
                         * @return string
                         */
                        public function barBar();
                    }

                    interface C extends A, B
                    {
                        /**
                         * @return string
                         */
                        public function baz();
                    }

                    class D implements C
                    {
                        /**
                         * @return string
                         */
                        public function fooFoo()
                        {
                            return "hello";
                        }

                        /**
                         * @return string
                         */
                        public function barBar()
                        {
                            return "goodbye";
                        }

                        /**
                         * @return string
                         */
                        public function baz()
                        {
                            return "hello again";
                        }
                    }

                    $cee = (new D())->baz();
                    $dee = (new D())->fooFoo();',
                'assertions' => [
                    '$cee' => 'string',
                    '$dee' => 'string',
                ],
            ],
            'isExtendedInterface' => [
                'code' => '<?php
                    interface A {}
                    class B implements A {}

                    /**
                     * @param  A      $a
                     * @return void
                     */
                    function qux(A $a) { }

                    qux(new B());',
            ],
            'isDoubleExtendedInterface' => [
                'code' => '<?php
                    interface A {}
                    interface B extends A {}
                    class C implements B {}

                    /**
                     * @param  A      $a
                     * @return void
                     */
                    function qux(A $a) {
                    }

                    qux(new C());',
            ],
            'extendsWithMethod' => [
                'code' => '<?php
                    interface A
                    {
                        /**
                         * @return string
                         */
                        public function fooFoo();
                    }

                    interface B extends A
                    {
                        public function barBar() : void;
                    }

                    /** @return void */
                    function mux(B $b) {
                        $b->fooFoo();
                    }',
            ],
            'correctInterfaceMethodSignature' => [
                'code' => '<?php
                    interface A {
                        public function fooFoo(int $a): void;
                    }

                    class B implements A {
                        public function fooFoo(int $a): void {

                        }
                    }',
            ],
            'interfaceMethodImplementedInParent' => [
                'code' => '<?php
                    interface MyInterface {
                        public function fooFoo(int $a): void;
                    }

                    class B {
                        public function fooFoo(int $a): void {

                        }
                    }

                    class C extends B implements MyInterface { }',
            ],
            'interfaceMethodSignatureInTrait' => [
                'code' => '<?php
                    interface A {
                        public function fooFoo(int $a, int $b): void;
                    }

                    trait T {
                        public function fooFoo(int $a, int $b): void {
                        }
                    }

                    class B implements A {
                        use T;
                    }',
            ],
            'delayedInterface' => [
                'code' => '<?php
                    // fails in PHP, whatcha gonna do
                    $c = new C;

                    class A { }

                    interface B { }

                    class C extends A implements B { }',
            ],
            'typeDoesNotContainType' => [
                'code' => '<?php
                    interface A { }
                    interface B {
                        function foo() : void;
                    }
                    function bar(A $a): void {
                        if ($a instanceof B) {
                            $a->foo();
                        }
                    }',
            ],
            'abstractInterfaceImplements' => [
                'code' => '<?php
                    interface I {
                        public function fnc() : void;
                    }

                    abstract class A implements I {}',
            ],
            'abstractInterfaceImplementsButCallMethod' => [
                'code' => '<?php
                    interface I {
                        public function foo() : void;
                    }

                    abstract class A implements I {
                        public function bar(): void {
                            $this->foo();
                        }
                    }',
            ],
            'implementsPartialInterfaceMethods' => [
                'code' => '<?php
                    namespace Bat;

                    interface I  {
                      public function foo();
                      public function bar();
                    }
                    abstract class A implements I {
                      public function foo() {
                        return "hello";
                      }
                    }
                    class B extends A {
                      public function bar() {
                        return "goodbye";
                      }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType'],
            ],
            'interfaceConstants' => [
                'code' => '<?php
                    interface I1 {
                        const A = 5;
                        const B = "two";
                        const C = 3.0;
                    }

                    interface I2 extends I1 {
                        const D = 5;
                        const E = "two";
                    }

                    class A implements I2 {
                        /** @var int */
                        public $foo = I1::A;

                        /** @var string */
                        public $bar = self::B;

                        /** @var float */
                        public $bar2 = I2::C;

                        /** @var int */
                        public $foo2 = I2::D;

                        /** @var string */
                        public $bar3 = self::E;
                    }',
            ],
            'interfaceExtendsReturnType' => [
                'code' => '<?php
                    interface A {}
                    interface B extends A {}

                    function foo(B $a): A {
                        return $a;
                    }',
            ],
            'interfaceInstanceofReturningInitial' => [
                'code' => '<?php
                    interface A {}
                    interface B {}

                    class C implements A, B {}

                    function takesB(B $b): void {}

                    function foo(A $i): A {
                        if ($i instanceof B) {
                            takesB($i);
                            return $i;
                        }
                        return $i;
                    }

                    foo(new C);',
            ],
            'interfaceInstanceofAndReturn' => [
                'code' => '<?php
                    interface A {}
                    interface B {}

                    class C implements A, B {}

                    function foo(A $i): B {
                        if ($i instanceof B) {
                            return $i;
                        }
                        throw new \Exception("bad");
                    }

                    foo(new C);',
            ],
            'filesystemIteratorKeepsItsKeysAndValuesInAnotherIterator' => [
                'code' => '<?php
                    $files = new RegexIterator(new FilesystemIterator("a", FilesystemIterator::KEY_AS_FILENAME), "/b/");
                    $glob = new IteratorIterator(new GlobIterator("a/*"));
                    $directory = new IteratorIterator(new DirectoryIterator("a"));

                    foreach ($files as $name => $file) {}
                    foreach ($glob as $path => $match) {}
                    foreach ($directory as $position => $entry) {}
                    /** @psalm-check-type-exact $name? = string */
                    /** @psalm-check-type-exact $file? = SplFileInfo */
                    /** @psalm-check-type-exact $path? = string */
                    /** @psalm-check-type-exact $match? = SplFileInfo */
                    /** @psalm-check-type-exact $position? = int */
                    /** @psalm-check-type-exact $entry? = DirectoryIterator */',
            ],
            'extendIteratorIterator' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     * @extends IteratorIterator<TKey, TValue, Traversable<TKey, TValue>>
                     */
                    class SomeIterator extends IteratorIterator {}',
            ],
            'suppressMismatchOfNativeReturnType' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @return int
                         */
                        public function check();
                    }

                    class C implements I
                    {
                        /**
                         * @psalm-suppress ImplementedReturnTypeMismatch
                         */
                        public function check(): bool
                        {
                            return false;
                        }
                    }',
            ],
            'nativeReturnTypeRefinedByInheritedDocblock' => [
                'code' => '<?php
                    /** @template T */
                    interface I {
                        /** @return int */
                        public function nullable();
                        /** @return list<int> */
                        public function list();
                        /** @return non-empty-string */
                        public function nonEmpty();
                        /** @return T */
                        public function template();
                        /** @return Iterator */
                        public function iterator();
                        /** @return static */
                        public function fluent();
                    }

                    /** @psalm-suppress MissingTemplateParam */
                    class C implements I
                    {
                        public function nullable(): ?int
                        {
                            return 1;
                        }

                        public function list(): array
                        {
                            return [1];
                        }

                        public function nonEmpty(): string
                        {
                            return "a";
                        }

                        public function template(): bool
                        {
                            return false;
                        }

                        public function iterator(): Countable
                        {
                            return new ArrayIterator([]);
                        }

                        public function fluent(): self
                        {
                            return $this;
                        }
                    }',
            ],
            'nativeArrayImplementsInheritedCallable' => [
                'code' => '<?php
                    interface I {
                        /** @return callable */
                        public function get();
                    }

                    class C implements I
                    {
                        public function get(): array
                        {
                            return [$this, "run"];
                        }

                        public function run(): void {}
                    }',
            ],
            'nativeIntRefinedByInheritedConstantWildcard' => [
                'code' => '<?php
                    /** @template T */
                    abstract class AbstractLexer {
                        /** @return T|null */
                        abstract protected function getType(string $value);
                    }

                    /** @template-extends AbstractLexer<DocLexer::T_*> */
                    final class DocLexer extends AbstractLexer {
                        public const T_NONE = 1;
                        public const T_INTEGER = 2;

                        protected function getType(string $value): int
                        {
                            return self::T_NONE;
                        }
                    }',
            ],
            'arrayObjectSortMethodsReturnTrue' => [
                'code' => '<?php
                    /**
                     * @extends ArrayObject<int, int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class C extends ArrayObject
                    {
                        public function natsort(): bool
                        {
                            return true;
                        }
                    }

                    $r = (new ArrayObject([2, 1]))->asort();',
                'assertions' => ['$r===' => 'true'],
            ],
            'arrayObjectAndIteratorSortMethodsReturnTruePhp83' => [
                'code' => '<?php
                    /** @var ArrayObject<string, int> */
                    $o = new ArrayObject(["b" => 2, "a" => 1]);
                    $o1 = $o->asort();
                    $o2 = $o->ksort();
                    $o3 = $o->natsort();
                    $o4 = $o->natcasesort();
                    $o5 = $o->uasort(fn(int $a, int $b): int => $a <=> $b);
                    $o6 = $o->uksort(fn(string $a, string $b): int => $a <=> $b);

                    /** @var ArrayIterator<string, int> */
                    $i = new ArrayIterator(["b" => 2, "a" => 1]);
                    $i1 = $i->asort();
                    $i2 = $i->ksort();
                    $i3 = $i->natsort();
                    $i4 = $i->natcasesort();
                    $i5 = $i->uasort(fn(int $a, int $b): int => $a <=> $b);
                    $i6 = $i->uksort(fn(string $a, string $b): int => $a <=> $b);',
                'assertions' => [
                    '$o1===' => 'true',
                    '$o2===' => 'true',
                    '$o3===' => 'true',
                    '$o4===' => 'true',
                    '$o5===' => 'true',
                    '$o6===' => 'true',
                    '$i1===' => 'true',
                    '$i2===' => 'true',
                    '$i3===' => 'true',
                    '$i4===' => 'true',
                    '$i5===' => 'true',
                    '$i6===' => 'true',
                ],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '8.3',
            ],
            'arrayObjectAndIteratorSortFlags' => [
                'code' => '<?php
                    /** @param ArrayObject<string, int> $o */
                    function sortObject(ArrayObject $o): bool
                    {
                        $o->ksort(SORT_STRING);
                        return $o->asort(SORT_NUMERIC);
                    }

                    /** @param ArrayIterator<string, int> $i */
                    function sortIterator(ArrayIterator $i): bool
                    {
                        $i->ksort(SORT_STRING);
                        return $i->asort(SORT_NUMERIC);
                    }

                    /** @var ArrayObject<string, int> */
                    $o = new ArrayObject(["b" => 2, "a" => 1]);
                    $r = $o->asort(SORT_REGULAR);',
                'assertions' => ['$r===' => 'true'],
                'ignored_issues' => ['DeprecatedMethod'],
            ],
            'arrayObjectSortFlagsKeepPurityAndOverride' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function sortLocal(): array {
                        $o = new ArrayObject(["b" => 2, "a" => 1]);
                        $o->asort(SORT_NUMERIC);
                        $i = new ArrayIterator(["b" => 2, "a" => 1]);
                        $i->ksort(SORT_STRING);
                        return [$o->getArrayCopy(), $i->getArrayCopy()];
                    }

                    /**
                     * @psalm-purity-template TStorage(write-props) <= write-props
                     * @extends ArrayObject[TStorage]<string, int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Sorted extends ArrayObject
                    {
                        /**
                         * @psalm-capabilities read-props|write-this-props
                         * @psalm-purity-from-template TStorage
                         */
                        public function asort(int $flags = SORT_REGULAR): bool
                        {
                            return parent::asort($flags);
                        }
                    }

                    $sorted = (new Sorted(["a" => 1]))->asort(SORT_NUMERIC);',
                'assertions' => ['$sorted===' => 'true'],
                'ignored_issues' => ['DeprecatedMethod'],
            ],
            'implementStaticReturn' => [
                'code' => '<?php
                    class A {}
                    interface I {
                      /** @return A */
                      public function foo();
                    }

                    class B extends A implements I {
                      /** @return static */
                      public function foo() {
                        return $this;
                      }
                    }',
            ],
            'implementThisReturn' => [
                'code' => '<?php
                    class A {}
                    interface I {
                      /** @return A */
                      public function foo();
                    }

                    class B extends A implements I {
                      /** @return $this */
                      public function foo() {
                        return $this;
                      }
                    }',
            ],
            'inheritMultipleInterfacesWithDocblocks' => [
                'code' => '<?php
                    interface I1 {
                      /** @return string */
                      public function foo();
                    }
                    interface I2 {
                      /** @return string */
                      public function bar();
                    }
                    class A implements I1, I2 {
                      public function foo() {
                        return "hello";
                      }
                      public function bar() {
                        return "goodbye";
                      }
                    }',
            ],
            'inheritMultipleInterfacesWithConflictingDocblocksReturnsTheirUnion' => [
                'code' => '<?php
                    final class Foo {}
                    interface I1 {
                        /** @return string */
                        public function foo();
                    }
                    interface I2 {
                        /** @return Foo|int */
                        public function foo();
                    }
                    final class A implements I1, I2 {
                        public function foo() {
                            return "hello";
                        }
                    }

                    $a = (new A())->foo();',
                'assertions' => [
                    '$a===' => 'Foo|int|string',
                ],
                'ignored_issues' => ['ImplementedReturnTypeMismatch'],
            ],
            'suppressConflictingInheritedDocblocksOnMethod' => [
                'code' => '<?php
                    interface I1 {
                        /** @return string */
                        public function foo();
                    }
                    interface I2 {
                        /** @return int */
                        public function foo();
                    }
                    final class A implements I1, I2 {
                        /** @psalm-suppress ImplementedReturnTypeMismatch */
                        public function foo() {
                            return "hello";
                        }
                    }',
            ],
            'suppressConflictingInheritedDocblocksOnClass' => [
                'code' => '<?php
                    interface I1 {
                        /** @return string */
                        public function foo();
                    }
                    interface I2 {
                        /** @return int */
                        public function foo();
                    }
                    /** @psalm-suppress ImplementedReturnTypeMismatch */
                    final class A implements I1, I2 {
                        public function foo() {
                            return "hello";
                        }
                    }',
            ],
            'inheritMultipleInterfacesWithOverlappingDocblocks' => [
                'code' => '<?php
                    interface I1 {
                        /** @return string|int */
                        public function foo();
                    }
                    interface I2 {
                        /** @return string|bool */
                        public function foo();
                    }
                    final class A implements I1, I2 {
                        public function foo() {
                            return "hello";
                        }
                    }

                    $a = (new A())->foo();',
                'assertions' => [
                    '$a===' => 'string',
                ],
            ],
            'inheritTemplatedInterfaceDocblockAgreeingWithAnother' => [
                'code' => '<?php
                    /** @template T */
                    interface I1 {
                        /** @return T */
                        public function foo();
                    }
                    interface I2 {
                        /** @return string */
                        public function foo();
                    }
                    /** @implements I1<string> */
                    final class A implements I1, I2 {
                        public function foo() {
                            return "hello";
                        }
                    }

                    $a = (new A())->foo();',
                'assertions' => [
                    '$a===' => 'string',
                ],
            ],
            'inheritNarrowerDocblockOfExtendingInterface' => [
                'code' => '<?php
                    interface I1 {
                        /** @return string|int */
                        public function foo();
                    }
                    interface I2 extends I1 {
                        /** @return string */
                        public function foo();
                    }
                    final class A implements I1, I2 {
                        public function foo() {
                            return "hello";
                        }
                    }

                    $a = (new A())->foo();',
                'assertions' => [
                    '$a===' => 'string',
                ],
            ],
            'inheritInterfacesWithDocblocksOverlappingOnlyInEmptyArray' => [
                'code' => '<?php
                    interface I1 {
                        /** @return array<int, string> */
                        public function foo();
                    }
                    interface I2 {
                        /** @return array<int, int> */
                        public function foo();
                    }
                    final class A implements I1, I2 {
                        public function foo() {
                            return [];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType'],
            ],
            'inheritInterfacesWithDocblocksOverlappingOnlyInEmptyArrayAndAnotherType' => [
                'code' => '<?php
                    interface I1 {
                        /** @return list<string>|int */
                        public function foo();
                    }
                    interface I2 {
                        /** @return list<int>|int */
                        public function foo();
                    }
                    interface I3 {
                        /** @return list<bool> */
                        public function foo();
                    }
                    final class A implements I1, I2, I3 {
                        public function foo() {
                            return [];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType'],
            ],
            'interfaceReturnType' => [
                'code' => '<?php
                    interface A {
                        /** @return string|null */
                        public function blah();
                    }

                    class B implements A {
                        public function blah() {
                            return rand(0, 10) === 4 ? "blah" : null;
                        }
                    }

                    $blah = (new B())->blah();',
            ],
            'interfaceExtendsTraversable' => [
                'code' => '<?php
                    /**
                     * @extends IteratorAggregate<mixed, mixed>
                     * @extends ArrayAccess<mixed, mixed>
                     */
                    interface Collection extends Countable, IteratorAggregate, ArrayAccess {}

                    function takesCollection(Collection $c): void {
                        takesIterable($c);
                    }

                    function takesIterable(iterable $i): void {}',
            ],
            'interfaceInstanceofInterfaceOrClass' => [
                'code' => '<?php
                    interface A {}
                    class B extends Exception {}

                    function foo(Throwable $e): void {
                        if ($e instanceof A || $e instanceof B) {
                            return;
                        }

                        return;
                    }

                    class C extends Exception {}
                    interface D {}

                    function bar(Throwable $e): void {
                        if ($e instanceof C || $e instanceof D) {
                            return;
                        }

                        return;
                    }',
            ],
            'filterIteratorExtension' => [
                'code' => '<?php
                    /**
                     * @extends Iterator<mixed, mixed>
                     */
                    interface I2 extends Iterator {}

                    /**
                     * @extends FilterIterator<mixed, mixed, Iterator<mixed, mixed>>
                     */
                    class DedupeIterator extends FilterIterator {
                        public function __construct(I2 $i) {
                            parent::__construct($i);
                        }

                        public function accept() : bool {
                            return true;
                        }
                    }',
            ],
            'interfacInstanceMayContainOtherInterfaceInstance' => [
                'code' => '<?php
                    interface I1 {}
                    interface I2 {}
                    class C implements I1,I2 {}

                    function f(I1 $a, I2 $b): bool {
                        return $a === $b;
                    }

                    /**
                     * @param  array<I1> $a
                     * @param  array<I2> $b
                     */
                    function g(array $a, array $b): bool {
                        return $a === $b;
                    }

                    $o = new C;
                    f($o, $o);',
            ],
            'interfacePropertyIntersection' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        public $a;
                    }

                    class B extends A implements I {}

                    interface I {}

                    function takeI(I $i) : void {
                        if ($i instanceof A) {
                            echo $i->a;
                            $i->a = "hello";
                        }
                    }',
            ],
            'interfacePropertyIntersectionMockPropertyAccess' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        private $a;
                    }

                    /** @psalm-override-property-visibility */
                    interface I {}

                    function takeI(I $i) : void {
                        if ($i instanceof A) {
                            echo $i->a;
                            $i->a = "hello";
                        }
                    }',
            ],
            'interfacePropertyIntersectionMockMethodAccess' => [
                'code' => '<?php
                    class A {
                        private function foo() : void {}
                    }

                    /** @psalm-override-method-visibility */
                    interface I {}

                    function takeI(I $i) : void {
                        if ($i instanceof A) {
                            $i->foo();
                        }
                    }

                    function takeA(A $a) : void {
                        if ($a instanceof I) {
                            $a->foo();
                        }
                    }',
            ],
            'docblockParamInheritance' => [
                'code' => '<?php
                    interface I {
                        /** @param string[] $f */
                        function foo(array $f) : void {}
                    }

                    class C implements I {
                        /** @var string[] */
                        private $f = [];

                        /**
                         * {@inheritdoc}
                         */
                        public function foo(array $f) : void {
                            $this->f = $f;
                        }
                    }

                    class C2 implements I {
                        /** @var string[] */
                        private $f = [];

                        /**
                         * {@inheritDoc}
                         */
                        public function foo(array $f) : void {
                            $this->f = $f;
                        }
                    }',
            ],
            'allowStaticCallOnInterfaceMethod' => [
                'code' => '<?php
                    interface IFoo {
                        public static function doFoo() : void;
                    }

                    function bar(IFoo $i) : void {
                        $i::doFoo();
                    }',
            ],
            'inheritSystemInterface' => [
                'code' => '<?php
                    interface I extends \RecursiveIterator {}

                    function f(I $c): void {
                        $c->current();
                        $c->hasChildren();
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
            ],
            'inheritGrandparentMethodsOfSystemInterfaces' => [
                'code' => '<?php
                    /** @template-extends RecursiveIterator<int, string> */
                    interface R extends \RecursiveIterator {}

                    interface SubR extends R {}

                    /** @template-extends SeekableIterator<int, float> */
                    interface S extends \SeekableIterator {}

                    /** @template-extends OuterIterator<int, bool> */
                    interface O extends \OuterIterator {}

                    function r(): SubR {
                        throw new RuntimeException();
                    }

                    function s(): S {
                        throw new RuntimeException();
                    }

                    function o(): O {
                        throw new RuntimeException();
                    }

                    $r_current = r()->current();
                    $s_key = s()->key();
                    $s_current = s()->current();
                    $o_current = o()->current();',
                'assertions' => [
                    '$r_current===' => 'null|string',
                    '$s_key===' => 'int|null',
                    '$s_current===' => 'float|null',
                    '$o_current===' => 'bool|null',
                ],
            ],
            'abstractClassImplementingUserInterfaceOfSystemInterface' => [
                'code' => '<?php
                    /** @template-extends RecursiveIterator<int, string> */
                    interface R extends \RecursiveIterator {}

                    abstract class C implements R {}

                    function c(): C {
                        throw new RuntimeException();
                    }

                    $current = c()->current();',
                'assertions' => [
                    '$current===' => 'null|string',
                ],
            ],
            'intersectMixedTypes' => [
                'code' => '<?php
                    interface IFoo {
                        function foo() : string;
                    }

                    interface IBar {
                        function foo() : string;
                    }

                    /** @param IFoo&IBar $i */
                    function iFooFirst($i) : string {
                        return $i->foo();
                    }

                    /** @param IBar&IFoo $i */
                    function iBarFirst($i) : string {
                        return $i->foo();
                    }',
            ],
            'intersectionObjectTypes' => [
                'code' => '<?php

                    class C {}

                    interface IFoo {
                        function foo() : object;
                    }

                    interface IBar {
                        function foo() : C;
                    }

                    /** @param IFoo&IBar $i */
                    function iFooFirst($i) : C {
                        return $i->foo();
                    }

                    /** @param IBar&IFoo $i */
                    function iBarFirst($i) : C {
                        return $i->foo();
                    }',
            ],
            'noTypeCoercionWhenIntersectionMatches' => [
                'code' => '<?php
                    interface I1 {}
                    interface I2 {}
                    class A implements I1 {}

                    /** @param A|I2 $i */
                    function foo($i) : void {}

                    /** @param I1&I2 $i */
                    function bar($i) : void {
                        foo($i);
                    }',
            ],
            'intersectIterators' => [
                'code' => '<?php
                    interface A {} function takesA(A $p): void {}
                    interface B {} function takesB(B $p): void {}

                    /** @psalm-param iterable<A>&iterable<B> $i */
                    function takesIntersectionOfIterables(iterable $i): void {
                        foreach ($i as $c) {
                            takesA($c);
                            takesB($c);
                        }
                    }

                    /** @psalm-param iterable<A&B> $i */
                    function takesIterableOfIntersections(iterable $i): void {
                        foreach ($i as $c) {
                            takesA($c);
                            takesB($c);
                        }
                    }',
            ],
            'inheritDocFromObviousInterface' => [
                'code' => '<?php
                    interface I1 {
                        /**
                         * @param string $type
                         * @return bool
                         */
                        public function takesString($type);
                    }

                    interface I2 extends I1 {
                        public function takesString($type);
                    }

                    class C implements I2 {
                        public function takesString($type) {
                            return true;
                        }
                    }',
            ],
            'correctClassCasing' => [
                'code' => '<?php
                    interface F {
                        /**
                         * @return static
                         * @psalm-mutation-free
                         */
                        public function m(): self;
                    }

                    abstract class G implements F {}

                    class H extends G {
                        /**
                         * @return static
                         * @psalm-mutation-free
                         */
                        public function m(): F {
                            return $this;
                        }
                    }

                    function f1(F $f) : void {
                        $f->m()->m();
                    }

                    function f2(G $f) : void {
                        $f->m()->m();
                    }

                    function f3(H $f) : void {
                        $f->m()->m();
                    }',
            ],
            'dontModifyAfterUnnecessaryAssertion' => [
                'code' => '<?php
                    class A {}
                    interface I {}

                    /**
                     * @param A&I $a
                     * @return A&I
                     */
                    function foo(I $a) {
                        /** @psalm-suppress RedundantConditionGivenDocblockType */
                        assert($a instanceof A);
                        return $a;
                    }',
            ],
            'interfaceAssertionOnClassInterfaceUnion' => [
                'code' => '<?php
                    class SomeClass {}

                    interface SomeInterface {
                        public function doStuff(): void;
                    }

                    function takesAorB(SomeClass|SomeInterface $some): void {
                        if ($some instanceof SomeInterface) {
                            $some->doStuff();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'interfacePropertyWithGetHook' => [
                'code' => '<?php
                    interface I {
                        public string $value { get; }
                    }

                    class A implements I {
                        public string $value {
                            get => "hello";
                        }
                    }

                    function test(I $r): string {
                        return $r->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithSetHook' => [
                'code' => '<?php
                    interface I {
                        public string $value { set; }
                    }

                    class A implements I {
                        private string $_value = "hello";

                        public string $value = "default" {
                            set => $this->_value = $value;
                        }
                    }

                    function test(I $w): void {
                        $w->value = "test";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithBothHooks' => [
                'code' => '<?php
                    interface I {
                        public string $name { get; set; }
                    }

                    class A implements I {
                        private string $_name = "hello";

                        public string $name {
                            get => $this->_name;
                            set => $this->_name = $value;
                        }
                    }

                    function test(I $rw): void {
                        $rw->name = "test";
                        echo $rw->name;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyTypesWithSelfStaticTemplatesAndConstants' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     */
                    interface Node
                    {
                        public const array KINDS = ["leaf" => 1, "branch" => 2];

                        public ?self $parent { get; }

                        /** @var list<static> */
                        public array $children { get; }

                        /** @var ArrayObject<int, T> */
                        public ArrayObject $items { get; }

                        /** @var key-of<self::KINDS> */
                        public string $kind { get; set; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyRedeclaredWithoutTheDocblockTypeOfTheParentInterface' => [
                'code' => '<?php
                    interface HasItems
                    {
                        /** @var ArrayObject<int, string> */
                        public ArrayObject $items { get; }
                    }

                    interface HasWritableItems extends HasItems
                    {
                        public ArrayObject $items { get; set; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'missingClassesInTheTypesOfInterfacePropertiesAreSuppressed' => [
                'code' => '<?php
                    interface HasItems
                    {
                        /**
                         * @var list<Missing>
                         * @psalm-suppress UndefinedDocblockClass
                         */
                        public array $items { get; }
                    }

                    /** @psalm-suppress UndefinedClass */
                    interface HasItem
                    {
                        public Missing $item { get; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithBothHooksImplementedByAStoredProperty' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    final class Plain implements I {
                        public int $v = 1;
                    }

                    final class OnlyAGetHook implements I {
                        public int $v = 1 {
                            get => $this->v + 1;
                        }
                    }

                    final class OnlyASetHook implements I {
                        public int $v = 1 {
                            set => $value + 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithGetHookImplementedWithARestrictedSetVisibility' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; }
                    }

                    final class ProtectedSet implements I {
                        public protected(set) int $v = 1;
                    }

                    final class PrivateSet implements I {
                        public private(set) int $v = 1;
                    }

                    final class ReadonlyProperty implements I {
                        public function __construct(public readonly int $v) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyInheritedFromAnAbstractClassWithoutItsSetHook' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    abstract class P implements I {
                        public int $v {
                            get => 1;
                        }
                    }

                    final class X extends P {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyReadInAnAbstractClassThatDoesNotDeclareIt' => [
                'code' => '<?php
                    interface HasId {
                        public int $id { get; }
                    }

                    abstract class Model implements HasId {
                        public function getId(): int {
                            return $this->id;
                        }
                    }

                    final class User extends Model {
                        public int $id = 1;
                    }

                    function getModelId(Model $model): int {
                        return $model->id;
                    }

                    echo (new User())->getId();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWrittenInAnAbstractClassThatDoesNotDeclareIt' => [
                'code' => '<?php
                    interface HasId {
                        public int $id { get; set; }
                    }

                    abstract class Model implements HasId {
                        public function reset(): int {
                            $this->id = 2;

                            return $this->id;
                        }
                    }

                    function setModelId(Model $model): int {
                        $model->id = 3;

                        return $model->id;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassGivenByAParentInterfaceOrAnAbstractParent' => [
                'code' => '<?php
                    interface I {
                        public int $x { get; }
                    }

                    interface J extends I {}

                    abstract class ThroughInterface implements J {
                        public function g(): int {
                            return $this->x;
                        }
                    }

                    abstract class P implements I {}

                    abstract class ThroughParent extends P {
                        public function g(): int {
                            return $this->x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassIsTheOneOfTheMostDerivedInterface' => [
                'code' => '<?php
                    interface I {
                        public int|string $x { get; }
                    }

                    interface J extends I {
                        public int $x { get; }
                    }

                    abstract class Both implements I, J {
                        public function g(): int {
                            return $this->x;
                        }
                    }

                    abstract class P implements I {}

                    abstract class Child extends P implements J {
                        public function g(): int {
                            return $this->x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'genericInterfacePropertyOfAnAbstractClass' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {
                        /** @var T */
                        public mixed $value { get; }
                    }

                    /** @implements Box<int> */
                    abstract class IntBox implements Box {
                        public function g(): int {
                            return $this->value;
                        }
                    }

                    /**
                     * @template U
                     * @implements Box<list<U>>
                     */
                    abstract class ListBox implements Box {
                        /** @return list<U> */
                        public function g(): array {
                            return $this->value;
                        }
                    }

                    /** @param ListBox<string> $box */
                    function first(ListBox $box): ?string {
                        return $box->value[0] ?? null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyOfTheClassATraitOrAParentWinsOverTheOneOfTheInterface' => [
                'code' => '<?php
                    interface I {
                        public int|string $x { get; }
                    }

                    trait T {
                        public int $x = 1;
                    }

                    abstract class Declared implements I {
                        public int $x = 1;

                        public function g(): int {
                            return $this->x;
                        }
                    }

                    abstract class FromTrait implements I {
                        use T;

                        public function g(): int {
                            return $this->x;
                        }
                    }

                    abstract class P {
                        public int $x = 1;
                    }

                    abstract class FromParent extends P implements I {
                        public function g(): int {
                            return $this->x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWinsOverThePrivateOneOfTheParentOfAnAbstractClass' => [
                'code' => '<?php
                    interface I {
                        public int $x { get; }
                    }

                    abstract class P {
                        private string $x = "";

                        public function p(): string {
                            return $this->x;
                        }
                    }

                    abstract class M extends P implements I {
                        public function g(): int {
                            return $this->x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassImplementedWithARestrictedSetVisibility' => [
                'code' => '<?php
                    interface I {
                        public int $x { get; }
                    }

                    abstract class M implements I {
                        public function g(): int {
                            return $this->x;
                        }
                    }

                    final class PrivateSet extends M {
                        public private(set) int $x = 1;
                    }

                    final class ReadonlyProperty extends M {
                        public function __construct(public readonly int $x) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassIntersectedWithAnInterface' => [
                'code' => '<?php
                    interface I {
                        public int|string $x { get; }
                    }

                    interface J extends I {
                        public int $x { get; set; }
                    }

                    abstract class M implements I {}

                    function read(M $m): int {
                        return $m instanceof J ? $m->x : 0;
                    }

                    function write(M&J $m): void {
                        $m->x = 1;
                    }

                    function writeInterfaceFirst(J&M $m): int {
                        $m->x = 1;

                        return $m->x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'setOnlyInterfacePropertyOfAnAbstractClassReadAfterAWriteThroughAnotherInterface' => [
                'code' => '<?php
                    interface WriteOnly {
                        public int $x { set; }
                    }

                    interface Both {
                        public int $x { get; set; }
                    }

                    abstract class M implements WriteOnly {}

                    function f(M&Both $m): int {
                        $m->x = 1;

                        return $m->x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassWithTheHooksOfTwoInterfaces' => [
                'code' => '<?php
                    interface Readable {
                        public int $x { get; }
                    }

                    interface Writable {
                        public int $x { set; }
                    }

                    abstract class ReadableFirst implements Readable, Writable {
                        public function reset(): int {
                            $this->x = 1;

                            return $this->x;
                        }
                    }

                    abstract class WritableFirst implements Writable, Readable {
                        public function reset(): int {
                            $this->x = 1;

                            return $this->x;
                        }
                    }

                    abstract class P implements Writable {}

                    abstract class Child extends P implements Readable {}

                    function read(Child $c): int {
                        return $c->x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassReadAsTheInterfaceWithTheGetHookGivesIt' => [
                'code' => '<?php
                    /** @template T */
                    interface Readable {
                        /** @var T */
                        public mixed $x { get; }
                    }

                    /** @template T */
                    interface Writable {
                        /** @var T */
                        public mixed $x { set; }
                    }

                    /**
                     * @implements Writable<int>
                     * @implements Readable<int|string>
                     */
                    abstract class M implements Writable, Readable {
                        public function write(): int|string {
                            $this->x = 1;

                            return $this->x;
                        }
                    }

                    /** @var M $m */
                    $x = $m->x;',
                'assertions' => ['$x===' => 'int|string'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassAssignedThroughItsSetHook' => [
                'code' => '<?php
                    interface Both {
                        public float $x { get; set; }
                    }

                    abstract class M implements Both {}

                    /** @var M $m */
                    $assigned = $m->x = 1;',
                'assertions' => ['$assigned===' => '1'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassAssignedThroughTheSetHookOfAnotherInterface' => [
                'code' => '<?php
                    interface Readable {
                        public float $x { get; }
                    }

                    interface Writable {
                        public float $x { set; }
                    }

                    abstract class M implements Readable, Writable {}

                    /** @var M $m */
                    $assigned = $m->x = 1;',
                'assertions' => ['$assigned===' => '1'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassReadWithTheGetHookOfTheExtendedInterface' => [
                'code' => '<?php
                    interface Readable {
                        public int|string $x { get; }
                    }

                    interface Both extends Readable {
                        public int $x { set; }
                    }

                    interface OtherReadable {
                        public int|string $x { get; }
                    }

                    interface Writable {
                        public int|string $x { set; }
                    }

                    abstract class M implements Both {}

                    abstract class ChildFirst implements Both, Readable {}

                    abstract class BeforeAnother implements Both, OtherReadable {}

                    abstract class AfterAnother implements Writable, Both {}

                    function f(M $m): int {
                        return $m->x;
                    }

                    function g(ChildFirst $m): int {
                        return $m->x;
                    }

                    function h(BeforeAnother $m): int {
                        return $m->x;
                    }

                    function i(AfterAnother $m): int {
                        return $m->x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'getOnlyInterfacePropertyOfAnAbstractClassUnsetWithASetHookOfAnotherInterface' => [
                'code' => '<?php
                    interface Readable {
                        public int $x { get; }
                    }

                    interface Writable {
                        public int $x { set; }
                    }

                    abstract class M implements Readable, Writable {
                        public function clear(): void {
                            unset($this->x);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassIntersectedWithAClass' => [
                'code' => '<?php
                    interface I {
                        public int|string $x { get; }
                    }

                    abstract class M implements I {}

                    class C {
                        public int $x = 1;
                    }

                    interface K {}

                    function read(K&M&C $o): int {
                        $o->x = 2;

                        return $o->x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyOfAConcreteClassHasTheDocblockTypeOfTheInterfaceOfItsAbstractParent' => [
                'code' => '<?php
                    /** @template T */
                    interface HasItems {
                        /** @var list<T> */
                        public array $items { get; }
                    }

                    /** @implements HasItems<int> */
                    abstract class P implements HasItems {}

                    final class A extends P {
                        public array $items = [1];
                    }

                    $items = (new A())->items;',
                'assertions' => ['$items===' => 'list<int>'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyImplementedWithAHookOfTheParentClass' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    abstract class P implements I {
                        public int $v {
                            get => 1;
                        }
                    }

                    final class A extends P {
                        public int $v {
                            set {
                                echo $value;
                            }
                        }
                    }

                    class Stored {
                        public int $v = 1;
                    }

                    final class B extends Stored implements I {
                        public int $v {
                            get => 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithGetHookAfterInstanceofNarrowing' => [
                'code' => '<?php
                    interface FieldInterface {}

                    interface LabelableInterface {
                        public bool $hasLabel { get; }
                    }

                    function test(FieldInterface $field): bool {
                        if ($field instanceof LabelableInterface) {
                            $label = $field->hasLabel;
                            return $label;
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithSetHookOnIntersection' => [
                'code' => '<?php
                    interface FieldInterface {}

                    interface LabelableInterface {
                        public bool $hasLabel { set; }
                    }

                    function test(FieldInterface&LabelableInterface $field): void {
                        $field->hasLabel = true;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithGetHookFetchedByLiteralName' => [
                'code' => '<?php
                    interface I {
                        public string $value { get; }
                    }

                    function test(I $r): string {
                        return $r->{"value"};
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithGetHookOnThreeMemberIntersection' => [
                'code' => '<?php
                    interface FieldInterface {}
                    interface RequiredInterface {}

                    interface LabelableInterface {
                        public bool $hasLabel { get; }
                    }

                    function test(FieldInterface $field): bool {
                        if ($field instanceof RequiredInterface && $field instanceof LabelableInterface) {
                            return $field->hasLabel;
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithHooksInheritedFromParentInterface' => [
                'code' => '<?php
                    interface LabelableInterface {
                        public bool $hasLabel { get; set; }
                    }

                    interface CheckboxInterface extends LabelableInterface {}

                    function test(CheckboxInterface $checkbox): bool {
                        $checkbox->hasLabel = true;
                        return $checkbox->hasLabel;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithGenericGetHookAfterPlainInterface' => [
                'code' => '<?php
                    interface A {}

                    /** @template T */
                    interface B {
                        /** @var T */
                        public mixed $bar { get; }
                    }

                    /** @return A&B<int> */
                    function getIt(): A&B {
                        throw new RuntimeException();
                    }

                    $x = getIt()->bar;',
                'assertions' => [
                    '$x===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithGenericGetHookBeforePlainInterface' => [
                'code' => '<?php
                    interface A {}

                    /** @template T */
                    interface B {
                        /** @var T */
                        public mixed $bar { get; }
                    }

                    /** @return B<int>&A */
                    function getIt(): B&A {
                        throw new RuntimeException();
                    }

                    $x = getIt()->bar;',
                'assertions' => [
                    '$x===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithGenericGetHookOnThreeMemberIntersection' => [
                'code' => '<?php
                    interface A {}
                    interface C {}

                    /** @template T */
                    interface B {
                        /** @var T */
                        public mixed $bar { get; }
                    }

                    /** @return A&C&B<int> */
                    function getIt(): A&C&B {
                        throw new RuntimeException();
                    }

                    $x = getIt()->bar;',
                'assertions' => [
                    '$x===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'genericClassPropertyFetchedThroughIntersectionWithInterface' => [
                'code' => '<?php
                    interface A {}

                    /** @template T */
                    class Box {
                        /** @var T */
                        public mixed $value;

                        /** @param T $value */
                        public function __construct(mixed $value) {
                            $this->value = $value;
                        }
                    }

                    /** @return A&Box<int> */
                    function getIt(): A&Box {
                        throw new RuntimeException();
                    }

                    $x = getIt()->value;',
                'assertions' => [
                    '$x===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithGetHookReadOnInterfaceAndClassIntersection' => [
                'code' => '<?php
                    class Foo {}

                    interface L {
                        public bool $x { get; set; }
                    }

                    function test(L&Foo $o): bool {
                        return $o->x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithSetHookOnInterfaceAndClassIntersection' => [
                'code' => '<?php
                    class Foo {}

                    interface L {
                        public bool $x { get; set; }
                    }

                    function test(L&Foo $o): void {
                        $o->x = true;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithSetHookOnClassAndInterfaceIntersection' => [
                'code' => '<?php
                    class Foo {}

                    interface L {
                        public bool $x { get; set; }
                    }

                    function test(Foo&L $o): void {
                        $o->x = true;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithSetHookAfterInstanceofNarrowing' => [
                'code' => '<?php
                    class Foo {}

                    interface L {
                        public bool $x { get; set; }
                    }

                    function test(Foo $o): void {
                        if ($o instanceof L) {
                            $o->x = true;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithHooksOnAbstractClassIntersection' => [
                'code' => '<?php
                    abstract class C {}

                    interface L {
                        public bool $x { get; set; }
                    }

                    function write(C&L $o): void {
                        $o->x = true;
                    }

                    function read(C&L $o): bool {
                        return $o->x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'classPropertyWinsOverInterfaceHookInIntersection' => [
                'code' => '<?php
                    class Decl {
                        public int $v = 1;
                    }

                    interface L {
                        public string $v { get; }
                    }

                    /** @return Decl&L */
                    function classFirst(): Decl&L {
                        throw new RuntimeException();
                    }

                    /** @return L&Decl */
                    function interfaceFirst(): L&Decl {
                        throw new RuntimeException();
                    }

                    $v = classFirst()->v;
                    $w = interfaceFirst()->v;',
                'assertions' => [
                    '$v===' => 'int',
                    '$w===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfaceHookWinsOverPseudoPropertyOfClassInIntersection' => [
                'code' => '<?php
                    /** @property-read string $v */
                    abstract class Magic {
                        public function __get(string $name): mixed {
                            return "";
                        }
                    }

                    interface L {
                        public int $v { get; }
                    }

                    /** @return Magic&L */
                    function classFirst(): Magic&L {
                        throw new RuntimeException();
                    }

                    /** @return L&Magic */
                    function interfaceFirst(): L&Magic {
                        throw new RuntimeException();
                    }

                    $v = classFirst()->v;
                    $w = interfaceFirst()->v;',
                'assertions' => [
                    '$v===' => 'int',
                    '$w===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithObjectShapePropertyKeepsShapeType' => [
                'code' => '<?php
                    class C {}

                    interface L {
                        public mixed $x { get; }
                    }

                    /** @return L&C&object{x: int} */
                    function interfaceFirst(): L&C {
                        throw new RuntimeException();
                    }

                    /** @return C&L&object{x: int} */
                    function classFirst(): C&L {
                        throw new RuntimeException();
                    }

                    $x = interfaceFirst()->x;
                    $y = classFirst()->x;',
                'assertions' => [
                    '$x===' => 'int',
                    '$y===' => 'int',
                ],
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
            'implementedReturnTypeMismatchNamesTheMethodAsWritten' => [
                'code' => '<?php
                    interface I {
                        /** @return int */
                        public function voidImpl();
                    }

                    final class C implements I {
                        /** @return string */
                        public function voidImpl() { return ""; }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:8:37 - The inherited return type \'int\' for I::voidImpl is different to the implemented return type for C::voidImpl',
            ],
            'implementedReturnTypeMismatchNamesAnAliasedTraitMethod' => [
                'code' => '<?php
                    interface I {
                        /** @return void */
                        public function run();
                    }

                    trait T {
                        /** @return bool */
                        public function traitRun() { return true; }
                    }

                    final class C implements I {
                        use T {
                            traitRun as run;
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:8:37 - The inherited return type \'null\' for I::run is different to the implemented return type for T::traitRun',
            ],
            'arrayObjectSortOverrideWithoutFlags' => [
                'code' => '<?php
                    /**
                     * @extends ArrayObject<string, int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class NoFlags extends ArrayObject
                    {
                        public function asort(): bool
                        {
                            return true;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'arrayObjectSortFlagsMustBeInt' => [
                'code' => '<?php
                    /** @param ArrayObject<string, int> $o */
                    function sortObject(ArrayObject $o): void
                    {
                        $o->ksort("x");
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'arrayObjectSortWithFlagsWritesIt' => [
                'code' => '<?php
                    /**
                     * @param ArrayObject<string, int> $o
                     * @psalm-mutation-free
                     */
                    function sortObject(ArrayObject $o): void
                    {
                        $o->asort(SORT_NUMERIC);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'arrayObjectNatsortTakesNoFlags' => [
                'code' => '<?php
                    /** @param ArrayIterator<string, int> $i */
                    function sortIterator(ArrayIterator $i): void
                    {
                        $i->natsort(SORT_STRING);
                    }',
                'error_message' => 'TooManyArguments',
            ],
            'hookedSetterDocblockDoesNotWidenNativeInputType' => [
                'code' => '<?php
                    interface I {
                        public string $value {
                            /** @param mixed $value */
                            set(string|array $value);
                        }
                    }
                    function run(I $i): void {
                        $i->value = 123;
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedUnionSetOnlyArmNotReadable' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            get;
                            set;
                        }
                    }
                    interface J {
                        public bool $value {
                            set;
                        }
                    }
                    function run(I|J $i): bool {
                        $i->value = true;
                        return $i->value;
                    }',
                'error_message' => 'NoInterfaceProperties',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyFetchOnAnIntersectionWithAMissingClass' => [
                'code' => '<?php
                    interface Manager {}

                    /** @psalm-suppress UndefinedClass */
                    function f(Manager $m): void {
                        if ($m instanceof MissingEm) {
                            echo $m->prop;
                        }
                    }',
                'error_message' => 'NoInterfaceProperties',
            ],
            'hookedInvalidDirectWrite' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            set;
                        }
                    }
                    function run(I $i): void {
                        $i->value = "wrong";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedClassControl' => [
                'code' => '<?php

                    final class C {
                        public bool $value = false;
                    }
                    function run(C $i): void {
                        $i->value = "wrong";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedSetOnlyWriteDoesNotMakeReadable' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            set;
                        }
                    }
                    function run(I $i): bool {
                        $i->value = true;
                        return $i->value;
                    }',
                'error_message' => 'NoInterfaceProperties',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedGetOnlyWrite' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            get;
                        }
                    }
                    function run(I $i): void {
                        $i->value = true;
                    }',
                'error_message' => 'NoInterfaceProperties',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedUndeclaredWrite' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            set;
                        }
                    }
                    function run(I $i): void {
                        $i->missing = true;
                    }',
                'error_message' => 'NoInterfaceProperties',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedUnionMustMatchAllArms' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            set;
                        }
                    }
                    interface J {
                        public int $value {
                            set;
                        }
                    }
                    function run(I|J $i): void {
                        $i->value = true;
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedNullableWrite' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            set;
                        }
                    }
                    function run(?I $i): void {
                        $i->value = true;
                    }',
                'error_message' => 'PossiblyNullPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedNullableNarrowedInvalidWrite' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            set;
                        }
                    }
                    function run(?I $i): void {
                        if ($i !== null) {
                            $i->value = "wrong";
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedDynamicInvalidWrite' => [
                'code' => '<?php

                    interface I {
                        public bool $value {
                            set;
                        }
                    }
                    function run(I $i): void {
                        $i->{"value"} = "wrong";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedImplementationWideningDoesNotChangeInterface' => [
                'code' => '<?php

                    interface I {
                        public string $value {
                            set;
                        }
                    }
                    final class C implements I {
                        public string $value = "" {
                            set(string|array $value) {
                                $this->value = is_array($value) ? implode(",", $value) : $value;
                            }
                        }
                    }
                    function run(I $i): void {
                        $i->value = ["wrong"];
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedSetOnlyComparatorDoesNotMakeReadable' => [
                'code' => '<?php

                    class Animal {
                    }
                    final class Dog extends Animal {
                    }
                    /** @template-covariant T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public readonly mixed $value) {
                        }
                    }
                    interface I {
                        /** @var Box<Animal> */
                        public Box $value {
                            set;
                        }
                    }
                    function run(I $i): Box {
                        $i->value = new Box(new Dog());
                        return $i->value;
                    }',
                'error_message' => 'NoInterfaceProperties',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedClassRootInvalid' => [
                'code' => '<?php

                    class Animal {
                    }
                    final class Dog extends Animal {
                    }
                    final class Cat extends Animal {
                    }
                    /** @template T */
                    class Marker {
                    }
                    /** @template T of Animal */
                    interface Sink {
                        /** @var T */
                        public Animal $value {
                            set;
                        }
                    }
                    /** @param Marker<int>&Sink<Dog> $i */
                    function run($i): void {
                        $i->value = new Cat();
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedClassReverseInvalid' => [
                'code' => '<?php

                    class Animal {
                    }
                    final class Dog extends Animal {
                    }
                    final class Cat extends Animal {
                    }
                    /** @template T */
                    class Marker {
                    }
                    /** @template T of Animal */
                    interface Sink {
                        /** @var T */
                        public Animal $value {
                            set;
                        }
                    }
                    /** @param Sink<Dog>&Marker<int> $i */
                    function run($i): void {
                        $i->value = new Cat();
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedGenericRootInvalid' => [
                'code' => '<?php

                    class Animal {
                    }
                    final class Dog extends Animal {
                    }
                    final class Cat extends Animal {
                    }
                    /** @template T */
                    interface Marker {
                    }
                    /** @template T of Animal */
                    interface Sink {
                        /** @var T */
                        public Animal $value {
                            set;
                        }
                    }
                    /** @param Marker<int>&Sink<Dog> $i */
                    function run($i): void {
                        $i->value = new Cat();
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedGenericReverseInvalid' => [
                'code' => '<?php

                    class Animal {
                    }
                    final class Dog extends Animal {
                    }
                    final class Cat extends Animal {
                    }
                    /** @template T */
                    interface Marker {
                    }
                    /** @template T of Animal */
                    interface Sink {
                        /** @var T */
                        public Animal $value {
                            set;
                        }
                    }
                    /** @param Sink<Dog>&Marker<int> $i */
                    function run($i): void {
                        $i->value = new Cat();
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'hookedInheritedGenericInvalid' => [
                'code' => '<?php

                    class Animal {
                    }
                    final class Dog extends Animal {
                    }
                    final class Cat extends Animal {
                    }
                    /** @template T */
                    interface Marker {
                    }
                    /** @template T of Animal */
                    interface Sink {
                        /** @var T */
                        public Animal $value {
                            set;
                        }
                    }
                    /** @extends Sink<Dog> */
                    interface ChildSink extends Sink {
                    }
                    function run(ChildSink $i): void {
                        $i->value = new Cat();
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'assignmentToAPropertyOfAnInterfaceAfterAnIssetOfAnotherOne' => [
                'code' => '<?php
                    interface Shape {}

                    function renameShape(Shape $shape): void {
                        if (!isset($shape->name)) {
                            return;
                        }

                        $shape->label = "renamed";
                    }',
                'error_message' => 'NoInterfaceProperties',
            ],
            'assignmentToAPropertyOfAnInterfaceGivenByAMixinAfterAFetch' => [
                'code' => '<?php
                    final class Data {
                        public int $foo = 0;
                    }

                    /** @mixin Data */
                    interface J {}

                    function f(J $x): int {
                        $old = $x->foo;
                        $x->foo = "bad";

                        return $old;
                    }',
                'error_message' => 'NoInterfaceProperties',
            ],
            'assignmentToAPropertyOfAnInterfaceGivenByAShapeAfterAFetch' => [
                'code' => '<?php
                    interface I {}

                    /** @param I&object{foo: int} $x */
                    function f($x): int {
                        $old = $x->foo;
                        $x->foo = "bad";

                        return $old;
                    }',
                'error_message' => 'NoInterfaceProperties',
            ],
            'unsetOfAPropertyOfAnInterfaceGivenByAMixinAfterAFetchWritesIt' => [
                'code' => '<?php
                    final class Data {
                        public int $foo = 0;
                    }

                    /** @mixin Data */
                    interface J {}

                    /** @psalm-capabilities read-props */
                    function f(J $x): int {
                        $old = $x->foo;
                        unset($x->foo);

                        return $old;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'interfaceExtendsUndefinedInterface' => [
                'code' => '<?php
                    interface Foo extends Bar {}',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:43',
            ],
            'interfaceExtendsUndefinedInterfaceAfterDefinedOne' => [
                'code' => '<?php
                    interface Ok {}
                    interface Foo extends Ok, Missing {}',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:47',
            ],
            'interfaceExtendsUndefinedInterfaceBeforeDefinedOne' => [
                'code' => '<?php
                    interface Ok {}
                    interface Foo extends Missing, Ok {}',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:43',
            ],
            'invalidInterface' => [
                'code' => '<?php
                    class C2 implements A { }',
                'error_message' => 'UndefinedClass',
            ],
            'noInterfacePropertyFetch' => [
                'code' => '<?php
                    interface A { }

                    function fooFoo(A $a): void {
                        if ($a->bar) {

                        }
                    }',
                'error_message' => 'NoInterfaceProperties',
            ],
            'noInterfacePropertyAssignment' => [
                'code' => '<?php
                    interface A { }

                    function fooFoo(A $a): void {
                        $a->bar = 5;
                    }',
                'error_message' => 'NoInterfaceProperties',
            ],
            'noInterfacePropertyFetchOnIntersection' => [
                'code' => '<?php
                    interface A {}
                    interface B {}

                    function fooFoo(A&B $a): void {
                        if ($a->bar) {}
                    }',
                'error_message' => 'NoInterfaceProperties',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noInterfacePropertyAssignmentToGetHookOnIntersection' => [
                'code' => '<?php
                    interface A {}
                    interface B {
                        public bool $bar { get; }
                    }

                    function fooFoo(A&B $a): void {
                        $a->bar = true;
                    }',
                'error_message' => 'NoInterfaceProperties',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noInterfacePropertyAssignmentToGetHookOnInterfaceAndClassIntersection' => [
                'code' => '<?php
                    class Foo {}
                    interface G {
                        public bool $y { get; }
                    }

                    function fooFoo(G&Foo $o): void {
                        $o->y = true;
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noInterfacePropertyAssignmentToGetHookOnClassAndInterfaceIntersection' => [
                'code' => '<?php
                    class Foo {}
                    interface G {
                        public bool $y { get; }
                    }

                    function fooFoo(Foo&G $o): void {
                        $o->y = true;
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noInterfacePropertyAssignmentToGetHookAfterInstanceofNarrowing' => [
                'code' => '<?php
                    class Foo {}
                    interface G {
                        public bool $y { get; }
                    }

                    function fooFoo(Foo $o): void {
                        if ($o instanceof G) {
                            $o->y = true;
                        }
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noInterfacePropertyFetchOnInterfaceAndClassIntersection' => [
                'code' => '<?php
                    class Foo {}
                    interface L {
                        public bool $x { get; set; }
                    }

                    function fooFoo(L&Foo $o): void {
                        echo $o->missing;
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noInterfacePropertyAssignmentOnInterfaceAndClassIntersection' => [
                'code' => '<?php
                    class Foo {}
                    interface L {
                        public bool $x { get; set; }
                    }

                    function fooFoo(L&Foo $o): void {
                        $o->missing = true;
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noInterfacePropertyAssignmentOnFinalClassAndInterfaceIntersection' => [
                'code' => '<?php
                    final class Fin {}
                    interface L {
                        public bool $x { get; set; }
                    }

                    function fooFoo(Fin&L $o): void {
                        $o->x = true;
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noInterfacePropertyAssignmentOnInterfaceAndFinalClassIntersection' => [
                'code' => '<?php
                    final class Fin {}
                    interface L {
                        public bool $x { get; set; }
                    }

                    function fooFoo(L&Fin $o): void {
                        $o->x = true;
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noInterfacePropertyFetchOnInterfaceAndFinalClassWithPlainClassIntersection' => [
                'code' => '<?php
                    class C {}
                    final class Fin extends C {}
                    interface L {
                        public bool $x { get; set; }
                    }

                    function fooFoo(L&C&Fin $o): bool {
                        return $o->x;
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noInterfacePropertyAssignmentOnInterfaceAndFinalClassWithPlainClassIntersection' => [
                'code' => '<?php
                    class C {}
                    final class Fin extends C {}
                    interface L {
                        public bool $x { get; set; }
                    }

                    function fooFoo(L&C&Fin $o): void {
                        $o->x = true;
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noInterfacePropertyAssignmentOnClassWithFinalMemberAndInterfaceIntersection' => [
                'code' => '<?php
                    class C {}
                    final class Fin extends C {}
                    interface L {
                        public bool $x { get; set; }
                    }

                    function fooFoo(C&Fin&L $o): void {
                        $o->x = true;
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'readonlyPrivateParentPropertyAssignedThroughChildAndInterfaceIntersection' => [
                'code' => '<?php
                    interface L {
                        public int $x { get; set; }
                    }

                    class ParentClass {
                        private readonly int $x;

                        public function __construct() {
                            $this->x = 1;
                        }

                        public function write(Child&L $o): void {
                            $o->x = 2;
                        }
                    }

                    class Child extends ParentClass {}',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'readonlyPrivateParentPropertyAssignedThroughInterfaceAndChildIntersection' => [
                'code' => '<?php
                    interface L {
                        public int $x { get; set; }
                    }

                    class ParentClass {
                        private readonly int $x;

                        public function __construct() {
                            $this->x = 1;
                        }

                        public function write(L&Child $o): void {
                            $o->x = 2;
                        }
                    }

                    class Child extends ParentClass {}',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noInterfacePropertyFetchOnInterfaceAndFinalClassIntersection' => [
                'code' => '<?php
                    final class Fin {}
                    interface L {
                        public bool $x { get; set; }
                    }

                    function fooFoo(L&Fin $o): void {
                        echo $o->x;
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithHooksBeforePhp84' => [
                'code' => '<?php
                    interface A {
                        public string $value { get; }
                    }',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'interfacePropertyWithoutHooks' => [
                'code' => '<?php
                    interface A {
                        public string $value;
                    }',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'missingClassInTheDocblockTypeOfAnInterfaceProperty' => [
                'code' => '<?php
                    interface HasItems
                    {
                        /** @var list<Missing> */
                        public array $items { get; }
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:34',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'missingClassInTheNativeTypeOfAnInterfaceProperty' => [
                'code' => '<?php
                    interface HasItem
                    {
                        public Missing $item { get; }
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'missingClassInTheNativeTypeOfAnInterfacePropertyWithADocblockType' => [
                'code' => '<?php
                    interface HasItem
                    {
                        /** @var ArrayObject<int, string>&Missing */
                        public Missing $item { get; }
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32',
                'error_levels' => ['UndefinedDocblockClass'],
                'php_version' => '8.4',
            ],
            'interfacePropertyImplementedWithoutItsSetHook' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    final class A implements I {
                        public int $v {
                            get => 1;
                        }
                    }',
                'error_message' => 'OverriddenPropertyAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36 - Property A::$v does not implement the set hook of I::$v',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyImplementedWithoutItsGetHook' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    final class A implements I {
                        public int $v {
                            set {
                                echo $value;
                            }
                        }
                    }',
                'error_message' => 'OverriddenPropertyAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36 - Property A::$v does not implement the get hook of I::$v',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithSetHookImplementedAsReadonly' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    final class A implements I {
                        public function __construct(public readonly int $v) {}
                    }',
                'error_message' => 'OverriddenPropertyAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:73 - Property A::$v is readonly',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithSetHookImplementedAsPublicSetReadonly' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    final class A implements I {
                        public function __construct(public public(set) readonly int $v) {}
                    }',
                'error_message' => 'OverriddenPropertyAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:85 - Property A::$v does not implement the set hook of I::$v',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithSetHookImplementedAsPublicSetReadonlyInImmutableClass' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    /** @psalm-immutable */
                    final class A implements I {
                        public function __construct(public public(set) readonly int $v) {}
                    }',
                'error_message' => 'Property A::$v does not implement the set hook of I::$v',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithSetHookInheritedAsPublicSetReadonlyFromTaintSpecializedClass' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    /** @psalm-taint-specialize */
                    class P {
                        public function __construct(public public(set) readonly int $v) {}
                    }

                    /** @psalm-taint-specialize */
                    final class A extends P implements I {}',
                'error_message' => 'Property A::$v does not implement the set hook of I::$v',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithSetHookImplementedWithPrivateSet' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    final class A implements I {
                        public private(set) int $v = 1;
                    }',
                'error_message' => 'OverriddenPropertyAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:49 - Property A::$v has a more restrictive set visibility (private(set)) than I::$v',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyImplementedAsPrivate' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; }
                    }

                    final class A implements I {
                        private int $v = 1;
                    }',
                'error_message' => 'OverriddenPropertyAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37 - Property A::$v has different access level than I::$v',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyImplementedByATraitWithoutItsSetHook' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    trait T {
                        public int $v {
                            get => 1;
                        }
                    }

                    final class A implements I {
                        use T;
                    }',
                'error_message' => 'OverriddenPropertyAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36 - Property A::$v does not implement the set hook of I::$v',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyImplementedByAParentClassWithoutItsSetHook' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    class P {
                        public int $v {
                            get => 1;
                        }
                    }

                    final class A extends P implements I {}',
                'error_message' => 'OverriddenPropertyAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:33 - Property A::$v does not implement the set hook of I::$v',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyOfAParentInterfaceImplementedWithoutItsSetHook' => [
                'code' => '<?php
                    interface I {
                        public int $v { get; set; }
                    }

                    interface J extends I {}

                    abstract class P implements J {}

                    final class A extends P {
                        public int $v {
                            get => 1;
                        }
                    }',
                'error_message' => 'OverriddenPropertyAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:36 - Property A::$v does not implement the set hook of I::$v',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithoutASetHookWrittenInAnAbstractClass' => [
                'code' => '<?php
                    interface I {
                        public int $x { get; }
                    }

                    abstract class M implements I {
                        public function g(): void {
                            $this->x = 2;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Cannot modify read-only virtual property M::$x',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithoutAGetHookReadInAnAbstractClass' => [
                'code' => '<?php
                    interface I {
                        public int $x { set; }
                    }

                    abstract class M implements I {
                        public function g(): int {
                            return $this->x;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:36 - Cannot read write-only property M::$x',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyWithoutAGetHookReadOnAnAbstractClass' => [
                'code' => '<?php
                    interface I {
                        public int $x { set; }
                    }

                    abstract class M implements I {}

                    function f(M $m): int {
                        return $m->x;
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32 - Cannot read write-only property M::$x',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassAssignedAnInvalidValue' => [
                'code' => '<?php
                    interface I {
                        public int $x { get; set; }
                    }

                    abstract class M implements I {
                        public function g(): void {
                            $this->x = "a";
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:40',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassReadAsTheInterfaceWithoutTheGetHookGivesIt' => [
                'code' => '<?php
                    interface Readable {
                        public int|string $x { get; }
                    }

                    interface Writable {
                        public int $x { set; }
                    }

                    abstract class M implements Writable, Readable {
                        public function g(): int {
                            return $this->x;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassAssignedWhatTheInterfaceWithTheSetHookRefuses' => [
                'code' => '<?php
                    interface Readable {
                        public int|string $x { get; }
                    }

                    interface Writable {
                        public int $x { set; }
                    }

                    abstract class M implements Readable, Writable {
                        public function g(): void {
                            $this->x = "a";
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractClassAssignedWhatTheFirstInterfaceWithTheSetHookRefuses' => [
                'code' => '<?php
                    interface Readable {
                        public int|string $x { get; }
                    }

                    interface Writable {
                        public int $x { set; }
                    }

                    abstract class M implements Writable, Readable {
                        public function g(): void {
                            $this->x = "a";
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'genericInterfacePropertyOfAnAbstractClassAssignedWhatTheInterfaceWithTheSetHookRefuses' => [
                'code' => '<?php
                    interface Readable {
                        public mixed $x { get; }
                    }

                    /** @template T */
                    interface Writable {
                        /** @var T */
                        public mixed $x { set; }
                    }

                    /** @implements Writable<int> */
                    abstract class M implements Readable, Writable {
                        public function valid(): void {
                            $this->x = 1;
                        }

                        public function invalid(): void {
                            $this->x = "a";
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:40',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyNotDeclaredByAConcreteClass' => [
                'code' => '<?php
                    interface I {
                        public int $x { get; }
                    }

                    final class A implements I {
                        public function g(): int {
                            return $this->x;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:36 - Instance property A::$x is not defined',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyNotDeclaredByAConcreteChildOfAnAbstractClass' => [
                'code' => '<?php
                    interface I {
                        public int $x { get; }
                    }

                    abstract class M implements I {}

                    final class A extends M {
                        public function g(): int {
                            return $this->x;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - Instance property A::$x is not defined',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'interfacePropertyOfAnAbstractParentConflictsWithTheOneOfATrait' => [
                'code' => '<?php
                    interface I {
                        public int|string $x { get; }
                    }

                    trait T {
                        public int $x = 1;
                    }

                    abstract class M implements I {}

                    final class A extends M {
                        use T;
                    }',
                'error_message' => 'DuplicateProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:33 - I and T define the same property ($x) in the composition of A',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'privateInterfacePropertyWithHooks' => [
                'code' => '<?php
                    interface A {
                        private string $value { get; }
                    }',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'protectedInterfacePropertyWithHooks' => [
                'code' => '<?php
                    interface A {
                        protected string $value { get; }
                    }',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'staticInterfacePropertyWithHooks' => [
                'code' => '<?php
                    interface A {
                        public static string $value { get; }
                    }',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'noVisibilityInterfacePropertyWithHooks' => [
                'code' => '<?php
                    interface SomeInterface {
                        string $value { get; }
                    }',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'unimplementedInterfaceMethod' => [
                'code' => '<?php
                    interface A {
                        public function fooFoo() : void;
                    }

                    class B implements A { }',
                'error_message' => 'UnimplementedInterfaceMethod',
            ],
            'unimplementedGrandparentMethodOfSystemInterface' => [
                'code' => '<?php
                    /** @template-extends RecursiveIterator<int, string> */
                    interface R extends \RecursiveIterator {}

                    final class C implements R {
                        public function hasChildren(): bool {
                            return false;
                        }

                        public function getChildren(): ?R {
                            return null;
                        }

                        public function key(): int {
                            return 0;
                        }

                        public function next(): void {}

                        public function rewind(): void {}

                        public function valid(): bool {
                            return false;
                        }
                    }',
                'error_message' => 'UnimplementedInterfaceMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33 - Method current is not defined on class C',
            ],
            'mismatchingInterfaceMethodSignature' => [
                'code' => '<?php
                    interface A {
                        public function fooFoo(int $a): void;
                    }

                    class B implements A {
                        public function fooFoo(string $a): void {

                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'mismatchingInterfaceMethodSignatureInTrait' => [
                'code' => '<?php
                    interface A {
                        public function fooFoo(int $a, int $b): void;
                    }

                    trait T {
                        public function fooFoo(int $a): void {
                        }
                    }

                    class B implements A {
                        use T;
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'mismatchingInterfaceMethodSignatureInImplementer' => [
                'code' => '<?php
                    interface A {
                        public function fooFoo(int $a, int $b): void;
                    }

                    trait T {
                        public function fooFoo(int $a, int $b): void {
                        }
                    }

                    class B implements A {
                        use T;

                        public function fooFoo(int $a): void {
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'mismatchingReturnTypes' => [
                'code' => '<?php
                    interface I1 {
                      public function foo(): string;
                    }
                    interface I2 {
                      public function foo(): int;
                    }
                    class A implements I1, I2 {
                      public function foo(): string {
                        return "hello";
                      }
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'mismatchingDocblockReturnTypes' => [
                'code' => '<?php
                    interface I1 {
                      /** @return string */
                      public function foo();
                    }
                    interface I2 {
                      /** @return int */
                      public function foo();
                    }
                    class A implements I1, I2 {
                      /** @return string */
                      public function foo() {
                        return "hello";
                      }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
            ],
            'nativeReturnTypeDisjointFromInheritedDocblock' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @return int
                         */
                        public function check();
                    }

                    class C implements I
                    {
                        public function check(): bool
                        {
                            return false;
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:50 - The inherited return type \'int\' for I::check is different to the implemented return type for C::check \'bool',
            ],
            'nativeReturnTypeDisjointFromInheritedTemplatedDocblock' => [
                'code' => '<?php
                    /** @template T */
                    interface I {
                        /** @return T */
                        public function check();
                    }

                    /** @implements I<int> */
                    class C implements I
                    {
                        public function check(): bool
                        {
                            return false;
                        }
                    }',
                'error_message' => 'The inherited return type \'int\' for I::check is different to the implemented return type for C::check \'bool',
            ],
            'nativeReturnTypeOnlyCastToInheritedDocblock' => [
                'code' => '<?php
                    interface I {
                        /** @return Stringable */
                        public function render();
                    }

                    class C implements I
                    {
                        public function render(): string
                        {
                            return "x";
                        }
                    }',
                'error_message' => 'The inherited return type \'Stringable\' for I::render is different to the implemented return type for C::render \'string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nativeObjectOnlyCastToInheritedString' => [
                'code' => '<?php
                    interface I {
                        /** @return non-empty-string */
                        public function render();
                    }

                    class C implements I
                    {
                        public function render(): Stringable
                        {
                            return new Exception("x");
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayObjectSortMethodOverriddenAsVoid' => [
                'code' => '<?php
                    /**
                     * @extends ArrayObject<int, int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class C extends ArrayObject
                    {
                        public function asort(): void {}
                    }',
                'error_message' => 'The inherited return type \'true\' for ArrayObject::asort is different to the implemented return type for C::asort \'null',
            ],
            'traitNativeReturnTypeDisjointFromInheritedDocblock' => [
                'code' => '<?php
                    interface I {
                        /** @return int */
                        public function check();
                    }

                    trait T {
                        public function check(): bool
                        {
                            return false;
                        }
                    }

                    class C implements I
                    {
                        use T;
                    }',
                'error_message' => 'The inherited return type \'int\' for I::check is different to the implemented return type for T::check \'bool',
            ],
            'abstractInterfaceImplementsButCallUndefinedMethod' => [
                'code' => '<?php
                    interface I {
                        public function foo() : void;
                    }

                    abstract class A implements I {
                        public function bar(): void {
                            $this->foo2();
                        }
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'abstractInterfaceImplementsWithSubclass' => [
                'code' => '<?php
                    interface I {
                        public function fnc() : void;
                    }

                    abstract class A implements I {}

                    class B extends A {}',
                'error_message' => 'UnimplementedInterfaceMethod',
            ],
            'lessSpecificReturnStatement' => [
                'code' => '<?php
                    interface A {}
                    interface B extends A {}

                    function foo(A $a): B {
                        return $a;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'interfaceInstanceofAndTwoReturns' => [
                'code' => '<?php
                    interface A {}
                    interface B {}

                    class C implements A, B {}

                    function foo(A $i): B {
                        if ($i instanceof B) {
                            return $i;
                        }

                        return $i;
                    }

                    foo(new C);',
                'error_message' => 'InvalidReturnStatement',
            ],
            'deprecatedInterface' => [
                'code' => '<?php
                    /** @deprecated */
                    interface Container {}

                    class A implements Container {}',
                'error_message' => 'DeprecatedInterface',
            ],
            'deprecatedInterfaceWithExtends' => [
                'code' => '<?php
                    /** @deprecated */
                    interface Container {}

                    interface Child extends Container {}',
                'error_message' => 'DeprecatedInterface - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:45 - Container is marked deprecated',
            ],
            'inheritMultipleInterfacesWithConflictingDocblocks' => [
                'code' => '<?php
                    interface I1 {
                        /** @return string */
                        public function foo();
                    }
                    interface I2 {
                        /** @return int */
                        public function foo();
                    }
                    class A implements I1, I2 {
                        public function foo() {
                            return "hello";
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:25 - '
                    . 'The inherited return types \'string\' for I1::foo and \'int\' for I2::foo cannot be satisfied '
                    . 'together by A::foo',
            ],
            'inheritMultipleInterfacesWithConflictingDocblocksInEitherOrder' => [
                'code' => '<?php
                    interface I1 {
                        /** @return string */
                        public function foo();
                    }
                    interface I2 {
                        /** @return int */
                        public function foo();
                    }
                    class A implements I2, I1 {
                        public function foo() {
                            return "hello";
                        }
                    }',
                'error_message' => 'The inherited return types \'string\' for I1::foo and \'int\' for I2::foo cannot be '
                    . 'satisfied together by A::foo',
            ],
            'inheritConflictingDocblocksFromParentClassAndInterface' => [
                'code' => '<?php
                    interface I {
                        /** @return int */
                        public function foo();
                    }
                    abstract class P {
                        /** @return string */
                        abstract public function foo();
                    }
                    final class A extends P implements I {
                        public function foo() {
                            return "hello";
                        }
                    }',
                'error_message' => 'The inherited return types \'int\' for I::foo and \'string\' for P::foo cannot be '
                    . 'satisfied together by A::foo',
            ],
            'inheritConflictingDocblocksThroughInterfaceHierarchy' => [
                'code' => '<?php
                    interface I1 {
                        /** @return string */
                        public function foo();
                    }
                    interface I2 {
                        /** @return int */
                        public function foo();
                    }
                    interface I3 extends I1, I2 {}
                    final class A implements I3 {
                        public function foo() {
                            return "hello";
                        }
                    }',
                'error_message' => 'The inherited return types \'string\' for I1::foo and \'int\' for I2::foo cannot be '
                    . 'satisfied together by A::foo',
            ],
            'inheritConflictingDocblocksInTraitMethod' => [
                'code' => '<?php
                    interface I1 {
                        /** @return string */
                        public function foo();
                    }
                    interface I2 {
                        /** @return int */
                        public function foo();
                    }
                    trait T {
                        public function foo() {
                            return "hello";
                        }
                    }
                    final class A implements I1, I2 {
                        use T;
                    }',
                'error_message' => 'The inherited return types \'string\' for I1::foo and \'int\' for I2::foo cannot be '
                    . 'satisfied together by A::foo',
            ],
            'inheritConflictingTemplatedDocblocks' => [
                'code' => '<?php
                    /** @template T */
                    interface I1 {
                        /** @return T */
                        public function foo();
                    }
                    interface I2 {
                        /** @return string */
                        public function foo();
                    }
                    /** @implements I1<int> */
                    final class A implements I1, I2 {
                        public function foo() {
                            return "hello";
                        }
                    }',
                'error_message' => 'The inherited return types \'int\' for I1::foo and \'string\' for I2::foo cannot be '
                    . 'satisfied together by A::foo',
            ],
            'inheritConflictingNullDocblock' => [
                'code' => '<?php
                    interface I1 {
                        /** @return null */
                        public function foo();
                    }
                    interface I2 {
                        /** @return string */
                        public function foo();
                    }
                    final class A implements I1, I2 {
                        public function foo() {
                            return "hello";
                        }
                    }',
                'error_message' => 'The inherited return types \'null\' for I1::foo and \'string\' for I2::foo cannot be '
                    . 'satisfied together by A::foo',
            ],
            'inheritConflictingDocblocksFromThreeInterfaces' => [
                'code' => '<?php
                    interface I1 {
                        /** @return int|string */
                        public function foo();
                    }
                    interface I2 {
                        /** @return string|bool */
                        public function foo();
                    }
                    interface I3 {
                        /** @return int|bool */
                        public function foo();
                    }
                    final class A implements I1, I2, I3 {
                        public function foo() {
                            return 1;
                        }
                    }',
                'error_message' => 'The inherited return types \'int|string\' for I1::foo, \'bool|string\' for I2::foo and '
                    . '\'bool|int\' for I3::foo cannot be satisfied together by A::foo',
            ],
            'interfaceInstantiation' => [
                'code' => '<?php
                    interface myInterface{}
                    new myInterface();',
                'error_message' => 'InterfaceInstantiation',
            ],
            'nonStaticInterfaceMethod' => [
                'code' => '<?php
                    interface I {
                        public static function m(): void;
                    }
                    class C implements I {
                        public function m(): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'staticInterfaceCall' => [
                'code' => '<?php
                    interface Foo {
                        public static function doFoo();
                    }

                    Foo::doFoo();',
                'error_message' => 'UndefinedClass',
            ],
            'missingReturnType' => [
                'code' => '<?php
                    interface foo {
                        public function withoutAnyReturnType();
                    }',
                'error_message' => 'MissingReturnType',
            ],
            'missingReturnTypeWithInvalidReturnTypeSuppressed' => [
                'code' => '<?php
                    interface foo {
                        public function withoutAnyReturnType();
                    }',
                'error_message' => 'MissingReturnType',
                'error_levels' => ['InvalidReturnType'],
            ],
            'missingParamType' => [
                'code' => '<?php
                    interface foo {
                        public function withoutAnyReturnType($s) : void;
                    }',
                'error_message' => 'MissingParamType',
            ],
            'missingTemplateExtendsInterface' => [
                'code' => '<?php
                    /** @template T */
                    interface A {}
                    interface B extends A {}
                ',
                'error_message' => 'MissingTemplateParam',
            ],
            'missingTemplateExtendsNativeInterface' => [
                'code' => '<?php
                    interface a extends Iterator {
                    }
                ',
                'error_message' => 'MissingTemplateParam',
            ],
            'missingTemplateExtendsNativeMultipleInterface' => [
                'code' => '<?php
                    /**
                     * @extends Iterator<mixed, mixed>
                     */
                    interface a extends Iterator, Traversable {
                    }
                ',
                'error_message' => 'MissingTemplateParam',
            ],
            'reconcileAfterClassInstanceof' => [
                'code' => '<?php
                    interface Base {}

                    class E implements Base {
                        public function bar() : void {}
                    }

                    function foobar(Base $foo) : void {
                        if ($foo instanceof E) {
                            $foo->bar();
                        }

                        $foo->bar();
                    }',
                'error_message' => 'UndefinedInterfaceMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:31',
            ],
            'reconcileAfterInterfaceInstanceof' => [
                'code' => '<?php
                    interface Base {}

                    interface E extends Base {
                        public function bar() : void;
                    }

                    function foobar(Base $foo) : void {
                        if ($foo instanceof E) {
                            $foo->bar();
                        }

                        $foo->bar();
                    }',
                'error_message' => 'UndefinedInterfaceMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:31',
            ],
        ];
    }

    public function testConflictingInheritedReturnTypesAreReportedOnceOnTheMethod(): void
    {
        $this->assertSame(
            [
                'ImplementedReturnTypeMismatch 16: The inherited return type \'string\' for I1::foo is different to '
                    . 'the implemented return type for I3::foo \'bool\'',
                'ImplementedReturnTypeMismatch 11: The inherited return types \'string\' for I1::foo and \'int\' for '
                    . 'I2::foo cannot be satisfied together by A::foo',
            ],
            $this->getIssues(
                '<?php
                interface I1 {
                    /** @return string */
                    public function foo();
                }
                interface I2 {
                    /** @return int */
                    public function foo();
                }
                final class A implements I1, I2 {
                    public function foo() {
                        return "hello";
                    }
                }
                interface I3 extends I1 {
                    /** @return bool */
                    public function foo();
                }
                final class B implements I3 {
                    public function foo() {
                        return true;
                    }
                }',
            ),
        );
    }

    public function testConflictingInheritedReturnTypesDoNotDependOnTheOrderOfTheInterfaces(): void
    {
        $this->assertSame(
            [
                'Trace 27: $a: Bar|Foo|int',
                'Trace 29: $b: Bar|Foo|int',
                'ImplementedReturnTypeMismatch 17: The inherited return types \'Foo\' for I1::foo, \'Bar\' for I2::foo '
                    . 'and \'int\' for I3::foo cannot be satisfied together by A::foo',
                'ImplementedReturnTypeMismatch 22: The inherited return types \'Foo\' for I1::foo, \'Bar\' for I2::foo '
                    . 'and \'int\' for I3::foo cannot be satisfied together by B::foo',
            ],
            $this->getIssues(
                '<?php
                final class Foo {}
                final class Bar {}
                interface I1 {
                    /** @return Foo */
                    public function foo();
                }
                interface I2 {
                    /** @return Bar */
                    public function foo();
                }
                interface I3 {
                    /** @return int */
                    public function foo();
                }
                final class A implements I1, I2, I3 {
                    public function foo() {
                        return 1;
                    }
                }
                final class B implements I1, I3, I2 {
                    public function foo() {
                        return 1;
                    }
                }
                $a = (new A())->foo();
                /** @psalm-trace $a */;
                $b = (new B())->foo();
                /** @psalm-trace $b */;',
            ),
        );
    }

    public function testConflictingNativeInheritedReturnTypesAreOnlyReportedAsSignatureMismatches(): void
    {
        $this->assertSame(
            [
                'MethodSignatureMismatch 8: Method A::foo has no return type, but inherited method I1::foo '
                    . 'declares \'string\'',
                'MethodSignatureMismatch 8: Method A::foo has no return type, but inherited method I2::foo '
                    . 'declares \'int\'',
            ],
            $this->getIssues(
                '<?php
                interface I1 {
                    public function foo(): string;
                }
                interface I2 {
                    public function foo(): int;
                }
                final class A implements I1, I2 {
                    public function foo() {
                        return "hello";
                    }
                }',
            ),
        );
    }

    /**
     * @return list<string>
     */
    private function getIssues(string $code): array
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ' ' . $issue->line_from . ': ' . $issue->message;
        }

        return $issues;
    }
}
