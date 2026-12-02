<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Perf\Collector;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

use function array_is_list;
use function array_pop;
use function array_slice;
use function arsort;
use function count;
use function file_put_contents;
use function function_exists;
use function gc_collect_cycles;
use function get_class;
use function get_declared_classes;
use function getenv;
use function hrtime;
use function is_array;
use function is_object;
use function is_string;
use function json_encode;
use function memory_get_usage;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_kill;
use function spl_object_id;
use function strlen;
use function uasort;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;

/**
 * Throwaway probe (never merged): where the memory of a run is, at a point of the run, written next to the
 * --debug-performance dump as <dump>.<point>.memory.json. It runs in a fork, which it wrecks.
 *
 * @internal
 * @psalm-suppress all
 */
final class MemoryBreakdown
{
    private const TOP = 60;

    public static function measure(string $point): void
    {
        $dump = Collector::$enabled ? Collector::dumpPath() : null;

        if ($dump === null) {
            return;
        }

        $path = $dump . '.' . $point . '.memory.json';

        if (getenv('PSALM_MEMORY_BREAKDOWN_NOFORK') === '1') {
            self::write($path, $point);
            exit(0);
        }

        if (!function_exists('pcntl_fork')) {
            return;
        }

        $pid = pcntl_fork();

        if ($pid === 0) {
            try {
                self::write($path, $point);
            } catch (Throwable $e) {
                file_put_contents($path, json_encode(['error' => (string) $e]));
            }

            // no shutdown functions nor destructors: they could write caches
            posix_kill(posix_getpid(), 9);
        }

        if ($pid > 0) {
            pcntl_waitpid($pid, $status);
        }
    }

    private static function write(string $path, string $point): void
    {
        $start = hrtime(true);
        gc_collect_cycles();
        $before = memory_get_usage();

        $roots = self::roots();
        $histogram = self::histogram($roots);
        unset($roots);
        gc_collect_cycles();

        $after_walk = memory_get_usage();
        $freed = self::free();

        file_put_contents($path, json_encode([
            'point' => $point,
            'php_bytes' => $before,
            'php_bytes_after_walk' => $after_walk,
            'freed' => $freed,
            'php_bytes_left' => memory_get_usage(),
            'histogram' => $histogram,
            'seconds' => (hrtime(true) - $start) / 1e9,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private static function roots(): array
    {
        $roots = ['ProjectAnalyzer' => ProjectAnalyzer::getInstance()];

        foreach (get_declared_classes() as $class) {
            foreach ((new ReflectionClass($class))->getProperties() as $property) {
                if (!$property->isStatic() || !$property->isInitialized()) {
                    continue;
                }

                $roots[$class . '::$' . $property->getName()] = $property->getValue();
            }
        }

        return $roots;
    }

    /**
     * Estimated bytes by class: the object itself (header and property slots), the arrays it holds directly (and
     * the arrays in them) and the strings in those, as if no array nor string were shared
     *
     * @param array<string, mixed> $roots
     * @return array<string, array{count: int, object_bytes: int, array_bytes: int, string_bytes: int, total: int}>
     */
    private static function histogram(array $roots): array
    {
        $stats = [];
        $seen = [];
        $owners = [];
        $stack = [];
        foreach ($roots as $label => $root) {
            $stack[] = [$label, $root];
        }

        while ($stack) {
            [$owner, $value] = array_pop($stack);

            if (is_object($value)) {
                $id = spl_object_id($value);

                if (isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;
                $class = get_class($value);
                $owners[$class][$owner] = ($owners[$class][$owner] ?? 0) + 1;
                $properties = (array) $value;
                $stats[$class] ??= ['count' => 0, 'object_bytes' => 0, 'array_bytes' => 0, 'string_bytes' => 0];
                ++$stats[$class]['count'];
                $stats[$class]['object_bytes'] += 56 + 16 * count($properties);

                foreach ($properties as $property_value) {
                    $stack[] = [$class, $property_value];
                }

                continue;
            }

            if (is_array($value)) {
                $stats[$owner] ??= ['count' => 0, 'object_bytes' => 0, 'array_bytes' => 0, 'string_bytes' => 0];
                $stats[$owner]['array_bytes'] += self::arrayBytes($value);

                foreach ($value as $key => $item) {
                    if (is_string($key)) {
                        $stats[$owner]['string_bytes'] += self::stringBytes($key);
                    }

                    $stack[] = [$owner, $item];
                }

                continue;
            }

            if (is_string($value)) {
                $stats[$owner] ??= ['count' => 0, 'object_bytes' => 0, 'array_bytes' => 0, 'string_bytes' => 0];
                $stats[$owner]['string_bytes'] += self::stringBytes($value);
            }
        }

        foreach ($stats as &$stat) {
            $stat['total'] = $stat['object_bytes'] + $stat['array_bytes'] + $stat['string_bytes'];
        }

        unset($stat);

        uasort($stats, static fn(array $a, array $b): int => $b['total'] <=> $a['total']);

        $stats = array_slice($stats, 0, self::TOP * 2, true);

        foreach ($stats as $class => &$stat) {
            $class_owners = $owners[$class] ?? [];
            arsort($class_owners);
            $stat['owners'] = array_slice($class_owners, 0, 8, true);
        }

        unset($stat);

        return $stats;
    }

    private static function arrayBytes(array $array): int
    {
        $count = count($array);

        if ($count === 0) {
            return 0;
        }

        $capacity = 8;
        while ($capacity < $count) {
            $capacity *= 2;
        }

        return 56 + (array_is_list($array) ? 16 * $capacity : 36 * $capacity);
    }

    private static function stringBytes(string $string): int
    {
        return (24 + strlen($string) + 1 + 7) & ~7;
    }

    /**
     * The bytes freed emptying each root in turn, the properties of the codebase and of the project analyzer
     * first, then the static properties
     *
     * @return array<string, int>
     */
    private static function free(): array
    {
        $freed = [];
        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();

        self::emptyProperties($codebase, 'Codebase', 2, $freed);
        self::emptyProperties($project_analyzer, 'ProjectAnalyzer', 1, $freed);

        foreach (get_declared_classes() as $class) {
            foreach ((new ReflectionClass($class))->getProperties() as $property) {
                if ($property->isStatic() && $property->isInitialized()) {
                    self::emptyProperty($property, null, $class . '::$' . $property->getName(), $freed);
                }
            }
        }

        arsort($freed);

        return array_slice($freed, 0, self::TOP * 2, true);
    }

    /**
     * @param array<string, int> $freed
     */
    private static function emptyProperties(object $object, string $label, int $depth, array &$freed): void
    {
        foreach ((new ReflectionClass($object))->getProperties() as $property) {
            if ($property->isStatic() || !$property->isInitialized($object)) {
                continue;
            }

            $value = $property->getValue($object);
            $name = $label . '->' . $property->getName();

            if (!self::emptyProperty($property, $object, $name, $freed) && is_object($value) && $depth > 0) {
                self::emptyProperties($value, $name, $depth - 1, $freed);
            }

            unset($value);
        }
    }

    /**
     * @param array<string, int> $freed
     */
    private static function emptyProperty(ReflectionProperty $property, ?object $object, string $name, array &$freed): bool
    {
        $value = $object === null ? $property->getValue() : $property->getValue($object);
        $empty = is_array($value) ? [] : (is_string($value) ? '' : null);
        unset($value);

        if ($empty === null && $property->hasType() && !$property->getType()->allowsNull()) {
            return false;
        }

        $before = memory_get_usage();

        try {
            if ($object === null) {
                $property->setValue(null, $empty);
            } else {
                $property->setValue($object, $empty);
            }
        } catch (Throwable) {
            return false;
        }

        gc_collect_cycles();
        $bytes = $before - memory_get_usage();

        if ($bytes > 0) {
            $freed[$name] = $bytes;
        }

        return true;
    }
}
