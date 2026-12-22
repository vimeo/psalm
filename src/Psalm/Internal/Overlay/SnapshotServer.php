<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Closure;
use Fidry\CpuCoreCounter\Executor\ProcOpenExecutor;
use Psalm\Internal\Cli\OverlayConnection;
use Psalm\Internal\Cli\OverlayServer;
use stdClass;

use function array_filter;
use function array_key_first;
use function count;
use function file_get_contents;
use function hash;
use function implode;
use function intdiv;
use function json_decode;
use function max;
use function microtime;
use function min;
use function preg_match;
use function serialize;
use function strlen;
use function unserialize;

use const JSON_THROW_ON_ERROR;
use const PHP_OS_FAMILY;
use const PSALM_VERSION;

/**
 * The snapshot process of `psalm --overlay-server`: answers what OverlayServer sends, several requests at once. Their
 * passes run in other processes, see Job, so the snapshot serves them all.
 *
 * @psalm-import-type IssueArray from IssueDiff
 * @psalm-import-type Removed from RuntimeDeclarations
 * @internal
 */
final class SnapshotServer
{
    /** For the issues of the passes without the overlays, which requests about the same files share */
    private const MEMO_BYTES = 256 * 1024 * 1024;

    /** The memory of a request, in snapshots: a pass was measured to take 1.0 to 1.8, and there are two */
    private const SNAPSHOTS_PER_REQUEST = 4;

    /** @var array<int, Job> by the id of the request */
    private array $running = [];

    /** @var array<int, Request> */
    private array $waiting = [];

    /** @var array<string, string> the serialized issues */
    private array $memo = [];

    private int $memo_bytes = 0;

    /**
     * @param string $cwd what the paths of the overlays are relative to
     * @param int $max_requests how many run at once
     * @param Closure(Request, ?float, Removed): array{resource, resource} $start_fresh see Job
     */
    public function __construct(
        private readonly OverlayConnection $connection,
        private readonly Engine $engine,
        private readonly ProjectState $project,
        private readonly string $cwd,
        private readonly int $max_requests,
        private readonly Closure $start_fresh,
    ) {
    }

    /**
     * How many requests fit in the memory at once, with the snapshot
     *
     * @param int $snapshot bytes
     * @param int $limit bytes
     * @psalm-pure
     */
    public static function getMaxRequests(int $snapshot, int $limit): int
    {
        return max(0, intdiv($limit - self::MEMO_BYTES - $snapshot, self::SNAPSHOTS_PER_REQUEST * $snapshot));
    }

    /**
     * @return int|null the bytes this machine has, or the container this process runs in; null if it is not known
     */
    public static function getMachineMemory(): ?int
    {
        $machine = preg_match('/^MemTotal:\s+(\d+) kB/m', (string) @file_get_contents('/proc/meminfo'), $matches)
            ? (int) $matches[1] * 1_024
            : 0;
        if (PHP_OS_FAMILY === 'Darwin') {
            $machine = (int) ((new ProcOpenExecutor())->execute('/usr/sbin/sysctl -n hw.memsize')[0] ?? '');
        }

        // 0 is a file that is not there, or that says "max"
        $limits = array_filter([$machine, (int) @file_get_contents('/sys/fs/cgroup/memory.max')]);

        return $limits ? min($limits) : null;
    }

    /**
     * Until OverlayServer is gone
     */
    public function run(): void
    {
        while (true) {
            $streams = [];
            foreach ($this->running as $job) {
                $streams = [...$streams, ...$job->getStreams()];
            }
            // the stream of a process that was killed can stay open, see Worker::read()
            OverlayConnection::wait([$this->connection], $streams, $this->running ? microtime(true) + 1.0 : null);

            $lines = $this->connection->receive();
            if ($lines === null || !$this->connection->flush()) {
                return;
            }
            foreach ($lines as $line) {
                $this->handle($line);
            }

            foreach ($this->running as $id => $job) {
                $this->advance($id, $job, $job->poll(...));
            }

            while ($this->waiting && count($this->running) < $this->max_requests) {
                $id = array_key_first($this->waiting);
                $job = new Job(
                    $this->engine,
                    $this->waiting[$id],
                    null,
                    $this->getMemo(...),
                    $this->setMemo(...),
                    $this->start_fresh,
                );
                unset($this->waiting[$id]);
                $this->running[$id] = $job;
                $this->advance($id, $job, $job->start(...));
            }
        }
    }

    /**
     * @param Closure(): void $step
     */
    private function advance(int $id, Job $job, Closure $step): void
    {
        try {
            $step();
        } catch (OverlayFailure $failure) {
            // it could not start a process
            $job->fail($failure);
        }

        if ($job->isDone()) {
            unset($this->running[$id]);
            $this->answer($id, $job->failure ?? $job->envelope ?? []);
        }
    }

    private function handle(string $line): void
    {
        /** @var array{id: int, method: string, params?: mixed} $message */
        $message = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $id = $message['id'];

        switch ($message['method']) {
            case 'initialize':
                $this->answer($id, [
                    'protocol' => Protocol::VERSION,
                    'psalm_version' => PSALM_VERSION,
                    'identity' => $this->project->identity,
                ]);
                break;

            case 'projectChanged':
                // OverlayServer started this process for it
                $this->answer($id, new stdClass());
                break;

            case 'analyze':
                try {
                    $request = Protocol::parseAnalyzeParams($message['params'] ?? null, $this->cwd);
                    $this->engine->validate($request);
                    // without its timeout: OverlayServer cancels it at the deadline
                    $this->waiting[$id] = new Request($request->overlays, $request->whole_project);
                } catch (OverlayFailure $failure) {
                    // it can be about what changed since the scan
                    $this->answer($id, $this->project->getChange() ?? $failure);
                }
                break;

            case '$/cancel':
                // answered already
                if (isset($this->running[$id])) {
                    $this->running[$id]->fail(new OverlayFailure(OverlayFailure::CANCELLED, 'Cancelled'));
                }
                unset($this->running[$id], $this->waiting[$id]);
                break;

            default:
                $this->answer($id, new OverlayFailure(
                    OverlayFailure::INVALID_REQUEST,
                    'There is no method ' . $message['method'],
                ));
        }
    }

    private function answer(int $id, array|stdClass|OverlayFailure $answer): void
    {
        $this->connection->send(
            $answer instanceof OverlayFailure
                ? OverlayServer::encodeError($id, $answer->kind, $answer->getMessage())
                : OverlayServer::encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $answer]),
        );
    }

    /**
     * @param list<string> $files
     * @return list<IssueArray>|null
     */
    private function getMemo(array $files, bool $whole_project): ?array
    {
        $issues = $this->memo[self::getMemoKey($files, $whole_project)] ?? null;

        /** @var list<IssueArray>|null */
        return $issues === null ? null : unserialize($issues, ['allowed_classes' => false]);
    }

    /**
     * @param list<string> $files
     * @param list<IssueArray> $issues
     */
    private function setMemo(array $files, bool $whole_project, array $issues): void
    {
        $key = self::getMemoKey($files, $whole_project);
        if (isset($this->memo[$key])) {
            return;
        }

        $serialized = serialize($issues);
        if ($this->memo_bytes + strlen($serialized) > self::MEMO_BYTES) {
            $this->memo = [];
            $this->memo_bytes = 0;
        }
        $this->memo[$key] = $serialized;
        $this->memo_bytes += strlen($serialized);
    }

    /**
     * @param list<string> $files
     * @psalm-pure
     */
    private static function getMemoKey(array $files, bool $whole_project): string
    {
        return hash('xxh128', ($whole_project ? '1' : '0') . implode("\0", $files));
    }
}
