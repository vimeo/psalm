<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use Psalm\Internal\Perf\Collector;
use WeakMap;

use function array_pop;
use function intdiv;

/**
 * Counts, in the caps of the performance profile, the argument expressions analysed again in the same live context
 * and loop pass (the call was analysed again for another type of its receiver, for example):
 * - `measure.args.analyzed`: every argument expression analysed;
 * - `measure.args.repeated`: those analysed again;
 * - `measure.args.repeated_closures`: the closures among the repeated analyses that run inside no other one;
 * - `measure.args.repeated_ms`: the wall time of those outermost repeated analyses, in milliseconds.
 *
 * A loop analyses its body again in the same context, so the loop pass tells its passes apart.
 *
 * @internal
 */
final class ArgumentReanalysisCounter
{
    /** @var ?WeakMap<object, int> */
    private static ?WeakMap $contexts = null;

    /** @var ?WeakMap<object, string> the context token and loop pass each argument was last analysed in */
    private static ?WeakMap $nodes = null;

    private static int $tokens = 0;

    /** How many repeated analyses are running, one inside the other */
    private static int $repeat_depth = 0;

    /** @var list<int> start of each argument analysis running: 0 when not repeated, -1 when nested in a repeated one */
    private static array $starts = [];

    /** Nanoseconds of repeated analyses not yet counted as a whole millisecond */
    private static int $pending_ns = 0;

    public static function start(object $node, object $context, int $loop_pass, bool $is_closure): void
    {
        self::$contexts ??= new WeakMap();
        self::$nodes ??= new WeakMap();

        $token = (self::$contexts[$context] ??= ++self::$tokens) . ':' . $loop_pass;
        $repeated = (self::$nodes[$node] ?? null) === $token;
        self::$nodes[$node] = $token;

        Collector::cap('measure.args.analyzed');

        if (!$repeated) {
            self::$starts[] = 0;

            return;
        }

        Collector::cap('measure.args.repeated');

        if (self::$repeat_depth++ > 0) {
            self::$starts[] = -1;

            return;
        }

        if ($is_closure) {
            Collector::cap('measure.args.repeated_closures');
        }

        self::$starts[] = Collector::nowNs();
    }

    public static function end(): void
    {
        $start = array_pop(self::$starts);

        if ($start === null || $start === 0) {
            return;
        }

        self::$repeat_depth--;

        if ($start < 0) {
            return;
        }

        self::$pending_ns += Collector::nowNs() - $start;

        for ($ms = intdiv(self::$pending_ns, 1_000_000); $ms > 0; $ms--) {
            Collector::cap('measure.args.repeated_ms');
        }

        self::$pending_ns %= 1_000_000;
    }

    /** For tests */
    public static function reset(): void
    {
        self::$contexts = null;
        self::$nodes = null;
        self::$repeat_depth = 0;
        self::$starts = [];
        self::$pending_ns = 0;
    }
}
