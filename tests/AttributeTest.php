<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class AttributeTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testStubsWithDifferentAttributes(): void
    {
        $this->addStubFile(
            'stubOne.phpstub',
            '<?php
                #[Attribute]
                class Attr {}

                #[Attr]
                class Foo {}
            ',
        );

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo {}
            ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDeprecatedTraitMessageMatchesPhp(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.5', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                #[\Deprecated("use V", "1.0")]
                trait Positional {}

                #[\Deprecated(since: "1.0", message: "use W")]
                trait Named {}

                #[\Deprecated("")]
                trait EmptyMessage {}

                #[\Deprecated(since: "2.0")]
                trait SinceOnly {}

                final class U {
                    use Positional, Named, EmptyMessage, SinceOnly;
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'DeprecatedTrait') {
                $messages[] = $issue->message;
            }
        }

        $this->assertSame(
            [
                'Trait Positional is deprecated, use V',
                'Trait Named is deprecated, use W',
                'Trait EmptyMessage is deprecated',
                'Trait SinceOnly is deprecated',
            ],
            $messages,
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'getAttributesOfAReflectionFunctionOfAMethodReadsTheAttributesOfTheMethod' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class Command
                    {
                        public function __construct(public string $name) {}
                    }

                    final class Jobs
                    {
                        #[Command("purge")]
                        public function purge(): void {}
                    }

                    function commandName(callable $code): string
                    {
                        $reflection = new ReflectionFunction($code(...));

                        return $reflection->getAttributes(Command::class)[0]->newInstance()->name;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'getAttributesAsAFirstClassCallableIsAClosure' => [
                'code' => '<?php
                    final class Jobs
                    {
                        public function getAttributes(string $name): array
                        {
                            return [$name];
                        }
                    }

                    /** @param ReflectionClass<object> $reflection */
                    function readers(ReflectionClass $reflection, Jobs $jobs): array
                    {
                        $of_reflection = $reflection->getAttributes(...);
                        $of_jobs = $jobs->getAttributes(...);

                        return [$of_reflection, $of_jobs];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'getAttributesAppliedPartiallyIsAClosure' => [
                'code' => '<?php
                    /** @param ReflectionClass<object> $reflection */
                    function reader(ReflectionClass $reflection): Closure
                    {
                        return $reflection->getAttributes(?);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'getAttributesCalledStaticallyChecksOnlyTheReflectorsMethod' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS)]
                    final class OnClass {}

                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class OnMethod {}

                    final class Registry
                    {
                        public static function getAttributes(string $name): int
                        {
                            return strlen($name);
                        }
                    }

                    /** @extends ReflectionClass<object> */
                    final class MyReflClass extends ReflectionClass
                    {
                        public function viaParent(): int
                        {
                            return count(parent::getAttributes(OnClass::class)) + Registry::getAttributes(OnMethod::class);
                        }

                        public function reader(): Closure
                        {
                            return parent::getAttributes(?);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'getAttributesOfAUnionOfReflectorsOnlyNeedsOneMemberToAcceptTheAttribute' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
                    final class Command {}

                    /** @param ReflectionClass<object>|ReflectionProperty $reflection */
                    function hasCommand(ReflectionClass|ReflectionProperty $reflection): bool
                    {
                        return $reflection->getAttributes(Command::class) !== [];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'getAttributesOfAUnionWithAnotherClassOrMixedMayAcceptTheAttribute' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class OnMethod {}

                    final class Bag
                    {
                        /** @return list<string> */
                        public function getAttributes(string $name): array
                        {
                            return [$name];
                        }
                    }

                    /** @param ReflectionClass<object>|Bag $reflection */
                    function viaBag(ReflectionClass|Bag $reflection): void
                    {
                        $reflection->getAttributes(OnMethod::class);
                    }

                    /** @param ReflectionClass<object> $reflection */
                    function viaMixed(ReflectionClass $reflection, mixed $other): void
                    {
                        $reflector = rand(0, 1) ? $reflection : $other;
                        $reflector->getAttributes(OnMethod::class);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedMethodCall'],
                'php_version' => '8.1',
            ],
            'getAttributesOfAReceiverWhoseUnionIsHiddenInATemplateOrAConditionalType' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
                    final class Command {}

                    /**
                     * @template T of ReflectionClass|ReflectionProperty
                     * @param T $reflection
                     */
                    function ofATemplate(ReflectionClass|ReflectionProperty $reflection): int
                    {
                        return count($reflection->getAttributes(Command::class));
                    }

                    /**
                     * @return ($isClass is true ? ReflectionClass<object> : ReflectionProperty)
                     */
                    function reflector(bool $isClass): ReflectionClass|ReflectionProperty
                    {
                        return $isClass ? new ReflectionClass(Command::class) : new ReflectionProperty(Command::class, "x");
                    }

                    function ofAConditional(bool $isClass): int
                    {
                        return count(reflector($isClass)->getAttributes(Command::class));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'getAttributesOfAUnionOfAttributeClasses' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class OnMethod {}

                    #[Attribute(Attribute::TARGET_CLASS)]
                    final class OnClass {}

                    #[OnClass]
                    final class X {}

                    /** @param OnMethod::class|OnClass::class $c */
                    function f(string $c): void {
                        (new ReflectionClass(X::class))->getAttributes($c);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getAttributesWithNamedArguments' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS)]
                    class Attr {}

                    class Foo {}

                    $r = new ReflectionClass(Foo::class);
                    $r->getAttributes(name: Attr::class);
                    $r->getAttributes(flags: ReflectionAttribute::IS_INSTANCEOF);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'getAttributesWithAClassNameAsNamedFlags' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_PROPERTY)]
                    class Attr {}

                    class Foo {}

                    $r = new ReflectionClass(Foo::class);
                    $r->getAttributes(flags: Attr::class);',
                'assertions' => [],
                'ignored_issues' => ['InvalidScalarArgument'],
                'php_version' => '8.0',
            ],
            'attributeOfTheClassConstantTargetOnClassConstants' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
                    final class OnConst {}

                    final class K {
                        #[OnConst]
                        public const C = 1;

                        #[OnConst]
                        public const D = 2, E = 3;
                    }
                    echo K::C . K::D . K::E;',
            ],
            'classAndPropertyAttributesExists' => [
                'code' => '<?php
                    namespace Foo;

                    #[\Attribute(\Attribute::TARGET_CLASS)]
                    class Table {
                        public function __construct(public string $name) {}
                    }

                    #[\Attribute(\Attribute::TARGET_PROPERTY)]
                    class Column {
                        public function __construct(public string $name) {}
                    }

                    #[Table(name: "videos")]
                    class Video {
                        #[Column(name: "id")]
                        public string $id = "";

                        #[Column(name: "title")]
                        public string $name = "";
                    }

                    #[Table(name: "users")]
                    class User {
                        public function __construct(
                            #[Column(name: "id")]
                            public string $id,

                            #[Column(name: "name")]
                            public string $name = "",
                        ) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'functionAttributeExists' => [
                'code' => '<?php
                    namespace {
                        #[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_FUNCTION | Attribute::TARGET_PARAMETER)]
                        class Deprecated {}
                    }

                    namespace Foo\Bar {
                        #[\Deprecated]
                        function foo() : void {}
                    }',
            ],
            'paramAttributeExists' => [
                'code' => '<?php
                    namespace {
                        #[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_FUNCTION | Attribute::TARGET_PARAMETER)]
                        class Deprecated {}
                    }

                    namespace Foo\Bar {
                        function foo(#[\Deprecated] string $foo) : void {}
                    }',
            ],
            'testReflectingClass' => [
                'code' => '<?php
                    abstract class BaseAttribute {
                        public function __construct(public string $name) {}
                    }

                    #[Attribute(Attribute::TARGET_CLASS)]
                    class Table extends BaseAttribute {}

                    /** @param class-string $s */
                    function foo(string $s) : void {
                        foreach ((new ReflectionClass($s))->getAttributes(BaseAttribute::class, 2) as $attr) {
                            $attribute = $attr->newInstance();
                            echo $attribute->name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'testReflectingAllAttributes' => [
                'code' => '<?php
                    /** @var class-string $a */
                    $cs = stdClass::class;

                    $a = new ReflectionClass($cs);
                    $b = $a->getAttributes();
                    ',
                'assertions' => [
                    '$b' => 'list<ReflectionAttribute<object>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'convertKeyedArray' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS)]
                    class Route {
                        private $methods = [];
                        /**
                         * @param string[] $methods
                         */
                        public function __construct(array $methods = []) {
                            $this->methods = $methods;
                        }
                    }
                    #[Route(methods: ["GET"])]
                    class HealthController
                    {}',
            ],
            'allowsRepeatableFlag' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_ALL|Attribute::IS_REPEATABLE)] // results in int(127)
                    class A {}
                ',
            ],
            'allowsClassString' => [
                'code' => '<?php

                    #[Attribute(Attribute::TARGET_CLASS)]
                    class Foo
                    {
                        /**
                         * @param class-string<Baz> $_className
                         */
                        public function __construct(string $_className)
                        {
                        }
                    }

                    #[Foo(_className: Baz::class)]
                    class Baz {}',
            ],
            'allowsClassStringFromDifferentNamespace' => [
                'code' => '<?php

                    namespace NamespaceOne {
                        use Attribute;

                        #[Attribute(Attribute::TARGET_CLASS)]
                        class FooAttribute
                        {
                            /** @var class-string */
                            private string $className;

                            /**
                             * @param class-string<FoobarInterface> $className
                             */
                            public function __construct(string $className)
                            {
                                $this->className = $className;
                            }
                        }

                        interface FoobarInterface {}

                        class Bar implements FoobarInterface {}
                    }

                    namespace NamespaceTwo {
                        use NamespaceOne\FooAttribute;
                        use NamespaceOne\Bar as ZZ;

                        #[FooAttribute(className: ZZ::class)]
                        class Baz {}
                    }
                ',
            ],
            'returnTypeWillChange7.1' => [
                'code' => '<?php

                    namespace Rabus\PsalmReturnTypeWillChange;

                    use EmptyIterator;
                    use IteratorAggregate;
                    use ReturnTypeWillChange;

                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    final class EmptyCollection implements IteratorAggregate
                    {
                        #[ReturnTypeWillChange]
                        public function getIterator()
                        {
                            return new EmptyIterator();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.1',
            ],
            'returnTypeWillChange8.1' => [
                'code' => '<?php

                    namespace Rabus\PsalmReturnTypeWillChange;

                    use EmptyIterator;
                    use IteratorAggregate;
                    use ReturnTypeWillChange;

                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    final class EmptyCollection implements IteratorAggregate
                    {
                        #[ReturnTypeWillChange]
                        public function getIterator()
                        {
                            return new EmptyIterator();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'returnTypeWillChangeOnOverrideOfUserDefinedMethodWithoutReturnType' => [
                'code' => '<?php
                    class A {
                        /** @return int */
                        public function run() {
                            return 1;
                        }
                    }

                    final class B extends A {
                        #[ReturnTypeWillChange]
                        public function run(): int {
                            return 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute'],
                'php_version' => '8.1',
            ],
            'returnTypeWillChangeOnMethodAlsoOverridingNativeTentativeMethod' => [
                'code' => '<?php
                    interface TextOffset {
                        public function getOffset(): string;
                    }

                    final class D extends DateTimeImmutable implements TextOffset {
                        /** @psalm-capabilities read-props */
                        #[ReturnTypeWillChange]
                        public function getOffset(): string {
                            return "+00:00";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute', 'ImplementedReturnTypeMismatch'],
                'php_version' => '8.1',
            ],
            'allowDynamicPropertiesPolyfillOnTraitBeforePhp82' => [
                'code' => '<?php
                    namespace {
                        #[Attribute(Attribute::TARGET_CLASS)]
                        final class AllowDynamicProperties {}

                        #[AllowDynamicProperties]
                        trait T {}
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'deprecatedAttributeInAnotherCasingOnTrait' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidClass */
                    #[\deprecated("t")]
                    trait T {}
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'attributeAttributeInAnotherCasing' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidClass */
                    #[attribute(Attribute::TARGET_CLASS)]
                    final class Foo {}

                    #[Foo]
                    final class Bar {}
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'allowDynamicProperties' => [
                'code' => '<?php

                    namespace AllowDynamicPropertiesAttribute;

                    use AllowDynamicProperties;

                    #[AllowDynamicProperties]
                    class Foo
                    {}
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'sensitiveParameter' => [
                'code' => '<?php

                    namespace SensitiveParameter;

                    use SensitiveParameter;

                    class HelloWorld {
                        public function __construct(
                            #[SensitiveParameter] string $password
                        ) {}
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'overrideAttributeOnMethod' => [
                'code' => '<?php

                    namespace OverrideAttributeOnMethod;

                    class ParentClass {
                        public function foo(): void {}
                    }

                    class ChildClass extends ParentClass {
                        #[\Override]
                        public function foo(): void {}
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'overrideAttributeOnProperty' => [
                'code' => '<?php

                    namespace OverrideAttributeOnProperty;

                    class ParentClass {
                        protected int $foo = 1;
                    }

                    class ChildClass extends ParentClass {
                        #[\Override]
                        protected int $foo = 2;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'overrideAttributeOnPromotedProperty' => [
                'code' => '<?php

                    namespace OverrideAttributeOnPromotedProperty;

                    class ParentClass {
                        protected int $foo = 1;
                    }

                    class ChildClass extends ParentClass {
                        public function __construct(
                            #[\Override] protected int $foo = 2
                        ) {}
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'userDefinedOverrideAttributeOnClassConstant' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
                    class Override {}

                    class C {
                        #[Override]
                        public const int K = 1;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'attributeOnEnumCase' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
                    final class OnConst {}

                    enum E {
                        #[OnConst]
                        #[\Deprecated]
                        case A;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'getAttributesOfOverrideOnClassConstantInPhp86' => [
                'code' => '<?php
                    class Foo
                    {
                        public const string BAR = "baz";
                    }

                    $r = new ReflectionClassConstant(Foo::class, "BAR");
                    $r->getAttributes(\Override::class);
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'delayedTargetValidationDefersInternalAttributeTarget' => [
                'code' => '<?php
                    #[\DelayedTargetValidation]
                    #[\Override]
                    final class Delayed {}
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'delayedTargetValidationInSeparateGroupAfterInternalAttribute' => [
                'code' => '<?php
                    class A {
                        #[\NoDiscard]
                        #[\DelayedTargetValidation]
                        public int $foo = 1;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'delayedTargetValidationDefersTheChecksOfInternalAttributes' => [
                'code' => '<?php
                    #[\DelayedTargetValidation]
                    #[\AllowDynamicProperties]
                    trait T {}

                    final class C {
                        public int $x {
                            #[\DelayedTargetValidation]
                            #[\NoDiscard]
                            get => 1;
                        }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'delayedTargetValidationDefersAttributeAttributeTarget' => [
                'code' => '<?php
                    #[\DelayedTargetValidation]
                    #[\Attribute]
                    function f(): void {}
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'createObjectAsAttributeArg' => [
                'code' => '<?php
                    #[Attribute]
                    class B
                    {
                        public function __construct(?array $listOfB = null) {}
                    }

                    #[Attribute(Attribute::TARGET_CLASS)]
                    class A
                    {
                        /**
                         * @param B[] $listOfB
                         */
                        public function __construct(?array $listOfB = null) {}
                    }

                    #[A([new B])]
                    class C {}
                ',
            ],
            'selfInClassAttribute' => [
                'code' => '<?php
                    #[Attribute]
                    class SomeAttr
                    {
                        /** @param class-string $class */
                        public function __construct(string $class) {}
                    }

                    #[SomeAttr(self::class)]
                    class A
                    {
                        #[SomeAttr(self::class)]
                        public const CONST = "const";

                        #[SomeAttr(self::class)]
                        public string $foo = "bar";

                        #[SomeAttr(self::class)]
                        public function baz(): void {}
                    }
                ',
            ],
            'parentInClassAttribute' => [
                'code' => '<?php
                    #[Attribute]
                    class SomeAttr
                    {
                        /** @param class-string $class */
                        public function __construct(string $class) {}
                    }

                    class A {}

                    #[SomeAttr(parent::class)]
                    class B extends A
                    {
                        #[SomeAttr(parent::class)]
                        public const CONST = "const";

                        #[SomeAttr(parent::class)]
                        public string $foo = "bar";

                        #[SomeAttr(parent::class)]
                        public function baz(): void {}
                    }
                ',
            ],
            'classNamesInTraitConstantAttribute' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
                    final class SomeAttr {
                        public function __construct(public string $value) {}
                    }

                    class P {
                        public const IN_PARENT = "parent";
                    }

                    /** @psalm-require-extends P */
                    trait T {
                        public const IN_TRAIT = "trait";

                        #[SomeAttr(self::IN_TRAIT)]
                        public const A = 1;

                        #[SomeAttr(self::IN_CLASS)]
                        public const B = 2;

                        #[SomeAttr(parent::IN_PARENT)]
                        public const C = 3;

                        #[SomeAttr(self::class)]
                        public const D = 4;

                        /** @psalm-suppress UndefinedAttributeClass */
                        #[Missing]
                        public const E = 5;
                    }

                    final class C extends P {
                        use T;

                        public const IN_CLASS = "class";
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'selfInInterfaceAttribute' => [
                'code' => '<?php
                    #[Attribute]
                    class SomeAttr
                    {
                        /** @param class-string $class */
                        public function __construct(string $class) {}
                    }

                    #[SomeAttr(self::class)]
                    interface C
                    {
                        #[SomeAttr(self::class)]
                        public const CONST = "const";

                        #[SomeAttr(self::class)]
                        public function baz(): void {}
                    }
                ',
            ],
            'allowBothParamAndPropertyAttributesForPromotedProperties' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_PARAMETER)]
                    class Foo {}

                    #[Attribute(Attribute::TARGET_PROPERTY)]
                    class Bar {}

                    class Baz
                    {
                        public function __construct(#[Foo, Bar] private int $test) {}
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'multipleAttributesInMultipleGroups' => [
                'code' => '<?php
                    #[Attribute]
                    class A {}
                    #[Attribute]
                    class B {}
                    #[Attribute]
                    class C {}
                    #[Attribute]
                    class D {}

                    #[A, B]
                    #[C, D]
                    class Foo {}
                ',
            ],
            'propertyLevelSuppression' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS)]
                    class ClassAttr {}

                    class Foo
                    {
                        /** @psalm-suppress InvalidAttribute */
                        #[ClassAttr]
                        public string $bar = "baz";
                    }
                ',
            ],
            'suppressionOfAFunctionWithAnAttributeOnAParam' => [
                'code' => '<?php
                    #[Attribute]
                    class Attr {}

                    /** @psalm-suppress UndefinedClass */
                    function get(#[Attr] int $_a): object {
                        return new Missing();
                    }
                ',
            ],
            'invalidAttributeDoesntCrash' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidScalarArgument */
                    #[Attribute("foobar")]
                    class Foo {}

                    #[Foo]
                    class Bar {}
                ',
            ],
            'dontCrashWhenRedefiningStubbedMethodWithFewerParams' => [
                'code' => '<?php
                    if (!class_exists(ArrayObject::class)) {
                        class ArrayObject
                        {
                            public function __construct() {}
                        }
                    }
                ',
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
            'missingAttributeOnClassConstant' => [
                'code' => '<?php
                    final class K {
                        #[\Nope]
                        public const C = 1;
                    }',
                'error_message' => 'UndefinedAttributeClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:27',
            ],
            'attributeOfAnotherTargetOnEnumCase' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class OnlyMethod {}

                    enum E {
                        #[OnlyMethod]
                        case A;
                    }
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:27 - Attribute OnlyMethod cannot be used on a class constant',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'overrideAttributeOnEnumCaseBeforePhp86' => [
                'code' => '<?php
                    enum E {
                        #[\Override]
                        case A;
                    }
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:27 - Attribute Override cannot be used on a class constant',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'attributeOfAnotherTargetOnTraitConstant' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_PROPERTY)]
                    final class OnlyProperties {}

                    trait T {
                        #[OnlyProperties]
                        public const X = 1;
                    }

                    final class C {
                        use T;
                    }
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:27 - Attribute OnlyProperties cannot be used on a class constant',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'undefinedAttributeOnConstantOfNestedTrait' => [
                'code' => '<?php
                    trait Inner {
                        #[Missing]
                        public const X = 1;
                    }

                    trait T {
                        use Inner;
                    }

                    final class C {
                        use T;
                    }
                ',
                'error_message' => 'UndefinedAttributeClass',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'attributeOfAnotherTargetOnClassConstant' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class OnlyMethod {}

                    final class K {
                        #[OnlyMethod]
                        public const C = 1;
                    }',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:27',
            ],
            'returnTypeWillChangeDoesNotSuppressUserDefinedNativeSignature' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @param array<string> $arg
                         * @return string
                         */
                        public function run($arg) : string {
                            return implode("s", $arg);
                        }
                    }

                    class Bar extends Foo {
                        /**
                         * @param array<string> $arg
                         * @return string
                         */
                        #[ReturnTypeWillChange]
                        public function run($arg) {
                            return implode(" ", $arg);
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:17:25 - Method Bar::run',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'returnTypeWillChangeOnOverrideOfUserDefinedMethod' => [
                'code' => '<?php
                    abstract class A {
                        abstract public function run(int $a): array|false;
                    }

                    final class B extends A {
                        #[ReturnTypeWillChange]
                        public function run(int $a): array|false {
                            return false;
                        }
                    }',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:7:27 - ReturnTypeWillChange has no effect on B::run',
                'error_levels' => ['MissingOverrideAttribute'],
                'php_version' => '8.1',
            ],
            'returnTypeWillChangeOnOverrideOfUserDefinedMethodExtendingNative' => [
                'code' => '<?php
                    class P implements Countable {
                        public function count(): int {
                            return 1;
                        }
                    }

                    final class C extends P {
                        #[ReturnTypeWillChange]
                        public function count(): int {
                            return 2;
                        }
                    }',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:9:27 - ReturnTypeWillChange has no effect on C::count',
                'error_levels' => ['MissingOverrideAttribute'],
                'php_version' => '8.1',
            ],
            'attributeClassHasNoAttributeAnnotation' => [
                'code' => '<?php
                    class A {}

                    #[A]
                    class B {}',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:23',
            ],
            'missingAttributeOnClass' => [
                'code' => '<?php
                    use Foo\Bar\Pure;

                    #[Pure]
                    class Video {}',
                'error_message' => 'UndefinedAttributeClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:23',
            ],
            'missingAttributeOnProperty' => [
                'code' => '<?php
                    use Foo\Bar\Pure;

                    class Baz
                    {
                        #[Pure]
                        public string $foo = "bar";
                    }
                ',
                'error_message' => 'UndefinedAttributeClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:27',
            ],
            'missingAttributeOnFunction' => [
                'code' => '<?php
                    use Foo\Bar\Pure;

                    #[Pure]
                    function foo() : void {}',
                'error_message' => 'UndefinedAttributeClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:23',
            ],
            'missingAttributeOnParam' => [
                'code' => '<?php
                    use Foo\Bar\Pure;

                    function foo(#[Pure] string $str) : void {}',
                'error_message' => 'UndefinedAttributeClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36',
            ],
            'missingAttributeOnUntypedParam' => [
                'code' => '<?php
                    use Foo\Bar\Pure;

                    /** @psalm-suppress MissingParamType */
                    function foo(#[Pure] $str) : void {}',
                'error_message' => 'UndefinedAttributeClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36',
            ],
            'missingAttributeOnParamWithMismatchingDocblockType' => [
                'code' => '<?php
                    use Foo\Bar\Pure;

                    /**
                     * @param int $str
                     * @psalm-suppress MismatchingDocblockParamType
                     */
                    function foo(#[Pure] string $str) : void {}',
                'error_message' => 'UndefinedAttributeClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:36',
            ],
            'tooFewArgumentsToAttributeConstructor' => [
                'code' => '<?php
                    namespace Foo;

                    #[\Attribute(\Attribute::TARGET_CLASS)]
                    class Table {
                        public function __construct(public string $name) {}
                    }

                    #[Table()]
                    class Video {}',
                'error_message' => 'TooFewArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:23',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'invalidArgument' => [
                'code' => '<?php
                    #[Attribute]
                    class Foo
                    {
                        public function __construct(int $i)
                        {
                        }
                    }

                    #[Foo("foo")]
                    class Bar{}',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:27',
            ],
            'classAttributeUsedOnFunction' => [
                'code' => '<?php
                    namespace Foo;

                    #[\Attribute(\Attribute::TARGET_CLASS)]
                    class Table {
                        public function __construct(public string $name) {}
                    }

                    #[Table("videos")]
                    function foo() : void {}',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:23',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'interfaceCannotBeAttributeClass' => [
                'code' => '<?php
                    #[Attribute]
                    interface Foo {}',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:23',
            ],
            'traitCannotBeAttributeClass' => [
                'code' => '<?php
                    #[Attribute]
                    trait Foo {}',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:23',
            ],
            'missingAttributeOnNamespacedTrait' => [
                'code' => '<?php
                    namespace N;

                    #[\Nope]
                    trait T {}

                    final class A {
                        use T;
                    }',
                'error_message' => 'UndefinedAttributeClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:23',
            ],
            'namespacedTraitCannotBeAttributeClass' => [
                'code' => '<?php
                    namespace N {
                        #[\Attribute]
                        trait T {}
                    }

                    namespace {
                        trait T {}
                    }',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:27',
            ],
            'abstractClassCannotBeAttributeClass' => [
                'code' => '<?php
                    #[Attribute]
                    abstract class Baz {}',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:23',
            ],
            'attributeClassCannotHavePrivateConstructor' => [
                'code' => '<?php
                    #[Attribute]
                    class Baz {
                        private function __construct() {}
                    }',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:23',
            ],
            'attributeInvalidTargetClassConst' => [
                'code' => '<?php
                    class Foo {
                        #[Attribute]
                        public const BAR = "baz";
                    }
                ',
                'error_message' => 'InvalidAttribute',
            ],
            'attributeInvalidTargetProperty' => [
                'code' => '<?php
                    class Foo {
                        #[Attribute]
                        public string $bar = "baz";
                    }
                ',
                'error_message' => 'InvalidAttribute',
            ],
            'attributeInvalidTargetMethod' => [
                'code' => '<?php
                    class Foo {
                        #[Attribute]
                        public function bar(): void {}
                    }
                ',
                'error_message' => 'InvalidAttribute',
            ],
            'attributeInvalidTargetFunction' => [
                'code' => '<?php
                    #[Attribute]
                    function foo(): void {}
                ',
                'error_message' => 'InvalidAttribute',
            ],
            'attributeInvalidTargetParameter' => [
                'code' => '<?php
                    function foo(#[Attribute] string $_bar): void {}
                ',
                'error_message' => 'InvalidAttribute',
            ],
            'attributeTargetArgCannotBeVariable' => [
                'code' => '<?php
                    $target = 1;

                    #[Attribute($target)]
                    class Foo {}
                ',
                'error_message' => 'UndefinedVariable',
            ],
            'attributeTargetArgCannotBeSelfConst' => [
                'code' => '<?php
                    #[Attribute(self::BAR)]
                    class Foo
                    {
                        public const BAR = 1;
                    }
                ',
                'error_message' => 'NonStaticSelfCall',
            ],
            'noParentInAttributeOnClassWithoutParent' => [
                'code' => '<?php
                    #[Attribute]
                    class SomeAttr
                    {
                        /** @param class-string $class */
                        public function __construct(string $class) {}
                    }

                    #[SomeAttr(parent::class)]
                    class A {}
                ',
                'error_message' => 'ParentNotFound',
            ],
            'undefinedConstantInAttribute' => [
                'code' => '<?php
                    #[Attribute]
                    class Foo
                    {
                        public function __construct(int $i) {}
                    }

                    #[Foo(self::BAR_CONST)]
                    class Bar {}
                ',
                'error_message' => 'UndefinedConstant',
            ],
            'getAttributesOnClassWithNonClassAttribute' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_PROPERTY)]
                    class Attr {}

                    class Foo {}

                    $r = new ReflectionClass(Foo::class);
                    $r->getAttributes(Attr::class);
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:39 - Attribute Attr cannot be used on a class',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getAttributesWithNamedNameOnClassWithNonClassAttribute' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_PROPERTY)]
                    class Attr {}

                    class Foo {}

                    $r = new ReflectionClass(Foo::class);
                    $r->getAttributes(name: Attr::class);
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:39 - Attribute Attr cannot be used on a class',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getAttributesOnFunctionWithNonFunctionAttribute' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_PROPERTY)]
                    class Attr {}

                    function foo(): void {}

                    /** @psalm-suppress InvalidArgument */
                    $r = new ReflectionFunction("foo");
                    $r->getAttributes(Attr::class);
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:39 - Attribute Attr cannot be used on a function or method',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getAttributesOfAUnionOfReflectorsThatNoneAcceptsIsStillReported' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS)]
                    final class OnClass {}

                    function f(ReflectionProperty|ReflectionParameter $reflection): void
                    {
                        $reflection->getAttributes(OnClass::class);
                    }',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:52 - Attribute OnClass cannot be used on a property or function/method parameter',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'getAttributesOfAUnionWithFalseIsStillReported' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class OnMethod {}

                    function f(ReflectionClass $reflection): void
                    {
                        $reflection->getParentClass()->getAttributes(OnMethod::class);
                    }',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:70 - Attribute OnMethod cannot be used on a class',
                'error_levels' => ['PossiblyFalseReference'],
                'php_version' => '8.1',
            ],
            'getAttributesOfAUnionWithAReflectorThatInheritsTheMethodIsStillReported' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class OnMethod {}

                    function f(ReflectionObject|ReflectionProperty $reflection): void
                    {
                        $reflection->getAttributes(OnMethod::class);
                    }',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:52 - Attribute OnMethod cannot be used on a class or property',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'getAttributesCalledThroughALiteralMethodNameIsReported' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class OnMethod {}

                    function f(ReflectionClass $reflection): void
                    {
                        $m = "getAttributes";
                        $reflection->$m(OnMethod::class);
                    }',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:41 - Attribute OnMethod cannot be used on a class',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'getAttributesAmongSeveralLiteralMethodNamesIsReported' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class OnMethod {}

                    function f(ReflectionClass $reflection): void
                    {
                        $m = rand(0, 1) ? "getAttributes" : "getMethod";
                        $reflection->$m(OnMethod::class);
                    }',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:41 - Attribute OnMethod cannot be used on a class',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'getAttributesCalledOnTheParentReflectorIsReported' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class OnMethod {}

                    /** @extends ReflectionClass<object> */
                    final class MyReflClass extends ReflectionClass
                    {
                        public function viaParent(): int
                        {
                            return count(parent::getAttributes(OnMethod::class));
                        }
                    }',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:64 - Attribute OnMethod cannot be used on a class',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'getAttributesInATraitIsCheckedForEachClassUsingIt' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS)]
                    final class OnClass {}

                    trait Reads
                    {
                        public function go(): void
                        {
                            $this->reflector()->getAttributes(OnClass::class);
                        }
                    }

                    final class A
                    {
                        use Reads;

                        /** @return ReflectionClass<object>|ReflectionProperty */
                        public function reflector(): ReflectionClass|ReflectionProperty
                        {
                            return new ReflectionClass($this);
                        }
                    }

                    final class B
                    {
                        use Reads;

                        public function reflector(): ReflectionProperty
                        {
                            return new ReflectionProperty($this, "x");
                        }
                    }',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:63 - Attribute OnClass cannot be used on a property',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'getAttributesOnMethodWithNonMethodAttribute' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_PROPERTY)]
                    class Attr {}

                    class Foo
                    {
                        public function bar(): void {}
                    }

                    $r = new ReflectionMethod("Foo::bar");
                    $r->getAttributes(Attr::class);
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:39 - Attribute Attr cannot be used on a method',
                'error_levels' => ['DeprecatedMethod'],
                'php_version' => '8.0',
            ],
            'getAttributesOnPropertyWithNonPropertyAttribute' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS)]
                    class Attr {}

                    class Foo
                    {
                        public string $bar = "baz";
                    }

                    $r = new ReflectionProperty(Foo::class, "bar");
                    $r->getAttributes(Attr::class);
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:39 - Attribute Attr cannot be used on a property',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getAttributesOnClassConstantWithNonClassConstantAttribute' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_PROPERTY)]
                    class Attr {}

                    class Foo
                    {
                        public const BAR = "baz";
                    }

                    $r = new ReflectionClassConstant(Foo::class, "BAR");
                    $r->getAttributes(Attr::class);
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:39 - Attribute Attr cannot be used on a class constant',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getAttributesOnClassConstantWithOverrideAttribute' => [
                'code' => '<?php
                    class Foo
                    {
                        public const BAR = "baz";
                    }

                    $r = new ReflectionClassConstant(Foo::class, "BAR");
                    $r->getAttributes(\Override::class);
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:39 - Attribute Override cannot be used on a class constant',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getAttributesOnParameterWithNonParameterAttribute' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_PROPERTY)]
                    class Attr {}

                    function foo(int $bar): void {}

                    $r = new ReflectionParameter("foo", "bar");
                    $r->getAttributes(Attr::class);
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:39 - Attribute Attr cannot be used on a function/method parameter',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getAttributesWithNonAttribute' => [
                'code' => '<?php
                    class NonAttr {}

                    function foo(int $bar): void {}

                    $r = new ReflectionParameter("foo", "bar");
                    $r->getAttributes(NonAttr::class);
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:39 - The class NonAttr doesn\'t have the Attribute attribute',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'analyzeConstructorForNonexistentAttributes' => [
                'code' => '<?php
                    class Foo
                    {
                        public function __construct(string $_arg) {}
                    }

                    /** @psalm-suppress UndefinedAttributeClass */
                    #[AttrA(new Foo(1))]
                    class Bar {}
                ',
                'error_message' => 'InvalidScalarArgument',
            ],
            'suppressionOfAClassWithAnAttributeEndsWithTheClass' => [
                'code' => '<?php
                    #[Attribute]
                    class Attr {}

                    /** @psalm-suppress UndefinedClass */
                    #[Attr]
                    class A {}

                    class Other {
                        public function get(): object {
                            return new Missing();
                        }
                    }
                ',
                'error_message' => 'UndefinedClass',
            ],
            'suppressionOfAClassWithAnAttributeOnAPropertyEndsWithTheClass' => [
                'code' => '<?php
                    #[Attribute]
                    class Attr {}

                    /** @psalm-suppress UndefinedClass */
                    class A {
                        #[Attr]
                        public int $a = 1;
                    }

                    class Other {
                        public function get(): object {
                            return new Missing();
                        }
                    }
                ',
                'error_message' => 'UndefinedClass',
            ],
            'suppressionOfAPropertyWithAnAttributeEndsWithTheProperty' => [
                'code' => '<?php
                    #[Attribute]
                    class Attr {}

                    class A {
                        /** @psalm-suppress UndefinedClass */
                        #[Attr]
                        public int $a = 1;
                    }

                    class Other {
                        public function get(): object {
                            return new Missing();
                        }
                    }
                ',
                'error_message' => 'UndefinedClass',
            ],
            'multipleAttributesShowErrors' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS)]
                    class Foo {}

                    #[Attribute(Attribute::TARGET_PARAMETER)]
                    class Bar {}

                    #[Foo, Bar]
                    class Baz {}
                ',
                'error_message' => 'InvalidAttribute',
            ],
            'repeatNonRepeatableAttributeInAnotherCasing' => [
                'code' => '<?php
                    #[Attribute]
                    class Foo {}

                    /** @psalm-suppress InvalidClass */
                    #[Foo, foo]
                    class Baz {}
                ',
                'error_message' => 'Attribute foo is not repeatable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'allowDynamicPropertiesOnTrait' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    trait T {}
                ',
                'error_message' => 'Attribute AllowDynamicProperties cannot be used on a trait',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'allowDynamicPropertiesOnInterface' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    interface I {}
                ',
                'error_message' => 'Attribute AllowDynamicProperties cannot be used on an interface',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'allowDynamicPropertiesOnEnum' => [
                'code' => '<?php
                    #[AllowDynamicProperties]
                    enum E {}
                ',
                'error_message' => 'Attribute AllowDynamicProperties cannot be used on an enum',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'noDiscardOnConstructor' => [
                'code' => '<?php
                    final class C {
                        #[\NoDiscard]
                        public function __construct() {}
                    }
                ',
                'error_message' => 'Attribute NoDiscard cannot be used on the magic method __construct',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'noDiscardOnClone' => [
                'code' => '<?php
                    trait T {
                        #[\NoDiscard]
                        public function __clone() {}
                    }

                    final class C {
                        use T;
                    }
                ',
                'error_message' => 'Attribute NoDiscard cannot be used on the magic method __clone',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'noDiscardOnDestruct' => [
                'code' => '<?php
                    final class C {
                        #[\NoDiscard]
                        public function __destruct() {}
                    }
                ',
                'error_message' => 'Attribute NoDiscard cannot be used on the magic method __destruct',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'noDiscardOnSet' => [
                'code' => '<?php
                    final class C {
                        #[\NoDiscard]
                        public function __set(string $name, mixed $value) {}
                    }
                ',
                'error_message' => 'Attribute NoDiscard cannot be used on the magic method __set',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'noDiscardOnUnset' => [
                'code' => '<?php
                    final class C {
                        #[\NoDiscard]
                        public function __unset(string $name) {}
                    }
                ',
                'error_message' => 'Attribute NoDiscard cannot be used on the magic method __unset',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'noDiscardOnUnserialize' => [
                'code' => '<?php
                    final class C {
                        #[\NoDiscard]
                        public function __unserialize(array $data) {}
                    }
                ',
                'error_message' => 'Attribute NoDiscard cannot be used on the magic method __unserialize',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'noDiscardOnWakeup' => [
                'code' => '<?php
                    /** @psalm-suppress DeprecatedSyntax */
                    final class C {
                        #[\NoDiscard]
                        public function __wakeup() {}
                    }
                ',
                'error_message' => 'Attribute NoDiscard cannot be used on the magic method __wakeup',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'delayedTargetValidationKeepsNoDiscardOnConstructor' => [
                'code' => '<?php
                    final class C {
                        #[\DelayedTargetValidation]
                        #[\NoDiscard]
                        public function __construct() {}
                    }
                ',
                'error_message' => 'Attribute NoDiscard cannot be used on the magic method __construct',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'delayedTargetValidationKeepsNoDiscardOnVoidFunction' => [
                'code' => '<?php
                    #[\DelayedTargetValidation]
                    #[\NoDiscard]
                    function f(): void {}
                ',
                'error_message' => 'with a void or never return type',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'noDiscardOnPropertyHook' => [
                'code' => '<?php
                    final class C {
                        public int $x {
                            #[\NoDiscard]
                            get => 1;
                        }
                    }
                ',
                'error_message' => 'Attribute NoDiscard cannot be used on a property hook',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'noDiscardInAnotherCasingOnVoidFunction' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidClass */
                    #[\nodiscard]
                    function f(): void {}
                ',
                'error_message' => 'with a void or never return type',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'repeatNonRepeatableAttribute' => [
                'code' => '<?php
                    #[Attribute]
                    class Foo {}

                    #[Foo, Foo]
                    class Baz {}
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:28 - Attribute Foo is not repeatable',
            ],
            'invalidAttributeConstructionWithReturningFunction' => [
                'code' => '<?php
                    enum Enumm
                    {
                        case SOME_CASE;
                    }

                    #[Attribute]
                    final class Attr
                    {
                        public function __construct(public Enumm $e) {}
                    }

                    final class SomeClass
                    {
                        #[Attr(Enumm::WRONG_CASE)]
                        public function anotherMethod(): string
                        {
                            return "";
                        }
                    }
                ',
                'error_message' => 'UndefinedConstant',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'sensitiveParameterOnMethod' => [
                'code' => '<?php

                    namespace SensitiveParameter;

                    use SensitiveParameter;

                    class HelloWorld {
                        #[SensitiveParameter]
                        public function __construct(
                            string $password
                        ) {}
                    }
                ',
                'error_message' => 'Attribute SensitiveParameter cannot be used on a method',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'delayedTargetValidationKeepsUserAttributeTargetCheck' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    class MethodOnly {}

                    #[\DelayedTargetValidation]
                    #[MethodOnly]
                    class Foo {}
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:23 - Attribute MethodOnly cannot be used on a class',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'delayedTargetValidationUndefinedBelowPhp85' => [
                'code' => '<?php
                    #[\DelayedTargetValidation]
                    class Foo {}
                ',
                'error_message' => 'UndefinedAttributeClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:23',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'delayedTargetValidationPolyfillBelowPhp85' => [
                'code' => '<?php
                    #[Attribute]
                    final class DelayedTargetValidation {}

                    #[\DelayedTargetValidation]
                    #[\Override]
                    final class Delayed {}
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:23 - Attribute Override cannot be used on a class',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'deprecatedAttributeOnTraitBeforePhp85' => [
                'code' => '<?php
                    #[\Deprecated("t")]
                    trait T {}
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:23 - Attribute Deprecated cannot be used on a class',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'deprecatedAttributeOnClass' => [
                'code' => '<?php
                    #[\Deprecated("c")]
                    class C {}
                ',
                'error_message' => 'Attribute Deprecated cannot be used on a class',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'deprecatedAttributeOnTrait' => [
                'code' => '<?php
                    #[\Deprecated("use Logger instead")]
                    trait LegacyLogger {}

                    final class Service {
                        use LegacyLogger;
                    }
                ',
                'error_message' => 'DeprecatedTrait - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29 - Trait LegacyLogger is deprecated, use Logger instead',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'userAttributeOnTraitWithInvalidTarget' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class OnlyMethods {}

                    #[OnlyMethods]
                    trait T {}
                ',
                'error_message' => 'InvalidAttribute - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:23 - Attribute OnlyMethods cannot be used on a class',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
        ];
    }
}
