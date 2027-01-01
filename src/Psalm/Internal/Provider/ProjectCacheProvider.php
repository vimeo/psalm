<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Closure;
use Psalm\Config;
use Psalm\Internal\CacheGc;
use Psalm\Internal\CacheMode;
use Psalm\Type\TaintKind;
use Webmozart\Assert\Assert;

use function bin2hex;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function is_array;
use function max;
use function microtime;
use function random_bytes;
use function rename;
use function serialize;
use function touch;
use function unserialize;

use const DIRECTORY_SEPARATOR;
use const LOCK_EX;
use const LOCK_SH;
use const LOCK_UN;

/**
 * Used to determine which files reference other files, necessary for using the --diff
 * option from the command line.
 *
 * @internal
 */
class ProjectCacheProvider
{
    private const GOOD_RUN_NAME = 'good_run';

    /**
     * The custom taints take the bits after the built-in ones: a mapping stored when there were fewer built-in taints
     * gives some of them to custom taints, so each number of built-in taints has its own
     */
    private const CUSTOM_TAINTS_NAME = 'custom_taints_' . TaintKind::BUILTIN_TAINT_COUNT;

    private CacheMode $mode = CacheMode::Persistent;

    /** @var resource|null keeps CacheGc from deleting the directory of the project */
    private mixed $lock = null;

    public function __construct(CacheMode $mode = CacheMode::Persistent)
    {
        $this->mode = $mode;

        $cache_directory = $mode->getDirectory(Config::getInstance());
        if ($cache_directory !== null) {
            $this->lock = CacheGc::lock($cache_directory, LOCK_SH, $mode === CacheMode::Persistent);
        }
    }

    /**
     * Load the custom taint mapping persisted by a previous run, so that the taint bits baked into the
     * reused file/classlike storage cache keep matching their taint names (otherwise cached sinks and
     * sources silently stop matching, and no taint issues are reported when running from cache).
     *
     * @return array{count: int, custom: array<int, string>, map: array<string, int>}|null
     */
    public function loadCustomTaints(): ?array
    {
        $cache_directory = $this->mode->getDirectory(Config::getInstance());

        if ($cache_directory === null) {
            return null;
        }

        $lock = $this->lockCustomTaints($cache_directory, LOCK_SH);

        try {
            return self::readCustomTaints($cache_directory);
        } finally {
            self::unlock($lock);
        }
    }

    /**
     * Gives $update the custom taint mapping of the cache, as the runs sharing it left it, and stores the mapping
     * $update returns. Runs that overlap take turns, so that two of them never give one bit to two taint names:
     * their file and classlike storages land in the same cache.
     *
     * @param Closure(
     *     array{count: int, custom: array<int, string>, map: array<string, int>}|null
     * ): array{count: int, custom: array<int, string>, map: array<string, int>} $update
     */
    public function updateCustomTaints(Closure $update): void
    {
        $cache_directory = $this->mode->getDirectory(Config::getInstance());

        if ($cache_directory === null) {
            $update(null);

            return;
        }

        $persistent = $this->mode === CacheMode::Persistent;
        $lock = $this->lockCustomTaints($cache_directory, $persistent ? LOCK_EX : LOCK_SH);

        try {
            $data = self::readCustomTaints($cache_directory);
            $updated = $update($data);

            if ($persistent && $updated !== $data) {
                $path = $cache_directory . DIRECTORY_SEPARATOR . self::CUSTOM_TAINTS_NAME;
                // a run that dies while writing leaves the previous mapping
                $temp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
                // Not a RuntimeException: the callers of Codebase::getOrRegisterTaint() take those for taint errors
                Assert::notFalse(file_put_contents($temp, serialize($updated)), "Could not write $temp");
                Assert::true(rename($temp, $path), "Could not write $path");
            }
        } finally {
            self::unlock($lock);
        }
    }

    /**
     * Readers and writers of the mapping hold the lock: then no process has the mapping open while it is replaced,
     * which Windows refuses. A read-only cache creates no lock.
     *
     * @return resource|null
     */
    private function lockCustomTaints(string $cache_directory, int $operation): mixed
    {
        $lock_path = $cache_directory . DIRECTORY_SEPARATOR . self::CUSTOM_TAINTS_NAME . '.lock';

        $persistent = $this->mode === CacheMode::Persistent;

        if (!$persistent && !file_exists($lock_path)) {
            return null;
        }

        $lock = @fopen($lock_path, $persistent ? 'c' : 'r');

        if ($lock === false && !$persistent) {
            return null;
        }

        Assert::notFalse($lock, "Could not open $lock_path");

        flock($lock, $operation);

        return $lock;
    }

    /**
     * @param resource|null $lock
     */
    private static function unlock(mixed $lock): void
    {
        if ($lock !== null) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @return array{count: int, custom: array<int, string>, map: array<string, int>}|null
     */
    private static function readCustomTaints(string $cache_directory): ?array
    {
        $taints_location = $cache_directory . DIRECTORY_SEPARATOR . self::CUSTOM_TAINTS_NAME;

        if (!file_exists($taints_location)) {
            return null;
        }

        $contents = file_get_contents($taints_location);

        if ($contents === false || $contents === '') {
            return null;
        }

        /** @var mixed $data */
        $data = unserialize($contents, ['allowed_classes' => false]);

        if (!is_array($data)
            || !isset($data['count'], $data['custom'], $data['map'])
            || !is_array($data['custom'])
            || !is_array($data['map'])
        ) {
            return null;
        }

        /** @var array{count: int, custom: array<int, string>, map: array<string, int>} */
        return $data;
    }

    public function canDiffFiles(): bool
    {
        $cache_directory = $this->mode->getDirectory(Config::getInstance());

        return $cache_directory !== null && file_exists($cache_directory . DIRECTORY_SEPARATOR . self::GOOD_RUN_NAME);
    }

    public function processSuccessfulRun(float $start_time, string $psalm_version): void
    {
        if ($this->mode !== CacheMode::Persistent) {
            return;
        }

        $cache_directory = Config::getInstance()->getCacheDirectory();

        if ($cache_directory === null) {
            return;
        }

        $run_cache_location = $cache_directory . DIRECTORY_SEPARATOR . self::GOOD_RUN_NAME;

        file_put_contents($run_cache_location, $psalm_version);

        touch($run_cache_location, (int)$start_time);
    }

    /**
     * Deletes cache directories that are no longer used, for at most a tenth of the time the run took (or a second)
     */
    public function collectGarbage(float $start_time): void
    {
        $config = Config::getInstance();
        $cache_directory = $config->getCacheDirectory();

        if ($this->mode === CacheMode::Persistent && $this->lock !== null && $cache_directory !== null) {
            CacheGc::run(
                $cache_directory,
                $config->getGlobalCacheDirectory(),
                max(1.0, (microtime(true) - $start_time) / 10.0),
            );
        }
    }
}
