<?php

declare(strict_types=1);

namespace Psalm\Internal;

use RuntimeException;

use function array_diff;
use function array_filter;
use function array_intersect;
use function asort;
use function clearstatcache;
use function count;
use function error_clear_last;
use function error_get_last;
use function fclose;
use function file_exists;
use function filemtime;
use function flock;
use function fopen;
use function fstat;
use function hrtime;
use function is_dir;
use function max;
use function mkdir;
use function preg_match;
use function realpath;
use function rmdir;
use function rtrim;
use function scandir;
use function stat;
use function time;
use function touch;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const LOCK_EX;
use const LOCK_NB;
use const SCANDIR_SORT_NONE;

/**
 * Deletes the cache directories that are no longer used.
 *
 * A process that uses a directory holds a shared lock on the file named lock in it (see lock()), and sets its
 * modification time when it opens the directory for writing. A directory is deleted in place, under the exclusive lock:
 * an interrupted deletion leaves a cache with fewer entries, which stays the next one to delete.
 *
 * @internal
 */
final class CacheGc
{
    private const LOCK = 'lock';
    private const LOCK_ATTEMPTS = 100;
    private const FLOCK_ATTEMPTS = 10;
    /** see ProjectCacheProvider */
    private const GOOD_RUN = 'good_run';
    /** For each cache of the project, one per set of dependencies and config */
    private const KEPT_DIRECTORIES = 5;
    private const DIRECTORY_LIFETIME = 14 * 86_400;
    private const PROJECT_LIFETIME = 30 * 86_400;
    private const SWEEP_INTERVAL = 86_400;
    /** The file in the directory of all projects whose modification time is the last complete sweep */
    private const SWEEP_STAMP = 'psalm-gc';
    /** The caches of a project, each with directories named after a key (see Cache) */
    private const CACHES = [
        'php-parser', 'library-stubs', 'file_cache', 'classlike_cache', 'file_reference', 'file_results',
    ];

    /**
     * Locks a directory, as long as the returned handle is open, and records its use if it is opened for writing
     *
     * @param bool $write creates what is missing; without it a directory that has no lock file gives null
     * @return ($write is true ? resource : resource|null)
     * @throws RuntimeException if the directory cannot be created or locked
     */
    public static function lock(string $dir, int $operation, bool $write): mixed
    {
        $path = $dir . DIRECTORY_SEPARATOR . self::LOCK;
        for ($attempt = 0; $attempt < self::LOCK_ATTEMPTS; ++$attempt) {
            clearstatcache(true, $dir);
            error_clear_last();
            // Another process may create the directory between the check and mkdir() (#4483)
            if ($write && !is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
                throw new RuntimeException('Failed to create ' . $dir . ' cache directory' . self::lastError());
            }

            // readable too: NFS gives a shared lock only on a file that is open for reading
            $lock = $write ? @fopen($path, 'c+') : Cache::quietly(static fn(): mixed => fopen($path, 'r'));
            if ($lock === false) {
                if (!$write) {
                    return null;
                }
                // the directory may have been deleted since the check
                continue;
            }

            // A signal interrupts the wait. On a file system without locks every attempt fails, those of delete() too.
            for ($flock = 1; !flock($lock, $operation) && $flock < self::FLOCK_ATTEMPTS; ++$flock);
            // A file that was deleted before it was locked protects nothing. Where the inode of a file isn't stable
            // delete() does nothing, so any lock will do.
            if (self::isFileAt($lock, $path) || $attempt === self::LOCK_ATTEMPTS - 1) {
                if ($write) {
                    Cache::quietly(static fn(): bool => touch($path));
                }

                return $lock;
            }
            fclose($lock);
        }

        throw new RuntimeException('Failed to lock ' . $dir . ' cache directory' . self::lastError());
    }

    private static function lastError(): string
    {
        $error = error_get_last();

        return $error === null ? '' : ': ' . $error['message'];
    }

    /** @param resource $handle */
    private static function isFileAt(mixed $handle, string $path): bool
    {
        clearstatcache(true, $path);
        $open = fstat($handle);
        $named = Cache::quietly(static fn(): array|false => stat($path));

        return $open !== false && $named !== false && $open['ino'] === $named['ino'] && $open['dev'] === $named['dev'];
    }

    /**
     * Raises nothing: what cannot be deleted is left for a later run
     *
     * @param string $project the cache directory of the project
     * @param string|null $root the directory with the cache directories of all projects
     * @param float $seconds how long it may delete
     */
    public static function run(string $project, ?string $root, float $seconds, ?int $now = null): void
    {
        $now ??= time();
        $deadline = hrtime(true) + (int) ($seconds * 1e9);

        Cache::quietly(static function () use ($project, $root, $now, $deadline): void {
            foreach (self::CACHES as $cache) {
                if (self::isDirectoryIn($project, $cache)
                    && !self::trim($project . DIRECTORY_SEPARATOR . $cache, $now, $deadline)
                ) {
                    return;
                }
            }
            if ($root !== null) {
                self::sweepProjects($root . DIRECTORY_SEPARATOR, $now, $deadline);
            }
        });
    }

    /**
     * Deletes the directories of a cache that are not among the last used ones, and those not used lately
     *
     * @return bool false if the time is up
     */
    private static function trim(string $cache, int $now, int $deadline): bool
    {
        $used = [];
        foreach (self::namesIn($cache) ?? [] as $name) {
            if (preg_match('/^[0-9a-f]{32}$/D', $name) !== 1 || !self::isDirectoryIn($cache, $name)) {
                continue;
            }
            $dir = $cache . DIRECTORY_SEPARATOR . $name;
            $time = self::lastUse($dir, $now);
            // without a lock file it is being created
            if ($time !== null) {
                $used[$dir] = $time;
            }
        }

        asort($used);
        $newer = count($used);
        foreach ($used as $dir => $time) {
            --$newer;
            if ($newer < self::KEPT_DIRECTORIES && $time >= $now - self::DIRECTORY_LIFETIME) {
                break;
            }
            self::delete($dir, $time, $now, $deadline);
            if (hrtime(true) >= $deadline) {
                return false;
            }
        }

        return true;
    }

    /** Deletes the cache directories of the projects that were not analysed for long, once a day */
    private static function sweepProjects(string $root, int $now, int $deadline): void
    {
        $stamp_path = $root . self::SWEEP_STAMP;
        $swept = self::modified($stamp_path, $now);
        if ($swept !== null && $swept > $now - self::SWEEP_INTERVAL) {
            return;
        }

        $stamp = fopen($stamp_path, 'c');
        // another process is sweeping
        if ($stamp === false || !flock($stamp, LOCK_EX | LOCK_NB)) {
            return;
        }

        $complete = true;
        $names = scandir($root, SCANDIR_SORT_NONE);
        foreach ($names === false ? [] : $names as $name) {
            $dir = $root . $name;
            // 40 digits: Psalm 6; -s: the language server
            if (preg_match('/^(?:[0-9a-f]{16}|[0-9a-f]{40})(?:-s)?$/D', $name) !== 1
                || !self::isDirectoryIn($root, $name)
                || !self::isProjectCache($dir)
            ) {
                continue;
            }

            $used = self::lastUse($dir, $now);
            if ($used === null) {
                // its lifetime starts now, as nothing tells when it was last used
                touch($dir . DIRECTORY_SEPARATOR . self::LOCK, $now);
            } elseif ($used < $now - self::PROJECT_LIFETIME) {
                self::delete($dir, $used, $now, $deadline);
                if (hrtime(true) >= $deadline) {
                    $complete = false;
                    break;
                }
            }
        }

        // fopen() may have created it
        touch($stamp_path, $complete ? $now : $now - self::SWEEP_INTERVAL);
        fclose($stamp);
    }

    /** Whether the directory is empty, but for the lock file, or has something that only Psalm makes */
    private static function isProjectCache(string $dir): bool
    {
        $names = self::namesIn($dir);

        return $names === []
            || ($names !== null && [...self::cachesIn($dir, $names), ...self::recordsIn($names)] !== []);
    }

    /**
     * @param array<string> $names
     * @return array<string> the directories of caches
     */
    private static function cachesIn(string $dir, array $names): array
    {
        return array_filter(
            array_intersect($names, self::CACHES),
            static fn(string $cache): bool => self::isDirectoryIn($dir, $cache),
        );
    }

    /**
     * @param array<string> $names
     * @return array<string> the files that ProjectCacheProvider writes
     * @psalm-pure
     */
    private static function recordsIn(array $names): array
    {
        return array_filter(
            $names,
            static fn(string $name): bool => $name === self::GOOD_RUN
                || preg_match('/^custom_taints_\d+(?:\.lock)?$/D', $name) === 1,
        );
    }

    /** @return array<string>|null what is in the directory, but for the lock file; null if it cannot be read */
    private static function namesIn(string $dir): ?array
    {
        $names = scandir($dir, SCANDIR_SORT_NONE);

        return $names === false ? null : array_diff($names, ['.', '..', self::LOCK]);
    }

    /** Whether the name is a directory in $parent, and not a link (is_link() doesn't know the junctions of Windows) */
    private static function isDirectoryIn(string $parent, string $name): bool
    {
        $path = $parent . DIRECTORY_SEPARATOR . $name;

        return is_dir($path)
            && realpath($path) === rtrim((string) realpath($parent), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
    }

    /** @return int|null when a directory was last used, null if it has no lock file */
    private static function lastUse(string $dir, int $now): ?int
    {
        $used = self::modified($dir . DIRECTORY_SEPARATOR . self::LOCK, $now);

        // older versions of Psalm don't set the time of the lock file: what they leave is the time of the entries they
        // add, and of the last complete run
        return $used === null ? null : max(
            $used,
            self::modified($dir, $now) ?? 0,
            self::modified($dir . DIRECTORY_SEPARATOR . self::GOOD_RUN, $now) ?? 0,
        );
    }

    /** @return int|null the modification time, null if there is no such file */
    private static function modified(string $path, int $now): ?int
    {
        clearstatcache(true, $path);
        $time = file_exists($path) ? filemtime($path) : false;
        if ($time === false) {
            return null;
        }
        // a time in the future (another clock, a restored archive) would last until then
        if ($time > $now) {
            touch($path, $now);

            return $now;
        }

        return $time;
    }

    /**
     * Deletes a directory unless a process uses it, and what is in it in the same way
     *
     * @param int|null $chosen_for the last use it was chosen for: it is kept if it was used since
     * @return bool whether it is gone
     */
    private static function delete(string $dir, ?int $chosen_for, int $now, int $deadline): bool
    {
        $lock_path = $dir . DIRECTORY_SEPARATOR . self::LOCK;
        // writable: NFS gives an exclusive lock only on such a file
        $lock = fopen($lock_path, 'r+');
        if ($lock === false && file_exists($lock_path)) {
            return false;
        }
        if ($lock !== false && (!flock($lock, LOCK_EX | LOCK_NB) || !self::isFileAt($lock, $lock_path))) {
            fclose($lock);

            return false;
        }

        $used = self::lastUse($dir, $now);
        $names = $chosen_for === null || $used === $chosen_for ? self::namesIn($dir) : null;
        $emptied = $names !== null && self::deleteContents($dir, $names, $now, $deadline);

        if ($lock !== false) {
            // A process that waited for the lock goes on in the directory, and older versions of Psalm don't check
            // that it is still there: the lock file goes in a pass that finds nothing else.
            $emptied = $emptied && $names === [];
            if ($emptied) {
                unlink($lock_path);
            } elseif ($used !== null) {
                // deleting is no use
                touch($dir, $used);
            }
            fclose($lock);
        }

        return $emptied && rmdir($dir);
    }

    /**
     * @param array<string> $names
     * @return bool whether it is empty
     */
    private static function deleteContents(string $dir, array $names, int $now, int $deadline): bool
    {
        $caches = self::cachesIn($dir, $names);
        $keys = [];
        foreach ($caches as $cache) {
            foreach (self::namesIn($dir . DIRECTORY_SEPARATOR . $cache) ?? [] as $key) {
                $keys[] = $cache . DIRECTORY_SEPARATOR . $key;
            }
        }
        $records = self::recordsIn($names);
        // before the entries written since, in whose place Cache would read the older ones of the index
        $index = array_intersect($names, [Cache::CONSOLIDATED_INDEX]);

        // The rest of a project stays as long as a directory in its caches does: an older version of Psalm only locks
        // that one, and the storages in it are misread without the custom taints. What isProjectCache() finds goes
        // last, for an interrupted deletion to be finished.
        foreach ([$keys, $index, array_diff($names, $index, $caches, $records), $records, $caches] as $group) {
            $deleted = true;
            foreach ($group as $name) {
                $path = $dir . DIRECTORY_SEPARATOR . $name;
                $deleted = (self::isDirectoryIn($dir, $name)
                    ? self::delete($path, null, $now, $deadline)
                    // rmdir(): Windows has links that only it deletes
                    : unlink($path) || rmdir($path)) && $deleted;
                if (hrtime(true) >= $deadline) {
                    return false;
                }
            }
            if (!$deleted) {
                return false;
            }
        }

        return true;
    }
}
