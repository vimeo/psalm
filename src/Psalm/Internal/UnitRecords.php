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
use Psalm\Internal\Overlay\IssueDiff;
use Psalm\Internal\Overlay\StorageFingerprint;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\IssueBuffer;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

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
use function is_array;
use function is_dir;
use function is_object;
use function json_encode;
use function ksort;
use function ltrim;
use function serialize;
use function spl_object_id;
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

    /** @var array<string, string>|null */
    private static ?array $class_names = null;

    public static function isOn(): bool
    {
        return (string) getenv('PSALM_UNIT_RECORDS') !== '' || (string) getenv('PSALM_UNIT_BASE') !== '';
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
        self::hashStorages($codebase);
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
     * The parts of the codebase that files read and the analysis may change: hashed before it starts
     */
    private static function hashStorages(Codebase $codebase): void
    {
        foreach (ClassLikeStorageProvider::getAll() as $name => $storage) {
            $path = ($storage->stmt_location ?? $storage->location)?->file_path;
            self::$parts['c:' . $name] = self::hash(self::withoutPositions($codebase, $path, $storage));
        }
        foreach (FileStorageProvider::getAll() as $path => $storage) {
            self::$parts['f:' . $path] = self::hash(self::withoutPositions($codebase, $storage->file_path, $storage));
            $positions = [];
            $seen = [];
            self::collectPositions($storage, $positions, $seen);
            foreach ($storage->classlikes_in_file as $name) {
                self::collectPositions(ClassLikeStorageProvider::getAll()[strtolower($name)] ?? null, $positions, $seen);
            }
            self::$parts['p:' . $path] = self::hash($positions);
        }
        foreach ((new \ReflectionClass(Functions::class))->getStaticPropertyValue('stubbed_functions') as $name => $storage) {
            self::$parts['fn:' . $name] = self::hash(self::withoutPositions($codebase, $storage->location?->file_path, $storage));
        }
    }

    private static function withoutPositions(Codebase $codebase, ?string $path, object $storage): mixed
    {
        static $strip = null;
        $strip ??= Closure::bind(
            static fn(Codebase $codebase, array $generated, object $storage): mixed
                => self::withoutPositions($codebase, $generated, $storage),
            null,
            StorageFingerprint::class,
        );

        return $strip($codebase, $path === null ? [] : IssueDiff::getGeneratedNames([$path]), $storage);
    }

    /**
     * @param list<int> $positions
     * @param array<int, true> $seen
     */
    private static function collectPositions(mixed $value, array &$positions, array &$seen): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_array($item) || is_object($item)) {
                    self::collectPositions($item, $positions, $seen);
                }
            }
        } elseif ($value instanceof CodeLocation) {
            $positions[] = $value->raw_file_start;
            $positions[] = $value->raw_file_end;
            $positions[] = $value->raw_line_number;
        } elseif (is_object($value) && !$value instanceof Union && !$value instanceof Atomic
            && !isset($seen[spl_object_id($value)])
        ) {
            $seen[spl_object_id($value)] = true;
            self::collectPositions((array) $value, $positions, $seen);
        }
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

                    return \array_map(static fn(array $facts): string => \implode(',', $facts), $names);
                }, null, ClassLikes::class)($codebase->classlikes);

                return self::$class_names[ltrim($name, '\\')] ?? '-';

            case '*':
                $prefix = $name === 'classes' || $name === 'news' ? 'c:' : 'f:';
                $parts = [];
                foreach (self::$parts as $part => $hash) {
                    if ($part[0] . $part[1] === $prefix) {
                        $parts[$part] = $name === 'constants' || $name === 'news' ? self::getListed($name, substr($part, 2)) : $hash;
                    }
                }
                ksort($parts);

                return self::hash($parts);
        }

        throw new \LogicException('No part for ' . $key);
    }

    /**
     * What the names of all the constants, and the `new` of all the classes, take from one file or class
     *
     * @return array<string>
     */
    private static function getListed(string $list, string $name): array
    {
        return $list === 'constants'
            ? array_keys(FileStorageProvider::getAll()[$name]->constants ?? [])
            : ClassLikeStorageProvider::getAll()[$name]->string_starts ?? [];
    }
}
