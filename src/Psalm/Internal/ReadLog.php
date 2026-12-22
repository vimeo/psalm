<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Internal\Provider\ClassLikeStorageProvider;

use function debug_backtrace;
use function file_put_contents;
use function getenv;
use function implode;

use const DEBUG_BACKTRACE_IGNORE_ARGS;
use const FILE_APPEND;

/**
 * PoC: what the analysis of a file reads of the populated codebase, by the name it asks for.
 *
 * One array per kind of name, so that a read is a write to a static array and nothing else. The names that nothing
 * was found for are among them: a read is of the answer, and "none" is one.
 *
 * PSALM_READLOG_TRACE=<unit basename>|<key> writes the call stack of the first such read to STDERR.
 *
 * @internal
 */
final class ReadLog
{
    public static bool $on = false;

    /** @var array<string, true> storages fetched, or asked for, by lowercase name */
    public static array $classes = [];

    /** @var array<string, true> file storages by lowercase path */
    public static array $files = [];

    /** @var array<string, true> whether a class-like, of which kind, or an alias has the name (lowercase) */
    public static array $names = [];

    /** @var array<string, true> global functions by lowercase name */
    public static array $functions = [];

    /** @var array<string, true> global constants */
    public static array $constants = [];

    /** @var array<string, true> files whose text or statements were read */
    public static array $sources = [];

    /** @var array<string, true> files that the results hold a position in, of one of their declarations */
    public static array $positions = [];

    /** @var array<string, true> paths checked for existence */
    public static array $paths = [];

    /** @var array<string, true> constants whose declarations in all the files were asked for, by name */
    public static array $declared_constants = [];

    /** @var array<string, true> classes whose `new` in all the classes were asked for, by lowercase name */
    public static array $news = [];

    /** @var array<string, true> classes whose bodies were asked what the strings in them start with, by lowercase name */
    public static array $string_starts = [];

    /** @var array<string, true> 'classes' and 'files' for a loop over all of them */
    public static array $lists = [];

    /** @var array{string, string}|null */
    private static ?array $traced = null;

    public static function start(string $unit): void
    {
        self::$classes = self::$files = self::$names = self::$functions = [];
        self::$constants = self::$sources = self::$positions = self::$paths = self::$lists = [];
        self::$declared_constants = self::$news = self::$string_starts = [];
        self::$on = true;

        $trace = (string) getenv('PSALM_READLOG_TRACE');
        if ($trace !== '') {
            [$name, $key] = \explode('|', $trace);
            self::$traced = \basename($unit) === $name ? [$unit, $key] : null;
        }
    }

    /**
     * @return array<string, true>
     */
    public static function stop(): array
    {
        self::$on = false;
        $keys = [];
        $classes = ClassLikeStorageProvider::getAll();
        foreach (self::$classes as $name => $_) {
            $keys[(isset($classes[$name]) ? 'c:' : '!c:') . $name] = true;
        }
        foreach (self::$positions as $path => $_) {
            $keys['p:' . \strtolower($path)] = true;
        }
        foreach ([
            'f:' => self::$files,
            'n:' => self::$names,
            'fn:' => self::$functions,
            'k:' => self::$constants,
            's:' => self::$sources,
            'e:' => self::$paths,
            'd:' => self::$declared_constants,
            'w:' => self::$news,
            'b:' => self::$string_starts,
            '*' => self::$lists,
        ] as $prefix => $names) {
            foreach ($names as $name => $_) {
                $keys[$prefix . $name] = true;
            }
        }

        return $keys;
    }

    /**
     * Runs what fills a memo of the whole run, read under a name of its own by every file, not only by the first one
     *
     * @template T
     * @param callable(): T $fill
     * @return T
     */
    public static function withoutReads(callable $fill): mixed
    {
        $was_on = self::$on;
        self::$on = false;

        try {
            return $fill();
        } finally {
            self::$on = $was_on;
        }
    }

    public static function trace(string $key): void
    {
        if (self::$traced === null || self::$traced[1] !== $key) {
            return;
        }
        $lines = [];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $frame) {
            $lines[] = ($frame['class'] ?? '') . '::' . $frame['function'] . ':' . ($frame['line'] ?? 0);
        }
        file_put_contents('php://stderr', self::$traced[0] . ' ' . $key . "\n  " . implode("\n  ", $lines) . "\n", FILE_APPEND);
        self::$traced = null;
    }
}
