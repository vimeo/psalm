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
use Psalm\Internal\Overlay\OverlayFailure;
use Psalm\Internal\Overlay\ProjectState;
use Psalm\Internal\Overlay\Protocol;
use Psalm\Internal\Overlay\ReferenceIndex;
use Psalm\Internal\Overlay\Request;
use Psalm\Internal\Overlay\RuntimeDeclarations;
use Psalm\Internal\Overlay\SnapshotServer;
use Psalm\Internal\Overlay\Strategy;
use Psalm\Internal\Overlay\Worker;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\IssueBuffer;
use Psalm\Report;
use Symfony\Component\Filesystem\Path;

use function array_diff;
use function array_map;
use function array_slice;
use function array_values;
use function ceil;
use function count;
use function defined;
use function extension_loaded;
use function fclose;
use function feof;
use function file_get_contents;
use function fmod;
use function fopen;
use function fread;
use function function_exists;
use function fwrite;
use function getenv;
use function getmypid;
use function in_array;
use function ini_get;
use function intdiv;
use function is_file;
use function is_resource;
use function is_string;
use function json_decode;
use function max;
use function memory_get_usage;
use function microtime;
use function min;
use function posix_kill;
use function posix_setpgid;
use function proc_open;
use function rewind;
use function serialize;
use function sort;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function stream_select;
use function strpos;
use function substr;
use function tmpfile;
use function unserialize;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_EOL;
use const SIGKILL;
use const STDERR;
use const STDIN;

/**
 * `psalm --overlay=ORIGINAL=REPLACEMENT` and `psalm --overlays-from=FILE`: the issues the overlays introduce
 *
 * @psalm-import-type IssueArray from IssueDiff
 * @psalm-import-type Removed from RuntimeDeclarations
 * @psalm-type Answer = array{
 *     Strategy::*|null,
 *     array{protocol: int, new_issues: list<IssueArray>, analyzed_files: list<string>, not_checked: list<string>,
 *         not_modelled: list<string>},
 * }
 * @internal
 */
final class OverlayCommand
{
    /** Set for the process that answers a request with fresh runs of the overlays, see Strategy::FRESH */
    public const FRESH_ENV = OverlayExitGuard::FRESH_ENV;

    /** Runs both passes in this process, as on a platform without fork */
    public const NO_FORK_ENV = 'PSALM_OVERLAY_NO_FORK';
    /**
     * @param array<string, mixed> $options
     * @param array<int, string> $argv the arguments of this process
     * @param string $cwd where this process started: relative overlay paths are relative to it
     * @param Closure(): ProjectAnalyzer $rebootstrap
     * @param array<string, array<string, array{o: int, s: array<int, string>}>> $baseline
     */
    public static function run(
        array $options,
        array $argv,
        string $cwd,
        ProjectAnalyzer $project_analyzer,
        Closure $rebootstrap,
        IncludeCollector $include_collector,
        array $baseline,
    ): never {
        try {
            $request = self::readRequest($options, $cwd);

            // from the start of the process, as the caller counts
            $deadline = $request->timeout_ms !== null
                ? OverlayExitGuard::getStartTime() + (float) $request->timeout_ms / 1_000.0
                : null;
            if ($deadline !== null) {
                OverlayExitGuard::setDeadline($deadline);
            }

            $fork = getenv(self::FRESH_ENV) !== '1' && getenv(self::NO_FORK_ENV) !== '1' && self::canFork();
            /** @param Closure(): void $on_scanned */
            $answer = static fn(Closure $on_scanned): array => self::answer(
                self::createEngine($project_analyzer, $rebootstrap, $include_collector, $baseline, $request),
                $request,
                $deadline,
                $argv,
                $cwd,
                $fork,
                $on_scanned,
            );

            [$strategy, $envelope] = $fork
                ? self::runInSnapshotProcess($answer)
                : $answer(static fn() => OverlayExitGuard::setPhase(OverlayFailure::WORKER_FAILED));
        } catch (OverlayFailure $failure) {
            OverlayExitGuard::fail($failure->kind, $failure->getMessage());
        }

        if (getenv(Strategy::DEBUG_ENV) === '1') {
            fwrite(STDERR, Protocol::encode([
                'strategy' => $strategy,
                'analyzed' => count($envelope['analyzed_files']),
            ]) . PHP_EOL);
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
     * The snapshot process of `psalm --overlay-server`, see OverlayServer
     *
     * @param array<int, string> $argv
     * @param string $cwd where the server started: relative overlay paths are relative to it
     * @param Closure(): ProjectAnalyzer $rebootstrap
     * @param array<string, array<string, array{o: int, s: array<int, string>}>> $baseline
     * @param array<string, ?string> $settings see ProjectState
     * @param int $threads how many requests run at once
     */
    public static function serve(
        array $argv,
        string $cwd,
        ProjectAnalyzer $project_analyzer,
        Closure $rebootstrap,
        IncludeCollector $include_collector,
        array $baseline,
        array $settings,
        int $threads,
    ): never {
        try {
            $engine = self::createEngine($project_analyzer, $rebootstrap, $include_collector, $baseline);
        } catch (OverlayFailure $failure) {
            OverlayExitGuard::fail($failure->kind, $failure->getMessage());
        }
        // each pass takes a tenth longer and a fifth less memory: several run at once
        $project_analyzer->getCodebase()->populator->may_share_equal_values = true;
        $engine->project_state = new ProjectState($project_analyzer, $engine->index, $settings);

        $limit = PsalmRestarter::toBytes(ini_get('memory_limit'));
        if ($limit <= 0) {
            // no --memory-limit
            $limit = SnapshotServer::getMachineMemory();
        }
        $snapshot = memory_get_usage(true);
        $max_requests = $limit === null ? $threads : min($threads, SnapshotServer::getMaxRequests($snapshot, $limit));
        if ($max_requests < 1) {
            OverlayExitGuard::fail(OverlayFailure::MEMORY_LIMIT, sprintf(
                'The scanned project takes %d MB: --memory-limit or the memory of the machine, %d MB, is too little'
                    . ' to answer a request',
                intdiv($snapshot, 1_048_576),
                intdiv((int) $limit, 1_048_576),
            ));
        }

        OverlayExitGuard::setPhase(OverlayFailure::WORKER_FAILED);
        $answers = fopen('php://fd/' . OverlayServer::ANSWERS, 'w');
        if ($answers === false) {
            OverlayExitGuard::fail(OverlayFailure::WORKER_FAILED, 'There is no server to answer');
        }
        (new SnapshotServer(
            new OverlayConnection(STDIN, $answers),
            $engine,
            $engine->project_state,
            $cwd,
            $max_requests,
            static fn(Request $request, ?float $deadline, array $removed): array
                => self::startFreshProcess($request, $argv, $cwd, $deadline, $removed),
        ))->run();

        OverlayExitGuard::answered(0);

        exit(0);
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function readRequest(array $options, string $cwd): Request
    {
        if (getenv(self::FRESH_ENV) === '1') {
            // the process that started this one wrote it, see startFreshProcess()
            /** @psalm-taint-escape input */
            $input = self::readStandardInput();

            return Protocol::parseAnalyzeParams(unserialize($input, ['allowed_classes' => false]), $cwd);
        }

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
                $separator = is_string($overlay) ? self::findSeparator($overlay, $cwd) : false;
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
     * Where ORIGINAL ends. Its path can contain equals signs, so at the first one with a file before it. If there is
     * none, at the first one: the failure names what is before it.
     *
     * @return int<0, max>|false
     */
    private static function findSeparator(string $overlay, string $cwd): int|false
    {
        $first = strpos($overlay, '=');

        for ($separator = $first; $separator !== false; $separator = strpos($overlay, '=', $separator + 1)) {
            if (is_file(self::absolute(substr($overlay, 0, $separator), $cwd))) {
                return $separator;
            }
        }

        return $first;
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
     * @param Closure(): ProjectAnalyzer $rebootstrap
     * @param array<string, array<string, array{o: int, s: array<int, string>}>> $baseline
     */
    public static function createEngine(
        ProjectAnalyzer $project_analyzer,
        Closure $rebootstrap,
        IncludeCollector $include_collector,
        array $baseline,
        ?Request $fresh_request = null,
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

        $stale = $index->getStaleReason($project_analyzer->initProjectFiles(), [
            ...array_values($project_analyzer->initExtraFiles()),
            ...array_values($config->getStubFiles()),
            ...array_values($config->getPreloadedStubFiles()),
        ]);
        if ($stale !== null) {
            throw new OverlayFailure(
                OverlayFailure::REFERENCES_STALE,
                'The reference index is out of date (' . $stale . '): run `psalm --record-references` again',
            );
        }

        $fresh = getenv(self::FRESH_ENV) === '1' && $fresh_request !== null;
        if ($fresh) {
            // the process that started this one has scanned the project: what fails from here on is due to the overlays
            OverlayExitGuard::setPhase(OverlayFailure::WORKER_FAILED);
        }
        [$project_files, $taint] = $fresh
            ? Engine::scanSnapshot($project_analyzer, $fresh_request->overlays, RuntimeDeclarations::fromEnvironment())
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

        if (getenv(Strategy::DEBUG_ENV) === '1') {
            $populated = 0;
            foreach (ClassLikeStorageProvider::getAll() as $storage) {
                $populated += $storage->populated ? 1 : 0;
            }
            fwrite(STDERR, Protocol::encode(['populated_after_scan' => $populated]) . PHP_EOL);
        }

        $registry_files = array_map(
            static fn(string $file): string => str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $file),
            $include_collector->getFilteredIncludedFiles(),
        );

        return new Engine(
            $project_analyzer,
            $project_files,
            $index,
            $baseline,
            $registry_files,
            $not_checked,
            $not_modelled,
            $taint,
            $rebootstrap,
        );
    }

    /**
     * @param array<int, string> $argv
     * @param string $cwd see startFreshProcess()
     * @param bool $fork whether the passes run in processes of their own, or in this one
     * @param Closure(): void $on_scanned called when the project is scanned and the request valid
     * @return Answer
     */
    private static function answer(
        Engine $engine,
        Request $request,
        ?float $deadline,
        array $argv,
        string $cwd,
        bool $fork,
        Closure $on_scanned,
    ): array {
        $engine->validate($request);
        $on_scanned();

        if (!$fork) {
            [$strategy, $files, $base_issues, $overlay_issues]
                = $engine->runWithoutFork($request, getenv(self::FRESH_ENV) === '1');
            $envelope = $engine->buildEnvelope($request, $files, $base_issues, $overlay_issues);
        } else {
            $job = self::runJob($engine, $request, $deadline, $argv, $cwd);
            $strategy = $job->strategy;
            $envelope = $job->envelope;

            if ($envelope === null) {
                throw $job->failure ?? new OverlayFailure(OverlayFailure::WORKER_FAILED, 'No answer');
            }
        }

        if ($strategy === Strategy::VISIBILITY && getenv(Strategy::VERIFY_ENV) === '1') {
            self::verify($engine, $request, $envelope, $argv, $cwd, $fork);
        }

        return [$strategy, $envelope];
    }

    /**
     * Scans the project in a process of its own, which runs the pass without the overlays too: this one, which writes
     * the answer, holds no project, and answers for a pass that ends its process.
     *
     * @param Closure(Closure(): void): Answer $answer
     * @return Answer
     */
    private static function runInSnapshotProcess(Closure $answer): array
    {
        $process = Worker::fork(static function (Closure $send) use ($answer): void {
            // a group with the workers it forks, which are stopped with it
            posix_setpgid(0, 0);

            try {
                $send(['answer' => $answer(static fn() => $send(['scanned' => true]))]);
            } catch (OverlayFailure $failure) {
                $send(['error' => $failure->getMessage(), 'kind' => $failure->kind]);
            }
        });
        $stop = static function () use ($process): void {
            posix_kill(-$process->pid, SIGKILL);
            $process->kill();
        };

        OverlayExitGuard::setTeardown($stop);

        // a failure of the scan is one of the project, whatever the request
        $scanned = false;
        while (!isset($process->frames[(int) $scanned]) && !$process->closed) {
            $read = [$process->socket];
            $write = null;
            $except = null;
            @stream_select($read, $write, $except, 1);
            $process->read();

            if (!$scanned && isset($process->frames[0]['scanned'])) {
                $scanned = true;
                OverlayExitGuard::setPhase(OverlayFailure::WORKER_FAILED);
            }
        }

        OverlayExitGuard::setTeardown(null);
        $stop();

        /** @var array{answer: Answer}|array{error: string, kind?: value-of<OverlayFailure::KINDS>} $frame */
        $frame = $process->frames[(int) $scanned]
            ?? ['error' => 'The analysis stopped without an answer (crash or out of memory, see STDERR)'];

        return $frame['answer'] ?? throw new OverlayFailure(
            $frame['kind'] ?? ($scanned ? OverlayFailure::WORKER_FAILED : OverlayFailure::CONFIG),
            $frame['error'],
        );
    }

    /**
     * @param array<int, string> $argv
     * @param string $cwd see startFreshProcess()
     */
    private static function runJob(Engine $engine, Request $request, ?float $deadline, array $argv, string $cwd): Job
    {
        $job = new Job(
            $engine,
            $request,
            $deadline,
            // the snapshot serves this request only: the pass runs on it here, while the worker runs the other one
            static function (array $files, bool $whole_project) use ($engine): ?array {
                // verify() needs the snapshot for a second answer
                if (getenv(Strategy::VERIFY_ENV) === '1') {
                    return null;
                }

                return $engine->analyze($engine->project_analyzer, $files, $whole_project);
            },
            static function (): void {
            },
            static fn(Request $request, ?float $deadline, array $removed): array
                => self::startFreshProcess($request, $argv, $cwd, $deadline, $removed),
        );

        $job->start();

        while (!$job->isDone()) {
            $read = $job->getStreams();
            $write = null;
            $except = null;

            if ($read) {
                $timeout = $deadline !== null ? max(0.0, $deadline - microtime(true)) : 1.0;
                @stream_select($read, $write, $except, (int) $timeout, (int) (fmod($timeout, 1.0) * 1_000_000.0));
            } else {
                usleep(10_000);
            }

            $job->poll();
        }

        return $job;
    }

    /**
     * Psalm in a new process, answering the request with fresh runs of the overlays. It leads a process group.
     *
     * @param array<int, string> $argv
     * @param string $cwd where this process started, which the paths in $argv are relative to
     * @param float|null $deadline when the request times out, a microtime(true)
     * @param Removed $removed see RuntimeDeclarations
     * @return array{resource, resource}
     */
    public static function startFreshProcess(
        Request $request,
        array $argv,
        string $cwd,
        ?float $deadline,
        array $removed,
    ): array {
        $env = getenv();
        $env[self::FRESH_ENV] = '1';
        // killed on the deadline: a process the restarter would leave behind is not
        $env['PSALM_ALLOW_XDEBUG'] = '1';
        unset(
            $env[OverlayExitGuard::DEADLINE_ENV],
            $env[OverlayExitGuard::GROUP_ENV],
            $env[OverlayServer::SNAPSHOT_ENV],
        );
        if ($deadline !== null) {
            // from its start, as long as it takes to start
            $env[OverlayExitGuard::DEADLINE_ENV] = (string) $deadline;
        }
        // stopped at once with what it starts, by this process or, once this one or the one that answers is gone, by
        // its watchdog. It follows both: either can stay a zombie, which looks alive
        $env[OverlayExitGuard::GROUP_ENV] = '1';
        $env[OverlayExitGuard::OWNER_ENV] = OverlayExitGuard::getAnsweringProcess() . ',' . (string) getmypid();
        // it scans the overlays only: what they no longer declare comes from the overlay pass
        $env[RuntimeDeclarations::REMOVED_ENV] = RuntimeDeclarations::encode($removed);

        // serialized, as contents and paths need not be UTF-8. Not through a pipe: the process may stop, or write more
        // than its pipe holds, before it has read a large request
        $input = @tmpfile();
        if ($input === false || @fwrite($input, serialize($request->toParams())) === false || !rewind($input)) {
            throw new OverlayFailure(OverlayFailure::WORKER_FAILED, 'Could not write a request to a temporary file');
        }

        $process = proc_open(
            self::getFreshCommand($argv, $cwd),
            [0 => $input, 1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
            $cwd,
            $env,
        );
        fclose($input);
        if (!is_resource($process) || !isset($pipes[1])) {
            throw new OverlayFailure(OverlayFailure::WORKER_FAILED, 'Could not start a fresh Psalm process');
        }

        return [$process, $pipes[1]];
    }

    /**
     * This command, answering a request from STDIN. The arguments are the operator's, and proc_open() passes them as
     * arguments, not to a shell.
     *
     * @param array<int, string> $argv
     * @return list<string>
     * @psalm-taint-escape shell
     */
    private static function getFreshCommand(array $argv, string $cwd): array
    {
        // The restart adds and removes extensions, and the caches are keyed on their functions. The fresh process
        // doesn't restart, so it starts with the ini file of the restart.
        $ini_file = PsalmRestarter::getRestartSettings()['tmpIni'] ?? null;

        return [
            PHP_BINARY,
            ...($ini_file !== null && is_file($ini_file) ? ['-n', '-c', $ini_file] : []),
            Path::makeAbsolute($argv[0] ?? '', $cwd),
            ...self::getAnalysisArguments($argv),
            '--overlays-from=-',
            '--output-format=json',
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
        $request_options = ['--overlay', '--overlays-from', '--overlay-timeout', '--output-format'];
        $arguments = [];
        $skip_value = false;

        if (in_array('--overlay-server', $argv, true)) {
            // its threads are how many requests run at once: each of them gets one
            $request_options = [...$request_options, '--threads', '--scan-threads'];
            $arguments[] = '--threads=1';
            $argv = array_diff($argv, ['--overlay-server']);
        }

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
                    $skip_value = true;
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
     * The answer the request gets when visibility changes are analysed like any other signature change
     *
     * @param array{new_issues: list<IssueArray>, analyzed_files: list<string>, ...} $envelope
     * @param array<int, string> $argv
     * @param bool $fork whether the passes run in forked processes, or in this one
     */
    private static function verify(
        Engine $engine,
        Request $request,
        array $envelope,
        array $argv,
        string $cwd,
        bool $fork,
    ): void {
        $signature_request = new Request($request->overlays, $request->whole_project, null, Strategy::SIGNATURE);

        if ($fork) {
            $expected_envelope = self::runJob($engine, $signature_request, null, $argv, $cwd)->envelope;
        } else {
            // the snapshot of the first answer is populated
            $engine = $engine->rebuilt();
            [, $files, $base_issues, $overlay_issues] = $engine->runWithoutFork($signature_request, false);
            $expected_envelope = $engine->buildEnvelope($signature_request, $files, $base_issues, $overlay_issues);
        }

        /** @param list<IssueArray> $issues */
        $describe = static fn(array $issues): array => array_map(
            /** @param IssueArray $issue */
            static fn(array $issue): string => $issue['file_name'] . ':' . $issue['line_from'] . ' '
                . $issue['type'] . ' ' . $issue['message'],
            $issues,
        );

        $expected = $expected_envelope !== null ? $describe($expected_envelope['new_issues']) : ['(failed)'];
        $actual = $describe($envelope['new_issues']);
        sort($expected);
        sort($actual);

        fwrite(STDERR, Protocol::encode([
            'verify' => $expected === $actual ? 'same' : 'different',
            'visibility' => $actual,
            'signature' => $expected,
            'visibility_files' => count($envelope['analyzed_files']),
            'signature_files' => $expected_envelope !== null ? count($expected_envelope['analyzed_files']) : null,
        ]) . PHP_EOL);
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
