<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use Closure;
use JsonException;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Fork\PsalmRestarter;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Overlay\Engine;
use Psalm\Internal\Overlay\IssueDiff;
use Psalm\Internal\Overlay\Job;
use Psalm\Internal\Overlay\MachineMemory;
use Psalm\Internal\Overlay\OverlayFailure;
use Psalm\Internal\Overlay\ProjectState;
use Psalm\Internal\Overlay\Protocol;
use Psalm\Internal\Overlay\ReferenceIndex;
use Psalm\Internal\Overlay\Request;
use Psalm\Internal\Overlay\SnapshotServer;
use Psalm\Internal\Overlay\Worker;
use Psalm\IssueBuffer;
use Psalm\Report;
use Symfony\Component\Filesystem\Path;

use function array_map;
use function array_slice;
use function array_values;
use function ceil;
use function defined;
use function extension_loaded;
use function feof;
use function file_get_contents;
use function fread;
use function function_exists;
use function getenv;
use function implode;
use function in_array;
use function ini_get;
use function intdiv;
use function is_file;
use function is_string;
use function json_decode;
use function max;
use function memory_get_usage;
use function serialize;
use function sort;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function stream_select;
use function strpos;
use function substr;
use function time;
use function unserialize;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PHP_INT_MAX;
use const STDIN;

/**
 * `psalm --overlay=ORIGINAL=REPLACEMENT` and `psalm --overlays-from=FILE`: the issues the overlays introduce
 *
 * @psalm-import-type IssueArray from IssueDiff
 * @psalm-import-type SpawnedPass from Job
 * @internal
 */
final class OverlayCommand
{
    /**
     * @param array<string, mixed> $options
     * @param array<int, string> $argv the arguments of this process
     * @param string $cwd where this process started: relative overlay paths are relative to it
     * @param array<string, array<string, array{o: int, s: array<int, string>}>> $baseline
     * @param array<string, ?string> $loaded_stamps see ProjectState
     */
    public static function run(
        array $options,
        array $argv,
        string $cwd,
        ProjectAnalyzer $project_analyzer,
        IncludeCollector $include_collector,
        array $baseline,
        array $loaded_stamps,
    ): never {
        try {
            if (getenv(OverlayExitGuard::PASS_ENV) === '1') {
                self::runPass($project_analyzer, $include_collector, $baseline, $loaded_stamps);
            }

            $request = self::readRequest($options, $cwd);

            // from the start of the process, as the caller counts
            $deadline = $request->timeout_ms !== null
                ? OverlayExitGuard::getStartTime() + (float) $request->timeout_ms / 1_000.0
                : null;
            if ($deadline !== null) {
                OverlayExitGuard::setDeadline($deadline);
            }

            $engine = self::createEngine($project_analyzer, $include_collector, $baseline, $loaded_stamps);
            $engine->validate($request);

            OverlayExitGuard::setPhase(OverlayFailure::WORKER_FAILED);

            $job = self::runJob($engine, $request, $deadline, $argv, $cwd);
            $envelope = $job->envelope
                ?? throw $job->failure ?? new OverlayFailure(OverlayFailure::WORKER_FAILED, 'No answer');
        } catch (OverlayFailure $failure) {
            OverlayExitGuard::fail($failure->kind, $failure->getMessage());
        }

        $exit_code = 0;
        foreach ($envelope['new_issues'] as $issue) {
            if ($issue['severity'] === IssueData::SEVERITY_ERROR) {
                $exit_code = 2;
                break;
            }
        }

        OverlayExitGuard::answer(
            $project_analyzer->stdout_report_options?->format === Report::TYPE_JSON
                ? Protocol::encode($envelope) . "\n"
                : self::render($project_analyzer, $envelope['new_issues']),
            $exit_code,
        );
    }

    /**
     * One pass of a request that another process answers, see Worker::spawn(): the snapshot has the overlays from the
     * start
     *
     * @param array<string, array<string, array{o: int, s: array<int, string>}>> $baseline
     * @param array<string, ?string> $loaded_stamps see ProjectState
     * @throws OverlayFailure
     */
    private static function runPass(
        ProjectAnalyzer $project_analyzer,
        IncludeCollector $include_collector,
        array $baseline,
        array $loaded_stamps,
    ): never {
        // the process that started this one wrote it: serialized, as contents and paths need not be UTF-8
        /** @psalm-taint-escape input */
        $input = (string) stream_get_contents(STDIN);
        /** @var SpawnedPass $pass */
        $pass = unserialize($input, ['allowed_classes' => false]);
        $engine = self::createEngine($project_analyzer, $include_collector, $baseline, $loaded_stamps, $pass);

        OverlayExitGuard::setPhase(OverlayFailure::WORKER_FAILED);
        $issues = $engine->analyze($pass['files'] ?? $engine->getProjectFileList(), $pass['whole_project']);

        Worker::send(OverlayProcess::getAnswers(), ['issues' => $issues]);
        OverlayExitGuard::answered(0);

        exit(0);
    }

    /**
     * The snapshot process of `psalm --overlay-server`, see OverlayServer
     *
     * @param array<int, string> $argv
     * @param string $cwd where the server started: relative overlay paths are relative to it
     * @param array<string, array<string, array{o: int, s: array<int, string>}>> $baseline
     * @param array<string, ?string> $loaded_stamps see ProjectState
     * @param positive-int $threads
     */
    public static function serve(
        array $argv,
        string $cwd,
        ProjectAnalyzer $project_analyzer,
        IncludeCollector $include_collector,
        array $baseline,
        array $loaded_stamps,
        int $threads,
    ): never {
        try {
            $engine = self::createEngine($project_analyzer, $include_collector, $baseline, $loaded_stamps);
        } catch (OverlayFailure $e) {
            OverlayExitGuard::fail($e->kind, $e->getMessage());
        }

        $snapshot = memory_get_usage(true);
        $limit = PsalmRestarter::toBytes(ini_get('memory_limit'));
        if ($limit <= 0) {
            // no --memory-limit
            $limit = MachineMemory::getLimit();
        }
        $max_passes = SnapshotServer::getMaxPasses($snapshot, $limit);
        if ($max_passes === 0) {
            OverlayExitGuard::fail(OverlayFailure::MEMORY_LIMIT, sprintf(
                'The server needs %d MB for this project, and --memory-limit or the machine allows %d MB',
                ceil((float) SnapshotServer::getRequiredMemory($snapshot) / 1_048_576.0),
                intdiv((int) $limit, 1_048_576),
            ));
        }

        OverlayExitGuard::setPhase(OverlayFailure::WORKER_FAILED);

        (new SnapshotServer(
            $engine,
            $cwd,
            $threads,
            $max_passes,
            self::getSpawner($argv, $cwd),
        ))->run();

        OverlayExitGuard::answered(0);

        exit(0);
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function readRequest(array $options, string $cwd): Request
    {
        if (isset($options['overlays-from'])) {
            $source = $options['overlays-from'];
            if (!is_string($source)) {
                throw new OverlayFailure(OverlayFailure::INVALID_REQUEST, '--overlays-from takes one file');
            }

            $json = $source === '-'
                ? self::readStandardInput()
                : @file_get_contents(self::absolute($source, $cwd));
            if ($json === false) {
                throw new OverlayFailure(OverlayFailure::INVALID_REQUEST, 'Cannot read ' . $source);
            }

            try {
                $request = Protocol::parseAnalyzeParams(
                    json_decode($json, true, 512, JSON_THROW_ON_ERROR),
                    $cwd,
                );
            } catch (JsonException $e) {
                throw new OverlayFailure(OverlayFailure::INVALID_REQUEST, 'Invalid JSON: ' . $e->getMessage());
            }
        } else {
            $overlays = [];
            /** @var mixed $overlay */
            foreach ((array) ($options['overlay'] ?? []) as $overlay) {
                $separator = is_string($overlay) ? strpos($overlay, '=') : false;
                if (!is_string($overlay) || $separator === false || $separator === 0) {
                    throw new OverlayFailure(
                        OverlayFailure::INVALID_REQUEST,
                        '--overlay expects ORIGINAL=REPLACEMENT',
                    );
                }

                $overlays[] = [
                    'path' => substr($overlay, 0, $separator),
                    'replacement' => substr($overlay, $separator + 1),
                ];
            }

            $request = Protocol::parseAnalyzeParams(['overlays' => $overlays], $cwd);
        }

        if ($request->timeout_ms === null
            && isset($options['overlay-timeout'])
            && is_string($options['overlay-timeout'])
        ) {
            return new Request(
                $request->overlays,
                $request->whole_project,
                max(1, (int) ceil((float) $options['overlay-timeout'] * 1_000.0)),
            );
        }

        return $request;
    }

    /**
     * A signal does not end a read, and PHP only handles it after that. It ends the wait for the input.
     */
    private static function readStandardInput(): string
    {
        if (!OverlayExitGuard::canHandleSignals()) {
            // on Windows, stream_select() does not tell whether a pipe can be read
            return (string) stream_get_contents(STDIN);
        }

        $input = '';
        while (!feof(STDIN)) {
            $read = [STDIN];
            $write = null;
            $except = null;
            @stream_select($read, $write, $except, null);
            $input .= (string) fread(STDIN, 65_536);
        }

        return $input;
    }

    /**
     * @param array<string, array<string, array{o: int, s: array<int, string>}>> $baseline
     * @param array<string, ?string> $loaded_stamps see ProjectState
     * @param SpawnedPass|null $pass what this process runs for the process that started it
     * @throws OverlayFailure
     */
    public static function createEngine(
        ProjectAnalyzer $project_analyzer,
        IncludeCollector $include_collector,
        array $baseline,
        array $loaded_stamps,
        ?array $pass = null,
    ): Engine {
        $codebase = $project_analyzer->getCodebase();
        $config = $project_analyzer->getConfig();

        // a read-only cache keeps what it computes in memory: a cold one would parse the project into it
        if (self::hasColdCache($codebase)) {
            throw new OverlayFailure(
                OverlayFailure::REFERENCES_NOT_RECORDED,
                'The cache has nothing for this config and this version of Psalm: run `psalm --record-references`'
                    . ' with them first',
            );
        }

        $cache = $codebase->file_reference_provider->cache;
        $index = $cache ? ReferenceIndex::load($cache) : null;

        if ($index === null) {
            throw new OverlayFailure(
                OverlayFailure::REFERENCES_NOT_RECORDED,
                'The cache has no reference index: run `psalm --record-references` first',
            );
        }

        $verified_at = time();
        $project_files = $project_analyzer->initProjectFiles();
        $extra_files = $project_analyzer->initExtraFiles();
        $stale = $index->getStaleReason($project_files, [
            ...array_values($extra_files),
            ...array_values($config->getStubFiles()),
            ...array_values($config->getPreloadedStubFiles()),
        ]);
        if ($stale !== null) {
            if ($pass !== null) {
                // the index described the project when the process that started this pass read it
                throw ProjectState::getFailure($stale);
            }

            throw new OverlayFailure(
                OverlayFailure::REFERENCES_STALE,
                'The reference index is out of date (' . $stale . '): run `psalm --record-references` again',
            );
        }

        $state = ProjectState::take($config, $index, $project_files + $extra_files, $verified_at, $loaded_stamps);
        if ($pass !== null && $pass['identity'] !== $state->identity) {
            throw ProjectState::getFailure('another file, config or version of Psalm');
        }

        [$project_files, $taint] = $pass !== null
            ? Engine::scanSnapshot($project_analyzer, $pass['overlays'], $pass['removed'])
            : Engine::scanSnapshot($project_analyzer);

        $codebase = $project_analyzer->getCodebase();
        $not_checked = [];
        if ($codebase->find_unused_code || self::reportsClassMustBeFinal($config, $project_files)) {
            $not_checked[] = 'unused_code';
        }
        if ($taint) {
            $not_checked[] = 'taint';
        }
        if ($config->suggest_purity_annotations) {
            $not_checked[] = 'purity_suggestions';
        }

        $not_modelled = $config->getPluginNames();
        sort($not_modelled);

        $registry_files = array_map(
            static fn(string $file): string => str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $file),
            $include_collector->getFilteredIncludedFiles(),
        );

        return new Engine(
            $project_analyzer,
            $project_files,
            $index,
            $state,
            $baseline,
            $registry_files,
            $not_checked,
            $not_modelled,
            $taint,
        );
    }

    /**
     * @param array<int, string> $argv
     * @param string $cwd see getSpawner()
     */
    private static function runJob(Engine $engine, Request $request, ?float $deadline, array $argv, string $cwd): Job
    {
        $job = new Job(
            $engine,
            $request,
            $deadline,
            self::canFork(),
            static fn(): ?array => null,
            static function (): void {
            },
            self::getSpawner($argv, $cwd),
        );

        // the deadline of the process stops what the job started
        OverlayExitGuard::setTeardown(static function () use ($job): void {
            $job->fail(new OverlayFailure(OverlayFailure::TIMEOUT, 'The request did not finish in time'));
        });

        do {
            $job->poll();
            $job->startPasses(PHP_INT_MAX);

            // stream_select() does not work on pipes on Windows: poll() waits for them there
            $read = DIRECTORY_SEPARATOR === '/' ? $job->getStreams() : [];
            if ($read) {
                $write = [];
                OverlayProcess::wait($read, $write, $deadline);
            }
        } while (!$job->isDone());

        OverlayExitGuard::setTeardown(null);

        return $job;
    }

    /**
     * What starts Psalm in a new process that runs one pass, see runPass()
     *
     * @param array<int, string> $argv
     * @param string $cwd where this process started, which the paths in $argv are relative to
     * @return Closure(SpawnedPass, ?float): Worker given when the request times out, a microtime(true)
     */
    private static function getSpawner(array $argv, string $cwd): Closure
    {
        return static function (array $pass, ?float $deadline) use ($argv, $cwd): Worker {
            $env = getenv();
            $env[OverlayExitGuard::PASS_ENV] = '1';
            // killed on the deadline: a process the restarter would leave behind is not
            $env['PSALM_ALLOW_XDEBUG'] = '1';
            unset(
                $env[OverlayServer::ROLE_ENV],
                $env[OverlayExitGuard::DEADLINE_ENV],
                $env[OverlayExitGuard::GROUP_ENV],
            );
            if ($deadline !== null) {
                // from its start, as long as it takes to start
                $env[OverlayExitGuard::DEADLINE_ENV] = (string) $deadline;
            }
            if (function_exists('posix_setpgid')) {
                // stopped at once with what it starts, by this process or, once this one is gone, by its watchdog
                $env[OverlayExitGuard::GROUP_ENV] = '1';
            }
            $env[OverlayExitGuard::OWNER_ENV] = implode(',', OverlayExitGuard::getOwners());

            return Worker::spawn(self::getPassCommand($argv, $cwd), $cwd, $env, serialize($pass));
        };
    }

    /**
     * This command, to run a pass. The arguments are the operator's, and proc_open() passes them as arguments, not to
     * a shell.
     *
     * @param array<int, string> $argv
     * @return list<string>
     * @psalm-taint-escape shell
     */
    private static function getPassCommand(array $argv, string $cwd): array
    {
        // The restart adds and removes extensions, and the caches are keyed on their functions. The pass doesn't
        // restart, so it starts with the ini file of the restart. A server can outlive the file: temporary files get
        // cleaned up.
        $ini_file = PsalmRestarter::getRestartSettings()['tmpIni'] ?? null;

        return [
            ...OverlayProcess::getPhpCommand(),
            // on Windows, a warning of PHP would be a part of the answer. The restarted process printed it.
            ...($ini_file !== null && is_file($ini_file)
                ? ['-n', '-c', $ini_file, '-d', 'display_startup_errors=0']
                : []),
            Path::makeAbsolute($argv[0] ?? '', $cwd),
            ...self::getAnalysisArguments($argv),
            ...(in_array('--overlay-server', $argv, true) ? ['--threads=1'] : []),
            '--overlays-from=-',
        ];
    }

    /**
     * The arguments of this process that configure the analysis, without those that make the request
     *
     * @param array<int, string> $argv
     * @return list<string>
     * @psalm-pure
     */
    public static function getAnalysisArguments(array $argv): array
    {
        $request_options = ['--overlay', '--overlays-from', '--overlay-timeout', '--output-format', '--overlay-server'];
        if (in_array('--overlay-server', $argv, true)) {
            // how many requests run at once: their passes must not scan on as many cores each, let alone on all
            $request_options = [...$request_options, '--threads', '--scan-threads'];
        }
        $arguments = [];
        $skip_value = false;

        foreach (array_slice($argv, 1) as $argument) {
            if ($skip_value) {
                $skip_value = false;
                continue;
            }

            if ($argument === '--') {
                // no path follows it, and no option would count after it
                break;
            }

            foreach ($request_options as $option) {
                if ($argument === $option) {
                    $skip_value = $option !== '--overlay-server';
                    continue 2;
                }

                if (str_starts_with($argument, $option . '=')) {
                    continue 2;
                }
            }

            $arguments[] = $argument;
        }

        return $arguments;
    }

    /**
     * @param list<IssueArray> $new_issues
     */
    private static function render(ProjectAnalyzer $project_analyzer, array $new_issues): string
    {
        $report_options = $project_analyzer->stdout_report_options;
        if ($report_options === null) {
            return '';
        }

        $issues_data = [];
        foreach ($new_issues as $issue) {
            /** @var array{severity: IssueData::SEVERITY_*, line_from: int, line_to: int, type: string,
             *     message: string, file_name: string, file_path: string, snippet: string, selected_text: string,
             *     from: int, to: int, snippet_from: int, snippet_to: int, column_from: int, column_to: int,
             *     shortcode: int, error_level: int, link: string} $issue */
            $issues_data[$issue['file_path']][] = new IssueData(
                $issue['severity'],
                $issue['line_from'],
                $issue['line_to'],
                $issue['type'],
                $issue['message'],
                $issue['file_name'],
                $issue['file_path'],
                $issue['snippet'],
                $issue['selected_text'],
                $issue['from'],
                $issue['to'],
                $issue['snippet_from'],
                $issue['snippet_to'],
                $issue['column_from'],
                $issue['column_to'],
                $issue['shortcode'],
                $issue['error_level'],
                null,
                null,
                null,
                $issue['link'] !== '' ? $issue['link'] : null,
            );
        }

        return IssueBuffer::getOutput($issues_data, $report_options);
    }

    /**
     * @psalm-pure
     */
    private static function canFork(): bool
    {
        return !defined('PHP_WINDOWS_VERSION_MAJOR')
            && extension_loaded('pcntl')
            && extension_loaded('posix')
            && function_exists('pcntl_fork');
    }

    /**
     * ClassMustBeFinal comes from the pass over the whole project whether unused code is found or not
     *
     * @param array<string, string> $project_files
     */
    private static function reportsClassMustBeFinal(Config $config, array $project_files): bool
    {
        foreach ($project_files as $file) {
            if ($config->getReportingLevelForFile('ClassMustBeFinal', $file) !== Config::REPORT_SUPPRESS) {
                return true;
            }
        }

        return false;
    }

    private static function hasColdCache(Codebase $codebase): bool
    {
        return $codebase->statements_provider->parser_cache_provider?->isCold() === true
            || $codebase->file_storage_provider->cache?->isCold() === true
            || $codebase->classlike_storage_provider->cache?->isCold() === true
            || $codebase->file_reference_provider->cache?->isCold() === true;
    }

    private static function absolute(string $path, string $cwd): string
    {
        return Path::makeAbsolute($path, $cwd);
    }
}
