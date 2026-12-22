<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use Closure;
use Psalm\Internal\ErrorHandler;

use function array_map;
use function ceil;
use function error_get_last;
use function explode;
use function fclose;
use function function_exists;
use function fwrite;
use function getenv;
use function getmypid;
use function ini_set;
use function intval;
use function is_numeric;
use function is_string;
use function json_encode;
use function microtime;
use function pack;
use function pcntl_async_signals;
use function pcntl_fork;
use function pcntl_signal;
use function pcntl_waitpid;
use function posix_getppid;
use function posix_kill;
use function posix_setpgid;
use function putenv;
use function register_shutdown_function;
use function serialize;
use function set_time_limit;
use function str_contains;
use function str_starts_with;
use function stream_get_meta_data;
use function stream_set_blocking;
use function strlen;
use function substr;
use function usleep;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_EOL;
use const SIGALRM;
use const SIGINT;
use const SIGKILL;
use const SIGTERM;
use const SIG_IGN;
use const STDERR;
use const STDIN;
use const STDOUT;

/**
 * In overlay mode an exit status says "no new error" (0) or "new errors" (2). Everything else Psalm can end with
 * (a config error, an exit(1) anywhere, an uncaught exception, a fatal error, a time limit) must not look like a
 * result to a caller that counts 1..100 as a kill: it ends with 255. Loaded before the autoloaders, so that it
 * covers the config load.
 *
 * @internal
 */
final class OverlayExitGuard
{
    /**
     * What configures the analysis and its output, as the run that recorded the references could be given it. The rest
     * is another mode, writes files, or acts after the analysis, which overlay mode never reaches: it is rejected
     * rather than ignored.
     */
    private const ALLOWED_OPTIONS = [
        'overlay' => true,
        'overlays-from' => true,
        'overlay-timeout' => true,
        'overlay-server' => true,
        'c' => true,
        'config' => true,
        'r' => true,
        'root' => true,
        'plugin' => true,
        'php-version' => true,
        'error-level' => true,
        'use-baseline' => true,
        'ignore-baseline' => true,
        'taint-analysis' => true,
        'security-analysis' => true,
        'track-tainted-input' => true,
        'no-taint-analysis' => true,
        'find-dead-code' => true,
        'find-unused-code' => true,
        'find-unused-variables' => true,
        'find-unused-psalm-suppress' => true,
        'threads' => true,
        'scan-threads' => true,
        'memory-limit' => true,
        'disable-extension' => true,
        'force-jit' => true,
        'use-ini-defaults' => true,
        'output-format' => true,
        'pretty-print' => true,
        'm' => true,
        'monochrome' => true,
        'show-info' => true,
        'show-snippet' => true,
        'no-suggestions' => true,
        'no-progress' => true,
        'long-progress' => true,
        'no-diff' => true,
        'no-file-cache' => true,
        'no-reflection-cache' => true,
        'debug' => true,
        'debug-by-line' => true,
        'debug-emitted-issues' => true,
    ];
    private const OVERLAY_OPTIONS = ['--overlay', '--overlays-from', '--overlay-server', '--overlay-timeout'];

    /**
     * Of the answers. 0 while overlay analysis is experimental: they may change without another number. It is here, as
     * no autoloader is registered yet when some runs fail.
     */
    public const PROTOCOL_VERSION = 0;

    /** Set for a process that runs one pass of a request for the process that started it, see Worker::spawn() */
    public const PASS_ENV = 'PSALM_OVERLAY_PASS';

    /** The absolute deadline (a microtime(true)) of a run, for the processes it starts */
    public const DEADLINE_ENV = 'PSALM_OVERLAY_DEADLINE';

    /** Set for a process that leads a process group, which the process that started it stops at once */
    public const GROUP_ENV = 'PSALM_OVERLAY_GROUP';

    /** The processes a process group works for, separated by commas: when one of them is gone, so is the group */
    public const OWNER_ENV = 'PSALM_OVERLAY_OWNER';

    /** The time the first process of a one-shot run started, for the processes it starts */
    private const STARTED_ENV = 'PSALM_OVERLAY_STARTED';

    private const TIMEOUT_MESSAGE = 'The request did not finish in time';

    /** Seconds between two looks of the watchdog at the processes it follows */
    private const WATCH_INTERVAL = 0.1;

    /** Seconds after the deadline, or a signal, when a process that waits where PHP handles none is killed */
    public const KILL_DELAY = 1.0;

    private static ?int $pid = null;

    /** What the process ends with once it has answered or failed, whatever runs after that */
    private static ?int $exit_code = null;

    /** Ends the process with $exit_code when PHP destructs it */
    private static ?self $status = null;

    private static bool $json = false;

    /** The kind of failure an unexpected exit is: what Psalm was doing */
    private static string $phase = 'config';

    private static float $started = 0.0;

    private static ?float $deadline = null;

    /** The process that interrupts this one at the deadline, and stops its group when an owner is gone */
    private static ?int $watchdog = null;

    /** @var list<int> the processes this one works for: it stops with what it started when one of them is gone */
    private static array $owners = [];

    /** @var (Closure(array<string, mixed>): void)|null see reportTo() */
    private static ?Closure $send = null;

    private static bool $leads_group = false;

    /** @var (Closure(): void)|null */
    private static ?Closure $teardown = null;

    private static ?string $explanation = null;

    /**
     * @psalm-mutation-free
     */
    private function __construct(private readonly bool $is_last)
    {
    }

    /**
     * PHP destructs what is left after the shutdown functions, even if one of them ended the process with an exit code
     * of its own. An object that a destructor creates comes after all others, so what they clean up is gone. A
     * destructor of the project that calls exit() still wins: PHP then skips the remaining ones.
     */
    public function __destruct()
    {
        if (!$this->is_last) {
            self::$status = new self(true);

            return;
        }

        exit((int) self::$exit_code);
    }

    /**
     * @param array<int, string> $argv
     * @return bool whether the command runs in overlay mode
     */
    public static function installIfRequested(array $argv): bool
    {
        $overlay = false;
        $server = false;
        $timeout = null;
        foreach ($argv as $i => $arg) {
            if ($arg === '--') {
                // paths follow, whatever they look like
                break;
            }

            foreach (self::OVERLAY_OPTIONS as $option) {
                if ($arg === $option || str_starts_with($arg, $option . '=')) {
                    $overlay = true;
                }
            }

            if ($arg === '--overlay-server') {
                $server = true;
            } elseif (str_starts_with($arg, '--overlay-timeout=')) {
                $timeout = substr($arg, 18);
            } elseif ($arg === '--overlay-timeout') {
                $timeout = $argv[$i + 1] ?? null;
            }

            if ($arg === '--output-format=json' || ($arg === '--output-format' && ($argv[$i + 1] ?? '') === 'json')) {
                self::$json = true;
            }
        }

        if (!$overlay) {
            return false;
        }

        $pid = getmypid();
        self::$pid = $pid === false ? null : $pid;
        register_shutdown_function(self::onShutdown(...));

        if (self::canHandleSignals()) {
            // proc_close() returns the number of the signal that ended a process: Ctrl-C would read as new errors
            pcntl_async_signals(true);
            foreach ([SIGINT, SIGTERM, SIGALRM] as $signal) {
                // the call they interrupt is not started again: a full pipe would block it once more
                pcntl_signal($signal, self::onSignal(...), false);
            }
        }

        if (getenv(self::GROUP_ENV) === '1') {
            // with the process Psalm restarts into and its workers, so that the process that started it can stop
            // them all at once; they stay in it
            putenv(self::GROUP_ENV);
            self::$leads_group = posix_setpgid(0, 0);
            if (!self::$leads_group) {
                @fwrite(STDERR, 'The overlay process could not start a process group of its own' . PHP_EOL);
            }
        }

        // a process that another one started: it stops with the processes it works for
        $owners = getenv(self::OWNER_ENV);
        if (is_string($owners) && $owners !== '' && self::canWatch()) {
            self::$owners = array_map(intval(...), explode(',', $owners));
            self::startWatchdog();
        }

        if ($server) {
            // each request has a deadline of its own
            return true;
        }

        $started = getenv(self::STARTED_ENV);
        self::$started = is_string($started) && is_numeric($started) ? (float) $started : microtime(true);
        // the process Psalm restarts into, and those that run a pass, keep the time this one started
        putenv(self::STARTED_ENV . '=' . (string) self::$started);

        // a process that runs a pass gets the deadline of the request
        $inherited = getenv(self::DEADLINE_ENV);
        if (is_string($inherited) && is_numeric($inherited)) {
            self::setDeadline((float) $inherited);
        }

        if (is_string($timeout) && is_numeric($timeout) && (float) $timeout > 0) {
            self::setDeadline(self::$started + (float) $timeout);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function rejectOptions(array $options): void
    {
        if (isset($options['overlay-server']) && (isset($options['overlay']) || isset($options['overlays-from']))) {
            self::fail('invalid_request', '--overlay-server takes its overlays as requests');
        }

        if (isset($options['overlay-server']) && isset($options['overlay-timeout'])) {
            self::fail('invalid_request', '--overlay-server takes a "timeout_ms" with each request');
        }

        if (isset($options['overlay']) && isset($options['overlays-from'])) {
            self::fail('invalid_request', '--overlay and --overlays-from exclude each other');
        }

        if (!isset($options['overlay']) && !isset($options['overlays-from']) && !isset($options['overlay-server'])) {
            self::fail('invalid_request', 'No overlay given: use --overlay or --overlays-from');
        }

        foreach ($options as $option => $_) {
            if (!isset(self::ALLOWED_OPTIONS[$option])) {
                self::fail(
                    'invalid_request',
                    (strlen((string) $option) === 1 ? '-' : '--') . $option . ' cannot be used with overlays',
                );
            }
        }

        $timeout = $options['overlay-timeout'] ?? null;
        if ($timeout !== null && (!is_string($timeout) || !is_numeric($timeout) || (float) $timeout <= 0)) {
            self::fail('invalid_request', '--overlay-timeout expects a number of seconds');
        }
    }

    public static function setPhase(string $kind): void
    {
        self::$phase = $kind;
    }

    /**
     * In a forked process: why it stops goes to the one it was forked from
     *
     * @param Closure(array<string, mixed>): void $send
     */
    public static function reportTo(Closure $send): void
    {
        self::$owners = self::getOwners();
        self::$pid = (int) getmypid();
        self::$send = $send;
        // those of the process it was forked from, which stops this one
        self::$watchdog = null;
        self::$teardown = null;
    }

    /**
     * The processes that one started by this one works for. Each can stay a zombie, which looks alive.
     *
     * @return list<int>
     */
    public static function getOwners(): array
    {
        return [...self::$owners, (int) self::$pid];
    }

    /**
     * Ends the process with a timeout at the deadline (a microtime(true)), from wherever it is then. An earlier
     * deadline stays. The processes this one starts get it too.
     */
    public static function setDeadline(float $deadline): void
    {
        if (self::$deadline !== null && self::$deadline <= $deadline) {
            return;
        }

        self::$deadline = $deadline;
        putenv(self::DEADLINE_ENV . '=' . (string) $deadline);

        $remaining = $deadline - microtime(true);
        if ($remaining <= 0.0) {
            self::fail('timeout', self::TIMEOUT_MESSAGE);
        }

        if (!self::canWatch()) {
            // without pcntl (Windows), where the time limit counts wall-clock time
            set_time_limit((int) ceil($remaining));

            return;
        }

        self::startWatchdog();
    }

    /**
     * Writes the answer and ends the process. The deadline counts until all of it is written: the caller may not read
     * it.
     */
    public static function answer(string $answer, int $exit_code): never
    {
        // without the watchdog, PHP's time limit stops a run only at the next whole second
        if (self::$deadline !== null && microtime(true) >= self::$deadline) {
            self::fail('timeout', self::TIMEOUT_MESSAGE);
        }

        self::leaveOutput();

        if (!OverlayProcess::write(STDOUT, $answer)) {
            self::fail('worker_failed', 'The answer could not be written');
        }

        self::answered($exit_code);

        exit($exit_code);
    }

    /**
     * What the process that started a stopped process answers, or a stopped process that can still answer
     */
    public static function failBySignal(int $signal): never
    {
        if (self::$deadline !== null && microtime(true) >= self::$deadline) {
            self::fail('timeout', self::TIMEOUT_MESSAGE);
        }

        self::fail('worker_failed', 'Psalm was stopped by signal ' . $signal);
    }

    /**
     * From here on, only the exit status and STDERR tell a failure: something is written already, or may be
     */
    public static function leaveOutput(): void
    {
        self::$json = false;
    }

    private static function onSignal(int $signal): void
    {
        if ((int) getmypid() !== self::$pid) {
            // a worker forked from this process, which answers nobody
            posix_kill((int) getmypid(), SIGKILL);
        }

        // the watchdog may have sent one before it was stopped
        if (self::$exit_code === null) {
            self::failBySignal($signal);
        }
    }

    /**
     * @psalm-pure
     */
    private static function canWatch(): bool
    {
        return function_exists('pcntl_fork') && self::canHandleSignals();
    }

    /**
     * @psalm-pure
     */
    public static function canHandleSignals(): bool
    {
        return function_exists('pcntl_async_signals') && function_exists('posix_kill');
    }

    /**
     * A process of its own, as alarms count whole seconds, that holds none of the output. It interrupts this process
     * at the deadline, and kills it if that does not end it. Once the process that started this one is gone, it kills
     * this one, with the process group it started: a shell may have made it the leader of a pipeline, too. The workers
     * of a process stop when it is gone.
     */
    private static function startWatchdog(): void
    {
        self::stopWatchdog();

        $parent = (int) getmypid();
        $group = self::$leads_group ? $parent : null;
        $deadline = self::$deadline;
        $owners = self::$owners;

        $watchdog = pcntl_fork();
        if ($watchdog === 0) {
            fclose(STDIN);
            fclose(STDOUT);
            fclose(STDERR);
            // Ctrl-C goes to it as well: it is needed until this process ends
            pcntl_signal(SIGINT, SIG_IGN);
            pcntl_signal(SIGTERM, SIG_IGN);
            $interrupted = false;

            while (posix_getppid() === $parent) {
                $now = microtime(true);
                $kill = $deadline !== null && $now >= $deadline + self::KILL_DELAY;
                foreach ($owners as $owner) {
                    $kill = $kill || !posix_kill($owner, 0);
                }

                if ($kill) {
                    posix_kill($parent, SIGKILL);
                    break;
                }

                if (!$interrupted && $deadline !== null && $now >= $deadline) {
                    posix_kill($parent, SIGALRM);
                    $interrupted = true;
                }

                usleep((int) (self::WATCH_INTERVAL * 1_000_000.0));
            }

            if ($group !== null) {
                posix_kill(-$group, SIGKILL);
            }

            posix_kill((int) getmypid(), SIGKILL);
        }

        self::$watchdog = $watchdog > 0 ? $watchdog : null;
    }

    /**
     * When the process started, or the process that restarted into it
     */
    public static function getStartTime(): float
    {
        return self::$started;
    }

    public static function isInstalled(): bool
    {
        return self::$pid !== null;
    }

    /**
     * The process has answered, or another one answers for it: the deadline no longer interrupts it
     *
     * @param int $exit_code what the process ends with
     */
    public static function answered(int $exit_code): void
    {
        self::$exit_code = $exit_code;
        self::stopWatchdog();
    }

    /**
     * What stops the processes this one started, when it ends early
     *
     * @param (Closure(): void)|null $teardown
     */
    public static function setTeardown(?Closure $teardown): void
    {
        self::$teardown = $teardown;
    }

    /**
     * Why the process is about to stop, for an exit that does not say
     */
    public static function explain(string $message): void
    {
        self::$explanation = $message;
    }

    public static function fail(string $kind, string $message): never
    {
        self::$exit_code = 255;

        $teardown = self::$teardown;
        self::$teardown = null;
        if ($teardown !== null && getmypid() === self::$pid) {
            $teardown();
        }

        self::report($kind, $message);
        // which would add that the code of the project ended the process, and wait until that is read
        ErrorHandler::forgetProjectCode();

        exit(255);
    }

    private static function onShutdown(): void
    {
        if (self::$pid === null || getmypid() !== self::$pid) {
            return;
        }

        self::stopWatchdog();

        if (self::$exit_code !== null) {
            self::$status = new self(false);

            return;
        }

        // a process that used up its memory has none left for the answer
        @ini_set('memory_limit', '-1');

        $error = error_get_last();
        $message = self::$explanation
            ?? $error['message']
            ?? 'Psalm stopped before it answered, see the messages above';
        $kind = match (true) {
            str_contains($message, 'Maximum execution time') => 'timeout',
            str_contains($message, 'Allowed memory size') => 'memory_limit',
            default => self::$phase,
        };

        self::report($kind, $message);

        exit(255);
    }

    private static function stopWatchdog(): void
    {
        if (self::$watchdog === null || self::$pid === null || getmypid() !== self::$pid) {
            return;
        }

        posix_kill(self::$watchdog, SIGKILL);
        pcntl_waitpid(self::$watchdog, $status);
        self::$watchdog = null;
    }

    private static function report(string $kind, string $message): void
    {
        if (self::$send !== null && getmypid() === self::$pid) {
            (self::$send)(['error' => $message, 'kind' => $kind]);

            return;
        }

        self::writeWithoutWaiting(STDERR, 'Overlay analysis failed (' . $kind . '): ' . $message . PHP_EOL);

        if (getenv(self::PASS_ENV) === '1') {
            // a frame, see Worker::send()
            $frame = serialize(['error' => $message, 'kind' => $kind]);
            @fwrite(OverlayProcess::getAnswers(), pack('N', strlen($frame)) . $frame);

            return;
        }

        if (getenv(OverlayServer::ROLE_ENV) === OverlayServer::ROLE_SNAPSHOT) {
            // what the supervisor answers in its place
            @fwrite(OverlayProcess::getAnswers(), json_encode(
                ['jsonrpc' => '2.0', 'method' => OverlayServer::SNAPSHOT_FAILED, 'params' => [
                    'kind' => $kind,
                    'message' => $message,
                ]],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            ) . "\n");

            return;
        }

        if (self::$json) {
            // a message that is not valid UTF-8 is still an answer
            self::writeWithoutWaiting(STDOUT, json_encode(
                ['protocol' => self::PROTOCOL_VERSION, 'error' => ['kind' => $kind, 'message' => $message]],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            ) . "\n");
        }
    }

    /**
     * The output may be what failed: closed, or full because nobody reads it
     *
     * @param resource $stream
     */
    private static function writeWithoutWaiting(mixed $stream, string $text): void
    {
        $is_blocking = stream_get_meta_data($stream)['blocked'] ?? true;
        stream_set_blocking($stream, false);
        @fwrite($stream, $text);
        // other processes may have it too, like the shell its terminal
        stream_set_blocking($stream, $is_blocking);
    }
}
