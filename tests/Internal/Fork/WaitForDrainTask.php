<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Amp\TimeoutCancellation;
use Override;

/**
 * @internal
 * @psalm-api
 * @implements Task<string, true, string>
 */
final class WaitForDrainTask implements Task
{
    public static bool $wait_when_finalizing = false;

    public function __construct(private readonly string $input)
    {
    }

    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): string
    {
        if ($this->input === 'wait-for-result') {
            self::$wait_when_finalizing = true;
        }

        if ($this->input === 'wait') {
            $channel->send($this->input);
            $channel->receive(new TimeoutCancellation(5));
        }

        return $this->input;
    }
}
