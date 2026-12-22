<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Codebase;
use Psalm\Internal\Provider\ClassLikeStorageProvider;

use function array_keys;
use function count;
use function file_put_contents;
use function getenv;
use function json_encode;

/**
 * PoC: which storages the analysis of each file fetches from the providers.
 *
 * PSALM_READLOG=<path> records and dumps JSON there; PSALM_READLOG_REVERSE=1 analyses the files in reverse order.
 *
 * @internal
 */
final class ReadLog
{
    /** The file being analysed, null outside of the analysis of a file or when nothing is recorded */
    public static ?string $unit = null;

    /** @var array<string, array<string, true>> unit => key => true. Keys: c:<class>, !c:<missing class>, f:<file> */
    public static array $reads = [];

    public static int $calls = 0;

    /** PSALM_READLOG_TRACE="<unit basename>|<key>": appends the call stack of the first such read to <path>.trace */
    public static function trace(string $key): void
    {
        static $wanted = null;
        static $done = [];
        $wanted ??= \explode('|', (string) getenv('PSALM_READLOG_TRACE')) + [1 => ''];
        if ($wanted[1] !== $key || \basename((string) self::$unit) !== $wanted[0] || isset($done[$key])) {
            return;
        }
        $done[$key] = true;
        $lines = [];
        foreach (\debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 28) as $frame) {
            $lines[] = ($frame['class'] ?? '') . '::' . $frame['function'] . ':' . ($frame['line'] ?? 0);
        }
        file_put_contents((string) self::path() . '.trace', self::$unit . ' ' . $key . "\n  " . \implode("\n  ", $lines) . "\n", \FILE_APPEND);
    }

    public static function path(): ?string
    {
        $path = getenv('PSALM_READLOG');

        return $path === false || $path === '' ? null : $path;
    }

    /**
     * @param array<string, array{i: list<string>, a: list<string>}>|null $index_files
     * @param array<string, list<string>>|null $index_members
     * @param list<string> $project_files
     */
    public static function dump(Codebase $codebase, array $project_files, ?array $index_files, ?array $index_members): void
    {
        $path = self::path();
        if ($path === null) {
            return;
        }

        $classes = [];
        foreach (ClassLikeStorageProvider::getAll() as $name_lc => $storage) {
            $location = $storage->location ?? $storage->stmt_location;
            $classes[$name_lc] = $location?->file_path;
        }

        $reads = [];
        foreach (self::$reads as $unit => $keys) {
            $reads[$unit] = array_keys($keys);
        }

        // what a parts table of the populated world costs: one hash per scanned file's storages, without positions
        $parts_start = \hrtime(true);
        $parts = [];
        $parts_bytes = 0;
        foreach (array_keys($codebase->scanner->getScannedFiles()) as $scanned_file) {
            $signature = \serialize(\Psalm\Internal\Overlay\StorageFingerprint::getSignature($codebase, $scanned_file));
            $parts_bytes += \strlen($signature);
            $parts[$scanned_file] = \hash('xxh128', $signature);
        }
        $parts_ms = (\hrtime(true) - $parts_start) / 1e6;
        $raw_start = \hrtime(true);
        $raw_bytes = 0;
        foreach (ClassLikeStorageProvider::getAll() as $storage) {
            $raw_bytes += \strlen(\hash('xxh128', \serialize($storage)));
        }
        $raw_ms = (\hrtime(true) - $raw_start) / 1e6;

        file_put_contents($path, json_encode([
            'calls' => self::$calls,
            'parts' => ['files' => count($parts), 'ms' => $parts_ms, 'serialized_bytes' => $parts_bytes,
                'raw_serialize_hash_ms' => $raw_ms, 'world_digest' => \hash('xxh128', \serialize($parts))],
            'units' => count($reads),
            'project_files' => $project_files,
            'classes' => $classes,
            'reads' => $reads,
            'index_files' => $index_files,
            'index_members' => $index_members,
        ]));
    }
}
