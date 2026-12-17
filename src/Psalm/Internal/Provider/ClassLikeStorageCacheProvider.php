<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;
use Psalm\Storage\ClassLikeStorage;
use UnexpectedValueException;

use function dirname;
use function file_exists;
use function filemtime;
use function hash;
use function strtolower;

use const DIRECTORY_SEPARATOR;

/**
 * @internal
 */
final class ClassLikeStorageCacheProvider
{
    /** @var Cache<ClassLikeStorage> */
    private readonly Cache $cache;

    public function __construct(Config $config, string $composerLock, CacheMode $mode = CacheMode::Persistent)
    {
        $storage_dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Storage' . DIRECTORY_SEPARATOR;

        $dependent_files = [
            $storage_dir . 'FileStorage.php',
            $storage_dir . 'FunctionLikeStorage.php',
            $storage_dir . 'ClassLikeStorage.php',
            $storage_dir . 'MethodStorage.php',
            $storage_dir . 'PropertyStorage.php',
            $storage_dir . 'PropertyHookStorage.php',
            $storage_dir . 'EnumCaseStorage.php',
            $storage_dir . 'FunctionLikeParameter.php',
        ];

        // the scan records the string starts of the taint analysis only when it runs
        $dependencies = [$composerLock, ...$config->getPluginCacheDependencies(), (int) $config->run_taint_analysis];

        foreach ($dependent_files as $dependent_file_path) {
            if (!file_exists($dependent_file_path)) {
                throw new UnexpectedValueException($dependent_file_path . ' must exist');
            }

            $dependencies []= filemtime($dependent_file_path);
        }

        $this->cache = new Cache($config, 'classlike_cache', $dependencies, $mode);
    }

    public function consolidate(): void
    {
        $this->cache->consolidate();
    }

    public function writeToCache(ClassLikeStorage $storage, string $file_path, string $file_contents): void
    {
        $fq_classlike_name_lc = strtolower($storage->name);

        $this->cache->saveItem($file_path."\0".$fq_classlike_name_lc, $storage, hash('xxh128', $file_contents));
    }

    /**
     * Makes the next writeToCache() of the class-like store its storage, even if the contents are the same.
     *
     * @param lowercase-string $fq_classlike_name_lc
     * @param string $file_path the file that declared the class-like, which keys its entry
     * @psalm-capabilities read-props|write-props|write-refs
     */
    public function forget(string $fq_classlike_name_lc, string $file_path): void
    {
        $this->cache->forgetItem($file_path."\0".$fq_classlike_name_lc);
    }

    /**
     * Makes the storage that the cache holds in memory for the class-like, if any, the one another process scanned
     *
     * @param string $file_path the file that declared the class-like, which keys its entry
     * @psalm-capabilities read-props|write-props|write-refs
     */
    public function replace(ClassLikeStorage $storage, string $file_path): void
    {
        $this->cache->replaceItem($file_path . "\0" . strtolower($storage->name), $storage);
    }

    /**
     * Drops the storage that the cache holds in memory, which may have been populated in place since it was
     * saved. The copy on disk is from before that.
     *
     * @param lowercase-string $fq_classlike_name_lc
     * @param string $file_path the file that declared the class-like, which keys its entry
     * @psalm-capabilities read-props|write-props|write-refs
     */
    public function evict(string $fq_classlike_name_lc, string $file_path): void
    {
        $this->cache->evictItem($file_path."\0".$fq_classlike_name_lc);
    }

    /**
     * @param lowercase-string $fq_classlike_name_lc
     */
    public function getLatestFromCache(
        string $fq_classlike_name_lc,
        ?string $file_path,
        string $file_contents,
    ): ?ClassLikeStorage {
        return $this->cache->getItem(
            $file_path."\0".$fq_classlike_name_lc,
            hash('xxh128', $file_contents),
        );
    }
}
