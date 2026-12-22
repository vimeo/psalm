<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use function fmod;
use function fopen;
use function fwrite;
use function ini_get;
use function max;
use function microtime;
use function min;
use function stream_select;
use function strlen;
use function substr;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;
use const STDERR;
use const STDOUT;

/**
 * What the processes of overlay mode have in common with those they start. Loaded before the autoloaders: plain PHP.
 *
 * @internal
 */
final class OverlayProcess
{
    /** Seconds. stream_select() rejects a wait of years; whoever still waits after an hour waits again. */
    private const MAX_WAIT = 3_600.0;

    /** @var resource|null */
    private static mixed $answers = null;

    /**
     * The descriptor on which a process answers the one that started it. Code of the project can print to STDOUT, but
     * Windows passes no other descriptor on.
     *
     * @psalm-pure
     */
    public static function getAnswersDescriptor(): int
    {
        return DIRECTORY_SEPARATOR === '/' ? 3 : 1;
    }

    /**
     * PHP as it runs here. The caches are keyed on the functions it has.
     *
     * @return non-empty-list<string>
     * @psalm-capabilities read-globals
     */
    public static function getPhpCommand(): array
    {
        return [PHP_BINARY, '-d', 'disable_functions=' . (string) ini_get('disable_functions')];
    }

    /**
     * Until a stream is ready, or a time (a microtime(true)) comes: $read and $write then hold those that are
     *
     * @param array<array-key, resource> $read
     * @param array<array-key, resource> $write
     */
    public static function wait(array &$read, array &$write, ?float $until): void
    {
        $timeout = $until === null ? self::MAX_WAIT : min(self::MAX_WAIT, max(0.0, $until - microtime(true)));
        $except = null;
        $microseconds = (int) (fmod($timeout, 1.0) * 1_000_000.0);

        if (@stream_select($read, $write, $except, (int) $timeout, $microseconds) === false) {
            // a signal
            $read = [];
            $write = [];
        }
    }

    /**
     * Writes all of it, which takes as long as the reader does
     *
     * @param resource $stream
     * @return bool false if nobody reads it
     */
    public static function write(mixed $stream, string $text): bool
    {
        $length = strlen($text);
        for ($offset = 0; $offset < $length; $offset += $written) {
            $written = @fwrite($stream, substr($text, $offset, 65_536));

            if ($written === false) {
                return false;
            }

            if ($written === 0) {
                // the reader made its end of the pipe non-blocking, and it is full
                usleep(1_000);
            }
        }

        return true;
    }

    /**
     * For proc_open()
     *
     * @psalm-pure
     * @param resource|list{'pipe', 'r'} $stdin
     * @return array<int, resource|list{'pipe', 'r'|'w'}>
     */
    public static function getDescriptors(mixed $stdin): array
    {
        return [self::getAnswersDescriptor() => ['pipe', 'w']] + [0 => $stdin, 1 => STDERR, 2 => STDERR];
    }

    /**
     * Where a process that another one started writes its answers
     *
     * @return resource
     */
    public static function getAnswers(): mixed
    {
        if (self::$answers === null) {
            $descriptor = self::getAnswersDescriptor();
            $answers = $descriptor === 1 ? STDOUT : @fopen('php://fd/' . $descriptor, 'w');
            self::$answers = $answers === false ? STDERR : $answers;
        }

        return self::$answers;
    }
}
