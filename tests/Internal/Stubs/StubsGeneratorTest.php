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

    public function testTheGeneratedStubHasTheTypesAndDefaultsOfConstantsTheScannerLeftUnresolved(): void
    {
        $this->testConfig->add_param_default_to_docblock_type = true;
        // Nope::MODE is undefined
        $this->testConfig->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param string $v */
                function f($v = A::NUM): void {}

                class Base {
                    public const MODE = 3;
                }

                final class Child extends Base {
                    /** @param string $v */
                    public function m($v = A::NUM): void {}

                    public function p(int $m = parent::MODE): void {}

                    public function u(int $m = Nope::MODE): void {}

                    public function n(int $arg = ~Z::NUM): void {}

                    public function o(array $args = [[~Z::NUM]]): void {}
                }

                function g(int $arg = ~Z::NUM): void {}

                function h(array $args = [[~Z::NUM]]): void {}

                function k(array $args = [[Z::NUM]]): void {}

                final class Z {
                    public const NUM = 5;
                }

                final class A {
                    public const NUM = 10;
                }',
        );
        $this->analyzeFile('somefile.php', new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $stub = StubsGenerator::getAll(
            $codebase,
            $codebase->classlike_storage_provider,
            $codebase->file_storage_provider,
        );

        // the function and the method
        self::assertSame(2, substr_count($stub, '@param 10|string $v'));
        self::assertStringContainsString('function f($v = 10)', $stub);
        self::assertStringContainsString('function m($v = 10)', $stub);
        self::assertStringContainsString('function p(int $m = 3)', $stub);
        self::assertStringContainsString('function u(int $m)', $stub);
        // a default whose value isn't a literal is left out
        self::assertStringContainsString('function n(int $arg)', $stub);
        self::assertStringContainsString('function g(int $arg)', $stub);
        self::assertStringContainsString('function o(array $args)', $stub);
        self::assertStringContainsString('function h(array $args)', $stub);
        self::assertStringContainsString('function k(array $args = [[5]])', $stub);
    }

    public function testTheGeneratedStubKeepsADefaultOfTheConstantOfAClassDeclaredLater(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                function late(int $i = A::Y): void {}

                final class A {
                    public const Y = 10;
                }',
        );
        $this->analyzeFile('somefile.php', new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $stub = StubsGenerator::getAll(
            $codebase,
            $codebase->classlike_storage_provider,
            $codebase->file_storage_provider,
        );

        self::assertStringContainsString('function late(int $i = 10)', $stub);
    }

    public function testTheGeneratedStubHasTheGlobalConstantsTheScannerLeftUnresolved(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                const FLAG = A::FLAG;
                const BASE = 10;
                const ELEVEN = BASE + 1;
                define("DEFINED_FLAG", A::FLAG);
                // known, without a value a stub can write, as when the class is declared first
                const NEGATED = ~A::NUM;
                define("DEFINED_NEGATED", ~A::NUM);
                define("ROOT", __DIR__);
                const PATH = ROOT . "/src";

                final class A {
                    public const FLAG = true;
                    public const NUM = 10;
                }',
        );
        $this->analyzeFile('somefile.php', new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $stub = StubsGenerator::getAll(
            $codebase,
            $codebase->classlike_storage_provider,
            $codebase->file_storage_provider,
        );

        self::assertStringContainsString('const FLAG = true;', $stub);
        self::assertStringContainsString('const ELEVEN = 11;', $stub);
        self::assertStringContainsString('const DEFINED_FLAG = true;', $stub);
        self::assertStringContainsString("const NEGATED = 'Psalm could not infer this type';", $stub);
        self::assertStringContainsString("const DEFINED_NEGATED = 'Psalm could not infer this type';", $stub);
        self::assertStringContainsString("const PATH = 'Psalm could not infer this type';", $stub);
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

    public function testADefaultReadingConstantsThatDependOnEachOtherIsLeftOutOfTheStub(): void
    {
        $stub = $this->getStub('<?php
            final class A { public const Y = self::Z; public const Z = self::Y; }

            function f(int $i = A::Y): void {}', ['CircularReference']);

        self::assertStringContainsString('function f(int $i', $stub);
    }

    public function testABackedEnumCaseWithoutAResolvedValueGetsAUniquePlaceholder(): void
    {
        $stub = $this->getStub('<?php
            enum Late: string { case A = \Missing\K::U; case B = "Psalm could not infer this type: A"; }
            enum Declared: string { case A = self::P . "c"; const P = "x"; }

            enum Unknown: int { case A = \Missing\K::V; case B = 0; case C = \Missing\K::W; case D = 2; }
            enum Big: int { case A = 9223372036854775807; case B = \Missing\K::V; }', ['InvalidEnumCaseValue', 'UndefinedClass']);

        self::assertStringContainsString("case A = 'Psalm could not infer this type: A_';", $stub);
        // a constant of the enum that is declared after the case is known once the file is scanned
        self::assertStringContainsString("case A = 'xc';", $stub);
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
