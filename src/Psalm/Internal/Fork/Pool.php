<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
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
use Amp\Parallel\Worker\WorkerException;
use Amp\Parallel\Worker\WorkerPool;
use Amp\Serialization\NativeSerializer;
use Amp\Serialization\Serializer;
use Amp\Sync\ChannelException;
use AssertionError;
use Closure;
use Generator;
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
use function Amp\async;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function extension_loaded;
use function gc_collect_cycles;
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
     */
    public function run(
        array $process_task_data_iterator,
        string $main_task,
        ?Closure $task_done_closure = null,
        ?Closure $message_handler = null,
    ): void {
        $total = count($process_task_data_iterator);
        $this->progress->debug("Processing ".$total." tasks...".PHP_EOL);

        // Fork the missing workers before submitting anything. A worker forked while tasks run inherits the
        // parent's event loop, reads of the other workers' channels included, and can take their results.
        $workers = [];
        while ($this->pool->getWorkerCount() < $this->threads) {
            $workers []= $this->pool->getWorker();
        }
        unset($workers);

        // When a worker dies, amphp fails its task and then throws from the event loop while it closes the worker.
        // That would end submit() or await() before the failed task says which file the worker died on.
        $uncaught = null;
        $previous_error_handler = EventLoop::getErrorHandler();
        EventLoop::setErrorHandler(static function (Throwable $e) use (&$uncaught): void {
            $uncaught ??= $e;
        });

        $submit_failure = null;
        $results = [];
        $cnt = 0;

        try {
            foreach ($process_task_data_iterator as $file) {
                try {
                    $execution = $this->pool->submit(new $main_task($file));
                } catch (WorkerException $e) {
                    // it was handed a worker that has died; the task it was running fails below
                    $submit_failure = $e;
                    break;
                }

                // a task that fails says which file it was given: the trace of the worker cuts the path short
                $results []= $f = $execution->getFuture()->catch(
                    static function (Throwable $e) use ($file, $main_task): never {
                        throw $e instanceof TaskFailureThrowable
                            ? TaskCrashedException::inWorker($file, CrashContext::fromWorker($e), $main_task)
                            : TaskCrashedException::workerLost($file, $e);
                    },
                );
                if ($message_handler !== null) {
                    $results []= $this->pumpMessages($execution, $f, $message_handler);
                }
                if ($task_done_closure) {
                    $results []= $f->map($task_done_closure);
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

            // awaiting subscribes to every derived future too, so a failure is not reported again when they're
            // destroyed
            await($results);
        } finally {
            EventLoop::setErrorHandler($previous_error_handler);
        }

        if ($uncaught !== null || $submit_failure !== null) {
            throw $uncaught ?? $submit_failure;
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
        return array_map(static fn(Worker $w): Future => $w->submit($task)->getFuture(), $this->getAllWorkers());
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
     * Runs a task on every worker and hands back the results as they arrive.
     *
     * Each worker holds its whole analysis state until it is killed, so a worker is killed as soon as its result is
     * received, before the result is unpacked. The pool cannot be used again afterwards.
     *
     * @template T
     * @param Task<T, void, void> $task
     * @return Generator<int, T, mixed, void>
     */
    public function runAllThenKill(Task $task): Generator
    {
        /**
         * A generator, as Future::iterate() keeps the futures of an array, results included, until it ends
         *
         * @param list<Worker> $workers
         * @return Generator<int, Future<string>, mixed, void>
         */
        $submit = static function (array $workers) use ($task): Generator {
            foreach ($workers as $worker) {
                $execution = $worker->submit(new ChunkedResultTask($task));
                $future = async(static function () use ($execution): string {
                    $channel = $execution->getChannel();
                    $serialized = '';
                    try {
                        while (true) {
                            $serialized .= $channel->receive();
                        }
                    } catch (ChannelException) {
                        // the task has ended, and its failure is thrown below
                    }

                    if ($execution->await() !== strlen($serialized)) {
                        throw new RuntimeException('The result of a worker was cut short');
                    }

                    return $serialized;
                })->finally($worker->kill(...));
                // a failure is thrown when the loop below reaches it, or not at all if the caller stops first
                $future->ignore();
                yield $future;
            }
        };

        try {
            $serializer = self::createSerializer();
            foreach (Future::iterate($submit($this->getAllWorkers())) as $future) {
                $serialized = $future->await();
                unset($future);

                Perf\Collector::payload(strlen($serialized));

                /** @var T */
                $result = $serializer->unserialize($serialized);
                unset($serialized);
                yield $result;
            }
        } finally {
            $this->pool->kill();
            $this->resumeCallbacks();
        }
    }
}
