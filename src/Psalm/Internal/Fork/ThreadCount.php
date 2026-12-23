<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Fidry\CpuCoreCounter\CpuCoreCounter;

use function intdiv;
use function is_int;
use function preg_match;
use function substr;

/**
 * A number of worker processes: `N`, `auto` (the CPUs Psalm may use, within a CPU quota of the cgroup or
 * KUBERNETES_CPU_LIMIT), `-N` (`auto` minus N) or `N%` (N percent of `auto`)
 *
 * @internal
 */
final class ThreadCount
{
    public const VALUES = 'a positive integer, "auto", "-N" or "N%"';

    /**
     * @return int<1, max>|non-empty-string|null the number, or `auto`, `-N` or `N%`; null if $value is none of them
     * @psalm-pure
     */
    public static function parse(string $value): int|string|null
    {
        if (preg_match('/^[1-9][0-9]*$/D', $value)) {
            /** @var int<1, max> */
            return (int) $value;
        }

        if ($value === 'auto') {
            return 'auto';
        }

        if ($value !== '' && preg_match('/^(?:-[1-9][0-9]*|[1-9][0-9]?%|100%)$/D', $value)) {
            return $value;
        }

        return null;
    }

    /**
     * @param int<1, max>|non-empty-string $setting a value parse() accepts
     * @param list<string> $notices gets a line saying why the number of threads isn't the one asked for
     * @return int<1, max>
     */
    public static function resolve(int|string $setting, array &$notices, ?CpuCoreCounter $counter = null): int
    {
        if (is_int($setting)) {
            return $setting;
        }

        $cpus = ($counter ?? new CpuCoreCounter())->getAvailableForParallelisation();
        $auto = $cpus->availableCpus;

        if ($setting === 'auto') {
            $threads = $auto;
        } elseif ($setting[0] === '-') {
            $threads = $auto - (int) substr($setting, 1);
        } else {
            $threads = intdiv($auto * (int) $setting, 100);
        }

        $used = 'Using ' . ($threads > 1 ? $threads . ' threads' : '1 thread')
            . ($setting === 'auto' ? '' : ' for ' . $setting);

        if ($threads < 1) {
            $notices[] = 'Using 1 thread for ' . $setting . ': ' . ($setting[0] === '-'
                ? 'only ' . $auto . ($auto > 1 ? ' CPUs are' : ' CPU is') . ' available'
                : $setting . ' of ' . $auto . ($auto > 1 ? ' CPUs' : ' CPU') . ' is less than one');

            return 1;
        }

        if ($auto < $cpus->totalCoresCount) {
            $notices[] = $used . ': limited by a CPU limit (' . $cpus->totalCoresCount . ' CPUs detected)';
        }

        return $threads;
    }
}
