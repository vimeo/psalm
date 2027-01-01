<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Stubs;

use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\UnionType;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Stubs\Generator\StubsGenerator;
use Psalm\Tests\TestCase;
use Psalm\Type;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;
use Symfony\Component\Process\Process;

use function array_map;
use function dirname;
use function file_put_contents;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;
use const PHP_VERSION_ID;

final class StubsGeneratorTest extends TestCase
{
    public function testAScalarIsAUnionOfItsFourTypes(): void
    {
        $type = StubsGenerator::getParserTypeFromPsalmType(new Union([new TScalar(), new TNull()]));

        self::assertInstanceOf(UnionType::class, $type);
        self::assertSame(
            ['string', 'int', 'float', 'bool', 'null'],
            array_map(static fn(Identifier|Name|IntersectionType $part): string => $part instanceof Identifier ? $part->name : '', $type->types),
        );
    }

    public function testANativeUnionKeepsEveryType(): void
    {
        $type = StubsGenerator::getParserTypeFromPsalmType(new Union([new TInt(), new TString()]));

        self::assertInstanceOf(UnionType::class, $type);
        self::assertCount(2, $type->types);
    }

    public function testATypeWithoutAPhpTypeIsLeftOut(): void
    {
        self::assertNull(StubsGenerator::getParserTypeFromPsalmType(new Union([new TInt(), new TMixed()])));
    }

    public function testAScalarWithoutAPhpTypeIsLeftOut(): void
    {
        self::assertNull(StubsGenerator::getParserTypeFromPsalmType(new Union([new TNamedObject('Foo'), new TNumeric()])));
    }

    public function testANullableArrayKeyIsAUnionOfIntStringAndNull(): void
    {
        $type = StubsGenerator::getParserTypeFromPsalmType(new Union([new TArrayKey(), new TNull()]));

        self::assertInstanceOf(UnionType::class, $type);
        self::assertSame(
            ['int', 'string', 'null'],
            array_map(static fn(Identifier|Name|IntersectionType $part): string => $part instanceof Identifier ? $part->name : '', $type->types),
        );
    }

    public function testAnArrayKeyInAUnionKeepsBothOfItsTypes(): void
    {
        $type = StubsGenerator::getParserTypeFromPsalmType(new Union([new TNamedObject('Foo'), new TArrayKey()]));

        self::assertInstanceOf(UnionType::class, $type);
        self::assertSame(
            ['Foo', 'int', 'string'],
            array_map(static fn(Identifier|Name|IntersectionType $part): string => $part instanceof IntersectionType ? '' : $part->toString(), $type->types),
        );
    }

    public function testTheGeneratedStubKeepsTheTypeOfAScalar(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                function f(string|int|float|bool|null $x): void {}',
        );
        $this->analyzeFile('somefile.php', new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $stub = StubsGenerator::getAll(
            $codebase,
            $codebase->classlike_storage_provider,
            $codebase->file_storage_provider,
        );

        self::assertStringContainsString('function f(string|int|float|bool|null $x)', $stub);
    }

    public function testTheGeneratedStubKeepsMoreThanThreeLiterals(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @param 1|2|3|4 $level */
                function setLevel(int $level): void {}',
        );
        $this->analyzeFile('somefile.php', new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $stub = StubsGenerator::getAll(
            $codebase,
            $codebase->classlike_storage_provider,
            $codebase->file_storage_provider,
        );

        self::assertStringContainsString('@param 1|2|3|4 $level', $stub);
    }

    public function testTheGeneratedStubHasNoVarForTheNativeTypeOfAHookedProperty(): void
    {
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                final class Name {
                    public string|false $value = "" {
                        /** @psalm-ignore-falsable-return */
                        get => $this->value;
                    }
                }',
        );
        $this->analyzeFile('somefile.php', new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $stub = StubsGenerator::getAll(
            $codebase,
            $codebase->classlike_storage_provider,
            $codebase->file_storage_provider,
        );

        self::assertStringContainsString('public false|string $value', $stub);
        self::assertStringNotContainsString('@var false|string', $stub);
    }

    public function testTheGeneratedStubKeepsAClassDeclaredOnItsOwnBesideAnIntersectionOfIt(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                interface Marker {}

                /**
                 * @throws Marker
                 * @throws Marker&\\Throwable
                 * @psalm-suppress InvalidThrow
                 */
                function f(): void {}',
        );
        $this->analyzeFile('somefile.php', new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $stub = StubsGenerator::getAll(
            $codebase,
            $codebase->classlike_storage_provider,
            $codebase->file_storage_provider,
        );

        self::assertSame(2, substr_count($stub, '@throws'));
        self::assertSame(1, substr_count($stub, '@throws Marker&Throwable'));
        self::assertSame(1, substr_count($stub, '@throws Marker' . "\n"));
    }

    public function testTheGeneratedStubLeavesOutTheConstantsOfPsalmsOwnStubs(): void
    {
        $codebase = $this->project_analyzer->getCodebase();

        // a bundled stub, and a dependency of Psalm defining a constant as the polyfills do
        $bundled_stub = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'fake.phpstub';
        $psalm_dependency = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'fake.php';
        $project_stub = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'project.phpstub';

        $this->file_provider->registerFile($bundled_stub, '<?php
            const BUNDLED_CONSTANT = 1;');
        $this->file_provider->registerFile($psalm_dependency, '<?php
            if (!defined("DEPENDENCY_CONSTANT")) {
                define("DEPENDENCY_CONSTANT", 2);
            }');
        $this->file_provider->registerFile($project_stub, '<?php
            const PROJECT_STUB_CONSTANT = 3;');

        $codebase->register_stub_files = true;
        $codebase->scanner->addFileToShallowScan($bundled_stub);
        $codebase->scanner->addFileToShallowScan($psalm_dependency);
        $codebase->scanner->addFileToShallowScan($project_stub);
        $codebase->scanFiles();
        $codebase->register_stub_files = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace App;

                const LIMIT = 5;',
        );
        $this->analyzeFile('somefile.php', new Context());

        $stub = StubsGenerator::getAll(
            $codebase,
            $codebase->classlike_storage_provider,
            $codebase->file_storage_provider,
        );

        self::assertStringNotContainsString('BUNDLED_CONSTANT', $stub);
        self::assertStringNotContainsString('DEPENDENCY_CONSTANT', $stub);
        self::assertStringContainsString('const PROJECT_STUB_CONSTANT = 3;', $stub);
        self::assertStringContainsString('const LIMIT = 5;', $stub);
    }

    public function testTheGeneratedStubKeepsTheIntersectionOfAThrows(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                interface Marker {}

                /**
                 * @throws Marker&\\Throwable
                 * @throws \\RuntimeException
                 */
                function f(): void {}

                class C {
                    /**
                     * @throws Marker&\\Throwable
                     */
                    public function m(): void {}
                }',
        );
        $this->analyzeFile('somefile.php', new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $stub = StubsGenerator::getAll(
            $codebase,
            $codebase->classlike_storage_provider,
            $codebase->file_storage_provider,
        );

        self::assertSame(3, substr_count($stub, '@throws'));
        self::assertSame(2, substr_count($stub, '@throws Marker&Throwable'));
        self::assertSame(1, substr_count($stub, '@throws RuntimeException'));
    }

    public function testTheGeneratedStubKeepsTheTraitsAndInterfacesOfAClass(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace App;

                interface I {}

                class P {}

                trait Bar {
                    public function bar(): int { return 1; }
                    public function f(): int { return 1; }
                }

                trait Baz {
                    public function baz(): int { return 2; }
                    public function f(): int { return 2; }
                }

                class Foo extends P implements I {
                    use Bar, Baz {
                        Bar::bar as protected aliased;
                        Baz::f insteadof Bar;
                        baz as private;
                    }
                }',
        );
        $this->analyzeFile('somefile.php', new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $stub = StubsGenerator::getAll(
            $codebase,
            $codebase->classlike_storage_provider,
            $codebase->file_storage_provider,
        );

        self::assertStringContainsString('class Foo extends \\App\\P implements \\App\\I', $stub);
        self::assertStringContainsString('use \\App\\Bar, \\App\\Baz {', $stub);
        self::assertStringContainsString('\\App\\Baz::f insteadof \\App\\Bar;', $stub);
        self::assertStringContainsString('\\App\\Bar::bar as protected aliased;', $stub);
        self::assertStringContainsString('baz as private;', $stub);
    }

    public function testInsteadofKeepsAMethodTheWinningTraitGetsFromItsOwnTrait(): void
    {
        $stub = $this->getStub('<?php
            trait Inner {
                public function f(): int { return 0; }
            }
            trait A {
                use Inner;
            }
            trait B {
                public function f(): int { return 2; }
            }
            class Nested {
                use A, B {
                    A::f insteadof B;
                }
            }');

        self::assertStringContainsString('\\A::f insteadof \\B;', $stub);
    }

    public function testTheGeneratedStubKeepsTheVarianceAndOrderOfTemplates(): void
    {
        $stub = $this->getStub('<?php
            /**
             * @template T
             * @template-covariant U
             * @template-contravariant V
             * @template W
             */
            interface C {}');

        self::assertStringContainsString(
            '
    /**
     * @template T as mixed
     * @template-covariant U as mixed
     * @template-contravariant V as mixed
     * @template W as mixed
     */
    interface C',
            $stub,
        );
    }

    public function testTheGeneratedStubKeepsTheLowerBoundsOfTemplates(): void
    {
        $stub = $this->getStub('<?php
            final class Cat {}
            /** @template T of object super Cat */
            interface C {}
            /**
             * @template T super Cat
             * @param T $v
             * @return T
             */
            function keep(mixed $v): mixed { return $v; }');

        self::assertStringContainsString('@template T as object super Cat', $stub);
        self::assertStringContainsString('@template T as mixed super Cat', $stub);
    }

    public function testTheGeneratedStubKeepsTheBoundsOfANamespacedClassAndTheDefaults(): void
    {
        $stub = $this->getStub('<?php
            namespace App;
            final class Cat {}
            /** @template T of object super \Exception = \Throwable */
            interface C {}
            /**
             * @template T super Cat = object
             * @param T $v
             * @return T
             */
            function keep(mixed $v): mixed { return $v; }');

        self::assertStringContainsString('@template T as object super \Exception = \Throwable', $stub);
        self::assertStringContainsString('@template T as mixed super Cat = object', $stub);
    }

    public function testAnIntIsAnIdentifier(): void
    {
        $type = StubsGenerator::getParserTypeFromPsalmType(Type::getInt());

        self::assertInstanceOf(Identifier::class, $type);
        self::assertSame('int', $type->name);
    }

    public function testAnIntersectionIsKept(): void
    {
        $stub = $this->getStub('<?php
            interface I {}
            interface J {}
            function f(I&J $x): (I&J)|null { return rand(0, 1) ? $x : null; }
            function g((I&J)|Countable $x): ?Countable { return null; }');

        self::assertStringContainsString('function f(\\I&\\J $x): (\\I&\\J)|null', $stub);
        self::assertStringContainsString('function g(\\Countable|(\\I&\\J) $x): ?\\Countable', $stub);
    }

    public function testTypesThatStandAloneAreKept(): void
    {
        $stub = $this->getStub('<?php
            class Base {}
            class A extends Base {
                public function yes(): true { return true; }
                public function no(): int|false { return false; }
                public function up(): parent { return $this; }
                public function same(): static { return $this; }
                public function maybe(): ?static { return null; }
                public function stop(): never { throw new Exception(); }
                public function nothing(): void {}
                public function any(): mixed { return 1; }
                public function nul(): null { return null; }
                public function call(callable $c): void {}
            }');

        self::assertStringContainsString('function yes(): true', $stub);
        self::assertStringContainsString('function no(): false|int', $stub);
        self::assertStringContainsString('function up(): parent', $stub);
        self::assertStringContainsString('function same(): static', $stub);
        self::assertStringContainsString('function maybe(): ?static', $stub);
        self::assertStringContainsString('function stop(): never', $stub);
        self::assertStringContainsString('function nothing(): void', $stub);
        self::assertStringContainsString('function any(): mixed', $stub);
        self::assertStringContainsString('function nul(): null', $stub);
        self::assertStringContainsString('function call(callable $c): void', $stub);
    }

    public function testAnEnumIsAnEnumWithItsCases(): void
    {
        $stub = $this->getStub('<?php
            interface L {}
            enum Suit: string implements L {
                case Hearts = "h";
                case Spades = "s";
                const DEFAULT = self::Hearts;
                const Suit OTHER = Suit::Spades;
                public function label(): string { return $this->value; }
            }
            enum Unit { case A; }');

        self::assertStringContainsString(
            'enum Suit : string implements \\L
    {
        case Hearts = \'h\';
        case Spades = \'s\';
        public const DEFAULT = \\Suit::Hearts;
        public const \\Suit OTHER = \\Suit::Spades;
        public function label(): string',
            $stub,
        );
        self::assertStringContainsString('enum Unit
    {
        case A;
    }', $stub);
        self::assertStringNotContainsString('$name', $stub);
        self::assertStringNotContainsString('$value', $stub);
    }

    public function testAnEnumKeepsItsTraits(): void
    {
        $stub = $this->getStub('<?php
            trait T {
                public function label(): string { return "x"; }
            }
            enum Suit: string {
                use T;
                case Hearts = "h";
            }');

        self::assertStringContainsString('enum Suit : string', $stub);
        self::assertStringContainsString('use \\T;', $stub);
    }

    public function testANewDefaultIsKept(): void
    {
        $stub = $this->getStub('<?php
            final class Dep {}
            function f(Dep $dep = new Dep()): void {}');

        self::assertStringContainsString('function f(\\Dep $dep = new \\Dep()): void', $stub);
    }

    public function testADefaultReadFromAConstantOfAnotherClassKeepsTheParameterOptional(): void
    {
        $stub = $this->getStub('<?php
            class A {
                public function m(int $x = Other::V, int $y = 1 + Other::V): void {}
            }
            function f(int $x = Other::V, Suit $s = Holder::SUIT, int ...$rest): void {}
            class Other { const int V = 3; }
            class Holder { const Suit SUIT = Suit::Hearts; }
            enum Suit { case Hearts; }');

        self::assertStringContainsString('function m(int $x = 3, int $y = 4): void', $stub);
        self::assertStringContainsString('function f(int $x = 3, \\Suit $s = \\Suit::Hearts, int ...$rest): void', $stub);
    }

    public function testADefaultPsalmCannotInferKeepsTheParameterOptional(): void
    {
        $stub = $this->getStub('<?php
            function f(string $x, string $y = \Missing\K::V): void {}', ['UndefinedClass']);

        self::assertStringContainsString("function f(string \$x, string \$y = 'Psalm could not infer this type'): void", $stub);
    }

    public function testAConstantWithSeveralPossibleValuesGetsThePlaceholder(): void
    {
        $stub = $this->getStub('<?php
            class A { const X = Other::V; }
            class Other { const V = PHP_OS_FAMILY === "Windows" ? 1 : 2; }', ['MissingClassConstType']);

        self::assertStringContainsString("const X = 'Psalm could not infer this type';", $stub);
    }

    public function testConstantsThatReferToEachOtherGetThePlaceholder(): void
    {
        $stub = $this->getStub('<?php
            class A { const X = B::Y; }
            class B { const Y = A::X; }
            function f(string $x = A::X): void {}', ['CircularReference', 'MissingClassConstType']);

        self::assertStringContainsString("const X = 'Psalm could not infer this type';", $stub);
        self::assertStringContainsString("function f(string \$x = 'Psalm could not infer this type'): void", $stub);
    }

    public function testADefaultBeforeARequiredParameterDoesNotMakeItOptional(): void
    {
        $stub = $this->getStub('<?php
            function f(int $a = 1, int $b): void {}', ['DeprecatedSyntax']);

        self::assertStringContainsString('function f(int $a, int $b): void', $stub);
    }

    public function testAFunctionThatReturnsByReferenceKeepsIt(): void
    {
        $stub = $this->getStub('<?php
            class A {
                /** @var list<int> */
                private array $list = [];
                /** @return list<int> */
                public function &byRef(): array { return $this->list; }
                public function byValue(): int { return 1; }
            }
            /** @return list<int> */
            function &refFunction(): array { static $a = []; return $a; }', ['MixedReturnStatement', 'MixedReturnTypeCoercion']);

        self::assertStringContainsString('public function &byRef(): array', $stub);
        self::assertStringContainsString('public function byValue(): int', $stub);
        self::assertStringContainsString('function &refFunction(): array', $stub);
    }

    public function testTheVisibilityOfMembersIsKept(): void
    {
        $stub = $this->getStub('<?php
            class A {
                public const int C1 = 1;
                protected const int C2 = 2;
                private const int C3 = 3;
                public int $p1 = 1;
                protected int $p2 = 2;
                private int $p3 = 3;
                public function m1(): void {}
                protected function m2(): void {}
                private function m3(): void {}
                function m4(): void {}
            }', ['UnusedClass']);

        self::assertStringContainsString('public const int C1', $stub);
        self::assertStringContainsString('protected const int C2', $stub);
        self::assertStringContainsString('private const int C3', $stub);
        self::assertStringContainsString('public int $p1', $stub);
        self::assertStringContainsString('protected int $p2', $stub);
        self::assertStringContainsString('private int $p3', $stub);
        self::assertStringContainsString('public function m1()', $stub);
        self::assertStringContainsString('protected function m2()', $stub);
        self::assertStringContainsString('private function m3()', $stub);
        self::assertStringContainsString('public function m4()', $stub);
    }

    public function testAnAnonymousClassIsLeftOut(): void
    {
        $stub = $this->getStub('<?php
            interface I {}
            function f(): I { return new class implements I {}; }');

        self::assertStringContainsString('interface I', $stub);
        self::assertStringContainsString('function f(): \\I', $stub);
        self::assertStringNotContainsString('class ', $stub);
    }

    public function testAClassAFunctionAndAConstantOfTheSameNameAreAllKept(): void
    {
        $stub = $this->getStub('<?php
            class Same {}
            function Same(): void {}
            const Same = 1;');

        self::assertStringContainsString('class Same', $stub);
        self::assertStringContainsString('function Same(): void', $stub);
        self::assertStringContainsString('const Same = 1;', $stub);
    }

    public function testModifiersAndTypedConstantsAreKept(): void
    {
        $stub = $this->getStub('<?php
            interface K { const string KEY = "k"; }
            abstract class Base implements K {
                final public const int MAX = 3;
                abstract public function go(): void;
                final public function stop(): void {}
            }
            readonly class A extends Base {
                const string NAME = "a";
                public function __construct(public int $id) {}
                public function go(): void {}
            }
            final class B {
                public readonly int $ro;
                public function __construct(public readonly string $promoted) { $this->ro = 1; }
                public function f(): void {}
            }
            /** @final */
            class DocFinal {
                final public function nativeFinal(): void {}
                public function notFinal(): void {}
            }');

        self::assertStringContainsString('abstract class Base implements \\K', $stub);
        self::assertStringContainsString('final public const int MAX = 3;', $stub);
        self::assertStringContainsString('final public function stop(): void', $stub);
        self::assertStringContainsString('readonly class A extends \\Base', $stub);
        self::assertStringContainsString('public const string NAME = \'a\';', $stub);
        self::assertStringContainsString('public const string KEY = \'k\';', $stub);
        // in a readonly class, the property is readonly without the modifier
        self::assertStringContainsString('public int $id;', $stub);
        self::assertStringContainsString('final class B', $stub);
        self::assertStringContainsString('public readonly int $ro;', $stub);
        self::assertStringContainsString('public readonly string $promoted;', $stub);
        // the methods of a final class are final already
        self::assertStringContainsString('    public function f(): void', $stub);
        // a class that is only final in its docblock is written without final, so its final methods keep it
        self::assertStringContainsString("    class DocFinal\n", $stub);
        self::assertStringContainsString('final public function nativeFinal(): void', $stub);
        self::assertStringContainsString('    public function notFinal(): void', $stub);
        self::assertStringNotContainsString('final public function notFinal', $stub);
    }

    public function testAClassKeepsItsInterfacesAndNotTheConstantsItInherits(): void
    {
        $stub = $this->getStub('<?php
            interface K { const string KEY = "k"; }
            class Base { final public const int MAX = 3; }
            class A extends Base implements K {}');

        self::assertStringContainsString('class A extends \\Base implements \\K
    {
    }', $stub);
        self::assertSame(1, substr_count($stub, 'MAX ='));
        self::assertSame(1, substr_count($stub, 'KEY ='));
    }

    public function testAClassDoesNotRedeclareTheConstantsOfABuiltInParent(): void
    {
        $stub = $this->getStub('<?php
            /** @psalm-suppress ImmutableDependency, MissingTemplateParam */
            class MyAO extends ArrayObject {}
            class MyDate extends DateTimeImmutable {}
            /** @psalm-suppress ImmutableDependency, MissingTemplateParam */
            class MyOwn extends ArrayObject {
                const int STD_PROP_LIST = 1;
            }');

        self::assertStringContainsString('class MyAO extends \\ArrayObject
    {
    }', $stub);
        self::assertStringContainsString('class MyDate extends \\DateTimeImmutable
    {
    }', $stub);
        self::assertStringContainsString('class MyOwn extends \\ArrayObject
    {
        public const int STD_PROP_LIST = 1;
    }', $stub);
    }

    public function testBuiltInClassesAreLeftOut(): void
    {
        $stub = $this->getStub('<?php
            class E extends BadMethodCallException {}
            function f(Closure $c, Countable $d): ArrayObject { return new ArrayObject(); }');

        self::assertStringContainsString('class E extends \\BadMethodCallException', $stub);
        self::assertDoesNotMatchRegularExpression('/(class|interface) (BadMethodCallException|Closure|Countable|ArrayObject)\\b/', $stub);
    }

    public function testTheGeneratedStubIsValidPhp(): void
    {
        if (PHP_VERSION_ID < 8_03_00) {
            self::markTestSkipped('The stub has typed class constants, which need PHP 8.3 to lint');
        }

        $stub = $this->getStub('<?php
            namespace App;

            interface I {}
            interface J {}
            interface K { const string KEY = "k"; }
            class Base implements K { final public const int MAX = 3; }
            final class Dep {}

            readonly class A extends Base implements I {
                const string NAME = "a";
                public function __construct(public int $id, private Dep $dep = new Dep()) {}
                public function both(I&J $x): (I&J)|null { return $x; }
                public function yes(): true { return true; }
                public function up(): parent { return $this; }
                public function same(): static { return $this; }
                public function stop(): never { throw new \Exception(); }
                public function suit(): Suit { return Suit::Hearts; }
            }

            enum Suit: string implements I { case Hearts = "h"; case Spades = "s"; const DEFAULT = self::Hearts; }
            enum Unit { case A; }

            enum Late: string { case A = self::P . "c"; case B = "b"; const P = "x"; }

            enum Unknown: int { case A = \Missing\K::V; case B = 1; case C = \Missing\K::W; }
            enum Big: int { case A = 9223372036854775807; case B = \Missing\K::V; }

            define("App\\OBJ", new Dep());
            class UsesGlobal { const G = OBJ; const Dep TYPED = OBJ; }

            /** @psalm-suppress ImmutableDependency, MissingTemplateParam */
            class MyAO extends \ArrayObject {}
            class MyDate extends \DateTimeImmutable {}', ['InvalidEnumCaseValue', 'UndefinedClass', 'MissingClassConstType']);

        $file = tempnam(sys_get_temp_dir(), 'psalm-stub');
        self::assertIsString($file);
        file_put_contents($file, $stub);
        $process = new Process([PHP_BINARY, '-l', $file]);
        $process->run();
        unlink($file);

        self::assertTrue($process->isSuccessful(), $process->getOutput() . $process->getErrorOutput() . $stub);
    }

    public function testABackedEnumCaseWithoutAResolvedValueGetsAUniquePlaceholder(): void
    {
        $stub = $this->getStub('<?php
            enum Late: string { case A = self::P . "c"; case B = "Psalm could not infer this type: A"; const P = "x"; }

            enum Unknown: int { case A = \Missing\K::V; case B = 0; case C = \Missing\K::W; case D = 2; }
            enum Big: int { case A = 9223372036854775807; case B = \Missing\K::V; }', ['InvalidEnumCaseValue', 'UndefinedClass']);

        self::assertStringContainsString("case A = 'Psalm could not infer this type: A_';", $stub);
        self::assertStringContainsString("case B = 'Psalm could not infer this type: A';", $stub);
        self::assertStringContainsString('enum Unknown : int
    {
        case A = 1;
        case B = 0;
        case C = 3;
        case D = 2;', $stub);
        self::assertStringContainsString('case A = 9223372036854775807;
        case B = 0;', $stub);
    }

    public function testAClassConstantIsNeverANewExpression(): void
    {
        $stub = $this->getStub('<?php
            final class Dep {}
            define("OBJ", new Dep());
            class UsesGlobal { const G = OBJ; const Dep TYPED = OBJ; }', ['MissingClassConstType']);

        self::assertStringContainsString("public const G = 'Psalm could not infer this type';", $stub);
        self::assertStringContainsString("public const TYPED = 'Psalm could not infer this type';", $stub);
        self::assertStringContainsString('const OBJ = new \\Dep();', $stub);
    }

    /**
     * @param list<string> $ignored_issues
     */
    private function getStub(string $code, array $ignored_issues = []): string
    {
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        foreach ($ignored_issues as $issue_name) {
            Config::getInstance()->setCustomErrorLevel($issue_name, Config::REPORT_SUPPRESS);
        }

        $this->addFile('somefile.php', $code);
        $this->analyzeFile('somefile.php', new Context());

        $codebase = $this->project_analyzer->getCodebase();

        return StubsGenerator::getAll(
            $codebase,
            $codebase->classlike_storage_provider,
            $codebase->file_storage_provider,
        );
    }
}
