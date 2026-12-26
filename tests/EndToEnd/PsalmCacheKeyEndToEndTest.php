<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use FilesystemIterator;
use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Tests\Config\Plugin\FactsPlugin;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;

use function array_filter;
use function count;
use function file_put_contents;
use function filemtime;
use function glob;
use function hash_file;
use function is_writable;
use function json_decode;
use function mkdir;
use function scandir;
use function sort;
use function sys_get_temp_dir;
use function touch;
use function uniqid;

use const DIRECTORY_SEPARATOR;
use const GLOB_ONLYDIR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * A run on a warm cache gives the answer of a run without a cache, whatever PHP the runs before it were given
 */
final class PsalmCacheKeyEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    private string $project;

    private string $error_output = '';

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->project = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-cache-key-' . uniqid('', true);
        mkdir($this->project . '/src', 0o777, true);
    }

    #[Override]
    public function tearDown(): void
    {
        Config::removeCacheDirectory($this->project);

        parent::tearDown();
    }

    public function testACacheOfARuntimeWithOtherDisabledFunctionsIsNotRead(): void
    {
        $this->writeConfig();
        file_put_contents(
            $this->project . '/src/A.php',
            "<?php\n\nif (!function_exists('phpinfo')) {\n    final class A { public const VALUE = 'polyfill'; }\n"
                . "} else {\n    final class A { public const VALUE = 123; }\n}\n",
        );
        file_put_contents($this->project . '/src/b.php', "<?php\n\nfunction value(): int\n{\n    return A::VALUE;\n}\n");

        $this->psalm([]);

        $this->assertWarmIsCold([], ['-d', 'disable_functions=phpinfo']);
    }

    public function testACacheOfARuntimeWithAnotherExtensionIsNotRead(): void
    {
        $this->writeConfig();
        file_put_contents(
            $this->project . '/src/A.php',
            "<?php\n\nif (!function_exists('cal_info')) {\n    final class A { public const VALUE = 'polyfill'; }\n"
                . "} else {\n    final class A { public const VALUE = 123; }\n}\n",
        );
        file_put_contents($this->project . '/src/b.php', "<?php\n\nfunction value(): int\n{\n    return A::VALUE;\n}\n");
        $disable = '--disable-extension=calendar';
        if ($this->psalm(['--no-cache']) === $this->psalm(['--no-cache', $disable])) {
            $this->markTestSkipped('php.ini doesn\'t load the calendar extension');
        }

        $this->psalm([]);

        $this->assertWarmIsCold([$disable]);
    }

    public function testAChangedFileOfAPluginDirectoryIsSeen(): void
    {
        $this->writeConfig('<plugins><plugin filename="tools/Deprecator.php"/></plugins>');
        file_put_contents($this->project . '/src/A.php', "<?php\n\nnamespace App;\n\nfinal class A {}\n");
        file_put_contents($this->project . '/src/b.php', "<?php\n\nnew \\App\\A();\n");
        mkdir($this->project . '/tools');
        file_put_contents(
            $this->project . '/tools/Deprecator.php',
            <<<'PHP'
                <?php

                use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
                use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;

                require_once __DIR__ . '/Deprecation.php';

                final class Deprecator implements AfterClassLikeVisitInterface
                {
                    public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
                    {
                        $event->getStorage()->deprecated = Deprecation::DEPRECATED;
                    }
                }
                PHP,
        );
        $this->writeDeprecation('true');

        $this->psalm([]);
        // within the second of the previous write
        $this->writeDeprecation('false');

        $this->assertWarmIsCold([]);
    }

    public function testAChangedFileThatAPluginReadsIsSeen(): void
    {
        $facts = $this->project . '/facts/deprecated.txt';
        $this->writeConfig('<plugins>' . FactsPlugin::DECLARATION . '</plugins>');
        file_put_contents($this->project . '/src/A.php', "<?php\n\nnamespace App;\n\nfinal class A {}\n");
        file_put_contents($this->project . '/src/b.php', "<?php\n\nnew \\App\\A();\n");
        mkdir($this->project . '/facts');
        file_put_contents($facts, 'App\B');
        $before = $this->psalm([]);

        // the size and the modification time stay
        $modified = (int) filemtime($facts);
        file_put_contents($facts, 'App\A');
        touch($facts, $modified);

        $this->assertNotSame($before, $this->psalm(['--no-cache']));
        $this->assertWarmIsCold([]);
    }

    public function testReadOnlyCacheReadsTheCacheAndLeavesItAsItIs(): void
    {
        $this->writeConfig('<plugins><plugin filename="tools/Writer.php"/></plugins>');
        mkdir($this->project . '/tools');
        file_put_contents(
            $this->project . '/tools/Writer.php',
            <<<'PHP'
                <?php

                use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
                use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;

                final class Writer implements AfterCodebasePopulatedInterface
                {
                    public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
                    {
                        $directory = $event->getCodebase()->config->getCacheDirectory();
                        if ($directory !== null) {
                            file_put_contents($directory . '/written-by-plugin', uniqid());
                        }
                    }
                }
                PHP,
        );
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");
        $this->psalm([]);
        $cache = $this->readCache();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A extends B {}\n");

        $this->assertWarmIsCold(['--read-only-cache']);

        $this->assertStringNotContainsString('--read-only-cache found no cache', $this->error_output);
        $this->assertEquals($cache, $this->readCache());
    }

    public function testReadOnlyCacheWithoutACacheCreatesNone(): void
    {
        $this->writeConfig();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A extends B {}\n");

        $this->assertWarmIsCold(['--read-only-cache']);

        $this->assertStringContainsString('--read-only-cache found no cache for this run', $this->error_output);
        $this->assertDirectoryDoesNotExist($this->project . '/cache');
    }

    public function testReadOnlyCacheNeedsNoPermissionToWrite(): void
    {
        $this->writeConfig();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A extends B {}\n");
        $this->psalm([]);

        $filesystem = new Filesystem();
        $filesystem->chmod($this->project . '/cache', 0o555, 0, true);
        try {
            if (is_writable($this->project . '/cache')) {
                $this->markTestSkipped('This user can write to a read-only directory');
            }

            $this->assertWarmIsCold(['--read-only-cache']);
        } finally {
            $filesystem->chmod($this->project . '/cache', 0o755, 0, true);
        }
    }

    public function testTheCacheStopsGrowingWhenTheConfigKeepsChanging(): void
    {
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A extends B {}\n");
        $issues = null;

        for ($run = 1; $run <= 7; ++$run) {
            $this->writeConfig("<!-- $run -->");
            $found = $this->psalm([]);
            $issues ??= $found;
            $this->assertSame($issues, $found);
        }

        $this->assertNotSame([], $issues);
        foreach (['file_cache', 'classlike_cache', 'file_reference'] as $cache) {
            $keys = glob($this->project . "/cache/*/$cache/*", GLOB_ONLYDIR);
            $this->assertNotFalse($keys);
            // the lock file of a directory outlives its entries by one run
            $with_entries = array_filter($keys, static fn(string $key): bool => count((array) scandir($key)) > 3);
            $this->assertCount(5, $with_entries, $cache);
            $this->assertCount(6, $keys, $cache);
        }
    }

    public function testOnlyACompleteRunThatWritesTheCacheDeletesUnusedDirectories(): void
    {
        $this->writeConfig();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");
        $this->psalm([]);
        $unused = $this->project . '/cache/0123456789abcdef';
        mkdir($unused);
        file_put_contents($unused . '/good_run', '');
        file_put_contents($unused . '/lock', '');
        touch($unused . '/good_run', 1);
        touch($unused . '/lock', 1);
        touch($unused, 1);
        touch($this->project . '/cache/psalm-gc', 1);
        $cache = $this->readCache();

        $this->psalm(['--no-cache']);
        $this->assertEquals($cache, $this->readCache());

        $this->psalm(['--read-only-cache']);
        $this->assertEquals($cache, $this->readCache());

        // a deadline that has passed
        $this->psalm(['--timeout=5'], [], ['PSALM_DEADLINE' => '1:5']);
        $this->assertFileExists($unused . '/good_run');

        $this->psalm([]);
        $this->assertFileDoesNotExist($unused . '/good_run');
    }

    public function testARunWithoutCachesOnDiskKeepsTheDirectoryOfTheProject(): void
    {
        $this->writeConfig();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");
        $this->psalm([]);
        $directories = glob($this->project . '/cache/*', GLOB_ONLYDIR);
        $this->assertNotFalse($directories);
        $this->assertCount(1, $directories);
        $directory = $directories[0];
        mkdir($directory . '/plugin');
        file_put_contents($directory . '/plugin/data', '');
        foreach (['/lock', '/good_run', ''] as $path) {
            touch($directory . $path, 1);
        }
        touch($this->project . '/cache/psalm-gc', 1);

        // some paths: not a complete run, which good_run would tell
        $this->psalm(
            ['--no-file-cache', '--no-reflection-cache', '--no-reference-cache', $this->project . '/src/A.php'],
        );

        $this->assertFileExists($directory . '/plugin/data');
        $this->assertGreaterThan(1, filemtime($directory . '/lock'));
    }

    public function testParsedFilesAreNotStored(): void
    {
        $this->writeConfig();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A extends B {}\n");

        $this->assertNotSame([], $this->psalm([]));

        $this->assertCount(1, (array) glob($this->project . '/cache/*/file_cache', GLOB_ONLYDIR));
        $this->assertSame([], glob($this->project . '/cache/*/php-parser'));
        $this->assertWarmIsCold([]);
    }

    /** It waits for the processes that use the cache, which must not include itself */
    public function testClearCacheDeletesTheDirectoryOfTheProject(): void
    {
        $this->writeConfig();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");
        $this->psalm([]);
        $this->assertCount(1, (array) glob($this->project . '/cache/*', GLOB_ONLYDIR));

        self::newProcess(
            [PHP_BINARY, $this->psalm, '-c=' . $this->project . '/psalm.xml', '--clear-cache'],
            $this->project,
            self::agentEnvVarsToUnset(),
        )->mustRun();

        $this->assertSame([], glob($this->project . '/cache/*', GLOB_ONLYDIR));
    }

    public function testConsolidatingWithTheOptionsOfARunConsolidatesItsCaches(): void
    {
        $this->writeConfig();
        file_put_contents($this->project . '/src/A.php', "<?php\n\nfinal class A {}\n");
        $this->psalm(['--taint-analysis']);

        self::newProcess(
            [PHP_BINARY, $this->psalm, '-c=' . $this->project . '/psalm.xml', '--taint-analysis', '--consolidate-cache'],
            $this->project,
            self::agentEnvVarsToUnset(),
        )->mustRun();

        foreach (['file_cache', 'classlike_cache', 'file_reference'] as $cache) {
            $keys = glob($this->project . "/cache/*/$cache/*", GLOB_ONLYDIR);
            $this->assertNotFalse($keys);
            $this->assertCount(1, $keys, $cache);
            // and no entry in a file of its own
            $this->assertCount(3, (array) glob($keys[0] . '/*'), $cache);
            $this->assertFileExists($keys[0] . '/consolidated');
        }
    }

    /**
     * @param list<string> $args
     * @param list<string> $php_options
     */
    private function assertWarmIsCold(array $args, array $php_options = []): void
    {
        $this->assertSame($this->psalm([...$args, '--no-cache'], $php_options), $this->psalm($args, $php_options));
    }

    /** @return array<string, string|false> the hash of each file of the cache */
    private function readCache(): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->project . '/cache', FilesystemIterator::SKIP_DOTS),
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $files[$file->getPathname()] = hash_file('xxh128', $file->getPathname());
        }

        return $files;
    }

    /** The file of a plugin directory, beside its entry file, that decides what the plugin does */
    private function writeDeprecation(string $deprecated): void
    {
        file_put_contents(
            $this->project . '/tools/Deprecation.php',
            "<?php\n\nfinal class Deprecation\n{\n    public const DEPRECATED = $deprecated;\n}\n",
        );
    }

    private function writeConfig(string $elements = ''): void
    {
        file_put_contents(
            $this->project . '/psalm.xml',
            <<<XML
                <?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    resolveFromConfigFile="true"
                    cacheDirectory="cache"
                    findUnusedCode="false"
                    runTaintAnalysis="false"
                    xmlns="https://getpsalm.org/schema/config"
                >
                    <projectFiles><directory name="src"/></projectFiles>
                    $elements
                </psalm>
                XML,
        );
    }

    /**
     * @param list<string> $args
     * @param list<string> $php_options
     * @param array<string, string> $env
     * @return list<string> the issues, sorted
     */
    private function psalm(array $args, array $php_options = [], array $env = []): array
    {
        $process = self::newProcess(
            [
                PHP_BINARY,
                ...$php_options,
                $this->psalm,
                '-c=' . $this->project . '/psalm.xml',
                '--no-progress',
                '--output-format=json',
                '--threads=1',
                ...$args,
            ],
            null,
            $env + self::agentEnvVarsToUnset(),
        );
        $process->run();
        $this->error_output = $process->getErrorOutput();

        $output = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($output, $this->error_output);

        $issues = [];
        /** @var array{type: string, file_name: string, line_from: int, message: string} $issue */
        foreach ($output as $issue) {
            $issues[] = $issue['type'] . ' ' . $issue['file_name'] . ':' . $issue['line_from'] . ' ' . $issue['message'];
        }
        sort($issues);

        return $issues;
    }
}
