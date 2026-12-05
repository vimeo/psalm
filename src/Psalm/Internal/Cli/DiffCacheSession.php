<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use Psalm\Config;
use RuntimeException;

use function bin2hex;
use function fclose;
use function flock;
use function fopen;
use function get_loaded_extensions;
use function hash;
use function ini_get;
use function is_dir;
use function is_link;
use function ksort;
use function mkdir;
use function phpversion;
use function random_bytes;
use function restore_error_handler;
use function serialize;
use function set_error_handler;

use const DIRECTORY_SEPARATOR;
use const LOCK_EX;
use const LOCK_NB;
use const PHP_INT_SIZE;
use const PHP_OS_FAMILY;
use const PHP_VERSION;

/** @internal */
final class DiffCacheSession
{
    /** @param resource $lock */
    private function __construct(
        private readonly mixed $lock,
        public readonly string $generation,
    ) {
    }

    public static function start(Config $config, bool $taint): ?self
    {
        set_error_handler(static fn(): bool => true);
        try {
            $base = $config->getCacheDirectory();
            if ($base === null) {
                return null;
            }

            // Ordinary and path-limited runs can write cache entries without participating in this session.
            $directory = $base . DIRECTORY_SEPARATOR . ($taint ? 'taint-diff' : 'diff');
            if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory))) {
                return null;
            }

            $lock = fopen($directory . DIRECTORY_SEPARATOR . 'analysis.lock', 'cb');
            if ($lock === false) {
                return null;
            }
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);
                return null;
            }

            $session = new self($lock, bin2hex(random_bytes(16)));
            $config->cache_directory = $directory;
            $config->hash .= self::runtimeFingerprint();
            return $session;
        } catch (RuntimeException) {
            return null;
        } finally {
            restore_error_handler();
        }
    }

    private static function runtimeFingerprint(): string
    {
        $extensions = [];
        foreach (get_loaded_extensions() as $extension) {
            $extensions[$extension] = phpversion($extension);
        }
        ksort($extensions);

        return hash('xxh128', serialize([
            PHP_VERSION,
            PHP_OS_FAMILY,
            PHP_INT_SIZE,
            $extensions,
            ini_get('disable_functions'),
            ini_get('disable_classes'),
            ini_get('include_path'),
        ]));
    }

    public function __destruct()
    {
        // A fork can inherit this handle. Closing a copy does not release the parent's lock.
        $lock = $this->lock;
        fclose($lock);
    }
}
