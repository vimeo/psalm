<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;
use Psalm\Storage\FileStorage;
use ReflectionClass;

use function array_keys;
use function array_merge;
use function array_values;
use function dirname;
use function get_declared_classes;
use function get_declared_interfaces;
use function get_declared_traits;
use function get_defined_constants;
use function get_defined_functions;
use function hash;
use function ksort;
use function serialize;
use function sort;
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

    public function __construct(Config $config, string $composerLock, CacheMode $mode = CacheMode::Persistent)
    {
        $this->cache = new Cache(
            $config,
            self::FILE_STORAGE_CACHE_DIRECTORY,
            self::getStorageCacheDependencies($config, $composerLock),
            $mode,
        );
    }

    /**
     * What the cached file and class-like storages depend on, besides the contents of their file
     *
     * @return list<int|string>
     */
    public static function getStorageCacheDependencies(Config $config, string $composerLock): array
    {
        $storage_dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Storage' . DIRECTORY_SEPARATOR;

        $dependent_files = [
            $storage_dir . 'FileStorage.php',
            $storage_dir . 'FunctionStorage.php',
            $storage_dir . 'FunctionLikeStorage.php',
            $storage_dir . 'ClassLikeStorage.php',
            $storage_dir . 'MethodStorage.php',
            $storage_dir . 'PropertyStorage.php',
            $storage_dir . 'PropertyHookStorage.php',
            $storage_dir . 'ClassConstantStorage.php',
            $storage_dir . 'EnumCaseStorage.php',
            $storage_dir . 'FunctionLikeParameter.php',
            $storage_dir . 'AttributeStorage.php',
            $storage_dir . 'AttributeArg.php',
            $storage_dir . 'Possibilities.php',
            $storage_dir . 'Assertion.php',
            $storage_dir . 'CustomMetadataTrait.php',
            $storage_dir . 'UnserializeMemoryUsageSuppressionTrait.php',
        ];

        // the scan records the string starts of the taint analysis only when it runs
        return [
            $composerLock,
            ...$config->getPluginCacheDependencies(),
            (int) $config->run_taint_analysis,
            self::hashNativeSymbols(),
            ...Cache::hashFiles($dependent_files),
        ];
    }

    /**
     * What function_exists(), defined() and class_exists() find in PHP itself, which decides the branch of a
     * condition that a scan takes. The constants count by name: Psalm generalises the type of those whose value
     * depends on the environment.
     */
    public static function hashNativeSymbols(): string
    {
        $functions = get_defined_functions()['internal'];
        sort($functions);

        $constants = get_defined_constants(true);
        unset($constants['user']);
        $constants = array_keys(array_merge(...array_values($constants)));
        sort($constants);

        $classlikes = [];
        foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $name) {
            $class = new ReflectionClass($name);
            if ($class->isInternal()) {
                $classlikes[$name] = array_keys($class->getConstants());
            }
        }
        ksort($classlikes);

        return hash('xxh128', serialize([$functions, $constants, $classlikes]));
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
