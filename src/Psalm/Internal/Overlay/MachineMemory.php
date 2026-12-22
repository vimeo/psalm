<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use Fidry\CpuCoreCounter\Executor\ProcOpenExecutor;

use function array_filter;
use function dirname;
use function explode;
use function file_get_contents;
use function in_array;
use function min;
use function preg_match;
use function strlen;

use const PHP_OS_FAMILY;

/**
 * The memory the processes of this machine, or of the container this one runs in, can take together
 *
 * @internal
 */
final class MachineMemory
{
    /**
     * @param string $root the directory that has /proc and /sys
     * @return int|null bytes, null if it is not known
     */
    public static function getLimit(string $root = ''): ?int
    {
        $limits = self::getCgroupLimits($root);

        if (preg_match('/^MemTotal:\s+(\d+) kB/m', (string) @file_get_contents($root . '/proc/meminfo'), $matches)) {
            $limits[] = (int) $matches[1] * 1_024;
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            $limits[] = (int) ((new ProcOpenExecutor())->execute('/usr/sbin/sysctl -n hw.memsize')[0] ?? '');
        }

        // 0 is a file that is not there, or that says "max"
        $limits = array_filter($limits);

        return $limits ? min($limits) : null;
    }

    /**
     * The limits of the cgroup of this process and of those it is in, at the usual mount points. In a container the
     * path can be one of the host: then only the root is there, which is the cgroup of the container.
     *
     * @return list<int>
     */
    private static function getCgroupLimits(string $root): array
    {
        $limits = [];

        foreach (explode("\n", (string) @file_get_contents($root . '/proc/self/cgroup')) as $line) {
            // "0::/path" of v2, "4:memory:/path" of v1
            [, $controllers, $path] = explode(':', $line, 3) + ['', '', ''];

            if ($controllers === '' && $path !== '') {
                $mount = $root . '/sys/fs/cgroup';
                $file = '/memory.max';
            } elseif (in_array('memory', explode(',', $controllers), true)) {
                $mount = $root . '/sys/fs/cgroup/memory';
                $file = '/memory.limit_in_bytes';
            } else {
                continue;
            }

            for (; strlen($path) > 1; $path = dirname($path)) {
                $limits[] = (int) @file_get_contents($mount . $path . $file);
            }
            $limits[] = (int) @file_get_contents($mount . $file);
        }

        return $limits;
    }
}
