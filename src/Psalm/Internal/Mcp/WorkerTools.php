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
use Psalm\Internal\Analyzer\ProjectAnalyzer;

use function Amp\ByteStream\buffer;
use function Amp\async;
use function array_diff;
use function bin2hex;
use function count;
use function file_get_contents;
use function hash;
use function implode;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function ltrim;
use function preg_match;
use function preg_replace;
use function random_bytes;
use function rmdir;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const PHP_OS_FAMILY;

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

    /**
     * The changes that psalm_fix, psalm_rename and psalm_move showed, for psalm_apply
     *
     * @var array<array-key, array{command: list<string>, changes: string}|null>
     */
    private array $previews = [];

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
     * @param list<string> $fix_command the `psalm --alter` run
     * @param list<string> $refactor_command the `psalm --refactor` run
     */
    public function __construct(
        private readonly array $worker_command,
        private readonly array $psalm_command,
        private readonly array $fix_command,
        private readonly array $refactor_command,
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
            $show_info = Arguments::getBool($arguments, 'show_info') ?? true;
            $types = Arguments::getStrings($arguments, 'types');

            return self::exclusive(
                $this->project_mutex,
                $cancellation,
                fn(): string => $this->checkProject($show_info, $types, $cancellation),
            );
        }

        $command_tool = match ($name) {
            'psalm_trace' => fn(): string => $this->trace($arguments, $cancellation),
            'psalm_fix' => fn(): string => $this->fix($arguments, $cancellation),
            'psalm_rename' => fn(): string => $this->rename($arguments, $cancellation),
            'psalm_move' => fn(): string => $this->move($arguments, $cancellation),
            'psalm_apply' => fn(): string => $this->apply($arguments, $cancellation),
            default => null,
        };

        if ($command_tool !== null) {
            return self::exclusive($this->project_mutex, $cancellation, $command_tool);
        }

        return $this->askCodebase($name, $arguments, $cancellation);
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private function askCodebase(string $name, array $arguments, Cancellation $cancellation): string
    {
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
            $accepted = self::parseAnswer($client->receive($timeout));

            // a check can take long, but not the language server's word that it works on it
            $answer = $accepted !== null && $accepted[0] === Worker::ACCEPTED
                ? self::parseAnswer($client->receive($cancellation))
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

        [$exit_code, $output] = $this->runPsalm($command, $cancellation);

        if (self::isFailure($exit_code)) {
            throw self::getFailure($exit_code, $output);
        }

        $json = is_file($report_path) ? (string) file_get_contents($report_path) : '[]';
        $summary = "\n\n" . 'Exit code ' . $exit_code . ($exit_code === 0 ? ': no issues.' : ': issues found.')
            . ErrorLevelNote::create(
                ErrorLevelNote::readLevel($this->getConfigPath()),
                $show_info ? CheckReport::countInfo($json) : 0,
            );

        if (strlen($output) <= CheckReport::MAX_LENGTH && $types === []) {
            @unlink($report_path);

            return ($output === '' ? 'No issues found.' : $output) . $summary;
        }

        return CheckReport::create($output, $json, $types, $report_path) . $summary;
    }

    /**
     * The psalm.xml of the whole-project run: the one the server was given, else the one Psalm finds from the root
     */
    private function getConfigPath(): ?string
    {
        foreach ($this->psalm_command as $argument) {
            if (str_starts_with($argument, '--config=')) {
                return substr($argument, strlen('--config='));
            }
        }

        return Config::locateConfigFile($this->base_dir);
    }

    /**
     * Runs `psalm`, whose exit code is 0 or 2 unless it failed
     *
     * @param list<string> $command
     * @param Cancellation|null $cancellation null if the run writes files, which must not stop in the middle
     * @return array{int, string} the exit code and the output
     */
    private function runPsalm(array $command, ?Cancellation $cancellation): array
    {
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

        return [$exit_code, trim($stdout->await() . "\n" . $stderr->await())];
    }

    /** @psalm-pure */
    private static function isFailure(int $exit_code): bool
    {
        return $exit_code !== 0 && $exit_code !== 2;
    }

    /** @psalm-pure */
    private static function getFailure(int $exit_code, string $output): ToolError
    {
        return new ToolError('Psalm failed (exit code ' . $exit_code . '), this says nothing about the code:' . "\n"
            . $output);
    }

    /**
     * The steps of the taint issues of the project, which a check of its files alone does not find
     *
     * @param array<array-key, mixed> $arguments
     */
    private function trace(array $arguments, Cancellation $cancellation): string
    {
        $file = Arguments::getString($arguments, 'file');
        $line = Arguments::getInt($arguments, 'line');
        $types = Arguments::getStrings($arguments, 'types');

        if ($file !== null) {
            $file = $this->resolvePaths([$file], $cancellation)[0] ?? null;
        }

        $report_path = $this->getReportPath();
        CheckReport::createDirectory($report_path);

        try {
            [$exit_code, $output] = $this->runPsalm([
                ...$this->psalm_command,
                '--taint-analysis',
                '--report=' . $report_path,
                '--report-show-info=true',
            ], $cancellation);

            if (self::isFailure($exit_code)) {
                throw self::getFailure($exit_code, $output);
            }

            $json = is_file($report_path) ? (string) file_get_contents($report_path) : '[]';
        } finally {
            @unlink($report_path);
        }

        return TaintReport::create($json, $file, $line, $types);
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private function fix(array $arguments, Cancellation $cancellation): string
    {
        $types = Arguments::getStrings($arguments, 'types');
        $supported = ProjectAnalyzer::getSupportedIssuesToFix();

        if ($types === [] || array_diff($types, $supported) !== []) {
            throw new ToolError('`types` must be some of the issue types that Psalm can fix: '
                . implode(', ', $supported) . '.');
        }

        $command = [...$this->fix_command, '--issues=' . implode(',', $types)];

        $paths = $this->resolvePaths(Arguments::getPaths($arguments), $cancellation);

        // Windows takes 32,767 characters, macOS a megabyte
        if (strlen(implode(' ', $paths)) > (PHP_OS_FAMILY === 'Windows' ? 30_000 : 500_000)) {
            throw new ToolError('These are ' . count($paths) . ' files, which are too many: give narrower `paths`, or'
                . ' none for the whole project.');
        }

        $command = [...$command, ...$paths];

        return $this->preview($command, $cancellation);
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private function rename(array $arguments, Cancellation $cancellation): string
    {
        $symbol = self::getSymbol($arguments, 'symbol');
        $to = self::getSymbol($arguments, 'to');
        $separator = strpos($symbol, '::');

        // the new name of a member
        if ($separator !== false && !str_contains($to, '::')) {
            $to = substr($symbol, 0, $separator) . '::'
                . (str_contains($symbol, '::$') && !str_starts_with($to, '$') ? '$' : '') . $to;
        }

        return $this->preview([...$this->refactor_command, '--rename', $symbol, '--to', $to], $cancellation);
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private function move(array $arguments, Cancellation $cancellation): string
    {
        $symbols = [];

        foreach (Arguments::getStrings($arguments, 'symbols') as $symbol) {
            $symbols[] = self::checkSymbol($symbol, 'symbols');
        }

        if ($symbols === []) {
            throw new ToolError('`symbols` is required.');
        }

        return $this->preview(
            [
                ...$this->refactor_command,
                '--move',
                implode(',', $symbols),
                '--into',
                self::getSymbol($arguments, 'into'),
            ],
            $cancellation,
        );
    }

    /**
     * What a `psalm` that changes files would change, which apply() writes
     *
     * @param list<string> $command
     */
    private function preview(array $command, Cancellation $cancellation): string
    {
        $output = $this->getChanges($command, $cancellation);

        if ($output === null) {
            return 'There is nothing to change.';
        }

        $id = (string) (count($this->previews) + 1);
        $this->previews[$id] = ['command' => $command, 'changes' => hash('xxh128', $output)];

        if (strlen($output) > CheckReport::MAX_LENGTH) {
            $output = substr($output, 0, CheckReport::MAX_LENGTH) . "\n(the rest is not shown)";
        }

        return $output . "\n\n" . 'Nothing is written yet. To write this, call psalm_apply with `change`: "' . $id
            . '".';
    }

    /**
     * Writes what a preview showed
     *
     * @param array<array-key, mixed> $arguments
     */
    private function apply(array $arguments, Cancellation $cancellation): string
    {
        $id = Arguments::getString($arguments, 'change') ?? throw new ToolError('`change` is required.');
        $preview = $this->previews[$id] ?? throw new ToolError('There is no change "' . $id . '": psalm_fix,'
            . ' psalm_rename and psalm_move return the number of the change they show.');

        // also a change that was applied, which a second run would not find
        $this->previews[$id] = null;
        $output = $this->getChanges($preview['command'], $cancellation);

        if ($output === null || hash('xxh128', $output) !== $preview['changes']) {
            throw new ToolError('The files have changed since the preview, nothing was written. Preview it again.');
        }

        // not cancelled: it must not stop in the middle of the files
        [$exit_code, $output] = $this->runPsalm($preview['command'], null);

        if (self::isFailure($exit_code)) {
            throw new ToolError('Psalm failed (exit code ' . $exit_code . '), some files may be written:' . "\n"
                . $output);
        }

        if (strlen($output) > CheckReport::MAX_LENGTH) {
            $output = substr($output, 0, CheckReport::MAX_LENGTH) . "\n(the rest is not shown)";
        }

        return $output . "\n\n" . 'The files are written. Check them with psalm_check.';
    }

    /**
     * The diff of what the command would change, null if that is nothing
     *
     * @param list<string> $command
     */
    private function getChanges(array $command, Cancellation $cancellation): ?string
    {
        [$exit_code, $output] = $this->runPsalm([...$command, '--dry-run'], $cancellation);

        if (self::isFailure($exit_code)) {
            throw new ToolError('Psalm failed (exit code ' . $exit_code . '):' . "\n" . $output);
        }

        // differs in each run
        return $exit_code === 0 ? null : trim((string) preg_replace('/^Checks took .*$/m', '', $output));
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private function resolvePaths(array $paths, Cancellation $cancellation): array
    {
        if ($paths === []) {
            return [];
        }

        /** @var mixed $resolved */
        $resolved = json_decode(
            $this->askCodebase(Worker::RESOLVE_PATHS, ['paths' => $paths], $cancellation),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        return Arguments::getPaths(['paths' => $resolved]);
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @psalm-pure
     */
    private static function getSymbol(array $arguments, string $name): string
    {
        return self::checkSymbol(
            Arguments::getString($arguments, $name) ?? throw new ToolError('`' . $name . '` is required.'),
            $name,
        );
    }

    /**
     * A name is an argument of `psalm --refactor`, so it must not look like an option or like several names
     *
     * @psalm-pure
     */
    private static function checkSymbol(string $symbol, string $name): string
    {
        $symbol = (string) preg_replace('/\(\)$/D', '', ltrim(trim($symbol), '\\'));
        $identifier = '[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*';

        if (!preg_match(
            '/^(?:' . $identifier . '\\\\)*(?:\*|\$?' . $identifier . '(?:::\$?' . $identifier . ')?)$/D',
            $symbol,
        )) {
            throw new ToolError('`' . $name . '` must have names such as `App\User`, `App\User::getName`,'
                . ' `App\User::$name` or `App\User::ROLE`.');
        }

        return $symbol;
    }
}
