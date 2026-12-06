<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\Parallel\Worker\TaskFailureException;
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
use function extension_loaded;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function getmypid;
use function posix_kill;
use function sort;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr_count;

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

    public function testWorkersAreGoneBeforeTheirResultsAreHandedBack(): void
    {
        $pool = new Pool(2, 1000.0, new VoidProgress());

        $pids = [];
        foreach ($pool->runAllThenKill(new ReportPidTask()) as $pid) {
            $this->assertFalse(posix_kill($pid, 0), "worker $pid is still running while its result is unpacked");
            $pids[] = $pid;
        }

        $this->assertCount(2, $pids);
        $this->assertNotContains(getmypid(), $pids);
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
            );
            foreach ($pool->runAllThenKill(new ReportPidTask()) as $_) {
                // reads it all
            }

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

        // more tasks than workers, so that submit() waits for a free worker while one dies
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
