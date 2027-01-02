<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use InvalidArgumentException;
use Psalm\Internal\Analyzer\Statements\Expression\IncludeAnalyzer;
use Psalm\Internal\Codebase\Functions;
use Psalm\Internal\Incremental\ReadRecorder;
use Psalm\Storage\FileStorage;

use function array_intersect_key;
use function strtolower;

/**
 * @internal
 */
final class FileStorageProvider
{
    /**
     * A list of data useful to analyse files
     * Storing this statically is much faster (at least in PHP 7.2.1)
     *
     * @var array<lowercase-string, FileStorage>
     */
    private static array $storage = [];

    /**
     * A list of data useful to analyse new files
     * Storing this statically is much faster (at least in PHP 7.2.1)
     *
     * @var array<string, FileStorage>
     */
    private static array $new_storage = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(public ?FileStorageCacheProvider $cache = null)
    {
    }

    /**
     * @psalm-external-mutation-free
     */
    public function get(string $file_path): FileStorage
    {
        $file_path_lc = strtolower($file_path);

        ReadRecorder::fileStorage($file_path_lc);

        return self::$storage[$file_path_lc]
            ?? throw new InvalidArgumentException('Could not get file storage for ' . $file_path);
    }

    /**
     * Like get(), but null for a file that is not scanned, or no longer: the storages of the files that reached it
     * still name it when it is deleted
     *
     * @psalm-capabilities read-globals
     */
    public function find(string $file_path): ?FileStorage
    {
        $file_path_lc = strtolower($file_path);

        ReadRecorder::fileStorage($file_path_lc);

        return self::$storage[$file_path_lc] ?? null;
    }

    /**
     * @psalm-capabilities read-props|write-props|write-refs|read-globals|write-globals
     */
    public function remove(string $file_path): void
    {
        unset(self::$storage[strtolower($file_path)]);

        // the copy in the cache's memory was populated in place, a rescan of the file must not get it back
        $this->cache?->evict($file_path);
    }

    public function has(string $file_path, ?string $file_contents = null): bool
    {
        $original_file_path = $file_path;
        $file_path = strtolower($file_path);

        ReadRecorder::fileStorage($file_path);

        if (isset(self::$storage[$file_path])) {
            return true;
        }

        if ($file_contents === null) {
            return false;
        }

        if (!$this->cache) {
            return false;
        }

        $cached_value = $this->cache->getLatestFromCache($file_path, $file_contents);

        if (!$cached_value) {
            return false;
        }

        // the cache doesn't tell the spellings of a path apart, but the locations in the storage, and the storages of
        // the class-likes in the file, have the spelling they were scanned with
        if ($cached_value->file_path !== $original_file_path
            || !IncludeAnalyzer::hasCurrentIncludePaths($cached_value)
        ) {
            // the scan replaces the entry, which the cache would otherwise skip as already stored
            $this->cache->forget($file_path);

            return false;
        }

        self::$storage[$file_path] = $cached_value;
        self::$new_storage[$file_path] = $cached_value;

        return true;
    }

    /**
     * Whether scanning the file is likely to find its storage ready: it is in memory, or cached for its contents
     */
    public function isCached(string $file_path, FileProvider $file_provider): bool
    {
        return isset(self::$storage[strtolower($file_path)])
            || ($this->cache !== null && $this->cache->hasEntry($file_path, $file_provider));
    }

    /**
     * @return array<lowercase-string, FileStorage>
     * @psalm-external-mutation-free
     */
    public static function getAll(): array
    {
        ReadRecorder::allFiles();

        return self::$storage;
    }

    /**
     * @return array<string, FileStorage>
     * @psalm-capabilities read-globals
     */
    public function getNew(): array
    {
        return self::$new_storage;
    }

    /**
     * @param array<lowercase-string, FileStorage> $more the storages another process scanned
     * @psalm-capabilities read-props|write-props|write-refs|read-globals|write-globals
     */
    public function addMore(array $more, Functions $functions): void
    {
        foreach ($more as $file_path_lc => $storage) {
            if (isset(self::$storage[$file_path_lc])) {
                $functions->replaceGlobalFunctions(self::$storage[$file_path_lc], $storage);
            }

            $this->cache?->replace($storage);
        }

        self::$new_storage = [...self::$new_storage, ...$more];
        self::$storage = [...self::$storage, ...$more];
    }

    /**
     * Marks a file that is already scanned like one whose scan found an issue: it is not analysed
     */
    public function setHasVisitorIssues(string $file_path): void
    {
        $storage = self::$storage[strtolower($file_path)] ?? null;

        if ($storage !== null) {
            $storage->has_visitor_issues = true;
            $this->cache?->forget($file_path);
        }
    }

    /**
     * Puts the storages in the order a single process would have created them, once those of the scanning processes
     * are added: which of several declarations of a constant is used depends on it.
     *
     * @param array<lowercase-string, FileStorage> $earlier the storages from before the scanning processes started
     * @param array<string, FileStorage> $earlier_new the new ones among them
     * @param array<string, string> $scanned_files the paths of the scanned files as keys, in the order of the scan
     * @psalm-capabilities read-globals|write-globals
     */
    public function orderScanned(array $earlier, array $earlier_new, array $scanned_files): void
    {
        $ordered = array_intersect_key(self::$storage, $earlier);
        $ordered_new = array_intersect_key(self::$new_storage, $earlier_new);

        foreach ($scanned_files as $file_path => $_) {
            $file_path_lc = strtolower($file_path);

            if (isset(self::$storage[$file_path_lc])) {
                $ordered[$file_path_lc] = self::$storage[$file_path_lc];
            }

            if (isset(self::$new_storage[$file_path_lc])) {
                $ordered_new[$file_path_lc] = self::$new_storage[$file_path_lc];
            }
        }

        self::$storage = $ordered + self::$storage;
        self::$new_storage = $ordered_new + self::$new_storage;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function create(string $file_path): FileStorage
    {
        $file_path_lc = strtolower($file_path);

        $storage = new FileStorage($file_path);
        self::$storage[$file_path_lc] = $storage;
        self::$new_storage[$file_path_lc] = $storage;

        return $storage;
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function deleteAll(): void
    {
        self::$storage = [];
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function populated(): void
    {
        self::$new_storage = [];
    }
}
