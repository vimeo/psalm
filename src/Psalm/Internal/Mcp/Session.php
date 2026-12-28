<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use InvalidArgumentException;
use LanguageServerProtocol\Position;
use LanguageServerProtocol\Range;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\BaselineMatcher;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Cli\ProjectBootstrap;
use Psalm\Internal\CliUtils;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Composer;
use Psalm\Internal\LanguageServer\PHPMarkdownContent;
use Psalm\Internal\LanguageServer\Progress as LanguageServerProgress;
use Psalm\Internal\LanguageServer\Reference;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\ProjectCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
use Psalm\Progress\VoidProgress;
use Psalm\Report\ConsoleReport;
use Psalm\Report\JsonReport;
use Psalm\Report\ReportOptions;
use Throwable;

use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_merge;
use function array_slice;
use function array_values;
use function clearstatcache;
use function count;
use function explode;
use function file_put_contents;
use function get_included_files;
use function implode;
use function in_array;
use function is_dir;
use function is_file;
use function is_string;
use function ksort;
use function preg_replace;
use function realpath;
use function rtrim;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function substr_count;
use function time;
use function trim;
use function usort;

use const DIRECTORY_SEPARATOR;

/**
 * What the MCP tools answer from: the project's codebase, kept in memory and in server mode like the
 * language server keeps it, and brought up to date with the files on disk before each tool call
 *
 * @internal
 */
final class Session
{
    private const MAX_REFERENCES = 200;

    private const PATHS_NOTE = ' Unused classes and methods, unused suppressions and taint issues are only reported'
        . ' when the whole project is checked (call this tool without paths).';

    private readonly Codebase $codebase;

    private readonly Config $config;

    private bool $ready = false;

    private int $threads;

    private readonly FileStates $file_states;

    /**
     * The files this process can't load again: the config, the project's autoloader, plugins, dependencies and stubs
     */
    private readonly FileStates $setup_states;

    /**
     * The project files under their path keys, see getPathKey()
     *
     * @var array<string, string>
     */
    private array $file_keys = [];

    /**
     * Counts the changes to the project files, so that a file analysed before one of them is analysed again
     */
    private int $generation = 0;

    /**
     * The generation each file was last analysed in
     *
     * @var array<string, int>
     */
    private array $analyzed_in = [];

    /**
     * The issues found before the analysis, while scanning and populating the project and by the plugins that handle
     * AfterCodebasePopulated, as the last scan of the project after a change found them
     *
     * @var array<string, list<IssueData>>
     */
    private array $setup_issues = [];

    /**
     * How many issues each `issueHandlers` suppression suppressed before the analysis, as Config counts them
     *
     * @var array{type: string, index: int, count: int}[]
     */
    private array $setup_suppressions = [];

    /**
     * The files of the issues found before the analysis, suppressed ones included: they are scanned again after a
     * change, since what they found may depend on other files
     *
     * @var array<string, true>
     */
    private array $setup_issue_files = [];

    /**
     * What the last analysis of the whole project found without (0) and with (1) the taint analysis, until a project
     * file changes
     *
     * @var array<int<0, 1>, array{
     *     issues: list<IssueData>,
     *     unused_handlers: list<IssueData>,
     *     type_coverage: string|null,
     * }>
     */
    private array $last_project_runs = [];

    /**
     * @param array<string,array<string,array{o:int, s: list<string>}>> $issue_baseline
     * @param list<string> $setup_files the files that this session was made from, whether they exist or not
     * @param int $started_at when this process began to read them
     */
    public function __construct(
        private readonly ProjectAnalyzer $project_analyzer,
        private readonly array $issue_baseline,
        array $setup_files,
        private readonly string $base_dir,
        private readonly int $started_at,
    ) {
        $this->codebase = $project_analyzer->getCodebase();
        $this->config = $this->codebase->config;
        $this->threads = $project_analyzer->threads;
        $this->file_states = new FileStates();
        $this->setup_states = new FileStates();

        foreach ($setup_files as $file_path) {
            $this->setup_states->record($file_path);
        }

        // before the plugins read them, and in the language server before it is copied: isOutdated() compares with this
        $this->config->getPluginFileReads()->getCacheDependencies();
    }

    /**
     * @param array<string,string|false|list<string|false>> $options
     * @param list<string> $setup_files
     * @param int<1, max> $threads
     * @param int<1, max> $scan_threads
     */
    public static function create(
        Config $config,
        string $base_dir,
        array $options,
        array $setup_files,
        int $started_at,
        int $threads,
        int $scan_threads,
    ): self {
        CliUtils::initCachePhpVersion($options, $config);

        // in memory, so that this server and a `psalm` run in the same project don't share a cache
        $lock_file = Composer::getLockFile($base_dir);
        $providers = new Providers(
            new FileProvider,
            new ParserCacheProvider($config, CacheMode::Memory),
            new FileStorageCacheProvider($config, $lock_file, CacheMode::Memory),
            new ClassLikeStorageCacheProvider($config, $lock_file, CacheMode::Memory),
            new FileReferenceCacheProvider($config, $lock_file, CacheMode::Memory),
            new ProjectCacheProvider(CacheMode::Memory),
        );

        $progress = new VoidProgress();

        $codebase = new Codebase($config, $providers, $progress);
        $codebase->language_server = true;
        // psalm_trace runs the taint analysis whatever the config says
        $codebase->record_string_starts = true;
        $codebase->collectLocations();

        if ($config->find_unused_code) {
            $codebase->reportUnusedCode();
        }

        if ($config->find_unused_variables) {
            $codebase->reportUnusedVariables();
        } else {
            // reportUnusedCode() turns it on
            $codebase->find_unused_variables = false;
        }

        $project_analyzer = new ProjectAnalyzer(
            $config,
            $providers,
            null,
            [],
            $threads,
            $scan_threads,
            $progress,
            $codebase,
        );

        CliUtils::initPhpVersion($options, $config, $project_analyzer);

        $issue_baseline = [];

        if (!isset($options['ignore-baseline'])) {
            $baseline_file = isset($options['use-baseline']) && is_string($options['use-baseline'])
                ? $options['use-baseline']
                : $config->error_baseline;

            if ($baseline_file !== null) {
                $issue_baseline = ProjectBootstrap::readBaselineFile($baseline_file);
                $setup_files[] = $baseline_file;
            }
        }

        return new self($project_analyzer, $issue_baseline, $setup_files, $base_dir, $started_at);
    }

    /**
     * The session of a language server, whose project analyzer scans the project itself: call this before it does, and
     * setReady() after it. Its answers are found in a Snapshot, since they change what the language server has in
     * memory.
     *
     * @param array<string,array<string,array{o:int, s: list<string>}>> $issue_baseline
     * @param list<string> $setup_files
     */
    public static function createShared(
        ProjectAnalyzer $project_analyzer,
        array $issue_baseline,
        array $setup_files,
        string $base_dir,
    ): self {
        $baseline_file = $project_analyzer->getCodebase()->config->error_baseline;

        if ($baseline_file !== null) {
            $setup_files[] = $baseline_file;
        }

        $session = new self($project_analyzer, $issue_baseline, $setup_files, $base_dir, time());
        // the language server itself analyses the few files that are open, in one thread
        $session->threads = $project_analyzer->scanThreads;

        foreach ($session->getProjectFiles() as $file_path) {
            $session->file_states->record($file_path);
        }

        IssueBuffer::recordAcceptedIssueFiles();

        return $session;
    }

    public function setReady(): void
    {
        $this->setup_issue_files = IssueBuffer::stopRecordingAcceptedIssueFiles();
        $this->setup_issues = IssueBuffer::getIssuesData();
        $this->setup_suppressions = $this->config->getIssueHandlerSuppressions();
        $this->ready = true;
    }

    /**
     * In a copy of the language server, which must not write to the editor: replaces the text that the editor has for
     * its open files by the one on disk, which is what the agent works with
     */
    public function detachFromEditor(): void
    {
        if ($this->project_analyzer->progress instanceof LanguageServerProgress) {
            $this->project_analyzer->progress->setServer(null);
        }

        $replaced = $this->codebase->file_provider->useDiskContents();

        if ($replaced !== []) {
            $this->reloadFiles($replaced);
        }
    }

    /**
     * Whether a file that this process can't load again changed, so that a new process has to take its place
     */
    public function isOutdated(): bool
    {
        clearstatcache();

        foreach ($this->setup_states->getFiles() as $file_path) {
            if ($this->setup_states->record($file_path)) {
                return true;
            }
        }

        if ($this->recordSetupFiles() || $this->config->arePluginFileReadsOutdated()) {
            return true;
        }

        $missing_classes = $this->codebase->scanner->getMissingClassNames();
        if ($missing_classes !== []) {
            foreach ($this->config->findFilesForMissingClassLikes($missing_classes) as $file_path) {
                $real_path = realpath($file_path);
                if (!$this->config->isInProjectDirs($real_path === false ? $file_path : $real_path)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Records the files loaded and scanned since the last call, except the project files, which sync() reloads. Tells
     * whether one of them may have changed after it was loaded.
     */
    private function recordSetupFiles(): bool
    {
        if (!$this->ready) {
            return false;
        }

        $changed = false;

        foreach ([
            ...$this->config->plugin_paths,
            ...array_keys($this->codebase->scanner->getScannedFiles()),
            ...get_included_files(),
        ] as $file_path) {
            // the files in the phar change only with it, and it is one of the setup files
            if ($this->setup_states->has($file_path)
                || $this->file_states->has($file_path)
                || str_starts_with($file_path, 'phar://')
            ) {
                continue;
            }

            $this->setup_states->record($file_path);
            $changed = $this->setup_states->isWrittenSince($file_path, $this->started_at) || $changed;
        }

        return $changed;
    }

    /**
     * The issues Psalm reports in the given files
     *
     * @param list<string> $paths
     * @param list<string> $types only these issue types, all of them if empty
     * @param string $report_path where to write all the issues to if they are too many to return
     */
    public function check(array $paths, bool $show_info, array $types, string $report_path): string
    {
        $this->sync();

        $files = $this->resolveAll($paths);
        $this->analyze($files);
        IssueBuffer::addIssues(array_intersect_key($this->setup_issues, $files));

        $issue_baseline = $this->issue_baseline;
        $issues = self::removeBaselined(
            $this->config,
            $issue_baseline,
            array_merge(...array_values(array_intersect_key(IssueBuffer::clear(), $files))),
        );

        return $this->report($issues, count($files), $show_info, $types, $report_path, self::PATHS_NOTE);
    }

    /**
     * The issues Psalm reports in the whole project, as `psalm` reports them: with unused code, unused suppressions,
     * and taint paths between files if the config runs the taint analysis
     *
     * @param list<string> $types only these issue types, all of them if empty
     * @param string $report_path where to write all the issues to if they are too many to return
     */
    public function checkProject(bool $show_info, array $types, string $report_path): string
    {
        $this->sync();
        $run = $this->analyzeEverything($this->config->run_taint_analysis, $types !== []);

        $issue_baseline = $this->issue_baseline;
        $issues = self::removeBaselined($this->config, $issue_baseline, $run['issues']);

        if ($this->config->find_unused_baseline_entry) {
            $issues = array_merge($issues, ...array_values(IssueBuffer::getUnusedBaselineEntries($issue_baseline)));
        }

        return $this->report(
            [...$issues, ...$run['unused_handlers']],
            count($this->file_states->getFiles()),
            $show_info,
            $types,
            $report_path,
            $run['type_coverage'] === null ? '' : ' ' . $run['type_coverage'] . ', so a full `psalm` run fails.',
        );
    }

    /**
     * The steps of the taint issues of the project, which a check of its files alone does not find. Also those in the
     * baseline: an agent asks for them to fix them.
     *
     * @param list<string> $types only these issue types, all of them if empty
     */
    public function trace(?string $file, ?int $line, array $types): string
    {
        $this->sync();
        $file_path = $file === null ? null : $this->resolveFile($file);
        $run = $this->analyzeEverything(true, $file !== null || $line !== null || $types !== []);
        $issues = array_values(array_filter(
            $run['issues'],
            static fn(IssueData $issue): bool => $issue->taint_trace !== null,
        ));

        $report_options = new ReportOptions();
        $report_options->show_info = true;

        return TaintReport::create((new JsonReport($issues, [], $report_options))->create(), $file_path, $line, $types);
    }

    /**
     * Analyses every project file again, as a full run of `psalm` does
     *
     * @param bool $is_filtered whether the call shows a part of the issues, which the last run found already unless a
     *                          project file changed
     * @return array{issues: list<IssueData>, unused_handlers: list<IssueData>, type_coverage: string|null} the issues,
     *         also those in the baseline, the unused `issueHandlers`, and what is wrong with the type coverage
     */
    private function analyzeEverything(bool $taint, bool $is_filtered): array
    {
        $key = $taint ? 1 : 0;

        if ($is_filtered && isset($this->last_project_runs[$key])) {
            return $this->last_project_runs[$key];
        }

        $files = [];
        foreach ($this->file_states->getFiles() as $file_path) {
            $files[$file_path] = $file_path;
        }

        $codebase = $this->codebase;
        $track_unused_suppressions = $this->config->find_unused_psalm_suppress;

        // every method is analysed again, also the unchanged ones whose issues a server keeps: the taint graph and
        // the unused code detection need what their analysis adds
        $codebase->file_reference_provider->setAnalyzedMethods([]);
        $codebase->taint_flow_graph = $taint ? new TaintFlowGraph() : null;
        $codebase->track_unused_suppressions = $track_unused_suppressions;

        // the suppressions that the last run used
        IssueBuffer::clearCache();
        $this->config->clearIssueHandlerSuppressions();
        $this->config->combineIssueHandlerSuppressions($this->setup_suppressions);
        IssueBuffer::addIssues($this->setup_issues);

        try {
            $this->analyze($files, true);
        } finally {
            // it holds the data flow of the whole project
            $codebase->taint_flow_graph = null;
            $codebase->track_unused_suppressions = false;
        }

        foreach ($this->config->config_issues as $issue) {
            IssueBuffer::maybeAdd($issue);
        }

        return $this->last_project_runs[$key] = [
            'issues' => array_merge(...array_values(IssueBuffer::clear())),
            'unused_handlers' => $this->config->find_unused_issue_handler_suppression
                ? IssueBuffer::getUnusedIssueHandlerSuppressions($this->config)
                : [],
            'type_coverage' => $this->config->min_type_coverage === null
                ? null
                : IssueBuffer::getTypeCoverageBelowMinimumMessage(
                    $codebase->analyzer->getTotalTypeCoverage($codebase),
                    $this->config->min_type_coverage,
                ),
        ];
    }

    /**
     * @param array<string,array<string,array{o:int, s:array<int, string>}>> $issue_baseline
     * @param list<IssueData> $found_issues
     * @return list<IssueData> the issues that are not in the baseline
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function removeBaselined(Config $config, array &$issue_baseline, array $found_issues): array
    {
        $issues = [];

        foreach ($found_issues as $issue_data) {
            if (!BaselineMatcher::consume(
                $config,
                $issue_baseline,
                $issue_data->file_name,
                $issue_data->type,
                $issue_data->selected_text,
            )) {
                $issues[] = $issue_data;
            }
        }

        return $issues;
    }

    /**
     * @param list<IssueData> $issues
     * @param list<string> $types
     */
    private function report(
        array $issues,
        int $file_count,
        bool $show_info,
        array $types,
        string $report_path,
        string $note,
    ): string {
        $report_options = new ReportOptions();
        $report_options->use_color = false;
        $report_options->show_info = $show_info;

        // the answer to a call with types is made from the JSON
        $report = $types === [] ? (new ConsoleReport($issues, [], $report_options))->create() : '';

        $count = 0;
        $info_count = 0;
        foreach ($issues as $issue_data) {
            if ($issue_data->severity === IssueData::SEVERITY_INFO) {
                $info_count++;
            }
            if ($show_info || $issue_data->severity !== IssueData::SEVERITY_INFO) {
                $count++;
            }
        }

        $level_note = ErrorLevelNote::create($this->config->level, $show_info ? $info_count : 0);

        $summary = $count === 0
            ? 'No issues found in ' . self::countFiles($file_count) . '.'
            : $count . ' issue' . ($count === 1 ? '' : 's') . ' found in ' . self::countFiles($file_count) . '.';

        $output = rtrim($report) . ($report === '' ? '' : "\n\n") . $summary . $note;

        if (strlen($output) <= CheckReport::MAX_LENGTH && $types === []) {
            return $output . $level_note;
        }

        $json = (new JsonReport($issues, [], $report_options))->create();
        CheckReport::createDirectory($report_path);
        file_put_contents($report_path, $json);

        return CheckReport::create($output, $json, $types, $report_path) . "\n\n"
            . ($types === [] ? '' : 'Of all types: ') . $summary . $note . $level_note;
    }

    /**
     * What Psalm knows about the code at a position: the type of each expression there, and the declaration
     * and location of the class, function, method, property or constant it refers to
     */
    public function inspect(string $file, int $line, ?int $column, ?string $text): string
    {
        $this->sync();
        $file_path = $this->resolveFile($file);
        $entries = $this->getEntries($file_path, $line, $column, $text);
        $contents = $this->codebase->getFileContents($file_path);

        /** @var array<string, array{start: int, end: int, type: ?string, symbol: ?string}> $spans */
        $spans = [];

        foreach ($entries as [$start, $end, $value, $is_type]) {
            $key = $start . ':' . $end;
            $spans[$key] ??= ['start' => $start, 'end' => $end, 'type' => null, 'symbol' => null];

            if ($is_type) {
                $spans[$key]['type'] = $value;
            } elseif (self::isExpressionSymbol($value)) {
                // an assigned value, recorded as `start-end:type`
                $spans[$key]['type'] ??= (string) preg_replace('/^[^:]*:/', '', $value);
            } else {
                $spans[$key]['symbol'] = $value;
            }
        }

        $output = [];

        foreach ($spans as $span) {
            $item = '`' . self::shorten(substr($contents, $span['start'], $span['end'] - $span['start'])) . '` at '
                . $this->formatPosition($contents, $span['start']);

            if ($span['type'] !== null) {
                $item .= "\n  type: " . $span['type'];
            }

            if ($span['symbol'] !== null) {
                $item .= "\n  symbol: " . $this->describeSymbol($file_path, $span['symbol']);
            }

            $output[] = $item;
        }

        if ($output === []) {
            return 'Psalm has no type or symbol at ' . $this->config->shortenFileName($file_path) . ':' . $line
                . ($column !== null ? ':' . $column : '') . '.';
        }

        return implode("\n\n", $output);
    }

    /**
     * Where a class, function, method, property or class constant is used in the project
     */
    public function references(
        ?string $symbol,
        ?string $file,
        ?int $line,
        ?int $column,
        ?string $text,
    ): string {
        $this->sync();

        if ($symbol === null) {
            if ($file === null || $line === null) {
                throw new ToolError('Give either `symbol` or `file` and `line` (with `column` or `text`).');
            }

            $symbol = $this->getSymbolAt($file, $line, $column, $text);
        }

        $symbol = SymbolIndex::normalize($symbol);

        if ($symbol === '') {
            throw new ToolError('`symbol` is empty.');
        }

        $this->analyzeProject();

        $locations = $this->codebase->findReferencesToSymbol($symbol);

        if ($locations === []) {
            return 'No references to ' . $symbol . ' found. Names must be fully qualified: `App\Foo`,'
                . ' `App\Foo::bar` for a method, `App\Foo::$bar` for a property, `App\Foo::BAR` for a constant,'
                . ' `App\foo` for a function.';
        }

        usort($locations, static fn(CodeLocation $a, CodeLocation $b): int =>
            [$a->file_name, $a->getLineNumber(), $a->getColumn()]
                <=> [$b->file_name, $b->getLineNumber(), $b->getColumn()]);

        $positions = [];
        foreach ($locations as $location) {
            // a call and the name in it can start at the same place
            $positions[$location->file_name . ':' . $location->getLineNumber() . ':' . $location->getColumn()]
                = $location;
        }

        $count = count($positions);
        $output = [];
        foreach (array_slice($positions, 0, self::MAX_REFERENCES) as $position => $location) {
            $output[] = $position . ' ' . trim(self::shorten($location->getSnippet()));
        }

        return $count . ' reference' . ($count === 1 ? '' : 's') . ' to ' . $symbol . ':' . "\n"
            . implode("\n", $output)
            . ($count > self::MAX_REFERENCES ? "\n(" . ($count - self::MAX_REFERENCES) . ' more not shown)' : '');
    }

    /**
     * The classes, functions and members whose name has the query in it
     */
    public function symbols(string $query): string
    {
        $this->sync();

        return (new SymbolIndex($this->codebase))->search($query);
    }

    /**
     * The methods, properties and constants of a type, or of the type of the code at a position
     */
    public function members(
        ?string $type,
        ?string $file,
        ?int $line,
        ?int $column,
        ?string $text,
        ?string $name,
    ): string {
        $this->sync();
        $type ??= $file === null || $line === null
            ? throw new ToolError('Give either `type` or `file` and `line` (with `column` or `text`).')
            : $this->getTypeAt($file, $line, $column, $text);

        return (new SymbolIndex($this->codebase))->members($type, $name);
    }

    /**
     * What extends, implements or uses a class, or overrides a method
     */
    public function implementations(
        ?string $symbol,
        ?string $file,
        ?int $line,
        ?int $column,
        ?string $text,
    ): string {
        $this->sync();
        $symbol ??= $file === null || $line === null
            ? throw new ToolError('Give either `symbol` or `file` and `line` (with `column` or `text`).')
            : $this->getSymbolAt($file, $line, $column, $text);

        return (new SymbolIndex($this->codebase))->implementations($symbol);
    }

    /**
     * The project files in the paths, which can have other files too
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function resolveProjectPaths(array $paths): array
    {
        $this->sync();

        return array_values($this->resolveAll($paths));
    }

    /**
     * @param list<string> $paths
     * @return array<string, string>
     */
    private function resolveAll(array $paths): array
    {
        $files = [];

        foreach ($paths as $path) {
            foreach ($this->resolveProjectFiles($path) as $file_path) {
                $files[$file_path] = $file_path;
            }
        }

        return $files;
    }

    /**
     * The type of the innermost expression at the position, or the class that is named there
     */
    private function getTypeAt(string $file, int $line, ?int $column, ?string $text): string
    {
        if ($column === null && ($text === null || $text === '')) {
            throw new ToolError('Point at an expression with `column` or `text`.');
        }

        $file_path = $this->resolveFile($file);
        $type = null;

        foreach ($this->getEntries($file_path, $line, $column, $text) as [, , $value, $is_type]) {
            if ($is_type) {
                $type = $value;
            } elseif (self::isExpressionSymbol($value)) {
                $type = (string) preg_replace('/^[^:]*:/', '', $value);
            } elseif ($this->codebase->classlike_storage_provider->has($value)) {
                $type = $value;
            }
        }

        return $type ?? throw new ToolError('Psalm has no type at ' . $this->config->shortenFileName($file_path) . ':'
            . $line . '.');
    }

    private function getSymbolAt(string $file, int $line, ?int $column, ?string $text): string
    {
        $file_path = $this->resolveFile($file);

        foreach ($this->getEntries($file_path, $line, $column, $text) as [, , $symbol, $is_type]) {
            if ($is_type || str_starts_with($symbol, '*') || self::isExpressionSymbol($symbol)) {
                continue;
            }

            // the title has the declared case of a method's name, the symbol has it lowercased
            try {
                $markup = $this->codebase->getMarkupContentForSymbolByReference(
                    new Reference($file_path, $symbol, new Range(new Position(0, 0), new Position(0, 0))),
                );
            } catch (Throwable) {
                $markup = null;
            }

            return $markup instanceof PHPMarkdownContent && $markup->title !== null ? $markup->title : $symbol;
        }

        throw new ToolError('No class, function, method, property or constant is used there. Point `column` or'
            . ' `text` at its name, or pass its fully qualified name as `symbol`.');
    }

    private function describeSymbol(string $file_path, string $symbol): string
    {
        if (str_starts_with($symbol, '*')) {
            return substr($symbol, 1) . ' (Psalm can\'t find it)';
        }

        $reference = new Reference($file_path, $symbol, new Range(new Position(0, 0), new Position(0, 0)));

        try {
            $markup = $this->codebase->getMarkupContentForSymbolByReference($reference);
            $location = $this->codebase->getSymbolLocationByReference($reference);
        } catch (Throwable) {
            return $symbol;
        }

        // the title has the declared case of a method's name, the symbol has it lowercased
        $description = $markup instanceof PHPMarkdownContent && $markup->title !== null ? $markup->title : $symbol;

        if ($location !== null) {
            $description .= ', declared at ' . $location->file_name . ':' . $location->getLineNumber() . ':'
                . $location->getColumn();
        }

        if ($markup instanceof PHPMarkdownContent) {
            $description .= "\n" . self::indent(trim($markup->code), 4);

            if ($markup->description !== null && trim($markup->description) !== '') {
                $description .= "\n" . self::indent(trim($markup->description), 4);
            }
        }

        return $description;
    }

    /**
     * The names of the classes, functions, methods, properties and constants declared in the file, as reference
     * map entries, since the reference map has only their uses
     *
     * @return array<int, array{0: int, 1: string}>
     */
    private function getDeclarationMap(string $file_path): array
    {
        try {
            $file_storage = $this->codebase->file_storage_provider->get($file_path);
        } catch (InvalidArgumentException) {
            return [];
        }

        $map = [];
        $add = /**
         * @psalm-capabilities read-props|write-this-props|write-refs
         */
        static function (?CodeLocation $location, string $symbol) use (&$map, $file_path): void {
            if ($location !== null && $location->file_path === $file_path) {
                [$start, $end] = $location->getSelectionBounds();
                $map[$start] = [$end, $symbol];
            }
        };

        foreach ($file_storage->classlikes_in_file as $fq_class_name_lc => $_) {
            try {
                $storage = $this->codebase->classlike_storage_provider->get($fq_class_name_lc);
            } catch (InvalidArgumentException) {
                continue;
            }

            $add($storage->location, $storage->name);

            // lowercase, as in the reference map
            foreach ($storage->methods as $method_name_lc => $method_storage) {
                $add($method_storage->location, $storage->name . '::' . $method_name_lc . '()');
            }

            foreach ($storage->properties as $property_name => $property_storage) {
                $add($property_storage->location, $storage->name . '::$' . $property_name);
            }

            foreach ($storage->constants as $constant_name => $constant_storage) {
                $add($constant_storage->location, $storage->name . '::' . $constant_name);
            }
        }

        foreach ($file_storage->functions as $function_id => $function_storage) {
            $cased_name = (string) $function_storage->cased_name;
            $add($function_storage->location, substr($function_id, 0, -strlen($cased_name)) . $cased_name . '()');
        }

        return $map;
    }

    /**
     * The entries of the type and reference maps at the position, innermost last, or those that start on the line
     * without a column and a text
     *
     * @return list<array{int, int, string, bool}> start, end, type or symbol, whether it is a type
     */
    private function getEntries(string $file_path, int $line, ?int $column, ?string $text): array
    {
        $this->analyzeForQuery($file_path);

        [$line_start, $line_end] = $this->getLineBounds($file_path, $line);
        [$from, $to] = $this->getSpan($file_path, $line, $line_start, $line_end, $column, $text);

        [$reference_map, $type_map] = $this->codebase->analyzer->getMapsForFile($file_path);
        $reference_map += $this->getDeclarationMap($file_path);

        $entries = [];

        foreach ([[$type_map, true], [$reference_map, false]] as [$map, $is_type]) {
            foreach ($map as $start => [$end, $value]) {
                // ends are exclusive, but the language server treats them as inclusive too
                if ($start < $to && $end >= $from && $start >= $line_start) {
                    $entries[$start . ':' . $end . ':' . ($is_type ? 't' : 'r')] = [$start, $end, $value, $is_type];
                }
            }
        }

        // outermost first, so that what the agent pointed at comes last
        usort(
            $entries,
            static fn(array $a, array $b): int => [$a[0], -$a[1], $a[3] ? 0 : 1] <=> [$b[0], -$b[1], $b[3] ? 0 : 1],
        );

        return $entries;
    }

    /**
     * The byte range the agent points at on the line, or the whole line
     *
     * @return array{int, int}
     */
    private function getSpan(
        string $file_path,
        int $line,
        int $line_start,
        int $line_end,
        ?int $column,
        ?string $text,
    ): array {
        if ($column !== null) {
            if ($column < 1 || $line_start + $column - 1 > $line_end) {
                throw new ToolError('Line ' . $line . ' has ' . ($line_end - $line_start) . ' columns.');
            }

            $offset = $line_start + $column - 1;

            return [$offset, $offset + 1];
        }

        if ($text !== null && $text !== '') {
            $line_text = substr($this->codebase->getFileContents($file_path), $line_start, $line_end - $line_start);
            $position = strpos($line_text, $text);

            if ($position === false) {
                throw new ToolError('`' . $text . '` is not on line ' . $line . ', which reads: ' . trim($line_text));
            }

            return [$line_start + $position, $line_start + $position + strlen($text)];
        }

        return [$line_start, $line_end];
    }

    /**
     * @return array{int, int} the offsets of the start and the end of the line, without its line break
     */
    private function getLineBounds(string $file_path, int $line): array
    {
        $contents = $this->codebase->getFileContents($file_path);
        $line_count = substr_count($contents, "\n") + 1;

        if ($line < 1 || $line > $line_count) {
            throw new ToolError($this->config->shortenFileName($file_path) . ' has ' . $line_count . ' lines.');
        }

        $start = 0;
        for ($i = 1; $i < $line; $i++) {
            $start = (int) strpos($contents, "\n", $start) + 1;
        }

        $end = strpos($contents, "\n", $start);
        $end = $end === false ? strlen($contents) : $end;

        if ($end > $start && $contents[$end - 1] === "\r") {
            $end--;
        }

        return [$start, $end];
    }

    /**
     * @psalm-pure
     */
    private function formatPosition(string $contents, int $offset): string
    {
        $before = substr($contents, 0, $offset);
        $line_start = strrpos($before, "\n");

        return (substr_count($before, "\n") + 1) . ':' . ($offset - ($line_start === false ? -1 : $line_start));
    }

    /**
     * Analyses a file whose type and reference maps are older than the last change to the project
     */
    private function analyzeForQuery(string $file_path): void
    {
        if (($this->analyzed_in[$file_path] ?? -1) !== $this->generation) {
            $this->analyze([$file_path => $file_path]);
            IssueBuffer::clear();
        }
    }

    /**
     * Analyses every project file older than the last change, which reference lookups need
     */
    private function analyzeProject(): void
    {
        $stale = [];
        foreach ($this->file_states->getFiles() as $file_path) {
            if (($this->analyzed_in[$file_path] ?? -1) !== $this->generation) {
                $stale[$file_path] = $file_path;
            }
        }

        if ($stale !== []) {
            $this->analyze($stale);
            IssueBuffer::clear();
        }
    }

    /**
     * @param array<string, string> $files
     */
    private function analyze(array $files, bool $is_whole_project = false): void
    {
        $this->codebase->reloadFiles($this->project_analyzer, array_keys($files));
        $this->codebase->analyzer->addFilesToAnalyze($files);
        $this->codebase->analyzer->analyzeFiles($this->project_analyzer, $this->threads, false, $is_whole_project);

        foreach ($files as $file_path) {
            $this->analyzed_in[$file_path] = $this->generation;
        }
    }

    /**
     * Scans the project the first time, and later reloads the project files that changed on disk since. It lists the
     * whole project, so each tool call does it once, before anything else.
     */
    private function sync(): void
    {
        if (!$this->ready) {
            $this->start();
            return;
        }

        clearstatcache();

        $changed = [];
        $current = $this->getProjectFiles();

        foreach ($current as $file_path) {
            if ($this->file_states->record($file_path)) {
                $changed[] = $file_path;
            }
        }

        $deleted = [];
        foreach ($this->file_states->getFiles() as $file_path) {
            if (!isset($current[$file_path])) {
                $deleted[] = $file_path;
                $this->file_states->forget($file_path);
                unset($this->analyzed_in[$file_path]);
            }
        }

        if ($changed === [] && $deleted === []) {
            return;
        }

        $this->generation++;
        $this->last_project_runs = [];

        $file_provider = $this->codebase->file_provider;

        foreach ([...$changed, ...$deleted] as $file_path) {
            // the file provider keeps what it read, which is now out of date
            $file_provider->closeFile($file_path);
        }

        foreach ($deleted as $file_path) {
            $this->codebase->invalidateInformationForFile($file_path);
        }

        $this->reloadFiles($changed);
    }

    /**
     * Scans files again, with those whose scan found issues before, and keeps what the scan finds now in place of
     * what it found before
     *
     * @param list<string> $file_paths
     */
    private function reloadFiles(array $file_paths): void
    {
        // the files whose scan found issues are scanned again as if they had changed
        $rescanned = [];
        foreach ($this->setup_issue_files as $file_path => $_) {
            if (!in_array($file_path, $file_paths, true) && $this->file_states->has($file_path)) {
                $this->codebase->invalidateInformationForFile($file_path);
                unset($this->analyzed_in[$file_path]);
                $rescanned[] = $file_path;
            }
        }

        // what the buffer still has belongs to no answer
        IssueBuffer::clear();
        $this->config->clearIssueHandlerSuppressions();
        IssueBuffer::recordAcceptedIssueFiles();

        $this->codebase->reloadFiles($this->project_analyzer, [...$file_paths, ...$rescanned]);
        $this->config->reportUserStubDocblockIssues($this->codebase);
        $this->config->eventDispatcher->dispatchAfterCodebasePopulated(
            new AfterCodebasePopulatedEvent($this->codebase),
        );

        $this->setup_issue_files = IssueBuffer::stopRecordingAcceptedIssueFiles();
        $this->setup_issues = IssueBuffer::clear();
        $this->setup_suppressions = $this->config->getIssueHandlerSuppressions();
    }

    private function start(): void
    {
        // before the scan reads them, so that a file changed during the scan is seen as changed
        foreach ($this->getProjectFiles() as $file_path) {
            $this->file_states->record($file_path);
        }

        $this->project_analyzer->serverMode();

        IssueBuffer::recordAcceptedIssueFiles();
        $this->codebase->scanFilesWithoutPopulating($this->project_analyzer->scanThreads);
        $this->config->visitStubFiles(
            $this->codebase,
            $this->project_analyzer->progress,
            $this->project_analyzer->scanThreads,
        );
        $this->config->eventDispatcher->dispatchAfterCodebasePopulated(
            new AfterCodebasePopulatedEvent($this->codebase),
        );

        $this->setup_issue_files = IssueBuffer::stopRecordingAcceptedIssueFiles();
        $this->setup_issues = IssueBuffer::clear();
        $this->setup_suppressions = $this->config->getIssueHandlerSuppressions();
        $this->ready = true;
    }

    /**
     * Lists the project files on disk, and indexes them under their path keys
     *
     * @return array<string, string>
     */
    private function getProjectFiles(): array
    {
        $project_files = [];
        $this->file_keys = [];
        $file_extensions = $this->config->getFileExtensions();

        foreach ($this->config->getProjectDirectories() as $dir_name) {
            if (!is_dir($dir_name)) {
                continue;
            }

            foreach ($this->codebase->file_provider->getFilesInDir(
                $dir_name,
                $file_extensions,
                $this->config->isInProjectDirs(...),
            ) as $file_path) {
                // a real path already
                $project_files[$file_path] = $file_path;
                $this->file_keys[self::getPathKey($file_path)] = $file_path;
            }
        }

        foreach ($this->config->getProjectFiles() as $file_path) {
            if (is_file($file_path)) {
                $project_files[$file_path] = $file_path;
                $real_path = realpath($file_path);
                $this->file_keys[self::getPathKey($real_path === false ? $file_path : $real_path)] = $file_path;
            }
        }

        ksort($project_files);

        return $project_files;
    }

    private function resolveFile(string $path): string
    {
        if (is_dir($this->resolvePath($path))) {
            throw new ToolError('`' . $path . '` is a directory, give a file.');
        }

        return $this->resolveProjectFiles($path)[0];
    }

    /**
     * @return non-empty-list<string>
     */
    private function resolveProjectFiles(string $path): array
    {
        $real_path = $this->resolvePath($path);
        $key = self::getPathKey($real_path);

        if (is_dir($real_path)) {
            $prefix = rtrim($key, '/') . '/';
            $files = [];

            foreach ($this->file_keys as $file_key => $file_path) {
                if (str_starts_with($file_key, $prefix)) {
                    $files[] = $file_path;
                }
            }

            if ($files === []) {
                throw new ToolError('`' . $path . '` has no files that psalm.xml includes in <projectFiles>.');
            }

            return $files;
        }

        if (!isset($this->file_keys[$key])) {
            throw new ToolError('`' . $path . '` is not one of the files that psalm.xml includes in <projectFiles>,'
                . ' so Psalm doesn\'t analyse it.');
        }

        return [$this->file_keys[$key]];
    }

    private function resolvePath(string $path): string
    {
        $candidate = str_starts_with($path, DIRECTORY_SEPARATOR) || (strlen($path) > 1 && $path[1] === ':')
            ? $path
            : $this->base_dir . DIRECTORY_SEPARATOR . $path;

        $real_path = realpath($candidate);

        if ($real_path === false) {
            throw new ToolError('`' . $path . '` does not exist (paths are relative to ' . $this->base_dir . ').');
        }

        return $real_path;
    }

    /**
     * The real path with forward slashes, and on Windows in lowercase, so that the paths an agent gives match the
     * project files whatever their separators, case and symlinks
     *
     * @psalm-pure
     */
    private static function getPathKey(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }

    /**
     * Whether a reference map symbol stands for an assigned value, not for a declared symbol
     *
     * @psalm-pure
     */
    private static function isExpressionSymbol(string $symbol): bool
    {
        return $symbol !== '' && $symbol[0] >= '0' && $symbol[0] <= '9';
    }

    /** @psalm-pure */
    private static function countFiles(int $count): string
    {
        return $count . ' file' . ($count === 1 ? '' : 's');
    }

    /** @psalm-pure */
    private static function shorten(string $code): string
    {
        $code = (string) preg_replace('/\s+/', ' ', $code);

        return strlen($code) > 120 ? substr($code, 0, 117) . '...' : $code;
    }

    /** @psalm-pure */
    private static function indent(string $text, int $spaces): string
    {
        $indent = str_repeat(' ', $spaces);

        return $indent . implode("\n" . $indent, explode("\n", $text));
    }
}
