<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Exception\ConfigException;
use Psalm\Exception\InvalidClasslikeOverrideException;
use Psalm\Exception\InvalidMethodOverrideException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\PluginRegistrationSocket;
use Psalm\Storage\Capabilities;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Type;
use Psalm\Type\Union;

use function array_column;
use function array_map;
use function array_values;
use function assert;
use function basename;
use function dirname;
use function explode;
use function file_put_contents;
use function getcwd;
use function implode;
use function in_array;
use function is_dir;
use function json_encode;
use function mkdir;
use function rename;
use function reset;
use function strlen;
use function strpos;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

final class StubTest extends DeferredAnalyzerTestCase
{
    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // hack to isolate Psalm from PHPUnit cli arguments
        global $argv;
        $argv = [];

        new TestConfig();
    }

    private function getProjectAnalyzerWithConfig(Config $config, string $php_version = '7.4'): ProjectAnalyzer
    {
        $project_analyzer = new ProjectAnalyzer(
            $config,
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );
        $project_analyzer->initExtraFiles();
        $project_analyzer->initProjectFiles();
        $project_analyzer->setPhpVersion($php_version, 'tests');

        $config->setIncludeCollector(new IncludeCollector());
        $config->visitComposerAutoloadFiles($project_analyzer, null);

        return $project_analyzer;
    }

    public function testNonexistentStubFile(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Cannot resolve stubfile path');
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            Config::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="stubs/invalidfile.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );
    }

    public function testNonexistentStubDirectory(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Cannot resolve stubs directory path');
        TestConfig::loadFromXML(
            dirname(__DIR__),
            '<?xml version="1.0"?>
            <psalm
                errorLevel="1"
            >
                <projectFiles>
                    <directory name="src" />
                </projectFiles>

                <stubs>
                    <directory name="tests/fixtures/invalid_stubs_directory" />
                </stubs>
            </psalm>',
        );
    }

    public function testStubDirectoryDeclaresItsStubsRecursively(): void
    {
        $config = TestConfig::loadFromXML(
            dirname(__DIR__),
            '<?xml version="1.0"?>
            <psalm
                errorLevel="1"
            >
                <projectFiles>
                    <directory name="src" />
                </projectFiles>

                <stubs>
                    <directory name="tests/fixtures/stubs_directory" />
                </stubs>
            </psalm>',
        );

        $directory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR
            . 'fixtures' . DIRECTORY_SEPARATOR . 'stubs_directory' . DIRECTORY_SEPARATOR;

        $this->assertSame(
            [
                $directory . 'nested' . DIRECTORY_SEPARATOR . 'two.php',
                $directory . 'one.phpstub',
            ],
            array_values($config->getStubFiles()),
        );
    }

    public function testStubDirectoryWithPreloadedClassesIsNotAPlainStubFile(): void
    {
        $config = TestConfig::loadFromXML(
            dirname(__DIR__),
            '<?xml version="1.0"?>
            <psalm
                errorLevel="1"
            >
                <projectFiles>
                    <directory name="src" />
                </projectFiles>

                <stubs>
                    <directory name="tests/fixtures/stubs_directory" preloadClasses="true" />
                </stubs>
            </psalm>',
        );

        $this->assertSame([], $config->getStubFiles());

        $directory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR
            . 'fixtures' . DIRECTORY_SEPARATOR . 'stubs_directory' . DIRECTORY_SEPARATOR;

        $this->assertSame(
            [
                $directory . 'nested' . DIRECTORY_SEPARATOR . 'two.php',
                $directory . 'one.phpstub',
            ],
            array_values($config->getPreloadedStubFiles()),
        );
    }

    public function testStubDirectoryMustBeADirectory(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Cannot resolve stubs directory path');
        TestConfig::loadFromXML(
            dirname(__DIR__),
            '<?xml version="1.0"?>
            <psalm
                errorLevel="1"
            >
                <projectFiles>
                    <directory name="src" />
                </projectFiles>

                <stubs>
                    <directory name="tests/fixtures/stubs_directory/one.phpstub" />
                </stubs>
            </psalm>',
        );
    }

    public function testStubDirectoryByAbsolutePathAndNextToStubFiles(): void
    {
        $fixtures = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fixtures';

        $config = TestConfig::loadFromXML(
            dirname(__DIR__),
            '<?xml version="1.0"?>
            <psalm
                errorLevel="1"
            >
                <projectFiles>
                    <directory name="src" />
                </projectFiles>

                <stubs>
                    <file name="tests/fixtures/stubs/systemclass.phpstub" />
                    <directory name="' . $fixtures . DIRECTORY_SEPARATOR . 'stubs_directory' . '" />
                </stubs>
            </psalm>',
        );

        $this->assertSame(
            [
                $fixtures . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'systemclass.phpstub',
                $fixtures . DIRECTORY_SEPARATOR . 'stubs_directory' . DIRECTORY_SEPARATOR . 'nested'
                    . DIRECTORY_SEPARATOR . 'two.php',
                $fixtures . DIRECTORY_SEPARATOR . 'stubs_directory' . DIRECTORY_SEPARATOR . 'one.phpstub',
            ],
            array_values($config->getStubFiles()),
        );
    }

    public function testStubDirectoriesAndFilesFollowTheOrderOfTheConfig(): void
    {
        $fixtures = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fixtures';

        $config = TestConfig::loadFromXML(
            dirname(__DIR__),
            '<?xml version="1.0"?>
            <psalm
                errorLevel="1"
            >
                <projectFiles>
                    <directory name="src" />
                </projectFiles>

                <stubs>
                    <file name="tests/fixtures/stubs/systemclass.phpstub" />
                    <directory name="tests/fixtures/stubs_directory" />
                    <file name="tests/fixtures/stubs/DomainException.phpstub" />
                </stubs>
            </psalm>',
        );

        $this->assertSame(
            [
                $fixtures . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'systemclass.phpstub',
                $fixtures . DIRECTORY_SEPARATOR . 'stubs_directory' . DIRECTORY_SEPARATOR . 'nested'
                    . DIRECTORY_SEPARATOR . 'two.php',
                $fixtures . DIRECTORY_SEPARATOR . 'stubs_directory' . DIRECTORY_SEPARATOR . 'one.phpstub',
                $fixtures . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'DomainException.phpstub',
            ],
            array_values($config->getStubFiles()),
        );
    }

    #[DataProvider('providerStubDirectoryPreloadClasses')]
    public function testStubDirectoryPreloadClassesAttribute(string $attribute, bool $is_preloaded): void
    {
        $config = TestConfig::loadFromXML(
            dirname(__DIR__),
            '<?xml version="1.0"?>
            <psalm
                errorLevel="1"
            >
                <projectFiles>
                    <directory name="src" />
                </projectFiles>

                <stubs>
                    <directory name="tests/fixtures/stubs_directory"' . $attribute . ' />
                </stubs>
            </psalm>',
        );

        $this->assertCount($is_preloaded ? 0 : 2, $config->getStubFiles());
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, bool}>
     */
    public static function providerStubDirectoryPreloadClasses(): iterable
    {
        yield 'without the attribute' => ['', false];
        yield 'true' => [' preloadClasses="true"', true];
        yield '1' => [' preloadClasses="1"', true];
        yield 'false' => [' preloadClasses="false"', false];
        yield '0' => [' preloadClasses="0"', false];
    }

    public function testStubDirectoryFunctions(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <directory name="tests/fixtures/stubs_directory" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $a = stub_directory_one();
                $b = stub_directory_two();',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testNativeFunctionStubbedInAPhpFileIsUndefinedBelowItsVersion(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UndefinedFunction');

        $this->analyzeWithNativeFunctionStub(
            '<?php
                echo fdiv(1.0, 2.0);',
        );
    }

    /**
     * Analyses the code with a `.php` stub of a native function, written at run time since PHP cannot lint
     * a file that redeclares it.
     */
    private function analyzeWithNativeFunctionStub(string $code): void
    {
        $temp_path = (string) tempnam(sys_get_temp_dir(), 'psalm_native_function_stub');
        $stub_path = $temp_path . '.php';
        rename($temp_path, $stub_path);
        file_put_contents(
            $stub_path,
            '<?php
                function fdiv(float $num1, float $num2): float {}',
        );

        try {
            $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
                TestConfig::loadFromXML(
                    dirname(__DIR__),
                    '<?xml version="1.0"?>
                    <psalm
                        errorLevel="1"
                    >
                        <projectFiles>
                            <directory name="src" />
                        </projectFiles>

                        <stubs>
                            <file name="' . $stub_path . '" />
                        </stubs>
                    </psalm>',
                ),
            );

            $file_path = (string) getcwd() . '/src/somefile.php';

            $this->addFile($file_path, $code);

            $this->analyzeFile($file_path, new Context());
        } finally {
            unlink($stub_path);
        }
    }

    public function testUnannotatedStubbedConstructorWithAnEmptyBodyIsImpure(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('ImpureMethodCall');

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/empty_constructor.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @psalm-pure */
                function make(): StubbedWithEmptyConstructor {
                    return new StubbedWithEmptyConstructor(1);
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubbedClassHasTheInterfaceMethodsItLeavesOut(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/class_leaving_out_interface_methods.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param StubbedCollection<string> $collection */
                function read(StubbedCollection $collection): void {
                    $count = $collection->count();
                    /** @psalm-check-type-exact $count = int */

                    $first = $collection[0];
                    /** @psalm-check-type-exact $first = string */

                    $collection[] = "a";

                    foreach ($collection as $key => $value) {
                        /** @psalm-check-type-exact $key = int */
                        /** @psalm-check-type-exact $value = string */
                    }
                }

                /** @extends StubbedCollection<int> */
                final class IntCollection extends StubbedCollection {}

                function readInts(IntCollection $collection): void {
                    $first = $collection[0];
                    /** @psalm-check-type-exact $first = int */
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubbedClassChecksTheInterfaceMethodsItLeavesOut(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidArgument');

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/class_leaving_out_interface_methods.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param StubbedCollection<string> $collection */
                function write(StubbedCollection $collection): void {
                    $collection[] = 1;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubbedMethodKeepsItsParamsOverTheMethodTagOfTheClass(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            "Argument 1 of TaggedForeignKey::onDelete expects 'cascade'|'restrict', but 'cascad' provided",
        );

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/method_tag_class.phpstub" />
                        <file name="tests/fixtures/stubs/method_tag_class_override.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(TaggedForeignKey $key): void {
                    $key->onDelete("cascad");
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubReplacesInheritedTemplateBindings(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm errorLevel="1">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <stubs>
                        <file name="tests/fixtures/stubs/template_bindings.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $vendor = dirname(__DIR__) . '/vendor/interfaces.php';
        $this->addFile(
            $vendor,
            '<?php
                class Foo {}
                class SubFoo extends Foo {}
                /** @template O = string */
                interface Pipe {
                    /** @return O */
                    public function out(): mixed;
                }
                /** @template T of Foo */
                interface Reader {
                    /** @return T */
                    public function read(): mixed;
                }',
        );
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToShallowScan($vendor);
        $codebase->scanFiles();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                abstract class BarePipe implements Pipe {}
                /** @psalm-suppress MissingTemplateParam */
                abstract class BareReader implements Reader {}
                /** @var BarePipe $pipe */
                $out = $pipe->out();
                /** @var BareReader $reader */
                $read = $reader->read();',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);
        $this->assertContextVars(['$out===' => 'int', '$read===' => 'SubFoo'], $context);
    }

    private function analyzeStubPseudoMethodCode(string $code): Context
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm errorLevel="1">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/stub_pseudo_method.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        // the real classes are scanned before the stub, like the ones of a library
        $codebase = $this->project_analyzer->getCodebase();

        foreach (['Facade', 'DB', 'Cache'] as $file) {
            $codebase->scanner->addFileToShallowScan(
                dirname(__DIR__) . '/tests/fixtures/stub_pseudo_method/' . $file . '.php',
            );
        }

        $codebase->scanFiles();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile($file_path, $code);

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        return $context;
    }

    public function testMethodOfAStubWinsOverPseudoMethodOfTheRealClass(): void
    {
        $context = $this->analyzeStubPseudoMethodCode(
            '<?php
                use StubPseudoMethod\Cache;
                use StubPseudoMethod\ChildDB;
                use StubPseudoMethod\DB;
                use StubPseudoMethod\Facade;
                use StubPseudoMethod\StubWithOwnPseudoMethod;

                /**
                 * @method static non-empty-string both()
                 * @method non-empty-string bothOnInstance()
                 */
                class Plain extends Facade
                {
                    public static function both(): string
                    {
                        return "a";
                    }

                    public function bothOnInstance(): string
                    {
                        return "a";
                    }
                }

                // a stub declares the method
                $static = DB::transaction(fn(): int => 5);
                $instance = (new DB())->run(fn(): string => "a");
                $same_file = Cache::remember(fn(): float => 1.5);
                $static_replaces_instance = (new DB())->instanceByStatic();
                $child_static = ChildDB::transaction(fn(): int => 5);
                $child_instance = (new ChildDB())->run(fn(): string => "a");

                // a stub does not declare it, or the method is not public
                $untouched_static = DB::untouched();
                $untouched_instance = (new DB())->untouchedOnInstance();
                $child_untouched = ChildDB::untouched();
                $not_public_static = DB::notPublic();
                $private = (new DB())->secret();

                // the `@method` and the method are in the same declaration
                $own_in_stub = StubWithOwnPseudoMethod::own();
                $plain_static = Plain::both();
                $plain_instance = (new Plain())->bothOnInstance();',
        );

        $this->assertContextVars(
            [
                '$static===' => '5',
                '$instance===' => '\'a\'',
                '$same_file===' => 'float(1.5)',
                '$static_replaces_instance===' => 'int',
                '$child_static===' => '5',
                '$child_instance===' => '\'a\'',
                '$untouched_static===' => 'string',
                '$untouched_instance===' => 'string',
                '$child_untouched===' => 'string',
                '$not_public_static===' => 'string',
                '$private===' => 'string',
                '$own_in_stub===' => 'string',
                '$plain_static===' => 'non-empty-string',
                '$plain_instance===' => 'non-empty-string',
            ],
            $context,
        );
    }

    public function testMethodAStubAddsToAParentWinsOverTheOneOfItsAncestor(): void
    {
        $context = $this->analyzeStubPseudoMethodCode(
            '<?php
                use StubPseudoMethod\ChildDB;
                use StubPseudoMethod\DB;
                use StubPseudoMethod\GreetingDB;

                $parent = DB::inherited();
                $child = ChildDB::inherited();
                $child_instance = (new ChildDB())->inheritedOnInstance();

                // the methods the child declares or takes from a trait stay
                $own = GreetingDB::inherited();
                $trait = (new GreetingDB())->greet();
                $trait_alias = (new GreetingDB())->hello();

                // a method and `@method` of the real class the stub leaves out
                $not_in_stub = DB::notInStub();
                $child_not_in_stub = ChildDB::notInStub();

                // the docblock of the stub needs the __invoke() ChildDB inherits while the stub is scanned
                $callback = DB::options()["callback"]();',
        );

        $this->assertContextVars(
            [
                '$parent===' => 'non-empty-string',
                '$child===' => 'non-empty-string',
                '$child_instance===' => 'non-empty-string',
                '$own===' => 'numeric-string',
                '$trait===' => 'int',
                '$trait_alias===' => 'int',
                '$not_in_stub===' => 'non-empty-string',
                '$child_not_in_stub===' => 'non-empty-string',
                '$callback===' => 'int',
            ],
            $context,
        );
    }

    public function testInstanceMethodOfAStubWinsOverStaticPseudoMethodOfTheRealClass(): void
    {
        $context = $this->analyzeStubPseudoMethodCode(
            '<?php
                use StubPseudoMethod\DB;

                $instance = (new DB())->staticByInstance();',
        );

        $this->assertContextVars(['$instance===' => 'int'], $context);
    }

    /**
     * The `@method static` that made the static call valid is gone, so the call reports the stub's instance method.
     */
    public function testStaticCallOfInstanceMethodOfAStubReportsTheStubMethod(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            'InvalidStaticInvocation - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:27 - '
            . 'Method StubPseudoMethod\DB::staticByInstance is not static, but is called statically',
        );

        $this->analyzeStubPseudoMethodCode(
            '<?php
                use StubPseudoMethod\DB;

                $static = DB::staticByInstance();',
        );
    }

    public function testStubFileClass(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/systemclass.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace A\B\C;

                $a = new \SystemClass();
                $b = $a->foo(5, "hello");
                $c = \SystemClass::bar(5, "hello");
                echo \SystemClass::HELLO;',
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @psalm-pure
     */
    private function getOperatingSystemStyledPath(string $file): string
    {
        return implode(DIRECTORY_SEPARATOR, explode('/', $file));
    }

    public function testLoadStubFileWithRelativePath(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <stubs>
                        <file name="./tests/../tests/fixtures/stubs/systemclass.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $path = $this->getOperatingSystemStyledPath('tests/fixtures/stubs/systemclass.phpstub');
        $stub_files = $this->project_analyzer->getConfig()->getStubFiles();
        assert(!empty($stub_files));
        $this->assertStringContainsString($path, reset($stub_files));
    }

    public function testLoadStubFileWithAbsolutePath(): void
    {
        $runDir = dirname(__DIR__);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                $runDir,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <stubs>
                        <file name="' . $runDir . '/tests/fixtures/stubs/systemclass.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $path = $this->getOperatingSystemStyledPath('tests/fixtures/stubs/systemclass.phpstub');
        $stub_files = $this->project_analyzer->getConfig()->getStubFiles();
        assert(!empty($stub_files));
        $this->assertStringContainsString($path, reset($stub_files));
    }

    public function testStubClassConstantTakesTheTypeOfItsVarDocblock(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/class_constant_var.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $a = BuildDependentConstants::HAS_FEATURE;
                $b = BuildDependentConstants::VERSION;
                $c = BuildDependentConstants::FIXED;
                $d = ArrayObject::ARRAY_AS_PROPS;

                function feature(): string {
                    return BuildDependentConstants::HAS_FEATURE ? "yes" : "no";
                }

                function version(): bool {
                    return BuildDependentConstants::VERSION === "2.0";
                }',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('bool', $context->vars_in_scope['$a']->getId());
        $this->assertSame('string', $context->vars_in_scope['$b']->getId());
        $this->assertSame('3', $context->vars_in_scope['$c']->getId());
        $this->assertSame('int', $context->vars_in_scope['$d']->getId());
    }

    public function testStubClassConstantWhoseDocblockNamesOtherConstantsHasTheirTypes(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $this->addStubFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'http.phpstub',
            '<?php
                final class Http {
                    public const STATUS_OK = 200;
                    public const STATUS_NOT_FOUND = 404;
                    /** @var Http::STATUS_* */
                    public const DEFAULT_STATUS = 200;
                    /** @var self::STATUS_OK|Other::X */
                    public const OK_OR_OTHER = 200;
                    /** @var Http::LOOP */
                    public const LOOP = 200;
                }

                class Other {
                    /** @var self::Y */
                    public const X = 5;
                    /** @var 5|6 */
                    public const Y = 5;
                }

                final class Child extends Other {}',
        );

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $a = Http::DEFAULT_STATUS;
                $b = Http::OK_OR_OTHER;
                $c = Child::X;
                $d = Http::LOOP;

                /** @param Child::X $x */
                function takesX(int $x): int {
                    return $x;
                }',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('200|404', $context->vars_in_scope['$a']->getId());
        $this->assertSame('5|6|200', $context->vars_in_scope['$b']->getId());
        $this->assertSame('5|6', $context->vars_in_scope['$c']->getId());
        $this->assertSame('Http::LOOP', $context->vars_in_scope['$d']->getId());
    }

    public function testStubClassConstantCopiedIntoAnotherClassKeepsTheSelfOfItsClass(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $this->addStubFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'http.phpstub',
            '<?php
                final class Http {
                    public const STATUS_OK = 200;
                    public const STATUS_NOT_FOUND = 404;
                    /** @var self::STATUS_* */
                    public const DEFAULT_STATUS = 200;
                }

                final class Alias {
                    public const STATUS_X = "wrong";
                    public const COPY = Http::DEFAULT_STATUS;
                }',
        );

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $c = Alias::COPY;

                /** @param Alias::COPY $x */
                function g(int $x): int {
                    return $x;
                }',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('200|404', $context->vars_in_scope['$c']->getId());
    }

    public function testStubFileConstant(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/systemclass.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace A\B\C;

                $d = ROOT_CONST_CONSTANT;
                $e = \ROOT_CONST_CONSTANT;
                $f = ROOT_DEFINE_CONSTANT;
                $g = \ROOT_DEFINE_CONSTANT;',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubFileParentClass(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('ImplementedParamTypeMismatch');
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/systemclass.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace A\B\C;

                class Foo extends \SystemClass
                {
                    /** @psalm-pure */
                    public function foo(string $a, string $b): string
                    {
                        return $a . $b;
                    }
                }
            ',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubFileCircularReference(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('CircularReference');
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/CircularReference.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class Foo extends Baz {}
            ',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testPhpStormMetaParsingFile(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/phpstorm.meta.php" />
                    </stubs>

                    <issueHandlers>
                        <WrongCaseFunction errorLevel="suppress" />
                    </issueHandlers>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns {
                    class MyClass {

                        public const OBJECT = "object";
                        private const EXCEPTION = "exception";

                        /**
                         * @return mixed
                         * 
                         * @psalm-mutation-free
                         */
                        public function create(string $s) {}

                        /**
                         * @return mixed
                         * @psalm-mutation-free
                         */
                        public function create2(string $s) {}

                        /**
                         * @return mixed
                         * @psalm-mutation-free
                         */
                        public function create3(string $s) {}

                        /**
                         * @param mixed $s
                         * @return mixed
                         * @psalm-mutation-free
                         */
                        public function foo($s) {}

                        /**
                         * @return mixed
                         * @psalm-mutation-free
                         */
                        public function bar(array $a) {}
                    }
                }
                namespace {
                    /**
                     * @psalm-mutation-free
                     * @return mixed
                     */
                    function create(string $s) {}

                    /**
                     * @psalm-mutation-free
                     * @return mixed
                     */
                     function create2(string $s) {}

                    /**
                     * @psalm-mutation-free
                     * @param mixed $s
                     * @return mixed
                     */
                    function foo($s) {}

                    /**
                     * @psalm-mutation-free
                     * @return mixed
                     */
                    function bar(array $a) {}

                    $a1 = (new \Ns\MyClass)->creAte("object");
                    $a2 = (new \Ns\MyClass)->creaTe("exception");

                    $y1 = (new \Ns\MyClass)->creAte2("object");
                    $y2 = (new \Ns\MyClass)->creaTe2("exception");

                    $const1 = (new \Ns\MyClass)->creAte3(\Ns\MyClass::OBJECT);
                    $const2 = (new \Ns\MyClass)->creaTe3("exception");

                    $b1 = \Create("object");
                    $b2 = \cReate("exception");

                    $e2 = \creAte(\LogicException::class);

                    $z1 = \Create2("object");
                    $z2 = \cReate2("exception");

                    $x2 = \creAte2(\LogicException::class);

                    $c1 = (new \Ns\MyClass)->foo(5);
                    $c2 = (new \Ns\MyClass)->bar(["hello"]);

                    $d1 = \foO(5);
                    $d2 = \baR(["hello"]);
                }',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertContextVars(
            [
                '$a1===' => 'stdClass',
                '$a2===' => 'Exception',

                '$y1===' => 'stdClass',
                '$y2===' => 'Exception',

                '$const1===' => 'stdClass',
                '$const2===' => 'Exception',

                '$b1===' => 'stdClass',
                '$b2===' => 'Exception',

                '$e2===' => 'LogicException',

                '$z1===' => 'stdClass',
                '$z2===' => 'Exception',

                '$x2===' => 'LogicException',

                '$c1===' => "5",
                '$c2===' => "'hello'",

                '$d1===' => "5",
                '$d2===' => "'hello'",
            ],
            $context,
        );
    }

    public function testPhpStormMetaFunctionOverrideFallsBackToInferredReturnType(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/phpstorm.meta.templated.php" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Foo {}

                /**
                 * @template T of object
                 * @param class-string<T> $c
                 * @return T
                 */
                function makeObject(string $c): object {
                    throw new RuntimeException($c);
                }

                /**
                 * @template T
                 * @param T $a
                 * @return T
                 */
                function pickType($a, int $b = 0) {
                    return $a;
                }

                /**
                 * @template T
                 * @param T $a
                 * @return T
                 */
                function pickElement($a, array $b = []) {
                    return $a;
                }

                /**
                 * @return ($s is "a" ? int : string)
                 */
                function pickConditional(string $s) {
                    return $s === "a" ? 1 : $s;
                }

                /** @return class-string<Foo> */
                function getFooClass(): string {
                    return Foo::class;
                }

                $a = makeObject(stdClass::class);
                $b = makeObject(getFooClass());
                $c = pickType(new Foo());
                $d = pickElement(new Foo());
                $e = pickElement(new Foo(), [1]);
                $f = ucfirst("object");
                $g = ucfirst((string) rand(0, 1));
                $h = pickConditional("a");
                $i = pickElement(new Foo(), []);',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertContextVars(
            [
                '$a===' => 'stdClass',
                '$b===' => 'Foo',
                '$c===' => 'Foo',
                '$d===' => 'Foo',
                '$e===' => '1',
                '$f===' => 'stdClass',
                '$g' => 'string',
                '$h===' => 'int',
                '$i===' => 'Foo',
            ],
            $context,
        );
    }

    public function testPhpStormMetaMapKeysAndPatterns(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/phpstorm.meta.maps.php" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace App {
                    interface MailerInterface {}
                    final class Mailer implements MailerInterface {}

                    final class Container {
                        public function get(string $id): object {
                            throw new \RuntimeException($id);
                        }

                        public function make(string $id): object {
                            throw new \RuntimeException($id);
                        }

                        public function union(string $id): object {
                            throw new \RuntimeException($id);
                        }
                    }
                }

                namespace {
                    function service(string $id): object {
                        throw new RuntimeException($id);
                    }

                    $container = new App\Container();

                    $class_key = $container->get(App\MailerInterface::class);
                    $default = $container->get(App\Container::class);
                    $imported = $container->get("imported");
                    $pattern = $container->get("pattern");
                    $nullable = $container->get("nullable");
                    $only_named_here = $container->get("only_named_here");
                    $missing = $container->get("missing");
                    $not_a_class = $container->get("my-service");
                    $imported_target = $container->make("mailer");
                    $no_default = $container->make("other");
                    $union = $container->union("App\Mailer");
                    $default_class = service("any");
                }',
        );

        $code_use_graph = $this->project_analyzer->getCodebase()->code_use_graph;
        $code_use_graph->record_edges = true;

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertContextVars(
            [
                '$class_key===' => 'App\Mailer',
                '$default===' => 'App\Container',
                '$imported===' => 'App\Mailer',
                '$pattern===' => 'App\Mailer',
                '$nullable===' => 'App\Mailer|null',
                '$only_named_here===' => 'Composer\Autoload\ClassLoader|null',
                '$missing===' => 'object',
                '$not_a_class===' => 'object',
                '$imported_target===' => 'App\Mailer',
                '$no_default===' => 'object',
                '$union===' => 'App\Container|App\MailerInterface',
                '$default_class===' => 'App\Mailer',
            ],
            $context,
        );

        // a diff run analyses the call again once a file declares the class
        $this->assertTrue($code_use_graph->hasUse(
            CodeUseGraph::fileNode($file_path),
            CodeUseGraph::missingClassNode('my-service'),
        ));
    }

    /** @param array<string, string> $assertions */
    private function assertContextVars(array $assertions, Context $context): void
    {
        $actual_vars = [];
        foreach ($assertions as $var => $_) {
            $exact = false;

            if ($var && strpos($var, '===') === strlen($var) - 3) {
                $var = substr($var, 0, -3);
                $exact = true;
            }

            if (isset($context->vars_in_scope[$var])) {
                $value = $context->vars_in_scope[$var]->getId($exact);
                if ($exact) {
                    $actual_vars[$var . '==='] = $value;
                } else {
                    $actual_vars[$var] = $value;
                }
            }
        }
        $this->assertSame($assertions, $actual_vars);
    }

    public function testNamespacedStubClass(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/namespaced_class.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $a = new Foo\SystemClass();
                echo Foo\SystemClass::HELLO;

                $b = $a->foo(5, "hello");
                $c = Foo\SystemClass::bar(5, "hello");

                echo Foo\BAR;',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubRegularFunction(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/custom_functions.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                echo barBar("hello");',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubVariadicFunction(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/custom_functions.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                variadic("bat", "bam");',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubVariadicFunctionWrongArgType(): void
    {
        $this->expectExceptionMessage('InvalidScalarArgument');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/custom_functions.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                variadic("bat", 5);',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testUserVariadicWithFalseVariadic(): void
    {
        $this->expectExceptionMessage('TooManyArguments');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @param string ...$bar
                 * @psalm-mutation-free 
                 */
                function variadic() : void {}
                variadic("hello");',
        );

        $this->analyzeFile($file_path, new Context());
    }

    #[RunInSeparateProcess]
    public function testPolyfilledFunction(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    autoloader="tests/fixtures/stubs/polyfill.phpstub"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $a = random_bytes(16);
                $b = new_random_bytes(16);',
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * PHP skips a polyfill of a function it has, so the native signature stays, also where the analysed version
     * has the function
     */
    #[RunInSeparateProcess]
    public function testPolyfillOfANativeFunctionKeepsTheNativeSignature(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    autoloader="tests/fixtures/stubs/native_function_polyfill.phpstub"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
            '8.6',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $a = stream_last_errors();',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('list<StreamError>', $context->vars_in_scope['$a']->getId());
    }

    #[RunInSeparateProcess]
    public function testDeprecatedConstantOfAnAutoloadedFile(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    autoloader="tests/fixtures/stubs/deprecated_constant.phpstub"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                echo AUTOLOADED_OLD;',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^DeprecatedConstant - .*somefile\\.php:2:22 - Constant AUTOLOADED_OLD is deprecated/');

        $this->analyzeFile($file_path, new Context());
    }

    #[RunInSeparateProcess]
    public function testConditionalConstantDefined(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    autoloader="tests/fixtures/stubs/conditional_constant_define_inferred.phpstub"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @psalm-suppress MixedArgument */
                echo CODE_DIR;',
        );

        $this->analyzeFile($file_path, new Context());
    }

    #[RunInSeparateProcess]
    public function testStubbedConstantVarCommentType(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/constant_var_comment.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @param non-empty-string $arg
                 * @return void
                 */
                function hello($arg) {
                    echo $arg;
                }

                hello(FOO_BAR);',
        );

        $this->analyzeFile($file_path, new Context());
    }

    #[RunInSeparateProcess]
    public function testStubDocblocksWithUnknownPsalmTagsDoNotCrash(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/unknown_psalm_annotation.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $stub = new StubWithTypoedAnnotations();
                $name = (string) $stub->name;
                echo StubWithTypoedAnnotations::LIMIT;
                echo StubEnumWithTypoedAnnotation::Foo->name;',
        );

        // reported like the other docblock issues of stubs, instead of crashing the scan
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/InvalidDocblock.*Unrecognised annotation @psalm-supress/');

        $this->analyzeFile($file_path, new Context());
    }

    #[RunInSeparateProcess]
    public function testClassAlias(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    autoloader="tests/fixtures/stubs/class_alias.phpstub"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace ClassAliasStubTest;

                /** @psalm-mutation-free */
                function foo(A $a) : void {}

                foo(new B());
                foo(new C());

                /** @psalm-mutation-free */
                function bar(B $b) : void {}

                bar(new A());

                $a = new B();

                echo $a->foo;

                echo $a->bar("hello");

                /** @psalm-mutation-free */
                function f(): A {
                    return new A;
                }

                /** @psalm-mutation-free */
                function getAliased(): B {
                    return f();
                }

                $d = new D();

                D::bat();
                $d::bat();

                class E implements IAlias {}',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubFunctionWithFunctionExists(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/custom_functions.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function_exists("fooBar");
                echo barBar("hello");',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testNamespacedStubFunctionWithFunctionExists(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/custom_functions.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace A;
                function_exists("fooBar");
                echo barBar("hello");',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testNoStubFunction(): void
    {
        $this->expectExceptionMessage('UndefinedFunction');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                echo barBar("hello");',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testNamespacedStubFunction(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/namespaced_functions.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                echo Foo\barBar("hello");',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testConditionalNamespacedStubFunction(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/conditional_namespaced_functions.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                echo Foo\barBar("hello");',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testConditionallyExtendingInterface(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/conditional_interface.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class C implements I1, I2, I3, I4 {}

                /** @psalm-mutation-free */
                function foo(I5 $d) : void {
                    $d->getMessage();
                }

                /** @psalm-mutation-free */
                function bar(I6 $d) : void {
                    $d->getMessage();
                }

                /** @psalm-mutation-free */
                function bat(I7 $d) : void {
                    $d->getMessage();
                }

                /** @psalm-mutation-free */
                function baz(I8 $d) : void {
                    $d->getMessage();
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubFileWithExistingClassDefinition(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/DomainException.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $a = new DomainException(5);',
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return iterable<string, array{string,string}>
     * @psalm-pure
     */
    public static function versionDependentStubsProvider(): iterable
    {
        yield '7.0' => [
            '7.0',
            '<?php
                $a = new SomeClass;
                $a->something("zzz");

                function classValue(VersionDependentClass $value): int {
                    return $value->value();
                }

                function functionValue(): int {
                    return versionDependentFunction();
                }',
        ];
        yield '8.0' => [
            '8.0',
            '<?php
                $a = new SomeClass;
                $a->something();

                function classValue(VersionDependentClass $value): string {
                    return $value->value();
                }

                function functionValue(): string {
                    return versionDependentFunction();
                }',
        ];
    }

    #[DataProvider('versionDependentStubsProvider')]
    public function testVersionDependentStubs(string $php_version, string $code): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/VersionDependentMethods.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );
        $this->project_analyzer->setPhpVersion($php_version, 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());

        $codebase = $this->project_analyzer->getCodebase();
        self::assertSame(
            7_00_00,
            $codebase->classlike_storage_provider->get('VersionDependentClass')->since_php_version_id,
        );
        self::assertSame(
            7_00_00,
            $codebase->functions->getAllStubbedFunctions()['versiondependentfunction']->since_php_version_id,
        );
    }

    public function testPreloadedStubOfBuiltinClassKeepsUndeclaredMethods(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/partial_builtin_class.phpstub" preloadClasses="true" />
                    </stubs>
                </psalm>',
            ),
        );
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->visitPreloadedStubFiles($codebase);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return DateTime|false */
                function create() {
                    return DateTime::createFromFormat("Y", "2020");
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    #[RequiresPhp('>= 8.4.0')]
    public function testStubOfBuiltinClassDeclaresPromotedProperty(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/promoted_property_of_builtin_class.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return non-empty-string */
                function constantName(ReflectionConstant $constant): string
                {
                    return $constant->name;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    private function setUpWithStubFile(string $stub, string $php_version): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="' . $stub . '" />
                    </stubs>
                </psalm>',
            ),
        );
        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        // the config comes from Psalm's own composer.json, which doesn't declare the extensions of these stubs
        $this->project_analyzer->getConfig()->declared_extensions = null;
    }

    public function testStubPropertyDocblockTypeWinsOverPropertyMap(): void
    {
        $this->setUpWithStubFile('tests/fixtures/stubs/property_type_of_mapped_class.phpstub', '8.4');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return non-empty-string */
                function tokenText(PhpToken $t): string
                {
                    return $t->text;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubPromotedPropertyTypeWinsOverPropertyMap(): void
    {
        $this->setUpWithStubFile('tests/fixtures/stubs/promoted_property_of_mapped_class.phpstub', '8.4');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return non-empty-string */
                function tokenText(PhpToken $t): string
                {
                    return $t->text;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testPropertyTypeInferredFromStubConstructorDoesNotWinOverPropertyMap(): void
    {
        $this->setUpWithStubFile('tests/fixtures/stubs/constructor_inferred_property_of_mapped_class.phpstub', '8.4');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function tokenPos(PhpToken $t): int
                {
                    return $t->pos;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubPromotedPropertyWithOnlyVarDocblockWinsOverPropertyMap(): void
    {
        $this->setUpWithStubFile('tests/fixtures/stubs/promoted_var_property_of_mapped_class.phpstub', '8.4');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return non-empty-string */
                function tokenText(PhpToken $t): string
                {
                    return $t->text;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubPropertyNativeTypeWinsOverPropertyMap(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches(
            '/NullableReturnStatement - .*somefile\.php:4:28 - '
            . "The declared return type 'int' for tokenPos is not nullable, but the function returns 'int\|null'/",
        );
        $this->setUpWithStubFile('tests/fixtures/stubs/property_type_of_mapped_class.phpstub', '8.4');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function tokenPos(PhpToken $t): int
                {
                    return $t->pos;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubPropertyWithoutTypeGetsPropertyMapType(): void
    {
        $this->setUpWithStubFile('tests/fixtures/stubs/property_type_of_mapped_class.phpstub', '8.4');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function tokenLine(PhpToken $t): int
                {
                    return $t->line;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubOfMappedClassKeepsPropertiesItDoesNotDeclare(): void
    {
        $this->setUpWithStubFile('tests/fixtures/stubs/property_type_of_mapped_class.phpstub', '8.4');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function tokenId(PhpToken $t): int
                {
                    return $t->id;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testDateIntervalDaysKeepsIgnoringFalsableIssues(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function daysPlusOne(DateInterval $interval): int
                {
                    return $interval->days + 1;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testBundledStubKeepsPropertyMapTypeOfPdoExceptionCode(): void
    {
        $this->setUpWithStubFile('stubs/extensions/pdo.phpstub', '8.4');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class DbError extends PDOException
                {
                    public function numericCode(): int
                    {
                        return is_int($this->code) ? $this->code : 0;
                    }
                }

                echo (new DbError())->numericCode();',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testBundledStubKeepsPropertyMapTypeOfRdKafkaMessageHeaders(): void
    {
        $this->setUpWithStubFile('stubs/extensions/rdkafka.phpstub', '8.4');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return array<string, string> */
                function messageHeaders(RdKafka\Message $message): array
                {
                    return $message->headers ?? [];
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testBundledStubOfRdKafkaKnowsTheSignaturesOfVersion6(): void
    {
        $this->setUpWithStubFile('stubs/extensions/rdkafka.phpstub', '8.4');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list<RdKafka\TopicPartition> $partitions */
                function consume(RdKafka\KafkaConsumer $consumer, RdKafka\Message $message, array $partitions): int
                {
                    $consumer->incrementalAssign($partitions);
                    $consumer->incrementalUnassign($partitions);
                    $consumer->commitAsync();
                    $consumer->commitAsync($message);
                    $consumer->commitAsync($partitions);

                    return $consumer->poll(10) + $consumer->getControllerId(10);
                }

                function produce(RdKafka\ProducerTopic $topic): void
                {
                    $topic->produce(0, 0, null, null, "opaque");
                    $topic->producev(partition: 0, msgflags: 0, payload: "a", msg_opaque: "opaque");
                }

                /** @param list<RdKafka\TopicPartition> $partitions */
                function handle(RdKafka\Producer $producer, RdKafka\Queue $queue, array $partitions): int
                {
                    $producer->pausePartitions($partitions);
                    $producer->resumePartitions($partitions);
                    $producer->oauthbearerSetToken("token", 1000, "principal");
                    $queue->consume(10);
                    $partition = (new RdKafka\TopicPartition("topic", 0))->setOffset(5);

                    return $producer->poll(10) + ($partition->getErr() ?? 0);
                }

                function describe(RdKafka\KafkaConsumer $consumer, RdKafka\Topic $topic): int
                {
                    $count = 0;
                    foreach ($consumer->getMetadata(false, $topic, timeout_ms: 10)->getTopics() as $metadata) {
                        $count += $metadata->getPartitions()->count();
                        foreach ($metadata->getPartitions() as $partition) {
                            $count += array_sum(iterator_to_array($partition->getReplicas()));
                        }
                    }

                    $consumer->getCommittedOffsets(topic_partitions: [], timeout_ms: 10);
                    echo rd_kafka_err2name($count) ?? count(rd_kafka_get_err_descs());

                    return $count + rd_kafka_thread_cnt();
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testPropertyMapStillOverridesPropertyTypeOfRealSource(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace PhpParser\Node\Stmt;

                use PhpParser\Node\Stmt;

                final class Else_
                {
                    /** @var array<array-key, Stmt> */
                    public array $stmts = [];
                }

                /** @return list<Stmt> */
                function elseStatements(Else_ $else): array
                {
                    return $else->stmts;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubRedeclaresPropertyOfAnotherStubWithPromotion(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/promoted_property_of_stubbed_class.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );
        $this->project_analyzer->setPhpVersion('8.2', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class OrderNotFound extends Exception
                {
                    /** @return non-empty-string */
                    public function reason(): string
                    {
                        return $this->message;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubRedeclaresPropertyOfAnotherStubWithoutDuplicateProperty(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/property_of_stubbed_class.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class OrderNotFound extends Exception
                {
                    /** @return non-empty-string */
                    public function reason(): string
                    {
                        return $this->message;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $stub_path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fixtures'
            . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'property_of_stubbed_class.phpstub';
        $this->assertSame(
            [],
            $this->project_analyzer->getCodebase()->file_storage_provider->get($stub_path)->scan_issues,
        );
    }

    /**
     * @return iterable<string, array{string, ?string}>
     * @psalm-pure
     */
    public static function providerStubIgnoringPartOfAReturnType(): iterable
    {
        yield 'false of the stubbed method' => ['echo strlen((new Storage())->read());', null];
        yield 'null of the stubbed method' => ['echo strlen((new Storage())->find());', null];
        yield 'false of another method' => ['echo strlen((new Storage())->readRaw());', 'PossiblyFalseArgument'];
        yield 'null of another method' => ['echo strlen((new Storage())->findRaw());', 'PossiblyNullArgument'];
        yield 'false of a function' => ['echo strlen(readFunction());', 'PossiblyFalseArgument'];
        yield 'null of a param' => [
            'function length(?string $s): int { return strlen($s); }',
            'PossiblyNullArgument',
        ];
    }

    /**
     * The methods and functions declaring the same type share its instance when the stub is scanned
     */
    #[DataProvider('providerStubIgnoringPartOfAReturnType')]
    public function testStubIgnoringPartOfAReturnType(string $code, ?string $error): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm errorLevel="1">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/ignoring_return.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        // stubs only override classes declared outside the project directories
        $file_path = (string) getcwd() . '/vendor/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Foo;

                class Storage {
                    public function read(): string|false { return getenv("a"); }
                    public function find(): ?string { return $_GET ? "a" : null; }
                    public function readRaw(): string|false { return getenv("a"); }
                    public function findRaw(): ?string { return $_GET ? "a" : null; }
                }

                function readFunction(): string|false { return getenv("a"); }

                ' . $code,
        );

        if ($error !== null) {
            $this->expectException(CodeException::class);
            $this->expectExceptionMessage($error);
        }

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubFileWithPartialClassDefinitionWithMoreMethods(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/partial_class.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Foo;

                class PartiallyStubbedClass  {
                    /**
                     * @psalm-pure
                     * @param string $a
                     * @return object
                     */
                    public function foo(string $a) {
                        return new self;
                    }

                    /** @psalm-mutation-free */
                    public function bar(int $i) : void {}
                }

                class A {}

                (new PartiallyStubbedClass())->foo(A::class);
                (new PartiallyStubbedClass())->bar(5);',
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @param list<string> $stubs
     * @param list<string> $expected_issues line and type of each issue
     */
    #[DataProvider('providerPartialStubOfALibraryClassLike')]
    public function testPartialStubOfALibraryClassLike(
        string $library,
        array $stubs,
        string $code,
        array $expected_issues,
    ): void {
        $file_path = $this->analyzeWithStubsOfALibrary($library, $stubs, $code);

        $this->assertSame($expected_issues, array_map(
            static fn(IssueData $issue): string => $issue->line_from . ' ' . $issue->type,
            IssueBuffer::getIssuesDataForFile($file_path),
        ));
    }

    /**
     * @return iterable<string, array{library: string, stubs: list<string>, code: string, expected_issues: list<string>}>
     * @psalm-pure
     */
    public static function providerPartialStubOfALibraryClassLike(): iterable
    {
        $collection = '<?php
            namespace Lib;

            interface Enumerable extends \Countable {}

            /** @implements \ArrayAccess<int, string> */
            class Collection implements \ArrayAccess, Enumerable {
                public function offsetExists(mixed $offset): bool { return true; }
                public function offsetGet(mixed $offset): string { return "a"; }
                public function offsetSet(mixed $offset, mixed $value): void {}
                public function offsetUnset(mixed $offset): void {}
                public function count(): int { return 1; }
                public function __call(string $name, array $arguments): mixed { return $name; }
            }';

        return [
            'keepsTheInterfacesOfAClass' => [
                'library' => $collection,
                'stubs' => ['<?php
                    namespace Lib;

                    /** @method int total() */
                    class Collection {}'],
                'code' => '<?php
                    use Lib\Collection;

                    function first(Collection $collection): string {
                        echo $collection->total();
                        return $collection[0];
                    }

                    function size(Collection $collection): int { return count($collection); }

                    function sizeOfAll(\Lib\Enumerable $enumerable): int { return count($enumerable); }

                    function sizeOfCollection(Collection $collection): int { return sizeOfAll($collection); }',
                'expected_issues' => [],
            ],
            'addsTheInterfacesOfEachStub' => [
                'library' => $collection,
                'stubs' => [
                    '<?php
                        namespace Lib;

                        interface First {}

                        class Collection implements First {}',
                    '<?php
                        namespace Lib;

                        interface Second {}

                        class Collection implements Second {}',
                ],
                'code' => '<?php
                    function first(\Lib\First $_first): void {}

                    function second(\Lib\Second $_second): void {}

                    function size(\Lib\Collection $collection): int {
                        first($collection);
                        second($collection);
                        return count($collection);
                    }',
                'expected_issues' => [],
            ],
            'restatesTheInterfacesOfAClass' => [
                'library' => $collection,
                'stubs' => ['<?php
                    namespace Lib;

                    /** @implements \ArrayAccess<int, non-empty-string> */
                    class Collection implements \ArrayAccess, Enumerable {
                        /** @return non-empty-string */
                        public function offsetGet(mixed $offset): string {}
                    }'],
                'code' => '<?php
                    /** @return non-empty-string */
                    function first(\Lib\Collection $collection): string {
                        echo count($collection);
                        return $collection[0];
                    }',
                'expected_issues' => [],
            ],
            'refinesTheArgumentsOfAnInterfaceItOmits' => [
                'library' => '<?php
                    namespace Lib;

                    class Names implements \IteratorAggregate {
                        public function getIterator(): \Iterator { yield "a"; }
                    }',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @implements \IteratorAggregate<int, non-empty-string> */
                    class Names {}'],
                'code' => '<?php
                    /** @return list<non-empty-string> */
                    function names(\Lib\Names $names): array {
                        $list = [];
                        foreach ($names as $name) {
                            $list[] = $name;
                        }
                        return $list;
                    }',
                'expected_issues' => [],
            ],
            'keepsTheInterfacesOfAnInterface' => [
                'library' => '<?php
                    namespace Lib;

                    interface Named extends \Countable, \Stringable {}',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @method int total() */
                    interface Named {}'],
                'code' => '<?php
                    function size(\Lib\Named $named): int { return count($named); }

                    function name(\Lib\Named $named): string { return $named . "!"; }

                    function toStringable(\Lib\Named $named): \Stringable { return $named; }',
                'expected_issues' => [],
            ],
            'keepsTheInterfacesOfAnEnum' => [
                'library' => '<?php
                    namespace Lib;

                    interface HasLabel { public function label(): string; }

                    enum Suit: string implements HasLabel {
                        case Hearts = "h";
                        public function label(): string { return $this->name; }
                    }',
                'stubs' => ['<?php
                    namespace Lib;

                    enum Suit {
                        /** @return non-empty-string */
                        public function label(): string {}
                    }'],
                'code' => '<?php
                    function toLabel(\Lib\Suit $suit): \Lib\HasLabel { return $suit; }

                    function toBackedEnum(\Lib\Suit $suit): \BackedEnum { return $suit; }',
                'expected_issues' => [],
            ],
            'keepsStringableOfAClassWithToString' => [
                'library' => '<?php
                    namespace Lib;

                    class Uri { public function __toString(): string { return "a"; } }',
                'stubs' => ['<?php
                    namespace Lib;

                    class Uri {}'],
                'code' => '<?php
                    function toStringable(\Lib\Uri $uri): \Stringable { return $uri; }',
                'expected_issues' => [],
            ],
            'keepsTheInterfacesOfANativeClass' => [
                'library' => '<?php',
                'stubs' => [
                    '<?php
                        class PharData {
                            /** @return non-empty-string */
                            public function getAlias() {}
                        }',
                    '<?php
                        class PharData {
                            /** @return non-empty-string */
                            public function getSignature() {}
                        }',
                ],
                'code' => '<?php
                    function hasFile(PharData $archive): bool {
                        return count($archive) > 0 && isset($archive["file"]);
                    }',
                'expected_issues' => [],
            ],
            'keepsFinal' => [
                'library' => '<?php
                    namespace Lib;

                    final class Money {}',
                'stubs' => ['<?php
                    namespace Lib;

                    class Money { public function amount(): int {} }'],
                'code' => '<?php
                    class Price extends \Lib\Money {}',
                'expected_issues' => ['2 InvalidExtendClass'],
            ],
            'keepsFinalOfTheDocblock' => [
                'library' => '<?php
                    namespace Lib;

                    /** @final */
                    class Money {}',
                'stubs' => ['<?php
                    namespace Lib;

                    class Money { public function amount(): int {} }'],
                'code' => '<?php
                    class Price extends \Lib\Money {}',
                'expected_issues' => ['2 InvalidExtendClass'],
            ],
            'addsFinal' => [
                'library' => '<?php
                    namespace Lib;

                    class Money {}',
                'stubs' => ['<?php
                    namespace Lib;

                    final class Money {}'],
                'code' => '<?php
                    class Price extends \Lib\Money {}',
                'expected_issues' => ['2 InvalidExtendClass'],
            ],
            'keepsAbstract' => [
                'library' => '<?php
                    namespace Lib;

                    abstract class Model {}',
                'stubs' => ['<?php
                    namespace Lib;

                    class Model { public function id(): int {} }'],
                'code' => '<?php
                    new \Lib\Model();',
                'expected_issues' => ['2 AbstractInstantiation'],
            ],
            'keepsReadonly' => [
                'library' => '<?php
                    namespace Lib;

                    readonly class Point {}',
                'stubs' => ['<?php
                    namespace Lib;

                    class Point { public function x(): int {} }'],
                'code' => '<?php
                    final class Point3d extends \Lib\Point {}',
                'expected_issues' => ['2 InvalidExtendClass'],
            ],
            'keepsTheParentAndTheTraits' => [
                'library' => '<?php
                    namespace Lib;

                    class Model { public function id(): int { return 1; } }

                    trait HasSlug { public function slug(): string { return "a"; } }

                    class Post extends Model { use HasSlug; }',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @method int total() */
                    class Post {}'],
                'code' => '<?php
                    function slug(\Lib\Post $post): string { return $post->slug() . $post->id(); }

                    function toModel(\Lib\Post $post): \Lib\Model { return $post; }',
                'expected_issues' => [],
            ],
            'replacesTheMethodsOfAClassNextToItsParent' => [
                'library' => '<?php
                    namespace Lib;

                    abstract class Store {}

                    /** @method static string tagged() */
                    class Cache extends Store { public static function declared(): string { return "a"; } }',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @method static non-empty-string tagged() */
                    class Cache extends Store {
                        public static function tagged(): string {}

                        /** @return non-empty-string */
                        public static function declared(): string {}
                    }'],
                'code' => '<?php
                    /** @return non-empty-string */
                    function declared(): string { return \Lib\Cache::declared(); }

                    /** @return non-empty-string */
                    function tagged(): string { return \Lib\Cache::tagged(); }',
                'expected_issues' => [],
            ],
            'replacesTheMethodsOfAClassNextToItsTrait' => [
                'library' => '<?php
                    namespace Lib;

                    trait HasTags { public function tag(): string { return "a"; } }

                    class Cache {
                        use HasTags;

                        public static function declared(): string { return "a"; }
                    }',
                'stubs' => ['<?php
                    namespace Lib;

                    class Cache {
                        use HasTags;

                        /** @return non-empty-string */
                        public static function declared(): string {}
                    }'],
                'code' => '<?php
                    /** @return non-empty-string */
                    function declared(): string { return \Lib\Cache::declared(); }',
                'expected_issues' => [],
            ],
            'replacesTheMethodsOfAClassNextToItsParentInACondition' => [
                'library' => '<?php
                    namespace Lib;

                    abstract class Store {}

                    class Cache extends Store { public static function declared(): string { return "a"; } }',
                'stubs' => ['<?php
                    namespace Lib;

                    if (\PHP_VERSION_ID >= 80000) {
                        class Cache extends Store {
                            /** @return non-empty-string */
                            public static function declared(): string {}
                        }
                    }'],
                'code' => '<?php
                    /** @return non-empty-string */
                    function declared(): string { return \Lib\Cache::declared(); }',
                'expected_issues' => [],
            ],
            'replacesTheMethodsOfAClassNextToItsParentAfterAnInvalidImport' => [
                'library' => '<?php
                    namespace Lib;

                    abstract class Store {}

                    class Cache extends Store { public static function declared(): string { return "a"; } }',
                'stubs' => ['<?php
                    namespace Lib;

                    use Countable;
                    use Countable;

                    class Cache extends Store {
                        /** @return non-empty-string */
                        public static function declared(): string {}
                    }'],
                'code' => '<?php
                    /** @return non-empty-string */
                    function declared(): string { return \Lib\Cache::declared(); }',
                'expected_issues' => [],
            ],
            'keepsTheReturnTypeOfAClassNextToItsParent' => [
                'library' => '<?php
                    namespace Lib;

                    abstract class Store {}

                    class Cache extends Store {
                        /** @return non-empty-string */
                        public static function declared(): string { return "a"; }
                    }',
                'stubs' => ['<?php
                    namespace Lib;

                    class Cache extends Store { public static function declared() {} }'],
                'code' => '<?php
                    /** @return non-empty-string */
                    function declared(): string { return \Lib\Cache::declared(); }',
                'expected_issues' => [],
            ],
            'keepsTheFunctionsAndConstantsNextToItsParent' => [
                'library' => '<?php
                    namespace Lib;

                    \define("LIB_LIMIT", 1);

                    abstract class Store {}

                    class Cache extends Store {}

                    function helper(int $limit): void {}',
                'stubs' => ['<?php
                    namespace Lib;

                    class Cache extends Store {}'],
                'code' => '<?php
                    \Lib\helper(\LIB_LIMIT);',
                'expected_issues' => [],
            ],
            'doesNotAddTheFunctionsNextToAParentInABranchThatIsSkipped' => [
                'library' => '<?php
                    namespace Lib;

                    abstract class LegacyStore {}

                    function legacy_helper(): void {}',
                'stubs' => ['<?php
                    namespace Lib;

                    if (\PHP_VERSION_ID < 80000) {
                        class Cache extends LegacyStore {}
                    } else {
                        class Cache {}
                    }'],
                'code' => '<?php
                    \Lib\legacy_helper();',
                'expected_issues' => ['2 UndefinedFunction'],
            ],
            'keepsTheTypeAliases' => [
                'library' => '<?php
                    namespace Lib;

                    /**
                     * @psalm-type Options = array{retries: int}
                     * @psalm-type Headers = array{accept: int}
                     */
                    class Client {}',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @psalm-type Headers = array{accept: string} */
                    class Client {}'],
                'code' => '<?php
                    /**
                     * @psalm-import-type Options from \Lib\Client
                     * @psalm-import-type Headers from \Lib\Client
                     */
                    final class Api {
                        /** @param Options $options */
                        public function retries(array $options): int { return $options["retries"]; }

                        /** @param Headers $headers */
                        public function accept(array $headers): string { return $headers["accept"]; }
                    }',
                'expected_issues' => [],
            ],
            'usesTheTypeAliasesItImports' => [
                'library' => '<?php
                    namespace Lib;

                    /** @psalm-type Row = array{old: int} */
                    class Old {}

                    /** @psalm-type Row = array{fresh: int} */
                    class Fresh {}

                    /** @psalm-import-type Row from Old */
                    class Client {}',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @psalm-import-type Row from Fresh */
                    class Client {}'],
                'code' => '<?php
                    /** @psalm-import-type Row from \Lib\Client */
                    final class Api {
                        /** @param Row $row */
                        public function fresh(array $row): int { return $row["fresh"]; }
                    }',
                'expected_issues' => [],
            ],
            'keepsDeprecated' => [
                'library' => '<?php
                    namespace Lib;

                    /** @deprecated */
                    class Client {}',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @method int total() */
                    class Client {}'],
                'code' => '<?php
                    new \Lib\Client();',
                'expected_issues' => ['2 DeprecatedClass'],
            ],
            'keepsSealed' => [
                'library' => '<?php
                    namespace Lib;

                    /**
                     * @psalm-seal-methods
                     * @psalm-seal-properties
                     */
                    class Record {
                        public function __call(string $name, array $arguments): mixed { return $name; }
                        public function __get(string $name): mixed { return $name; }
                    }',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @mixin \Countable */
                    class Record {}'],
                'code' => '<?php
                    function undefinedMethod(\Lib\Record $record): void { $record->undefined(); }
                    function undefinedProperty(\Lib\Record $record): bool { return $record->undefined === 1; }',
                'expected_issues' => ['2 UndefinedMagicMethod', '3 UndefinedMagicPropertyFetch'],
            ],
            'keepsNotSealed' => [
                'library' => '<?php
                    namespace Lib;

                    /** @psalm-no-seal-methods */
                    class Record {
                        public function __call(string $name, array $arguments): mixed { return $name; }
                    }',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @method int total() */
                    class Record {}'],
                'code' => '<?php
                    function undefinedMethod(\Lib\Record $record): void { $record->undefined(); }',
                'expected_issues' => [],
            ],
            'replacesSealed' => [
                'library' => '<?php
                    namespace Lib;

                    /** @psalm-seal-methods */
                    class Record {
                        public function __call(string $name, array $arguments): mixed { return $name; }
                    }',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @psalm-no-seal-methods */
                    class Record {}'],
                'code' => '<?php
                    function undefinedMethod(\Lib\Record $record): void { $record->undefined(); }',
                'expected_issues' => [],
            ],
            'keepsConsistentConstructor' => [
                'library' => '<?php
                    namespace Lib;

                    /** @psalm-consistent-constructor */
                    class Model {}',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @method int total() */
                    class Model {}'],
                'code' => '<?php
                    final class Post extends \Lib\Model {
                        public function __construct(int $id) { echo $id; }
                    }',
                'expected_issues' => ['3 ConstructorSignatureMismatch'],
            ],
            'keepsConsistentTemplates' => [
                'library' => '<?php
                    namespace Lib;

                    /**
                     * @template T
                     * @psalm-consistent-templates
                     */
                    class Box {}',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @method int total() */
                    class Box {}'],
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     * @extends \Lib\Box<A>
                     */
                    final class Pair extends \Lib\Box {}',
                'expected_issues' => ['7 TooManyTemplateParams'],
            ],
            'keepsNoNamedArguments' => [
                'library' => '<?php
                    namespace Lib;

                    /** @no-named-arguments */
                    class Client {}',
                'stubs' => ['<?php
                    namespace Lib;

                    /** @method int total() */
                    class Client { public function get(string $url): void {} }'],
                'code' => '<?php
                    (new \Lib\Client())->get(url: "a");',
                'expected_issues' => ['2 NamedArgumentNotAllowed'],
            ],
            'isTheOnlyDeclaration' => [
                'library' => '<?php',
                'stubs' => ['<?php
                    namespace Lib;

                    class Collection {}'],
                'code' => '<?php
                    final class Names extends \Lib\Collection {}

                    function size(\Lib\Collection $collection): int { return count($collection); }',
                'expected_issues' => ['4 InvalidArgument'],
            ],
        ];
    }

    public function testStubDocblockKeepsTheFlagsOfTheDocblockOfTheClass(): void
    {
        $this->analyzeWithStubsOfALibrary(
            '<?php
                namespace Lib;

                /**
                 * @api
                 * @psalm-cli-only
                 * @psalm-immutable
                 * @psalm-override-method-visibility
                 * @psalm-override-property-visibility
                 * @psalm-taint-property-bag $data
                 * @psalm-taint-specialize
                 */
                class Record { public array $data = []; }',
            ['<?php
                namespace Lib;

                /** @method int total() */
                class Record {}'],
            '<?php
                function record(\Lib\Record $_record): void {}',
        );

        $storage = $this->project_analyzer->getCodebase()->classlike_storage_provider->get('Lib\Record');

        $this->assertSame([
            'api' => true,
            'cli_only' => true,
            'has_mutations_annotation' => true,
            'override_method_visibility' => true,
            'override_property_visibility' => true,
            'taint_property_bag' => 'data',
            'taint_specialize' => true,
            'specialize_instance' => true,
        ], [
            'api' => $storage->public_api,
            'cli_only' => $storage->cli_only,
            'has_mutations_annotation' => $storage->has_mutations_annotation,
            'override_method_visibility' => $storage->override_method_visibility,
            'override_property_visibility' => $storage->override_property_visibility,
            'taint_property_bag' => $storage->taint_property_bag,
            'taint_specialize' => $storage->taint_specialize,
            'specialize_instance' => $storage->specialize_instance,
        ]);
    }

    /**
     * Reflection describes the running PHP version, a bundled stub the analysed one
     */
    public function testBundledStubReplacesTheReflectedHeaderOfANativeClass(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(new TestConfig(), '8.3');
        $codebase = $this->project_analyzer->getCodebase();
        $stub_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'bundled.phpstub';
        $this->file_provider->registerFile($stub_path, '<?php
            class PharData implements Countable {}

            class WeakReference {}');

        $codebase->scanner->addStubFileToDeepScan($stub_path, true);
        $codebase->register_stub_files = true;
        $codebase->scanFiles();
        $codebase->register_stub_files = false;

        $interfaces = $codebase->classlike_storage_provider->get('PharData')->class_implements;
        $this->assertArrayHasKey('countable', $interfaces);
        $this->assertArrayNotHasKey('arrayaccess', $interfaces);
        $this->assertFalse($codebase->classlike_storage_provider->get('WeakReference')->final);
    }

    public function testBundledStubWithASyntaxErrorIsNotReported(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(new TestConfig(), '8.3');
        $this->project_analyzer->getConfig()->throw_exception = false;
        $codebase = $this->project_analyzer->getCodebase();
        $stub_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'bundled.phpstub';
        $this->file_provider->registerFile($stub_path, '<?php function broken(: int {}');

        $codebase->scanner->addStubFileToDeepScan($stub_path, true);
        $codebase->register_stub_files = true;
        $codebase->scanFiles();
        $codebase->register_stub_files = false;

        self::assertSame([], IssueBuffer::getIssuesDataForFile($stub_path));
    }

    /**
     * A stub that extends a class from an already scanned real file forces its rescan before the stubs are registered.
     */
    public function testRealFileRescannedForAStubKeepsTheHeaderOfTheStub(): void
    {
        $this->analyzeWithStubsOfALibrary(
            '<?php
                namespace Lib;

                class Model {}

                class Money implements \Countable { public function count(): int { return 1; } }',
            ['<?php
                namespace Lib;

                class Post extends Model {}

                interface HasCurrency {}

                /** @psalm-seal-methods */
                final class Money implements HasCurrency {}'],
            '<?php
                function money(\Lib\Money $_money): void {}',
        );

        $storage = $this->project_analyzer->getCodebase()->classlike_storage_provider->get('Lib\Money');

        $this->assertSame('stub0.phpstub', basename((string) $storage->location?->file_path));
        $this->assertSame(
            ['countable' => 'Countable', 'lib\hascurrency' => 'Lib\HasCurrency'],
            $storage->class_implements,
        );
        $this->assertTrue($storage->final);
        $this->assertTrue($storage->sealed_methods);
    }

    /**
     * @param list<string> $stubs
     * @return string the path of the file with $code
     */
    private function analyzeWithStubsOfALibrary(string $library, array $stubs, string $code): string
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm errorLevel="1">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <issueHandlers>
                        <ClassMustBeFinal errorLevel="suppress" />
                    </issueHandlers>
                </psalm>',
            ),
            '8.3',
        );
        $this->project_analyzer->getConfig()->throw_exception = false;

        // visitStubFiles() reads the stubs under the separators of the platform
        $library_directory = (string) getcwd() . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR;
        $this->addFile($library_directory . 'Lib.php', $library);

        foreach ($stubs as $i => $stub) {
            $this->addStubFile($library_directory . 'stub' . $i . '.phpstub', $stub);
        }

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        return $file_path;
    }

    private function analyzeWithPartialUserlandStubs(string $code): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/partial_userland_classes.phpstub" />
                    </stubs>
                </psalm>',
            ),
            '8.0',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Foo;

                interface PartiallyStubbedInterface {
                    /** @param array<string, mixed> $context */
                    public function denormalize(mixed $data, array $context = []): mixed;

                    /** @param array<string, mixed> $context */
                    public function supportsDenormalization(mixed $data, array $context = []): bool;
                }

                class PartiallyStubbedResponse {
                    public function setContent(?string $content): void {}

                    public function setStatus(int|string $code): void {}

                    /** @param array<string, mixed> $headers */
                    public function setHeaders(array $headers): void {}
                }
                ' . $code,
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testWiderParamOfAnInterfaceMethodLeftOutOfAStub(): void
    {
        $this->analyzeWithPartialUserlandStubs('
            final class Denormalizer implements PartiallyStubbedInterface {
                public function denormalize(mixed $data, array $context = []): mixed {
                    return null;
                }

                public function supportsDenormalization(mixed $data, array $context = []): bool {
                    return true;
                }
            }');
    }

    public function testWiderParamOfAMethodLeftOutOfAStub(): void
    {
        $this->analyzeWithPartialUserlandStubs('
            final class Response extends PartiallyStubbedResponse {
                public function setContent(mixed $content): void {}
            }');
    }

    public function testWiderParamOfAStubbedMethod(): void
    {
        $this->analyzeWithPartialUserlandStubs('
            final class Response extends PartiallyStubbedResponse {
                public function setHeaders(array $headers): void {}
            }');
    }

    public function testNarrowerParamOfAMethodLeftOutOfAStub(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MethodSignatureMismatch');

        $this->analyzeWithPartialUserlandStubs('
            final class Response extends PartiallyStubbedResponse {
                public function setStatus(int $code): void {}
            }');
    }

    public function testFloatParamOverridingAnIntParamLeftOutOfAStub(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MethodSignatureMismatch');

        $this->analyzeWithPartialUserlandStubs('
            final class Response extends PartiallyStubbedResponse {
                public function setStatus(float|string $code): void {}
            }');
    }

    public function testStubbedMethodWithConditionalReturnOverridingSource(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/conditional_return_method.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        // stubs only override classes declared outside the project directories
        $file_path = (string) getcwd() . '/vendor/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Foo;

                interface ConditionallyReturning
                {
                    /**
                     * @param mixed $x
                     * @return ($x is string ? StringResult : OtherResult)
                     */
                    public function m($x = null);
                }

                final class StringResult {}
                final class OtherResult {}

                function stringArg(ConditionallyReturning $c): StringResult {
                    return $c->m("a");
                }

                function intArg(ConditionallyReturning $c): OtherResult {
                    return $c->m(1);
                }

                function defaultArg(ConditionallyReturning $c): OtherResult {
                    return $c->m();
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testExtendOnlyStubbedClass(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/partial_class.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Foo;

                class A extends PartiallyStubbedClass {}

                (new A)->foo(A::class);',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubFileWithExtendedStubbedClass(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/partial_class.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Foo;

                class Bar extends PartiallyStubbedClass  {}

                new Bar();',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubFileWithTemplatedClassDefinitionAndMagicMethodOverride(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/templated_class.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class A {
                    /**
                     * @psalm-pure
                     * @param int $id
                     * @param ?int $lockMode
                     * @param ?int $lockVersion
                     * @return mixed
                     */
                    public function find($id, $lockMode = null, $lockVersion = null) {
                        return null;
                    }
                }

                /** @psalm-suppress MissingTemplateParam */
                class B extends A {}

                class Obj {}

                /**
                 * @method ?Obj find(int $id, $lockMode = null, $lockVersion = null)
                 */
                class C extends B {}',
        );

        // track_unused_suppressions is disabled here: this test exercises stub +
        // magic-method behaviour, and the class-level MissingTemplateParam suppress
        // above is a genuine suppression whose use is not tracked in the (rare)
        // case of a class defined in both a stub and the analysed file.
        $this->analyzeFile($file_path, new Context(), false);
    }

    public function testInheritedMethodUsedInStub(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    findUnusedCode="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->reportUnusedCode();

        $vendor_file_path = (string) getcwd() . '/vendor/vendor_class.php';

        $this->addFile(
            $vendor_file_path,
            '<?php
                namespace SomeVendor;

                class VendorClass {
                    abstract public function foo() : void;

                    public static function vendorFunction(VendorClass $v) : void {
                        $v->foo();
                    }
                }',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class MyClass extends \SomeVendor\VendorClass {
                    public function foo() : void {}
                }

                \SomeVendor\VendorClass::vendorFunction(new MyClass);',
        );

        $this->analyzeFile($file_path, new Context(), false);

        $this->project_analyzer->consolidateAnalyzedData();
    }

    public function testStubWithoutConstructorKeepsTheInheritedConstructor(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:31 - Property'
            . ' App\\MyRequest::$resolver is not defined in constructor of App\\MyRequest',
        );

        $this->analyzeChildOfClassStubbedWithoutConstructor(
            '<?php
                namespace App;

                final class MyRequest extends \Vendor\Request {
                    /** @var \Closure */
                    protected $resolver;
                }',
        );
    }

    public function testStubWithoutConstructorKeepsThePropertiesTheRealConstructorInitializes(): void
    {
        $this->analyzeChildOfClassStubbedWithoutConstructor(
            '<?php
                namespace App;

                final class MyRequest extends \Vendor\Request {}',
        );
    }

    public function testRealConstructorOfAStubbedClassInitializesThroughAnOverriddenMethod(): void
    {
        $this->analyzeChildOfClassStubbedWithoutConstructor(
            '<?php
                namespace App;

                final class MyRequest extends \Vendor\Request {
                    private string $own;

                    protected function init(): void {
                        $this->own = "";
                    }

                    public function own(): string {
                        return $this->own;
                    }
                }',
        );
    }

    public function testParentConstructorOfAStubbedClassInitializesThroughAnOverriddenMethod(): void
    {
        $this->analyzeChildOfClassStubbedWithoutConstructor(
            '<?php
                namespace App;

                final class MyRequest extends \Vendor\Request {
                    private string $own;

                    public function __construct() {
                        parent::__construct();
                    }

                    protected function init(): void {
                        $this->own = "";
                    }

                    public function own(): string {
                        return $this->own;
                    }
                }',
        );
    }

    public function testInheritedConstructorOfAStubbedTraitInitializesTheProperties(): void
    {
        $this->analyzeChildOfStubbedVendorCode(
            '<?php
                namespace Vendor;

                class P {
                    protected string $p;
                }

                trait HasP {
                    public function __construct() {
                        $this->p = "";
                    }

                    public function label(): string {
                        return "";
                    }
                }

                class V extends P {
                    use HasP;
                }',
            '<?php
                namespace Vendor;

                trait HasP {
                    /** @return non-empty-string */
                    public function label(): string {}
                }',
            '<?php
                namespace App;

                final class Child extends \Vendor\V {}',
        );
    }

    public function testParentConstructorOfAStubbedTraitInitializesTheProperties(): void
    {
        $this->analyzeChildOfStubbedVendorCode(
            '<?php
                namespace Vendor;

                class P {
                    protected string $p;
                }

                trait HasP {
                    public function __construct() {
                        $this->p = "";
                    }

                    public function label(): string {
                        return "";
                    }
                }

                class V extends P {
                    use HasP;
                }',
            '<?php
                namespace Vendor;

                trait HasP {
                    /** @return non-empty-string */
                    public function label(): string {}
                }',
            '<?php
                namespace App;

                final class Child extends \Vendor\V {
                    public function __construct() {
                        parent::__construct();
                    }
                }',
        );
    }

    public function testParentConstructorInheritedByAStubbedClassInitializesTheProperties(): void
    {
        $this->analyzeChildOfStubbedVendorCode(
            '<?php
                namespace Vendor;

                class Grand {
                    protected string $g;

                    public function __construct() {
                        $this->g = "";
                    }
                }

                class Mid extends Grand {
                    public function name(): string {
                        return "";
                    }
                }',
            '<?php
                namespace Vendor;

                class Mid extends Grand {
                    /** @return non-empty-string */
                    public function name(): string {}
                }',
            '<?php
                namespace App;

                final class Child extends \Vendor\Mid {
                    public function __construct() {
                        parent::__construct();
                    }
                }',
        );
    }

    public function testConstructorOfStubbedAncestorCalledByItsName(): void
    {
        $this->analyzeChildOfClassStubbedWithoutConstructor(
            '<?php
                namespace App;

                final class MyRequest extends \Vendor\Request {
                    public string $own;

                    public function __construct() {
                        \Vendor\Request::__construct();
                        $this->own = "";
                    }
                }',
        );
    }

    public function testConstructorOfStubbedClassesThatExtendEachOther(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/classes_that_extend_each_other.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace App;

                final class MyRequest extends \Vendor\Request {
                    public string $own;

                    public function __construct() {
                        parent::__construct();
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            ['Property App\MyRequest::$own is not defined in constructor of App\MyRequest or in any methods called'
                . ' in the constructor'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    /**
     * @param list<string> $expected_issues line and type of each issue
     */
    #[DataProvider('providerClassLikesThatExtendEachOtherAndAStub')]
    public function testClassLikesThatExtendEachOtherAndAStub(string $code, array $expected_issues): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/class_and_interface_without_members.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());

        $this->assertSame($expected_issues, array_map(
            static fn(IssueData $issue): string => $issue->line_from . ' ' . $issue->type,
            IssueBuffer::getIssuesDataForFile($file_path),
        ));
    }

    /**
     * @return iterable<string, array{code: string, expected_issues: list<string>}>
     * @psalm-pure
     */
    public static function providerClassLikesThatExtendEachOtherAndAStub(): iterable
    {
        return [
            'classesAndAnInterfaceOfAStub' => [
                'code' => '<?php
                    class A extends B {}
                    class B extends A implements \Vendor\StubbedInterface {}',
                'expected_issues' => ['2 CircularReference', '3 CircularReference'],
            ],
            'interfacesAndAnInterfaceOfAStub' => [
                'code' => '<?php
                    interface A extends B {}
                    interface B extends A, \Vendor\StubbedInterface {}',
                'expected_issues' => ['2 CircularReference', '3 CircularReference'],
            ],
            'classesAndTwoInterfacesOfAStub' => [
                'code' => '<?php
                    class A extends B implements \Vendor\StubbedInterface {}
                    class B extends A implements \Vendor\OtherStubbedInterface {}',
                'expected_issues' => ['2 CircularReference', '3 CircularReference'],
            ],
            'interfacesAndTwoInterfacesOfAStub' => [
                'code' => '<?php
                    interface A extends B, \Vendor\StubbedInterface {}
                    interface B extends A, \Vendor\OtherStubbedInterface {}',
                'expected_issues' => ['2 CircularReference', '3 CircularReference'],
            ],
            'classThatImplementsItselfAndExtendsAClassOfAStub' => [
                'code' => '<?php
                    class A extends \Vendor\StubbedClass implements A {}',
                'expected_issues' => ['2 CircularReference', '2 UndefinedInterface'],
            ],
        ];
    }

    public function testStubWithConstructorReportsPropertyNotSetInConstructor(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PropertyNotSetInConstructor');

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/class_with_constructor.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        // stubs only override classes declared outside the project directories
        $this->addFile(
            (string) getcwd() . '/vendor/Request.php',
            '<?php
                namespace Vendor;

                class Request {
                    public function __construct() {}
                }',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace App;

                final class MyRequest extends \Vendor\Request {
                    public string $own;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubWithConstructorDoesNotReportInheritedProperties(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/class_with_constructor.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        // stubs only override classes declared outside the project directories
        $this->addFile(
            (string) getcwd() . '/vendor/BaseRequest.php',
            '<?php
                namespace Vendor;

                class BaseRequest {
                    protected string $real;
                }',
        );
        $this->addFile(
            (string) getcwd() . '/vendor/Request.php',
            '<?php
                namespace Vendor;

                class Request extends BaseRequest {
                    public function __construct() {
                        $this->real = "";
                    }
                }',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace App;

                final class MyRequest extends \Vendor\Request {}

                final class ExplicitRequest extends \Vendor\Request {
                    public function __construct() {
                        parent::__construct();
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testPluginStubWithConstructorReportsPropertyNotSetInConstructor(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PropertyNotSetInConstructor');

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $stub_file_path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fixtures'
            . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'class_with_constructor.phpstub';
        (new PluginRegistrationSocket(
            $this->project_analyzer->getConfig(),
            $this->project_analyzer->getCodebase(),
        ))->addStubFile($stub_file_path);

        // stubs only override classes declared outside the project directories
        $this->addFile(
            (string) getcwd() . '/vendor/Request.php',
            '<?php
                namespace Vendor;

                class Request {
                    public function __construct() {}
                }',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace App;

                final class MyRequest extends \Vendor\Request {
                    public string $own;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubOfBuiltinClassWithoutConstructorKeepsMissingConstructor(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MissingConstructor');

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/partial_builtin_class.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class MyDateTime extends DateTime {
                    public string $foo;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    private function analyzeChildOfStubbedVendorCode(string $vendor_code, string $stub_code, string $code): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $this->addStubFile((string) getcwd() . DIRECTORY_SEPARATOR . 'vendor.phpstub', $stub_code);

        // stubs only override class-likes declared outside the project directories
        $this->addFile((string) getcwd() . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'Vendor.php', $vendor_code);

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());
    }

    private function analyzeChildOfClassStubbedWithoutConstructor(string $code): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/class_without_constructor.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        // stubs only override classes declared outside the project directories
        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'Request.php',
            '<?php
                namespace Vendor;

                class Request {
                    public string $real;
                    public string $query;

                    public function __construct() {
                        $this->real = "";
                        $this->query = "";
                        $this->init();
                    }

                    protected function init(): void {}
                }',
        );

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());
    }

    public function testBodyOfStubbedTraitMethodIsNotAnalyzed(): void
    {
        $this->analyzeUserOfStubbedLibrary(
            '<?php
                namespace App;

                final class Consumer {
                    use \Vendor\Refined;
                }

                echo (new Consumer())->answer();',
        );
    }

    public function testPropertyOfStubbedTraitIsInitializedByItsConstructor(): void
    {
        $this->analyzeUserOfStubbedLibrary(
            '<?php
                namespace App;

                final class Person {
                    use \Vendor\HasName;

                    public function name(): string {
                        return $this->name;
                    }
                }

                echo (new Person())->name();',
        );
    }

    public function testOwnPropertyOfClassUsingStubbedTraitConstructorIsNotInitialized(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('somefile.php:7:33 - Property App\\Person::$age is not defined in constructor');

        $this->analyzeUserOfStubbedLibrary(
            '<?php
                namespace App;

                final class Person {
                    use \Vendor\HasName;

                    private int $age;

                    public function age(): int {
                        return $this->age;
                    }
                }

                echo (new Person())->age();',
        );
    }

    public function testPropertyOfATraitUsedByAStubbedTraitIsInitializedByItsConstructor(): void
    {
        $this->analyzeUserOfStubbedLibrary(
            '<?php
                namespace App;

                final class Tag {
                    use \Vendor\HasLabel;

                    public function label(): string {
                        return $this->label;
                    }
                }

                echo (new Tag())->label();',
        );
    }

    public function testPropertyOfStubbedParentIsInitializedByItsConstructor(): void
    {
        $this->analyzeUserOfStubbedLibrary(
            '<?php
                namespace App;

                final class Child extends \Vendor\Base {
                    public function name(): string {
                        return $this->name;
                    }
                }

                echo (new Child())->name();',
        );
    }

    public function testPropertyOfATraitUsedByAStubbedParentIsInitializedByItsConstructor(): void
    {
        $this->analyzeUserOfStubbedLibrary(
            '<?php
                namespace App;

                final class Tag extends \Vendor\LabelledBase {
                    public function label(): string {
                        return $this->label;
                    }
                }

                echo (new Tag())->label();',
        );
    }

    public function testPropertyOfATraitUsedByAStubbedParentIsInitializedByAParentConstructorCall(): void
    {
        $this->analyzeUserOfStubbedLibrary(
            '<?php
                namespace App;

                final class Tag extends \Vendor\LabelledBase {
                    private int $count;

                    public function __construct() {
                        parent::__construct();
                        $this->count = 1;
                    }

                    public function label(): string {
                        return $this->label . $this->count;
                    }
                }

                echo (new Tag())->label();',
        );
    }

    public function testTemplatedPropertyOfStubbedParentKeepsItsArgumentAfterAParentConstructorCall(): void
    {
        $this->analyzeUserOfStubbedLibrary(
            '<?php
                namespace App;

                /** @extends \Vendor\Box<int> */
                final class IntBox extends \Vendor\Box {
                    public function __construct() {
                        parent::__construct(1);
                        echo $this->content + 1;
                    }
                }

                new IntBox();',
        );
    }

    public function testPropertyShadowingAPrivateOneOfStubbedParentIsNotInitialized(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('somefile.php:5:36 - Property App\\Child::$secret is not defined in constructor');

        $this->analyzeUserOfStubbedLibrary(
            '<?php
                namespace App;

                final class Child extends \Vendor\Base {
                    private string $secret;

                    public function secret(): string {
                        return $this->secret;
                    }
                }

                echo (new Child())->secret();',
        );
    }

    public function testParamOfStubbedTraitConstructorIsNotUnused(): void
    {
        $this->analyzeUserOfStubbedLibrary(
            '<?php
                namespace App;

                final class Item {
                    use \Vendor\Identified;

                    public function label(): string {
                        return "item";
                    }
                }

                echo (new Item(1))->label();',
            true,
        );
    }

    public function testSignatureOfAbstractStubbedTraitMethodIsChecked(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MethodSignatureMismatch');

        $this->analyzeUserOfStubbedLibrary(
            '<?php
                namespace App;

                final class Item {
                    use \Vendor\Identified;

                    public function label(): int {
                        return 1;
                    }
                }

                echo (new Item(1))->label();',
        );
    }

    private function analyzeUserOfStubbedLibrary(string $code, bool $find_unused_code = false): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    findUnusedCode="' . ($find_unused_code ? 'true' : 'false') . '"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/library_with_constructors.phpstub" preloadClasses="true" />
                    </stubs>
                </psalm>',
            ),
        );

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->visitPreloadedStubFiles($codebase);

        if ($find_unused_code) {
            $codebase->reportUnusedCode();
        }

        // stubs only override class-likes declared outside the project directories
        $this->addFile(
            (string) getcwd() . '/vendor/library_with_constructors.php',
            '<?php
                namespace Vendor;

                trait Refined {
                    public function answer(): int {
                        return 42;
                    }
                }

                trait HasName {
                    private string $name;

                    public function __construct() {
                        $this->name = "x";
                    }
                }

                trait Identified {
                    public function __construct(int $id) {
                        echo $id;
                    }

                    abstract public function label(): string;
                }

                class Base {
                    protected string $name;

                    private string $secret;

                    public function __construct() {
                        $this->name = "x";
                        $this->secret = "y";
                        echo $this->secret;
                    }
                }

                trait Labelled {
                    protected string $label;
                }

                trait HasLabel {
                    use Labelled;

                    public function __construct() {
                        $this->label = "x";
                    }
                }

                class Box {
                    /** @var mixed */
                    protected $content;

                    public function __construct(mixed $content) {
                        $this->content = $content;
                    }
                }

                class LabelledBase {
                    use Labelled;

                    public function __construct() {
                        $this->label = "x";
                    }
                }',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context(), !$find_unused_code);

        if ($find_unused_code) {
            $this->project_analyzer->consolidateAnalyzedData();
        }
    }

    public function testStubOverridingMissingClass(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <stubs>
                        <file name="tests/fixtures/stubs/MissingClass.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php

                echo "hello";',
        );

        $this->expectException(InvalidClasslikeOverrideException::class);

        $this->analyzeFile($file_path, new Context());
    }

    public function testPreloadedStubOverridingALibraryClass(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <stubs>
                        <file name="tests/fixtures/stubs/preloaded_library_class_override.phpstub" preloadClasses="true" />
                    </stubs>
                </psalm>',
            ),
        );
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->visitPreloadedStubFiles($codebase);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $comment = new PhpParser\Comment("/** x */");
                $text = $comment->getText();
                $reformatted = $comment->getReformattedText();',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        // the stub overrides the method it declares, the others are those of the library
        self::assertSame('non-empty-string', $context->vars_in_scope['$text']->getId());
        self::assertSame('string', $context->vars_in_scope['$reformatted']->getId());
    }

    public function testPreloadedStubWithASyntaxErrorReportsItAndOverridesTheClassItDeclares(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <stubs>
                        <file name="tests/fixtures/stubs/preloaded_library_class_override_with_a_syntax_error.phpstub" preloadClasses="true" />
                    </stubs>
                </psalm>',
            ),
        );
        $this->project_analyzer->getConfig()->throw_exception = false;
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->visitPreloadedStubFiles($codebase);

        $stub_path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fixtures'
            . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR
            . 'preloaded_library_class_override_with_a_syntax_error.phpstub';
        self::assertSame(
            ['ParseError'],
            array_column(IssueBuffer::getIssuesDataForFile($stub_path), 'type'),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $comment = new PhpParser\Comment("/** x */");
                $text = $comment->getText();',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        self::assertSame('non-empty-string', $context->vars_in_scope['$text']->getId());
    }

    public function testStubWithASyntaxErrorReportsIt(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm errorLevel="1">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <stubs>
                        <file name="tests/fixtures/stubs/stub_with_a_syntax_error.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php echo 1;');
        $this->analyzeFile($file_path, new Context());

        $stub_path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fixtures'
            . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'stub_with_a_syntax_error.phpstub';
        self::assertSame(
            ['ParseError'],
            array_column(IssueBuffer::getIssuesDataForFile($stub_path), 'type'),
        );

        IssueBuffer::clear();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->visitStubFiles($codebase);
        self::assertSame(
            ['ParseError'],
            array_column(IssueBuffer::getIssuesDataForFile($stub_path), 'type'),
        );
    }

    public function testPreloadedStubWithAnUnknownPsalmAnnotationReportsIt(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <stubs>
                        <file name="tests/fixtures/stubs/preloaded_unknown_psalm_annotation.phpstub" preloadClasses="true" />
                    </stubs>
                </psalm>',
            ),
        );
        $codebase = $this->project_analyzer->getCodebase();

        // reported like the other docblock issues of stubs, instead of crashing the search for overriding classes
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/InvalidDocblock.*Unrecognised annotation @psalm-retrun/');

        $codebase->config->visitPreloadedStubFiles($codebase);
    }

    public function testPreloadedStubOverridingMissingClass(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <stubs>
                        <file name="tests/fixtures/stubs/MissingClass.phpstub" preloadClasses="true" />
                    </stubs>
                </psalm>',
            ),
        );
        $codebase = $this->project_analyzer->getCodebase();

        $this->expectException(InvalidClasslikeOverrideException::class);

        $codebase->config->visitPreloadedStubFiles($codebase);
    }

    public function testStubOverridingMissingMethod(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <stubs>
                        <file name="tests/fixtures/stubs/MissingMethod.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php

                echo "hello";',
        );

        $this->expectException(InvalidMethodOverrideException::class);

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubReplacingInterfaceDocblock(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <stubs>
                        <file name="tests/fixtures/stubs/Doctrine.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $this->addFile(
            (string) getcwd() . '/vendor/doctrine/import.php',
            '<?php
                namespace Doctrine\ORM;

                interface EntityManagerInterface
                {
                    /**
                     * @param string $entityName The name of the entity type.
                     * @param mixed  $id         The entity identifier.
                     *
                     * @return object|null The entity reference.
                     */
                    public function getReference($entityName, $id);
                }

                class EntityManager implements EntityManagerInterface
                {
                    /**
                     * @psalm-suppress InvalidReturnType
                     */
                    public function getReference($entityName, $id) {
                        /**
                         * @psalm-suppress InvalidReturnStatement
                         */
                        return new \stdClass;
                    }
                }',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                use Doctrine\ORM\EntityManager;

                class A {}

                function em(EntityManager $em) : void {
                    echo $em->getReference(A::class, 1);
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('A|null');

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * This covers the following case encountered by mmcev106:
     * - A function was defined without a docblock
     * - The autoloader defined a global containing the path to that file
     * - The code being scanned required the path specified by the autoloader defined global
     * - A docblock was added via a stub that marked the function as a taint source
     * - The stub docblock was incorrectly ignored, causing the the taint source to be ignored
     */
    public function testAutoloadDefinedRequirePath(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    autoloader="tests/fixtures/stubs/define_custom_require_path.php"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/custom_taint_source.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $this->project_analyzer->trackTaintedInputs();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                require_once CUSTOM_REQUIRE_PATH;
                echo custom_taint_source();',
        );

        $this->expectExceptionMessage('TaintedHtml - src/somefile.php');
        $this->analyzeFile($file_path, new Context());
    }

    /**
     * Stubs aren't analyzed, so their docblock issues are reported once they are scanned
     */
    public function testDocblockIssueOfAStubMethod(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            'No generic params provided for type in docblock for StubbedWithInvalidDocblock::get',
        );
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/invalid_docblocks.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                (new StubbedWithInvalidDocblock())->get();',
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * Stubs aren't analyzed, so the docblock issues of their taint annotations are reported once they are scanned
     */
    public function testInvalidTaintAnnotationOfAStub(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('@psalm-taint-sink expects 2 arguments in docblock for invalid_taint_sink');
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/invalid_taint_annotations.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                invalid_taint_sink("text");',
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * A stub redeclaring a method of an earlier stub (e.g. to add its purity) keeps the earlier stub's sinks
     */
    public function testRedeclaredStubMethodKeepsTheSinksOfTheEarlierStub(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('TaintedHtml - src/somefile.php');

        $this->analyzeWithRedeclaredStubMethod(
            '<?php
                $html = $_GET["html"];
                if (is_string($html)) {
                    new StubRedeclaringASinkHolder($html, "SELECT 1");
                }',
        );
    }

    public function testRedeclaredStubMethodAddsItsOwnSinks(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('TaintedSql - src/somefile.php');

        $this->analyzeWithRedeclaredStubMethod(
            '<?php
                $query = $_GET["query"];
                if (is_string($query)) {
                    new StubRedeclaringASinkHolder("<b>bold</b>", $query);
                }',
        );
    }

    /**
     * The project is scanned before the stubs: a class implementing an interface of a stub is populated again once the
     * stub declares it, and takes the sinks of its methods
     */
    public function testProjectClassImplementingAStubInterfaceTakesItsSinks(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('TaintedShell - src/somefile.php:9');

        $this->analyzeWithInterfaceAndTraitStub(
            '<?php
                final class LocalRunner implements StubRunner {
                    public function run(string $command): void {}
                }

                $command = $_GET["command"];
                if (is_string($command)) {
                    // via the class, whose method declares no sink of its own
                    (new LocalRunner())->run($command);
                }',
        );
    }

    public function testProjectClassImplementingAProjectInterfaceExtendingAStubInterfaceTakesItsSinks(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('TaintedShell - src/somefile.php:10');

        $this->analyzeWithInterfaceAndTraitStub(
            '<?php
                interface NamedRunner extends StubRunner {}
                final class Named implements NamedRunner {
                    public function run(string $command): void {}
                }

                $command = $_GET["command"];
                if (is_string($command)) {
                    // the class was populated from the interface before the stub declared its parent
                    (new Named())->run($command);
                }',
        );
    }

    public function testProjectClassImplementingAnAliasOfAStubTakesItsSinks(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('TaintedShell - src/somefile.php:8');

        $this->analyzeWithInterfaceAndTraitStub(
            '<?php
                final class LocalRunner implements AliasOfStubRunner {
                    public function run(string $command): void {}
                }

                $command = $_GET["command"];
                if (is_string($command)) {
                    (new LocalRunner())->run($command);
                }',
        );
    }

    public function testProjectClassExtendingAnAliasOfAStubTakesItsMethods(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('TaintedShell - src/somefile.php:6');

        $this->analyzeWithInterfaceAndTraitStub(
            '<?php
                final class Child extends AliasOfStubParent {}

                $command = $_GET["command"];
                if (is_string($command)) {
                    (new Child())->exec($command);
                }',
        );
    }

    public function testProjectClassImplementingAnAliasOfAGenericStubBindsItsTemplate(): void
    {
        $this->analyzeWithInterfaceAndTraitStub(
            '<?php
                /** @implements AliasOfStubBox<int> */
                final class IntBox implements AliasOfStubBox {
                    public function get() { return 1; }
                }

                $value = (new IntBox())->get();
                /** @psalm-check-type-exact $value = int */;',
        );
    }

    public function testProjectClassUsingAStubTraitTakesItsMethods(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('TaintedShell - src/somefile.php:6');

        $this->analyzeWithInterfaceAndTraitStub(
            '<?php
                final class UsesTrait { use StubRunsCommands; }

                $command = $_GET["command"];
                if (is_string($command)) {
                    (new UsesTrait())->exec($command);
                }',
        );
    }

    public function testProjectClassExtendingAClassUsingAStubTraitTakesItsMethods(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('TaintedShell - src/somefile.php:7');

        $this->analyzeWithInterfaceAndTraitStub(
            '<?php
                class UsesTrait { use StubRunsCommands; }
                final class Child extends UsesTrait {}

                $command = $_GET["command"];
                if (is_string($command)) {
                    (new Child())->exec($command);
                }',
        );
    }

    public function testProjectClassUsingATraitUsingAStubTraitTakesItsMethods(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('TaintedShell - src/somefile.php:7');

        $this->analyzeWithInterfaceAndTraitStub(
            '<?php
                trait RunsCommands { use StubRunsCommands; }
                final class UsesTrait { use RunsCommands; }

                $command = $_GET["command"];
                if (is_string($command)) {
                    (new UsesTrait())->exec($command);
                }',
        );
    }

    public function testProjectClassOfAStubInterfaceOrTraitWithoutInput(): void
    {
        $this->analyzeWithInterfaceAndTraitStub(
            '<?php
                final class LocalRunner implements StubRunner {
                    public function run(string $command): void {}
                }
                final class UsesTrait { use StubRunsCommands; }

                (new LocalRunner())->run("ls");
                (new UsesTrait())->exec("ls");',
        );
    }

    private function analyzeWithInterfaceAndTraitStub(string $code): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/interface_and_trait_with_sinks.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );
        $this->project_analyzer->trackTaintedInputs();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src/somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());
    }

    public function testRedeclaredStubMethodKeepsItsDeprecatedParameter(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('DeprecatedParameter - src/somefile.php:3');

        $this->analyzeWithRedeclaredStubMethod(
            '<?php
                function run(StubRedeclaringASinkHolder $holder): void {
                    $holder->run("a");
                }',
        );
    }

    private function analyzeWithRedeclaredStubMethod(string $code): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/redeclared_method_taints_first.phpstub" />
                        <file name="tests/fixtures/stubs/redeclared_method_taints_second.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );
        $this->project_analyzer->trackTaintedInputs();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src/somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());
    }

    public function testStubReturnReplacesTheReturnThisOfTheScannedMethod(): void
    {
        $context = $this->analyzeWithStubsRedeclaringReceiverMethods('$x = $r->using(stdClass::class);');

        $this->assertContextVars(
            ['$x===' => 'StubbedRelation<int|stdClass>', '$r===' => 'StubbedRelation<stdClass>'],
            $context,
        );
    }

    public function testReturnTypeProviderAnswersForAStubbedMethodThatReturnedThis(): void
    {
        $context = $this->analyzeWithStubsRedeclaringReceiverMethods(
            '$x = $r->using(stdClass::class);',
            Type::getInt(),
        );

        $this->assertContextVars(['$x===' => 'int'], $context);
    }

    public function testLaterStubReturnReplacesTheReturnThisOfAnEarlierStub(): void
    {
        $context = $this->analyzeWithStubsRedeclaringReceiverMethods('$x = $r->usingTwice(stdClass::class);');

        $this->assertContextVars(['$x===' => 'StubbedRelation<int|stdClass>'], $context);
    }

    public function testStubReturnReplacesTheReturnThisTheScannedBodyProves(): void
    {
        $context = $this->analyzeWithStubsRedeclaringReceiverMethods('$x = $r->with(1.5);');

        $this->assertContextVars(['$x===' => 'StubbedRelation<int>'], $context);
    }

    public function testOverrideOfAStubbedMethodNoLongerReturningThisMayReturnAnotherObject(): void
    {
        $this->analyzeWithStubsRedeclaringReceiverMethods(
            '/** @extends StubbedRelation<int> */
            final class CopyingRelation extends StubbedRelation
            {
                public function chain()
                {
                    return new self();
                }
            }',
        );
    }

    public function testStubKeepsItsOwnReturnThisAndThisOut(): void
    {
        $context = $this->analyzeWithStubsRedeclaringReceiverMethods('$x = $r->usingKept(stdClass::class);');

        $this->assertContextVars(
            ['$x===' => 'StubbedRelation<float|stdClass>', '$r===' => 'StubbedRelation<float|stdClass>'],
            $context,
        );
    }

    public function testStubWithoutReturnTypeKeepsTheReturnThisOfTheScannedMethod(): void
    {
        $this->analyzeWithStubsRedeclaringReceiverMethods(
            '/** @extends StubbedRelation<int> */
            final class ChainingRelation extends StubbedRelation
            {
                /** @psalm-external-mutation-free */
                public function setTwice(): void
                {
                    $this->setA(1)->setA(2);
                }
            }',
        );
    }

    public function testStubReturnReplacesTheOverloadsOfTheScannedMethod(): void
    {
        $context = $this->analyzeWithStubsRedeclaringReceiverMethods('$x = $r->pick(1);');

        $this->assertContextVars(['$x===' => 'float'], $context);
    }

    public function testStubOverloadsReplaceTheOverloadsOfTheScannedMethod(): void
    {
        $context = $this->analyzeWithStubsRedeclaringReceiverMethods('$x = $r->pickOwn(1);');

        $this->assertContextVars(['$x===' => 'bool'], $context);
    }

    public function testStubWithoutReturnTypeKeepsTheOverloadsOfTheScannedMethod(): void
    {
        $context = $this->analyzeWithStubsRedeclaringReceiverMethods('$x = $r->pickKept(1);');

        $this->assertContextVars(['$x===' => 'int'], $context);
    }

    /**
     * Analyzes `$code` after a `StubbedRelation<string> $r`, with a scanned `StubbedRelation` redeclared by two stubs
     */
    private function analyzeWithStubsRedeclaringReceiverMethods(
        string $code,
        ?Union $provided_return_type = null,
    ): Context {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/redeclared_receiver_methods.phpstub" />
                        <file name="tests/fixtures/stubs/redeclared_receiver_methods_later.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        if ($provided_return_type !== null) {
            $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
                'StubbedRelation',
                static fn(MethodReturnTypeProviderEvent $event): ?Union
                    => $event->getMethodNameLowercase() === 'using' ? $provided_return_type : null,
            );
        }

        // stubs only override classes declared outside the project directories
        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'vendor/receiver_methods.php',
            '<?php
                /** @template T */
                class StubbedRelation
                {
                    /**
                     * @template N
                     * @param class-string<N> $c
                     * @return $this
                     * @psalm-this-out StubbedRelation<N>
                     */
                    public function using($c) { return $this; }

                    /**
                     * @template N
                     * @param class-string<N> $c
                     * @return $this
                     * @psalm-this-out StubbedRelation<N>
                     */
                    public function usingKept($c) { return $this; }

                    public function usingTwice($c) { return $this; }

                    /**
                     * @template N
                     * @param N $v
                     * @psalm-this-out StubbedRelation<N>
                     */
                    final public function with($v) { return $this; }

                    /**
                     * @return $this
                     */
                    public function chain() { return $this; }

                    /**
                     * @psalm-overload (int $x): int
                     * @psalm-overload (string $x): string
                     * @param int|string $x
                     * @return int|string
                     */
                    public function pick($x) { return $x; }

                    /**
                     * @psalm-overload (int $x): int
                     * @psalm-overload (string $x): string
                     * @param int|string $x
                     * @return int|string
                     */
                    public function pickOwn($x) { return $x; }

                    /**
                     * @psalm-overload (int $x): int
                     * @psalm-overload (string $x): string
                     */
                    public function pickKept(int|string $x): int|string { return $x; }

                    /** @var int */
                    public $a = 0;

                    /**
                     * @return $this
                     * @psalm-external-mutation-free
                     */
                    public function setA(int $a) { $this->a = $a; return $this; }
                }',
        );

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src/somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /** @var StubbedRelation<string> $r */
                $r = new StubbedRelation();
                ' . $code,
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        return $context;
    }

    private function analyzeWithLibraryStubs(string $code, bool $load_library_stubs = true): Config
    {
        $config = TestConfig::loadFromXML(
            dirname(__DIR__),
            '<?xml version="1.0"?>
            <psalm
                errorLevel="1"
                loadLibraryStubs="' . ($load_library_stubs ? 'true' : 'false') . '"
            >
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
            </psalm>',
        );
        $config->library_stubs_dir = self::getLibraryStubsDir();
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig($config);
        $this->project_analyzer->trackTaintedInputs();

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src/somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        return $config;
    }

    /**
     * @psalm-pure
     */
    private static function getLibraryStubsDir(): string
    {
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'fixtures'
            . DIRECTORY_SEPARATOR . 'library_stubs';
    }

    public function testLibraryStubIsNotLoadedWithoutItsClassesOrFunctions(): void
    {
        $config = $this->analyzeWithLibraryStubs(
            '<?php
                echo "safe";',
        );

        $this->assertNotContains(
            self::getLibraryStubsDir() . DIRECTORY_SEPARATOR . 'library' . DIRECTORY_SEPARATOR . 'client.phpstub',
            $config->internal_stubs,
        );
        $this->assertNotContains(
            self::getLibraryStubsDir() . DIRECTORY_SEPARATOR . 'library' . DIRECTORY_SEPARATOR . 'functions.phpstub',
            $config->internal_stubs,
        );
    }

    public function testLibraryStubIsNotLoadedWhenLibraryStubsAreDisabled(): void
    {
        $config = $this->analyzeWithLibraryStubs(
            '<?php
                namespace LibraryStub;

                class Client
                {
                    public function get(string $url): string
                    {
                        return "";
                    }
                }

                function f(string $url): void {
                    (new Client())->get($url);
                }',
            false,
        );

        $this->assertNotContains(
            self::getLibraryStubsDir() . DIRECTORY_SEPARATOR . 'library' . DIRECTORY_SEPARATOR . 'client.phpstub',
            $config->internal_stubs,
        );
    }

    public function testLibraryStubIndexIsReadFromTheParserCache(): void
    {
        $stub_path = self::writeLibraryStub('namespace LibraryStubCache; class Client {}');
        // what the cache says the stub declares, which its code doesn't: only the cached index can load it
        $parser_cache_provider = new class ($stub_path) extends ParserCacheProvider {
            public function __construct(private readonly string $stub_path)
            {
                parent::__construct(Config::getInstance(), CacheMode::Memory);
            }

            /** @psalm-capabilities read-props */
            #[Override]
            public function loadLibraryStubIndex(string $dir, string $hash): ?array
            {
                return [$this->stub_path => [['App\Used'], [], null]];
            }
        };

        $config = $this->analyzeWithLibraryStub(
            dirname($stub_path, 2),
            '<?php
                namespace App;

                final class Used {}',
            $parser_cache_provider,
        );

        $this->assertContains($stub_path, $config->internal_stubs);
    }

    public function testLibraryStubIndexIsMadeAgainWhenAStubChanges(): void
    {
        $stub_path = self::writeLibraryStub('namespace LibraryStubCache; class Client {}');
        $parser_cache_provider = new class extends ParserCacheProvider {
            /** @var list<string> */
            public array $loaded_hashes = [];

            /** @var array<string, array<string, array{list<string>, list<lowercase-string>, ?string}>> */
            public array $saved = [];

            public function __construct()
            {
                parent::__construct(Config::getInstance(), CacheMode::Memory);
            }

            /** @psalm-capabilities read-props|write-this-props|write-refs */
            #[Override]
            public function loadLibraryStubIndex(string $dir, string $hash): ?array
            {
                $this->loaded_hashes[] = $hash;

                return null;
            }

            /** @psalm-capabilities read-props|write-this-props|write-refs */
            #[Override]
            public function saveLibraryStubIndex(string $dir, string $hash, array $index): void
            {
                $this->saved[$hash] = $index;
            }
        };

        $code = '<?php
            echo "safe";';
        $this->analyzeWithLibraryStub(dirname($stub_path, 2), $code, $parser_cache_provider);
        file_put_contents($stub_path, '<?php namespace LibraryStubCache; class Client {} function get(): void {}');
        $this->analyzeWithLibraryStub(dirname($stub_path, 2), $code, $parser_cache_provider);
        file_put_contents(
            $stub_path,
            "<?php\n// @psalm-package-version ^2\nnamespace LibraryStubCache; class Client {} function get(): void {}",
        );
        $this->analyzeWithLibraryStub(dirname($stub_path, 2), $code, $parser_cache_provider);

        $this->assertCount(3, $parser_cache_provider->loaded_hashes);
        $this->assertSame(
            [
                [$stub_path => [['LibraryStubCache\Client'], [], null]],
                [$stub_path => [['LibraryStubCache\Client'], ['librarystubcache\get'], null]],
                [$stub_path => [['LibraryStubCache\Client'], ['librarystubcache\get'], '^2']],
            ],
            array_values($parser_cache_provider->saved),
        );
    }

    public function testLibraryStubSkippedWhenInstalledPackageMajorVersionDiffers(): void
    {
        $project_dir = self::createTempComposerProject([
            'vendor/composer/installed.json' => (string) json_encode([
                'packages' => [
                    [
                        'name' => 'amphp/amp',
                        'version' => 'v2.6.2',
                        'version_normalized' => '2.6.2.0',
                    ],
                ],
            ]),
        ]);

        $config = $this->analyzeInTempProject(
            $project_dir,
            '<?php
                namespace Amp {
                    function delay(int $ms): string
                    {
                        return (string) $ms;
                    }
                }
                namespace App {
                    echo strlen(\Amp\delay(5));
                }',
        );

        $this->assertNotContains(self::getBundledLibraryStub('amphp', 'amp'), $config->internal_stubs);
    }

    public function testLibraryStubLoadedWhenInstalledPackageMajorVersionMatches(): void
    {

        foreach ([
            ['version' => 'v3.1.0', 'version_normalized' => '3.1.0.0'],
            ['version' => '3.x-dev', 'version_normalized' => '3.9999999.9999999.9999999-dev'],
        ] as $package_version) {
            $project_dir = self::createTempComposerProject([
                'vendor/composer/installed.json' => (string) json_encode([
                    'packages' => [
                        ['name' => 'amphp/amp'] + $package_version,
                    ],
                ]),
            ]);

            $config = $this->analyzeInTempProject(
                $project_dir,
                '<?php
                    namespace Amp {
                        function delay(float $timeout, bool $reference = true): void {}
                    }',
            );

            $this->assertContains(self::getBundledLibraryStub('amphp', 'amp'), $config->internal_stubs);
        }
    }

    public function testGuzzleStubLoadedWithGuzzle8KeepsTheTypesOfItsPromises(): void
    {
        $project_dir = self::createTempComposerProject([
            'vendor/composer/installed.json' => (string) json_encode([
                'packages' => [
                    ['name' => 'guzzlehttp/guzzle', 'version' => '8.0.0', 'version_normalized' => '8.0.0.0'],
                    ['name' => 'guzzlehttp/promises', 'version' => '3.0.0', 'version_normalized' => '3.0.0.0'],
                ],
            ]),
        ]);

        $config = $this->analyzeInTempProject(
            $project_dir,
            '<?php
                function get(\GuzzleHttp\ClientInterface $client): void
                {
                    $response = $client->requestAsync("GET", "/")->wait();
                    /** @psalm-check-type-exact $response = \Psr\Http\Message\ResponseInterface */;
                }',
            '<?php
                namespace Psr\Http\Message {
                    interface RequestInterface {}
                    interface ResponseInterface {}
                    interface UriInterface {}
                }
                namespace GuzzleHttp\Promise {
                    /**
                     * @template-covariant TValue
                     * @template-covariant TReason
                     */
                    interface PromiseInterface {
                        /** @return ($unwrap is true ? TValue : null) */
                        public function wait(bool $unwrap = true);
                    }
                }
                namespace GuzzleHttp {
                    use GuzzleHttp\Promise\PromiseInterface;
                    use Psr\Http\Message\ResponseInterface;
                    interface ClientInterface {
                        /** @return PromiseInterface<ResponseInterface, mixed> */
                        public function requestAsync(string $method, $uri, array $options = []): PromiseInterface;
                    }
                }',
        );

        $this->assertContains(self::getBundledLibraryStub('guzzlehttp', 'guzzle'), $config->internal_stubs);
        $this->assertNotContains(self::getBundledLibraryStub('guzzlehttp', 'promises'), $config->internal_stubs);
    }

    /**
     * @return array<string, array{?string, bool}>
     * @psalm-pure
     */
    public static function providerHttpClientContractsStubVersions(): array
    {
        return [
            'contracts2' => ['v2.5.5', false],
            'contracts3' => ['v3.0.0', true],
            'missingVersion' => [null, false],
            'branchVersion' => ['dev-main', false],
        ];
    }

    #[DataProvider('providerHttpClientContractsStubVersions')]
    public function testHttpClientContractsStubVersions(?string $version, bool $has_with_options): void
    {
        $project_dir = self::createTempComposerProject([
            'vendor/composer/installed.json' => (string) json_encode([
                'packages' => $version === null ? [] : [
                    [
                        'name' => 'symfony/http-client-contracts',
                        'version' => $version,
                    ],
                ],
            ]),
        ]);

        $client_method = $has_with_options
            ? 'public function withOptions(array $options): static { return clone $this; }'
            : '';
        $interface_method = $has_with_options ? 'public function withOptions(array $options): static;' : '';
        $config = $this->analyzeInTempProject(
            $project_dir,
            '<?php
                use Symfony\Contracts\HttpClient\HttpClientInterface;
                use Symfony\Contracts\HttpClient\ResponseInterface;

                final class Client implements HttpClientInterface {
                    public function request(string $method, string $url, array $options = []): ResponseInterface {
                        throw new \BadMethodCallException();
                    }
                    ' . $client_method . '
                }',
            '<?php
                namespace Symfony\Contracts\HttpClient;

                interface HttpClientInterface {
                    public function request(string $method, string $url, array $options = []): ResponseInterface;
                    ' . $interface_method . '
                }

                interface ResponseInterface {
                    public function getHeaders(bool $throw = true): array;
                    public function getContent(bool $throw = true): string;
                    public function toArray(bool $throw = true): array;
                    public function getInfo(?string $type = null): mixed;
                }

                interface ChunkInterface {
                    public function getInformationalStatus(): ?array;
                    public function getContent(): string;
                }',
        );

        $this->assertContains(
            self::getBundledLibraryStub('symfony', 'http-client-contracts'),
            $config->internal_stubs,
        );
        $this->assertSame(
            $has_with_options,
            in_array(self::getBundledLibraryStub('symfony', 'http-client-contracts@3'), $config->internal_stubs, true),
        );
    }

    public function testLibraryStubSkippedFromComposerLock(): void
    {
        $code = '<?php
            namespace Amp {
                function delay(int $ms): string
                {
                    return (string) $ms;
                }
            }
            namespace App {
                echo strlen(\Amp\delay(5));
            }';

        $lock_project_dir = self::createTempComposerProject([
            'composer.lock' => (string) json_encode([
                'packages' => [
                    [
                        'name' => 'amphp/amp',
                        'version' => 'v2.6.2',
                    ],
                ],
            ]),
        ]);
        $lock_config = $this->analyzeInTempProject($lock_project_dir, $code);
        $this->assertNotContains(self::getBundledLibraryStub('amphp', 'amp'), $lock_config->internal_stubs);
    }

    public function testLibraryStubFailOpenWhenPackageVersionUnknown(): void
    {
        $code = '<?php
            namespace Amp {
                function delay(float $timeout, bool $reference = true): void {}
            }';

        // Package absent from installed.json
        $absent_dir = self::createTempComposerProject([
            'vendor/composer/installed.json' => (string) json_encode([
                'packages' => [
                    ['name' => 'other/package', 'version' => '1.0.0'],
                ],
            ]),
        ]);
        $this->assertContains(self::getBundledLibraryStub('amphp', 'amp'), $this->analyzeInTempProject($absent_dir, $code)->internal_stubs);

        // Non-numeric branch version (dev-main)
        $dev_dir = self::createTempComposerProject([
            'vendor/composer/installed.json' => (string) json_encode([
                'packages' => [
                    ['name' => 'amphp/amp', 'version' => 'dev-main'],
                ],
            ]),
        ]);
        $this->assertContains(self::getBundledLibraryStub('amphp', 'amp'), $this->analyzeInTempProject($dev_dir, $code)->internal_stubs);
    }

    /** @psalm-pure */
    private static function getBundledLibraryStub(string $vendor, string $package): string
    {
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'libraries'
            . DIRECTORY_SEPARATOR . $vendor . DIRECTORY_SEPARATOR . $package . '.phpstub';
    }

    /**
     * @param array<string, string> $files relative path => contents
     */
    private static function createTempComposerProject(array $files): string
    {
        $files['composer.json'] = '{}';
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-stub-version-' . uniqid('', true);
        mkdir($dir . DIRECTORY_SEPARATOR . 'src', 0777, true);
        foreach ($files as $rel_path => $contents) {
            $full_path = $dir . DIRECTORY_SEPARATOR . $rel_path;
            $parent = dirname($full_path);
            if (!is_dir($parent)) {
                mkdir($parent, 0777, true);
            }
            file_put_contents($full_path, $contents);
        }

        return $dir;
    }

    private function analyzeInTempProject(string $project_dir, string $code, ?string $library = null): Config
    {
        $config = TestConfig::loadFromXML(
            $project_dir,
            '<?xml version="1.0"?>
            <psalm errorLevel="1">
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
            </psalm>',
        );
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig($config, '8.1');

        if ($library !== null) {
            // outside the project directories, as a stub doesn't override the classes of those
            $this->addFile(
                $project_dir . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'library.php',
                $library,
            );
        }

        $file_path = $project_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        return $config;
    }

    /**
     * Writes a library stub, with contents no other test has, in a new library stub directory
     */
    private static function writeLibraryStub(string $code): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-library-stubs-' . uniqid('', true)
            . DIRECTORY_SEPARATOR . 'vendor';
        mkdir($dir, 0777, true);
        $stub_path = $dir . DIRECTORY_SEPARATOR . 'package.phpstub';
        file_put_contents($stub_path, '<?php ' . $code);

        return $stub_path;
    }

    private function analyzeWithLibraryStub(
        string $library_stubs_dir,
        string $code,
        ParserCacheProvider $parser_cache_provider,
    ): Config {
        $config = TestConfig::loadFromXML(
            dirname(__DIR__),
            '<?xml version="1.0"?>
            <psalm errorLevel="1">
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
            </psalm>',
        );
        $config->library_stubs_dir = $library_stubs_dir;
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig($config);
        $this->project_analyzer->getCodebase()->statements_provider->parser_cache_provider = $parser_cache_provider;

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src/somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        return $config;
    }

    /**
     * A stub that extends a class from an already scanned real file forces its rescan before the stubs are registered.
     */
    public function testRealFileRescannedForAStubKeepsRealClassFlags(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm errorLevel="1">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/stub_depending_on_real_file.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToShallowScan(dirname(__DIR__) . '/tests/fixtures/stub_dependency/Lib.php');
        $codebase->scanFiles();
        $codebase->config->visitStubFiles($codebase);

        foreach (['StubDependency\Lib', 'StubDependency\Lib2'] as $class_name) {
            $storage = $codebase->classlike_storage_provider->get($class_name);
            $this->assertTrue($storage->user_defined, $class_name);
            $this->assertFalse($storage->stubbed, $class_name);
        }

        $stub_defined = $codebase->classlike_storage_provider->get('StubDependency\StubbedElsewhere');
        $this->assertFalse($stub_defined->user_defined);
        $this->assertTrue($stub_defined->stubbed);
    }

    /**
     * A stub that extends a class from an already scanned real file forces its rescan before the stubs are registered.
     */
    public function testRealFileRescannedForAStubKeepsItsTrivialConstructor(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm errorLevel="1">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/stub_extending_trivial_constructor.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToShallowScan(
            dirname(__DIR__) . '/tests/fixtures/stub_dependency/TrivialConstructor.php',
        );
        $codebase->scanFiles();
        $codebase->config->visitStubFiles($codebase);

        $constructor = $codebase->methods->getStorage(
            new MethodIdentifier('StubDependency\TrivialConstructor', '__construct'),
        );
        $this->assertFalse($constructor->stubbed);
        $this->assertSame(Capabilities::WRITE_THIS_PROPS, $constructor->capabilities);
    }

    /**
     * Composer finds the file of the class only through what the class inherits from, which only the stub names
     */
    #[DataProvider('providerStubOfAClassNothingNamedBefore')]
    public function testStubOfAClassNothingNamedBefore(string $stub, string $inherited, bool $preload_classes): void
    {
        $config = TestConfig::loadFromXML(
            dirname(__DIR__),
            '<?xml version="1.0"?>
            <psalm errorLevel="1">
                <projectFiles>
                    <directory name="src" />
                </projectFiles>

                <stubs>
                    <file
                        name="tests/fixtures/stubs/' . $stub . '"
                        preloadClasses="' . ($preload_classes ? 'true' : 'false') . '"
                    />
                </stubs>
            </psalm>',
        );
        assert($config instanceof TestConfig);
        $config->composer_files = [$inherited => dirname(__DIR__) . '/tests/fixtures/stub_dependency/Cache.php'];
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig($config);
        $config->visitPreloadedStubFiles($this->project_analyzer->getCodebase());

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php $declared = \StubDependency\Cache::declared();');

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertContextVars(['$declared===' => 'non-empty-string'], $context);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     * @psalm-pure
     */
    public static function providerStubOfAClassNothingNamedBefore(): iterable
    {
        yield 'interface' => ['stub_next_to_interface.phpstub', 'StubDependency\Contract', false];
        yield 'preloaded parent' => ['stub_next_to_parent.phpstub', 'StubDependency\Store', true];
    }

    public function testClassNextToItsParentInAProjectFileWinsOverItsStub(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm errorLevel="1">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/stub_next_to_parent.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        // a file of the project this run doesn't analyze is scanned shallowly, like a library
        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Cache.php',
            '<?php
                namespace StubDependency;

                abstract class Store {}

                class Cache extends Store { public static function declared(): string { return "a"; } }',
        );

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, '<?php $declared = \StubDependency\Cache::declared();');

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertContextVars(['$declared===' => 'string'], $context);
    }

    /**
     * The config checks the stubs it names, but not those of a plugin
     */
    public function testStubOfAPluginThatDoesNotExistIsSkipped(): void
    {
        $config = new TestConfig();
        $config->addStubFile((string) getcwd() . DIRECTORY_SEPARATOR . 'missing.phpstub');
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig($config);

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, '<?php $length = strlen("a");');

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertArrayHasKey('$length', $context->vars_in_scope);

        $config->reportUserStubIssues($this->project_analyzer->getCodebase());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerStubbedBuiltinFunctionWithReturnTypeProvider(): iterable
    {
        yield 'sprintf' => ['sprintf("%s", $s)'];
        yield 'mb_strtolower' => ['mb_strtolower($s)'];
    }

    #[DataProvider('providerStubbedBuiltinFunctionWithReturnTypeProvider')]
    public function testStubThrowsOfFunctionWithReturnTypeProvider(string $call): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MissingThrowsDocblock');

        $this->analyzeWithThrowingBuiltinFunctionStubs(
            '<?php
                function f(string $s): string {
                    return ' . $call . ';
                }',
        );
    }

    public function testStubThrowsOfFunctionWithReturnTypeProviderIgnoredForFirstClassCallable(): void
    {
        $this->analyzeWithThrowingBuiltinFunctionStubs(
            '<?php
                function f(): Closure {
                    return mb_strtolower(...);
                }',
        );
    }

    public function testDateIntervalConstructorStillDeclaresItsThrows(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    checkForThrowsDocblock="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function i(): DateInterval {
                    return new DateInterval("P1D");
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MissingThrowsDocblock');

        $this->analyzeFile($file_path, new Context());
    }

    private function analyzeWithThrowingBuiltinFunctionStubs(string $code): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    checkForThrowsDocblock="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/throwing_builtin_functions.phpstub" />
                    </stubs>
                </psalm>',
            ),
            '8.1',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, ?string}>
     */
    public static function providerChildOfStubbedParentWithProperties(): iterable
    {
        yield 'redeclared public property, initialized by the parent constructor' => [
            '<?php
                final class Xyz extends \Foo\Bar {
                    /** @var string */
                    public $hello;

                    public function __construct() {
                        parent::__construct("b");
                    }
                }',
            null,
        ];

        yield 'private property shadowing one of the parent' => [
            '<?php
                final class Xyz extends \Foo\Bar {
                    /** @var string */
                    private $world;

                    public function __construct() {
                        parent::__construct("b");
                    }
                }',
            'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29 - Property Xyz::$world',
        ];

        yield 'parent constructor not called' => [
            '<?php
                final class Xyz extends \Foo\Bar {
                    public function __construct() {}
                }',
            'PropertyNotSetInConstructor - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:29 - Property Xyz::$hello',
        ];
    }

    #[DataProvider('providerChildOfStubbedParentWithProperties')]
    public function testChildOfStubbedParentWithProperties(string $code, ?string $error_message): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/ParentClassWithProperty.phpstub" />
                    </stubs>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile($file_path, $code);

        if ($error_message !== null) {
            $this->expectException(CodeException::class);
            $this->expectExceptionMessage($error_message);
        }

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * A stub describes code that runs on every analysed version, so its `object` or `iterable` is the type also
     * where that version doesn't have it yet
     */
    #[DataProvider('providerVersionsBeforeNativeObjectType')]
    public function testStubNativeTypesNewerThanTheAnalysedVersion(string $php_version): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/native_types_of_later_php_versions.phpstub" />
                    </stubs>
                </psalm>',
            ),
            $php_version,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                echo \\Lib\\makeLabel(new \\stdClass());
                echo \\Lib\\countAll([1, 2]);
                $registry = new \\Lib\\Registry();
                $registry->add(new \\stdClass());
                $registry->last = new \\stdClass();',
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerVersionsBeforeNativeObjectType(): iterable
    {
        yield 'PHP 7.0' => ['7.0'];
        yield 'PHP 7.1' => ['7.1'];
    }

    public function testStubNeverReturnTypeBeforePhp81(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/native_types_of_later_php_versions.phpstub" />
                    </stubs>
                </psalm>',
            ),
            '8.0',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function getId(?int $id): int {
                    if ($id === null) {
                        \\Lib\\fail("no id");
                    }

                    return $id;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubTraitConstantBeforePhp82(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/native_types_of_later_php_versions.phpstub" />
                    </stubs>
                </psalm>',
            ),
            '8.1',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function limit(): int {
                    return \\Lib\\Box::LIMIT;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testNativeObjectTypeOfAProjectFileBeforePhp72IsStillAClass(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^ReservedWord - .*somefile\\.php:2:38 - object is a reserved word$/');

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/native_types_of_later_php_versions.phpstub" />
                    </stubs>
                </psalm>',
            ),
            '7.1',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function takesObject(object $o): void {}
                takesObject(new \\stdClass());',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStubPromotedAndAsymmetricPropertiesBeforePhp80(): void
    {
        $this->analyzeCodeWithStub(
            'syntax_of_later_php_versions',
            '7.3',
            '<?php
                $point = new \\Lib\\Point(1, 2);
                echo $point->x;',
        );
    }

    public function testStubNamesOfAnOlderPhpVersionAreReadInTheAnalysedVersion(): void
    {
        $this->analyzeCodeWithStub(
            'names_reserved_in_later_php_versions',
            '7.4',
            '<?php
                $match = \\Lib\\Match::create();
                echo get_class($match);',
        );
    }

    private function analyzeCodeWithStub(string $stub_name, string $php_version, string $code): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>

                    <stubs>
                        <file name="tests/fixtures/stubs/' . $stub_name . '.phpstub" />
                    </stubs>
                </psalm>',
            ),
            $php_version,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());
    }
}
