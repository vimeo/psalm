<?php

declare(strict_types=1);

namespace Psalm\Internal\Incremental;

use Closure;
use Psalm\CodeLocation;
use Psalm\Issue\CodeIssue;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type\Atomic;
use Psalm\Type\Union;
use UnitEnum;
use WeakMap;

use function array_filter;
use function array_values;
use function count;
use function hash;
use function implode;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function serialize;
use function sort;
use function spl_object_id;
use function str_contains;
use function strlen;

use const ARRAY_FILTER_USE_KEY;

/**
 * Hashes what the storages say, but where it is said: a declaration that only moved in its file has the same hash.
 *
 * What it can't tell apart it must hash differently: a hash that changes for nothing only makes files be analysed
 * again.
 *
 * @internal
 */
final class StorageHasher
{
    /** Positions, and what the objects memoize */
    private const IGNORED = [
        'hash' => true,
        'offset_start' => true,
        'offset_end' => true,
        'line_number' => true,
        'start_offset' => true,
        'end_offset' => true,
        'uses_start' => true,
        'uses_end' => true,
        'namespace_first_stmt_start' => true,
        'docblock_line_number' => true,
        // the files that the autoloader of the project included, which are scanned
        "\0Psalm\\Config\0include_collector" => true,
        "\0Psalm\\Config\0searched_cache_directory" => true,
        'cache_directory' => true,
        // what the config memoizes, see Fingerprints::COMPOSER_PACKAGE
        "\0Psalm\\Config\0composer_packages" => true,
        "\0Psalm\\Config\0project_vendor_dir" => true,
        // which may differ at each run, as the time it starts at: see Fingerprints::GLOBAL_CONSTANT
        "\0Psalm\\Config\0collected_constants" => true,
        "\0Psalm\\Config\0predefined_constants" => true,
        // in the key of the cache, with the time the files were read at here
        "\0Psalm\\Config\0plugin_file_reads" => true,
        'config_warnings' => true,
        // how often a filter of the config was used
        'suppressions' => true,
        // what the last file a filter of the config was asked about gave
        "\0Psalm\\Config\\FileFilter\0last_file" => true,
        "\0Psalm\\Config\\FileFilter\0last_file_listed" => true,
        // what Composer didn't find
        "\0Composer\Autoload\ClassLoader\0missingClasses" => true,
        'checked' => true,
        "\0Psalm\Type\Union\0id" => true,
        "\0Psalm\Type\Union\0exact_id" => true,
        "\0Psalm\Type\MutableUnion\0id" => true,
        "\0Psalm\Type\MutableUnion\0exact_id" => true,
    ];

    /** What has a key of its own (see Fingerprints), or is only read once every file is analysed */
    private const IGNORED_OF_CLASSLIKES = [
        'dependent_classlikes' => true,
        'has_children' => true,
        'string_starts' => true,
        'trait_used' => true,
        'populated' => true,
    ] + self::IGNORED;

    private const IGNORED_OF_FILES = [
        'referenced_classlikes' => true,
        'referenced_extensions' => true,
        'references_of_bodies' => true,
        'classlikes_queued_by_plugins' => true,
        'required_by_file_paths' => true,
        'string_starts' => true,
        'populated' => true,
    ] + self::IGNORED;

    /** What the resolution of the constant, which each file reading it makes, gives it */
    private const IGNORED_OF_UNRESOLVED_CONSTANTS = [
        'inferred_type' => true,
    ] + self::IGNORED;

    /** The resolution leaves the type of a docblock */
    private const IGNORED_OF_UNTYPED_UNRESOLVED_CONSTANTS = [
        'type' => true,
    ] + self::IGNORED_OF_UNRESOLVED_CONSTANTS;

    /** Keyed by an offset in the file */
    private const KEYED_BY_OFFSET = [
        'suppressed_issues' => true,
        'namespace_aliases' => true,
    ];

    /** What the population adds in the order it met the methods, which the cache of the scan changes */
    private const UNORDERED = [
        'this_property_mutations' => true,
        'this_property_item_mutations' => true,
        'static_property_mutations' => true,
        'param_property_mutations' => true,
        'param_calls' => true,
    ];

    /** @var WeakMap<object, string> */
    private WeakMap $hashes;

    /** @var array<int, true> */
    private array $in_progress = [];

    /** Whether the hash of an object depends on those it is in */
    private bool $found_cycle = false;

    /** @var array<int, int>|null the objects already met, by id, when each is read once */
    private ?array $met = null;

    /** @psalm-capabilities read-props */
    public function __construct()
    {
        /** @var WeakMap<object, string> */
        $this->hashes = new WeakMap();
    }

    public function hash(mixed $value): string
    {
        return hash('xxh128', $this->encode($value));
    }

    /**
     * Hashes objects that refer to each other in many ways, like those of the config, reading each only once: the
     * hash also depends on which ones are the same
     */
    public function hashGraph(mixed $value): string
    {
        $this->met = [];

        try {
            return $this->hash($value);
        } finally {
            $this->met = null;
        }
    }

    private function encode(mixed $value): string
    {
        if (is_string($value)) {
            return 's' . strlen($value) . ':' . $value;
        }

        if ($value === null) {
            return 'n';
        }

        if (is_bool($value)) {
            return $value ? 't' : 'f';
        }

        if (is_int($value)) {
            return 'i' . $value . ';';
        }

        if (is_array($value)) {
            return $this->encodeArray($value);
        }

        if (is_object($value)) {
            return $this->encodeObject($value);
        }

        return is_float($value) ? serialize($value) : '?';
    }

    private function encodeArray(array $value): string
    {
        $encoded = 'a';

        /** @var mixed $item */
        foreach ($value as $key => $item) {
            $encoded .= (is_int($key) ? $key . ';' : strlen($key) . ':' . $key) . $this->encode($item);
        }

        return $encoded . 'e';
    }

    private function encodeUnordered(array $value): string
    {
        $items = [];

        /** @var mixed $item */
        foreach ($value as $key => $item) {
            $items[] = is_string($key)
                ? strlen($key) . ':' . $key . (is_array($item) ? $this->encodeUnordered($item) : $this->encode($item))
                : $this->encode($item);
        }

        sort($items);

        return 'a' . implode('', $items) . 'e';
    }

    private function encodeObject(object $value): string
    {
        if ($value instanceof CodeLocation) {
            // the storages of a file that moved are read again, and so are the files declaring what it did
            return 'l' . strlen($value->file_path) . ':' . $value->file_path;
        }

        if ($value instanceof UnitEnum) {
            return 'u' . $value::class . ':' . $value->name . ';';
        }

        if ($value instanceof Closure || $value instanceof WeakMap) {
            return 'c';
        }

        if (isset($this->hashes[$value])) {
            return $this->hashes[$value];
        }

        $id = spl_object_id($value);

        if ($this->met !== null) {
            if (isset($this->met[$id])) {
                return 'r' . $this->met[$id] . ';';
            }

            $this->met[$id] = count($this->met);
        }

        if (isset($this->in_progress[$id])) {
            $this->found_cycle = true;

            return 'r' . $value::class . ';';
        }

        $outer_found_cycle = $this->found_cycle;
        $this->found_cycle = false;
        $this->in_progress[$id] = true;

        $encoded = 'o' . $value::class . '{';

        $ignored = match (true) {
            $value instanceof Union, $value instanceof Atomic, $value instanceof FunctionLikeStorage => self::IGNORED,
            $value instanceof ClassLikeStorage => self::IGNORED_OF_CLASSLIKES,
            $value instanceof FileStorage => self::IGNORED_OF_FILES,
            $value instanceof ClassConstantStorage && $value->unresolved_node !== null => $value->type?->from_docblock
                ? self::IGNORED_OF_UNRESOLVED_CONSTANTS
                : self::IGNORED_OF_UNTYPED_UNRESOLVED_CONSTANTS,
            default => self::IGNORED,
        };

        if ($value instanceof CodeIssue) {
            // its other properties are what the message is made of
            $encoded .= $this->encode($value->message);
        } else {
            /** @var mixed $item */
            foreach ((array) $value as $name => $item) {
                if ($item === null || isset($ignored[$name])) {
                    continue;
                }

                if (is_array($item) && isset(self::KEYED_BY_OFFSET[$name])) {
                    $item = array_values($item);
                } elseif ($name === 'functions' && $value instanceof FileStorage) {
                    $item = self::withoutClosures($item);
                }

                $encoded .= $name . '=' . (is_array($item) && isset(self::UNORDERED[$name])
                    ? $this->encodeUnordered($item)
                    : $this->encode($item));
            }
        }

        $hash = 'h' . hash('xxh128', $encoded, true);

        unset($this->in_progress[$id]);

        if ($this->met !== null) {
            // the hash holds only among the objects met before
        } elseif (!$this->found_cycle) {
            $this->hashes[$value] = $hash;
        } elseif ($this->in_progress === []) {
            $this->found_cycle = false;
        }

        $this->found_cycle = $this->found_cycle || $outer_found_cycle;

        return $hash;
    }

    /**
     * The closures of a file have their offset in their name, and only its own analysis reads them
     *
     * @psalm-pure
     */
    private static function withoutClosures(mixed $functions): array
    {
        return is_array($functions)
            ? array_filter(
                $functions,
                static fn(int|string $function_id): bool => !str_contains((string) $function_id, ':'),
                ARRAY_FILTER_USE_KEY,
            )
            : [];
    }
}
