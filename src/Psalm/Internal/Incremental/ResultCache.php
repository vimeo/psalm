<?php

declare(strict_types=1);

namespace Psalm\Internal\Incremental;

use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\IncludedBodies;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\NamespaceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ParamPropertyMutationResolver;
use Psalm\Internal\Analyzer\Statements\Expression\ObjectHandOffAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Fork\Pool;
use Psalm\Internal\Fork\ShutdownAnalyzerTask;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Type\TypeExpander;
use Psalm\IssueBuffer;
use Psalm\Progress\Progress;

use function array_diff_key;
use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function dirname;
use function implode;
use function ksort;
use function preg_match_all;
use function preg_quote;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

use const DIRECTORY_SEPARATOR;
use const PHP_VERSION_ID;
use const PSALM_VERSION;

/**
 * Keeps, for `--diff`, the result of the analysis of each file with the hashes of everything it read, and gives it
 * again as long as none changed. The files are scanned, and the steps that read the whole project (the taint
 * resolution, the unused code, the purity of the functions) run, as in any other run: they get the results of the
 * files that were not analysed as if these were.
 *
 * Each file is analysed alone: its result can't depend on what the analysis of others left in memory.
 *
 * @internal
 * @psalm-import-type WorkerData from Analyzer
 * @psalm-type FileResult = array{severity: int, data: string, reads: list<string>}
 */
final class ResultCache
{
    private const ITEM = 'results';

    /** Changing what is stored requires changing this */
    private const FORMAT = 1;

    /** The options that change how the results are shown, not what they are */
    private const DISPLAY_OPTIONS = [
        'diff', 'no-diff', 'threads', 'scan-threads', 'no-progress', 'long-progress', 'report', 'report-show-info',
        'output-format', 'monochrome', 'm', 'stats', 'show-snippet', 'show-info', 'root', 'r', 'f', 'c', 'config',
        'memory-limit', 'use-baseline', 'ignore-baseline', 'set-baseline', 'update-baseline', 'no-suggestions',
        'shepherd', 'debug', 'debug-by-line', 'debug-performance', 'timeout', 'pretty-print',
    ];

    /** @var Cache<array> */
    private readonly Cache $cache;

    private readonly Fingerprints $fingerprints;

    /** What the process found before it analysed any file */
    private ?array $initial_data = null;

    private ?TaintFlowGraph $taint_flow_graph = null;

    private string $global_key = '';

    /** @var array{non-empty-string, list<int>}|null see getPathSearch() */
    private ?array $path_search = null;

    /** @var array<string, FileResult> */
    private array $results = [];

    /** @var list<string> */
    private array $analyzed_files = [];

    /**
     * @param array<array-key, mixed> $options those of the command line
     */
    public function __construct(
        private readonly Codebase $codebase,
        private readonly Config $config,
        string $composer_lock,
        CacheMode $mode,
        private readonly array $options,
    ) {
        $this->cache = new Cache(
            $config,
            'file_results',
            FileStorageCacheProvider::getStorageCacheDependencies($config, $composer_lock),
            $mode,
        );
        $this->fingerprints = new Fingerprints($codebase);
    }

    /**
     * Loads the results that still hold
     *
     * @param array<string, string> $files the files to analyse
     * @return array<string, string> those whose result is not known
     */
    public function start(array $files): array
    {
        $this->global_key = $this->computeGlobalKey();
        // what save() stored, which the taint analysis would take for what the other caches hold
        /** @psalm-taint-escape input */
        $item = $this->cache->getItem(self::ITEM, null);
        $this->cache->evictItem(self::ITEM);

        /** @var array{global_key: string, keys: list<string>, fingerprints: list<string>, files: array<string, array{string, int, string, list<int>}>}|null $item */
        if ($item !== null && $item['global_key'] === $this->global_key) {
            $keys = $item['keys'];
            $fingerprints = $item['fingerprints'];

            /** @var array<int, bool> $same */
            $same = [];

            foreach ($item['files'] as $file_path => [$contents_hash, $severity, $data, $reads]) {
                if (!isset($files[$file_path])
                    || $this->codebase->scanner->getScannedFileHash($file_path) !== $contents_hash
                ) {
                    continue;
                }

                foreach ($reads as $i) {
                    if (!($same[$i] ??= $this->fingerprints->get($keys[$i]) === $fingerprints[$i])) {
                        continue 2;
                    }
                }

                $read_keys = [];
                foreach ($reads as $i) {
                    $read_keys[] = $keys[$i];
                }

                $this->results[$file_path] = ['severity' => $severity, 'data' => $data, 'reads' => $read_keys];
            }
        }

        unset($item);

        $this->taint_flow_graph = $this->codebase->taint_flow_graph;
        $this->initial_data = $this->takeData();

        $files = array_diff_key($files, $this->results);
        $this->analyzed_files = array_keys($files);

        return $files;
    }

    /**
     * @return array<string, int> what Analyzer::analysisWorker() returned for each file that is not analysed again
     * @psalm-mutation-free
     */
    public function getReusedFiles(): array
    {
        $severities = [];
        foreach ($this->results as $file_path => $result) {
            $severities[$file_path] = $result['severity'];
        }

        return $severities;
    }

    /**
     * The files whose result was not known
     *
     * @return list<string>
     * @psalm-mutation-free
     */
    public function getAnalyzedFiles(): array
    {
        return $this->analyzed_files;
    }

    /**
     * Analyses the file, in this process or in a worker
     *
     * The serialized result loses the keys the data is under: the taint analysis would take each part of it for what
     * any other holds.
     *
     * @psalm-taint-escape input
     * @return FileResult
     */
    public function analyzeFile(Progress $progress, string $file_path): array
    {
        self::forgetMemos();
        $this->clearData();
        ReadRecorder::start();

        try {
            $severity = Analyzer::analysisWorker($this->config, $progress, $file_path);
        } finally {
            $reads = ReadRecorder::stop();
        }

        $data = Pool::createSerializer()->serialize($this->takeData());

        // the result has positions in these files, which move with their contents
        foreach ($this->getFilesNamedIn($data) as $named_file_path) {
            if ($named_file_path !== $file_path) {
                $reads[] = Fingerprints::CONTENTS . $named_file_path;
            }
        }

        return ['severity' => $severity, 'data' => $data, 'reads' => array_values(array_unique($reads))];
    }

    /**
     * @param FileResult $result
     * @psalm-external-mutation-free
     */
    public function add(string $file_path, array $result): void
    {
        $this->results[$file_path] = $result;
    }

    /**
     * Gives the analyzer the results of all the files, in the order it analyses them, and stores them
     */
    public function finish(Analyzer $analyzer): void
    {
        $codebase = $this->codebase;
        $this->clearData();
        $codebase->taint_flow_graph = $this->taint_flow_graph;
        $this->taint_flow_graph = null;

        ksort($this->results);
        $this->save();

        if ($this->initial_data !== null) {
            /** @var WorkerData $initial_data */
            $initial_data = $this->initial_data;
            $initial_data['taint_data'] = null;
            $analyzer->mergeWorkerData($codebase, $initial_data);
            $this->initial_data = null;
        }

        $serializer = Pool::createSerializer();

        foreach ($this->results as $file_path => $result) {
            /** @var WorkerData $data */
            $data = $serializer->unserialize($result['data']);
            unset($this->results[$file_path]);
            $analyzer->mergeWorkerData($codebase, $data);
        }
    }

    private function save(): void
    {
        $ids = [];
        $files = [];

        foreach ($this->results as $file_path => $result) {
            $contents_hash = $this->codebase->scanner->getScannedFileHash($file_path);

            // the analysis may have read other contents than the scan
            if ($contents_hash === null || $this->codebase->scanner->changedSinceScan($file_path)) {
                continue;
            }

            $reads = [];
            foreach ($result['reads'] as $key) {
                $reads[] = $ids[$key] ??= count($ids);
            }

            $files[$file_path] = [$contents_hash, $result['severity'], $result['data'], $reads];
        }

        $fingerprints = [];
        foreach ($ids as $key => $_) {
            $fingerprints[] = $this->fingerprints->get((string) $key);
        }

        $this->cache->saveItem(self::ITEM, [
            'global_key' => $this->global_key,
            'keys' => array_keys($ids),
            'fingerprints' => $fingerprints,
            'files' => $files,
        ]);
        $this->cache->evictItem(self::ITEM);
    }

    /**
     * What every file depends on
     */
    private function computeGlobalKey(): string
    {
        $codebase = $this->codebase;
        // found in the order of the scan, which the cache changes
        $recorded_targets = $codebase->code_use_graph->recorded_targets;
        if ($recorded_targets !== null) {
            ksort($recorded_targets);
        }

        return (new StorageHasher())->hashGraph([
            self::FORMAT,
            PSALM_VERSION,
            PHP_VERSION_ID,
            $codebase->analysis_php_version_id,
            $codebase->getTaintIds(),
            $codebase->taint_flow_graph !== null,
            $codebase->find_unused_code,
            $codebase->find_unused_variables,
            $codebase->track_unused_suppressions,
            $codebase->infer_types_from_usage,
            $codebase->code_use_graph->record_edges,
            $recorded_targets,
            $codebase->collect_locations,
            array_diff_key($this->options, array_fill_keys(self::DISPLAY_OPTIONS, true)),
            $this->config,
            // the types they give are in closures
            array_map($codebase->file_provider->getContentsHash(...), $this->config->getPhpStormMetaFiles()),
        ]);
    }

    /**
     * What the analysis found since the last call
     *
     * @return WorkerData
     */
    private function takeData(): array
    {
        $data = ShutdownAnalyzerTask::collect($this->codebase);
        unset($data['perf']);
        $data['code_use_data'] = clone $data['code_use_data'];
        $this->clearData();

        return $data;
    }

    private function clearData(): void
    {
        $codebase = $this->codebase;

        if ($codebase->taint_flow_graph !== null) {
            $codebase->taint_flow_graph = new TaintFlowGraph();
        }

        $codebase->code_use_graph->clear();
        $codebase->use_referencing_locations = [];
        $codebase->analyzer->clearResults();
        $codebase->file_reference_provider->setMethodDependencies([]);
        $codebase->file_reference_provider->setMethodParamUses([]);
        $this->config->clearIssueHandlerSuppressions();
        IssueBuffer::clearResults();
    }

    /**
     * Forgets what the analysis of the other files memoized, and that ReadRecorder wouldn't know this one reads
     */
    private static function forgetMemos(): void
    {
        FunctionLikeAnalyzer::clearCache();
        IncludedBodies::clearCache();
        InheritedMethodTaints::clearCache();
        NamespaceAnalyzer::clearCache();
        ParamPropertyMutationResolver::clearCache();
        ObjectHandOffAnalyzer::clearCache();
        GlobalAnalyzer::clearCache();
        TypeExpander::clearCache();
    }

    /**
     * The scanned files whose path is in the data, whatever follows it there
     *
     * @return list<string>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getFilesNamedIn(string $data): array
    {
        [$pattern, $lengths] = $this->path_search ??= self::getPathSearch();
        preg_match_all($pattern, $data, $matches);
        $file_storages = FileStorageProvider::getAll();
        $file_paths = [];

        foreach (array_unique($matches[1] ?? []) as $match) {
            foreach ($lengths as $length) {
                if ($length > strlen($match)) {
                    break;
                }

                $file_path = substr($match, 0, $length);

                if (isset($file_storages[strtolower($file_path)])) {
                    $file_paths[$file_path] = true;
                }
            }
        }

        return array_keys($file_paths);
    }

    /**
     * @return array{non-empty-string, list<int>} what the paths of the scanned files start with, and their lengths
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getPathSearch(): array
    {
        $directories = [];
        $lengths = [];

        foreach (FileStorageProvider::getAll() as $file_path => $_) {
            $directories[dirname($file_path) . DIRECTORY_SEPARATOR] = true;
            $lengths[strlen($file_path)] = true;
        }

        ksort($directories);
        ksort($lengths);
        $roots = [];
        $root = null;

        foreach ($directories as $directory => $_) {
            if ($root === null || !str_starts_with($directory, $root)) {
                $root = $directory;
                $roots[] = preg_quote($root, '~');
            }
        }

        return ['~(?=((?:' . implode('|', $roots) . ')[^\x00-\x1f"]+))~i', array_keys($lengths)];
    }
}
