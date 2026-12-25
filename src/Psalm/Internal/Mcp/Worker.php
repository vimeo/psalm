<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use Amp\ByteStream\BufferException;
use Amp\ByteStream\BufferedReader;
use Amp\ByteStream\StreamException;
use Psalm\Internal\CliUtils;
use Revolt\EventLoop;
use Revolt\EventLoop\Driver\StreamSelectDriver;
use Throwable;

use function Amp\ByteStream\getStdin;
use function Amp\ByteStream\getStdout;
use function gc_mem_caches;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;

/**
 * The process that keeps the codebase in memory for WorkerTools: it answers the tool calls on stdin, one per line
 *
 * @internal
 */
final class Worker
{
    /** Starts the lines that hold an answer: plugins and the project's autoloader can print others */
    public const ANSWER = 'psalm-mcp-answer:';

    /** Not a tool: psalm-mcp asks for it before a tool runs `psalm` on paths */
    public const RESOLVE_PATHS = 'resolve_paths';

    public const TEXT = 'text';
    public const ERROR = 'error';
    public const CRASHED = 'crashed';
    public const OUTDATED = 'outdated';

    /** What a language server answers at once, before its answer to the call */
    public const ACCEPTED = 'accepted';

    private bool $should_stop = false;

    public function __construct(private readonly Session $session)
    {
    }

    public function run(): void
    {
        // the analysis forks workers, which drivers with a native handle can't do (see Pool)
        if (EventLoop::getDriver()->getHandle() !== null) {
            EventLoop::setDriver(new StreamSelectDriver());
        }

        $reader = new BufferedReader(getStdin());
        $output = getStdout();

        try {
            while (!$this->should_stop) {
                $output->write("\n" . self::ANSWER . $this->handle($reader->readUntil("\n")) . "\n");
            }
        } catch (StreamException | BufferException) {
            // psalm-mcp is gone
        }
    }

    /**
     * The JSON answer to the JSON of a call
     */
    public function handle(string $call): string
    {
        [$status, $text] = $this->answer($call);
        $this->should_stop = $status === self::OUTDATED || $status === self::CRASHED;

        // PHP keeps the pages of the small values that the call freed for values of their size, until the process
        // ends: hundreds of MB after an analysis of the project
        gc_mem_caches();

        return self::encode($status, $text);
    }

    /**
     * @param self::TEXT|self::ERROR|self::CRASHED|self::OUTDATED|self::ACCEPTED $status
     * @psalm-pure
     */
    public static function encode(string $status, string $text): string
    {
        return json_encode(
            ['status' => $status, 'text' => $text],
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @return array{self::TEXT|self::ERROR|self::CRASHED|self::OUTDATED, string}
     */
    private function answer(string $line): array
    {
        try {
            if ($this->session->isOutdated()) {
                return [self::OUTDATED, ''];
            }

            /** @var mixed $call */
            $call = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $name = is_array($call) ? $call['name'] ?? null : null;
            /** @var mixed $arguments */
            $arguments = is_array($call) ? $call['arguments'] ?? null : null;

            if (!is_string($name) || !is_array($arguments)) {
                throw new ToolError('Invalid tool call.');
            }

            /** @var mixed $report_path */
            $report_path = is_array($call) ? $call['report_path'] ?? null : null;

            if (!is_string($report_path) || !CheckReport::isReportPath($report_path)) {
                throw new ToolError('Invalid tool call.');
            }

            return [self::TEXT, $this->call($name, $arguments, CliUtils::chosenByOperator($report_path))];
        } catch (ToolError $e) {
            return [self::ERROR, $e->getMessage()];
        } catch (Throwable $e) {
            return [
                self::CRASHED,
                'Psalm crashed, this says nothing about the code: ' . $e::class . ': ' . $e->getMessage()
                    . "\n" . $e->getTraceAsString(),
            ];
        }
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private function call(string $name, array $arguments, string $report_path): string
    {
        return match ($name) {
            'psalm_check' => Arguments::getPaths($arguments) === []
                ? $this->session->checkProject(
                    Arguments::getBool($arguments, 'show_info') ?? true,
                    Arguments::getStrings($arguments, 'types'),
                    $report_path,
                )
                : $this->session->check(
                    Arguments::getPaths($arguments),
                    Arguments::getBool($arguments, 'show_info') ?? true,
                    Arguments::getStrings($arguments, 'types'),
                    $report_path,
                ),
            'psalm_trace' => $this->session->trace(
                Arguments::getString($arguments, 'file'),
                Arguments::getInt($arguments, 'line'),
                Arguments::getStrings($arguments, 'types'),
            ),
            'psalm_inspect' => $this->session->inspect(
                Arguments::getString($arguments, 'file') ?? throw new ToolError('`file` is required.'),
                Arguments::getInt($arguments, 'line') ?? throw new ToolError('`line` is required.'),
                Arguments::getInt($arguments, 'column'),
                Arguments::getString($arguments, 'text'),
            ),
            'psalm_references' => $this->session->references(
                Arguments::getString($arguments, 'symbol'),
                Arguments::getString($arguments, 'file'),
                Arguments::getInt($arguments, 'line'),
                Arguments::getInt($arguments, 'column'),
                Arguments::getString($arguments, 'text'),
            ),
            'psalm_symbols' => $this->session->symbols(
                Arguments::getString($arguments, 'query') ?? throw new ToolError('`query` is required.'),
            ),
            'psalm_members' => $this->session->members(
                Arguments::getString($arguments, 'type'),
                Arguments::getString($arguments, 'file'),
                Arguments::getInt($arguments, 'line'),
                Arguments::getInt($arguments, 'column'),
                Arguments::getString($arguments, 'text'),
                Arguments::getString($arguments, 'name'),
            ),
            'psalm_implementations' => $this->session->implementations(
                Arguments::getString($arguments, 'symbol'),
                Arguments::getString($arguments, 'file'),
                Arguments::getInt($arguments, 'line'),
                Arguments::getInt($arguments, 'column'),
                Arguments::getString($arguments, 'text'),
            ),
            self::RESOLVE_PATHS => json_encode(
                $this->session->resolveProjectPaths(Arguments::getPaths($arguments)),
                JSON_THROW_ON_ERROR,
            ),
            default => throw new ToolError('Unknown tool: ' . $name),
        };
    }
}
