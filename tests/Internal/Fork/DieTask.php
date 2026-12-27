<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Override;
use RuntimeException;

use function clearstatcache;
use function explode;
use function fclose;
use function file_exists;
use function file_put_contents;
use function flock;
use function fopen;
use function getmypid;
use function ini_set;
use function memory_get_usage;
use function posix_kill;
use function rename;
use function str_repeat;
use function usleep;

use const LOCK_EX;
use const SIGKILL;

/**
 * The input is "<action>:<dir>". "next" returns at once. "outlive" returns once the process of another worker, which
 * locks "<dir>/lock", is gone. The other actions take this lock, then "hold" returns and the rest end the process.
 *
 * @implements Task<string, never, never>
 */
final readonly class DieTask implements Task
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(private string $input)
    {
    }

    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): string
    {
        [$action, $dir] = explode(':', $this->input, 2);

        if ($action === 'outlive') {
            for ($i = 0; $i < 10_000 && !file_exists($dir . '/locked'); $i++) {
                usleep(1_000);
                clearstatcache();
            }

            self::waitForTheEndOfTheProcess($dir);
        } elseif ($action !== 'next') {
            /** @var resource|null $lock kept open until the process ends */
            static $lock = null;
            $lock = self::lock($dir);

            file_put_contents($dir . '/pid', getmypid());
            rename($dir . '/pid', $dir . '/locked');
        }

        match ($action) {
            'exit' => exit(0),
            'fatal' => self::runOutOfMemory(),
            'signal' => posix_kill((int) getmypid(), SIGKILL),
            default => null,
        };

        return $action;
    }

    public static function waitForTheEndOfTheProcess(string $dir): void
    {
        fclose(self::lock($dir));
    }

    /**
     * @return resource
     */
    private static function lock(string $dir): mixed
    {
        $lock = fopen($dir . '/lock', 'c');

        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not lock');
        }

        return $lock;
    }

    private static function runOutOfMemory(): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1_024 * 1_024));
        str_repeat('a', 64 * 1_024 * 1_024);
    }
}
