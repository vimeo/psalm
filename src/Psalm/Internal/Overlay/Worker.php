<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Closure;
use Psalm\Internal\Cli\OverlayProcess;
use Throwable;

use function fclose;
use function feof;
use function fread;
use function function_exists;
use function fwrite;
use function is_array;
use function is_resource;
use function pack;
use function pcntl_alarm;
use function pcntl_async_signals;
use function pcntl_fork;
use function pcntl_signal;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_getppid;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function rewind;
use function serialize;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use function tmpfile;
use function unpack;
use function unserialize;

use const SIGALRM;
use const SIGKILL;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

/**
 * A process that runs a pass and sends what it finds as frames: one forked from this one, which has its snapshot, or
 * Psalm started again. It is killed once it has sent them, without running destructors or shutdown functions, so
 * nothing it did reaches this process but the frames.
 *
 * @internal
 */
final class Worker
{
    /** Whether it sends nothing more: receive() has read everything */
    public bool $closed = false;

    private string $buffer = '';

    /** Whether kill() has sent its signals, and reaps the process or has done so: its pid may be another one's */
    private bool $reaped = false;

    /**
     * @param resource $stream
     * @param resource|null $process of proc_open(), null for a forked one
     * @param resource|null $input what it reads: Windows cannot delete the file before the process has ended
     */
    private function __construct(
        private readonly int $pid,
        public readonly mixed $stream,
        private readonly mixed $process = null,
        private readonly mixed $input = null,
    ) {
    }

    /**
     * @param Closure(Closure(array<string, mixed>): void): void $work runs in the child, sends frames
     */
    public static function fork(Closure $work): self
    {
        // a warning of what fails here would be thrown as another exception
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false || !isset($pair[0], $pair[1])) {
            throw new OverlayFailure(OverlayFailure::WORKER_FAILED, 'Could not create a socket pair');
        }

        $parent_pid = posix_getpid();
        $pid = @pcntl_fork();

        if ($pid < 0) {
            throw new OverlayFailure(OverlayFailure::WORKER_FAILED, 'Could not fork a worker');
        }

        [$parent_end, $child_end] = $pair;

        if ($pid === 0) {
            fclose($parent_end);
            self::watchParent($parent_pid);

            /** @param array<string, mixed> $frame */
            $send = static function (array $frame) use ($child_end): void {
                if (!self::send($child_end, $frame)) {
                    // the parent is gone
                    self::stop();
                }
            };

            try {
                $work($send);
            } catch (OverlayFailure $e) {
                $send(['error' => $e->getMessage(), 'kind' => $e->kind]);
            } catch (Throwable $e) {
                $send(['error' => (string) $e]);
            }

            fclose($child_end);
            self::stop();
        }

        fclose($child_end);
        stream_set_blocking($parent_end, false);

        return new self($pid, $parent_end);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     * @param string $input what the process reads from STDIN
     */
    public static function spawn(array $command, string $cwd, array $env, string $input): self
    {
        // not a pipe: this process would wait until the new one reads it
        $file = @tmpfile();
        if ($file === false || @fwrite($file, $input) !== strlen($input) || !rewind($file)) {
            throw new OverlayFailure(OverlayFailure::WORKER_FAILED, 'Could not write the input of a Psalm process');
        }

        $process = @proc_open(
            $command,
            OverlayProcess::getDescriptors($file),
            $pipes,
            $cwd,
            $env,
            ['blocking_pipes' => true],
        );
        $answers = $pipes[OverlayProcess::getAnswersDescriptor()] ?? null;
        if (!is_resource($process) || $answers === null) {
            throw new OverlayFailure(OverlayFailure::WORKER_FAILED, 'Could not start a Psalm process');
        }

        stream_set_blocking($answers, false);

        return new self(proc_get_status($process)['pid'], $answers, $process, $file);
    }

    /**
     * Without destructors or shutdown functions, which could write into memory or files the parent shares
     */
    private static function stop(): never
    {
        posix_kill(posix_getpid(), SIGKILL);

        exit(70);
    }

    /**
     * The next frame, null if there is none yet. Where a pipe cannot be read without blocking (Windows), it waits for
     * the process to end.
     *
     * @return array<string, mixed>|null
     */
    public function receive(): ?array
    {
        while (($chunk = fread($this->stream, 65_536)) !== false && $chunk !== '') {
            $this->buffer .= $chunk;
        }

        if (feof($this->stream)) {
            $this->closed = true;
        }

        if (strlen($this->buffer) < 4) {
            return null;
        }

        /** @var array{1: int} $length */
        $length = unpack('N', $this->buffer);
        if (strlen($this->buffer) < 4 + $length[1]) {
            return null;
        }

        // code of the project may have printed what looks like the length of a frame
        /** @var array<string, mixed>|false $frame */
        $frame = @unserialize(substr($this->buffer, 4, $length[1]), ['allowed_classes' => false]);
        $this->buffer = substr($this->buffer, 4 + $length[1]);

        return is_array($frame) ? $frame : null;
    }

    /**
     * Writes a frame
     *
     * @param resource $stream
     * @param array<string, mixed> $frame
     * @return bool false if nobody reads it
     */
    public static function send(mixed $stream, array $frame): bool
    {
        $payload = serialize($frame);
        $payload = pack('N', strlen($payload)) . $payload;
        while ($payload !== '') {
            $written = @fwrite($stream, $payload);
            if ($written === false || $written === 0) {
                return false;
            }
            $payload = substr($payload, $written);
        }

        return true;
    }

    /**
     * Also right for a process that has ended, and a second time: the handler of the deadline can interrupt a call,
     * and make another one before it ends this process
     */
    public function kill(): void
    {
        if ($this->reaped) {
            return;
        }

        if ($this->process === null) {
            posix_kill($this->pid, SIGKILL);
            $this->reaped = true;
            pcntl_waitpid($this->pid, $status);

            return;
        }

        if (function_exists('posix_kill')) {
            // with the processes it started: it leads a process group
            posix_kill($this->pid, SIGKILL);
            posix_kill(-$this->pid, SIGKILL);
        } else {
            proc_terminate($this->process);
        }

        $this->reaped = true;
        proc_close($this->process);
        $input = $this->input;
        if ($input !== null) {
            fclose($input);
        }
    }

    /**
     * A worker whose parent is gone has nobody to answer: it stops instead of analysing on as an orphan
     */
    private static function watchParent(int $parent_pid): void
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function () use ($parent_pid): void {
            if (posix_getppid() !== $parent_pid) {
                posix_kill(posix_getpid(), SIGKILL);
            }

            pcntl_alarm(1);
        });
        pcntl_alarm(1);
    }
}
