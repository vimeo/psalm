<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use Amp\ByteStream\BufferException;
use Amp\ByteStream\BufferedReader;
use Amp\ByteStream\StreamException;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\Future;
use Amp\Ipc\Sync\ChannelException;
use Amp\Ipc\Sync\ChannelledSocket;
use Amp\Ipc\Sync\SerializationException;
use Amp\Process\Process;
use Amp\Process\ProcessException;
use Amp\Sync\LocalMutex;
use Amp\Sync\Mutex;
use Amp\TimeoutCancellation;
use Closure;
use JsonException;
use Override;
use Psalm\Config;

use function Amp\ByteStream\buffer;
use function Amp\async;
use function bin2hex;
use function file_get_contents;
use function implode;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function random_bytes;
use function rmdir;
use function str_starts_with;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;

/**
 * Answers from a worker process, which a new one replaces when it stops or is outdated: a process can't load the
 * config, the plugins and the autoloader of the project again
 *
 * @internal
 */
final class WorkerTools implements Tools
{
    private const MAX_STARTS = 3;

    private const MAX_STDERR = 8_000;

    /** How long to wait for the language server, in seconds */
    private const SHARED_TIMEOUT = 30;

    private ?Process $worker = null;

    private ?BufferedReader $worker_output = null;

    /** Where the results that are too long to return are written, removed when the server stops */
    private ?string $report_dir = null;

    private int $report_count = 0;

    /** The end of what the worker wrote on stderr */
    private string $stderr = '';

    /** @var Future<void>|null */
    private ?Future $stderr_read = null;

    /**
     * Held while the worker answers: it answers one call at a time
     */
    private readonly Mutex $worker_mutex;

    /**
     * Held while `psalm` checks the whole project, so that two runs don't share its cache and memory
     */
    private readonly Mutex $project_mutex;

    /**
     * @param list<string> $worker_command
     * @param list<string> $psalm_command the `psalm` run that checks the whole project
     */
    public function __construct(
        private readonly array $worker_command,
        private readonly array $psalm_command,
        private readonly string $base_dir,
        private readonly bool $has_explicit_config,
        private readonly ?string $shared_path,
    ) {
        $this->worker_mutex = new LocalMutex();
        $this->project_mutex = new LocalMutex();
    }

    #[Override]
    public function call(string $name, array $arguments, Cancellation $cancellation): string
    {
        if (!$this->has_explicit_config && Config::locateConfigFile($this->base_dir) === null) {
            throw new ToolError('No psalm.xml was found in ' . $this->base_dir . ' or above it. Create one with'
                . ' `vendor/bin/psalm --init`.');
        }

        if ($name === 'psalm_check' && Arguments::getPaths($arguments) === []) {
            $show_info = Arguments::getBool($arguments, 'show_info') ?? false;
            $types = Arguments::getStrings($arguments, 'types');

            return self::exclusive(
                $this->project_mutex,
                $cancellation,
                fn(): string => $this->checkProject($show_info, $types, $cancellation),
            );
        }

        return self::exclusive(
            $this->worker_mutex,
            $cancellation,
            fn(): string => $this->callShared($name, $arguments, $cancellation)
                ?? $this->callWorker($name, $arguments),
        );
    }

    /**
     * Asks the language server of the project, null if none answers
     *
     * @param 'psalm_check'|'psalm_inspect'|'psalm_references' $name
     * @param array<array-key, mixed> $arguments
     */
    private function callShared(string $name, array $arguments, Cancellation $cancellation): ?string
    {
        // references need the analysis of the whole project, which would block the language server for long
        if ($this->shared_path === null || $name === 'psalm_references') {
            return null;
        }

        $client = SharedSession::connect($this->shared_path);

        if ($client === null) {
            return null;
        }

        try {
            $client->send($this->getRequest($name, $arguments));
            $timeout = new CompositeCancellation($cancellation, new TimeoutCancellation(self::SHARED_TIMEOUT));
            $accepted = self::parseAnswer(self::receive($client, $timeout));

            // a check can take long, but not the language server's word that it works on it
            $answer = $accepted !== null && $accepted[0] === Worker::ACCEPTED
                ? self::parseAnswer(self::receive($client, $cancellation))
                : null;
        } catch (ChannelException | SerializationException) {
            return null;
        } catch (CancelledException) {
            $cancellation->throwIfRequested();

            // the language server doesn't answer
            return null;
        } finally {
            $client->disconnect();
        }

        if ($answer === null || $answer[0] === Worker::OUTDATED) {
            return null;
        }

        return $answer[0] === Worker::TEXT ? $answer[1] : throw new ToolError($answer[1]);
    }

    private static function receive(ChannelledSocket $client, Cancellation $cancellation): mixed
    {
        // receive() can't be cancelled
        return async($client->receive(...))->ignore()->await($cancellation);
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private function getRequest(string $name, array $arguments): string
    {
        return json_encode(
            ['name' => $name, 'arguments' => $arguments, 'report_path' => $this->getReportPath()],
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
    }

    #[Override]
    public function close(): void
    {
        $this->stopWorker();

        if ($this->report_dir !== null) {
            for ($i = 1; $i <= $this->report_count; $i++) {
                @unlink(self::getReportPathOf($this->report_dir, $i));
            }
            @rmdir($this->report_dir);
        }
    }

    /**
     * A new path in a directory that does not exist until a report is written
     */
    private function getReportPath(): string
    {
        $this->report_dir ??= sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-mcp-' . bin2hex(random_bytes(8));

        return self::getReportPathOf($this->report_dir, ++$this->report_count);
    }

    /** @psalm-pure */
    private static function getReportPathOf(string $dir, int $number): string
    {
        return $dir . DIRECTORY_SEPARATOR . 'check-' . $number . '.json';
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private static function exclusive(Mutex $mutex, Cancellation $cancellation, Closure $work): mixed
    {
        $lock = $mutex->acquire();

        try {
            // the client may have cancelled the request while it waited
            $cancellation->throwIfRequested();

            return $work();
        } finally {
            $lock->release();
        }
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private function callWorker(string $name, array $arguments): string
    {
        $request = $this->getRequest($name, $arguments);

        for ($starts = 0; $starts < self::MAX_STARTS;) {
            if ($this->worker === null) {
                $starts++;
                $this->startWorker();
            }

            $answer = $this->ask($request);

            if ($answer === null) {
                $this->stderr_read?->await();
                $stderr = trim($this->stderr);
                $this->stopWorker();

                throw new ToolError('Psalm stopped, this says nothing about the code'
                    . ($stderr === '' ? '.' : ":\n" . $stderr));
            }

            [$status, $text] = $answer;

            if ($status !== Worker::OUTDATED) {
                return $status === Worker::TEXT ? $text : throw new ToolError($text);
            }

            $this->stopWorker();
        }

        throw new ToolError('The config or the dependencies of the project keep changing, try again later.');
    }

    private function startWorker(): void
    {
        try {
            $worker = ProcessGroup::start($this->worker_command);
        } catch (ProcessException $e) {
            throw new ToolError('Could not run ' . implode(' ', $this->worker_command) . ': ' . $e->getMessage());
        }

        $this->worker = $worker;
        $this->worker_output = new BufferedReader($worker->getStdout());
        $this->stderr = '';

        // all of it, so that a full pipe can't block the worker
        $this->stderr_read = async(function () use ($worker): void {
            while (($chunk = $worker->getStderr()->read()) !== null) {
                // not that of a worker that another one replaced
                if ($this->worker === $worker) {
                    $this->stderr = substr($this->stderr . $chunk, -self::MAX_STDERR);
                }
            }
        });
        $this->stderr_read->ignore();
    }

    private function stopWorker(): void
    {
        if ($this->worker !== null) {
            // without process groups, the worker stops because its input ends
            $this->worker->getStdin()->close();
            ProcessGroup::kill($this->worker);
        }

        $this->worker = null;
        $this->worker_output = null;
        $this->stderr_read = null;
    }

    /**
     * The status and the text of the worker's answer, null if it stopped
     *
     * @return array{string, string}|null
     */
    private function ask(string $request): ?array
    {
        if ($this->worker === null || $this->worker_output === null) {
            return null;
        }

        try {
            $this->worker->getStdin()->write($request . "\n");

            do {
                $line = $this->worker_output->readUntil("\n");
            } while (!str_starts_with($line, Worker::ANSWER));
        } catch (StreamException | BufferException) {
            return null;
        }

        return self::parseAnswer(substr($line, strlen(Worker::ANSWER)));
    }

    /**
     * @return array{string, string}|null
     * @psalm-pure
     */
    private static function parseAnswer(mixed $json): ?array
    {
        if (!is_string($json)) {
            return null;
        }

        try {
            /** @var mixed $answer */
            $answer = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($answer)
            && isset($answer['status'], $answer['text'])
            && is_string($answer['status'])
            && is_string($answer['text'])
            ? [$answer['status'], $answer['text']]
            : null;
    }

    /**
     * Runs `psalm` on the whole project, so that the result is the one CI gets: with unused code, taint paths
     * between files and the project's cache
     *
     * @param list<string> $types
     */
    private function checkProject(bool $show_info, array $types, Cancellation $cancellation): string
    {
        $report_path = $this->getReportPath();
        CheckReport::createDirectory($report_path);

        $command = $this->psalm_command;
        $command[] = '--show-info=' . ($show_info ? 'true' : 'false');
        $command[] = '--report=' . $report_path;
        $command[] = '--report-show-info=' . ($show_info ? 'true' : 'false');

        try {
            $process = ProcessGroup::start($command, $this->base_dir);
        } catch (ProcessException $e) {
            throw new ToolError('Could not run ' . implode(' ', $command) . ': ' . $e->getMessage());
        }

        $process->getStdin()->close();

        // both at once, so that a full pipe can't block the run
        $stdout = async(static fn(): string => buffer($process->getStdout()));
        $stderr = async(static fn(): string => buffer($process->getStderr()));

        try {
            $exit_code = $process->join($cancellation);
        } catch (CancelledException $e) {
            ProcessGroup::kill($process);
            $stdout->ignore();
            $stderr->ignore();

            throw $e;
        }

        $output = trim($stdout->await() . "\n" . $stderr->await());

        if ($exit_code !== 0 && $exit_code !== 2) {
            throw new ToolError('Psalm failed (exit code ' . $exit_code . '), this says nothing about the code:'
                . "\n" . $output);
        }

        $summary = "\n\n" . 'Exit code ' . $exit_code . ($exit_code === 0 ? ': no issues.' : ': issues found.');

        if (strlen($output) <= CheckReport::MAX_LENGTH && $types === []) {
            @unlink($report_path);

            return ($output === '' ? 'No issues found.' : $output) . $summary;
        }

        $json = is_file($report_path) ? (string) file_get_contents($report_path) : '[]';

        return CheckReport::create($output, $json, $types, $report_path) . $summary;
    }
}
