<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheIdentity;
use Psalm\Internal\CacheMode;
use Psalm\Storage\FileStorage;

use function hash;
use function strtolower;

/**
 * @internal
 */
final class FileStorageCacheProvider
{
    /** @var Cache<FileStorage> */
    private readonly Cache $cache;

    private const FILE_STORAGE_CACHE_DIRECTORY = 'file_cache';

    public function __construct(Config $config, string $composerLock, CacheMode $mode = CacheMode::Persistent)
    {
        $this->cache = new Cache(
            $config,
            self::FILE_STORAGE_CACHE_DIRECTORY,
            $mode === CacheMode::Memory ? [] : CacheIdentity::ofStorages($config, $composerLock),
            $mode,
        );
    }

    /**
     * @return array<string, string> what the cache was opened with (see CacheIdentity), empty for one in memory
     * @psalm-capabilities read-props
     */
    public function getComponents(): array
    {
        return $this->cache->components;
    }

    /**
     * @see CacheIdentity::describeClosest()
     */
    public function describeClosest(): ?string
    {
        return CacheIdentity::describeClosest($this->cache->components, $this->cache->readOtherComponents());
    }

    public function consolidate(): void
    {
        $this->cache->consolidate();
    }

    /** @see Cache::isCold() */
    public function isCold(): bool
    {
        return $this->cache->isCold();
    }

    /**
     * @psalm-capabilities read-props
     */
    public function writesToDisk(): bool
    {
        return $this->cache->writesToDisk();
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
     * Makes the storage that the cache holds in memory for the file, if any, the one another process scanned
     *
     * @psalm-capabilities read-props|write-props|write-refs
     */
    public function replace(FileStorage $storage): void
    {
        $this->cache->replaceItem(strtolower($storage->file_path), $storage);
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
