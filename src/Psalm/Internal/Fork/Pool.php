<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
use Amp\DeferredCancellation;
use Amp\Future;
use Amp\Parallel\Context\Context;
use Amp\Parallel\Context\ContextFactory;
use Amp\Parallel\Context\ForkContext;
use Amp\Parallel\Ipc\IpcHub;
use Amp\Parallel\Ipc\LocalIpcHub;
use Amp\Parallel\Worker\ContextWorkerFactory;
use Amp\Parallel\Worker\ContextWorkerPool;
use Amp\Parallel\Worker\Execution;
use Amp\Parallel\Worker\Task;
use Amp\Parallel\Worker\TaskFailureThrowable;
use Amp\Parallel\Worker\Worker;
use Amp\Parallel\Worker\WorkerPool;
use Amp\Pipeline\ConcurrentIterator;
use Amp\Pipeline\Queue;
use Amp\Serialization\NativeSerializer;
use Amp\Serialization\Serializer;
use Amp\Sync\ChannelException;
use AssertionError;
use Closure;
use Override;
use Psalm\Config;
use Psalm\Internal\Crash\CrashContext;
use Psalm\Internal\Perf;
use Psalm\Progress\Progress;
use Revolt\EventLoop;
use Revolt\EventLoop\Driver\StreamSelectDriver;
use RuntimeException;
use Throwable;

use function Amp\Future\await;
use function Amp\Future\awaitAll;
use function Amp\async;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function extension_loaded;
use function file_get_contents;
use function gc_collect_cycles;
use function in_array;
use function is_file;
use function ksort;
use function strlen;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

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
     * @psalm-pure
     */
    public function __serialize(): array
    {
        return [];
    }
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
                contextFactory: new class() implements ContextFactory {
                    /**
                     * @psalm-mutation-free
                     */
                    public function __construct(
                        private readonly int $childConnectTimeout = 5,
                        private readonly IpcHub $ipcHub = new LocalIpcHub(),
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
     * @param ?Task<TFinal, void, void> $final_task Collects a worker's results as soon as it is done with its files
     * @param ?Closure(TFinal): void $consume Merges a worker's final results in the parent
     */
    public function run(
        array $process_task_data_iterator,
        string $main_task,
        ?Closure $task_done_closure = null,
        ?Closure $message_handler = null,
        ?Task $final_task = null,
        ?Closure $consume = null,
    ): void {
        if (($final_task === null) !== ($consume === null)) {
            throw new AssertionError('A final task needs a result consumer');
        }

        $total = count($process_task_data_iterator);
        $this->progress->debug("Processing ".$total." tasks...".PHP_EOL);

        $cnt = 0;

        // Fork the missing workers before submitting anything. A worker forked while tasks run inherits the
        // parent's event loop, reads of the other workers' channels included, and can take their results.
        // Hold each handle for the whole run so a failed worker can't be reused or replaced.
        /** @var Queue<Worker> $available */
        $available = new Queue($this->threads);
        for ($i = 0; $i < $this->threads; ++$i) {
            $available->push($this->pool->getWorker());
        }
        $ready = $available->iterate();
        $cancellation = new DeferredCancellation();
        $cancel = $cancellation->getCancellation();

        // When a worker dies, amphp fails its task and then throws from the event loop while it closes the worker.
        // That would end submit() or await() before the failed task says which file the worker died on.
        $uncaught = null;
        $previous_error_handler = EventLoop::getErrorHandler();
        EventLoop::setErrorHandler(static function (Throwable $e) use (&$uncaught): void {
            $uncaught ??= $e;
        });

        $first_failure = null;
        $fail = static function (Throwable $failure) use (&$first_failure, $cancellation): never {
            $first_failure ??= $failure;
            $cancellation->cancel();
            throw $failure;
        };
        $failed = true;
        $results = [];
        $paths = [];

        try {
            foreach ($process_task_data_iterator as $file) {
                if (!$ready->continue($cancel)) {
                    throw new AssertionError('The queue of available workers has closed');
                }
                $cancel->throwIfRequested();
                $worker = $ready->getValue();
                $execution = $worker->submit(new $main_task($file));

                // a task that fails says which file it was given: the trace of the worker cuts the path short
                $results []= $f = $execution->getFuture()->catch(
                    static function (Throwable $e) use ($file, $main_task, $fail): never {
                        $fail($e instanceof TaskFailureThrowable
                            ? TaskCrashedException::inWorker($file, CrashContext::fromWorker($e), $main_task)
                            : TaskCrashedException::workerLost($file, $e));
                    },
                );
                $results []= $f->map(static function () use ($available, $worker): void {
                    $available->push($worker);
                });
                if ($message_handler !== null) {
                    $results []= $this->pumpMessages($execution, $f, $message_handler)->catch($fail);
                }
                if ($task_done_closure) {
                    $results []= $f->map($task_done_closure)->catch($fail);
                }
                // once per task: repeating it every few seconds would bury the rest of the output
                $id = EventLoop::delay($this->timeLimit, function () use ($file): void {
                    $this->progress->warning(
                        Config::getInstance()->shortenFileName($file)
                        . " is taking over {$this->timeLimit}s to process (--debug-by-line shows the line it is on)",
                    );
                });
                $results []= $f->finally(static function () use ($id): void {
                    EventLoop::cancel($id);
                });
                $results []= $f->map(function () use (&$cnt, $total): void {
                    $cnt++;
                    if (!($cnt % 10)) {
                        $percent = (int) (($cnt*100) / $total);
                        $this->progress->debug("Processing tasks: $cnt/$total ($percent%)...".PHP_EOL);
                    }
                });
            }

            if ($final_task !== null && $consume !== null) {
                // After the last file is assigned an available worker will get no more files.
                /** @var Queue<string> $finished */
                $finished = new Queue($this->threads);
                $results[] = async(function () use ($ready, $cancel, $final_task, $finished, &$paths, $fail): void {
                    $this->drainAvailableWorkers($ready, $cancel, $final_task, $finished, $paths, $fail);
                })->catch($fail);
                $results[] = async(static function () use ($finished, $cancel, $consume): void {
                    $serializer = self::createSerializer();
                    $results = $finished->iterate();
                    while ($results->continue($cancel)) {
                        $cancel->throwIfRequested();
                        Perf\Collector::poolCollectStart();
                        self::consumeResult($results->getValue(), $serializer, $consume);
                    }
                })->catch($fail);
            }

            // awaiting subscribes to every derived future too, so a failure is not reported again when they're
            // destroyed
            await($results);
            if ($uncaught !== null) {
                throw $uncaught;
            }
            $failed = false;
        } catch (Throwable $e) {
            throw $first_failure ?? $e;
        } finally {
            if ($failed || $final_task !== null) {
                $cancellation->cancel();
                // The scheduling wait can fail before await() subscribes to the task futures.
                foreach ($results as $result) {
                    $result->ignore();
                }
                $this->pool->kill();
                $this->resumeCallbacks();
                foreach ($paths as $path) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }

            EventLoop::setErrorHandler($previous_error_handler);
        }
    }

    /**
     * @template T
     * @param ConcurrentIterator<Worker> $ready
     * @param Task<T, void, void> $task
     * @param Queue<string> $finished
     * @param list<string> $paths
     * @param-out list<string> $paths
     * @param Closure(Throwable): never $fail
     */
    private function drainAvailableWorkers(
        ConcurrentIterator $ready,
        Cancellation $cancellation,
        Task $task,
        Queue $finished,
        array &$paths,
        Closure $fail,
    ): void {
        $finalizations = [];
        for ($index = 0; $index < $this->threads; ++$index) {
            if (!$ready->continue($cancellation)) {
                throw new AssertionError('The queue of available workers has closed');
            }
            $cancellation->throwIfRequested();

            $path = tempnam(sys_get_temp_dir(), 'psalm-worker-');
            if ($path === false) {
                throw new RuntimeException('Could not create a temporary file for the worker result');
            }

            $paths[] = $path;
            $worker = $ready->getValue();
            $finalization = $worker->submit(new FileResultTask($task, $path), $cancellation)->getFuture()->map(
                static function (string $path) use ($worker, $finished): void {
                    $worker->kill();
                    // Only queue ready files so one slow writer cannot delay the others.
                    $finished->push($path);
                },
            )->catch($fail);
            // Scheduling can be cancelled before the finalizations are awaited.
            $finalization->ignore();
            $finalizations[] = $finalization;
        }

        await($finalizations, $cancellation);
        $finished->complete();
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
     * @return Future<void>
     */
    private function pumpMessages(Execution $execution, Future $result, Closure $message_handler): Future
    {
        $channel = $execution->getChannel();

        // the task's own future, awaited in run(), reports a failure
        $result->finally(static function () use ($channel): void {
            $channel->close();
        })->ignore();

        return async(static function () use ($channel, $message_handler): void {
            try {
                while (true) {
                    // The worker blocks on the reply, so answer each request in turn.
                    $channel->send($message_handler($channel->receive()));
                }
            } catch (ChannelException) {
                // The channel was closed once the task finished; nothing more to answer.
            }
        });
    }

    /**
     * @template T
     * @param Task<T, void, void> $task
     * @return array<int, Future<T>>
     */
    public function runAll(Task $task): array
    {
        if ($this->pool->getIdleWorkerCount() !== $this->pool->getWorkerCount()) {
            throw new AssertionError("Some workers are busy!");
        }

        gc_collect_cycles();
        $workers = [];
        for ($x = 0; $x < $this->threads; $x++) {
            $workers []= $this->pool->getWorker();
        }
        return array_map(static fn(Worker $worker): Future => $worker->submit($task)->getFuture()->catch(
            static function (Throwable $error) use ($worker): never {
                if ($worker->isRunning()) {
                    $worker->kill();
                }
                throw $error;
            },
        ), $workers);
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
     * Runs a task on every worker, then kills the workers before consuming
     * the results one at a time.
     *
     * Each worker holds its whole analysis state until it is killed. Waiting
     * for the pool to go out of scope keeps that state alive while the
     * results are unpacked and merged, so kill the workers first. The pool
     * cannot be used again afterwards.
     *
     * @template T
     * @param Task<T, void, void> $task
     * @param Closure(T): void $consume
     */
    public function runAllThenKill(Task $task, Closure $consume): void
    {
        [$errors, $paths] = awaitAll($this->runAll(new FileResultTask($task)));
        $this->pool->kill();
        $this->resumeCallbacks();
        ksort($paths);

        try {
            foreach ($errors as $error) {
                throw $error;
            }

            $serializer = self::createSerializer();
            foreach ($paths as $key => $path) {
                self::consumeResult($path, $serializer, $consume);
                unset($paths[$key]);
            }
        } finally {
            foreach ($paths as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    /**
     * @template T
     * @param Closure(T): void $consume
     */
    private static function consumeResult(string $path, Serializer $serializer, Closure $consume): void
    {
        $serialized = file_get_contents($path);
        unlink($path);
        if ($serialized === false) {
            throw new RuntimeException("Could not read the worker result from $path");
        }

        Perf\Collector::payload(strlen($serialized));

        /** @var T */
        $result = $serializer->unserialize($serialized);
        unset($serialized);
        $consume($result);
    }
}
