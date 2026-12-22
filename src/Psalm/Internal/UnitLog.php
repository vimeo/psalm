<?php

declare(strict_types=1);

namespace Psalm\Internal;

use PhpParser;
use Psalm\Codebase;
use Psalm\CodeLocation;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Issue\CodeIssue;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type\Atomic;
use Psalm\Type\Union;
use ReflectionClass;
use Stringable;
use UnitEnum;
use WeakMap;

use function array_key_exists;
use function array_keys;
use function array_slice;
use function count;
use function file_put_contents;
use function get_declared_classes;
use function getenv;
use function gzcompress;
use function implode;
use function is_array;
use function is_dir;
use function is_float;
use function is_object;
use function is_scalar;
use function json_encode;
use function krsort;
use function ksort;
use function md5;
use function mkdir;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_kill;
use function spl_object_id;
use function str_starts_with;
use function strrpos;
use function substr;

use const FILE_APPEND;
use const SIGKILL;

/**
 * PoC: what the analysis of each file (a unit) leaves behind, by kind, and in which order the units run.
 *
 * PSALM_UNITLOG=<dir>       records: <dir>/units.jsonl has a hash per unit and kind, <dir>/<unit>.gz the entries
 * PSALM_UNIT_ORDER=<order>  forward (default), reverse, shuffle:<seed>, isolated (each unit in a child of its own,
 *                           forked after the codebase is populated; the run then ends without a report)
 * PSALM_UNIT_SAMPLE=<n>     isolated: only n units, spread evenly over the path order
 * PSALM_UNITLOG_TRACE=<text> writes the call stack of the first entry with the text to <dir>/trace
 * PSALM_UNITLOG_DROP=<op>:<n>  fault injection: leaves out the n-th distinct entry of the operation, every time it is
 *                           added, and writes it to <dir>/dropped. The operation "read" is a storage fetched.
 *
 * @internal
 */
final class UnitLog
{
    /** The file being analysed, null outside of the analysis of a file or when nothing is recorded */
    public static ?string $unit = null;

    /** @var array<string, array<string, int>> kind => entry => how often */
    private static array $entries = [];

    /** Kinds whose folds count: how often an entry is added matters */
    private const COUNTED = ['issues' => true, 'candidates' => true, 'coverage' => true, 'fixable' => true, 'handlers' => true];

    private static ?string $dir = null;

    /** @var array<string, array<string, string>> storage key => field => hash, as of the end of the last unit that read it */
    private static array $storage_hashes = [];

    /** @var array<string, array<string, string>> the same, as of the end of populate */
    private static array $populated_hashes = [];

    /** @var list<string> the storages the last unit wrote to */
    private static array $written = [];

    /** @var array<string, mixed> */
    private static array $statics = [];

    /** @var list<\ReflectionProperty> */
    private static array $static_properties = [];

    private static int $known_classes = 0;

    /** @var array{string, int}|null */
    private static ?array $drop = null;

    private static int $droppable = 0;

    /** @var array{string, string}|null the unit and the entry left out */
    private static ?array $dropped = null;

    private static ?string $traced = null;

    /** How often the operation of the injected fault was called with the entry left out */
    private static int $drops = 0;

    public static function isOn(): bool
    {
        return self::dir() !== null;
    }

    private static function dir(): ?string
    {
        if (self::$dir === null) {
            self::$dir = (string) getenv('PSALM_UNITLOG');
            if (self::$dir !== '' && !is_dir(self::$dir)) {
                mkdir(self::$dir, 0o777, true);
            }
            $drop = (string) getenv('PSALM_UNITLOG_DROP');
            if ($drop !== '') {
                [$op, $n] = \explode(':', $drop);
                self::$drop = [$op, (int) $n];
            }
        }

        return self::$dir === '' ? null : self::$dir;
    }

    /**
     * @param array<string, string> $files
     * @return array<string, string>
     */
    public static function order(array $files): array
    {
        ksort($files);
        $order = (string) getenv('PSALM_UNIT_ORDER');

        if ($order === 'reverse') {
            krsort($files);
        } elseif (str_starts_with($order, 'shuffle:')) {
            $randomizer = new \Random\Randomizer(new \Random\Engine\Mt19937((int) substr($order, 8)));
            $shuffled = [];
            foreach ($randomizer->shuffleArray(array_keys($files)) as $path) {
                $shuffled[$path] = $files[$path];
            }
            $files = $shuffled;
        }

        return $files;
    }

    /**
     * @param array<string, string> $files
     * @param callable(string): mixed $analyze
     */
    public static function runIsolated(array $files, callable $analyze): bool
    {
        if (getenv('PSALM_UNIT_ORDER') !== 'isolated') {
            return false;
        }

        $sample = (int) getenv('PSALM_UNIT_SAMPLE');
        $paths = array_keys($files);
        if ($sample > 0 && $sample < count($paths)) {
            $picked = [];
            for ($i = 0; $i < $sample; $i++) {
                $picked[] = $paths[(int) ($i * count($paths) / $sample)];
            }
            $paths = $picked;
        }

        self::prepare();

        foreach ($paths as $path) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    $analyze($path);
                } catch (\Throwable $e) {
                    file_put_contents(self::dir() . '/errors', $path . ': ' . $e . "\n", FILE_APPEND);
                }
                posix_kill(posix_getpid(), SIGKILL);
            }
            pcntl_waitpid($pid, $_);
        }

        file_put_contents('php://stderr', 'isolated: ' . count($paths) . " units\n");
        posix_kill(posix_getpid(), SIGKILL);

        return true;
    }

    /** The state every unit starts from: called once, after the codebase is populated */
    public static function prepare(): void
    {
        if (!self::isOn() || self::$storage_hashes !== []) {
            return;
        }

        foreach (ClassLikeStorageProvider::getAll() as $name => $storage) {
            self::$storage_hashes['c:' . $name] = self::hashStorage($storage);
        }
        foreach (FileStorageProvider::getAll() as $name => $storage) {
            self::$storage_hashes['f:' . $name] = self::hashStorage($storage);
        }
        self::$populated_hashes = self::$storage_hashes;
    }

    public static function begin(string $unit): void
    {
        if (!self::isOn()) {
            return;
        }

        self::prepare();
        // what the previous unit wrote may have been undone since
        foreach (self::$written as $key) {
            $storage = self::getStorage($key);
            if ($storage !== null) {
                self::$storage_hashes[$key] = self::hashStorage($storage);
            }
        }
        self::$written = [];
        self::$entries = [];
        self::$statics = self::snapshot();
        self::$unit = $unit;
        ReadLog::start($unit);
    }

    public static function end(): void
    {
        if (self::$unit === null) {
            return;
        }

        $unit = self::$unit;
        $reads = ReadLog::stop();
        foreach ($reads as $key => $_) {
            if (!self::isDropped('reads', 'read', $key)) {
                self::$entries['reads'][$key] = 1;
            }
        }

        self::$unit = null;

        // writes to storages: only those the unit fetched can have changed, checkStorages() tells whether that holds
        foreach ($reads as $key => $_) {
            $storage = self::getStorage($key);
            if ($storage === null) {
                continue;
            }
            $hashes = self::hashStorage($storage);
            $before = self::$storage_hashes[$key] ?? [];
            $populated = self::$populated_hashes[$key] ?? [];
            if ($before !== $populated) {
                foreach ($before + $populated as $field => $_hash) {
                    if (($before[$field] ?? '') !== ($populated[$field] ?? '')) {
                        self::$entries['dirty'][$key . ' ' . $field] = 1;
                    }
                }
            }
            if ($hashes !== $before) {
                foreach ($hashes + $before as $field => $_hash) {
                    if (($hashes[$field] ?? '') !== ($before[$field] ?? '')) {
                        self::$entries['storage'][$key . ' ' . $field . ' ' . ($hashes[$field] ?? 'gone')] = 1;
                    }
                }
                self::$storage_hashes[$key] = $hashes;
                self::$written[] = $key;
            }
        }

        // what the unit adds to the counts: loops and calls set them back to what they were, whatever that is
        /** @var array<string, array{int, int}> $counts_before */
        $counts_before = self::$statics['Analyzer->mixed_counts'] ?? [];
        foreach (ProjectAnalyzer::getInstance()->getCodebase()->analyzer->getMixedCounts() as $path => $counts) {
            $before = $counts_before[$path] ?? [0, 0];
            if ($counts !== $before) {
                self::$entries['coverage'][$path . ' ' . ($counts[0] - $before[0]) . ' ' . ($counts[1] - $before[1])] = 1;
            }
        }

        foreach (self::snapshot() as $name => $value) {
            if (!array_key_exists($name, self::$statics) || $value !== self::$statics[$name]) {
                self::$entries['statics'][$name] = 1;
            }
        }
        self::$statics = [];

        $hashes = [];
        $lines = [];
        foreach (self::$entries as $kind => $entries) {
            ksort($entries);
            $kind_lines = [];
            foreach ($entries as $entry => $count) {
                $kind_lines[] = (isset(self::COUNTED[$kind]) ? $count . 'x ' : '') . $entry;
            }
            $hashes[$kind] = [count($kind_lines), substr(md5(implode("\n", $kind_lines)), 0, 16)];
            $lines[$kind] = $kind_lines;
        }
        ksort($hashes);

        $dir = (string) self::dir();
        $name = Config::getInstance()->shortenFileName($unit);
        file_put_contents($dir . '/units.jsonl', json_encode([$name, $hashes]) . "\n", FILE_APPEND);
        if (getenv('PSALM_UNITLOG_ENTRIES') !== '0') {
            file_put_contents($dir . '/' . md5($name) . '.gz', gzcompress((string) json_encode($lines, \JSON_INVALID_UTF8_SUBSTITUTE), 1));
        }

        self::$entries = [];
    }

    /** Storages that changed since the unit that last read them: writes that hashing what a unit fetched misses */
    public static function checkStorages(): void
    {
        if (!self::isOn()) {
            return;
        }

        $missed = [];
        foreach (self::$storage_hashes as $key => $before) {
            $storage = self::getStorage($key);
            $hashes = $storage === null ? [] : self::hashStorage($storage);
            foreach ($hashes + $before as $field => $_) {
                if (($hashes[$field] ?? '') !== ($before[$field] ?? '')) {
                    $missed[] = $key . ' ' . $field;
                }
            }
        }
        file_put_contents((string) self::dir() . '/missed-writes', implode("\n", $missed));
    }

    /**
     * @param array<array-key, mixed> $args
     */
    public static function add(string $kind, string $op, array $args): void
    {
        $entry = $op;
        foreach ($args as $arg) {
            $entry .= ' | ' . self::encode($arg);
        }

        if (self::isDropped($kind, $op, $entry)) {
            return;
        }

        if (self::$traced === null) {
            self::$traced = (string) getenv('PSALM_UNITLOG_TRACE');
        }
        if (self::$traced !== '' && \str_contains($entry, self::$traced)) {
            file_put_contents((string) self::dir() . '/trace', self::$unit . ' ' . $entry . "\n"
                . (new \Exception())->getTraceAsString() . "\n", FILE_APPEND);
            self::$traced = '';
        }

        self::$entries[$kind][$entry] = (self::$entries[$kind][$entry] ?? 0) + 1;
    }

    private static function isDropped(string $kind, string $op, string $entry): bool
    {
        if (self::$drop === null || self::$drop[0] !== $op) {
            return false;
        }

        if (self::$dropped === null) {
            if (isset(self::$entries[$kind][$entry]) || ++self::$droppable !== self::$drop[1]) {
                return false;
            }
            self::$dropped = [(string) self::$unit, $entry];
        } elseif (self::$dropped !== [(string) self::$unit, $entry]) {
            return false;
        }

        file_put_contents((string) self::dir() . '/dropped', ++self::$drops . ' ' . implode(' ', self::$dropped) . "\n");

        return true;
    }

    private static function encode(mixed $value): string
    {
        if ($value === null) {
            return '~';
        }
        if (is_float($value) || \is_bool($value)) {
            return (string) json_encode($value);
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $key => $item) {
                $parts[] = $key . ':' . self::encode($item);
            }

            return '[' . implode(', ', $parts) . ']';
        }
        if ($value instanceof DataFlowNode) {
            return '{' . $value->id . ' ' . $value->label . ' ' . self::encode($value->code_location) . ' '
                . $value->taints . '}';
        }
        if ($value instanceof CodeLocation) {
            return '@' . $value->file_name . ':' . $value->raw_file_start . '-' . $value->raw_file_end;
        }
        if ($value instanceof Union) {
            return $value->getId(true) . ($value->from_docblock ? ' doc' : '')
                . ($value->parent_nodes ? ' <- ' . implode(',', array_keys($value->parent_nodes)) : '');
        }
        if ($value instanceof Atomic) {
            return $value->getId(true);
        }
        if ($value instanceof Context) {
            return 'in ' . ($value->calling_method_id ?? $value->calling_function_id ?? $value->self ?? '~');
        }
        if ($value instanceof CodeIssue) {
            return $value::class . ' ' . self::encode($value->code_location) . ' ' . $value->message
                . ' ' . ($value->dupe_key ?? '~') . ' ' . ($value->group_key ?? '~');
        }
        if ($value instanceof IssueData) {
            return implode(' ', [
                $value->severity, $value->type, $value->file_name . ':' . $value->from . '-' . $value->to,
                $value->line_from . ':' . $value->column_from, $value->message, $value->group_key ?? '~',
                self::encode($value->taint_trace), self::encode($value->other_references),
            ]);
        }
        if ($value instanceof PhpParser\Node) {
            return '#' . $value->getStartFilePos() . '-' . $value->getEndFilePos();
        }
        if ($value instanceof FunctionLikeStorage) {
            return 'storage of ' . ($value->cased_name ?? '~') . self::encode($value->location);
        }
        if ($value instanceof Codebase || $value instanceof DataFlowGraph) {
            return '';
        }
        if ($value instanceof UnitEnum) {
            return $value->name;
        }
        if ($value instanceof Stringable) {
            return (string) $value;
        }

        $parts = [];
        foreach ((array) $value as $key => $item) {
            $nul = strrpos((string) $key, "\0");
            $parts[] = ($nul === false ? $key : substr((string) $key, $nul + 1)) . ':' . self::encode($item);
        }

        return (new ReflectionClass($value))->getShortName() . '(' . implode(', ', $parts) . ')';
    }

    private static function getStorage(string $key): ClassLikeStorage|FileStorage|null
    {
        return match (substr($key, 0, 2)) {
            'c:' => ClassLikeStorageProvider::getAll()[substr($key, 2)] ?? null,
            'f:' => FileStorageProvider::getAll()[substr($key, 2)] ?? null,
            default => null,
        };
    }

    /**
     * One hash per property, and per member in the maps of members
     *
     * @return array<string, string>
     */
    private static function hashStorage(ClassLikeStorage|FileStorage $storage): array
    {
        $hashes = [];
        foreach ((array) $storage as $name => $value) {
            $name = (string) $name;
            if ($value === null || $value === [] || $value === false) {
                continue;
            }
            if (is_array($value) && is_object($value[\array_key_first($value)])) {
                foreach ($value as $member => $item) {
                    $hashes[$name . '/' . $member] = self::hashValue($item);
                }
            } else {
                $hashes[$name] = self::hashValue($value);
            }
        }

        return $hashes;
    }

    private static function hashValue(mixed $value): string
    {
        $seen = [];
        $context = \hash_init('xxh128');
        self::update($context, $value, $seen);

        return substr(\hash_final($context), 0, 12);
    }

    /**
     * Without what objects compute when they are first asked: the real position of a location, the id of a type
     *
     * @param array<int, true> $seen
     */
    private static function update(\HashContext $context, mixed $value, array &$seen): void
    {
        if (is_array($value)) {
            \hash_update($context, '[');
            foreach ($value as $key => $item) {
                \hash_update($context, $key . "\1");
                self::update($context, $item, $seen);
            }
            \hash_update($context, ']');
        } elseif (is_object($value)) {
            if ($value instanceof CodeLocation) {
                \hash_update($context, self::encode($value));
            } elseif ($value instanceof Union) {
                \hash_update($context, $value->getId(true) . ' ' . $value->from_docblock . $value->possibly_undefined
                    . $value->by_ref . $value->ignore_nullable_issues . $value->ignore_falsable_issues
                    . implode(',', array_keys($value->parent_nodes)) . "\1");
            } elseif ($value instanceof Atomic) {
                \hash_update($context, $value->getId(true) . "\1");
            } elseif ($value instanceof UnitEnum) {
                \hash_update($context, $value->name . "\1");
            } elseif (isset($seen[spl_object_id($value)])) {
                \hash_update($context, '^');
            } else {
                $seen[spl_object_id($value)] = true;
                \hash_update($context, $value::class);
                self::update($context, (array) $value, $seen);
            }
        } else {
            \hash_update($context, ($value === null ? '~' : (is_scalar($value) ? (string) $value : '?')) . "\1");
        }
    }

    /**
     * The static properties of Psalm and its plugins, and the properties of the objects one codebase has one of.
     * Copies of arrays: comparing them with === afterwards is immediate for those that weren't written.
     *
     * @return array<string, mixed>
     */
    private static function snapshot(): array
    {
        $classes = get_declared_classes();
        if (count($classes) !== self::$known_classes) {
            foreach (array_slice($classes, self::$known_classes) as $class) {
                $reflection = new ReflectionClass($class);
                if (!$reflection->isUserDefined()
                    || str_starts_with($class, 'Composer\\')
                    || str_starts_with($class, 'Amp\\')
                    || str_starts_with($class, 'Revolt\\')
                    || $class === self::class
                    || $class === ReadLog::class
                ) {
                    continue;
                }
                foreach ($reflection->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                    if ($property->getDeclaringClass()->name === $class) {
                        self::$static_properties[] = $property;
                    }
                }
            }
            self::$known_classes = count($classes);
        }

        $values = [];
        foreach (self::$static_properties as $property) {
            if ($property->isInitialized()) {
                $values[$property->class . '::$' . $property->name] = self::freeze($property->getValue());
            }
        }

        $project_analyzer = ProjectAnalyzer::getInstance();
        $codebase = $project_analyzer->getCodebase();
        $objects = [
            $project_analyzer, $codebase, $codebase->config, $codebase->analyzer, $codebase->classlikes,
            $codebase->methods, $codebase->functions, $codebase->properties, $codebase->scanner, $codebase->populator,
            $codebase->file_reference_provider, $codebase->file_provider, $codebase->statements_provider,
            $codebase->file_storage_provider, $codebase->classlike_storage_provider, $codebase->code_use_graph,
        ];
        if ($codebase->taint_flow_graph !== null) {
            $objects[] = $codebase->taint_flow_graph;
        }
        foreach ($objects as $object) {
            $class = (new ReflectionClass($object))->getShortName();
            foreach ((array) $object as $name => $value) {
                $nul = strrpos((string) $name, "\0");
                $values[$class . '->' . ($nul === false ? $name : substr((string) $name, $nul + 1))] = self::freeze($value);
            }
        }

        return $values;
    }

    private static function freeze(mixed $value): mixed
    {
        return $value instanceof WeakMap ? 'WeakMap of ' . count($value) : $value;
    }
}
