<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use LogicException;
use Override;

use function count;
use function fopen;
use function getmypid;
use function glob;
use function hrtime;
use function is_file;
use function touch;
use function usleep;

/**
 * Every worker creates the file "pid.<its pid>" and waits for the others to do the same. Then the first worker
 * finishes, and the others wait until the file "go" exists, for 5 seconds at most.
 *
 * @internal
 * @implements Task<string, void, void>
 */
final class FirstOneFinishesTask implements Task
{
    public function __construct(
        private readonly string $dir,
        private readonly int $workers,
        private readonly bool $first_fails = false,
    ) {
    }

    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): string
    {
        touch($this->dir . '/pid.' . (int) getmypid());

        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $pids = glob($this->dir . '/pid.*');
            if ($pids !== false && count($pids) >= $this->workers) {
                break;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        if (@fopen($this->dir . '/first', 'x') !== false) {
            if ($this->first_fails) {
                throw new LogicException('the first worker fails');
            }

            return 'first';
        }

        $deadline = hrtime(true) + 5_000_000_000;
        while (!is_file($this->dir . '/go')) {
            if (hrtime(true) > $deadline) {
                return 'timed out';
            }

            usleep(10_000);
        }

        return 'waited';
    }
}
