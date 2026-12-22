<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Closure;
use Psalm\Codebase;
use Psalm\CodeLocation;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Internal\Codebase\Functions;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\FileManipulation\FunctionDocblockManipulator;
use Psalm\Internal\FileManipulation\PropertyDocblockManipulator;
use Psalm\Internal\Fork\Pool;
use Psalm\Internal\Fork\ShutdownAnalyzerTask;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;

use function array_keys;
use function count;
use function explode;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function hash;
use function hash_file;
use function hrtime;
use function implode;
use function is_dir;
use function json_encode;
use function ksort;
use function ltrim;
use function preg_replace;
use function serialize;
use function strlen;
use function strtolower;
use function substr;

/**
 * PoC: the results of an analysis kept per file, and taken from an earlier run for the files that read nothing that
 * changed since.
 *
 * Each file is analysed into empty collections, as a worker that analyses this file only would do. The main process
 * then merges the results in path order, as it merges those of the workers, and goes on as ever.
 *
 * PSALM_UNIT_RECORDS=<file>  keeps the results, reads and parts there (- keeps nothing: only the merge)
 * PSALM_UNIT_BASE=<file>     takes the results of the valid files from there
 * PSALM_UNIT_STATS=<file>    writes what was analysed again and why, the sizes and the times there, as JSON
 * PSALM_UNIT_READS=<file>    only records what each file reads, as numbers of names, in an ordinary run, and writes how
 *                            many there; PSALM_UNIT_PARTS=<file> only hashes the parts, and writes how long it took
 * PSALM_UNIT_FAULT=<faults>  separated by commas: "read:<key>" hides a read, "kind:<prefix>" those of a kind,
 *                            "dispatch" has only the first virtual call of the run add the dispatch of a method
 *
 * @internal
 */
final class UnitRecords
{
    /**
     * @var array<string, array{reads: list<string>, us: int, data: string}>
     */
    private static array $units = [];

    /** @var array<string, string> the hashes of the storages, as of the end of populate */
    private static array $parts = [];

    private static int $hashed_bytes = 0;

    /** @var array<string, string> the hashes of the locations in the storages */
    private static array $locations = [];

    /** @var array<string, string>|null */
    private static ?array $class_names = null;

    /** @var array<string, array<string, array{string, mixed}>>|null constant => file => type */
    private static ?array $declared_constants = null;

    /** @var array<string, array<string, string>>|null class => class making it => arguments */
    private static ?array $news = null;

    public static function isOn(): bool
    {
        return (string) getenv('PSALM_UNIT_RECORDS') !== '' || (string) getenv('PSALM_UNIT_BASE') !== '';
    }

    /** @var array<string, int> */
    private static array $key_ids = [];

    /** @var array<string, string> packed ids of the keys each file read */
    private static array $reads = [];

    /** @var array<string, int> */
    private static array $unit_us = [];

    /**
     * An ordinary analysis, with what the measurements of the cost ask for
     *
     * @param array<string, string> $files
     * @param callable(string): mixed $analyze
     */
    public static function measure(Codebase $codebase, array $files, callable $analyze): bool
    {
        $reads_path = (string) getenv('PSALM_UNIT_READS');
        $parts_path = (string) getenv('PSALM_UNIT_PARTS');
        $times_path = (string) getenv('PSALM_UNIT_TIMES');
        if ($reads_path . $parts_path . $times_path === '') {
            return false;
        }

        // with the reads, only the parts read are hashed, when a file first reads them
        $ns = 0;
        if ($parts_path !== '' && $reads_path === '') {
            $start = hrtime(true);
            self::hashStorages();
            file_put_contents($parts_path, (int) ((hrtime(true) - $start) / 1e6) . ' ms, ' . count(self::$parts) . ' parts of ' . self::$hashed_bytes . " bytes\n", \FILE_APPEND);
        }
        foreach ($files as $path => $_) {
            $start = hrtime(true);
            if ($reads_path !== '') {
                ReadLog::start($path);
                $analyze($path);
                $ids = [];
                $reads = ReadLog::stop();
                foreach ($reads as $key => $_read) {
                    $ids[] = self::$key_ids[$key] ??= count(self::$key_ids);
                }
                if ($parts_path !== '') {
                    $hash_start = hrtime(true);
                    foreach ($reads as $key => $_read) {
                        self::hashPart($key[0] === '*' || $key[0] === '!' ? 'n:' : $key);
                    }
                    $ns += hrtime(true) - $hash_start;
                }
                self::$reads[$path] = \pack('V*', ...$ids);
            } else {
                $analyze($path);
            }
            self::$unit_us[$path] = (int) ((hrtime(true) - $start) / 1000);
        }
        if ($ns > 0) {
            file_put_contents($parts_path, (int) ($ns / 1e6) . ' ms, ' . count(self::$parts) . ' parts of ' . self::$hashed_bytes . " bytes, only those read\n", \FILE_APPEND);
        }
        if ($reads_path !== '') {
            file_put_contents($reads_path, count(self::$key_ids) . ' keys, ' . strlen(implode('', self::$reads)) / 4 . " pairs\n", \FILE_APPEND);
        }
        if ($times_path !== '') {
            file_put_contents($times_path, json_encode(self::$unit_us));
        }

        return true;
    }

    public static function hasFault(string $fault): bool
    {
        return \in_array($fault, explode(',', (string) getenv('PSALM_UNIT_FAULT')), true);
    }

    /**
     * @param array<string, string> $files
     * @param callable(string): mixed $analyze
     */
    public static function run(Codebase $codebase, array $files, callable $analyze): void
    {
        $stats = ['units' => count($files), 'again' => [], 'us' => 0, 'us_again' => 0];
        $serializer = Pool::createSerializer();
        ksort($files);

        $start = hrtime(true);
        self::hashStorages();
        $stats['parts_ms'] = (int) ((hrtime(true) - $start) / 1e6);
        $stats['parts'] = count(self::$parts);

        /** @var array{units: array<string, array{reads: list<string>, us: int, data: string}>, parts: array<string, string>} $base */
        $base = ['units' => [], 'parts' => []];
        $base_path = (string) getenv('PSALM_UNIT_BASE');
        if ($base_path !== '') {
            $base = $serializer->unserialize((string) file_get_contents($base_path));
        }

        $start = hrtime(true);
        $current = [];
        foreach ($files as $path => $_) {
            $unit = $base['units'][$path] ?? null;
            $why = $unit === null ? 'new' : null;
            foreach ($unit['reads'] ?? [] as $key) {
                $current[$key] ??= self::getPart($codebase, $key);
                if ($current[$key] !== $base['parts'][$key]) {
                    $why = $key;
                    break;
                }
            }
            if ($why === null) {
                self::$units[$path] = $unit;
            } else {
                $stats['again'][$path] = $why;
            }
        }
        $stats['validate_ms'] = (int) ((hrtime(true) - $start) / 1e6);

        $master = self::takeState($codebase);

        foreach ($files as $path => $_) {
            if (isset(self::$units[$path])) {
                $stats['us'] += self::$units[$path]['us'];
                continue;
            }

            $start = hrtime(true);
            ReadLog::start($path);
            $analyze($path);
            $reads = ReadLog::stop();
            $us = (int) ((hrtime(true) - $start) / 1000);
            $reads['s:' . $path] = true;

            $data = ShutdownAnalyzerTask::collect($codebase);
            // what only --alter reads
            $data['function_docblock_manipulators'] = $data['property_docblock_manipulators'] = [];
            $data['file_manipulations'] = [];
            if (getenv('PSALM_UNIT_STATS')) {
                foreach ($data as $kind => $value) {
                    $stats['bytes'][$kind] = ($stats['bytes'][$kind] ?? 0) + strlen($serializer->serialize($value));
                }
                $stats['bytes']['reads'] = ($stats['bytes']['reads'] ?? 0) + strlen($serializer->serialize(array_keys($reads)));
                $stats['reads'][] = count($reads);
                $stats['unit_us'][$path] = $us;
            }
            self::$units[$path] = [
                'reads' => self::withFault(array_keys($reads)),
                'us' => $us,
                'data' => $serializer->serialize($data),
            ];
            $stats['us'] += $us;
            $stats['us_again'] += $us;
            unset($data);
            self::takeState($codebase);
        }

        self::giveState($codebase, $master);
        $start = hrtime(true);
        foreach ($files as $path => $_) {
            $codebase->analyzer->mergeWorkerData($codebase, $serializer->unserialize(self::$units[$path]['data']));
        }
        $stats['fold_ms'] = (int) ((hrtime(true) - $start) / 1e6);

        $records_path = (string) getenv('PSALM_UNIT_RECORDS');
        if ($records_path !== '' && $records_path !== '-') {
            $parts = [];
            foreach ($files as $path => $_) {
                foreach (self::$units[$path]['reads'] as $key) {
                    $parts[$key] ??= $current[$key] ?? self::getPart($codebase, $key);
                }
            }
            $record = $serializer->serialize(['units' => self::$units, 'parts' => $parts]);
            file_put_contents($records_path, $record);
            $stats['record_bytes'] = strlen($record);
            $stats['pairs'] = 0;
            foreach (self::$units as $unit) {
                $stats['pairs'] += count($unit['reads']);
            }
        }
        if (getenv('PSALM_UNIT_STATS')) {
            file_put_contents((string) getenv('PSALM_UNIT_STATS'), json_encode($stats));
        }
        self::$units = self::$parts = [];
    }

    /**
     * @param list<string> $reads
     * @return list<string>
     */
    private static function withFault(array $reads): array
    {
        foreach (explode(',', (string) getenv('PSALM_UNIT_FAULT')) as $fault) {
            [$fault, $what] = explode(':', $fault, 2) + [1 => ''];
            if ($fault !== 'read' && $fault !== 'kind') {
                continue;
            }

            $kept = [];
            foreach ($reads as $key) {
                if ($fault === 'read' ? $key !== $what : substr($key, 0, strlen($what)) !== $what) {
                    $kept[] = $key;
                }
            }
            $reads = $kept;
        }

        return $reads;
    }

    /**
     * Empties what the analysis collects, and returns what it held
     *
     * @return array<string, mixed>
     */
    private static function takeState(Codebase $codebase): array
    {
        $state = [];

        $state['issues'] = Closure::bind(static function (): array {
            $state = [
                self::$issues_data, self::$added_fixable_issue_counts, self::$error_count, self::$emitted,
                self::$unused_suppressions, self::$used_suppressions, self::$grouped_issues, self::$held_back_issues,
            ];
            self::$issues_data = self::$added_fixable_issue_counts = self::$emitted = [];
            self::$unused_suppressions = self::$used_suppressions = [];
            self::$grouped_issues = self::$held_back_issues = [];
            self::$error_count = 0;

            return $state;
        }, null, IssueBuffer::class)();

        $state['taint'] = $codebase->taint_flow_graph;
        if ($codebase->taint_flow_graph !== null) {
            $graph = new TaintFlowGraph();
            if (self::hasFault('dispatch')) {
                Closure::bind(static function (TaintFlowGraph $from, TaintFlowGraph $to): void {
                    $to->empty_dispatches = $from->empty_dispatches;
                    $to->call_specialized_dispatches = $from->call_specialized_dispatches;
                }, null, TaintFlowGraph::class)($codebase->taint_flow_graph, $graph);
            }
            $codebase->taint_flow_graph = $graph;
        }
        $state['use'] = clone $codebase->code_use_graph;
        $codebase->code_use_graph->clear();
        $state['uses'] = $codebase->use_referencing_locations;
        $codebase->use_referencing_locations = [];
        $references = $codebase->file_reference_provider;
        $state['dependencies'] = $references->getAllMethodDependencies();
        $state['param_uses'] = $references->getAllMethodParamUses();
        $references->setMethodDependencies([]);
        $references->setMethodParamUses([]);

        $state['analyzer'] = Closure::bind(static function (Analyzer $analyzer): array {
            $state = [];
            foreach ([
                'mixed_counts', 'mixed_member_names', 'analyzed_methods', 'removed_analyzed_methods', 'file_maps',
                'possible_method_param_types', 'mutable_classes', 'used_traits',
            ] as $name) {
                $state[$name] = $analyzer->$name;
                $analyzer->$name = [];
            }

            return $state;
        }, null, Analyzer::class)($codebase->analyzer);

        $state['handlers'] = $codebase->config->getIssueHandlerSuppressions();
        $codebase->config->clearIssueHandlerSuppressions();
        $state['edits'] = FileManipulationBuffer::getVetoes();
        FileManipulationBuffer::clearCache();
        FunctionDocblockManipulator::clearCache();
        PropertyDocblockManipulator::clearCache();

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function giveState(Codebase $codebase, array $state): void
    {
        Closure::bind(static function (array $state): void {
            [
                self::$issues_data, self::$added_fixable_issue_counts, self::$error_count, self::$emitted,
                self::$unused_suppressions, self::$used_suppressions, self::$grouped_issues, self::$held_back_issues,
            ] = $state;
        }, null, IssueBuffer::class)($state['issues']);

        $codebase->taint_flow_graph = $state['taint'];
        $codebase->code_use_graph->clear();
        $codebase->code_use_graph->addGraph($state['use']);
        $codebase->use_referencing_locations = $state['uses'];
        $codebase->file_reference_provider->setMethodDependencies($state['dependencies']);
        $codebase->file_reference_provider->setMethodParamUses($state['param_uses']);

        Closure::bind(static function (Analyzer $analyzer, array $state): void {
            foreach ($state as $name => $value) {
                $analyzer->$name = $value;
            }
        }, null, Analyzer::class)($codebase->analyzer, $state['analyzer']);

        $codebase->config->combineIssueHandlerSuppressions($state['handlers']);
        FileManipulationBuffer::addVetoes($state['edits']);
    }

    /**
     * The parts are hashes of the serialized storages, without the locations in them, which go to the part `p:` of
     * their file. What the patterns miss makes a part change too often, never too rarely.
     */
    private static function hashStorages(): void
    {
        foreach (ClassLikeStorageProvider::getAll() as $name => $_) {
            self::hashPart('c:' . $name);
        }
        foreach (FileStorageProvider::getAll() as $path => $_) {
            self::hashPart('f:' . $path);
            self::hashPart('p:' . $path);
        }
        foreach (Functions::getStubbed() as $name => $_) {
            self::hashPart('fn:' . $name);
        }
    }

    private static function hashPart(string $key): void
    {
        if (isset(self::$parts[$key])) {
            return;
        }

        [$kind, $name] = explode(':', $key, 2);
        if ($kind === 'b') {
            self::hashPart('c:' . $name);

            return;
        }
        if ($kind === 'p') {
            $storage = FileStorageProvider::getAll()[$name] ?? null;
            if ($storage === null) {
                return;
            }
            self::hashPart('f:' . $name);
            $locations = self::$locations['f:' . $name];
            foreach ($storage->classlikes_in_file as $class) {
                $class = 'c:' . strtolower($class);
                self::hashPart($class);
                $locations .= self::$locations[$class] ?? '-';
            }
            self::$parts[$key] = hash('xxh128', $locations, true);

            return;
        }

        $storage = match ($kind) {
            'c' => ClassLikeStorageProvider::getAll()[$name] ?? null,
            'f' => FileStorageProvider::getAll()[$name] ?? null,
            'fn' => Functions::getStubbed()[$name] ?? null,
            default => null,
        };
        if ($storage instanceof ClassLikeStorage) {
            // the one map the scan makes of the bodies only, and only the analysis of taints reads, is a part of its own
            self::$parts['b:' . $name] = self::hash($storage->string_starts);
            $storage = clone $storage;
            $storage->string_starts = [];
            $storage->description = null;
        }
        if ($storage !== null) {
            self::$parts[$key] = self::hashStorage($storage, self::$locations[$key]);
        }
    }

    /** @param-out string $locations */
    private static function hashStorage(object $storage, ?string &$locations): string
    {
        $bytes = serialize($storage);
        self::$hashed_bytes += strlen($bytes);

        // every second piece is a location
        $pieces = \preg_split('~(O:\d+:"Psalm\\\\CodeLocation[^"]*":\d+:\{[^{}]*\})~', $bytes, -1, \PREG_SPLIT_DELIM_CAPTURE);
        $locations = $bytes = '';
        foreach ($pieces as $i => $piece) {
            if (($i & 1) === 1) {
                $locations .= $piece;
                $bytes .= 'N;';
            } else {
                $bytes .= $piece;
            }
        }
        $locations = hash('xxh128', $locations, true);

        $bytes = preg_replace(
            '~"(?:\0[^\0]*\0)?(?:offset_start|offset_end|line_number|start_offset|end_offset|uses_start|uses_end'
                . '|namespace_first_stmt_start|docblock_line_number)";i:\d+;~',
            '',
            $bytes,
        );
        if ($storage instanceof FileStorage) {
            // the hash of the whole file, and what is keyed by an offset
            $bytes = preg_replace(
                ['~"hash";s:32:"[0-9a-f]{32}";~', '~i:\d+;(?=O:\d+:"Psalm\\\\Aliases")~'],
                '',
                $bytes,
            );
        }
        if (\str_contains($bytes, ':-:closure')) {
            // closures are named by their offset
            $bytes = preg_replace('~\d+:"([^":]*):\d+:\d+(?=:-:closure)~', ':"$1', $bytes);
        }
        if (\str_contains($bytes, 'suppressed_issues";a:')) {
            // keyed by offset
            $bytes = \preg_replace_callback(
                '~suppressed_issues";a:\d+:\{(?:i:\d+;s:\d+:"[^"]*";)+\}~',
                static fn(array $match): string => (string) preg_replace('~i:\d+;~', '', $match[0]),
                $bytes,
            );
        }

        return hash('xxh128', $bytes, true);
    }

    private static function hash(mixed $value): string
    {
        return hash('xxh128', serialize($value), true);
    }

    /**
     * The hash of what a read of the key gives, a hash of its own for nothing
     */
    private static function getPart(Codebase $codebase, string $key): string
    {
        [$kind, $name] = $key[0] === '*' ? ['*', substr($key, 1)] : explode(':', $key, 2);

        switch ($kind) {
            case '!c':
                return self::$parts['c:' . $name] ?? '-';

            case 'b':
            case 'c':
            case 'f':
            case 'p':
            case 'fn':
                return self::$parts[$key] ?? '-';

            case 's':
                return file_exists($name) ? (string) hash_file('xxh128', $name, true) : '-';

            case 'e':
                return (file_exists($name) ? '1' : '0') . (is_dir($name) ? '1' : '0');

            case 'k':
                return self::hash([
                    $codebase->getStubbedConstantType($name)?->getId(true),
                    $codebase->getUnresolvedGlobalConstant($name),
                    $codebase->isDeprecatedGlobalConstant($name),
                ]);

            case 'n':
                self::$class_names ??= Closure::bind(static function (ClassLikes $classlikes): array {
                    $names = [];
                    foreach ($classlikes->classlike_kinds as $name => $kinds) {
                        $names[strtolower($name)][] = $name . ' ' . $kinds;
                    }
                    foreach ($classlikes->classlike_kinds_lc as $name => $kind) {
                        $names[$name][] = 'last ' . $kind;
                    }
                    foreach ($classlikes->classlike_aliases_map as $name => $class) {
                        $names[$name][] = 'alias of ' . $class;
                    }
                    foreach ($classlikes->existing_classlike_aliases as $name => $_) {
                        $names[strtolower($name)][] = 'alias ' . $name;
                    }
                    foreach ($classlikes->never_declared_classlikes as $name => $_) {
                        $names[$name][] = 'never declared';
                    }

                    return \array_map(static fn(array $facts): string => implode(',', $facts), $names);
                }, null, ClassLikes::class)($codebase->classlikes);

                return self::$class_names[ltrim($name, '\\')] ?? '-';

            case 'd':
                if (self::$declared_constants === null) {
                    self::$declared_constants = [];
                    foreach (FileStorageProvider::getAll() as $path => $storage) {
                        foreach ($storage->constants as $constant => $type) {
                            self::$declared_constants[$constant][$path] = [
                                $type->getId(true),
                                $storage->unresolved_constants[$constant] ?? null,
                            ];
                        }
                    }
                }

                return self::hash([
                    self::$declared_constants[$name] ?? null,
                    isset($codebase->getAllStubbedConstants()[$name]),
                    \array_key_exists($name, $codebase->config->getPredefinedConstants()),
                ]);

            case 'w':
                if (self::$news === null) {
                    self::$news = [];
                    foreach (ClassLikeStorageProvider::getAll() as $class => $storage) {
                        foreach ($storage->string_starts as $start => $calls) {
                            if (substr($start, 0, 4) === 'new:') {
                                self::$news[substr($start, 4)][$class] = $calls;
                            }
                        }
                    }
                }

                return self::hash(self::$news[$name] ?? null);

            case '*':
                $prefix = $name === 'classes' ? 'c:' : 'f:';
                $parts = [];
                foreach (self::$parts as $part => $hash) {
                    if ($part[0] . $part[1] === $prefix) {
                        $parts[$part] = $hash;
                    }
                }
                ksort($parts);

                return self::hash($parts);
        }

        throw new \LogicException('No part for ' . $key);
    }
}
