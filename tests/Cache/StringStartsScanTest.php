<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\IncludeCollector;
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

use function microtime;
use function sys_get_temp_dir;
use function uniqid;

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
     * @psalm-external-mutation-free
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

        self::assertSame([], $providers->classlike_storage_provider->get('lock')->string_starts);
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

        $classes = $files = null;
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
            self::assertNotNull($classes->getLatestFromCache('lock', $path, self::CODE));
            self::assertNotNull($files->getLatestFromCache($path, self::CODE));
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

        self::assertNotNull($providers->file_storage_provider->cache);
        self::assertNotNull($providers->classlike_storage_provider->cache);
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
            new ParserCacheProvider($config, '', CacheMode::Memory),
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
        foreach ($providers->classlike_storage_provider->get('lock')->string_starts as $key => $_) {
            $keys[] = $key;
        }

        return $keys;
    }

    private function getFunctionStart(Config $config, Providers $providers): ?string
    {
        return $providers->file_storage_provider->get($this->getFilePath($config))->functions['lockkey']
            ->return_string_start;
    }

    /**
     * @psalm-capabilities read-props
     */
    private function getFilePath(Config $config): string
    {
        return $config->base_dir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Lock.php';
    }
}
