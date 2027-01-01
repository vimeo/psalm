<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Future;
use Amp\Parallel\Context\Context;
use Amp\Parallel\Context\ContextFactory;
use Amp\Parallel\Context\ForkContext;
use Amp\Parallel\Ipc\IpcHub;
use Amp\Parallel\Worker\ContextWorkerFactory;
use Amp\Parallel\Worker\ContextWorkerPool;
use Amp\Parallel\Worker\Execution;
use Amp\Parallel\Worker\Task;
use Amp\Parallel\Worker\TaskFailureThrowable;
use Amp\Parallel\Worker\Worker;
use Amp\Parallel\Worker\WorkerException;
use Amp\Parallel\Worker\WorkerPool;
use Amp\Serialization\NativeSerializer;
use Amp\Serialization\Serializer;
use Amp\Sync\ChannelException;
use Amp\TimeoutCancellation;
use AssertionError;
use Closure;
use Override;
use Psalm\Config;
use Psalm\Internal\Crash\CrashContext;
use Psalm\Internal\Deadline;
use Psalm\Internal\Perf;
use Psalm\Progress\Progress;
use Revolt\EventLoop;
use Revolt\EventLoop\Driver\StreamSelectDriver;
use RuntimeException;
use Throwable;

use function Amp\Future\await;
use function Amp\async;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function extension_loaded;
use function gc_collect_cycles;
use function implode;
use function in_array;
use function strlen;

use const PHP_EOL;

/**
 * Adapted with relatively few changes from
 * https://github.com/etsy/phan/blob/1ccbe7a43a6151ca7c0759d6c53e2c3686994e53/src/Phan/ForkPool.php
 *
 * Authors: https://github.com/morria, https://github.com/TysonAndre
 *
 * Fork off to n-processes and divide up tasks between
 * each process.
 *
 * @internal
 */
final class Pool
{
    private readonly WorkerPool $pool;

    /**
     * The callbacks that were enabled before this pool, such as the ones that read the input of the language server. A
     * forked worker inherits the event loop and would run them too, so they are disabled as long as the pool lives.
     *
     * @var list<string>
     */
    private array $paused_callbacks = [];

    /**
     * @param int<2, max> $threads
     */
    public function __construct(
        public readonly int $threads,
        private readonly float $timeLimit,
        private readonly Progress $progress,
    ) {
        // Workers can't use a driver with a native handle (see ForkContext::isSupported()): a forked worker
        // shares an epoll instance with its parent, which crashes the parent, and doesn't inherit a kqueue.
        $driver = EventLoop::getDriver();
        if ($driver->getHandle() !== null) {
            if ($driver->isRunning()) {
                throw new RuntimeException(
                    "Can't fork workers while the event loop runs on " . $driver::class . ': set'
                    . ' REVOLT_DRIVER=Revolt\EventLoop\Driver\StreamSelectDriver or use --threads=1',
                );
            }

            EventLoop::setDriver(new StreamSelectDriver());
        }

        if ($driver->isRunning()) {
            $this->paused_callbacks = array_values(array_filter(
                EventLoop::getIdentifiers(),
                EventLoop::isEnabled(...),
            ));
            array_map(EventLoop::disable(...), $this->paused_callbacks);
        }

        $this->pool = new ContextWorkerPool(
            $threads,
            new ContextWorkerFactory(
                contextFactory: new class implements ContextFactory {
                    /**
                     * @param positive-int $childConnectTimeout
                     */
                    public function __construct(
                        private readonly int $childConnectTimeout = 5,
                        private readonly IpcHub $ipcHub = new ForkIpcHub(),
                    ) {
                    }
                    #[Override]
                    public function start(string|array $script, ?Cancellation $cancellation = null): Context
                    {
                        $context = ForkContext::start(
                            $this->ipcHub,
                            $script,
                            $cancellation,
                            $this->childConnectTimeout,
                            Pool::createSerializer(),
                        );

                        return new SignalDiagnosticContext($context);
                    }
                },
            ),
        );
    }

    /**
     * Each worker takes the next task data as soon as it is done with the previous one.
     *
     * @template TResult
     * @template TReceive
     * @template TSend
     * @template TFinal
     * @param array<string> $process_task_data_iterator
     * An array of task data items to be divided up among the
     * workers. The size of this is the number of forked processes.
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint
     * @param class-string<Task<TResult, TReceive, TSend>> $main_task A task to execute on each task data.
     *                                                                It must return an array (to be gathered).
     *
     * @param Closure(TResult $data):void $task_done_closure A closure to execute when a task is done
     * @param null|Closure(TSend):TReceive $message_handler Handles a message sent by a worker over its task
     *        channel and returns the reply. Used to answer requests a task makes mid-execution (e.g.
     *        registering a custom taint in the parent process).
     * @param ?Task<TFinal, void, void> $final_task Runs on each worker once no task data is left for it. The worker is
     *        killed after it, so the pool can't be used again.
     * @param ?Closure(TFinal):void $consume Takes the result of the final task of each worker, while the other workers
     *        may still run their tasks
     * @return int the number of tasks that ran: past the deadline of the run, no task starts, and a worker whose task
     *         runs longer than Deadline::GRACE_SECONDS after it is killed without its final task
     */
    public function run(
        array $process_task_data_iterator,
        string $main_task,
        ?Closure $task_done_closure = null,
        ?Closure $message_handler = null,
        ?Task $final_task = null,
        ?Closure $consume = null,
    ): int {
        if (($final_task === null) !== ($consume === null)) {
            throw new AssertionError('A final task needs a consumer of its results');
        }

        $files = array_values($process_task_data_iterator);
        $total = count($files);
        $this->progress->debug("Processing ".$total." tasks...".PHP_EOL);

        // Fork the missing workers before submitting anything. A worker forked while tasks run inherits the
        // parent's event loop, reads of the other workers' channels included, and can take their results.
        $workers = [];
        for ($i = 0; $i < $this->threads; $i++) {
            $workers []= $this->pool->getWorker();
        }

        // When a worker dies, amphp fails its task and then throws from the event loop while it closes the worker.
        // That would end await() before the failed task says which file the worker died on.
        $uncaught = null;
        $previous_error_handler = EventLoop::getErrorHandler();
        EventLoop::setErrorHandler(static function (Throwable $e) use (&$uncaught): void {
            $uncaught ??= $e;
        });

        $next = 0;
        $done = 0;
        $failed = false;
        // a worker was killed at the deadline, which amphp reports as an error of the event loop
        $killed = false;

        $loops = [];
        foreach ($workers as $worker) {
            $loops []= $loop = async(function () use (
                $worker,
                $files,
                $total,
                $main_task,
                $task_done_closure,
                $message_handler,
                $final_task,
                $consume,
                &$next,
                &$done,
                &$failed,
                &$killed,
            ): void {
                $last_file = null;

                try {
                    while (!$failed && $next < $total && !Deadline::passed()) {
                        $file = $files[$next++];
                        $execution = self::submit($worker, new $main_task($file), $last_file);

                        try {
                            $result = $this->runTask($execution, $main_task, $file, $message_handler);
                        } catch (CancelledException) {
                            // the results the worker has not sent yet are lost with it
                            Deadline::addInFlight($file);
                            $killed = true;
                            $worker->kill();

                            return;
                        }

                        $last_file = $file;

                        if (++$done % 10 === 0) {
                            $percent = (int) (($done * 100) / $total);
                            $this->progress->debug("Processing tasks: $done/$total ($percent%)...".PHP_EOL);
                        }

                        if ($task_done_closure) {
                            $task_done_closure($result);
                        }
                    }

                    if ($final_task === null || $consume === null || $failed) {
                        return;
                    }

                    try {
                        $serialized = self::receive($worker->submit(new ChunkedResultTask($final_task)));
                    } catch (ChannelException | WorkerException $e) {
                        throw TaskCrashedException::idleWorkerLost($last_file, $e);
                    }
                    // its whole analysis state goes before the parent unpacks the result
                    $worker->kill();

                    Perf\Collector::collectStart();
                    /** @var TFinal $result */
                    $result = self::unserialize($serialized);
                    unset($serialized);
                    $consume($result);
                } catch (Throwable $e) {
                    // no worker starts another task
                    $failed = true;

                    throw $e;
                }
            });
            // a failure after the first one is not reported
            $loop->ignore();
        }
        unset($workers, $worker, $loop);

        try {
            await($loops);

            if ($uncaught !== null && !$killed) {
                $failed = true;

                throw $uncaught;
            }
        } finally {
            if ($failed || $final_task !== null) {
                $this->pool->kill();
                $this->resumeCallbacks();
            }

            EventLoop::setErrorHandler($previous_error_handler);
        }

        return $done;
    }

    /**
     * @template TResult
     * @template TReceive
     * @template TSend
     * @param Task<TResult, TReceive, TSend> $task
     * @param ?string $last_file the last file the worker finished
     * @return Execution<TResult, TReceive, TSend>
     */
    private static function submit(Worker $worker, Task $task, ?string $last_file): Execution
    {
        try {
            return $worker->submit($task);
        } catch (ChannelException | WorkerException $e) {
            throw TaskCrashedException::idleWorkerLost($last_file, $e);
        }
    }

    /**
     * @template TResult
     * @template TReceive
     * @template TSend
     * @param Execution<TResult, TReceive, TSend> $execution
     * @param class-string<Task<TResult, TReceive, TSend>> $main_task
     * @param null|Closure(TSend):TReceive $message_handler
     * @return TResult
     */
    private function runTask(
        Execution $execution,
        string $main_task,
        string $file,
        ?Closure $message_handler,
    ): mixed {
        // a task that fails says which file it was given: the trace of the worker cuts the path short
        $result = $execution->getFuture()->catch(
            static function (Throwable $e) use ($file, $main_task): never {
                throw $e instanceof TaskFailureThrowable
                    ? TaskCrashedException::inWorker($file, CrashContext::fromWorker($e), $main_task)
                    : TaskCrashedException::workerLost($file, $e);
            },
        );

        // once per task: repeating it every few seconds would bury the rest of the output
        $id = EventLoop::delay($this->timeLimit, function () use ($file): void {
            $this->progress->warning(
                Config::getInstance()->shortenFileName($file)
                . " is taking over {$this->timeLimit}s to process (--debug-by-line shows the line it is on)",
            );
        });

        if ($message_handler !== null) {
            $result = $this->pumpMessages($execution, $result, $message_handler);
        }

        $remaining_seconds = Deadline::getRemainingSeconds();

        try {
            return $result->await(
                $remaining_seconds === null
                    ? null
                    : new TimeoutCancellation($remaining_seconds + Deadline::GRACE_SECONDS),
            );
        } catch (CancelledException $e) {
            // the task fails once its worker is killed
            $result->ignore();

            throw $e;
        } finally {
            EventLoop::cancel($id);
        }
    }

    /**
     * Answer messages a running task sends over its channel, until the task finishes.
     *
     * The worker blocks on the reply before continuing, so the task's own future only resolves once every
     * request has been answered; once it resolves we close the channel, which unblocks the receive loop.
     *
     * @template TResult
     * @template TReceive
     * @template TSend
     * @param Execution<TResult, TReceive, TSend> $execution
     * @param Future<TResult> $result
     * @param Closure(TSend):TReceive $message_handler
     * @return Future<TResult> the result of the task, or the failure of the message handler
     */
    private function pumpMessages(Execution $execution, Future $result, Closure $message_handler): Future
    {
        $channel = $execution->getChannel();

        $result->finally(static function () use ($channel): void {
            $channel->close();
        })->ignore();

        return async(static function () use ($channel, $result, $message_handler): mixed {
            try {
                while (true) {
                    // The worker blocks on the reply, so answer each request in turn.
                    $channel->send($message_handler($channel->receive()));
                }
            } catch (ChannelException) {
                // The channel was closed once the task finished; nothing more to answer.
            }

            return $result->await();
        });
    }

    /**
     * @template T
     * @param Task<T, void, void> $task
     * @return array<int, Future<T>>
     */
    public function runAll(Task $task): array
    {
        return array_map(
            static fn(Worker $w): Future => self::submit($w, $task, null)->getFuture()->catch(
                static fn(Throwable $e): never => throw $e instanceof TaskFailureThrowable
                    ? $e
                    : TaskCrashedException::idleWorkerLost(null, $e),
            ),
            $this->getAllWorkers(),
        );
    }

    /**
     * @return list<Worker>
     */
    private function getAllWorkers(): array
    {
        if ($this->pool->getIdleWorkerCount() !== $this->pool->getWorkerCount()) {
            throw new AssertionError("Some workers are busy!");
        }

        gc_collect_cycles();
        $workers = [];
        for ($x = 0; $x < $this->threads; $x++) {
            $workers []= $this->pool->getWorker();
        }
        return $workers;
    }

    public function __destruct()
    {
        // a crashed worker ended the analysis
        $this->resumeCallbacks();
    }

    private function resumeCallbacks(): void
    {
        foreach ($this->paused_callbacks as $callback) {
            // cancelled meanwhile
            if (in_array($callback, EventLoop::getIdentifiers(), true)) {
                EventLoop::enable($callback);
            }
        }

        $this->paused_callbacks = [];
    }

    /**
     * The serializer both ends of a worker channel use.
     *
     * @psalm-pure
     */
    public static function createSerializer(): Serializer
    {
        return extension_loaded('igbinary') ? new IgbinarySerializer() : new NativeSerializer();
    }

    /**
     * The result a ChunkedResultTask sends
     *
     * @param Execution<int, void, string> $execution
     */
    private static function receive(Execution $execution): string
    {
        $channel = $execution->getChannel();
        // joined once at the end: appending each chunk to a string of tens of MB copies it again and again
        $chunks = [];
        try {
            while (true) {
                $chunks[] = $channel->receive();
            }
        } catch (ChannelException) {
            // the task has ended, and its failure is thrown below
        }

        $serialized = implode('', $chunks);
        unset($chunks);

        if ($execution->await() !== strlen($serialized)) {
            throw new RuntimeException('The result of a worker was cut short');
        }

        return $serialized;
    }

    private static function unserialize(string $serialized): mixed
    {
        Perf\Collector::payload(strlen($serialized));

        return self::createSerializer()->unserialize($serialized);
    }
}
