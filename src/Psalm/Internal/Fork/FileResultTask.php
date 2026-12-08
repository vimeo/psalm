<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Override;
use RuntimeException;

use function file_put_contents;
use function strlen;

/**
 * Runs a task and writes its serialized result to a file the parent created.
 *
 * A result sent over the worker channel is copied several times on the way: the
 * worker holds the serialized string, the framed packet and the unsent remainder,
 * and the parent buffers every chunk before it unserializes. The worker also
 * stays alive until the parent has unserialized it. A file skips the copies and
 * lets the parent stop the workers before it reads anything back.
 *
 * @internal
 * @template TResult
 * @implements Task<null, void, void>
 */
final class FileResultTask implements Task
{
    /**
     * @param Task<TResult, void, void> $task
     */
    public function __construct(private readonly Task $task, private readonly string $path)
    {
    }

    #[Override]
    public function run(Channel $channel, Cancellation $cancellation): null
    {
        $serialized = Pool::createSerializer()->serialize($this->task->run($channel, $cancellation));

        if (file_put_contents($this->path, $serialized) !== strlen($serialized)) {
            throw new RuntimeException("Could not write the worker result to {$this->path}");
        }

        return null;
    }
}
