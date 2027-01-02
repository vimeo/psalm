<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;
use function defined;
use function getcwd;
use function str_repeat;

use const DIRECTORY_SEPARATOR;

final class ConstantTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testConstantDefinedInSeveralBranchesIsTheUnionInAnotherFile(): void
    {
        // the constants of other files are known without including them
        $this->project_analyzer->getCodebase()->all_constants_global = true;

        $file1 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file1.php';
        $file2 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file2.php';

        $this->addFile(
            $file1,
            '<?php
                if (rand(0, 1)) {
                    define("BRANCHED", "x");
                } else {
                    define("BRANCHED", "y");
                }
            ',
        );

        $this->addFile(
            $file2,
            '<?php
                /** @psalm-check-type-exact $value = \'x\'|\'y\' */
                $value = BRANCHED;
            ',
        );

        $this->analyzeFile($file2, new Context());
    }

    public function testClassConstantOfAConstantDefinedInItsFileIsKnownInAnotherFile(): void
    {
        $file1 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file1.php';
        $file2 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file2.php';

        $this->addFile(
            $file1,
            '<?php
                define("ROOT", "/var/app");

                final class Settings {
                    const FOLDERS_PATH = ["templates" => ROOT . "/templates"];
                }
            ',
        );

        $this->addFile(
            $file2,
            '<?php
                /** @psalm-check-type-exact $value = \'/var/app/templates\' */
                $value = Settings::FOLDERS_PATH["templates"];
            ',
        );

        $this->analyzeFile($file2, new Context());
    }

    public function testClassConstantOfAConstantTwoFilesDefineIsEitherValue(): void
    {
        $dir = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR;

        $this->addFile($dir . 'file1.php', '<?php define("ENTRY", "web");');
        $this->addFile($dir . 'file2.php', '<?php define("ENTRY", "cli");');
        $this->addFile(
            $dir . 'file3.php',
            '<?php
                final class Settings {
                    const MODE = [ENTRY][0];
                }
            ',
        );
        $this->addFile(
            $dir . 'file4.php',
            '<?php
                /** @psalm-check-type-exact $value = \'cli\'|\'web\' */
                $value = Settings::MODE;
            ',
        );

        $this->analyzeFile($dir . 'file4.php', new Context());
    }

    public function testClassConstantOfAConstantDefinedInSeveralBranchesIsNotItsFirstValue(): void
    {
        $this->project_analyzer->getCodebase()->all_constants_global = true;

        $file1 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file1.php';
        $file2 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file2.php';

        $this->addFile(
            $file1,
            '<?php
                if (rand(0, 1)) {
                    define("BRANCHED", "x");
                } else {
                    define("BRANCHED", "y");
                }

                final class Holder {
                    const P = [BRANCHED][0];
                }
            ',
        );

        $this->addFile(
            $file2,
            '<?php
                /** @psalm-check-type-exact $value = \'x\'|\'y\' */
                $value = Holder::P;
            ',
        );

        $this->analyzeFile($file2, new Context());
    }

    public function testBuildDependentConstantsAreNotLiteral(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $types = [
            'DEFAULT_INCLUDE_PATH' => 'non-empty-string',
            'GD_VERSION' => 'non-empty-string',
            'GMP_VERSION' => 'non-empty-string',
            'ICONV_IMPL' => 'non-empty-string',
            'ICONV_VERSION' => 'non-empty-string',
            'LIBEXSLT_DOTTED_VERSION' => 'non-empty-string',
            'LIBXML_DOTTED_VERSION' => 'non-empty-string',
            'LIBXML_LOADED_VERSION' => 'non-empty-string',
            'LIBXSLT_DOTTED_VERSION' => 'non-empty-string',
            'MB_ONIGURUMA_VERSION' => 'non-empty-string',
            'ODBC_TYPE' => 'non-empty-string',
            'PASSWORD_ARGON2_PROVIDER' => 'non-empty-string',
            'PCRE_VERSION' => 'non-empty-string',
            'PHP_SAPI' => 'non-empty-string',
            'PHP_SHLIB_SUFFIX' => 'non-empty-string',
            'READLINE_LIB' => 'non-empty-string',
            'SODIUM_LIBRARY_VERSION' => 'non-empty-string',
            'XML_SAX_IMPL' => 'non-empty-string',
            'ZLIB_VERSION' => 'non-empty-string',
            'GD_EXTRA_VERSION' => 'string',
            'PHP_SBINDIR' => 'string',
            'PHP_OS_FAMILY' => "'BSD'|'Darwin'|'Linux'|'Solaris'|'Unknown'|'Windows'",
            'GD_BUNDLED' => 'int<0, 1>',
            'PCRE_JIT_SUPPORT' => 'bool',
            'ZEND_DEBUG_BUILD' => 'bool',
            'ZEND_THREAD_SAFE' => 'bool',
            'GD_MAJOR_VERSION' => 'int<0, max>',
            'PCRE_VERSION_MAJOR' => 'int<0, max>',
            'PHP_WINDOWS_VERSION_BUILD' => 'int<0, max>',
            'SODIUM_LIBRARY_MAJOR_VERSION' => 'int<0, max>',
            'LIBXML_VERSION' => 'int<1, max>',
            'LIBXSLT_VERSION' => 'int<1, max>',
            'PHP_FD_SETSIZE' => 'int<1, max>',
            'ZLIB_VERNUM' => 'int<1, max>',
        ];

        foreach ($types as $const_name => $type) {
            // some depend on the extensions, the version or the OS of the PHP running the tests
            if (defined($const_name)) {
                $this->assertSame(
                    $type,
                    ConstFetchAnalyzer::getGlobalConstType($codebase, $const_name)?->getId(),
                    $const_name,
                );
            }
        }
    }

    public function testPasswordConstantsAreIntsBeforePhp74(): void
    {
        $this->project_analyzer->setPhpVersion('7.3', 'tests');
        $codebase = $this->project_analyzer->getCodebase();
        $types = [
            'PASSWORD_DEFAULT' => '1',
            'PASSWORD_BCRYPT' => '1',
            'PASSWORD_ARGON2I' => '2',
            'PASSWORD_ARGON2ID' => '3',
        ];

        foreach ($types as $const_name => $type) {
            // Argon2 is optional when building PHP
            if (defined($const_name)) {
                $this->assertSame(
                    $type,
                    ConstFetchAnalyzer::getGlobalConstType($codebase, $const_name)?->getId(),
                    $const_name,
                );
            }
        }
    }

    public function testDefineWithAnEmptyNameInATry(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                function f(): void {
                    try {
                        define("", 1);
                    } catch (Exception $e) {}
                }',
        );

        $this->withErrorsThrown(fn() => $this->analyzeFile('somefile.php', new Context()));
    }

    public function testTheNamespaceConstantsOfAnEarlierAnalysisAreForgotten(): void
    {
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Foo;

                const E_ERROR = 4;
            ',
        );
        $this->analyzeFile($file_path, new Context());

        // a new analysis, as for the next test, of code without that constant
        $this->setUp();

        $this->addFile(
            $file_path,
            '<?php
                namespace Foo;

                /** @psalm-check-type-exact $value = 1 */
                $value = E_ERROR;
            ',
        );
        $this->analyzeFile($file_path, new Context());
    }

    public function testGlobalConstantOfEnumCasesFromAnotherFile(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        // the constants of other files are known without including them
        $this->project_analyzer->getCodebase()->all_constants_global = true;

        $file1 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file1.php';
        $file2 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file2.php';

        $this->addFile(
            $file1,
            '<?php
                namespace Foo;

                enum Action {
                    case Skip;
                    case Fail;
                }

                const SKIP = Action::Skip;
                const MAPPING = ["a" => Action::Skip, "b" => ["x" => 1]];
                const NESTED = ["m" => MAPPING, "f" => Action::Fail];
            ',
        );

        $this->addFile(
            $file2,
            '<?php
                namespace Baz;

                use const Foo\\MAPPING;
                use const Foo\\NESTED;
                use const Foo\\SKIP;

                /** @psalm-check-type-exact $skip = \\Foo\\Action::Skip */
                $skip = SKIP;
                /** @psalm-check-type-exact $mapping = array{a: \\Foo\\Action::Skip, b: array{x: 1}} */
                $mapping = MAPPING;
                /** @psalm-check-type-exact $nested = array{m: array{a: \\Foo\\Action::Skip, b: array{x: 1}}, f: \\Foo\\Action::Fail} */
                $nested = NESTED;
            ',
        );

        $this->analyzeFile($file2, new Context());
    }

    public function testGlobalConstantOfClassConstFetchFromAnotherFile(): void
    {
        $this->project_analyzer->getCodebase()->all_constants_global = true;

        $file1 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file1.php';
        $file2 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file2.php';

        $this->addFile(
            $file1,
            '<?php
                namespace ClassConstFetch;

                final class Bar {
                    public const BAZ = "baz";
                }

                const BAR_CLASS = Bar::class;
                const BAR_BAZ = Bar::BAZ;
            ',
        );

        $this->addFile(
            $file2,
            '<?php
                namespace ClassConstFetchUsage;

                use const ClassConstFetch\\BAR_BAZ;
                use const ClassConstFetch\\BAR_CLASS;

                /** @psalm-check-type-exact $class = \\ClassConstFetch\\Bar::class */
                $class = BAR_CLASS;
                /** @psalm-check-type-exact $baz = "baz" */
                $baz = BAR_BAZ;
            ',
        );

        $this->analyzeFile($file2, new Context());
    }

    public function testGlobalConstantWildcardOfConstantsFromOtherFiles(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file1 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file1.php';
        $file2 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file2.php';

        $this->addFile(
            $file1,
            '<?php
                namespace Foo;

                enum Action {
                    case Skip;
                }

                const MODE_SKIP = Action::Skip;
                const MODE_READ = "r";
                define("Foo\\MODE_WRITE", 2);

                const KEY_A = "a";
            ',
        );

        $this->addFile(
            $file2,
            '<?php
                namespace Foo;

                /**
                 * @param MODE_* $mode
                 * @return MODE_*
                 */
                function mode(mixed $mode): mixed {
                    return $mode;
                }

                /**
                 * @param array<KEY_*, PHP_URL_*> $modes
                 * @return list<KEY_*>
                 */
                function modes(array $modes): array {
                    return array_keys($modes);
                }

                /** @psalm-assert PHP_URL_* $component */
                function assertComponent(mixed $component): void {
                    if (!is_int($component) || $component < 0 || $component > 7) {
                        throw new \Exception();
                    }
                }

                /** @psalm-check-type-exact $mode = \Foo\Action::Skip|"r"|2|3 */
                $mode = mode("r");
                /** @psalm-check-type-exact $modes = list<"a"|"b"> */
                $modes = modes(["a" => PHP_URL_HOST]);

                /** @var mixed */
                $component = $_GET["component"];
                assertComponent($component);
                /** @psalm-check-type-exact $component = 0|1|2|3|4|5|6|7 */
                $component;

                const MODE_LATER = 3;
                const KEY_B = "b";
            ',
        );

        $this->analyzeFile($file2, new Context());
    }

    public function testImpossibleClassOperandsInUnions(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    const FOO = 42;
                }

                /** @var int|A $operand */
                $operand = rand(0, 1) ? 1 : new A();
                $constant = $operand::FOO;
                $class = $operand::class;

                /** @param string|float|false|resource $other */
                function fetch($other): mixed {
                    return $other::class;
                }

                /** @param list<int>|int $other */
                function fetchConstant($other): mixed {
                    return $other::FOO;
                }',
        );
        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame([
            'UndefinedClass: Type int cannot be used as a class',
            'UndefinedClass: Type int cannot be used as a class',
            'UndefinedClass: Type float cannot be used as a class',
            'UndefinedClass: Type false cannot be used as a class',
            'UndefinedClass: Type resource cannot be used as a class',
            'UndefinedClass: Type list<int> cannot be used as a class',
            'UndefinedClass: Type int cannot be used as a class',
        ], array_map(
            static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
            IssueBuffer::getIssuesDataForFile($file_path),
        ));
        $this->assertSame('42', $context->vars_in_scope['$constant']->getId());
        $this->assertSame('class-string<A>', $context->vars_in_scope['$class']->getId());
    }

    #[DataProvider('providerUsesOfACircularGlobalConstant')]
    public function testCircularGlobalConstantIsReportedWhereItIsDeclared(string $use): void
    {
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    const X = self::Y;
                    const Y = self::X;
                }

                const MODE = A::X;
                ' . $use,
        );
        $this->analyzeFile($file_path, new Context());

        $circular_references = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'CircularReference') {
                $circular_references[] = $issue->line_from;
            }
        }

        $this->assertContains(3, $circular_references);
    }

    /**
     * @return array<string, array{string}>
     * @psalm-pure
     */
    public static function providerUsesOfACircularGlobalConstant(): array
    {
        return [
            'docblockType' => ['/** @param MODE $mode */ function f(int $mode): void {}'],
            'wildcard' => ['/** @param MODE* $mode */ function f(int $mode): void {}'],
            'fetch' => ['function f(): void { echo MODE; }'],
        ];
    }

    public function testGlobalConstantInDocblockTypeFromAnotherFile(): void
    {
        $file1 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file1.php';
        $file2 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file2.php';

        $this->addFile(
            $file1,
            '<?php
                namespace Foo;

                /** @return MODE_READ|MODE_WRITE */
                function mode(): string {
                    return MODE_READ;
                }

                $mode = mode();
                /** @psalm-check-type-exact $mode = "r"|"w" */
            ',
        );

        $this->addFile(
            $file2,
            '<?php
                namespace Foo;

                const MODE_READ = "r";
                define("Foo\\MODE_WRITE", "w");
            ',
        );

        $this->analyzeFile($file1, new Context());
    }

    // TODO: Waiting for https://github.com/vimeo/psalm/issues/7125
    // public function testKeyofSelfConstDoesntImplyKeyofStaticConst(): void
    // {
    //     $this->expectException(CodeException::class);
    //     $this->expectExceptionMessage("PossiblyUndefinedIntArrayOffset");

    //     $this->testConfig->ensure_array_int_offsets_exist = true;

    //     $file_path = (string) getcwd() . '/src/somefile.php';

    //     $this->addFile(
    //         $file_path,
    //         '<?php
    //             class Foo
    //             {
    //                 /** @var array<int, int> */
    //                 public const CONST = [1, 2, 3];

    //                 /**
    //                  * @param key-of<self::CONST> $key
    //                  */
    //                 public function bar(int $key): int
    //                 {
    //                     return static::CONST[$key];
    //                 }
    //             }
    //         '
    //     );

    //     $this->analyzeFile($file_path, new Context());
    // }

    /**
     * Not cases of providerInvalidCodeParse(), which runs in server mode, where no type is marked as checked
     */
    #[DataProvider('providerMemberOfATraitIsCheckedForEachClass')]
    public function testMemberOfATraitIsCheckedForEachClass(string $member, string $error_message): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage($error_message);

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                trait T {
                    ' . $member . '
                }

                final class Good {
                    use T;

                    public const KEY = "id";
                    public const MIN = 1;
                }

                final class Bad {
                    use T;

                    public const KEY = "name";
                    public const MIN = 2;
                }',
        );
        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return array<string, array{member: string, error_message: string}>
     * @psalm-pure
     */
    public static function providerMemberOfATraitIsCheckedForEachClass(): array
    {
        $empty_intersection = 'No value has all the types of the intersection';
        $missing_offset = 'array{id: int} has no offset \'name\'';

        return [
            'intersectionAsParam' => [
                'member' => '/** @param self::MIN&1 $v */ public function f(int $v): void {}',
                'error_message' => $empty_intersection,
            ],
            'intersectionAsReturnType' => [
                'member' => '/** @return self::MIN&1 */ public function f(): int { return 1; }',
                'error_message' => $empty_intersection,
            ],
            'intersectionAsProperty' => [
                'member' => '/** @var self::MIN&1 */ public int $p = 1;',
                'error_message' => $empty_intersection,
            ],
            'offsetAccessAsParam' => [
                'member' => '/** @param array{id: int}[self::KEY] $v */ public function f($v): void {}',
                'error_message' => $missing_offset,
            ],
            'offsetAccessAsProperty' => [
                'member' => '/** @var array{id: int}[self::KEY] */ public $p = 1;',
                'error_message' => $missing_offset,
            ],
        ];
    }

    public function testUseObjectConstant(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file1 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file1.php';
        $file2 = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'file2.php';

        $this->addFile(
            $file1,
            '<?php
                namespace Foo;

                final class Bar {}
                const bar = new Bar();
            ',
        );

        $this->addFile(
            $file2,
            '<?php
                namespace Baz;

                use Foo\Bar;
                use const Foo\bar;

                require("tests/file1.php");

                /** @psalm-pure */
                function bar(): Bar
                {
                    return bar;
                }
            ',
        );

        $this->analyzeFile($file1, new Context());
        $this->analyzeFile($file2, new Context());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'windowsOnlyConstantsAndFunctionsAreKnown' => [
                'code' => '<?php
                    $major = PHP_WINDOWS_VERSION_MAJOR;
                    $minor = PHP_WINDOWS_VERSION_MINOR;
                    $build = PHP_WINDOWS_VERSION_BUILD;
                    $platform = PHP_WINDOWS_VERSION_PLATFORM;
                    $spMajor = PHP_WINDOWS_VERSION_SP_MAJOR;
                    $spMinor = PHP_WINDOWS_VERSION_SP_MINOR;
                    $suite = PHP_WINDOWS_VERSION_SUITEMASK;
                    $product = PHP_WINDOWS_VERSION_PRODUCTTYPE;
                    $domainController = PHP_WINDOWS_NT_DOMAIN_CONTROLLER;
                    $server = PHP_WINDOWS_NT_SERVER;
                    $workstation = PHP_WINDOWS_NT_WORKSTATION;
                    $ctrlC = PHP_WINDOWS_EVENT_CTRL_C;
                    $ctrlBreak = PHP_WINDOWS_EVENT_CTRL_BREAK;

                    $set = sapi_windows_set_ctrl_handler(null);
                    $generated = sapi_windows_generate_ctrl_event(PHP_WINDOWS_EVENT_CTRL_C);
                    $handler = sapi_windows_set_ctrl_handler(static function (int $event): void {}, false);',
                'assertions' => [
                    '$major' => 'int<0, max>',
                    '$build' => 'int<0, max>',
                    '$product' => 'int<0, max>',
                    '$ctrlC===' => '0',
                    '$server===' => '3',
                    '$set' => 'bool',
                    '$generated' => 'bool',
                    '$handler' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'constantFetchedOnANonVariableExpressionHasTheTypeOfTheConstant' => [
                'code' => '<?php
                    final class Foo {
                        public const C = 1;

                        public function me(): Foo {
                            return $this;
                        }
                    }

                    $foo = new Foo();
                    $list = [new Foo()];

                    $a = $foo->me()::C;
                    $b = $list[0]::C;
                    $c = (new Foo())::C;',
                'assertions' => [
                    '$a===' => '1',
                    '$b===' => '1',
                    '$c===' => '1',
                ],
            ],
            'constantOfAStubKeepsItsLiteralTypeWhenTheStubDeclaresNoVar' => [
                'code' => '<?php
                    $exponent = AMQPDecimal::EXPONENT_MAX;
                    $significand = AMQPDecimal::SIGNIFICAND_MAX;
                    $timestamp = AMQPTimestamp::MIN;',
                'assertions' => [
                    '$exponent===' => '255',
                    '$significand===' => '4294967295',
                    '$timestamp===' => 'float(0)',
                ],
            ],
            'constantFetchedOnAnExpressionOfAnUnionOfClassesIsTheUnionOfTheConstants' => [
                'code' => '<?php
                    final class A {
                        public const C = 1;
                    }

                    final class B {
                        public const C = "b";
                    }

                    function pick(bool $flag): A|B {
                        return $flag ? new A() : new B();
                    }

                    $c = pick(true)::C;',
                'assertions' => [
                    '$c===' => "'b'|1",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'overrideOfAConstantWithATypeNamingTheConstantsOfItsClass' => [
                'code' => '<?php
                    class P {
                        private const A_X = "x";
                        private const A_Y = "y";
                        /** @var self::A_* */
                        public const R = "x";
                    }

                    final class Q extends P {
                        private const A_Y = "x";
                        /** @var self::A_* */
                        public const R = "x";
                    }',
            ],
            'inheritedConstantWithATypeNamingTheConstantsOfItsClass' => [
                'code' => '<?php
                    interface I {
                        public const A_X = "x";
                        /** @var self::A_* */
                        public const R = "x";
                    }

                    class P {
                        public const B_X = "x";
                        /** @var static::B_* */
                        public const S = "x";
                    }

                    final class Q extends P implements I {
                        public const A_Y = "y";
                        public const B_Y = "y";
                    }',
            ],
            'constantOfATraitWithATypeNamingTheConstantsOfTheClassesUsingIt' => [
                'code' => '<?php
                    trait T {
                        public const A_X = "x";
                        /** @var self::A_* */
                        public const R = "x";
                    }

                    class P {
                        use T;
                    }

                    final class Q extends P {
                        use T;
                        private const B_X = "x";
                    }',
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'overrideOfAConstantWithTheValuesOfASmallerConstant' => [
                'code' => '<?php
                    class P {
                        public const M = ["x", "y"];
                        /** @var value-of<self::M> */
                        public const R = "x";
                    }

                    final class Q extends P {
                        protected const N = ["y"];
                        /** @var value-of<self::N> */
                        public const R = "y";
                    }',
            ],
            'overrideOfAConstantWithATypeNamingTheConstantsOfItsParent' => [
                'code' => '<?php
                    class G {
                        public const A_X = "x";
                    }

                    class P extends G {
                        /** @var self::A_* */
                        public const R = "x";
                    }

                    final class Q extends P {
                        public const A_Y = "y";
                        /** @var parent::A_* */
                        public const R = "x";
                    }',
            ],
            'aPrivateConstantIsNotOverridden' => [
                'code' => '<?php
                    class P {
                        public const A_X = "x";
                        /** @var self::A_* */
                        private const R = "x";
                    }

                    final class Q extends P {
                        public const A_Y = "y";
                        /** @var self::A_* */
                        public const R = "y";
                    }',
            ],
            'aPrivateConstantOfLiteralTypeIsNotOverridden' => [
                'code' => '<?php
                    class P {
                        /** @var "x" */
                        private const R = "x";
                    }

                    final class Q extends P {
                        /** @var "y" */
                        public const R = "y";
                    }',
            ],
            'classConstantOfATernaryIsTheUnionOfItsBranches' => [
                'code' => '<?php
                    abstract class C {
                        const X = (PHP_VERSION_ID > 80000) ? 1 : 5;
                        const Y = self::X + 5;
                    }

                    $y = C::Y;',
                'assertions' => ['$y===' => '6|10'],
            ],
            'classConstantOfATernaryOfAnotherClassIsNotItsFirstBranch' => [
                'code' => '<?php
                    final class C {
                        const X = PHP_VERSION_ID > 80000 ? 1 : 5;
                    }

                    final class D {
                        const Z = [C::X][0];
                    }

                    $z = D::Z;',
                'assertions' => ['$z===' => '1|5'],
            ],
            'classConstantWithAValueNoInferrerUnderstandsIsDefined' => [
                'code' => '<?php
                    enum E: int {
                        case M = 1;
                    }

                    final class C {
                        /** @var int */
                        const A = E::M?->value;
                    }

                    $a = C::A;',
                'assertions' => ['$a===' => 'int'],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
                'php_version' => '8.2',
            ],
            'classConstantWithAValueNoInferrerUnderstandsHasItsNativeType' => [
                'code' => '<?php
                    enum E: int {
                        case M = 1;
                    }

                    final class C {
                        const int A = E::M?->value;
                    }

                    $a = C::A;',
                'assertions' => ['$a===' => 'int'],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
                'php_version' => '8.3',
            ],
            'classConstantOfAShortTernaryIsTheTruthyConditionOrTheElse' => [
                'code' => '<?php
                    final class C {
                        const A = (PHP_VERSION_ID > 80000) ?: 5;
                        const B = (PHP_VERSION_ID > 80000 ? "x" : false) ?: 5;
                    }

                    $a = C::A;
                    $b = C::B;',
                'assertions' => ['$a===' => '5|true', '$b===' => "'x'|5"],
            ],
            'classConstantOfATernaryOnALaterNonLiteralConstantIsTheTypeOfItsBranches' => [
                'code' => '<?php
                    final class C {
                        const A = self::LATER ? 1 : 5;
                        const LATER = PHP_VERSION_ID > 80000;
                    }

                    $a = C::A;',
                'assertions' => ['$a===' => '1|5'],
            ],
            'classConstantOfATernaryOnALaterConstantTakesItsBranch' => [
                'code' => '<?php
                    final class C {
                        const A = self::LATER ? "yes" : "no";
                        const LATER = false;
                    }

                    $a = C::A;',
                'assertions' => ['$a===' => "'no'"],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'classConstantOfSelfAndStaticInAnIntersectionInATrait' => [
                'code' => '<?php
                    namespace App;

                    trait HasFlags {
                        public function f(): int {
                            /** @var self::A&int $by_self */
                            $by_self = self::A;
                            /** @var static::A&int $by_static */
                            $by_static = self::A;

                            return $by_self + $by_static;
                        }
                    }

                    final class Flags {
                        use HasFlags;

                        public const A = 1;
                    }',
            ],
            'classConstantOfSelfInAnIntersectionInATraitSignature' => [
                'code' => '<?php
                    namespace App;

                    trait HasFlags {
                        /** @return self::A&int */
                        public function f(): int {
                            return self::A;
                        }
                    }

                    final class Flags {
                        use HasFlags;

                        public const A = 1;
                    }',
            ],
            'classConstantOfSelfInAnIntersectionOnAStaticVariableInATrait' => [
                'code' => '<?php
                    namespace App;

                    trait HasFlags {
                        public function f(): int {
                            /** @var self::A&int $s */
                            static $s = 1;

                            return $s;
                        }
                    }

                    final class Flags {
                        use HasFlags;

                        public const A = 1;
                    }',
            ],
            'classConstantOfSelfAndStaticInAnIntersectionInANamespacedClass' => [
                'code' => '<?php
                    namespace App;

                    final class Flags {
                        public const A = 1;

                        public function f(): int {
                            /** @var self::A&int $by_self */
                            $by_self = self::A;
                            /** @var static::A&int $by_static */
                            $by_static = self::A;

                            return $by_self + $by_static;
                        }
                    }',
            ],
            'lateStaticBoundConstantsKeepTheirDeclaredTypes' => [
                'code' => '<?php
                    class Service {
                        public const int NATIVE = 10;
                        public const int|string NATIVE_UNION = 10;
                        /** @var positive-int */
                        public const int DOCBLOCK = 5;

                        public function viaStatic(): void {
                            $x = static::NATIVE;
                            /** @psalm-check-type-exact $x = int */
                            echo $x;
                        }
                    }

                    function service(): Service {
                        return new Service();
                    }

                    $object = service();
                    $native = $object::NATIVE;
                    $native_union = $object::NATIVE_UNION;
                    $docblock = $object::DOCBLOCK;',
                'assertions' => [
                    '$native===' => 'int',
                    '$native_union===' => 'int|string',
                    '$docblock===' => 'int<1, max>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantOfADocblockIsTheDeclaredTypeWhereASubclassMayOverrideIt' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class Plugin {
                        const string NAME = "default";
                        /** @var positive-int */
                        const int PRIORITY = 1;

                        /** @return static::NAME */
                        public function name(): string {
                            return static::NAME;
                        }

                        /** @return static::PRIORITY */
                        public function priority(): int {
                            return static::PRIORITY;
                        }

                        /** @return list<static::NAME> */
                        public function names(): array {
                            return [static::NAME];
                        }

                        public static function create(): void {
                            $created = (new static())->name();
                            /** @psalm-check-type-exact $created = string */
                        }

                        /** @param static::NAME $name */
                        public function rename(string $name): void {
                            echo $name;
                        }
                    }

                    final class Seo extends Plugin {
                        const string NAME = "seo";
                        const int PRIORITY = 2;
                    }

                    function isSeo(Plugin $plugin): bool {
                        return $plugin->name() === "seo";
                    }

                    function renamePlugin(Plugin $plugin): void {
                        $plugin->rename("seo");
                    }

                    function read(Plugin $plugin, Seo $seo): void {
                        $late = $plugin->name();
                        /** @psalm-check-type-exact $late = string */
                        $late_docblock = $plugin->priority();
                        /** @psalm-check-type-exact $late_docblock = int<1, max> */
                        $late_list = $plugin->names();
                        /** @psalm-check-type-exact $late_list = list<string> */
                        $final = $seo->name();
                        /** @psalm-check-type-exact $final = "seo" */
                        $exact = (new Plugin())->name();
                        /** @psalm-check-type-exact $exact = "default" */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantOfADocblockIsItsValueWhereNoSubclassOverridesIt' => [
                'code' => '<?php
                    class Plugin {
                        final const string FINAL_NAME = "default";
                        const UNTYPED = "default";
                        const string NAME = "default";

                        /** @return static::FINAL_NAME */
                        public function finalName(): string {
                            return static::FINAL_NAME;
                        }

                        /** @return static::UNTYPED */
                        public function untyped(): string {
                            return self::UNTYPED;
                        }

                        /** @return static::NAME */
                        public static function name(): string {
                            return static::NAME;
                        }
                    }

                    function plugin(): Plugin {
                        return new Plugin();
                    }

                    $final_name = plugin()->finalName();
                    $untyped = plugin()->untyped();
                    $named_class = Plugin::name();',
                'assertions' => [
                    '$final_name===' => "'default'",
                    '$untyped===' => "'default'",
                    '$named_class===' => "'default'",
                ],
                'ignored_issues' => ['MissingClassConstType'],
                'php_version' => '8.3',
            ],
            'staticConstantOfADocblockOfAStaticMethodIsThatOfTheCalledClassInAMethodOfAnotherClass' => [
                'code' => '<?php
                    class Plugin {
                        const string NAME = "default";

                        /** @return static::NAME */
                        public static function name(): string {
                            return static::NAME;
                        }

                        /** @return list<static::NAME>|null */
                        public static function names(): ?array {
                            return [static::NAME];
                        }
                    }

                    class Child extends Plugin {
                        const string NAME = "child";
                    }

                    final class Caller {
                        const string NAME = "caller";

                        public function run(): void {
                            $plugin = Plugin::name();
                            /** @psalm-check-type-exact $plugin = "default" */
                            $child = Child::name();
                            /** @psalm-check-type-exact $child = "child" */
                            $names = Plugin::names();
                            /** @psalm-check-type-exact $names = list<"default">|null */
                            $callable = Plugin::name(...);
                            /** @psalm-check-type-exact $callable = Closure[impure]():"default" */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantOfADocblockDoesNotMakeNewStaticOfAGenericClassUnsafe' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     */
                    class Box {
                        const string NAME = "box";

                        /** @param T $value */
                        public function __construct(public mixed $value) {}

                        /** @return static::NAME */
                        public static function make(): string {
                            $box = new static(1);
                            echo $box::class;

                            return static::NAME;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantOfADocblockWithATypeNamingOtherConstants' => [
                'code' => '<?php
                    class Base {
                        const string KIND_A = "a";
                        const string KIND_B = "b";
                        /** @var self::KIND_* */
                        const string KIND = self::KIND_A;
                        /** @var static::LOOP */
                        const string LOOP = "loop";

                        /** @return static::KIND */
                        public function kind(): string {
                            return static::KIND;
                        }

                        /** @return static::LOOP */
                        public function loop(): string {
                            return self::LOOP;
                        }
                    }

                    class Child extends Base {
                        const string KIND_A = "child";
                    }

                    function child(): Child {
                        return new Child();
                    }

                    $kind = child()->kind();
                    $loop = child()->loop();',
                'assertions' => [
                    '$kind===' => "'a'|'b'",
                    '$loop===' => "'loop'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'lateStaticBoundConstantOfADocblockNamingOtherConstantsHasTheirTypes' => [
                'code' => '<?php
                    class Base {
                        const string KIND_A = "a";
                        const string KIND_B = "b";
                        /** @var self::KIND_* */
                        const string KIND = self::KIND_A;

                        public function viaStatic(): void {
                            $x = static::KIND;
                            /** @psalm-check-type-exact $x = "a"|"b" */
                            echo $x;
                        }
                    }

                    class Child extends Base {
                        const string KIND_A = "child";
                    }

                    function base(): Base {
                        return new Child();
                    }

                    $kind = base()::KIND;',
                'assertions' => [
                    '$kind===' => "'a'|'b'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantAsTheConditionOfAMethodASubclassInherits' => [
                'code' => '<?php
                    /**
                     * @psalm-type Name = static::NAME
                     * @method ($name is static::NAME ? int : string) magic(string $name)
                     */
                    class Plugin {
                        const string NAME = "default";

                        /** @return ($name is static::NAME ? int : string) */
                        public function get(string|int $name): int|string {
                            return $name === static::NAME ? 1 : "";
                        }

                        /**
                         * @param list<string> $names
                         * @return ($names is list<static::NAME> ? int : string)
                         */
                        public function inList(array $names): int|string {
                            return $names === [static::NAME] ? 1 : "";
                        }

                        /** @return ($name is Name ? int : string) */
                        public function alias(string $name): int|string {
                            return $name === static::NAME ? 1 : "";
                        }

                        public function __call(string $method, array $args): mixed {
                            return $method === "magic" && $args === [static::NAME] ? 1 : "";
                        }
                    }

                    /** @mixin Plugin */
                    final class Host {
                        public function __call(string $method, array $args): mixed {
                            return (new Plugin())->__call($method, $args);
                        }
                    }

                    final class Seo extends Plugin {
                        const string NAME = "seo";
                    }

                    function check(Plugin $plugin, Seo $seo, Host $host): void {
                        $magic = $plugin->magic("other");
                        /** @psalm-check-type-exact $magic = int|string */
                        $mixed_in = $host->magic("other");
                        /** @psalm-check-type-exact $mixed_in = int|string */
                        $late = $plugin->get("other");
                        /** @psalm-check-type-exact $late = int|string */
                        $never_the_constant = $plugin->get(1);
                        /** @psalm-check-type-exact $never_the_constant = string */
                        $nested = $plugin->inList(["other"]);
                        /** @psalm-check-type-exact $nested = int|string */
                        $alias = $plugin->alias("other");
                        /** @psalm-check-type-exact $alias = int|string */

                        $exact = (new Plugin())->get("default");
                        /** @psalm-check-type-exact $exact = int */
                        $exact_other = (new Plugin())->get("other");
                        /** @psalm-check-type-exact $exact_other = string */
                        $final = $seo->get("seo");
                        /** @psalm-check-type-exact $final = int */
                        $final_other = $seo->get("default");
                        /** @psalm-check-type-exact $final_other = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantAsTheConditionOfAStaticMethodCalledOnAClassName' => [
                'code' => '<?php
                    class Plugin {
                        const string NAME = "default";

                        /** @return ($name is static::NAME ? int : string) */
                        public static function get(string $name): int|string {
                            return $name === static::NAME ? 1 : "";
                        }

                        /**
                         * @param list<string> $names
                         * @return ($names is list<static::NAME> ? int : string)
                         */
                        public static function inList(array $names): int|string {
                            return $names === [static::NAME] ? 1 : "";
                        }
                    }

                    final class Seo extends Plugin {
                        const string NAME = "seo";
                    }

                    final class Feed extends Plugin {}

                    final class P {
                        const string NAME = "default";

                        /** @return ($name is static::NAME ? int : string) */
                        public static function get(string $name): int|string {
                            return $name === static::NAME ? 1 : "";
                        }
                    }

                    function check(): void {
                        $final = P::get("default");
                        /** @psalm-check-type-exact $final = int */
                        $final_other = P::get("other");
                        /** @psalm-check-type-exact $final_other = string */
                        $named = Plugin::get("default");
                        /** @psalm-check-type-exact $named = int */
                        $named_other = Plugin::get("other");
                        /** @psalm-check-type-exact $named_other = string */
                        $redefined = Seo::get("seo");
                        /** @psalm-check-type-exact $redefined = int */
                        $redefined_other = Seo::get("default");
                        /** @psalm-check-type-exact $redefined_other = string */
                        $inherited = Feed::get("default");
                        /** @psalm-check-type-exact $inherited = int */
                        $nested = Seo::inList(["seo"]);
                        /** @psalm-check-type-exact $nested = int */
                        $nested_other = Seo::inList(["default"]);
                        /** @psalm-check-type-exact $nested_other = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantInAnOverloadOfANonFinalClassIsNotNarrowedByAForwardingCall' => [
                'code' => '<?php
                    class Reg {
                        const string NAME = "reg";

                        /**
                         * @psalm-overload (static::NAME $a): int
                         * @psalm-overload (string $a): string
                         */
                        public static function pick(string $a): int|string {
                            return $a === static::NAME ? 1 : "";
                        }

                        public static function inside(string $any): void {
                            $self = self::pick("zzz");
                            /** @psalm-check-type-exact $self = string */
                            $forwarded = static::pick($any);
                            /** @psalm-check-type-exact $forwarded = string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidDocblock'],
                'php_version' => '8.3',
            ],
            'staticConstantOfADocblockOfAMethodWithATemplateCalledOnANewObject' => [
                'code' => '<?php
                    class Plugin {
                        const string NAME = "default";

                        /**
                         * @template T
                         * @param T $value
                         * @return array{static::NAME, T}
                         */
                        public function with(mixed $value): array {
                            throw new Exception();
                        }
                    }

                    function plugin(): Plugin {
                        return new Plugin();
                    }

                    $exact = (new Plugin())->with(1);
                    $late = plugin()->with(1);',
                'assertions' => [
                    '$exact===' => "list{'default', 1}",
                    '$late===' => 'list{string, 1}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantOfADocblockOfAStaticMethodCalledThroughAnObjectOrAClassString' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class Plugin {
                        const string NAME = "default";
                        final const string FINAL_NAME = "default";

                        /** @return static::NAME */
                        public static function name(): string {
                            return static::NAME;
                        }

                        /** @return static::FINAL_NAME */
                        public static function finalName(): string {
                            return static::FINAL_NAME;
                        }

                        /** @return list<static::NAME>|null */
                        public static function names(): ?array {
                            return [static::NAME];
                        }

                        /** @return static */
                        public static function create(): static {
                            return new static();
                        }
                    }

                    final class Seo extends Plugin {
                        const string NAME = "seo";
                    }

                    final class Other {
                        const string NAME = "other";

                        /** @return static::NAME */
                        public static function name(): string {
                            return static::NAME;
                        }
                    }

                    interface Marker {}

                    interface Named {
                        const string NAME = "named";
                        final const string FINAL_NAME = "named";

                        /** @return static::NAME */
                        public static function name(): string;

                        /** @return static::FINAL_NAME */
                        public static function finalName(): string;
                    }

                    enum Suit {
                        case Hearts;

                        const string NAME = "suit";

                        /** @return static::NAME */
                        public static function name(): string {
                            return static::NAME;
                        }
                    }

                    /**
                     * @param class-string<Plugin> $class
                     * @param class-string<Seo> $seo_class
                     */
                    function read(
                        Plugin $plugin,
                        string $class,
                        Seo $seo,
                        string $seo_class,
                        Plugin|Seo $plugin_or_seo,
                        Seo|Other $seo_or_other,
                        Named $named,
                        Marker&Named $marked,
                        Suit $suit
                    ): void {
                        $late = $plugin::name();
                        /** @psalm-check-type-exact $late = string */
                        $late_class = $class::name();
                        /** @psalm-check-type-exact $late_class = string */
                        $late_list = $plugin::names();
                        /** @psalm-check-type-exact $late_list = list<string>|null */
                        $late_union = $plugin_or_seo::name();
                        /** @psalm-check-type-exact $late_union = string */
                        $interface = $named::name();
                        /** @psalm-check-type-exact $interface = string */
                        $intersection = $marked::name();
                        /** @psalm-check-type-exact $intersection = string */
                        $intersection_final = $marked::finalName();
                        /** @psalm-check-type-exact $intersection_final = "named" */
                        $plugin_class = get_class($plugin);
                        $late_get_class = $plugin_class::name();
                        /** @psalm-check-type-exact $late_get_class = string */
                        $final_constant = $plugin::finalName();
                        /** @psalm-check-type-exact $final_constant = "default" */
                        $final = $seo::name();
                        /** @psalm-check-type-exact $final = "seo" */
                        $final_class = $seo_class::name();
                        /** @psalm-check-type-exact $final_class = "seo" */
                        $finals = $seo_or_other::name();
                        /** @psalm-check-type-exact $finals = "other"|"seo" */
                        $enum = $suit::name();
                        /** @psalm-check-type-exact $enum = "suit" */
                        $exact = (new Plugin())::name();
                        /** @psalm-check-type-exact $exact = "default" */
                        $literal_class = Seo::class;
                        $literal = $literal_class::name();
                        /** @psalm-check-type-exact $literal = "seo" */
                        $created = $plugin::create();
                        /** @psalm-check-type-exact $created = Plugin */
                        $created_from_class = $class::create();
                        /** @psalm-check-type-exact $created_from_class = Plugin */
                        $callable = $plugin::name(...);
                        /** @psalm-check-type-exact $callable = impure-Closure():string */
                    }

                    final class Caller {
                        const string NAME = "caller";

                        /** @param class-string<Plugin> $class */
                        public function read(Plugin $plugin, string $class): void {
                            $late = $plugin::name();
                            /** @psalm-check-type-exact $late = string */
                            $late_class = $class::name();
                            /** @psalm-check-type-exact $late_class = string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantAssertedByAMethodASubclassInherits' => [
                'code' => '<?php
                    class Plugin {
                        const string NAME = "default";
                        const int|string KEY = 1;

                        /** @psalm-assert static::NAME $name */
                        public function accept(string|int $name): void {}

                        /** @psalm-assert static::NAME $name */
                        public function acceptAny(mixed $name): void {}

                        /** @psalm-assert static::KEY $key */
                        public function acceptKey(mixed $key): void {}

                        /** @psalm-assert !static::NAME $name */
                        public function reject(string $name): void {}

                        /** @psalm-assert !static::NAME $name */
                        public static function rejectStatically(string $name): void {}

                        /** @psalm-assert-if-true static::NAME $name */
                        public function isName(string $name): bool {
                            return $name === static::NAME;
                        }

                        public function inside(string $name): void {
                            static::rejectStatically($name);
                            echo $name;
                        }
                    }

                    function accept(Plugin $plugin, string $name, string|int $mixed): void {
                        $plugin->accept($name);
                        /** @psalm-check-type-exact $name = string */
                        $plugin->accept($mixed);
                        /** @psalm-check-type-exact $mixed = string */
                    }

                    /**
                     * @template T
                     * @param T $value
                     */
                    function acceptTemplate(Plugin $plugin, mixed $value): string {
                        $plugin->acceptAny($value);
                        return $value;
                    }

                    /**
                     * @template T
                     * @param T $value
                     */
                    function acceptTemplateKey(Plugin $plugin, mixed $value, int|string $key, int|null $id): int|string {
                        $plugin->acceptKey($key);
                        /** @psalm-check-type-exact $key = int|string */
                        $plugin->acceptKey($id);
                        /** @psalm-check-type-exact $id = int */
                        $plugin->acceptKey($value);
                        return $value;
                    }

                    function reject(Plugin $plugin, string $name): void {
                        $plugin->reject($name);
                        /** @psalm-check-type-exact $name = string */
                        echo $name;
                    }

                    function check(Plugin $plugin, bool $seo): void {
                        $name = $seo ? "seo" : "default";
                        if ($plugin->isName($name)) {
                            /** @psalm-check-type-exact $name = "seo"|"default" */
                            echo $name;
                        } else {
                            /** @psalm-check-type-exact $name = "seo"|"default" */
                            echo $name;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantAssertedByATraitIsThatOfTheClassUsingIt' => [
                'code' => '<?php
                    trait Accepts {
                        /** @psalm-assert static::NAME $name */
                        public function accept(mixed $name): void {}
                    }

                    final class Plugin {
                        use Accepts;

                        const string NAME = "default";
                    }

                    function accept(Plugin $plugin, string|int $name): void {
                        $plugin->accept($name);
                        /** @psalm-check-type-exact $name = "default" */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'floatClassConstantOfAnIntValueIsAFloat' => [
                'code' => '<?php
                    final class A {
                        public const float RATE = 1;
                        public const float DOUBLE = self::RATE * 2;
                        public const float SUM = Base::ONE + 1;
                        public const ?float NULLABLE = 3;
                        public const float NEGATIVE = -2;
                        public const float ALREADY = 1.5;
                        public const float|int EITHER = 1;
                        public const int|float|null MAYBE = 1;
                        public const int WHOLE = 1;
                    }

                    final class Base {
                        public const int ONE = 1;
                    }

                    $rate = A::RATE;
                    $double = A::DOUBLE;
                    $sum = A::SUM;
                    $nullable = A::NULLABLE;
                    $negative = A::NEGATIVE;
                    $already = A::ALREADY;
                    $either = A::EITHER;
                    $maybe = A::MAYBE;
                    $whole = A::WHOLE;',
                'assertions' => [
                    '$rate===' => 'float(1)',
                    '$double===' => 'float(2)',
                    '$sum===' => 'float(2)',
                    '$nullable===' => 'float(3)',
                    '$negative===' => 'float(-2)',
                    '$already===' => 'float(1.5)',
                    '$either===' => '1',
                    '$maybe===' => '1',
                    '$whole===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'narrowedStaticConstantKeepsItsNativeTypeAfterAnEarlierCondition' => [
                'code' => '<?php
                    class Native {
                        public const int SIZE = 10;

                        public function b(): int {
                            if (static::SIZE === 20) {
                                return 1;
                            }

                            if (static::SIZE === 30) {
                                return 3;
                            }

                            return 0;
                        }
                    }

                    class NativeChild extends Native {
                        public const int SIZE = 30;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'narrowedStaticConstantKeepsItsDocblockTypeAfterAnEarlierCondition' => [
                'code' => '<?php
                    class Documented {
                        /** @var int */
                        public const SIZE = 10;

                        public function b(): int {
                            if (static::SIZE === 20) {
                                return 1;
                            }

                            if (static::SIZE === 30) {
                                return 3;
                            }

                            return 0;
                        }
                    }

                    class DocumentedChild extends Documented {
                        public const SIZE = 30;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'narrowedStaticConstantHasItsDeclaredTypeAfterAnEarlierCondition' => [
                'code' => '<?php
                    class Native {
                        public const int SIZE = 10;

                        public function b(): int {
                            if (static::SIZE === 20) {
                                return 1;
                            }

                            $size = static::SIZE;
                            /** @psalm-check-type-exact $size = int */;

                            return $size;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantInATraitAllowsTheValueOfASubclass' => [
                'code' => '<?php
                    trait T {
                        public function size(): int {
                            if (static::SIZE === 20) {
                                return 1;
                            }
                            return 0;
                        }
                    }

                    class Base {
                        use T;
                        public const int SIZE = 10;
                    }

                    class Child extends Base {
                        public const int SIZE = 20;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantInATraitUsedByAFinalAndANonFinalClassAllowsAnOverride' => [
                'code' => '<?php
                    trait T {
                        public function size(): int {
                            if (static::SIZE === 20) {
                                return 1;
                            }
                            return 0;
                        }
                    }

                    final class Closed {
                        use T;
                        public const int SIZE = 10;
                    }

                    class Open {
                        use T;
                        public const int SIZE = 10;
                    }

                    class Child extends Open {
                        public const int SIZE = 20;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'untypedStaticConstantInATraitUsedByAFinalAndANonFinalClassAllowsAnOverride' => [
                'code' => '<?php
                    trait T {
                        public function size(): int {
                            if (static::SIZE === 20) {
                                return 1;
                            }
                            return 0;
                        }
                    }

                    final class Closed {
                        use T;
                        public const SIZE = 10;
                    }

                    class Open {
                        use T;
                        public const SIZE = 10;
                    }',
            ],
            'selfConstantInATraitUsedByAFinalAndANonFinalClassKeepsTheirValues' => [
                'code' => '<?php
                    trait T {
                        public function size(): int {
                            $size = self::SIZE;
                            /** @psalm-check-type-exact $size = 10|11 */
                            return $size;
                        }
                    }

                    final class Closed {
                        use T;
                        public const int SIZE = 10;
                    }

                    class Open {
                        use T;
                        public const int SIZE = 11;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantInATraitOfAnAbstractClassHasItsNativeType' => [
                'code' => '<?php
                    trait T {
                        public function size(): int {
                            $size = static::SIZE;
                            /** @psalm-check-type-exact $size = int */
                            return $size;
                        }
                    }

                    abstract class Base {
                        use T;
                        public const int SIZE = 10;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'lateStaticBoundConstantHasItsNativeType' => [
                'code' => '<?php
                    abstract class Service {
                        public const int PAGE_SIZE = 10;
                        public const UNTYPED = 10;
                    }

                    final class UserService extends Service {
                        public const int PAGE_SIZE = 20;
                    }

                    function pageSize(Service $service): int {
                        return $service::PAGE_SIZE;
                    }

                    /** @return int */
                    function untyped(Service $service) {
                        /** @psalm-suppress MixedReturnStatement */
                        return $service::UNTYPED;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClassConstType'],
                'php_version' => '8.3',
            ],
            'constantOfANullableObjectCheckedForNullIsTheConstantOfItsClass' => [
                'code' => '<?php
                    final class A {
                        public const NAME = "a";
                    }

                    /** @var A|null $a */
                    $a = rand(0, 1) ? new A() : null;
                    $name = $a === null ? "" : $a::NAME;',
                'assertions' => [
                    '$name===' => "''|'a'",
                ],
            ],
            'classFetchesOfIgnoredFalseOrNullKeepTheClassType' => [
                'code' => '<?php
                    final class A {
                        const FOO = 42;
                    }

                    /** @psalm-ignore-falsable-return */
                    function maybeFalse(): A|false {
                        return rand(0, 1) ? new A() : false;
                    }

                    /** @psalm-ignore-nullable-return */
                    function maybeNull(): ?A {
                        return rand(0, 1) ? new A() : null;
                    }

                    $falseConstant = maybeFalse()::FOO;
                    $falseClass = maybeFalse()::class;
                    $nullConstant = maybeNull()::FOO;
                    $nullClass = maybeNull()::class;',
                'assertions' => [
                    '$falseConstant===' => '42',
                    '$falseClass===' => 'class-string<A>',
                    '$nullConstant===' => '42',
                    '$nullClass===' => 'class-string<A>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constantOfATemplateWithIgnoredNull' => [
                'code' => '<?php
                    final class A {
                        const FOO = 42;
                    }

                    /** @template T as ?A */
                    abstract class Box {
                        /**
                         * @return T
                         * @psalm-ignore-nullable-return
                         */
                        abstract protected function get();

                        public function fetch(): mixed {
                            return $this->get()::FOO;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classNameOfATemplateWithIgnoredNull' => [
                'code' => '<?php
                    final class A {
                        const FOO = 42;
                    }

                    /** @template T as ?A */
                    abstract class Box {
                        /**
                         * @return T
                         * @psalm-ignore-nullable-return
                         */
                        abstract protected function get();

                        public function fetch(): mixed {
                            return $this->get()::class;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constantOfATemplateWithIgnoredFalse' => [
                'code' => '<?php
                    final class A {
                        const FOO = 42;
                    }

                    /** @template T as A|false */
                    abstract class Box {
                        /**
                         * @return T
                         * @psalm-ignore-falsable-return
                         */
                        abstract protected function get();

                        public function fetch(): mixed {
                            return $this->get()::FOO;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classNameOfATemplateWithIgnoredFalse' => [
                'code' => '<?php
                    final class A {
                        const FOO = 42;
                    }

                    /** @template T as A|false */
                    abstract class Box {
                        /**
                         * @return T
                         * @psalm-ignore-falsable-return
                         */
                        abstract protected function get();

                        public function fetch(): mixed {
                            return $this->get()::class;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constantOfAnObjectOfSeveralClassesIsTheConstantOfEach' => [
                'code' => '<?php
                    final class A {
                        const NAME = 10;
                    }

                    final class D {
                        const NAME = "x";
                    }

                    function object(): A|D {
                        return new A();
                    }

                    $object = object();
                    $name = $object::NAME;',
                'assertions' => [
                    '$name===' => '\'x\'|10',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constantOfAnObjectWithAnUnknownClassIsNotTheConstantOfTheOthers' => [
                'code' => '<?php
                    final class A {
                        const NAME = 10;
                    }

                    /** @return Missing */
                    function missing() {
                        throw new Exception();
                    }

                    $object = rand(0, 1) ? new A() : missing();
                    $name = $object::NAME;',
                'assertions' => [
                    '$name===' => 'mixed',
                ],
                'ignored_issues' => ['UndefinedDocblockClass', 'MixedAssignment', 'InvalidReturnType', 'InvalidReturnStatement'],
                'php_version' => '8.0',
            ],
            'importedConstantShadowsAPhpConstantInAParameterDefault' => [
                'code' => '<?php
                    namespace One {
                        const VALUE = 10;
                    }

                    namespace Lib {
                        use const One\VALUE as JSON_THROW_ON_ERROR;

                        /**
                         * @template T
                         * @param T $v
                         * @return T
                         */
                        function f($v = JSON_THROW_ON_ERROR) {
                            return $v;
                        }

                        /** @return 10 */
                        function check(): int {
                            return f();
                        }
                    }',
            ],
            'namespaceConstantShadowsAPhpConstantInAClassConstant' => [
                'code' => '<?php
                    namespace Lib {
                        const JSON_THROW_ON_ERROR = 7;

                        final class C {
                            const X = JSON_THROW_ON_ERROR;
                        }

                        $a = C::X;
                    }',
                'assertions' => [
                    '$a===' => '7',
                ],
            ],
            'constantsOfAClassConstantResolveInTheNamespaceDeclaringIt' => [
                'code' => '<?php
                    namespace Vendor\Pkg {
                        const X = 11;
                    }

                    namespace Lib\Sub {
                        const X = 22;
                    }

                    namespace Other\Sub {
                        const X = 33;
                    }

                    namespace Lib {
                        use Vendor\Pkg as Alias;

                        const OWN = 7;

                        final class C {
                            const UNQUALIFIED = OWN;
                            const QUALIFIED = Sub\X;
                            const ALIASED = Alias\X;
                            const GLOBAL_FALLBACK = GLOBAL_ONLY;
                            const BUILTIN = E_WARNING;
                        }
                    }

                    namespace {
                        const GLOBAL_ONLY = 5;
                    }

                    namespace Other {
                        use Vendor\Pkg as Sub;

                        const OWN = 3;
                        const GLOBAL_ONLY = 4;
                        const E_WARNING = 1;

                        $unqualified = \Lib\C::UNQUALIFIED;
                        $qualified = \Lib\C::QUALIFIED;
                        $aliased = \Lib\C::ALIASED;
                        $global_fallback = \Lib\C::GLOBAL_FALLBACK;
                        $builtin = \Lib\C::BUILTIN;
                    }',
                'assertions' => [
                    '$unqualified===' => '7',
                    '$qualified===' => '22',
                    '$aliased===' => '11',
                    '$global_fallback===' => '5',
                    '$builtin===' => '2',
                ],
            ],
            'constantsOfAParamDefaultResolveInTheNamespaceDeclaringIt' => [
                'code' => '<?php
                    namespace Lib {
                        const OWN = 7;

                        /**
                         * @template T
                         * @param T $v
                         * @return T
                         */
                        function f($v = OWN) {
                            return $v;
                        }

                        final class D {
                            /**
                             * @template T
                             * @param T $v
                             * @return T
                             */
                            public static function g($v = Sub\X) {
                                return $v;
                            }
                        }
                    }

                    namespace Lib\Sub {
                        const X = 22;
                    }

                    namespace Other\Sub {
                        const X = 33;
                    }

                    namespace Other {
                        const OWN = 3;

                        $from_a_function = \Lib\f();
                        $from_a_method = \Lib\D::g();
                    }',
                'assertions' => [
                    '$from_a_function===' => '7',
                    '$from_a_method===' => '22',
                ],
            ],
            'namespaceConstantShadowsAPhpConstantInAParamDefault' => [
                'code' => '<?php
                    namespace Lib {
                        const JSON_THROW_ON_ERROR = 7;

                        /**
                         * @template T
                         * @param T $v
                         * @return T
                         */
                        function f($v = JSON_THROW_ON_ERROR) {
                            return $v;
                        }

                        /** @return 7 */
                        function check(): int {
                            return f();
                        }
                    }',
            ],
            'importedConstantShadowsAPhpConstantInAClassConstant' => [
                'code' => '<?php
                    namespace One {
                        const VALUE = 10;
                    }

                    namespace Lib {
                        use const One\VALUE as JSON_THROW_ON_ERROR;

                        final class C {
                            const X = JSON_THROW_ON_ERROR;
                        }

                        $a = C::X;
                    }',
                'assertions' => [
                    '$a===' => '10',
                ],
            ],
            'overrideNarrowingTheNativeTypeOfTheParentConstant' => [
                'code' => '<?php
                    class A {
                        public const int|string X = 1;
                    }
                    final class B extends A {
                        public const int X = 2;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'dynamicFetchWithLiteralNames' => [
                'code' => '<?php
                    final class C {
                        public const A = 1;
                        public const B = "b";
                    }
                    enum E {
                        case One;
                    }
                    $name = "A";
                    $a = C::{$name};
                    $either = C::{rand(0, 1) ? "A" : "B"};
                    $c = new C();
                    $b = $c::{"B"};
                    $case = E::{"One"};
                    $class = "class";
                    $className = C::{$class};',
                'assertions' => [
                    '$a===' => '1',
                    '$either===' => "'b'|1",
                    '$b===' => "'b'",
                    '$case===' => 'enum(E::One)',
                    '$className===' => 'C::class',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'dynamicFetchOfTheClassNameOfStatic' => [
                'code' => '<?php
                    class A {
                        public function f(A $o): void {
                            $static = static::{"class"};
                            $this_class = $this::{"class"};
                            $o_class = $o::{"class"};
                            /** @psalm-check-type-exact $static = class-string<A&static> */
                            /** @psalm-check-type-exact $this_class = class-string<A&static> */
                            /** @psalm-check-type-exact $o_class = class-string<A> */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'dynamicFetchOfLiteralNamesOneOfThemMissing' => [
                'code' => '<?php
                    final class C {
                        public const A = 1;
                    }
                    $value = C::{rand(0, 1) ? "A" : "Z"};',
                'assertions' => [
                    '$value===' => 'mixed',
                ],
                'ignored_issues' => ['UndefinedConstant', 'MixedAssignment'],
                'php_version' => '8.3',
            ],
            'overrideKeepingTheNativeTypeOfTheParentConstant' => [
                'code' => '<?php
                    interface HasVersion {
                        public const string VERSION = "1";
                    }

                    class Base implements HasVersion {
                        public const string VERSION = "2";
                        public const int LIMIT = 10;
                    }

                    final class Child extends Base {
                        public const string VERSION = "3";
                        public const int LIMIT = 20;
                    }

                    $limit = Child::LIMIT;
                ',
                'assertions' => [
                    '$limit===' => '20',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticConstantMapOffsetWithANullDefaultOfDestructuredValues' => [
                'code' => '<?php
                    class Handler
                    {
                        protected const MAP = [
                            "view" => ["read", "show"],
                            "revert" => ["write", "update"],
                        ];

                        public function check(string $operation): string
                        {
                            [$permission, $entity_operation] = static::MAP[$operation] ?? [null, null];

                            if ($permission) {
                                return $permission . ($entity_operation ?? "");
                            }

                            return "";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClassConstType'],
            ],
            'staticConstantMapOffsetAfterAnIssetOfTheSameOffset' => [
                'code' => '<?php
                    class Handler
                    {
                        protected const MAP = [
                            "view" => ["read", "show"],
                        ];

                        public function check(string $operation): string
                        {
                            if (!isset(static::MAP[$operation])) {
                                return "";
                            }

                            return static::MAP[$operation][0];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClassConstType'],
            ],
            'defineInSeveralSwitchBranchesWithoutDefault' => [
                'code' => '<?php
                    switch (random_int(1, 3)) {
                        case 1:
                            define("ASD", "x");
                            break;
                        case 2:
                            define("ASD", "y");
                            break;
                    }

                    if (ASD === "x") {
                        echo "x";
                    }

                    if (ASD === "y") {
                        echo "y";
                    }

                    $value = ASD;',
                'assertions' => [
                    '$value===' => '\'x\'|\'y\'',
                ],
            ],
            'defineEvaluatesItsValueOnce' => [
                'code' => '<?php
                    $i = 0;
                    define("FIRST", $i++);
                    $first = FIRST;',
                'assertions' => [
                    '$i===' => '1',
                    '$first===' => '0',
                ],
            ],
            'defineInUppercaseAfterItsUse' => [
                'code' => '<?php
                    function f(): int { return LATER; }
                    DEFINE("LATER", 1);',
            ],
            'defineInBothBranchesOfAnIf' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        define("CHOICE", 1);
                    } else {
                        define("CHOICE", 2);
                    }

                    $value = CHOICE;',
                'assertions' => [
                    '$value===' => '1|2',
                ],
            ],
            'defineIfUndefinedGivesTheConstantTheTypeOfItsValue' => [
                'code' => '<?php
                    if (!defined("DEBUG")) {
                        define("DEBUG", true);
                    }

                    defined("NAME") || define("NAME", "app");
                    !defined("RETRIES") && define("RETRIES", 3);

                    function init(): void {
                        if (!defined("VERBOSE")) {
                            define("VERBOSE", false);
                        }
                    }

                    init();

                    $debug = DEBUG;
                    $name = NAME;
                    $retries = RETRIES;
                    $verbose = VERBOSE;',
                'assertions' => [
                    '$debug===' => 'bool',
                    '$name===' => 'non-falsy-string',
                    '$retries===' => 'int',
                    '$verbose===' => 'bool',
                ],
            ],
            'repeatedDefinedGuardOfAKnownConstantIsNoParadox' => [
                'code' => '<?php
                    defined("PHP_OS") || exit;
                    defined("PHP_OS") || exit;
                    echo "page";',
            ],
            'defineIfUndefinedOfAStringKeepsWhetherItMayBeEmpty' => [
                'code' => '<?php
                    if (!defined("SEPARATOR")) {
                        define("SEPARATOR", ",");
                    }

                    if (!defined("ZERO")) {
                        define("ZERO", "0");
                    }

                    if (!defined("PREFIX")) {
                        define("PREFIX", "");
                    }

                    $parts = explode(SEPARATOR, "a,b");
                    $separator = SEPARATOR;
                    $zero = ZERO;
                    $prefix = PREFIX;',
                'assertions' => [
                    '$separator===' => 'non-falsy-string',
                    '$zero===' => 'non-empty-string',
                    '$prefix===' => 'string',
                ],
            ],
            'defineIfUndefinedInAnElseifGivesTheConstantTheTypeOfItsValue' => [
                'code' => '<?php
                    if (PHP_SAPI === "cli") {
                        echo "cli";
                    } elseif (!defined("MODE")) {
                        define("MODE", "web");
                    }

                    $mode = MODE;',
                'assertions' => [
                    '$mode===' => 'non-falsy-string',
                ],
            ],
            'defineInABranchAfterADefinedCheckGivesTheConstantTheTypeOfItsValue' => [
                'code' => '<?php
                    if (defined("DEBUG")) {
                        echo "set";
                    } else {
                        define("DEBUG", false);
                    }

                    if (defined("MODE") || defined("ENV")) {
                        echo "set";
                    } elseif (PHP_SAPI === "cli") {
                        define("MODE", "cli");
                    } else {
                        define("MODE", "web");
                    }

                    $debug = DEBUG;
                    $mode = MODE;',
                'assertions' => [
                    '$debug===' => 'bool',
                    '$mode===' => 'non-falsy-string',
                ],
            ],
            'defineIfUndefinedOfAConstantTheLoadedCodeDefinesIsNotNative' => [
                'code' => '<?php
                    if (!defined("PSALM_VERSION")) {
                        define("PSALM_VERSION", "dev");
                    }

                    $version = PSALM_VERSION;',
                'assertions' => [
                    '$version===' => 'non-falsy-string',
                ],
            ],
            'defineIfUndefinedIsNotAlwaysFalse' => [
                'code' => '<?php
                    if (!defined("APP_DEBUG")) {
                        define("APP_DEBUG", false);
                    }

                    function logDebug(string $message): void {
                        if (APP_DEBUG) {
                            echo $message;
                        }
                    }',
            ],
            'defineIfUndefinedWithTheKeywordOperatorsIsNotAlwaysFalse' => [
                'code' => '<?php
                    defined("APP_DEBUG") or define("APP_DEBUG", false);
                    !defined("APP_TRACE") and define("APP_TRACE", false);

                    if (!defined("APP_A") and !defined("APP_B")) {
                        define("APP_A", false);
                        define("APP_B", false);
                    }

                    function logDebug(string $message): void {
                        if (APP_DEBUG) {
                            echo $message;
                        }

                        if (APP_TRACE) {
                            echo $message;
                        }

                        if (APP_A || APP_B) {
                            echo $message;
                        }
                    }',
            ],
            'defineUnderTheGuardOfAnotherConstantKeepsItsValue' => [
                'code' => '<?php
                    if (!defined("OTHER")) {
                        define("LIMIT", 5);
                    }

                    $limit = LIMIT;',
                'assertions' => [
                    '$limit===' => '5',
                ],
            ],
            'defineIfUndefinedOfANativeConstantKeepsItsValue' => [
                'code' => '<?php
                    if (!defined("E_DEPRECATED")) {
                        define("E_DEPRECATED", 8192);
                    }

                    $level = E_DEPRECATED;',
                'assertions' => [
                    '$level===' => '8192',
                ],
            ],
            'defineIfUndefinedOfAConstantOfAnExtensionPsalmHasStubsForKeepsItsValue' => [
                'code' => '<?php
                    defined("AMQP_AUTOACK") || define("AMQP_AUTOACK", 128);

                    $flag = AMQP_AUTOACK;',
                'assertions' => [
                    '$flag===' => '128',
                ],
            ],
            'classConstantFromAShiftOfANonLiteral' => [
                'code' => '<?php
                    class Card
                    {
                        public const int DYNAMIC = 1 << PHP_INT_SIZE;
                    }

                    $dynamic = Card::DYNAMIC;',
                'assertions' => [
                    '$dynamic' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'classConstantFromBitShifts' => [
                'code' => '<?php
                    enum Color: int
                    {
                        case Blue = 2;
                    }

                    class Card
                    {
                        public const int LEFT = 1 << Color::Blue->value;
                        public const int RIGHT = 256 >> 4;
                        public const int BOTH = (1 << 4) | (64 >> 2);
                    }

                    $left = Card::LEFT;
                    $right = Card::RIGHT;
                    $both = Card::BOTH;',
                'assertions' => [
                    '$left===' => '4',
                    '$right===' => '16',
                    '$both===' => '16',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'defineAnObjectConstantSinceEightOne' => [
                'code' => '<?php
                    define("OBJECT_CONSTANT", new stdClass());
                    $object = OBJECT_CONSTANT;',
                'assertions' => ['$object' => 'stdClass'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'bitwiseOperationsOnFloatConstantsOutsideTheRangeOfAnIntAreNotFolded' => [
                'code' => '<?php
                    class A {
                        public const BIG = 1e30;
                        public const NOT_A_NUMBER = NAN;
                        public const WHOLE = 5.0;
                    }

                    class B {
                        public const OR = A::BIG | 1;
                        public const AND = A::NOT_A_NUMBER & 1;
                        public const XOR = A::WHOLE ^ 1;
                        public const NESTED = (A::BIG | 1) | 2;
                    }

                    class C {
                        public const FROM_INTERMEDIATE = B::OR ^ 2;
                        public const FROM_NOT_A_NUMBER = B::AND & A::WHOLE;
                    }

                    $or = B::OR;
                    $and = B::AND;
                    $xor = B::XOR;
                    $nested = B::NESTED;
                    $fromIntermediate = C::FROM_INTERMEDIATE;
                    $fromNotANumber = C::FROM_NOT_A_NUMBER;',
                'assertions' => [
                    '$or===' => 'int',
                    '$and===' => 'int',
                    '$xor===' => '4',
                    '$nested===' => 'int',
                    '$fromIntermediate===' => 'int',
                    '$fromNotANumber===' => 'int',
                ],
                'ignored_issues' => ['ImplicitFloatToIntCast'],
            ],

            'constantInFunction' => [
                'code' => '<?php
                    useTest();
                    const TEST = 2;

                    function useTest(): int {
                        return TEST;
                    }',
            ],
            'constantInClosure' => [
                'code' => '<?php
                    const TEST = 2;

                    $useTest = function(): int {
                        return TEST;
                    };
                    $useTest();',
            ],
            'constantDefinedInFunction' => [
                'code' => '<?php
                    /**
                     * @return void
                     */
                    function defineConstant() {
                        define("CONSTANT", 1);
                    }

                    defineConstant();

                    echo CONSTANT;',
            ],
            'defineWithANumericNameInATry' => [
                'code' => '<?php
                    function f(): void {
                        try {
                            define("0", 1);
                            $x = 1;
                        } catch (Exception $e) {}
                    }',
            ],
            'defineWithANumericNameInTopLevelCode' => [
                'code' => '<?php
                    if (!defined("0")) {
                        define("0", 1);
                    }

                    $value = constant("0");',
                'assertions' => [
                    '$value===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'defineWithANameThatIsNotAnIdentifierInATry' => [
                'code' => '<?php
                    function f(): void {
                        try {
                            define("a->b", 1);
                            define("#c", 2);
                        } catch (Exception $e) {}
                    }',
            ],
            'magicConstant' => [
                'code' => '<?php
                    $a = __LINE__;
                    $b = __file__;',
                'assertions' => [
                    '$a' => 'int<1, max>',
                    '$b' => 'string',
                ],
            ],
            'getClassConstantValue' => [
                'code' => '<?php
                    class A {
                        const B = [0, 1, 2];
                    }

                    $a = A::B[1];',
            ],
            'staticConstEval' => [
                'code' => '<?php
                    abstract class Enum {
                        /**
                         * @var string[]
                         */
                        protected const VALUES = [];
                        public static function export(): string
                        {
                            assert(!empty(static::VALUES));
                            $values = array_map(
                                function(string $val): string {
                                    return "\'" . $val . "\'";
                                },
                                static::VALUES
                            );
                            return join(",", $values);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'undefinedConstant' => [
                'code' => '<?php
                    switch (rand(0, 50)) {
                        case FORTY: // Observed a valid UndeclaredConstant warning
                            $x = "value";
                            break;
                        default:
                            $x = "other";
                        }

                        echo $x;',
                'assertions' => [],
                'ignored_issues' => ['UndefinedConstant'],
            ],
            'suppressUndefinedClassConstant' => [
                'code' => '<?php
                    class C {}

                    /** @psalm-suppress UndefinedConstant */
                    $a = POTATO;

                    /** @psalm-suppress UndefinedConstant */
                    $a = C::POTATO;',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'classConstantTypeNamingAnUndefinedConstant' => [
                'code' => '<?php
                    final class A {
                        public const X = UNDEF_CONST;
                    }

                    /** @return A::X */
                    function g() {
                        return 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedConstant', 'MixedReturnStatement', 'MissingClassConstType'],
            ],
            'hardToDefineClassConstant' => [
                'code' => '<?php
                    class A {
                        const C = [
                            self::B => 4,
                            "name" => 3
                        ];

                        const B = 4;
                    }

                    echo A::C[4];',
            ],
            'sameNamedConstInOtherClass' => [
                'code' => '<?php
                    class B {
                        const B = 4;
                    }
                    class A {
                        const B = "four";
                        const C = [
                            B::B => "one",
                        ];
                    }

                    echo A::C[4];',
            ],
            'onlyMatchingConstantOffset' => [
                'code' => '<?php
                    class A {
                        const KEYS = ["one", "two", "three"];
                        const ARR = [
                            "one" => 1,
                            "two" => 2
                        ];
                    }

                    foreach (A::KEYS as $key) {
                        if (isset(A::ARR[$key])) {
                            echo A::ARR[$key];
                        }
                    }',
            ],
            'stringArrayOffset' => [
                'code' => '<?php
                    class A {
                        const C = [
                            "a" => 1,
                            "b" => 2,
                        ];
                    }

                    function foo(string $s) : void {
                        if (!isset(A::C[$s])) {
                            return;
                        }

                        if ($s === "Hello") {}
                    }',
            ],
            'issetOfAConstantOffsetKeepsWhatMayBeCastToAKey' => [
                'code' => '<?php
                    final class Map {
                        public const INTS = [1 => "a", 5 => "b"];
                    }

                    const INTS = [1 => "a", 5 => "b"];

                    function floatOrString(float|string $x): void {
                        if (isset(Map::INTS[$x])) {
                            if (is_string($x)) {
                                echo $x;
                            }
                        }
                    }

                    function intOrFloat(int|float $x): void {
                        if (isset(INTS[$x])) {
                            if (is_int($x)) {
                                echo $x;
                            }
                        }
                    }

                    function coalesce(int|float $x): void {
                        if ((Map::INTS[$x] ?? null) !== null) {
                            if (is_int($x)) {
                                echo $x;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfAConstantOffsetKeepsANumericThatMayBeCastToAKey' => [
                'code' => '<?php
                    final class Map {
                        public const INTS = [1 => "a", 5 => "b"];
                        public const DECIMALS = ["1.5" => "a"];
                    }

                    /** @param numeric|"a" $x */
                    function ints($x): void {
                        if (isset(Map::INTS[$x])) {
                            if ($x === "a") {}
                        }
                    }

                    /** @param numeric|"a" $x */
                    function decimals($x): void {
                        if (isset(Map::DECIMALS[$x])) {
                            if ($x === "a") {}
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
            ],
            'noExceptionsOnMixedArrayKey' => [
                'code' => '<?php
                    function finder(string $id) : ?object {
                      if (rand(0, 1)) {
                        return new A();
                      }

                      if (rand(0, 1)) {
                        return new B();
                      }

                      return null;
                    }
                    class A {}
                    class B {}
                    class Foo
                    {
                        private const TYPES = [
                            "type1" => A::class,
                            "type2" => B::class,
                        ];

                        public function bar(array $data): void
                        {
                            if (!isset(self::TYPES[$data["type"]])) {
                                throw new \InvalidArgumentException("Unknown type");
                            }

                            $class = self::TYPES[$data["type"]];

                            $ret = finder($data["id"]);

                            if (!$ret || !$ret instanceof $class) {
                                throw new \InvalidArgumentException;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedArrayOffset', 'MixedAssignment'],
            ],
            'lateConstantResolution' => [
                'code' => '<?php
                    class A {
                        const FOO = "foo";
                    }

                    class B {
                        const BAR = [
                            A::FOO
                        ];
                        const BAR2 = A::FOO;
                    }

                    $a = B::BAR[0];
                    $b = B::BAR2;',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'string',
                ],
            ],
            'lateConstantResolutionParentArrayPlus' => [
                'code' => '<?php
                    class A {
                        /** @var array{a: true, ...} */
                        public const ARR = ["a" => true];
                    }

                    class B extends A {
                        /** @var array{a: true, b: true, ...} */
                        public const ARR = parent::ARR + ["b" => true];
                    }

                    class C extends B {
                        public const ARR = parent::ARR + ["c" => true];
                    }

                    /** @param array{a: true, b: true, c: true} $arg */
                    function foo(array $arg): void {}
                    foo(C::ARR);
                ',
            ],
            'lateConstantResolutionParentArraySpread' => [
                'code' => '<?php
                    class A {
                        /** @var list{"a", ...} */
                        public const ARR = ["a"];
                    }

                    class B extends A {
                        /** @var list{"a", "b", ...} */
                        public const ARR = [...parent::ARR, "b"];
                    }

                    class C extends B {
                        public const ARR = [...parent::ARR, "c"];
                    }

                    /** @param array{"a", "b", "c"} $arg */
                    function foo(array $arg): void {}
                    foo(C::ARR);
                ',
            ],
            'lateConstantResolutionParentStringConcat' => [
                'code' => '<?php
                    class A {
                        /** @var non-empty-string */
                        public const STR = "a";
                    }

                    class B extends A {
                        /** @var non-empty-string */
                        public const STR = parent::STR . "b";
                    }

                    class C extends B {
                        /** @var non-empty-string */
                        public const STR = parent::STR . "c";
                    }

                    /** @param "abc" $foo */
                    function foo(string $foo): void {}
                    foo(C::STR);
                ',
            ],
            'classConstantSpreadingListKeepsUnknownLength' => [
                'code' => '<?php
                    class A {
                        /** @var list<string> */
                        public const BASE = ["id", "name"];
                        /** @var non-empty-list<string> */
                        public const FILLED = ["id", "name"];

                        public const COPY = [...self::BASE];
                        public const APPENDED = [...self::BASE, "email"];
                        public const TWICE = [...self::FILLED, ...self::BASE];
                    }
                    $copy = A::COPY;
                    $appended = A::APPENDED;
                    $twice = A::TWICE;
                ',
                'assertions' => [
                    '$copy===' => 'list<string>',
                    '$appended===' => 'non-empty-list<string>',
                    '$twice===' => 'non-empty-list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classConstantSpreadingStringKeysIsNotAList' => [
                'code' => '<?php
                    class A {
                        /** @var array<string, int> */
                        public const MAP = ["a" => 1];
                        /** @var array{id: int, ...<string, int>} */
                        public const OPEN = ["id" => 1];
                        /** @var array<int, int> */
                        public const NUMS = [1, 2];
                        public const SHAPE = ["b" => 2];

                        public const MAP_COPY = [...self::MAP];
                        public const OPEN_COPY = [...self::OPEN];
                        public const MIXED_KEYS = [...self::SHAPE, ...self::NUMS];
                    }
                    $map_copy = A::MAP_COPY;
                    $open_copy = A::OPEN_COPY;
                    $mixed_keys = A::MIXED_KEYS;
                ',
                'assertions' => [
                    '$map_copy===' => 'array<string, int>',
                    '$open_copy===' => 'non-empty-array<string, int>',
                    '$mixed_keys===' => 'non-empty-array<\'b\'|int, int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classConstantSpreadingSealedShapeWithOptionalIntKey' => [
                'code' => '<?php
                    class P {
                        /** @var array{0: string, 1?: string} */
                        public const S = ["a"];
                        public const X = [...self::S, "z"];
                    }
                    $x = P::X;
                ',
                'assertions' => [
                    '$x===' => 'non-empty-list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classConstantExplicitKeyAfterUnknownLengthSpread' => [
                'code' => '<?php
                    class A {
                        /** @var list<string> */
                        public const BASE = ["id"];
                        public const X = [...self::BASE, 5 => "x", "y"];
                    }
                    $x = A::X;
                ',
                'assertions' => [
                    '$x===' => 'non-empty-array<int, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classConstantArrayImplicitKeyAfterAnotherConstant' => [
                'code' => '<?php
                    class A {
                        public const FIVE = "5";
                        public const KNOWN = [self::FIVE => "a", "b"];
                        public const LATE = [self::FIVE => "a", self::LATER];
                        public const LOWER_KNOWN = [10 => "a", 2 => "b", "c"];
                        public const LOWER_LATE = [10 => "a", 2 => "b", self::LATER];
                        public const NEGATIVE_LATE = ["-5" => "a", self::LATER];
                        public const LATER = "z";
                    }

                    $known = A::KNOWN;
                    $late = A::LATE;
                    $lower_known = A::LOWER_KNOWN;
                    $lower_late = A::LOWER_LATE;
                    $negative_late = A::NEGATIVE_LATE;
                ',
                'assertions' => [
                    '$known===' => 'array{5: \'a\', 6: \'b\'}',
                    '$late===' => 'array{5: \'a\', 6: \'z\'}',
                    '$lower_known===' => 'array{10: \'a\', 11: \'c\', 2: \'b\'}',
                    '$lower_late===' => 'array{10: \'a\', 11: \'z\', 2: \'b\'}',
                    '$negative_late===' => 'array{-4: \'z\', -5: \'a\'}',
                ],
                'ignored_issues' => ['MissingClassConstType', 'InvalidArrayOffset'],
                'php_version' => '8.1',
            ],
            'classConstantArrayKeysAreCast' => [
                'code' => '<?php
                    class A {
                        public const BOOLS = [true => "a", false => "b", "c"];
                        public const BOOLS_LATE = [true => "a", false => "b", self::LATER];
                        public const NULL_KEY = [null => "a"];
                        public const NULL_KEY_LATE = [null => self::LATER];
                        public const FLOAT_KEY = [1.7 => "a", "b"];
                        public const FLOAT_KEY_LATE = [1.7 => "a", self::LATER];
                        public const LATER = "z";
                    }

                    $bools = A::BOOLS;
                    $bools_late = A::BOOLS_LATE;
                    $null_key = A::NULL_KEY;
                    $null_key_late = A::NULL_KEY_LATE;
                    $float_key = A::FLOAT_KEY;
                    $float_key_late = A::FLOAT_KEY_LATE;
                ',
                'assertions' => [
                    '$bools===' => 'array{0: \'b\', 1: \'a\', 2: \'c\'}',
                    '$bools_late===' => 'array{0: \'b\', 1: \'a\', 2: \'z\'}',
                    '$null_key===' => 'array{\'\': \'a\'}',
                    '$null_key_late===' => 'array{\'\': \'z\'}',
                    '$float_key===' => 'array{1: \'a\', 2: \'b\'}',
                    '$float_key_late===' => 'array{1: \'a\', 2: \'z\'}',
                ],
                'ignored_issues' => ['MissingClassConstType', 'InvalidArrayOffset'],
                'php_version' => '8.1',
            ],
            'classConstantArrayKeyOfUnknownValueHidesTheNextKey' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public const NAME = "7";
                        /** @var int<5, max> */
                        public const FROM_FIVE = 7;
                        public const AFTER_STRING = [self::NAME => "a", "b"];
                        public const AFTER_RANGE = [self::FROM_FIVE => "a", "b"];
                        public const AFTER_NAME = ["n" => "a", "b"];
                    }

                    $after_string = A::AFTER_STRING;
                    $after_range = A::AFTER_RANGE;
                    $after_name = A::AFTER_NAME;
                ',
                'assertions' => [
                    '$after_string===' => 'non-empty-array<int|string, \'a\'|\'b\'>',
                    '$after_range===' => 'non-empty-array<int<5, max>, \'a\'|\'b\'>',
                    '$after_name===' => 'array{0: \'b\', n: \'a\'}',
                ],
                'ignored_issues' => ['MissingClassConstType', 'InvalidArrayOffset'],
                'php_version' => '8.1',
            ],
            'classConstantSpreadingAnOptionalKeyKeepsThePreviousValue' => [
                'code' => '<?php
                    class A {
                        /** @var array{a?: int, b?: int} */
                        public const OPTIONAL = ["a" => 1];
                        public const KNOWN = ["a" => "x", ...self::OPTIONAL];
                        public const LATE = ["a" => "x", ...self::OPTIONAL_LATE, "l" => self::LATER];
                        public const LIST_LATE = [...self::OPTIONAL_LIST_LATE, "b"];
                        public const LATER = "z";
                        public const OPTIONAL_LATE = \PHP_OS_FAMILY === "Windows" ? ["a" => 1] : [];
                        public const OPTIONAL_LIST_LATE = \PHP_OS_FAMILY === "Windows" ? ["x"] : [];
                    }

                    $known = A::KNOWN;
                    $late = A::LATE;
                    $list_late = A::LIST_LATE;
                ',
                'assertions' => [
                    '$known===' => 'array{a: \'x\'|int, b?: int}',
                    '$late===' => 'array{a: \'x\'|1, l: \'z\'}',
                    '$list_late===' => 'non-empty-list<\'b\'|\'x\'>',
                ],
                'ignored_issues' => ['MissingClassConstType', 'InvalidArrayOffset'],
                'php_version' => '8.1',
            ],
            'classConstantSpreadingAnUnknownArray' => [
                'code' => '<?php
                    class A {
                        /** @var mixed */
                        public const UNKNOWN = ["k" => 1];
                        /** @var array<string, int>|null */
                        public const NULLABLE = ["k" => 1];
                        public const COPY = [...self::UNKNOWN, "a"];
                        public const NULLABLE_COPY = [...self::NULLABLE, "l" => 1];
                    }

                    $copy = A::COPY;
                    $nullable_copy = A::NULLABLE_COPY;
                ',
                'assertions' => [
                    '$copy===' => 'array{0: \'a\', k: 1}',
                    '$nullable_copy===' => 'non-empty-array<string, int>',
                ],
                'ignored_issues' => ['MissingClassConstType', 'InvalidArrayOffset'],
                'php_version' => '8.1',
            ],
            'classConstantArrayKeepsItsClassStringKeys' => [
                'code' => '<?php
                    class Foo {}

                    class A {
                        public const KNOWN = [Foo::class => 1];
                        public const LATE = [Foo::class => self::LATER];
                        public const LATE_COPY = [...self::LATE, "z" => 1];
                        public const LATE_SUM = [Foo::class => self::LATER] + ["q" => 1];
                        public const LATER = 2;
                    }

                    $known = A::KNOWN;
                    $late = A::LATE;
                    $late_copy = A::LATE_COPY;
                    $late_sum = A::LATE_SUM;
                ',
                'assertions' => [
                    '$known===' => 'array{Foo::class: 1}',
                    '$late===' => 'array{Foo::class: 2}',
                    '$late_copy===' => 'array{Foo::class: 2, z: 1}',
                    '$late_sum===' => 'array{Foo::class: 2, q: 1}',
                ],
                'ignored_issues' => ['MissingClassConstType', 'InvalidArrayOffset'],
                'php_version' => '8.1',
            ],
            'classConstantSumOfAListOfUnknownLength' => [
                'code' => '<?php
                    class A {
                        public const ITEMS = [...self::OPTIONAL, "b"];
                        public const SUM = self::ITEMS + ["k" => self::LATER];
                        public const OPTIONAL = \PHP_OS_FAMILY === "Windows" ? ["x"] : [];
                        public const LATER = "z";
                    }

                    $sum = A::SUM;
                ',
                'assertions' => [
                    '$sum===' => 'array{0: \'b\'|\'x\', k: \'z\', ...<int<0, max>, \'b\'|\'x\'>}',
                ],
                'ignored_issues' => ['MissingClassConstType'],
                'php_version' => '8.1',
            ],
            'classConstantArrayNegativeKeyBeforePhp8' => [
                'code' => '<?php
                    class A {
                        public const KNOWN = [-5 => "a", "b"];
                        public const LATE = [-5 => "a", self::LATER];
                        public const LATER = "z";
                    }

                    $known = A::KNOWN;
                    $late = A::LATE;
                ',
                'assertions' => [
                    '$known===' => 'array{-5: \'a\', 0: \'b\'}',
                    '$late===' => 'array{-5: \'a\', 0: \'z\'}',
                ],
                'ignored_issues' => ['MissingClassConstType', 'InvalidArrayOffset'],
                'php_version' => '7.4',
            ],
            'classConstantArrayPastPhpIntMax' => [
                'code' => '<?php
                    class A {
                        public const LATE = [9223372036854775807 => self::LATER, "b"];
                        public const LATER = "z";
                    }

                    $late = A::LATE;
                ',
                'assertions' => [
                    '$late===' => 'array<array-key, mixed>',
                ],
                'ignored_issues' => ['MissingClassConstType', 'InvalidArrayOffset'],
                'php_version' => '8.1',
            ],
            'lateConstantResolutionSpreadEmptyArray' => [
                'code' => '<?php
                    class A {
                        public const ARR = [];
                    }

                    class B extends A {
                        public const ARR = [...parent::ARR];
                    }

                    class C extends B {
                        public const ARR = [...parent::ARR];
                    }

                    /** @param array<never, never> $arg */
                    function foo(array $arg): void {}
                    foo(C::ARR);
                ',
            ],
            'classConstConcatEol' => [
                'code' => '<?php
                    class Foo {
                        public const BAR = "bar" . PHP_EOL;
                    }

                    $foo = Foo::BAR;
                ',
                'assertions' => ['$foo' => 'string'],
            ],
            'dynamicClassConstFetch' => [
                'code' => '<?php
                    class Foo
                    {
                        public const BAR = "bar";
                    }

                    $foo = new Foo();
                    $_trace = $foo::BAR;',
                'assertions' => ['$_trace===' => "'bar'"],
            ],
            'unsafeInferenceClassConstFetch' => [
                'code' => '<?php
                    class Foo
                    {
                        public const BAR = "bar";
                    }

                    /** @var Foo $foo */
                    $foo = new stdClass();
                    $_trace = $foo::BAR;',
                'assertions' => ['$_trace' => 'mixed'],
            ],
            'FinalInferenceClassConstFetch' => [
                'code' => '<?php
                    final class Foo
                    {
                        public const BAR = "bar";
                    }

                    /** @var Foo $foo */
                    $foo = new stdClass();
                    $_trace = $foo::BAR;',
                'assertions' => ['$_trace===' => "'bar'"],
            ],
            'dynamicClassConstFetchClassString' => [
                'code' => '<?php
                    class C {
                        public const CC = 1;
                    }

                    $c = C::class;
                    $d = $c::CC;',
                'assertions' => ['$d===' => '1'],
            ],
            'allowConstCheckForDifferentPlatforms' => [
                'code' => '<?php
                    if ("phpdbg" === \PHP_SAPI) {}',
            ],
            'stdinout' => [
                'code' => '<?php
                    echo fread(STDIN, 100);
                    fwrite(STDOUT, "asd");
                    fwrite(STDERR, "zcx");',
            ],
            'classStringArrayOffset' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    const C = [
                        A::class => 1,
                        B::class => 2,
                    ];

                    /**
                     * @param class-string $s
                     */
                    function foo(string $s) : void {
                        if (isset(C[$s])) {}
                    }',
            ],
            'resolveClassConstToCurrentClass' => [
                'code' => '<?php
                    interface I {
                        /** @var string|array */
                        public const C = "a";

                        public function getC(): string;
                    }

                    class A implements I {
                        public function getC(): string {
                            return self::C;
                        }
                    }

                    class B extends A {
                        public const C = [5];

                        public function getA(): array {
                            return self::C;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'resolveCalculatedConstant' => [
                'code' => '<?php
                    interface Types {
                        public const TWO = "two";
                    }

                    interface A {
                       public const TYPE_ONE = "one";
                       public const TYPE_TWO = Types::TWO;
                    }

                    class B implements A {
                        public function __construct()
                        {
                            echo self::TYPE_ONE;
                            echo self::TYPE_TWO;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'arrayAccessAfterIsset' => [
                'code' => '<?php
                    class C {
                        const A = [
                            "b" => ["c" => false],
                            "c" => ["c" => true],
                            "d" => ["c" => true]
                        ];
                    }

                    /** @var string */
                    $s = "b";

                    if (isset(C::A[$s]["c"]) && C::A[$s]["c"] === false) {}',
            ],
            'namespacedConstantInsideClosure' => [
                'code' => '<?php
                    namespace Foo;

                    const FOO_BAR = 1;

                    function foo(): \Closure {
                        return function (): int {
                            return FOO_BAR;
                        };
                    }

                    function foo2(): int {
                        return FOO_BAR;
                    }

                    $a = function (): \Closure {
                        return function (): int {
                            return FOO_BAR;
                        };
                    };

                    $b = function (): int {
                        return FOO_BAR;
                    };',
            ],
            'rootConstantReferencedInNamespace' => [
                'code' => '<?php
                    namespace Foo;
                    echo DIRECTORY_SEPARATOR;',
            ],
            'intConstantsHoldTheValuesOfA32Or64BitPlatform' => [
                'code' => '<?php
                    $max = PHP_INT_MAX;
                    $min = PHP_INT_MIN;
                    $size = PHP_INT_SIZE;
                    $smallest = min(5, PHP_INT_MAX);',
                'assertions' => [
                    '$max===' => 'int<2147483647, max>',
                    '$min===' => 'int<min, -2147483648>',
                    '$size===' => '4|8',
                    '$smallest===' => '5',
                ],
            ],
            'phpOsFamilyCanBeAixSincePhp86' => [
                'code' => '<?php
                    $family = PHP_OS_FAMILY;
                    $is_aix = $family === "AIX";',
                'assertions' => [
                    '$family===' => "'AIX'|'BSD'|'Darwin'|'Linux'|'Solaris'|'Unknown'|'Windows'",
                    '$is_aix===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'unqualifiedNativeConstantFallsBackToGlobalInNamespace' => [
                'code' => '<?php
                    namespace Other;

                    /** @psalm-check-type-exact $size = 4|8 */
                    $size = PHP_INT_SIZE;',
            ],
            'namespacedConstantWithNativeShortName' => [
                'code' => '<?php
                    namespace Lib {
                        const PHP_INT_SIZE = 2;
                    }

                    namespace Other {
                        /** @psalm-check-type-exact $size = 2 */
                        $size = \\Lib\\PHP_INT_SIZE;
                    }',
            ],
            'namespacedConstantDoesNotShadowTheGlobalConstantInAnotherNamespace' => [
                'code' => '<?php
                    namespace Lib {
                        const PHP_INT_SIZE = 2;
                    }

                    namespace Other {
                        /** @psalm-check-type-exact $size = 4|8 */
                        $size = PHP_INT_SIZE;
                    }',
            ],
            'namespacedConstantDoesNotShadowTheFullyQualifiedGlobalConstant' => [
                'code' => '<?php
                    namespace Lib;

                    const PHP_INT_SIZE = 2;

                    /** @psalm-check-type-exact $own = 2 */
                    $own = PHP_INT_SIZE;
                    /** @psalm-check-type-exact $global = 4|8 */
                    $global = \PHP_INT_SIZE;',
            ],
            'namespacedConstantDoesNotShadowTheGlobalConstantInFunctionsOfAnotherNamespace' => [
                'code' => '<?php
                    namespace Lib {
                        const PHP_INT_SIZE = 2;
                    }

                    namespace Other {
                        function f(): void {
                            /** @psalm-check-type-exact $size = 4|8 */
                            $size = PHP_INT_SIZE;
                        }

                        /** @psalm-check-type-exact $size = 4|8 */
                        $size = (fn() => PHP_INT_SIZE)();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'namespacedConstantReadFromTheNamespaceInAnotherCase' => [
                'code' => '<?php
                    namespace Lib {
                        const CASED = 1;
                    }

                    namespace lib {
                        function f(): void {
                            /** @psalm-check-type-exact $a = 1 */
                            $a = CASED;
                        }

                        /** @psalm-check-type-exact $b = 1 */
                        $b = CASED;
                    }',
            ],
            'constantsOfTheSameNameInTwoNamespacesOfAFile' => [
                'code' => '<?php
                    namespace A {
                        const VALUE = 1;
                    }

                    namespace B {
                        const VALUE = "b";

                        /** @psalm-check-type-exact $b = "b" */
                        $b = VALUE;
                    }

                    namespace A {
                        /** @psalm-check-type-exact $a = 1 */
                        $a = VALUE;
                    }',
            ],
            'fullyQualifiedNativeConstantIgnoresUseConstImport' => [
                'code' => '<?php
                    namespace Other;

                    use const Missing\\PHP_INT_SIZE;

                    /** @psalm-check-type-exact $size = 4|8 */
                    $size = \\PHP_INT_SIZE;
                    /** @psalm-check-type-exact $size_via_function = 4|8 */
                    $size_via_function = constant("PHP_INT_SIZE");',
            ],
            'constantOfTheNameOfAnImportedClass' => [
                'code' => '<?php
                    namespace Foo {
                        class Debug {}
                        class Level {}
                        class Php_Eol {}
                    }

                    namespace App {
                        use Foo\Debug;
                        use Foo\Level;
                        use Foo\Php_Eol;

                        const DEBUG = 1;
                        define("LEVEL", "high");

                        class A {
                            const B = \App\DEBUG;
                        }

                        function f(): string {
                            new Debug();
                            new Level();
                            new Php_Eol();

                            return LEVEL . PHP_EOL;
                        }

                        /** @psalm-check-type-exact $debug = 1 */
                        $debug = DEBUG;
                        /** @psalm-check-type-exact $level = "high" */
                        $level = LEVEL;
                        /** @psalm-check-type-exact $b = 1 */
                        $b = A::B;
                    }',
            ],
            'constantOfTheNameOfAnImportedClassOutsideANamespace' => [
                'code' => '<?php
                    use Foo\Debug;

                    define("DEBUG", 1);

                    /** @psalm-check-type-exact $debug = 1 */
                    $debug = DEBUG;',
            ],
            'importedNamespaceOfAConstant' => [
                'code' => '<?php
                    namespace Foo\Sub {
                        const A = 1;
                    }

                    namespace App {
                        use Foo\Sub;

                        /** @psalm-check-type-exact $a = 1 */
                        $a = Sub\A;
                    }',
            ],
            'namespacedConstantNamedAsTheStandardInput' => [
                'code' => '<?php
                    namespace App;

                    const STDIN = "abc";

                    /** @psalm-check-type-exact $own = "abc" */
                    $own = STDIN;
                    /** @psalm-check-type-exact $global = resource */
                    $global = \STDIN;',
            ],
            'polyfillOfTheStandardStreams' => [
                'code' => '<?php
                    namespace App;

                    if (!defined("STDIN")) {
                        define("STDIN", fopen("php://stdin", "r"));
                    }
                    defined("STDERR") or define("STDERR", fopen("php://stderr", "w"));

                    /** @psalm-check-type-exact $in = resource */
                    $in = STDIN;
                    /** @psalm-check-type-exact $err = resource */
                    $err = \STDERR;

                    function f(): string {
                        return (string) fgets(STDIN);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'trueOfTheGlobalNamespaceWrittenAsARelativeName' => [
                'code' => '<?php
                    /** @psalm-check-type-exact $true = true */
                    $true = namespace\true;',
            ],
            'constantCheckedByDefinedWithALeadingBackslash' => [
                'code' => '<?php
                    namespace App;

                    if (!defined("\EXTERNAL")) {
                        exit;
                    }

                    echo gettype(EXTERNAL);',
            ],
            'constantFunctionWithALeadingBackslash' => [
                'code' => '<?php
                    namespace App;

                    const FOO = 1;

                    /** @psalm-check-type-exact $foo = 1 */
                    $foo = constant("\App\FOO");',
            ],
            'constantDefinedInRootNamespace' => [
                'code' => '<?php
                    namespace {
                        define("ns1\\cons1", 0);

                        echo \ns1\cons1;
                        echo ns1\cons1;
                    }',
            ],
            'constantDynamicallyDefinedInNamespaceReferencedInSame' => [
                'code' => '<?php
                    namespace ns2 {
                        define(__NAMESPACE__."\\cons2", 0);

                        echo \ns2\cons2;
                        echo cons2;
                    }',
            ],
            'constantDynamicallyDefinedInNamespaceReferencedInRoot' => [
                'code' => '<?php
                    namespace ns2 {
                        define(__NAMESPACE__."\\cons2", 0);
                    }
                    namespace {
                        echo \ns2\cons2;
                        echo ns2\cons2;
                    }',
            ],
            'constantExplicitlyDefinedInNamespaceReferencedInSame' => [
                'code' => '<?php
                    namespace ns2 {
                        define("ns2\\cons2", 0);

                        echo \ns2\cons2;
                        echo cons2;
                    }',
            ],
            'constantExplicitlyDefinedInNamespaceReferencedInRoot' => [
                'code' => '<?php
                    namespace ns2 {
                        define("ns2\\cons2", 0);
                    }
                    namespace {
                        echo \ns2\cons2;
                        echo ns2\cons2;
                    }',
            ],
            'allowConstantToBeDefinedInNamespaceNadReferenced' => [
                'code' => '<?php
                    namespace ns;
                    function func(): void {}
                    define(__NAMESPACE__."\\cons", 0);
                    cons;',
            ],
            'defineInNamespaceDefinesGlobalConstant' => [
                'code' => '<?php
                    namespace A;
                    const FOO = "a";
                    define("FOO", 1);
                    $a = \A\FOO;
                    $b = \FOO;
                    $c = FOO;',
                'assertions' => [
                    '$a===' => "'a'",
                    '$b===' => '1',
                    '$c===' => "'a'",
                ],
            ],
            'definedInNamespaceKeepsNamespacedConstantType' => [
                'code' => '<?php
                    namespace A;
                    const FOO = "a";
                    if (defined("FOO")) {}
                    $a = \A\FOO;',
                'assertions' => [
                    '$a===' => "'a'",
                ],
            ],
            'defineWithOtherCaseOfCurrentNamespace' => [
                'code' => '<?php
                    namespace D\E;
                    define(\'d\e\QUX\', 1);
                    $a = \D\E\QUX;
                    $b = QUX;',
                'assertions' => [
                    '$a===' => '1',
                    '$b===' => '1',
                ],
            ],
            'staticConstantInsideFinalClass' => [
                'code' => '<?php
                    final class A {
                        public const STRING = "1,2,3";
                        public static function foo(): void {
                            print_r(explode(",", static::STRING));
                        }
                    }',
            ],
            'allowChecksAfterDefined' => [
                'code' => '<?php
                    class A {
                        private const STRING = "x";

                        public static function bar(string $s) : bool {
                            return !defined("FOO") && strpos($s, self::STRING) === 0;
                        }
                    }',
            ],
            'resolveOutOfOrderClassConstants' => [
                'code' => '<?php
                    const cons1 = 0;

                    class Clazz {
                        const cons2 = cons1;
                        const cons3 = 0;
                    }

                    echo cons1;
                    echo Clazz::cons2;
                    echo Clazz::cons3;',
            ],
            'evenMoreOutOfOrderConstants' => [
                'code' => '<?php
                    class A {
                        const X = self::Y;
                        const Y = 3;
                    }

                    class C extends B {
                    }

                    const Z = C::X;

                    class B extends A {
                        const Z = self::X;
                    }',
            ],
            'supportTernaries' => [
                'code' => '<?php
                    const cons1 = true;

                    class Clazz {
                        /**
                         * @psalm-suppress RedundantCondition
                         */
                        const cons2 = (cons1) ? 1 : 0;
                    }

                    echo Clazz::cons2;',
            ],
            'ternaryBranchNotTakenMayReferToTheConstant' => [
                'code' => '<?php
                    class A {
                        const X = true ? 1 : self::X;
                        const Y = false ? self::Y : 2;
                        const Z = 0 ? self::Z : 3;
                    }

                    $x = A::X;
                    $y = A::Y;
                    $z = A::Z;',
                'assertions' => [
                    '$x===' => '1',
                    '$y===' => '2',
                    '$z===' => '3',
                ],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'ternaryOnAFloatTakesTheBranchPhpTakes' => [
                'code' => '<?php
                    class A {
                        const NOT_A_NUMBER = NAN ? 1 : 2;
                        const INFINITE = INF ? 1 : 2;
                        const ZERO = 0.0 ? 1 : 2;
                        const NEGATIVE_ZERO = -0.0 ? 1 : 2;
                    }

                    $not_a_number = A::NOT_A_NUMBER;
                    $infinite = A::INFINITE;
                    $zero = A::ZERO;
                    $negative_zero = A::NEGATIVE_ZERO;',
                'assertions' => [
                    '$not_a_number===' => '1',
                    '$infinite===' => '1',
                    '$zero===' => '2',
                    '$negative_zero===' => '2',
                ],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'classConstantClassReferencedLazily' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function getMap(): array {
                        return Mapper::MAP;
                    }

                    class Mapper {
                        public const MAP = [
                            Foo::class => self::A,
                            Foo::BAR => self::A,
                        ];

                        private const A = 5;
                    }

                    class Foo {
                        public const BAR = "bar";
                    }',
            ],
            'resolveConstArrayAsList' => [
                'code' => '<?php
                    class Test1 {
                        const VALUES = [
                            "all",
                            "own"
                        ];
                    }

                    class Credentials {
                        const ALL  = "all";
                        const OWN  = "own";
                        const NONE = "none";
                    }

                    class Test2 {
                        const VALUES = [
                            Credentials::ALL,
                            Credentials::OWN
                        ];
                    }

                    /**
                     * @psalm-param list<"all"|"own"|"mine"> $value
                     */
                    function test($value): void {
                        print_r($value);
                    }

                    test(Test1::VALUES);
                    test(Test2::VALUES);',
            ],
            'resolveConstantFetchViaFunction' => [
                'code' => '<?php
                    const FOO = 1;
                    echo \constant("FOO");',
            ],
            'tooLongClassConstArray' => [
                'code' => '<?php
                    class MyTest {
                        const LOOKUP = [
                            "A00" => null,
                            "A01" => null,
                            "A02" => null,
                            "A03" => null,
                            "A04" => null,
                            "A05" => null,
                            "A06" => null,
                            "A07" => null,
                            "A010" => null,
                            "A011" => null,
                            "A012" => null,
                            "A013" => null,
                            "A014" => null,
                            "A015" => null,
                            "A016" => null,
                            "A017" => null,
                            "A020" => null,
                            "A021" => null,
                            "A022" => null,
                            "A023" => null,
                            "A024" => null,
                            "A025" => null,
                            "A026" => null,
                            "A027" => null,
                            "A030" => null,
                            "A031" => null,
                            "A032" => null,
                            "A033" => null,
                            "A034" => null,
                            "A035" => null,
                            "A036" => null,
                            "A037" => null,
                            "A040" => null,
                            "A041" => null,
                            "A042" => null,
                            "A043" => null,
                            "A044" => null,
                            "A045" => null,
                            "A046" => null,
                            "A047" => null,
                            "A050" => null,
                            "A051" => null,
                            "A052" => null,
                            "A053" => null,
                            "A054" => null,
                            "A055" => null,
                            "A056" => null,
                            "A057" => null,
                            "A060" => null,
                            "A061" => null,
                            "A062" => null,
                            "A063" => null,
                            "A064" => self::SUCCEED,
                            "A065" => self::FAIL,
                        ];

                        const SUCCEED = "SUCCEED";
                        const FAIL = "FAIL";

                        /**
                         * @param string $code
                         */
                        public static function will_succeed($code) : bool {
                            // False positive TypeDoesNotContainType - string(SUCCEED) cannot be identical to null
                            // This seems to happen because the array has a lot of entries.
                            return (self::LOOKUP[strtoupper($code)] ?? null) === self::SUCCEED;
                        }
                    }',
            ],
            'keyOf' => [
                'code' => '<?php
                    class A {
                        const C = [
                            1 => "a",
                            2 => "b",
                            3 => "c"
                        ];

                        /**
                         * @param key-of<A::C> $i
                         */
                        public static function foo(int $i) : void {}
                    }

                    A::foo(1);
                    A::foo(2);
                    A::foo(3);',
            ],
            'constantDeclaredWithClassConstantWildcardTypeAcceptsItsValues' => [
                'code' => '<?php
                    class Foo
                    {
                        public const BAR_A = "a";
                        public const BAR_B = "b";

                        /** @var self::BAR_* */
                        public const ONE = self::BAR_A;

                        /** @var array<self::BAR_*, self::BAR_*> */
                        public const BARS = [
                            self::BAR_A => self::BAR_A,
                            self::BAR_B => self::BAR_B,
                        ];

                        /** @var Foo::BAR_* */
                        public const OTHER = "b";
                    }',
            ],
            'tooLongArrayInvalidConstantAssignmentValueFalsePositiveWithArray' => [
                'code' => '<?php
                    class TestInvalidConstantAssignmentValueFalsePositiveWithArray {
                        const LOOKUP = [
                            "00" => null,
                            "01" => null,
                            "02" => null,
                            "03" => null,
                            "04" => null,
                            "05" => null,
                            "06" => null,
                            "07" => null,
                            "08" => null,
                            "09" => null,
                            "10" => null,
                            "11" => null,
                            "12" => null,
                            "13" => null,
                            "14" => null,
                            "15" => null,
                            "16" => null,
                            "17" => null,
                            "18" => null,
                            "19" => null,
                            "20" => null,
                            "21" => null,
                            "22" => null,
                            "23" => null,
                            "24" => null,
                            "25" => null,
                            "26" => null,
                            "27" => null,
                            "28" => null,
                            "29" => null,
                            "30" => null,
                            "31" => null,
                            "32" => null,
                            "33" => null,
                            "34" => null,
                            "35" => null,
                            "36" => null,
                            "37" => null,
                            "38" => null,
                            "39" => null,
                            "40" => null,
                            "41" => null,
                            "42" => null,
                            "43" => null,
                            "44" => null,
                            "45" => null,
                            "46" => null,
                            "47" => null,
                            "48" => null,
                            "49" => null,
                            "50" => null,
                            "51" => null,
                            "52" => null,
                            "53" => null,
                            "54" => null,
                            "55" => null,
                            "56" => null,
                            "57" => null,
                            "58" => null,
                            "59" => null,
                            "60" => null,
                            "61" => null,
                            "62" => null,
                            "63" => null,
                            "64" => null,
                            "65" => null,
                            "66" => null,
                            "67" => null,
                            "68" => null,
                            "69" => null,
                            "70" => self::SUCCEED,
                            "71" => self::FAIL,
                            "72" => null,
                            "73" => null,
                            "74" => null,
                            "75" => null,
                            "76" => null,
                            "77" => null,
                            "78" => null,
                            "79" => null,
                            "80" => null,
                            "81" => null,
                            "82" => null,
                            "83" => null,
                            "84" => null,
                            "85" => null,
                            "86" => null,
                            "87" => null,
                            "88" => null,
                            "89" => null,
                            "90" => null,
                            "91" => null,
                            "92" => null,
                            "93" => null,
                            "94" => null,
                            "95" => null,
                            "96" => null,
                            "97" => null,
                            "98" => null,
                            "99" => null,
                            "100" => null,
                            "101" => null,
                        ];

                        const SUCCEED = "SUCCEED";
                        const FAIL = "FAIL";

                        public static function will_succeed(string $code) : bool {
                            // Seems to fail when the array has over 100+ entries, and at least one value references
                            // another constant from the same class (even nested)
                            return (self::LOOKUP[$code] ?? null) === self::SUCCEED;
                        }
                    }',
            ],
            'constantOfAnUnknownClassMayHaveTheDeclaredType' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public const INT = Missing::INT;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
            ],
            'arrayWithAnItemOfUnknownTypeMayHaveTheDeclaredType' => [
                'code' => '<?php
                    class A {
                        /** @var array<string, class-string> */
                        public const ITEM = ["a" => self::UNKNOWN, "b" => self::class];

                        /** @var non-empty-array<string, mixed> */
                        public const NON_EMPTY_OF_MIXED = ["a" => self::UNKNOWN];

                        /** @var non-empty-array<string, class-string> */
                        public const NON_EMPTY = ["a" => self::UNKNOWN];

                        /** @var array{m: class-string, n: non-empty-array<string, mixed>} */
                        public const NON_EMPTY_OF_MIXED_IN_SHAPE = ["m" => self::UNKNOWN, "n" => ["a" => self::UNKNOWN]];

                        /** @var iterable<string, class-string> */
                        public const ITERABLE = ["a" => self::UNKNOWN];

                        /** @var array{a: int, b: list<class-string>}|int */
                        public const SHAPE = ["a" => 1, "b" => [self::UNKNOWN]];
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedConstant'],
            ],
            'tooLongArrayInvalidConstantAssignmentValueFalsePositiveWithList' => [
                'code' => '<?php
                    class TestInvalidConstantAssignmentValueFalsePositiveWithList {
                        const LOOKUP = [
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            self::SUCCEED,
                            self::FAIL,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                            null,
                        ];

                        const SUCCEED = "SUCCEED";
                        const FAIL = "FAIL";

                        public static function will_succeed(int $code) : bool {
                            // Seems to fail when the array has over 100+ entries, and at least one value references
                            // another constant from the same class (even nested)
                            return (self::LOOKUP[$code] ?? null) === self::SUCCEED;
                        }
                    }',
            ],
            'valueOf' => [
                'code' => '<?php
                    class A {
                        const C = [
                            1 => "a",
                            2 => "b",
                            3 => "c"
                        ];

                        /**
                         * @param value-of<A::C> $j
                         */
                        public static function bar(string $j) : void {}
                    }

                    A::bar("a");
                    A::bar("b");
                    A::bar("c");',
            ],
            'valueOfDefault' => [
                'code' => '<?php
                    class A {
                        const C = [
                            1 => "a",
                            2 => "b",
                            3 => "c"
                        ];

                        /**
                         * @var value-of<self::C>
                         */
                        public $foo = "a";
                    }',
            ],
            'wildcardEnum' => [
                'code' => '<?php
                    class A {
                        const C_1 = 1;
                        const C_2 = 2;
                        const C_3 = 3;

                        /**
                         * @param self::C_* $i
                         */
                        public static function foo(int $i) : void {}
                    }

                    A::foo(1);
                    A::foo(2);
                    A::foo(3);',
            ],
            'intMaskWithSuppressedUndefinedGlobalConstantInPropertyType' => [
                'code' => '<?php
                    namespace App;

                    final class Holder {
                        /**
                         * @psalm-suppress UndefinedConstant
                         * @psalm-suppress InvalidPropertyAssignmentValue
                         * @var int-mask<NO_SUCH_CONSTANT>
                         */
                        public int $flags = 0;
                    }',
            ],
            'intMaskWithSuppressedUndefinedGlobalConstantInMethodParamType' => [
                'code' => '<?php
                    namespace App;

                    final class Encoder {
                        /**
                         * @psalm-suppress UndefinedConstant
                         * @param int-mask<NO_SUCH_CONSTANT> $flags
                         */
                        public function encode(int $flags): void {}
                    }',
            ],
            'suppressedUndefinedClassConstantInPropertyType' => [
                'code' => '<?php
                    namespace App;

                    final class Holder {
                        /**
                         * @psalm-suppress UndefinedConstant
                         * @psalm-suppress InvalidPropertyAssignmentValue
                         * @var self::NO_SUCH
                         */
                        public mixed $flag = 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'classConstantWildcardOfInheritedPrivateAndEnumConstants' => [
                'code' => '<?php
                    interface I {
                        public const I_A = 1;
                    }

                    abstract class P implements I {
                        protected const P_A = 2;
                    }

                    final class C extends P {
                        private const C_A = 3;

                        /**
                         * @param self::I_* $i
                         * @param self::P_* $p
                         * @param self::C_* $c
                         * @return array{1, 2, 3}
                         */
                        public function f(int $i, int $p, int $c): array {
                            return [$i, $p, $c];
                        }

                        public function g(): int {
                            return self::C_A;
                        }
                    }

                    enum E {
                        case CASE_A;
                    }

                    /** @param E::CASE_* $e */
                    function f(E $e): E {
                        return $e;
                    }

                    trait T {
                        /** @param self::T_* $t */
                        public function t(int $t): int {
                            return $t;
                        }
                    }

                    final class D {
                        use T;

                        private const T_A = 1;

                        public function u(): int {
                            return self::T_A;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classConstantWildcardOfStaticMatchingTheConstantsOfSubclasses' => [
                'code' => '<?php
                    interface HasKind {
                        /** @return static::KIND_* */
                        public function kind();
                    }

                    trait MakesLevel {
                        /** @param static::LEVEL_* $level */
                        public static function level($level): void {}
                    }

                    abstract class Named {
                        use MakesLevel;

                        /** @param static::TYPE_* $type */
                        public static function make($type): void {}
                    }

                    final class User extends Named {
                        public const TYPE_A = "a";
                        public const LEVEL_A = "a";
                    }

                    User::make("a");
                    User::level("a");',
            ],
            'constantOfAMissingClassGuardedOrSuppressed' => [
                'code' => '<?php
                    if (class_exists(\Missing::class)) {
                        /** @var \Missing::A $a */
                        $a = $_GET["a"];
                        /** @var \Missing::B_* $b */
                        $b = $_GET["b"];
                    }

                    /**
                     * @psalm-suppress UndefinedDocblockClass
                     * @param \Missing::A $a
                     */
                    function f($a): void {}',
            ],
            'globalConstantWildcard' => [
                'code' => '<?php
                    namespace Ns;

                    const MODE_READ = "r";
                    define("Ns\\MODE_WRITE", "w");

                    /**
                     * @param MODE_* $mode
                     * @param PHP_URL_* $component
                     * @return list{MODE_*, PHP_URL_*}
                     */
                    function f(string $mode, int $component): array {
                        return [$mode, $component];
                    }

                    /**
                     * @template TComponent of (-1|PHP_URL_*)
                     * @param TComponent $component
                     * @return (TComponent is -1 ? array<string, string> : string|null)
                     */
                    function parse(string $url, int $component = -1): array|string|null {
                        return $component === -1 ? [] : null;
                    }

                    $a = f(MODE_READ, PHP_URL_HOST);
                    $b = parse("https://example.com", PHP_URL_HOST);',
                'assertions' => [
                    '$a===' => "list{'r'|'w', 0|1|2|3|4|5|6|7}",
                    '$b===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'globalConstantWildcardAtStartOfName' => [
                'code' => '<?php
                    namespace Ns {
                        const C_SOME = "c";

                        /** @return list<*_SOME> */
                        function f(): array {
                            return [C_SOME];
                        }
                    }

                    namespace Ns\Sub {
                        const D_SOME = "d";
                    }

                    namespace {
                        const A_SOME = 1;
                        const B_SOME = 2;
                        const OTHER = 3;

                        /**
                         * @return list<*_SOME>
                         */
                        function f(): array {
                            return [A_SOME];
                        }

                        $a = f();
                        $b = Ns\f();
                    }',
                'assertions' => [
                    '$a===' => 'list<1|2>',
                    '$b===' => "list<'c'>",
                ],
            ],
            'globalConstantWildcardAtStartOfNameInTypeAlias' => [
                'code' => '<?php
                    const A_SOME = 1;
                    const B_SOME = 2;
                    const OTHER = 3;

                    /**
                     * @psalm-type Some = *_SOME
                     * @psalm-type SomeOnNextLine =
                     *     *_SOME
                     */
                    final class A {
                        /** @return list<Some> */
                        public static function f(): array {
                            return [A_SOME];
                        }

                        /** @return list<SomeOnNextLine> */
                        public static function g(): array {
                            return [B_SOME];
                        }
                    }

                    $a = A::f();
                    $b = A::g();',
                'assertions' => [
                    '$a===' => 'list<1|2>',
                    '$b===' => 'list<1|2>',
                ],
            ],
            'globalConstantsInDocblockTypes' => [
                'code' => '<?php
                    const SORT_OLDEST = 1;
                    const SORT_NEWEST = 2;
                    define("SORT_NAME", "name");

                    /**
                     * @param SORT_OLDEST|SORT_NEWEST $order
                     * @return list<SORT_OLDEST|SORT_NEWEST>
                     */
                    function sortPosts(int $order): array {
                        return [$order];
                    }

                    final class Query {
                        /** @var SORT_OLDEST|SORT_NAME */
                        public int|string $order = SORT_NAME;
                    }

                    $a = sortPosts(SORT_NEWEST);
                    $b = (new Query())->order;
                    /** @var array{order: ?SORT_NAME} */
                    $c = $GLOBALS["c"];',
                'assertions' => [
                    '$a===' => 'list<1|2>',
                    '$b===' => "'name'|1",
                    '$c===' => "array{order: 'name'|null}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'predefinedGlobalConstantsInDocblockType' => [
                'code' => '<?php
                    /** @param LOCK_SH|LOCK_EX $operation */
                    function lock(int $operation): int {
                        return $operation;
                    }

                    lock(LOCK_EX);',
            ],
            'globalConstantsInDocblockTypesOfANamespace' => [
                'code' => '<?php
                    namespace Lib\Order {
                        const NEWEST = 1;
                        const OLDEST = 2;
                    }

                    namespace {
                        const FALLBACK = 3;
                        const OVERRIDDEN = 4;
                        const OLDEST = 5;
                    }

                    namespace App {
                        use Lib\Order;
                        use const Lib\Order\OLDEST;

                        const OVERRIDDEN = 6;

                        /**
                         * @return array{Order\NEWEST, OLDEST, FALLBACK, OVERRIDDEN, \OVERRIDDEN, \OLDEST}
                         */
                        function f(): array {
                            return [1, 2, 3, 6, 4, 5];
                        }

                        $a = f();
                        /** @psalm-check-type-exact $a = list{1, 2, 3, 6, 4, 5} */
                    }',
            ],
            'globalConstantsNestedInDocblockTypes' => [
                'code' => '<?php
                    const MODE_READ = "r";
                    const MODE_WRITE = "w";
                    const MODES = ["read" => MODE_READ, "write" => MODE_WRITE];

                    /** @psalm-type Mode = MODE_READ|MODE_WRITE */
                    final class File {
                        /** @return Mode */
                        public function getMode(): string {
                            return MODE_READ;
                        }
                    }

                    /**
                     * @template T of MODE_READ|MODE_WRITE
                     * @param T $mode
                     * @return (T is MODE_READ ? int : string)
                     */
                    function open(string $mode): int|string {
                        return $mode === MODE_READ ? 1 : "";
                    }

                    /** @psalm-assert MODE_READ|MODE_WRITE $mode */
                    function assertMode(string $mode): void {
                        if ($mode !== MODE_READ && $mode !== MODE_WRITE) {
                            throw new Exception();
                        }
                    }

                    /** @return value-of<MODES> */
                    function getMode(): string {
                        return "w";
                    }

                    $a = (new File())->getMode();
                    $b = open(MODE_READ);
                    $c = open(MODE_WRITE);
                    $d = (string) getenv("MODE");
                    assertMode($d);
                    $e = getMode();',
                'assertions' => [
                    '$a===' => "'r'|'w'",
                    '$b===' => 'int',
                    '$c===' => 'string',
                    '$d===' => "'r'|'w'",
                    '$e===' => "'r'|'w'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'globalConstantsInClassTemplates' => [
                'code' => '<?php
                    const MODE_READ = "r";
                    const MODE_WRITE = "w";

                    /** @template T of MODE_READ|MODE_WRITE */
                    final class File {
                        /** @param T $mode */
                        public function __construct(public string $mode) {}
                    }

                    /** @template T of list<MODE_READ> */
                    final class Files {
                        /** @param T $modes */
                        public function __construct(public array $modes) {}
                    }

                    /** @template T of MODE_READ */
                    interface HasMode {
                        /** @return T */
                        public function getMode(): string;
                    }

                    /** @implements HasMode<MODE_READ> */
                    final class Reader implements HasMode {
                        public function getMode(): string {
                            return "r";
                        }
                    }

                    /** @template T of MODE_READ|MODE_WRITE */
                    abstract class Stream {
                        /** @param T $mode */
                        public function __construct(public string $mode) {}
                    }

                    /** @extends Stream<MODE_READ> */
                    final class ReadStream extends Stream {}

                    /** @param Stream<MODE_READ> $stream */
                    function read(Stream $stream): string {
                        return $stream->mode;
                    }

                    new Files(["r"]);
                    read(new ReadStream("r"));

                    $a = (new File("w"))->mode;
                    $b = (new Reader())->getMode();
                    $c = (new ReadStream("r"))->mode;',
                'assertions' => [
                    '$a===' => "'w'",
                    '$b===' => "'r'",
                    '$c===' => "'r'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'globalConstantWildcardInClassTemplateBound' => [
                'code' => '<?php
                    /** @template T of PHP_URL_* */
                    final class Component {
                        /** @param T $component */
                        public function __construct(public int $component) {}
                    }

                    $a = (new Component(PHP_URL_PORT))->component;',
                'assertions' => [
                    '$a===' => '2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'globalConstantsInConditionalReturnType' => [
                'code' => '<?php
                    /** @return ($n is INF ? "inf" : ($n is NAN ? "nan" : "number")) */
                    function describe(float $n): string {
                        return $n === INF ? "inf" : (is_nan($n) ? "nan" : "number");
                    }

                    $a = describe(INF);
                    $b = describe(NAN);
                    $c = describe(1.5);',
                'assertions' => [
                    '$a===' => "'inf'",
                    '$b===' => "'nan'",
                    '$c===' => "'number'",
                ],
            ],
            'callableTemplateNamedAsAnImportedConstant' => [
                'code' => '<?php
                    namespace Lib {
                        const T = 3;
                    }

                    namespace App {
                        use const Lib\T;

                        /** @param callable<T>(T):T $identity */
                        function f(callable $identity): string {
                            return $identity("a");
                        }
                    }',
            ],
            'classInDocblockTypeWinsOverTheGlobalConstantOfItsName' => [
                'code' => '<?php
                    namespace Lib {
                        const Order = 1;
                    }

                    namespace {
                        const Order = 2;
                        const Sort = 3;
                    }

                    namespace App {
                        use const Lib\Order;

                        final class Order {}
                        interface Sort {}

                        /** @param Order|Sort $order */
                        function f(object $order): void {}

                        f(new Order());
                    }',
            ],
            'wildcardEnumAnyConstant' => [
                'code' => '<?php
                    class A {
                        const C_1 = 1;
                        const C_2 = 2;
                        const C_3 = 3;
                        const D_4 = 4;

                        /**
                         * @param self::* $i
                         */
                        public static function foo(int $i) : void {}
                    }

                    A::foo(1);
                    A::foo(2);
                    A::foo(3);
                    A::foo(A::D_4);',
            ],
            'wildcardOfArrayConstants' => [
                'code' => '<?php
                    final class S {
                        const M_ONE = ["c" => 1];
                        const M_TWO = ["d" => 2];
                        const M_EMPTY = [];
                        const M_NAME = "name";

                        /** @return self::M_* */
                        public static function any(int $i): array|string {
                            return match ($i) {
                                1 => self::M_ONE,
                                2 => self::M_TWO,
                                3 => self::M_EMPTY,
                                default => self::M_NAME,
                            };
                        }
                    }

                    $any = S::any(1);
                ',
                'assertions' => [
                    '$any===' => "'name'|array<never, never>|array{c: 1}|array{d: 2}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'wildcardAtStartOfConstantName' => [
                'code' => '<?php
                    class A {
                        const A_REFERENCE = 1;
                        const B_REFERENCE = 2;
                        const OTHER = 3;

                        /**
                         * @param self::*_REFERENCE $i
                         */
                        public static function foo(int $i) : void {}
                    }

                    A::foo(A::A_REFERENCE);
                    A::foo(2);',
            ],
            'wildcardInMethodTemplateBoundResolvesDeclaringClass' => [
                'code' => '<?php
                    interface CI
                    {
                        public const REF_A = 1;
                        public const REF_B = 2;

                        /**
                         * @template B of self::REF_*
                         * @param B $invalidBehavior
                         */
                        public function get(int $invalidBehavior): void;
                    }
                    final class Kernel
                    {
                        public function f(CI $c): void
                        {
                            $c->get(2);
                            $c->get(CI::REF_B);
                        }
                    }',
            ],
            'wildcardInMethodTemplateBoundResolvesTraitUser' => [
                'code' => '<?php
                    trait T
                    {
                        /**
                         * @template B of self::REF_*
                         * @param B $b
                         */
                        public function get(int $b): void {}
                    }
                    final class UsesT
                    {
                        use T;

                        public const REF_A = 1;
                        public const REF_B = 2;
                    }
                    final class Caller
                    {
                        public const REF_Z = 9;

                        public function f(UsesT $u): void
                        {
                            $u->get(2);
                        }
                    }',
            ],
            'wildcardInMethodTemplateBoundResolvesStaticReceiver' => [
                'code' => '<?php
                    class Base
                    {
                        public const REF_A = 1;

                        /**
                         * @template B of static::REF_*
                         * @param B $b
                         */
                        public function g(int $b): void {}
                    }
                    final class Child extends Base
                    {
                        public const REF_B = 2;
                    }
                    final class Kernel2
                    {
                        public function f(Base $b, Child $c): void
                        {
                            $b->g(1);
                            $c->g(2);
                        }
                    }',
            ],
            'wildcardEnumAnyTemplateExtendConstant' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface AInterface
                    {
                        /**
                         * @param T $i
                         * @return T
                         */
                        public function foo($i);
                    }

                    /**
                     * @implements AInterface<A::*>
                     */
                    class A implements AInterface {
                        const C_1 = 1;
                        const C_2 = 2;
                        const C_3 = 3;
                        const D_4 = 4;

                        public function foo($i)
                        {
                            return $i;
                        }
                    }

                    $a = new A();
                    $a->foo(1);
                    $a->foo(2);
                    $a->foo(3);
                    $a->foo(A::D_4);',
            ],
            'wildcardVarAndReturn' => [
                'code' => '<?php
                    class Numbers {
                        public const ONE = 1;
                        public const TWO = 2;
                    }

                    class Number {
                        /**
                         * @var Numbers::*
                         */
                        private $number;

                        /**
                         * @param Numbers::* $number
                         */
                        public function __construct($number) {
                            $this->number = $number;
                        }

                        /**
                         * @return Numbers::*
                         */
                        public function get(): int {
                            return $this->number;
                        }
                    }',
            ],
            'lowercaseStringAccessClassConstant' => [
                'code' => '<?php
                    class A {
                        const C = [
                            "a" => 1,
                            "b" => 2,
                            "c" => 3
                        ];
                    }

                    /**
                     * @param lowercase-string $s
                     */
                    function foo(string $s, string $t) : void {
                        echo A::C[$t];
                        echo A::C[$s];
                    }',
            ],
            'getClassConstantOffset' => [
                'code' => '<?php
                    class C {
                        private const A = [ 0 => "string" ];
                        private const B = self::A[0];

                        public function foo(): string {
                            return self::B;
                        }
                    }',
            ],
            'bitwiseOrClassConstant' => [
                'code' => '<?php
                    class X {
                        public const A = 1;
                        public const B = 2;
                        public const C = self::A | self::B;
                    }

                    $c = X::C;',
                'assertions' => [
                    '$c' => 'int',
                ],
            ],
            'bitwiseAndClassConstant' => [
                'code' => '<?php
                    class X {
                        public const A = 1;
                        public const B = 2;
                        public const C = self::A & self::B;
                    }

                    $c = X::C;',
                'assertions' => [
                    '$c' => 'int',
                ],
            ],
            'bitwiseXorClassConstant' => [
                'code' => '<?php
                    class X {
                        public const A = 1;
                        public const B = 2;
                        public const C = self::A ^ self::B;
                    }

                    $c = X::C;',
                'assertions' => [
                    '$c' => 'int',
                ],
            ],
            'bitwiseNotClassConstant' => [
                'code' => '<?php
                    class X {
                        public const A = ~0;
                        public const B = ~"aa";
                    }

                    $a = X::A;
                    $b = X::B;',
                'assertions' => [
                    '$a' => 'int',
                    '$b' => 'string',
                ],
            ],
            'bitwiseNotClassConstantHasTheValueTheAnalysisGives' => [
                'code' => '<?php
                    final class X {
                        public const A = ~5;
                        public const B = ~4.0;
                        public const C = ~PHP_VERSION_ID;
                        public const D = [Later::FIVE, ~Later::FIVE, ~Later::VERSION, ~Later::DIR];
                        public const E = [Later::FIVE, ~null];
                    }
                    final class Later {
                        public const FIVE = 5;
                        public const VERSION = PHP_VERSION_ID;
                        public const DIR = __DIR__;
                    }

                    $a = X::A;
                    $b = X::B;
                    $c = X::C;
                    $d = X::D;
                    $e = X::E;',
                'assertions' => [
                    '$a===' => '-6',
                    '$b===' => '-5',
                    '$c===' => 'int<min, -2>',
                    '$d===' => 'list{5, -6, int<min, -2>, non-empty-string}',
                    '$e===' => 'list{5, mixed}',
                ],
                'ignored_issues' => ['InvalidOperand', 'MixedAssignment'],
            ],
            'classConstantArrayOffsetOfAUnionType' => [
                'code' => '<?php
                    final class X {
                        public const VALUE = Later::MAP[PHP_OS_FAMILY === "Windows" ? "w" : "u"];
                        public const OF_EITHER = Later::EITHER["k"];
                        public const NOT_ALWAYS_THERE = Later::OTHER["k"];
                    }
                    final class Later {
                        public const MAP = ["w" => 1, "u" => "x"];
                        public const EITHER = PHP_OS_FAMILY === "Windows" ? ["k" => 1] : ["k" => 2];
                        public const OTHER = PHP_OS_FAMILY === "Windows" ? ["k" => 1] : null;
                    }

                    $value = X::VALUE;
                    $of_either = X::OF_EITHER;
                    $not_always_there = X::NOT_ALWAYS_THERE;',
                'assertions' => [
                    '$value===' => "'x'|1",
                    '$of_either===' => '1|2',
                    '$not_always_there===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment', 'PossiblyNullArrayAccess'],
            ],
            'defaultReadingALaterConstantKeepsItsUnion' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return T
                     */
                    function f($x = Later::HALF) {
                        return $x;
                    }
                    final class Later {
                        public const HALF = PHP_OS_FAMILY === "Windows" ? 1 : null;
                    }

                    $half = f();',
                'assertions' => [
                    '$half===' => '1|null',
                ],
                // a default is no T of every call
                'ignored_issues' => ['InvalidParamDefault'],
            ],
            'booleanNotClassConstant' => [
                'code' => '<?php
                    class X {
                        public const A = !true;
                        public const B = !false;
                    }

                    $a = X::A;
                    $b = X::B;',
                'assertions' => [
                    '$a' => 'false',
                    '$b' => 'true',
                ],
            ],
            'booleanCastClassConstant' => [
                'code' => '<?php
                    class X {
                        public const A = (bool) 1;
                        public const B = (bool) "";
                    }

                    $a = X::A;
                    $b = X::B;',
                'assertions' => [
                    '$a' => 'true',
                    '$b' => 'false',
                ],
                'ignored_issues' => ['MissingClassConstType'],
                'php_version' => '8.5',
            ],
            'protectedClassConstantAccessibilitySameNameInChild' => [
                'code' => '<?php
                    class A {
                        /** @var int<1,max> */
                        protected const A = 1;

                        public static function test(): void {
                            echo B::A;
                        }
                    }

                    class B extends A {
                        protected const A = 2;
                    }

                    A::test();',
            ],
            'referenceClassConstantWithSelf' => [
                'code' => '<?php
                    abstract class A {
                        /** @var array<non-empty-string, non-empty-string> */
                        public const KEYS = [];
                        /** @var array<non-empty-string, non-empty-string> */
                        public const VALUES = [];
                    }

                    class B extends A {
                        public const VALUES = [\'there\' => self::KEYS[\'hi\']];
                        public const KEYS = [\'hi\' => CONSTANTS::THERE];
                    }

                    class CONSTANTS {
                        public const THERE = \'there\';
                    }

                    echo B::VALUES["there"];',
            ],
            'selfClassInTheTypeOfAConstantIsTheNameOfTheClass' => [
                'code' => '<?php
                    final class Node {
                        /** @var array<string, self::class> */
                        public const NAMES = ["node" => Node::class];
                    }',
            ],
            'internalConstWildcard' => [
                'code' => '<?php
                    /**
                     * @psalm-param \PDO::PARAM_* $type
                     */
                    function param(int $type): void {}',
            ],
            'templatedConstantInType' => [
                'code' => '<?php
                    /**
                     * @template T of (self::READ_UNCOMMITTED|self::READ_COMMITTED|self::REPEATABLE_READ|self::SERIALIZABLE)
                     */
                    final class TransactionIsolationLevel {
                        private const READ_UNCOMMITTED = \'read uncommitted\';
                        private const READ_COMMITTED = \'read committed\';
                        private const REPEATABLE_READ = \'repeatable read\';
                        private const SERIALIZABLE = \'serializable\';

                        /**
                         * @psalm-var T
                         */
                        private string $level;

                        /**
                         * @psalm-param T $level
                         */
                        private function __construct(string $level)
                        {
                            $this->level = $level;
                        }

                        /**
                         * @psalm-return self<self::READ_UNCOMMITTED>
                         */
                        public static function readUncommitted(): self
                        {
                            return new self(self::READ_UNCOMMITTED);
                        }

                        /**
                         * @psalm-return self<self::READ_COMMITTED>
                         */
                        public static function readCommitted(): self
                        {
                            return new self(self::READ_COMMITTED);
                        }

                        /**
                         * @psalm-return self<self::REPEATABLE_READ>
                         */
                        public static function repeatableRead(): self
                        {
                            return new self(self::REPEATABLE_READ);
                        }

                        /**
                         * @psalm-return self<self::SERIALIZABLE>
                         */
                        public static function serializable(): self
                        {
                            return new self(self::SERIALIZABLE);
                        }

                        /**
                         * @psalm-return T
                         */
                        public function toString(): string
                        {
                            return $this->level;
                        }
                    }',
            ],
            'dirAndFileInConstInitializersAreNonEmptyString' => [
                'code' => '<?php
                    class C {
                        const DIR = __DIR__;
                        const FILE = __FILE__;
                    }
                    $dir = C::DIR;
                    $file = C::FILE;
                ',
                'assertions' => [
                    '$dir===' => 'non-empty-string',
                    '$file===' => 'non-empty-string',
                ],
            ],
            'lineInConstInitializersIsInt' => [
                'code' => '<?php
                    class C {
                        const LINE = __LINE__;
                    }
                    $line = C::LINE;
                ',
                'assertions' => [
                    '$line' => 'int<1, max>',
                ],
            ],
            'classMethodTraitAndFunctionInConstInitializersAreStrings' => [
                'code' => '<?php
                    class C {
                        const CLS = __CLASS__;
                        const MTD = __METHOD__;
                        const TRT = __TRAIT__;
                        const FCN = __FUNCTION__;
                    }
                    $cls = C::CLS;
                    $mtd = C::MTD;
                    $trt = C::TRT;
                    $fcn = C::FCN;
                ',
                'assertions' => [
                    '$cls' => 'string',
                    '$mtd' => 'string',
                    '$trt' => 'string',
                    '$fcn' => 'string',
                ],
            ],
            'concatWithMagicInConstInitializersIsNoEmptyString' => [
                'code' => '<?php
                    class C {
                        const DIR = __DIR__ . " - dir";
                        const FILE = "file:" . __FILE__;
                    }
                    $dir = C::DIR;
                    $file = C::FILE;
                ',
                'assertions' => [
                    '$dir===' => 'non-empty-string',
                    '$file===' => 'non-empty-string',
                ],
            ],
            'nestedConcatOfAnotherClassConstantIsLiteral' => [
                'code' => '<?php
                    final class A {
                        const TYPE = "smm";
                    }
                    final class B {
                        const FEATURE = A::TYPE;
                        const DAYS = self::FEATURE . "_days";
                        const BONUS_DAYS = "bonus_" . self::FEATURE . "_days";
                        const BONUS_OF_DAYS = "bonus_" . self::DAYS;
                    }
                    $days = B::DAYS;
                    $bonus_days = B::BONUS_DAYS;
                    $bonus_of_days = B::BONUS_OF_DAYS;
                ',
                'assertions' => [
                    '$days===' => '\'smm_days\'',
                    '$bonus_days===' => '\'bonus_smm_days\'',
                    '$bonus_of_days===' => '\'bonus_smm_days\'',
                ],
            ],
            'constantsNestingTooDeepAreDefined' => [
                'code' => '<?php
                    final class A {
                        const FLAGS = B::N' . str_repeat(' | B::N', 300) . ';
                        const int TYPED = B::N' . str_repeat(' | B::N', 300) . ';
                        const QUERIES = [
                            "long" => B::Z' . str_repeat(' . "a"', 300) . ',
                            "short" => B::Z,
                        ];
                    }
                    final class B {
                        const N = 1;
                        const Z = "z";
                    }
                    /** @param int $flags */
                    function f($flags = B::N' . str_repeat(' | B::N', 300) . '): int { return $flags; }
                    f();
                    $typed = A::TYPED;
                    $long = A::QUERIES["long"];
                    $short = A::QUERIES["short"];
                    /** @psalm-suppress MixedAssignment */
                    $flags = A::FLAGS;
                ',
                'assertions' => [
                    '$typed===' => 'int',
                    '$long===' => 'non-empty-string',
                    '$short===' => '\'z\'',
                    '$flags===' => 'mixed',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'typedClassConstantOfUnknownValueIsOfItsNativeType' => [
                'code' => '<?php
                    final class A {
                        const ONE = 1;
                        const TWO = 2;
                        const int NATIVE = UNKNOWN;
                        /** @var self::ONE|self::TWO */
                        const int DOCUMENTED = UNKNOWN;
                    }
                    function takesInt(int $i): void {}
                    takesInt(A::DOCUMENTED);
                    $native = A::NATIVE;
                ',
                'assertions' => [
                    '$native===' => 'int',
                ],
                'ignored_issues' => ['UndefinedConstant'],
                'php_version' => '8.3',
            ],
            'concatOfAnotherClassConstantInAnArrayIsLiteral' => [
                'code' => '<?php
                    final class A {
                        const TYPE = "smm";
                    }
                    final class B {
                        const FEATURE = A::TYPE;
                        const BONUS = ["days" => "bonus_" . self::FEATURE . "_days"];
                        const NESTED = [["name" => A::TYPE . "_" . A::TYPE]];
                        const BY_KEY = [A::TYPE . "_key" => 1];
                    }
                    $bonus = B::BONUS;
                    $nested = B::NESTED;
                    $by_key = B::BY_KEY;
                ',
                'assertions' => [
                    '$bonus===' => 'array{days: \'bonus_smm_days\'}',
                    '$nested===' => 'list{array{name: \'smm_smm\'}}',
                    '$by_key===' => 'array{smm_key: 1}',
                ],
            ],
            'operationsOnConstantsOfAnotherClass' => [
                'code' => '<?php
                    final class B {
                        const MASK = A::ALL & ~A::TWO;
                        const MOD = A::ALL % 4;
                        const POW = A::TWO ** 3;
                        const POW_OF_ZERO = A::ZERO ** -1;
                        const NOT = !A::YES;
                        const NOT_NOT = !!A::ALL;
                        const NOT_UNKNOWN = [A::TWO => !A::DIR];
                        const AND = [A::TWO => A::YES && A::ALL];
                        const XOR = [A::TWO => A::YES xor A::ALL];
                        const ORDER = [A::TWO => A::TWO <=> 3];
                        const UNKNOWN_ORDER = [A::TWO => A::DIR <=> "a"];
                        const NULL_OR = A::NOTHING ?? A::TWO;
                        const TWO_OR = A::TWO ?? "unused";
                    }
                    final class A {
                        const ALL = 7;
                        const TWO = 2;
                        const ZERO = 0;
                        const YES = true;
                        const NOTHING = null;
                        const DIR = __DIR__ . "";
                    }
                    $mask = B::MASK;
                    $mod = B::MOD;
                    $pow = B::POW;
                    $pow_of_zero = B::POW_OF_ZERO;
                    $not = B::NOT;
                    $not_not = B::NOT_NOT;
                    $not_unknown = B::NOT_UNKNOWN;
                    $and = B::AND;
                    $xor = B::XOR;
                    $order = B::ORDER;
                    $unknown_order = B::UNKNOWN_ORDER;
                    $null_or = B::NULL_OR;
                    $two_or = B::TWO_OR;
                ',
                'assertions' => [
                    '$mask===' => '5',
                    '$mod===' => '3',
                    '$pow===' => '8',
                    '$pow_of_zero===' => 'float',
                    '$not===' => 'false',
                    '$not_not===' => 'true',
                    '$not_unknown===' => 'array{2: bool}',
                    '$and===' => 'array{2: true}',
                    '$xor===' => 'array{2: bool}',
                    '$order===' => 'array{2: -1}',
                    '$unknown_order===' => 'array{2: -1|0|1}',
                    '$null_or===' => '2',
                    '$two_or===' => '2',
                ],
                'ignored_issues' => [
                    'DeprecatedSyntax',
                    'RedundantCondition',
                    'TypeDoesNotContainNull',
                    'TypeDoesNotContainType',
                ],
            ],
            'operationsOnConstantsOfAnotherClassInAnEnumCase' => [
                'code' => '<?php
                    enum E: int {
                        case M = A::ALL & ~A::TWO;
                    }
                    final class B {
                        const M = E::M->value;
                        const NAME = E::M->name;
                    }
                    final class A {
                        const ALL = 7;
                        const TWO = 2;
                    }
                    /** @return 5 */
                    function f(): int {
                        return E::M->value;
                    }
                    $m = B::M;
                    $name = B::NAME;
                ',
                'assertions' => [
                    '$m===' => '5',
                    '$name===' => "'M'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'operandNotEvaluatedMayReferToTheConstant' => [
                'code' => '<?php
                    final class C {
                        const AND = [A::K => A::OFF && A::AND];
                        const OR = [A::K => A::ONE || A::OR];
                        const COALESCE = [A::K => A::ONE ?? A::COALESCE];
                    }
                    final class A {
                        const K = "k";
                        const ONE = 1;
                        const OFF = false;
                        const AND = C::AND;
                        const OR = C::OR;
                        const COALESCE = C::COALESCE;
                    }
                    $and = C::AND;
                    $or = C::OR;
                    $coalesce = C::COALESCE;
                ',
                'assertions' => [
                    '$and===' => 'array{k: false}',
                    '$or===' => 'array{k: true}',
                    '$coalesce===' => 'array{k: 1}',
                ],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull', 'TypeDoesNotContainType'],
            ],
            'coalesceOfANullableConstantOfAnotherClass' => [
                'code' => '<?php
                    final class B {
                        const X = A::LIMIT ?? 10;
                    }
                    final class A {
                        const LIMIT = PHP_VERSION_ID > 80000 ? null : 3;
                    }
                    $x = B::X;
                ',
                'assertions' => [
                    '$x===' => '3|10',
                ],
            ],
            'operationsNextToAMagicConstantKeepTheirTypes' => [
                'code' => '<?php
                    final class A {
                        const DIR = __DIR__ . "/x";
                        const SUM = [__DIR__ . "/x", PHP_VERSION_ID + 1, __LINE__ + 1];
                        const PRODUCT = [__DIR__ . "/x", PHP_VERSION_ID * 2, -PHP_VERSION_ID];
                        const QUOTIENT = [__DIR__ . "/x", PHP_VERSION_ID / 2];
                        const POW = [__DIR__ . "/x", PHP_VERSION_ID ** 2];
                        const BITS = [__DIR__ . "/x", ~"a", ~PHP_VERSION_ID];
                        const NOT = [__DIR__ . "/x", !PHP_VERSION_ID];
                    }
                    $dir = A::DIR;
                    $sum = A::SUM;
                    $product = A::PRODUCT;
                    $quotient = A::QUOTIENT;
                    $pow = A::POW;
                    $bits = A::BITS;
                    $not = A::NOT;
                ',
                'assertions' => [
                    '$dir===' => 'non-empty-string',
                    '$sum===' => 'list{non-empty-string, int<2, max>, int<2, max>}',
                    '$product===' => 'list{non-empty-string, int<2, max>, int<min, -1>}',
                    '$quotient===' => 'list{non-empty-string, float|int}',
                    '$pow===' => 'list{non-empty-string, int<1, max>}',
                    '$bits===' => "list{non-empty-string, '\x9e', int<min, -2>}",
                    '$not===' => 'list{non-empty-string, false}',
                ],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainType'],
            ],
            'magicConstantsNextToAConstantOfAnotherClass' => [
                'code' => '<?php
                    namespace App;

                    final class B {
                        const FILES = [
                            A::NAME => __DIR__ . "/a.php",
                            "dir" => __DIR__,
                            "file" => __FILE__,
                            "line" => __LINE__,
                            "class" => __CLASS__,
                            "namespace" => __NAMESPACE__,
                        ];
                    }
                    final class A {
                        const NAME = "a";
                    }
                    $files = B::FILES;
                ',
                'assertions' => [
                    '$files===' => "array{a: non-empty-string, class: string, dir: non-empty-string, "
                        . "file: non-empty-string, line: int<1, max>, namespace: 'App'}",
                ],
            ],
            'itemAfterAKeyOfUnknownValueHasAnIntKey' => [
                'code' => '<?php
                    final class B {
                        const ITEMS = ["" . UNKNOWN_KEY => 1, "b"];
                    }
                    $items = B::ITEMS;
                ',
                'assertions' => [
                    '$items===' => 'non-empty-array<int<0, max>|string, \'b\'|1>',
                ],
                'ignored_issues' => ['UndefinedConstant'],
            ],
            'nestedConcatOfAnUnknownConstantIsNonEmpty' => [
                'code' => '<?php
                    final class B {
                        const BONUS_DAYS = "bonus_" . UNKNOWN_FEATURE . "_days";
                    }
                    $bonus_days = B::BONUS_DAYS;
                ',
                'assertions' => [
                    '$bonus_days===' => 'non-empty-string',
                ],
                'ignored_issues' => ['UndefinedConstant'],
            ],
            'noCrashWithStaticInDocblock' => [
                'code' => '<?php
                    class Test {
                        const CONST1 = 1;

                        public function test(): void
                        {
                            /** @var static::CONST1 */
                            $a = static::CONST1;
                        }
                    }',
            ],
            'FuncAndMethInAllContexts' => [
                'code' => '<?php
                    /** @return \'getMethInFunc\' */
                    function getMethInFunc(): string{
                        return __METHOD__;
                    }

                    /** @return \'getFuncInFunc\' */
                    function getFuncInFunc(): string{
                        return __FUNCTION__;
                    }

                    class A{
                        /** @return \'A::getMethInMeth\' */
                        function getMethInMeth(): string{
                            return __METHOD__;
                        }

                        /** @return \'getFuncInMeth\' */
                        function getFuncInMeth(): string{
                            return __FUNCTION__;
                        }
                    }',
            ],
            'functionAndMethodConstantsKeepTheCaseOfAMagicMethod' => [
                'code' => '<?php
                    class A {
                        /** @return "__TOSTRING" */
                        public function __TOSTRING(): string {
                            return __FUNCTION__;
                        }
                    }

                    class B {
                        /** @return "B::__ToString" */
                        public function __ToString(): string {
                            return __METHOD__;
                        }
                    }',
            ],
            'arrayUnpack' => [
                'code' => '<?php
                    class C {
                        const A = [...[...[1]], ...[2]];
                    }
                    $arr = C::A;
                ',
                'assertions' => [
                    '$arr===' => 'list{1, 2}',
                ],
            ],
            'keysInUnpackedArrayAreReset' => [
                'code' => '<?php
                    class C {
                        const A = [...[11 => 2]];
                    }
                    $arr = C::A;
                ',
                'assertions' => [
                    '$arr===' => 'list{2}',
                ],
            ],
            'arrayKeysSequenceContinuesAfterExplicitIntKey' => [
                'code' => '<?php
                    class C {
                        const A = [5 => "a", "z", 10 => "aa", "zz"];
                    }
                    $arr = C::A;
                ',
                'assertions' => [
                    '$arr===' => "array{10: 'aa', 11: 'zz', 5: 'a', 6: 'z'}",
                ],
            ],
            'arrayKeysSequenceContinuesAfterNonIntKey' => [
                'code' => '<?php
                    class C {
                        const A = [5 => "a", "zz" => "z", "aa"];
                    }
                    $arr = C::A;
                ',
                'assertions' => [
                    '$arr===' => "array{5: 'a', 6: 'aa', zz: 'z'}",
                ],
            ],
            'unresolvedConstWithUnaryMinus' => [
                'code' => '<?php
                    const K = 5;

                    abstract class C6 {

                      public const M = [
                        1 => -1,
                        K => 6,
                      ];

                      /**
                       * @param int $k
                       */
                      public static function f(int $k): void {
                          $a = self::M;
                          print_r($a);
                      }

                    }',
            ],
            'negatedIntMinInClassConstant' => [
                'code' => '<?php
                    final class A {
                        public const MIN = -9223372036854775807 - 1;
                        public const ABS = -self::MIN;
                    }
                    $abs = A::ABS;',
                'assertions' => [
                    '$abs' => 'float',
                ],
            ],
            'negatedIntMinInGlobalConstant' => [
                'code' => '<?php
                    const X = -(1 << 63);
                    $x = X;',
                'assertions' => [
                    '$x' => 'float',
                ],
            ],
            'negatedIntMinInParamDefault' => [
                'code' => '<?php
                    function f(float $max = -(-9223372036854775807 - 1)): float {
                        return $max;
                    }',
            ],
            'negatedIntInClassConstantStaysInt' => [
                'code' => '<?php
                    final class A {
                        public const MAX = 9223372036854775807;
                        public const NEG = -self::MAX;
                    }
                    $neg = A::NEG;',
                'assertions' => [
                    '$neg===' => '-9223372036854775807',
                ],
            ],
            'negatedPhpIntMinInClassConstantMayBeAFloat' => [
                'code' => '<?php
                    final class C {
                        public const M = PHP_INT_MIN;
                        public const N = -self::M;
                    }

                    function f(): int {
                        $n = C::N;
                        if (is_float($n)) {
                            return 0;
                        }
                        return $n;
                    }',
            ],
            'negatedIntRangeInClassConstantIsNegated' => [
                'code' => '<?php
                    final class A {
                        public const MAX = PHP_INT_MAX;
                        public const NEG = -self::MAX;
                        public const POS = -self::NEG;
                        public const PLUS = +self::NEG;
                    }
                    $neg = A::NEG;
                    $pos = A::POS;
                    $plus = A::PLUS;',
                'assertions' => [
                    '$neg===' => 'int<min, -2147483647>',
                    '$pos===' => 'int<2147483647, max>',
                    '$plus===' => 'int<min, -2147483647>',
                ],
            ],
            'overflowingOperationInClassConstantMayBeAFloat' => [
                'code' => '<?php
                    final class A {
                        public const CHAIN = self::COPY;
                        public const COPY = self::ADD;
                        public const ADD = PHP_INT_MAX + 1;
                        public const SUB = PHP_INT_MIN - 1;
                        public const MUL = PHP_INT_MAX * 2;
                        public const POW = PHP_INT_MAX ** 2;
                        public const int|float TYPED = PHP_INT_MAX + 1;
                    }

                    final class B {
                        public const COPY = A::ADD;
                    }

                    function copiedFromAnotherClass(): int {
                        $a = B::COPY;
                        if (is_float($a)) {
                            return 0;
                        }
                        return $a;
                    }

                    function add(): int {
                        $a = A::ADD;
                        if (is_float($a)) {
                            return 0;
                        }
                        return $a;
                    }

                    function sub(): int {
                        $a = A::SUB;
                        if (is_float($a)) {
                            return 0;
                        }
                        return $a;
                    }

                    function mul(): int {
                        $a = A::MUL;
                        if (is_float($a)) {
                            return 0;
                        }
                        return $a;
                    }

                    function power(): int {
                        $a = A::POW;
                        if (is_float($a)) {
                            return 0;
                        }
                        return $a;
                    }

                    function copied(): int {
                        $a = A::COPY;
                        if (is_float($a)) {
                            return 0;
                        }
                        return $a;
                    }

                    function copiedFromACopy(): int {
                        $a = A::CHAIN;
                        if (is_float($a)) {
                            return 0;
                        }
                        return $a;
                    }

                    function typed(): int {
                        $a = A::TYPED;
                        if (is_float($a)) {
                            return 0;
                        }
                        return $a;
                    }

                    function cast(): int {
                        return (int) A::ADD;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'classConstantCopyingAConstantOfAUnionTypeKeepsTheUnion' => [
                'code' => '<?php
                    final class Size {
                        public const TOTAL = 100;
                        public const HALF = self::TOTAL / 2;
                        public const NAMES = ["half" => self::HALF];
                        public const SIGN = PHP_INT_SIZE <=> 4;
                    }

                    final class Layout {
                        public const COLUMN = Size::HALF;
                        public const COLUMNS = [Size::HALF, Size::TOTAL];
                        public const PICKED = true ? Size::HALF : 0;
                        public const OFFSET = Size::NAMES["half"];
                        public const NEXT = Size::SIGN + 1;
                    }

                    $column = Layout::COLUMN;
                    $columns = Layout::COLUMNS;
                    $picked = Layout::PICKED;
                    $offset = Layout::OFFSET;
                    $next = Layout::NEXT;',
                'assertions' => [
                    '$column===' => 'float|int',
                    '$columns===' => 'list{float|int, 100}',
                    '$picked===' => 'float|int',
                    '$offset===' => 'float|int',
                    '$next===' => '0|1|2',
                ],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'overflowingOperationInInheritedClassConstantMayBeAFloat' => [
                'code' => '<?php
                    interface I {
                        public const ADD = PHP_INT_MAX + 1;
                    }

                    trait T {
                        public const MUL = PHP_INT_MAX * 2;

                        public function fromTrait(): int {
                            $a = self::MUL;
                            if (is_float($a)) {
                                return 0;
                            }
                            return $a;
                        }
                    }

                    class P {
                        public const SUB = PHP_INT_MIN - 1;
                    }

                    final class A extends P implements I {
                        use T;

                        public function fromInterface(): int {
                            $a = self::ADD;
                            if (is_float($a)) {
                                return 0;
                            }
                            return $a;
                        }

                        public function fromParent(): int {
                            $a = parent::SUB;
                            if (is_float($a)) {
                                return 0;
                            }
                            return $a;
                        }
                    }

                    function fromOutside(): int {
                        $a = A::SUB;
                        if (is_float($a)) {
                            return 0;
                        }
                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'classConstantReferencingEnumCase' => [
                'code' => '<?php
                    enum E {
                        case Z;
                    }
                    class C {
                        public const CC = E::Z;
                    }
                    $c = C::CC;
                ',
                'assertions' => [
                    '$c===' => 'enum(E::Z)',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classConstantArrayWithEnumCaseKey' => [
                'code' => '<?php
                    enum E {
                        case K1;
                        case K2;
                    }
                    enum BEI: int {
                        case K3 = 1;
                        case K4 = 2;
                    }
                    enum BES: string {
                        case K5 = "a";
                        case K6 = "b";
                    }
                    class A {
                        public const C = [
                            BEI::K3->value => "e",
                            BEI::K4->value => 5,
                            E::K1->name => "c",
                            E::K2->name => 3,
                            BEI::K3->name => "d",
                            BEI::K4->name => 4,
                            BES::K5->name => "f",
                            BES::K6->name => 6,
                            BES::K5->value => "g",
                            BES::K6->value => 7,
                        ];
                    }
                    $c = A::C;
                ',
                'assertions' => [
                    '$c===' => "array{1: 'e', 2: 5, K1: 'c', K2: 3, K3: 'd', K4: 4, K5: 'f', K6: 6, a: 'g', b: 7}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'classConstantArrayWithEnumCaseKeyEnumDefinedAfterClass' => [
                'code' => '<?php
                    class A {
                        public const C = [
                            BEI::K3->value => "e",
                            BEI::K4->value => 5,
                            E::K1->name => "c",
                            E::K2->name => 3,
                            BEI::K3->name => "d",
                            BEI::K4->name => 4,
                            BES::K5->name => "f",
                            BES::K6->name => 6,
                            BES::K5->value => "g",
                            BES::K6->value => 7,
                        ];
                    }
                    enum E {
                        case K1;
                        case K2;
                    }
                    enum BEI: int {
                        case K3 = 1;
                        case K4 = 2;
                    }
                    enum BES: string {
                        case K5 = "a";
                        case K6 = "b";
                    }
                    $c = A::C;
                ',
                'assertions' => [
                    '$c===' => "array{1: 'e', 2: 5, K1: 'c', K2: 3, K3: 'd', K4: 4, K5: 'f', K6: 6, a: 'g', b: 7}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'classConstantArrayWithEnumCaseKeyNamespaced' => [
                'code' => '<?php
                    namespace OtherNamespace;
                    enum E: int {
                        case K1 = 1;
                        case K2 = 2;
                    }

                    namespace UsedNamespace;
                    enum E: int {
                        case K3 = 3;
                        case K4 = 4;
                    }

                    namespace AliasedNamespace;
                    enum E: int {
                        case K5 = 5;
                        case K6 = 6;
                    }

                    namespace SameNamespace;
                    use UsedNamespace\E;
                    use AliasedNamespace\E as E2;

                    enum E3: int {
                        case K7 = 7;
                        case K8 = 8;
                    }
                    class A {
                        public const C = [
                            \OtherNamespace\E::K1->name => "a",
                            \OtherNamespace\E::K2->name => 10,
                            \OtherNamespace\E::K1->value => "b",
                            \OtherNamespace\E::K2->value => 11,
                            E::K3->name => "c",
                            E::K4->name => 12,
                            E::K3->value => "d",
                            E::K4->value => 13,
                            E2::K5->name => "e",
                            E2::K6->name => 14,
                            E2::K5->value => "f",
                            E2::K6->value => 15,
                            E3::K7->name => "g",
                            E3::K8->name => 16,
                            E3::K7->value => "h",
                            E3::K8->value => 17,
                        ];
                    }
                    $c = A::C;
                ',
                'assertions' => [
                    '$c===' => "array{1: 'b', 2: 11, 3: 'd', 4: 13, 5: 'f', 6: 15, 7: 'h', 8: 17, K1: 'a', K2: 10, K3: 'c', K4: 12, K5: 'e', K6: 14, K7: 'g', K8: 16}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'classConstantArrayWithEnumCaseKeyDirectAccess' => [
                'code' => '<?php
                    enum E {
                        case K1;
                        case K2;
                    }
                    enum BEI: int {
                        case K3 = 1;
                        case K4 = 2;
                    }
                    enum BES: string {
                        case K5 = "a";
                        case K6 = "b";
                    }
                    class A {
                        public const C = [
                            E::K1->name => "c",
                            E::K2->name => 3,
                            BEI::K3->name => "d",
                            BEI::K4->name => 4,
                            BEI::K3->value => "e",
                            BEI::K4->value => 5,
                            BES::K5->name => "f",
                            BES::K6->name => 6,
                            BES::K5->value => "g",
                            BES::K6->value => 7,
                        ];
                    }
                    $a = A::C[E::K1->name];
                    $b = A::C[E::K2->name];
                    $c = A::C[BEI::K3->name];
                    $d = A::C[BEI::K4->name];
                    $e = A::C[BEI::K3->value];
                    $f = A::C[BEI::K4->value];
                    $g = A::C[BES::K5->name];
                    $h = A::C[BES::K6->name];
                    $i = A::C[BES::K5->value];
                    $j = A::C[BES::K6->value];
                    $k = A::C["K1"];
                    $l = A::C["K2"];
                    $m = A::C["K3"];
                    $n = A::C["K4"];
                    $o = A::C[1];
                    $p = A::C[2];
                    $q = A::C["K5"];
                    $r = A::C["K6"];
                    $s = A::C["a"];
                    $t = A::C["b"];
                ',
                'assertions' => [
                    '$a===' => "'c'",
                    '$b===' => '3',
                    '$c===' => "'d'",
                    '$d===' => '4',
                    '$e===' => "'e'",
                    '$f===' => '5',
                    '$g===' => "'f'",
                    '$h===' => '6',
                    '$i===' => "'g'",
                    '$j===' => '7',
                    '$k===' => "'c'",
                    '$l===' => '3',
                    '$m===' => "'d'",
                    '$n===' => '4',
                    '$o===' => "'e'",
                    '$p===' => '5',
                    '$q===' => "'f'",
                    '$r===' => '6',
                    '$s===' => "'g'",
                    '$t===' => '7',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'classConstantNestedArrayWithEnumCaseKey' => [
                'code' => '<?php
                    enum E: string {
                        case K1 = "a";
                        case K2 = "b";
                        case K3 = "c";
                        case K4 = "d";
                        case K5 = "e";
                        case K6 = "f";
                        case K7 = "g";
                    }
                    class A {
                        public const C = [
                            E::K1->name => [
                                E::K2->name => [
                                    E::K3->name => "h",
                                    E::K4->name => "i",
                                ],
                                E::K5->name => [
                                    E::K6->name => "j",
                                    E::K7->name => "k",
                                ],
                            ],
                            E::K1->value => [
                                E::K2->value => [
                                    E::K3->value => "l",
                                    E::K4->value => "m",
                                ],
                                E::K5->value => [
                                    E::K6->value => "n",
                                    E::K7->value => "o",
                                ],
                            ]
                        ];
                    }
                    $c = A::C;
                ',
                'assertions' => [
                    '$c===' => "array{K1: array{K2: array{K3: 'h', K4: 'i'}, K5: array{K6: 'j', K7: 'k'}}, a: array{b: array{c: 'l', d: 'm'}, e: array{f: 'n', g: 'o'}}}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'constantArrayWithEnumCaseKey' => [
                'code' => '<?php
                    enum E {
                        case K1;
                        case K2;
                    }
                    enum BEI: int {
                        case K3 = 1;
                        case K4 = 2;
                    }
                    enum BES: string {
                        case K5 = "a";
                        case K6 = "b";
                    }
                    const C = [
                        E::K1->name => "c",
                        E::K2->name => 3,
                        BEI::K3->name => "d",
                        BEI::K4->name => 4,
                        BEI::K3->value => "e",
                        BEI::K4->value => 5,
                        BES::K5->name => "f",
                        BES::K6->name => 6,
                        BES::K5->value => "g",
                        BES::K6->value => 7,
                    ];
                    $a = C[E::K1->name];
                    $b = C[E::K2->name];
                    $c = C[BEI::K3->name];
                    $d = C[BEI::K4->name];
                    $e = C[BEI::K3->value];
                    $f = C[BEI::K4->value];
                    $g = C[BES::K5->name];
                    $h = C[BES::K6->name];
                    $i = C[BES::K5->value];
                    $j = C[BES::K6->value];
                    $k = C["K1"];
                    $l = C["K2"];
                    $m = C["K3"];
                    $n = C["K4"];
                    $o = C[1];
                    $p = C[2];
                    $q = C["K5"];
                    $r = C["K6"];
                    $s = C["a"];
                    $t = C["b"];
                ',
                'assertions' => [
                    '$a===' => "'c'",
                    '$b===' => '3',
                    '$c===' => "'d'",
                    '$d===' => '4',
                    '$e===' => "'e'",
                    '$f===' => '5',
                    '$g===' => "'f'",
                    '$h===' => '6',
                    '$i===' => "'g'",
                    '$j===' => '7',
                    '$k===' => "'c'",
                    '$l===' => '3',
                    '$m===' => "'d'",
                    '$n===' => '4',
                    '$o===' => "'e'",
                    '$p===' => '5',
                    '$q===' => "'f'",
                    '$r===' => '6',
                    '$s===' => "'g'",
                    '$t===' => '7',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'constantEnumSelfReference' => [
                'code' => '<?php
                    enum Bar: string {
                        case A = "a";
                        case B = "b";
                        public const STR = self::A->value . self::B->value;
                    }

                    class Foo {
                        public const CONCAT_STR = "a" . Bar::STR . "e";
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'classConstWithParamOut' => [
                'code' => '<?php

                    class Reconciler
                    {
                        public const RECONCILIATION_OK = 0;
                        public const RECONCILIATION_EMPTY = 1;

                        public static function reconcileKeyedTypes(): void
                        {

                            $failed_reconciliation = 0;

                            self::boo($failed_reconciliation);

                            if ($failed_reconciliation === self::RECONCILIATION_EMPTY) {
                                echo "ici";
                            }
                        }

                        /** @param-out Reconciler::RECONCILIATION_* $f */
                        public static function boo(
                            ?int &$f = self::RECONCILIATION_OK
                        ): void {
                            $f = self::RECONCILIATION_EMPTY;
                        }
                    }
                    Reconciler::reconcileKeyedTypes();
                ',
            ],
            'selfConstUsesInferredType' => [
                'code' => '<?php
                    class Foo
                    {
                        /** @var string */
                        public const BAR = "bar";

                        /**
                         * @return "bar"
                         */
                        public function bar(): string
                        {
                            return self::BAR;
                        }
                    }
                ',
            ],
            'typedClassConst' => [
                'code' => '<?php
                    class Foo
                    {
                        /** @var string */
                        public const BAR = "bar";

                        public function bar(): string
                        {
                            return static::BAR;
                        }
                    }
                ',
            ],
            'classConstSuppress' => [
                'code' => '<?php
                    class Foo
                    {
                        /**
                         * @psalm-suppress InvalidConstantAssignmentValue
                         *
                         * @var int
                         */
                        public const BAR = "bar";
                    }
                ',
            ],
            'spreadEmptyArray' => [
                'code' => '<?php
                    class A {
                        public const ARR = [];
                    }

                    /** @param array<never, never> $arg */
                    function foo(array $arg): void {}
                    foo([...A::ARR]);
                ',
            ],
            'classConstCovariant' => [
                'code' => '<?php
                    abstract class A {
                        /** @var string */
                        public const COVARIANT = "";

                        /** @var string */
                        public const INVARIANT = "";
                    }

                    abstract class B extends A {}

                    abstract class C extends B {
                        /** @var non-empty-string */
                        public const COVARIANT = "foo";

                        /** @var string */
                        public const INVARIANT = "";
                    }
                ',
            ],
            'overrideClassConstFromInterface' => [
                'code' => '<?php
                    interface Foo
                    {
                        /** @var non-empty-string */
                        public const BAR="baz";
                    }

                    interface Bar extends Foo {}

                    class Baz implements Bar
                    {
                        /** @var non-empty-string */
                        public const BAR="foobar";
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inheritedConstDoesNotOverride' => [
                'code' => '<?php
                    interface Foo
                    {
                        public const BAR="baz";
                    }

                    interface Bar extends Foo {}
                ',
            ],
            'classConstsUsingFutureFloatDeclarationWithMultipleLevels' => [
                'code' => '<?php
                    class Foo {
                        public const BAZ = self::BAR + 1.0;
                        public const BAR = self::FOO + 1.0;
                        public const FOO = 1.0;
                    }
                ',
            ],
            'finalConst' => [
                'code' => '<?php
                    class Foo
                    {
                        final public const BAR="baz";
                    }

                    class Baz extends Foo
                    {
                    }

                    $a = Baz::BAR;
                ',
                'assertions' => [
                    '$a===' => "'baz'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'finalConstInterface' => [
                'code' => '<?php
                    interface Foo
                    {
                        final public const BAR="baz";
                    }

                    class Baz implements Foo
                    {
                    }

                    $a = Baz::BAR;
                ',
                'assertions' => [
                    '$a===' => "'baz'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constantTypeRespectsLiteralStringLimit' => [
                'code' => <<<'PHP'
                    <?php

                    class A {
                        const T = 'TEXT';
                    }

                    class B
                    {
                        const ARRAY = [
                            'a' => A::T,
                            'b' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
                        ];
                    }
                    $z = B::ARRAY['b'];
                    PHP,
            ],
            'maxIntegerInArrayKey' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        // PHP_INT_MAX
                        public const S = ['9223372036854775807' => 1];
                        public const I = [9223372036854775807 => 1];

                        // PHP_INT_MAX + 1
                        public const SO = ['9223372036854775808' => 1];
                    }
                    $s = A::S;
                    $i = A::I;
                    $so = A::SO;
                    PHP,
                'assertions' => [
                    '$s===' => 'array{9223372036854775807: 1}',
                    '$i===' => 'array{9223372036854775807: 1}',
                    '$so===' => "array{'9223372036854775808': 1}",
                ],
            ],
            'autoincrementAlmostOverflow' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        public const I = [
                            9223372036854775806 => 0,
                            1, // expected key = PHP_INT_MAX
                        ];
                    }
                    $s = A::I;
                    PHP,
                'assertions' => [
                    '$s===' => 'array{9223372036854775806: 0, 9223372036854775807: 1}',
                ],
            ],
            'inheritedConstantIsNotAmbiguous' => [
                'code' => <<<'PHP'
                    <?php
                    interface MainInterface {
                        public const TEST = 'test';
                    }

                    interface FooInterface extends MainInterface {}
                    interface BarInterface extends MainInterface {}

                    class FooBar implements FooInterface, BarInterface {}
                    PHP,
            ],
            'constantDeclaredAgainByTheClassIsNotAmbiguous' => [
                'code' => '<?php
                    interface A { const X = 1; }
                    interface B { const X = 2; }
                    class P { const X = 3; }
                    trait T { const X = 4; }

                    class OfInterfaces implements A, B { const X = 5; }
                    class OfAParent extends P implements A { const X = 5; }
                    class OfATrait implements A, B { use T; }
                    interface OfAnInterface extends A, B { const X = 5; }',
                'assertions' => [],
                'ignored_issues' => ['InvalidClassConstantType'],
                'php_version' => '8.2',
            ],
            'circularOverride' => [
                'code' => '<?php
                    class Base {
                        /** @var int */
                        public const X = 1;
                    }

                    final class Child extends Base {
                        public const X = self::X;
                    }',
                'assertions' => [],
                'ignored_issues' => ['CircularReference'],
                'php_version' => '8.1',
            ],
            'overrideOfACircularConstant' => [
                'code' => '<?php
                    class Base {
                        public const X = self::Y;
                        public const Y = self::X;
                    }

                    final class Child extends Base {
                        public const X = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['CircularReference'],
                'php_version' => '8.1',
            ],
            'overrideWhoseValueHasAPartOfUnknownType' => [
                'code' => '<?php
                    /** @psalm-suppress MissingReturnType */
                    function read() { return getenv("x"); }
                    define("READ", read());

                    class Base {
                        /** @var list<string> */
                        public const NAMES = [];
                        /** @var array{a: string} */
                        public const SHAPE = ["a" => ""];
                        /** @var int */
                        public const LIMIT = 1;
                    }

                    final class Child extends Base {
                        public const NAMES = [READ];
                        public const SHAPE = ["a" => READ];
                        public const LIMIT = READ;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'overrideWhoseValueHasUnknownKeys' => [
                'code' => '<?php
                    final class Values {
                        public const NAMES = [...Missing::NAMES, "a"];
                        /** @var list<string> */
                        public const DECLARED_NAMES = [...Missing::NAMES, "a"];
                    }

                    class Base {
                        /** @var array<string, string> */
                        public const MAP = [];
                        /** @var list<string> */
                        public const NAMES = [];
                        /** @var array{a: array<string, int>} */
                        public const SHAPE = ["a" => []];
                        /** @var list<string> */
                        public const MORE_NAMES = [];
                        /** @var list<string> */
                        public const OTHER_NAMES = [];
                    }

                    final class Child extends Base {
                        public const MAP = [Missing::KEY => "a"];
                        public const NAMES = [...Missing::NAMES, "a"];
                        public const SHAPE = ["a" => [Missing::KEY => 1]];
                        public const MORE_NAMES = [...Values::NAMES, "b"];
                        public const OTHER_NAMES = ["b", ...Values::DECLARED_NAMES];
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass', 'MixedArrayOffset', 'InvalidOperand'],
                'php_version' => '8.1',
            ],
            'constantWhoseValueHasUnknownKeys' => [
                'code' => '<?php
                    /** @psalm-suppress MissingReturnType */
                    function read() { return getenv("x"); }
                    define("READ", read());

                    final class A {
                        /** @var array<string, string> */
                        public const MAP = [READ => "a"];
                        /** @var array<int, string> */
                        public const KNOWN_KEY_TOO = [READ => "a", 3 => "b"];
                        /** @var array{a: array<string, string>} */
                        public const NESTED = ["a" => [READ => "a", "k" => "b"]];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayOffset'],
                'php_version' => '8.1',
            ],
            'overrideWhoseValueNamesAConstantOfTheSameType' => [
                'code' => '<?php
                    final class Values {
                        public const NAME = "name";
                        public const LIMIT = 5;
                    }

                    enum Suit: string {
                        case Hearts = "h";
                        public const DEFAULT = self::Hearts;
                    }

                    interface HasName {
                        /** @var string */
                        public const NAME = "";
                    }

                    class Base implements HasName {
                        /** @var float */
                        public const RATIO = 1.5;
                        public const int LIMIT = 10;
                        /** @var Suit */
                        public const SUIT = Suit::Hearts;
                        /** @var string */
                        public const LETTER = "";
                        /** @var list<string> */
                        public const NAMES = ["a"];
                        /** @var class-string<Base> */
                        public const SELF = Base::class;
                    }

                    final class Child extends Base {
                        public const NAME = Values::NAME . "s";
                        public const RATIO = Values::LIMIT;
                        public const int LIMIT = Values::LIMIT;
                        public const SUIT = Suit::DEFAULT;
                        public const LETTER = Suit::Hearts->value;
                        public const NAMES = [...parent::NAMES, Values::NAME];
                        public const SELF = self::class;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'constantDefinedByANegatedDefinedGuardInANamespace' => [
                'code' => '<?php
                    namespace App\\TextUI;

                    final class Application {
                        public function run(): int {
                            if (!defined("APPLICATION_BOOTSTRAP_FILE")) {
                                return 1;
                            }

                            $bootstrapFile = APPLICATION_BOOTSTRAP_FILE;

                            return $bootstrapFile === "" ? 1 : 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'constantsDefinedByANegatedDefinedGuardOfSeveralOperands' => [
                'code' => '<?php
                    function check(): int {
                        if (!defined("FIRST") || !defined("SECOND")) {
                            return 1;
                        }

                        return FIRST + SECOND;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedOperand', 'MixedReturnStatement'],
            ],
            'constantNarrowedByATypeCheckAfterADefinedCheckInANamespace' => [
                'code' => '<?php
                    namespace App\\Util;

                    function path(): string {
                        if (defined("APP_PHAR_ROOT") && is_string(APP_PHAR_ROOT)) {
                            $root = APP_PHAR_ROOT;
                            /** @psalm-check-type-exact $root = string */
                            return $root . "/";
                        }

                        return "";
                    }',
            ],
            'constantNarrowedByANegatedDefinedGuardWithATypeCheck' => [
                'code' => '<?php
                    namespace App\\Util;

                    function path(): string {
                        if (!defined("APP_PHAR_ROOT") || !is_string(APP_PHAR_ROOT)) {
                            return "";
                        }

                        return APP_PHAR_ROOT . "/";
                    }

                    function wrapped(): string {
                        if (!(defined("APP_PHAR") && is_string(APP_PHAR))) {
                            return "";
                        }

                        return APP_PHAR . "/";
                    }

                    function inTheElse(): string {
                        if (!defined("APP_PREFIX") || !is_string(APP_PREFIX)) {
                            return "";
                        } else {
                            return APP_PREFIX . "/";
                        }
                    }',
            ],
            'constantDefinedByANegatedDefinedGuardWithAnExit' => [
                'code' => '<?php
                    if (!defined("ABSPATH")) {
                        exit;
                    }

                    echo ABSPATH;',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'staticClassConstantComparedWithNullIsNarrowedInTheBranch' => [
                'code' => '<?php
                    function greet(string $name = "default"): void {
                        echo $name;
                    }

                    abstract class Base {
                        /** @var string|null */
                        const NAME = null;

                        public static function ternary(): void {
                            static::NAME !== null ? greet(static::NAME) : greet();
                        }

                        public static function branch(): void {
                            if (static::NAME !== null) {
                                greet(static::NAME);
                            }
                        }
                    }

                    final class Child extends Base {
                        const NAME = "child";
                    }

                    Child::ternary();',
            ],
            'classConstantIsNarrowedByACondition' => [
                'code' => '<?php
                    final class A {
                        /** @var ?string */
                        const NAME = PHP_OS === "Linux" ? "a" : null;
                        /** @var int|string */
                        const ID = PHP_OS === "Linux" ? 1 : "b";

                        public static function ofSelf(): int {
                            return self::NAME === null ? 0 : strlen(self::NAME);
                        }

                        public static function ofStatic(): int {
                            return static::NAME === null ? 0 : strlen(static::NAME);
                        }

                        public static function afterAReturn(): string {
                            if (is_int(A::ID)) {
                                return "";
                            }

                            return A::ID;
                        }
                    }',
            ],
            'classConstantReadInATryIsDefinedAfterIt' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        const DIR = "x";
                        /** @var ?string */
                        const NAME = PHP_OS === "Linux" ? "a" : null;

                        /** @throws Exception */
                        public static function run(?string $value): void {}

                        public static function ofSelf(): string {
                            try {
                                self::run(self::DIR);
                                self::run(self::NAME);
                            } catch (Exception $e) {
                                echo $e->getMessage();
                            }

                            $dir = self::DIR;
                            $name = self::NAME;

                            return $dir . ($name ?? "");
                        }

                        public static function ofStatic(): string {
                            try {
                                self::run(static::DIR);
                            } catch (Exception $e) {
                                echo $e->getMessage();
                            }

                            $dir = static::DIR;

                            return $dir;
                        }
                    }',
            ],
            'classConstantInATraitIsThatOfEachClassAndOfTheNamedClass' => [
                'code' => '<?php
                    trait T {
                        public static function namedFirst(): int {
                            echo A::X;

                            return self::X === 2 ? 5 : self::X;
                        }

                        public static function selfFirst(): void {
                            echo self::X;
                            $named = A::X;
                            /** @psalm-check-type-exact $named = 1 */
                        }
                    }

                    final class A {
                        use T;
                        const X = 1;
                    }

                    final class B {
                        use T;
                        const X = 2;
                    }',
            ],
            'classConstantInATraitMayBeThatOfAClassPsalmDoesNotKnow' => [
                'code' => '<?php
                    trait T {
                        public static function f(): string {
                            if (self::X === 1) {
                                return "a";
                            } elseif (self::X === 2) {
                                return "b";
                            }

                            throw new Exception("unknown");
                        }
                    }

                    final class A {
                        use T;
                        const X = 1;
                    }

                    final class B {
                        use T;
                        const X = 2;
                    }',
            ],
            'conditionOnAnotherClassConstantDoesNotNarrow' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        const NAME = PHP_OS === "Linux" ? "a" : null;

                        public static function f(): void {
                            if (static::NAME !== null) {
                                $self = self::NAME;
                                /** @psalm-check-type-exact $self = "a"|null */
                                echo $self ?? "";
                            }

                            if (self::NAME !== null) {
                                $static = static::NAME;
                                /** @psalm-check-type-exact $static = string|null */
                                echo $static ?? "";
                            }
                        }
                    }',
            ],
            'finalConstantFetchedOnNarrowedInstance' => [
                'code' => '<?php
                    class Clazz {
                        /** @var string */
                        final public const NAME = "string";

                        public function test(object $c): int {
                            if (!$c instanceof Clazz) {
                                return 0;
                            }

                            return strlen($c::NAME);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'docblockTypeOfAConstantFetchedOnAnInstance' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        const C = 1;
                    }

                    function f(A $a): int {
                        return $a::C;
                    }

                    function g(A $a): int {
                        $c = $a::C;
                        /** @psalm-check-type-exact $c = int */
                        return $c;
                    }
                ',
            ],
            'constantFetchedOnAClassString' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        const C = 1;
                        const UNTYPED = 1;
                    }

                    /** @param class-string<A> $class */
                    function f(string $class): int {
                        $c = $class::C;
                        /** @psalm-check-type-exact $c = int */
                        return $c;
                    }

                    function g(A $a): int {
                        $class = get_class($a);
                        $c = $class::C;
                        /** @psalm-check-type-exact $c = int */
                        return $c;
                    }

                    /** @param class-string<A> $class */
                    function h(string $class): void {
                        /** @psalm-suppress MixedAssignment */
                        $c = $class::UNTYPED;
                        /** @psalm-check-type-exact $c = mixed */
                    }',
            ],
            'constantFetchedOnATemplate' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        const C = 1;
                    }
                    class B {
                        /** @var string */
                        const C = "b";
                    }

                    /**
                     * @template T of A
                     * @param T $a
                     * @param class-string<T> $class
                     */
                    function f(A $a, string $class): void {
                        $of_object = $a::C;
                        $of_class = $class::C;
                        /** @psalm-check-type-exact $of_object = int */
                        /** @psalm-check-type-exact $of_class = int */
                    }

                    /**
                     * @template T of A|B
                     * @param T $o
                     * @param class-string<T> $class
                     */
                    function g(object $o, string $class): void {
                        $of_object = $o::C;
                        $of_class = $class::C;
                        /** @psalm-check-type-exact $of_object = int|string */
                        /** @psalm-check-type-exact $of_class = int|string */
                    }',
            ],
            'constantFetchedOnAnIntersectionInAnyOrder' => [
                'code' => '<?php
                    interface Marker {}
                    class Named {
                        /** @var string */
                        const NAME = "x";
                    }

                    /** @param Marker&Named $o */
                    function f(object $o): string {
                        return $o::NAME;
                    }

                    /** @param Named&Marker $o */
                    function g(object $o): string {
                        return $o::NAME;
                    }

                    /** @param class-string<Marker&Named> $class */
                    function h(string $class): string {
                        return $class::NAME;
                    }',
            ],
            'constantFetchedOnNewStaticMayBeOverridden' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class A {
                        /** @var int */
                        const C = 1;

                        public static function f(): void {
                            $late = (new static())::C;
                            $known = (new self())::C;
                            /** @psalm-check-type-exact $late = int */
                            /** @psalm-check-type-exact $known = 1 */
                        }
                    }',
            ],
            'constantFetchedOnAMissingClassAfterAnEval' => [
                'code' => '<?php
                    function f(string $code): void {
                        eval($code);
                        /** @psalm-suppress MixedArgument */
                        echo Defined::NAME;
                        echo Defined::class;
                    }',
            ],
            'classNameOfATemplate' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @template T
                     * @param T $o
                     * @return class-string<T>
                     */
                    function unbounded($o): string {
                        return $o::class;
                    }

                    /**
                     * @template T of A
                     * @template U of T
                     * @param U $o
                     * @return class-string<U>
                     */
                    function boundedByATemplate(object $o): string {
                        return $o::class;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classNameOfAnUnknownOperand' => [
                'code' => '<?php
                    /**
                     * @param scalar $scalar
                     * @param array-key $key
                     * @param numeric $numeric
                     */
                    function fetch(string $name, mixed $unknown, $scalar, $key, $numeric, callable $callback, object $object): void {
                        $name::class;
                        $unknown::class;
                        $scalar::class;
                        $key::class;
                        $numeric::class;
                        $numeric::FOO;
                        $callback::class;
                        $object::class;
                        $unknown::FOO;
                        $callback::FOO;
                        $object::FOO;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classNameOfATemplateBoundedByAUnionMayBeAnyOfItsClasses' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /**
                     * @template T of A|B
                     * @param T $o
                     */
                    function f(object $o): int {
                        /** @psalm-suppress MixedAssignment */
                        $class = $o::class;

                        return $class === B::class ? 1 : 2;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfAConstantFetchedOnAFinalClassInstance' => [
                'code' => '<?php
                    final class A {
                        /** @var int */
                        const C = 1;
                    }

                    function f(A $a): int {
                        $c = $a::C;
                        /** @psalm-check-type-exact $c = 1 */
                        return $c;
                    }
                ',
            ],
            'valueOfAStaticConstantFetchInAFinalClass' => [
                'code' => '<?php
                    final class A {
                        /** @var int */
                        const C = 1;

                        public function f(): int {
                            $c = static::C;
                            /** @psalm-check-type-exact $c = 1 */
                            return $c;
                        }
                    }
                ',
            ],
            'keyOfAStaticConstantOfAKnownClass' => [
                'code' => '<?php
                    abstract class Model {
                        const array FIELDS = [];

                        /** @return key-of<static::FIELDS> */
                        public function key() {
                            throw new Exception();
                        }

                        /** @return value-of<static::FIELDS> */
                        public static function value() {
                            throw new Exception();
                        }
                    }

                    final class User extends Model {
                        const array FIELDS = ["name" => 1, "mail" => 2];
                    }

                    $key = (new User())->key();
                    $value = User::value();',
                'assertions' => [
                    '$key===' => "'mail'|'name'",
                    '$value===' => '1|2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'keyOfAStaticConstantASubclassMayOverrideIsOfItsDeclaredType' => [
                'code' => '<?php
                    class Model {
                        /** @var array<string, int> */
                        const FIELDS = ["a" => 1];
                        final const LOCKED = ["b" => 1];

                        /** @return key-of<static::FIELDS> */
                        public function key() {
                            throw new Exception();
                        }

                        /** @return key-of<static::LOCKED> */
                        public function locked() {
                            throw new Exception();
                        }
                    }

                    /** @return array{string, "b"} */
                    function get(Model $m): array {
                        $key = $m->key();
                        /** @psalm-check-type-exact $key = string */;
                        return [$key, $m->locked()];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constantInheritedThroughParentClassAndInterfaceIsNotAmbiguous' => [
                'code' => <<<'PHP'
                    <?php
                    interface NodeInterface {
                        public const KEY = 'key';
                    }

                    interface FieldInterface extends NodeInterface {}
                    interface RootInterface extends NodeInterface {}
                    interface PaginationInterface extends RootInterface {}

                    abstract class Field implements FieldInterface {}

                    abstract class Pagination extends Field implements PaginationInterface {}
                    PHP,
            ],
            'phpIntMinIsNegative' => [
                'code' => '<?php
                    $min = PHP_INT_MIN;
                ',
                'assertions' => [
                    '$min===' => 'int<min, -2147483648>',
                ],
            ],
            'phpIntMinInClassConstantIsNegative' => [
                'code' => '<?php
                    class A {
                        const MIN = PHP_INT_MIN;
                    }
                    $min = A::MIN;
                ',
                'assertions' => [
                    '$min===' => 'int<min, -2147483648>',
                ],
            ],
            'phpDebugAndPhpZtsAreZeroOrOneBeforePhp84' => [
                'code' => '<?php
                    $debug = PHP_DEBUG;
                    $zts = PHP_ZTS;
                ',
                'assertions' => [
                    '$debug===' => 'int<0, 1>',
                    '$zts===' => 'int<0, 1>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'phpDebugAndPhpZtsAreBoolSincePhp84' => [
                'code' => '<?php
                    $debug = PHP_DEBUG;
                    $zts = PHP_ZTS;
                ',
                'assertions' => [
                    '$debug===' => 'bool',
                    '$zts===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'buildDependentConstantsCanBeCheckedForAnotherBuild' => [
                'code' => '<?php
                    namespace Foo;

                    function threadModel(): string {
                        return ZEND_THREAD_SAFE ? "ZTS" : "NTS";
                    }

                    function jit(): string {
                        return \PCRE_JIT_SUPPORT ? "jit" : "no jit";
                    }

                    function oldLibxml(): bool {
                        return LIBXML_VERSION < 20900 || LIBXML_LOADED_VERSION === "20900";
                    }

                    function sharedLibrary(): string {
                        return match (PHP_SHLIB_SUFFIX) {
                            "dll" => "Windows",
                            "dylib", "so" => "Unix",
                            default => "other",
                        };
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'buildDependentConstantInClassConstantIsNotLiteral' => [
                'code' => '<?php
                    class A {
                        const THREAD_SAFE = ZEND_THREAD_SAFE;
                    }
                    $threadSafe = A::THREAD_SAFE;
                ',
                'assertions' => [
                    '$threadSafe===' => 'bool',
                ],
            ],
            'phpDebugInClassConstantIsBoolSincePhp84' => [
                'code' => '<?php
                    class A {
                        const DEBUG = PHP_DEBUG;
                    }
                    $debug = A::DEBUG;
                ',
                'assertions' => [
                    '$debug===' => 'bool',
                ],
                'ignored_issues' => ['MissingClassConstType'],
                'php_version' => '8.4',
            ],
            'phpDebugInClassConstantIsZeroOrOneBeforePhp84' => [
                'code' => '<?php
                    class A {
                        const DEBUG = PHP_DEBUG;
                    }
                    $debug = A::DEBUG;
                ',
                'assertions' => [
                    '$debug===' => 'int<0, 1>',
                ],
                'ignored_issues' => ['MissingClassConstType'],
                'php_version' => '8.3',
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
            'operationWithoutOverflowInClassConstantIsNotAFloat' => [
                'code' => '<?php
                    final class A {
                        public const ALMOST_MAX = PHP_INT_MAX - 1;
                    }

                    function f(): int {
                        $a = A::ALMOST_MAX;
                        if (is_float($a)) {
                            return 0;
                        }
                        return $a;
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'standardInputInLowercaseIsNotDefined' => [
                'code' => '<?php
                    $input = stdin;',
                'error_message' => 'UndefinedConstant',
            ],
            'definedWithALeadingBackslashKeepsTheOtherConstantsChecked' => [
                'code' => '<?php
                    const FOO = 1;

                    if (defined("\FOO")) {
                        echo BAR;
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'moduloOfAnOverflowingOperationInClassConstantIsNotAFloat' => [
                'code' => '<?php
                    final class A {
                        public const MOD = (PHP_INT_MAX + 1) % 5;
                    }

                    function f(): int {
                        $a = A::MOD;
                        if (is_float($a)) {
                            return 0;
                        }
                        return $a;
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'negatedIntRangeInClassConstantWithALowerBoundIsNotAFloat' => [
                'code' => '<?php
                    final class A {
                        public const NEG = -PHP_INT_MAX;
                    }

                    function f(): int {
                        $a = A::NEG;
                        if (is_float($a)) {
                            return 0;
                        }
                        return $a;
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'overrideOfAConstantWithMoreConstantsOfItsClass' => [
                'code' => '<?php
                    class P {
                        public const A_X = "x";
                        /** @var self::A_* */
                        public const R = "x";
                    }

                    final class Q extends P {
                        public const A_Y = "y";
                        /** @var self::A_* */
                        public const R = "y";
                    }',
                'error_message' => 'The type "self::A_*" for Q::R is more general than the type "self::A_*" inherited from P::R',
            ],
            'overrideOfAConstantWithOtherConstantsOfItsClass' => [
                'code' => '<?php
                    class P {
                        private const A_X = "x";
                        /** @var self::A_* */
                        public const R = "x";
                    }

                    final class Q extends P {
                        private const A_Y = "y";
                        /** @var self::A_* */
                        public const R = "y";
                    }',
                'error_message' => 'InvalidClassConstantType',
            ],
            'overrideOfAnInterfaceConstantWithMoreConstants' => [
                'code' => '<?php
                    interface P {
                        public const A_X = "x";
                        /** @var self::A_* */
                        public const R = "x";
                    }

                    final class Q implements P {
                        public const A_Y = "y";
                        /** @var self::A_* */
                        public const R = "y";
                    }',
                'error_message' => 'LessSpecificClassConstantType',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'overrideOfAConstantInheritedByAClassDeclaringMoreConstants' => [
                'code' => '<?php
                    class P {
                        public const A_X = "x";
                        /** @var self::A_* */
                        public const R = "x";
                    }

                    class M extends P {
                        public const A_Y = "y";
                    }

                    final class Q extends M {
                        /** @var self::A_* */
                        public const R = "y";
                    }',
                'error_message' => 'LessSpecificClassConstantType',
            ],
            'overrideByAConstantOfATraitWithMoreConstants' => [
                'code' => '<?php
                    trait T {
                        public const A_Y = "y";
                        /** @var self::A_* */
                        public const R = "y";
                    }

                    class P {
                        public const A_X = "x";
                        /** @var self::A_* */
                        public const R = "x";
                    }

                    final class Q extends P {
                        use T;
                    }',
                'error_message' => 'LessSpecificClassConstantType',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'overrideOfAConstantOfATraitWithMoreConstants' => [
                'code' => '<?php
                    trait T {
                        public const A_X = "x";
                        /** @var self::A_* */
                        public const R = "x";
                    }

                    class P {
                        use T;
                    }

                    final class Q extends P {
                        public const A_Y = "y";
                        /** @var self::A_* */
                        public const R = "y";
                    }',
                'error_message' => 'LessSpecificClassConstantType',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'overrideOfAConstantWithMoreKeys' => [
                'code' => '<?php
                    class P {
                        private const M = ["x" => 1];
                        /** @var key-of<self::M> */
                        public const R = "x";
                    }

                    final class Q extends P {
                        private const M = ["x" => 1, "y" => 2];
                        /** @var key-of<self::M> */
                        public const R = "y";
                    }',
                'error_message' => 'LessSpecificClassConstantType',
            ],
            'overrideOfAConstantWithMoreConstantsOfItsParent' => [
                'code' => '<?php
                    class G {
                        public const A_X = "x";
                    }

                    class P extends G {
                        public const A_Y = "y";
                        /** @var parent::A_* */
                        public const R = "x";
                    }

                    final class Q extends P {
                        /** @var parent::A_* */
                        public const R = "y";
                    }',
                'error_message' => 'LessSpecificClassConstantType',
            ],
            'overrideOfAConstantWithMoreStaticConstants' => [
                'code' => '<?php
                    class P {
                        public const A_X = "x";
                        /** @var static::A_* */
                        public const R = "x";
                    }

                    final class Q extends P {
                        public const A_Y = "y";
                        /** @var static::A_* */
                        public const R = "y";
                    }',
                'error_message' => 'LessSpecificClassConstantType',
            ],
            'overrideOfAnInterfaceConstantByAClassWhoseParentHasAPrivateOne' => [
                'code' => '<?php
                    interface I {
                        public const A_X = "x";
                        /** @var self::A_* */
                        public const R = "x";
                    }

                    class P {
                        private const R = 1;
                    }

                    final class Q extends P implements I {
                        public const A_Y = "y";
                        /** @var self::A_* */
                        public const R = "y";
                    }',
                'error_message' => 'LessSpecificClassConstantType',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'undefinedClassConstantOfSelfInAnIntersectionInANamespacedClass' => [
                'code' => '<?php
                    namespace App;

                    final class Flags {
                        public const A = 1;

                        public function f(): int {
                            /** @var self::MISSING&int $y */
                            $y = self::A;

                            return $y;
                        }
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Constant App\\Flags::MISSING is not defined',
            ],
            'classConstantWildcardWithoutConstants' => [
                'code' => '<?php
                    namespace App;

                    final class Flags {
                        public const FLAG_A = 1;
                    }

                    /** @param Flags::FLGA_* $flag */
                    function f($flag): void {}',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32 - No constant matches App\\Flags::FLGA_',
            ],
            'classConstantWildcardOfStaticWithoutConstantsInAFinalClass' => [
                'code' => '<?php
                    final class Flags {
                        /** @param static::FLGA_* $flag */
                        public static function f($flag): void {}
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:36 - No constant matches Flags::FLGA_',
            ],
            'undefinedClassConstantAsShapeKey' => [
                'code' => '<?php
                    namespace App;

                    final class Field {
                        public const ID = "id";
                    }

                    /** @param array{Field::ID: int, Field::MISSING: int} $a */
                    function read(array $a): void {
                        echo $a["id"];
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32 - Constant App\\Field::MISSING is not defined',
            ],
            'undefinedClassOfAShapeKeyConstant' => [
                'code' => '<?php
                    namespace App;

                    /** @param object{Missing::ID: int} $o */
                    function read(object $o): void {
                        echo $o->id;
                    }',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'emptyIntersectionOfAClassConstantOfSelfInATrait' => [
                'code' => '<?php
                    namespace App;

                    trait T {
                        public function g(): void {
                            /** @var self::A&string $x */
                            $x = "a";
                            echo $x;
                        }
                    }

                    final class C {
                        use T;

                        public const A = 1;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - No value has all the types of the intersection',
            ],
            'emptyIntersectionOfAClassConstantOfParentInATrait' => [
                'code' => '<?php
                    trait T {
                        public function g(): void {
                            /** @var parent::A&string $x */
                            $x = "a";
                            echo $x;
                        }
                    }

                    class P {
                        public const A = 1;
                    }

                    final class C extends P {
                        use T;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29 - No value has all the types of the intersection',
            ],
            'emptyIntersectionOfAClassConstantOfStaticInATrait' => [
                'code' => '<?php
                    namespace App;

                    trait T {
                        public function g(): void {
                            /** @var static::A&string $x */
                            $x = "a";
                            echo $x;
                        }
                    }

                    final class C {
                        use T;

                        public const A = 1;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - No value has all the types of the intersection',
            ],
            'undefinedClassConstantOfSelfInAnIntersectionInATrait' => [
                'code' => '<?php
                    namespace App;

                    trait HasFlags {
                        public function f(): int {
                            /** @var self::B&int $y */
                            $y = 1;

                            return $y;
                        }
                    }

                    final class Flags {
                        use HasFlags;

                        public const B = 1;
                    }

                    final class Other {
                        use HasFlags;
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - Constant App\\Other::B is not defined',
            ],
            'staticConstantInATraitOfAFinalClassKeepsItsValue' => [
                'code' => '<?php
                    trait T {
                        public function size(): int {
                            if (static::SIZE === 20) {
                                return 1;
                            }
                            return 0;
                        }
                    }

                    final class Closed {
                        use T;
                        public const int SIZE = 10;
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'finalStaticConstantInATraitKeepsItsValue' => [
                'code' => '<?php
                    trait T {
                        public function size(): int {
                            if (static::SIZE === 20) {
                                return 1;
                            }
                            return 0;
                        }
                    }

                    class Open {
                        use T;
                        final public const int SIZE = 10;
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'constantOfAPossiblyNullExpressionIsAnUndefinedClass' => [
                'code' => '<?php
                    final class A {
                        public const NAME = "a";
                    }

                    function find(): ?A {
                        return null;
                    }

                    function name(): string {
                        return find()::NAME;
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32 - Type null cannot be used as a class',
            ],
            'constantOfAnIntIsAnUndefinedClass' => [
                'code' => '<?php
                    function fetch(int $operand): mixed {
                        return $operand::FOO;
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Type int cannot be used as a class',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classNameOfAnIntIsAnUndefinedClass' => [
                'code' => '<?php
                    function fetch(int $operand): mixed {
                        return $operand::class;
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Type int cannot be used as a class',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classNameOfATemplateBoundedByIntIsAnUndefinedClass' => [
                'code' => '<?php
                    /**
                     * @template T as int
                     * @param T $operand
                     */
                    function fetch(int $operand): mixed {
                        return $operand::class;
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Type int cannot be used as a class',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classNameOfAPossiblyNullObjectIsAnUndefinedClass' => [
                'code' => '<?php
                    class A {}

                    function fetch(?A $operand): mixed {
                        return $operand::class;
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32 - Type null cannot be used as a class',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'constantOfAPossiblyNullObjectIsAnUndefinedClass' => [
                'code' => '<?php
                    final class A {
                        public const NAME = "a";
                    }

                    function name(?A $a): string {
                        return $a::NAME;
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Type null cannot be used as a class',
            ],
            'constantOfAnObjectOfANonFinalClassWithAnUntypedConstantIsMixed' => [
                'code' => '<?php
                    class A {
                        const N = "a";
                    }

                    function concat(A $a): string {
                        return "<" . $a::N;
                    }',
                'error_message' => 'MixedOperand',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'constantMissingFromOneClassOfAnObjectIsUndefined' => [
                'code' => '<?php
                    final class A {
                        const NAME = 10;
                    }

                    final class B {}

                    /** @param A|B $object */
                    function name($object): int {
                        return $object::NAME;
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32 - Constant B::NAME is not defined',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overrideWideningTheNativeTypeOfTheParentConstant' => [
                'code' => '<?php
                    class A {
                        public const int X = 1;
                    }
                    final class B extends A {
                        public const int|string X = 2;
                    }',
                'error_message' => 'InvalidClassConstantType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:49 - The native type "int|string" of B::X is not contained in the native type "int" of A::X',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'overrideDroppingTheNativeTypeOfTheParentConstant' => [
                'code' => '<?php
                    interface I {
                        const int X = 1;
                    }
                    final class B implements I {
                        /** @var int */
                        const X = 2;
                    }',
                'error_message' => 'InvalidClassConstantType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31 - B::X must declare a native type contained in the native type "int" of I::X',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'dynamicFetchOfAMissingConstant' => [
                'code' => '<?php
                    final class C {
                        public const A = 1;
                    }
                    $name = "Z";
                    echo C::{$name};',
                'error_message' => 'UndefinedConstant',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'missingConstantFetchedOnAClassString' => [
                'code' => '<?php
                    class A {}

                    /** @param class-string<A> $class */
                    function f(string $class): void {
                        echo $class::MISSING;
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:30',
            ],
            'missingConstantFetchedOnATemplate' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @template T of A
                     * @param T $a
                     */
                    function f(A $a): void {
                        echo $a::MISSING;
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:30',
            ],
            'constantFetchedOnANullableClassString' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        const C = 1;
                    }

                    /** @param class-string<A>|null $class */
                    function f(?string $class): int {
                        return $class::C;
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32 - Type null cannot be used as a class',
            ],
            'dynamicFetchWithAnEmptyName' => [
                'code' => '<?php
                    final class C {
                        public const A = 1;
                    }
                    $name = "";
                    echo C::{$name};',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:26 - Constant C:: is not defined',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'dynamicFetchOnAMissingClass' => [
                'code' => '<?php
                    function f(string $name): mixed {
                        return Missing::{$name};
                    }',
                'error_message' => 'UndefinedClass',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'constantDeclaredWithClassConstantWildcardTypeRejectsOtherValues' => [
                'code' => '<?php
                    class Foo
                    {
                        public const BAR_A = "a";
                        public const BAR_B = "b";

                        /** @var self::BAR_* */
                        public const ONE = "c";
                    }',
                'error_message' => 'InvalidConstantAssignmentValue',
            ],
            'classConstantFromANegativeShiftIsNever' => [
                'code' => '<?php
                    enum Color: int
                    {
                        case Negative = -1;
                    }

                    class Card
                    {
                        public const int NEGATIVE = 1 << Color::Negative->value;
                    }

                    $negative = Card::NEGATIVE;',
                'error_message' => 'NoValue',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'defineAnObjectConstantBeforeEightOne' => [
                'code' => '<?php
                    define("OBJECT_CONSTANT", new stdClass());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classConstantDividingByAZeroIntConstantOfAnotherClass' => [
                'code' => '<?php
                    final class A {
                        const ZERO = 0;
                    }

                    final class B {
                        const X = 1 / A::ZERO;
                    }

                    $x = B::X;
                    echo $x;',
                'error_message' => 'NoValue',
            ],
            'classConstantDividingByAZeroFloatConstantOfAnotherClass' => [
                'code' => '<?php
                    final class A {
                        const ZERO = 0.0;
                    }

                    final class B {
                        const X = 1 / A::ZERO;
                    }

                    $x = B::X;
                    echo $x;',
                'error_message' => 'NoValue',
            ],
            'constantDefinedInFunctionButNotCalled' => [
                'code' => '<?php
                    /**
                     * @return void
                     */
                    function defineConstant() {
                        define("CONSTANT", 1);
                    }

                    echo CONSTANT;',
                'error_message' => 'UndefinedConstant',
            ],
            'classConstantModuloAZeroConstantOfAnotherClass' => [
                'code' => '<?php
                    final class B {
                        const X = 1 % A::ZERO;
                    }

                    final class A {
                        const ZERO = 0;
                    }

                    $x = B::X;
                    echo $x;',
                'error_message' => 'NoValue',
            ],
            'classConstantOfAnOperandThatThrows' => [
                'code' => '<?php
                    final class B {
                        const X = 1 % A::ZERO ? 1 : 2;
                    }

                    final class A {
                        const ZERO = 0;
                    }

                    $x = B::X;
                    echo $x;',
                'error_message' => 'NoValue',
            ],
            'undefinedClassConstantInParamDefault' => [
                'code' => '<?php
                    class A {
                        public function doSomething(int $howManyTimes = self::DEFAULT_TIMES): void {}
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'nonMatchingConstantOffset' => [
                'code' => '<?php
                    class A {
                        const KEYS = ["one", "two", "three", "four"];
                        const ARR = [
                            "one" => 1,
                            "two" => 2
                        ];

                        const ARR2 = [
                            "three" => 3,
                            "four" => 4
                        ];
                    }

                    foreach (A::KEYS as $key) {
                        if (isset(A::ARR[$key])) {
                            echo A::ARR2[$key];
                        }
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'issetOfAConstantOffsetRemovesWhatCannotBeAKey' => [
                'code' => '<?php
                    final class Map {
                        public const INTS = [1 => "a", 5 => "b"];
                    }

                    /** @param "a"|"1" $x */
                    function f(string $x): void {
                        if (isset(Map::INTS[$x])) {
                            if ($x === "a") {}
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'issetOfAConstantOffsetRemovesANumericThatCannotBeAKey' => [
                'code' => '<?php
                    final class Map {
                        public const NAMES = ["a" => 1, "b" => 2];
                    }

                    /** @param numeric|"a" $x */
                    function f($x): void {
                        if (isset(Map::NAMES[$x])) {
                            if ($x === "a") {}
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'objectLikeConstArrays' => [
                'code' => '<?php
                    class C {
                        const A = 0;
                        const B = 1;

                        const ARR = [
                            self::A => "zero",
                            self::B => "two",
                        ];
                    }

                    if (C::ARR[C::A] === "two") {}',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'missingClassConstInArray' => [
                'code' => '<?php
                    class A {
                        const B = 1;
                        const C = [B];
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'resolveConstToCurrentClassWithBadReturn' => [
                'code' => '<?php
                    interface I {
                        public const C = "a";

                        public function getC(): string;
                    }

                    class A implements I {
                        public function getC(): string {
                            return self::C;
                        }
                    }

                    class B extends A {
                        public const C = [5];

                        public function getC(): string {
                            return self::C;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'outOfScopeDefinedConstant' => [
                'code' => '<?php
                    namespace {
                        define("A\\B", 0);
                    }
                    namespace C {
                        echo A\B;
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'defineInNamespaceDoesNotDefineNamespacedConstant' => [
                'code' => '<?php
                    namespace A {
                        define("FOO", 1);
                    }
                    namespace B {
                        echo \A\FOO;
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'relativeUppercaseTrueIsAConstantOfTheNamespace' => [
                'code' => '<?php
                    namespace Foo;

                    echo (string) namespace\\TRUE;',
                'error_message' => 'UndefinedConstant',
            ],
            'preventStaticClassConstWithoutRef' => [
                'code' => '<?php
                    class Foo {
                        public const CONST = 1;

                        public function x() : void {
                            echo static::CON;
                        }
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'noCyclicConstReferences' => [
                'code' => '<?php
                    class A {
                        const FOO = B::FOO;
                    }

                    class B {
                        const FOO = C::FOO;
                    }

                    class C {
                        const FOO = A::FOO;
                    }',
                'error_message' => 'CircularReference',
            ],
            'staticConstantAssertedOfAValueOfAnotherType' => [
                'code' => '<?php
                    class Plugin {
                        const string NAME = "default";

                        /** @psalm-assert static::NAME $name */
                        public function accept(mixed $name): void {}
                    }

                    function accept(Plugin $plugin, int $number): void {
                        $plugin->accept($number);
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticConstantAssertedByATraitMissingFromTheClassUsingIt' => [
                'code' => '<?php
                    trait Accepts {
                        /** @psalm-assert static::NAME $name */
                        public function accept(mixed $name): void {}
                    }

                    final class Plugin {
                        use Accepts;
                    }',
                'error_message' => 'Constant Plugin::NAME is not defined',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'circularConstantNamedByStaticInADocblock' => [
                'code' => '<?php
                    class Plugin {
                        const string NAME = self::NAME;

                        /** @return static::NAME */
                        public function name(): string {
                            return "";
                        }
                    }',
                'error_message' => 'CircularReference',
                'error_levels' => ['MismatchingDocblockReturnType'],
                'php_version' => '8.3',
            ],
            'cyclicConstReferenceInTernaryBranchTaken' => [
                'code' => '<?php
                    class A {
                        const X = true ? self::X : 1;
                    }

                    echo A::X;',
                'error_message' => 'CircularReference',
            ],
            'cyclicConstReferenceInTernaryElseOfFalsyLiteral' => [
                'code' => '<?php
                    class A {
                        const X = 0 ? 1 : self::X;
                    }

                    echo A::X;',
                'error_message' => 'CircularReference',
            ],
            'cyclicConstReferenceInTernaryWithUnknownCondition' => [
                'code' => '<?php
                    class A {
                        const X = PHP_OS ? self::X : 1;
                    }

                    echo A::X;',
                'error_message' => 'CircularReference',
            ],
            'keyOfBadValue' => [
                'code' => '<?php
                    class A {
                        const C = [
                            1 => "a",
                            2 => "b",
                            3 => "c"
                        ];

                        /**
                         * @param key-of<A::C> $i
                         */
                        public static function foo(int $i) : void {}
                    }

                    A::foo(4);',
                'error_message' => 'InvalidArgument',
            ],
            'valueOfBadValue' => [
                'code' => '<?php
                    class A {
                        const C = [
                            1 => "a",
                            2 => "b",
                            3 => "c"
                        ];

                        /**
                         * @param value-of<A::C> $j
                         */
                        public static function bar(string $j) : void {}
                    }

                    A::bar("d");',
                'error_message' => 'InvalidArgument',
            ],
            'wildcardAtStartOfConstantNameBadValue' => [
                'code' => '<?php
                    class A {
                        const A_REFERENCE = 1;
                        const B_REFERENCE = 2;
                        const OTHER = 3;

                        /**
                         * @param self::*_REFERENCE $i
                         */
                        public static function foo(int $i) : void {}
                    }

                    A::foo(A::OTHER);',
                'error_message' => 'InvalidArgument',
            ],
            'wildcardInMethodTemplateBoundBadValue' => [
                'code' => '<?php
                    interface CI
                    {
                        public const A_REFERENCE = 1;
                        public const B_REFERENCE = 2;
                        public const OTHER = 3;

                        /**
                         * @template B of self::*_REFERENCE
                         * @param B $invalidBehavior
                         */
                        public function get(int $invalidBehavior): void;
                    }
                    final class Kernel
                    {
                        public function f(CI $c): void
                        {
                            $c->get(3);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'wildcardInMethodTemplateBoundTraitUserBadValue' => [
                'code' => '<?php
                    trait T
                    {
                        /**
                         * @template B of self::REF_*
                         * @param B $b
                         */
                        public function get(int $b): void {}
                    }
                    final class UsesT
                    {
                        use T;

                        public const REF_A = 1;
                        public const REF_B = 2;
                        public const OTHER = 3;
                    }
                    final class Caller
                    {
                        public const REF_Z = 9;

                        public function f(UsesT $u): void
                        {
                            $u->get(3);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'wildcardInMethodTemplateBoundStaticReceiverBadValue' => [
                'code' => '<?php
                    class Base
                    {
                        public const REF_A = 1;

                        /**
                         * @template B of static::REF_*
                         * @param B $b
                         */
                        public function g(int $b): void {}
                    }
                    final class Kernel2
                    {
                        public function f(Base $b): void
                        {
                            $b->g(5);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'wildcardEnumBadValue' => [
                'code' => '<?php
                    class A {
                        const C_1 = 1;
                        const C_2 = 2;
                        const C_3 = 3;
                        const D_4 = 4;

                        /**
                         * @param self::C_* $i
                         */
                        public static function foo(int $i) : void {}
                    }

                    A::foo(A::D_4);',
                'error_message' => 'InvalidArgument',
            ],
            'globalConstantWildcardBadValue' => [
                'code' => '<?php
                    /** @param PHP_URL_* $component */
                    function f(int $component): void {}

                    f(42);',
                'error_message' => 'InvalidArgument',
            ],
            'globalConstantWildcardAtStartOfNameBadValue' => [
                'code' => '<?php
                    const A_SOME = 1;
                    const B_SOME = 2;
                    const OTHER = 3;

                    /** @param *_SOME $mode */
                    function f(int $mode): void {}

                    f(OTHER);',
                'error_message' => 'Argument 1 of f expects 1|2, but 3 provided',
            ],
            'globalConstantWildcardPrefersNamespacedConstants' => [
                'code' => '<?php
                    namespace Ns;

                    const PHP_URL_CUSTOM = "custom";

                    /** @param PHP_URL_* $component */
                    function f(string $component): void {}

                    f(PHP_URL_HOST);',
                'error_message' => 'InvalidArgument',
            ],
            'globalConstantWildcardFullyQualified' => [
                'code' => '<?php
                    namespace Ns;

                    const MODE_A = 1;

                    /** @param \\MODE_* $mode */
                    function f(int $mode): void {}',
                'error_message' => 'UndefinedConstant',
            ],
            'globalConstantInDocblockTypeBadValue' => [
                'code' => '<?php
                    const SORT_OLDEST = 1;
                    const SORT_NEWEST = 2;

                    /** @param SORT_OLDEST|SORT_NEWEST $order */
                    function sortPosts(int $order): void {}

                    sortPosts(SORT_NEWEST);
                    sortPosts(3);',
                'error_message' => 'Argument 1 of sortPosts expects 1|2, but 3 provided',
            ],
            'bodyOfFunctionWithGlobalConstantInDocblockType' => [
                'code' => '<?php
                    const SORT_OLDEST = 1;

                    /** @param SORT_OLDEST $order */
                    function sortPosts(int $order): string {
                        return undefined_function($order);
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'importedConstantInDocblockTypeDoesNotFallBack' => [
                'code' => '<?php
                    namespace {
                        const OLDEST = 1;
                    }

                    namespace App {
                        use const Lib\OLDEST;

                        /** @param OLDEST $order */
                        function f(int $order): void {}
                    }',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'fullyQualifiedConstantInDocblockTypeOfANamespace' => [
                'code' => '<?php
                    namespace App;

                    const OLDEST = 1;

                    /** @param \OLDEST $order */
                    function f(int $order): void {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'globalConstantIsNoNativeType' => [
                'code' => '<?php
                    const OLDEST = 1;

                    function f(OLDEST $order): void {}',
                'error_message' => 'UndefinedClass',
            ],
            'globalConstantInClassString' => [
                'code' => '<?php
                    const OLDEST = 1;

                    /** @param class-string<OLDEST> $order */
                    function f(string $order): void {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'globalConstantInIntersection' => [
                'code' => '<?php
                    const OLDEST = 1;

                    /** @param Countable&OLDEST $order */
                    function f(object $order): void {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'globalConstantInIntersectionWithAnObjectShape' => [
                'code' => '<?php
                    const OLDEST = 1;

                    /** @param object{a: string}&OLDEST $order */
                    function f(object $order): void {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'globalConstantInIntersectionWithAnIterable' => [
                'code' => '<?php
                    const OLDEST = 1;

                    /** @param iterable<int>&OLDEST $order */
                    function f(iterable $order): void {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'globalConstantInPropertiesOf' => [
                'code' => '<?php
                    const OLDEST = 1;

                    /** @param key-of<properties-of<OLDEST>> $order */
                    function f(string $order): void {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'globalConstantInMixin' => [
                'code' => '<?php
                    const OLDEST = 1;

                    /** @mixin OLDEST */
                    final class A {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'globalConstantInImplementedTemplateBadValue' => [
                'code' => '<?php
                    const MODE_READ = "r";

                    /** @template T */
                    interface HasMode {
                        /** @return T */
                        public function getMode(): string;
                    }

                    /** @implements HasMode<MODE_READ> */
                    final class Reader implements HasMode {
                        public function getMode(): string {
                            return "other";
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'classInDocblockTypeIsNotTheGlobalConstantOfItsName' => [
                'code' => '<?php
                    const Order = 1;
                    final class Order {}

                    /** @param Order $order */
                    function f($order): void {}

                    f(Order);',
                'error_message' => 'InvalidArgument',
            ],
            'globalConstantWildcardWithoutConstants' => [
                'code' => '<?php
                    /** @param NO_SUCH_CONSTANT_* $flag */
                    function f(int $flag): void {}',
                'error_message' => 'UndefinedConstant',
            ],
            'wildcardEnumAnyTemplateExtendConstantBadValue' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface AInterface
                    {
                        /**
                         * @param T $i
                         * @return T
                         */
                        public function foo($i);
                    }

                    /**
                     * @implements AInterface<A::*>
                     */
                    class A implements AInterface {
                        const C_1 = 1;
                        const C_2 = 2;
                        const C_3 = 3;
                        const D_4 = 4;

                        public function foo($i)
                        {
                            return $i;
                        }
                    }

                    $a = new A();
                    $a->foo(5);
                    ',
                'error_message' => 'InvalidArgument',
            ],
            'correctMessage' => [
                'code' => '<?php
                    class S {
                        public const ZERO = 0;
                        public const ONE  = 1;
                    }

                    /**
                     * @param S::* $s
                     */
                    function foo(int $s): string {
                        return [1 => "a", 2 => "b"][$s];
                    }',
                'error_message' => "offset \$s of value '0|1",
            ],
            'constantWithMissingClass' => [
                'code' => '<?php
                    class Subject
                    {
                        public const DATA = [
                            MissingClass::TAG_DATA,
                        ];

                        public function execute(): void
                        {
                            /** @psalm-suppress InvalidArrayOffset */
                            if (self::DATA["a"]);
                        }
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'duplicateConstants' => [
                'code' => '<?php
                    class A {
                        public const B = 1;
                        public const B = 2;
                    }
                ',
                'error_message' => 'DuplicateConstant',
            ],
            'constantDuplicatesEnumCase' => [
                'code' => '<?php
                    enum State {
                        case Open;
                        public const Open = 1;
                    }
                ',
                'error_message' => 'DuplicateConstant',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumCaseDuplicatesConstant' => [
                'code' => '<?php
                    enum State {
                        public const Open = 1;
                        case Open;
                    }
                ',
                'error_message' => 'DuplicateConstant',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'returnValueofNonExistentConstant' => [
                'code' => '<?php
                    class Foo
                    {
                        public const BAR = ["bar"];

                        /**
                         * @return value-of<self::BAT>
                         */
                        public function bar(): string
                        {
                            return self::BAR[0];
                        }
                    }
                ',
                'error_message' => 'UnresolvableConstant',
            ],
            'returnValueofStaticConstant' => [
                'code' => '<?php
                    class Foo
                    {
                        public const BAR = ["bar"];

                        /**
                         * @return value-of<static::BAR>
                         */
                        public function bar(): string
                        {
                            return static::BAR[0];
                        }
                    }
                ',
                'error_message' => 'UnresolvableConstant',
            ],
            'takeKeyofNonExistentConstant' => [
                'code' => '<?php
                    class Foo
                    {
                        public const BAR = ["bar"];

                        /**
                         * @param key-of<self::BAT> $key
                         */
                        public function bar(int $key): string
                        {
                            return static::BAR[$key];
                        }
                    }
                ',
                'error_message' => 'UnresolvableConstant',
            ],
            'takeKeyofStaticConstant' => [
                'code' => '<?php
                    class Foo
                    {
                        public const BAR = ["bar"];

                        /**
                         * @param key-of<static::BAR> $key
                         */
                        public function bar(int $key): string
                        {
                            return static::BAR[$key];
                        }
                    }
                ',
                'error_message' => 'UnresolvableConstant',
            ],
            'keyOfAStaticConstantRejectsAnotherKey' => [
                'code' => '<?php
                    abstract class Model {
                        const array FIELDS = [];

                        /** @param key-of<static::FIELDS> $field */
                        public static function get(string $field): void {}
                    }

                    final class User extends Model {
                        const array FIELDS = ["name" => 1];
                    }

                    User::get("name");
                    User::get("nope");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:31',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'invalidConstantAssignmentType' => [
                'code' => '<?php
                    class Foo
                    {
                        /** @var int */
                        public const BAR = "bar";
                    }
                ',
                'error_message' => "InvalidConstantAssignmentValue",
            ],
            'invalidConstantAssignmentTypeBesideAnUnknownItem' => [
                'code' => '<?php
                    class A {
                        /** @var array<string, int> */
                        public const B = ["a" => "b", "c" => self::UNKNOWN];
                    }',
                'error_message' => 'cannot be assigned type array{a: \'b\', c: mixed',
                'error_levels' => ['UndefinedConstant'],
            ],
            'invalidConstantAssignmentTypeUnderAnUnknownItem' => [
                'code' => '<?php
                    class A {
                        /** @var iterable<string, class-string> */
                        public const B = [1 => self::UNKNOWN];
                    }',
                'error_message' => 'cannot be assigned type array{1: mixed',
                'error_levels' => ['UndefinedConstant'],
            ],
            'invalidConstantAssignmentTypeNonEmptyArrayUnderAnUnknownItem' => [
                'code' => '<?php
                    class A {
                        /** @var non-empty-array<int, class-string> */
                        public const B = ["a" => self::UNKNOWN];
                    }',
                'error_message' => 'cannot be assigned type array{a: mixed',
                'error_levels' => ['UndefinedConstant'],
            ],
            'invalidConstantAssignmentTypeUndeclaredKeyBesideAnUnknownItem' => [
                'code' => '<?php
                    class A {
                        /** @var list<array{a: class-string}> */
                        public const B = [["a" => self::UNKNOWN, "b" => 1]];
                    }',
                'error_message' => 'cannot be assigned type list{array{a: mixed, b: 1',
                'error_levels' => ['UndefinedConstant'],
            ],
            'invalidConstantAssignmentTypeOrUnknown' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public const B = PHP_VERSION_ID > 80000 ? "a" : self::UNKNOWN;
                    }',
                'error_message' => 'cannot be assigned type \'a\'|mixed',
                'error_levels' => ['UndefinedConstant'],
            ],
            'invalidConstantAssignmentTypeOfAClosureTakingMixed' => [
                'code' => '<?php
                    /** @param ArrayObject<int, mixed> $a */
                    function takesMixed(ArrayObject $a): int { return count($a); }

                    class A {
                        /** @var Closure(ArrayObject<int, int>): int */
                        public const B = takesMixed(...);
                    }',
                'error_message' => 'InvalidConstantAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'invalidConstantAssignmentTypeResolvedLate' => [
                'code' => '<?php
                    class Foo
                    {
                        /** @var int */
                        public const BAR = "bar" . self::BAZ;
                        public const BAZ = "baz";
                        public const BARBAZ = self::BAR . self::BAZ;
                    }
                ',
                'error_message' => "InvalidConstantAssignmentValue",
            ],
            'classConstContravariant' => [
                'code' => '<?php
                    abstract class A {
                        /** @var non-empty-string */
                        public const CONTRAVARIANT = "foo";
                    }

                    abstract class B extends A {}

                    abstract class C extends B {
                        /** @var string */
                        public const CONTRAVARIANT = "";
                    }
                ',
                'error_message' => "LessSpecificClassConstantType",
            ],
            'classConstAmbiguousInherit' => [
                'code' => '<?php
                    interface Foo
                    {
                        /** @var non-empty-string */
                        public const BAR="baz";
                    }

                    interface Bar extends Foo {}

                    class Baz
                    {
                        /** @var non-empty-string */
                        public const BAR="foobar";
                    }

                    class BarBaz extends Baz implements Bar
                    {
                    }
                ',
                'error_message' => 'AmbiguousConstantInheritance',
            ],
            'constantInheritedThroughParentClassFromAnotherInterfaceIsAmbiguous' => [
                'code' => <<<'PHP'
                    <?php
                    interface FieldInterface {
                        public const KEY = 'field';
                    }

                    interface PaginationInterface {
                        public const KEY = 'pagination';
                    }

                    abstract class Field implements FieldInterface {}

                    abstract class Pagination extends Field implements PaginationInterface {}
                    PHP,
                'error_message' => 'AmbiguousConstantInheritance',
            ],
            'constantDeclaredAgainByTheParentClassIsAmbiguous' => [
                'code' => '<?php
                    interface A { const X = 1; }
                    interface B { const X = 2; }
                    class P implements A { const X = 1; }
                    class C extends P implements B {}',
                'error_message' => 'AmbiguousConstantInheritance - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:',
                'error_levels' => ['InvalidClassConstantType'],
                'php_version' => '8.1',
            ],
            'overrideClassConstFromInterface' => [
                'code' => '<?php
                    interface Foo
                    {
                        /** @var non-empty-string */
                        public const BAR="baz";
                    }

                    interface Bar extends Foo {}

                    class Baz implements Bar
                    {
                        /** @var non-empty-string */
                        public const BAR="foobar";
                    }
                ',
                'error_message' => 'OverriddenInterfaceConstant',
            ],
            'overrideClassConstFromInterfaceWithInterface' => [
                'code' => '<?php
                    interface Foo
                    {
                        /** @var non-empty-string */
                        public const BAR="baz";
                    }

                    interface Bar extends Foo
                    {
                        /** @var non-empty-string */
                        public const BAR="bar";
                    }
                ',
                'error_message' => 'OverriddenInterfaceConstant',
            ],
            'overrideClassConstFromInterfaceWithExtraIrrelevantInterface' => [
                'code' => '<?php
                    interface Foo
                    {
                        /** @var non-empty-string */
                        public const BAR="baz";
                    }

                    interface Bar {}

                    class Baz implements Foo, Bar
                    {
                        public const BAR="";
                    }
                ',
                'error_message' => "InvalidClassConstantType",
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'overrideWhoseValueNamesAConstantOfAnotherType' => [
                'code' => '<?php
                    final class Values {
                        public const NAME = "name";
                    }

                    class Base {
                        /** @var int */
                        public const LIMIT = 10;
                    }

                    final class Child extends Base {
                        public const LIMIT = Values::NAME;
                    }
                ',
                'error_message' => 'InvalidClassConstantType - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:38',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'constantOfUnknownKeysIsAnArray' => [
                'code' => '<?php
                    /** @psalm-suppress MissingReturnType */
                    function read() { return getenv("x"); }
                    define("READ", read());

                    final class A {
                        /** @var int */
                        public const X = [READ => "a"];
                    }
                ',
                'error_message' => 'InvalidConstantAssignmentValue',
                'error_levels' => ['MixedArrayOffset'],
                'php_version' => '8.1',
            ],
            'constantOfUnknownKeysWithAValueOfAnotherType' => [
                'code' => '<?php
                    /** @psalm-suppress MissingReturnType */
                    function read() { return getenv("x"); }
                    define("READ", read());

                    final class A {
                        /** @var array<string, int> */
                        public const X = [READ => "a"];
                    }
                ',
                'error_message' => 'InvalidConstantAssignmentValue',
                'error_levels' => ['MixedArrayOffset'],
                'php_version' => '8.1',
            ],
            'constantWithANestedArrayOfUnknownKeys' => [
                'code' => '<?php
                    /** @psalm-suppress MissingReturnType */
                    function read() { return getenv("x"); }
                    define("READ", read());

                    final class A {
                        /** @var array{a: int} */
                        public const X = ["a" => [READ => 1]];
                    }
                ',
                'error_message' => 'InvalidConstantAssignmentValue',
                'error_levels' => ['MixedArrayOffset'],
                'php_version' => '8.1',
            ],
            'overrideWhoseValueNamesAConstantOfPhp' => [
                'code' => '<?php
                    final class Values {
                        public const LIMIT = 5;
                    }

                    class Base {
                        /** @var int */
                        public const X = 1;
                    }

                    final class Child extends Base {
                        public const X = Values::LIMIT === 5 ? PHP_OS : PHP_EOL;
                    }
                ',
                'error_message' => 'InvalidClassConstantType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'overrideWhoseValueCalculatesWithAConstantOfPhp' => [
                'code' => '<?php
                    final class Values {
                        public const LIMIT = 5;
                    }

                    class Base {
                        /** @var string */
                        public const X = "";
                    }

                    final class Child extends Base {
                        public const X = PHP_INT_SIZE * Values::LIMIT;
                    }
                ',
                'error_message' => 'InvalidClassConstantType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'overrideWhoseKeyIsAConstantOfPhp' => [
                'code' => '<?php
                    final class Values {
                        public const LIMIT = 5;
                    }

                    class Base {
                        /** @var array<int, int> */
                        public const X = [];
                    }

                    final class Child extends Base {
                        public const X = [PHP_OS => Values::LIMIT];
                    }
                ',
                'error_message' => 'InvalidClassConstantType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'overrideByAnArrayOfUnknownKeysWithAValueOfAnotherType' => [
                'code' => '<?php
                    final class Values {
                        public const LIMIT = 5;
                    }

                    class Base {
                        /** @var array<string, int> */
                        public const X = [];
                    }

                    final class Child extends Base {
                        public const X = [Missing::KEY => "a"];
                    }
                ',
                'error_message' => 'InvalidClassConstantType',
                'error_levels' => ['UndefinedClass', 'MixedArrayOffset'],
                'php_version' => '8.1',
            ],
            'interfaceConstantOverriddenByAConstantOfAnotherType' => [
                'code' => '<?php
                    final class Values {
                        public const NAME = "name";
                    }

                    interface HasLimit {
                        /** @var int */
                        public const LIMIT = 10;
                    }

                    enum Level implements HasLimit {
                        case Low;
                        public const LIMIT = Values::NAME;
                    }
                ',
                'error_message' => 'InvalidClassConstantType - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'overrideOfAConstantWhoseValueNamesAnother' => [
                'code' => '<?php
                    final class Values {
                        public const LIMIT = 10;
                    }

                    class Base {
                        public const LIMIT = Values::LIMIT;
                    }

                    final class Child extends Base {
                        public const LIMIT = "none";
                    }
                ',
                'error_message' => 'InvalidClassConstantType - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:38',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'circularOverrideOfAConstantOfAnotherType' => [
                'code' => '<?php
                    final class Values {
                        public const LIMIT = 10;
                    }

                    class Base {
                        public const LIMIT = Values::LIMIT;
                    }

                    final class Child extends Base {
                        public const LIMIT = self::LIMIT . "a";
                    }
                ',
                'error_message' => 'InvalidClassConstantType - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:38',
                'error_levels' => ['CircularReference', 'MixedOperand'],
                'php_version' => '8.1',
            ],
            'overrideViolatingTheNativeTypeOfTheParentConstant' => [
                'code' => '<?php
                    class Base {
                        public const int LIMIT = 10;
                    }

                    final class Child extends Base {
                        public const int|string LIMIT = "unlimited";
                    }
                ',
                'error_message' => 'does not satisfy the type "int" inherited from Base::LIMIT',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'overrideViolatingTheDocblockTypeOfANativelyTypedConstant' => [
                'code' => '<?php
                    class Base {
                        /** @var positive-int */
                        public const int LIMIT = 10;
                    }

                    final class Child extends Base {
                        public const int LIMIT = -1;
                    }
                ',
                'error_message' => 'InvalidClassConstantType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'overrideFinalClassConstFromExtendedClass' => [
                'code' => '<?php
                    class Foo
                    {
                        /** @var string */
                        final public const BAR="baz";
                    }

                    class Baz extends Foo
                    {
                        /** @var string */
                        public const BAR="foobar";
                    }
                ',
                'error_message' => "OverriddenFinalConstant",
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'overrideFinalClassConstFromImplementedInterface' => [
                'code' => '<?php
                    interface Foo
                    {
                        /** @var string */
                        final public const BAR="baz";
                    }

                    class Baz implements Foo
                    {
                        /** @var string */
                        public const BAR="foobar";
                    }
                ',
                'error_message' => "OverriddenFinalConstant",
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'finalConstantIsIllegalBefore8.1' => [
                'code' => '<?php
                    class Foo
                    {
                        /** @var string */
                        final public const BAR="baz";
                    }
                ',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:44',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classStringIsRequiredToAccessClassConstant' => [
                'code' => '<?php
                    class Foo {
                        public const BAR = "bar";
                    }

                    $class = "Foo";

                    $class::BAR;
                ',
                'error_message' => 'InvalidStringClass',
            ],
            'integerOverflowInArrayKey' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        // PHP_INT_MAX + 1
                        public const IO = [9223372036854775808 => 1];
                    }
                    PHP,
                'error_message' => 'InvalidArrayOffset',
            ],
            'autoincrementOverflow' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        public const I = [
                            9223372036854775807 => 0,
                            1, // this is a fatal error
                        ];
                    }
                    PHP,
                'error_message' => 'InvalidArrayOffset',
            ],
            'autoincrementOverflowWithUnpack' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        public const I = [
                            9223372036854775807 => 0,
                            ...[1], // this is a fatal error
                        ];
                    }
                    PHP,
                'error_message' => 'InvalidArrayOffset',
            ],
            'unsupportedDynamicFetch' => [
                'code' => '<?php
                    class C {
                        const A = 0;
                    }

                    $a = C::{"A"};
                ',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'unsupportedDynamicFetchOnAnInstance' => [
                'code' => '<?php
                    class C {
                        const A = 0;
                    }

                    function f(C $c): void {
                        echo $c::{"A"};
                    }
                ',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'unsupportedDynamicFetchOnAnExpression' => [
                'code' => '<?php
                    class C {
                        const A = 0;
                    }

                    $a = (new C())::{"A"};
                ',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'undefinedConstantAfterANegatedDefinedCheck' => [
                'code' => '<?php
                    if (!defined("AAA")) {
                        define("NOT_DEFINED", 1);
                    }

                    echo ZZZ;',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:26 - Const ZZZ is not defined',
            ],
            'repeatedTypeCheckOfAConstantAfterADefinedCheck' => [
                'code' => '<?php
                    function path(): string {
                        if (defined("APP_ROOT") && is_string(APP_ROOT) && is_string(APP_ROOT)) {
                            return APP_ROOT;
                        }

                        return "";
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:75 - Type string for APP_ROOT is always string',
            ],
            'typeCheckOfAConstantDoesNotNarrowItAfterTheIf' => [
                'code' => '<?php
                    function path(): string {
                        if (defined("APP_ROOT") && is_string(APP_ROOT)) {
                            echo APP_ROOT;
                        }

                        return APP_ROOT . "/";
                    }',
                'error_message' => 'MixedOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'typeCheckOfAnUndefinedConstantWithoutADefinedCheck' => [
                'code' => '<?php
                    function path(): string {
                        if (is_string(APP_ROOT)) {
                            return APP_ROOT;
                        }

                        return "";
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:39',
            ],
            'narrowingAStaticClassConstantDoesNotNarrowSelf' => [
                'code' => '<?php
                    function greet(string $name): void {
                        echo $name;
                    }

                    abstract class Base {
                        /** @var string|null */
                        const NAME = null;

                        public static function run(): void {
                            if (static::NAME !== null) {
                                greet(self::NAME);
                            }
                        }
                    }',
                'error_message' => 'NullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:39',
            ],
            'staticClassConstantIsNullableOutsideTheCheck' => [
                'code' => '<?php
                    function greet(string $name): void {
                        echo $name;
                    }

                    abstract class Base {
                        /** @var string|null */
                        const NAME = null;

                        public static function run(): void {
                            greet(static::NAME);
                        }
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:35',
            ],
            'nonFinalConstantFetchedOnNarrowedInstanceIsMixed' => [
                'code' => '<?php
                    class Clazz {
                        public const NAME = "string";

                        public function test(object $c): int {
                            if (!$c instanceof Clazz) {
                                return 0;
                            }

                            return strlen($c::NAME);
                        }
                    }',
                'error_message' => 'MixedArgument',
                'error_levels' => ['MissingClassConstType'],
                'php_version' => '8.1',
            ],
            'constantOfAnotherNamespaceOfTheFileIsUndefined' => [
                'code' => '<?php
                    namespace Lib {
                        const ONLY_LIB = 1;
                    }

                    namespace Other {
                        echo ONLY_LIB;
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'undefinedFullyQualifiedNamespacedConstantDoesNotFallBackToGlobal' => [
                'code' => '<?php
                    namespace Other;

                    /** @return 2 */
                    function viaUnknownFullyQualified(): int {
                        return \\Lib\\PHP_INT_SIZE;
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'undefinedQualifiedNamespacedConstantDoesNotFallBackToGlobal' => [
                'code' => '<?php
                    namespace {
                        const LOCAL_MODE = 1;
                    }

                    namespace Other {
                        echo Missing\\LOCAL_MODE;
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'undefinedAliasedConstantDoesNotFallBackToGlobal' => [
                'code' => '<?php
                    namespace Other;

                    use const Missing\\PHP_INT_SIZE as SIZE;

                    echo SIZE;',
                'error_message' => 'UndefinedConstant',
            ],
            'phpIntMinIsNeverPositive' => [
                'code' => '<?php
                    $min = PHP_INT_MIN;
                    if ($min > 0) {}
                ',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'phpDebugIsNeverIntSincePhp84' => [
                'code' => '<?php
                    if (PHP_DEBUG === 1) {}
                ',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'intMaxIsNeverSmall' => [
                'code' => '<?php
                    $foo = PHP_INT_MAX;

                    if ($foo < 5) {
                        echo "impossible";
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
        ];
    }
}
