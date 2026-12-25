<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Config;
use Psalm\Progress\Phase;

use function getenv;
use function hrtime;
use function implode;
use function max;
use function preg_match;
use function putenv;

/**
 * The time limit of a run (--timeout): past it, Psalm starts no more work and reports what it has done
 *
 * @internal
 */
final class Deadline
{
    /**
     * The deadline and the limit, as "<hrtime in nanoseconds>:<seconds>": a restarted process goes on with the
     * deadline of the one that started it, the monotonic clock being the same for both
     */
    public const ENVIRONMENT_VARIABLE = 'PSALM_DEADLINE';

    /**
     * How long a file that is processed at the deadline may still take before its worker is killed
     */
    public const GRACE_SECONDS = 5.0;

    /** in nanoseconds of hrtime() */
    private static ?int $deadline = null;

    private static int $seconds = 0;

    private static ?Phase $stopped_phase = null;

    private static int $done = 0;

    private static int $total = 0;

    /** @var list<string> */
    private static array $in_flight = [];

    /**
     * @psalm-capabilities read-globals|write-globals|io|time
     */
    public static function start(int $seconds): void
    {
        $inherited = getenv(self::ENVIRONMENT_VARIABLE);

        if ($inherited !== false && preg_match('/^([0-9]+):([1-9][0-9]*)\z/', $inherited, $matches)) {
            self::$deadline = (int) $matches[1];
            self::$seconds = (int) $matches[2];

            return;
        }

        self::$deadline = hrtime(true) + $seconds * 1_000_000_000;
        self::$seconds = $seconds;
        putenv(self::ENVIRONMENT_VARIABLE . '=' . self::$deadline . ':' . $seconds);
    }

    /**
     * @psalm-capabilities read-globals|time
     */
    public static function passed(): bool
    {
        return self::$deadline !== null && hrtime(true) >= self::$deadline;
    }

    /**
     * The seconds left before the deadline, if there is one
     *
     * @psalm-capabilities read-globals|time
     */
    public static function getRemainingSeconds(): ?float
    {
        return self::$deadline === null ? null : max(0.0, (float) (self::$deadline - hrtime(true)) / 1e9);
    }

    /**
     * Records that the deadline stopped a phase, the analysis after $done of its $total files: the scan finds the files
     * it needs as it goes
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public static function stop(Phase $phase, int $done = 0, int $total = 0): void
    {
        // the phase that was stopped first: the run starts nothing after it
        if (self::$stopped_phase !== null) {
            return;
        }

        self::$stopped_phase = $phase;
        self::$done = $done;
        self::$total = $total;
    }

    /**
     * Records a file that was still processed when its worker was killed
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public static function addInFlight(string $file_path): void
    {
        self::$in_flight[] = $file_path;
    }

    /**
     * @psalm-capabilities read-globals
     */
    public static function hasStopped(): bool
    {
        return self::$stopped_phase !== null;
    }

    public static function getSummary(Config $config): string
    {
        $summary = 'Analysis stopped after ' . self::$seconds . 's (timeout) during '
            . (self::$stopped_phase->name ?? '') . ': '
            . (self::$stopped_phase === Phase::ANALYSIS
                ? self::$done . '/' . self::$total . ' files analyzed'
                : 'no files analyzed');

        $in_flight = [];

        foreach (self::$in_flight as $file_path) {
            $in_flight[] = $config->shortenFileName($file_path);
        }

        if ($in_flight !== []) {
            $summary .= '; in flight: ' . implode(', ', $in_flight);
        }

        return $summary;
    }
}
