<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\ProjectCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;
use Psalm\Type\TaintKind;

use function array_flip;
use function array_map;
use function array_search;
use function array_values;
use function file_put_contents;
use function gc_collect_cycles;
use function microtime;
use function mkdir;
use function range;
use function scandir;
use function serialize;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;
use const PHP_INT_SIZE;

final class ProjectCacheProviderTest extends TestCase
{
    /** One directory for the class, a cache directory under it for each test */
    private static string $cache_root;

    private string $cache_directory;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$cache_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-project-cache-test-'
            . uniqid('', true);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        // the last analyzer holds the lock of its cache directory, which removing the directory waits for
        new ProjectAnalyzer(new TestConfig(), new Providers(new FakeFileProvider()));
        gc_collect_cycles();
        Config::removeCacheDirectory(self::$cache_root);

        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->cache_directory = self::$cache_root . DIRECTORY_SEPARATOR . uniqid('', true);
        mkdir($this->cache_directory, 0o777, true);
    }

    public function testAReadOnlyCacheRecordsNoSuccessfulRun(): void
    {
        $provider = $this->readOnlyProvider();
        $provider->processSuccessfulRun(microtime(true), 'dev');

        self::assertSame(['.', '..'], scandir($this->cache_directory));
        self::assertFalse($provider->canDiffFiles());
    }

    public function testAReadOnlyCacheSavesNoCustomTaints(): void
    {
        $this->readOnlyProvider()->updateCustomTaints(
            static fn(?array $_stored): array => ['count' => 1, 'custom' => [], 'map' => []],
        );

        self::assertSame(['.', '..'], scandir($this->cache_directory));
    }

    public function testOverlappingRunsGiveTheirTaintsDifferentBits(): void
    {
        // Both runs start before either stores a taint, like two Psalm processes started at once
        $first = $this->runSharingTheCache();
        $second = $this->runSharingTheCache();

        $sink = $first->getCodebase()->getOrRegisterTaint('custom_x');
        $source = $second->getCodebase()->getOrRegisterTaint('custom_y');

        self::assertNotSame($sink, $source);

        $second->persistCustomTaints();
        $first->persistCustomTaints();

        // The next run knows both, whichever run ended last
        $next = $this->runSharingTheCache()->getCodebase();
        self::assertSame('custom_x', $next->getCustomTaintName($sink));
        self::assertSame('custom_y', $next->getCustomTaintName($source));
    }

    public function testATaintAnOverlappingRunRegisteredKeepsItsBit(): void
    {
        $first = $this->runSharingTheCache()->getCodebase();
        $second = $this->runSharingTheCache()->getCodebase();

        $x = $second->getOrRegisterTaint('custom_x');
        $y = $second->getOrRegisterTaint('custom_y');

        self::assertSame($y, $first->getOrRegisterTaint('custom_y'));
        self::assertNotContains($first->getOrRegisterTaint('custom_z'), [$x, $y]);
    }

    public function testTheNameOfABitAnOverlappingRunGave(): void
    {
        $first = $this->runSharingTheCache()->getCodebase();
        $second = $this->runSharingTheCache()->getCodebase();

        // As found in a storage the second run scanned, which the first run loads from the cache
        $taint = $second->getOrRegisterTaint('custom_y');

        self::assertSame('custom_y', $first->getCustomTaintName($taint));
    }

    public function testAReadOnlyCacheReadsTheCustomTaintsAndStoresNone(): void
    {
        $stored = ['count' => 28, 'custom' => [1 << 27 => 'custom_x'], 'map' => ['custom_x' => 1 << 27]];
        $this->persistentProvider()->updateCustomTaints(static fn(?array $_data): array => $stored);

        $read = null;
        $this->readOnlyProvider()->updateCustomTaints(
            /** @return array{count: int, custom: array<int, string>, map: array<string, int>} */
            static function (?array $data) use (&$read): array {
                $read = $data;

                return ['count' => 29, 'custom' => [], 'map' => []];
            },
        );

        self::assertSame($stored, $read);
        self::assertSame($stored, $this->persistentProvider()->loadCustomTaints());
        $name = 'custom_taints_' . TaintKind::BUILTIN_TAINT_COUNT;
        self::assertSame(['.', '..', $name, $name . '.lock', 'lock'], scandir($this->cache_directory));
    }

    public function testAMappingStoredWithFewerBuiltInTaintsIsNotRead(): void
    {
        // As a version of Psalm with a built-in taint less stored it, under the name of the mapping before the number
        // of built-in taints was in it, with every slot taken: a custom taint has the bit of the last built-in taint,
        // another the name of that taint, and the others the bits after them
        $last_builtin = 1 << (TaintKind::BUILTIN_TAINT_COUNT - 1);
        $builtin_name = array_search($last_builtin, TaintKind::TAINT_NAMES, true);
        self::assertIsString($builtin_name);
        $custom = [$last_builtin => 'graphql', 1 << TaintKind::BUILTIN_TAINT_COUNT => $builtin_name];
        for ($bit = TaintKind::BUILTIN_TAINT_COUNT + 1; $bit < PHP_INT_SIZE * 8 - 1; $bit++) {
            $custom[1 << $bit] = 'custom_' . $bit;
        }
        file_put_contents(
            $this->cache_directory . DIRECTORY_SEPARATOR . 'custom_taints',
            serialize(['count' => PHP_INT_SIZE * 8 - 1, 'custom' => $custom, 'map' => array_flip($custom)]),
        );

        $codebase = $this->runSharingTheCache()->getCodebase();

        self::assertSame($last_builtin, $codebase->getOrRegisterTaint($builtin_name));
        $bits = [];
        foreach ($custom as $name) {
            if ($name !== $builtin_name) {
                $bits[$name] = $codebase->getOrRegisterTaint($name);
            }
        }
        // the custom taints take the bits after the built-in ones, which are just enough
        self::assertSame(
            array_map(
                static fn(int $bit): int => 1 << $bit,
                range(TaintKind::BUILTIN_TAINT_COUNT, PHP_INT_SIZE * 8 - 2),
            ),
            array_values($bits),
        );
    }

    private function runSharingTheCache(): ProjectAnalyzer
    {
        return new ProjectAnalyzer(
            $this->cacheConfig(),
            new Providers(
                new FakeFileProvider(),
                new FakeParserCacheProvider(),
                project_cache_provider: new ProjectCacheProvider(),
            ),
        );
    }

    private function persistentProvider(): ProjectCacheProvider
    {
        $this->cacheConfig();

        return new ProjectCacheProvider();
    }

    private function cacheConfig(): TestConfig
    {
        $config = new TestConfig();
        $config->cache_directory = $this->cache_directory;

        return $config;
    }

    private function readOnlyProvider(): ProjectCacheProvider
    {
        $config = new TestConfig();
        $config->cache_directory = $this->cache_directory;

        return new ProjectCacheProvider(CacheMode::ReadOnly);
    }
}
