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
use function hash_file;
use function strtolower;

use const DIRECTORY_SEPARATOR;

/**
 * @internal
 */
final class FileStorageCacheProvider
{
    private readonly Cache $cache;

    private const FILE_STORAGE_CACHE_DIRECTORY = 'file_cache';

    public function __construct(Config $config, string $composerLock, CacheMode $mode = CacheMode::Persistent)
    {
        if ($mode === CacheMode::Memory) {
            $this->cache = new Cache($config, self::FILE_STORAGE_CACHE_DIRECTORY, mode: $mode);
            return;
        }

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

        $dependencies = [$composerLock];
        foreach ($dependent_files as $dependent_file_path) {
            if (!file_exists($dependent_file_path)) {
                throw new UnexpectedValueException($dependent_file_path . ' must exist');
            }

            $source_hash = hash_file('xxh128', $dependent_file_path);
            if ($source_hash === false) {
                throw new UnexpectedValueException($dependent_file_path . ' must be readable');
            }

            $dependencies[] = $source_hash;
        }

        if ($config->eventDispatcher->hasAfterClassLikeVisitHandlers()) {
            foreach ($config->plugin_paths as $plugin_path) {
                if (!file_exists($plugin_path)) {
                    throw new UnexpectedValueException($plugin_path . ' must exist');
                }

                $dependencies[] = (int) filemtime($plugin_path);
            }
        }

        $this->cache = new Cache($config, self::FILE_STORAGE_CACHE_DIRECTORY, $dependencies, $mode);
    }

    public function consolidate(): void
    {
        $this->cache->consolidate();
    }
    
    public function writeToCache(FileStorage $storage, string $file_contents): void
    {
        $this->cache->saveItem(strtolower($storage->file_path), $storage, hash('xxh128', $file_contents));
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
        return $this->cache->getItem(strtolower($file_path), hash('xxh128', $file_contents));
    }

    /**
     * Whether the storage cached for the file is for its contents, which are only read if there is an entry. Only the
     * header of the entry is read, so getItem() may still find its payload unusable.
     */
    public function hasEntry(string $file_path, FileProvider $file_provider): bool
    {
        $hash = $this->cache->getHash(strtolower($file_path));

        return $hash !== null && $hash === $file_provider->getContentsHash($file_path);
    }
}
