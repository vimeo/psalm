<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Composer\Autoload\ClassLoader;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Codebase\Scanner;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\Progress\Phase;
use Psalm\Progress\Progress;
use Psalm\Storage\FileStorage;
use Psalm\Tests\Internal\Provider\HashRecordingFileProvider;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TemporaryDirectory;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;
use Psalm\Tests\fixtures\ScanHookAndAutoloadFiles\ScanHookPlugin;
use RuntimeException;

use function array_combine;
use function array_fill_keys;
use function array_slice;
use function basename;
use function define;
use function dirname;
use function file_put_contents;
use function get_include_path;
use function in_array;
use function microtime;
use function mkdir;
use function rmdir;
use function set_include_path;
use function sprintf;
use function str_contains;
use function strtolower;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const PATH_SEPARATOR;

final class ScanFromCacheTest extends TestCase
{
    public const FORKING = 'Forking process for scanning';

    private const FILES = 600;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // hack to isolate Psalm from PHPUnit cli arguments
        global $argv;
        $argv = [];
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        RuntimeCaches::clearAll();
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|write-globals
     */
    #[Override]
    public function tearDown(): void
    {
        RuntimeCaches::clearAll();

        parent::tearDown();
    }

    /**
     * @param positive-int $max_pool_size
     * @param int<0, max> $file_count
     * @param int<0, max> $uncached_count
     * @param positive-int $expected
     */
    #[DataProvider('provideScanPoolSizes')]
    public function testScanPoolSize(int $max_pool_size, int $file_count, int $uncached_count, int $expected): void
    {
        self::assertSame($expected, Scanner::getScanPoolSize($max_pool_size, $file_count, $uncached_count));
    }

    /**
     * Max pool size, files, files without a cached storage, pool size
     *
     * @return iterable<string, array{positive-int, int<0, max>, int<0, max>, positive-int}>
     * @psalm-pure
     */
    public static function provideScanPoolSizes(): iterable
    {
        yield '512 files' => [8, 512, 512, 1];
        yield '513 files' => [8, 513, 513, 3];
        yield '1024 files' => [8, 1024, 1024, 4];
        yield '1024 files, pool of 3' => [3, 1024, 1024, 3];
        yield '300 of 2699 files without a storage' => [8, 2699, 300, 2];
        yield '300 of 2700 files without a storage' => [8, 2700, 300, 1];
    }

    /**
     * Counting the files without a cached storage stops once the pool is the largest, which more of them can't change
     */
    public function testScanPoolSizeNeverShrinks(): void
    {
        foreach ([1, 2, 3, 8] as $max_pool_size) {
            foreach ([512, 513, 600, 1800, 3000] as $file_count) {
                $previous = 1;

                for ($uncached_count = 0; $uncached_count <= $file_count; ++$uncached_count) {
                    $pool_size = Scanner::getScanPoolSize($max_pool_size, $file_count, $uncached_count);

                    self::assertGreaterThanOrEqual($previous, $pool_size);
                    self::assertLessThanOrEqual($max_pool_size, $pool_size);

                    $previous = $pool_size;
                }
            }
        }
    }

    /**
     * Every file has a storage cached for other contents: the scan reads the files in path order until there are
     * enough of them for the largest pool.
     *
     * @param positive-int $scan_threads
     * @param positive-int $files
     * @param positive-int $read
     */
    #[DataProvider('provideFilesReadForThePoolSize')]
    public function testFilesAreReadUntilThePoolIsTheLargest(int $scan_threads, int $files, int $read): void
    {
        $config = $this->createConfig();
        $paths = $this->paths($files);
        $file_provider = new HashRecordingFileProvider(array_fill_keys($paths, '<?php // changed'));
        $providers = $this->providersWithStaleStorages($config, $file_provider, $paths);

        self::assertTrue($this->scanPaths($config, $providers, $scan_threads, $paths));
        self::assertSame(array_slice($paths, 0, $read), $file_provider->hashed);
    }

    /**
     * @return iterable<string, array{positive-int, positive-int, positive-int}>
     * @psalm-pure
     */
    public static function provideFilesReadForThePoolSize(): iterable
    {
        yield 'pool of 2, more than 256 files' => [2, 600, 257];
        yield 'pool of 2, more than one in nine files' => [2, 3000, 334];
        yield 'pool of 8' => [8, 1800, 1793];
    }

    /**
     * There is no cached storage to compare the contents of the files with, as in a run without a cache.
     */
    public function testNoFileIsReadWithoutACachedStorage(): void
    {
        $config = $this->createConfig();
        $paths = $this->paths(600);
        $file_provider = new HashRecordingFileProvider(array_fill_keys($paths, '<?php'));
        $providers = $this->providersFor($config, $file_provider, new FileStorageCacheProvider($config, '', CacheMode::Memory));

        self::assertTrue($this->scanPaths($config, $providers, 2, $paths));
        self::assertSame([], $file_provider->hashed);
    }

    public function testNoFileWithAStorageInMemoryIsRead(): void
    {
        $config = $this->createConfig();
        $paths = $this->paths(600);
        $file_provider = new HashRecordingFileProvider(array_fill_keys($paths, '<?php // changed'));
        $providers = $this->providersWithStaleStorages($config, $file_provider, $paths);

        foreach (array_slice($paths, 0, 300) as $path) {
            $providers->file_storage_provider->create($path);
        }

        self::assertTrue($this->scanPaths($config, $providers, 2, $paths));
        self::assertSame(array_slice($paths, 300, 257), $file_provider->hashed);
    }

    /**
     * 600 files were scanned and cached, then $changed of them changed: the scan with two threads forks only when
     * more than 256 files have no cached storage for their contents.
     *
     * @param int<0, 600> $changed
     */
    #[DataProvider('provideChangedFiles')]
    public function testScanForksForFilesWithoutACachedStorage(int $changed, bool $forks): void
    {
        [$config, $file_provider, $providers] = $this->createProviders();

        $this->registerClasses($file_provider, self::FILES, '');
        $this->scan($config, $providers, 1);
        $this->registerClasses($file_provider, $changed, ' // changed');

        if ($forks) {
            $this->expectExceptionMessage(self::FORKING);
        }

        $this->scan($config, $providers, 2);

        self::assertArrayHasKey('class599', ClassLikeStorageProvider::getAll());
    }

    /**
     * @return iterable<string, array{int<0, 600>, bool}>
     * @psalm-pure
     */
    public static function provideChangedFiles(): iterable
    {
        yield 'no file changed' => [0, false];
        yield '256 files changed' => [256, false];
        yield '257 files changed' => [257, true];
    }

    public function testFileStorageInMemoryIsCached(): void
    {
        $file_provider = new HashRecordingFileProvider([]);
        $provider = new FileStorageProvider();
        $provider->create('/src/A.php');

        self::assertTrue($provider->isCached('/src/A.php', $file_provider));
        self::assertTrue($provider->isCached('/SRC/a.php', $file_provider));
        self::assertFalse($provider->isCached('/src/B.php', $file_provider));
        self::assertSame([], $file_provider->hashed);
    }

    public function testFileWithoutACachedStorageIsNotRead(): void
    {
        $cache = new FileStorageCacheProvider(new TestConfig(), '', CacheMode::Memory);
        $cache->writeToCache(new FileStorage('/src/A.php'), 'old');
        $file_provider = new HashRecordingFileProvider(['/src/B.php' => 'new']);

        self::assertFalse((new FileStorageProvider($cache))->isCached('/src/B.php', $file_provider));
        self::assertSame([], $file_provider->hashed);
    }

    public function testFileStorageCachedForTheContents(): void
    {
        $cache = new FileStorageCacheProvider(new TestConfig(), '', CacheMode::Memory);
        $cache->writeToCache(new FileStorage('/src/A.php'), 'old');
        $provider = new FileStorageProvider($cache);
        $file_provider = new HashRecordingFileProvider(['/SRC/a.php' => 'old', '/src/A.php' => 'new']);

        self::assertTrue($provider->isCached('/SRC/a.php', $file_provider));
        self::assertFalse($provider->isCached('/src/A.php', $file_provider));
        self::assertSame(['/SRC/a.php', '/src/A.php'], $file_provider->hashed);
    }

    /**
     * An autoload file makes Psalm reflect the native class before the cached polyfill is scanned.
     */
    public function testCachedPolyfillOfANativeClass(): void
    {
        [$config, $file_provider, $providers] = $this->createProviders();
        $file_provider->registerFile(
            $this->srcPath('JsonException.php'),
            '<?php class JsonException extends Exception { public const POLYFILL = 1; }',
        );

        self::assertSame([], $this->analyze($config, $providers));
        self::assertSame(
            ['JsonException.php:DuplicateClass'],
            $this->analyze($this->createConfig('autoloader_names_native_class.php'), $providers),
        );
    }

    /**
     * PHP has the function, whichever version the code is analyzed for: the polyfill doesn't replace its signature.
     */
    public function testCachedPolyfillOfANativeFunction(): void
    {
        [$config, $file_provider, $providers] = $this->createProviders();
        $file_provider->registerFile(
            $this->srcPath('polyfill.php'),
            '<?php function ctype_alpha(string $text): string { return $text; }',
        );
        $file_provider->registerFile(
            $this->srcPath('usage.php'),
            '<?php function is_word(string $text): bool { return ctype_alpha($text); }',
        );

        self::assertSame([], $this->analyze($config, $providers, 'polyfill.php'), 'cold');
        self::assertSame([], $this->analyze($config, $providers, 'polyfill.php'), 'warm');
    }

    /**
     * The file of a class that a stub names is scanned with the stubs, which fill again the storages the cache has.
     * The taint analysis knows the value of a constant that is declared once: ENT_QUOTES escapes the quotes
     */
    public function testFlagsOfAConstantDeclaredInACachedFileThatAStubReaches(): void
    {
        $library_path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-cached-library-', true) . '.php';
        file_put_contents(
            $library_path,
            '<?php namespace PsalmTestCachedLibrary; const FLAGS = ENT_QUOTES; final class Escaper {}',
        );

        try {
            [$config, $file_provider, $providers] = $this->createProviders();
            $file_provider->registerFile(
                $this->srcPath('usage.php'),
                '<?php
                $title = (string) filter_input(INPUT_GET, "title");
                echo "<a title=\'" . htmlspecialchars($title, \PsalmTestCachedLibrary\FLAGS) . "\'>";',
            );
            $stub_path = $config->base_dir . DIRECTORY_SEPARATOR . 'factory.phpstub';
            $file_provider->registerFile(
                $stub_path,
                '<?php final class Factory { public static function create(): PsalmTestCachedLibrary\Escaper {} }',
            );
            $config->addStubFile($stub_path);
            $loader = new ClassLoader();
            $loader->addClassMap(['PsalmTestCachedLibrary\Escaper' => $library_path]);
            $config->setComposerClassLoader([$loader]);

            self::assertSame([], $this->analyze($config, $providers, taint: true), 'cold');
            self::assertSame([], $this->analyze($config, $providers, taint: true), 'warm');
        } finally {
            unlink($library_path);
        }
    }

    /**
     * Nothing but the string names the class, which only Composer finds
     */
    #[DataProvider('provideClassesNamedByAString')]
    public function testClassThatOnlyAStringNames(string $code): void
    {
        $library_path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-cached-library-', true) . '.php';
        file_put_contents(
            $library_path,
            '<?php namespace PsalmTestCachedLibrary;
            final class Named { public static function f(int $i): int { return $i; } }',
        );

        try {
            [$config, $file_provider, $providers] = $this->createProviders();
            $file_provider->registerFile($this->srcPath('usage.php'), $code);
            $loader = new ClassLoader();
            $loader->addClassMap(['PsalmTestCachedLibrary\Named' => $library_path]);
            $config->setComposerClassLoader([$loader]);

            $issues = $this->analyze($config, $providers);
            self::assertNotContains('usage.php:UndefinedClass', $issues);
            self::assertSame($issues, $this->analyze($config, $providers));
        } finally {
            unlink($library_path);
        }
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideClassesNamedByAString(): iterable
    {
        yield 'is_a' => [
            '<?php
            function f(object $o): bool { return is_a($o, "\PsalmTestCachedLibrary\Named"); }',
        ];
        yield 'callback' => [
            '<?php
            /** @return list<int> */
            function f(): array { return array_map("PsalmTestCachedLibrary\Named::f", [1, 2]); }',
        ];
    }

    /**
     * A file the autoloader ran gives an old name with class_alias() in a loop, which a scan can't follow, and declares
     * it under `if (false)` to deprecate it: the alias wins over the declaration, also when the file comes from the cache
     */
    public function testCachedFileGivingANameInALoopKeepsTheAliasOverItsDeclarationThatNeverRuns(): void
    {
        $aliases_path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-cached-loop-alias-', true) . '.php';
        file_put_contents($aliases_path, '<?php
            namespace PsalmTestCachedLoopAliasLib;
            class Client {}
            foreach ([Client::class => "PsalmTestCachedLoopAliasLib\\OldClient"] as $class => $alias) {
                class_alias($class, $alias);
            }
            if (false) {
                /** @deprecated */
                class OldClient extends Client {}
            }');

        try {
            /** @psalm-suppress UnresolvableInclude */
            require_once $aliases_path;

            [$config, $file_provider, $providers] = $this->createProviders();
            $file_provider->registerFile(
                $this->srcPath('usage.php'),
                '<?php
                function old(PsalmTestCachedLoopAliasLib\Client $c): PsalmTestCachedLoopAliasLib\OldClient {
                    return $c;
                }',
            );

            self::assertSame(
                ['usage.php:DeprecatedClass'],
                $this->analyze($config, $providers, autoloaded_file_path: $aliases_path),
                'cold',
            );
            self::assertSame(
                ['usage.php:DeprecatedClass'],
                $this->analyze($config, $providers, autoloaded_file_path: $aliases_path),
                'warm',
            );
        } finally {
            unlink($aliases_path);
        }
    }

    /**
     * The plugin is not called for a class that comes from the cache
     */
    public function testClassThatAPluginQueuesForACachedFile(): void
    {
        $plugin = new class implements AfterClassLikeVisitInterface {
            #[Override]
            public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
            {
                if ($event->getStorage()->name === 'Services') {
                    $event->getCodebase()->queueClassLikeForScanning('\\' . ScanHookPlugin::class);
                }
            }
        };
        [, $file_provider, $providers] = $this->createProviders();
        $file_provider->registerFile($this->srcPath('Services.php'), '<?php class Services {}');
        $file_provider->registerFile($this->srcPath('Other.php'), '<?php class Other {}');

        foreach (['cold', 'warm'] as $run) {
            $config = $this->createConfig();
            $config->eventDispatcher->registerClass($plugin::class);
            self::assertSame([], $this->analyze($config, $providers), $run);
            self::assertArrayHasKey(strtolower(ScanHookPlugin::class), ClassLikeStorageProvider::getAll(), $run);
            // it is no reference of the code: that would make the functions of its file known to this one
            self::assertSame(
                [],
                $providers->file_storage_provider->get($this->srcPath('Services.php'))->referenced_classlikes,
                $run,
            );
            self::assertSame(
                [],
                $providers->file_storage_provider->get($this->srcPath('Other.php'))->classlikes_queued_by_plugins,
                $run,
            );
        }
    }

    public function testIncludedFileCreatedSinceTheIncludeWasScanned(): void
    {
        [$config, $file_provider, $providers] = $this->createProviders();

        $file_provider->registerFile($this->srcPath('main.php'), '<?php require __DIR__ . "/lib.php"; greet();');
        self::assertSame(
            ['main.php:MissingFile', 'main.php:UndefinedFunction'],
            $this->analyze($config, $providers),
        );

        $file_provider->registerFile($this->srcPath('lib.php'), '<?php function greet(): void {}');
        self::assertSame([], $this->analyze($config, $providers));
    }

    /**
     * @param string $path of the include in main.php
     * @param callable(string): void $select makes the path name the lib.php of the directory
     */
    #[DataProvider('provideIncludePathsOfTheProcess')]
    public function testIncludePathThatTheProcessChangesSinceTheIncludeWasScanned(string $path, callable $select): void
    {
        $include_path = get_include_path();
        $dir = TemporaryDirectory::create('psalm-include-path-');
        mkdir($dir . '/first');
        mkdir($dir . '/second');
        file_put_contents($dir . '/first/lib.php', '<?php function greet(string $name): void {}');
        file_put_contents($dir . '/second/lib.php', '<?php function greet(int $times): void {}');

        [$config, $file_provider, $providers] = $this->createProviders();
        $main = $this->srcPath('main.php');
        $contents = '<?php require ' . $path . '; greet("Bob");';
        $file_provider->registerFile($main, $contents);

        try {
            foreach (['first' => false, 'second' => true] as $name => $reported) {
                $select($dir . '/' . $name);

                foreach (['changed', 'unchanged'] as $run) {
                    self::assertSame(
                        $reported,
                        in_array('main.php:InvalidScalarArgument', $this->analyze($config, $providers), true),
                        $name . ' ' . $run,
                    );
                }

                RuntimeCaches::clearAll();
                self::assertTrue($providers->file_storage_provider->has($main, $contents));
            }
        } finally {
            set_include_path($include_path);
            unset($GLOBALS['psalm_test_lib_dir']);
            self::removeLibDirectories($dir);
        }
    }

    /**
     * @return iterable<string, array{string, callable(string): void}>
     */
    public static function provideIncludePathsOfTheProcess(): iterable
    {
        $set_global = static function (string $dir): void {
            $GLOBALS['psalm_test_lib_dir'] = $dir;
        };

        yield 'global' => ['$GLOBALS["psalm_test_lib_dir"] . "/lib.php"', $set_global];
        yield 'dirname' => ['dirname($GLOBALS["psalm_test_lib_dir"] . "/file") . "/lib.php"', $set_global];
        yield 'ternary' => ['rand(0, 1) ? __FILE__ : $GLOBALS["psalm_test_lib_dir"] . "/lib.php"', $set_global];
        yield 'include_path' => [
            '"lib.php"',
            static function (string $dir): void {
                set_include_path($dir);
            },
        ];
    }

    public function testFileCreatedEarlierInTheIncludePathSinceTheIncludeWasScanned(): void
    {
        $include_path = get_include_path();
        $dir = TemporaryDirectory::create('psalm-include-path-');
        mkdir($dir . '/first');
        mkdir($dir . '/second');
        file_put_contents($dir . '/second/lib.php', '<?php function greet(string $name): void {}');

        [$config, $file_provider, $providers] = $this->createProviders();
        $file_provider->registerFile($this->srcPath('main.php'), '<?php require "lib.php"; greet("Bob");');

        try {
            set_include_path($dir . '/first' . PATH_SEPARATOR . $dir . '/second');
            self::assertSame([], $this->analyze($config, $providers));

            file_put_contents($dir . '/first/lib.php', '<?php function greet(int $times): void {}');
            self::assertSame(['main.php:InvalidScalarArgument'], $this->analyze($config, $providers));
        } finally {
            set_include_path($include_path);
            self::removeLibDirectories($dir);
        }
    }

    private static function removeLibDirectories(string $dir): void
    {
        foreach (['/first', '/second'] as $name) {
            @unlink($dir . $name . '/lib.php');
            rmdir($dir . $name);
        }

        rmdir($dir);
    }

    public function testConstantOfAnIncludePathDefinedSinceTheIncludeWasScanned(): void
    {
        [$config, $file_provider, $providers] = $this->createProviders();
        $constant = 'PSALM_TEST_LATER_DEFINED_DIR';
        $file_provider->registerFile($this->srcPath('main.php'), '<?php require ' . $constant . ' . "/lib.php"; greet();');
        $file_provider->registerFile($this->srcPath('lib.php'), '<?php function greet(): void {}');
        $this->analyze($config, $providers);

        define($constant, dirname($this->srcPath('lib.php')));
        $config->collectPredefinedConstants();
        self::assertSame([], $this->analyze($config, $providers));
    }

    /**
     * The first file includes the second, which only includes the file the global names
     */
    public function testOnlyIncludesFollowTheProcess(): void
    {
        [$config, $file_provider, $providers] = $this->createProviders();
        $main = $this->srcPath('main.php');
        $contents = '<?php require $GLOBALS["psalm_test_lib_dir"] . "/lib.php";';
        $file_provider->registerFile($main, $contents);

        try {
            foreach (['first', 'second'] as $name) {
                $dir = $this->srcPath($name);
                $file_provider->registerFile($dir . DIRECTORY_SEPARATOR . 'lib.php', '<?php');
                $GLOBALS['psalm_test_lib_dir'] = $dir;
                $this->analyze($config, $providers);
                self::assertSame(
                    [$dir . DIRECTORY_SEPARATOR . 'lib.php'],
                    $providers->file_storage_provider->get($main)->only_includes,
                );
            }
        } finally {
            unset($GLOBALS['psalm_test_lib_dir']);
        }
    }

    public function testClassDeclaredByAnotherFileSinceTheStorageWasCached(): void
    {
        [$config, $file_provider, $providers] = $this->createProviders();

        $file_provider->registerFile($this->srcPath('B.php'), '<?php class Foo {}');
        self::assertSame([], $this->analyze($config, $providers));

        $file_provider->registerFile($this->srcPath('A.php'), '<?php class Foo {}');
        self::assertSame(['B.php:DuplicateClass'], $this->analyze($config, $providers));
    }

    public function testGuardedClassWhoseOtherDeclarationIsGoneSinceTheGuardWasScanned(): void
    {
        [$config, $file_provider, $providers] = $this->createProviders();
        $loader = new ClassLoader();
        $loader->addClassMap(['Mailer' => $this->srcPath('Mailer.php')]);

        $file_provider->registerFile($this->srcPath('Mailer.php'), '<?php class Mailer {}');
        $file_provider->registerFile(
            $this->srcPath('fallback.php'),
            '<?php if (!class_exists(Mailer::class)) { class Mailer {} }',
        );
        $file_provider->registerFile($this->srcPath('usage.php'), '<?php new Mailer();');

        $config->setComposerClassLoader([$loader]);
        self::assertSame([], $this->analyze($config, $providers));

        $file_provider->deleteFile($this->srcPath('Mailer.php'));
        $config->setComposerClassLoader([new ClassLoader()]);
        self::assertSame([], $this->analyze($config, $providers));
    }

    public function testGuardOnAClassConstantOfAFileThatChanges(): void
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-cached-guard-', true) . '.php';
        $loader = new ClassLoader();
        $loader->addClassMap(['Mailer' => $path]);

        [$config, $file_provider, $providers] = $this->createProviders();
        $config->setComposerClassLoader([$loader]);
        $file_provider->registerFile(
            $this->srcPath('guard.php'),
            '<?php
            if (defined("Mailer::HTML")) {
                class Message { public function html(): void {} }
            } else {
                class Message {}
            }',
        );
        $file_provider->registerFile($this->srcPath('usage.php'), '<?php (new Message())->html();');

        try {
            file_put_contents($path, '<?php class Mailer { public const HTML = 1; }');
            self::assertSame([], $this->analyze($config, $providers));

            file_put_contents($path, '<?php class Mailer {}');
            self::assertSame(['usage.php:UndefinedMethod'], $this->analyze($config, $providers));
        } finally {
            unlink($path);
        }
    }

    public function testGuardOnAClassThatAppearsAndDisappears(): void
    {
        [$config, $file_provider, $providers] = $this->createProviders();
        $loader = new ClassLoader();
        $loader->addClassMap(['OptionalDependency' => $this->srcPath('OptionalDependency.php')]);

        $file_provider->registerFile(
            $this->srcPath('adapter.php'),
            '<?php
            if (class_exists(OptionalDependency::class)) {
                class Adapter { public function send(): void {} }
            } else {
                class Adapter {}
            }',
        );
        $file_provider->registerFile($this->srcPath('usage.php'), '<?php (new Adapter())->send();');

        $config->setComposerClassLoader([new ClassLoader()]);
        self::assertSame(['usage.php:UndefinedMethod'], $this->analyze($config, $providers));

        $file_provider->registerFile($this->srcPath('OptionalDependency.php'), '<?php class OptionalDependency {}');
        $config->setComposerClassLoader([$loader]);
        self::assertSame([], $this->analyze($config, $providers));

        $file_provider->deleteFile($this->srcPath('OptionalDependency.php'));
        $config->setComposerClassLoader([new ClassLoader()]);
        self::assertSame(['usage.php:UndefinedMethod'], $this->analyze($config, $providers));
    }

    public function testGuardedClassDeclaredInAnotherFileSinceTheGuardWasScanned(): void
    {
        [$config, $file_provider, $providers] = $this->createProviders();
        $file_provider->registerFile(
            $this->srcPath('Fallback.php'),
            '<?php if (!class_exists(Mailer::class)) { class Mailer {} }',
        );

        $loader = new ClassLoader();
        $loader->addClassMap(['Mailer' => $this->srcPath('Fallback.php')]);
        $config->setComposerClassLoader([$loader]);
        self::assertSame([], $this->analyze($config, $providers));

        $file_provider->registerFile($this->srcPath('Mailer.php'), '<?php class Mailer {}');
        $loader = new ClassLoader();
        $loader->addClassMap(['Mailer' => $this->srcPath('Mailer.php')]);
        $config->setComposerClassLoader([$loader]);
        self::assertSame([], $this->analyze($config, $providers));
    }

    public function testGuardOnAClassConstantOfAFileThatAppearsAndDisappears(): void
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-cached-guard-', true) . '.php';
        $loader = new ClassLoader();
        $loader->addClassMap(['Mailer' => $path]);

        [$config, $file_provider, $providers] = $this->createProviders();
        $file_provider->registerFile(
            $this->srcPath('guard.php'),
            '<?php if (defined("Mailer::HTML")) { class HtmlMessage {} }',
        );
        $file_provider->registerFile($this->srcPath('usage.php'), '<?php new HtmlMessage();');

        try {
            // without a file, whether Mailer has the constant is unknown
            $config->setComposerClassLoader([new ClassLoader()]);
            self::assertSame([], $this->analyze($config, $providers));

            file_put_contents($path, '<?php class Mailer {}');
            $config->setComposerClassLoader([$loader]);
            self::assertSame(['usage.php:UndefinedClass'], $this->analyze($config, $providers));

            $config->setComposerClassLoader([new ClassLoader()]);
            self::assertSame([], $this->analyze($config, $providers));
        } finally {
            unlink($path);
        }
    }

    public function testGuardedClassConstantDeclaredInAnotherFileSinceTheGuardWasScanned(): void
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-cached-guard-', true) . '.php';

        [$config, $file_provider, $providers] = $this->createProviders();
        $file_provider->registerFile(
            $this->srcPath('fallback.php'),
            '<?php
            if (!defined("Mailer::HTML")) {
                class Mailer { public const HTML = 1; }
                class Message {}
            }',
        );
        $file_provider->registerFile($this->srcPath('usage.php'), '<?php new Message();');

        $loader = new ClassLoader();
        $loader->addClassMap(['Mailer' => $this->srcPath('fallback.php')]);
        $config->setComposerClassLoader([$loader]);
        self::assertSame([], $this->analyze($config, $providers));

        try {
            file_put_contents($path, '<?php class Mailer { public const HTML = 1; }');
            $loader = new ClassLoader();
            $loader->addClassMap(['Mailer' => $path]);
            $config->setComposerClassLoader([$loader]);
            self::assertSame(['usage.php:UndefinedClass'], $this->analyze($config, $providers));
        } finally {
            unlink($path);
        }
    }

    #[DataProvider('provideGuards')]
    public function testFileIsCachedWhenItsGuardAsksForNoClassOfAnotherFile(string $guard, bool $is_cached): void
    {
        [$config, $file_provider, $providers] = $this->createProviders();
        $contents = '<?php if (' . $guard . ') { class Adapter {} }';
        $file_provider->registerFile($this->srcPath('adapter.php'), $contents);

        self::assertSame([], $this->analyze($config, $providers));
        self::assertSame(
            $is_cached,
            $providers->file_storage_provider->cache?->hasEntry($this->srcPath('adapter.php'), $file_provider),
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     * @psalm-pure
     */
    public static function provideGuards(): iterable
    {
        yield 'native class' => ['class_exists(ArrayObject::class)', true];
        yield 'class of the project' => ['!class_exists(Foo::class)', false];
        yield '&& decided by its left side' => ['PHP_VERSION_ID < 80000 && !class_exists(Foo::class)', true];
        yield '&& decided by the class' => ['PHP_VERSION_ID >= 80000 && !class_exists(Foo::class)', false];
        yield '|| decided by its left side' => ['PHP_VERSION_ID >= 80000 || class_exists(Foo::class)', true];
        yield '|| decided by the class' => ['PHP_VERSION_ID < 80000 || class_exists(Foo::class)', false];
    }

    /**
     * @param positive-int $scan_threads
     * @param list<string> $paths
     * @return bool whether the scan forked
     */
    private function scanPaths(Config $config, Providers $providers, int $scan_threads, array $paths): bool
    {
        $codebase = (new ProjectAnalyzer($config, $providers, scanThreads: $scan_threads, progress: self::endAtFork()))
            ->getCodebase();

        $codebase->scanner->addFilesToDeepScan(array_combine($paths, $paths));

        try {
            $codebase->scanFiles($scan_threads);
        } catch (RuntimeException $e) {
            if (!str_contains($e->getMessage(), self::FORKING)) {
                throw $e;
            }

            return true;
        }

        return false;
    }

    /**
     * @param int<0, max> $count
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private function paths(int $count): array
    {
        $paths = [];

        for ($i = 0; $i < $count; ++$i) {
            $paths[] = $this->srcPath(sprintf('File%04d.php', $i));
        }

        return $paths;
    }

    /**
     * Providers with a storage of each of the files cached for other contents than theirs
     *
     * @param list<string> $paths
     */
    private function providersWithStaleStorages(Config $config, FileProvider $file_provider, array $paths): Providers
    {
        $cache = new FileStorageCacheProvider($config, '', CacheMode::Memory);

        foreach ($paths as $path) {
            $cache->writeToCache(new FileStorage($path), '<?php');
        }

        return $this->providersFor($config, $file_provider, $cache);
    }

    /**
     * @param positive-int $scan_threads
     */
    private function scan(Config $config, Providers $providers, int $scan_threads): void
    {
        RuntimeCaches::clearAll();

        $codebase = (new ProjectAnalyzer($config, $providers, scanThreads: $scan_threads, progress: self::endAtFork()))
            ->getCodebase();

        $paths = [];

        for ($i = 0; $i < self::FILES; ++$i) {
            $path = $this->srcPath('Class' . $i . '.php');
            $paths[$path] = $path;
        }

        $codebase->scanner->addFilesToDeepScan($paths);
        $codebase->scanFiles($scan_threads);
    }

    /**
     * Ends the run where the scan would fork, as the test can't
     *
     * @psalm-pure
     */
    private static function endAtFork(): Progress
    {
        return new class extends Progress {
            /**
             * @psalm-pure
             */
            #[Override]
            public function debug(string $message): void
            {
                if (str_contains($message, ScanFromCacheTest::FORKING)) {
                    throw new RuntimeException($message);
                }
            }

            /**
             * @psalm-mutation-free
             */
            #[Override]
            public function startPhase(Phase $phase, int $threads = 1): void
            {
            }

            /**
             * @psalm-mutation-free
             */
            #[Override]
            public function expand(int $number_of_tasks): void
            {
            }

            /**
             * @psalm-mutation-free
             */
            #[Override]
            public function taskDone(int $level): void
            {
            }

            /**
             * @psalm-mutation-free
             */
            #[Override]
            public function finish(): void
            {
            }

            /**
             * @psalm-mutation-free
             */
            #[Override]
            public function alterFileDone(string $file_name): void
            {
            }
        };
    }

    private function registerClasses(FakeFileProvider $file_provider, int $count, string $suffix): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $file_provider->registerFile(
                $this->srcPath('Class' . $i . '.php'),
                '<?php class Class' . $i . ' {}' . $suffix,
            );
        }
    }

    /** @psalm-pure */
    private function srcPath(string $name): string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR
            . $name;
    }

    private function createConfig(?string $autoloader = null): Config
    {
        $config = Config::loadFromXML(
            __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir',
            '<?xml version="1.0"?>'
            . '<psalm' . ($autoloader !== null ? ' autoloader="' . $autoloader . '"' : '') . '>'
            . '<projectFiles><directory name="src" /></projectFiles>'
            . '<issueHandlers>'
            . '<MissingClassConstType errorLevel="suppress" />'
            . '<ClassMustBeFinal errorLevel="suppress" />'
            . '</issueHandlers>'
            . '</psalm>',
        );
        $config->setIncludeCollector(new IncludeCollector());

        return $config;
    }

    /**
     * @return array{Config, FakeFileProvider, Providers}
     */
    private function createProviders(): array
    {
        $config = $this->createConfig();
        $file_provider = new FakeFileProvider();

        return [
            $config,
            $file_provider,
            $this->providersFor($config, $file_provider, new FileStorageCacheProvider($config, '', CacheMode::Memory)),
        ];
    }

    private function providersFor(
        Config $config,
        FileProvider $file_provider,
        FileStorageCacheProvider $file_storage_cache,
    ): Providers {
        return new Providers(
            $file_provider,
            new ParserCacheProvider($config, CacheMode::Memory),
            $file_storage_cache,
            new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory),
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        );
    }

    /**
     * @param ?string $autoloaded_file the name in `src` of a file Composer loads
     * @param ?string $autoloaded_file_path the path of a file Composer loads, elsewhere
     * @return list<string> `file:type` of the issues
     */
    private function analyze(
        Config $config,
        Providers $providers,
        ?string $autoloaded_file = null,
        ?string $autoloaded_file_path = null,
        bool $taint = false,
    ): array {
        RuntimeCaches::clearAll();
        IssueBuffer::clear();

        $project_analyzer = new ProjectAnalyzer($config, $providers);
        if ($taint) {
            $project_analyzer->trackTaintedInputs();
        }
        $file_path = $autoloaded_file !== null ? $this->srcPath($autoloaded_file) : $autoloaded_file_path;
        if ($file_path !== null) {
            $project_analyzer->getCodebase()->scanAutoloadedFiles([$file_path => $file_path]);
        }
        $project_analyzer->check($config->base_dir);
        $project_analyzer->finish(microtime(true), PSALM_VERSION);

        $issues = [];

        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issues[] = basename($issue->file_path) . ':' . $issue->type;
            }
        }

        return $issues;
    }
}
