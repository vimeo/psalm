<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use function array_pop;
use function explode;
use function feof;
use function fmod;
use function fread;
use function fwrite;
use function max;
use function microtime;
use function min;
use function stream_select;
use function stream_set_blocking;
use function substr;

/**
 * Lines sent to and received from another process. Neither stream blocks: what the other process does not read yet
 * waits here, and this one goes on reading. Loaded before the autoloaders: plain PHP.
 *
 * @internal
 */
final class OverlayConnection
{
    /** Seconds: stream_select() rejects a wait of years, and whoever still waits then waits again */
    private const MAX_WAIT = 3_600.0;

    /** What came after the last complete line */
    private string $received = '';

    /** What the other process is still to read */
    private string $unsent = '';

    /**
     * @param resource $input
     * @param resource $output
     */
    public function __construct(
        private readonly mixed $input,
        private readonly mixed $output,
    ) {
        stream_set_blocking($input, false);
        stream_set_blocking($output, false);
    }

    /**
     * Until one of the connections can receive or flush something, another stream can be read, or a time comes
     *
     * @param list<self> $connections
     * @param list<resource> $streams
     * @param float|null $until a microtime(true)
     */
    public static function wait(array $connections, array $streams, ?float $until): void
    {
        $write = [];
        foreach ($connections as $connection) {
            $streams[] = $connection->input;
            if ($connection->unsent !== '') {
                $write[] = $connection->output;
            }
        }

        $timeout = $until === null ? self::MAX_WAIT : min(self::MAX_WAIT, max(0.0, $until - microtime(true)));
        $except = null;
        // a signal ends it with a warning
        @stream_select($streams, $write, $except, (int) $timeout, (int) (fmod($timeout, 1.0) * 1_000_000.0));
    }

    /**
     * @return list<string>|null the lines that are complete by now, null if the other process is gone
     */
    public function receive(): ?array
    {
        $chunk = fread($this->input, 65_536);
        if ($chunk === false || ($chunk === '' && feof($this->input))) {
            return null;
        }

        $lines = explode("\n", $this->received . $chunk);
        $this->received = array_pop($lines);

        return $lines;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function send(string $line): void
    {
        $this->unsent .= $line . "\n";
    }

    /**
     * Writes what the other process takes
     *
     * @return bool false if it is gone
     */
    public function flush(): bool
    {
        $written = $this->unsent === '' ? 0 : @fwrite($this->output, $this->unsent);
        if ($written === false) {
            return false;
        }

        $this->unsent = substr($this->unsent, $written);

        return true;
    }

    /**
     * @psalm-mutation-free
     */
    public function isFlushed(): bool
    {
        return $this->unsent === '';
    }
}
