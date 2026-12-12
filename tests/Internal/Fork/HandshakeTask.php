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
 * Sends its input and its process id to the parent and waits for the reply: then fails on "fail", runs on for 5 seconds
 * on "slow", and returns its input otherwise
 *
 * @internal
 * @psalm-api
 * @implements Task<string, true, array{string, int}>
 */
final class HandshakeTask implements Task
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(private readonly string $input)
    {
    }

    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): string
    {
        $channel->send([$this->input, (int) getmypid()]);
        $channel->receive(new TimeoutCancellation(5));

        if ($this->input === 'fail') {
            throw new RuntimeException('task failed');
        }

        if ($this->input === 'slow') {
            delay(5, cancellation: $cancellation);
        }

        return $this->input;
    }
}
