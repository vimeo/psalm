<?php

declare(strict_types=1);

namespace Psalm\Tests\Config;

use PHPUnit\Framework\Attributes\AfterClass;
use Psalm\Config;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;

use function array_filter;
use function array_map;
use function get_object_vars;
use function is_object;
use function is_subclass_of;
use function serialize;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

/**
 * Psalm deep-scans the file of a `<plugin filename="...">`, then each file its code leads to: over 500 files of Psalm
 * and its dependencies. The tests of a class scan them once and then share their storages as the runs of a user do,
 * through the storage caches.
 */
trait InitializesFilePluginsTrait
{
    private static ?string $storage_cache_directory = null;

    private static function initializeFilePlugins(ProjectAnalyzer $project_analyzer): void
    {
        $codebase = $project_analyzer->getCodebase();
        $config = $codebase->config;
        $config->initializePlugins($project_analyzer);

        foreach ($config->plugin_paths as $path) {
            $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
            foreach (ClassLikeAnalyzer::getClassesForFile($codebase, $path) as $class) {
                if (is_subclass_of($class, AfterClassLikeVisitInterface::class)) {
                    // the plugin under test has to see the classes as they are scanned
                    return;
                }
            }
        }

        self::$storage_cache_directory ??= sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-plugin-test-', true);

        // the storages depend on the settings and the plugin classes, not on the issue handlers
        $cache_config = clone $config;
        $cache_config->cache_directory = self::$storage_cache_directory;
        $cache_config->compressor = 'off';
        $cache_config->plugin_paths = [];
        $cache_config->hash = '';
        $cache_config->hash = serialize([
            $codebase->analysis_php_version_id,
            array_map(
                static fn(array $plugin): array => [$plugin['class'], $plugin['config']?->asXML()],
                $config->getPluginClasses(),
            ),
            array_filter(get_object_vars($cache_config), static fn(mixed $setting): bool => !is_object($setting)),
        ]);

        $codebase->file_storage_provider->cache = new FileStorageCacheProvider($cache_config, '');
        $codebase->classlike_storage_provider->cache = new ClassLikeStorageCacheProvider($cache_config, '');

        try {
            // not Codebase::scanFiles(), which would populate these classes before the code under test is scanned
            $codebase->scanner->scanFiles($codebase->classlikes);
        } finally {
            // the code under test and the stubs are scanned by every test, and removeStorageCache() waits for the
            // lock the caches hold
            $codebase->file_storage_provider->cache = null;
            $codebase->classlike_storage_provider->cache = null;
        }
    }

    #[AfterClass]
    public static function removeStorageCache(): void
    {
        if (self::$storage_cache_directory !== null) {
            Config::removeCacheDirectory(self::$storage_cache_directory);
            self::$storage_cache_directory = null;
        }
    }
}
