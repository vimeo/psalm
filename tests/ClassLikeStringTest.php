<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_keys;
use function file_put_contents;
use function implode;
use function mkdir;
use function realpath;
use function rmdir;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_ends_with;
use function str_starts_with;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

final class ClassLikeStringTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testDontAllowStringStandInForNewClass(): void
    {
        $this->expectExceptionMessage('InvalidStringClass');
        $this->expectException(CodeException::class);
        Config::getInstance()->allow_string_standin_for_class = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class A {}

                $a = "A";

                new $a();',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * The autoloader would run the analyzed code (and any `exit` of it) inside the process of Psalm.
     */
    public function testClassExistsGuardDoesNotRunTheAutoloader(): void
    {
        $this->expectNotToPerformAssertions();

        $autoloaded = [];
        /** @psalm-capabilities read-props|write-this-props|write-refs */
        $autoloader = static function (string $class) use (&$autoloaded): void {
            if (str_starts_with($class, 'Guarded\\')) {
                $autoloaded[] = $class;
            }
        };

        spl_autoload_register($autoloader);

        try {
            $this->addFile(
                'somefile.php',
                '<?php
                    if (!class_exists("Guarded\\Klass")) {
                        class Klass {}
                    }

                    if (!interface_exists("Guarded\\Face")) {
                        class Face {}
                    }

                    if (!enum_exists("Guarded\\Suit")) {
                        class Suit {}
                    }',
            );

            $this->project_analyzer->setPhpVersion('8.1', 'tests');
            $this->analyzeFile('somefile.php', new Context());
        } finally {
            spl_autoload_unregister($autoloader);
        }

        if ($autoloaded) {
            self::fail('The autoloader was run for ' . implode(', ', $autoloaded));
        }
    }

    /**
     * Composer's class map only names the file, so the guard must check that the file declares the guarded kind.
     */
    public function testExistsGuardsCheckTheKindOfTheComposerMappedSymbol(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm_guard_' . uniqid();
        mkdir($dir);

        $declarations = [
            'InterfaceBehindClassGuard' => ['interface', 'class_exists'],
            'ClassBehindInterfaceGuard' => ['class', 'interface_exists'],
            'ClassBehindEnumGuard' => ['final class', 'enum_exists'],
            'EnumBehindClassGuard' => ['enum', 'class_exists'],
            'ClassBehindClassGuard' => ['abstract class', 'class_exists'],
            'AttributedInterfaceBehindClassGuard' => ['#[Attribute] interface', 'class_exists'],
            'ClassBehindLeadingBackslashGuard' => ['class', 'class_exists', '\\'],
        ];
        $class_map = [];
        $code = '<?php namespace Mapped;';

        foreach ($declarations as $name => $declaration) {
            [$keyword, $guard] = $declaration;
            $file = $dir . DIRECTORY_SEPARATOR . $name . '.php';
            $class_map['Mapped\\' . $name] = $file;
            file_put_contents($file, "<?php\nnamespace Mapped;\n" . $keyword . ' ' . $name . ' {}');
            $code .= "\n" . 'if (!' . $guard . '("' . ($declaration[2] ?? '') . 'Mapped\\' . $name . '")) { class '
                . $name . ' {} }';
        }

        $config = Config::getInstance();
        $this->assertInstanceOf(TestConfig::class, $config);
        $config->composer_files = $class_map;

        try {
            $this->addFile('somefile.php', $code);
            $this->project_analyzer->setPhpVersion('8.1', 'tests');
            $this->analyzeFile('somefile.php', new Context());

            $declared_in_file = [];
            $storage_provider = $this->project_analyzer->getCodebase()->classlike_storage_provider;

            foreach (array_keys($declarations) as $name) {
                $location = $storage_provider->get('Mapped\\' . $name)->location;
                $declared_in_file[$name] = $location !== null && str_ends_with($location->file_path, 'somefile.php');
            }

            self::assertSame(
                [
                    'InterfaceBehindClassGuard' => true,
                    'ClassBehindInterfaceGuard' => true,
                    'ClassBehindEnumGuard' => true,
                    'EnumBehindClassGuard' => false,
                    'ClassBehindClassGuard' => false,
                    'AttributedInterfaceBehindClassGuard' => true,
                    'ClassBehindLeadingBackslashGuard' => false,
                ],
                $declared_in_file,
            );
        } finally {
            foreach ($class_map as $file) {
                unlink($file);
            }

            rmdir($dir);
        }
    }

    /**
     * `defined(X::class . '::C')` of a class Composer maps to a file reads the declaration of the class in the file
     */
    public function testDefinedGuardOfAClassConstantReadsTheComposerMappedDeclaration(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm_guard_' . uniqid();
        mkdir($dir);

        $declarations = [
            'Declared' => 'final class Declared { public const ASC = "ASC"; }',
            'NotDeclared' => 'final class NotDeclared { public const DESC = "DESC"; public function asc(): void {} }',
            'SecondOfAStatement' => 'final class SecondOfAStatement { const A = 1, ASC = 2; }',
            'OnlyInAValue' => 'final class OnlyInAValue { const A = [self::B, ASC]; const B = 1; }',
            'Typed' => 'final class Typed { const string ASC = "ASC"; }',
            'OnlyAsAType' => 'final class OnlyAsAType { const ?ASC DESC = null; }',
            'EnumCase' => 'enum EnumCase { case ASC; }',
            'OnlyInAValueAfterAnAttribute' => 'final class OnlyInAValueAfterAnAttribute { #[\Deprecated]'
                . ' public const OLD = 1; public const MAP = [self::OLD, self::ASC]; }',
            'SecondAfterAnAttribute' => 'final class SecondAfterAnAttribute { #[\Deprecated]'
                . ' public const OLD = 1, ASC = 2; }',
            'DeclaredInBothBranches' => 'if (PHP_VERSION_ID > 0) { final class DeclaredInBothBranches { const ASC = 1; } }'
                . ' else { final class DeclaredInBothBranches { const ASC = 2; } }',
        ];
        $class_map = [];
        $code = '<?php namespace App;';

        foreach ($declarations as $name => $declaration) {
            $file = $dir . DIRECTORY_SEPARATOR . $name . '.php';
            $class_map['Mapped\\' . $name] = $file;
            file_put_contents($file, "<?php\nnamespace Mapped;\n" . $declaration);
            $code .= "\n" . 'if (defined(\\Mapped\\' . $name . '::class . "::ASC")) {'
                . ' final class ' . $name . ' { public function v(): bool { return true; } }'
                . ' } else { final class ' . $name . ' { public function v(): int { return 1; } } }';
        }

        $config = Config::getInstance();
        $this->assertInstanceOf(TestConfig::class, $config);
        $config->composer_files = $class_map;

        try {
            $this->addFile('somefile.php', $code);
            $this->project_analyzer->setPhpVersion('8.3', 'tests');
            $this->analyzeFile('somefile.php', new Context());

            $kept = [];
            $storage_provider = $this->project_analyzer->getCodebase()->classlike_storage_provider;

            foreach (array_keys($declarations) as $name) {
                $kept[$name] = $storage_provider->get('App\\' . $name)->methods['v']->return_type?->getId();
            }

            self::assertSame(
                [
                    'Declared' => 'bool',
                    'NotDeclared' => 'int',
                    'SecondOfAStatement' => 'bool',
                    'OnlyInAValue' => 'int',
                    'Typed' => 'bool',
                    'OnlyAsAType' => 'int',
                    'EnumCase' => 'bool',
                    'OnlyInAValueAfterAnAttribute' => 'int',
                    'SecondAfterAnAttribute' => 'bool',
                    'DeclaredInBothBranches' => 'bool',
                ],
                $kept,
            );
        } finally {
            foreach ($class_map as $file) {
                unlink($file);
            }

            rmdir($dir);
        }
    }

    /**
     * Declarations of the class in the mapped file that disagree on the constant leave the guard unknown
     */
    public function testDefinedGuardOfAClassConstantDeclaredInOneOfTheMappedDeclarationsIsUnknown(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm_guard_' . uniqid();
        mkdir($dir);
        $file = $dir . DIRECTORY_SEPARATOR . 'DeclaredInOneBranch.php';
        file_put_contents(
            $file,
            "<?php\nnamespace Mapped;\nif (PHP_VERSION_ID > 0) { final class DeclaredInOneBranch { const ASC = 1; } }"
                . ' else { final class DeclaredInOneBranch {} }',
        );

        $config = Config::getInstance();
        $this->assertInstanceOf(TestConfig::class, $config);
        $config->composer_files = ['Mapped\\DeclaredInOneBranch' => $file];

        $this->expectExceptionMessage('DuplicateClass');
        $this->expectException(CodeException::class);

        try {
            $this->addFile(
                'somefile.php',
                '<?php
                    namespace App;

                    if (defined(\Mapped\DeclaredInOneBranch::class . "::ASC")) {
                        final class A {}
                    } else {
                        final class A {}
                    }',
            );
            $this->analyzeFile('somefile.php', new Context());
        } finally {
            unlink($file);
            rmdir($dir);
        }
    }

    /**
     * A class-like of the scanned file answers a `defined()` guard of its constant only by a declaration above the
     * guard: one inside the guard is not known yet
     */
    public function testDefinedGuardOfAClassConstantOfTheScannedFileReadsTheDeclarationAboveIt(): void
    {
        $config = Config::getInstance();
        $this->assertInstanceOf(TestConfig::class, $config);
        $config->composer_files = ['App\\Foo' => 'somefile.php', 'App\\Guarded' => 'somefile.php'];

        $this->addFile(
            'somefile.php',
            '<?php
                namespace App;

                final class Foo {
                    public const ASC = 1;
                }

                if (defined(Foo::class . "::ASC")) {
                    final class A { public function v(): bool { return true; } }
                } else {
                    final class A { public function v(): int { return 1; } }
                }

                if (defined(Foo::class . "::DESC")) {
                    final class B { public function v(): bool { return true; } }
                } else {
                    final class B { public function v(): int { return 1; } }
                }

                if (!defined(Guarded::class . "::X")) {
                    final class Guarded {
                        public const X = 1;
                        public function v(): bool { return true; }
                    }
                }',
        );
        $this->analyzeFile('somefile.php', new Context());

        $kept = [];
        $storage_provider = $this->project_analyzer->getCodebase()->classlike_storage_provider;

        foreach (['A', 'B', 'Guarded'] as $name) {
            $kept[$name] = $storage_provider->get('App\\' . $name)->methods['v']->return_type?->getId();
        }

        self::assertSame(['A' => 'bool', 'B' => 'int', 'Guarded' => 'bool'], $kept);
    }

    /**
     * A PSR-4 lookup gives a path like `vendor/composer/../../src/Foo.php`: the class-like guarded in its own file is
     * still the scanned file's
     */
    public function testExistsGuardOfTheScannedFileItselfKeepsItsDeclarationWithAnUnnormalizedComposerPath(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm_guard_' . uniqid();
        mkdir($dir . DIRECTORY_SEPARATOR . 'sub', 0777, true);
        $dir = (string) realpath($dir);
        $file = $dir . DIRECTORY_SEPARATOR . 'SelfGuarded.php';
        $code = '<?php
            namespace Mapped;

            if (!class_exists(SelfGuarded::class)) {
                final class SelfGuarded {}
            }';
        file_put_contents($file, $code);

        $config = Config::getInstance();
        $this->assertInstanceOf(TestConfig::class, $config);
        $config->composer_files = [
            'Mapped\\SelfGuarded' => $dir . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . '..'
                . DIRECTORY_SEPARATOR . 'SelfGuarded.php',
        ];

        try {
            $this->addFile($file, $code);
            $this->analyzeFile($file, new Context());

            self::assertTrue(
                $this->project_analyzer->getCodebase()->classlike_storage_provider->has('Mapped\\SelfGuarded'),
            );
        } finally {
            unlink($file);
            rmdir($dir . DIRECTORY_SEPARATOR . 'sub');
            rmdir($dir);
        }
    }

    public function testAllowBuiltinClassStringStandInForNewClass(): void
    {
        $this->expectNotToPerformAssertions();

        // Reproduces a crash present since 3.4.0@99e6cd819f829babf50c5852d6f62d40b1fec9d9 (2019-06-03).
        Config::getInstance()->allow_string_standin_for_class = true;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace Foo;

                class UsesBuiltinClassString
                {
                    public function run(): void
                    {
                        $throwable_class = "\\AssertionError";
                        throw new $throwable_class("failed");
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAllowBuiltinClassStringStandInForStaticPropertyFetch(): void
    {
        $this->expectNotToPerformAssertions();

        Config::getInstance()->allow_string_standin_for_class = true;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace Foo;

                class UsesBuiltinClassString
                {
                    public function run(): void
                    {
                        $throwable_class = "\\AssertionError";
                        /** @psalm-suppress UndefinedPropertyFetch, MixedAssignment, UnusedVariable */
                        $value = $throwable_class::$prop;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCheckConstructorArgsForLeadingBackslashClassStringStandIn(): void
    {
        $this->expectExceptionMessage('InvalidScalarArgument');
        $this->expectException(CodeException::class);
        Config::getInstance()->allow_string_standin_for_class = true;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A {
                    public function __construct(int $i) {}
                }

                $a = "\\A";

                new $a("x");',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDisallowInterfaceInstantiationForLeadingBackslashClassStringStandIn(): void
    {
        $this->expectExceptionMessage('InterfaceInstantiation');
        $this->expectException(CodeException::class);
        Config::getInstance()->allow_string_standin_for_class = true;

        $this->addFile(
            'somefile.php',
            '<?php
                $a = "\\Countable";

                new $a();',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testInferStaticPropertyTypeForLeadingBackslashClassStringStandIn(): void
    {
        Config::getInstance()->allow_string_standin_for_class = true;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A {
                    /** @var int */
                    public static $p = 1;
                }

                $a = "\\A";

                $x = $a::$p;',
        );

        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        $this->assertSame('int', $context->vars_in_scope['$x']->getId());
    }

    public function testCheckStaticPropertyVisibilityForLeadingBackslashClassStringStandIn(): void
    {
        $this->expectExceptionMessage('InaccessibleProperty');
        $this->expectException(CodeException::class);
        Config::getInstance()->allow_string_standin_for_class = true;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A {
                    /** @var int */
                    private static $p = 1;
                }

                $a = "\\A";

                $x = $a::$p;',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDontAllowStringStandInForStaticMethodCall(): void
    {
        $this->expectExceptionMessage('InvalidStringClass');
        $this->expectException(CodeException::class);
        Config::getInstance()->allow_string_standin_for_class = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    public static function foo() : void {}
                }

                $a = "A";

                $a::foo();',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @param array<string, string> $expected_types
     */
    #[DataProvider('providerClassNameBeyondMaxStringLength')]
    public function testClassNameBeyondMaxStringLength(string $code, array $expected_types): void
    {
        $this->testConfig->max_string_length = 20;

        $this->addFile('somefile.php', $code);

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);

        $actual_types = [];
        foreach ($expected_types as $var_id => $_) {
            $actual_types[$var_id] = $context->vars_in_scope[$var_id]->getId();
        }

        $this->assertSame($expected_types, $actual_types);
    }

    /**
     * @return iterable<string, array{code: string, expected_types: array<string, string>}>
     * @psalm-pure
     */
    public static function providerClassNameBeyondMaxStringLength(): iterable
    {
        return [
            'shapeKeyComparedWithGenericArray' => [
                'code' => '<?php
                    namespace App;

                    final class VeryLongClassNameForTesting {}

                    /** @param array{VeryLongClassNameForTesting::class: int} $x */
                    function takes($x): int {
                        return count($x);
                    }

                    $a = takes([VeryLongClassNameForTesting::class => 1]);',
                'expected_types' => [
                    '$a' => 'int',
                ],
            ],
            'classConstFetch' => [
                'code' => '<?php
                    namespace App;

                    final class VeryLongClassNameForTesting {}

                    $a = VeryLongClassNameForTesting::class;
                    $b = new $a;
                    $c = $a . "Suffix";',
                'expected_types' => [
                    '$a' => 'App\VeryLongClassNameForTesting::class',
                    '$b' => 'App\VeryLongClassNameForTesting',
                    '$c' => 'literal-string&non-falsy-string',
                ],
            ],
            'docblockType' => [
                'code' => '<?php
                    namespace App;

                    final class VeryLongClassNameForTesting {}

                    /** @return VeryLongClassNameForTesting::class */
                    function name(): string {
                        return VeryLongClassNameForTesting::class;
                    }

                    $a = name();',
                'expected_types' => [
                    '$a' => 'App\VeryLongClassNameForTesting::class',
                ],
            ],
            'keysOfShape' => [
                'code' => '<?php
                    namespace App;

                    final class VeryLongClassNameForTesting {}

                    /** @return array{VeryLongClassNameForTesting::class: int} */
                    function shape(): array {
                        return [VeryLongClassNameForTesting::class => 1];
                    }

                    $a = array_keys(shape());
                    $b = array_flip(shape());
                    $c = array_key_first(shape());
                    foreach (shape() as $d => $_) {}',
                'expected_types' => [
                    '$a' => 'non-empty-list<App\VeryLongClassNameForTesting::class>',
                    '$b' => 'non-empty-array<int, App\VeryLongClassNameForTesting::class>',
                    '$c' => 'App\VeryLongClassNameForTesting::class',
                    '$d' => 'App\VeryLongClassNameForTesting::class',
                ],
            ],
            'shapeCombinedWithGenericArray' => [
                'code' => '<?php
                    namespace App;

                    final class VeryLongClassNameForTesting {}

                    /** @return array{VeryLongClassNameForTesting::class: int} */
                    function shape(): array {
                        return [VeryLongClassNameForTesting::class => 1];
                    }

                    /** @return array<string, int> */
                    function generic(): array {
                        return [];
                    }

                    $a = rand(0, 1) ? shape() : generic();',
                'expected_types' => [
                    '$a' => 'array<string, int>',
                ],
            ],
            'classConstantArrayKey' => [
                'code' => '<?php
                    namespace App;

                    final class VeryLongClassNameForTesting {
                        public const MAP = [self::class => 1];
                    }

                    $a = VeryLongClassNameForTesting::MAP;',
                'expected_types' => [
                    '$a' => "array{'App\\\\VeryLongClassNameForTesting'::class: 1}",
                ],
            ],
            'longLiteralStringIsStillWidened' => [
                'code' => '<?php
                    $a = "a string that is not the name of a class";',
                'expected_types' => [
                    '$a' => 'non-falsy-string',
                ],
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
            'templatedClassStringNarrowedToSeveralClassesHasNoKnownConstructor' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class A {
                        /** @param-out string $out */
                        public function __construct(mixed &$out) { $out = "x"; }
                    }

                    /** @psalm-consistent-constructor */
                    class B {
                        /** @param-out int $out */
                        public function __construct(mixed &$out) { $out = 1; }
                    }

                    /** @psalm-consistent-constructor */
                    class Z {
                        public function __construct(bool $val) {}
                    }

                    /**
                     * @template T of A|B|Z
                     * @param class-string<T> $c
                     */
                    function create(string $c): void {
                        if (!is_a($c, Z::class, true)) {
                            $out = null;
                            new $c($out);
                            if (is_int($out)) {
                                echo "B was created";
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newTemplatedClassStringWithTheArgumentsOfItsBoundIsTheTemplate' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class C {
                        public function __construct(string $val) {}
                    }

                    class D extends C {}

                    /**
                     * @template T of C
                     * @param class-string<T> $c
                     * @return T
                     */
                    function create(string $c): C {
                        return new $c("a");
                    }

                    $d = create(D::class);',
                'assertions' => [
                    '$d===' => 'D',
                ],
            ],
            'isAWithStringsNarrowsBothTheObjectsAndTheClassStringsOfAUnion' => [
                'code' => '<?php
                    interface X {
                        public static function doX(): void;
                    }

                    interface Y {
                        public static function doY(): void;
                    }

                    /** @return X|class-string<X> */
                    function getX(): object|string {
                        return X::class;
                    }

                    /** @return X|string */
                    function getXOrString(): object|string {
                        return "";
                    }

                    $v = getX();
                    $w = getXOrString();

                    if (is_a($v, Y::class, true) && is_a($w, Y::class, true)) {
                        $v::doX();
                        $v::doY();
                        $objectOrClassString = $v;
                        $objectOrString = $w;
                    }',
                'assertions' => [
                    '$objectOrClassString===' => 'X&Y|class-string<X&Y>',
                    '$objectOrString===' => 'X&Y|class-string<Y>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'isAWithStringsOfAnObjectOrAStringIsNotRedundant' => [
                'code' => '<?php
                    interface X {}

                    /** @param X|string $w */
                    function f(object|string $w): void {
                        if (is_a($w, X::class, true)) {
                            /** @psalm-check-type-exact $w = X|class-string<X> */;
                        } else {
                            /** @psalm-check-type-exact $w = string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'isSubclassOfAnObjectOrAStringIsNotRedundant' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @param Base|string $c */
                    function f($c): void {
                        if (is_subclass_of($c, Base::class)) {
                            /** @psalm-check-type-exact $c = Base|class-string<Base> */;
                        } else {
                            /** @psalm-check-type-exact $c = string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'isAWithStringsNarrowsANullableUnionOfObjectsAndClassStrings' => [
                'code' => '<?php
                    interface X {}
                    interface Y {}

                    /** @param X|class-string<X>|null $v */
                    function f(object|string|null $v): void {
                        if (is_a($v, Y::class, true)) {
                            /** @psalm-check-type-exact $v = X&Y|class-string<X&Y> */;
                        }

                        if (!is_a($v, Y::class, true)) {
                            /** @psalm-check-type-exact $v = X|class-string<X>|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringsOfIntersectionsSharingTheirFirstClassAreKeptApart' => [
                'code' => '<?php
                    class A {}
                    interface I {}
                    interface J {}

                    /** @return class-string<A&I>|class-string<A&J> */
                    function both(): string {
                        throw new RuntimeException();
                    }

                    /** @return class-string<A&I> */
                    function i(): string {
                        throw new RuntimeException();
                    }

                    /** @return class-string<A&J> */
                    function j(): string {
                        throw new RuntimeException();
                    }

                    /** @return class-string<A> */
                    function a(): string {
                        throw new RuntimeException();
                    }

                    $c = both();
                    $d = rand(0, 1) ? i() : j();
                    $e = rand(0, 1) ? $d : a();
                    $g = rand(0, 1) ? a() : $d;
                    $h = rand(0, 1) ? $d : A::class;',
                'assertions' => [
                    '$c===' => 'class-string<A&I>|class-string<A&J>',
                    '$d===' => 'class-string<A&I>|class-string<A&J>',
                    '$e===' => 'class-string<A>',
                    '$g===' => 'class-string<A>',
                    '$h===' => 'class-string<A>',
                ],
            ],
            'plainClassStringAbsorbsTheIntersectionsOfItsClassAndTheirKind' => [
                'code' => '<?php
                    interface I {}
                    interface J {}
                    /** @template T */
                    class A {}

                    /** @return enum-string<I> */
                    function enumOfI(): string { throw new RuntimeException(); }
                    /** @return class-string<I&J> */
                    function classOfIAndJ(): string { throw new RuntimeException(); }
                    /** @return enum-string<I&J> */
                    function enumOfIAndJ(): string { throw new RuntimeException(); }
                    /** @return class-string<A<int>&I> */
                    function classOfAAndI(): string { throw new RuntimeException(); }
                    /** @return class-string<A<int>&J> */
                    function classOfAAndJ(): string { throw new RuntimeException(); }
                    /** @return class-string<A> */
                    function classOfA(): string { throw new RuntimeException(); }

                    $plain_after = rand(0, 1) ? classOfIAndJ() : enumOfI();
                    $plain_before = rand(0, 1) ? enumOfI() : classOfIAndJ();
                    $enum_after = rand(0, 1) ? enumOfIAndJ() : enumOfI();
                    $enum_before = rand(0, 1) ? enumOfI() : enumOfIAndJ();
                    $generic_after = rand(0, 1) ? classOfAAndI() : (rand(0, 1) ? classOfAAndJ() : classOfA());
                    $generic_before = rand(0, 1) ? classOfA() : (rand(0, 1) ? classOfAAndJ() : classOfAAndI());
                    $literal = rand(0, 1) ? classOfAAndI() : (rand(0, 1) ? classOfAAndJ() : A::class);',
                'assertions' => [
                    '$plain_after===' => 'class-string<I>',
                    '$plain_before===' => 'class-string<I>',
                    '$enum_after===' => 'enum-string<I>',
                    '$enum_before===' => 'enum-string<I>',
                    '$generic_after===' => 'class-string<A>',
                    '$generic_before===' => 'class-string<A>',
                    '$literal===' => 'class-string<A>',
                ],
            ],
            'enumStringsOfIntersectionsSharingTheirFirstClassKeepTheirKind' => [
                'code' => '<?php
                    interface I {}
                    interface J {}
                    enum E: string implements I, J {
                        case A = "a";
                    }

                    /** @return enum-string<E&I> */
                    function i(): string {
                        throw new RuntimeException();
                    }

                    /** @return enum-string<E&J> */
                    function j(): string {
                        throw new RuntimeException();
                    }

                    /** @return class-string<E&J> */
                    function cj(): string {
                        throw new RuntimeException();
                    }

                    /** @return class-string<E> */
                    function ce(): string {
                        throw new RuntimeException();
                    }

                    $d = rand(0, 1) ? i() : j();
                    $g = rand(0, 1) ? i() : cj();
                    $h = rand(0, 1) ? i() : ce();',
                'assertions' => [
                    '$d===' => 'enum-string<E&I>|enum-string<E&J>',
                    '$g===' => 'class-string<E&J>|enum-string<E&I>',
                    '$h===' => 'class-string<E>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'getClassCombinedWithOtherStringsIsNonFalsy' => [
                'code' => '<?php
                    interface Shape {}

                    function shape(): Shape {
                        return new class implements Shape {};
                    }

                    $shape = shape();

                    $key = get_class($shape);
                    if (rand(0, 1)) {
                        $key = $key . "|";
                    }

                    $literal = get_class($shape);
                    if (rand(0, 1)) {
                        $literal = "x";
                    }

                    $ternary = rand(0, 1) ? get_class($shape) : "|" . get_class($shape);

                    $empty = get_class($shape);
                    if (rand(0, 1)) {
                        $empty = "";
                    }

                    $same = rand(0, 1) ? get_class($shape) : get_class($shape);',
                'assertions' => [
                    '$key===' => 'non-falsy-string',
                    '$literal===' => 'non-falsy-string',
                    '$ternary===' => 'non-falsy-string',
                    '$empty===' => 'string',
                    '$same===' => 'class-string<Shape>',
                ],
                'ignored_issues' => [],
            ],
            'getClassCombinedWithANumericStringIsNonEmpty' => [
                'code' => '<?php
                    interface Shape {}

                    function shape(): Shape {
                        return new class implements Shape {};
                    }

                    $shape = shape();

                    /** @var numeric-string $n */
                    $n = "1";

                    $first = rand(0, 1) ? get_class($shape) : $n;
                    $second = rand(0, 1) ? $n : get_class($shape);

                    $reverse = "1";
                    if (rand(0, 1)) {
                        $reverse = get_class($shape);
                    }

                    $assigned = $n;
                    if (rand(0, 1)) {
                        $assigned = get_class($shape);
                    }',
                'assertions' => [
                    '$first===' => 'non-empty-string',
                    '$second===' => 'non-empty-string',
                    '$assigned===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
            ],
            'getClassOfAUnionWithAnIntersectionIsComparedWithAClassOfTheUnion' => [
                'code' => '<?php
                    interface Shape {}
                    interface Marked {}
                    final class Circle implements Shape {}
                    abstract class Group implements Shape {}

                    /** @param (Group&Marked)|Shape $shape */
                    function flagged(object $shape): bool {
                        $class = get_class($shape);
                        $flags = [Circle::class => true];

                        return isset($flags[$class]) && $class === Circle::class;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateClassStringIsComparedWithAClassName' => [
                'code' => '<?php
                    final class Special {}

                    /**
                     * @template T of object
                     * @param class-string<T> $name
                     */
                    function isSpecial(string $name): bool {
                        return $name === "Special";
                    }

                    echo isSpecial(Special::class) ? "yes" : "no";',
                'assertions' => [],
                'ignored_issues' => ['InvalidStringClass'],
            ],
            'boundedTemplateClassStringIsComparedWithASubclassName' => [
                'code' => '<?php
                    abstract class Base {}
                    final class Child extends Base {}

                    /**
                     * @template T of Base
                     * @param class-string<T> $name
                     */
                    function isChild(string $name): bool {
                        return $name === "Child";
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidStringClass'],
            ],
            'negatedClassExistsOnTheLeftOfAnOrAllowsTheClassOnTheRight' => [
                'code' => '<?php
                    function check(): bool {
                        return !class_exists(Missing::class) || Missing::foo();
                    }

                    function checkTwo(): bool {
                        return (!class_exists(First::class) || !class_exists(Second::class)) || First::foo();
                    }',
            ],
            'classExistsGuardsAPropertyWrittenAfterItWasRead' => [
                'code' => '<?php
                    class A {}
                    function f(object $o): int {
                        if (class_exists(Missing::class) && $o instanceof Missing && $o->p === "a") {
                            $o->p = 2;
                            return $o->p;
                        }
                        return 0;
                    }
                    function g(A $o): int {
                        if (class_exists(Missing::class) && $o instanceof Missing && $o->p === "a") {
                            $o->p = 2;
                            return $o->p;
                        }
                        return 0;
                    }
                    function h(Countable $o): int {
                        if (class_exists(Missing::class) && $o instanceof Missing && $o->p === "a") {
                            $o->p = 2;
                            return $o->p;
                        }
                        return 0;
                    }',
            ],
            'classExistsGuardsThePropertyOfAnInterfaceAndAClass' => [
                'code' => '<?php
                    interface I {}
                    class A {}
                    function f(I $o): void {
                        if (class_exists(Missing::class) && $o instanceof A && $o instanceof Missing) {
                            if ($o->p) { echo 1; }
                            $o->q = 2;
                        }
                    }',
            ],
            'classExistsGuardsThePropertyOfAClassWithMagicMethods' => [
                'code' => '<?php
                    class A {
                        public function __get(string $n): string { return $n; }
                        /** @param mixed $v */
                        public function __set(string $n, $v): void { echo $n; }
                    }
                    function f(A $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            if ($o->p) { echo 1; }
                            $o->q = 2;
                        }
                    }',
            ],
            'classExistsKeepsTheTypeOfAPropertyAnotherClassDeclares' => [
                'code' => '<?php
                    class A { public int $p = 1; }
                    function f(object $o): int {
                        if (class_exists(Missing::class) && $o instanceof Missing && $o instanceof A) {
                            return $o->p;
                        }
                        return 0;
                    }',
            ],
            'classExistsKeepsTheTypeOfThePropertiesOfAnEnum' => [
                'code' => '<?php
                    function f(UnitEnum $e): string {
                        if (class_exists(Missing::class) && $e instanceof Missing) {
                            return $e->name;
                        }
                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classExistsKeepsTheTypeOfAPseudoProperty' => [
                'code' => '<?php
                    interface I {}
                    /** @property int $p */
                    class A {
                        /** @return mixed */
                        public function __get(string $n) { return $n; }
                    }
                    function f(I $o): int {
                        if (class_exists(Missing::class) && $o instanceof A && $o instanceof Missing) {
                            return $o->p;
                        }
                        return 0;
                    }
                    function g(object $o): int {
                        if (class_exists(Missing::class) && $o instanceof Missing && $o instanceof A) {
                            return $o->p;
                        }
                        return 0;
                    }',
            ],
            'classExistsGuardsAPseudoPropertyWithoutMagicMethods' => [
                'code' => '<?php
                    interface I {}
                    /** @property int $p */
                    class A {}
                    function f(object $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing && $o instanceof A) {
                            if ($o->p) { echo 1; }
                            $o->p = 1;
                        }
                    }
                    function g(I $o): void {
                        if (class_exists(Missing::class) && $o instanceof A && $o instanceof Missing) {
                            if ($o->p) { echo 1; }
                            $o->p = 1;
                        }
                    }',
            ],
            'classExistsGuardsTheReadOfAProperty' => [
                'code' => '<?php
                    function f(object $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            if ($o->p) { echo 1; }
                        }
                    }',
            ],
            'classExistsGuardsTheWriteOfAProperty' => [
                'code' => '<?php
                    function f(object $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            $o->p = 2;
                        }
                    }',
            ],
            'classExistsGuardsThePropertyOfAUnion' => [
                'code' => '<?php
                    final class A { public int $p = 1; }
                    function f(object $o): void {
                        if (class_exists(Missing::class) && ($o instanceof A || $o instanceof Missing)) {
                            if ($o->p) { echo 1; }
                            $o->p = 2;
                        }
                    }',
            ],
            'classExistsGuardsTheReadOfAPropertyOfAnIntersectionWithAnInterface' => [
                'code' => '<?php
                    function f(Countable $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            if ($o->p) { echo 1; }
                        }
                    }',
            ],
            'classExistsGuardsTheWriteOfAPropertyOfAnIntersectionWithAnInterface' => [
                'code' => '<?php
                    function f(Countable $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            $o->p = 2;
                        }
                    }',
            ],
            'classExistsGuardsTheReadOfAPropertyOfAnIntersectionWithAClass' => [
                'code' => '<?php
                    class A {}
                    function f(A $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            if ($o->p) { echo 1; }
                        }
                    }',
            ],
            'classExistsGuardsTheWriteOfAPropertyOfAnIntersectionWithAClass' => [
                'code' => '<?php
                    class A {}
                    function f(A $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            $o->p = 2;
                        }
                    }',
            ],
            'allowClassExistsChecksCombinedWithAnd' => [
                'code' => '<?php
                    function test(): void {
                        if (class_exists(\\Doesnt\\Really::class) && class_exists(\\Doesnt\\Either::class)) {
                            \\Doesnt\\Really::something();
                            \\Doesnt\\Either::something();
                            new \\Doesnt\\Either();
                        }
                    }',
            ],
            'allowClassExistsChecksCombinedWithOrAndAnEarlyReturn' => [
                'code' => '<?php
                    /** @param class-string $class */
                    function test(string $class): void {
                        if (!class_exists(\\Doesnt\\Really::class) || !class_exists(\\Doesnt\\Either::class)) {
                            return;
                        }

                        if (is_subclass_of($class, \\Doesnt\\Really::class)
                            || is_subclass_of($class, \\Doesnt\\Either::class)
                        ) {
                            new \\Doesnt\\Either();
                        }
                    }',
            ],
            'classExistsImportedUnderAnotherNameAllowsTheClassAfterAnEarlyReturn' => [
                'code' => '<?php
                    namespace App;

                    use function class_exists as hasClass;

                    function test(): string {
                        if (!hasClass(\Lib\Missing::class)) {
                            return "";
                        }

                        new \Lib\Missing();

                        return \Lib\Missing::class;
                    }',
            ],
            'allowClassExistsChecksCombinedWithSeveralOperands' => [
                'code' => '<?php
                    function test(): void {
                        if (class_exists("Doesnt\\One") && class_exists("Doesnt\\Two") && class_exists("Doesnt\\Three")) {
                            \\Doesnt\\Three::something();
                        }
                    }',
            ],
            'allowInterfaceAndEnumExistsChecksCombinedWithAnd' => [
                'code' => '<?php
                    function test(): void {
                        if (interface_exists(\\Doesnt\\Really::class) && enum_exists(\\Doesnt\\Either::class)) {
                            \\Doesnt\\Really::something();
                            \\Doesnt\\Either::something();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'isSubclassOfKeepsTheTemplateOfAClassString' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    abstract class Message {}
                    class MessageImpl extends Message {}

                    interface Builder
                    {
                        /**
                         * @template T as object
                         * @psalm-param class-string<T> $className
                         * @return T
                         */
                        public function build(string $className);
                    }

                    class MessageBuilder implements Builder
                    {
                        public function build(string $className)
                        {
                            if (!is_subclass_of($className, Message::class)) {
                                throw new \LogicException();
                            }

                            return new $className();
                        }
                    }

                    function run(MessageBuilder $builder): MessageImpl
                    {
                        return $builder->build(MessageImpl::class);
                    }',
                'assertions' => [],
            ],
            'isAKeepsTheTemplateOfAClassString' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    abstract class Message {}

                    /**
                     * @template T of object
                     * @param class-string<T> $className
                     * @return T
                     */
                    function make(string $className): object
                    {
                        if (!is_a($className, Message::class, true)) {
                            throw new \LogicException();
                        }

                        return new $className();
                    }',
            ],
            'isSubclassOfOfAClassStringWithAnUnrelatedBound' => [
                'code' => '<?php
                    interface HasName {}
                    interface HasId {}

                    /**
                     * @template T of HasName
                     * @param class-string<T> $className
                     * @return T
                     */
                    function make(string $className): object
                    {
                        if (!is_subclass_of($className, HasId::class)) {
                            throw new \LogicException();
                        }

                        return new $className();
                    }',
            ],
            'staticInAListParameterOfAStaticCallNamingAClass' => [
                'code' => '<?php
                    class Example {
                        private int $v = 1;

                        /** @param list<static> $xs */
                        public static function contains(array $xs, int $v): bool {
                            foreach ($xs as $x) {
                                if ($x->v === $v) {
                                    return true;
                                }
                            }

                            return false;
                        }
                    }

                    Example::contains([new Example(), new Example()], 1);',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'classStringOfStaticOnATemplateReceiverIsOfTheTemplate' => [
                'code' => '<?php
                    class P {
                        /** @return class-string<static> */
                        public function cls(): string { return static::class; }
                    }

                    final class F {
                        /** @return class-string<static> */
                        public function cls(): string { return static::class; }
                    }

                    /**
                     * @template T of P
                     * @template U of F
                     */
                    final class Box {
                        /**
                         * @param T $t
                         * @param U $u
                         */
                        public function __construct(private P $t, private F $u) {}

                        /** @return class-string<T> */
                        public function cls(): string {
                            return $this->t->cls();
                        }

                        /** @return class-string<U> */
                        public function finalCls(): string {
                            return $this->u->cls();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
                'php_version' => '8.0',
            ],
            'staticInAStaticCallNamingAClassIsThatClass' => [
                'code' => '<?php
                    class Foo {
                        /** @param class-string<static> $class */
                        public static function classString(string $class): void {}

                        /** @param static $object */
                        public static function object($object): void {}
                    }

                    class Bar extends Foo {}

                    Foo::classString(Foo::class);
                    Foo::classString(Bar::class);
                    Bar::classString(Bar::class);
                    Foo::object(new Foo);
                    Foo::object(new Bar);
                    Bar::object(new Bar);',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'interfaceAndEnumLiteralsForInterfaceAndEnumStrings' => [
                'code' => <<<'PHP'
                    <?php
                    final class Invoice {}
                    interface Payable {}
                    enum Status {}

                    /** @param interface-string $interface */
                    function takesInterface(string $interface): void {}

                    /** @param enum-string $enum */
                    function takesEnum(string $enum): void {}

                    /** @param class-string $class */
                    function takesClass(string $class): void {}

                    takesInterface(Payable::class);
                    takesEnum(Status::class);
                    takesClass(Invoice::class);
                    takesClass(Payable::class);
                    takesClass(Status::class);
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arrayOfClassConstants' => [
                'code' => '<?php
                    /**
                     * @param array<class-string> $arr
                     */
                    function takesClassConstants(array $arr) : void {}

                    class A {}
                    class B {}

                    takesClassConstants([A::class, B::class]);',
            ],
            'arrayOfStringClasses' => [
                'code' => '<?php
                    /**
                     * @param array<class-string> $arr
                     */
                    function takesClassConstants(array $arr) : void {}

                    class A {}
                    class B {}

                    takesClassConstants(["A", "B"]);',
                'assertions' => [],
                'ignored_issues' => ['ArgumentTypeCoercion'],
            ],
            'singleClassConstantAsConstant' => [
                'code' => '<?php
                    /**
                     * @param class-string $s
                     */
                    function takesClassConstants(string $s) : void {}

                    class A {}

                    takesClassConstants(A::class);',
            ],
            'singleClassConstantWithString' => [
                'code' => '<?php
                    /**
                     * @param class-string $s
                     */
                    function takesClassConstants(string $s) : void {}

                    class A {}

                    /** @psalm-suppress ArgumentTypeCoercion */
                    takesClassConstants("A");',
                'assertions' => [],
            ],
            'returnClassConstant' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @return class-string
                     */
                    function takesClassConstants() : string {
                        return A::class;
                    }',
            ],
            'returnClassConstantAllowCoercion' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @return class-string
                     */
                    function takesClassConstants() : string {
                        return "A";
                    }',
                'assertions' => [],
                'ignored_issues' => ['LessSpecificReturnStatement', 'MoreSpecificReturnType'],
            ],
            'returnClassConstantArray' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /**
                     * @return array<class-string>
                     */
                    function takesClassConstants() : array {
                        return [A::class, B::class];
                    }',
            ],
            'returnClassConstantArrayAllowCoercion' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /**
                     * @return array<class-string>
                     */
                    function takesClassConstants() : array {
                        return ["A", "B"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['LessSpecificReturnStatement', 'MoreSpecificReturnType'],
            ],
            'ifClassStringEquals' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /** @param class-string $class */
                    function foo(string $class) : void {
                        if ($class === A::class) {}
                        if ($class === A::class || $class === B::class) {}
                    }',
            ],
            'classStringCombination' => [
                'code' => '<?php
                    class A {}

                    /** @return class-string */
                    function foo() : string {
                        return A::class;
                    }

                    /** @param class-string $a */
                    function bar(string $a) : void {}

                    bar(rand(0, 1) ? foo() : A::class);
                    bar(rand(0, 1) ? A::class : foo());',
            ],
            'assertionToClassString' => [
                'code' => '<?php
                    class A {}

                    function foo(string $s) : void {
                        if ($s === A::class) {
                            bar($s);
                        }
                    }

                    /** @param class-string $s */
                    function bar(string $s) : void {
                        new $s();
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'constantArrayOffset' => [
                'code' => '<?php
                    class A {
                        const FOO = [
                            B::class => "bar",
                        ];
                    }
                    class B {}

                    /** @param class-string $s */
                    function bar(string $s) : void {}

                    foreach (A::FOO as $class => $_) {
                        bar($class);
                    }',
            ],
            'arrayEquivalence' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    $foo = [
                        A::class,
                        B::class
                    ];

                    foreach ($foo as $class) {
                        if ($class === A::class) {}
                    }',
            ],
            'switchMixedVar' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    class C {}

                    /** @param mixed $a */
                    function foo($a) : void {
                        switch ($a) {
                            case A::class:
                                return;

                            case B::class:
                            case C::class:
                                return;
                        }
                    }',
            ],
            'reconcileToFalsy' => [
                'code' => '<?php
                    /** @psalm-param ?class-string $s */
                    function bar(?string $s) : void {}

                    class A {}

                    /** @psalm-return ?class-string */
                    function bat() {
                        if (rand(0, 1)) return null;
                        return A::class;
                    }

                    $a = bat();
                    $a ? 1 : 0;
                    bar($a);',
            ],
            'allowTraitClassComparison' => [
                'code' => '<?php
                    trait T {
                        public function foo() : void {
                            if (self::class === A::class) {}
                            if (self::class !== A::class) {}
                        }
                    }

                    class A {
                        use T;
                    }

                    class B {
                        use T;
                    }',
            ],
            'literalClassStringOfTraitSatisfiesTraitString' => [
                'code' => '<?php
                    trait MyTrait {}

                    /** @param trait-string $t */
                    function takesTrait(string $t): void {}

                    takesTrait(MyTrait::class);',
            ],
            'refineStringToClassString' => [
                'code' => '<?php
                    class A {}

                    function foo(string $s) : ?A {
                        if ($s !== A::class) {
                            return null;
                        }
                        return new $s();
                    }',
            ],
            'takesChildOfClass' => [
                'code' => '<?php
                    class A {}
                    class AChild extends A {}

                    /**
                     * @param class-string<A> $s
                     */
                    function foo(string $s) : void {}

                    foo(AChild::class);',
            ],
            'returnClassConstantClassStringParameterized' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @return class-string<A> $s
                     */
                    function foo(A $a) : string {
                        return $a::class;
                    }',
            ],
            'returnGetCalledClassClassStringParameterized' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return class-string<A> $s
                         */
                        function foo() : string {
                            return get_called_class();
                        }
                    }',
            ],
            'returnGetClassClassStringParameterized' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @return class-string<A> $s
                     */
                    function foo(A $a) : string {
                        return get_class($a);
                    }',
            ],
            'returnGetParentClassClassStringParameterizedNoArg' => [
                'code' => '<?php
                    class A {}

                    class B extends A {
                        /**
                         * @return class-string<A> $s
                         */
                        function foo() : string {
                            return get_parent_class();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'getParentClassWithoutArgumentIsTheParentClass' => [
                'code' => '<?php
                    class A {}

                    class B extends A {
                        public function f(): void {
                            $parent = get_parent_class();
                            /** @psalm-check-type-exact $parent = A::class */;
                            $object = new $parent();
                            /** @psalm-check-type-exact $object = A */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'getParentClassWithoutArgumentInATraitIsTheParentOfTheUsingClass' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    trait T {
                        public function f(): void {
                            $parent = get_parent_class();
                            /** @psalm-check-type-exact $parent = B::class */;
                        }
                    }

                    class C extends B {
                        use T;
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'createClassOfTypeFromString' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @return class-string<A> $s
                     */
                    function foo(string $s) : string {
                        if (!class_exists($s)) {
                            throw new \UnexpectedValueException("bad");
                        }

                        if (!is_a($s, A::class, true)) {
                            throw new \UnexpectedValueException("bad");
                        }

                        return $s;
                    }',
            ],
            'createClassOfTypeFromStringUsingIsSubclassOf' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @return class-string<A> $s
                     */
                    function foo(string $s) : string {
                        if (!class_exists($s)) {
                            throw new \UnexpectedValueException("bad");
                        }

                        if (!is_subclass_of($s, A::class)) {
                            throw new \UnexpectedValueException("bad");
                        }

                        return $s;
                    }',
            ],
            'checkSubclassOfAbstract' => [
                'code' => '<?php
                    interface Foo {
                        public static function Bar() : bool;
                    };

                    class FooClass implements Foo {
                        public static function Bar() : bool {
                            return true;
                        }
                    }

                    function foo(string $className) : bool {
                        if (is_subclass_of($className, Foo::class, true)) {
                            return $className::Bar();
                        }

                        return false;
                    }',
            ],
            'explicitIntersectionClassString' => [
                'code' => '<?php
                    interface Foo {
                        public static function one() : void;
                    };

                    interface Bar {
                        public static function two() : void;
                    }

                    /**
                     * @param interface-string<Foo&Bar> $className
                     */
                    function foo($className) : void {
                        $className::one();
                        $className::two();
                    }',
            ],
            'implicitIntersectionClassString' => [
                'code' => '<?php
                    interface Foo {
                        public static function one() : bool;
                    };

                    interface Bar {
                        public static function two() : bool;
                    }

                    /**
                     * @param interface-string<Bar> $className
                     */
                    function foo(string $className) : void {
                        $className::two();

                        if (is_subclass_of($className, Foo::class, true)) {
                            $className::one();
                            $className::two();
                        }
                    }',
            ],
            'isANarrowsEachClassStringOfAUnion' => [
                'code' => '<?php
                    interface HasName {
                        public static function name(): string;
                    }
                    abstract class Base {}

                    /** @param class-string<HasName|Base> $class */
                    function isA(string $class): string {
                        if (is_a($class, HasName::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<HasName>|class-string<Base&HasName> */;
                            return $class::name();
                        }

                        return "";
                    }

                    /** @param class-string<HasName|Base> $class */
                    function isSubclassOf(string $class): string {
                        return is_subclass_of($class, HasName::class) ? $class::name() : "";
                    }',
            ],
            'isANarrowsAUnionOfClassStringsNoneOfWhichIsOfTheInterface' => [
                'code' => '<?php
                    interface HasName {
                        public static function name(): string;
                    }
                    class A {}
                    class B {}

                    /** @param class-string<A>|class-string<B>|null $class */
                    function f(?string $class): string {
                        if (is_a($class, HasName::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<A&HasName>|class-string<B&HasName> */;
                            return $class::name();
                        }

                        return "";
                    }',
            ],
            'isARemovesTheClassStringsOfAUnionThatCannotBeOfTheClass' => [
                'code' => '<?php
                    interface HasName {
                        public static function name(): string;
                    }
                    class A {}
                    final class FinalB {}
                    interface Named extends HasName {}
                    class Other {}

                    /** @param class-string<A>|class-string<FinalB> $class */
                    function finalClass(string $class): string {
                        if (is_a($class, HasName::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<A&HasName> */;
                            return $class::name();
                        }

                        return "";
                    }

                    /** @param class-string<Named>|class-string<FinalB> $class */
                    function finalClassNextToAChild(string $class): void {
                        if (is_a($class, HasName::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<Named> */;
                        }
                    }

                    /** @param class-string<A>|class-string<HasName> $class */
                    function unrelatedClass(string $class): void {
                        if (is_a($class, Other::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<HasName&Other> */;
                        }
                    }',
            ],
            'isAKeepsTheClassStringsOfAUnionThatAreOfTheInterface' => [
                'code' => '<?php
                    interface Animal {}
                    interface Cat extends Animal {
                        public static function sound(): string;
                    }
                    interface Dog extends Animal {
                        public static function sound(): string;
                    }

                    /** @param class-string<Cat>|class-string<Dog> $class */
                    function f(string $class): string {
                        if (is_a($class, Animal::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<Cat>|class-string<Dog> */;
                            return $class::sound();
                        }

                        return "";
                    }',
            ],
            'isANarrowsLiteralClassStringsNextToAClassString' => [
                'code' => '<?php
                    interface HasName {
                        public static function name(): string;
                    }
                    class A {}
                    final class FinalB {}
                    final class Impl implements HasName {
                        public static function name(): string {
                            return "impl";
                        }
                    }

                    /** @param Impl::class|FinalB::class $class */
                    function literals(string $class): void {
                        if (is_a($class, HasName::class, true)) {
                            /** @psalm-check-type-exact $class = Impl::class */;
                        }
                    }

                    /** @param Impl::class|FinalB::class|class-string<A> $class */
                    function literalsAndClassString(string $class): string {
                        if (is_a($class, HasName::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<A&HasName>|class-string<Impl> */;
                            return $class::name();
                        }

                        return "";
                    }',
            ],
            'isANarrowsAClassStringOfATemplateNextToAnother' => [
                'code' => '<?php
                    interface HasName {
                        public static function name(): string;
                    }
                    class A {}
                    class B {}

                    /**
                     * @template T of B
                     * @param class-string<T>|class-string<A> $class
                     */
                    function classStringOfT(string $class): string {
                        return is_a($class, HasName::class, true) ? $class::name() : "";
                    }

                    /**
                     * @template T of class-string<A>|class-string<B>
                     * @param T $class
                     */
                    function templateOfClassStrings(string $class): string {
                        return is_a($class, HasName::class, true) ? $class::name() : "";
                    }',
            ],
            'isARemovesAClassStringOfATemplateThatCannotBeOfTheClass' => [
                'code' => '<?php
                    interface HasName {}
                    class A {
                        public static function a(): void {}
                    }
                    final class FinalB {}

                    /**
                     * @template T of FinalB
                     * @param class-string<T>|class-string<A> $class
                     */
                    function nextToAClassString(string $class): void {
                        if (is_a($class, HasName::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<A&HasName> */;
                            $class::a();
                        }
                    }

                    /**
                     * @template T of A
                     * @template U of FinalB
                     * @param class-string<T>|class-string<U> $class
                     */
                    function nextToATemplate(string $class): void {
                        if (is_a($class, HasName::class, true)) {
                            $class::a();
                        }
                    }',
            ],
            'isAKeepsClassStringsOfTemplatesNoneOfWhichCanBeOfTheClass' => [
                'code' => '<?php
                    interface HasName {
                        public static function name(): string;
                    }
                    final class A {}
                    final class B {}

                    /**
                     * @template T of A
                     * @template U of B
                     * @param class-string<T>|class-string<U> $class
                     */
                    function f(string $class): string {
                        return is_a($class, HasName::class, true) ? $class::name() : "";
                    }',
            ],
            'isANarrowsTheObjectsAndEachClassStringOfAUnion' => [
                'code' => '<?php
                    interface HasName {
                        public static function name(): string;
                    }
                    class A {}
                    class B {}

                    /** @param A|class-string<A>|class-string<B> $value */
                    function f($value): string {
                        if (is_a($value, HasName::class, true)) {
                            /** @psalm-check-type-exact $value = A&HasName|class-string<A&HasName>|class-string<B&HasName> */;
                            return $value::name();
                        }

                        return "";
                    }',
            ],
            'isAOfAnyStringOrClassStringNextToAClassString' => [
                'code' => '<?php
                    interface HasName {
                        public static function name(): string;
                    }
                    class A {}

                    /** @param string|class-string<A> $class */
                    function anyString(string $class): void {
                        if (is_a($class, HasName::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<HasName> */;
                        }
                    }

                    /** @param class-string|class-string<A> $class */
                    function anyClass(string $class): void {
                        if (is_a($class, HasName::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<HasName> */;
                        }
                    }',
            ],
            'arrayKeyOrScalarUsedAsAClassIsReadAsAString' => [
                'code' => '<?php
                    /**
                     * @param array<list<int>> $classes
                     * @param scalar $scalar
                     */
                    function f(array $classes, $scalar): void {
                        foreach ($classes as $class => $_) {
                            $object = new $class();
                            /** @psalm-check-type-exact $object = object */
                            $class::run();
                            $class::$property;
                        }

                        new $scalar();
                        $scalar::run();
                        $scalar::$property;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidStringClass'],
            ],
            'failedIsAOfAUnionOfClassStringsKeepsTheOthers' => [
                'code' => '<?php
                    interface HasName {
                        public static function name(): string;
                    }
                    class A {
                        public static function a(): void {}
                    }
                    class B {
                        public static function a(): void {}
                    }

                    /** @param class-string<A>|class-string<B> $class */
                    function f(string $class): void {
                        if (!is_a($class, HasName::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<A>|class-string<B> */;
                            $class::a();
                        }

                        $class::a();
                    }',
            ],
            'negatedIsARemovesMatchingClassStringsFromUnion' => [
                'code' => '<?php
                    interface HasName {
                        public static function name(): string;
                    }
                    class A {
                        public static function a(): void {}
                    }
                    class B {}

                    /** @param class-string<HasName>|class-string<A> $class */
                    function interfaceInUnion(string $class): void {
                        if (is_a($class, HasName::class, true)) {
                            return;
                        }
                        /** @psalm-check-type-exact $class = class-string<A> */;
                        $class::a();
                    }

                    /** @param A::class|B::class $class */
                    function literalClassStrings(string $class): void {
                        if (is_a($class, B::class, true)) {
                            return;
                        }
                        /** @psalm-check-type-exact $class = A::class */;
                    }',
            ],
            'negatedIsSubclassOfRemovesSubclassClassStringsFromUnion' => [
                'code' => '<?php
                    interface I {}
                    class A {}
                    class B implements I {}
                    class ChildB extends B {}

                    /** @param class-string<A>|class-string<ChildB> $class */
                    function removesSubclass(string $class): void {
                        if (is_subclass_of($class, B::class)) {
                            return;
                        }
                        /** @psalm-check-type-exact $class = class-string<A> */;
                    }

                    /** @param class-string<B>|class-string<ChildB> $class */
                    function keepsClassItself(string $class): void {
                        if (is_subclass_of($class, B::class)) {
                            return;
                        }
                        /** @psalm-check-type-exact $class = class-string<B> */;
                    }

                    /** @param class-string<I&B>|class-string<ChildB> $class */
                    function keepsIntersectionContainingClassItself(string $class): void {
                        if (is_subclass_of($class, B::class)) {
                            return;
                        }
                        /** @psalm-check-type-exact $class = class-string<I&B> */;
                    }

                    /** @param B::class|ChildB::class $class */
                    function keepsLiteralClassItself(string $class): void {
                        if (is_subclass_of($class, B::class)) {
                            return;
                        }
                        /** @psalm-check-type-exact $class = B::class */;
                    }',
            ],
            'negatedIsAAndIsSubclassOfWithoutAllowStringKeepClassStrings' => [
                'code' => '<?php
                    class B {}
                    class ChildB extends B {}

                    /** @param B|class-string<B> $x */
                    function disallowStringIsA(object|string $x): void {
                        if (!is_a($x, B::class, false)) {
                            /** @psalm-check-type-exact $x = class-string<B> */;
                        }
                    }

                    /** @param ChildB|class-string<ChildB> $x */
                    function disallowStringIsSubclassOf(object|string $x): void {
                        if (!is_subclass_of($x, B::class, false)) {
                            /** @psalm-check-type-exact $x = class-string<ChildB> */;
                        }
                    }

                    /** @param class-string<ChildB> $x */
                    function uncertainAllowStringIsSubclassOf(string $x, bool $allow): void {
                        if (!is_subclass_of($x, B::class, $allow)) {
                            /** @psalm-check-type-exact $x = class-string<ChildB> */;
                        }
                    }

                    /**
                     * @param class-string<B>|int $x
                     * @param true $allow
                     */
                    function typedTrueAllowStringIsA(string|int $x, bool $allow): void {
                        if (!is_a($x, B::class, $allow)) {
                            /** @psalm-check-type-exact $x = int */;
                        }
                    }

                    /**
                     * @param ChildB|class-string<ChildB> $x
                     * @param false $allow
                     */
                    function typedFalseAllowStringIsSubclassOf(object|string $x, bool $allow): void {
                        if (!is_subclass_of($x, B::class, $allow)) {
                            /** @psalm-check-type-exact $x = class-string<ChildB> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
                'php_version' => '8.0',
            ],
            'negatedIsAOnTemplateBoundContainingTemplateParamClass' => [
                'code' => '<?php
                    class A {}
                    class ChildA extends A {}
                    class B {}

                    /**
                     * @template T of A|ChildA
                     * @template U of class-string<T>|int
                     * @param U $x
                     */
                    function removesFullyExcludedTemplateParamClassBound($x): int {
                        if (!is_a($x, A::class, true)) {
                            return $x;
                        }

                        return 0;
                    }

                    /**
                     * @template T of A|B
                     * @template U of class-string<T>|int
                     * @param U $x
                     * @return class-string<T>|null
                     */
                    function keepsPartiallyExcludedTemplateParamClassBound($x): ?string {
                        if (!is_a($x, A::class, true) && is_string($x)) {
                            return $x;
                        }

                        return null;
                    }',
            ],
            'negatedIsAOnTemplateBoundedByTemplateClassStringNarrowsBounds' => [
                'code' => '<?php
                    final class A {}
                    final class B {
                        public static function b(): void {}
                    }

                    /**
                     * @template T of A|B
                     * @template C of class-string<T>
                     * @param C $c
                     */
                    function nested(string $c): void {
                        if (!is_a($c, A::class, true)) {
                            $c::b();
                        }
                    }',
            ],
            'isAOfAnUnknownInterfaceIsPossibleForEachClassStringOfAUnion' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /** @param class-string<A>|class-string<B> $class */
                    function f(string $class): void {
                        if (is_a($class, Missing::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<A&Missing>|class-string<B&Missing> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass', 'UndefinedDocblockClass'],
            ],
            'isANarrowsEachGenericClassStringOfAUnion' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}
                    /**
                     * @template T
                     * @extends Box<T>
                     */
                    interface NamedBox extends Box {}
                    class A {}

                    /** @param class-string<Box<int>>|class-string<A> $class */
                    function f(string $class): void {
                        if (is_a($class, NamedBox::class, true)) {
                            /** @psalm-check-type-exact $class = class-string<NamedBox<int>>|class-string<A&NamedBox> */;
                        }
                    }',
            ],
            'failedInstanceofOfOneOfSeveralClassNamesKeepsTheType' => [
                'code' => '<?php
                    class Cat {
                        public function meow(): string { return "meow"; }
                    }
                    final class Dog {
                        public function bark(): string { return "woof"; }
                    }
                    final class Fish {}

                    /** @return Cat|Dog */
                    function getPet(): object { return new Dog(); }
                    /** @return Cat|Dog|Fish */
                    function getAnimal(): object { return new Fish(); }

                    function describe(Cat|Dog $pet, bool $expectCat): string {
                        $expected = $expectCat ? Cat::class : Dog::class;

                        if (!$pet instanceof $expected) {
                            return "unexpected " . ($pet instanceof Cat ? $pet->meow() : $pet->bark());
                        }

                        return "ok";
                    }

                    function firstMismatch(Cat|Dog $pet): ?string {
                        foreach ([Cat::class, Dog::class] as $class) {
                            if ($pet instanceof $class) {
                                continue;
                            }

                            return $class . " expected, got " . $pet::class;
                        }

                        return null;
                    }

                    $expected = rand(0, 1) ? Cat::class : Dog::class;

                    $pet = getPet();
                    $unexpected_pet = $pet instanceof $expected ? null : $pet;

                    $animal = getAnimal();
                    $expected_animal = $animal instanceof $expected ? $animal : null;
                    $unexpected_animal = $animal instanceof $expected ? null : $animal;

                    $one = Cat::class;
                    $not_a_cat = $animal instanceof $one ? null : $animal;',
                'assertions' => [
                    '$unexpected_pet===' => 'Cat|Dog|null',
                    '$expected_animal===' => 'Cat|Dog|null',
                    '$unexpected_animal===' => 'Cat|Dog|Fish|null',
                    '$not_a_cat===' => 'Dog|Fish|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofClassString' => [
                'code' => '<?php
                    function f(Exception $e): ?InvalidArgumentException {
                        $type = InvalidArgumentException::class;
                        if ($e instanceof $type) {
                            return $e;
                        } else {
                            return null;
                        }
                    }',
            ],
            'instanceofClassStringNotLiteral' => [
                'code' => '<?php
                    final class Z {
                    /**
                     * @psalm-var class-string<stdClass> $class
                     */
                    private string $class = stdClass::class;

                    public function go(object $object): ?stdClass {
                        $a = $this->class;
                        if ($object instanceof $a) {
                            return $object;
                        }
                        return null;
                    }
                }',
            ],
            'instanceofAClassNameOrObjectNotKnownNarrowsToAnObject' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}
                    interface I {}
                    class Baz {}

                    function className(mixed $a, string $b): void {
                        if ($a instanceof $b) {
                            /** @psalm-check-type-exact $a = object */;
                        } else {
                            /** @psalm-check-type-exact $a = mixed */;
                        }
                    }

                    function classNameOfAnObjectOrNot(int|Foo $a, string $b): void {
                        if ($a instanceof $b) {
                            /** @psalm-check-type-exact $a = Foo */;
                        } else {
                            /** @psalm-check-type-exact $a = Foo|int */;
                        }
                    }

                    /** @param class-string $b */
                    function anyClassString(mixed $a, string $b): void {
                        if (!$a instanceof $b) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = object */;
                    }

                    /** @param class-string<Foo>|string $b */
                    function classStringOrString(mixed $a, string $b): void {
                        if ($a instanceof $b) {
                            /** @psalm-check-type-exact $a = object */;
                        }
                    }

                    function classOfAnObject(Foo|Bar|int $a, Foo $b): void {
                        if ($a instanceof $b) {
                            /** @psalm-check-type-exact $a = Foo */;
                        } else {
                            /** @psalm-check-type-exact $a = Bar|Foo|int */;
                        }
                    }

                    function classOfAnObjectOfAnInterface(Baz $a, I $b): void {
                        if ($a instanceof $b) {
                            /** @psalm-check-type-exact $a = Baz&I */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedInstanceofAnObjectOfOneOfSeveralClassesIsNotRedundant' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function f(Foo $a, Foo|Bar $b): int {
                        if (!$a instanceof $b) {
                            return 1;
                        }
                        return 2;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedInstanceofAClassStringOfOneOfSeveralClassesIsNotRedundant' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /** @param class-string<Foo>|class-string<Bar> $b */
                    function f(Foo $a, string $b): int {
                        if (!$a instanceof $b) {
                            return 1;
                        }
                        return 2;
                    }',
            ],
            'instanceofAClassStringOrNullNarrowsToTheClass' => [
                'code' => '<?php
                    final class Foo {}

                    /** @var mixed */
                    $a = $_GET["a"];
                    /** @var class-string<Foo>|null */
                    $b = $_GET["b"];
                    $narrowed = $a instanceof $b ? $a : null;',
                'assertions' => ['$narrowed===' => 'Foo|null'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofAnObjectOrNullNarrowsToItsClass' => [
                'code' => '<?php
                    final class Foo {}

                    /** @var mixed */
                    $a = $_GET["a"];
                    /** @var Foo|null */
                    $b = $_GET["b"];
                    $narrowed = $a instanceof $b ? $a : null;',
                'assertions' => ['$narrowed===' => 'Foo|null'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnTemplatedClassString' => [
                'code' => '<?php
                    /**
                     * @template T
                     *
                     * @param class-string<T> $shouldBe
                     * @return class-string<T>
                     */
                    function identity(string $shouldBe) : string {  return $shouldBe; }

                    identity(DateTimeImmutable::class)::createFromMutable(new DateTime());',
            ],
            'filterIsObject' => [
                'code' => '<?php
                    /**
                     * @param interface-string<DateTimeInterface>|DateTimeInterface $maybe
                     *
                     * @return interface-string<DateTimeInterface>
                     */
                    function Foo($maybe) : string {
                        if (is_object($maybe)) {
                            return get_class($maybe);
                        }

                        return $maybe;
                    }',
            ],
            'filterIsString' => [
                'code' => '<?php
                    /**
                     * @param interface-string<DateTimeInterface>|DateTimeInterface $maybe
                     *
                     * @return interface-string<DateTimeInterface>
                     */
                    function Bar($maybe) : string {
                        if (is_string($maybe)) {
                            return $maybe;
                        }

                        return get_class($maybe);
                    }',
            ],
            'mergeLiteralClassStringsWithGeneric' => [
                'code' => '<?php
                    class Base {}
                    class A extends Base {}
                    class B extends Base {}

                    /**
                     * @param array<A::class|B::class> $literal_classes
                     * @param array<class-string<Base>> $generic_classes
                     * @return array<class-string<Base>>
                     */
                    function foo(array $literal_classes, array $generic_classes) {
                        return array_merge($literal_classes, $generic_classes);
                    }',
            ],
            'mergeGenericClassStringsWithLiteral' => [
                'code' => '<?php
                    class Base {}
                    class A extends Base {}
                    class B extends Base {}

                    /**
                     * @param array<A::class|B::class> $literal_classes
                     * @param array<class-string<Base>> $generic_classes
                     * @return array<class-string<Base>>
                     */
                    function bar(array $literal_classes, array $generic_classes) {
                        return array_merge($generic_classes, $literal_classes);
                    }',
            ],
            'noCrashWithIsSubclassOfNonExistentVariable' => [
                'code' => '<?php
                    class A {}

                    function foo() : void {
                        /**
                         * @psalm-suppress UndefinedVariable
                         * @psalm-suppress MixedArgument
                         */
                        if (!is_subclass_of($s, A::class)) {}
                    }',
            ],
            'allowClassExistsCheckOnClassString' => [
                'code' => '<?php
                    class C
                    {
                        public function __construct() {
                            if (class_exists(\Doesnt\Really::class)) {
                                \Doesnt\Really::something();
                            }
                        }
                    }',
            ],
            'allowClassExistsCheckOnString' => [
                'code' => '<?php
                    class C
                    {
                        public function __construct() {
                            if (class_exists("Doesnt\\Really")) {
                                \Doesnt\Really::something();
                            }
                        }
                    }',
            ],
            'allowComparisonToStaticClassString' => [
                'code' => '<?php
                    class A {
                        const CLASSES = ["foobar" => B::class];

                        function foo(): bool {
                            return self::CLASSES["foobar"] === static::class;
                        }
                    }

                    class B extends A {}',
            ],
            'noCrashWhenClassExists' => [
                'code' => '<?php
                    class A {}

                    if (class_exists(A::class)) {
                        new \RuntimeException();
                    }',
            ],

            'noCrashWhenClassExistsNegated' => [
                'code' => '<?php
                    class A {}

                    if (!class_exists(A::class)) {
                        new \RuntimeException();
                    }',
            ],
            'classStringStaysClassStringWhenClassExistsNegated' => [
                'code' => '<?php
                    /** @return class-string */
                    function getClassName(): string {
                        return stdClass::class;
                    }
                    $className = getClassName();
                    if (class_exists($className)) {
                        throw new \RuntimeException($className);
                    }',
                'assertions' => [
                    '$className===' => 'class-string',
                ],
            ],
            'typedClassStringStaysWhenClassExistsNegated' => [
                'code' => '<?php
                    interface Collection {}

                    /** @return class-string<Collection> */
                    function getClassName(): string {
                        throw new RuntimeException();
                    }
                    $className = getClassName();
                    if (class_exists($className)) {
                        throw new \RuntimeException($className);
                    }',
                'assertions' => [
                    '$className===' => 'class-string<Collection>',
                ],
            ],
            'typedClassStringStaysClassStringForIsAWhenClassExistsNegated' => [
                'code' => '<?php
                    interface Collection {}

                    /** @param class-string $collectionClass */
                    function supports(string $collectionClass, string $type): bool {
                        if (!is_a($type, Collection::class, true)) {
                            return false;
                        }
                        if (class_exists($type)) {
                            return true;
                        }
                        return is_a($collectionClass, $type, true);
                    }',
            ],
            'interfaceStringOfACallableObjectTakesAnInvokableInterface' => [
                'code' => '<?php
                    interface Handler {
                        public function __invoke(): void;
                    }

                    /** @param interface-string<callable-object> $name */
                    function takes(string $name): void {}

                    takes(Handler::class);',
            ],
            'interfaceStringStaysWhenInterfaceExistsNegated' => [
                'code' => '<?php
                    /** @return interface-string */
                    function getName(): string {
                        return Countable::class;
                    }
                    $name = getName();
                    if (interface_exists($name)) {
                        throw new \RuntimeException($name);
                    }',
                'assertions' => [
                    '$name===' => 'interface-string',
                ],
            ],
            'nameOfAnUnknownInterfaceOrEnumThatExistsIsOneOfItsKind' => [
                'code' => '<?php
                    /** @param interface-string $interface */
                    function takesInterface(string $interface): void {}

                    /** @param enum-string $enum */
                    function takesEnum(string $enum): void {}

                    /** @param class-string $class */
                    function f(string $class): bool {
                        if (interface_exists(\Vendor\Proxy::class)) {
                            takesInterface(\Vendor\Proxy::class);

                            return (new ReflectionClass($class))->implementsInterface(\Vendor\Proxy::class);
                        }

                        if (enum_exists(\Vendor\Suit::class)) {
                            takesEnum(\Vendor\Suit::class);
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'literalNameOfAnExistingClassPassesClassExists' => [
                'code' => '<?php
                    namespace Foo;

                    final class Bar {}

                    $name = "Foo\\\\Bar";
                    $result = class_exists($name) ? $name : null;',
                'assertions' => [
                    '$result===' => 'Foo\\Bar::class|null',
                ],
            ],
            'literalNameOfAnExistingInterfaceWithALeadingBackslashPassesInterfaceExists' => [
                'code' => '<?php
                    $name = "\\\\Countable";
                    $result = interface_exists($name) ? $name : null;',
                'assertions' => [
                    '$result===' => 'interface-string<Countable>|null',
                ],
            ],
            'interfaceStringOfAnInterfaceTakesTheNamesOfItsInterfaces' => [
                'code' => '<?php
                    interface Sized extends Countable {}

                    /** @param interface-string<Countable> $name */
                    function takes(string $name): void {}

                    takes(Countable::class);
                    takes(Sized::class);

                    /** @return interface-string<Countable> */
                    function name(): string {
                        return Sized::class;
                    }

                    $name = name();',
                'assertions' => [
                    '$name===' => 'interface-string<Countable>',
                ],
            ],
            'literalNameOfAnEnumPassesClassExists' => [
                'code' => '<?php
                    enum Suit {}

                    $name = "Suit";
                    $result = class_exists($name) ? $name : null;',
                'assertions' => [
                    '$result===' => 'Suit::class|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'literalNamesOfWhichOneIsAnExistingInterfaceKeepItInInterfaceExists' => [
                'code' => '<?php
                    function f(bool $b): void {
                        $name = $b ? "Countable" : "nope";
                        if (interface_exists($name)) {
                            /** @psalm-check-type-exact $name = Countable::class */;
                        }
                    }',
                'assertions' => [],
            ],
            'literalNameOfAnEnumWithALeadingBackslashIsAnEnumStringAfterEnumExists' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                    }

                    $name = "\\\\Suit";
                    $r = enum_exists($name) ? $name : null;',
                'assertions' => [
                    '$r===' => 'enum-string<Suit>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'literalNameWithALeadingBackslashIsAClassStringAfterClassExists' => [
                'code' => '<?php
                    namespace NsA;

                    final class Bar {}

                    interface Baz {}

                    function a(): ?\ReflectionClass {
                        $fqcn = "\\\\NsA\\\\" . "Bar";
                        return class_exists($fqcn) ? new \ReflectionClass($fqcn) : null;
                    }

                    function b(): ?\ReflectionClass {
                        $fqcn = "\\\\NsA\\\\" . "Baz";
                        return interface_exists($fqcn) ? new \ReflectionClass($fqcn) : null;
                    }

                    $name = "\\\\NsA\\\\" . "Bar";
                    if (class_exists($name)) {
                        $found = $name;
                    }',
                'assertions' => [
                    '$found===' => 'class-string<NsA\Bar>',
                ],
            ],
            'enumStringStaysWhenEnumExistsNegated' => [
                'code' => '<?php
                    /** @return enum-string */
                    function getName(): string {
                        throw new RuntimeException();
                    }
                    $name = getName();
                    if (enum_exists($name)) {
                        throw new \RuntimeException($name);
                    }',
                'assertions' => [
                    '$name===' => 'enum-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumStringOfAnInterfaceKeepsItsKindAndAcceptsEnums' => [
                'code' => <<<'PHP'
                    <?php
                    interface HasLabel {}
                    enum Suit implements HasLabel { case Hearts; }

                    /** @return enum-string<HasLabel> */
                    function getName(): string {
                        throw new RuntimeException();
                    }
                    $name = getName();

                    /** @param enum-string<HasLabel> $c */
                    function takes(string $c): void {}

                    takes(Suit::class);
                    PHP,
                'assertions' => [
                    '$name===' => 'enum-string<HasLabel>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitStringStaysWhenTraitExistsNegated' => [
                'code' => '<?php
                    /** @return trait-string */
                    function getName(): string {
                        throw new RuntimeException();
                    }
                    $name = getName();
                    if (trait_exists($name)) {
                        throw new \RuntimeException($name);
                    }',
                'assertions' => [
                    '$name===' => 'trait-string',
                ],
            ],
            'typedClassStringAssertionStillNarrowsWhenNegated' => [
                'code' => '<?php
                    interface Collection {}

                    /** @psalm-assert-if-true class-string<Collection> $x */
                    function isCollectionClass(mixed $x): bool {
                        return true;
                    }

                    /** @return class-string<Collection>|int */
                    function getValue(): string|int {
                        return 0;
                    }
                    $value = getValue();
                    if (isCollectionClass($value)) {
                        throw new \RuntimeException();
                    }',
                'assertions' => [
                    '$value===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringStaysClassStringWhenInterfaceExistsNegated' => [
                'code' => '<?php
                    /** @return class-string */
                    function getClassName(): string {
                        return stdClass::class;
                    }
                    $className = getClassName();
                    if (interface_exists($className)) {
                        throw new \RuntimeException($className);
                    }',
                'assertions' => [
                    '$className===' => 'class-string',
                ],
            ],
            'createNewObjectFromGetClass' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class Example {
                        static function staticMethod(): string {
                            return "";
                        }

                        public function instanceMethod(): string {
                            $className = get_class();

                            return $className::staticMethod();
                        }
                    }

                    /**
                     * @param class-string<Example> $className
                     */
                    function example(string $className, Example $object): string {
                        $objectClassName = get_class($object);

                        takesExampleClassString($className);
                        takesExampleClassString($objectClassName);

                        if (rand(0, 1)) {
                            return (new $className)->instanceMethod();
                        }

                        if (rand(0, 1)) {
                            return (new $objectClassName)->instanceMethod();
                        }

                        if (rand(0, 1)) {
                            return $className::staticMethod();
                        }

                        return $objectClassName::staticMethod();
                    }


                    /** @param class-string<Example> $className */
                    function takesExampleClassString(string $className): void {}',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'noCrashOnPolyfill' => [
                'code' => '<?php
                    if (class_exists(My_Parent::class) && !class_exists(My_Extend::class)) {
                        /**
                         * Extended class
                         */
                        class My_Extend extends My_Parent {
                            /**
                             * Construct
                             *
                             * @return void
                             */
                            public function __construct() {
                                echo "foo";
                            }
                        }
                    }',
            ],
            'selfResolvedOnStaticProperty' => [
                'code' => '<?php
                    namespace Bar;

                    class Foo {
                        /** @var class-string<self> */
                        private static $c;

                        /**
                         * @return class-string<self>
                         */
                        public static function r() : string
                        {
                            return self::$c;
                        }
                    }',
            ],
            'traitClassStringClone' => [
                'code' => '<?php
                    trait Factory
                    {
                        /** @return class-string<static> */
                        public static function getFactoryClass()
                        {
                            return static::class;
                        }
                    }

                    /**
                     * @psalm-consistent-constructor
                     */
                    class A
                    {
                        use Factory;

                        public static function factory(): self
                        {
                            $class = static::getFactoryClass();
                            return new $class;
                        }
                    }

                    /**
                     * @psalm-consistent-constructor
                     */
                    class B
                    {
                        use Factory;

                        public static function factory(): self
                        {
                            $class = static::getFactoryClass();
                            return new $class;
                        }
                    }',
            ],
            'staticClassReturn' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        /** @return static */
                        public static function getInstance() {
                            $class = static::class;
                            return new $class();
                        }
                    }',
            ],
            'classStringOfAMissingClassAndStaticOfAFinalClassMayFitTheReturn' => [
                'code' => '<?php
                    final class Mailer {
                        /** @return class-string<Missing&static> */
                        public function getName(): string {
                            return static::class;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedDocblockClass'],
            ],
            'missingClassAndStaticOfAFinalClassMayFitTheReturn' => [
                'code' => '<?php
                    final class Mailer {
                        /** @return Missing&static */
                        public function self(): object {
                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedDocblockClass'],
            ],
            'getCalledClassIsStaticClass' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        /** @return static */
                        public function getStatic() {
                            $c = get_called_class();
                            return new $c();
                        }
                    }',
            ],
            'accessConstantOnClassStringVariable' => [
                'code' => '<?php
                    class Beep {
                        /** @var string */
                        public static $boop = "boop";
                    }
                    $beep = rand(0, 1) ? new Beep() : Beep::class;
                    echo $beep::$boop;
                ',
            ],
            'ClassConstFetchWithTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @psalm-param T $obj
                     * @return class-string<T>
                     */
                    function a($obj) {
                        $class = $obj::class;

                        return $class;
                    }',
            ],
            'classStringAllowsClasses' => [
                'code' => '<?php
                    /**
                     * @param class-string $s
                     */
                    function takesOpen(string $s): void {}

                    /**
                     * @param class-string<Exception> $s
                     */
                    function takesException(string $s): void {}

                    /**
                     * @param class-string<Exception> $s
                     */
                    function takesThrowable(string $s): void {}

                    takesOpen(InvalidArgumentException::class);
                    takesException(InvalidArgumentException::class);
                    takesThrowable(InvalidArgumentException::class);',
            ],
            'reflectionClassCoercion' => [
                'code' => '<?php
                    /** @return ReflectionClass<object> */
                    function takesString(string $s) {
                        /** @psalm-suppress ArgumentTypeCoercion */
                        return new ReflectionClass($s);
                    }',
            ],
            'checkDifferentSubclass' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /** @param class-string<A> $s */
                    function takesAString(string $a): void {}
                    /** @param class-string<B> $s */
                    function takesBString(string $a): void {}

                    /** @param class-string $s */
                    function foo(string $s): void {
                        if (is_subclass_of($s, A::class)) {
                            takesAString($s);
                        }
                        if (is_subclass_of($s, B::class)) {
                            takesBString($s);
                        }
                    }',
            ],
            'checkDifferentSubclassAfterNotClassExists' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /** @param class-string<A> $s */
                    function takesAString(string $a): void {}
                    /** @param class-string<B> $s */
                    function takesBString(string $a): void {}

                    function foo(string $s): void {
                        if (!class_exists($s, false)) {
                            return;
                        }
                        if (is_subclass_of($s, A::class)) {
                            takesAString($s);
                        }
                        if (is_subclass_of($s, B::class)) {
                            takesBString($s);
                        }
                    }',
            ],
            'compareGetClassToLiteralClass' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    function foo(A $a): void {
                        if (get_class($a) === A::class) {}
                    }',
            ],
            'classStringUnion' => [
                'code' => '<?php
                    class Foo
                    {
                        /** @var class-string<TypeOne>|class-string<TypeTwo> */
                        public ?string $bar = null;
                        /** @var class-string<TypeOne|TypeTwo> */
                        public ?string $baz = null;
                    }

                    class TypeOne {}

                    class TypeTwo {}

                    $foo = new Foo;
                    $foo->bar = TypeOne::class;
                    $foo->bar = TypeOne::class;
                    $foo->baz = TypeTwo::class;
                    $foo->baz = TypeTwo::class;',
            ],
            'classNameFetchIsCaseInsensitive' => [
                'code' => '<?php
                    interface Fieldable {}

                    final class Node implements Fieldable {
                        public const KIND = Fieldable::CLASS;
                        public string $name = Node::Class;

                        public function self(): string {
                            return self::cLASS;
                        }
                    }

                    $a = Node::CLASS;
                    $b = Node::Class;
                    $c = Node::KIND;
                    $d = is_a(Node::CLASS, Fieldable::CLASS, true);',
                'assertions' => [
                    '$a===' => 'Node::class',
                    '$b===' => 'Node::class',
                    '$c===' => 'Fieldable::class',
                    '$d' => 'bool',
                ],
            ],
            'classNameFetchOfAClassGuardedByClassExistsIsCaseInsensitive' => [
                'code' => '<?php
                    if (class_exists(Missing::CLASS)) {
                        $missing = new Missing();
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'classNameFetchAsAnArrayKeyIsCaseInsensitive' => [
                'code' => '<?php
                    final class Node {}

                    $map = [Node::CLASS => 1];
                    $value = $map[Node::CLASS];',
                'assertions' => [
                    '$value===' => '1',
                ],
            ],
            'classNameFetchInAMatchIsCaseInsensitive' => [
                'code' => '<?php
                    final class Node {}

                    function kind(object $o): string {
                        return match ($o::CLASS) {
                            Node::CLASS => "node",
                            default => "other",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringOfUnionTypeParameter' => [
                'code' => '<?php

                    class A {}
                    class B {}

                    /**
                     * @template T as A|B
                     *
                     * @param class-string<T> $class
                     * @return class-string<T>
                     */
                    function test(string $class): string {
                        return $class;
                    }

                    $r = test(A::class);',
                'assertions' => [
                    '$r' => 'class-string<A>',
                ],
            ],
            'templateOfAUnionBoundWithAMemberThatIsNotAClassTakesTheClassesOfTheBound' => [
                'code' => '<?php
                    interface A {}
                    interface B {}

                    /**
                     * @template T of A|B|null
                     * @param class-string<T>|string $id
                     * @return list<T>
                     */
                    function nullable(string $id): array {
                        return [];
                    }

                    /**
                     * @template T of A|B|int
                     * @param class-string<T>|string $id
                     * @return list<T>
                     */
                    function withInt(string $id): array {
                        return [];
                    }

                    /**
                     * @template T of A
                     * @param class-string<T>|string $id
                     * @return list<T>
                     */
                    function single(string $id): array {
                        return [];
                    }

                    $nullable = nullable("foo");
                    $with_int = withInt("foo");
                    $single = single("foo");',
                'assertions' => [
                    '$nullable===' => 'list<A|B>',
                    '$with_int===' => 'list<A|B>',
                    '$single===' => 'list<A>',
                ],
            ],
            'templateOfAUnionBoundWithAnIntersectionTakesTheClassesOfTheBound' => [
                'code' => '<?php
                    interface L {}
                    class C {}
                    final class D {}

                    /**
                     * @template T of (C&L)|D
                     * @param class-string<T>|string $id
                     * @return list<T>
                     */
                    function f(string $id): array {
                        return [];
                    }

                    $found = f("foo");',
                'assertions' => [
                    '$found===' => 'list<C&L|D>',
                ],
            ],
            'templateOfAUnionBoundNotBoundByAClassStringTakesTheWholeBound' => [
                'code' => '<?php
                    interface A {}
                    interface B {}
                    final class AA implements A {}
                    final class BB implements B {}

                    /** @template T of A|B */
                    final class Box {
                        /** @param class-string<T>|null $class */
                        public function __construct(?string $class) {}

                        /**
                         * @template U of A|B
                         * @param class-string<U>|string $id
                         * @return list<U>
                         */
                        public function all(string $id): array {
                            return [];
                        }

                        /**
                         * @template U of A|B
                         * @param class-string<U>|string $id
                         * @return list<U>
                         */
                        public static function allStatic(string $id): array {
                            return [];
                        }
                    }

                    /**
                     * @template T of A|B
                     * @param class-string<T>|string $id
                     * @return list<T>
                     */
                    function all(string $id): array {
                        return [];
                    }

                    $from_a_string = all("foo");
                    $box = new Box(null);
                    $from_a_method = $box->all("foo");
                    $from_a_static_method = Box::allStatic("foo");
                    $from_a_class = all(AA::class);
                    $from_both_classes = all(rand(0, 1) ? AA::class : BB::class);',
                'assertions' => [
                    '$from_both_classes===' => 'list<AA|BB>',
                    '$from_a_string===' => 'list<A|B>',
                    '$box' => 'Box<A|B>',
                    '$from_a_method===' => 'list<A|B>',
                    '$from_a_static_method===' => 'list<A|B>',
                    '$from_a_class===' => 'list<AA>',
                ],
            ],
            'classStringOfUnionTypeParameterAcceptsEveryClassOfTheBound' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /**
                     * @template T as A|B
                     * @param class-string<T> $class
                     * @return class-string<T>
                     */
                    function test(string $class): string {
                        return $class;
                    }

                    /** @template T as A|B */
                    final class Box {
                        /** @param class-string<T> $class */
                        public function __construct(public string $class) {}
                    }

                    $r = test(B::class);
                    $box = new Box(B::class);',
                'assertions' => [
                    '$r===' => 'class-string<B>',
                    '$box' => 'Box<B>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringOfAUnionBoundWithAGenericClassAcceptsEveryClassOfTheBound' => [
                'code' => '<?php
                    /** @template TV of object */
                    final class Coll {}

                    final class B {}

                    /**
                     * @template T as Coll|B
                     * @param class-string<T> $class
                     * @return class-string<T>
                     */
                    function test(string $class): string {
                        return $class;
                    }

                    $r = test(B::class);',
                'assertions' => [
                    '$r===' => 'class-string<B>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringOfAUnionBoundWithAMemberThatIsNotAClassAcceptsEveryClassOfTheBound' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /**
                     * @template T as A|B|null
                     * @param class-string<T> $class
                     * @return class-string<T>
                     */
                    function test(string $class): string {
                        return $class;
                    }

                    $r = test(B::class);',
                'assertions' => [
                    '$r===' => 'class-string<B>',
                ],
            ],
            'classStringOfAClassTemplateWithAUnionBound' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @template T of object */
                    final class Box {
                        /** @var class-string<T> */
                        private string $c;

                        /** @param class-string<T> $c */
                        public function __construct(string $c) {
                            $this->c = $c;
                        }

                        /** @return class-string<T> */
                        public function get(): string {
                            return $this->c;
                        }
                    }

                    /** @var Box<A|B> $box */
                    $box = new Box(A::class);
                    $c = $box->get();',
                'assertions' => [
                    '$c===' => 'class-string<A>|class-string<B>',
                ],
            ],
            'classStringOfUnionTypeArrayOrObject' => [
                'code' => '<?php

                    class A {}

                    /**
                     * @template T as array|object
                     *
                     * @param class-string<T> $class
                     * @return class-string<T>
                     */
                    function test(string $class): string {
                        return $class;
                    }

                    $r = test(A::class);',
                'assertions' => [
                    '$r' => 'class-string<A>',
                ],
            ],
            'classStringOfUnionTypeNullOrObject' => [
                'code' => '<?php

                    class A {}

                    /**
                     * @template T as null|object
                     *
                     * @param class-string<T> $class
                     * @return class-string<T>
                     */
                    function test(string $class): string {
                        return $class;
                    }

                    $r = test(A::class);',
                'assertions' => [
                    '$r' => 'class-string<A>',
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
            'constructorArgumentOfATemplatedClassString' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class C {
                        public function __construct(string $val) {}
                    }

                    /**
                     * @template T of C
                     * @param class-string<T> $c
                     * @return T
                     */
                    function create(string $c): C {
                        return new $c(5);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'argumentOfATemplatedClassStringOfAClassWithoutAConstructor' => [
                'code' => '<?php
                    final class C {}

                    /**
                     * @template T of C
                     * @param class-string<T> $c
                     * @return T
                     */
                    function create(string $c): C {
                        return new $c(5);
                    }',
                'error_message' => 'TooManyArguments',
            ],
            'missingConstructorArgumentOfATemplatedClassString' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class C {
                        public function __construct(string $val) {}
                    }

                    /**
                     * @template T of C
                     * @param class-string<T> $c
                     * @return T
                     */
                    function create(string $c): C {
                        return new $c();
                    }',
                'error_message' => 'TooFewArguments',
            ],
            'classStringOfUnionTypeParameterRejectsAClassOutsideTheBound' => [
                'code' => '<?php
                    final class A {}
                    final class B {}
                    final class C {}

                    /**
                     * @template T as A|B
                     * @param class-string<T> $class
                     * @return class-string<T>
                     */
                    function test(string $class): string {
                        return $class;
                    }

                    test(C::class);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:26 - Argument 1 of test expects class-string<A>|class-string<B>, but C::class provided',
            ],
            'argumentsOfNewWithEmptyString' => [
                'code' => '<?php
                    $class = "";
                    new $class(undefinedFunction());',
                'error_message' => 'UndefinedFunction',
                'error_levels' => ['InvalidStringClass'],
            ],
            'argumentsOfNewWithBackslashString' => [
                'code' => '<?php
                    $class = "\\\\";
                    new $class(undefinedFunction());',
                'error_message' => 'UndefinedFunction',
                'error_levels' => ['InvalidStringClass'],
            ],
            'argumentsOfNewWithZeroString' => [
                'code' => '<?php
                    $class = "0";
                    new $class(undefinedFunction());',
                'error_message' => 'UndefinedFunction',
                'error_levels' => ['InvalidStringClass', 'UndefinedClass'],
            ],
            'newWithZeroString' => [
                'code' => '<?php
                    $class = "0";
                    new $class();',
                'error_message' => 'UndefinedClass',
                'error_levels' => ['InvalidStringClass'],
            ],
            'numericStringIsNeverAClassString' => [
                'code' => '<?php
                    /** @param class-string $x */
                    function takesClassString($x): void {}

                    /** @param numeric-string $v */
                    function f($v): void {
                        takesClassString($v);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:42 - Argument 1 of takesClassString expects class-string, but numeric-string provided',
            ],
            'traitStringIsNeverANumericString' => [
                'code' => '<?php
                    /** @param numeric-string $x */
                    function takesNumericString($x): void {}

                    /** @param trait-string $v */
                    function f($v): void {
                        takesNumericString($v);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:44 - Argument 1 of takesNumericString expects numeric-string, but trait-string provided',
            ],
            'templateClassStringIsNeverAClassThatDoesNotExist' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param class-string<T> $name
                     */
                    function isNope(string $name): bool {
                        return $name === "Nope";
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'isADoesNotGiveAClassStringOfAUnionTheMethodsOfAnother' => [
                'code' => '<?php
                    interface HasName {}
                    class A {
                        public static function a(): void {}
                    }
                    class B {}

                    /** @param class-string<A>|class-string<B> $class */
                    function f(string $class): void {
                        if (is_a($class, HasName::class, true)) {
                            $class::a();
                        }
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:11:29 - Method B::a does not exist',
            ],
            'boundedTemplateClassStringIsNeverAnUnrelatedClass' => [
                'code' => '<?php
                    abstract class Base {}
                    final class Other {}

                    /**
                     * @template T of Base
                     * @param class-string<T> $name
                     */
                    function isOther(string $name): bool {
                        return $name === "Other";
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'getParentClassWithoutArgumentInATraitIsExactlyTheParentOfTheUsingClass' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    trait T {
                        public function f(): void {
                            $parent = get_parent_class();
                            if ($parent !== B::class) {
                                echo "never";
                            }
                        }
                    }

                    class C extends B {
                        use T;
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => ['DeprecatedFunction'],
            ],
            'classExistsOnTheLeftOfAnOrDoesNotAllowTheClassOnTheRight' => [
                'code' => '<?php
                    function check(): bool {
                        return class_exists(Missing::class) || Missing::foo();
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'negatedClassExistsOnTheLeftOfAnAndDoesNotAllowTheClassOnTheRight' => [
                'code' => '<?php
                    function check(): bool {
                        return !class_exists(Missing::class) && Missing::foo();
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'negatedClassExistsOfAFullyQualifiedStringDoesNotAllowTheClassOnTheRightOfAnAnd' => [
                'code' => '<?php
                    function check(): bool {
                        return !class_exists("\\\\Missing") && Missing::foo();
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'classExistsOfAFullyQualifiedStringDoesNotAllowTheClassOnTheRightOfAnOr' => [
                'code' => '<?php
                    function check(): bool {
                        return class_exists("\\\\Missing") || Missing::foo();
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'classExistsInAnOrOnTheLeftOfAnAndDoesNotAllowTheClassOnTheRight' => [
                'code' => '<?php
                    function check(): bool {
                        return (class_exists(Missing::class) || class_exists(Other::class)) && Missing::foo();
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'classExistsDoesNotGuardThePropertyAnotherClassDeclares' => [
                'code' => '<?php
                    class A { public int $p = 1; }
                    function f(object $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing && $o instanceof A) {
                            $o->p = "a";
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'classExistsDoesNotGuardThePropertyOfTheOtherTypeOfAUnion' => [
                'code' => '<?php
                    /** @param Countable|int $o */
                    function f($o): void {
                        if (class_exists(Missing::class) && ($o instanceof Missing || is_int($o))) {
                            if ($o->p) { echo 1; }
                        }
                    }',
                'error_message' => 'PossiblyInvalidPropertyFetch',
            ],
            'classExistsDoesNotGuardAPseudoPropertyOfAClassThatAllowsDynamicProperties' => [
                'code' => '<?php
                    /** @property int $p */
                    #[AllowDynamicProperties]
                    class A {}
                    function f(A $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            $o->p = "a";
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'classExistsDoesNotGuardAPseudoPropertyOfAClassWithAMagicSetter' => [
                'code' => '<?php
                    /** @property int $p */
                    class A {
                        /** @param mixed $v */
                        public function __set(string $n, $v): void { echo $n; }
                    }
                    function f(A $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            $o->p = "a";
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'classExistsDoesNotGuardAPseudoPropertyOfAClassThatComesAfter' => [
                'code' => '<?php
                    /** @property int $p */
                    class A {
                        /** @param mixed $v */
                        public function __set(string $n, $v): void { echo $n; }
                    }
                    function f(object $o): void {
                        if (class_exists(Missing::class) && $o instanceof Missing && $o instanceof A) {
                            $o->p = "a";
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'classExistsOfAnotherClassDoesNotGuardTheReadOfAProperty' => [
                'code' => '<?php
                    function f(object $o): void {
                        if (class_exists(Other::class) && $o instanceof Missing) {
                            if ($o->p) { echo 1; }
                        }
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'classExistsDoesNotGuardThePropertyOfAClassThatLacksIt' => [
                'code' => '<?php
                    final class A {}
                    function f(object $o): void {
                        if (class_exists(Missing::class) && $o instanceof A) {
                            if ($o->p) { echo 1; }
                        }
                    }',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'classExistsDoesNotGuardThePropertyOfAnInterfaceAlone' => [
                'code' => '<?php
                    function f(Countable $o): void {
                        if (class_exists(Missing::class)) {
                            if ($o->p) { echo 1; }
                        }
                    }',
                'error_message' => 'NoInterfaceProperties',
            ],
            'classExistsChecksOfOtherClassesDoNotAllowAnUncheckedOne' => [
                'code' => '<?php
                    function test(): void {
                        if (class_exists(\\Doesnt\\Really::class) && class_exists(\\Doesnt\\Either::class)) {
                            new \\Doesnt\\Unchecked();
                        }
                    }',
                'error_message' => 'Class, interface or enum named Doesnt\\Unchecked does not exist',
            ],
            'classExistsInStandaloneAndDoesNotLeakAfterTheExpression' => [
                'code' => '<?php
                    function test(): void {
                        $result = class_exists(\\Doesnt\\Really::class) && \\Doesnt\\Really::bar();
                        new \\Doesnt\\Really();
                    }',
                'error_message' => 'Class, interface or enum named Doesnt\\Really does not exist',
            ],
            'staticInAStaticCallNamingASubclassRejectsTheParentClassString' => [
                'code' => '<?php
                    class Foo {
                        /** @param class-string<static> $class */
                        public static function classString(string $class): void {}
                    }

                    class Bar extends Foo {}

                    Bar::classString(Foo::class);',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:38 - Argument 1 of Bar::classString expects class-string<Bar>, but parent type Foo::class provided',
            ],
            'staticInAForwardingStaticCallStaysLateBound' => [
                'code' => '<?php
                    class Foo {
                        /** @param class-string<static> $class */
                        public static function classString(string $class): void {}

                        public static function forward(): void {
                            static::classString(Foo::class);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:49 - Argument 1 of Foo::classString expects class-string<Foo&static>, but parent type Foo::class provided',
            ],
            'staticInASelfStaticCallStaysLateBound' => [
                'code' => '<?php
                    class Foo {
                        /** @param class-string<static> $class */
                        public static function classString(string $class): void {}

                        public static function forward(): void {
                            self::classString(Foo::class);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:47 - Argument 1 of Foo::classString expects class-string<Foo&static>, but parent type Foo::class provided',
            ],
            'staticInAParentStaticCallStaysLateBound' => [
                'code' => '<?php
                    class Foo {
                        /** @param class-string<static> $class */
                        public static function classString(string $class): void {}
                    }

                    class Bar extends Foo {
                        public static function forward(): void {
                            parent::classString(Foo::class);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:49 - Argument 1 of Foo::classString expects class-string<Foo&static>, but parent type Foo::class provided',
            ],
            'staticInANonStaticMethodCalledByClassNameStaysLateBound' => [
                'code' => '<?php
                    class Foo {
                        /** @param static $object */
                        public function object($object): void {}

                        public function forward(): void {
                            Foo::object(new Foo);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:41 - Argument 1 of Foo::object expects Foo&static, but parent type Foo provided',
            ],
            'staticInAnInstanceCallStaysLateBound' => [
                'code' => '<?php
                    class Foo {
                        /** @param static $object */
                        public function object($object): void {}
                    }

                    (new Foo)->object(new Foo);',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:39 - Argument 1 of Foo::object expects Foo&static, but parent type Foo provided',
            ],
            'missingClassAndStaticOfAFinalClassIsCheckedAgainstTheReturnForTheKnownPart' => [
                'code' => '<?php
                    final class Other {}

                    final class Mailer {
                        /** @return Missing&static */
                        public function other(): object {
                            return new Other();
                        }
                    }',
                'error_message' => "InvalidReturnStatement - src" . DIRECTORY_SEPARATOR . "somefile.php:7:36",
                'error_levels' => ['UndefinedDocblockClass'],
            ],
            'literalNameOfATraitNeverPassesClassExists' => [
                'code' => '<?php
                    trait T {}

                    $name = "T";
                    if (class_exists($name)) {}',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'literalNameOfAnInterfaceNeverPassesClassExists' => [
                'code' => '<?php
                    $name = "Countable";
                    if (class_exists($name)) {}',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'literalNameOfAClassNeverPassesInterfaceExists' => [
                'code' => '<?php
                    final class C {}

                    $name = "C";
                    if (interface_exists($name)) {}',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'negatedInstanceofAnObjectOfNoneOfSeveralClassesIsRedundant' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}
                    final class Baz {}

                    function f(Foo $a, Bar|Baz $b): int {
                        if (!$a instanceof $b) {
                            return 1;
                        }
                        return 2;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:30 - Foo cannot be identical to Bar|Baz',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'negatedInstanceofWithAnImpossibleClassStringOrNull' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /** @param class-string<Bar>|null $b */
                    function f(Foo $a, ?string $b): bool {
                        return !$a instanceof $b;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33 - Foo cannot be identical to Bar',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'traitNameIsNotAnInterfaceString' => [
                'code' => '<?php
                    trait Payable {}

                    /** @param interface-string $name */
                    function takes(string $name): void {}

                    takes(Payable::class);',
                'error_message' => 'Argument 1 of takes expects interface-string, but Payable::class provided',
            ],
            'traitNameIsNotAnEnumString' => [
                'code' => '<?php
                    trait Suit {}

                    /** @param enum-string $name */
                    function takes(string $name): void {}

                    takes(Suit::class);',
                'error_message' => 'Argument 1 of takes expects enum-string, but Suit::class provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nameOfAnUnguardedUnknownInterfaceIsReported' => [
                'code' => '<?php
                    /** @param interface-string $name */
                    function takes(string $name): void {}

                    takes(\Vendor\Proxy::class);',
                'error_message' => 'UndefinedClass',
            ],
            'classLiteralForInterfaceString' => [
                'code' => <<<'PHP'
                    <?php
                    final class Invoice {}
                    interface Payable {}
                    enum Status {}

                    /** @param interface-string $name */
                    function takes(string $name): void {}

                    takes(Invoice::class);
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classLiteralForInterfaceStringOfItsInterface' => [
                'code' => <<<'PHP'
                    <?php
                    interface Payable {}
                    final class Invoice implements Payable {}

                    /** @param interface-string<Payable> $name */
                    function takes(string $name): void {}

                    takes(Invoice::class);
                    PHP,
                'error_message' => 'Argument 1 of takes expects interface-string<Payable>, but Invoice::class provided',
            ],
            'classLiteralForInterfaceStringIntersectedWithAClassStringOfATemplate' => [
                'code' => <<<'PHP'
                    <?php
                    interface Payable {}
                    final class Invoice implements Payable {}

                    /**
                     * @template T of Payable
                     * @param interface-string&class-string<T> $name
                     */
                    function takes(string $name): void {}

                    takes(Invoice::class);
                    PHP,
                'error_message' => 'Argument 1 of takes expects interface-string<Payable>, but Invoice::class provided',
            ],
            'interfaceStringOfATemplateIntersectedWithAnEnumString' => [
                'code' => <<<'PHP'
                    <?php
                    interface Payable {}

                    /**
                     * @template T of Payable
                     * @param interface-string<T>&enum-string<T> $name
                     */
                    function takes(string $name): void {}
                    PHP,
                'error_message' => 'No value has all the types of the intersection',
            ],
            'enumLiteralForInterfaceString' => [
                'code' => <<<'PHP'
                    <?php
                    final class Invoice {}
                    interface Payable {}
                    enum Status {}

                    /** @param interface-string $name */
                    function takes(string $name): void {}

                    takes(Status::class);
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classLiteralForEnumString' => [
                'code' => <<<'PHP'
                    <?php
                    final class Invoice {}
                    interface Payable {}
                    enum Status {}

                    /** @param enum-string $name */
                    function takes(string $name): void {}

                    takes(Invoice::class);
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'interfaceLiteralForEnumString' => [
                'code' => <<<'PHP'
                    <?php
                    final class Invoice {}
                    interface Payable {}
                    enum Status {}

                    /** @param enum-string $name */
                    function takes(string $name): void {}

                    takes(Payable::class);
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classLiteralForInterfaceStringOfACallableObject' => [
                'code' => <<<'PHP'
                    <?php
                    final class Handler {
                        public function __invoke(): void {}
                    }

                    /** @param interface-string<callable-object> $name */
                    function takes(string $name): void {}

                    takes(Handler::class);
                    PHP,
                'error_message' => 'Argument 1 of takes expects interface-string, but Handler::class provided',
            ],
            'classLiteralForInterfaceStringOfACallableObjectWithAClassConstant' => [
                'code' => <<<'PHP'
                    <?php
                    final class Handler {
                        public function __invoke(): int {
                            return 1;
                        }
                    }

                    final class Registry {
                        const LIMIT = 1;

                        /** @param interface-string<callable-object():self::LIMIT> $name */
                        public static function take(string $name): void {}
                    }

                    Registry::take(Handler::class);
                    PHP,
                'error_message' => 'Argument 1 of Registry::take expects interface-string, but Handler::class provided',
            ],
            'classLiteralForEnumStringOfAnInterface' => [
                'code' => <<<'PHP'
                    <?php
                    interface HasLabel {}
                    final class Plain implements HasLabel {}

                    /** @param enum-string<HasLabel> $c */
                    function takes(string $c): void {}

                    takes(Plain::class);
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumStringOfAnInterfaceKeepsItsKindInANullableUnion' => [
                'code' => <<<'PHP'
                    <?php
                    interface I {}
                    final class Plain implements I {}

                    /** @param enum-string<I>|null $c */
                    function takes(?string $c): void {}

                    takes(Plain::class);
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayOfStringClasses' => [
                'code' => '<?php
                    /**
                     * @param array<class-string> $arr
                     */
                    function takesClassConstants(array $arr) : void {}

                    class A {}
                    class B {}

                    takesClassConstants(["A", "B"]);',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arrayOfNonExistentStringClasses' => [
                'code' => '<?php
                    /**
                     * @param array<class-string> $arr
                     */
                    function takesClassConstants(array $arr) : void {}
                    /** @psalm-suppress ArgumentTypeCoercion */
                    takesClassConstants(["A", "B"]);',
                'error_message' => 'UndefinedClass',
            ],
            'singleClassConstantWithInvalidDocblock' => [
                'code' => '<?php
                    /**
                     * @param clas-string $s
                     */
                    function takesClassConstants(string $s) : void {}',
                'error_message' => 'InvalidDocblock',
            ],
            'returnClassConstantDisallowCoercion' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @return class-string
                     */
                    function takesClassConstants() : string {
                        return "A";
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'returnClassConstantArrayDisallowCoercion' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @return array<class-string>
                     */
                    function takesClassConstants() : array {
                        return ["A", "B"];
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'returnClassConstantArrayAllowCoercionWithUndefinedClass' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @return array<class-string>
                     */
                    function takesClassConstants() : array {
                        return ["A", "B"];
                    }',
                'error_message' => 'UndefinedClass',
                'error_levels' => ['LessSpecificReturnStatement', 'MoreSpecificReturnType'],
            ],
            'badClassStringConstructor' => [
                'code' => '<?php
                    class Foo
                    {
                        public function __construct(int $_)
                        {
                        }
                    }

                    /**
                     * @return Foo
                     */
                    function makeFoo()
                    {
                        $fooClass = Foo::class;
                        return new $fooClass;
                    }',
                'error_message' => 'TooFewArguments',
            ],
            'unknownConstructorCall' => [
                'code' => '<?php
                    /** @param class-string $s */
                    function bar(string $s) : void {
                        new $s();
                    }',
                'error_message' => 'MixedMethodCall',
            ],
            'doesNotTakeChildOfClass' => [
                'code' => '<?php
                    class A {}
                    class AChild extends A {}

                    /**
                     * @param A::class $s
                     */
                    function foo(string $s) : void {}

                    foo(AChild::class);',
                'error_message' => 'InvalidArgument',
            ],
            'createClassOfWrongTypeFromString' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /**
                     * @return class-string<A> $s
                     */
                    function foo(string $s) : string {
                        if (!class_exists($s)) {
                            throw new \UnexpectedValueException("bad");
                        }

                        if (!is_a($s, B::class, true)) {
                            throw new \UnexpectedValueException("bad");
                        }

                        return $s;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'keyOfAnUnknownKindInstantiated' => [
                'code' => '<?php
                    /** @param array<list<int>> $classes */
                    function f(array $classes): void {
                        foreach ($classes as $class => $_) {
                            new $class();
                        }
                    }',
                'error_message' => 'InvalidStringClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
            ],
            'staticCallOnAKeyOfAnUnknownKind' => [
                'code' => '<?php
                    /** @param array<list<int>> $classes */
                    function f(array $classes): void {
                        foreach ($classes as $class => $_) {
                            $class::run();
                        }
                    }',
                'error_message' => 'InvalidStringClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
            ],
            'staticPropertyOfAKeyOfAnUnknownKind' => [
                'code' => '<?php
                    /** @param array<list<int>> $classes */
                    function f(array $classes): void {
                        foreach ($classes as $class => $_) {
                            $class::$property;
                        }
                    }',
                'error_message' => 'InvalidStringClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
            ],
            'constantOfAKeyOfAnUnknownKind' => [
                'code' => '<?php
                    /** @param array<list<int>> $classes */
                    function f(array $classes): void {
                        foreach ($classes as $class => $_) {
                            print_r($class::NAME);
                        }
                    }',
                'error_message' => 'InvalidStringClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:37',
            ],
            'emptyScalarInstantiatedNamesNoClass' => [
                'code' => '<?php
                    /** @param scalar $scalar */
                    function f($scalar): void {
                        if (!$scalar) {
                            new $scalar();
                        }
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'genericTypeWithoutAnyValidType' => [
                'code' => '<?php
                    /**
                     * @param class-string<T> $s
                     * @template T as string|bool
                     */
                    function foo(string $s) : string {
                        return $s;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:31 - Invalid templated classname \'string\' in docblock for foo',
            ],
            'negatedIsAOnMatchingClassStringContradictsDocblock' => [
                'code' => '<?php
                    class A {}

                    /** @param class-string<A> $s */
                    function foo(string $s): void {
                        if (!is_a($s, A::class, true)) {
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
        ];
    }
}
