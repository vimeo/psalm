<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheGc;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TemporaryDirectory;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

use function array_diff;
use function array_map;
use function array_values;
use function chmod;
use function clearstatcache;
use function count;
use function dirname;
use function escapeshellarg;
use function exec;
use function fclose;
use function file_put_contents;
use function filemtime;
use function flock;
use function fopen;
use function function_exists;
use function glob;
use function is_dir;
use function mkdir;
use function posix_getuid;
use function range;
use function restore_error_handler;
use function rmdir;
use function scandir;
use function set_error_handler;
use function sort;
use function str_contains;
use function str_repeat;
use function str_replace;
use function symlink;
use function time;
use function touch;
use function uniqid;
use function unlink;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const GLOB_ONLYDIR;
use const LOCK_EX;
use const LOCK_SH;
use const PHP_BINARY;
use const SIGUSR1;

final class CacheGcTest extends TestCase
{
    private const DAY = 86_400;
    private const PROJECT = '0123456789abcdef';
    private const OTHER_PROJECT = 'fedcba9876543210';

    /** One directory for the class, a cache directory under it for each test */
    private static string $temporary_directory;

    private string $root;
    private string $project;
    private int $now;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$temporary_directory = TemporaryDirectory::create('CacheGcTest_');
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        (new Filesystem())->remove(self::$temporary_directory);

        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->root = self::$temporary_directory . '/' . uniqid('', true);
        $this->project = $this->root . '/' . self::PROJECT;
        $this->now = time();
        mkdir($this->project, 0o777, true);
    }

    public function testTheFiveLastUsedDirectoriesOfEachCacheAreKept(): void
    {
        foreach (['php-parser', 'library-stubs', 'file_cache', 'classlike_cache', 'file_reference'] as $cache) {
            foreach (range(1, 7) as $age) {
                $this->createKey($cache, $age, $age * 60);
            }
        }

        $this->collect();

        foreach (['php-parser', 'library-stubs', 'file_cache', 'classlike_cache', 'file_reference'] as $cache) {
            // a process that waited for the lock of an emptied directory goes on in it
            self::assertSame(['lock'], self::namesIn($this->key($cache, 6)));
            self::assertSame(['lock'], self::namesIn($this->key($cache, 7)));
        }

        $this->collect();

        foreach (['php-parser', 'library-stubs', 'file_cache', 'classlike_cache', 'file_reference'] as $cache) {
            self::assertSame(
                array_map(self::keyName(...), range(1, 5)),
                self::namesIn($this->project . '/' . $cache),
            );
            self::assertSame(['a', 'b', 'lock'], self::namesIn($this->key($cache, 5)));
        }
    }

    public function testADirectoryUnusedForTwoWeeksIsDeleted(): void
    {
        $this->createKey('file_cache', 1, 14 * self::DAY);
        $this->createKey('file_cache', 2, 14 * self::DAY + 1);

        $this->collect();
        $this->collect();

        self::assertSame([self::keyName(1)], self::namesIn($this->project . '/file_cache'));
    }

    public function testOpeningACacheForWritingRecordsItsUse(): void
    {
        $this->openCache();
        [$key] = $this->keysOf('file_cache');
        touch($key . '/lock', 1);
        touch($this->project . '/lock', 1);

        $this->openCache(CacheMode::ReadOnly);

        self::assertSame(1, self::modified($key . '/lock'));
        self::assertSame(1, self::modified($this->project . '/lock'));

        $this->openCache();

        self::assertGreaterThanOrEqual($this->now, self::modified($key . '/lock'));
        self::assertGreaterThanOrEqual($this->now, self::modified($this->project . '/lock'));
    }

    public function testADirectoryThatAnotherProcessUsesIsKept(): void
    {
        $key = $this->createKey('file_cache', 1, 15 * self::DAY);
        [$process, $input] = $this->lockInAnotherProcess($key);
        $input->write("go\n");
        $process->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'locked'));
        touch($key . '/lock', $this->now - 15 * self::DAY);
        $times = [self::modified($key . '/lock'), self::modified($key)];

        $this->collect();

        self::assertSame(['a', 'b', 'lock'], self::namesIn($key));
        self::assertSame($times, [self::modified($key . '/lock'), self::modified($key)]);

        $input->close();
        $process->wait();
        $this->collect();

        self::assertSame(['lock'], self::namesIn($key));
    }

    public function testADirectoryDeletedWhileAProcessWaitsForItsLockIsCreatedAgain(): void
    {
        self::requireDeletableOpenFiles();

        $key = $this->createKey('file_cache', 1, 0);
        [$process, $input] = $this->lockInAnotherProcess($key, 'write an entry');
        // after the start of the process, which would inherit the lock
        $lock = fopen($key . '/lock', 'r+');
        self::assertNotFalse($lock);
        flock($lock, LOCK_EX);
        $input->write("go\n");
        $process->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'opening'));
        // for the process to reach the lock: if it is later than that, the test passes without testing the wait
        usleep(200_000);
        (new Filesystem())->remove($key);
        fclose($lock);
        $input->close();
        $process->wait();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame(['entry', 'lock'], self::namesIn($key));
    }

    #[RequiresPhpExtension('pcntl')]
    public function testASignalDoesNotEndTheWaitForALock(): void
    {
        $key = $this->createKey('file_cache', 1, 0);
        [$process, $input] = $this->lockInAnotherProcess($key);
        // after the start of the process, which would inherit the lock
        $lock = fopen($key . '/lock', 'r+');
        self::assertNotFalse($lock);
        flock($lock, LOCK_EX);
        $input->write("go\n");
        $process->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'opening'));

        // for the process to reach the lock, and to go on: if it is later than that, the test passes without testing it
        usleep(200_000);
        $process->signal(SIGUSR1);
        usleep(200_000);
        self::assertSame("opening\n", $process->getOutput());

        fclose($lock);
        $input->close();
        $process->wait();
        self::assertSame("opening\nlocked\n", $process->getOutput());
    }

    public function testConsolidatingACacheWhoseDirectoryWasDeletedCreatesItAgain(): void
    {
        self::requireDeletableOpenFiles();

        $cache = $this->openCache();
        $cache->saveItem('a', 'item a', 'hash');
        (new Filesystem())->remove($this->keysOf('file_cache'));

        $cache->consolidate();
        $cache->saveItem('b', 'item b', 'hash');

        self::assertNull($this->openCache()->getItem('a', 'hash'));
        self::assertSame('item b', $this->openCache()->getItem('b', 'hash'));
    }

    public function testAnInterruptedDeletionLeavesACacheThatIsReadAndIsFinishedLater(): void
    {
        $cache = $this->openCache();
        $cache->saveItem('a', 'item a', 'hash');
        $cache->saveItem('b', 'item b', 'hash');
        unset($cache);
        [$key] = $this->keysOf('file_cache');
        touch($key . '/lock', $this->now - 15 * self::DAY);
        touch($key, $this->now - 15 * self::DAY);

        // no time: one file
        $this->collect(0, 0.0);

        self::assertCount(2, self::namesIn($key));
        $cache = $this->openCache(CacheMode::ReadOnly);
        $items = [$cache->getItem('a', 'hash'), $cache->getItem('b', 'hash')];
        sort($items);
        self::assertContains($items, [[null, 'item a'], [null, 'item b']]);
        unset($cache);

        $this->collect(0, 0.0);
        $this->collect(0, 0.0);

        self::assertDirectoryDoesNotExist($key);
    }

    /** The entries written after the consolidation replace those of the index */
    public function testAnInterruptedDeletionBringsNoOlderReferencesBack(): void
    {
        $config = new TestConfig();
        $config->cache_directory = $this->project;
        $cache = new FileReferenceCacheProvider($config, '');
        self::saveReferences($cache, 'old');
        $cache->consolidate();
        self::saveReferences($cache, 'new');
        unset($cache);
        [$key] = $this->keysOf('file_reference');
        touch($key . '/lock', $this->now - 15 * self::DAY);
        touch($key, $this->now - 15 * self::DAY);

        for ($files = count(self::namesIn($key)); $files > 1; --$files) {
            $this->collect(0, 0.0);
            self::assertCount($files - 1, self::namesIn($key));

            $cache = new FileReferenceCacheProvider($config, '', CacheMode::ReadOnly);
            $references = [
                $cache->getCachedFileReferences(),
                $cache->getCachedClassLikeFiles(),
                $cache->getCachedClassLikeAliases(),
                $cache->getCachedMethodDependencies(),
                $cache->getCachedMethodParamUses(),
                $cache->getCachedIssues(),
            ];
            self::assertNotContains(['old'], $references);
            unset($cache);
        }
    }

    private static function saveReferences(FileReferenceCacheProvider $cache, string $item): void
    {
        $cache->setCachedFileReferences([$item]);
        $cache->setCachedClassLikeFiles([$item]);
        $cache->setCachedClassLikeAliases([$item]);
        $cache->setCachedMethodDependencies([$item]);
        $cache->setCachedMethodParamUses([$item]);
        $cache->setCachedIssues([$item]);
    }

    public function testWhatIsNotACacheOfPsalmIsKeptInTheDirectoryOfAProject(): void
    {
        $files = [
            'plugin-laravel/' . self::keyName(1) . '/lock',
            'plugin-laravel/stubs.php',
            'opcache/' . self::keyName(1) . '/Psalm.php.bin',
            'good_run',
            'file_cache/readme',
            'file_cache/' . self::keyName(1) . 'f/lock',
            // being created
            'file_cache/' . self::keyName(2) . '/a',
        ];
        foreach ($files as $file) {
            $this->createFile($this->project . '/' . $file, 400 * self::DAY);
            touch(dirname($this->project . '/' . $file), $this->now - 400 * self::DAY);
        }

        $this->collect();
        $this->collect();

        foreach ($files as $file) {
            self::assertFileExists($this->project . '/' . $file);
        }
    }

    public function testNothingIsDeletedThroughALink(): void
    {
        $target = $this->root . '/target';
        $this->createFile($target . '/lock', 400 * self::DAY);
        $this->createFile($target . '/a', 400 * self::DAY);
        $this->createFile($target . '/' . self::keyName(1) . '/lock', 400 * self::DAY);
        touch($target . '/' . self::keyName(1), $this->now - 400 * self::DAY);
        touch($target, $this->now - 400 * self::DAY);
        $stale = $this->createProject(self::OTHER_PROJECT, 31 * self::DAY);
        mkdir($this->project . '/file_cache');
        $links = [
            $this->project . '/file_cache/' . self::keyName(1),
            $this->project . '/php-parser',
            $this->root . '/' . str_repeat('a', 16),
        ];
        foreach ([...$links, $stale . '/linked'] as $link) {
            if (DIRECTORY_SEPARATOR === '\\') {
                // a junction needs no privilege
                exec('mklink /J ' . escapeshellarg(str_replace('/', '\\', $link)) . ' '
                    . escapeshellarg(str_replace('/', '\\', $target)));
            } else {
                symlink($target, $link);
            }
            self::assertFileExists($link . '/a');
        }
        touch($stale, $this->now - 31 * self::DAY);

        $this->collectDaily(3);

        self::assertDirectoryDoesNotExist($stale);
        self::assertSame([self::keyName(1), 'a', 'lock'], self::namesIn($target));
        foreach ($links as $link) {
            self::assertFileExists($link);
            if (DIRECTORY_SEPARATOR === '\\') {
                // Filesystem::remove() fails on a junction
                rmdir($link);
            }
        }
    }

    /**
     * @return iterable<string, array{string, int, bool}>
     * @psalm-pure
     */
    public static function provideProjects(): iterable
    {
        yield 'unused for 30 days' => [self::OTHER_PROJECT, 30 * self::DAY + 1, true];
        yield 'used 30 days ago' => [self::OTHER_PROJECT, 30 * self::DAY - 60, false];
        yield 'of the language server' => [self::OTHER_PROJECT . '-s', 31 * self::DAY, true];
        yield 'of Psalm 6' => [str_repeat('0123456789', 4), 31 * self::DAY, true];
        yield 'not named by Psalm' => ['my-cache', 31 * self::DAY, false];
    }

    #[DataProvider('provideProjects')]
    public function testAProjectUnusedForAMonthIsDeletedWithThePluginData(string $name, int $age, bool $deleted): void
    {
        $project = $this->createProject($name, $age);

        // the entries, then the emptied directories in it, then its own
        $this->collect();
        $this->collect(self::DAY - 120);
        self::assertFileExists($project . '/lock');
        if (!$deleted) {
            self::assertFileExists($project . '/file_cache/' . self::keyName(1) . '/a');

            return;
        }

        $this->collect(self::DAY);
        $this->collect(2 * self::DAY);

        self::assertDirectoryDoesNotExist($project);
    }

    public function testAProjectThatAnOlderPsalmAnalysedLatelyIsKept(): void
    {
        $project = $this->createProject(self::OTHER_PROJECT, 31 * self::DAY);
        touch($project . '/good_run', $this->now - self::DAY);

        $this->collect();

        self::assertFileExists($project . '/file_cache/' . self::keyName(1) . '/a');
    }

    public function testAProjectWithoutARecordOfItsUseGetsTheWholePeriod(): void
    {
        $project = $this->createProject(self::OTHER_PROJECT, 400 * self::DAY);
        unlink($project . '/lock');
        $empty = $this->root . '/' . str_repeat('e', 16);
        mkdir($empty);

        $this->collect();
        $this->collect(30 * self::DAY);

        self::assertFileExists($project . '/file_cache/' . self::keyName(1) . '/a');
        self::assertDirectoryExists($empty);

        foreach (range(31, 33) as $day) {
            $this->collect($day * self::DAY);
        }

        self::assertDirectoryDoesNotExist($project);
        self::assertDirectoryDoesNotExist($empty);
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function provideNamesOfAnotherTool(): iterable
    {
        yield 'no lock file' => [['data']];
        yield 'a lock file' => [['data', 'lock']];
        yield 'an opcache directory' => [['data', 'opcache']];
        yield 'files named like caches' => [['data', 'file_cache', 'lock', 'php-parser']];
        yield 'a file named almost like the custom taints' => [['custom_taints.txt', 'custom_taints_x', 'lock']];
    }

    /** @param list<string> $names */
    #[DataProvider('provideNamesOfAnotherTool')]
    public function testADirectoryOfAnotherToolIsKept(array $names): void
    {
        $directory = $this->root . '/' . self::OTHER_PROJECT;
        foreach ($names as $name) {
            $this->createFile($directory . '/' . $name, 400 * self::DAY);
        }
        touch($directory, $this->now - 400 * self::DAY);

        $this->collectDaily(40);

        self::assertSame($names, self::namesIn($directory));
    }

    public function testAnEmptyDirectoryThatAnotherToolFilledIsKept(): void
    {
        $directory = $this->root . '/' . self::OTHER_PROJECT;
        mkdir($directory);
        $this->collect();
        self::assertSame(['lock'], self::namesIn($directory));
        $this->createFile($directory . '/data', 0);

        foreach (range(31, 33) as $day) {
            $this->collect($day * self::DAY);
        }

        self::assertSame(['data', 'lock'], self::namesIn($directory));
    }

    /** The custom taints tell which taints the storages in the cache hold */
    public function testTheRestOfAProjectIsKeptAsLongAsACacheInItIs(): void
    {
        $project = $this->createProject(self::OTHER_PROJECT, 31 * self::DAY);
        $key = $project . '/file_cache/' . self::keyName(1);
        // an older Psalm, which only locks this directory
        $lock = CacheGc::lock($key, LOCK_EX, true);

        $this->collectDaily(3);

        self::assertSame(['a', 'b', 'lock'], self::namesIn($key));
        self::assertFileExists($project . '/custom_taints_1');
        self::assertFileExists($project . '/plugin-laravel/stubs.php');
        self::assertFileExists($project . '/opcache/Psalm.php.bin');

        fclose($lock);
        $this->collectDaily(6);

        self::assertDirectoryDoesNotExist($project);
    }

    /** After each file: what is left still tells that the directory is a project */
    public function testAProjectWhoseDeletionIsInterruptedAgainAndAgainIsDeleted(): void
    {
        $project = $this->createProject(self::OTHER_PROJECT, 31 * self::DAY);
        unlink($project . '/good_run');
        unlink($project . '/custom_taints_1');
        touch($project, $this->now - 31 * self::DAY);

        for ($day = 0; $day < 20; ++$day) {
            $this->collect($day * self::DAY, 0.0);
        }

        self::assertDirectoryDoesNotExist($project);
    }

    /** Whether or not it has a cache on disk, as with --no-file-cache and the like */
    public function testTheProjectOfARunIsKept(): void
    {
        $project = $this->createProject(self::OTHER_PROJECT, 31 * self::DAY);
        $config = new TestConfig();
        $config->cache_directory = $project;

        $provider = new ProjectCacheProvider();
        self::assertGreaterThanOrEqual($this->now, self::modified($project . '/lock'));

        touch($project . '/lock', $this->now - 31 * self::DAY);
        $this->collect();
        self::assertSame(['a', 'b', 'lock'], self::namesIn($project . '/file_cache/' . self::keyName(1)));
        self::assertFileExists($project . '/plugin-laravel/stubs.php');

        unset($provider);
        $this->collect(self::DAY);
        self::assertSame(['lock'], self::namesIn($project . '/file_cache/' . self::keyName(1)));
    }

    /** Older versions of Psalm lock a directory without setting the time of the lock file */
    public function testADirectoryThatAnOlderPsalmWroteToLatelyIsKept(): void
    {
        $key = $this->createKey('file_cache', 1, 16 * self::DAY);
        $this->createFile($key . '/c', 0);

        $this->collect();

        self::assertSame(['a', 'b', 'c', 'lock'], self::namesIn($key));
    }

    public function testADirectoryUsedWhileTheOneBeforeItIsDeletedIsKept(): void
    {
        for ($files = 2_000; $files <= 32_000; $files *= 4) {
            $first = $this->createKey('file_cache', 1, 17 * self::DAY);
            $second = $this->createKey('file_cache', 2, 16 * self::DAY);
            for ($i = 0; $i < $files; ++$i) {
                file_put_contents($first . '/' . $i, '');
            }
            touch($first, $this->now - 17 * self::DAY);

            $script = $this->root . '/collect.php';
            file_put_contents($script, <<<'PHP'
                <?php
                require $argv[1];
                Psalm\Internal\CacheGc::run($argv[2], null, 60.0);
                PHP);
            $process = new Process([PHP_BINARY, $script, dirname(__DIR__, 2) . '/vendor/autoload.php', $this->project]);
            $process->start();
            while ($process->isRunning() && count(self::namesIn($first)) === $files + 3) {
                usleep(100);
            }
            fclose(CacheGc::lock($second, LOCK_SH, true));
            $in_time = count(self::namesIn($first)) > 1;
            $process->wait();

            if ($in_time) {
                self::assertSame(['lock'], self::namesIn($first));
                self::assertSame(['a', 'b', 'lock'], self::namesIn($second));

                return;
            }
        }

        self::markTestSkipped('The first directory is always deleted before the second one is used');
    }

    public function testNothingIsSweptWhileAnotherProcessSweeps(): void
    {
        $project = $this->createProject(self::OTHER_PROJECT, 31 * self::DAY);
        $stamp = fopen($this->root . '/psalm-gc', 'c');
        self::assertNotFalse($stamp);
        touch($this->root . '/psalm-gc', $this->now - 2 * self::DAY);
        flock($stamp, LOCK_EX);

        $this->collect();
        self::assertSame(['a', 'b', 'lock'], self::namesIn($project . '/file_cache/' . self::keyName(1)));

        fclose($stamp);
        $this->collect();
        self::assertSame(['lock'], self::namesIn($project . '/file_cache/' . self::keyName(1)));
    }

    public function testProjectsAreSweptOnceADay(): void
    {
        $this->collect();
        $project = $this->createProject(self::OTHER_PROJECT, 31 * self::DAY);

        $this->collect(self::DAY - 60);
        self::assertFileExists($project . '/file_cache/' . self::keyName(1) . '/a');

        $this->collect(self::DAY);
        self::assertSame(['lock'], self::namesIn($project . '/file_cache/' . self::keyName(1)));
    }

    public function testASweepThatRanOutOfTimeGoesOnInTheNextRun(): void
    {
        $projects = [
            $this->createProject(str_repeat('a', 16), 31 * self::DAY),
            $this->createProject(str_repeat('b', 16), 31 * self::DAY),
        ];

        // no time: one file
        $this->collect(0, 0.0);
        foreach ($projects as $project) {
            self::assertFileExists($project . '/good_run');
        }

        $this->collect();

        foreach ($projects as $project) {
            self::assertSame(['lock'], self::namesIn($project . '/file_cache/' . self::keyName(1)));
        }
    }

    public function testATimeInTheFutureIsNotKept(): void
    {
        $key = $this->createKey('file_cache', 1, -400 * self::DAY);
        $project = $this->createProject(self::OTHER_PROJECT, -400 * self::DAY);

        $this->collect();
        self::assertSame(['a', 'b', 'lock'], self::namesIn($key));
        self::assertFileExists($project . '/file_cache/' . self::keyName(1) . '/a');

        foreach (range(31, 33) as $day) {
            $this->collect($day * self::DAY);
        }

        self::assertDirectoryDoesNotExist($key);
        self::assertDirectoryDoesNotExist($project);
    }

    public function testWhatCannotBeDeletedRaisesNothing(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_getuid') && posix_getuid() === 0)) {
            self::markTestSkipped('needs a directory its owner cannot read');
        }

        $unreadable = $this->createKey('file_cache', 1, 16 * self::DAY);
        $not_writable = $this->createKey('file_cache', 2, 15 * self::DAY);
        // of another user
        $lock_not_writable = $this->createKey('file_cache', 3, 15 * self::DAY);
        $after = $this->createKey('php-parser', 1, 15 * self::DAY);
        chmod($unreadable, 0o300);
        chmod($not_writable, 0o500);
        chmod($lock_not_writable . '/lock', 0o400);

        set_error_handler(static fn(int $code, string $message): never => throw new RuntimeException($message));
        try {
            $this->collect();
            CacheGc::run($this->root . '/missing', $this->root . '/missing', 60.0);
        } finally {
            restore_error_handler();
            chmod($unreadable, 0o700);
            chmod($not_writable, 0o700);
        }

        self::assertSame(['a', 'b', 'lock'], self::namesIn($unreadable));
        self::assertSame(['a', 'b', 'lock'], self::namesIn($not_writable));
        self::assertSame(['a', 'b', 'lock'], self::namesIn($lock_not_writable));
        self::assertSame(['lock'], self::namesIn($after));
    }

    /** Runs at $later seconds from now, by default with time for everything */
    private function collect(int $later = 0, float $seconds = 60.0): void
    {
        CacheGc::run($this->project, $this->root, $seconds, $this->now + $later);
    }

    private function collectDaily(int $days): void
    {
        for ($day = 0; $day < $days; ++$day) {
            $this->collect($day * self::DAY);
        }
    }

    /** @return Cache<string> */
    private function openCache(CacheMode $mode = CacheMode::Persistent): Cache
    {
        $config = new TestConfig();
        $config->cache_directory = $this->project;
        $config->array_cache = false;

        return new Cache($config, 'file_cache', [], $mode);
    }

    /**
     * A process that locks the directory as a cache does, from the first line of the input until the input is closed
     *
     * @return array{Process, InputStream}
     */
    private function lockInAnotherProcess(string $directory, string ...$write_entry): array
    {
        $script = $this->root . '/lock.php';
        file_put_contents($script, <<<'PHP'
            <?php
            require $argv[1];
            fgets(STDIN);
            echo "opening\n";
            if (function_exists('pcntl_signal')) {
                pcntl_async_signals(true);
                pcntl_signal(SIGUSR1, static fn(): bool => true, false);
            }
            $lock = Psalm\Internal\CacheGc::lock($argv[2], LOCK_SH, true);
            if (isset($argv[3])) {
                file_put_contents($argv[2] . '/entry', 'x');
            }
            echo "locked\n";
            stream_get_contents(STDIN);
            PHP);
        $input = new InputStream();
        $process = new Process([
            PHP_BINARY,
            $script,
            dirname(__DIR__, 2) . '/vendor/autoload.php',
            $directory,
            ...array_values($write_entry),
        ]);
        $process->setInput($input);
        $process->start();

        return [$process, $input];
    }

    private function createKey(string $cache, int $number, int $age): string
    {
        $key = $this->key($cache, $number);
        $this->createFile($key . '/a', $age);
        $this->createFile($key . '/b', $age);
        $this->createFile($key . '/lock', $age);
        touch($key, $this->now - $age);

        return $key;
    }

    private function createProject(string $name, int $age): string
    {
        $project = $this->root . '/' . $name;
        foreach (['a', 'b', 'lock'] as $file) {
            $this->createFile($project . '/file_cache/' . self::keyName(1) . '/' . $file, $age);
        }
        $this->createFile($project . '/plugin-laravel/stubs.php', $age);
        $this->createFile($project . '/opcache/Psalm.php.bin', $age);
        $this->createFile($project . '/good_run', $age);
        $this->createFile($project . '/custom_taints_1', $age);
        $this->createFile($project . '/lock', $age);
        touch($project . '/file_cache/' . self::keyName(1), $this->now - $age);
        touch($project, $this->now - $age);

        return $project;
    }

    private function createFile(string $path, int $age): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, 'x');
        touch($path, $this->now - $age);
    }

    /** @psalm-capabilities read-props */
    private function key(string $cache, int $number): string
    {
        return $this->project . '/' . $cache . '/' . self::keyName($number);
    }

    /** @psalm-pure */
    private static function keyName(int $number): string
    {
        return str_repeat((string) $number, 32);
    }

    /** @return non-empty-list<string> */
    private function keysOf(string $cache): array
    {
        $keys = glob($this->project . '/' . $cache . '/*', GLOB_ONLYDIR);
        self::assertNotFalse($keys);
        self::assertNotEmpty($keys);

        return $keys;
    }

    /** @return list<string> sorted */
    private static function namesIn(string $directory): array
    {
        $names = scandir($directory);
        self::assertNotFalse($names);

        return array_values(array_diff($names, ['.', '..']));
    }

    private static function modified(string $path): int
    {
        clearstatcache(true, $path);

        return (int) filemtime($path);
    }

    private static function requireDeletableOpenFiles(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Windows may keep the name of a deleted file until its last handle is closed');
        }
    }
}
