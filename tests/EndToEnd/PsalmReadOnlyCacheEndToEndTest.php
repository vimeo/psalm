<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use FilesystemIterator;
use Override;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

use function array_diff;
use function array_keys;
use function chmod;
use function file_put_contents;
use function function_exists;
use function glob;
use function hash;
use function hash_file;
use function ksort;
use function mkdir;
use function posix_getuid;
use function realpath;
use function reset;
use function sys_get_temp_dir;
use function touch;
use function uniqid;

use const DIRECTORY_SEPARATOR;
use const GLOB_ONLYDIR;
use const PHP_BINARY;
use const PHP_EOL;

/**
 * --read-only-cache gives the answer of a run with the cache, and leaves the cache directory as it was
 */
final class PsalmReadOnlyCacheEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    private const VALID = "<?php\n\nfunction value(): int\n{\n    return 1;\n}\n";
    private const INVALID = "<?php\n\nfunction value(): int\n{\n    return 'a';\n}\n";

    private string $project;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->project = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-read-only-cache-' . uniqid('', true);
        mkdir($this->project . '/src', 0o777, true);
        $this->writeConfig('cacheDirectory="cache"');
        file_put_contents($this->project . '/src/a.php', self::INVALID);
    }

    #[Override]
    public function tearDown(): void
    {
        Config::removeCacheDirectory($this->project);

        parent::tearDown();
    }

    public function testReadsACacheDirectoryItCannotWriteTo(): void
    {
        $this->skipWithoutPermissions();

        $this->psalm([]);
        $warm = $this->psalm([]);
        $cache = $this->readCacheDirectory();
        $this->assertNotSame([], $cache);

        $this->setWritable(false);
        try {
            $process = $this->psalm(['--read-only-cache']);
        } finally {
            $this->setWritable(true);
        }

        $this->assertSameAnswer($warm, $process);
        $this->assertSame(2, $process->getExitCode());
        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame($cache, $this->readCacheDirectory());
    }

    public function testLeavesAWritableCacheAsItWas(): void
    {
        file_put_contents($this->project . '/src/a.php', self::VALID);
        $this->psalm([]);
        $cache = $this->readCacheDirectory();

        file_put_contents($this->project . '/src/a.php', self::INVALID);
        $process = $this->psalm(['--read-only-cache']);

        $this->assertSameAnswer($this->psalm(['--no-cache']), $process);
        $this->assertSame(2, $process->getExitCode());
        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame($cache, $this->readCacheDirectory());
    }

    public function testDoesNotCreateAMissingCacheDirectory(): void
    {
        $process = $this->psalm(['--read-only-cache']);

        $this->assertSameAnswer($this->psalm(['--no-cache']), $process);
        $this->assertSame(2, $process->getExitCode());
        $this->assertSame(
            '--read-only-cache: no cache for this run in ' . $this->getCacheDirectory() . PHP_EOL,
            $process->getErrorOutput(),
        );
        $this->assertDirectoryDoesNotExist($this->project . '/cache');
    }

    public function testAPluginThatAsksForTheCacheDirectoryDoesNotCreateIt(): void
    {
        $this->writeConfig('cacheDirectory="cache"', '<plugins><plugin filename="Asking.php"/></plugins>');
        file_put_contents(
            $this->project . '/Asking.php',
            <<<'PHP'
                <?php

                if (Psalm\Config::getInstance()->getCacheDirectory() !== null) {
                    throw new LogicException('There is a cache directory to write to');
                }

                final class Asking {}
                PHP,
        );

        $process = $this->psalm(['--read-only-cache']);

        $this->assertStringContainsString('InvalidReturnStatement', $process->getOutput());
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $this->assertDirectoryDoesNotExist($this->project . '/cache');
    }

    public function testRunsWithALayerItCannotList(): void
    {
        $this->skipWithoutPermissions();
        $this->psalm([]);
        $layer = $this->getCacheDirectory() . '/file_cache';

        chmod($layer, 0o300);
        try {
            $process = $this->psalm(['--read-only-cache', '--error-level=3']);
        } finally {
            chmod($layer, 0o755);
        }

        $this->assertStringContainsString('InvalidReturnStatement', $process->getOutput());
        $this->assertSame(2, $process->getExitCode());
        $this->assertSame(
            '--read-only-cache: no cache for this run in ' . $this->getCacheDirectory() . PHP_EOL,
            $process->getErrorOutput(),
        );
    }

    /**
     * Both caches differ in the PHP version and the level: the one written to last is named
     */
    public function testNamesWhatTheClosestCacheDiffersIn(): void
    {
        $directories = [];
        foreach (['8.1' => '5', '8.0' => '1'] as $php_version => $level) {
            $this->psalm(['--php-version=' . $php_version, '--error-level=' . $level]);
            $written = array_diff((array) glob($this->getCacheDirectory() . '/file_cache/*', GLOB_ONLYDIR), $directories);
            $this->assertCount(1, $written);
            $directories[$php_version] = (string) reset($written);
        }

        foreach ([
            '8.1' => 'php (8.1, this run 7.4), config.level (5, this run 3)',
            '8.0' => 'php (8.0, this run 7.4), config.level (1, this run 3)',
        ] as $newest => $differences) {
            foreach ($directories as $php_version => $directory) {
                touch($directory, $php_version === $newest ? 1_000_000_060 : 1_000_000_000);
            }
            $cache = $this->readCacheDirectory();

            $process = $this->psalm(['--read-only-cache', '--php-version=7.4', '--error-level=3']);

            $this->assertSame(2, $process->getExitCode());
            $this->assertSame(
                '--read-only-cache: no cache for this run in ' . $this->getCacheDirectory()
                    . '. The closest one differs in ' . $differences . PHP_EOL,
                $process->getErrorOutput(),
            );
            $this->assertSame($cache, $this->readCacheDirectory());
        }
    }

    public function testSaysThatTheConfigTurnsTheCacheOff(): void
    {
        $this->writeConfig('noCache="true"');

        $this->assertSame(
            '--read-only-cache: the config turns the cache off (noCache="true")' . PHP_EOL,
            $this->psalm(['--read-only-cache'])->getErrorOutput(),
        );
    }

    #[TestWith(['--no-cache'])]
    #[TestWith(['--clear-cache'])]
    #[TestWith(['--clear-global-cache'])]
    #[TestWith(['--consolidate-cache'])]
    public function testCannotBeCombinedWithAnOptionThatChangesTheCache(string $option): void
    {
        $this->psalm([]);
        $cache = $this->readCacheDirectory();

        $process = $this->psalm(['--read-only-cache', $option]);

        $this->assertSame(1, $process->getExitCode());
        $this->assertSame(
            'Cannot combine --read-only-cache with ' . $option . PHP_EOL,
            $process->getErrorOutput(),
        );
        $this->assertSame($cache, $this->readCacheDirectory());
    }

    private function skipWithoutPermissions(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_getuid') && posix_getuid() === 0)) {
            $this->markTestSkipped('needs a directory that its owner has no permission for');
        }
    }

    private function assertSameAnswer(Process $expected, Process $actual): void
    {
        $this->assertStringContainsString('InvalidReturnStatement', $expected->getOutput());
        $this->assertSame($expected->getOutput(), $actual->getOutput());
    }

    /** As the messages of Psalm show it */
    private function getCacheDirectory(): string
    {
        $project = (string) realpath($this->project);

        return Path::canonicalize($project) . '/cache/' . hash('xxh3', $project);
    }

    /** @return array<string, string> the modification time, and the contents of a file, by path */
    private function readCacheDirectory(): array
    {
        $entries = [];
        /**
         * @var string $path
         * @var SplFileInfo $entry
         */
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->project . '/cache', FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        ) as $path => $entry) {
            $entries[$path] = $entry->getMTime()
                . ($entry->isFile() ? ' ' . (string) hash_file('xxh128', $path) : '');
        }
        ksort($entries);

        return $entries;
    }

    private function setWritable(bool $writable): void
    {
        foreach ([$this->project . '/cache', ...array_keys($this->readCacheDirectory())] as $path) {
            chmod($path, $writable ? 0o755 : 0o555);
        }
    }

    private function writeConfig(string $attributes, string $elements = ''): void
    {
        file_put_contents(
            $this->project . '/psalm.xml',
            <<<XML
                <?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    resolveFromConfigFile="true"
                    findUnusedCode="false"
                    runTaintAnalysis="false"
                    $attributes
                    xmlns="https://getpsalm.org/schema/config"
                >
                    <projectFiles><directory name="src"/></projectFiles>
                    $elements
                </psalm>
                XML,
        );
    }

    /** @param list<string> $args */
    private function psalm(array $args): Process
    {
        $process = self::newProcess(
            [
                PHP_BINARY,
                $this->psalm,
                '-c=' . $this->project . '/psalm.xml',
                '--no-progress',
                '--output-format=json',
                '--threads=1',
                ...$args,
            ],
            $this->project,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        return $process;
    }
}
