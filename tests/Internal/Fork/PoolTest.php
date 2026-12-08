<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\DeferredFuture;
use Amp\Parallel\Worker\TaskFailureException;
use Amp\TimeoutCancellation;
use Override;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Fork\Pool;
use Psalm\Internal\Fork\TaskCrashedException;
use Psalm\Progress\VoidProgress;
use Psalm\Tests\TestConfig;
use Revolt\EventLoop;
use Revolt\EventLoop\Driver\StreamSelectDriver;
use RuntimeException;

use function Amp\async;
use function Amp\delay;
use function array_fill;
use function array_keys;
use function extension_loaded;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function posix_kill;
use function sort;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const PHP_EOL;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

final class PoolTest extends TestCase
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pcntl') || !extension_loaded('posix')) {
            $this->markTestSkipped('Pool forks with pcntl and checks processes with posix');
        }
    }

    public function testTheResultOfAWorkerIsConsumedWhileAnotherIsStillRunning(): void
    {
        $pool = new Pool(2, 1000.0, new VoidProgress());
        /** @var DeferredFuture<true> $consumed */
        $consumed = new DeferredFuture();
        $done = [];
        $merged = [];

        $pool->run(
            ['wait', 'quick'],
            HandshakeTask::class,
            static function (string $file) use (&$done): void {
                $done[] = $file;
            },
            static fn(array $message): true => $message[0] === 'wait'
                ? $consumed->getFuture()->await(new TimeoutCancellation(5))
                : true,
            new ReportPidTask(),
            function (WorkerResult $result) use ($consumed, &$done, &$merged): void {
                $this->assertFalse(posix_kill($result->pid, 0), 'the worker is gone before its result is unpacked');
                $this->assertFalse($result->hadLivePredecessor);
                $merged[] = $result->pid;

                if (!$consumed->isComplete()) {
                    $this->assertSame(['quick'], $done);
                    $consumed->complete(true);
                }
            },
        );

        sort($done);
        $this->assertSame(['quick', 'wait'], $done);
        $this->assertCount(2, $merged);
    }

    public function testResultsAreConsumedInTheOrderTheyAreWritten(): void
    {
        $barrier = tempnam(sys_get_temp_dir(), 'psalm-worker-test-');
        $this->assertIsString($barrier);
        $pool = new Pool(2, 1000.0, new VoidProgress());
        $started = [];
        $merged = [];

        try {
            $pool->run(
                ['quick', 'wait'],
                HandshakeTask::class,
                message_handler: static function (array $message) use ($barrier, &$started): true {
                    [$file, $pid] = $message;
                    $started[$file] = $pid;

                    // the worker that was quick writes its result only after the other one
                    $timeout = new TimeoutCancellation(5);
                    while ($file === 'wait' && file_get_contents($barrier) !== 'waiting') {
                        delay(0.01, cancellation: $timeout);
                    }

                    return true;
                },
                final_task: new ReportPidTask($barrier),
                consume: static function (WorkerResult $result) use ($barrier, &$merged): void {
                    $merged[] = $result->pid;
                    file_put_contents($barrier, 'release');
                },
            );
        } finally {
            unlink($barrier);
        }

        $this->assertSame([$started['wait'], $started['quick']], $merged);
    }

    public function testAFailedTaskStopsThePoolBeforeStartingAnotherFile(): void
    {
        new TestConfig();
        $pool = new Pool(2, 1000.0, new VoidProgress());
        $started = [];

        try {
            $pool->run(
                ['slow', 'fail', 'next'],
                HandshakeTask::class,
                message_handler: static function (array $message) use (&$started): true {
                    [$file, $pid] = $message;
                    $started[$file] = $pid;

                    return true;
                },
            );
            $this->fail('The failing task should have been reported');
        } catch (TaskCrashedException $e) {
            $this->assertSame('fail', $e->path);
            $this->assertStringContainsString('RuntimeException: task failed', $e->getMessage());
        }

        $this->assertSame(['slow', 'fail'], array_keys($started));
        foreach ($started as $pid) {
            $this->assertFalse(posix_kill($pid, 0), "worker $pid is still running");
        }
    }

    public function testAFailedTaskStopsThePoolAfterTheResultOfAnotherWorkerWasConsumed(): void
    {
        new TestConfig();
        $pool = new Pool(2, 1000.0, new VoidProgress());
        /** @var DeferredFuture<true> $consumed */
        $consumed = new DeferredFuture();
        $started = [];
        $merged = [];

        try {
            $pool->run(
                ['quick', 'fail'],
                HandshakeTask::class,
                message_handler: static function (array $message) use ($consumed, &$started): true {
                    [$file, $pid] = $message;
                    $started[$file] = $pid;

                    return $file === 'fail' ? $consumed->getFuture()->await(new TimeoutCancellation(5)) : true;
                },
                final_task: new ReportPidTask(),
                consume: static function (WorkerResult $result) use ($consumed, &$merged): void {
                    $merged[] = $result->pid;
                    $consumed->complete(true);
                },
            );
            $this->fail('The failing task should have been reported');
        } catch (TaskCrashedException $e) {
            $this->assertSame('fail', $e->path);
            $this->assertStringContainsString('RuntimeException: task failed', $e->getMessage());
        }

        $this->assertSame([$started['quick']], $merged);
        foreach ($started as $pid) {
            $this->assertFalse(posix_kill($pid, 0), "worker $pid is still running");
        }
    }

    public function testEveryResultOfAFreshPoolReachesTheParent(): void
    {
        // a lost result leaves run() waiting forever
        $guard = EventLoop::delay(30, static function (): never {
            throw new RuntimeException('Pool::run() was still waiting for a result after 30s');
        });
        EventLoop::unreference($guard);

        $pool = new Pool(2, 1000.0, new VoidProgress());
        $done = [];
        $pool->run(
            ['a', 'b', 'c', 'd', 'e', 'f'],
            ThrowOnBoomTask::class,
            static function (string $result) use (&$done): void {
                $done[] = $result;
            },
        );
        EventLoop::cancel($guard);

        sort($done);
        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f'], $done);
    }

    #[RunInSeparateProcess]
    public function testTheWorkersDoNotReadTheInputOfTheParent(): void
    {
        EventLoop::setDriver(new StreamSelectDriver());

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($sockets);
        [$input, $output] = $sockets;
        stream_set_blocking($input, false);
        $received = '';

        // like the language server, which forks while its event loop reads its input
        async(static function () use ($input, $output, &$received): void {
            $reader = EventLoop::onReadable($input, static function () use ($input, &$received): void {
                $received .= (string) fread($input, 8192);
            });

            $pool = new Pool(2, 1000.0, new VoidProgress());
            $pool->run(
                array_fill(0, 200, 'a'),
                ThrowOnBoomTask::class,
                static function () use ($output): void {
                    fwrite($output, 'x');
                },
                final_task: new ReportPidTask(),
                consume: static function (): void {
                },
            );

            delay(0.1);
            EventLoop::cancel($reader);
        })->await();

        $this->assertSame(200, strlen($received));
    }

    public function testATaskThatFailsIsReportedOnce(): void
    {
        new TestConfig();
        $pool = new Pool(2, 1000.0, new VoidProgress());

        try {
            $pool->run(
                ['a', 'b', 'boom', 'c', 'd'],
                ThrowOnBoomTask::class,
                static function (): void {
                },
                static function (): void {
                },
            );
            $this->fail('The failing task should have been reported');
        } catch (TaskCrashedException $e) {
            $this->assertSame('boom', $e->path);
            $this->assertInstanceOf(TaskFailureException::class, $e->getPrevious());

            $message = $e->getMessage();
            $this->assertStringStartsWith(
                'Psalm crashed on boom' . PHP_EOL . 'RuntimeException: boom' . PHP_EOL . '  at ',
                $message,
            );
            $this->assertMatchesRegularExpression(
                '~\R  at \S*ThrowOnBoomTask\.php:\d+\RCaused by: LogicException: the cause\R#0 ~',
                $message,
            );
            // the trace of the worker, once, up to the task: not the event loop or the stack of the parent
            $this->assertSame(1, substr_count($message, 'ThrowOnBoomTask->run('));
            $this->assertSame(1, substr_count($message, "\n#0 "));
            // only as the caller of the task
            $this->assertSame(1, substr_count($message, 'task-runner.php'));
            $this->assertStringNotContainsString('Revolt', $message);
            $this->assertStringNotContainsString('Stack trace', $message);
        }

        unset($e);
        gc_collect_cycles();
        // the other tasks' derived futures, destroyed now, would report the failure again from the event loop
        EventLoop::run();
    }

    // amphp leaves an unhandled future behind for the worker that died, which its event loop reports once it is
    // destroyed: the other tests must not be there to receive it
    #[RunInSeparateProcess]
    public function testAWorkerThatIsGoneIsReportedOnceWithoutATrace(): void
    {
        new TestConfig();
        $pool = new Pool(2, 1000.0, new VoidProgress());

        // more tasks than workers, so that tasks are left when one dies
        $files = ['a', 'b', 'c', 'die'];
        for ($i = 0; $i < 36; ++$i) {
            $files[] = "f$i";
        }

        try {
            $pool->run($files, ThrowOnBoomTask::class, static function (): void {
            });
            $this->fail('The lost worker should have been reported');
        } catch (TaskCrashedException $e) {
            $this->assertSame('die', $e->path);
            $this->assertStringStartsWith(
                'Psalm crashed on die' . PHP_EOL
                    . 'The worker process died: out of memory, a segfault or a signal.' . PHP_EOL,
                $e->getMessage(),
            );
            $this->assertSame(2, substr_count($e->getMessage(), PHP_EOL));
            $this->assertStringNotContainsString('#0', $e->getMessage());
        }

        unset($e);
        gc_collect_cycles();
        EventLoop::run();
    }
}
