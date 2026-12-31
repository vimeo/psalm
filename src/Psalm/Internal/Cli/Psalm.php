<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use Composer\Autoload\ClassLoader;
use Fidry\CpuCoreCounter\CpuCoreCounter;
use Psalm\Config;
use Psalm\Config\CiCreator;
use Psalm\Config\Creator;
use Psalm\ErrorBaseline;
use Psalm\Exception\ConfigCreationException;
use Psalm\Exception\ConfigException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\BaselineMatcher;
use Psalm\Internal\CacheMode;
use Psalm\Internal\CliUtils;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\ReferenceMapGenerator;
use Psalm\Internal\Deadline;
use Psalm\Internal\ErrorHandler;
use Psalm\Internal\Fork\ThreadCount;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Init\NewConfig;
use Psalm\Internal\Mcp\ProcessGroup;
use Psalm\Internal\Perf;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\Stubs\Generator\StubsGenerator;
use Psalm\Internal\Testing\TestRun;
use Psalm\Internal\TypeReport\TypeReport;
use Psalm\Internal\VersionUtils;
use Psalm\IssueBuffer;
use Psalm\Progress\DebugProgress;
use Psalm\Progress\DefaultProgress;
use Psalm\Progress\LongProgress;
use Psalm\Progress\Progress;
use Psalm\Progress\VoidProgress;
use Psalm\Report;
use Psalm\Report\ReportOptions;
use ReflectionClass;
use RuntimeException;
use SimpleXMLElement;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Throwable;
use UnexpectedValueException;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_search;
use function array_slice;
use function array_sum;
use function array_values;
use function basename;
use function chdir;
use function count;
use function defined;
use function dirname;
use function extension_loaded;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function fwrite;
use function gc_collect_cycles;
use function gc_disable;
use function getcwd;
use function getenv;
use function implode;
use function in_array;
use function ini_get;
use function is_array;
use function is_dir;
use function is_string;
use function is_writable;
use function json_encode;
use function microtime;
use function mkdir;
use function number_format;
use function opcache_get_status;
use function parse_url;
use function preg_match;
use function preg_replace;
use function realpath;
use function setlocale;
use function sort;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strval;
use function trim;
use function wordwrap;

use const DIRECTORY_SEPARATOR;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const LC_CTYPE;
use const PHP_EOL;
use const PHP_URL_SCHEME;
use const PHP_VERSION;
use const STDERR;
use const STDOUT;

// phpcs:disable PSR1.Files.SideEffects

require_once __DIR__ . '/../ErrorHandler.php';
require_once __DIR__ . '/../CliUtils.php';
require_once __DIR__ . '/../Composer.php';
require_once __DIR__ . '/../Deadline.php';
require_once __DIR__ . '/../IncludeCollector.php';
require_once __DIR__ . '/../../IssueBuffer.php';
require_once __DIR__ . '/../../Report.php';
require_once __DIR__ . '/IdeDetector.php';
require_once __DIR__ . '/OverlayExitGuard.php';
require_once __DIR__ . '/TestExitGuard.php';
require_once __DIR__ . '/../Perf/Collector.php';
require_once __DIR__ . '/../Mcp/ProcessGroup.php';

/**
 * @internal
 */
final class Psalm
{
    private const SHORT_OPTIONS = [
        'f:',
        'm',
        'h',
        'v',
        'c:',
        'i',
        'r:',
    ];

    public const LONG_OPTIONS = [
        'clear-cache',
        'consolidate-cache',
        'clear-global-cache',
        'config:',
        'debug',
        'debug-by-line',
        'debug-performance::',
        'profile::',
        'debug-emitted-issues',
        'diff',
        'disable-extension:',
        'explain:',
        'find-dead-code::',
        'find-unused-code::',
        'find-unused-variables',
        'find-references-to:',
        'help',
        'ignore-baseline',
        // --init and --force take no value: they are declared with one to reject it instead of ignoring it
        'init::',
        'init-ci',
        'force::',
        'memory-limit:',
        'min-type-coverage:',
        'monochrome',
        'no-diff',
        'force-jit',
        'no-cache',
        'no-reflection-cache',
        'no-file-cache',
        'no-reference-cache',
        'read-only-cache',
        'output-format:',
        'plugin:',
        'report:',
        'report-show-info::',
        'type-report:',
        'root:',
        'set-baseline::',
        'show-info::',
        'show-snippet::',
        'stats',
        'threads:',
        'scan-threads:',
        'timeout:',
        'update-baseline',
        'use-baseline:',
        'use-ini-defaults',
        'test::',
        'test-receipt:',
        'version',
        'php-version:',
        'generate-json-map:',
        'generate-stubs:',
        'alter',
        'review',
        'language-server',
        'mcp',
        'refactor',
        'shepherd::',
        'no-progress',
        'long-progress',
        'no-suggestions',
        'include-php-versions', // used for baseline
        'pretty-print', // used for JSON reports
        'track-tainted-input',
        'taint-analysis',
        'no-taint-analysis',
        'security-analysis',
        'dump-taint-graph:',
        'find-unused-psalm-suppress',
        'error-level:',
        'record-references',
        'overlay:',
        'overlays-from:',
        'overlay-timeout:',
    ];

    /**
     * @param array<int,string> $argv
     */
    public static function run(array $argv): void
    {
        ProcessGroup::enter();
        CliUtils::checkRuntimeRequirements();
        $argv = CliUtils::chosenByOperator($argv);
        gc_collect_cycles();
        gc_disable();

        ErrorHandler::install($argv);

        $overlay_mode = OverlayExitGuard::installIfRequested($argv);
        // where psalm was started, before it changes to the project root: overlay paths are relative to it
        $overlay_cwd = (string) getcwd();

        $args = array_slice($argv, 1);

        // get options from command line
        $options = CliUtils::getOptions($args, self::SHORT_OPTIONS, self::LONG_OPTIONS);
        $given_option_names = array_map(strval(...), array_keys($options));

        // debug CI environment
        if (!array_key_exists('debug', $options)
            && 'true' === getenv('GITHUB_ACTIONS')
            && '1' === getenv('RUNNER_DEBUG')
        ) {
            $options['debug'] = false;
        }

        if ($overlay_mode) {
            OverlayExitGuard::rejectOptions($options);
        }

        self::forwardCliCall($options, $argv);

        CliUtils::rejectUnrecognisedOptions($args, self::SHORT_OPTIONS, self::LONG_OPTIONS);

        self::startPerformanceCollector($options, $given_option_names);

        $min_type_coverage = self::parseMinTypeCoverageOption($options);

        // before the autoloaders of the project, which may block too
        self::startDeadline($options);

        CliUtils::setMemoryLimit($options);

        CliUtils::syncShortOptions($options, [
            'help' => 'h',
            'version' => 'v',
            'init' => 'i',
            'monochrome' => 'm',
            'config' => 'c',
            'root' => 'r',
        ]);

        CliUtils::rejectSeveralConfigs($options);

        if (self::hasValue($options['i'] ?? null)) {
            fwrite(
                STDERR,
                '--init takes no value: use psalm --init [source_dir] [--error-level=LEVEL]' . PHP_EOL,
            );
            exit(1);
        }

        if (self::hasValue($options['force'] ?? null)) {
            fwrite(STDERR, '--force takes no value' . PHP_EOL);
            exit(1);
        }

        if (isset($options['force']) && !isset($options['i'])) {
            fwrite(STDERR, '--force needs --init' . PHP_EOL);
            exit(1);
        }

        if (isset($options['f'], $options['i'])) {
            fwrite(STDERR, '-f cannot be combined with --init, which analyzes the whole project' . PHP_EOL);
            exit(1);
        }

        if (array_key_exists('h', $options)) {
            echo self::getHelpText();
            exit;
        }

        if (array_key_exists('explain', $options)) {
            // the docs belong to Psalm, so only its own autoloader: not the composer.json or vendor/ of the cwd
            CliUtils::requireAutoloaders(dirname(__DIR__, 4), false, 'vendor', false);
            self::explainIssue($options['explain']);
        }

        self::rejectTestOptions($options, $args);

        $current_dir = CliUtils::getCurrentDir($options);

        if (array_key_exists('init-ci', $options)) {
            self::generateCiConfig($current_dir);
            exit;
        }

        $path_to_config = CliUtils::getPathToConfig($options);

        $vendor_dir = CliUtils::getVendorDir($current_dir);

        self::armTestExitGuard($options);

        // capture environment before registering autoloader (it may destroy it)
        IssueBuffer::captureServer($_SERVER);

        $include_collector = new IncludeCollector();
        $autoloaders = CliUtils::loadAutoloaders(
            $include_collector,
            $current_dir,
            isset($options['r']),
            $vendor_dir,
            !array_key_exists('v', $options),
        );

        $run_taint_analysis = ProjectBootstrap::shouldRunTaintAnalysis($options);

        if (array_key_exists('v', $options)) {
            echo 'Psalm ' . PSALM_VERSION . PHP_EOL;
            exit;
        }

        $output_format = self::initOutputFormat($options);

        Perf\Collector::step('config');

        [$config, $new_config] = self::initConfig(
            $current_dir,
            $args,
            $vendor_dir,
            $autoloaders,
            $path_to_config,
            $output_format,
            $run_taint_analysis,
            $options,
        );

        if (isset($options['no-cache'])) {
            $config->cache_directory = null;
        }

        $config->read_only_cache = isset($options['read-only-cache']);

        $config->min_type_coverage = $min_type_coverage ?? $config->min_type_coverage;

        $config->setIncludeCollector($include_collector);

        $in_ci = CliUtils::runningInCI();

        $threads = self::getThreads($options, $config, false);
        $scanThreads = self::getThreads($options, $config, true);

        $progress = self::initProgress($options, $config, $in_ci);

        $force_jit = $config->force_jit || isset($options['force-jit']);
        Perf\Collector::step('restart.check');
        self::restart($options, $force_jit, $threads, $scanThreads, $progress, $config);

        // after the restart: the process that restarts would print them too
        foreach ($config->config_warnings as $warning) {
            $progress->warning($warning);
        }

        if (isset($options['debug-emitted-issues'])) {
            $config->debug_emitted_issues = true;
        }

        setlocale(LC_CTYPE, 'C');

        if (isset($options['set-baseline'])) {
            if (is_array($options['set-baseline'])) {
                CliUtils::rejectUsage('Only one baseline file can be created at a time');
            }

            if (!$config->allow_add_baseline_entries) {
                CliUtils::rejectUsage(
                    'Cannot create the baseline: the config sets allowAddBaselineEntries="false". Fix the issues'
                        . ' instead; --update-baseline removes the fixed ones from the baseline',
                );
            }
        }

        // creating or updating the baseline is maintenance, so it doesn't check the type coverage
        if (isset($options['set-baseline']) || isset($options['update-baseline'])) {
            if ($min_type_coverage !== null) {
                CliUtils::rejectUsage('Cannot check the minimum type coverage when creating or updating the baseline');
            }

            $config->min_type_coverage = null;
        }

        // the arguments of --init are its source directory and level: checking them as paths would skip the checks
        // that need the whole project, and `.` would analyze vendor/
        $paths_to_check = isset($options['i'])
            ? null
            : CliUtils::getPathsToCheck($options['f'] ?? null, !$overlay_mode);

        if ($overlay_mode && $paths_to_check !== null) {
            OverlayExitGuard::fail(
                'invalid_request',
                'Paths cannot be given with overlays: the overlays name the files',
            );
        }

        $receipt_path = self::initTest($options, $overlay_cwd);

        if ($paths_to_check !== null && isset($options['min-type-coverage'])) {
            CliUtils::rejectUsage('Cannot check the minimum type coverage when checking specific files');
        }

        if ($config->resolve_from_config_file) {
            $current_dir = $config->base_dir;
            chdir($current_dir);
        }

        /** @var list<string> $plugins List of paths to plugin files */
        $plugins = [];

        if (isset($options['plugin'])) {
            $plugins_from_options = $options['plugin'];

            if (is_array($plugins_from_options)) {
                $plugins = $plugins_from_options;
            } elseif (is_string($plugins_from_options)) {
                $plugins = [$plugins_from_options];
            }
        }

        $show_info = self::initShowInfo($options);

        $is_diff = false; // self::initIsDiff($options);

        $find_references_to = isset($options['find-references-to']) && is_string($options['find-references-to'])
            ? $options['find-references-to']
            : null;

        self::configureShepherd($config, $options);

        if (isset($options['clear-cache'])) {
            self::clearCache($config);
        }

        // before the caches, which are keyed on the plugins
        /** @var string $plugin_path */
        foreach ($plugins as $plugin_path) {
            $config->addPluginPath($plugin_path);
        }

        if (isset($options['consolidate-cache'])) {
            self::consolidateCache($options, $config, $current_dir);
        }

        if (isset($options['clear-global-cache'])) {
            self::clearGlobalCache($config);
        }

        if ($overlay_mode) {
            try {
                $issue_baseline = ProjectBootstrap::readBaseline($options, $config);
            } catch (ProjectBootstrapException $exception) {
                OverlayExitGuard::fail('config', $exception->getMessage());
            }
        } else {
            $issue_baseline = isset($options['i']) ? [] : self::readBaseline($options, $config, $paths_to_check);
        }

        Perf\Collector::step('providers');
        $providers = ProjectBootstrap::initProviders(
            $options,
            $config,
            $current_dir,
            $overlay_mode || $config->read_only_cache ? CacheMode::ReadOnly : CacheMode::Persistent,
        );

        if (isset($options['record-references'])
            && ($paths_to_check !== null || !$providers->file_reference_provider->cache?->writesToDisk())
        ) {
            CliUtils::rejectUsage(
                '--record-references needs a full run that writes the cache: no paths, no --init, no --no-cache or'
                    . ' --no-reference-cache, no noCache="true" in the config',
            );
        }

        if ($config->read_only_cache && $providers->file_storage_provider->cache?->isCold() === true) {
            fwrite(STDERR, '--read-only-cache found no cache for this run: Psalm scans every file' . PHP_EOL);
        }

        $stdout_report_options = self::initStdoutReportOptions($options, $show_info, $output_format, $in_ci);

        /** @var list<string>|string $report_file_paths type guaranteed by argument to getopt() */
        $report_file_paths = $options['report'] ?? [];
        if (is_string($report_file_paths)) {
            $report_file_paths = [$report_file_paths];
        }

        try {
            $file_report_options = ProjectAnalyzer::getFileReportOptions(
                $report_file_paths,
                isset($options['report-show-info'])
                    ? $options['report-show-info'] !== 'false' && $options['report-show-info'] !== '0'
                    : true,
            );
        } catch (UnexpectedValueException $e) {
            fwrite(
                STDERR,
                $e->getMessage() . '. Available extensions: ' . implode(', ', array_keys(Report::getMapping()))
                    . PHP_EOL,
            );
            exit(1);
        }

        $config->type_report_path = self::getTypeReportPath($options, $report_file_paths);

        $project_analyzer = ProjectBootstrap::createProjectAnalyzer(
            $options,
            $config,
            $providers,
            $stdout_report_options,
            $file_report_options,
            $threads,
            $scanThreads,
            $progress,
            $find_references_to,
            $run_taint_analysis,
        );

        $project_analyzer->record_references = isset($options['record-references']);

        $files_to_test = null;

        if (isset($options['test'])) {
            $test_run = new TestRun($project_analyzer->getCodebase(), $receipt_path, $paths_to_check);
            $files_to_test = $test_run->selectFiles($project_analyzer->initProjectFiles());
            $project_analyzer->test_run = $test_run;
        }

        $start_time = microtime(true);

        if ($overlay_mode) {
            $rebootstrap = static function () use (
                $path_to_config,
                $current_dir,
                $output_format,
                $autoloaders,
                $run_taint_analysis,
                $options,
                $include_collector,
                $stdout_report_options,
                $file_report_options,
                $threads,
                $scanThreads,
                $progress,
                $plugins,
            ): ProjectAnalyzer {
                $config = ProjectBootstrap::loadConfig(
                    $path_to_config,
                    $current_dir,
                    $output_format,
                    $autoloaders,
                    $run_taint_analysis,
                    $options,
                );
                $config->setIncludeCollector($include_collector);

                // before the caches, which are keyed on the plugins
                /** @var string $plugin_path */
                foreach ($plugins as $plugin_path) {
                    $config->addPluginPath($plugin_path);
                }

                return ProjectBootstrap::createProjectAnalyzer(
                    $options,
                    $config,
                    ProjectBootstrap::initProviders($options, $config, $current_dir, CacheMode::ReadOnly),
                    $stdout_report_options,
                    $file_report_options,
                    $threads,
                    $scanThreads,
                    $progress,
                    null,
                    $run_taint_analysis,
                );
            };

            InternalCallMapHandler::getCallMap();

            OverlayCommand::run(
                $options,
                $argv,
                $overlay_cwd,
                $project_analyzer,
                $rebootstrap,
                $include_collector,
                $issue_baseline,
            );
        }

        if ($config->run_taint_analysis || $run_taint_analysis) {
            $is_diff = false;
        }

        $taint_flow_graph = $project_analyzer->getCodebase()->taint_flow_graph;
        if ($taint_flow_graph !== null && isset($options['dump-taint-graph'])) {
            $taint_flow_graph->keep_edges = true;
        }

        // Prime cache
        InternalCallMapHandler::getCallMap();

        if (isset($options['i'])) {
            ErrorHandler::setNoteOfUnfinishedRun(
                'No config was written: the analysis that picks the errorLevel did not finish.' . PHP_EOL
                    . 'To write one without analyzing the project, run: '
                    . CliUtils::getCommand($argv[0] ?? '', $overlay_cwd)
                    . self::getInitArgumentsWithLevel($options, $new_config['source_dir'] ?? null),
            );
        }

        if ($paths_to_check === null || $files_to_test !== null) {
            $project_analyzer->check($current_dir, $is_diff, $files_to_test);
        } else {
            $project_analyzer->checkPaths($paths_to_check);
        }

        ErrorHandler::setNoteOfUnfinishedRun(null);

        Perf\Collector::stage('post');

        if ($find_references_to) {
            $project_analyzer->findReferencesTo($find_references_to);
        }

        self::storeFlowGraph($options, $project_analyzer);

        if (isset($options['generate-json-map']) && is_string($options['generate-json-map'])) {
            self::storeTypeMap($providers, $config, $options['generate-json-map']);
        }

        if (isset($options['generate-stubs']) && is_string($options['generate-stubs'])) {
            self::generateStubs($options['generate-stubs'], $providers, $project_analyzer);
        }

        Perf\Collector::stage('report');
        Perf\Collector::step('baseline');

        if (!isset($options['i'])) {
            IssueBuffer::finish(
                $project_analyzer,
                !$paths_to_check,
                $start_time,
                isset($options['stats']),
                self::getBaseline(
                    $options,
                    $config,
                    $current_dir,
                    $path_to_config,
                    $paths_to_check,
                    $issue_baseline,
                ),
            );
        } elseif ($new_config !== null) {
            self::autoGenerateConfig(
                $project_analyzer,
                $current_dir,
                $new_config,
                $options,
                CliUtils::getCommand($argv[0] ?? '', $overlay_cwd),
            );
        }
    }

    /**
     * @param list<string> $given_option_names
     */
    private static function startPerformanceCollector(array $options, array $given_option_names): void
    {
        if (isset($options['debug-performance'])) {
            if (isset($options['profile'])) {
                fwrite(STDERR, 'Only one of --debug-performance and --profile can be given' . PHP_EOL);
                exit(1);
            }

            $name = 'debug-performance';
            /** @var list<string>|string|false $path type guaranteed by argument to getopt() */
            $path = $options['debug-performance'];
        } elseif (isset($options['profile'])) {
            $name = 'profile';
            /** @var list<string>|string|false $path type guaranteed by argument to getopt() */
            $path = $options['profile'];
        } else {
            return;
        }

        if (is_array($path)) {
            fwrite(STDERR, 'Only one --' . $name . ' path can be given' . PHP_EOL);
            exit(1);
        }

        if ($path === '') {
            fwrite(STDERR, '--' . $name . '= needs a path: use --' . $name . '=PATH or no value' . PHP_EOL);
            exit(1);
        }

        Perf\Collector::start(is_string($path) ? $path : null, $given_option_names);
    }

    /** @return int<1, max> */
    public static function getThreads(
        array $options,
        Config $config,
        bool $for_scan,
        ?CpuCoreCounter $counter = null,
    ): int {
        // validated before the platform checks, so that a wrong value is an error everywhere
        $scan_threads = self::parseThreadsOption($options, 'scan-threads');
        $analysis_threads = self::parseThreadsOption($options, 'threads');

        $requested = $for_scan ? ($scan_threads ?? $analysis_threads) : $analysis_threads;

        if ($requested === null || $requested === 'auto') {
            // the default
            $requested = isset($options['debug']) ? 1 : ($for_scan
                ? $config->scan_threads ?? $config->relative_scan_threads
                : $config->threads ?? $config->relative_threads) ?? 'auto';
        }

        if (defined('PHP_WINDOWS_VERSION_MAJOR')
            || !extension_loaded('pcntl')
            || !extension_loaded('posix')
            || !function_exists('pcntl_fork')
        ) {
            // the worker pool forks its workers and kills them with posix_kill(); no support desired for Windows
            if ($requested !== 'auto' && $requested !== 1) {
                self::addThreadsNotice($config, 'Using 1 thread: forking isn\'t available');
            }

            return 1;
        }

        $notices = [];
        $threads = ThreadCount::resolve($requested, $notices, $counter);

        foreach ($notices as $notice) {
            self::addThreadsNotice($config, $notice);
        }

        return $threads;
    }

    private static function addThreadsNotice(Config $config, string $notice): void
    {
        if (!in_array($notice, $config->config_warnings, true)) {
            $config->config_warnings[] = $notice;
        }
    }

    /**
     * @return int<1, max>|non-empty-string|null the number, or `auto`, `-N` or `N%`; null if the option isn't given
     */
    private static function parseThreadsOption(array $options, string $name): int|string|null
    {
        if (!isset($options[$name])) {
            return null;
        }

        $threads = is_string($options[$name]) ? ThreadCount::parse($options[$name]) : null;

        if ($threads === null) {
            CliUtils::rejectUsage(
                '--' . $name . ' must be ' . ThreadCount::VALUES . ', got '
                    . (is_string($options[$name]) ? '"' . $options[$name] . '"' : 'several values'),
            );
        }

        return $threads;
    }

    /**
     * @return float|null null if the option isn't given
     */
    private static function parseMinTypeCoverageOption(array $options): ?float
    {
        if (!isset($options['min-type-coverage'])) {
            return null;
        }

        if (is_array($options['min-type-coverage'])) {
            fwrite(STDERR, 'Only one --min-type-coverage can be given' . PHP_EOL);
            exit(1);
        }

        // the coverage is reported with two decimals; the same pattern as for minTypeCoverage in config.xsd
        if (is_string($options['min-type-coverage'])
            && preg_match('/^([0-9]{1,2}(\.[0-9]{1,2})?|100(\.0{1,2})?)\z/', $options['min-type-coverage'])
        ) {
            return (float) $options['min-type-coverage'];
        }

        fwrite(STDERR, '--min-type-coverage expects a percentage from 0 to 100 with at most two decimals' . PHP_EOL);
        exit(1);
    }

    private static function startDeadline(array $options): void
    {
        if (!isset($options['timeout'])) {
            return;
        }

        if (!is_string($options['timeout']) || !preg_match('/^[1-9][0-9]{0,8}\z/', $options['timeout'])) {
            fwrite(STDERR, '--timeout expects a number of seconds, once' . PHP_EOL);
            exit(1);
        }

        // these read or write what a stopped run leaves incomplete (the short options aren't synced yet)
        $complete_run_options = [
            'init',
            'i',
            'set-baseline',
            'update-baseline',
            'find-references-to',
            'generate-stubs',
            'generate-json-map',
            'type-report',
            'dump-taint-graph',
            'test',
        ];

        foreach ($complete_run_options as $name) {
            if (isset($options[$name])) {
                fwrite(STDERR, '--timeout cannot be used with ' . ($name === 'i' ? '-' : '--') . $name . PHP_EOL);
                exit(1);
            }
        }

        Deadline::start((int) $options['timeout']);
    }

    /**
     * What initTest() would refuse too late: --init-ci and --init write their files before
     *
     * @param list<string> $args
     */
    private static function rejectTestOptions(array $options, array $args): void
    {
        $is_empty = in_array(
            '--test',
            CliUtils::getDroppedOptions($args, self::SHORT_OPTIONS, self::LONG_OPTIONS),
            true,
        );

        // --version comes before all but --init-ci
        if ((!$is_empty && !isset($options['test'])) || (isset($options['v']) && !isset($options['init-ci']))) {
            return;
        }

        if ($is_empty || self::hasValue($options['test'] ?? null)) {
            CliUtils::rejectUsage('--test takes no value');
        }

        if (isset($options['i']) || isset($options['init-ci'])) {
            CliUtils::rejectUsage('--test cannot be combined with --init or --init-ci');
        }
    }

    private static function armTestExitGuard(array $options): void
    {
        if (isset($options['test']) && !isset($options['v'])) {
            TestExitGuard::arm();
        }
    }

    /**
     * @param array<string, false|list<false|string>|string> $options
     * @param-out array<string, false|list<false|string>|string> $options
     * @return ?string the absolute path of the receipt that `--test-receipt=PATH` asks for
     */
    private static function initTest(array &$options, string $cwd): ?string
    {
        $test = $options['test'] ?? null;
        $receipt = $options['test-receipt'] ?? null;

        if ($test === null && $receipt === null) {
            return null;
        }

        $path = is_string($receipt) ? Path::makeAbsolute($receipt, $cwd) : null;
        $error = match (true) {
            $test === null => '--test-receipt needs --test',
            $path === null && $receipt !== null => '--test-receipt takes one path',
            $path !== null && file_exists($path) => $path . ' already exists',
            isset($options['set-baseline']) || isset($options['update-baseline'])
                || isset($options['clear-cache']) || isset($options['clear-global-cache'])
                || isset($options['consolidate-cache'])
                => '--test cannot be combined with --set-baseline, --update-baseline, --clear-cache,'
                    . ' --clear-global-cache or --consolidate-cache',
            // -f would replace the others
            isset($options['f']) && CliUtils::getPathsToCheck(null, false) !== null
                => '--test takes its paths with -f or as arguments, not both',
            default => null,
        };

        if ($error !== null) {
            CliUtils::rejectUsage($error);
        }

        // the baseline hides errors, and a server must not reuse the issues of this run, which hold its witnesses
        $options['ignore-baseline'] = false;
        $options['no-reference-cache'] = false;

        return $path;
    }

    /**
     * @psalm-capabilities read-globals|write-globals|io
     */
    private static function initOutputFormat(array $options): string
    {
        if (!isset($options['output-format']) || !is_string($options['output-format'])) {
            return self::findDefaultOutputFormat();
        }

        $output_formats = self::getOutputFormats();

        if (!in_array($options['output-format'], $output_formats, true)) {
            CliUtils::rejectUsage(
                'Unknown --output-format ' . $options['output-format'] . '. Available formats: '
                    . implode(', ', $output_formats),
            );
        }

        return $options['output-format'];
    }

    /**
     * @return list<string>
     * @psalm-pure
     */
    private static function getOutputFormats(): array
    {
        $formats = [];
        /** @var string $value */
        foreach ((new ReflectionClass(Report::class))->getConstants() as $constant => $value) {
            if (str_starts_with($constant, 'TYPE_')) {
                $formats[] = $value;
            }
        }
        sort($formats);

        return $formats;
    }

    /**
     * The absolute path of the directory that keeps Psalm's compiled code, inside the cache directory
     */
    public static function getFileCacheDirectory(Config $config): ?string
    {
        // only a mode that writes to the cache creates it
        $mode = OverlayExitGuard::isInstalled() ? CacheMode::ReadOnly : CacheMode::Persistent;

        try {
            $cache_directory = $mode->getDirectory($config);
        } catch (RuntimeException) {
            return null;
        }

        if ($cache_directory === null) {
            return null;
        }

        // getCacheDirectory() creates a relative directory from the base directory
        $cache_directory = realpath(
            $config->resolve_from_config_file
                ? Path::makeAbsolute($cache_directory, $config->base_dir)
                : $cache_directory,
        );

        return $cache_directory === false ? null : $cache_directory . DIRECTORY_SEPARATOR . 'opcache';
    }

    /**
     * @return Report::TYPE_*
     * @psalm-capabilities read-globals|io
     */
    public static function findDefaultOutputFormat(): string
    {
        // An AI agent beats the PhpStorm and GitHub Actions guesses: those are guesses about the terminal,
        // the agent is the one reading the output.
        if (CliUtils::runningUnderAiAgent()) {
            return Report::TYPE_COMPACT;
        }

        if (IdeDetector::detect() === IdeDetector::IDE_PHPSTORM) {
            return Report::TYPE_PHP_STORM;
        }

        if ('true' === getenv('GITHUB_ACTIONS')) {
            return Report::TYPE_GITHUB_ACTIONS;
        }

        return Report::TYPE_CONSOLE;
    }

    /**
     * @psalm-pure
     */
    private static function initShowInfo(array $options): bool
    {
        // a valueless `--show-info` is `--show-info=true`
        return isset($options['show-info'])
            && in_array($options['show-info'], [false, 'true', '1'], true);
    }

    /*private static function initIsDiff(array $options): bool
    {
        return !isset($options['no-diff'])
            && !isset($options['set-baseline'])
            && !isset($options['update-baseline']);
    }*/

    /**
     * Whether an option that takes no value was given one, once or among others
     *
     * @psalm-pure
     */
    private static function hasValue(mixed $option): bool
    {
        // no array_any(): this runs before the autoloader, which loads its polyfill
        return is_string($option) || (is_array($option) && array_filter($option, is_string(...)) !== []);
    }

    /**
     * Writes psalm.xml when the level is given. Otherwise returns the contents with level 1, as the level comes from
     * the issues that Psalm finds with them, and what to tell the user about the plugins.
     *
     * @param list<string> $operands the source directory and the level, both optional
     * @param list<ClassLoader> $autoloaders
     * @return array{contents: string, report: string, source_dir: ?string}
     */
    private static function generateConfig(
        string $current_dir,
        array $operands,
        string $vendor_dir,
        array $autoloaders,
        array $options,
    ): array {
        $force = isset($options['force']);
        self::getConfigToReplace($current_dir, $force);

        if (count($operands) > 2) {
            fwrite(STDERR, 'Too many arguments provided for psalm --init' . PHP_EOL);
            exit(1);
        }

        $init_source_dir = $operands[0] ?? null;

        if (isset($operands[1], $options['error-level'])) {
            fwrite(STDERR, 'Give the level of --init once: as its second argument or with --error-level' . PHP_EOL);
            exit(1);
        }

        $level = $operands[1] ?? $options['error-level'] ?? null;

        if ($level !== null && (!is_string($level) || !preg_match('/^[1-8]\z/', $level))) {
            fwrite(
                STDERR,
                (isset($operands[1]) ? 'Config strictness must be a number between 1 and 8 inclusive'
                    : '--error-level expects a number from 1 to 8') . PHP_EOL,
            );
            exit(1);
        }

        $init_level = $level === null ? null : (int) $level;

        try {
            [$contents, $report] = NewConfig::create(
                $current_dir,
                $init_source_dir === '' ? null : $init_source_dir,
                $init_level,
                $vendor_dir,
                $autoloaders,
            );
        } catch (ConfigCreationException $e) {
            fwrite(STDERR, $e->getMessage() . PHP_EOL);
            exit(1);
        }

        if ($init_level !== null) {
            $config_name = self::writeConfig($current_dir, $contents, $force);

            fwrite(STDOUT, 'Created ' . $config_name . ' with errorLevel ' . $init_level
                . ' (1 is the strictest, 8 the most lenient)' . PHP_EOL
                . self::getInitLevelNote($init_level) . $report . 'Run Psalm again to analyze the project' . PHP_EOL);
            exit(0);
        }

        return ['contents' => $contents, 'report' => $report, 'source_dir' => $init_source_dir];
    }

    /**
     * The config of the directory itself, not one of its parents. Exits if there is one and $force is false.
     */
    private static function getConfigToReplace(string $current_dir, bool $force): ?string
    {
        $path = Config::locateConfigFile($current_dir);

        if ($path === null || dirname($path) !== realpath($current_dir)) {
            return null;
        }

        if (!$force) {
            fwrite(
                STDERR,
                basename($path) . ' already exists in the current directory: add --force to replace it' . PHP_EOL,
            );
            exit(1);
        }

        return $path;
    }

    /**
     * @return string the name of the file: that of the config it replaces, or else psalm.xml
     */
    private static function writeConfig(string $current_dir, string $contents, bool $force): string
    {
        // looked for again: a config may have appeared during the analysis
        $existing_path = self::getConfigToReplace($current_dir, $force);
        $name = $existing_path === null ? 'psalm.xml' : basename($existing_path);

        $written = $existing_path === null
            ? @file_put_contents($current_dir . DIRECTORY_SEPARATOR . $name, $contents) !== false
            : self::replaceFile($existing_path, $contents);

        if (!$written) {
            fwrite(STDERR, 'Could not write to ' . $name . PHP_EOL);
            exit(1);
        }

        return $name;
    }

    /**
     * Replaces the file, or the one it links to, at once: a write that fails halfway leaves the old contents
     */
    private static function replaceFile(string $path, string $contents): bool
    {
        $real_path = realpath($path);

        if ($real_path === false || !is_writable($real_path)) {
            return false;
        }

        try {
            (new Filesystem())->dumpFile($real_path, $contents);
        } catch (IOException) {
            return false;
        }

        return true;
    }

    private static function generateCiConfig(string $current_dir): void
    {
        require_once __DIR__ . '/../../Config/CiCreator.php';
        $workflow_dir = $current_dir . DIRECTORY_SEPARATOR . '.github'
            . DIRECTORY_SEPARATOR . 'workflows';
        $workflow_file = $workflow_dir . DIRECTORY_SEPARATOR . 'psalm.yml';

        if (file_exists($workflow_file)) {
            fwrite(STDERR, 'A CI workflow already exists at .github/workflows/psalm.yml' . PHP_EOL);
            exit(1);
        }

        $contents = CiCreator::getContents($current_dir);

        if (!is_dir($workflow_dir) && !@mkdir($workflow_dir, 0777, true)) {
            fwrite(STDERR, 'Could not create directory ' . $workflow_dir . PHP_EOL);
            exit(1);
        }

        if (@file_put_contents($workflow_file, $contents) === false) {
            fwrite(STDERR, 'Could not write to ' . $workflow_file . PHP_EOL);
            exit(1);
        }

        echo 'Created .github/workflows/psalm.yml (review it for tips on taint analysis, baselines and more)'
            . PHP_EOL;
    }

    private static function initProgress(array $options, Config $config, bool $in_ci): Progress
    {
        $debug = array_key_exists('debug', $options) || array_key_exists('debug-by-line', $options);

        if ($debug) {
            $progress = new DebugProgress();
        } elseif (CliUtils::progressIsSuppressed($options)) {
            $progress = new VoidProgress();
        } else {
            $show_errors = !$config->error_baseline || isset($options['ignore-baseline']);
            $show_info = self::initShowInfo($options);
            // A `\r`-based progress bar on a piped stderr just floods the log
            // with every intermediate update. Fall back to the CI-style output,
            // which emits one line per phase transition.
            $quiet_progress = $in_ci || !CliUtils::streamIsInteractive(STDERR);
            if (isset($options['long-progress']) || $quiet_progress) {
                $progress = new LongProgress($show_errors, $show_info, $quiet_progress);
            } else {
                $progress = new DefaultProgress($show_errors, $show_info, $in_ci);
            }
        }
        return $progress;
    }

    /**
     * @param array{"set-baseline": mixed, ...} $options
     * @return array<string,array<string,array{o:int, s: list<string>}>>
     */
    private static function generateBaseline(
        array $options,
        Config $config,
        string $current_dir,
        ?string $path_to_config,
    ): array {
        $error_baseline = is_string($options['set-baseline']) ? $options['set-baseline'] :
            ($config->error_baseline ?? Config::DEFAULT_BASELINE_NAME);

        try {
            $issue_baseline = ErrorBaseline::read(
                new FileProvider,
                $error_baseline,
            );
        } catch (ConfigException) {
            $issue_baseline = [];
        }

        ErrorBaseline::create(
            new FileProvider,
            $error_baseline,
            self::getBaselineIssues($config),
            $config->include_php_versions_in_error_baseline || isset($options['include-php-versions']),
        );

        fwrite(STDERR, "Baseline saved to $error_baseline" . PHP_EOL);

        // --use-baseline selects a baseline for this run only, so the config must keep its own
        if ($error_baseline !== $config->error_baseline && !isset($options['use-baseline'])) {
            CliUtils::updateConfigFile(
                $config,
                $path_to_config ?? $current_dir,
                $error_baseline,
            );
        }

        // a block of its own before the report
        fwrite(STDERR, PHP_EOL);

        return $issue_baseline;
    }

    /**
     * The issues a baseline can hold: not those the configuration keeps out of it (see Config::isBaselinable())
     *
     * @return array<string, list<IssueData>>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getBaselineIssues(Config $config): array
    {
        $issues = [];

        foreach (IssueBuffer::getIssuesData() as $file_path => $file_issues) {
            $issues[$file_path] = array_values(array_filter(
                $file_issues,
                static fn(IssueData $issue): bool => $config->isBaselinable($issue->type),
            ));
        }

        return $issues;
    }

    /**
     * @return array<string,array<string,array{o:int, s: list<string>}>>
     */
    private static function updateBaseline(array $options, Config $config, string $baseline_file): array
    {
        try {
            $current_baseline = ErrorBaseline::read(new FileProvider, $baseline_file);
            $issue_baseline = ErrorBaseline::update(
                new FileProvider,
                $baseline_file,
                self::getBaselineIssues($config),
                $config->include_php_versions_in_error_baseline || isset($options['include-php-versions']),
            );
        } catch (ConfigException $exception) {
            fwrite(STDERR, 'Could not update the baseline: ' . $exception->getMessage()
                . '. ' . ProjectBootstrap::getBaselineHint($baseline_file) . PHP_EOL);
            exit(1);
        }

        $total_fixed_issues = ErrorBaseline::countTotalIssues($current_baseline)
            - ErrorBaseline::countTotalIssues($issue_baseline);

        // a block of its own before the report
        fwrite(STDERR, ($total_fixed_issues > 0
            ? 'Baseline updated: ' . number_format($total_fixed_issues)
                . ($total_fixed_issues === 1 ? ' fixed issue' : ' fixed issues') . ' removed'
            : 'Baseline unchanged: no fixed issues to remove') . PHP_EOL . PHP_EOL);

        return $issue_baseline;
    }

    /**
     * @param array<string> $report_file_paths
     * @return ?string the absolute path of the file that `--type-report=PATH` asks for
     */
    private static function getTypeReportPath(array $options, array $report_file_paths): ?string
    {
        $path = $options['type-report'] ?? null;

        if ($path === null) {
            return null;
        }

        if (!is_string($path)) {
            fwrite(STDERR, '--type-report takes one path' . PHP_EOL);
            exit(1);
        }

        $path = self::resolveOutputPath($path);
        $error = TypeReport::getPathError($path);

        $other_paths = ['report' => $report_file_paths];

        foreach (['generate-json-map', 'generate-stubs', 'dump-taint-graph'] as $option) {
            if (isset($options[$option]) && is_string($options[$option])) {
                $other_paths[$option] = [$options[$option]];
            }
        }

        foreach ($other_paths as $option => $paths) {
            foreach ($paths as $other_path) {
                // names that only differ in case are the same file on most macOS and Windows disks
                if (strcasecmp(self::resolveOutputPath($other_path), $path) === 0) {
                    $error = '--' . $option . ' writes to the same file';
                }
            }
        }

        if ($error !== null) {
            fwrite(STDERR, 'Cannot write the type report: ' . $error . PHP_EOL);
            exit(1);
        }

        return $path;
    }

    /**
     * The path as the file system knows it, whether the file exists or not
     */
    private static function resolveOutputPath(string $path): string
    {
        // not normalised: `..` after a symlink is the directory above its target
        $path = Path::isAbsolute($path) ? $path : (string) getcwd() . DIRECTORY_SEPARATOR . $path;
        $real_path = realpath($path);

        if ($real_path !== false) {
            return $real_path;
        }

        $directory = realpath(dirname($path));

        return $directory !== false ? $directory . DIRECTORY_SEPARATOR . basename($path) : $path;
    }

    private static function storeTypeMap(Providers $providers, Config $config, string $type_map_location): void
    {
        $file_map = $providers->file_reference_provider->getFileMaps();

        $name_file_map = [];

        $expected_references = [];

        foreach ($file_map as $file_path => $map) {
            $file_name = $config->shortenFileName($file_path);
            foreach ($map[0] as $map_parts) {
                $expected_references[$map_parts[1]] = true;
            }
            $map[2] = [];
            $name_file_map[$file_name] = $map;
        }

        $reference_dictionary = ReferenceMapGenerator::getReferenceMap(
            $providers->classlike_storage_provider,
            $expected_references,
        );

        $type_map_string = json_encode(
            ['files' => $name_file_map, 'references' => $reference_dictionary],
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );

        $providers->file_provider->setContents(
            $type_map_location,
            $type_map_string,
        );
    }

    /**
     * The arguments of this --init with a level, which needs no analysis
     *
     * @psalm-pure
     */
    private static function getInitArgumentsWithLevel(array $options, ?string $source_dir): string
    {
        $is_like_an_option = $source_dir !== null && str_starts_with($source_dir, '-');
        $args = [
            ...($source_dir === null || $is_like_an_option ? [] : [$source_dir]),
            '--error-level=4',
            ...(isset($options['force']) ? ['--force'] : []),
            ...(is_string($options['r'] ?? null) ? ['--root=' . $options['r']] : []),
            ...($is_like_an_option ? ['--', $source_dir] : []),
        ];

        return ' --init ' . implode(' ', array_map(CliUtils::escapeArgument(...), $args));
    }

    /**
     * @param array{contents: string, report: string, source_dir: ?string} $new_config see generateConfig()
     */
    private static function autoGenerateConfig(
        ProjectAnalyzer $project_analyzer,
        string $current_dir,
        array $new_config,
        array $options,
        string $command,
    ): never {
        ['contents' => $contents, 'report' => $report] = $new_config;
        $issues_by_file = IssueBuffer::getIssuesData();

        if ($issues_by_file === []) {
            $init_level = 1;
        } else {
            $codebase = $project_analyzer->getCodebase();
            $mixed_counts = $codebase->analyzer->getTotalTypeCoverage($codebase);

            $init_level = Creator::getLevel(
                array_merge(...array_values($issues_by_file)),
                array_sum($mixed_counts),
                // not those of Config, to which plugins add their own defaults
                array_map(strval(...), array_keys((array) (new SimpleXMLElement($contents))->issueHandlers)),
            );
        }

        $config = $project_analyzer->getConfig();
        $summary = InitSummary::fromIssues($config, array_merge([], ...array_values($issues_by_file)), $init_level);

        // of the root element, however a plugin writes its value
        $pattern = '/^(<\?xml[^>]*>\s*<psalm[^>]*\serrorLevel=")[^"]*/';
        $contents = (string) preg_replace($pattern, '${1}' . $init_level, $contents);
        $config_name = self::writeConfig($current_dir, $contents, isset($options['force']));

        fwrite(STDOUT, 'Created ' . $config_name . ' with errorLevel ' . $init_level
            . ($issues_by_file !== [] ? ' (picked from the issues found' : ' (no issues found')
            . '; 1 is the strictest, 8 the most lenient)' . PHP_EOL
            . self::getInitLevelNote($init_level) . $report
            . $summary->render(
                $contents,
                $config->getPluginNames(),
                $command,
                $options,
                file_exists($current_dir . DIRECTORY_SEPARATOR . '.github' . DIRECTORY_SEPARATOR . 'workflows'
                    . DIRECTORY_SEPARATOR . 'psalm.yml'),
            ));
        exit(0);
    }

    /**
     * A level above 1 is where a project starts, not where it stays: it only downgrades the issues of the stricter
     * levels, which are bugs too
     *
     * @psalm-pure
     */
    public static function getInitLevelNote(int $level): string
    {
        if ($level <= 1) {
            return '';
        }

        return 'errorLevel ' . $level . ' is where the project starts, not where it should stay: the issues of the'
            . ' stricter levels are only reported as info (--show-info=true) or not at all, though they are bugs and'
            . ' possible vulnerabilities too. Fix them, and lower errorLevel by one each time the project passes, until'
            . ' it is 1.' . PHP_EOL;
    }

    private static function initStdoutReportOptions(
        array $options,
        bool $show_info,
        string $output_format,
        bool $in_ci,
    ): ReportOptions {
        $stdout_report_options = new ReportOptions();
        $stdout_report_options->use_color = CliUtils::useColor($options, false);
        $stdout_report_options->show_info = $show_info;
        $stdout_report_options->show_suggestions = !array_key_exists('no-suggestions', $options);
        /**
         * @psalm-suppress PropertyTypeCoercion
         */
        $stdout_report_options->format = $output_format;
        $stdout_report_options->show_snippet = !isset($options['show-snippet']) || $options['show-snippet'] !== "false";
        $stdout_report_options->pretty = isset($options['pretty-print']) && $options['pretty-print'] !== "false";
        $stdout_report_options->in_ci = $in_ci;
        // only the console and compact reports have an agent form
        $stdout_report_options->agent_output = CliUtils::runningUnderAiAgent()
            && in_array($output_format, [Report::TYPE_CONSOLE, Report::TYPE_COMPACT], true);

        return $stdout_report_options;
    }

    private static function clearGlobalCache(Config $config): never
    {
        $cache_directory = $config->getGlobalCacheDirectory();

        if ($cache_directory) {
            Config::removeCacheDirectory($cache_directory);
            echo 'Global cache directory deleted' . PHP_EOL;
        }

        exit;
    }

    private static function clearCache(Config $config): never
    {
        $cache_directory = $config->getCacheDirectory();

        if ($cache_directory !== null) {
            Config::removeCacheDirectory($cache_directory);
        }
        echo 'Cache directory deleted' . PHP_EOL;
        exit;
    }


    private static function consolidateCache(array $options, Config $config, string $current_dir): never
    {
        if ($config->getCacheDirectory() !== null) {
            // the caches that a run with these options uses
            $providers = ProjectBootstrap::initProviders($options, $config, $current_dir);
            $providers->parser_cache_provider?->consolidate();
            $providers->file_storage_provider->cache?->consolidate();
            $providers->classlike_storage_provider->cache?->consolidate();
            $providers->file_reference_provider->cache?->consolidate();
        }
        echo 'Cache consolidated' . PHP_EOL;
        exit;
    }

    private static function restart(
        array $options,
        bool $force_jit,
        int $threads,
        int $scanThreads,
        Progress $progress,
        Config $config,
    ): void {
        // grpc is only disabled below when it would break forked workers
        $ini_handler = CliUtils::createRestarter('PSALM', false);
        $ini_handler->enableJit = $force_jit;

        $ini_handler->file_cache_directory = self::getFileCacheDirectory($config);

        if (isset($options['disable-extension'])) {
            if (is_array($options['disable-extension'])) {
                /** @psalm-suppress MixedAssignment */
                foreach ($options['disable-extension'] as $extension) {
                    if (is_string($extension)) {
                        $ini_handler->disableExtension($extension);
                    }
                }
            } elseif (is_string($options['disable-extension'])) {
                $ini_handler->disableExtension($options['disable-extension']);
            }
        }

        if (($threads > 1 || $scanThreads > 1)
            && extension_loaded('grpc')
            && (ini_get('grpc.enable_fork_support') === '1' && ini_get('grpc.poll_strategy') === 'epoll1') === false
        ) {
            $ini_handler->disableExtension('grpc');

            $progress->warning(
                'ext-grpc disabled, as it breaks forked workers. To keep it, set grpc.enable_fork_support=1'
                . ' and grpc.poll_strategy=epoll1 in php.ini'
                . ' (https://github.com/grpc/grpc/issues/20250#issuecomment-531321945)',
            );
        }

        // If Xdebug is enabled, restart without it
        $ini_handler->check();

        $progress->write(
            PHP_EOL . 'Running on PHP ' . PHP_VERSION . ', Psalm ' . VersionUtils::getShortPsalmVersion() . '.'
            . PHP_EOL . PHP_EOL,
        );

        $has_opcache = function_exists('opcache_get_status');
        $hasJit = $has_opcache && true === (opcache_get_status()['jit']['on'] ?? false);
        if ($force_jit && !$hasJit) {
            CliUtils::rejectUsage('JIT is not available, but --force-jit was set. ' . ($has_opcache
                ? 'Please report this to https://github.com/vimeo/psalm with your OS and PHP configuration!'
                : 'Install and enable the opcache extension to use JIT.'));
        }

        $overcommit = null;
        try {
            /** @psalm-suppress RiskyTruthyFalsyComparison */
            $overcommit = trim(file_get_contents('/proc/sys/vm/overcommit_memory') ?: '');
        } catch (Throwable) {
        }

        if ($overcommit === '2') {
            $err = 'ERROR: VM overcommiting is disabled.' . PHP_EOL . PHP_EOL
                . "TL;DR: to fix, run these two commands:" . PHP_EOL . PHP_EOL
                . "echo 1 | sudo tee /proc/sys/vm/overcommit_memory" . PHP_EOL
                . "echo vm.overcommit_memory=1 | sudo tee /etc/sysctl.d/40-psalm.conf   # For persistence" . PHP_EOL
                . PHP_EOL
                . "Explanation: disabling VM overcommitting *WILL* cause failures when running Psalm "
                . "in multithreaded mode during analysis," . PHP_EOL
                . 'as Psalm relies very heavily on the copy-on-write semantics of fork(), which are currently disabled.'
                . PHP_EOL . PHP_EOL . PHP_EOL
                . "Please enable VM overcommitting to greatly speed up Psalm and avoid crashes in multithreaded mode."
                . PHP_EOL . PHP_EOL . PHP_EOL
                . "This warning may be ignored by setting the PSALM_IGNORE_NO_OVERCOMMIT=1 environment variable "
                . "(not recommended)."
                . PHP_EOL . PHP_EOL;
            
            fwrite(STDERR, $err);
            if (getenv('PSALM_IGNORE_NO_OVERCOMMIT') !== '1') {
                TestExitGuard::setExitStatus(1);
                exit(1);
            }
        }
    }

    private static function explainIssue(mixed $query): never
    {
        $docs = is_string($query) ? IssueDocs::read($query) : null;

        if ($docs === null) {
            fwrite(
                STDERR,
                'Unknown issue: ' . (is_string($query) ? $query : '')
                    . '. See https://psalm.dev/docs/running_psalm/issues/' . PHP_EOL,
            );
            exit(1);
        }

        echo $docs;
        exit;
    }

    /** @param array<int, string> $argv */
    private static function forwardCliCall(array $options, array $argv): void
    {
        if (isset($options['alter'])) {
            require_once __DIR__ . '/Psalter.php';
            Psalter::run($argv);
            exit;
        }

        if (isset($options['review'])) {
            require_once __DIR__ . '/Review.php';
            // psalm-review takes the report right after the script name, wherever --review was given
            $review_position = array_search('--review', $argv, true);
            if ($review_position !== false) {
                unset($argv[$review_position]);
            }

            Review::run(array_values($argv));
            exit;
        }

        if (isset($options['language-server'])) {
            require_once __DIR__ . '/LanguageServer.php';
            LanguageServer::run($argv);
            exit;
        }

        if (isset($options['mcp'])) {
            require_once __DIR__ . '/Mcp.php';
            Mcp::run($argv);
            exit;
        }

        if (isset($options['refactor'])) {
            require_once __DIR__ . '/Refactor.php';
            Refactor::run($argv);
            exit;
        }
    }

    /**
     * @param list<string> $args
     * @param list<ClassLoader> $autoloaders
     * @return array{Config, ?array{contents: string, report: string, source_dir: ?string}} the config, and that of
     *      generateConfig() for --init
     */
    private static function initConfig(
        string $current_dir,
        array $args,
        string $vendor_dir,
        array $autoloaders,
        ?string $path_to_config,
        string $output_format,
        bool $run_taint_analysis,
        array $options,
    ): array {
        $skip_taint_analysis = isset($options['no-taint-analysis']);
        if ($skip_taint_analysis && ($run_taint_analysis || isset($options['dump-taint-graph']))) {
            CliUtils::rejectUsage(
                '--no-taint-analysis cannot be combined with --taint-analysis, --track-tainted-input,'
                    . ' --security-analysis or --dump-taint-graph',
            );
        }

        $new_config = null;
        if (isset($options['i'])) {
            // if this returns, we need to run Psalm once and generate the config based on the errors we find
            $new_config = self::generateConfig(
                $current_dir,
                CliUtils::getOperands($args, self::SHORT_OPTIONS, self::LONG_OPTIONS),
                $vendor_dir,
                $autoloaders,
                $options,
            );

            $config = Config::getInstance();
            $config->setComposerClassLoader($autoloaders);
            CliUtils::initCachePhpVersion($options, $config);
        } else {
            try {
                $config = ProjectBootstrap::loadConfig(
                    $path_to_config,
                    $current_dir,
                    $output_format,
                    $autoloaders,
                    $run_taint_analysis,
                    $options,
                );
            } catch (ProjectBootstrapException $e) {
                CliUtils::rejectUsage($e->getMessage());
            }
        }

        if ($skip_taint_analysis) {
            $config->run_taint_analysis = false;
        }
        return [$config, $new_config];
    }

    /**
     * Checks the options of the baseline and reads it before the analysis, so that a mistake doesn't cost a whole run
     *
     * @param ?list<string> $paths_to_check
     * @return array<string,array<string,array{o:int, s: list<string>}>>
     */
    private static function readBaseline(array $options, Config $config, ?array $paths_to_check): array
    {
        if (isset($options['use-baseline'])) {
            if (!is_string($options['use-baseline'])) {
                CliUtils::rejectUsage('--use-baseline must be a string');
            }

            $config->error_baseline = $options['use-baseline'];
        }

        $creates = isset($options['set-baseline']);
        $updates = isset($options['update-baseline']);
        $baseline_file = $config->error_baseline ?? '';

        if ($paths_to_check !== null && ($creates || $updates)) {
            fwrite(
                STDERR,
                'Cannot ' . ($creates ? 'generate a' : 'update the') . ' baseline when checking specific files'
                    . PHP_EOL,
            );
            exit(1);
        }

        if ($updates && $baseline_file === '') {
            fwrite(
                STDERR,
                'No baseline file is configured: create one with --set-baseline=psalm-baseline.xml' . PHP_EOL,
            );
            exit(1);
        }

        // --set-baseline doesn't read the baseline it writes, but --update-baseline can update another one
        $updates_another = $updates
            && is_string($options['set-baseline'] ?? null)
            && $options['set-baseline'] !== $baseline_file;

        if (($creates && !$updates_another)
            || $baseline_file === ''
            || (isset($options['ignore-baseline']) && !$updates)
        ) {
            return [];
        }

        return self::readBaselineFile($baseline_file, $updates ? 'update' : 'read');
    }

    /**
     * The baseline of the report: the one read before the analysis, or the one that --set-baseline or
     * --update-baseline writes
     *
     * @param ?list<string> $paths_to_check
     * @param array<string,array<string,array{o:int, s: list<string>}>> $issue_baseline
     * @return array<string,array<string,array{o:int, s: list<string>}>>
     */
    private static function getBaseline(
        array $options,
        Config $config,
        string $current_dir,
        ?string $path_to_config,
        ?array $paths_to_check,
        array $issue_baseline,
    ): array {
        $baseline_file = $config->error_baseline ?? '';

        if (isset($options['set-baseline'])) {
            $issue_baseline = self::generateBaseline($options, $config, $current_dir, $path_to_config);
        }

        if (isset($options['update-baseline'])) {
            $issue_baseline = self::updateBaseline($options, $config, $baseline_file);
        }

        if (!$issue_baseline && $baseline_file !== '' && !isset($options['ignore-baseline'])) {
            $issue_baseline = self::readBaselineFile($baseline_file);
        }

        if ($paths_to_check !== null) {
            $issue_baseline = BaselineMatcher::getEntriesOfPaths($issue_baseline, $config->base_dir, $paths_to_check);
        }

        return $issue_baseline;
    }

    /**
     * @return array<string,array<string,array{o:int, s: list<string>}>>
     */
    private static function readBaselineFile(string $baseline_file_path, string $purpose = 'read'): array
    {
        try {
            return ProjectBootstrap::readBaselineFile($baseline_file_path, $purpose);
        } catch (ProjectBootstrapException $exception) {
            fwrite(STDERR, $exception->getMessage() . PHP_EOL);
            exit(1);
        }
    }

    private static function storeFlowGraph(array $options, ProjectAnalyzer $project_analyzer): void
    {
        /** @var string|null $dump_taint_graph */
        $dump_taint_graph = $options['dump-taint-graph'] ?? null;

        $flow_graph = $project_analyzer->getCodebase()->taint_flow_graph;
        if ($flow_graph !== null && $dump_taint_graph !== null) {
            file_put_contents($dump_taint_graph, "digraph Taints {\n\t".
                implode("\n\t", array_map(
                    static fn(array $edges): string => '"'.implode('" -> "', array_map(
                        static fn(string $id): string => (string) preg_replace('/@[0-9a-f]{16}(?=$|[# ])/', '', $id),
                        $edges,
                    )).'"',
                    $flow_graph->summarizeEdges(),
                )) .
                "\n}\n");
        }
    }

    /**
     * Turns on the Shepherd report and sets its endpoint from --shepherd or PSALM_SHEPHERD
     */
    public static function configureShepherd(Config $config, array $options): void
    {
        $is_shepherd_enabled = isset($options['shepherd']) || getenv('PSALM_SHEPHERD');
        if (! $is_shepherd_enabled) {
            return;
        }

        $config->report_to_shepherd = true;

        /** @psalm-suppress MixedAssignment */
        $custom_shepherd_endpoint = ($options['shepherd'] ?? CliUtils::chosenByOperator(getenv('PSALM_SHEPHERD')));
        if (is_string($custom_shepherd_endpoint) && strlen($custom_shepherd_endpoint) > 2) {
            if (parse_url($custom_shepherd_endpoint, PHP_URL_SCHEME) === null) {
                $custom_shepherd_endpoint = 'https://' . $custom_shepherd_endpoint;
            }

            $config->shepherd_endpoint = $custom_shepherd_endpoint;
        }
    }

    private static function generateStubs(
        string $stubs_location,
        Providers $providers,
        ProjectAnalyzer $project_analyzer,
    ): void {
        $providers->file_provider->setContents(
            $stubs_location,
            StubsGenerator::getAll(
                $project_analyzer->getCodebase(),
                $providers->classlike_storage_provider,
                $providers->file_storage_provider,
            ),
        );
    }

    /**
     * @psalm-pure
     */
    private static function getHelpText(): string
    {
        $outputFormats = wordwrap(implode(', ', self::getOutputFormats()), 75, "\n            ");

        $reports = array_keys(Report::getMapping());
        sort($reports);
        $reportFormats = wordwrap('"' . implode('", "', $reports) . '"', 75, "\n        ");

        // phpcs:disable Generic.Files.LineLength.TooLong
        return <<<HELP
        Usage:
            psalm [options] [file...]

        Basic configuration:
            -c, --config=psalm.xml
                Path to a psalm.xml configuration file. Run psalm --init to create one.

            --use-ini-defaults
                Use PHP-provided ini defaults for memory and error display

            --memory-limit=LIMIT
                Use a specific memory limit for each process. Cannot be combined with --use-ini-defaults.
                Without it, the PSALM_MEMORY_LIMIT environment variable sets the limit, else there is none

            --disable-extension=[extension]
                Used to disable certain extensions while Psalm is running.

            --force-jit
                Enable JIT acceleration. Exits immediately if JIT cannot be enabled.

            --threads=INT|auto|-INT|INT%
                If greater than one, Psalm will run the scan and analysis on multiple threads, speeding things up.
                `auto` (the default) uses the threads setting of the config, or else one thread per CPU Psalm may
                use (within a CPU limit of the container). `-2` is two fewer than those CPUs, `50%` half of them.

            --scan-threads=INT|auto|-INT|INT%
                If greater than one, Psalm will run the scan on multiple threads, speeding things up (if specified, takes priority over the --threads flag).
                `auto` (the default) uses the scanThreads setting of the config, or else one thread per CPU Psalm may
                use. `-INT` and `INT%` are as for --threads.

            --timeout=SECONDS
                Stop after this many seconds: report the files analysed so far and exit with status 124.

            --diff, --no-diff
                Accepted for compatibility and ignored: diff mode is disabled, every run checks all files.

            --php-version=PHP_VERSION
                Explicitly set PHP version to analyse code against.

            --error-level=ERROR_LEVEL
                Set the error reporting level

        Surfacing issues:
            --show-info[=BOOLEAN]
                Show non-exception parser findings (defaults to false).

            --show-snippet[=true]
                Show code snippets with errors. Options are 'true' or 'false'

            --find-dead-code[=auto]
            --find-unused-code[=auto]
                Look for unused code. Options are 'auto' or 'always'. If no value is specified, default is 'auto'.
                Unused code detection is already on by default (see the findUnusedCode config option)

            --find-unused-variables
                Look for unused variables

            --find-unused-psalm-suppress
                Finds all @psalm-suppress annotations that aren’t used, including those on
                classes, interfaces, traits and enums. @psalm-suppress of Tainted* issues is
                only checked under --taint-analysis.

            --find-references-to=[class|method|property|function]
                Searches the codebase for references to the given fully-qualified class, method,
                property or function, where method is in the format class::methodName

            --no-suggestions
                Hide suggestions

            --taint-analysis, --track-tainted-input, --security-analysis
                Run Psalm in taint analysis mode – see https://psalm.dev/docs/security_analysis for more info

            --no-taint-analysis
                Skip taint analysis for this run, even if runTaintAnalysis is true. Some type issues
                are only reported with taint analysis on, so finish with a run without this flag.

            --dump-taint-graph=OUTPUT_PATH
                Output the taint graph using the DOT language – requires --taint-analysis

        Issue baselines:
            --set-baseline[=PATH]
                Save all current error level issues to a file, to mark them as info in subsequent runs

                Add --include-php-versions to also include a list of PHP extension versions

                Default value is `psalm-baseline.xml`

            --use-baseline=PATH
                Allows you to use a baseline other than the default baseline provided in your config

            --ignore-baseline
                Ignore the error baseline

            --update-baseline
                Update the baseline by removing fixed issues. This will not add new issues to the baseline

                Add --include-php-versions to also include a list of PHP extension versions

        Testing:
            --test
                Test a plugin or stubs: check the `// error: IssueType "text"` comments and the
                Psalm\Testing\assertType() calls in fixtures/ next to the config.
                Exits with 0 if they hold, 2 if not, 255 if not all was analyzed.
                With paths in fixtures/ or support/, leaves out the other files in fixtures/. Such a run
                doesn't report issues that need the whole project, like unused classes.

            --test-receipt=PATH
                With --test: write what Psalm found to the new file PATH, as JSON for test runners.

        Plugins:
            --plugin=PATH
                Executes a plugin, an alternative to using the Psalm config

        Output:
            -m, --monochrome
                Enable monochrome output.
                Auto-enabled when NO_COLOR is set to a non-empty value, when
                TERM=dumb, or when an AI coding agent is driving the shell.
                FORCE_COLOR set to a non-empty value forces colors on instead.

            --output-format=console
                Changes the output format. Defaults to console, to compact when an AI coding agent is
                driving the shell.
                Available formats:
                    $outputFormats

            --pretty-print
                Pretty-print JSON output

            --no-progress
                Disable the progress indicator.
                Auto-enabled when an AI coding agent is driving the shell,
                even if CI is set too.

            --long-progress
                Use a progress indicator suitable for Continuous Integration logs.
                Auto-enabled in CI and when stderr is not attached to a terminal.
                Also brings the progress back under an AI coding agent.

            --stats
                Shows a breakdown of Psalm’s ability to infer types in the codebase

            --min-type-coverage=PERCENTAGE
                Exit with status 2 when Psalm infers types for less than PERCENTAGE of the codebase (0 to 100,
                at most two decimals). Cannot be combined with file paths, --set-baseline or --update-baseline.
                Overrides the minTypeCoverage config option

        Reports:
            --report=PATH
                The path where to output report file. The output format is based on the file extension.
                (Currently supported formats: $reportFormats)

            --report-show-info[=BOOLEAN]
                Whether the report should include non-errors in its output (defaults to true)

            --type-report=PATH
                Write the types Psalm infers for assignments, calls, property reads and return values to PATH, as
                JSON Lines. The same code gives the same file, so that two runs can be compared.

        Caching:
            --consolidate-cache
                Consolidates all cache files that Psalm uses for this specific project into a single file,
                for quicker runs when doing whole project scans.  
                Make sure to consolidate the cache again after running Psalm before saving the cache via CI.

            --clear-cache
                Clears all cache files that Psalm uses for this specific project

            --clear-global-cache
                Clears all cache files that Psalm uses for all projects

            --no-cache
                Runs Psalm without using cache

            --read-only-cache
                Reads the cache of an earlier run and writes nothing to the cache directory

            --no-reflection-cache
                Runs Psalm without using cached representations of unchanged classes and files.
                Useful if you want the afterClassLikeVisit plugin hook to run every time you visit a file.

            --no-reference-cache
                Runs Psalm without using cached representations of unchanged methods.

            --record-references
                Experimental. Also records which files depend on which, for overlay analysis (see --overlay).

            --no-file-cache
                Runs Psalm without using caching every single file for later diffing.
                This reduces the space Psalm uses on disk and file I/O.

        Overlay analysis (see https://psalm.dev/docs/running_psalm/overlays/):
            --overlay=ORIGINAL=REPLACEMENT
                Report the issues REPLACEMENT would introduce in place of ORIGINAL (repeatable).
                Exits 0 (no new error), 2 (new errors) or 255 (no answer). Needs --record-references first.

            --overlays-from=FILE|-
                The overlays as a JSON request, from a file or standard input

            --overlay-timeout=SECONDS
                Give up SECONDS after the start, bootstrap and scan included (exit 255)

        Miscellaneous:
            -h, --help
                Display this help message

            --explain=ISSUE
                Print the documentation of an issue: what it means, an example and how to fix it.
                ISSUE is an issue type (PossiblyNullReference), a shortcode (83) or a link (https://psalm.dev/083).
                Needs no config file. Exits with 1 when the issue is unknown.

            -v, --version
                Display the Psalm version

            -i, --init [source_dir] [level]
                Create a psalm config file in the current directory that points to [source_dir], by default
                src or the autoload directories of composer.json, at the required level, from 1, most strict,
                to 8, most permissive. --error-level=LEVEL sets the level without a [source_dir].
                Without a level, Psalm analyses the project and picks one from the issues it finds.

            --force
                With --init, replace the config file of the current directory.

            --init-ci
                Create a GitHub Actions workflow file at .github/workflows/psalm.yml.
                Uses the published Psalm Docker image, pinned to the version from composer.lock.

            --debug
                Debug information

            --debug-by-line
                Debug information on a line-by-line level

            --debug-performance[=PATH]
                Print where the time and memory went: stages, slowest files, hottest statements and functions.
                With =PATH, also write all of it as a JSON performance profile to PATH. The path needs the `=`: after a space it is
                a file to analyse. Debug output (--debug) distorts the timings.

            --profile[=PATH]
                Alias of --debug-performance.

            --debug-emitted-issues
                Print a php backtrace to stderr when emitting issues.

            -r, --root
                If running Psalm globally you’ll need to specify a project root. Defaults to cwd

            --generate-json-map=PATH
                Generate a map of node references and types in JSON format, saved to the given path.

            --generate-stubs=PATH
                Generate stubs for the project and dump the file in the given path

            --shepherd[=endpoint]
                Send analysis statistics to Shepherd (shepherd.dev) or your server.
                `endpoint` is the full URL the report is posted to, e.g. https://shepherd.example.com/hooks/psalm.
                A value without a scheme gets https://. Only runs on a CI service with a GitHub repository are sent.

            --alter
                Run Psalter

            --refactor
                Run Psalm Refactor

            --review
                Run the psalm-review tool

            --language-server
                Run Psalm Language Server

            --mcp
                Run the MCP server for AI agents (see psalm-mcp --help)

        HELP;
        // phpcs:enable
    }
}
