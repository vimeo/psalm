<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Amp\NullCancellation;
use InvalidArgumentException;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Exception\CodeException;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeAnalyzer;
use Psalm\Internal\CacheIdentity;
use Psalm\Internal\Crash\CrashContext;
use Psalm\Internal\Diff\FileStatementsDiffer;
use Psalm\Internal\FileChangedDuringRunException;
use Psalm\Internal\FileManipulation\ClassDocblockManipulator;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\FileManipulation\FunctionDocblockManipulator;
use Psalm\Internal\FileManipulation\PropertyDocblockManipulator;
use Psalm\Internal\FileManipulation\UnifiedDiffRenderer;
use Psalm\Internal\Fork\AnalyzerTask;
use Psalm\Internal\Fork\InitAnalyzerTask;
use Psalm\Internal\Fork\Pool;
use Psalm\Internal\Fork\ShutdownAnalyzerTask;
use Psalm\Internal\Fork\Snapshot;
use Psalm\Internal\Fork\TaskCrashedException;
use Psalm\Internal\LanguageServer\Progress as LanguageServerProgress;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Internal\Preloader;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\IssueBuffer;
use Psalm\Progress\Phase;
use Psalm\Progress\Progress;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;
use Throwable;
use UnexpectedValueException;

use function Amp\Future\await;
use function array_diff_assoc;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_merge;
use function array_pop;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function implode;
use function ksort;
use function number_format;
use function pathinfo;
use function preg_replace;
use function sort;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function usort;

use const PATHINFO_EXTENSION;
use const PHP_EOL;
use const PHP_INT_MAX;

/**
 * @psalm-type  TaggedCodeType = array<int, array{0: int, 1: non-empty-string}>
 *
 * @psalm-type  FileMapType = array{
 *      0: TaggedCodeType,
 *      1: TaggedCodeType,
 *      2: array<int, array{0: int, 1: non-empty-string, 2: int}>
 * }
 *
 * @psalm-type  WorkerData = array{
 *      issues: array<string, list<IssueData>>,
 *      fixable_issue_counts: array<string, int>,
 *      mixed_counts: array<string, array{0: int, 1: int}>,
 *      mixed_member_names: array<string, array<string, bool>>,
 *      file_manipulations: array<string, FileManipulation[]>,
 *      file_manipulation_vetoes: array<string, array<string, true>>,
 *      method_dependencies: array<string, array<string,bool>>,
 *      method_param_uses: array<string, array<int, array<string, string>>>,
 *      analyzed_methods: array<string, array<string, int>>,
 *      removed_analyzed_methods: array<string, array<string, true>>,
 *      file_maps: array<string, FileMapType>,
 *      possible_method_param_types: array<string, array<int, Union>>,
 *      code_use_data: CodeUseGraph,
 *      use_referencing_locations: array<lowercase-string, array<string, CodeLocation>>,
 *      taint_data: ?TaintFlowGraph,
 *      unused_suppressions: array<string, array<int, int>>,
 *      used_suppressions: array<string, array<int, bool>>,
 *      function_docblock_manipulators: array<string, array<int, FunctionDocblockManipulator>>,
 *      property_docblock_manipulators: array<string, array<int, PropertyDocblockManipulator>>,
 *      mutable_classes: array<string, CapabilitySet>,
 *      issue_handlers: array{type: string, index: int, count: int}[],
 *      perf?: WorkerPerf,
 * }
 */

/**
 * Called in the analysis phase of Psalm's execution
 *
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 * @psalm-import-type WorkerPerf from Perf\Collector
 */
final class Analyzer
{
    /**
     * Used to store counts of mixed vs non-mixed variables
     *
     * @var array<string, list{int, int}>
     */
    private array $mixed_counts = [];

    /**
     * Used to store member names of mixed property/method access
     *
     * @var array<string, array<string, bool>>
     */
    private array $mixed_member_names = [];

    /**
     * Those this process removed: the one it was forked from still has them
     *
     * @var array<string, array<string, true>>
     */
    private array $removed_analyzed_methods = [];

    /**
     * The analysed methods this process had when it was forked
     *
     * @var array<string, array<string, int>>
     */
    private array $inherited_analyzed_methods = [];

    /**
     * The file maps this process had when it was forked
     *
     * @var array<string, FileMapType>
     */
    private array $inherited_file_maps = [];

    /**
     * We analyze more files than we necessarily report errors in
     *
     * @var array<string, string>
     */
    private array $files_to_analyze = [];

    /**
     * We can show analysis results on more files than we analyze
     * because the results can be cached
     *
     * @var array<string, string>
     */
    private array $files_with_analysis_results = [];

    /**
     * We may update fewer files than we analyse (i.e. for dead code detection)
     *
     * @var array<string>|null
     */
    private ?array $files_to_update = null;

    /**
     * @var array<string, true>
     */
    private array $changed_files = [];

    /**
     * The files of a diff run that changed since the previous run, which still exist, and whether the parser cache
     * holds the statements of the contents the previous run scanned
     *
     * @var array<string, bool>
     */
    private array $files_changed_since_previous_run = [];

    /**
     * The contents that the files changed by a dry run have on disk
     *
     * @var array<string, string>
     */
    private array $original_contents = [];

    /**
     * @var array<string, array<string, int>>
     */
    private array $analyzed_methods = [];

    /**
     * @var array<string, array<int, IssueData>>
     */
    private array $existing_issues = [];

    /**
     * The code use graph nodes whose cached analysis is out of date, besides those the changed members give
     *
     * @var array<string, true>
     */
    private array $invalidated_nodes = [];

    /**
     * @var array<string, array<int, array{0: int, 1: non-empty-string}>>
     */
    private array $reference_map = [];

    /**
     * @var array<string, array<int, array{0: int, 1: non-empty-string}>>
     */
    private array $type_map = [];

    /**
     * @var array<string, array<int, array{0: int, 1: non-empty-string, 2: int}>>
     */
    private array $argument_map = [];

    /**
     * @var array<string, array<int, Union>>
     */
    public array $possible_method_param_types = [];

    /**
     * Whether usage-inferred param types are recorded for a declaring method (lowercase id)
     *
     * @var array<lowercase-string, bool>
     */
    private array $param_type_inference_targets = [];

    /**
     * @var array<string, CapabilitySet>
     */
    public array $mutable_classes = [];

    public bool $analyzed_data_consolidated = false;

    /**
     * Whether the analysis leaves out project files, which may hold the other classes using a trait
     */
    public bool $analyzes_part_of_the_project = false;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Config $config,
        private readonly FileProvider $file_provider,
        private readonly FileStorageProvider $file_storage_provider,
        private readonly Progress $progress,
    ) {
    }

    /**
     * @param array<string, string> $files_to_analyze
     * @psalm-external-mutation-free
     */
    public function addFilesToAnalyze(array $files_to_analyze): void
    {
        $this->files_to_analyze += $files_to_analyze;
        $this->files_with_analysis_results += $files_to_analyze;
    }

    /**
     * @param array<string, string> $files_to_analyze
     * @psalm-external-mutation-free
     */
    public function addFilesToShowResults(array $files_to_analyze): void
    {
        $this->files_with_analysis_results += $files_to_analyze;
    }

    /**
     * @param array<string, bool> $file_paths see $files_changed_since_previous_run
     * @psalm-external-mutation-free
     */
    public function setFilesChangedSincePreviousRun(array $file_paths): void
    {
        $this->files_changed_since_previous_run = $file_paths;
    }

    /**
     * @param array<string> $files_to_update
     * @psalm-external-mutation-free
     */
    public function setFilesToUpdate(array $files_to_update): void
    {
        $files_to_update = array_unique($files_to_update);
        sort($files_to_update);
        $this->files_to_update = $files_to_update;
    }

    /**
     * @psalm-mutation-free
     */
    public function canReportIssues(string $file_path): bool
    {
        return isset($this->files_with_analysis_results[$file_path]);
    }

    /**
     * A file of the project, or analysed: its class declarations are not alternatives to those of a dependency
     *
     * @psalm-mutation-free
     */
    public function isOwnCodeFile(string $file_path): bool
    {
        return isset($this->files_with_analysis_results[$file_path]) || $this->config->isInProjectDirs($file_path);
    }

    public function analyzeFiles(
        ProjectAnalyzer $project_analyzer,
        int $pool_size,
        bool $alter_code,
        bool $consolidate_analyzed_data = false,
        bool $in_copy = false,
    ): void {
        Perf\Collector::stage('analysis.setup');

        $codebase = $project_analyzer->getCodebase();

        $scanned = $codebase->scanner->getScannedFiles();
        $changed_files = [];

        // a file that was gone when its scan came, and is back, is analysed against a codebase without it, whether
        // it is a file to analyse or one that a file to analyse depends on
        foreach ($this->files_to_analyze + $codebase->scanner->getVanishedFiles() as $file_path => $_) {
            if (!isset($scanned[$file_path])
                && $this->file_provider->fileExists($file_path)
                && !$this->file_provider->isDirectory($file_path)
            ) {
                $changed_files[] = $this->config->shortenFileName($file_path);
            }
        }

        if ($changed_files) {
            throw new FileChangedDuringRunException(
                count($changed_files) === 1
                    ? $changed_files[0] . ' changed while Psalm was running. Run Psalm again.'
                    : 'These files changed while Psalm was running. Run Psalm again.'
                        . PHP_EOL . '  ' . implode(PHP_EOL . '  ', $changed_files),
            );
        }

        $this->loadCachedResults($project_analyzer);

        if ($alter_code) {
            $project_analyzer->interpretRefactors();
        }

        $this->files_to_analyze = array_filter(
            $this->files_to_analyze,
            $this->file_provider->fileExists(...),
        );

        // the private methods only running from the command line are found in the code use graph, if any method
        // is known to (see CliOutput::getCliOnlyMethods()): from the edges to the private methods
        if ($codebase->taint_flow_graph
            && !$codebase->code_use_graph->record_edges
            && CliOutput::declaresCliOnlyMethods($codebase)
        ) {
            $codebase->code_use_graph->recorded_targets = CliOutput::getPrivateMethodNodes($codebase);
        }

        Perf\Collector::stage('analysis.files');
        $this->doAnalysis($project_analyzer, $pool_size, $in_copy);

        // analysisWorker() evicted the statements of each file it analysed, but the analyses of other files read some
        // of them again afterwards, which the memo of the statements for mutations holds too
        $project_analyzer->clearStatementsForMutations();
        if (!$codebase->diff_methods && !$codebase->language_server && !$codebase->server_mode) {
            $codebase->statements_provider->evictAllStatements();
        }

        $scanned_files = $codebase->scanner->getScannedFiles();

        if ($codebase->taint_flow_graph) {
            Perf\Collector::stage('taint');
            // the taint resolution, where the run peaks, reads none of what the analysis memoizes, and what runs after
            // it memoizes again what it needs
            TypeTokenizer::clearCache();
            FunctionLikeAnalyzer::clearCache();
            InternalCallMapHandler::clearCache();
            Reconciler::clearCache();
            InheritedMethodTaints::clearCache();

            $codebase->taint_flow_graph->connectSinksAndSources($codebase->progress);
        }

        Perf\Collector::stage('analysis.finish');
        Perf\Collector::step('mutation_levels');
        MutationLevelResolver::resolve($project_analyzer);

        $this->progress->finish();

        Perf\Collector::step('unused_code');

        if ($consolidate_analyzed_data) {
            $this->analyzed_data_consolidated = true;
            $project_analyzer->consolidateAnalyzedData();
        }

        Perf\Collector::step('reference_cache.write');

        foreach (IssueBuffer::getAllIssuesData() as $file_path => $file_issues) {
            $codebase->file_reference_provider->clearExistingIssuesForFile($file_path);

            foreach ($file_issues as $issue_data) {
                $codebase->file_reference_provider->addIssue($file_path, $issue_data);
            }
        }

        $codebase->file_reference_provider->setAnalyzedMethods($this->analyzed_methods);
        $codebase->file_reference_provider->setFileMaps($this->getFileMaps());
        $codebase->file_reference_provider->setTypeCoverage($this->mixed_counts);
        // the files referencing each file only tell what a changed file affects: a later run reads them from the cache,
        // a server and a diff run from memory
        $codebase->file_reference_provider->updateReferenceCache(
            $codebase,
            $codebase->file_reference_provider->cache
                || $codebase->diff_methods
                || $codebase->server_mode
                || $codebase->language_server
                ? $scanned_files
                : [],
        );

        // a setting that changed while the caches were open puts what one config gives where another one reads it
        // (the storages are keyed on fewer settings than the references)
        $components = $codebase->file_reference_provider->cache?->getComponents() ?? [];
        if ($components === []) {
            $components = $codebase->file_storage_provider->cache?->getComponents() ?? [];
        }
        $changed_settings = CacheIdentity::getChangedSettings(
            $components === [] ? [] : [...$components, ...$project_analyzer->plugin_settings],
            $this->config,
        );
        if ($changed_settings !== []) {
            $this->progress->debug(
                'Changed after the caches were opened: ' . implode(', ', $changed_settings) . PHP_EOL,
            );
        }

        Perf\Collector::step('unused_suppressions');

        if ($codebase->track_unused_suppressions) {
            IssueBuffer::processUnusedSuppressions($codebase->file_provider);
        }

        if ($codebase->diff_methods) {
            $codebase->statements_provider->resetDiffs();
        }

        if ($alter_code) {
            $this->progress->startPhase(Phase::ALTERING);

            $project_analyzer->prepareMigration();

            $files_to_update = $this->files_to_update ?? $this->files_to_analyze;

            $diff_renderer = new UnifiedDiffRenderer(
                $project_analyzer->stdout_report_options->use_color ?? false,
                $project_analyzer->stdout_report_options->in_ci ?? false,
                $project_analyzer->show_diff,
            );

            foreach ($files_to_update as $file_path) {
                $this->updateFile($file_path, $project_analyzer->dry_run, $diff_renderer);
            }

            $moved_files = $project_analyzer->migrateCode();

            if ($project_analyzer->dry_run) {
                $this->renderDryRun($diff_renderer);

                foreach ($moved_files as $from => $to) {
                    echo "\n" . $this->config->shortenFileName($from) . ' would be moved to '
                        . $this->config->shortenFileName($to) . "\n";
                }
            }
        }
    }

    private function doAnalysis(ProjectAnalyzer $project_analyzer, int $pool_size, bool $in_copy): void
    {
        $this->progress->expand(count($this->files_to_analyze));

        ksort($this->files_to_analyze);

        $codebase = $project_analyzer->getCodebase();

        $task_done_closure = $this->progress->taskDone(...);

        if ($pool_size > 1 && count($this->files_to_analyze) > $pool_size) {
            // Run analysis one file at a time, splitting the set of
            // files up among a given number of child processes.
            $pool = new Pool(
                $pool_size,
                $codebase->config->long_scan_warning,
                $project_analyzer->progress,
            );

            $this->progress->debug('Forking analysis' . "\n");

            Perf\Collector::poolStart('analysis', count($this->files_to_analyze));
            // a plugin may have added files since ProjectAnalyzer counted them
            Preloader::preload($this->progress);
            await($pool->runAll(new InitAnalyzerTask));
            Perf\Collector::poolStep('init_us');
            $remaining = count($this->files_to_analyze);
            $merged = 0;
            try {
                $pool->run(
                    $this->files_to_analyze,
                    AnalyzerTask::class,
                    function (int $issues) use ($task_done_closure, $pool, &$remaining, &$merged): void {
                        $task_done_closure($issues);

                        // run() returns only once every worker is merged, so the merge phase starts with the last
                        // file; workers merged before it are not part of it
                        if (--$remaining === 0) {
                            Perf\Collector::poolStep('run_us');
                            Perf\Collector::stage('analysis.merge');
                            $this->progress->debug('Collecting forked analysis results' . "\n");
                            $this->progress->startPhase(Phase::MERGING_THREAD_RESULTS);
                            $this->progress->expand($pool->threads - $merged);
                        }
                    },
                    final_task: new ShutdownAnalyzerTask,
                    // the results of a worker that has no files left, while the others still analyse theirs
                    consume: function (array $pool_data) use ($codebase, &$remaining, &$merged): void {
                        $this->mergeWorkerData($codebase, $pool_data);
                        $merged++;

                        if ($remaining === 0) {
                            $this->progress->taskDone(0);
                        }

                        Perf\Collector::mergeDone();
                    },
                );
            } catch (TaskCrashedException $e) {
                $this->throwUnlessFileChanged($codebase, $e);
            }

            Perf\Collector::poolEnd();
        } elseif ($in_copy && Snapshot::isSupported()) {
            $this->analyzeInCopy($codebase);
        } else {
            foreach ($this->files_to_analyze as $file_path => $_) {
                try {
                    $task_done_closure(self::analysisWorker($this->config, $this->progress, $file_path));
                } catch (CodeException $e) {
                    // an issue that throwExceptionOnError raises is a result, not a crash
                    throw $e;
                } catch (Throwable $e) {
                    $this->throwUnlessFileChanged($codebase, TaskCrashedException::inProcess($file_path, $e));
                }
            }
        }
    }

    /**
     * Analyses the files in a copy of this process, so that the event loop of this one goes on meanwhile
     */
    private function analyzeInCopy(Codebase $codebase): void
    {
        $files = $this->files_to_analyze;
        $serializer = Pool::createSerializer();

        $result = Snapshot::run(
            function () use ($codebase, $files, $serializer): string {
                // only the parent writes to the editor
                if ($this->progress instanceof LanguageServerProgress) {
                    $this->progress->setServer(null);
                }

                IssueBuffer::clear();
                InitAnalyzerTask::reset($codebase);

                foreach ($files as $file_path => $_) {
                    try {
                        self::analysisWorker($this->config, $this->progress, $file_path);
                    } catch (Throwable $e) {
                        $this->throwUnlessFileChanged($codebase, TaskCrashedException::inProcess($file_path, $e));
                    }
                }

                return $serializer->serialize(ShutdownAnalyzerTask::collect($codebase));
            },
            new NullCancellation(),
        );

        /** @var WorkerData $data */
        $data = $serializer->unserialize($result);

        $this->mergeWorkerData($codebase, $data);
    }

    /**
     * @param WorkerData $pool_data
     */
    public function mergeWorkerData(Codebase $codebase, array $pool_data): void
    {
        Perf\Collector::addWorkerData($pool_data['perf'] ?? null);

        IssueBuffer::addIssues($pool_data['issues']);
        IssueBuffer::addFixableIssues($pool_data['fixable_issue_counts']);

        if ($codebase->track_unused_suppressions) {
            IssueBuffer::addUnusedSuppressions($pool_data['unused_suppressions']);
            IssueBuffer::addUsedSuppressions($pool_data['used_suppressions']);
        }

        if ($codebase->config->find_unused_issue_handler_suppression) {
            $codebase->config->combineIssueHandlerSuppressions($pool_data['issue_handlers']);
        }

        if ($codebase->taint_flow_graph && $pool_data['taint_data']) {
            $codebase->taint_flow_graph->addGraph($pool_data['taint_data']);
        }

        $codebase->code_use_graph->addGraph($pool_data['code_use_data']);

        foreach ($pool_data['use_referencing_locations'] as $fq_class_name_lc => $locations) {
            $codebase->use_referencing_locations[$fq_class_name_lc] = $locations
                + ($codebase->use_referencing_locations[$fq_class_name_lc] ?? []);
        }

        $codebase->file_reference_provider->addMethodDependencies(
            $pool_data['method_dependencies'],
        );
        $codebase->file_reference_provider->addMethodParamUses(
            $pool_data['method_param_uses'],
        );
        $this->addMixedMemberNames(
            $pool_data['mixed_member_names'],
        );

        foreach ($pool_data['mutable_classes'] as $class => $capabilities) {
            $this->addMutableClass($class, $capabilities);
        }

        FunctionDocblockManipulator::addManipulators($pool_data['function_docblock_manipulators']);
        PropertyDocblockManipulator::addManipulators($pool_data['property_docblock_manipulators']);

        foreach ($pool_data['analyzed_methods'] as $file_path => $method_ids) {
            $this->analyzed_methods[$file_path] = $method_ids + ($this->analyzed_methods[$file_path] ?? []);
        }

        foreach ($pool_data['removed_analyzed_methods'] as $file_path => $method_ids) {
            $this->removed_analyzed_methods[$file_path]
                = ($this->removed_analyzed_methods[$file_path] ?? []) + $method_ids;
        }

        // a method that one worker removed stays removed, whichever worker is merged first
        foreach ($this->removed_analyzed_methods as $file_path => $method_ids) {
            if (isset($this->analyzed_methods[$file_path])) {
                $this->analyzed_methods[$file_path]
                    = array_diff_key($this->analyzed_methods[$file_path], $method_ids);
            }
        }

        foreach ($pool_data['mixed_counts'] as $file_path => [$mixed_count, $nonmixed_count]) {
            if (!isset($this->mixed_counts[$file_path])) {
                $this->mixed_counts[$file_path] = [$mixed_count, $nonmixed_count];
            } else {
                $this->mixed_counts[$file_path][0] += $mixed_count;
                $this->mixed_counts[$file_path][1] += $nonmixed_count;
            }
        }

        foreach ($pool_data['possible_method_param_types'] as $declaring_method_id => $possible_param_types) {
            if (!isset($this->possible_method_param_types[$declaring_method_id])) {
                $this->possible_method_param_types[$declaring_method_id] = $possible_param_types;
            } else {
                foreach ($possible_param_types as $offset => $possible_param_type) {
                    $this->possible_method_param_types[$declaring_method_id][$offset]
                        = self::combinePossibleParamTypes(
                            $this->possible_method_param_types[$declaring_method_id][$offset] ?? null,
                            $possible_param_type,
                            $codebase,
                        );
                }
            }
        }

        FileManipulationBuffer::addVetoes($pool_data['file_manipulation_vetoes']);

        foreach ($pool_data['file_manipulations'] as $file_path => $manipulations) {
            FileManipulationBuffer::add($file_path, $manipulations);
        }

        foreach ($pool_data['file_maps'] as $file_path => $file_maps) {
            [$reference_map, $type_map, $argument_map] = $file_maps;
            $this->reference_map[$file_path] = $reference_map;
            $this->type_map[$file_path] = $type_map;
            $this->argument_map[$file_path] = $argument_map;
        }
    }

    /**
     * A file that differs from the one that was scanned is analysed against storage built from the scanned contents,
     * which can crash the analysis. The crash is then reported as that change: the likely cause, not a proven one.
     */
    private function throwUnlessFileChanged(Codebase $codebase, TaskCrashedException $crash): never
    {
        if (!$codebase->scanner->changedSinceScan($crash->path)) {
            throw $crash;
        }

        $this->progress->debug($crash->getMessage() . PHP_EOL);

        throw new FileChangedDuringRunException(
            'Psalm crashed on ' . $this->config->shortenFileName($crash->path)
                . ', which changed while Psalm was running. Run Psalm again (--debug shows the crash).',
            0,
            $crash,
        );
    }

    /**
     * @param array<string, true> $node_ids
     * @psalm-external-mutation-free
     */
    public function invalidateNodes(array $node_ids): void
    {
        $this->invalidated_nodes += $node_ids;
    }

    public function loadCachedResults(ProjectAnalyzer $project_analyzer): void
    {
        $codebase = $project_analyzer->getCodebase();

        $statements_provider = $codebase->statements_provider;
        $file_reference_provider = $codebase->file_reference_provider;

        $this->removed_analyzed_methods = [];

        // Load cached data from disk
        if ($codebase->diff_methods) {
            $this->analyzed_methods = $file_reference_provider->getAnalyzedMethods();
            $this->existing_issues = $file_reference_provider->getExistingIssues();
            $file_maps = $file_reference_provider->getFileMaps();

            foreach ($file_maps as $file_path => [$reference_map, $type_map, $argument_map]) {
                $this->reference_map[$file_path] = $reference_map;
                $this->type_map[$file_path] = $type_map;
                $this->argument_map[$file_path] = $argument_map;
            }
        }

        $code_use_graph = $codebase->code_use_graph;

        $method_dependencies = $file_reference_provider->getAllMethodDependencies();

        $method_param_uses = $file_reference_provider->getAllMethodParamUses();

        $references_to_mixed_member_names = $file_reference_provider->getAllReferencesToMixedMemberNames();

        $this->mixed_counts = $file_reference_provider->getTypeCoverage();
        // Finish loading cached data from disk

        $changed_members = $statements_provider->getChangedMembers();
        $unchanged_signature_members = $statements_provider->getUnchangedSignatureMembers();

        $all_referencing_methods = $method_dependencies;

        // only needed to invalidate the references to changed members, which a run with no changed files has none of
        if ($changed_members || $unchanged_signature_members) {
            foreach ($code_use_graph->getFunctionLikeReferencesToMembers() as $member_id => $referencing_methods) {
                $all_referencing_methods[$member_id]
                    = ($all_referencing_methods[$member_id] ?? []) + $referencing_methods;
            }
        }

        foreach ($changed_members as $file_path => $members_by_file) {
            foreach ($members_by_file as $changed_member => $_) {
                if (!strpos($changed_member, '&')) {
                    continue;
                }

                [$base_class, $trait] = explode('&', $changed_member);

                foreach ($all_referencing_methods as $member_id => $_) {
                    if (!str_starts_with($member_id, $base_class . '::')) {
                        continue;
                    }

                    $member_bit = substr($member_id, strlen($base_class) + 2);

                    if (isset($all_referencing_methods[$trait . '::' . $member_bit])) {
                        $changed_members[$file_path][$member_id] = true;
                    }
                }
            }
        }

        $newly_invalidated_methods = [];

        foreach ($unchanged_signature_members as $file_unchanged_signature_members) {
            $newly_invalidated_methods = array_merge($newly_invalidated_methods, $file_unchanged_signature_members);

            foreach ($file_unchanged_signature_members as $unchanged_signature_member_id => $_) {
                // also check for things that might invalidate constructor property initialisation
                if (isset($all_referencing_methods[$unchanged_signature_member_id])) {
                    foreach ($all_referencing_methods[$unchanged_signature_member_id] as $referencing_method_id => $_) {
                        if (str_ends_with($referencing_method_id, '::__construct')) {
                            $referencing_base_classlike = explode('::', $referencing_method_id)[0];
                            $unchanged_signature_classlike = explode('::', $unchanged_signature_member_id)[0];

                            if ($referencing_base_classlike === $unchanged_signature_classlike) {
                                $newly_invalidated_methods[$referencing_method_id] = true;
                            } else {
                                try {
                                    $referencing_storage = $codebase->classlike_storage_provider->get(
                                        $referencing_base_classlike,
                                    );
                                } catch (InvalidArgumentException) {
                                    // Workaround for #3671
                                    $newly_invalidated_methods[$referencing_method_id] = true;
                                    $referencing_storage = null;
                                }

                                if (isset($referencing_storage->used_traits[$unchanged_signature_classlike])
                                    || isset($referencing_storage->parent_classes[$unchanged_signature_classlike])
                                ) {
                                    $newly_invalidated_methods[$referencing_method_id] = true;
                                }
                            }
                        }
                    }
                }
            }
        }

        $inheritors = $changed_members ? self::getInheritors($codebase, $changed_members) : [];
        $changed_classlikes = [];

        foreach ($changed_members as $file_changed_members) {
            foreach ($file_changed_members as $member_id => $_) {
                if (str_starts_with($member_id, FileStatementsDiffer::CHANGED_CLASS_PREFIX)) {
                    /** @var lowercase-string $changed_class */
                    $changed_class = substr($member_id, strlen(FileStatementsDiffer::CHANGED_CLASS_PREFIX));
                    $changed_classlikes[$changed_class] = true;
                    continue;
                }

                $newly_invalidated_methods[$member_id] = true;

                $reference_member_id = str_starts_with($member_id, FileStatementsDiffer::CHANGED_CONSTANT_PREFIX)
                    ? substr($member_id, strlen(FileStatementsDiffer::CHANGED_CONSTANT_PREFIX))
                    : $member_id;

                if (isset($all_referencing_methods[$reference_member_id])) {
                    $newly_invalidated_methods = array_merge(
                        $all_referencing_methods[$reference_member_id],
                        $newly_invalidated_methods,
                    );
                }

                // a use of the member through a class inheriting it, like `self::C` in a subclass, references the
                // member of that class
                $member_parts = explode('::', $member_id, 2);
                if (isset($member_parts[1])) {
                    foreach ($inheritors[$member_parts[0]] ?? [] as $inheritor) {
                        $inherited_member_id = $inheritor . '::' . $member_parts[1];
                        foreach ($all_referencing_methods[$inherited_member_id] ?? [] as $method_id => $_) {
                            $newly_invalidated_methods[$method_id] = true;
                        }
                    }
                }

                unset(
                    $method_dependencies[$member_id],
                    $references_to_mixed_member_names[$member_id],
                    $method_param_uses[$member_id],
                );

                $member_stub = (string) preg_replace('/::.*$/', '::*', $member_id, 1);

                if (isset($all_referencing_methods[$member_stub])) {
                    $newly_invalidated_methods = array_merge(
                        $all_referencing_methods[$member_stub],
                        $newly_invalidated_methods,
                    );
                }
            }
        }

        // This could be optimized by storing method references to files
        foreach ($file_reference_provider->getDeletedReferencedFiles() as $deleted_file) {
            foreach ($file_reference_provider->getFilesReferencingFile($deleted_file) as $file_referencing_deleted) {
                $methods_referencing_deleted = $this->analyzed_methods[$file_referencing_deleted] ?? [];
                foreach ($methods_referencing_deleted as $method_referencing_deleted => $_) {
                    $newly_invalidated_methods[$method_referencing_deleted] = true;
                }
            }

            $code_use_graph->removeReferencesFromFile($deleted_file);
        }

        // the members a changed file changed are known only from comparing its statements with those the previous run
        // saw, which the parser cache keeps of no file in a vendor directory (an extra file can be one), of none
        // without the cache of the previous run, and of other contents after another run: any of its members may have
        // changed
        $diff_map = $statements_provider->getDiffMap();

        foreach ($this->files_changed_since_previous_run as $changed_file => $has_previous_statements) {
            if ($has_previous_statements && isset($diff_map[$changed_file])) {
                continue;
            }

            foreach ($project_analyzer->getReferencedFilesFromDiff([$changed_file]) as $dependent_file) {
                foreach ($this->analyzed_methods[$dependent_file] ?? [] as $trait_safe_method_id => $_) {
                    $newly_invalidated_methods[explode('&', $trait_safe_method_id)[0]] = true;
                }
            }
        }

        $invalidated_nodes = $this->invalidated_nodes
            + $file_reference_provider->getNodesReferencingChangedClassLikes($codebase, $changed_classlikes);

        foreach ($invalidated_nodes as $node_id => $_) {
            $function_like_id = CodeUseGraph::getFunctionLikeId($node_id);

            if ($function_like_id !== null) {
                $newly_invalidated_methods[$function_like_id] = true;
            }
        }

        foreach ($newly_invalidated_methods as $method_id => $_) {
            $code_use_graph->removeReferencesFrom(CodeUseGraph::functionLikeNode(strtolower($method_id)));

            foreach ($method_dependencies as $i => $_) {
                unset($method_dependencies[$i][$method_id]);
            }

            foreach ($references_to_mixed_member_names as $i => $_) {
                unset($references_to_mixed_member_names[$i][$method_id]);
            }

            foreach ($method_param_uses as $i => $_) {
                foreach ($method_param_uses[$i] as $j => $_) {
                    unset($method_param_uses[$i][$j][$method_id]);
                }
            }
        }

        foreach ($statements_provider->getErrors() as $file_path => $_) {
            unset($this->analyzed_methods[$file_path]);
            unset($this->existing_issues[$file_path]);
        }

        foreach ($this->analyzed_methods as $file_path => $analyzed_methods) {
            foreach ($analyzed_methods as $correct_method_id => $_) {
                $trait_safe_method_id = $correct_method_id;

                $correct_method_ids = explode('&', $correct_method_id);

                $correct_method_id = $correct_method_ids[0];

                if (isset($newly_invalidated_methods[$correct_method_id])
                    || (isset($correct_method_ids[1])
                        && isset($newly_invalidated_methods[$correct_method_ids[1]]))
                ) {
                    unset($this->analyzed_methods[$file_path][$trait_safe_method_id]);
                }
            }
        }

        // the analysis records again the parameter uses of the methods it doesn't skip, and those of a deleted file
        // are gone
        $skipped_methods = [];
        foreach (array_intersect_key($this->analyzed_methods, $this->files_to_analyze) as $file_path => $methods) {
            foreach ($methods as $trait_safe_method_id => $_) {
                $skipped_methods[$file_path][explode('&', $trait_safe_method_id)[0]] = true;
            }
        }

        $deleted_files = [];
        foreach ($method_param_uses as $method_id => $offsets) {
            foreach ($offsets as $offset => $referencing_methods) {
                foreach ($referencing_methods as $referencing_method_id => $file_path) {
                    $deleted_files[$file_path] ??= !$this->file_provider->fileExists($file_path);
                    if ($deleted_files[$file_path]
                        || (isset($this->files_to_analyze[$file_path])
                            && !isset($skipped_methods[$file_path][$referencing_method_id]))
                    ) {
                        unset($method_param_uses[$method_id][$offset][$referencing_method_id]);
                    }
                }
            }
        }

        $this->shiftFileOffsets($statements_provider);

        foreach ($this->files_to_analyze as $file_path) {
            $file_reference_provider->clearExistingIssuesForFile($file_path);
            $file_reference_provider->clearExistingFileMapsForFile($file_path);

            $this->setMixedCountsForFile($file_path, [0, 0]);

            foreach ($references_to_mixed_member_names as $i => $_) {
                unset($references_to_mixed_member_names[$i][$file_path]);
            }

            $this->removeCodeUseReferencesForFile($codebase, $file_path);
        }

        foreach ($this->existing_issues as $file_path => $issues) {
            if (!isset($this->files_to_analyze[$file_path])) {
                unset($this->existing_issues[$file_path]);

                if ($this->file_provider->fileExists($file_path)) {
                    IssueBuffer::addIssues([$file_path => array_values($issues)]);
                }
            }
        }

        $method_dependencies = array_filter(
            $method_dependencies,
        );

        $references_to_mixed_member_names = array_filter(
            $references_to_mixed_member_names,
        );

        $method_param_uses = array_filter(
            $method_param_uses,
        );

        $file_reference_provider->setMethodDependencies(
            $method_dependencies,
        );


        $file_reference_provider->setReferencesToMixedMemberNames(
            $references_to_mixed_member_names,
        );

        $file_reference_provider->setMethodParamUses(
            $method_param_uses,
        );
    }

    /**
     * Drops the references recorded by the code of a file that is about to be
     * (re-)analysed, except the references of methods whose cached analysis
     * is still valid and which will therefore be skipped.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private function removeCodeUseReferencesForFile(Codebase $codebase, string $file_path): void
    {
        $code_use_graph = $codebase->code_use_graph;

        $keep_nodes = [];

        foreach ($this->analyzed_methods[$file_path] ?? [] as $trait_safe_method_id => $_) {
            $keep_nodes[CodeUseGraph::functionLikeNode(strtolower(explode('&', $trait_safe_method_id)[0]))] = true;
        }

        $code_use_graph->removeReferencesFromFile($file_path, $keep_nodes);

        try {
            $file_storage = $codebase->file_storage_provider->get($file_path);
        } catch (InvalidArgumentException) {
            return;
        }

        foreach ($file_storage->classlikes_in_file as $fq_class_name_lc => $_) {
            $code_use_graph->removeReferencesFrom(CodeUseGraph::classNode($fq_class_name_lc));

            try {
                $classlike_storage = $codebase->classlike_storage_provider->get($fq_class_name_lc);
            } catch (InvalidArgumentException) {
                continue;
            }

            foreach ($classlike_storage->appearing_method_ids as $appearing_method_id) {
                if (strtolower($appearing_method_id->fq_class_name) !== $fq_class_name_lc) {
                    continue;
                }

                $method_node = CodeUseGraph::functionLikeNode(strtolower((string) $appearing_method_id));

                if (!isset($keep_nodes[$method_node])) {
                    $code_use_graph->removeReferencesFrom($method_node);
                }
            }
        }

        foreach ($file_storage->functions as $function_id => $_) {
            $code_use_graph->removeReferencesFrom(CodeUseGraph::functionLikeNode(strtolower($function_id)));
        }
    }

    /**
     * @param array<string, array<string, bool>> $changed_members
     * @return array<string, list<string>> the class-likes that inherit from each class-like with changed members,
     *                                    through any chain of parent classes, interfaces and traits
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getInheritors(Codebase $codebase, array $changed_members): array
    {
        // a class-like's used_traits holds only the traits it uses itself, so the users of each class-like are walked
        // transitively to reach e.g. the subclasses of a class using a trait
        $direct_inheritors = [];
        foreach ($codebase->classlike_storage_provider::getAll() as $fq_class_name_lc => $storage) {
            $ancestors = $storage->parent_classes
                + $storage->class_implements
                + $storage->parent_interfaces
                + $storage->used_traits;

            foreach ($ancestors as $ancestor => $_) {
                // a class extending or using a class_alias() inherits from the aliased class
                $direct_inheritors[$codebase->classlikes->getUnAliasedNameLc($ancestor)][]
                    = $fq_class_name_lc;
            }
        }

        $inheritors = [];
        foreach ($changed_members as $file_changed_members) {
            foreach ($file_changed_members as $member_id => $_) {
                $changed_class = explode('::', $member_id, 2)[0];

                if (isset($inheritors[$changed_class])) {
                    continue;
                }

                $found = [];
                $queue = $direct_inheritors[$changed_class] ?? [];
                while (($class = array_pop($queue)) !== null) {
                    if (!isset($found[$class])) {
                        $found[$class] = true;
                        foreach ($direct_inheritors[$class] ?? [] as $inheritor) {
                            $queue[] = $inheritor;
                        }
                    }
                }

                $inheritors[$changed_class] = array_keys($found);
            }
        }

        return $inheritors;
    }

    public function shiftFileOffsets(StatementsProvider $statements_provider): void
    {
        $diff_map = $statements_provider->getDiffMap();
        $deletion_ranges = $statements_provider->getDeletionRanges();

        foreach ($this->existing_issues as $file_path => $file_issues) {
            if (!isset($this->analyzed_methods[$file_path])) {
                continue;
            }

            $file_diff_map = $diff_map[$file_path] ?? [];
            $file_deletion_ranges = $deletion_ranges[$file_path] ?? [];

            if (!$file_diff_map && !$file_deletion_ranges) {
                continue;
            }

            foreach ($file_issues as $i => $issue_data) {
                $shift = self::getOffsetShift($issue_data->from, $file_deletion_ranges, $file_diff_map);

                if ($shift === null) {
                    unset($this->existing_issues[$file_path][$i]);
                } elseif ($shift !== [0, 0]) {
                    [$file_offset, $line_offset] = $shift;
                    $issue_data->from += $file_offset;
                    $issue_data->to += $file_offset;
                    $issue_data->snippet_from += $file_offset;
                    $issue_data->snippet_to += $file_offset;
                    $issue_data->line_from += $line_offset;
                    $issue_data->line_to += $line_offset;
                }
            }
        }

        // a file with no analysed method left is analysed in full, and replaces its maps, but only if it is analysed
        foreach ($this->reference_map as $file_path => $reference_map) {
            if (!isset($this->analyzed_methods[$file_path]) && isset($this->files_to_analyze[$file_path])) {
                unset($this->reference_map[$file_path]);
                continue;
            }

            $file_diff_map = $diff_map[$file_path] ?? [];
            $file_deletion_ranges = $deletion_ranges[$file_path] ?? [];

            if (!$file_diff_map && !$file_deletion_ranges) {
                continue;
            }

            $shifted_map = [];
            foreach ($reference_map as $reference_from => [$reference_to, $tag]) {
                $shift = self::getOffsetShift($reference_from, $file_deletion_ranges, $file_diff_map);

                if ($shift !== null) {
                    $shifted_map[$reference_from + $shift[0]] = [$reference_to + $shift[0], $tag];
                }
            }

            $this->reference_map[$file_path] = $shifted_map;
        }

        foreach ($this->type_map as $file_path => $type_map) {
            if (!isset($this->analyzed_methods[$file_path]) && isset($this->files_to_analyze[$file_path])) {
                unset($this->type_map[$file_path]);
                continue;
            }

            $file_diff_map = $diff_map[$file_path] ?? [];
            $file_deletion_ranges = $deletion_ranges[$file_path] ?? [];

            if (!$file_diff_map && !$file_deletion_ranges) {
                continue;
            }

            $shifted_map = [];
            foreach ($type_map as $type_from => [$type_to, $tag]) {
                $shift = self::getOffsetShift($type_from, $file_deletion_ranges, $file_diff_map);

                if ($shift !== null) {
                    $shifted_map[$type_from + $shift[0]] = [$type_to + $shift[0], $tag];
                }
            }

            $this->type_map[$file_path] = $shifted_map;
        }

        foreach ($this->argument_map as $file_path => $argument_map) {
            if (!isset($this->analyzed_methods[$file_path]) && isset($this->files_to_analyze[$file_path])) {
                unset($this->argument_map[$file_path]);
                continue;
            }

            $file_diff_map = $diff_map[$file_path] ?? [];
            $file_deletion_ranges = $deletion_ranges[$file_path] ?? [];

            if (!$file_diff_map && !$file_deletion_ranges) {
                continue;
            }

            $shifted_map = [];
            foreach ($argument_map as $argument_from => [$argument_to, $method_id, $argument_number]) {
                $shift = self::getOffsetShift($argument_from, $file_deletion_ranges, $file_diff_map);

                if ($shift !== null) {
                    $shifted_map[$argument_from + $shift[0]] = [
                        $argument_to + $shift[0],
                        $method_id,
                        $argument_number,
                    ];
                }
            }

            $this->argument_map[$file_path] = $shifted_map;
        }
    }

    /**
     * The file and line offsets by which an entry of a changed file starting at $from moves, or null if its code was
     * deleted or changed
     *
     * @param array<int, array{int, int}> $deletion_ranges
     * @param array<int, array{int, int, int, int}> $diff_map
     * @return array{int, int}|null
     * @psalm-pure
     */
    private static function getOffsetShift(int $from, array $deletion_ranges, array $diff_map): ?array
    {
        foreach ($deletion_ranges as [$deleted_from, $deleted_to]) {
            if ($from >= $deleted_from && $from <= $deleted_to) {
                return null;
            }
        }

        foreach ($diff_map as [$changed_from, $changed_to, $file_offset, $line_offset]) {
            if ($from >= $changed_from && $from <= $changed_to) {
                return [$file_offset, $line_offset];
            }
        }

        return null;
    }

    /**
     * @return array<string, array<string, bool>>
     */
    public function getMixedMemberNames(): array
    {
        return $this->mixed_member_names;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addMixedMemberName(string $member_id, string $reference): void
    {
        $this->mixed_member_names[$member_id][$reference] = true;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasMixedMemberName(string $member_id): bool
    {
        return isset($this->mixed_member_names[$member_id]);
    }

    /**
     * @param array<string, array<string, bool>> $names
     * @psalm-external-mutation-free
     */
    public function addMixedMemberNames(array $names): void
    {
        foreach ($names as $key => $name) {
            if (isset($this->mixed_member_names[$key])) {
                $this->mixed_member_names[$key] = array_merge(
                    $this->mixed_member_names[$key],
                    $name,
                );
            } else {
                $this->mixed_member_names[$key] = $name;
            }
        }
    }

    /**
     * @return list{int, int}
     * @psalm-external-mutation-free
     */
    public function getMixedCountsForFile(string $file_path): array
    {
        if (!isset($this->mixed_counts[$file_path])) {
            $this->mixed_counts[$file_path] = [0, 0];
        }

        return $this->mixed_counts[$file_path];
    }

    /**
     * @param list{int, int} $mixed_counts
     * @psalm-external-mutation-free
     */
    public function setMixedCountsForFile(string $file_path, array $mixed_counts): void
    {
        $this->mixed_counts[$file_path] = $mixed_counts;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function incrementMixedCount(string $file_path): void
    {
        if (!isset($this->mixed_counts[$file_path])) {
            $this->mixed_counts[$file_path] = [0, 0];
        }

        ++$this->mixed_counts[$file_path][0];
    }

    /**
     * @psalm-external-mutation-free
     */
    public function decrementMixedCount(string $file_path): void
    {
        if (!isset($this->mixed_counts[$file_path])) {
            return;
        }

        if ($this->mixed_counts[$file_path][0] === 0) {
            return;
        }

        --$this->mixed_counts[$file_path][0];
    }

    /**
     * @psalm-external-mutation-free
     */
    public function incrementNonMixedCount(string $file_path): void
    {
        if (!isset($this->mixed_counts[$file_path])) {
            $this->mixed_counts[$file_path] = [0, 0];
        }

        ++$this->mixed_counts[$file_path][1];
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     * @psalm-mutation-free
     */
    public function getMixedCounts(): array
    {
        $all_deep_scanned_files = [];

        foreach ($this->files_to_analyze as $file_path => $_) {
            $all_deep_scanned_files[$file_path] = true;
        }

        return array_intersect_key($this->mixed_counts, $all_deep_scanned_files);
    }

    public function addNodeType(
        string $file_path,
        PhpParser\Node $node,
        string $node_type,
        ?PhpParser\Node $parent_node = null,
    ): void {
        if ($node_type === '') {
            throw new UnexpectedValueException('non-empty node_type expected');
        }

        $this->type_map[$file_path][(int)$node->getAttribute('startFilePos')] = [
            ($parent_node ? (int)$parent_node->getAttribute('endFilePos') : (int)$node->getAttribute('endFilePos')) + 1,
            $node_type,
        ];
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addNodeArgument(
        string $file_path,
        int $start_position,
        int $end_position,
        string $reference,
        int $argument_number,
    ): void {
        if ($reference === '') {
            throw new UnexpectedValueException('non-empty reference expected');
        }

        $this->argument_map[$file_path][$start_position] = [
            $end_position,
            $reference,
            $argument_number,
        ];
    }

    /**
     * @param string $reference The symbol name for the reference.
     *                          Prepend with an asterisk (*) to signify a reference that doesn't exist.
     */
    public function addNodeReference(string $file_path, PhpParser\Node $node, string $reference): void
    {
        if (!$reference) {
            throw new UnexpectedValueException('non-empty node_type expected');
        }

        $this->reference_map[$file_path][(int)$node->getAttribute('startFilePos')] = [
            (int)$node->getAttribute('endFilePos') + 1,
            $reference,
        ];
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addOffsetReference(string $file_path, int $start, int $end, string $reference): void
    {
        if (!$reference) {
            throw new UnexpectedValueException('non-empty node_type expected');
        }

        $this->reference_map[$file_path][$start] = [
            $end,
            $reference,
        ];
    }

    /**
     * @return array{int, int}
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function getTotalTypeCoverage(Codebase $codebase): array
    {
        $mixed_count = 0;
        $nonmixed_count = 0;

        foreach ($codebase->file_reference_provider->getTypeCoverage() as $file_path => $counts) {
            if (!$this->config->reportTypeStatsForFile($file_path)) {
                continue;
            }

            [$path_mixed_count, $path_nonmixed_count] = $counts;

            if (isset($this->mixed_counts[$file_path])) {
                $mixed_count += $path_mixed_count;
                $nonmixed_count += $path_nonmixed_count;
            }
        }

        return [$mixed_count, $nonmixed_count];
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function getTypeInferenceSummary(Codebase $codebase): string
    {
        $all_deep_scanned_files = [];

        foreach ($this->files_to_analyze as $file_path => $_) {
            $all_deep_scanned_files[$file_path] = true;

            foreach ($this->file_storage_provider->get($file_path)->required_file_paths as $required_file_path) {
                $all_deep_scanned_files[$required_file_path] = true;
            }
        }

        [$mixed_count, $nonmixed_count] = $this->getTotalTypeCoverage($codebase);

        $total = $mixed_count + $nonmixed_count;

        $total_files = count($all_deep_scanned_files);

        $lines = [];

        if (!$total_files) {
            $lines[] = 'No files analyzed';
        }

        if (!$total) {
            $lines[] = 'Psalm was unable to infer types in the codebase';
        } else {
            $percentage = $nonmixed_count === $total ? '100' : number_format(100 * $nonmixed_count / $total, 4);
            $lines[] = 'Psalm was able to infer types for ' . $percentage . '%'
                . ' of the codebase';
        }

        return implode("\n", $lines);
    }

    public function getNonMixedStats(): string
    {
        $stats = '';

        $all_deep_scanned_files = [];

        foreach ($this->files_to_analyze as $file_path => $_) {
            $all_deep_scanned_files[$file_path] = true;

            if (!$this->config->reportTypeStatsForFile($file_path)) {
                continue;
            }

            foreach ($this->file_storage_provider->get($file_path)->required_file_paths as $required_file_path) {
                $all_deep_scanned_files[$required_file_path] = true;
            }
        }

        foreach ($all_deep_scanned_files as $file_path => $_) {
            if (isset($this->mixed_counts[$file_path])) {
                [$path_mixed_count, $path_nonmixed_count] = $this->mixed_counts[$file_path];

                if ($path_mixed_count + $path_nonmixed_count) {
                    $stats .= number_format(100 * $path_nonmixed_count / ($path_mixed_count + $path_nonmixed_count), 3)
                        . '% ' . $this->config->shortenFileName($file_path)
                        . ' (' . $path_mixed_count . ' mixed)' . "\n";
                }
            }
        }

        return $stats;
    }

    /**
     * @psalm-mutation-free
     */
    public function getChangedFilesCount(): int
    {
        return count($this->changed_files);
    }

    /**
     * How many files the run reports on, the unchanged ones of a diff run included
     *
     * @internal
     * @return int<0, max>
     * @psalm-mutation-free
     */
    public function getFileCountWithAnalysisResults(): int
    {
        return count($this->files_with_analysis_results);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function markFileChanged(string $file_path): void
    {
        $this->changed_files[$file_path] = true;
    }

    /**
     * Writes the contents of a changed file. A dry run keeps them in memory, for the next change of the file and for
     * renderDryRun().
     */
    public function setChangedContents(
        string $file_path,
        string $original_contents,
        string $contents,
        bool $dry_run,
    ): void {
        $this->markFileChanged($file_path);

        if ($dry_run) {
            $this->original_contents[$file_path] ??= $original_contents;
            $this->file_provider->setOpenContents($file_path, $contents);
        } else {
            $this->file_provider->setContents($file_path, $contents);
        }
    }

    private function renderDryRun(UnifiedDiffRenderer $diff_renderer): void
    {
        $index = 0;

        foreach ($this->original_contents as $file_path => $original_contents) {
            echo $diff_renderer->render(
                ++$index,
                str_replace('\\', '/', $this->config->shortenFileName($file_path)),
                $file_path,
                $original_contents,
                $this->file_provider->getContents($file_path),
            );
        }
    }

    public function updateFile(
        string $file_path,
        bool $dry_run,
        ?UnifiedDiffRenderer $diff_renderer = null,
    ): void {
        FileManipulationBuffer::add(
            $file_path,
            FunctionDocblockManipulator::getManipulationsForFile($file_path),
        );

        FileManipulationBuffer::add(
            $file_path,
            PropertyDocblockManipulator::getManipulationsForFile($file_path),
        );

        FileManipulationBuffer::add(
            $file_path,
            ClassDocblockManipulator::getManipulationsForFile($file_path),
        );

        $file_manipulations = FileManipulationBuffer::getManipulationsForFile($file_path);

        if (!$file_manipulations) {
            return;
        }

        usort(
            $file_manipulations,
            static function (FileManipulation $a, FileManipulation $b): int {
                if ($b->end === $a->end) {
                    if ($a->start === $b->start) {
                        return $b->insertion_text > $a->insertion_text ? 1 : -1;
                    }

                    return $b->start > $a->start ? 1 : -1;
                }

                return $b->end > $a->end ? 1 : -1;
            },
        );

        $last_start = PHP_INT_MAX;
        $original_contents = $this->file_provider->getContents($file_path);
        $existing_contents = $original_contents;

        foreach ($file_manipulations as $manipulation) {
            if ($manipulation->end <= $last_start) {
                $existing_contents = $manipulation->transform($existing_contents);
                $last_start = $manipulation->start;
            }
        }

        if ($existing_contents === $original_contents) {
            return;
        }

        $relative_path = str_replace('\\', '/', $this->config->shortenFileName($file_path));

        $this->setChangedContents($file_path, $original_contents, $existing_contents, $dry_run);

        if ($dry_run) {
            return;
        }

        if ($diff_renderer) {
            echo $diff_renderer->render(
                $this->getChangedFilesCount(),
                $relative_path,
                $file_path,
                $original_contents,
                $existing_contents,
            );
        }

        // the title of a shown diff already tells which file is altered
        if (!$diff_renderer?->show_diff) {
            $this->progress->alterFileDone($relative_path);
        }
    }

    /**
     * @return list<IssueData>
     * @psalm-mutation-free
     */
    public function getExistingIssuesForFile(string $file_path, int $start, int $end, ?string $issue_type = null): array
    {
        if (!isset($this->existing_issues[$file_path])) {
            return [];
        }

        $applicable_issues = [];

        foreach ($this->existing_issues[$file_path] as $issue_data) {
            if ($issue_data->from >= $start && $issue_data->from <= $end) {
                if ($issue_type === null || $issue_type === $issue_data->type) {
                    $applicable_issues[] = $issue_data;
                }
            }
        }

        return $applicable_issues;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function removeExistingDataForFile(string $file_path, int $start, int $end, ?string $issue_type = null): void
    {
        if (isset($this->existing_issues[$file_path])) {
            foreach ($this->existing_issues[$file_path] as $i => $issue_data) {
                if ($issue_data->from >= $start && $issue_data->from <= $end) {
                    if ($issue_type === null || $issue_type === $issue_data->type) {
                        unset($this->existing_issues[$file_path][$i]);
                    }
                }
            }
        }

        if (isset($this->type_map[$file_path])) {
            foreach ($this->type_map[$file_path] as $map_start => $_) {
                if ($map_start >= $start && $map_start <= $end) {
                    unset($this->type_map[$file_path][$map_start]);
                }
            }
        }

        if (isset($this->reference_map[$file_path])) {
            foreach ($this->reference_map[$file_path] as $map_start => $_) {
                if ($map_start >= $start && $map_start <= $end) {
                    unset($this->reference_map[$file_path][$map_start]);
                }
            }
        }

        if (isset($this->argument_map[$file_path])) {
            foreach ($this->argument_map[$file_path] as $map_start => $_) {
                if ($map_start >= $start && $map_start <= $end) {
                    unset($this->argument_map[$file_path][$map_start]);
                }
            }
        }
    }

    /**
     * @return array<string, array<string, int>>
     */
    public function getAnalyzedMethods(): array
    {
        return $this->analyzed_methods;
    }

    /**
     * Called in a forked process, which keeps what the parent has: the analysis reads it, but the parent doesn't need
     * it back
     *
     * @psalm-external-mutation-free
     */
    public function rememberInheritedData(): void
    {
        $this->inherited_analyzed_methods = $this->analyzed_methods;
        $this->inherited_file_maps = $this->getFileMaps();
    }

    /**
     * The methods this process analysed since it was forked
     *
     * @return array<string, array<string, int>>
     * @psalm-mutation-free
     */
    public function getNewAnalyzedMethods(): array
    {
        $new_methods = [];

        foreach ($this->analyzed_methods as $file_path => $method_ids) {
            $inherited = $this->inherited_analyzed_methods[$file_path] ?? null;

            if ($inherited === null) {
                $new_methods[$file_path] = $method_ids;
            } elseif ($method_ids !== $inherited) {
                $new_methods[$file_path] = array_diff_assoc($method_ids, $inherited);
            }
        }

        return $new_methods;
    }

    /**
     * The maps of the files this process recorded a type or a reference in since it was forked
     *
     * @return array<string, FileMapType>
     * @psalm-mutation-free
     */
    public function getChangedFileMaps(): array
    {
        $changed_maps = [];

        foreach ($this->getFileMaps() as $file_path => $file_maps) {
            if ($file_maps !== ($this->inherited_file_maps[$file_path] ?? null)) {
                $changed_maps[$file_path] = $file_maps;
            }
        }

        return $changed_maps;
    }

    /**
     * @return array<string, FileMapType>
     * @psalm-mutation-free
     */
    public function getFileMaps(): array
    {
        $file_maps = [];

        foreach ($this->reference_map as $file_path => $reference_map) {
            $file_maps[$file_path] = [$reference_map, [], []];
        }

        foreach ($this->type_map as $file_path => $type_map) {
            if (isset($file_maps[$file_path])) {
                $file_maps[$file_path][1] = $type_map;
            } else {
                $file_maps[$file_path] = [[], $type_map, []];
            }
        }

        foreach ($this->argument_map as $file_path => $argument_map) {
            if (isset($file_maps[$file_path])) {
                $file_maps[$file_path][2] = $argument_map;
            } else {
                $file_maps[$file_path] = [[], [], $argument_map];
            }
        }

        return $file_maps;
    }

    /**
     * @return FileMapType
     * @psalm-mutation-free
     */
    public function getMapsForFile(string $file_path): array
    {
        return [
            $this->reference_map[$file_path] ?? [],
            $this->type_map[$file_path] ?? [],
            $this->argument_map[$file_path] ?? [],
        ];
    }

    /**
     * @return array<string, array<int, Union>>
     */
    public function getPossibleMethodParamTypes(): array
    {
        return $this->possible_method_param_types;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addPossibleMethodParamType(
        Codebase $codebase,
        MethodIdentifier $declaring_method_id,
        int $offset,
        Union $type,
    ): void {
        $method_id_lc = strtolower((string) $declaring_method_id);

        if (!($this->param_type_inference_targets[$method_id_lc]
            ??= $this->isParamTypeInferenceTarget($codebase, $declaring_method_id))
        ) {
            return;
        }

        $this->possible_method_param_types[$method_id_lc][$offset] = self::combinePossibleParamTypes(
            $this->possible_method_param_types[$method_id_lc][$offset] ?? null,
            $type,
            $codebase,
        );
    }

    /**
     * A callable of a method may be called with anything: no type is inferred for its params.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addMethodCallable(Codebase $codebase, MethodIdentifier $method_id): void
    {
        if (!$codebase->infer_types_from_usage) {
            return;
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null || !$codebase->methods->hasStorage($declaring_method_id)) {
            return;
        }

        foreach ($codebase->methods->getStorage($declaring_method_id)->params as $offset => $_) {
            $this->addPossibleMethodParamType($codebase, $declaring_method_id, $offset, Type::getMixed());
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function combinePossibleParamTypes(?Union $possible_type, Union $type, Codebase $codebase): Union
    {
        if ($possible_type !== null && self::holdsAbsorbingMixed($possible_type)) {
            return $possible_type;
        }

        if (self::holdsAbsorbingMixed($type)) {
            return Type::getMixed();
        }

        return Type::combineUnionTypes($possible_type, $type, $codebase);
    }

    /**
     * A plain mixed stays through every later combination (TypeCombiner::scrapeTypeProperties()), so
     * ClassLikes::findPossibleMethodParamTypes() skips the param whatever else is passed to it. Other mixed types are
     * not proven to: a mixed from a loop isset is dropped next to other types, and a union that failed reconciliation
     * is dropped when combined with one that did not.
     *
     * @psalm-pure
     */
    private static function holdsAbsorbingMixed(Union $type): bool
    {
        $mixed = $type->getAtomicTypes()['mixed'] ?? null;

        return $mixed !== null
            && $mixed::class === TMixed::class
            && !$mixed->from_loop_isset
            && !$type->failed_reconciliation;
    }

    /**
     * Whether usage-inferred param types are recorded for a method. They are for every method that
     * ClassLikes::findPossibleMethodParamTypes() can use: it visits the non-trait classes in the project directories
     * and takes the methods those declare, if they have a location and the file is reportable. The config fixes the
     * project directories for the whole run, in every process, while the reportable files can still grow (a plugin
     * hook), so only the part of the reader's test that cannot change is applied here.
     *
     * @psalm-capabilities read-props
     */
    private function isParamTypeInferenceTarget(Codebase $codebase, MethodIdentifier $declaring_method_id): bool
    {
        try {
            $class_storage = $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name);
        } catch (InvalidArgumentException) {
            return true;
        }

        $method_storage = $class_storage->methods[$declaring_method_id->method_name] ?? null;

        return $method_storage === null
            || ($method_storage->location !== null
                && !$class_storage->is_trait
                && $class_storage->location !== null
                && $this->config->isInProjectDirs($class_storage->location->file_path));
    }

    /**
     * @param CapabilitySet $capabilities
     * @psalm-external-mutation-free
     */
    public function addMutableClass(string $fqcln, int $capabilities): void
    {
        $fqcln = strtolower($fqcln);
        $this->mutable_classes[$fqcln] = ($this->mutable_classes[$fqcln] ?? Capabilities::NONE) | $capabilities;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function setAnalyzedMethod(string $file_path, string $method_id, bool $is_constructor = false): void
    {
        $this->analyzed_methods[$file_path][$method_id] = $is_constructor ? 2 : 1;
        unset($this->removed_analyzed_methods[$file_path][$method_id]);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function removeAnalyzedMethod(string $file_path, string $method_id): void
    {
        unset($this->analyzed_methods[$file_path][$method_id]);
        $this->removed_analyzed_methods[$file_path][$method_id] = true;
    }

    /**
     * @return array<string, array<string, true>>
     * @psalm-mutation-free
     */
    public function getRemovedAnalyzedMethods(): array
    {
        return $this->removed_analyzed_methods;
    }

    /**
     * @psalm-mutation-free
     */
    public function isMethodAlreadyAnalyzed(string $file_path, string $method_id, bool $is_constructor = false): bool
    {
        if ($is_constructor) {
            return isset($this->analyzed_methods[$file_path][$method_id])
                && $this->analyzed_methods[$file_path][$method_id] === 2;
        }

        return isset($this->analyzed_methods[$file_path][$method_id]);
    }

    /**
     * @internal
     */
    public static function analysisWorker(Config $config, Progress $progress, string $file_path): int
    {
        $extension = pathinfo($file_path, PATHINFO_EXTENSION);

        $file_name = $config->shortenFileName($file_path);

        $filetype_analyzers = $config->getFiletypeAnalyzers();
        if (isset($filetype_analyzers[$extension])) {
            $file_analyzer = new $filetype_analyzers[$extension](
                ProjectAnalyzer::getInstance(),
                $file_path,
                $file_name
            );
        } else {
            $file_analyzer = new FileAnalyzer(ProjectAnalyzer::getInstance(), $file_path, $file_name);
        }

        $progress->debug('Analyzing ' . $file_analyzer->getFilePath() . "\n");

        $perf_start = Perf\Collector::$enabled ? Perf\Collector::fileStart($file_path, $file_name) : null;

        $codebase = ProjectAnalyzer::getInstance()->getCodebase();
        // packed after the scan: the analysis of the file reads them again and again
        $codebase->statements_provider->unpackStatements($file_path);

        try {
            $file_analyzer->analyze();
        } catch (Throwable $e) {
            CrashContext::recordFile($e, 'analysing', $file_path);
            throw $e;
        }
        $file_analyzer->context = null;
        $file_analyzer->clearSourceBeforeDestruction();
        unset($file_analyzer);
        NullsafeAnalyzer::clearReceivers();

        // the statements and contents of the file are only needed again by the few analyses of other files that look
        // into it, and by the issues raised later in the file, which fetch them again. A diff run compares the next
        // version of the file with them, and an editor analyses the file again on each change.
        if (!$codebase->diff_methods && !$codebase->language_server && !$codebase->server_mode) {
            $codebase->statements_provider->evictStatements($file_path);
            $codebase->file_provider->forgetContents($file_path);
        }

        $has_error = false;
        $has_info = false;

        if ($perf_start !== null) {
            Perf\Collector::analysisEnd($perf_start, count(IssueBuffer::getIssuesDataForFile($file_path)));
        }

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            switch ($issue->severity) {
                case IssueData::SEVERITY_INFO:
                    $has_info = true;
                    break;
                default:
                    $has_error = true;
                    break;
            }
        }

        return $has_error ? 2 : ($has_info ? 1 : 0);
    }
}
