<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Amp\TimeoutCancellation;
use Override;
use RuntimeException;

use function Amp\delay;
use function getmypid;

/**
 * @internal
 * @psalm-api
 * @implements Task<null, true, array{string, int}>
 */
final class FailingWorkerTask implements Task
{
    public function __construct(private readonly string $file)
    {
    }

    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): null
    {
        $channel->send([$this->file, (int) getmypid()]);
        $channel->receive(new TimeoutCancellation(5));

        if ($this->file === 'fail') {
            throw new RuntimeException('task failed');
        }

        if ($this->file === 'wait') {
            delay(5, cancellation: $cancellation);
        }

        return null;
    }
}
