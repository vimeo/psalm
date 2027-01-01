<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\DeferredFuture;
use Amp\Parallel\Worker\Task;
use Amp\Parallel\Worker\TaskFailureException;
use Amp\Parallel\Worker\TaskFailureThrowable;
use Amp\TimeoutCancellation;
use Closure;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Fork\Pool;
use Psalm\Internal\Fork\TaskCrashedException;
use Psalm\Progress\VoidProgress;
use Psalm\Tests\TestConfig;
use Revolt\EventLoop;
use Revolt\EventLoop\Driver\StreamSelectDriver;
use RuntimeException;
use Throwable;

use function Amp\Future\await;
use function Amp\async;
use function Amp\delay;
use function array_fill;
use function array_keys;
use function bin2hex;
use function extension_loaded;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function getmypid;
use function glob;
use function mkdir;
use function pcntl_waitpid;
use function posix_kill;
use function random_bytes;
use function rmdir;
use function sort;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function touch;
use function unlink;

use const PHP_EOL;
use const SIGKILL;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

final class PoolTest extends TestCase
{
    /** @var list<string> */
    private array $temp_dirs = [];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pcntl') || !extension_loaded('posix')) {
            $this->markTestSkipped('Pool forks with pcntl and checks processes with posix');
        }
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->temp_dirs as $dir) {
            foreach ($this->listFiles($dir . '/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
        $this->temp_dirs = [];

        parent::tearDown();
    }

    public function testWorkersAreGoneBeforeTheirResultsAreHandedBack(): void
    {
        $pool = new Pool(2, 1000.0, new VoidProgress());

        $pids = [];
        $pool->run(
            [],
            ThrowOnBoomTask::class,
            final_task: new ReportPidTask(),
            consume: function (WorkerResult $result) use (&$pids): void {
                $this->assertFalse(posix_kill($result->pid, 0), "worker {$result->pid} is still running while its result is unpacked");
                $pids[] = $result->pid;
            },
        );

        $this->assertCount(2, $pids);
        $this->assertNotContains(getmypid(), $pids);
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

    public function testResultsAreConsumedInTheOrderTheyArrive(): void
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
        $slowStarted = new DeferredFuture();

        try {
            $pool->run(
                ['slow', 'fail', 'next'],
                HandshakeTask::class,
                message_handler: static function (array $message) use (&$started, $slowStarted): true {
                    [$file, $pid] = $message;
                    $started[$file] = $pid;

                    if ($file === 'slow') {
                        $slowStarted->complete(true);

                        return true;
                    }

                    return $file === 'fail'
                        ? $slowStarted->getFuture()->await(new TimeoutCancellation(5))
                        : true;
                },
            );
            $this->fail('The failing task should have been reported');
        } catch (TaskCrashedException $e) {
            $this->assertSame('fail', $e->path);
            $this->assertStringContainsString('RuntimeException: task failed', $e->getMessage());
        }

        // the two workers start their files at once, in either order
        $this->assertEqualsCanonicalizing(['slow', 'fail'], array_keys($started));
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

    public function testResultsAreHandedBackAsTheyArrive(): void
    {
        $dir = $this->createTempDir();
        $pool = new Pool(3, 1000.0, new VoidProgress());

        $results = [];
        $pool->run(
            [],
            ThrowOnBoomTask::class,
            final_task: new FirstOneFinishesTask($dir, 3),
            consume: static function (string $result) use ($dir, &$results): void {
                // the other workers finish only once a first result is handed back
                touch($dir . '/go');
                $results[] = $result;
            },
        );

        $this->assertSame(['first', 'waited', 'waited'], $results);
    }

    public function testAResultLargerThanAChunkArrivesWhole(): void
    {
        $length = 3 * 1024 * 1024 + 5;
        $pool = new Pool(2, 1000.0, new VoidProgress());

        $results = [];
        $pool->run(
            [],
            ThrowOnBoomTask::class,
            final_task: new LargeResultTask($length),
            consume: static function (string $result) use (&$results): void {
                $results[] = $result;
            },
        );

        $this->assertSame([LargeResultTask::create($length), LargeResultTask::create($length)], $results);
    }

    public function testTheWorkersAreGoneWhenTheConsumerFails(): void
    {
        $dir = $this->createTempDir();
        $pool = new Pool(3, 1000.0, new VoidProgress());

        try {
            $pool->run(
                [],
                ThrowOnBoomTask::class,
                final_task: new FirstOneFinishesTask($dir, 3),
                consume: static function (string $result): never {
                    throw new RuntimeException('can not merge ' . $result);
                },
            );
            $this->fail('the failure was not thrown');
        } catch (RuntimeException $e) {
            $this->assertSame('can not merge first', $e->getMessage());
        }

        // the futures of the workers that were killed while they waited fail, and must not be reported
        delay(0.1);
        $this->assertWorkersAreGone($dir, 3);
    }

    public function testTheWorkersAreGoneWhenOneFails(): void
    {
        $dir = $this->createTempDir();
        $pool = new Pool(3, 1000.0, new VoidProgress());

        try {
            $pool->run(
                [],
                ThrowOnBoomTask::class,
                final_task: new FirstOneFinishesTask($dir, 3, true),
                consume: function (): never {
                    $this->fail('a result was handed back');
                },
            );
            $this->fail('the failure was not thrown');
        } catch (TaskFailureThrowable $e) {
            $this->assertSame('the first worker fails', $e->getOriginalMessage());
        }

        delay(0.1);
        $this->assertWorkersAreGone($dir, 3);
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

    /**
     * The first worker works until the second one is gone: if that one closes its connection on the way, the parent
     * sees it closed first.
     */
    #[DataProvider('provideDeaths')]
    #[RunInSeparateProcess]
    public function testAWorkerThatDiesLeavesTheConnectionsOfTheOthersOpen(string $death): void
    {
        $dir = $this->createTempDir();

        $crash = $this->catchCrash(["outlive:$dir", "$death:$dir"]);

        $this->assertSame("$death:$dir", $crash->path);
        $this->assertStringContainsString('The worker process died', $crash->getMessage());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideDeaths(): iterable
    {
        yield 'exit' => ['exit'];
        yield 'out of memory' => ['fatal'];
        yield 'signal' => ['signal'];
    }

    #[RunInSeparateProcess]
    public function testTwoWorkersThatDieTogetherAreReportedAsOneOfTheirFiles(): void
    {
        $dirs = [$this->createTempDir(), $this->createTempDir()];
        $files = ["exit:$dirs[0]", "exit:$dirs[1]"];

        $this->assertContains($this->catchCrash($files)->path, $files);
    }

    #[DataProvider('provideWhetherAFileIsLeft')]
    #[RunInSeparateProcess]
    public function testAWorkerThatDiesBetweenTwoTasksIsNotReportedAsACrashOnAFile(bool $file_left): void
    {
        $dir = $this->createTempDir();
        $files = ["hold:$dir", "next:$dir"];

        $crash = $this->catchCrash(
            $file_left ? [...$files, "next:$dir", "next:$dir"] : $files,
            static function (string $action) use ($dir): void {
                if ($action === 'hold') {
                    $pid = (int) file_get_contents($dir . '/pid');
                    posix_kill($pid, SIGKILL);
                    pcntl_waitpid($pid, $_);
                }
            },
            new ReportPidTask(),
        );

        $this->assertNull($crash->path);
        $this->assertStringStartsWith(
            'Psalm crashed' . PHP_EOL
                . 'A worker process died while it was on no file: out of memory, a segfault or a signal.' . PHP_EOL
                . "The last file it finished is hold:$dir" . PHP_EOL,
            $crash->getMessage(),
        );
    }

    /**
     * @return iterable<string, array{bool}>
     * @psalm-pure
     */
    public static function provideWhetherAFileIsLeft(): iterable
    {
        yield 'before another file' => [true];
        yield 'before its final task' => [false];
    }

    #[RunInSeparateProcess]
    public function testAWorkerThatDiesInItsFinalTaskIsNotReportedAsACrashOnAFile(): void
    {
        $crash = $this->catchCrash(['a', 'b'], null, new ThrowOnBoomTask('die'), ThrowOnBoomTask::class);

        $this->assertNull($crash->path);
        $this->assertMatchesRegularExpression('~\RThe last file it finished is [ab]\R~', $crash->getMessage());
    }

    #[RunInSeparateProcess]
    public function testAWorkerThatDiesBeforeItsFirstFileIsNotReportedAsACrashOnAFile(): void
    {
        $pool = new Pool(2, 1000.0, new VoidProgress());

        try {
            await($pool->runAll(new ThrowOnBoomTask('die')));
            $this->fail('The lost worker should have been reported');
        } catch (TaskCrashedException $e) {
            $this->assertNull($e->path);
            $this->assertStringStartsWith(
                'Psalm crashed' . PHP_EOL . 'A worker process died while it was on no file: ',
                $e->getMessage(),
            );
            $this->assertStringNotContainsString('The last file', $e->getMessage());
        }
    }

    /**
     * @param list<string> $files
     * @param ?Closure(string): void $task_done_closure
     * @param ?Task<string|WorkerResult, void, void> $final_task
     * @param class-string<Task<string, void, void>> $task
     */
    private function catchCrash(
        array $files,
        ?Closure $task_done_closure = null,
        ?Task $final_task = null,
        string $task = DieTask::class,
    ): TaskCrashedException {
        new TestConfig();
        $pool = new Pool(2, 1000.0, new VoidProgress());

        try {
            $pool->run(
                $files,
                $task,
                $task_done_closure,
                final_task: $final_task,
                consume: $final_task === null ? null : static function (): void {
                },
            );
        } catch (Throwable $e) {
            $this->assertInstanceOf(TaskCrashedException::class, $e, $e::class . ': ' . $e->getMessage());

            return $e;
        }

        $this->fail('The lost worker should have been reported');
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/psalm-pool-test-' . bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $this->temp_dirs[] = $dir;

        return $dir;
    }

    private function assertWorkersAreGone(string $dir, int $count): void
    {
        $files = $this->listFiles($dir . '/pid.*');
        $this->assertCount($count, $files);
        foreach ($files as $file) {
            $pid = (int) substr($file, strlen($dir . '/pid.'));
            $this->assertFalse(posix_kill($pid, 0), "worker $pid is still running");
        }
    }

    /**
     * @return list<string>
     */
    private function listFiles(string $pattern): array
    {
        $files = glob($pattern);
        $this->assertIsArray($files);

        return $files;
    }
}
