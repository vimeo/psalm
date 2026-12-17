<?php

declare(strict_types=1);

namespace Psalm\Tests\FileUpdates;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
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
use function file_put_contents;
use function glob;
use function mkdir;
use function realpath;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

/**
 * The language server and the MCP server reload a changed file that the project's autoloader included, whose functions
 * and constants every file knows. This process has run the first version of the file.
 */
final class AutoloadedFilesTest extends TestCase
{
    private string $dir = '';

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-autoloaded-' . uniqid();
        mkdir($dir);
        $this->dir = (string) realpath($dir);
    }

    #[Override]
    public function tearDown(): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file_path) {
            unlink($file_path);
        }

        rmdir($this->dir);
        IssueBuffer::clear();

        parent::tearDown();
    }

    /**
     * The functions and constants of a case have names of their own, as they stay declared in this process.
     *
     * @return iterable<string, array{array<string, string>, list<array<string, string>>, string, list<string>}>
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
    }

    /**
     * @param array<string, string> $files
     * @param list<array<string, string>> $changes
     * @param list<string> $issues those of a method that returns $expression as an int
     */
    #[DataProvider('providerReloads')]
    public function testReload(array $files, array $changes, string $expression, array $issues): void
    {
        $this->write($files);
        $this->write(['Caller.php' => "final class Caller { public function go(): int { return $expression; } }"]);

        $includes = '';
        foreach (array_keys($files) as $name) {
            $includes .= $name === 'stub.phpstub' ? '' : "require_once __DIR__ . '/$name';";
        }
        $this->write(['autoloader.php' => $includes]);

        $this->project_analyzer = $this->createProjectAnalyzer(isset($files['stub.phpstub']));
        $codebase = $this->project_analyzer->getCodebase();
        $config = $codebase->config;

        // like Session::start()
        $this->project_analyzer->serverMode();
        $codebase->scanFiles();
        $config->visitStubFiles($codebase);

        foreach ($changes as $change) {
            foreach ($this->write($change) as $file_path) {
                $codebase->file_provider->closeFile($file_path);
                $codebase->reloadFiles($this->project_analyzer, [$file_path]);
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
     * @param array<string, string> $files
     * @return list<string>
     */
    private function write(array $files): array
    {
        $file_paths = [];

        foreach ($files as $name => $code) {
            $file_path = $this->dir . DIRECTORY_SEPARATOR . $name;
            file_put_contents($file_path, '<?php ' . $code);
            $file_paths[] = $file_path;
        }

        return $file_paths;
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
            new ParserCacheProvider($config, '', CacheMode::Memory),
            new FileStorageCacheProvider($config, '', CacheMode::Memory),
            new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory),
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        ));
    }
}
