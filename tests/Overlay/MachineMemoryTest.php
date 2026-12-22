<?php

declare(strict_types=1);

namespace Psalm\Tests\Overlay;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Overlay\MachineMemory;
use Symfony\Component\Filesystem\Filesystem;

use function sys_get_temp_dir;
use function uniqid;

final class MachineMemoryTest extends TestCase
{
    private const GB = 1024 * 1024 * 1024;

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('provideMachines')]
    public function testTheSmallestLimitCounts(array $files, int $gigabytes): void
    {
        $filesystem = new Filesystem();
        $root = sys_get_temp_dir() . '/PsalmMachine_' . uniqid();
        $files += ['/proc/meminfo' => "MemTotal:       16777216 kB\nMemFree:         1000000 kB\n"];

        try {
            foreach ($files as $path => $contents) {
                $filesystem->dumpFile($root . $path, $contents);
            }

            $this->assertSame($gigabytes * self::GB, MachineMemory::getLimit($root));
        } finally {
            $filesystem->remove($root);
        }
    }

    /**
     * On a machine with 16 GB
     *
     * @return iterable<string, array{array<string, string>, int}>
     * @psalm-pure
     */
    public static function provideMachines(): iterable
    {
        yield 'no cgroups' => [[], 16];
        yield 'v2, no limit' => [
            [
                '/proc/self/cgroup' => "0::/user.slice/session.scope\n",
                '/sys/fs/cgroup/user.slice/memory.max' => "max\n",
                '/sys/fs/cgroup/user.slice/session.scope/memory.max' => "max\n",
            ],
            16,
        ];
        yield 'v2, the limit of the process' => [
            [
                '/proc/self/cgroup' => "0::/ci.slice/job.scope\n",
                '/sys/fs/cgroup/ci.slice/memory.max' => "max\n",
                '/sys/fs/cgroup/ci.slice/job.scope/memory.max' => (string) (2 * self::GB) . "\n",
            ],
            2,
        ];
        yield 'v2, a smaller limit further up' => [
            [
                '/proc/self/cgroup' => "0::/ci.slice/job.scope\n",
                '/sys/fs/cgroup/ci.slice/memory.max' => (string) (3 * self::GB) . "\n",
                '/sys/fs/cgroup/ci.slice/job.scope/memory.max' => (string) (4 * self::GB) . "\n",
            ],
            3,
        ];
        yield 'v2, the root of a container' => [
            [
                '/proc/self/cgroup' => "0::/\n",
                '/sys/fs/cgroup/memory.max' => (string) (5 * self::GB) . "\n",
            ],
            5,
        ];
        yield 'v1, the limit of the process' => [
            [
                '/proc/self/cgroup' => "5:cpu,cpuacct:/other\n4:memory:/ci/job\n0::/ci/job\n",
                '/sys/fs/cgroup/memory/memory.limit_in_bytes' => "9223372036854771712\n",
                '/sys/fs/cgroup/memory/ci/job/memory.limit_in_bytes' => (string) (6 * self::GB) . "\n",
            ],
            6,
        ];
        yield 'v1, a container with the path of the host' => [
            [
                '/proc/self/cgroup' => "4:memory:/docker/0123456789ab\n",
                '/sys/fs/cgroup/memory/memory.limit_in_bytes' => (string) (7 * self::GB) . "\n",
            ],
            7,
        ];
    }
}
