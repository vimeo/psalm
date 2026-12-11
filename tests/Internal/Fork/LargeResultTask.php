<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Override;

use function intdiv;
use function str_repeat;
use function substr;

/**
 * @internal
 * @implements Task<string, void, void>
 */
final class LargeResultTask implements Task
{
    public function __construct(private readonly int $length)
    {
    }

    /**
     * A 36-character period, which a chunk of 1 MiB does not divide, so a lost or reordered chunk changes the string
     *
     * @psalm-pure
     */
    public static function create(int $length): string
    {
        return substr(str_repeat('abcdefghijklmnopqrstuvwxyz0123456789', intdiv($length, 36) + 1), 0, $length);
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): string
    {
        return self::create($this->length);
    }
}
