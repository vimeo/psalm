<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;
use Psalm\Storage\FileStorage;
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
final class FileStorageCacheProvider
{
    /** @var Cache<FileStorage> */
    private readonly Cache $cache;

    private const FILE_STORAGE_CACHE_DIRECTORY = 'file_cache';

    private string $analysis_inputs_hash = '';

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

            $dependencies []= (int) filemtime($dependent_file_path);
        }

        $this->cache = new Cache($config, self::FILE_STORAGE_CACHE_DIRECTORY, $dependencies, $mode);
    }

    public function consolidate(): void
    {
        $this->cache->consolidate();
    }
    
    /** @psalm-capabilities read-props|write-this-props|write-refs */
    public function setAnalysisInputsHash(string $hash): void
    {
        $this->analysis_inputs_hash = $hash;
    }

    public function writeToCache(FileStorage $storage, string $file_contents): void
    {
        $hash = hash('xxh128', $file_contents) . $this->analysis_inputs_hash;
        $this->cache->saveItem(strtolower($storage->file_path), $storage, $hash);
    }

    /**
     * Makes the next writeToCache() of the file store its storage, even if the contents are the same.
     *
     * @psalm-capabilities read-props|write-props|write-refs
     */
    public function forget(string $file_path): void
    {
        $this->cache->forgetItem(strtolower($file_path));
    }

    /**
     * Drops the storage that the cache holds in memory, which may have been populated in place since it was
     * saved. The copy on disk is from before that.
     *
     * @psalm-capabilities read-props|write-props|write-refs
     */
    public function evict(string $file_path): void
    {
        $this->cache->evictItem(strtolower($file_path));
    }

    public function getLatestFromCache(string $file_path, string $file_contents): ?FileStorage
    {
        $hash = hash('xxh128', $file_contents) . $this->analysis_inputs_hash;
        return $this->cache->getItem(strtolower($file_path), $hash);
    }

    /**
     * Whether the storage cached for the file is for its contents, which are only read if there is an entry. Only the
     * header of the entry is read, so getItem() may still find its payload unusable.
     */
    public function hasEntry(string $file_path, FileProvider $file_provider): bool
    {
        $hash = $this->cache->getHash(strtolower($file_path));

        return $hash !== null && $hash === $file_provider->getContentsHash($file_path) . $this->analysis_inputs_hash;
    }
}
