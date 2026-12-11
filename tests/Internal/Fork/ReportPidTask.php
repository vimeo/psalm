<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Amp\TimeoutCancellation;
use Override;

use function Amp\delay;
use function file_get_contents;
use function file_put_contents;
use function getmypid;

/**
 * @internal
 * @implements Task<WorkerResult, void, void>
 */
final class ReportPidTask implements Task
{
    /**
     * @param ?string $barrier an empty file: the first worker to run the task writes "waiting" to it, then waits until
     *                         the parent writes "release"
     */
    public function __construct(private readonly ?string $barrier = null)
    {
    }

    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): WorkerResult
    {
        if ($this->barrier !== null && file_get_contents($this->barrier) === '') {
            file_put_contents($this->barrier, 'waiting');
            $timeout = new TimeoutCancellation(5, 'The barrier was not released');
            while (file_get_contents($this->barrier) !== 'release') {
                delay(0.01, cancellation: $timeout);
            }
        }

        return new WorkerResult((int) getmypid());
    }
}
