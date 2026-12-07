<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use InvalidArgumentException;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Namespace_;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\RefactorException;
use Psalm\Exception\UnsupportedIssueToFixException;
use Psalm\FileManipulation;
use Psalm\Internal\Cli\DiffCacheSession;
use Psalm\Internal\Codebase\CliOutputCallGraph;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Composer;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\LanguageServer\LanguageServer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\FileReferenceProvider;
use Psalm\Internal\Provider\ProjectCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Provider\TaintAnalysisCacheProvider;
use Psalm\Issue\ClassMustBeFinal;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\InvalidFalsableReturnType;
use Psalm\Issue\InvalidNullableReturnType;
use Psalm\Issue\InvalidReturnType;
use Psalm\Issue\LessSpecificReturnType;
use Psalm\Issue\MismatchingDocblockParamType;
use Psalm\Issue\MismatchingDocblockReturnType;
use Psalm\Issue\MissingClosureReturnType;
use Psalm\Issue\MissingOverrideAttribute;
use Psalm\Issue\MissingParamType;
use Psalm\Issue\MissingPropertyType;
use Psalm\Issue\MissingReturnType;
use Psalm\Issue\ParamNameMismatch;
use Psalm\Issue\PossiblyUndefinedGlobalVariable;
use Psalm\Issue\PossiblyUndefinedVariable;
use Psalm\Issue\PossiblyUnusedMethod;
use Psalm\Issue\PossiblyUnusedProperty;
use Psalm\Issue\RedundantCast;
use Psalm\Issue\RedundantCastGivenDocblockType;
use Psalm\Issue\UnnecessaryVarAnnotation;
use Psalm\Issue\UnusedMethod;
use Psalm\Issue\UnusedProperty;
use Psalm\Issue\UnusedVariable;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
use Psalm\Progress\Phase;
use Psalm\Progress\Progress;
use Psalm\Progress\VoidProgress;
use Psalm\Report;
use Psalm\Report\ReportOptions;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use ReflectionProperty;
use RuntimeException;
use UnexpectedValueException;

use function array_combine;
use function array_diff;
use function array_diff_assoc;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_pop;
use function array_unique;
use function array_values;
use function clearstatcache;
use function count;
use function dirname;
use function end;
use function explode;
use function file_exists;
use function fwrite;
use function get_included_files;
use function hash;
use function hash_final;
use function hash_init;
use function hash_update;
use function implode;
use function in_array;
use function ksort;
use function max;
use function memory_get_usage;
use function microtime;
use function mkdir;
use function number_format;
use function preg_match;
use function rename;
use function serialize;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function usort;

use const PHP_EOL;
use const STDERR;

/**
 * @internal
 */
final class ProjectAnalyzer
{
    /**
     * Cached config
     */
    private readonly Config $config;

    public static ProjectAnalyzer $instance;

    /**
     * An object representing everything we know about the code
     */
    private readonly Codebase $codebase;

    private readonly FileProvider $file_provider;

    private readonly ClassLikeStorageProvider $classlike_storage_provider;

    public ?ProjectCacheProvider $project_cache_provider = null;

    private readonly FileReferenceProvider $file_reference_provider;

    /** @var array{project: array<string, string>, external: array<string, string>}|null */
    private ?array $analysis_start_snapshot = null;

    private ?string $analysis_declarations = null;

    private ?string $analysis_storage_hash = null;

    /** @var array<string, array<string, string>> */
    private array $file_analysis_fingerprints = [];

    /** @var list<array{type: string, index: int, count: int}> */
    private array $analysis_issue_handlers = [];

    /** @var list<string> */
    private array $incremental_external_inputs = [];

    public Progress $progress;

    public bool $debug_lines = false;

    public bool $show_issues = true;

    public bool $dry_run = false;

    public bool $show_diff = false;

    public bool $full_run = false;

    public bool $only_replace_php_types_with_non_docblock_types = false;

    public ?int $onchange_line_limit = null;

    /**
     * @var list<string>
     */
    public array $check_paths_files = [];

    /**
     * Null until initProjectFiles() or a check method chooses the files
     *
     * @var array<string,string>|null
     */
    private ?array $project_files = null;

    /**
     * @psalm-suppress PropertyNotSetInConstructor Intentional to throw if accessed before initialization
     * @var array<string,string>
     */
    private array $extra_files;

    /**
     * @var array<string, string>
     */
    private array $to_refactor = [];

    /**
     * @var array<int, class-string<CodeIssue>>
     */
    private const SUPPORTED_ISSUES_TO_FIX = [
        ClassMustBeFinal::class,
        MissingOverrideAttribute::class,
        InvalidFalsableReturnType::class,
        InvalidNullableReturnType::class,
        InvalidReturnType::class,
        LessSpecificReturnType::class,
        MismatchingDocblockParamType::class,
        MismatchingDocblockReturnType::class,
        MissingClosureReturnType::class,
        MissingParamType::class,
        MissingPropertyType::class,
        MissingReturnType::class,
        ParamNameMismatch::class,
        PossiblyUndefinedGlobalVariable::class,
        PossiblyUndefinedVariable::class,
        PossiblyUnusedMethod::class,
        PossiblyUnusedProperty::class,
        RedundantCast::class,
        RedundantCastGivenDocblockType::class,
        UnusedMethod::class,
        UnusedProperty::class,
        UnusedVariable::class,
        UnnecessaryVarAnnotation::class,
    ];

    /** The issues to fix that `--issues=all` leaves out */
    private const NAMED_ISSUES_TO_FIX = [
        'MissingImmutableAnnotation', // opt-in by design (#4036), reported only with suggestPurityAnnotations
        'MissingPureAnnotation', // same as MissingImmutableAnnotation
        'MissingThrowsDocblock', // reported only with checkForThrowsDocblock (#7918)
    ];

    /** Bytes of parsed statements getMethodMutations() may keep per process (not a user setting, for now) */
    private const MUTATION_STATEMENTS_BUDGET = 16 * 1_024 * 1_024;

    private const MUTATION_STATEMENTS_MAX_SEEN = 65_536;

    private const PHP_VERSION_REGEX = '^(0|[1-9]\d*)\.(0|[1-9]\d*)(?:\..*)?$';

    private const PHP_SUPPORTED_VERSIONS_REGEX = '^(5\.[456]|7\.[01234]|8\.[0123456])(\..*)?$';

    /**
     * @param array<ReportOptions> $generated_report_options
     */
    public function __construct(
        Config $config,
        Providers $providers,
        public ?ReportOptions $stdout_report_options = null,
        public array $generated_report_options = [],
        /** @var int<1, max> */
        public int $threads = 1,
        /** @var int<1, max> */
        public int $scanThreads = 1,
        ?Progress $progress = null,
        ?Codebase $codebase = null,
    ) {
        if ($progress === null) {
            $progress = new VoidProgress();
        }

        if ($codebase === null) {
            $codebase = new Codebase(
                $config,
                $providers,
                $progress,
            );
        }

        $this->project_cache_provider = $providers->project_cache_provider;
        $this->file_provider = $providers->file_provider;
        $this->classlike_storage_provider = $providers->classlike_storage_provider;
        $this->file_reference_provider = $providers->file_reference_provider;

        $this->progress = $progress;
        $this->config = $config;

        $this->codebase = $codebase;

        // Restore the custom taint name->bit mapping from a previous run before anything is scanned, so
        // that the taint bits baked into the reused storage cache keep matching their taint names.
        if ($this->project_cache_provider) {
            $custom_taints = $this->project_cache_provider->loadCustomTaints();

            if ($custom_taints !== null) {
                $this->codebase->importCustomTaints($custom_taints);
            }
        }

        $this->codebase->registerConfigTaints();

        $this->config->processPluginFileExtensions($this);

        if ($this->config->initProjectFilesNow()) {
            $this->initExtraFiles();
            $this->initProjectFiles();
        }

        self::$instance = $this;

        NamespaceAnalyzer::clearCache();
    }

    private bool $extra_files_initialized = false;
    /**
     * @internal
     */
    public function initExtraFiles(): void
    {
        if ($this->extra_files_initialized) {
            return;
        }
        $this->extra_files = [];
        $file_extensions = $this->config->getFileExtensions();
        foreach ($this->config->getExtraDirectories() as $dir_name) {
            $file_paths = $this->file_provider->getFilesInDir(
                $dir_name,
                $file_extensions,
                $this->config->isInExtraDirs(...),
            );

            foreach ($file_paths as $file_path) {
                $this->extra_files[$file_path] = $file_path;
            }
        }
        $this->extra_files_initialized = true;
    }

    private bool $project_files_initialized = false;

    /**
     * @internal
     * @return array<string,string>
     */
    public function initProjectFiles(): array
    {
        if ($this->project_files_initialized && $this->project_files !== null) {
            return $this->project_files;
        }
        $project_files = [];
        $file_extensions = $this->config->getFileExtensions();
        foreach ($this->config->getProjectDirectories() as $dir_name) {
            $file_paths = $this->file_provider->getFilesInDir(
                $dir_name,
                $file_extensions,
                $this->config->isInProjectDirs(...),
            );

            foreach ($file_paths as $file_path) {
                $project_files[$file_path] = $file_path;
            }
        }

        foreach ($this->config->getProjectFiles() as $file_path) {
            $project_files[$file_path] = $file_path;
        }
        $this->project_files_initialized = true;

        return $this->project_files = $project_files;
    }

    /**
     * @param  array<string>  $report_file_paths
     * @return list<ReportOptions>
     * @psalm-pure
     */
    public static function getFileReportOptions(array $report_file_paths, bool $show_info = true): array
    {
        $report_options = [];

        $mapping = Report::getMapping();

        foreach ($report_file_paths as $report_file_path) {
            foreach ($mapping as $extension => $type) {
                if (str_ends_with($report_file_path, $extension)) {
                    $o = new ReportOptions();

                    $o->format = $type;
                    $o->show_info = $show_info;
                    $o->output_path = $report_file_path;
                    $o->use_color = false;
                    $report_options[] = $o;
                    continue 2;
                }
            }

            throw new UnexpectedValueException('Unknown report format ' . $report_file_path);
        }

        return $report_options;
    }

    private function visitAutoloadFiles(): void
    {
        $start_time = microtime(true);

        $this->config->visitComposerAutoloadFiles($this, $this->progress);

        $now_time = microtime(true);

        $this->progress->debug(
            'Visiting autoload files took ' . number_format($now_time - $start_time, 3) . 's' . PHP_EOL,
        );
    }

    public function serverMode(?LanguageServer $server = null): void
    {
        $this->initExtraFiles();
        $this->initProjectFiles();

        $server?->logInfo("Initializing: Initialize Plugins...");
        $this->config->initializePlugins($this);

        $server?->logInfo("Initializing: Visiting Autoload Files...");
        $this->visitAutoloadFiles();
        $this->codebase->diff_methods = true;
        $server?->logInfo("Initializing: Loading Reference Cache...");
        $this->file_reference_provider->loadReferenceCache();
        $this->codebase->enterServerMode();

        $this->codebase->scanner->addFilesToShallowScan($this->extra_files);

        foreach ($this->config->getProjectDirectories() as $dir_name) {
            $this->checkDirWithConfig($dir_name, $this->config);
        }
    }

    /** @psalm-mutation-free */
    public static function getInstance(): ProjectAnalyzer
    {
        /** @psalm-suppress ImpureStaticProperty */
        return self::$instance;
    }

    /** @psalm-mutation-free */
    public function canReportIssues(string $file_path): bool
    {
        if ($this->codebase->isReportableFile($file_path)) {
            return true;
        }

        // a caller that runs the analysis itself, without a check method, reports issues in every project file
        if ($this->project_files === null) {
            return $this->config->isInProjectDirs($file_path);
        }

        $list = $this->project_files;
        return isset($list[$file_path]);
    }

    private function generateAnalysisSetupMessage(): string
    {
        $codebase = $this->codebase;

        switch ($codebase->php_version_source) {
            case 'cli':
                $source = '(set by CLI argument)';
                break;
            case 'config':
                $source = '(set by config file)';
                break;
            case 'composer':
                $source = '(inferred from composer.json)';
                break;
            case 'tests':
                $source = '(set by tests)';
                break;
            case 'runtime':
                $source = '(inferred from current PHP version)';
                break;
        }

        $config = $codebase->config;

        $unsupported_php_extensions = array_diff(
            array_keys($config->php_extensions_not_supported),
            $config->php_extensions_supported_by_psalm_callmaps,
        );

        $lines = [
            'Target PHP version: '
            . $codebase->getMajorAnalysisPhpVersion() . '.' . $codebase->getMinorAnalysisPhpVersion()
            . ' ' . $source,
        ];

        $enabled_extensions_names = array_keys(array_filter($config->php_extensions));
        if (count($enabled_extensions_names) > 0) {
            $lines[] = 'Enabled extensions: ' . implode(', ', $enabled_extensions_names);
        }

        if (count($unsupported_php_extensions) > 0) {
            $lines[] = 'Unsupported extensions: ' . implode(', ', $unsupported_php_extensions);
        }

        $plugins = $config->getPluginNames();
        if (count($plugins) > 0) {
            $lines[] = 'Enabled plugins: ' . implode(', ', $plugins);
        }

        // no blank line at the end: Progress::startPhase(Phase::SCAN), which follows, starts with one
        return implode(PHP_EOL, $lines) . PHP_EOL;
    }

    public function check(string $base_dir, bool $is_diff = false, ?DiffCacheSession $diff_session = null): void
    {
        if (!$base_dir) {
            throw new InvalidArgumentException('Cannot work with empty base_dir');
        }
        $this->progress->write($this->generateAnalysisSetupMessage());
        $this->progress->startPhase(Phase::SCAN, $this->scanThreads);
        Perf\Collector::stage('scan.setup');

        Perf\Collector::step('files.list');
        $project_files = $this->initProjectFiles();
        $this->initExtraFiles();

        $diff_files = null;

        $this->full_run = true;

        if ($diff_session !== null) {
            $inputs = $this->config->getIncrementalAnalysisFiles($this);
            if ($inputs === null) {
                Perf\Collector::step('diff.unsupported_inputs');
                $is_diff = false;
            } else {
                $is_diff = true;
                $this->incremental_external_inputs = $inputs;
            }
        }

        $analyzer = $this->codebase->analyzer;
        $analyzer->track_issue_handler_suppressions = $is_diff && $diff_session !== null
            && $this->config->find_unused_issue_handler_suppression
            && $this->config->getIssueHandlers() !== [];

        // only `--diff`, unused code detection and reference lookups read the code use graph edges
        $this->codebase->code_use_graph->record_edges = $is_diff
            || $this->codebase->find_unused_code !== null
            || $this->codebase->collect_locations;

        Perf\Collector::step('reference_cache.load');
        $cache = $this->file_reference_provider->cache;
        $previous = $is_diff ? $cache?->getAnalysisSnapshot() : null;
        $reference_cache = (!$is_diff || $previous !== null)
            && $this->file_reference_provider->loadReferenceCache(true);
        if ($is_diff && !$reference_cache) {
            FileReferenceProvider::clearCache();
        }
        $this->analysis_declarations = $previous['declarations'] ?? null;
        $this->file_analysis_fingerprints = [];
        $previous_fingerprints = $previous['file_analysis_fingerprints'] ?? [];
        $this->analysis_start_snapshot = $is_diff && $cache !== null
            ? $this->captureAnalysisInputs(array_keys($previous['external'] ?? []))
            : null;
        $external_inputs_match = $previous !== null && $this->analysis_start_snapshot !== null
            && $previous['external'] === $this->analysis_start_snapshot['external'];
        $taint_mapping_matches = $this->codebase->taint_flow_graph === null
            || ($previous['custom_taints'] ?? null) === $this->codebase->exportCustomTaints();
        if ($diff_session !== null) {
            // Scanner hooks can change storage without changing the source file.
            // Without verifiable inputs, reuse parser results but rebuild scanner storage.
            $inputs_hash = $diff_session->generation;
            if ($this->analysis_start_snapshot !== null && $taint_mapping_matches) {
                $inputs_hash = ($external_inputs_match ? ($previous['storage_hash'] ?? null) : null)
                    ?? hash('xxh128', serialize($this->analysis_start_snapshot['external']));
            }
            $this->analysis_storage_hash = $inputs_hash;

            $this->codebase->file_storage_provider->cache?->setAnalysisInputsHash($inputs_hash);
            $this->classlike_storage_provider->cache?->setAnalysisInputsHash($inputs_hash);
        }

        if ($reference_cache && $previous !== null && $this->analysis_start_snapshot !== null
            && isset($previous['file_analysis_fingerprints'])
            && $external_inputs_match
            && $taint_mapping_matches
            && (!$analyzer->track_issue_handler_suppressions
                || isset($previous['issue_handlers'], $previous['file_issue_handlers']))
            && $this->project_cache_provider?->canDiffFiles()
        ) {
            $current = $this->analysis_start_snapshot['project'];
            // With a different inventory, a formerly unresolved reference can become valid.
            if (array_keys($current) === array_keys($previous['project'])) {
                $diff_files = array_keys(array_diff_assoc($current, $previous['project']));
            }
        }

        if ($diff_files === [] && $diff_session !== null && $previous_fingerprints === []) {
            // A completed report can be replayed without scanning or rewriting the reference cache.
            $this->analysis_start_snapshot = null;
            $this->config->combineIssueHandlerSuppressions($previous['issue_handlers'] ?? []);
            $this->codebase->analyzer->addFilesToShowResults($project_files);
            foreach ($this->file_reference_provider->getExistingIssues() as $file => $issues) {
                IssueBuffer::addIssues([$file => array_values($issues)], count_fixable: true);
            }
            foreach ($this->file_reference_provider->getTypeCoverage() as $file => $counts) {
                $this->codebase->analyzer->setMixedCountsForFile($file, $counts);
            }
            $this->progress->finish();
            return;
        }

        if ($this->analysis_start_snapshot !== null && $diff_session !== null
            && $this->codebase->taint_flow_graph !== null
        ) {
            $analyzer->taint_cache = new TaintAnalysisCacheProvider($this->config);
            $analyzer->taint_cache_version = $diff_session->generation;
            $analyzer->taint_file_versions = $previous['taint_files'] ?? [];
            if ($diff_files !== null) {
                foreach ($project_files as $file) {
                    if (!isset($analyzer->taint_file_versions[$file])
                        || !$analyzer->taint_cache->has($file, $analyzer->taint_file_versions[$file])
                    ) {
                        $diff_files = null;
                        break;
                    }
                }
            }
        }

        // The parser and reference caches may be changed even if this run never reaches finish().
        $cache?->invalidateAnalysisSnapshot();
        if ($diff_session !== null) {
            $this->codebase->infer_types_from_usage = true;
        }
        $this->codebase->diff_methods = false;

        if ($diff_files !== null && count($diff_files) > 200) {
            Perf\Collector::cap('diff.too_many_files');
        }

        if ($diff_files === null || count($diff_files) > 200) {
            Perf\Collector::step('stubs.preloaded');
            $this->config->visitPreloadedStubFiles($this->codebase, $this->progress);
            Perf\Collector::step('plugins.init');
            $this->config->initializePlugins($this);
            Perf\Collector::step('autoload');
            $this->visitAutoloadFiles();

            $this->codebase->scanner->addFilesToShallowScan($this->extra_files);
            $this->codebase->scanner->addFilesToDeepScan($project_files);
            $this->codebase->analyzer->addFilesToAnalyze($project_files);

            $this->codebase->scanFiles($this->scanThreads, 'scan.project');

            $this->codebase->infer_types_from_usage = true;
        } else {
            $this->codebase->diff_run = true;
            $this->progress->debug(count($diff_files) . ' changed files: ' . PHP_EOL);
            $this->progress->debug('    ' . implode(PHP_EOL."    ", $diff_files) . PHP_EOL);

            $this->codebase->analyzer->addFilesToShowResults($project_files);

            $file_list = $this->getReferencedFilesFromDiff($diff_files);
            $this->config->visitPreloadedStubFiles($this->codebase, $this->progress);
            $this->config->initializePlugins($this);
            $this->visitAutoloadFiles();

            // Changed files and fingerprint providers may use symbols from any project file.
            $this->codebase->scanner->addFilesToShallowScan($project_files);
            $this->codebase->scanner->addFilesToShallowScan($this->extra_files);
            $this->checkDiffFilesWithConfig($this->config, $file_list);

            $this->codebase->scanFiles($this->scanThreads, 'scan.project');
        }

        if ($this->analysis_start_snapshot !== null) {
            $previous_declarations = $this->analysis_declarations;
            $this->analysis_declarations = $this->fingerprintDeclarations($project_files);

            if ($this->codebase->diff_run && ($this->analysis_declarations === null
                || $this->analysis_declarations !== $previous_declarations)
            ) {
                // An edited file can introduce a definition that previously had no edge in the dependency graph.
                $this->codebase->diff_run = false;
                $this->codebase->infer_types_from_usage = true;
                $this->codebase->scanner->addFilesToDeepScan($project_files);
                $analyzer->addFilesToAnalyze($project_files);
                $this->codebase->scanFiles($this->scanThreads, 'scan.project');
                $this->analysis_declarations = $this->fingerprintDeclarations($project_files);
            }
        }

        Perf\Collector::step('stubs');
        $this->config->visitStubFiles($this->codebase, $this->progress);

        Perf\Collector::step('plugins.after_populated');
        $event = new AfterCodebasePopulatedEvent($this->codebase);

        $this->config->eventDispatcher->dispatchAfterCodebasePopulated($event);
        foreach ($event->getFileAnalysisFingerprints() as $provider => $fingerprints) {
            $this->file_analysis_fingerprints[$provider] = array_intersect_key($fingerprints, $project_files);
        }

        if ($this->codebase->diff_run) {
            $affected = [];
            foreach ($this->file_analysis_fingerprints + $previous_fingerprints as $provider => $_) {
                $current = $this->file_analysis_fingerprints[$provider] ?? [];
                $old = $previous_fingerprints[$provider] ?? [];
                $affected += array_diff_assoc($current, $old) + array_diff_assoc($old, $current);
            }
            if ($affected !== []) {
                $analyzer->addFilesToAnalyze(array_intersect_key(
                    $this->getReferencedFilesFromDiff(array_keys($affected)),
                    $project_files,
                ));
            }
        }

        if ($this->codebase->diff_run) {
            $analyzer->cached_issue_handler_uses = $previous['file_issue_handlers'] ?? [];
        }

        $this->codebase->inferred_cli_methods = $this->codebase->taint_flow_graph === null ? null
            : CliOutputCallGraph::infer(
                $this->codebase,
                $project_files,
                $analyzer->taint_cache,
                $this->analysis_start_snapshot['project'] ?? [],
            );

        if ($this->codebase->diff_run && $analyzer->taint_cache !== null) {
            $previous_cli = $previous['cli_methods'] ?? [];
            $current_cli = $this->codebase->inferred_cli_methods ?? [];
            $changed_cli = array_diff_key($previous_cli, $current_cli) + array_diff_key($current_cli, $previous_cli);
            $affected = [];
            foreach ($changed_cli as $method => $_) {
                [$class] = explode('::', $method, 2);
                if ($this->classlike_storage_provider->has($class)) {
                    $location = $this->classlike_storage_provider->get($class)->location;
                    if ($location !== null && isset($project_files[$location->file_path])) {
                        $affected[$location->file_path] = $location->file_path;
                    }
                }
            }
            if ($affected !== []) {
                // Project declarations have already been loaded, including those of unchanged files.
                $analyzer->addFilesToAnalyze(array_intersect_key(
                    $this->getReferencedFilesFromDiff(array_values($affected)),
                    $project_files,
                ));
            }
        }

        $this->progress->startPhase(Phase::ANALYSIS, $this->threads);

        $this->codebase->analyzer->analyzeFiles(
            $this,
            $this->threads,
            $this->codebase->alter_code,
            true,
        );

        if ($analyzer->track_issue_handler_suppressions) {
            $this->analysis_issue_handlers = $this->config->getIssueHandlerSuppressions();
        }
    }

    public function consolidateAnalyzedData(): void
    {
        $this->codebase->classlikes->consolidateAnalyzedData(
            $this->codebase->methods,
            $this->progress,
            (bool)$this->codebase->find_unused_code,
        );
    }

    public function trackTaintedInputs(): void
    {
        $this->codebase->taint_flow_graph = new TaintFlowGraph();

        if (!$this->config->run_taint_analysis) {
            // keyed on the config, the storage caches hold storages scanned without the string starts of the taint
            // analysis
            $this->codebase->file_storage_provider->cache = null;
            $this->codebase->classlike_storage_provider->cache = null;
        }
    }

    public function trackUnusedSuppressions(): void
    {
        $this->codebase->track_unused_suppressions = true;
    }

    public function interpretRefactors(): void
    {
        if (!$this->codebase->alter_code) {
            throw new UnexpectedValueException('Should not be checking references');
        }

        // interpret wildcards
        foreach ($this->to_refactor as $source => $destination) {
            if (($source_pos = strpos($source, '*'))
                && ($destination_pos = strpos($destination, '*'))
                && $source_pos === (strlen($source) - 1)
                && $destination_pos === (strlen($destination) - 1)
            ) {
                foreach ($this->codebase->classlike_storage_provider->getAll() as $class_storage) {
                    if (str_starts_with($source, substr($class_storage->name, 0, $source_pos))
                        && $this->isProjectClass($class_storage)
                    ) {
                        $this->to_refactor[$class_storage->name]
                            = substr($destination, 0, -1) . substr($class_storage->name, $source_pos);
                    }
                }

                unset($this->to_refactor[$source]);
            }
        }

        foreach ($this->to_refactor as $source => $destination) {
            $source_parts = explode('::', $source);
            $destination_parts = explode('::', $destination);

            if (count($source_parts) === 1
                ? !$this->codebase->classlikes->hasFullyQualifiedClassName($source_parts[0])
                : !$this->codebase->classlike_storage_provider->has($source_parts[0])
            ) {
                throw new RefactorException(
                    'Source class ' . $source_parts[0] . ' doesn’t exist',
                );
            }

            $this->requireProjectClass($source_parts[0]);

            if (str_contains($destination, '::')
                && $this->codebase->classlike_storage_provider->has($destination_parts[0])
            ) {
                $this->requireProjectClass($destination_parts[0]);
            }

            if (count($source_parts) === 1 && count($destination_parts) === 1) {
                if ($this->codebase->classlikes->hasFullyQualifiedClassName($destination_parts[0])) {
                    throw new RefactorException(
                        'Destination class ' . $destination_parts[0] . ' already exists',
                    );
                }

                $source_class_storage = $this->codebase->classlike_storage_provider->get($source_parts[0]);

                $destination_parts = explode('\\', $destination, -1);
                $destination_ns = implode('\\', $destination_parts);

                if ($destination_ns === '' && $source_class_storage->namespace_name_location) {
                    $semicolon_namespaces = array_filter(
                        $this->codebase->getStatementsForFile(
                            $source_class_storage->namespace_name_location->file_path,
                        ),
                        static fn(Stmt $stmt): bool => $stmt instanceof Namespace_
                            && $stmt->getAttribute('kind') === Namespace_::KIND_SEMICOLON,
                    );

                    if (count($semicolon_namespaces) > 1) {
                        throw new RefactorException(
                            'Cannot rename ' . $source . ' into the global namespace:'
                            . ' its file declares several namespaces',
                        );
                    }
                }

                $this->codebase->classes_to_move[strtolower($source)] = $destination;

                $destination_class_storage = $this->codebase->classlike_storage_provider->create($destination);

                $destination_class_storage->name = $destination;

                if ($source_class_storage->aliases) {
                    $destination_class_storage->aliases = clone $source_class_storage->aliases;
                    $destination_class_storage->aliases->namespace = $destination_ns;
                }

                $destination_class_storage->location = $source_class_storage->location;
                $destination_class_storage->stmt_location = $source_class_storage->stmt_location;
                $destination_class_storage->populated = true;

                $this->codebase->class_transforms[strtolower($source)] = $destination;

                continue;
            }

            $source_method_id = new MethodIdentifier(
                $source_parts[0],
                strtolower($source_parts[1]),
            );

            if ($this->codebase->methodExists($source_method_id)) {
                $declaring_method_id = $this->codebase->methods->getDeclaringMethodId($source_method_id);

                if ($declaring_method_id !== null) {
                    self::requireDeclaringClass($source, $source_parts[0], $declaring_method_id->fq_class_name);
                }

                if ($this->codebase->methodExists(
                    new MethodIdentifier(
                        $destination_parts[0],
                        strtolower($destination_parts[1]),
                    ),
                )) {
                    throw new RefactorException(
                        'Destination method ' . $destination . ' already exists',
                    );
                }

                if (strtolower($source_parts[0]) !== strtolower($destination_parts[0])
                    && !$this->codebase->classlikes->classExists($destination_parts[0])
                ) {
                    throw new RefactorException(
                        'Destination class ' . $destination_parts[0] . ' doesn’t exist',
                    );
                }

                $source_lc = strtolower($source);
                if (strtolower($source_parts[0]) !== strtolower($destination_parts[0])) {
                    $source_method_storage = $this->codebase->methods->getStorage($source_method_id);
                    $destination_class_storage
                        = $this->codebase->classlike_storage_provider->get($destination_parts[0]);

                    if (!$source_method_storage->is_static
                        && !isset(
                            $destination_class_storage->parent_classes[strtolower($source_method_id->fq_class_name)],
                        )
                    ) {
                        throw new RefactorException(
                            'Cannot move non-static method ' . $source
                                . ' into unrelated class ' . $destination_parts[0],
                        );
                    }

                    $this->codebase->methods_to_move[$source_lc]= $destination;
                } else {
                    foreach ($this->getMethodsToRenameWith($source_method_id, $destination_parts[1]) as $method_id) {
                        $method_id_lc = strtolower((string) $method_id);
                        $this->codebase->methods_to_rename[$method_id_lc] = $destination_parts[1];
                        $this->codebase->call_transforms[$method_id_lc . '\((.*\))']
                            = $method_id->fq_class_name . '::' . $destination_parts[1] . '($1)';
                    }
                }

                $this->codebase->call_transforms[$source_lc . '\((.*\))'] = $destination . '($1)';
                continue;
            }

            if ($source_parts[1][0] === '$') {
                if ($destination_parts[1][0] !== '$') {
                    throw new RefactorException(
                        'Destination property must be of the form Foo::$bar',
                    );
                }

                if (!$this->codebase->propertyExists($source, true)) {
                    throw new RefactorException(
                        'Property ' . $source . ' does not exist',
                    );
                }

                $declaring_class = $this->codebase->properties->getDeclaringClassForProperty($source, true);

                if ($declaring_class !== null) {
                    self::requireDeclaringClass($source, $source_parts[0], $declaring_class);
                }

                if ($this->codebase->propertyExists($destination, true)) {
                    throw new RefactorException(
                        'Destination property ' . $destination . ' already exists',
                    );
                }

                if (!$this->codebase->classlikes->classExists($destination_parts[0])) {
                    throw new RefactorException(
                        'Destination class ' . $destination_parts[0] . ' doesn’t exist',
                    );
                }

                $source_id = strtolower($source_parts[0]) . '::' . $source_parts[1];

                if (strtolower($source_parts[0]) !== strtolower($destination_parts[0])) {
                    $source_storage = $this->codebase->properties->getStorage($source);

                    if (!$source_storage->is_static) {
                        throw new RefactorException(
                            'Cannot move non-static property ' . $source,
                        );
                    }

                    $this->codebase->properties_to_move[$source_id] = $destination;
                } else {
                    $this->codebase->properties_to_rename[$source_id] = substr($destination_parts[1], 1);
                }

                $this->codebase->property_transforms[$source_id] = $destination;
                continue;
            }

            $source_class_constants = $this->codebase->classlikes->getConstantsForClass(
                $source_parts[0],
                ReflectionProperty::IS_PRIVATE,
            );

            if (isset($source_class_constants[$source_parts[1]])) {
                $source_storage = $this->codebase->classlike_storage_provider->get($source_parts[0]);

                foreach ([
                    ...$source_storage->parent_classes,
                    ...$source_storage->parent_interfaces,
                    ...$source_storage->class_implements,
                    ...$source_storage->used_traits,
                ] as $parent_class) {
                    $parent_storage = $this->codebase->classlike_storage_provider->get($parent_class);

                    // a class shares the constants it inherits
                    if (isset($parent_storage->constants[$source_parts[1]])
                        && $parent_storage->constants[$source_parts[1]]
                            === ($source_storage->constants[$source_parts[1]] ?? null)
                    ) {
                        self::requireDeclaringClass($source, $source_parts[0], $parent_storage->name);
                    }
                }

                if (strtolower($destination_parts[1]) === 'class') {
                    throw new RefactorException(
                        'A class constant must not be called class, it is reserved for class name fetching',
                    );
                }

                if (strtolower($source_parts[0]) !== strtolower($destination_parts[0])
                    && !$this->codebase->classlikes->hasFullyQualifiedClassName($destination_parts[0])
                ) {
                    throw new RefactorException(
                        'Destination class ' . $destination_parts[0] . ' doesn’t exist',
                    );
                }

                $destination_class_constants = $this->codebase->classlikes->getConstantsForClass(
                    $destination_parts[0],
                    ReflectionProperty::IS_PRIVATE,
                );

                if (isset($destination_class_constants[$destination_parts[1]])) {
                    throw new RefactorException(
                        'Destination constant ' . $destination . ' already exists',
                    );
                }

                $source_id = strtolower($source_parts[0]) . '::' . $source_parts[1];

                if (strtolower($source_parts[0]) !== strtolower($destination_parts[0])) {
                    $this->codebase->class_constants_to_move[$source_id] = $destination;
                } else {
                    $this->codebase->class_constants_to_rename[$source_id] = $destination_parts[1];
                }

                $this->codebase->class_constant_transforms[$source_id] = $destination;
                continue;
            }

            throw new RefactorException(
                'Psalm cannot locate ' . $source,
            );
        }
    }

    /** @psalm-capabilities read-props */
    private function isProjectClass(ClassLikeStorage $class_storage): bool
    {
        return $class_storage->location !== null
            && $this->config->isInProjectDirs($class_storage->location->file_path);
    }

    /**
     * A refactoring changes the files of the project only
     *
     * @throws RefactorException
     * @psalm-capabilities read-props
     */
    private function requireProjectClass(string $fq_class_name): void
    {
        $class_storage = $this->codebase->classlike_storage_provider->get($fq_class_name);

        if (!$this->isProjectClass($class_storage)) {
            throw new RefactorException('Class ' . $class_storage->name . ' is not in the project files');
        }
    }

    /**
     * @throws RefactorException
     * @psalm-pure
     */
    private static function requireDeclaringClass(string $source, string $fq_class_name, string $declaring_class): void
    {
        if (strtolower($fq_class_name) !== strtolower($declaring_class)) {
            throw new RefactorException($source . ' is declared in ' . $declaring_class . ': refactor it there');
        }
    }

    /**
     * The methods that the method overrides, and those that override one of them: renaming only one would leave
     * methods that no longer override or implement it
     *
     * @return array<lowercase-string, MethodIdentifier>
     */
    private function getMethodsToRenameWith(MethodIdentifier $method_id, string $new_name): array
    {
        $method_name = $method_id->method_name;

        /** @var array<lowercase-string, array<lowercase-string, MethodIdentifier>> $related */
        $related = [];

        foreach ($this->codebase->classlike_storage_provider->getAll() as $class_storage) {
            $declaring_method_id = $class_storage->declaring_method_ids[$method_name] ?? null;

            if ($declaring_method_id === null) {
                continue;
            }

            $declaring_class = strtolower($declaring_method_id->fq_class_name);

            foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $overridden_method_id) {
                $overridden_class = strtolower($overridden_method_id->fq_class_name);
                $related[$declaring_class][$overridden_class] = $overridden_method_id;
                $related[$overridden_class][$declaring_class] = $declaring_method_id;
            }
        }

        $method_ids = [strtolower($method_id->fq_class_name) => $method_id];
        $pending = [strtolower($method_id->fq_class_name)];

        while ($pending) {
            $class_name = array_pop($pending);

            foreach ($related[$class_name] ?? [] as $related_class => $related_method_id) {
                if (isset($method_ids[$related_class])) {
                    continue;
                }

                $class_storage = $this->codebase->classlike_storage_provider->get($related_class);

                if (!$this->isProjectClass($class_storage)) {
                    throw new RefactorException(
                        'Cannot rename ' . (string) $method_id . ': ' . $class_storage->name . '::' . $method_name
                            . ', which is not in the project files, has to be renamed with it',
                    );
                }

                if (isset($class_storage->methods[strtolower($new_name)])) {
                    throw new RefactorException(
                        'Destination method ' . $class_storage->name . '::' . $new_name . ' already exists',
                    );
                }

                $method_ids[$related_class] = $related_method_id;
                $pending[] = $related_class;
            }
        }

        return $method_ids;
    }

    public function prepareMigration(): void
    {
        if (!$this->codebase->alter_code) {
            throw new UnexpectedValueException('Should not be checking references');
        }

        $this->codebase->classlikes->moveMethods(
            $this->codebase->methods,
            $this->progress,
        );

        $this->codebase->classlikes->moveProperties(
            $this->codebase->properties,
            $this->progress,
        );

        $this->codebase->classlikes->moveClassConstants(
            $this->progress,
        );
    }

    /**
     * @return array<string, string> the new paths of the files it moves
     */
    public function migrateCode(): array
    {
        if (!$this->codebase->alter_code) {
            throw new UnexpectedValueException('Should not be checking references');
        }

        $migration_manipulations = FileManipulationBuffer::getMigrationManipulations(
            $this->codebase->file_provider,
        );

        if ($migration_manipulations) {
            foreach ($migration_manipulations as $file_path => $file_manipulations) {
                usort(
                    $file_manipulations,
                    static function (FileManipulation $a, FileManipulation $b): int {
                        if ($a->start === $b->start) {
                            if ($b->end === $a->end) {
                                return $b->insertion_text > $a->insertion_text ? 1 : -1;
                            }

                            return $b->end > $a->end ? 1 : -1;
                        }

                        return $b->start > $a->start ? 1 : -1;
                    },
                );

                $original_contents = $this->codebase->file_provider->getContents($file_path);
                $existing_contents = $original_contents;

                foreach ($file_manipulations as $manipulation) {
                    $existing_contents = $manipulation->transform($existing_contents);
                }

                if ($existing_contents !== $original_contents) {
                    $this->codebase->analyzer->setChangedContents(
                        $file_path,
                        $original_contents,
                        $existing_contents,
                        $this->dry_run,
                    );
                }
            }
        }

        $moved_files = [];

        if ($this->codebase->classes_to_move) {
            foreach ($this->codebase->classes_to_move as $source => $destination) {
                $source_class_storage = $this->codebase->classlike_storage_provider->get($source);

                if (!$source_class_storage->location) {
                    continue;
                }

                $potential_file_path = $this->config->getPotentialComposerFilePathForClassLike($destination);

                if ($potential_file_path && !file_exists($potential_file_path)) {
                    $moved_files[$source_class_storage->location->file_path] = $potential_file_path;

                    if ($this->dry_run) {
                        continue;
                    }

                    $containing_dir = dirname($potential_file_path);

                    if (!file_exists($containing_dir)) {
                        mkdir($containing_dir, 0777, true);
                    }

                    rename($source_class_storage->location->file_path, $potential_file_path);
                }
            }
        }

        return $moved_files;
    }

    public function findReferencesTo(string $symbol): void
    {
        if (!$this->stdout_report_options) {
            throw new UnexpectedValueException('Not expecting to emit output');
        }

        $locations = $this->codebase->findReferencesToSymbol($symbol);

        foreach ($locations as $location) {
            $snippet = $location->getSnippet();

            $snippet_bounds = $location->getSnippetBounds();
            $selection_bounds = $location->getSelectionBounds();

            $selection_start = $selection_bounds[0] - $snippet_bounds[0];
            $selection_length = $selection_bounds[1] - $selection_bounds[0];

            echo $location->file_name . ':' . $location->getLineNumber() . PHP_EOL .
                (
                    $this->stdout_report_options->use_color
                    ? substr($snippet, 0, $selection_start) .
                    "\e[97;42m" . substr($snippet, $selection_start, $selection_length) .
                    "\e[0m" . substr($snippet, $selection_length + $selection_start)
                    : $snippet
                ) . PHP_EOL . PHP_EOL;
        }
    }

    public function checkDir(string $dir_name): void
    {
        $this->checkPaths([$dir_name]);
    }

    private function checkDirWithConfig(string $dir_name, Config $config, bool $allow_non_project_files = false): void
    {
        $file_extensions = $config->getFileExtensions();
        $filter = $allow_non_project_files ? null : $this->config->isInProjectDirs(...);

        $file_paths = $this->file_provider->getFilesInDir(
            $dir_name,
            $file_extensions,
            $filter,
        );

        $files_to_scan = [];

        foreach ($file_paths as $file_path) {
            $files_to_scan[$file_path] = $file_path;
        }

        $this->codebase->addFilesToAnalyze($files_to_scan);
    }

    /** @param array<string, string> $files */
    private function fingerprintDeclarations(array $files): ?string
    {
        ksort($files);
        $hash = hash_init('xxh128');
        foreach ($files as $file) {
            if (!$this->codebase->file_storage_provider->has($file)) {
                return null;
            }
            $storage = $this->codebase->file_storage_provider->get($file);
            hash_update($hash, serialize([
                $file,
                array_keys($storage->classlikes_in_file),
                array_keys($storage->required_classes),
                array_keys($storage->required_interfaces),
                $storage->classlike_aliases,
                $storage->possible_class_aliases,
                $storage->declared_constants,
                array_keys(array_filter(
                    $storage->declaring_function_ids,
                    static fn(string $declaring_file): bool => $declaring_file === $file,
                )),
            ]));
        }

        return hash_final($hash);
    }

    /**
     * @param list<string> $previous_external_files
     * @return array{project: array<string, string>, external: array<string, string>}|null
     */
    private function captureAnalysisInputs(array $previous_external_files): ?array
    {
        clearstatcache(true);
        $project = $this->initProjectFiles();
        $external = [
            ...array_values($this->extra_files),
            ...$this->incremental_external_inputs,
            ...array_values($this->config->getStubFiles()),
            ...array_values($this->config->getPreloadedStubFiles()),
            Composer::getJsonFilePath($this->config->base_dir),
            ...$previous_external_files,
        ];
        if ($this->config->autoloader !== null) {
            $external[] = $this->config->autoloader;
        }

        $project_hashes = $this->getFileHashes($project);
        $external_hashes = $this->getFileHashes(array_diff_key(array_fill_keys($external, true), $project));
        return $project_hashes !== null && $external_hashes !== null
            ? ['project' => $project_hashes, 'external' => $external_hashes]
            : null;
    }

    /**
     * @param array<string, string|true> $files
     * @return array<string, string>|null
     */
    private function getFileHashes(array $files): ?array
    {
        $hashes = [];
        try {
            foreach ($files as $file => $_) {
                $this->file_provider->forgetContents($file);
                $hashes[$file] = $this->file_provider->fileExists($file)
                    ? $this->file_provider->getContentsHash($file)
                    : '';
            }
        } catch (RuntimeException) {
            return null;
        }

        ksort($hashes);
        return $hashes;
    }

    /**
     * @param  array<string>    $file_list
     */
    private function checkDiffFilesWithConfig(Config $config, array $file_list = []): void
    {
        $files_to_scan = [];

        foreach ($file_list as $file_path) {
            if (!$this->file_provider->fileExists($file_path)) {
                continue;
            }

            if (!$config->isInProjectDirs($file_path)) {
                $this->progress->debug('skipping ' . $file_path . PHP_EOL);

                continue;
            }

            $files_to_scan[$file_path] = $file_path;
        }

        $this->codebase->addFilesToAnalyze($files_to_scan);
    }

    public function checkFile(string $file_path): void
    {
        $this->checkPaths([$file_path]);
    }

    /**
     * @param string[] $paths_to_check
     */
    public function checkPaths(array $paths_to_check): void
    {
        $this->codebase->inferred_cli_methods = null;
        $this->analysis_start_snapshot = null;
        $this->file_reference_provider->cache?->invalidateAnalysisSnapshot();
        $this->progress->write($this->generateAnalysisSetupMessage());
        $this->progress->startPhase(Phase::SCAN, $this->scanThreads);
        Perf\Collector::stage('scan.setup');
        Perf\Collector::step('files.list');

        if (!$this->project_files_initialized) {
            $file_extensions = $this->config->getFileExtensions();
            $this->project_files = [];
            foreach ($paths_to_check as $file_path) {
                if ($this->file_provider->isDirectory($file_path)) {
                    foreach ($this->file_provider->getFilesInDir(
                        $file_path,
                        $file_extensions,
                    ) as $file_path) {
                        $this->project_files[$file_path] = $file_path;
                    }
                } elseif ($this->file_provider->fileExists($file_path)) {
                    $this->project_files[$file_path] = $file_path;
                }
            }
        }
        $this->initExtraFiles();

        Perf\Collector::step('stubs.preloaded');
        $this->config->visitPreloadedStubFiles($this->codebase, $this->progress);

        Perf\Collector::step('plugins.init');
        $this->config->initializePlugins($this);

        Perf\Collector::step('autoload');
        $this->visitAutoloadFiles();

        $this->codebase->scanner->addFilesToShallowScan($this->extra_files);

        foreach ($paths_to_check as $path) {
            $this->progress->debug('Checking ' . $path . PHP_EOL);

            if ($this->file_provider->isDirectory($path)) {
                $this->checkDirWithConfig($path, $this->config, true);
            } elseif ($this->file_provider->fileExists($path)) {
                $this->check_paths_files[] = $path;
                $this->codebase->addFilesToAnalyze([$path => $path]);
                $this->config->hide_external_errors = $this->config->isInProjectDirs($path);
            }
        }

        Perf\Collector::step('reference_cache.load');
        $this->file_reference_provider->loadReferenceCache();

        $this->codebase->scanFiles($this->scanThreads, 'scan.project');

        Perf\Collector::step('stubs');
        $this->config->visitStubFiles($this->codebase, $this->progress);

        Perf\Collector::step('plugins.after_populated');
        $event = new AfterCodebasePopulatedEvent($this->codebase);

        $this->config->eventDispatcher->dispatchAfterCodebasePopulated($event);

        $this->progress->startPhase(Phase::ANALYSIS, $this->threads);

        $this->codebase->analyzer->analyzeFiles(
            $this,
            $this->threads,
            $this->codebase->alter_code,
            $this->codebase->find_unused_code === 'always',
        );

        if ($this->stdout_report_options
            && in_array(
                $this->stdout_report_options->format,
                [Report::TYPE_CONSOLE, Report::TYPE_PHP_STORM],
            )
            && $this->codebase->collect_references
        ) {
            fwrite(
                STDERR,
                PHP_EOL . 'To whom it may concern: Psalm cannot detect unused classes, methods and properties'
                . PHP_EOL . 'when analyzing individual files and folders. Run on the full project to enable'
                . PHP_EOL . 'complete unused code detection.' . PHP_EOL,
            );
        }
    }

    public function finish(float $start_time, string $psalm_version): void
    {
        if ($this->project_cache_provider) {
            $this->project_cache_provider->processSuccessfulRun($start_time, $psalm_version);
        }

        if ($this->analysis_start_snapshot === null || $this->analysis_declarations === null
            || $this->codebase->statements_provider->getErrors() !== []
        ) {
            return;
        }

        // Parser diagnostics are intentionally excluded from the reference cache.
        foreach (IssueBuffer::getAllIssuesData() as $issues) {
            foreach ($issues as $issue) {
                if ($issue->type === 'ParseError') {
                    return;
                }
            }
        }

        $initial_external = $this->analysis_start_snapshot['external'];
        $scanner = $this->codebase->scanner;
        $scanned = array_keys($scanner->getScannedFiles());
        $snapshot = $this->captureAnalysisInputs([
            ...array_keys($initial_external),
            ...$scanned,
            ...($this->incremental_external_inputs === [] ? [] : get_included_files()),
            ...$this->codebase->code_use_graph->getReferencedFilePaths(),
        ]);
        if ($snapshot === null || $snapshot['project'] !== $this->analysis_start_snapshot['project']
            || array_intersect_key($snapshot['external'], $initial_external) !== $initial_external
        ) {
            return;
        }

        foreach ($scanned as $file) {
            if ($scanner->changedSinceScan($file)) {
                return;
            }
        }
        $this->file_reference_provider->cache?->setAnalysisSnapshot([
            ...$snapshot,
            'declarations' => $this->analysis_declarations,
            'file_analysis_fingerprints' => $this->file_analysis_fingerprints,
            'issue_handlers' => $this->analysis_issue_handlers,
            'file_issue_handlers' => $this->codebase->analyzer->file_issue_handler_uses,
            ...($this->codebase->analyzer->taint_cache === null ? [] : [
                'taint_files' => $this->codebase->analyzer->taint_file_versions,
                'cli_methods' => $this->codebase->inferred_cli_methods ?? [],
                'custom_taints' => $this->codebase->exportCustomTaints(),
            ]),
            ...($this->analysis_storage_hash === null ? [] : ['storage_hash' => $this->analysis_storage_hash]),
        ]);
    }

    /**
     * Persist the custom taint mapping (possibly extended with taints registered this run) so the next run
     * reusing this cache resolves the same taint names to the same bits. Unlike {@see self::finish()} this
     * runs after every analysis (including individual files/folders and diff runs), because those runs also
     * write taint bits into the file/classlike storage cache.
     */
    public function persistCustomTaints(): void
    {
        $this->codebase->persistCustomTaints();
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    /**
     * @param array<string>  $diff_files
     * @return array<string, string>
     * @psalm-capabilities read-props|read-globals|write-this-props|write-props|write-refs
     */
    public function getReferencedFilesFromDiff(array $diff_files, bool $include_referencing_files = true): array
    {
        $files_to_check = array_combine($diff_files, $diff_files);
        $queue = array_values($files_to_check);
        $references = $include_referencing_files ? $this->file_reference_provider->getReverseFileDependencies() : [];

        for ($i = 0; $i < count($queue); ++$i) {
            $file = $queue[$i];
            $dependents = $this->file_reference_provider->getFilesInheritingFromFile($file);
            if ($include_referencing_files) {
                $dependents = [
                    ...$dependents,
                    ...$this->file_reference_provider->getFilesReferencingFile($file),
                    ...array_keys($references[$file] ?? []),
                ];
            }
            foreach ($dependents as $dependent) {
                if (!isset($files_to_check[$dependent])) {
                    $files_to_check[$dependent] = $dependent;
                    $queue[] = $dependent;
                }
            }
        }

        return $files_to_check;
    }

    public function fileExists(string $file_path): bool
    {
        return $this->file_provider->fileExists($file_path);
    }

    public function isDirectory(string $file_path): bool
    {
        return $this->file_provider->isDirectory($file_path);
    }

    public function alterCodeAfterCompletion(
        bool $dry_run = false,
        bool $safe_types = false,
        bool $show_diff = false,
    ): void {
        $this->codebase->alter_code = true;
        $this->codebase->infer_types_from_usage = true;
        $this->show_issues = false;
        $this->dry_run = $dry_run;
        $this->show_diff = $show_diff;
        $this->only_replace_php_types_with_non_docblock_types = $safe_types;
    }

    /**
     * @param array<string, string> $to_refactor
     */
    public function refactorCodeAfterCompletion(array $to_refactor): void
    {
        $this->to_refactor = $to_refactor;
        $this->codebase->alter_code = true;
        $this->show_issues = false;
    }

    /**
     * @param 'cli'|'config'|'composer'|'tests' $source
     */
    public function setPhpVersion(string $version, string $source): void
    {
        if (!preg_match('/' . self::PHP_VERSION_REGEX . '/', $version)) {
            throw new UnexpectedValueException('Expecting a version number in the format x.y or x.y.z');
        }

        if (!preg_match('/' . self::PHP_SUPPORTED_VERSIONS_REGEX . '/', $version)) {
            throw new UnexpectedValueException(
                'Psalm supports PHP version ">=5.4". The specified version '
                . $version
                . " is either not supported or doesn't exist.",
            );
        }

        [$php_major_version, $php_minor_version] = explode('.', $version);

        $php_major_version = (int) $php_major_version;
        $php_minor_version = (int) $php_minor_version;

        $analysis_php_version_id = $php_major_version * 10_000 + $php_minor_version * 100;

        if ($this->codebase->analysis_php_version_id !== $analysis_php_version_id) {
            // reset parser when php version changes
            StatementsProvider::clearParser();
        }

        $this->codebase->analysis_php_version_id = $analysis_php_version_id;
        $this->codebase->php_version_source = $source;
    }

    /**
     * @param array<string, bool> $issues
     * @throws UnsupportedIssueToFixException
     */
    public function setIssuesToFix(array $issues): void
    {
        $supported_issues_to_fix = [
            ...static::getSupportedIssuesToFix(),
            ...self::NAMED_ISSUES_TO_FIX,
            ...$this->getPluginIssuesToFix(),
        ];

        $unsupportedIssues = array_diff(array_keys($issues), $supported_issues_to_fix);

        if (! empty($unsupportedIssues)) {
            throw new UnsupportedIssueToFixException(
                'Psalm doesn\'t know how to fix issue(s): ' . implode(', ', $unsupportedIssues) . PHP_EOL
                . 'Supported issues to fix are: ' . implode(',', $supported_issues_to_fix),
            );
        }

        $this->codebase->issues_to_fix = $issues;
    }

    public function setAllIssuesToFix(): void
    {
        $this->codebase->issues_to_fix = array_fill_keys($this->getAllIssuesToFix(), true);
    }

    /**
     * The issues `--issues=all` fixes: those of getSupportedIssuesToFix(), then those only the plugins fix
     *
     * @return list<string>
     */
    public function getAllIssuesToFix(): array
    {
        return [...static::getSupportedIssuesToFix(), ...$this->getPluginIssuesToFix()];
    }

    /**
     * The issues the plugins fix (see PluginFixableIssuesInterface), except Psalm's own: they join `--issues=all`,
     * but a plugin can't pull into it the issues Psalm fixes, nor NAMED_ISSUES_TO_FIX
     *
     * @return list<string>
     */
    private function getPluginIssuesToFix(): array
    {
        return array_values(array_unique(array_diff(
            $this->config->getPluginFixableIssueTypes($this),
            static::getSupportedIssuesToFix(),
            self::NAMED_ISSUES_TO_FIX,
        )));
    }

    /**
     * @return array<string, bool>
     * @psalm-capabilities read-props
     */
    public function getIssuesToFix(): array
    {
        return $this->codebase->issues_to_fix;
    }

    /**
     * Whether the purity annotation suggestions are reported: when the config asks for them, and
     * when running with `--alter` to add them, as the fixes are queued while they are suggested.
     *
     * @psalm-capabilities read-props
     */
    public function suggestsPurityAnnotations(): bool
    {
        return $this->config->suggest_purity_annotations
            || ($this->codebase->alter_code
                && (isset($this->codebase->issues_to_fix['MissingPureAnnotation'])
                    || isset($this->codebase->issues_to_fix['MissingImmutableAnnotation'])));
    }

    /**
     * Why a purity annotation is worth adding: what it brings depends on what is analysed.
     *
     * @psalm-capabilities read-props
     */
    public function getPuritySuggestionReason(): string
    {
        return $this->codebase->taint_flow_graph !== null
            ? 'to aid security analysis'
            : 'to document what it may do and let Psalm enforce it';
    }

    public function getCodebase(): Codebase
    {
        return $this->codebase;
    }

    /**
     * Parsed statements of files whose methods analyzeInFileOfClassLike() analyzed again, least recently used first.
     * Inlining $this->method() and parent::method() calls made by a constructor fetched the declaring file
     * every time: a full unserialize from the parser cache when arrayCache is off, and for vendor files, which
     * StatementsProvider keeps serialized, whatever arrayCache says.
     *
     * @var array<string, array{list<Stmt>, int}>
     */
    private array $mutation_statements = [];

    private int $mutation_statements_bytes = 0;

    /**
     * Files fetched once already. A file is only retained from its second fetch,
     * so files needed once never push out the ones needed again and again.
     *
     * @var array<string, true>
     */
    private array $mutation_statements_seen = [];

    /**
     * @internal
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function clearStatementsForMutations(): void
    {
        $this->mutation_statements = [];
        $this->mutation_statements_bytes = 0;
        $this->mutation_statements_seen = [];
    }

    /**
     * @return list<Stmt>
     */
    private function getStatementsForMutations(string $file_path): array
    {
        if ($this->codebase->server_mode || $this->codebase->language_server) {
            // files can change under us
            return $this->codebase->getStatementsForFile($file_path);
        }

        if (isset($this->mutation_statements[$file_path])) {
            $entry = $this->mutation_statements[$file_path];
            unset($this->mutation_statements[$file_path]);
            $this->mutation_statements[$file_path] = $entry;

            return $entry[0];
        }

        $memory_before = memory_get_usage();
        $stmts = $this->codebase->getStatementsForFile($file_path);

        if (!isset($this->mutation_statements_seen[$file_path])) {
            if (count($this->mutation_statements_seen) >= self::MUTATION_STATEMENTS_MAX_SEEN) {
                $this->mutation_statements_seen = [];
            }

            $this->mutation_statements_seen[$file_path] = true;

            return $stmts;
        }

        // the statements were just unserialized, so the memory growth is about what keeping them costs
        $bytes = max(1024, memory_get_usage() - $memory_before);

        if ($bytes > self::MUTATION_STATEMENTS_BUDGET) {
            return $stmts;
        }

        while ($this->mutation_statements
            && $this->mutation_statements_bytes + $bytes > self::MUTATION_STATEMENTS_BUDGET
        ) {
            $oldest = array_key_first($this->mutation_statements);
            $this->mutation_statements_bytes -= $this->mutation_statements[$oldest][1];
            unset($this->mutation_statements[$oldest]);
        }

        $this->mutation_statements[$file_path] = [$stmts, $bytes];
        $this->mutation_statements_bytes += $bytes;

        return $stmts;
    }

    public function getFileAnalyzerForClassLike(string $fq_class_name): FileAnalyzer
    {
        $fq_class_name_lc = strtolower($fq_class_name);

        $file_path = $this->codebase->scanner->getClassLikeFilePath($fq_class_name_lc);

        return new FileAnalyzer(
            $this,
            $file_path,
            $this->config->shortenFileName($file_path),
        );
    }

    public function getMethodMutations(
        MethodIdentifier $original_method_id,
        Context $this_context,
        string $root_file_path,
        string $root_file_name,
        ?FileAnalyzer $calling_file_analyzer = null,
    ): void {
        $fq_class_name = $original_method_id->fq_class_name;

        $appearing_method_id = $this->codebase->methods->getAppearingMethodId($original_method_id);

        if (!$appearing_method_id) {
            // this can happen for some abstract classes implementing (but not fully) interfaces
            return;
        }

        $appearing_fq_class_name = $appearing_method_id->fq_class_name;

        $appearing_class_storage = $this->classlike_storage_provider->get($appearing_fq_class_name);

        if (!$appearing_class_storage->user_defined) {
            return;
        }

        if (!$this_context->self) {
            $this_context->self = $fq_class_name;
            $this_context->vars_in_scope['$this'] = Type::parseString($fq_class_name);
        }

        $this->analyzeInFileOfClassLike(
            $appearing_fq_class_name,
            $root_file_path,
            $root_file_name,
            static function (FileAnalyzer $file_analyzer) use ($appearing_method_id, $this_context): void {
                $file_analyzer->getMethodMutations($appearing_method_id, $this_context, true);
            },
            $calling_file_analyzer,
        );
    }

    /**
     * Runs $analyze on an analyzer of the file declaring $fq_class_name, with the checkers of that file, as part of
     * the analysis of $root_file_path
     *
     * @param callable(FileAnalyzer): void $analyze
     */
    public function analyzeInFileOfClassLike(
        string $fq_class_name,
        string $root_file_path,
        string $root_file_name,
        callable $analyze,
        ?FileAnalyzer $calling_file_analyzer = null,
    ): void {
        $file_analyzer = $this->getFileAnalyzerForClassLike($fq_class_name);
        $file_analyzer->setRootFilePath($root_file_path, $root_file_name);

        // the files being analysed when the method is called: what the method's file includes of them is not
        // included again
        $calling_file_analyzer?->passIncludeChainTo($file_analyzer);

        $file_analyzer->populateCheckers($this->getStatementsForMutations($file_analyzer->getFilePath()), false);

        try {
            $analyze($file_analyzer);
        } finally {
            $file_analyzer->class_analyzers_to_analyze = [];
            $file_analyzer->interface_analyzers_to_analyze = [];
            $file_analyzer->conditional_class_analyzers = [];
            $file_analyzer->clearSourceBeforeDestruction();
        }
    }

    public function getFunctionLikeAnalyzer(
        MethodIdentifier $method_id,
        string $file_path,
    ): ?FunctionLikeAnalyzer {
        $file_analyzer = new FileAnalyzer(
            $this,
            $file_path,
            $this->config->shortenFileName($file_path),
        );

        $stmts = $this->codebase->getStatementsForFile(
            $file_analyzer->getFilePath(),
        );

        $file_analyzer->populateCheckers($stmts);

        $function_analyzer = $file_analyzer->getFunctionLikeAnalyzer($method_id);

        $file_analyzer->class_analyzers_to_analyze = [];
        $file_analyzer->interface_analyzers_to_analyze = [];
        $file_analyzer->conditional_class_analyzers = [];

        return $function_analyzer;
    }

    /**
     * @return array<int, string>
     * @psalm-pure
     */
    public static function getSupportedIssuesToFix(): array
    {
        return array_map(
            /** @param class-string $issue_class */
            static function (string $issue_class): string {
                $parts = explode('\\', $issue_class);
                return end($parts);
            },
            self::SUPPORTED_ISSUES_TO_FIX,
        );
    }
}
