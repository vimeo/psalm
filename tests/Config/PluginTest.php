<?php

declare(strict_types=1);

namespace Psalm\Tests\Config;

use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser\Node\Expr\FuncCall;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Exception\ConfigException;
use Psalm\Exception\UnsupportedIssueToFixException;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Issue\MissingPureAnnotation;
use Psalm\Issue\MissingReturnType;
use Psalm\Issue\PluginIssue;
use Psalm\IssueBuffer;
use Psalm\Plugin\DynamicFunctionStorage;
use Psalm\Plugin\EventHandler\AddCallTaintsInterface;
use Psalm\Plugin\EventHandler\AddTaintsInterface;
use Psalm\Plugin\EventHandler\AfterClassLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterClassLikeExistenceCheckInterface;
use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
use Psalm\Plugin\EventHandler\AfterEveryFunctionCallAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFunctionCallAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterFunctionLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterMethodCallAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterStatementAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeFileAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeStatementAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AddRemoveCallTaintsEvent;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeExistenceCheckEvent;
use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
use Psalm\Plugin\EventHandler\Event\AfterEveryFunctionCallAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterFunctionCallAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterFunctionLikeAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterMethodCallAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterStatementAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeFileAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeStatementAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\MethodExistenceProviderEvent;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\Event\MethodVisibilityProviderEvent;
use Psalm\Plugin\EventHandler\Event\PropertyExistenceProviderEvent;
use Psalm\Plugin\EventHandler\Event\PropertyTypeProviderEvent;
use Psalm\Plugin\EventHandler\Event\PropertyVisibilityProviderEvent;
use Psalm\Plugin\EventHandler\Event\StringInterpreterEvent;
use Psalm\Plugin\EventHandler\MethodExistenceProviderInterface;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\Plugin\EventHandler\MethodVisibilityProviderInterface;
use Psalm\Plugin\EventHandler\PropertyExistenceProviderInterface;
use Psalm\Plugin\EventHandler\PropertyTypeProviderInterface;
use Psalm\Plugin\EventHandler\PropertyVisibilityProviderInterface;
use Psalm\Plugin\EventHandler\RemoveCallTaintsInterface;
use Psalm\Plugin\EventHandler\RemoveTaintsInterface;
use Psalm\Plugin\EventHandler\StringInterpreterInterface;
use Psalm\PluginRegistrationSocket;
use Psalm\Report;
use Psalm\Report\ReportOptions;
use Psalm\StatementsSource;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Tests\Config\Plugin\AfterAnalysisPlugin;
use Psalm\Tests\Config\Plugin\FilePlugin;
use Psalm\Tests\Config\Plugin\FixableIssuePlugin;
use Psalm\Tests\Config\Plugin\FunctionPlugin;
use Psalm\Tests\Config\Plugin\LegacyCall;
use Psalm\Tests\Config\Plugin\MethodCapabilitiesPlugin;
use Psalm\Tests\Config\Plugin\MethodPlugin;
use Psalm\Tests\Config\Plugin\NotAFileScanner;
use Psalm\Tests\Config\Plugin\NullFunctionParamsPlugin;
use Psalm\Tests\Config\Plugin\PropertyPlugin;
use Psalm\Tests\Config\Plugin\SealedStaticMethodPlugin;
use Psalm\Tests\Config\Plugin\StoragePlugin;
use Psalm\Tests\Config\Plugin\TemplateParameterPlugin;
use Psalm\Tests\Config\Plugin\TypeVariablePlugin;
use Psalm\Tests\DeferredAnalyzerTestCase;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestConfig;
use Psalm\Type;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

use function array_fill_keys;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function basename;
use function class_exists;
use function dirname;
use function getcwd;
use function implode;
use function in_array;
use function microtime;
use function ob_end_clean;
use function ob_start;
use function restore_error_handler;
use function set_error_handler;
use function sort;
use function sprintf;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;

final class PluginTest extends DeferredAnalyzerTestCase
{
    use InitializesFilePluginsTrait;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // hack to isolate Psalm from PHPUnit cli arguments
        global $argv;
        $argv = [];

        new TestConfig();
    }

    private function getProjectAnalyzerWithConfig(Config $config): ProjectAnalyzer
    {
        $config->setIncludeCollector(new IncludeCollector());
        $p = new ProjectAnalyzer(
            $config,
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
            new ReportOptions(),
        );
        $p->initExtraFiles();
        $p->initProjectFiles();
        return $p;
    }

    public function testUnknownPluginClassSuggestsInstallingItsPackage(): void
    {
        $config = TestConfig::loadFromXML(
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
            '<?xml version="1.0"?>
            <psalm>
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
                <plugins>
                    <pluginClass class="Vendor\\NotInstalled\\Plugin" />
                </plugins>
            </psalm>',
        );

        try {
            $this->getProjectAnalyzerWithConfig($config);
            $this->fail('Expected a ConfigException');
        } catch (ConfigException $e) {
            $this->assertSame('Failed to load plugin Vendor\NotInstalled\Plugin', $e->getMessage());
            $this->assertSame(
                'Vendor\NotInstalled\Plugin is not a known class:'
                . ' is the Composer package that provides it installed?',
                $e->getPrevious()?->getMessage(),
            );
        }
    }

    public function testStringAnalyzerPlugin(): void
    {
        $this->expectExceptionMessage('InvalidClass');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/StringChecker.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $a = "Psalm\Internal\Analyzer\ProjectAnalyzer";',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStringAnalyzerPluginWithClassConstant(): void
    {
        $this->expectExceptionMessage('InvalidClass');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/StringChecker.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';


        $this->addFile(
            $file_path,
            sprintf(
                <<<'PHP'
                    <?php
                    class A {
                        const %s C = [
                            "foo" => "Psalm\Internal\Analyzer\ProjectAnalyzer",
                        ];
                    }
                    PHP,
                $this->project_analyzer->getCodebase()->analysis_php_version_id >= 8_03_00 ? 'array' : '',
            ),
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStringAnalyzerPluginWithClassConstantConcat(): void
    {
        $this->expectExceptionMessage('UndefinedMethod');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/StringChecker.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            sprintf(
                <<<'PHP'
                    <?php
                    namespace Psalm;
                    class A {
                        const %s C = [
                            "foo" => \Psalm\Internal\Analyzer\ProjectAnalyzer::class . "::foo",
                        ];
                    }
                    PHP,
                $this->project_analyzer->getCodebase()->analysis_php_version_id >= 8_03_00 ? 'array' : '',
            ),
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return list<string> the messages of the IncorrectFunctionCasing issues
     */
    private function analyzeWithFunctionCasingChecker(string $code): array
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/FunctionCasingChecker.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);
        $this->project_analyzer->getCodebase()->config->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context(), false);

        $messages = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'IncorrectFunctionCasing') {
                $messages[] = $issue->message . ' (line ' . $issue->line_from . ')';
            }
        }

        return $messages;
    }

    public function testFunctionCasingCheckerAcceptsTheAliasOfATraitMethod(): void
    {
        self::assertSame(
            [],
            $this->analyzeWithFunctionCasingChecker(
                '<?php
                trait T {
                    public function doThing(): void {}
                }

                class A {
                    use T { doThing as aliasedThing; }
                }

                function f(A $a): void {
                    $a->doThing();
                    $a->aliasedThing();
                }',
            ),
        );
    }

    public function testFunctionCasingCheckerExpectsTheCasingOfTheTraitAlias(): void
    {
        self::assertSame(
            [
                'Function is incorrectly cased, expecting doThing (line 11)',
                'Function is incorrectly cased, expecting aliasedThing (line 12)',
            ],
            $this->analyzeWithFunctionCasingChecker(
                '<?php
                trait T {
                    public function doThing(): void {}
                }

                class A {
                    use T { doThing as aliasedThing; }
                }

                function f(A $a): void {
                    $a->dothing();
                    $a->aliasedthing();
                }',
            ),
        );
    }

    public function testFunctionCasingCheckerExpectsTheCasingOfAMethodThatOverridesATraitAlias(): void
    {
        self::assertSame(
            ['Function is incorrectly cased, expecting bar (line 13)'],
            $this->analyzeWithFunctionCasingChecker(
                '<?php
                trait T {
                    public function foo(): void {}
                }

                class A {
                    use T { foo as bAr; }

                    public function bar(): void {}
                }

                function f(A $a): void {
                    $a->BAR();
                }',
            ),
        );
    }

    public function testFunctionCasingCheckerChecksTheCallsOfProjectFunctionsInAFunction(): void
    {
        self::assertSame(
            ['Function is incorrectly cased, expecting doThing (line 5)'],
            $this->analyzeWithFunctionCasingChecker(
                '<?php
                function doThing(): void {}

                function f(): void {
                    dothing();
                    doThing();
                }',
            ),
        );
    }

    public function testEchoAnalyzerPluginWithJustHtml(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/composer-based/echo-checker/EchoChecker.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<h3>This is a header</h3>',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testEchoAnalyzerPluginWithUnescapedConcatenatedString(): void
    {
        $this->expectExceptionMessage('TypeCoercion');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/composer-based/echo-checker/EchoChecker.php" />
                    </plugins>
                    <issueHandlers>
                        <UndefinedGlobalVariable errorLevel="suppress" />
                        <MixedArgument errorLevel="suppress" />
                        <MixedOperand errorLevel="suppress" />
                    </issueHandlers>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?= $unsafe . "safeString" ?>',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testEchoAnalyzerPluginWithUnescapedString(): void
    {
        $this->expectExceptionMessage('TypeCoercion');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/composer-based/echo-checker/EchoChecker.php" />
                    </plugins>
                    <issueHandlers>
                        <UndefinedGlobalVariable errorLevel="suppress" />
                        <MixedArgument errorLevel="suppress" />
                    </issueHandlers>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?= $unsafe ?>',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testFileAnalyzerPlugin(): void
    {
        require_once __DIR__ . '/Plugin/FilePlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    loadLibraryPlugins="false"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . FilePlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $codebase = $this->project_analyzer->getCodebase();
        $this->assertCount(0, $codebase->config->eventDispatcher->before_file_checks);
        $this->assertCount(0, $codebase->config->eventDispatcher->after_file_checks);
        $codebase->config->initializePlugins($this->project_analyzer);
        $this->assertCount(1, $codebase->config->eventDispatcher->before_file_checks);
        $this->assertCount(1, $codebase->config->eventDispatcher->after_file_checks);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            $a = 0;
            ',
        );

        $this->analyzeFile($file_path, new Context());
        $file_storage = $codebase->file_storage_provider->get($file_path);
        $this->assertEquals(
            [
                'before-analysis' => true,
                'after-analysis' => true,
            ],
            $file_storage->custom_metadata,
        );
    }

    public function testBeforeFileAnalysisHookMarksTheTopLevelCodeOfAFileCliOnly(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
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

        $hook = new class implements BeforeFileAnalysisInterface {
            #[Override]
            public static function beforeAnalyzeFile(BeforeFileAnalysisEvent $event): void
            {
                if (str_starts_with(basename($event->getStatementsSource()->getFilePath()), 'console')) {
                    $event->markFileAsCliOnly();
                }
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($hook::class);
        $codebase->config->throw_exception = false;
        $codebase->config->respect_include_once = true;

        $dir = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $files = [
            'console.php' => '<?php
                /** @psalm-cli-only */
                function import(): void {}

                require __DIR__ . "/helper.php";
                import();
                array_map(function (int $i): void {
                    import();
                }, [1]);
                array_map(fn(int $i) => import(), [1]);
                echo (string) $_GET["name"];

                function handle(): void {
                    import();
                    echo (string) $_GET["name"];
                }

                return new /** @psalm-cli-only */ class {};',
            'helper.php' => '<?php
                import();
                echo (string) $_GET["name"];',
            'web.php' => '<?php
                require __DIR__ . "/console.php";
                import();
                echo (string) $_GET["name"];

                /** @psalm-cli-only */
                function boot(): void {
                    require __DIR__ . "/boot.php";
                }

                /** @psalm-cli-only */
                function prepare(): void {
                    require_once __DIR__ . "/once.php";
                    require_once __DIR__ . "/once_with_include.php";
                }

                require_once __DIR__ . "/once.php";
                require_once __DIR__ . "/once_with_include.php";
                require __DIR__ . "/console_ns.php";
                require __DIR__ . "/command_child.php";',
            'boot.php' => '<?php
                import();',
            'once.php' => '<?php
                import();',
            'once_with_include.php' => '<?php
                require __DIR__ . "/leaf.php";
                import();',
            'leaf.php' => '<?php
                echo 1;',
            'console_ns.php' => '<?php
                namespace App;

                \import();
                echo (string) $_GET["name"];

                class Command
                {
                    public int $x;

                    public function __construct()
                    {
                        $this->x = 1;
                    }
                }',
            'command_child.php' => '<?php
                namespace App;

                final class ChildCommand extends Command
                {
                    public int $y;

                    public function __construct()
                    {
                        parent::__construct();
                        $this->y = 2;
                    }
                }',
        ];
        foreach ($files as $name => $code) {
            $this->addFile($dir . $name, $code);
            $codebase->addFilesToAnalyze([$dir . $name => $dir . $name]);
        }

        $this->analyzeFile($dir . 'web.php', new Context(), false, true);

        $issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                if ($issue->type === 'CliOnlyCall' || $issue->type === 'TaintedHtml') {
                    $issues[] = basename($issue->file_path) . ':' . $issue->line_from . ' ' . $issue->type;
                }
            }
        }
        sort($issues);

        self::assertSame(
            [
                'console.php:14 CliOnlyCall',
                'console.php:15 TaintedHtml',
                'once.php:2 CliOnlyCall',
                'once_with_include.php:3 CliOnlyCall',
                'web.php:3 CliOnlyCall',
                'web.php:4 TaintedHtml',
            ],
            $issues,
        );
    }

    public function testAfterCodebasePopulatedHookMarksClassesAndFunctionsCliOnlyLoaded(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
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

        $hook = new class implements AfterCodebasePopulatedInterface {
            #[Override]
            public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
            {
                $codebase = $event->getCodebase();
                foreach ($codebase->classlike_storage_provider->getAll() as $storage) {
                    if (basename($storage->location->file_path ?? '') === 'tests.php') {
                        $storage->cli_only_loaded = true;
                    }
                }
                foreach ($codebase->file_storage_provider->getAll() as $file_storage) {
                    if (basename($file_storage->file_path) === 'tests.php') {
                        foreach ($file_storage->functions as $function_storage) {
                            $function_storage->cli_only_loaded = true;
                        }
                    }
                }
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($hook::class);
        $codebase->config->throw_exception = false;

        $dir = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $files = [
            'app.php' => '<?php
                namespace App;

                interface Subscriber {
                    public static function events(): string;
                }

                trait UsedByTests {
                    public function cacheDir(): string { return \Tests\KernelTest::dir(); }
                }

                trait Output {
                    public function dump(): void { print_r($_GET); }
                }

                final class Page { use Output; }

                final class PageTest extends \Tests\TestCase { use Output; }

                final class Importer {
                    use \Tests\UsedByApp;

                    public function run(): string { return (new \Tests\Kernel())->dir() . \Tests\dir(); }
                }

                require __DIR__ . "/tests.php";',
            'tests.php' => '<?php
                namespace Tests;

                /** @psalm-cli-only */
                final class KernelTest implements \App\Subscriber {
                    public static function dir(): string { return "/tmp"; }
                    public static function events(): string { return ""; }
                }

                /** @psalm-cli-only */
                interface Contract extends \App\Subscriber {
                    public static function events(): string;
                }

                final class Kernel implements \App\Subscriber {
                    use \App\UsedByTests;

                    public static function events(): string { return KernelTest::dir(); }
                    public function dir(): string { return (fn(): string => KernelTest::dir())(); }
                    public function show(): void { echo (string) $_GET["name"]; }
                }

                abstract class TestCase {}

                trait UsedByApp {
                    public function logDir(): string { return KernelTest::dir(); }
                }

                function dir(): string { return KernelTest::dir(); }

                KernelTest::dir();
                require __DIR__ . "/helpers.php";',
            'helpers.php' => '<?php
                namespace Helpers;

                function dir(): string { return \Tests\KernelTest::dir(); }

                /** @psalm-cli-only */
                final class ChildTest extends \Tests\TestCase implements \App\Subscriber {
                    public static function events(): string { return \Tests\KernelTest::dir(); }
                }

                /** @psalm-cli-only */
                final class ContractImpl implements \Tests\Contract {
                    public static function events(): string { return (string) $_GET["name"]; }
                    public function show(): void { echo self::events(); }
                }

                final class NotATest implements \App\Subscriber {
                    public static function events(): string { return (string) $_GET["name"]; }
                    public function show(): void { echo self::events(); }
                }',
        ];
        foreach ($files as $name => $code) {
            $this->addFile($dir . $name, $code);
            $codebase->addFilesToAnalyze([$dir . $name => $dir . $name]);
        }

        $codebase->scanFiles();
        $codebase->config->eventDispatcher->dispatchAfterCodebasePopulated(new AfterCodebasePopulatedEvent($codebase));
        $this->analyzeFile($dir . 'app.php', new Context(), false, true);

        $issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                if ($issue->type === 'CliOnlyCall' || $issue->type === 'TaintedHtml') {
                    $issues[] = basename($issue->file_path) . ':' . $issue->line_from . ' ' . $issue->type;
                }
            }
        }
        sort($issues);

        self::assertSame(
            [
                // a class using the same trait as a test
                'app.php:13 TaintedHtml',
                'helpers.php:19 TaintedHtml',
                'helpers.php:4 CliOnlyCall',
                // a trait of the file in a class of another one
                'tests.php:26 CliOnlyCall',
                // the top-level code isn't marked
                'tests.php:31 CliOnlyCall',
            ],
            $issues,
        );
    }

    public function testFloatCheckerPlugin(): void
    {
        $this->expectExceptionMessage('NoFloatAssignment');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/PreventFloatAssignmentChecker.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php

            $a = 5.0;',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testFloatCheckerPluginIssueSuppressionByConfig(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/PreventFloatAssignmentChecker.php" />
                    </plugins>

                    <issueHandlers>
                        <PluginIssue name="NoFloatAssignment" errorLevel="suppress" />
                        <PluginIssue name="SomeOtherCustomIssue" errorLevel="suppress" />
                    </issueHandlers>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php

            $a = 5.0;',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testFloatCheckerPluginIssueSuppressionByDocblock(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/PreventFloatAssignmentChecker.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php

            /** @psalm-suppress NoFloatAssignment */
            $a = 5.0;',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testInheritedHookHandlersAreCalled(): void
    {
        require_once dirname(__DIR__) . '/fixtures/stubs/extending_plugin_entrypoint.phpstub';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="ExtendingPluginRegistration" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);
        $this->assertContains(
            'ExtendingPlugin',
            $this->project_analyzer->getCodebase()->config->eventDispatcher->after_function_checks,
        );
    }

    public function testAfterCodebasePopulatedHookIsLoaded(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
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

        $hook = new class implements AfterCodebasePopulatedInterface {
            /**
             * @psalm-mutation-free
             */
            #[Override]
            public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
            {
            }
        };

        $codebase = $this->project_analyzer->getCodebase();

        $config = $codebase->config;

        (new PluginRegistrationSocket($config, $codebase))->registerHooksFromClass($hook::class);

        $this->assertContains(
            $hook::class,
            $this->project_analyzer->getCodebase()->config->eventDispatcher->after_codebase_populated,
        );
    }

    public function testPropertyProviderHooks(): void
    {
        require_once __DIR__ . '/Plugin/PropertyPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . PropertyPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                class Foo {}

                $foo = new Foo();
                echo $foo->magic_property;',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testPropertyVisibilityProviderKnowsReadsFromWrites(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements PropertyVisibilityProviderInterface {
            /** @var list<string> */
            public static array $accesses = [];

            /**
             * @psalm-pure
             */
            #[Override]
            public static function getClassLikeNames(): array
            {
                return ['Foo'];
            }

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function isPropertyVisible(PropertyVisibilityProviderEvent $event): ?bool
            {
                self::$accesses[] = ($event->isReadMode() ? 'read ' : 'write ') . $event->getPropertyName();

                return null;
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class Foo {
                    public int $a = 0;
                    public static int $b = 0;
                }

                function f(Foo $foo): void {
                    echo $foo->a;
                    $foo->a = 1;
                    echo Foo::$b;
                    Foo::$b = 1;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        // an access may be checked several times
        self::assertSame(
            ['read a', 'write a', 'read b', 'write b'],
            array_values(array_unique($plugin::$accesses)),
        );
    }

    /**
     * @return array<string, array{string}>
     * @psalm-pure
     */
    public static function providerWritesOfAPluginProperty(): array
    {
        return [
            'unset' => ['unset($foo->magic);'],
            'unsetItem' => ['unset($foo->magic["a"]);'],
            'assignment' => ['$foo->magic = ["a" => 1];'],
        ];
    }

    #[DataProvider('providerWritesOfAPluginProperty')]
    public function testPropertyVisibilityProviderCanLeaveTheWritesOfItsPropertyToPsalm(string $write): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements
            PropertyExistenceProviderInterface,
            PropertyTypeProviderInterface,
            PropertyVisibilityProviderInterface {
            /**
             * @psalm-pure
             */
            #[Override]
            public static function getClassLikeNames(): array
            {
                return ['Foo'];
            }

            /**
             * @psalm-capabilities read-props
             */
            #[Override]
            public static function doesPropertyExist(PropertyExistenceProviderEvent $event): ?bool
            {
                return $event->getPropertyName() === 'magic' ? true : null;
            }

            /**
             * @psalm-pure
             */
            #[Override]
            public static function getPropertyType(PropertyTypeProviderEvent $event): ?Union
            {
                return Type::getArray();
            }

            /**
             * @psalm-capabilities read-props
             */
            #[Override]
            public static function isPropertyVisible(PropertyVisibilityProviderEvent $event): ?bool
            {
                return $event->isReadMode() ? true : null;
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class Foo {}

                function f(Foo $foo): void {
                    ' . $write . '
                }',
        );

        // no issue, and no crash
        $this->analyzeFile($file_path, new Context());
    }

    public function testPropertyProvidersOfAStaticProperty(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements
            PropertyExistenceProviderInterface,
            PropertyTypeProviderInterface,
            PropertyVisibilityProviderInterface {
            /**
             * @psalm-pure
             */
            #[Override]
            public static function getClassLikeNames(): array
            {
                return ['Foo', 'Bar'];
            }

            /**
             * @psalm-capabilities read-props
             */
            #[Override]
            public static function doesPropertyExist(PropertyExistenceProviderEvent $event): ?bool
            {
                return $event->getPropertyName() === 'magic' ? true : null;
            }

            /**
             * @psalm-capabilities read-props
             */
            #[Override]
            public static function getPropertyType(PropertyTypeProviderEvent $event): ?Union
            {
                return match ($event->getPropertyName()) {
                    'untyped' => null,
                    'widened' => new Union([new TInt(), new TString()]),
                    default => Type::getInt(),
                };
            }

            /**
             * @psalm-pure
             */
            #[Override]
            public static function isPropertyVisible(PropertyVisibilityProviderEvent $event): ?bool
            {
                return null;
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class Foo {
                    /** @var int */
                    public static $widened = 0;
                    public static int|string $declared = 0;
                    public static string $untyped = "";
                }

                $magic = Foo::$magic;
                $declared = Foo::$declared;
                $untyped = Foo::$untyped;

                final class Bar extends Foo {}

                Foo::$widened = 1;
                Bar::$widened = "x";
                $widened = Foo::$widened;',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        self::assertSame('int', $context->vars_in_scope['$magic']->getId());
        self::assertSame('int', $context->vars_in_scope['$declared']->getId());
        self::assertSame('string', $context->vars_in_scope['$untyped']->getId());
        self::assertSame("'x'", $context->vars_in_scope['$widened']->getId());
    }

    public function testMethodProvidersCanReadTheTypesOfTheCall(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements MethodExistenceProviderInterface, MethodVisibilityProviderInterface {
            /** @var array<string, true> */
            public static array $methods = [];

            /**
             * @psalm-pure
             */
            #[Override]
            public static function getClassLikeNames(): array
            {
                return ['Ns\Foo'];
            }

            #[Override]
            public static function doesMethodExist(MethodExistenceProviderEvent $event): ?bool
            {
                // throws for the source of another scope than the call
                if ($event->getSource()?->getNodeTypeProvider() !== null) {
                    self::$methods['exists ' . $event->getMethodNameLowercase()] = true;
                }

                return null;
            }

            #[Override]
            public static function isMethodVisible(MethodVisibilityProviderEvent $event): ?bool
            {
                $event->getSource()->getNodeTypeProvider();
                self::$methods['visible ' . $event->getMethodNameLowercase()] = true;

                return null;
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            namespace Ns;

            class Foo {
                public function __construct() {}
                public function __clone() {}
                public function method(): void {}
                public static function staticMethod(): void {}
            }

            $foo = new Foo();
            $foo->method();
            Foo::staticMethod();
            $bar = clone $foo;
            $bar->method();
            $bar->missing();',
        );

        $this->analyzeFile($file_path, new Context());

        foreach (['exists missing', 'visible __clone', 'visible __construct', 'visible method', 'visible staticmethod'] as $call) {
            self::assertArrayHasKey($call, $plugin::$methods);
        }
    }

    public function testMethodProviderHooksValidArg(): void
    {
        require_once __DIR__ . '/Plugin/MethodPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . MethodPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                interface I {}
                class Foo2 implements I {
                    /** @psalm-mutation-free */
                    public function id(): int { return 1; }
                }

                /**
                 * @method static int magicMethod(string $s)  this method return type gets overridden
                 */
                class Foo {
                    /** @psalm-mutation-free */
                    public function __call(string $method_name, array $args) {}
                    /** @psalm-mutation-free */
                    public static function __callStatic(string $method_name, array $args) {}
                }

                /** @psalm-mutation-free */
                function i(I $i): void {}

                $foo = new Foo();

                echo $foo->magicMethod("hello");
                echo strlen($foo->magicMethod("hello"));
                echo $foo::magicMethod("hello");
                echo strlen($foo::magicMethod("hello"));

                $foo2 = $foo->magicMethod2("test");
                $foo2->id();
                i($foo2);
                echo $foo2->id();',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testMethodParamsProviderReceivesTheLocationOfTheCall(): void
    {
        require_once __DIR__ . '/Plugin/MethodPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . MethodPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                class Foo {
                    /** @psalm-mutation-free */
                    public function __call(string $method_name, array $args) {}
                }

                $foo = new Foo();
                $foo->magicMethod3("hello");',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testMethodProviderAnalyzesNarrowingArgumentOnce(): void
    {
        require_once __DIR__ . '/Plugin/MethodPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    phpVersion="8.0"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . MethodPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                class Foo {
                    /** @psalm-mutation-free */
                    public function __call(string $method_name, array $args) {}
                }

                function f(Foo $foo, ?string $s): void {
                    echo $foo->magicMethod($s ?? throw new \LogicException());
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testMethodProviderSeesResolvedTypeVariables(): void
    {
        require_once __DIR__ . '/Plugin/TypeVariablePlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . TypeVariablePlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        // the class template of Collection is carried as a type variable while
        // run() is analyzed; the plugin must nonetheless see the receiver of
        // describe() as an object, and the receiver of names() as a generic
        // object over an object, or it types both calls as mixed
        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                /** @template T */
                class Collection {
                    /** @param list<T> $items */
                    public function __construct(array $items) {}

                    /** @param T $item */
                    public function add($item): void {}

                    /** @return list<T> */
                    public function all(): array { return []; }

                    /** @return list<string> */
                    public function names(): array { return []; }
                }

                class Item {
                    public function describe(): string { return ""; }
                }

                function run(): void {
                    $items = new Collection([new Item()]);

                    foreach ($items->all() as $item) {
                        $description = $item->describe();
                        echo strlen($description);
                    }

                    $names = $items->names();
                    echo implode(",", $names);
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testMethodProviderGivenAStarTypeParameterSeesItsBound(): void
    {
        $this->analyzeWithTemplateParameterPlugin('
            /** @param Box<*> $box */
            function run(Box $box): void {
                takesObject($box->get());

                foreach ($box->all() as $item) {
                    takesObject($item);
                }
            }');
    }

    public function testPluginReadingTheTypeParamsOfAStarReceiverSeesTheBounds(): void
    {
        $this->analyzeWithTemplateParameterPlugin('
            abstract class Model {
                public function save(): bool {
                    return true;
                }
            }

            /**
             * @template TRelated of Model
             * @template TParent of Model
             */
            final class Relation {
                public function related(): object {
                    throw new \Exception();
                }
            }

            /** @param Relation<*, *> $any */
            function run(Relation $any): void {
                $related = $any->related();
                /** @psalm-check-type-exact $related = Model */
                $related->save();
            }');
    }

    public function testPluginRebuildingAStarArgumentMeansThatType(): void
    {
        $this->analyzeWithTemplateParameterPlugin('
            abstract class Model {}

            final class Pivot extends Model {}

            /**
             * @template TRelated of Model
             * @template TParent of Model
             */
            final class Relation {
                public function withPivot(): static {
                    return $this;
                }

                /** @return TParent */
                public function parent(): Model {
                    throw new \Exception();
                }
            }

            /** @param Relation<Model, *> $relation */
            function run(Relation $relation): void {
                $refined = $relation->withPivot();
                /** @psalm-check-type-exact $refined = Relation<Model, Pivot> */
                $parent = $refined->parent();
                /** @psalm-check-type-exact $parent = Pivot */
            }');
    }

    public function testPluginRebuildingEqualArgumentsKeepsTheStar(): void
    {
        $this->analyzeWithTemplateParameterPlugin('
            abstract class Model {}

            /**
             * @template TRelated of Model
             * @template TParent of Model
             */
            final class Relation {
                public function rebuilt(): static {
                    return $this;
                }
            }

            /** @param Relation<Model, *> $relation */
            function run(Relation $relation): void {
                $rebuilt = $relation->rebuilt();
                /** @psalm-check-type-exact $rebuilt = Relation<Model, *> */
            }');
    }

    private function analyzeWithTemplateParameterPlugin(string $code): void
    {
        require_once __DIR__ . '/Plugin/TemplateParameterPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . TemplateParameterPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                /** @template T of object */
                final class Box {
                    /** @return T */
                    public function get(): object {
                        throw new \Exception();
                    }

                    /** @return list<T> */
                    public function all(): array {
                        throw new \Exception();
                    }
                }

                function takesObject(object $value): void {}
' . $code,
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testMethodProviderHooksStaticFirstClassCallable(): void
    {
        require_once __DIR__ . '/Plugin/MethodPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . MethodPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                abstract class Model {
                    /** @psalm-pure */
                    public static function __callStatic(string $method_name, array $args): mixed {
                        return null;
                    }
                }

                final class Foo extends Model {
                    /**
                     * @template T of int|string
                     * @param T $first
                     * @return T
                     */
                    public static function sourcedGenericMethod(int|string $first): int|string {
                        return $first;
                    }
                }

                final class Ghost {}

                $magic = Foo::magicMethod(...);
                /** @psalm-check-type-exact $magic = \Closure[pure](string=) */

                $sourced = Foo::sourcedMagicMethod(...);
                /** @psalm-check-type-exact $sourced = \Closure[pure](int=) */

                $generic = Foo::sourcedGenericMethod(...);
                $generic_result = $generic(5);
                /** @psalm-check-type-exact $generic_result = 5 */

                $paramless = Foo::paramlessMagicMethod(...);
                /** @psalm-check-type-exact $paramless = \Closure[pure] */

                $ghost = Ghost::anything(...);
                /** @psalm-check-type-exact $ghost = \Closure[impure] */

                $name = "magicMethod";
                $dynamic = Foo::$name(...);
                /** @psalm-check-type-exact $dynamic = \Closure[pure](string=) */',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStaticMethodExistenceProviderMethodOnSealedClassDoesNotCrash(): void
    {
        require_once __DIR__ . '/Plugin/SealedStaticMethodPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . SealedStaticMethodPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                final class SealedStatic
                {
                    public static function __callStatic(string $name, array $args): mixed
                    {
                        return null;
                    }
                }

                function f(): void
                {
                    SealedStatic::hello();
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testStaticMethodExistenceProviderMethodWithoutCallStaticDoesNotCrash(): void
    {
        require_once __DIR__ . '/Plugin/SealedStaticMethodPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . SealedStaticMethodPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                final class NoMagic {}

                function g(): void
                {
                    NoMagic::hello();
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testFunctionProviderHooks(): void
    {
        require_once __DIR__ . '/Plugin/FunctionPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . FunctionPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                magicFunction("hello");',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testPropertyProviderHooksInvalidAssignment(): void
    {
        $this->expectExceptionMessage('InvalidPropertyAssignmentValue');
        $this->expectException(CodeException::class);
        require_once __DIR__ . '/Plugin/PropertyPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . PropertyPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                class Foo {}

                $foo = new Foo();
                $foo->magic_property = 5;',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testMethodProviderHooksInvalidArg(): void
    {
        $this->expectExceptionMessage('InvalidScalarArgument');
        $this->expectException(CodeException::class);
        require_once __DIR__ . '/Plugin/MethodPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . MethodPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                class Foo {
                    public function __call(string $method_name, array $args) {}
                }

                $foo = new Foo();
                echo strlen($foo->magicMethod(5));',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testMethodCapabilitiesProviderGivesTheCallsLevel(): void
    {
        require_once __DIR__ . '/Plugin/MethodCapabilitiesPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . MethodCapabilitiesPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                class Model {
                    /** @var array<string, string> */
                    public array $properties = [];

                    /** @psalm-impure */
                    public function get(string $key): string {
                        return $this->properties[$key] ?? "";
                    }
                }

                final class User extends Model {}

                /** @psalm-capabilities read-props */
                function name(User $user): string {
                    return $user->get("name");
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testMethodCapabilitiesProviderKeepsTheMethodsLevelOtherwise(): void
    {
        $this->expectExceptionMessage('ImpureMethodCall');
        $this->expectException(CodeException::class);
        require_once __DIR__ . '/Plugin/MethodCapabilitiesPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . MethodCapabilitiesPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                class Model {
                    /** @var array<string, string> */
                    public array $properties = [];

                    /** @psalm-impure */
                    public function get(string $key): string {
                        return $this->properties[$key] ?? "";
                    }
                }

                final class User extends Model {}

                /** @psalm-capabilities read-props */
                function name(User $user): string {
                    return $user->get("email");
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testMethodCapabilitiesProviderIsNotAskedAboutAFirstClassCallable(): void
    {
        require_once __DIR__ . '/Plugin/MethodCapabilitiesPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . MethodCapabilitiesPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        // creating the closure is not a call of the method: the hook, whose getCallArgs() reads the arguments
        // of a call, isn't asked about it
        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                class Model {
                    /** @var array<string, string> */
                    public array $properties = [];

                    /** @psalm-impure */
                    public function get(string $key): string {
                        return $this->properties[$key] ?? "";
                    }
                }

                final class User extends Model {}

                /**
                 * @return \Closure(string): string
                 * @psalm-capabilities read-props
                 */
                function getter(User $user): \Closure {
                    return $user->get(...);
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testMethodCapabilitiesProviderGivesTheLevelOfAnImplicitToStringCall(): void
    {
        require_once __DIR__ . '/Plugin/MethodCapabilitiesPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . MethodCapabilitiesPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                class Model {
                    /** @psalm-impure */
                    public function __toString(): string {
                        echo "x";
                        return "x";
                    }
                }

                final class User extends Model {}

                /** @psalm-capabilities read-props */
                function name(User $user): string {
                    return (string) $user . $user . "$user";
                }

                /** @psalm-capabilities read-props */
                function isNamed(User $user, string $name): bool {
                    return $user == $name;
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testMethodCapabilitiesProviderKeepsAnImplicitToStringCallOutOfInference(): void
    {
        require_once __DIR__ . '/Plugin/MethodCapabilitiesPlugin.php';

        $config = TestConfig::loadFromXML(
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
            '<?xml version="1.0"?>
            <psalm
                errorLevel="1"
                suggestPurityAnnotations="true"
            >
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
                <plugins>
                    <pluginClass class="' . MethodCapabilitiesPlugin::class . '" />
                </plugins>
            </psalm>',
        );
        $config->throw_exception = false;

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig($config);

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        // the plugin says what the call does, so the callers aren't inferred from the body of __toString()
        $this->addFile(
            $file_path,
            '<?php
                namespace Ns;

                class Model {
                    public function __toString(): string {
                        echo "x";
                        return "x";
                    }
                }

                final class User extends Model {}

                function viaCast(User $user): string {
                    return (string) $user;
                }

                function viaCall(User $user): string {
                    return $user->__toString();
                }',
        );

        $this->analyzeFile($file_path, new Context());
        $this->project_analyzer->consolidateAnalyzedData();

        $suggestions = array_map(
            static fn(IssueData $issue): string => $issue->message,
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'MissingPureAnnotation',
            )),
        );
        sort($suggestions);

        $this->assertSame(
            [
                'Ns\viaCall could be marked @psalm-pure to document what it may do and let Psalm enforce it, run with --alter --issues=MissingPureAnnotation to fix this',
                'Ns\viaCast could be marked @psalm-pure to document what it may do and let Psalm enforce it, run with --alter --issues=MissingPureAnnotation to fix this',
            ],
            $suggestions,
        );
    }

    public function testFunctionProviderHooksInvalidArg(): void
    {
        $this->expectExceptionMessage('InvalidScalarArgument');
        $this->expectException(CodeException::class);
        require_once __DIR__ . '/Plugin/FunctionPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . FunctionPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                magicFunction(5);',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testFunctionParamsProviderResolvesThisCallableArg(): void
    {
        $this->expectExceptionMessageMatches('/^InvalidScalarArgument - .*somefile\.php:8:59 - Argument 2 of forwardToCallable expects int,/');
        $this->expectException(CodeException::class);

        $this->analyzeWithFunctionPlugin(
            '<?php
                function forwardToCallable(callable $callable, mixed ...$args): void {}

                final class Bar {
                    public function run(int $a): void {}

                    public function init(): void {
                        forwardToCallable([$this, "run"], "hello");
                    }
                }',
        );
    }

    public function testFunctionParamsProviderResolvesThisCallableArgToInheritedMethod(): void
    {
        $this->expectExceptionMessageMatches('/^InvalidScalarArgument - .*somefile\.php:10:59 - Argument 2 of forwardToCallable expects int,/');
        $this->expectException(CodeException::class);

        $this->analyzeWithFunctionPlugin(
            '<?php
                function forwardToCallable(callable $callable, mixed ...$args): void {}

                abstract class Base {
                    public function run(int $a): void {}
                }

                final class Child extends Base {
                    public function init(): void {
                        forwardToCallable([$this, "run"], "hello");
                    }
                }',
        );
    }

    public function testFunctionParamsProviderResolvesThisCallableArgInTrait(): void
    {
        $this->expectExceptionMessageMatches('/^InvalidScalarArgument - .*somefile\.php:8:59 - Argument 2 of forwardToCallable expects int,/');
        $this->expectException(CodeException::class);

        $this->analyzeWithFunctionPlugin(
            '<?php
                function forwardToCallable(callable $callable, mixed ...$args): void {}

                trait T {
                    public function run(int $a): void {}

                    public function init(): void {
                        forwardToCallable([$this, "run"], "hello");
                    }
                }

                final class Bar {
                    use T;
                }',
        );
    }

    public function testFunctionParamsProviderResolvesThisCallableArgInTraitToUsingClassMethod(): void
    {
        $this->expectExceptionMessageMatches('/^InvalidScalarArgument - .*somefile\.php:6:59 - Argument 2 of forwardToCallable expects int,/');
        $this->expectException(CodeException::class);

        $this->analyzeWithFunctionPlugin(
            '<?php
                function forwardToCallable(callable $callable, mixed ...$args): void {}

                trait T {
                    public function init(): void {
                        forwardToCallable([$this, "run"], "hello");
                    }
                }

                final class Bar {
                    use T;

                    public function run(int $a): void {}
                }',
        );
    }

    public function testFunctionParamsProviderResolvesThisCallableArgInClosure(): void
    {
        $this->expectExceptionMessageMatches('/^InvalidScalarArgument - .*somefile\.php:9:63 - Argument 2 of forwardToCallable expects int,/');
        $this->expectException(CodeException::class);

        $this->analyzeWithFunctionPlugin(
            '<?php
                function forwardToCallable(callable $callable, mixed ...$args): void {}

                final class Bar {
                    public function run(int $a): void {}

                    public function init(): void {
                        $f = function (): void {
                            forwardToCallable([$this, "run"], "hello");
                        };
                        $f();
                    }
                }',
        );
    }

    public function testFunctionParamsProviderResolvesLocalVariableCallableArg(): void
    {
        $this->expectExceptionMessageMatches('/^InvalidScalarArgument - .*somefile\.php:9:48 - Argument 2 of forwardToCallable expects int,/');
        $this->expectException(CodeException::class);

        $this->analyzeWithFunctionPlugin(
            '<?php
                function forwardToCallable(callable $callable, mixed ...$args): void {}

                final class Bar {
                    public function run(int $a): void {}
                }

                $b = new Bar();
                forwardToCallable([$b, "run"], "hello");',
        );
    }

    public function testFunctionParamsProviderAcceptsValidArgForThisCallableArg(): void
    {
        $this->analyzeWithFunctionPlugin(
            '<?php
                function forwardToCallable(callable $callable, mixed ...$args): void {}

                final class Bar {
                    public function run(int $a): void {}

                    public function init(): void {
                        forwardToCallable([$this, "run"], 5);
                    }
                }',
        );
    }

    private function analyzeWithFunctionPlugin(string $code): void
    {
        require_once __DIR__ . '/Plugin/FunctionPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . FunctionPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());
    }

    public function testFunctionParamsProviderReturningNullKeepsCallMapParams(): void
    {
        $this->expectExceptionMessageMatches('/^InvalidArgument - .*somefile\.php:2:24 - Argument 1 of strlen expects string,/');
        $this->expectException(CodeException::class);

        $this->analyzeWithNullFunctionParamsPlugin(
            '<?php
                strlen([]);',
        );
    }

    public function testFunctionParamsProviderReturningNullKeepsDeclaredParams(): void
    {
        $this->expectExceptionMessageMatches('/^InvalidScalarArgument - .*somefile\.php:3:36 - Argument 1 of nullParamsFunction expects int,/');
        $this->expectException(CodeException::class);

        $this->analyzeWithNullFunctionParamsPlugin(
            '<?php
                function nullParamsFunction(int $i): void {}
                nullParamsFunction("x");',
        );
    }

    public function testFunctionParamsProviderReturningNullKeepsCallMapOverloadOfTheArguments(): void
    {
        $this->analyzeWithNullFunctionParamsPlugin(
            '<?php
                echo strtr("abc", ["a" => "x"]);
                echo strtr("abc", "a", "x");',
        );
    }

    private function analyzeWithNullFunctionParamsPlugin(string $code): void
    {
        require_once __DIR__ . '/Plugin/NullFunctionParamsPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . NullFunctionParamsPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());
    }

    public function testAfterAnalysisHooks(): void
    {
        require_once __DIR__ . '/Plugin/AfterAnalysisPlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="tests/fixtures/DummyProject" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . AfterAnalysisPlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $this->assertInstanceOf(ReportOptions::class, $this->project_analyzer->stdout_report_options);

        $this->project_analyzer->stdout_report_options->format = Report::TYPE_JSON;

        $this->project_analyzer->check('tests/fixtures/DummyProject', true);
        ob_start();
        IssueBuffer::finish($this->project_analyzer, true, microtime(true));
        ob_end_clean();
    }

    public function testPluginFilenameCanBeAbsolute(): void
    {
        $xml = sprintf(
            '<?xml version="1.0"?>
            <psalm
            errorLevel="1"
        >
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
                <plugins>
                    <plugin filename="%s/examples/plugins/StringChecker.php" />
                </plugins>
            </psalm>',
            __DIR__ . '/../..',
        );
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR, $xml),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);
    }

    public function testPluginInvalidAbsoluteFilenameThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does-not-exist/plugins/StringChecker.php');

        $xml = sprintf(
            '<?xml version="1.0"?>
            <psalm
            errorLevel="1"
        >
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
                <plugins>
                    <plugin filename="%s/does-not-exist/plugins/StringChecker.php" />
                </plugins>
            </psalm>',
            __DIR__ . '/..',
        );
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR, $xml),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);
    }

    public function testAfterCallPluginsSeeResolvedTypeVariables(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements AfterFunctionCallAnalysisInterface, AfterMethodCallAnalysisInterface {
            /** @var array<string, string> */
            public static array $return_types = [];

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function afterFunctionCallAnalysis(AfterFunctionCallAnalysisEvent $event): void
            {
                self::$return_types[$event->getFunctionId()] = $event->getReturnTypeCandidate()->getId();
            }

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function afterMethodCallAnalysis(AfterMethodCallAnalysisEvent $event): void
            {
                self::$return_types[$event->getMethodId()] = $event->getReturnTypeCandidate()?->getId() ?? '';
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            /** @template T */
            final class Box {
                /** @param T $v */
                public function __construct(public mixed $v) {}

                /** @return list<T> */
                public function all(): array { return [$this->v]; }

                /**
                 * @template R
                 * @param list<R> $l
                 * @return R
                 */
                public static function head(array $l): mixed { return $l[0]; }
            }

            /**
             * @template R
             * @param list<R> $l
             * @return R
             */
            function head(array $l): mixed { return $l[0]; }

            $b = new Box(1);
            head($b->all());
            Box::head($b->all());
            $b->all();
            ',
        );

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            [
                'Box::all' => 'list<`_0:1>',
                'head' => '1',
                'Box::head' => '1',
            ],
            $plugin::$return_types,
        );
    }

    public function testAfterFunctionCallPluginsSeeTheTypesOfTheArguments(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements AfterFunctionCallAnalysisInterface, AfterEveryFunctionCallAnalysisInterface {
            /** @var list<string> */
            public static array $types = [];

            #[Override]
            public static function afterFunctionCallAnalysis(AfterFunctionCallAnalysisEvent $event): void
            {
                self::addType('function', $event->getExpr(), $event->getStatementsSource());
            }

            #[Override]
            public static function afterEveryFunctionCallAnalysis(AfterEveryFunctionCallAnalysisEvent $event): void
            {
                self::addType('every', $event->getExpr(), $event->getStatementsSource());
            }

            private static function addType(string $hook, FuncCall $call, StatementsSource $source): void
            {
                $type = $source->getNodeTypeProvider()->getType($call->getArgs()[0]->value);
                self::$types[] = $hook . ' ' . ($type?->getId() ?? 'no type');
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            namespace Ns;

            function takesInt(int $i): void {}

            takesInt(1);

            function f(): void {
                takesInt(2);
            }

            final class A {
                public function m(): void {
                    takesInt(3);
                }
            }',
        );

        $this->analyzeFile($file_path, new Context());

        $types = $plugin::$types;
        sort($types);

        self::assertSame(
            ['every 1', 'every 2', 'every 3', 'function 1', 'function 2', 'function 3'],
            $types,
        );
    }

    public function testAfterMethodCallPluginsSeeTheWrittenCall(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements AfterMethodCallAnalysisInterface {
            /** @var list<string> */
            public static array $calls = [];

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function afterMethodCallAnalysis(AfterMethodCallAnalysisEvent $event): void
            {
                $expr = $event->getExpr();

                self::$calls[] = $event->getMethodId() . ' ' . $expr::class;
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            final class Mixin {
                public static function check(): void {}
                public function instance(): void {}
            }

            /** @mixin Mixin */
            class Assert {
                /** @param list<mixed> $args */
                public static function __callStatic(string $name, array $args): void {}

                public function selfCall(): void {}

                public function run(): void {
                    self::selfCall();
                    static::selfCall();
                    $this->selfCall();
                }
            }

            class Child extends Assert {
                public function runParent(): void {
                    parent::selfCall();
                }
            }

            Assert::check();
            Assert::instance();
            (new Assert())->selfCall();

            /** @mixin Mixin */
            class MagicParent {
                /** @param list<mixed> $args */
                public function __call(string $name, array $args): void {}
            }

            final class MagicChild extends MagicParent {
                public function run(): void {
                    parent::instance();
                }
            }
            ',
        );

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            [
                'Mixin::check PhpParser\Node\Expr\StaticCall', // Assert::check()
                'Mixin::instance PhpParser\Node\Expr\StaticCall', // Assert::instance()
                'Assert::selfcall PhpParser\Node\Expr\MethodCall', // (new Assert())->selfCall()
                'Assert::selfcall PhpParser\Node\Expr\StaticCall', // self::selfCall()
                'Assert::selfcall PhpParser\Node\Expr\StaticCall', // static::selfCall()
                'Assert::selfcall PhpParser\Node\Expr\MethodCall', // $this->selfCall()
                'Assert::selfcall PhpParser\Node\Expr\StaticCall', // parent::selfCall()
                'Mixin::instance PhpParser\Node\Expr\StaticCall', // parent::instance()
            ],
            $plugin::$calls,
        );
    }

    public function testReturnTypeProviderOfTheMixinHostGetsTheTemplateParamsOfTheHost(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements MethodReturnTypeProviderInterface {
            /**
             * @return array<string>
             * @psalm-pure
             */
            #[Override]
            public static function getClassLikeNames(): array
            {
                return ['Relation'];
            }

            /** @psalm-capabilities read-props */
            #[Override]
            public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
            {
                $type_params = $event->getTemplateTypeParameters();

                return $event->getMethodNameLowercase() === 'where' && $type_params
                    ? new Union([new TGenericObject('Relation', $type_params)])
                    : null;
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            /** @template TModel */
            final class Builder {
                public function where(): static {
                    return $this;
                }
            }

            /**
             * @template TRelated
             * @template TDeclaring
             * @mixin Builder<TRelated>
             */
            final class Relation {
                /** @param list<mixed> $args */
                public function __call(string $name, array $args): mixed {
                    return $this;
                }
            }

            /** @var Relation<int, string> $relation */
            $relation = new Relation();
            $result = $relation->where();
            ',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('Relation<int, string>', $context->vars_in_scope['$result']->getId());
    }

    public function testReturnTypeProviderOfTheMixinHostTypesTheCallsOfMixinMethods(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements MethodReturnTypeProviderInterface {
            /**
             * @return array<string>
             * @psalm-pure
             */
            #[Override]
            public static function getClassLikeNames(): array
            {
                return ['Host'];
            }

            #[Override]
            public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
            {
                return $event->getMethodNameLowercase() === 'read' ? Type::getString() : null;
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            final class Mixin {
                public function read(): string|int {
                    return 1;
                }

                public function other(): string|int {
                    return 1;
                }
            }

            /** @mixin Mixin */
            final class Host {
                /** @param list<mixed> $args */
                public function __call(string $name, array $args): mixed {
                    return (new Mixin())->$name(...$args);
                }
            }

            $read = (new Host())->read();
            $other = (new Host())->other();
            ',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        // the provider of Host types read(), other() keeps the type Mixin declares
        $this->assertSame('string', $context->vars_in_scope['$read']->getId());
        $this->assertSame('int|string', $context->vars_in_scope['$other']->getId());
    }

    public function testReturnTypeProviderOfTheMixinTypesTheCallsOfMethodsItInherits(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $calls = [];
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->methods->return_type_provider->registerClosure(
            'Builder',
            static function (MethodReturnTypeProviderEvent $event) use (&$calls): Union {
                $calls[] = $event->getMethodNameLowercase() . ' ' . implode(', ', array_map(
                    static fn(Union $type): string => $type->getId(),
                    $event->getTemplateTypeParameters() ?? [],
                ));

                return Type::getString();
            },
        );
        $codebase->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'write'
                ? Type::getFloat()
                : null,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            /** @template T */
            class BaseBuilder {
                public function read(): int {
                    return 1;
                }

                public function write(): int {
                    return 1;
                }
            }

            /**
             * @template X
             * @template Y
             * @extends BaseBuilder<Y>
             */
            class Builder extends BaseBuilder {
                public function own(): int {
                    return 1;
                }
            }

            /** @mixin Builder<int, string> */
            final class Host {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return "";
                }
            }

            /**
             * @template T
             * @mixin Builder<T, bool>
             */
            final class TemplatedHost {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return "";
                }
            }

            /** @mixin Builder<float, int> */
            interface HostInterface {}

            function readThroughInterface(HostInterface $host): void {
                $read = $host->read();
                /** @psalm-check-type-exact $read = string */
            }

            $read = (new Host())->read();
            $write = (new Host())->write();
            $own = (new Host())->own();

            /** @var TemplatedHost<int> $templated_host */
            $templated_host = new TemplatedHost();
            $templated_read = $templated_host->read();

            /** @var Builder<int, string> $builder */
            $builder = new Builder();
            $builder_read = $builder->read();
            ',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('string', $context->vars_in_scope['$read']->getId());
        $this->assertSame('float', $context->vars_in_scope['$write']->getId());
        $this->assertSame('string', $context->vars_in_scope['$own']->getId());
        $this->assertSame('string', $context->vars_in_scope['$templated_read']->getId());
        $this->assertSame('string', $context->vars_in_scope['$builder_read']->getId());

        // each call asks the provider of Builder once, with the params of Builder; not for write(), which the
        // provider of Host types
        sort($calls);
        $this->assertSame(
            ['own int, string', 'read float, int', 'read int, bool', 'read int, string', 'read int, string'],
            $calls,
        );
    }

    public function testReturnTypeProviderOfTheMixinHostGetsTheTemplateParamsOfAClassStringReceiver(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements MethodReturnTypeProviderInterface {
            /**
             * @return array<string>
             * @psalm-pure
             */
            #[Override]
            public static function getClassLikeNames(): array
            {
                return ['Relation'];
            }

            /** @psalm-capabilities read-props */
            #[Override]
            public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
            {
                $type_params = $event->getTemplateTypeParameters();

                return $event->getMethodNameLowercase() === 'where' && $type_params
                    ? new Union([new TGenericObject('Relation', $type_params)])
                    : null;
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            /** @template TModel */
            final class Builder {
                public function where(): static {
                    return $this;
                }
            }

            /**
             * @template TRelated
             * @template TDeclaring
             * @mixin Builder<TRelated>
             */
            final class Relation {
                /** @param list<mixed> $args */
                public static function __callStatic(string $name, array $args): mixed {
                    return null;
                }
            }

            /** @var class-string<Relation<int, string>> $class */
            $class = Relation::class;
            $result = $class::where();
            ',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('Relation<int, string>', $context->vars_in_scope['$result']->getId());
    }

    public function testReturnTypeProviderOfTheMixinHostTypesStaticCallsOfMixinMethods(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements MethodReturnTypeProviderInterface {
            /**
             * @return array<string>
             * @psalm-pure
             */
            #[Override]
            public static function getClassLikeNames(): array
            {
                return ['Host', 'TemplatedHost'];
            }

            #[Override]
            public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
            {
                return in_array($event->getMethodNameLowercase(), ['read', 'make'], true) ? Type::getString() : null;
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            final class Mixin {
                public function read(): string|int {
                    return 1;
                }

                public function other(): string|int {
                    return 1;
                }

                public static function make(): string|int {
                    return 1;
                }
            }

            /** @mixin Mixin */
            final class Host {
                /** @param list<mixed> $args */
                public static function __callStatic(string $name, array $args): mixed {
                    return null;
                }

                public static function viaStatic(): string {
                    return static::read();
                }

                public static function viaSelf(): string {
                    return self::read();
                }
            }

            /**
             * @template T of Mixin
             * @mixin T
             */
            final class TemplatedHost {
                /** @param list<mixed> $args */
                public static function __callStatic(string $name, array $args): mixed {
                    return null;
                }
            }

            $read = Host::read();
            $make = Host::make();
            $other = Host::other();
            $templated_read = TemplatedHost::read();
            ',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('string', $context->vars_in_scope['$read']->getId());
        $this->assertSame('string', $context->vars_in_scope['$make']->getId());
        // the provider of Host doesn't type other(), which keeps the type Mixin declares
        $this->assertSame('int|string', $context->vars_in_scope['$other']->getId());
        $this->assertSame('string', $context->vars_in_scope['$templated_read']->getId());
    }

    public function testStaticCallOfAMixinMethodTypedByTheProviderOfTheHostKeepsItsTaint(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'read'
                ? Type::getString()
                : null,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php // --taint-analysis
            final class Mixin {
                /** @psalm-taint-source input */
                public function read(): string {
                    return "";
                }
            }

            /** @mixin Mixin */
            final class Host {
                /** @param list<mixed> $args */
                public static function __callStatic(string $name, array $args): mixed {
                    return null;
                }
            }

            echo Host::read();
            ',
        );

        $this->project_analyzer->trackTaintedInputs();

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedHtml/');

        $this->analyzeFile($file_path, new Context());
    }

    public function testAMixinMethodTypedByTheProviderOfTheHostStillReturnsByReference(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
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

        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'read'
                ? Type::getString()
                : null,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            final class M {
                public string $value = "";

                public function &read(): string {
                    return $this->value;
                }
            }

            /** @mixin M */
            final class Host {
                /** @param list<mixed> $args */
                public function &__call(string $name, array $args): string {
                    $m = new M();
                    return $m->value;
                }
            }

            function setValue(string &$value): void {
                $value = "changed";
            }

            setValue((new Host())->read());
            ',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testAMethodTypedByTheProviderOfItsDeclaringClassStillReturnsByReference(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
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

        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Base',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'read'
                ? Type::getString()
                : null,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            class Base {
                public string $value = "";

                public function &read(): string {
                    return $this->value;
                }
            }

            final class Child extends Base {}

            function setValue(string &$value): void {
                $value = "changed";
            }

            setValue((new Child())->read());
            ',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testACheckOfAnArrayAccessOffsetKeepsTheTypeTheProviderOfOffsetGetGives(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="2"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Cfg',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'offsetget'
                ? Type::getInt()
                : null,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            /** @implements ArrayAccess<string, int|string> */
            final class Cfg implements ArrayAccess {
                public function offsetExists(mixed $offset): bool {
                    return true;
                }

                public function offsetGet(mixed $offset): int|string {
                    return 1;
                }

                public function offsetSet(mixed $offset, mixed $value): void {}

                public function offsetUnset(mixed $offset): void {}
            }

            function takesInt(int $_i): void {}

            function f(Cfg $cfg): void {
                takesInt($cfg["n"]);
                if ($cfg["n"] !== 0) {
                    takesInt($cfg["n"]);
                }
            }
            ',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testACheckOfAnArrayAccessOffsetKeepsTheTypeTheProviderOfTheDeclaringClassOfOffsetGetGives(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="2"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Base',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'offsetget'
                ? Type::getInt()
                : null,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            /** @implements ArrayAccess<string, int|string> */
            abstract class Base implements ArrayAccess {
                public function offsetExists(mixed $offset): bool {
                    return true;
                }

                public function offsetGet(mixed $offset): int|string {
                    return 1;
                }

                public function offsetSet(mixed $offset, mixed $value): void {}

                public function offsetUnset(mixed $offset): void {}
            }

            final class Cfg extends Base {}

            function takesInt(int $_i): void {}

            function f(Cfg $cfg): void {
                takesInt($cfg["n"]);
                if ($cfg["n"] !== 0) {
                    takesInt($cfg["n"]);
                }
            }
            ',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testAfterMethodCallPluginsRefineTheTypeTheProviderOfTheHostGivesAStaticCall(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements MethodReturnTypeProviderInterface, AfterMethodCallAnalysisInterface {
            /**
             * @return array<string>
             * @psalm-pure
             */
            #[Override]
            public static function getClassLikeNames(): array
            {
                return ['Host'];
            }

            #[Override]
            public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
            {
                return $event->getMethodNameLowercase() === 'read' ? Type::getString() : null;
            }

            #[Override]
            public static function afterMethodCallAnalysis(AfterMethodCallAnalysisEvent $event): void
            {
                if ($event->getMethodId() === 'Mixin::read' && $event->getReturnTypeCandidate()?->isString()) {
                    $event->setReturnTypeCandidate(Type::getNonEmptyString());
                }
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            final class Mixin {
                public function read(): int {
                    return 1;
                }
            }

            /** @mixin Mixin */
            final class Host {
                /** @param list<mixed> $args */
                public static function __callStatic(string $name, array $args): mixed {
                    return null;
                }
            }

            $result = Host::read();
            ',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('non-empty-string', $context->vars_in_scope['$result']->getId());
    }

    public function testReturnTypeProviderOfAnExceptionMixinTypesAStaticCallOfGetCode(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $return_type_provider = $this->project_analyzer->getCodebase()->methods->return_type_provider;
        $return_type_provider->registerClosure('ErrorView', static fn(): ?Union => null);
        $return_type_provider->registerClosure(
            'SqlError',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'getcode'
                ? Type::getString()
                : null,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            final class SqlError extends RuntimeException {}

            /** @mixin SqlError */
            final class ErrorView {
                /** @param list<mixed> $args */
                public static function __callStatic(string $name, array $args): mixed {
                    return (new SqlError())->getCode();
                }
            }

            $code = ErrorView::getCode();
            $direct = (new SqlError())->getCode();
            ',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('string', $context->vars_in_scope['$code']->getId());
        $this->assertSame('string', $context->vars_in_scope['$direct']->getId());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideCallsOnlyMagicCallHandles(): iterable
    {
        yield 'instance call' => [
            '<?php
            final class Host {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return "";
                }
            }

            $result = (new Host())->read(undefined_function());',
        ];
        yield 'static call' => [
            '<?php
            final class Host {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public static function __callStatic(string $name, array $args) {
                    return "";
                }
            }

            $result = Host::read(undefined_function());',
        ];
        yield 'static call on a class-string' => [
            '<?php
            final class Host {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public static function __callStatic(string $name, array $args) {
                    return "";
                }
            }

            /** @var class-string<Host> $class */
            $class = Host::class;
            $result = $class::read(undefined_function());',
        ];
    }

    #[DataProvider('provideCallsOnlyMagicCallHandles')]
    public function testReturnTypeProviderTypesAMethodOnlyMagicCallHandles(string $code): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $codebase->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'read'
                ? Type::getString()
                : null,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, $code);
        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('string', $context->vars_in_scope['$result']->getId());

        // the arguments are analysed without a signature
        $issue_types = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issue_types[] = $issue->type;
        }
        $this->assertSame(['UndefinedFunction'], $issue_types);
    }

    public function testParamsProviderChecksTheArgumentsOfAMethodOnlyMagicCallHandles(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $codebase->methods->return_type_provider->registerClosure(
            'Host',
            static fn(): Union => Type::getString(),
        );
        $codebase->methods->params_provider->registerClosure(
            'Host',
            static fn(): array => [
                new FunctionLikeParameter('id', false, Type::getInt(), Type::getInt()),
            ],
        );

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile(
            $file_path,
            '<?php
            final class Host {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return "";
                }

                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public static function __callStatic(string $name, array $args) {
                    return "";
                }
            }

            $result = (new Host())->read("a");
            $static_result = Host::read("a");',
        );
        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('string', $context->vars_in_scope['$result']->getId());
        $this->assertSame('string', $context->vars_in_scope['$static_result']->getId());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ' on line ' . $issue->line_from;
        }
        $this->assertSame(['InvalidScalarArgument on line 20', 'InvalidScalarArgument on line 21'], $issues);
    }

    public function testMethodAnnotationChecksTheArgumentsOfAMethodOnlyMagicCallHandles(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $codebase->methods->return_type_provider->registerClosure(
            'Host',
            static fn(): Union => Type::getString(),
        );
        // a params provider that gives no parameters leaves them to the `@method`
        $codebase->methods->params_provider->registerClosure(
            'Host',
            static fn(): ?array => null,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile(
            $file_path,
            '<?php
            /** @method mixed read(int $id) */
            final class Host {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return "";
                }
            }

            $result = (new Host())->read("a");',
        );
        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('string', $context->vars_in_scope['$result']->getId());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ' on line ' . $issue->line_from;
        }
        $this->assertSame(['InvalidArgument on line 13'], $issues);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function provideCallsOfAMethodAnnotationOfAnotherClass(): iterable
    {
        yield 'instance call on a child class' => [
            '$result = (new Child())->read();',
            ['Base::read called by Child::read'],
        ];
        yield 'instance call on a child class whose provider gives nothing' => [
            '$result = (new Silent())->read();',
            ['Silent::read', 'Base::read called by Silent::read'],
        ];
        yield 'instance call on $this of a grandchild class' => [
            'final class Grandchild extends Child {
                public function run(): string {
                    return $this->read();
                }
            }
            $result = (new Grandchild())->run();',
            ['Base::read called by Grandchild::read'],
        ];
        yield 'instance call of a method annotation of an interface' => [
            '$result = (new Readable())->fetch();',
            ['Fetcher::fetch called by Readable::fetch'],
        ];
        yield 'instance call of a method annotation of a parent interface' => [
            '$result = (new SubReadable())->fetch();',
            ['Fetcher::fetch called by SubReadable::fetch'],
        ];
        yield 'instance call of a method annotation redeclared by an intermediate class' => [
            '$result = (new Leaf())->read();',
            ['Mid::read called by Leaf::read'],
        ];
        yield 'instance call of a method annotation of a trait' => [
            '$result = (new UsesReader())->tread();',
            ['Reader::tread called by UsesReader::tread'],
        ];
        yield 'instance call of a method hidden by __call whose class provider gives nothing' => [
            '$result = (new SilentHidden())->read();',
            ['SilentHidden::read', 'Base::read called by SilentHidden::read'],
        ];
        yield 'parent:: call from an instance method' => [
            'final class ParentCaller extends Child {
                public function run(): string {
                    return parent::read();
                }
            }
            $result = (new ParentCaller())->run();',
            ['Base::read called by Child::read'],
        ];
        yield 'ancestor call from an instance method' => [
            'final class AncestorCaller extends Child {
                public function run(): string {
                    return Child::read();
                }
            }
            $result = (new AncestorCaller())->run();',
            ['Base::read called by Child::read'],
        ];
        yield 'instance call on the declaring class' => [
            '$result = (new Base())->read();',
            ['Base::read'],
        ];
        yield 'static call on a child class' => [
            '$result = Child::make();',
            ['Base::make called by Child::make'],
        ];
        yield 'static call on a child class whose provider gives nothing' => [
            '$result = Silent::make();',
            ['Silent::make', 'Base::make called by Silent::make'],
        ];
        yield 'static call on the declaring class' => [
            '$result = Base::make();',
            ['Base::make'],
        ];
        yield 'static call of a method annotation of an interface' => [
            '$result = Built::build();',
            ['Builder::build called by Built::build'],
        ];
    }

    /**
     * @param list<string> $expected_events
     */
    #[DataProvider('provideCallsOfAMethodAnnotationOfAnotherClass')]
    public function testReturnTypeProviderOfTheClassDeclaringAMethodAnnotationTypesTheCall(
        string $call,
        array $expected_events,
    ): void {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $events = [];
        $provider = static function (MethodReturnTypeProviderEvent $event) use (&$events): ?Union {
            $called_class = $event->getCalledFqClasslikeName();
            $events[] = $event->getFqClasslikeName() . '::' . $event->getMethodNameLowercase()
                . ($called_class === null ? '' : ' called by ' . $called_class . '::'
                    . (string) $event->getCalledMethodNameLowercase());

            return str_starts_with($event->getFqClasslikeName(), 'Silent') ? null : Type::getString();
        };

        $return_type_provider = $this->project_analyzer->getCodebase()->methods->return_type_provider;
        foreach (['Base', 'Silent', 'SilentHidden', 'Mid', 'Fetcher', 'SubFetcher', 'Reader', 'Builder'] as $class) {
            $return_type_provider->registerClosure($class, $provider);
        }

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile(
            $file_path,
            '<?php
            /**
             * @method mixed read()
             * @method static mixed make()
             */
            class Base {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return "";
                }

                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public static function __callStatic(string $name, array $args) {
                    return "";
                }
            }

            class Child extends Base {}

            final class Silent extends Base {}

            final class SilentHidden extends Base {
                private function read(): string {
                    return "";
                }
            }

            /** @method mixed read() */
            class Mid extends Base {}

            final class Leaf extends Mid {}

            /** @method mixed fetch() */
            interface Fetcher {}

            interface SubFetcher extends Fetcher {}

            final class Readable implements Fetcher {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return "";
                }
            }

            final class SubReadable implements SubFetcher {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return "";
                }
            }

            /** @method mixed tread() */
            trait Reader {}

            final class UsesReader {
                use Reader;

                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return "";
                }
            }

            /** @method static mixed build() */
            interface Builder {}

            final class Built implements Builder {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public static function __callStatic(string $name, array $args) {
                    return "";
                }
            }

            ' . $call,
        );
        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame($expected_events, $events);
        $this->assertSame('string', $context->vars_in_scope['$result']->getId());
    }

    public function testMethodAnnotationOfAProviderTypedMagicCallBindsTheTemplatesAndSelectsTheOverload(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        foreach (['Box', 'Wrapper', 'Host'] as $class) {
            $codebase->methods->return_type_provider->registerClosure(
                $class,
                static fn(): Union => Type::getString(),
            );
        }

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile(
            $file_path,
            '<?php
            /**
             * @template T
             * @method mixed read(T $value)
             */
            final class Box {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return null;
                }
            }

            /** @mixin Box<int> */
            final class Wrapper {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return null;
                }
            }

            /**
             * @method mixed pick(int $value)
             * @method mixed pick(string $value)
             * @method static mixed find(int $value)
             * @method static mixed find(string $value)
             */
            final class Host {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return null;
                }

                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public static function __callStatic(string $name, array $args) {
                    return null;
                }
            }

            /** @param Box<int> $box */
            function readBox(Box $box): string {
                $box->read("a");
                return $box->read(1);
            }

            function readWrapped(Wrapper $wrapper): void {
                $wrapper->read(1);
                $wrapper->read("a");
            }

            function pick(Host $host): void {
                $host->pick(1);
                $host->pick("a");
                $host->pick([]);
                Host::find(1);
                Host::find("a");
                Host::find([]);
            }',
        );
        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ' on line ' . $issue->line_from;
        }
        $this->assertSame(
            [
                'InvalidArgument on line 53',
                'InvalidArgument on line 59',
                'InvalidArgument on line 65',
                'InvalidArgument on line 68',
            ],
            $issues,
        );
    }

    public function testParamsProviderOfAProviderTypedMagicCallWinsOverItsMethodAnnotation(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $codebase->methods->return_type_provider->registerClosure(
            'Host',
            static fn(): Union => Type::getString(),
        );
        $codebase->methods->params_provider->registerClosure(
            'Host',
            static fn(): array => [
                new FunctionLikeParameter('id', false, Type::getInt(), Type::getInt()),
            ],
        );

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile(
            $file_path,
            '<?php
            /** @method mixed read(string $id) */
            final class Host {
                /**
                 * @param list<mixed> $args
                 * @return mixed
                 */
                public function __call(string $name, array $args) {
                    return "";
                }
            }

            (new Host())->read(1);
            (new Host())->read("a");',
        );
        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ' on line ' . $issue->line_from;
        }
        $this->assertSame(['InvalidScalarArgument on line 14'], $issues);
    }

    public function testPropertiesAProviderTypedMagicCallWritesKeepTheTemplateParamsOfTheObject(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );
        $codebase = $this->project_analyzer->getCodebase();
        foreach (['Bag', 'StringBag'] as $class) {
            $codebase->methods->return_type_provider->registerClosure(
                $class,
                static fn(): Union => Type::getInt(),
            );
        }

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile(
            $file_path,
            '<?php
            /**
             * @template T
             * @method int read()
             */
            class Bag {
                /** @var T|null */
                public mixed $value = null;

                /** @param list<mixed> $args */
                public function __call(string $name, array $args): mixed {
                    $this->value = null;
                    return 0;
                }
            }

            /** @extends Bag<string> */
            final class StringBag extends Bag {}

            /** @var Bag<int> $bag */
            $bag = new Bag();
            $bag->read();
            $after_method = $bag->value;
            $bag->other();
            $after_call = $bag->value;

            $string_bag = new StringBag();
            $string_bag->read();
            $after_subclass = $string_bag->value;',
        );
        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('int|null', $context->vars_in_scope['$after_method']->getId());
        $this->assertSame('int|null', $context->vars_in_scope['$after_call']->getId());
        $this->assertSame('null|string', $context->vars_in_scope['$after_subclass']->getId());
    }

    /**
     * @param list<string> $expected_events
     */
    #[DataProvider('provideMagicCallsOfGenericReceivers')]
    public function testReturnTypeProviderOfAMagicCallGetsTheTemplateParamsOfTheReceiver(
        string $code,
        array $expected_events,
        string $expected_type,
    ): void {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements MethodReturnTypeProviderInterface {
            /** @var list<string> */
            public static array $events = [];

            /**
             * @return array<string>
             * @psalm-pure
             */
            #[Override]
            public static function getClassLikeNames(): array
            {
                return ['Host', 'Builder'];
            }

            /**
             * Host types second() as its second template param, Builder types wrapped() as a list of its first
             *
             * @psalm-capabilities read-globals|write-globals|read-props
             */
            #[Override]
            public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
            {
                $class = $event->getFqClasslikeName();
                $method = $event->getMethodNameLowercase();
                $type_params = $event->getTemplateTypeParameters();

                self::$events[] = $class . '::' . $method . ' ' . ($type_params === null
                    ? 'null'
                    : '[' . implode(', ', array_map(static fn(Union $type): string => $type->getId(), $type_params))
                        . ']');

                if ($class === 'Host' && $method === 'second') {
                    return $type_params[1] ?? null;
                }

                return $class === 'Builder' && $method === 'wrapped' && $type_params
                    ? Type::getList($type_params[0])
                    : null;
            }
        };

        $plugin::$events = [];

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile($file_path, $code);

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame($expected_events, $plugin::$events);
        $this->assertSame($expected_type, $context->vars_in_scope['$result']->getId());
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     * @psalm-pure
     */
    public static function provideMagicCallsOfGenericReceivers(): iterable
    {
        $builder = '
            /**
             * @template M
             * @method M second()
             * @method M wrapped()
             */
            class Builder {
                /** @param list<mixed> $args */
                public function __call(string $name, array $args): mixed {
                    return null;
                }
            }';

        $class_host = '
            /**
             * @template X
             * @template Y
             * @mixin Builder<X>
             */
            class Host {
                /** @param list<mixed> $args */
                public function __call(string $name, array $args): mixed {
                    return null;
                }
            }

            /** @var Host<int, string> $host */
            $host = new Host();';

        $interface_host = '
            /**
             * @template X
             * @template Y
             * @mixin Builder<X>
             */
            interface Host {}

            /** @var Host<int, string> $host */';

        yield 'pseudo-method of the mixin of a class' => [
            '<?php' . $builder . $class_host . '
            $result = $host->second();',
            ['Host::second [int, string]'],
            'string',
        ];

        // an interface has no __call(): the call goes to the __call() of the mixin, typed by the provider of the
        // interface first, as a method the mixin declares
        yield 'pseudo-method of the mixin of an interface' => [
            '<?php' . $builder . $interface_host . '
            $result = $host->wrapped();',
            ['Host::wrapped [int, string]', 'Builder::wrapped [int]'],
            'list<int>',
        ];

        yield 'pseudo-method of the mixin of an interface its provider types' => [
            '<?php' . $builder . $interface_host . '
            $result = $host->second();',
            ['Host::second [int, string]'],
            'string',
        ];

        yield 'pseudo-method of the mixin of a class that has no template params' => [
            '<?php' . $builder . '
            /** @mixin Builder<int> */
            class Host {
                /** @param list<mixed> $args */
                public function __call(string $name, array $args): mixed {
                    return null;
                }
            }

            $result = (new Host())->wrapped();',
            ['Host::wrapped null'],
            'int',
        ];

        yield 'pseudo-method of the class' => [
            '<?php
            /**
             * @template X
             * @template Y
             * @method int second()
             */
            class Host {
                /** @param list<mixed> $args */
                public function __call(string $name, array $args): mixed {
                    return null;
                }
            }

            /** @var Host<int, string> $host */
            $host = new Host();
            $result = $host->second();',
            ['Host::second [int, string]'],
            'string',
        ];

        yield 'method the caller cannot access, called through __call' => [
            '<?php
            /**
             * @template X
             * @template Y
             */
            class Host {
                protected function second(): int {
                    return 1;
                }

                /** @param list<mixed> $args */
                public function __call(string $name, array $args): mixed {
                    return null;
                }
            }

            /** @var Host<int, string> $host */
            $host = new Host();
            $result = $host->second();',
            ['Host::second [int, string]'],
            'string',
        ];
    }

    public function testAfterEveryFunctionPluginIsCalledInAllCases(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements AfterEveryFunctionCallAnalysisInterface {
            /** @var list<string> */
            public static array $function_ids = [];

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function afterEveryFunctionCallAnalysis(AfterEveryFunctionCallAnalysisEvent $event): void
            {
                self::$function_ids[] = $event->getFunctionId();
            }
        };

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);
        $this->project_analyzer->getCodebase()->config->eventDispatcher->after_every_function_checks[] = $plugin::class;

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php

            /** @psalm-mutation-free */
            function a(): void {}
            /** @psalm-pure */
            function b(int $e): int { return $e; }

            array_map("b", [1,3,3]);
            fopen("/tmp/foo.dat", "r");
            a();
            ',
        );

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(['b', 'array_map', 'fopen', 'a'], $plugin::$function_ids);
    }

    /**
     * @return array<string, array{object}>
     * @psalm-pure
     */
    public static function providerStoppingHandlers(): array
    {
        return [
            'before expression' => [new class implements BeforeExpressionAnalysisInterface {
                #[Override]
                public static function beforeExpressionAnalysis(BeforeExpressionAnalysisEvent $event): ?bool
                {
                    $event->setFileReplacements([new FileManipulation(0, 0, 'fix')]);

                    return false;
                }
            }],
            'after expression' => [new class implements AfterExpressionAnalysisInterface {
                #[Override]
                public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
                {
                    $event->setFileReplacements([new FileManipulation(0, 0, 'fix')]);

                    return false;
                }
            }],
            'before statement' => [new class implements BeforeStatementAnalysisInterface {
                #[Override]
                public static function beforeStatementAnalysis(BeforeStatementAnalysisEvent $event): ?bool
                {
                    $event->setFileReplacements([new FileManipulation(0, 0, 'fix')]);

                    return false;
                }
            }],
            'after statement' => [new class implements AfterStatementAnalysisInterface {
                #[Override]
                public static function afterStatementAnalysis(AfterStatementAnalysisEvent $event): ?bool
                {
                    $event->setFileReplacements([new FileManipulation(0, 0, 'fix')]);

                    return false;
                }
            }],
            'after function-like' => [new class implements AfterFunctionLikeAnalysisInterface {
                #[Override]
                public static function afterStatementAnalysis(AfterFunctionLikeAnalysisEvent $event): ?bool
                {
                    $event->setFileReplacements([new FileManipulation(0, 0, 'fix')]);

                    return false;
                }
            }],
            'after class-like' => [new class implements AfterClassLikeAnalysisInterface {
                #[Override]
                public static function afterStatementAnalysis(AfterClassLikeAnalysisEvent $event): ?bool
                {
                    $event->setFileReplacements([new FileManipulation(0, 0, 'fix')]);

                    return false;
                }
            }],
        ];
    }

    #[DataProvider('providerStoppingHandlers')]
    public function testFileReplacementsOfAHandlerThatStopsAreKept(object $plugin): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            final class A {
                public function one(): int {
                    return 1;
                }
            }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['fix'],
            array_values(array_map(
                static fn(FileManipulation $manipulation): string => $manipulation->insertion_text,
                FileManipulationBuffer::getManipulationsForFile($file_path),
            )),
        );
    }

    public function testPerNodeHandlersRegisteredAfterPluginInitializationAreCalled(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements
            BeforeExpressionAnalysisInterface,
            AfterExpressionAnalysisInterface,
            BeforeStatementAnalysisInterface,
            AfterStatementAnalysisInterface,
            StringInterpreterInterface,
            AfterClassLikeExistenceCheckInterface,
            AfterFunctionCallAnalysisInterface,
            AfterEveryFunctionCallAnalysisInterface
        {
            /** @var array<string, true> */
            public static array $hooks = [];

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function beforeExpressionAnalysis(BeforeExpressionAnalysisEvent $event): ?bool
            {
                self::$hooks['beforeExpression'] = true;

                return null;
            }

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
            {
                self::$hooks['afterExpression'] = true;

                return null;
            }

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function beforeStatementAnalysis(BeforeStatementAnalysisEvent $event): ?bool
            {
                self::$hooks['beforeStatement'] = true;

                return null;
            }

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function afterStatementAnalysis(AfterStatementAnalysisEvent $event): ?bool
            {
                self::$hooks['afterStatement'] = true;

                return null;
            }

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function getTypeFromValue(StringInterpreterEvent $event): ?TLiteralString
            {
                self::$hooks['stringInterpreter'] = true;

                return null;
            }

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function afterClassLikeExistenceCheck(AfterClassLikeExistenceCheckEvent $event): void
            {
                self::$hooks['afterClassLikeExistenceCheck'] = true;
            }

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function afterFunctionCallAnalysis(AfterFunctionCallAnalysisEvent $event): void
            {
                self::$hooks['afterFunctionCall'] = true;
            }

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function afterEveryFunctionCallAnalysis(AfterEveryFunctionCallAnalysisEvent $event): void
            {
                self::$hooks['afterEveryFunctionCall'] = true;
            }
        };

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);
        $this->project_analyzer->getCodebase()->config->eventDispatcher->registerClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            final class A {}

            function f(): A {
                return new A();
            }

            $a = f();
            $s = "abc";',
        );

        $this->analyzeFile($file_path, new Context());

        $hooks = array_keys($plugin::$hooks);
        sort($hooks);

        $this->assertSame(
            [
                'afterClassLikeExistenceCheck',
                'afterEveryFunctionCall',
                'afterExpression',
                'afterFunctionCall',
                'afterStatement',
                'beforeExpression',
                'beforeStatement',
                'stringInterpreter',
            ],
            $hooks,
        );
    }

    public function testTaintAndFunctionLikeHandlersRegisteredAfterPluginInitializationAreCalled(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="8"
                    runTaintAnalysis="true"
                ></psalm>',
            ),
        );

        $plugin = new class implements
            AfterFunctionLikeAnalysisInterface,
            AddTaintsInterface,
            RemoveTaintsInterface,
            AddCallTaintsInterface,
            RemoveCallTaintsInterface
        {
            /** @var array<string, true> */
            public static array $hooks = [];

            /**
             * @psalm-capabilities read-globals|write-globals
             */
            #[Override]
            public static function afterStatementAnalysis(AfterFunctionLikeAnalysisEvent $event): ?bool
            {
                self::$hooks['afterFunctionLike'] = true;

                return null;
            }

            #[Override]
            public static function addTaints(AddRemoveTaintsEvent $event): int
            {
                self::$hooks['addTaints ' . $event->getExpr()->getType()] = true;

                return 0;
            }

            #[Override]
            public static function removeTaints(AddRemoveTaintsEvent $event): int
            {
                self::$hooks['removeTaints ' . $event->getExpr()->getType()] = true;

                return 0;
            }

            #[Override]
            public static function addCallTaints(AddRemoveCallTaintsEvent $event): int
            {
                self::$hooks['addCallTaints ' . $event->getFunctionId()] = true;

                return 0;
            }

            #[Override]
            public static function removeCallTaints(AddRemoveCallTaintsEvent $event): int
            {
                self::$hooks['removeCallTaints ' . $event->getFunctionId()] = true;

                return 0;
            }
        };

        $config = $this->project_analyzer->getCodebase()->config;
        $config->initializePlugins($this->project_analyzer);
        $config->eventDispatcher->registerClass($plugin::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            final class A {
                public function get(string $s): string {
                    return $s;
                }

                public static function make(string $s): string {
                    return $s;
                }
            }

            function f(string $s): string {
                return $s;
            }

            f((new A())->get(A::make("a")));',
        );

        $this->project_analyzer->trackTaintedInputs();
        $this->analyzeFile($file_path, new Context());

        foreach (['addTaints', 'removeTaints'] as $hook) {
            foreach (['Expr_FuncCall', 'Expr_MethodCall', 'Expr_StaticCall'] as $node_type) {
                $this->assertArrayHasKey($hook . ' ' . $node_type, $plugin::$hooks);
            }
        }

        foreach (['addCallTaints', 'removeCallTaints'] as $hook) {
            foreach (['f', 'A::get', 'A::make'] as $function_id) {
                $this->assertArrayHasKey($hook . ' ' . $function_id, $plugin::$hooks);
            }
        }

        $this->assertArrayHasKey('afterFunctionLike', $plugin::$hooks);
    }

    public function testTaintNodesOfEmptyFunctionId(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements AfterEveryFunctionCallAnalysisInterface {
            /** @var list<?DataFlowNode> */
            public static array $nodes = [];

            /** @var list<string> */
            public static array $errors = [];

            #[Override]
            public static function afterEveryFunctionCallAnalysis(AfterEveryFunctionCallAnalysisEvent $event): void
            {
                $source = $event->getStatementsSource();
                $codebase = $event->getCodebase();
                set_error_handler(static function (int $_errno, string $error): bool {
                    self::$errors[] = $error;

                    return true;
                });

                try {
                    foreach (['', '\\'] as $function_id) {
                        self::$nodes[] = $codebase->getTaintReturnNode($source, $function_id);
                        self::$nodes[] = $codebase->getTaintArgumentNode($source, $function_id, 0);
                    }
                } finally {
                    restore_error_handler();
                }
            }
        };

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);
        $this->project_analyzer->getCodebase()->config->eventDispatcher->after_every_function_checks[] = $plugin::class;

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            strlen("a");',
        );

        $this->analyzeFile($file_path, new Context());

        $this->assertSame([null, null, null, null], $plugin::$nodes);
        $this->assertSame([], $plugin::$errors);
    }

    public function testAddTaints(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/TaintActiveRecords.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php // --taint-analysis

            namespace app\models;

            class User {
                public $name;

                /**
                 * @psalm-return list<User>
                 */
                public static function findAll(): array {
                    $mockUser = new self();
                    $mockUser->name = "<h1>Micky Mouse</h1>";

                    return [$mockUser];
                }
            }

            foreach (User::findAll() as $user) {
                echo $user->name;
            }
            ',
        );

        $this->project_analyzer->trackTaintedInputs();

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedHtml/');

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return array<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function providerConstantFlagsOfJsonEncode(): array
    {
        $plugin = '<plugins><plugin filename="examples/plugins/StringChecker.php" /></plugins>';
        $class_constant = 'final class JsonFlags {
                    public const HEX = \\JSON_HEX_TAG | \\JSON_HEX_AMP;
                }';

        return [
            'classConstantWithAPluginFile' => [$plugin, $class_constant, 'JsonFlags::HEX'],
            'globalConstantWithAPluginFile' => [$plugin, 'const HEX = \\JSON_HEX_TAG | \\JSON_HEX_AMP;', 'HEX'],
            'classConstantWithTheScannerOfAnExtension' => [
                '<fileExtensions>
                    <extension name=".php" />
                    <extension name=".tpl" scanner="examples/TemplateScanner.php" />
                </fileExtensions>',
                $class_constant,
                'JsonFlags::HEX',
            ],
            'classConstantWithTheCheckerOfAnExtension' => [
                '<fileExtensions>
                    <extension name=".php" />
                    <extension name=".tpl" checker="examples/TemplateChecker.php" />
                </fileExtensions>',
                $class_constant,
                'JsonFlags::HEX',
            ],
        ];
    }

    #[DataProvider('providerConstantFlagsOfJsonEncode')]
    public function testAFilePluginKeepsTheEscapeOfConstantFlags(
        string $plugin,
        string $declaration,
        string $flags,
    ): void {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    ' . $plugin . '
                </psalm>',
            ),
        );

        // keeps what loading the plugin queues for scanning, as a run does
        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php // --taint-analysis
            ' . $declaration . '

            /** @psalm-taint-source input */
            function userInput(): string {
                return "";
            }

            /** @psalm-taint-sink html $html */
            function render(string|false $html): void {}

            render(json_encode(userInput(), ' . $flags . '));
            ',
        );

        $this->project_analyzer->trackTaintedInputs();

        $this->analyzeFile($file_path, new Context());
    }

    public function testTheTemplateExamplesReadTheVariablesOfTheMethodTheTemplateNames(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <fileExtensions>
                        <extension name=".php" />
                        <extension
                            name=".tpl"
                            scanner="examples/TemplateScanner.php"
                            checker="examples/TemplateChecker.php"
                        />
                    </fileExtensions>
                </psalm>',
            ),
        );

        $codebase = $this->project_analyzer->getCodebase();
        $config = $codebase->config;
        $config->initializePlugins($this->project_analyzer);

        $class_path = (string) getcwd() . '/src/controller.php';
        $template_path = (string) getcwd() . '/src/show.tpl';

        $this->addFile(
            $class_path,
            '<?php
            class Controller {
                /** @var string */
                public $title = "";

                public function show(): void {
                    $this->title = "Home";
                }
            }',
        );
        $this->addFile(
            $template_path,
            '<?php /** @variablesfrom Controller::show */ ?>
            <?= $title ?>
            <?= $missing ?>',
        );

        $codebase->addFilesToAnalyze([$class_path => $class_path, $template_path => $template_path]);
        $codebase->scanFiles();
        $config->visitStubFiles($codebase);

        // the placeholder of the examples, which no code can declare
        $codebase->classlike_storage_provider->create('Your\View\Class');

        $checker_class = $config->getFiletypeAnalyzers()['tpl'];

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/^UndefinedVariable.*\$missing/');
        (new $checker_class($this->project_analyzer, $template_path, 'show.tpl'))->analyze();
    }

    public function testTheScannerOfAnExtensionMustExtendFileScannerAndIsNotLoadedOtherwise(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <fileExtensions>
                        <extension name=".php" />
                        <extension name=".tpl" scanner="tests/Config/Plugin/NotAFileScanner.php" />
                    </fileExtensions>
                </psalm>',
            ),
        );

        try {
            $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);
            $this->fail('A scanner that does not extend FileScanner is accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('This plugin must extend ' . FileScanner::class, $e->getMessage());
        }

        $this->assertFalse(class_exists(NotAFileScanner::class, false));
    }

    public function testThePluginClassOfAFileIsTheOneDeclaredAtTheTopLevelAfterAShimInACondition(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="tests/fixtures/ShimBeforeAFilePlugin/ShimBeforeTheHook.php" />
                    </plugins>
                </psalm>',
            ),
        );

        $config = $this->project_analyzer->getCodebase()->config;
        $config->initializePlugins($this->project_analyzer);

        $this->assertSame(
            ['ShimBeforeAFilePlugin\\ShimBeforeTheHook'],
            array_values($config->file_plugin_classes),
        );
    }

    public function testAPluginFileThatDeclaresNoClassIsRejected(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="tests/Config/Plugin/NoClass.php" />
                    </plugins>
                </psalm>',
            ),
        );

        try {
            $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);
            $this->fail('A plugin file that declares no class is accepted');
        } catch (ConfigException $e) {
            $previous = $e->getPrevious();
            $this->assertInstanceOf(InvalidArgumentException::class, $previous);
            $this->assertStringContainsString(
                'Plugins must have at least one class in the file',
                $previous->getMessage(),
            );
        }
    }

    public function testTaintStoreOfPlugin(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/TaintSqlTables.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';
        $db = '<?php // --taint-analysis
            namespace app;

            final class Db {
                public function insert(string $table, string $row): void {}

                public function query(string $sql): string {
                    return $sql;
                }
            }

            function store(Db $db, string $id): void {
                $db->insert("comments_" . $id, (string) ($_GET["text"] ?? ""));
            }
            ';

        $this->addFile($file_path, $db . 'echo (new Db())->query("SELECT text FROM users");');

        $this->project_analyzer->trackTaintedInputs();

        $this->analyzeFile($file_path, new Context());

        $this->addFile($file_path, $db . 'echo (new Db())->query("SELECT text FROM comments_1");');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedHtml/');

        $this->analyzeFile($file_path, new Context());
    }

    public function testTaintDatabaseOfPlugin(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/TaintModelTables.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';
        $models = '<?php // --taint-analysis
            namespace app;

            abstract class Model {
                /** @var array<string, string> */
                private array $fields = [];

                abstract public function getTableName(): string;

                public function __get(string $name): string {
                    return $this->fields[$name] ?? "";
                }

                public function __set(string $name, string $value): void {
                    $this->fields[$name] = $value;
                }
            }

            /**
             * @property string $title
             * @property string $body
             */
            final class Post extends Model {
                public function getTableName(): string {
                    return "posts";
                }
            }

            function save(Post $post): void {
                $post->title = (string) ($_GET["title"] ?? "");
            }
            ';

        $this->addFile(
            $file_path,
            $models . 'echo (string) (new \PDO("sqlite::memory:"))->query("SELECT body FROM posts")->fetch()["body"];',
        );

        $this->project_analyzer->trackTaintedInputs();

        $this->analyzeFile($file_path, new Context());

        $this->addFile(
            $file_path,
            $models . 'echo (string) (new \PDO("sqlite::memory:"))->query("SELECT title FROM posts")->fetch()["title"];',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedHtml/');

        $this->analyzeFile($file_path, new Context());
    }

    public function testTaintDatabaseReadOfPlugin(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/TaintModelTables.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';
        $models = '<?php // --taint-analysis
            namespace app;

            abstract class Model {
                /** @var array<string, string> */
                private array $fields = [];

                abstract public function getTableName(): string;

                public function __get(string $name): string {
                    return $this->fields[$name] ?? "";
                }

                public function __set(string $name, string $value): void {
                    $this->fields[$name] = $value;
                }
            }

            /**
             * @property string $title
             * @property string $body
             */
            final class Post extends Model {
                public function getTableName(): string {
                    return "posts";
                }
            }

            function store(string $title): void {
                (new \PDO("sqlite::memory:"))->prepare("INSERT INTO Posts (Title) VALUES (?)")->execute([$title]);
            }

            store((string) ($_GET["title"] ?? ""));
            ';

        $this->addFile(
            $file_path,
            $models . 'echo (new Post())->body;',
        );

        $this->project_analyzer->trackTaintedInputs();

        $this->analyzeFile($file_path, new Context());

        $this->addFile(
            $file_path,
            $models . 'echo (new Post())->title;',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedHtml/');

        $this->analyzeFile($file_path, new Context());
    }

    public function testTaintPathsOfPlugin(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/TaintModelFields.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';
        $models = '<?php // --taint-analysis
            namespace app;

            abstract class Model {
                public function set(string $field, mixed $value): void {}

                public function get(string $field): string {
                    return $field;
                }
            }

            final class User extends Model {}

            function update(User $user): void {
                $user->set("name", (string) ($_GET["name"] ?? ""));
                $user->set("title", "Mr");
            }
            ';

        $this->addFile($file_path, $models . 'echo (new User())->get("title");');

        $this->project_analyzer->trackTaintedInputs();

        $this->analyzeFile($file_path, new Context());

        $this->addFile($file_path, $models . 'echo (new User())->get("name");');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedHtml/');

        $this->analyzeFile($file_path, new Context());
    }

    public function testTaintSinkOfPlugin(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/TaintModelFields.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';
        $models = '<?php // --taint-analysis
            namespace app;

            abstract class Model {
                public function set(string $field, mixed $value): void {}
            }

            final class Page extends Model {}
            ';

        $this->addFile($file_path, $models . '(new Page())->set("title", (string) ($_GET["title"] ?? ""));');

        $this->project_analyzer->trackTaintedInputs();

        $this->analyzeFile($file_path, new Context());

        $this->addFile($file_path, $models . '(new Page())->set("body_html", (string) ($_GET["body"] ?? ""));');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedHtml/');

        $this->analyzeFile($file_path, new Context());
    }

    public function testTaintReceiverNodeOfPlugin(): void
    {
        $this->analyzePageComponents(
            '$other = new Greeting((string) ($_GET["name"] ?? ""));
            (new Page())->add(new Greeting("world"));',
            '(new Page())->add(new Greeting((string) ($_GET["name"] ?? "")));',
        );
    }

    public function testTaintArgumentNodeOfPlugin(): void
    {
        $this->analyzePageComponents(
            '(new Page())->add(new Heading(), "Home");',
            '(new Page())->add(new Heading(), (string) ($_GET["title"] ?? ""));',
        );
    }

    public function testTaintPropertyAssignmentOfPlugin(): void
    {
        $print_title = 'function printTitle(Page $page): void {
                echo $page->getTitle();
            }

            $home = new HomePage();
            ';

        $this->analyzePageComponents(
            $print_title . '$home->add(new Greeting("world"), "Home");
            printTitle($home);',
            $print_title . '$home->add(new Greeting("world"), (string) ($_GET["title"] ?? ""));
            printTitle($home);',
        );
    }

    /**
     * Analyzes $clean_code, then expects TaintedHtml in $tainted_code, with the components of
     * examples/plugins/TaintPageComponents.php
     */
    private function analyzePageComponents(string $clean_code, string $tainted_code): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/TaintPageComponents.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';
        $components = '<?php // --taint-analysis
            namespace app;

            abstract class Component {
                abstract public function render(string $title): string;
            }

            /** @psalm-taint-specialize */
            final class Greeting extends Component {
                public function __construct(private string $name) {}

                public function render(string $title): string {
                    return "<p>Hello " . $this->name . "</p>";
                }
            }

            final class Heading extends Component {
                public function render(string $title): string {
                    return "<h1>" . $title . "</h1>";
                }
            }

            class Page {
                protected string $title = "";

                public function add(Component $component, string $title = ""): void {}

                public function getTitle(): string {
                    return $this->title;
                }
            }

            final class HomePage extends Page {}
            ';

        $this->addFile($file_path, $components . $clean_code);

        $this->project_analyzer->trackTaintedInputs();

        $this->analyzeFile($file_path, new Context());

        $this->addFile($file_path, $components . $tainted_code);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedHtml/');

        $this->analyzeFile($file_path, new Context());
    }

    public function testRemoveTaints(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/SafeArrayKeyChecker.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php // --taint-analysis

            /**
             * @psalm-mutation-free
             * 
             * @psalm-taint-sink html $build
             */
            function output(array $build) {}

            $build = [
                "nested" => [
                    "safe_key" => $_GET["input"],
                ],
            ];
            output($build);',
        );

        $this->project_analyzer->trackTaintedInputs();

        $this->analyzeFile($file_path, new Context());

        $this->addFile(
            $file_path,
            '<?php // --taint-analysis

            /**
             * @psalm-taint-sink html $build
             */
            function output(array $build) {}

            $build = [
                "nested" => [
                    "safe_key" => $_GET["input"],
                    "a" => $_GET["input"],
                ],
            ];
            output($build);',
        );

        $this->project_analyzer->trackTaintedInputs();

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedHtml/');

        $this->analyzeFile($file_path, new Context());
    }

    public function testFunctionDynamicStorageProviderHook(): void
    {
        require_once __DIR__ . '/Plugin/StoragePlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <pluginClass class="' . StoragePlugin::class . '" />
                    </plugins>
                </psalm>',
            ),
        );

        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @psalm-mutation-free
                 * @param mixed ...$_args
                 * @return mixed
                 */
                function custom_array_map(...$_args) { throw new RuntimeException("???"); }

                /**
                 * @psalm-mutation-free
                 * @param list<array{num: int}> $_list
                 */
                function acceptsList(array $_list): void { }

                /** @var list<int> $list */
                $list = [1, 2, 3];

                $tuples = custom_array_map(
                    fn($a) => $a + 1,
                    fn($a) => ["num" => $a],
                    $list
                );

                acceptsList($tuples);',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testDynamicFunctionStorageProviderAsksTheNextHandlerWhenOneReturnsNull(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $storage_provider = $this->project_analyzer->getCodebase()->functions->dynamic_storage_provider;
        $storage_provider->registerClosure('makeValue', static fn(): ?DynamicFunctionStorage => null);
        $storage_provider->registerClosure(
            'makeValue',
            static function (): DynamicFunctionStorage {
                $storage = new DynamicFunctionStorage();
                $storage->return_type = Type::getString();

                return $storage;
            },
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            /** @return mixed */
            function makeValue() { return 1; }

            $value = makeValue();
            ',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('string', $context->vars_in_scope['$value']->getId());
    }

    public function testDynamicFunctionStorageHandlersDoNotOutliveTheirCodebase(): void
    {
        $config_xml = '<?xml version="1.0"?>
            <psalm
                errorLevel="1"
            ></psalm>';

        $this->getProjectAnalyzerWithConfig(TestConfig::loadFromXML(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR, $config_xml))
            ->getCodebase()
            ->functions
            ->dynamic_storage_provider
            ->registerClosure('makeValue', static fn(): ?DynamicFunctionStorage => null);

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR, $config_xml),
        );

        $this->assertFalse($this->project_analyzer->getCodebase()->functions->dynamic_storage_provider->has('makeValue'));
    }

    public function testDynamicFunctionStoragesDoNotOutliveTheirCodebase(): void
    {
        $file_path = (string) getcwd() . '/src/somefile.php';

        foreach (['string' => Type::getString(), 'int' => Type::getInt()] as $expected_type => $return_type) {
            $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
                TestConfig::loadFromXML(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR, '<?xml version="1.0"?><psalm errorLevel="1"/>'),
            );
            $this->project_analyzer->getCodebase()->functions->dynamic_storage_provider->registerClosure(
                'makeValue',
                static function () use ($return_type): DynamicFunctionStorage {
                    $storage = new DynamicFunctionStorage();
                    $storage->return_type = $return_type;

                    return $storage;
                },
            );

            $this->addFile(
                $file_path,
                '<?php
                /** @return mixed */
                function makeValue() { return 1; }

                $value = makeValue();
                ',
            );

            $context = new Context();
            $this->analyzeFile($file_path, $context);

            $this->assertSame($expected_type, $context->vars_in_scope['$value']->getId());
        }
    }

    public function testProviderHandlersAreThoseOfTheirCodebase(): void
    {
        $create_codebase = fn(): Codebase => $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR, '<?xml version="1.0"?><psalm errorLevel="1"/>'),
        )->getCodebase();

        $codebase = $create_codebase();
        $codebase->functions->existence_provider->registerClosure('makeValue', static fn(): bool => true);
        $codebase->methods->existence_provider->registerClosure('SomeClass', static fn(): bool => true);

        $other_codebase = $create_codebase();

        $this->assertTrue($codebase->functions->existence_provider->has('makevalue'));
        $this->assertTrue($codebase->methods->existence_provider->has('someclass'));
        $this->assertFalse($other_codebase->functions->existence_provider->has('makevalue'));
        $this->assertFalse($other_codebase->methods->existence_provider->has('someclass'));
    }

    public function testFunctionProvidersRegisteredWithAMixedCaseNameAreUsed(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $functions = $this->project_analyzer->getCodebase()->functions;
        $functions->return_type_provider->registerClosure('makeValue', static fn(): Union => Type::getString());
        $functions->existence_provider->registerClosure('makeValue', static fn(): bool => true);

        $file_path = (string) getcwd() . '/src/somefile.php';

        // only the existence provider knows the function
        $this->addFile($file_path, '<?php $value = makeValue();');

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('string', $context->vars_in_scope['$value']->getId());
    }

    public function testProvidersOfAPluginComeBeforePsalmsOwn(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );

        $plugin = new class implements MethodReturnTypeProviderInterface {
            /**
             * @return array<string>
             * @psalm-pure
             */
            #[Override]
            public static function getClassLikeNames(): array
            {
                return ['DateTime'];
            }

            /** @psalm-capabilities read-props */
            #[Override]
            public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
            {
                return $event->getMethodNameLowercase() === 'format' ? Type::getNonFalsyString() : null;
            }
        };

        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($plugin::class);
        $codebase->functions->return_type_provider->registerClosure(
            'sprintf',
            static fn(): Union => Type::getLowercaseString(),
        );
        $codebase->functions->return_type_provider->registerClosure(
            'sprintf',
            static fn(): Union => Type::getNonEmptyString(),
        );
        $codebase->properties->property_type_provider->registerClosure(
            'DOMDocument',
            static fn(PropertyTypeProviderEvent $event): ?Union => $event->getPropertyName() === 'documentElement'
                ? new Union([new TNamedObject('DOMElement')])
                : null,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            $formatted = sprintf("%s", "A");
            $date = (new DateTime())->format("Y");
            $modified = (new DateTime())->modify("+1 day");
            $element = (new DOMDocument())->documentElement;',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('lowercase-string', $context->vars_in_scope['$formatted']->getId());
        $this->assertSame('non-falsy-string', $context->vars_in_scope['$date']->getId());
        $this->assertSame('DateTime', $context->vars_in_scope['$modified']->getId());
        $this->assertSame('DOMElement', $context->vars_in_scope['$element']->getId());
    }

    public function testParamsProvidersOfAPluginComeBeforePsalmsOwn(): void
    {
        $this->setUpProjectAnalyzerForProviders();

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $params = static fn(): array => [
            new FunctionLikeParameter('first', false, Type::getString(), Type::getString(), is_optional: false),
        ];
        $codebase->functions->params_provider->registerClosure('array_filter', $params);
        $codebase->methods->params_provider->registerClosure('PDOStatement', $params);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            function fetch(PDOStatement $statement): void {
                $statement->setFetchMode(PDO::FETCH_ASSOC);
            }

            $filtered = array_filter([1], fn(int $i): bool => $i > 0);',
        );

        $this->analyzeFile($file_path, new Context());

        $messages = $this->getIssueMessages($file_path);
        $this->assertStringContainsStringIgnoringCase('Argument 1 of PDOStatement::setFetchMode expects string', $messages);
        $this->assertStringContainsString('Argument 1 of array_filter expects string', $messages);
    }

    public function testPsalmChecksTheBuiltinsAPluginTypes(): void
    {
        $this->setUpProjectAnalyzerForProviders();

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $codebase->functions->return_type_provider->registerClosure(
            'sprintf',
            static fn(): Union => Type::getLowercaseString(),
        );
        $codebase->functions->params_provider->registerClosure('array_filter', static fn(): array => [
            new FunctionLikeParameter('array', false, Type::getArray(), Type::getArray(), is_optional: false),
            new FunctionLikeParameter('callback', false, Type::getMixed()),
            new FunctionLikeParameter('mode', false, Type::getInt(), Type::getInt()),
        ]);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            $formatted = sprintf("%s %s", "a");
            $filtered = array_filter([1], null, ARRAY_FILTER_USE_KEY);',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('lowercase-string', $context->vars_in_scope['$formatted']->getId());

        $messages = $this->getIssueMessages($file_path);
        $this->assertStringContainsString('Too few arguments for sprintf', $messages);
        $this->assertStringContainsString('The 3rd argument of array_filter is not used', $messages);
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerTaintedBuiltinsTypedByAPlugin(): iterable
    {
        yield 'strtr' => ['echo strtr((string) $_GET["x"], "a", "b");'];
        yield 'filter_var' => ['echo filter_var((string) $_GET["x"], FILTER_DEFAULT);'];
        yield 'array_map' => ['echo array_map(fn(int $_): string => (string) $_GET["x"], [1])[0];'];
        yield 'array_reduce' => ['echo array_reduce([1], fn(string $c, int $_): string => $c . (string) $_GET["x"], "");'];
        yield 'Closure::fromCallable' => [
            '/** @psalm-taint-specialize */
            final class Page {
                public function __construct(private string $name) {}
                public function render(): string { return $this->name; }
            }
            $render = Closure::fromCallable([new Page((string) $_GET["x"]), "render"]);
            echo $render();',
        ];
    }

    #[DataProvider('providerTaintedBuiltinsTypedByAPlugin')]
    public function testPsalmFollowsTheTaintsOfTheBuiltinsAPluginTypes(string $code): void
    {
        $this->setUpProjectAnalyzerForProviders();

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->throw_exception = false;
        $provider = $codebase->functions->return_type_provider;
        $provider->registerClosure('strtr', static fn(): Union => Type::getString());
        $provider->registerClosure('filter_var', static fn(): Union => Type::getString());
        $provider->registerClosure('array_map', static fn(): Union => Type::getList(Type::getString()));
        $provider->registerClosure('array_reduce', static fn(): Union => Type::getString());
        $codebase->methods->return_type_provider->registerClosure(
            'Closure',
            static fn(MethodReturnTypeProviderEvent $event): ?Union
                => $event->getMethodNameLowercase() === 'fromcallable'
                    ? new Union([new TClosure([], Type::getString(), callable_id: 'page::render')])
                    : null,
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile($file_path, '<?php // --taint-analysis
            ' . $code);

        $this->analyzeFile($file_path, new Context(), taint_flow_tracking: true);

        $this->assertStringContainsString('Detected tainted HTML', $this->getIssueMessages($file_path));
    }

    public function testPhpStormMetaComesAfterPsalmsOwnProvidersAndPlugins(): void
    {
        $this->setUpProjectAnalyzerForProviders();

        $this->project_analyzer->getCodebase()->functions->return_type_provider->registerClosure(
            'makeOther',
            static fn(): Union => Type::getLowercaseString(),
        );

        $this->addStubFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'meta.phpstub',
            '<?php
            namespace PHPSTORM_META {
                override(\array_shift(0), elementType(0));
                override(\makeValue(0), type(0));
                override(\makeOther(0), type(0));
            }',
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            function makeValue(int $value): mixed { return $value; }
            function makeOther(int $value): mixed { return $value; }

            /** @return list<int> */
            function getList(): array { return []; }

            $list = getList();
            $shifted = array_shift($list);
            $value = makeValue(5);
            $other = makeOther(5);',
        );

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        $this->assertSame('int|null', $context->vars_in_scope['$shifted']->getId());
        $this->assertSame('5', $context->vars_in_scope['$value']->getId());
        $this->assertSame('lowercase-string', $context->vars_in_scope['$other']->getId());
    }

    private function setUpProjectAnalyzerForProviders(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                ></psalm>',
            ),
        );
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getIssueMessages(string $file_path): string
    {
        return implode("\n", array_map(
            static fn(IssueData $issue): string => $issue->message,
            IssueBuffer::getIssuesDataForFile($file_path),
        ));
    }

    public function testPluginFixesTheIssueItDeclaresWhenAskedTo(): void
    {
        $files = $this->alterWithFixableIssuePlugin(['LegacyCall']);

        $this->assertStringNotContainsString('return legacy_call();', $files['somefile.php']);
        $this->assertStringNotContainsString('return legacy_call();', $files['otherfile.php']);
    }

    public function testPluginFixesTheIssueItDeclaresWithAll(): void
    {
        $this->assertStringNotContainsString(
            'return legacy_call();',
            $this->alterWithFixableIssuePlugin(['all'])['somefile.php'],
        );
    }

    public function testPluginDoesNotFixTheIssueItDeclaresWhenAskedForAnother(): void
    {
        $this->assertStringNotContainsString(
            'return modern_call();',
            $this->alterWithFixableIssuePlugin(['MissingReturnType'])['somefile.php'],
        );
    }

    public function testPluginDoesNotFixTheIssueItDeclaresWhereItIsSuppressed(): void
    {
        $somefile = $this->alterWithFixableIssuePlugin(
            ['LegacyCall'],
            docblock: '/** @psalm-suppress LegacyCall */',
        )['somefile.php'];

        $this->assertMatchesRegularExpression('/function a\(\): int \{\s+return legacy_call\(\);/', $somefile);
        $this->assertMatchesRegularExpression('/function b\(\): int \{\s+return modern_call\(\);/', $somefile);
    }

    public function testPluginDoesNotFixTheIssueItDeclaresWhenTheConfigSuppressesIt(): void
    {
        $files = $this->alterWithFixableIssuePlugin(
            ['LegacyCall'],
            issue_handlers: '<PluginIssue name="LegacyCall" errorLevel="suppress" />',
        );

        $this->assertStringNotContainsString('return modern_call();', $files['somefile.php']);
        $this->assertStringNotContainsString('return modern_call();', $files['otherfile.php']);
    }

    public function testPluginDoesNotFixTheIssueItDeclaresInTheFilesTheConfigSuppressesItIn(): void
    {
        // a <file> filter needs the file on disk, and the test files aren't
        $files = $this->alterWithFixableIssuePlugin(
            ['LegacyCall'],
            issue_handlers: '<PluginIssue name="LegacyCall">
                <errorLevel type="suppress"><directory name="src/Psalm" /></errorLevel>
            </PluginIssue>',
        );

        $this->assertStringNotContainsString('return legacy_call();', $files['somefile.php']);
        $this->assertStringNotContainsString('return modern_call();', $files['otherfile.php']);
    }

    public function testPluginReportsTheIssueItDeclaresWithoutAlter(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithFixableIssuePlugin();
        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('LegacyCall');

        $this->analyzeLegacyCalls();
    }

    public function testTheIssueAPluginDeclaresStaysFixable(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithFixableIssuePlugin();
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $this->analyzeLegacyCalls();

        $fixable = [];
        foreach (IssueBuffer::getIssuesDataForFile(self::$src_dir_path . 'somefile.php') as $issue) {
            $fixable[] = $issue->type . ' ' . ($issue->is_fixable ? 'fixable' : 'not fixable');
        }

        $this->assertSame(['LegacyCall fixable', 'LegacyCall fixable'], $fixable);
    }

    public function testPluginDoesNotFixTheIssueItDeclaresWithoutAlteringCode(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithFixableIssuePlugin();
        $this->project_analyzer->setIssuesToFix(['LegacyCall' => true]);
        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('LegacyCall');

        $this->analyzeLegacyCalls();
    }

    public function testPluginDeclaringANonIssueClassStillReportsWithoutPsalter(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithFixableIssuePlugin(
            '<fixableIssue>stdClass</fixableIssue>',
        );
        $this->project_analyzer->getCodebase()->config->initializePlugins($this->project_analyzer);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('LegacyCall');

        $this->analyzeLegacyCalls();
    }

    public function testUnsupportedIssueToFixListsThePluginDeclaredIssuesLast(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithFixableIssuePlugin();

        $this->expectException(UnsupportedIssueToFixException::class);
        $this->expectExceptionMessageMatches('/fix issue\(s\): Bogus\R.*,MissingThrowsDocblock,LegacyCall$/');

        $this->project_analyzer->setIssuesToFix(['Bogus' => true, 'LegacyCall' => true]);
    }

    public function testPluginNotDeclaringFixableIssuesIsLeftOut(): void
    {
        require_once __DIR__ . '/Plugin/FilePlugin.php';

        $this->project_analyzer = $this->getProjectAnalyzerWithFixableIssuePlugin(
            other_plugins: '<pluginClass class="' . FilePlugin::class . '" />',
        );
        $this->project_analyzer->setIssuesToFix(['LegacyCall' => true]);

        $this->assertSame(['LegacyCall' => true], $this->project_analyzer->getIssuesToFix());
    }

    public function testPluginDeclaringOnlyAnIssuePsalmFixesKeepsTheSupportedIssues(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithFixableIssuePlugin(
            '<fixableIssue>' . MissingReturnType::class . '</fixableIssue>',
        );

        $this->expectException(UnsupportedIssueToFixException::class);
        $this->expectExceptionMessageMatches('/fix issue\(s\): LegacyCall\R.*,MissingThrowsDocblock$/');

        $this->project_analyzer->setIssuesToFix(['LegacyCall' => true]);
    }

    public function testPluginDeclaringIssuesPsalmFixesKeepsWhatAllFixes(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithFixableIssuePlugin(
            '<fixableIssue>' . MissingReturnType::class . '</fixableIssue>
            <fixableIssue>' . MissingPureAnnotation::class . '</fixableIssue>
            <fixableIssue>' . LegacyCall::class . '</fixableIssue>
            <fixableIssue>' . LegacyCall::class . '</fixableIssue>',
        );
        $all_issues_to_fix = [...ProjectAnalyzer::getSupportedIssuesToFix(), 'LegacyCall'];

        $this->project_analyzer->setAllIssuesToFix();

        $this->assertSame($all_issues_to_fix, array_keys($this->project_analyzer->getIssuesToFix()));
        $this->assertSame($all_issues_to_fix, $this->project_analyzer->getAllIssuesToFix());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideNonIssueClasses(): iterable
    {
        yield 'not an issue class' => ['stdClass'];
        yield 'abstract issue class' => [PluginIssue::class];
    }

    #[DataProvider('provideNonIssueClasses')]
    public function testPluginDeclaringANonIssueClassFails(string $class): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithFixableIssuePlugin(
            '<fixableIssue>' . $class . '</fixableIssue><fixableIssue>' . LegacyCall::class . '</fixableIssue>',
        );

        $this->expectException(ConfigException::class);
        $this->expectExceptionCode(1_635_800_583);
        $this->expectExceptionMessage('Failed to get the fixable issues of plugin ' . FixableIssuePlugin::class);

        $this->project_analyzer->setIssuesToFix(['LegacyCall' => true]);
    }

    private function getProjectAnalyzerWithFixableIssuePlugin(
        string $plugin_config = '',
        string $issue_handlers = '',
        string $other_plugins = '',
    ): ProjectAnalyzer {
        return $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm loadLibraryPlugins="false">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>' . $other_plugins . '
                        <pluginClass class="' . FixableIssuePlugin::class . '">'
                            . $plugin_config
                        . '</pluginClass>
                    </plugins>
                    <issueHandlers>' . $issue_handlers . '</issueHandlers>
                </psalm>',
            ),
        );
    }

    /**
     * @param list<string> $issues_to_fix
     * @return array<string, string> the contents of somefile.php and otherfile.php once altered
     */
    private function alterWithFixableIssuePlugin(
        array $issues_to_fix,
        string $docblock = '',
        string $issue_handlers = '',
    ): array {
        $this->project_analyzer = $this->getProjectAnalyzerWithFixableIssuePlugin(issue_handlers: $issue_handlers);

        if ($issues_to_fix === ['all']) {
            $this->project_analyzer->setAllIssuesToFix();
        } else {
            $this->project_analyzer->setIssuesToFix(array_fill_keys($issues_to_fix, true));
        }

        $this->project_analyzer->alterCodeAfterCompletion();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->initializePlugins($this->project_analyzer);

        $files = [];
        foreach ($this->analyzeLegacyCalls($docblock) as $file_path) {
            $codebase->analyzer->updateFile($file_path, false);
            $files[basename($file_path)] = $codebase->getFileContents($file_path);
        }

        return $files;
    }

    /**
     * @return list<string> the paths of src/somefile.php, which declares the functions, and src/Psalm/otherfile.php
     */
    private function analyzeLegacyCalls(string $docblock = ''): array
    {
        $somefile = self::$src_dir_path . 'somefile.php';
        $otherfile = self::$src_dir_path . 'Psalm' . DIRECTORY_SEPARATOR . 'otherfile.php';

        $this->addFile(
            $somefile,
            '<?php
                function legacy_call(): int { return 1; }
                function modern_call(): int { return 2; }
                ' . $docblock . '
                function a(): int {
                    return legacy_call();
                }
                function b(): int {
                    return legacy_call();
                }',
        );
        $this->addFile(
            $otherfile,
            '<?php
                function c(): int {
                    return legacy_call();
                }',
        );

        $this->analyzeFile($somefile, new Context());
        $this->analyzeFile($otherfile, new Context());

        return [$somefile, $otherfile];
    }
}
