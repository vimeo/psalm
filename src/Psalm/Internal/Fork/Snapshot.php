<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\ByteStream\ReadableResourceStream;
use Amp\Cancellation;
use Amp\CancelledException;
use Closure;
use Revolt\EventLoop;
use RuntimeException;
use Throwable;

use function Amp\ByteStream\buffer;
use function Amp\delay;
use function array_map;
use function extension_loaded;
use function fclose;
use function function_exists;
use function fwrite;
use function gc_mem_caches;
use function pcntl_alarm;
use function pcntl_async_signals;
use function pcntl_fork;
use function pcntl_signal;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_getppid;
use function posix_kill;
use function posix_setpgid;
use function stream_set_blocking;
use function stream_socket_pair;
use function substr;

use const SIGALRM;
use const SIGKILL;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use const WNOHANG;

/**
 * Runs work in a copy of this process, so that the event loop of this one goes on meanwhile, and nothing that the work
 * changes in memory stays
 *
 * @internal
 */
final class Snapshot
{
    private const SUCCESS = 's';
    private const FAILURE = 'f';

    public static function isSupported(): bool
    {
        return extension_loaded('pcntl')
            && extension_loaded('posix')
            && function_exists('pcntl_fork')
            // a copy shares an epoll instance, and doesn't inherit a kqueue
            && EventLoop::getDriver()->getHandle() === null;
    }

    /**
     * @param Closure(): string $work
     * @throws CancelledException after the copy was killed
     */
    public static function run(Closure $work, Cancellation $cancellation): string
    {
        $cancellation->throwIfRequested();

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($sockets === false) {
            throw new RuntimeException('Could not create a socket pair');
        }

        [$output, $input] = $sockets;
        $parent_pid = posix_getpid();

        // The copy starts by rewriting every free slot of the heap with a key of its own (zend_mm_refresh_key_child()),
        // which copies each page that holds one: after a scan, an editor waited 50 ms more on each change for them
        gc_mem_caches();

        $pid = pcntl_fork();

        if ($pid === 0) {
            fclose($output);
            self::runInCopy($work, $input, $parent_pid);
        }

        fclose($input);

        if ($pid === -1) {
            fclose($output);

            throw new RuntimeException('Could not fork');
        }

        // in both processes, since either can be the first one to run
        @posix_setpgid($pid, $pid);

        try {
            $answer = buffer(new ReadableResourceStream($output), $cancellation);
        } finally {
            // it may run workers of its own
            posix_kill(-$pid, SIGKILL);

            while (pcntl_waitpid($pid, $_, WNOHANG) === 0) {
                delay(0.01);
            }
        }

        $result = substr($answer, 1);

        return match (substr($answer, 0, 1)) {
            self::SUCCESS => $result,
            self::FAILURE => throw new RuntimeException($result),
            default => throw new RuntimeException('The process stopped: it may have run out of memory'),
        };
    }

    /**
     * @param Closure(): string $work
     * @param resource $input
     */
    private static function runInCopy(Closure $work, mixed $input, int $parent_pid): never
    {
        posix_setpgid(0, 0);

        // not cancelled: that could destroy, and close, what the callbacks use
        array_map(EventLoop::disable(...), EventLoop::getIdentifiers());

        // nobody waits for the answer when the parent is gone
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function () use ($parent_pid): void {
            if (posix_getppid() !== $parent_pid) {
                posix_kill(0, SIGKILL);
            }
            pcntl_alarm(1);
        });
        pcntl_alarm(1);

        try {
            $answer = self::SUCCESS . $work();
        } catch (Throwable $e) {
            $answer = self::FAILURE . $e::class . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString();
        }

        stream_set_blocking($input, true);

        while ($answer !== '') {
            $written = @fwrite($input, $answer);

            if ($written === false || $written === 0) {
                break;
            }

            $answer = substr($answer, $written);
        }

        // without the destructors and shutdown functions of the parent
        posix_kill(0, SIGKILL);
        exit(1);
    }
}
