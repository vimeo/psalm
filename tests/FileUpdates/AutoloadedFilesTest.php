<?php

declare(strict_types=1);

namespace Psalm\Tests\FileUpdates;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;

use function array_column;
use function array_keys;
use function define;
use function file_put_contents;
use function mkdir;
use function realpath;
use function str_starts_with;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const PHP_VERSION_ID;

/**
 * The language server and the MCP server reload a changed file that the project's autoloader included, whose functions
 * and constants every file knows. This process has run the first version of the file.
 */
final class AutoloadedFilesTest extends TestCase
{
    private static string $root = '';

    private string $dir = '';

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-autoloaded-files-', true);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        Config::removeCacheDirectory(self::$root);

        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $dir = self::$root . DIRECTORY_SEPARATOR . uniqid('', true);
        mkdir($dir, 0777, true);
        $this->dir = (string) realpath($dir);
    }

    /**
     * The functions and constants of a case have names of their own, as they stay declared in this process.
     *
     * @return iterable<string, array{array<string, string>, list<array<string, ?string>>, string, list<string>}>
     * @psalm-pure
     */
    public static function providerReloads(): iterable
    {
        $invalid_return = ['InvalidReturnStatement', 'InvalidReturnType'];

        yield 'signatureOfAFunction' => [
            ['helpers.php' => 'function autoloaded_signature(): int { return 1; }'],
            [['helpers.php' => 'function autoloaded_signature(): string { return "a"; }']],
            'autoloaded_signature()',
            $invalid_return,
        ];
        yield 'valueOfADefine' => [
            ['helpers.php' => 'define("AUTOLOADED_DEFINE", 1);'],
            [['helpers.php' => 'define("AUTOLOADED_DEFINE", "a");']],
            'AUTOLOADED_DEFINE',
            $invalid_return,
        ];
        yield 'valueOfAGlobalConst' => [
            ['helpers.php' => 'const AUTOLOADED_CONST = 1;'],
            [['helpers.php' => 'const AUTOLOADED_CONST = "a";']],
            'AUTOLOADED_CONST',
            $invalid_return,
        ];
        yield 'valueOfAConstOfANamespace' => [
            ['helpers.php' => 'namespace AutoloadedNs; const VALUE = 1;'],
            [['helpers.php' => 'namespace AutoloadedNs; const VALUE = "a";']],
            '\AutoloadedNs\VALUE',
            $invalid_return,
        ];
        yield 'addedFunction' => [
            ['helpers.php' => ''],
            [['helpers.php' => 'function autoloaded_added(): int { return 1; }']],
            'autoloaded_added()',
            [],
        ];
        yield 'addedDefine' => [
            ['helpers.php' => ''],
            [['helpers.php' => 'define("AUTOLOADED_ADDED", 1);']],
            'AUTOLOADED_ADDED',
            [],
        ];
        yield 'removedFunction' => [
            ['helpers.php' => 'function autoloaded_removed(): int { return 1; }'],
            [['helpers.php' => '']],
            'autoloaded_removed()',
            ['MixedReturnStatement', 'UndefinedFunction'],
        ];
        yield 'removedDefine' => [
            ['helpers.php' => 'define("AUTOLOADED_REMOVED", 1);'],
            [['helpers.php' => '']],
            'AUTOLOADED_REMOVED',
            ['MixedReturnStatement', 'UndefinedConstant'],
        ];
        yield 'removedDefineOfAClassConstant' => [
            ['helpers.php' => 'final class AutoloadedRemovedSource { public const V = 1; } '
                . 'define("AUTOLOADED_REMOVED_OF_A_CLASS_CONSTANT", AutoloadedRemovedSource::V);'],
            [['helpers.php' => '']],
            'AUTOLOADED_REMOVED_OF_A_CLASS_CONSTANT',
            ['MixedReturnStatement', 'UndefinedConstant'],
        ];
        // as while the file is edited in the language server
        yield 'removedAndAddedAgain' => [
            ['helpers.php' => 'function autoloaded_again(): int { return AUTOLOADED_AGAIN; } '
                . 'define("AUTOLOADED_AGAIN", strlen(uniqid()));'],
            [
                ['helpers.php' => ''],
                ['helpers.php' => 'function autoloaded_again(): int { return AUTOLOADED_AGAIN; } '
                    . 'define("AUTOLOADED_AGAIN", strlen(uniqid()));'],
            ],
            'autoloaded_again() + AUTOLOADED_AGAIN',
            [],
        ];
        // as when switching to another branch and back
        yield 'deletedAndBackWithTheSameContents' => [
            ['helpers.php' => 'function autoloaded_back(): int { return AUTOLOADED_BACK; } define("AUTOLOADED_BACK", 1);'],
            [
                ['helpers.php' => null],
                ['helpers.php' => 'function autoloaded_back(): int { return AUTOLOADED_BACK; } '
                    . 'define("AUTOLOADED_BACK", 1);'],
            ],
            'autoloaded_back() + AUTOLOADED_BACK',
            [],
        ];
        yield 'deletedButDeclaredByAnotherAutoloadedFile' => [
            [
                'helpers.php' => 'if (!function_exists("autoloaded_deleted")) { '
                    . 'function autoloaded_deleted(): int { return 1; } }',
                'helpers2.php' => 'if (!function_exists("autoloaded_deleted")) { '
                    . 'function autoloaded_deleted(): int { return 1; } }',
            ],
            [['helpers.php' => null]],
            'autoloaded_deleted()',
            [],
        ];
        yield 'deletedButDeclaredByAStub' => [
            [
                'helpers.php' => 'define("AUTOLOADED_DELETED", 1);',
                'stub.phpstub' => 'define("AUTOLOADED_DELETED", /** @var int */ 5);',
            ],
            [['helpers.php' => null]],
            'AUTOLOADED_DELETED',
            [],
        ];
        yield 'functionStillDeclaredByAnAutoloadedFileThatInheritsFromTheChangedOne' => [
            [
                'helpers.php' => 'class AutoloadedBase {} if (!function_exists("autoloaded_inherits")) { '
                    . 'function autoloaded_inherits(): int { return 1; } }',
                'helpers2.php' => 'class AutoloadedChild extends AutoloadedBase {} '
                    . 'if (!function_exists("autoloaded_inherits")) { '
                    . 'function autoloaded_inherits(): int { return 1; } }',
            ],
            [
                // the first reload records which files inherit from which
                ['helpers.php' => 'class AutoloadedBase {} if (!function_exists("autoloaded_inherits")) { '
                    . 'function autoloaded_inherits(): int { return 2; } }'],
                ['helpers.php' => 'class AutoloadedBase {}'],
            ],
            'autoloaded_inherits()',
            [],
        ];
        yield 'functionMovedToAnotherAutoloadedFile' => [
            ['helpers.php' => 'function autoloaded_moved(): int { return 1; }', 'helpers2.php' => ''],
            [['helpers.php' => '', 'helpers2.php' => 'function autoloaded_moved(): string { return "a"; }']],
            'autoloaded_moved()',
            $invalid_return,
        ];
        yield 'functionStillDeclaredByAnotherAutoloadedFile' => [
            [
                'helpers.php' => 'if (!function_exists("autoloaded_twice")) { '
                    . 'function autoloaded_twice(): int { return 1; } }',
                'helpers2.php' => 'if (!function_exists("autoloaded_twice")) { '
                    . 'function autoloaded_twice(): string { return "a"; } }',
            ],
            [['helpers.php' => '']],
            'autoloaded_twice()',
            $invalid_return,
        ];
        yield 'constantStillDeclaredByAnotherAutoloadedFile' => [
            [
                'helpers.php' => 'defined("AUTOLOADED_TWICE") || define("AUTOLOADED_TWICE", 1);',
                'helpers2.php' => 'defined("AUTOLOADED_TWICE") || define("AUTOLOADED_TWICE", "a");',
            ],
            [['helpers.php' => '']],
            'AUTOLOADED_TWICE',
            $invalid_return,
        ];
        // like after a restart, the last declaration counts, whichever file changed
        yield 'constantThatTwoAutoloadedFilesDeclareDifferently' => [
            [
                'helpers.php' => 'defined("AUTOLOADED_DIFFERS") || define("AUTOLOADED_DIFFERS", "a");',
                'helpers2.php' => 'defined("AUTOLOADED_DIFFERS") || define("AUTOLOADED_DIFFERS", 1);',
            ],
            [['helpers.php' => 'defined("AUTOLOADED_DIFFERS") || define("AUTOLOADED_DIFFERS", "b");']],
            'AUTOLOADED_DIFFERS',
            [],
        ];
        // the scan takes the files in the order of their paths
        yield 'constantThatTwoAutoloadedFilesDeclareIncludedInAnotherOrder' => [
            [
                'helpers2.php' => 'defined("AUTOLOADED_ORDER") || define("AUTOLOADED_ORDER", 1);',
                'helpers.php' => 'defined("AUTOLOADED_ORDER") || define("AUTOLOADED_ORDER", "a");',
            ],
            [['helpers.php' => 'defined("AUTOLOADED_ORDER") || define("AUTOLOADED_ORDER", "b");']],
            'AUTOLOADED_ORDER',
            [],
        ];
        yield 'constantThatAProjectFileDeclaresToo' => [
            [
                'helpers.php' => 'namespace AutoloadedNs; const OF_PROJECT = "a";',
                'helpers2.php' => '',
                'project.php' => 'namespace AutoloadedNs; const OF_PROJECT = 1;',
            ],
            [['helpers2.php' => 'echo 1;']],
            '\AutoloadedNs\OF_PROJECT',
            [],
        ];
        yield 'constantThatAProjectFileDeclaresTooAfterAnEarlierChange' => [
            [
                'helpers.php' => 'namespace AutoloadedNs; const OF_PROJECT_LATER = "a";',
                'helpers2.php' => '',
                'project.php' => 'namespace AutoloadedNs; const OF_PROJECT_LATER = 1;',
            ],
            [
                ['helpers.php' => 'namespace AutoloadedNs; const OF_PROJECT_LATER = "b";'],
                ['project.php' => 'namespace AutoloadedNs; const OF_PROJECT_LATER = 2;'],
                ['helpers2.php' => 'echo 1;'],
            ],
            '\AutoloadedNs\OF_PROJECT_LATER',
            [],
        ];
        yield 'removedDefineAfterAnotherChange' => [
            ['helpers.php' => 'define("AUTOLOADED_REMOVED_EARLIER", 1);', 'helpers2.php' => ''],
            [['helpers.php' => ''], ['helpers2.php' => 'echo 1;']],
            'AUTOLOADED_REMOVED_EARLIER',
            ['MixedReturnStatement', 'UndefinedConstant'],
        ];
        yield 'deprecatedConstantOfAnotherConstant' => [
            ['helpers.php' => 'define("AUTOLOADED_DOC_LENGTH", strlen(uniqid())); '
                . '/** @deprecated */ const AUTOLOADED_DOC_OLD = AUTOLOADED_DOC_LENGTH;'],
            [['helpers.php' => 'define("AUTOLOADED_DOC_LENGTH", strlen(uniqid("a"))); '
                . '/** @deprecated */ const AUTOLOADED_DOC_OLD = AUTOLOADED_DOC_LENGTH;']],
            'AUTOLOADED_DOC_OLD',
            ['DeprecatedConstant'],
        ];
        yield 'constReadingADefineThatChanges' => [
            ['helpers.php' => 'define("AUTOLOADED_CONST_BASE", 1); const AUTOLOADED_CONST_OF_A_DEFINE = AUTOLOADED_CONST_BASE;'],
            [['helpers.php' => 'define("AUTOLOADED_CONST_BASE", "a"); '
                . 'const AUTOLOADED_CONST_OF_A_DEFINE = AUTOLOADED_CONST_BASE;']],
            'AUTOLOADED_CONST_OF_A_DEFINE',
            $invalid_return,
        ];
        yield 'constReadingAClassConstantThatChanges' => [
            ['helpers.php' => 'final class AutoloadedConstSource { const V = 1; } '
                . 'const AUTOLOADED_CONST_OF_A_CLASS_CONSTANT = AutoloadedConstSource::V;'],
            [['helpers.php' => 'final class AutoloadedConstSource { const V = "a"; } '
                . 'const AUTOLOADED_CONST_OF_A_CLASS_CONSTANT = AutoloadedConstSource::V;']],
            'AUTOLOADED_CONST_OF_A_CLASS_CONSTANT',
            $invalid_return,
        ];
        // older versions can't include a file with attributes on constants
        if (PHP_VERSION_ID >= 8_05_00) {
            yield 'deprecatedConstantOfAnUnknownType' => [
                ['helpers.php' => 'define("AUTOLOADED_LENGTH", strlen(uniqid())); '
                    . '#[\Deprecated] const AUTOLOADED_OLD = AUTOLOADED_LENGTH;'],
                [['helpers.php' => 'define("AUTOLOADED_LENGTH", strlen(uniqid("a"))); '
                    . '#[\Deprecated] const AUTOLOADED_OLD = AUTOLOADED_LENGTH;']],
                'AUTOLOADED_OLD',
                ['DeprecatedConstant'],
            ];
        }
        yield 'polyfillOfANativeFunction' => [
            ['helpers.php' => 'if (uniqid() === "") { '
                . 'function similar_text(string $a, string $b): string { return $a; } }'],
            [['helpers.php' => 'if (uniqid() === "") { '
                . 'function similar_text(string $a, string $b): string { return $b; } }']],
            'similar_text("a", "b")',
            [],
        ];
        yield 'removedPolyfillOfANativeFunctionAndConstant' => [
            ['helpers.php' => 'if (uniqid() === "") { function strlen(string $s): int { return 1; } } '
                . 'if (uniqid() === "") { define("E_ALL", 1); }'],
            [['helpers.php' => '']],
            'strlen("a") + E_ALL',
            [],
        ];
        yield 'constantThatAStubDeclares' => [
            [
                'helpers.php' => 'define("AUTOLOADED_STUBBED", 1);',
                'stub.phpstub' => 'define("AUTOLOADED_STUBBED", /** @var int */ 5);',
            ],
            [['helpers.php' => 'define("AUTOLOADED_STUBBED", "a");']],
            'AUTOLOADED_STUBBED',
            [],
        ];
        yield 'constantThatAStubDeclaresWhenAnotherFileChanges' => [
            [
                'helpers.php' => 'if (uniqid() === "") { class AutoloadedOfProject extends ProjectBase {} } '
                    . 'define("AUTOLOADED_OTHER", "a");',
                'stub.phpstub' => 'define("AUTOLOADED_OTHER", /** @var int */ 5);',
                'ProjectBase.php' => 'class ProjectBase {}',
            ],
            [['ProjectBase.php' => 'class ProjectBase { } '], ['ProjectBase.php' => 'class ProjectBase {  } ']],
            'AUTOLOADED_OTHER',
            [],
        ];
        yield 'constantThatAStubDeprecates' => [
            [
                'helpers.php' => 'const AUTOLOADED_DEPRECATED = 1;',
                'stub.phpstub' => '/** @deprecated */ const AUTOLOADED_DEPRECATED = 1;',
            ],
            [['helpers.php' => 'const AUTOLOADED_DEPRECATED = 2;']],
            'AUTOLOADED_DEPRECATED',
            ['DeprecatedConstant'],
        ];
    }

    /**
     * @return iterable<string, array{string, string, string, string, bool}>
     * @psalm-pure
     */
    public static function providerChangedConstants(): iterable
    {
        yield 'define' => [
            'define("AUTOLOADED_METHOD_DEFINE", 1);',
            'define("AUTOLOADED_METHOD_DEFINE", "a");',
            'AUTOLOADED_METHOD_DEFINE',
            '',
            false,
        ];
        yield 'guarded define' => [
            'defined("AUTOLOADED_METHOD_GUARDED") || define("AUTOLOADED_METHOD_GUARDED", 1);',
            'defined("AUTOLOADED_METHOD_GUARDED") || define("AUTOLOADED_METHOD_GUARDED", "a");',
            'AUTOLOADED_METHOD_GUARDED',
            '',
            false,
        ];
        yield 'define inside a top-level function' => [
            'function autoloaded_method_function_define(): void { define("AUTOLOADED_METHOD_FUNCTION_DEFINE", 1); }'
                . ' autoloaded_method_function_define();',
            'function autoloaded_method_function_define(): void { define("AUTOLOADED_METHOD_FUNCTION_DEFINE", "a"); }'
                . ' autoloaded_method_function_define();',
            'AUTOLOADED_METHOD_FUNCTION_DEFINE',
            '',
            false,
        ];
        yield 'global const' => [
            'const AUTOLOADED_METHOD_CONST = 1;',
            'const AUTOLOADED_METHOD_CONST = "a";',
            'AUTOLOADED_METHOD_CONST',
            '',
            false,
        ];
        yield 'namespaced const' => [
            'namespace AutoloadedMethodNs; const VALUE = 1;',
            'namespace AutoloadedMethodNs; const VALUE = "a";',
            'VALUE',
            'AutoloadedMethodNs',
            false,
        ];
        yield 'namespaced const with differently cased namespace' => [
            'namespace AutoloadedMethodCaseNs; const VALUE = 1;',
            'namespace AutoloadedMethodCaseNs; const VALUE = "a";',
            'VALUE',
            'autoloadedmethodcasens',
            true,
        ];
        yield 'namespaced const added above a global fallback' => [
            'namespace { define("AUTOLOADED_METHOD_FALLBACK", 1); }',
            'namespace { define("AUTOLOADED_METHOD_FALLBACK", 1); }'
                . ' namespace AutoloadedFallbackNs { const AUTOLOADED_METHOD_FALLBACK = "a"; }',
            'AUTOLOADED_METHOD_FALLBACK',
            'AutoloadedFallbackNs',
            false,
        ];
    }

    /**
     * A method whose result the first analysis cached is analysed again after a constant it reads changes.
     */
    #[DataProvider('providerChangedConstants')]
    public function testMethodIsAnalyzedAgainAfterConstantChange(
        string $initial_declaration,
        string $changed_declaration,
        string $expression,
        string $caller_namespace,
        bool $analyze_declaration,
    ): void {
        $caller_code = ($caller_namespace !== '' ? "namespace $caller_namespace; " : '')
            . "final class Caller { public function go(): int { return $expression; } }";

        $this->write(['helpers.php' => $initial_declaration]);
        $this->write(['Caller.php' => $caller_code]);
        $this->write(['autoloader.php' => "require_once __DIR__ . '/helpers.php';"]);

        $this->project_analyzer = $this->createProjectAnalyzer(false);
        $codebase = $this->project_analyzer->getCodebase();

        $this->project_analyzer->serverMode();
        $codebase->scanFiles();

        $helpers = $this->dir . DIRECTORY_SEPARATOR . 'helpers.php';

        if ($analyze_declaration) {
            $codebase->reloadFiles($this->project_analyzer, [$helpers]);
            $codebase->analyzer->addFilesToAnalyze([$helpers => $helpers]);
            $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        }

        $caller = $this->dir . DIRECTORY_SEPARATOR . 'Caller.php';
        $codebase->reloadFiles($this->project_analyzer, [$caller]);
        $codebase->analyzer->addFilesToAnalyze([$caller => $caller]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->assertSame([], IssueBuffer::getIssuesDataForFile($caller));

        $codebase->file_provider->closeFile($helpers);
        $this->write(['helpers.php' => $changed_declaration]);
        $codebase->reloadFiles($this->project_analyzer, [$helpers]);

        if ($analyze_declaration) {
            $codebase->analyzer->addFilesToAnalyze([$helpers => $helpers]);
            $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        }

        $codebase->reloadFiles($this->project_analyzer, [$caller]);
        $codebase->analyzer->addFilesToAnalyze([$caller => $caller]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->assertEqualsCanonicalizing(
            ['InvalidReturnStatement', 'InvalidReturnType'],
            array_column(IssueBuffer::getIssuesDataForFile($caller), 'type'),
        );
    }

    public function testIncludedDefineOfAnUnknownValueIsNotTheValueOfThisProcess(): void
    {
        $this->write([
            'helpers.php' => 'define("AUTOLOADED_INCLUDED_ENV", getenv("AUTOLOADED_INCLUDED_ENV_VAR") ?: "prod");',
            'includer.php' => 'require_once __DIR__ . "/helpers.php"; '
                . 'function autoloaded_included_env_is_dev(): bool { return AUTOLOADED_INCLUDED_ENV === "dev"; }',
            'autoloader.php' => "require_once __DIR__ . '/helpers.php';",
        ]);

        $this->project_analyzer = $this->createProjectAnalyzer(false);
        $codebase = $this->project_analyzer->getCodebase();

        $this->project_analyzer->serverMode();
        $codebase->scanFiles();

        $includer = $this->dir . DIRECTORY_SEPARATOR . 'includer.php';
        $codebase->reloadFiles($this->project_analyzer, [$includer]);
        $codebase->analyzer->addFilesToAnalyze([$includer => $includer]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        // the value the environment of this process gives it is one of those it may have
        $this->assertSame([], array_column(IssueBuffer::getIssuesDataForFile($includer), 'type'));
    }

    public function testNativeConstantDoesNotCreateUseGraphNode(): void
    {
        $this->write(['helpers.php' => 'define("AUTOLOADED_METHOD_TRACKED", 1);']);
        $this->write([
            'Caller.php' => 'final class Caller { public function go(): int {'
                . ' return strlen(PHP_EOL) + AUTOLOADED_METHOD_TRACKED; } }',
        ]);
        $this->write(['autoloader.php' => "require_once __DIR__ . '/helpers.php';"]);

        $this->project_analyzer = $this->createProjectAnalyzer(false);
        $codebase = $this->project_analyzer->getCodebase();

        $this->project_analyzer->serverMode();
        $codebase->scanFiles();

        $caller = $this->dir . DIRECTORY_SEPARATOR . 'Caller.php';
        $codebase->reloadFiles($this->project_analyzer, [$caller]);
        $codebase->analyzer->addFilesToAnalyze([$caller => $caller]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        self::assertSame(
            [],
            $codebase->code_use_graph->getReferencingNodes(CodeUseGraph::constantNode('PHP_EOL')),
        );
        self::assertNotSame(
            [],
            $codebase->code_use_graph->getReferencingNodes(CodeUseGraph::constantNode('AUTOLOADED_METHOD_TRACKED')),
        );
    }

    /**
     * @param array<string, string> $files
     * @param list<array<string, ?string>> $changes null deletes the file
     * @param ?callable():mixed $after_start
     * @param list<string> $issues those of a method that returns $expression as an int
     */
    #[DataProvider('providerReloads')]
    public function testReload(
        array $files,
        array $changes,
        string $expression,
        array $issues,
        ?callable $after_start = null,
    ): void {
        $this->write($files);
        $this->write(['Caller.php' => "final class Caller { public function go(): int { return $expression; } }"]);

        $includes = '';
        foreach (array_keys($files) as $name) {
            $includes .= str_starts_with($name, 'helpers') ? "require_once __DIR__ . '/$name';" : '';
        }
        $this->write(['autoloader.php' => $includes]);

        $this->project_analyzer = $this->createProjectAnalyzer(isset($files['stub.phpstub']));
        $codebase = $this->project_analyzer->getCodebase();
        $config = $codebase->config;

        // like Session::start()
        $this->project_analyzer->serverMode();
        $codebase->scanFiles();
        $config->visitStubFiles($codebase);

        if ($after_start !== null) {
            $after_start();
        }

        foreach ($changes as $change) {
            foreach ($change as $name => $code) {
                $file_path = $this->dir . DIRECTORY_SEPARATOR . $name;
                $codebase->file_provider->closeFile($file_path);

                if ($code === null) {
                    unlink($file_path);
                    $codebase->invalidateInformationForFile($file_path);
                } else {
                    $this->write([$name => $code]);
                    $codebase->reloadFiles($this->project_analyzer, [$file_path]);
                }
            }
        }

        $caller = $this->dir . DIRECTORY_SEPARATOR . 'Caller.php';
        $codebase->reloadFiles($this->project_analyzer, [$caller]);
        $codebase->analyzer->addFilesToAnalyze([$caller => $caller]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->assertEqualsCanonicalizing(
            $issues,
            array_column(IssueBuffer::getIssuesDataForFile($caller), 'type'),
        );
    }

    /**
     * As by a class file of the project that Psalm loads to reflect a class
     */
    public function testAConstantDefinedAfterTheAutoloaderStaysUndefined(): void
    {
        $this->testReload(
            ['helpers.php' => ''],
            [['helpers.php' => 'echo 1;']],
            'AUTOLOADED_LATE',
            ['MixedReturnStatement', 'UndefinedConstant'],
            static fn(): bool => define('AUTOLOADED_LATE', 1),
        );
    }

    /**
     * @param array<string, string> $files
     */
    private function write(array $files): void
    {
        foreach ($files as $name => $code) {
            file_put_contents($this->dir . DIRECTORY_SEPARATOR . $name, '<?php ' . $code);
        }
    }

    private function createProjectAnalyzer(bool $has_stub): ProjectAnalyzer
    {
        $config = Config::loadFromXML(
            $this->dir,
            '<?xml version="1.0"?><psalm errorLevel="2" autoloader="autoloader.php" findUnusedCode="false">'
            . '<projectFiles><directory name="." /></projectFiles>'
            . ($has_stub ? '<stubs><file name="stub.phpstub" /></stubs>' : '')
            . '</psalm>',
        );
        $config->throw_exception = false;
        $config->setIncludeCollector(new IncludeCollector());

        return new ProjectAnalyzer($config, new Providers(
            new FileProvider(),
            new ParserCacheProvider($config, CacheMode::Memory),
            new FileStorageCacheProvider($config, '', CacheMode::Memory),
            new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory),
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        ));
    }
}
