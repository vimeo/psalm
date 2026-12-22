<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use stdClass;

use function array_column;
use function array_filter;
use function array_slice;
use function extension_loaded;
use function function_exists;
use function getenv;
use function getmypid;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function min;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function realpath;
use function stream_set_blocking;
use function trim;
use function usleep;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_BINARY;
use const SIGKILL;
use const STDERR;
use const STDIN;
use const STDOUT;

/**
 * `psalm --overlay-server`: talks to the client, JSON-RPC 2.0 with one message per line. This command again, the
 * snapshot process, scans the project and answers, see SnapshotServer. It starts anew when the project changed or when
 * it crashed. Loaded before the autoloaders: plain PHP.
 *
 * @internal
 */
final class OverlayServer
{
    /** Set for the snapshot process */
    public const SNAPSHOT_ENV = 'PSALM_OVERLAY_SNAPSHOT';

    /** The descriptor the snapshot process answers on: code of the project can print to STDOUT */
    public const ANSWERS = 3;

    /** How long a client that ended the server can take to read the rest of the answers */
    private const DRAIN_SECONDS = 5.0;

    /** @var resource|null */
    private mixed $process = null;

    private ?OverlayConnection $snapshot = null;

    /** Whether the snapshot process answered anything: a failure before is a failure to start */
    private bool $answered = false;

    /** @var array{string, string}|null the kind and the message of the failure to start */
    private ?array $failure = null;

    /**
     * By an id of its own, as a client may use one again: a late answer to the request that had it is not the answer
     * to the one that has it now
     *
     * @var array<int, array{id: int|string, deadline: float|null}>
     */
    private array $in_flight = [];

    private int $last_id = 0;

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     */
    private function __construct(
        private readonly OverlayConnection $client,
        private readonly array $command,
        private readonly array $env,
    ) {
    }

    /**
     * @param array<int, string> $argv
     */
    public static function run(array $argv): never
    {
        if (!extension_loaded('pcntl') || !extension_loaded('posix') || !function_exists('pcntl_fork')) {
            OverlayExitGuard::fail('unsupported', '--overlay-server needs pcntl and posix (Linux or macOS)');
        }

        $env = getenv();
        $env[self::SNAPSHOT_ENV] = '1';
        $env[OverlayExitGuard::GROUP_ENV] = '1';
        $env[OverlayExitGuard::OWNER_ENV] = (string) getmypid();

        $server = new self(new OverlayConnection(STDIN, STDOUT), self::getSnapshotCommand($argv), $env);
        // a signal ends it like a failure, which is no answer to a request
        OverlayExitGuard::leaveOutput();
        OverlayExitGuard::setTeardown($server->close(...));
        $server->serve();
    }

    /**
     * This command. The arguments are the operator's, and proc_open() passes them as arguments, not to a shell.
     *
     * @param array<int, string> $argv
     * @return list<string>
     * @psalm-taint-escape shell
     */
    private static function getSnapshotCommand(array $argv): array
    {
        return [PHP_BINARY, (string) realpath($argv[0] ?? ''), ...array_slice($argv, 1)];
    }

    private function serve(): never
    {
        // it scans the project before the first request
        $this->startSnapshot();

        while (true) {
            $deadlines = array_filter(array_column($this->in_flight, 'deadline'));
            OverlayConnection::wait(
                $this->snapshot === null ? [$this->client] : [$this->client, $this->snapshot],
                [],
                $deadlines ? min($deadlines) : null,
            );

            $lines = $this->client->receive();
            if ($lines === null || !$this->client->flush()) {
                $this->finish();
            }
            foreach ($lines as $line) {
                if (trim($line) !== '') {
                    $this->onRequest($line);
                }
            }

            if ($this->snapshot !== null) {
                // once it is gone, what it wrote before can still be read
                $this->snapshot->flush();
                $lines = $this->snapshot->receive();
                foreach ($lines ?? [] as $line) {
                    $this->onAnswer($line);
                }
                if ($lines === null) {
                    $this->onSnapshotFailed('worker_failed', 'The snapshot process stopped, see STDERR');
                }
            }

            foreach ($this->in_flight as $id => ['deadline' => $deadline]) {
                if ($deadline !== null && $deadline <= microtime(true)) {
                    $this->abandon($id, 'timeout', 'The request did not finish in time');
                }
            }
        }
    }

    private function onRequest(string $line): void
    {
        $message = json_decode($line, true);
        $id = is_array($message) ? $message['id'] ?? null : null;
        if (!is_array($message) || !is_string($message['method'] ?? null)
            || (!is_int($id) && !is_string($id) && $id !== null)
        ) {
            $this->sendError(null, 'invalid_request', 'Not a JSON-RPC request');

            return;
        }
        $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];

        if ($message['method'] === '$/cancel') {
            foreach ($this->in_flight as $own_id => ['id' => $other]) {
                if ($other === ($params['id'] ?? null)) {
                    $this->abandon($own_id, 'cancelled', 'The request was cancelled');
                }
            }

            return;
        }

        if ($message['method'] === 'shutdown') {
            $this->failRequests('cancelled', 'The server shut down');
            $this->client->send(self::encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()]));
            $this->finish();
        }

        if ($message['method'] === 'projectChanged') {
            // what the snapshot process answers from here on would be about the project as it was
            $this->stopSnapshot();
            $this->failRequests('project_changed', 'The project changed: send the request again');
            $this->failure = null;
        }

        if ($this->failure === null && $this->snapshot === null) {
            $this->startSnapshot();
        }

        if ($id === null) {
            return;
        }

        if ($this->failure !== null) {
            $this->sendError($id, ...$this->failure);

            return;
        }

        /** @var mixed $timeout */
        $timeout = $params['timeout_ms'] ?? null;
        $this->in_flight[++$this->last_id] = [
            'id' => $id,
            // from now, wherever the request waits
            'deadline' => is_int($timeout) && $timeout > 0 ? microtime(true) + (float) $timeout / 1_000.0 : null,
        ];
        $this->snapshot?->send(self::encode([...$message, 'id' => $this->last_id]));
    }

    private function onAnswer(string $line): void
    {
        /** @var object{id: int|null, error?: object{message: string, data: object{kind: string}}}|null $answer */
        $answer = json_decode($line);

        if ($answer === null) {
            // a crash cut it off
            return;
        }

        if ($answer->id === null) {
            // see OverlayExitGuard::report()
            $this->onSnapshotFailed(
                $answer->error->data->kind ?? 'worker_failed',
                $answer->error->message ?? 'The snapshot process failed',
            );

            return;
        }

        $this->answered = true;

        // not one that was cancelled or timed out
        if (isset($this->in_flight[$answer->id])) {
            $id = $this->in_flight[$answer->id]['id'];
            unset($this->in_flight[$answer->id]);
            $this->client->send(self::encode(['id' => $id] + (array) $answer));
        }
    }

    private function onSnapshotFailed(string $kind, string $message): void
    {
        $this->stopSnapshot();
        $this->failRequests($kind, $message);
        if (!$this->answered) {
            // it would fail the same way until the project changes
            $this->failure = [$kind, $message];
        }
    }

    /**
     * Answers a request with a failure, and stops the work on it
     */
    private function abandon(int $id, string $kind, string $message): void
    {
        $this->sendError($this->in_flight[$id]['id'] ?? null, $kind, $message);
        unset($this->in_flight[$id]);
        $this->snapshot?->send(self::encode(['method' => '$/cancel', 'id' => $id]));
    }

    private function failRequests(string $kind, string $message): void
    {
        foreach ($this->in_flight as ['id' => $id]) {
            $this->sendError($id, $kind, $message);
        }
        $this->in_flight = [];
    }

    private function startSnapshot(): void
    {
        $process = proc_open(
            $this->command,
            [0 => ['pipe', 'r'], 1 => STDERR, 2 => STDERR, self::ANSWERS => ['pipe', 'w']],
            $pipes,
            null,
            $this->env,
        );
        if (!is_resource($process) || !isset($pipes[0], $pipes[self::ANSWERS])) {
            OverlayExitGuard::fail('worker_failed', 'Could not start the snapshot process');
        }

        $this->process = $process;
        $this->snapshot = new OverlayConnection($pipes[self::ANSWERS], $pipes[0]);
        $this->answered = false;
    }

    private function stopSnapshot(): void
    {
        $process = $this->process;
        $this->process = null;
        $this->snapshot = null;
        if ($process === null) {
            return;
        }

        $status = proc_get_status($process);
        if ($status['running']) {
            // with the process it restarts into and the passes, if it has made its process group by now
            posix_kill($status['pid'], SIGKILL);
            posix_kill(-$status['pid'], SIGKILL);
        }
        proc_close($process);
    }

    private function close(): void
    {
        $this->stopSnapshot();

        // the terminal, if it is one, stays as it was
        stream_set_blocking(STDIN, true);
        stream_set_blocking(STDOUT, true);
    }

    private function finish(): never
    {
        $this->stopSnapshot();

        $give_up = microtime(true) + self::DRAIN_SECONDS;
        while ($this->client->flush() && !$this->client->isFlushed() && microtime(true) < $give_up) {
            usleep(1_000);
        }

        $this->close();
        OverlayExitGuard::answered(0);

        exit(0);
    }

    private function sendError(int|string|null $id, string $kind, string $message): void
    {
        $this->client->send(self::encodeError($id, $kind, $message));
    }

    /**
     * @psalm-pure
     */
    public static function encodeError(int|string|null $id, string $kind, string $message): string
    {
        return self::encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => [
            'code' => $kind === 'invalid_request' ? -32_600 : -32_000,
            'message' => $message,
            'data' => ['kind' => $kind],
        ]]);
    }

    /**
     * @param array<array-key, mixed> $message
     * @psalm-pure
     */
    public static function encode(array $message): string
    {
        return json_encode(
            $message,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
    }
}
