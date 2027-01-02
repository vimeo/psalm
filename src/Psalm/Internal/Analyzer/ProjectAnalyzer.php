<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use InvalidArgumentException;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeFinder;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\RefactorException;
use Psalm\Exception\UnsupportedIssueToFixException;
use Psalm\FileManipulation;
use Psalm\Internal\Codebase\ClassLikes;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Deadline;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\LanguageServer\LanguageServer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Overlay\ReferenceIndex;
use Psalm\Internal\Perf;
use Psalm\Internal\Preloader;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\FileReferenceProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\ProjectCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Testing\TestRun;
use Psalm\Issue\ClassMustBeFinal;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\InvalidFalsableReturnType;
use Psalm\Issue\InvalidNullableReturnType;
use Psalm\Issue\InvalidReturnType;
use Psalm\Issue\LegacySyntax;
use Psalm\Issue\LessSpecificReturnType;
use Psalm\Issue\LooseEqualityComparison;
use Psalm\Issue\MismatchingDocblockParamType;
use Psalm\Issue\MismatchingDocblockReturnType;
use Psalm\Issue\MissingClosureReturnType;
use Psalm\Issue\MissingOverrideAttribute;
use Psalm\Issue\MissingParamType;
use Psalm\Issue\MissingPropertyType;
use Psalm\Issue\MissingReturnType;
use Psalm\Issue\ParamNameMismatch;
use Psalm\Issue\PluginIssue;
use Psalm\Issue\PossiblyUndefinedGlobalVariable;
use Psalm\Issue\PossiblyUndefinedVariable;
use Psalm\Issue\PossiblyUnusedMethod;
use Psalm\Issue\PossiblyUnusedProperty;
use Psalm\Issue\RedundantCast;
use Psalm\Issue\RedundantCastGivenDocblockType;
use Psalm\Issue\UndefinedThisPropertyAssignment;
use Psalm\Issue\UndefinedThisPropertyFetch;
use Psalm\Issue\UnnecessaryVarAnnotation;
use Psalm\Issue\UnusedMethod;
use Psalm\Issue\UnusedProperty;
use Psalm\Issue\UnusedPsalmSuppress;
use Psalm\Issue\UnusedVariable;
use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
use Psalm\Progress\Phase;
use Psalm\Progress\Progress;
use Psalm\Progress\VoidProgress;
use Psalm\Report;
use Psalm\Report\ReportOptions;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use UnexpectedValueException;

use function array_combine;
use function array_diff;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_pop;
use function array_unique;
use function array_values;
use function basename;
use function count;
use function dirname;
use function explode;
use function file_exists;
use function fwrite;
use function hash;
use function implode;
use function in_array;
use function max;
use function memory_get_usage;
use function microtime;
use function mkdir;
use function number_format;
use function preg_match;
use function rename;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function usort;

use const DIRECTORY_SEPARATOR;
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

    private ?ParserCacheProvider $parser_cache_provider = null;

    public ?ProjectCacheProvider $project_cache_provider = null;

    private readonly FileReferenceProvider $file_reference_provider;

    public Progress $progress;

    public bool $debug_lines = false;

    public bool $show_issues = true;

    public bool $dry_run = false;

    public bool $show_diff = false;

    public ?TestRun $test_run = null;

    /**
     * Whether the run analysed every project file. A diff run and a run of some paths do not.
     */
    public bool $full_run = false;

    /** Whether a full run records the code use edges and writes the reference index of overlay analysis */
    public bool $record_references = false;

    /**
     * The stamps of the files a run recording references reads, taken before it reads them
     *
     * @var array<string, ?string>|null
     */
    private ?array $reference_stamps = null;

    public bool $only_replace_php_types_with_non_docblock_types = false;

    /**
     * Whether Psalter replaces the loose comparisons of docblock types too: a wrong docblock changes their result
     * without an error, unlike a wrong native type
     */
    public bool $replace_loose_comparisons_of_docblock_types = false;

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
        LegacySyntax::class,
        LessSpecificReturnType::class,
        LooseEqualityComparison::class,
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
        UndefinedThisPropertyAssignment::class,
        UndefinedThisPropertyFetch::class,
        UnusedMethod::class,
        UnusedProperty::class,
        UnusedPsalmSuppress::class,
        UnusedVariable::class,
        UnnecessaryVarAnnotation::class,
    ];

    /** The issues to fix that `--issues=all` leaves out */
    private const NAMED_ISSUES_TO_FIX = [
        'MissingImmutableAnnotation', // opt-in by design (#4036), reported only with suggestPurityAnnotations
        'MissingPureAnnotation', // same as MissingImmutableAnnotation
        'MissingThrowsDocblock', // reported only with checkForThrowsDocblock (#7918)
    ];

    /** Bytes of parsed statements getStatementsForMutations() may keep per process (not a user setting, for now) */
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
        $progress ??= new VoidProgress();

        $codebase ??= new Codebase(
            $config,
            $providers,
            $progress,
        );

        $this->parser_cache_provider = $providers->parser_cache_provider;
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
     * @return array<string, string>
     */
    public function initExtraFiles(): array
    {
        if ($this->extra_files_initialized) {
            return $this->extra_files;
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

        return $this->extra_files;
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

    /**
     * Preloads before the plugins and the autoloader of the project run: they can register another version of a
     * package Psalm uses, which its workers must not load.
     */
    private function preloadForAnalysisWorkers(int $file_count): void
    {
        if ($this->threads > 1 && $file_count > $this->threads) {
            Perf\Collector::step('preload');
            Preloader::preload($this->progress);
        }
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

    /**
     * Loads what every run needs before it scans the files to analyse, which may use what this declares
     */
    private function loadSetup(bool $populate = true): void
    {
        Perf\Collector::step('preload');
        Preloader::preloadParser();
        Perf\Collector::step('stubs.preloaded');
        $this->config->visitPreloadedStubFiles($this->codebase, $this->progress, $populate);
        Perf\Collector::step('plugins.init');
        $this->config->initializePlugins($this);
        if ($this->reference_stamps !== null) {
            // the stubs the plugins registered
            $this->reference_stamps += ReferenceIndex::stampFiles(array_values($this->config->getStubFiles()));
        }
        Perf\Collector::step('autoload');
        $this->visitAutoloadFiles();

        $this->codebase->scanner->addFilesToShallowScan($this->extra_files);
    }

    public function serverMode(?LanguageServer $server = null): void
    {
        $this->initExtraFiles();
        $project_files = $this->initProjectFiles();

        $server?->logInfo("Initializing: Loading Stubs, Plugins And Autoload Files...");
        $this->loadSetup();
        $this->codebase->diff_methods = true;
        $server?->logInfo("Initializing: Loading Reference Cache...");
        $this->file_reference_provider->loadReferenceCache();
        $this->codebase->enterServerMode();

        $this->codebase->addFilesToAnalyze($project_files);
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

        return isset($this->project_files[$file_path]);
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

    private function startScan(): void
    {
        $this->progress->write($this->generateAnalysisSetupMessage());
        $this->progress->startPhase(Phase::SCAN, $this->scanThreads);
        Perf\Collector::stage('scan.setup');
        Perf\Collector::step('files.list');
    }

    private function finishScan(): void
    {
        if (Deadline::hasStopped()) {
            return;
        }

        Perf\Collector::step('stubs');
        $this->config->visitStubFiles($this->codebase, $this->progress);

        Perf\Collector::step('plugins.after_populated');
        $this->config->eventDispatcher->dispatchAfterCodebasePopulated(
            new AfterCodebasePopulatedEvent($this->codebase),
        );
    }

    /**
     * @param ?array<string, string> $selected_files the project files of this run if not all: the others are not
     *                                               scanned either, unless a file of the run needs them
     */
    public function check(string $base_dir, bool $is_diff = false, ?array $selected_files = null): void
    {
        if (!$base_dir) {
            throw new InvalidArgumentException('Cannot work with empty base_dir');
        }

        // in diff mode, the files that didn't change keep their results instead of being analysed
        $this->codebase->analyzer->analyzes_part_of_the_project = $is_diff || $selected_files !== null;

        $this->startScan();

        if ($selected_files !== null) {
            $this->project_files = $selected_files;
            $this->project_files_initialized = true;
        }
        $project_files = $this->initProjectFiles();
        $this->initExtraFiles();

        if ($this->record_references) {
            // a file saved during the run then makes the index stale
            $this->reference_stamps = ReferenceIndex::stampFiles([
                ...array_values($project_files),
                ...array_values($this->extra_files),
                ...ReferenceIndex::getInputFiles($this->config),
            ]);
        }

        $diff_files = null;
        $deleted_files = null;

        // only `--diff`, unused code detection, reference lookups, the reference index and the taint analysis of what
        // methods print (see Analyzer::analyzeFiles()) read the code use graph edges
        $this->codebase->code_use_graph->record_edges = $is_diff
            || $this->codebase->find_unused_code !== null
            || $this->codebase->collect_locations
            || $this->record_references;

        Perf\Collector::step('reference_cache.load');
        // without a diff, every file is analysed again, which replaces what the cache holds about the previous run
        $reference_cache = $is_diff && $this->file_reference_provider->loadReferenceCache(true);

        $this->codebase->diff_methods = $is_diff;

        if ($is_diff
            && $reference_cache
            && $this->project_cache_provider
            && $this->project_cache_provider->canDiffFiles()
        ) {
            $deleted_files = $this->file_reference_provider->getDeletedReferencedFiles();
            $changed_files = $this->getDiffFiles();

            if ($changed_files === null) {
                // any analysis of the previous run may be out of date: a run without diff, which reuses none of it
                $this->file_reference_provider->unloadReferenceCache();
                $this->codebase->diff_methods = false;
                $this->codebase->analyzer->analyzes_part_of_the_project = false;
            } else {
                $diff_files = [...$deleted_files, ...$changed_files];
            }
        }

        $diff_no_files = false;

        if ($diff_files !== null && count($diff_files) > 200) {
            Perf\Collector::cap('diff.too_many_files');
        }

        if ($diff_files === null
            || $deleted_files === null
            || count($diff_files) > 200
        ) {
            $this->full_run = $selected_files === null;

            $this->preloadForAnalysisWorkers(count($project_files));

            $this->loadSetup();
            $this->codebase->scanner->addFilesToDeepScan($project_files);
            $this->codebase->analyzer->addFilesToAnalyze($project_files);

            $this->codebase->scanFiles($this->scanThreads, 'scan.project');

            $this->codebase->infer_types_from_usage = true;
        } else {
            $this->codebase->diff_run = true;
            $this->progress->debug(count($diff_files) . ' changed files: ' . PHP_EOL);
            $this->progress->debug('    ' . implode(PHP_EOL."    ", $diff_files) . PHP_EOL);

            $this->codebase->analyzer->addFilesToShowResults($project_files);

            $changed_files = [];
            foreach (array_diff($diff_files, $deleted_files) as $file_path) {
                // the statements in the parser cache tell which members changed only if they are of the contents the
                // previous run scanned, and a run with another composer.lock, or one before the file was deleted and
                // added again, can have parsed other contents
                $previous_contents = $this->parser_cache_provider?->getHash($file_path);
                $changed_files[$file_path] = $previous_contents !== null
                    && hash('xxh128', $previous_contents)
                        === $this->file_reference_provider->getScannedFileHash($file_path);
            }
            $this->codebase->analyzer->setFilesChangedSincePreviousRun($changed_files);

            if ($diff_files !== []) {
                // read before a scan replaces them
                $previous_classlikes = $this->file_reference_provider->getClassLikesOfFiles(
                    array_diff($diff_files, $deleted_files),
                );

                $file_list = $this->getReferencedFilesFromDiff($diff_files);

                // the code using a class_alias() name a deleted file gave is in no file that references a changed file
                $deleted_file_referencing_nodes = $this->file_reference_provider
                    ->getNodesReferencingRedeclaredClassLikes(
                        $this->codebase,
                        $this->file_reference_provider->getClassLikesOfFiles($deleted_files),
                    );

                if ($deleted_file_referencing_nodes !== []) {
                    $this->codebase->analyzer->invalidateNodes($deleted_file_referencing_nodes);

                    $file_list += $this->file_reference_provider->getFilesOfNodes(
                        $this->codebase,
                        $deleted_file_referencing_nodes,
                    );
                }

                // strip out deleted files
                $file_list = array_diff($file_list, $deleted_files);

                if ($file_list !== []) {
                    $this->preloadForAnalysisWorkers(count($file_list));

                    $this->loadSetup();
                    $this->checkDiffFilesWithConfig($this->config, $file_list);

                    $this->codebase->scanFiles($this->scanThreads, 'scan.project');

                    $redeclared_referencing_nodes = $this->file_reference_provider
                        ->getNodesReferencingRedeclaredClassLikes($this->codebase, $previous_classlikes);

                    if ($redeclared_referencing_nodes !== []) {
                        $this->codebase->analyzer->invalidateNodes($redeclared_referencing_nodes);

                        // the code referencing a class-like missing in the previous run is in no file that references
                        // a changed file
                        $more_files = array_diff(
                            $this->file_reference_provider->getFilesOfNodes(
                                $this->codebase,
                                $redeclared_referencing_nodes,
                            ),
                            $file_list,
                        );

                        if ($more_files !== []) {
                            $this->checkDiffFilesWithConfig($this->config, $more_files);

                            $this->codebase->scanFiles($this->scanThreads, 'scan.project');
                        }
                    }
                } else {
                    $diff_no_files = true;
                }
            } else {
                $diff_no_files = true;
            }
        }

        if (!$diff_no_files) {
            $this->finishScan();
        }

        $this->progress->startPhase(Phase::ANALYSIS, $this->threads);

        $this->codebase->analyzer->analyzeFiles(
            $this,
            $this->threads,
            $this->codebase->alter_code,
            $selected_files === null,
        );
    }

    /**
     * What check() scans, without populating: overlay analysis replaces the scan results of overlaid files and
     * populates in each pass
     *
     * @return array<string, string> the project files
     */
    public function scanWithoutPopulating(): array
    {
        $project_files = $this->initProjectFiles();
        $this->initExtraFiles();
        $this->full_run = true;

        $this->loadSetup(false);
        $this->codebase->scanner->addFilesToDeepScan($project_files);
        $this->codebase->scanFilesWithoutPopulating($this->scanThreads, 'scan.project');

        return $project_files;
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

        $this->expandWildcards();

        foreach ($this->to_refactor as $source => $destination) {
            $source_parts = explode('::', $source);
            $destination_parts = explode('::', $destination);

            if (count($source_parts) === 1
                ? !$this->codebase->classlikes->classOrInterfaceOrEnumExists($source_parts[0])
                    && !$this->codebase->classlikes->hasFullyQualifiedTraitName($source_parts[0])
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
                $this->interpretClassRefactor($source, $destination);
                continue;
            }

            if (!isset($source_parts[1], $destination_parts[1])) {
                throw new RefactorException(
                    'Cannot refactor ' . $source . ' into ' . $destination,
                );
            }

            [$source_class, $source_name] = $source_parts;
            [$destination_class, $destination_name] = $destination_parts;
            $source_method_id = new MethodIdentifier($source_class, strtolower($source_name));

            if ($this->codebase->methodExists($source_method_id)) {
                $this->interpretMethodRefactor($source_method_id, $source, $destination_class, $destination_name);
            } elseif (str_starts_with($source_name, '$')) {
                $this->interpretPropertyRefactor($source_class, $source_name, $destination_class, $destination_name);
            } elseif (isset($this->codebase->classlikes->getConstantsForClass($source_class)[$source_name])) {
                $this->interpretConstantRefactor($source_class, $source_name, $destination_class, $destination_name);
            } else {
                throw new RefactorException(
                    'Psalm cannot locate ' . $source,
                );
            }
        }

        // what else moves is known only now
        foreach ($this->codebase->classes_to_move as $source => $destination) {
            $this->requireNothingElseMovesWith($source, $destination);
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function expandWildcards(): void
    {
        foreach ($this->to_refactor as $source => $destination) {
            if (!str_ends_with($source, '*') || !str_ends_with($destination, '*')) {
                continue;
            }

            unset($this->to_refactor[$source]);

            $source_prefix = strtolower(substr($source, 0, -1));
            $destination_prefix = substr($destination, 0, -1);

            foreach ($this->codebase->classlike_storage_provider->getAll() as $class_storage) {
                // an anonymous class has no name to change
                if ($class_storage->location !== null
                    && str_starts_with(strtolower($class_storage->name), $source_prefix)
                    && $this->isProjectClass($class_storage)
                ) {
                    $this->to_refactor[$class_storage->name]
                        = $destination_prefix . substr($class_storage->name, strlen($source_prefix));
                }
            }
        }
    }

    /**
     * @throws RefactorException
     */
    private function interpretClassRefactor(string $source, string $destination): void
    {
        // the storage of a class moved to the same destination by another refactoring exists too
        if ($this->codebase->classlikes->hasFullyQualifiedClassName($destination)
            || $this->codebase->classlike_storage_provider->has($destination)
        ) {
            throw new RefactorException(
                'Destination class ' . $destination . ' already exists',
            );
        }

        $source_class_storage = $this->codebase->classlike_storage_provider->get($source);

        // the names in the code of a trait are resolved for the classes using it, not for its own namespace
        if ($source_class_storage->is_trait) {
            throw new RefactorException(
                'Cannot rename the trait ' . $source_class_storage->name . ' into ' . $destination
                    . ': only classes, interfaces and enums can be renamed',
            );
        }

        $destination_ns = implode('\\', explode('\\', $destination, -1));
        $destination_name = ClassLikes::getShortName($destination);
        $import = $source_class_storage->aliases?->uses[strtolower($destination_name)] ?? null;

        if ($import !== null && strtolower($import) !== strtolower($source)) {
            throw new RefactorException(
                'Cannot rename ' . $source . ' into ' . $destination . ': its file imports ' . $import . ' as '
                    . $destination_name,
            );
        }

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

        // a class of a braced global namespace gets a "namespace X;" statement, which cannot mix with the braces
        if ($destination_ns !== '' && $source_class_storage->namespace_name_location === null) {
            $file_path = $source_class_storage->location?->file_path;
            $file_namespaces = $file_path === null ? [] : array_filter(
                $this->codebase->getStatementsForFile($file_path),
                static fn(Stmt $stmt): bool => $stmt instanceof Namespace_,
            );

            if ($file_namespaces !== []) {
                throw new RefactorException(
                    'Cannot rename ' . $source . ' into ' . $destination . ': it is in the global namespace'
                    . ' of a file with bracketed namespaces',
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
    }

    /**
     * A class is moved by renaming the namespace its file declares, which moves everything declared there
     *
     * @param string $source the lower-cased name
     * @throws RefactorException when something would move that no refactoring moves to the same namespace
     */
    private function requireNothingElseMovesWith(string $source, string $destination): void
    {
        $storage = $this->codebase->classlike_storage_provider->get($source);
        $source_ns = implode('\\', explode('\\', $storage->name, -1));
        $destination_ns = implode('\\', explode('\\', $destination, -1));

        if ($storage->location === null || strtolower($source_ns) === strtolower($destination_ns)) {
            return;
        }

        $stmts = $this->codebase->getStatementsForFile($storage->location->file_path);

        foreach ($stmts as $stmt) {
            if ($stmt instanceof Namespace_
                && $stmt->name?->getStartFilePos() === $storage->namespace_name_location?->raw_file_start
            ) {
                $stmts = $stmt->stmts;
                break;
            }
        }

        $prefix = $source_ns === '' ? '' : $source_ns . '\\';
        $declarations = (new NodeFinder())->find(
            $stmts,
            static fn(Node $node): bool => $node instanceof Stmt\ClassLike
                || $node instanceof Stmt\Function_
                || $node instanceof Stmt\Const_,
        );

        foreach ($declarations as $declaration) {
            $name = match (true) {
                $declaration instanceof Stmt\ClassLike => $declaration->name?->name,
                $declaration instanceof Stmt\Function_ => $declaration->name->name . '()',
                $declaration instanceof Stmt\Const_ && isset($declaration->consts[0])
                    => $declaration->consts[0]->name->name,
                default => null,
            };

            // an anonymous class has no name to change
            if ($name === null) {
                continue;
            }

            $name = $prefix . $name;
            $new_name = $declaration instanceof Stmt\ClassLike
                ? $this->codebase->classes_to_move[strtolower($name)] ?? null
                : null;

            if ($new_name !== null && implode('\\', explode('\\', $new_name, -1)) === $destination_ns) {
                continue;
            }

            throw new RefactorException(
                'Cannot rename ' . $storage->name . ' into ' . $destination . ': ' . $name
                    . ' is declared next to it and would move too',
            );
        }
    }

    /**
     * @throws RefactorException
     */
    private function interpretMethodRefactor(
        MethodIdentifier $source_method_id,
        string $source,
        string $destination_class,
        string $destination_name,
    ): void {
        $source_class = $source_method_id->fq_class_name;
        $destination = $destination_class . '::' . $destination_name;
        $declaring_method_id = $this->codebase->methods->getDeclaringMethodId($source_method_id);

        if ($declaring_method_id !== null) {
            self::requireDeclaringClass($source, $source_class, $declaring_method_id->fq_class_name);
        }

        if ($this->codebase->methodExists(
            new MethodIdentifier($destination_class, strtolower($destination_name)),
        )) {
            throw new RefactorException(
                'Destination method ' . $destination . ' already exists',
            );
        }

        $source_lc = strtolower($source);

        if (strtolower($source_class) !== strtolower($destination_class)) {
            if (!$this->codebase->classlikes->classExists($destination_class)) {
                throw new RefactorException(
                    'Destination class ' . $destination_class . ' doesn’t exist',
                );
            }

            $destination_class_storage = $this->codebase->classlike_storage_provider->get($destination_class);

            if (!$this->codebase->methods->getStorage($source_method_id)->is_static
                && !isset($destination_class_storage->parent_classes[strtolower($source_class)])
            ) {
                throw new RefactorException(
                    'Cannot move non-static method ' . $source
                        . ' into unrelated class ' . $destination_class,
                );
            }

            $this->codebase->methods_to_move[$source_lc] = $destination;
        } else {
            foreach ($this->getMethodsToRenameWith($source_method_id, $destination_name) as $method_id) {
                $method_id_lc = strtolower((string) $method_id);
                self::requireSameNewName(
                    (string) $method_id,
                    $destination_name,
                    $this->codebase->methods_to_rename[$method_id_lc] ?? null,
                );
                $this->codebase->methods_to_rename[$method_id_lc] = $destination_name;
                $this->codebase->call_transforms[$method_id_lc . '\((.*\))']
                    = $method_id->fq_class_name . '::' . $destination_name . '($1)';
            }
        }

        $this->codebase->call_transforms[$source_lc . '\((.*\))'] = $destination . '($1)';
    }

    /**
     * @throws RefactorException
     */
    private function interpretPropertyRefactor(
        string $source_class,
        string $source_name,
        string $destination_class,
        string $destination_name,
    ): void {
        $source = $source_class . '::' . $source_name;
        $destination = $destination_class . '::' . $destination_name;

        if (!str_starts_with($destination_name, '$')) {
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
            self::requireDeclaringClass($source, $source_class, $declaring_class);
        }

        if ($this->codebase->propertyExists($destination, true)) {
            throw new RefactorException(
                'Destination property ' . $destination . ' already exists',
            );
        }

        if (strtolower($source_class) !== strtolower($destination_class)) {
            if (!$this->codebase->classlikes->classExists($destination_class)) {
                throw new RefactorException(
                    'Destination class ' . $destination_class . ' doesn’t exist',
                );
            }

            if (!$this->codebase->properties->getStorage($source)->is_static) {
                throw new RefactorException(
                    'Cannot move non-static property ' . $source,
                );
            }

            $source_id = strtolower($source_class) . '::' . $source_name;
            $this->codebase->properties_to_move[$source_id] = $destination;
            $this->codebase->property_transforms[$source_id] = $destination;
        } else {
            $property_name = substr($source_name, 1);
            $new_property_name = substr($destination_name, 1);
            $class_storages = $this->getClassesToRenamePropertyIn($source_class, $property_name);

            foreach ($this->codebase->classlike_storage_provider->getAll() as $class_storage) {
                $declaring_class = $class_storage->declaring_property_ids[$property_name] ?? null;

                if ($declaring_class !== null
                    && isset($class_storages[strtolower($declaring_class)])
                    && isset($class_storage->declaring_property_ids[$new_property_name])
                ) {
                    throw new RefactorException(
                        'Destination property ' . $class_storage->name . '::' . $destination_name . ' already exists',
                    );
                }
            }

            foreach ($class_storages as $class_name_lc => $class_storage) {
                $property_id = $class_storage->name . '::' . $source_name;

                if ($class_storage->is_trait) {
                    throw new RefactorException(
                        'Cannot rename ' . $source . ': the trait ' . $class_storage->name . ' declares it',
                    );
                }

                // the parameter, its uses in the constructor and the named arguments would have to be renamed too
                if ($class_storage->properties[$property_name]->is_promoted) {
                    throw new RefactorException(
                        'Cannot rename promoted property ' . $property_id,
                    );
                }

                $property_id_lc = $class_name_lc . '::' . $source_name;
                self::requireSameNewName(
                    $property_id,
                    $new_property_name,
                    $this->codebase->properties_to_rename[$property_id_lc] ?? null,
                );
                $this->codebase->properties_to_rename[$property_id_lc] = $new_property_name;
                $this->codebase->property_transforms[$property_id_lc]
                    = $class_storage->name . '::' . $destination_name;
            }
        }
    }

    /**
     * @throws RefactorException
     */
    private function interpretConstantRefactor(
        string $source_class,
        string $source_name,
        string $destination_class,
        string $destination_name,
    ): void {
        $source = $source_class . '::' . $source_name;
        $destination = $destination_class . '::' . $destination_name;

        $declaring_storage = $this->getClassDeclaringConstant(
            $this->codebase->classlike_storage_provider->get($source_class),
            $source_name,
        );

        // neither the declaration nor the uses of the constant of a trait are renamed
        if ($declaring_storage->is_trait) {
            throw new RefactorException(
                'Cannot refactor ' . $source . ': it is declared in the trait ' . $declaring_storage->name,
            );
        }

        self::requireDeclaringClass($source, $source_class, $declaring_storage->name);

        if (strtolower($destination_name) === 'class') {
            throw new RefactorException(
                'A class constant must not be called class, it is reserved for class name fetching',
            );
        }

        $changes_class = strtolower($source_class) !== strtolower($destination_class);

        if ($changes_class && !$this->codebase->classlikes->hasFullyQualifiedClassName($destination_class)) {
            throw new RefactorException(
                'Destination class ' . $destination_class . ' doesn’t exist',
            );
        }

        if (isset($this->codebase->classlikes->getConstantsForClass($destination_class)[$destination_name])) {
            throw new RefactorException(
                'Destination constant ' . $destination . ' already exists',
            );
        }

        if ($changes_class) {
            $source_id = strtolower($source_class) . '::' . $source_name;
            $this->codebase->class_constants_to_move[$source_id] = $destination;
            $this->codebase->class_constant_transforms[$source_id] = $destination;
        } else {
            $class_storages = $this->getClassesToRenameConstantIn($source_class, $source_name);

            foreach ($this->codebase->classlike_storage_provider->getAll() as $class_storage) {
                if (!isset($class_storage->constants[$source_name])) {
                    continue;
                }

                $declaring_class = $this->getClassDeclaringConstant($class_storage, $source_name)->name;

                if (!isset($class_storages[strtolower($declaring_class)])) {
                    continue;
                }

                if (isset($class_storage->enum_cases[$source_name])) {
                    throw new RefactorException(
                        'Cannot rename ' . $source . ': the enum ' . $class_storage->name . ' has a case of that name',
                    );
                }

                if (isset($class_storage->constants[$destination_name])
                    || isset($class_storage->enum_cases[$destination_name])
                ) {
                    throw new RefactorException(
                        'Destination constant ' . $class_storage->name . '::' . $destination_name . ' already exists',
                    );
                }
            }

            foreach ($class_storages as $class_name_lc => $class_storage) {
                if ($class_storage->is_trait) {
                    throw new RefactorException(
                        'Cannot rename ' . $source . ': the trait ' . $class_storage->name . ' declares it',
                    );
                }

                $constant_id = $class_name_lc . '::' . $source_name;
                self::requireSameNewName(
                    $class_storage->name . '::' . $source_name,
                    $destination_name,
                    $this->codebase->class_constants_to_rename[$constant_id] ?? null,
                );
                $this->codebase->class_constants_to_rename[$constant_id] = $destination_name;
                $this->codebase->class_constant_transforms[$constant_id]
                    = $class_storage->name . '::' . $destination_name;
            }
        }
    }

    /**
     * The trait that $class_storage has the constant from: it has a copy of it, with the same location
     *
     * @param array<string, true> $visited the traits gone through, which may use each other
     * @psalm-capabilities read-props
     */
    private function getTraitDeclaringConstant(
        ClassLikeStorage $class_storage,
        string $constant_name,
        array $visited = [],
    ): ?ClassLikeStorage {
        $location = ($class_storage->constants[$constant_name] ?? null)?->location;

        foreach ($class_storage->used_traits as $trait) {
            $trait_storage = $this->codebase->classlikes->getStorageFor($trait);

            if ($location !== null
                && $trait_storage !== null
                && !isset($visited[$trait_storage->name])
                && ($trait_storage->constants[$constant_name] ?? null)?->location === $location
            ) {
                $visited[$trait_storage->name] = true;

                return $this->getTraitDeclaringConstant($trait_storage, $constant_name, $visited) ?? $trait_storage;
            }
        }

        return null;
    }

    /** @psalm-capabilities read-props */
    private function isProjectClass(ClassLikeStorage $class_storage): bool
    {
        // an anonymous class has no location of its name
        $location = $class_storage->location ?? $class_storage->stmt_location;

        return $location !== null && $this->config->isInProjectDirs($location->file_path);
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
     * @throws RefactorException when another refactoring of the same run gives the member another name
     * @psalm-pure
     */
    private static function requireSameNewName(string $member_id, string $new_name, ?string $other_new_name): void
    {
        if ($other_new_name !== null && $other_new_name !== $new_name) {
            throw new RefactorException(
                'Cannot rename ' . $member_id . ' to both ' . $other_new_name . ' and ' . $new_name,
            );
        }
    }

    /**
     * The methods that the method overrides, and those that override one of them: renaming only one would leave
     * methods that no longer override or implement it
     *
     * @return list<MethodIdentifier>
     * @psalm-capabilities read-props
     */
    private function getMethodsToRenameWith(MethodIdentifier $method_id, string $new_name): array
    {
        $method_name = $method_id->method_name;
        $related = [];

        foreach ($this->codebase->classlike_storage_provider->getAll() as $class_storage) {
            $declaring_method_id = $class_storage->declaring_method_ids[$method_name] ?? null;

            if ($declaring_method_id === null) {
                continue;
            }

            foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $overridden_method_id) {
                $related[] = [$declaring_method_id->fq_class_name, $overridden_method_id->fq_class_name];
            }
        }

        $class_storages = $this->getRelatedClasses($method_id->fq_class_name, $method_name, $related);

        // a subclass may have its own method of the new name of a private one, but not a class using its trait
        if ($class_storages[strtolower($method_id->fq_class_name)]->is_trait
            || $this->codebase->methods->getStorage($method_id)->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
        ) {
            foreach ($this->codebase->classlike_storage_provider->getAll() as $class_storage) {
                $declaring_method_id = $class_storage->declaring_method_ids[$method_name] ?? null;

                if ($declaring_method_id !== null
                    && isset($class_storages[strtolower($declaring_method_id->fq_class_name)])
                    && isset($class_storage->declaring_method_ids[strtolower($new_name)])
                ) {
                    throw new RefactorException(
                        'Destination method ' . $class_storage->name . '::' . $new_name . ' already exists',
                    );
                }
            }
        }

        return array_values(array_map(
            static fn(ClassLikeStorage $class_storage): MethodIdentifier
                => new MethodIdentifier($class_storage->name, $method_name),
            $class_storages,
        ));
    }

    /**
     * The class and those whose declaration of the property overrides its own, or is overridden by it
     *
     * @return array<lowercase-string, ClassLikeStorage>
     * @psalm-capabilities read-props
     */
    private function getClassesToRenamePropertyIn(string $fq_class_name, string $property_name): array
    {
        $related = [];

        foreach ($this->codebase->classlike_storage_provider->getAll() as $class_storage) {
            $declaring_class = $class_storage->declaring_property_ids[$property_name] ?? null;

            if ($declaring_class === null) {
                continue;
            }

            foreach ($this->getInheritedStorages($class_storage) as $inherited_storage) {
                $inherited_class = $inherited_storage->declaring_property_ids[$property_name] ?? null;

                if ($inherited_class === null) {
                    continue;
                }

                $property_storage = $this->codebase->classlikes->getStorageFor($inherited_class)
                    ->properties[$property_name] ?? null;

                if ($inherited_storage->is_trait
                    || $property_storage?->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
                ) {
                    $related[] = [$declaring_class, $inherited_class];
                }
            }
        }

        return $this->getRelatedClasses($fq_class_name, '$' . $property_name, $related);
    }

    /**
     * The class and those whose declaration of the constant overrides its own, or is overridden by it
     *
     * @return array<lowercase-string, ClassLikeStorage>
     * @psalm-capabilities read-props
     */
    private function getClassesToRenameConstantIn(string $fq_class_name, string $constant_name): array
    {
        $related = [];

        foreach ($this->codebase->classlike_storage_provider->getAll() as $class_storage) {
            if (!isset($class_storage->constants[$constant_name])) {
                continue;
            }

            $declaring_class = $this->getClassDeclaringConstant($class_storage, $constant_name)->name;

            foreach ($this->getInheritedStorages($class_storage) as $inherited_storage) {
                $constant_storage = $inherited_storage->constants[$constant_name] ?? null;

                if ($constant_storage !== null
                    && ($inherited_storage->is_trait
                        || $constant_storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE)
                ) {
                    $related[] = [
                        $declaring_class,
                        $this->getClassDeclaringConstant($inherited_storage, $constant_name)->name,
                    ];
                }
            }
        }

        return $this->getRelatedClasses($fq_class_name, $constant_name, $related);
    }

    /**
     * The class, the interface or the trait that $class_storage has the constant from
     *
     * @psalm-capabilities read-props
     */
    private function getClassDeclaringConstant(ClassLikeStorage $class_storage, string $constant_name): ClassLikeStorage
    {
        $declaring_storage = $this->codebase->classlikes->getConstantDeclaringStorage($class_storage, $constant_name);

        return $this->getTraitDeclaringConstant($declaring_storage, $constant_name) ?? $declaring_storage;
    }

    /**
     * @return list<ClassLikeStorage>
     * @psalm-capabilities read-props
     */
    private function getInheritedStorages(ClassLikeStorage $class_storage): array
    {
        $storages = [];

        foreach ([
            ...array_values($class_storage->parent_classes),
            ...array_values($class_storage->class_implements),
            ...array_values($class_storage->parent_interfaces),
            ...array_values($class_storage->used_traits),
        ] as $fq_class_name) {
            $storage = $this->codebase->classlikes->getStorageFor($fq_class_name);

            if ($storage !== null) {
                $storages[] = $storage;
            }
        }

        return $storages;
    }

    /**
     * The class, then those that $related links to it, directly or through others
     *
     * @param list<array{string, string}> $related the pairs of classes whose declarations of the member have the same
     *                                             name because one overrides the other
     * @return array<lowercase-string, ClassLikeStorage>
     * @throws RefactorException
     * @psalm-capabilities read-props
     */
    private function getRelatedClasses(string $fq_class_name, string $member_name, array $related): array
    {
        $related_classes = [];

        foreach ($related as [$class, $overridden_class]) {
            $related_classes[strtolower($class)][] = strtolower($overridden_class);
            $related_classes[strtolower($overridden_class)][] = strtolower($class);
        }

        $source_storage = $this->codebase->classlike_storage_provider->get($fq_class_name);
        $storages = [strtolower($fq_class_name) => $source_storage];
        $pending = [strtolower($fq_class_name)];

        while ($pending) {
            foreach ($related_classes[array_pop($pending)] ?? [] as $related_class) {
                if (isset($storages[$related_class])) {
                    continue;
                }

                $class_storage = $this->codebase->classlike_storage_provider->get($related_class);

                if (!$this->isProjectClass($class_storage)) {
                    throw new RefactorException(
                        'Cannot rename ' . $source_storage->name . '::' . $member_name . ': ' . $class_storage->name
                            . '::' . $member_name . ', which is not in the project files, has to be renamed with it',
                    );
                }

                $storages[$related_class] = $class_storage;
                $pending[] = $related_class;
            }
        }

        return $storages;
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

        $moved_files = [];

        foreach ($this->codebase->classes_to_move as $source => $destination) {
            $file_path = $this->codebase->classlike_storage_provider->get($source)->location?->file_path;

            // a file declaring several of the classes follows the one it is named after
            if ($file_path === null
                || (isset($moved_files[$file_path])
                    && !str_ends_with('\\' . $source, '\\' . strtolower(basename($file_path, '.php'))))
            ) {
                continue;
            }

            $potential_file_path = $this->config->getPotentialComposerFilePathForClassLike($destination);

            if ($potential_file_path && !file_exists($potential_file_path)) {
                $moved_files[$file_path] = $potential_file_path;
            }
        }

        if ($this->dry_run) {
            return $moved_files;
        }

        foreach ($moved_files as $file_path => $new_file_path) {
            $containing_dir = dirname($new_file_path);

            if (!file_exists($containing_dir)) {
                mkdir($containing_dir, 0777, true);
            }

            rename($file_path, $new_file_path);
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

    /**
     * The files changed since the previous run, or null if a diff run can't tell what the changes affect
     *
     * @return list<string>|null
     */
    private function getDiffFiles(): ?array
    {
        $diff_files = [];

        $project_files = $this->initProjectFiles();

        // the hash of the contents the previous run scanned, which a file added since, or added again after its
        // deletion, has none of. The parser cache is no reference: runs with another composer.lock share it.
        foreach ($project_files as $file_path) {
            if ($this->file_reference_provider->getScannedFileHash($file_path)
                !== $this->file_provider->getContentsHash($file_path)
            ) {
                $diff_files[] = $file_path;
            }
        }

        // A stub can change what any code means, also through the functions and constants it declares, whose uses the
        // references don't record: a stub that is new, changed or deleted makes a full run. The stubs of the config are
        // known now, those of Psalm and of the plugins from the scan of the previous run.
        $config_stub_files = [
            ...$this->config->getStubFiles(),
            ...$this->config->getPreloadedStubFiles(),
            ...$this->config->getPhpStormMetaFiles(),
        ];

        foreach ($config_stub_files as $file_path) {
            // the path the scan gets, see Config::visitStubFiles()
            $file_path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $file_path);

            if (!$this->file_reference_provider->hasFile($file_path)) {
                $this->progress->debug('New stub file ' . $file_path . ': analysing every file' . PHP_EOL);

                return null;
            }
        }

        $deleted_files = array_flip($this->file_reference_provider->getDeletedReferencedFiles());

        // The project files that depend on any other file the previous run scanned (an extra file, a file of a
        // Composer package, which can change without composer.lock) are analysed again, not that file itself: it is
        // only scanned, and neither the parser cache nor the storage cache keeps every one of them (none in a vendor
        // directory, none declaring a class declared elsewhere too)
        foreach ($this->file_reference_provider->getFiles() as $file_path) {
            if (isset($project_files[$file_path])) {
                continue;
            }

            $is_stub = $this->file_reference_provider->isStubFile($file_path);

            // a deleted file is a diff file already
            if (isset($deleted_files[$file_path])) {
                if ($is_stub) {
                    $this->progress->debug('Deleted stub file ' . $file_path . ': analysing every file' . PHP_EOL);

                    return null;
                }

                continue;
            }

            $hash = $this->file_provider->getContentsHash($file_path);

            if ($hash === $this->file_reference_provider->getScannedFileHash($file_path)) {
                continue;
            }

            if ($is_stub) {
                $this->progress->debug('Changed stub file ' . $file_path . ': analysing every file' . PHP_EOL);

                return null;
            }

            $diff_files[] = $file_path;
            // the run may not scan the file again: no file it analyses again uses it any more
            $this->file_reference_provider->setScannedFileHash($file_path, $hash);
        }

        foreach ($this->extra_files as $file_path) {
            if (!isset($project_files[$file_path]) && !$this->file_reference_provider->hasFile($file_path)) {
                $diff_files[] = $file_path;
            }
        }

        return $diff_files;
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
        $this->codebase->analyzer->analyzes_part_of_the_project = true;

        $this->startScan();

        $files_to_check = [];
        foreach ($paths_to_check as $path) {
            if ($this->file_provider->isDirectory($path)) {
                $file_paths = $this->file_provider->getFilesInDir($path, $this->config->getFileExtensions());
                $files_to_check += array_combine($file_paths, $file_paths);
            } elseif ($this->file_provider->fileExists($path)) {
                $files_to_check[$path] = $path;
            }
        }

        if (!$this->project_files_initialized) {
            $this->project_files = $files_to_check;
        }
        $this->initExtraFiles();

        $this->preloadForAnalysisWorkers(count($this->project_files ?? []));

        $this->loadSetup();

        foreach ($paths_to_check as $path) {
            $this->progress->debug('Checking ' . $path . PHP_EOL);

            if (isset($files_to_check[$path])) {
                $this->check_paths_files[] = $path;
                $this->config->hide_external_errors = $this->config->isInProjectDirs($path);
            }
        }

        $this->codebase->addFilesToAnalyze($files_to_check);

        Perf\Collector::step('reference_cache.load');
        $this->file_reference_provider->loadReferenceCache();

        $this->codebase->scanFiles($this->scanThreads, 'scan.project');

        $this->finishScan();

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
                true,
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
        $this->codebase->file_reference_provider->removeDeletedFilesFromReferences();

        if ($this->project_cache_provider) {
            $this->project_cache_provider->processSuccessfulRun($start_time, $psalm_version);
        }

        if ($this->reference_stamps !== null && $this->file_reference_provider->cache) {
            ReferenceIndex::build($this->codebase, array_values($this->initProjectFiles()), $this->reference_stamps)
                ->save($this->file_reference_provider->cache);
        }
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
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs|read-globals
     */
    public function getReferencedFilesFromDiff(array $diff_files, bool $include_referencing_files = true): array
    {
        $files = array_combine($diff_files, $diff_files);
        $inheriting_files = array_values($files);

        for ($i = 0; isset($inheriting_files[$i]); ++$i) {
            foreach ($this->file_reference_provider->getFilesInheritingFromFile($inheriting_files[$i]) as $file_path) {
                if (!isset($files[$file_path])) {
                    $files[$file_path] = $file_path;
                    $inheriting_files[] = $file_path;
                }
            }
        }

        if ($include_referencing_files) {
            foreach ($inheriting_files as $inheriting_file) {
                foreach ($this->file_reference_provider->getFilesReferencingFile($inheriting_file) as $file_path) {
                    $files[$file_path] = $file_path;
                }
            }
        }

        return $files;
    }

    public function fileExists(string $file_path): bool
    {
        return $this->file_provider->fileExists($file_path);
    }

    public function isDirectory(string $file_path): bool
    {
        return $this->file_provider->isDirectory($file_path);
    }

    /**
     * @param bool|null $safe_types whether not to trust docblock types, null for the default of each fix
     */
    public function alterCodeAfterCompletion(
        bool $dry_run = false,
        ?bool $safe_types = null,
        bool $show_diff = false,
    ): void {
        $this->codebase->alter_code = true;
        $this->codebase->infer_types_from_usage = true;
        $this->show_issues = false;
        $this->dry_run = $dry_run;
        $this->show_diff = $show_diff;
        $this->only_replace_php_types_with_non_docblock_types = $safe_types === true;
        $this->replace_loose_comparisons_of_docblock_types = $safe_types === false;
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
     * @throws UnexpectedValueException if Psalm can't analyse code for this version
     * @psalm-pure
     */
    public static function checkPhpVersion(string $version): void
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
    }

    /**
     * @param 'cli'|'config'|'composer'|'tests' $source
     */
    public function setPhpVersion(string $version, string $source): void
    {
        self::checkPhpVersion($version);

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
            ...self::getSupportedIssuesToFix(),
            ...self::NAMED_ISSUES_TO_FIX,
            ...$this->getPluginIssuesToFix(),
        ];

        $unsupportedIssues = array_diff(array_keys($issues), $supported_issues_to_fix);

        if ($unsupportedIssues !== []) {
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
        return [...self::getSupportedIssuesToFix(), ...$this->getPluginIssuesToFix()];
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
            self::getSupportedIssuesToFix(),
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
     * StatementsProvider keeps serialized, whatever arrayCache says. Psalter also fetches the file again
     * for each param, function or class it fixes.
     *
     * @var array<string, array{list<Stmt>, int}>
     */
    private array $mutation_statements = [];

    private int $mutation_statements_bytes = 0;

    /**
     * The last file whose statements alone take more than the budget, kept in addition to $mutation_statements: the
     * larger the file, the longer it takes to read its statements again.
     *
     * @var array{string, list<Stmt>}|null
     */
    private ?array $large_mutation_statements = null;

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
        $this->large_mutation_statements = null;
        $this->mutation_statements_seen = [];
    }

    /**
     * The statements of a file that may be asked for many times
     *
     * @internal
     * @return list<Stmt>
     */
    public function getStatementsForMutations(string $file_path): array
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

        if ($this->large_mutation_statements !== null && $this->large_mutation_statements[0] === $file_path) {
            return $this->large_mutation_statements[1];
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
            $this->large_mutation_statements = [$file_path, $stmts];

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
            $fq_class_name = $original_method_id->fq_class_name;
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
            $file_analyzer->clearClassLikeAnalyzers();
            $file_analyzer->clearSourceBeforeDestruction();
        }
    }

    public function getFunctionLikeAnalyzer(
        MethodIdentifier $method_id,
        string $file_path,
    ): ?MethodAnalyzer {
        $file_analyzer = new FileAnalyzer(
            $this,
            $file_path,
            $this->config->shortenFileName($file_path),
        );

        $file_analyzer->populateCheckers($this->getStatementsForMutations($file_analyzer->getFilePath()), false);

        $function_analyzer = $file_analyzer->getFunctionLikeAnalyzer($method_id);

        $file_analyzer->clearClassLikeAnalyzers();

        return $function_analyzer;
    }

    /**
     * Whether psalter can fix the issue: a plugin knows whether it fixes its own
     *
     * @psalm-pure
     */
    public static function canFixIssue(CodeIssue $issue): bool
    {
        return $issue instanceof PluginIssue
            || !str_starts_with($issue::class, 'Psalm\\Issue\\')
            || in_array($issue::class, self::SUPPORTED_ISSUES_TO_FIX, true)
            || in_array($issue::getIssueType(), self::NAMED_ISSUES_TO_FIX, true);
    }

    /**
     * @return array<int, string>
     * @psalm-pure
     */
    public static function getSupportedIssuesToFix(): array
    {
        return array_map(
            /** @param class-string<CodeIssue> $issue_class */
            static fn(string $issue_class): string => $issue_class::getIssueType(),
            self::SUPPORTED_ISSUES_TO_FIX,
        );
    }
}
