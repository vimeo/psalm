<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Cli\ProjectBootstrap;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Mcp\Session;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;

use function file_put_contents;
use function is_file;
use function microtime;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function time;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

/**
 * The scan records the string starts of the taint analysis (see StringStartScanner) only when the taint analysis runs
 */
final class StringStartsScanTest extends TestCase
{
    private const CODE = <<<'PHP'
        <?php
        final class Lock
        {
            public function key(string $id): string
            {
                return "lock_$id";
            }
        }

        function lockKey(string $id): string
        {
            return "lock_$id";
        }
        PHP;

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

    public function testNotRecordedWithoutTaintAnalysis(): void
    {
        $config = $this->createConfig(false);

        $providers = $this->analyze($config, false);

        self::assertSame([], $providers->classlike_storage_provider->get('lock')->details?->string_starts ?? []);
        self::assertNull($this->getFunctionStart($config, $providers));
    }

    public function testRecordedWithTaintAnalysis(): void
    {
        $config = $this->createConfig(true);

        $providers = $this->analyze($config, false);

        self::assertSame(['m:key'], $this->getKeys($providers));
        self::assertSame("Llock_\0M", $this->getFunctionStart($config, $providers));
    }

    public function testRecordedWhenTaintAnalysisTrackedWithoutConfig(): void
    {
        $config = $this->createConfig(false);

        $providers = $this->analyze($config, true);

        self::assertSame(['m:key'], $this->getKeys($providers));
        self::assertSame("Llock_\0M", $this->getFunctionStart($config, $providers));
    }

    /**
     * A run with the taint analysis doesn't reuse the storages a run without it cached
     */
    public function testCacheOfRunWithoutTaintAnalysisNotReused(): void
    {
        $cache_directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-string-starts-', true);
        $without_taint = $this->createConfig(false);
        $without_taint->cache_directory = $cache_directory;
        $with_taint = $this->createConfig(true);
        $with_taint->cache_directory = $cache_directory;
        $path = $this->getFilePath($without_taint);

        $classes = null;
        $files = null;
        try {
            $classes = new ClassLikeStorageCacheProvider($without_taint, '');
            $files = new FileStorageCacheProvider($without_taint, '');
            $classes->writeToCache(new ClassLikeStorage('Lock'), $path, self::CODE);
            $files->writeToCache(new FileStorage($path), self::CODE);
            unset($classes, $files);

            $classes = new ClassLikeStorageCacheProvider($with_taint, '');
            $files = new FileStorageCacheProvider($with_taint, '');
            self::assertNull($classes->getLatestFromCache('lock', $path, self::CODE));
            self::assertNull($files->getLatestFromCache($path, self::CODE));
            unset($classes, $files);

            $classes = new ClassLikeStorageCacheProvider($without_taint, '');
            $files = new FileStorageCacheProvider($without_taint, '');
            self::assertInstanceOf(ClassLikeStorage::class, $classes->getLatestFromCache('lock', $path, self::CODE));
            self::assertInstanceOf(FileStorage::class, $files->getLatestFromCache($path, self::CODE));
        } finally {
            unset($classes, $files);
            Config::removeCacheDirectory($cache_directory);
        }
    }

    /**
     * The storage caches are keyed on the config: tracking the taint analysis it doesn't run leaves them out
     */
    public function testStorageCachesNotUsedWhenTaintAnalysisTrackedWithoutConfig(): void
    {
        $providers = $this->createProviders($this->createConfig(false), true);

        self::assertNull($providers->file_storage_provider->cache);
        self::assertNull($providers->classlike_storage_provider->cache);
    }

    public function testStorageCachesUsedWhenTaintAnalysisTrackedWithConfig(): void
    {
        $providers = $this->createProviders($this->createConfig(true), true);

        self::assertInstanceOf(FileStorageCacheProvider::class, $providers->file_storage_provider->cache);
        self::assertInstanceOf(ClassLikeStorageCacheProvider::class, $providers->classlike_storage_provider->cache);
    }

    public function testCliTaintAnalysisOptionSetsTheConfigBeforeTheCaches(): void
    {
        $config = $this->createConfig(false);

        ProjectBootstrap::initProviders(['taint-analysis' => false], $config, $config->base_dir);

        self::assertTrue($config->run_taint_analysis);
    }

    public function testConfigKeptWithoutCliTaintAnalysisOption(): void
    {
        $config = $this->createConfig(false);

        ProjectBootstrap::initProviders([], $config, $config->base_dir);

        self::assertFalse($config->run_taint_analysis);
    }

    public function testRunWithoutCacheKeepsNoReferenceCache(): void
    {
        $config = $this->createConfig(false);
        $config->cache_directory = null;

        $providers = ProjectBootstrap::initProviders([], $config, $config->base_dir);

        self::assertNull($providers->file_reference_provider->cache);
        self::assertInstanceOf(ParserCacheProvider::class, $providers->statements_provider->parser_cache_provider);
    }

    public function testRunWithoutReferenceCacheKeepsNone(): void
    {
        $config = $this->createConfig(false);

        $providers = ProjectBootstrap::initProviders(
            ['no-file-cache' => false, 'no-reflection-cache' => false, 'no-reference-cache' => false],
            $config,
            $config->base_dir,
        );

        self::assertNull($providers->file_reference_provider->cache);
        self::assertInstanceOf(ParserCacheProvider::class, $providers->statements_provider->parser_cache_provider);
    }

    /**
     * psalm_trace runs the taint analysis that the config doesn't
     */
    public function testMcpTraceUsesStringStartsWithoutTaintAnalysisInConfig(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-string-starts-mcp-', true);
        mkdir($dir . DIRECTORY_SEPARATOR . 'src', 0777, true);
        $file_path = $dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'store.php';

        try {
            file_put_contents($file_path, <<<'CODE'
                <?php
                /** @psalm-flow ($value) -> Store::$data[$key] */
                function store_set(string $key, string $value): void {}

                /** @psalm-flow Store::$data[$key] -> return */
                function store_get(string $key): string { return ""; }

                function data_key(string $id): string {
                    return "data_" . $id;
                }

                store_set("other", (string) $_GET["x"]);

                function read(string $id): void {
                    echo store_get(data_key($id));
                }

                echo store_get("other");
                CODE);

            $config = Config::loadFromXML(
                $dir,
                '<?xml version="1.0"?>
                <psalm runTaintAnalysis="false">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            );
            $config->setIncludeCollector(new IncludeCollector());

            $trace = Session::create($config, $dir, [], [], time(), 1, 1)->trace(null, null, ['TaintedHtml']);

            self::assertStringContainsString('store.php:18', $trace);
            self::assertStringNotContainsString('store.php:15', $trace);
        } finally {
            if (is_file($file_path)) {
                unlink($file_path);
            }
            @rmdir($dir . DIRECTORY_SEPARATOR . 'src');
            @rmdir($dir);
        }
    }

    private function createConfig(bool $run_taint_analysis): Config
    {
        $config = Config::loadFromXML(
            __DIR__ . DIRECTORY_SEPARATOR . 'test_base_dir',
            '<?xml version="1.0"?>
            <psalm runTaintAnalysis="' . ($run_taint_analysis ? 'true' : 'false') . '">
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
            </psalm>',
        );
        $config->setIncludeCollector(new IncludeCollector());

        return $config;
    }

    private function analyze(Config $config, bool $track_tainted_inputs): Providers
    {
        $providers = $this->createProviders($config, $track_tainted_inputs);
        ProjectAnalyzer::getInstance()->check($config->base_dir);
        ProjectAnalyzer::getInstance()->finish(microtime(true), PSALM_VERSION);

        return $providers;
    }

    private function createProviders(Config $config, bool $track_tainted_inputs): Providers
    {
        RuntimeCaches::clearAll();

        $file_provider = new FakeFileProvider();
        $file_provider->registerFile($this->getFilePath($config), self::CODE);

        $providers = new Providers(
            $file_provider,
            new ParserCacheProvider($config, CacheMode::Memory),
            new FileStorageCacheProvider($config, '', CacheMode::Memory),
            new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory),
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        );

        $project_analyzer = new ProjectAnalyzer($config, $providers);
        if ($track_tainted_inputs) {
            $project_analyzer->trackTaintedInputs();
        }

        return $providers;
    }

    /**
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private function getKeys(Providers $providers): array
    {
        $keys = [];
        foreach ($providers->classlike_storage_provider->get('lock')->details?->string_starts ?? [] as $key => $_) {
            $keys[] = $key;
        }

        return $keys;
    }

    private function getFunctionStart(Config $config, Providers $providers): ?string
    {
        return $providers->file_storage_provider->get($this->getFilePath($config))->functions['lockkey']
            ->details?->return_string_start;
    }

    /**
     * @psalm-capabilities read-props
     */
    private function getFilePath(Config $config): string
    {
        return $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Lock.php';
    }
}
