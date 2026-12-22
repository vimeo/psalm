<?php

declare(strict_types=1);

namespace Psalm\Tests\Overlay;

use Closure;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Overlay\Worker;

use function function_exists;
use function getenv;
use function microtime;
use function sys_get_temp_dir;
use function usleep;

use const PHP_BINARY;

final class WorkerTest extends TestCase
{
    public function testASpawnedWorkerCanBeKilledTwice(): void
    {
        $start = microtime(true);
        $worker = Worker::spawn([PHP_BINARY, '-r', 'sleep(30);'], sys_get_temp_dir(), getenv(), '');

        $worker->kill();
        $worker->kill();

        $this->assertLessThan(20.0, microtime(true) - $start, 'it waited for the process to end by itself');
    }

    public function testAForkedWorkerCanBeKilledTwice(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('Needs pcntl and posix');
        }

        $worker = Worker::fork(static function (Closure $_): void {
            usleep(30_000_000);
        });

        $worker->kill();
        $worker->kill();

        $this->assertNull($worker->receive());
        $this->assertTrue($worker->closed);
    }
}
