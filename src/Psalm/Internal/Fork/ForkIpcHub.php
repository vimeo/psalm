<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Amp\Cancellation;
use Amp\Parallel\Ipc\IpcHub;
use Amp\Parallel\Ipc\LocalIpcHub;
use Amp\Socket\ResourceSocket;
use Closure;
use Override;
use WeakMap;

use function fclose;
use function getmypid;
use function is_resource;

/**
 * A forked worker inherits the parent's ends of the connections to the workers forked before it. When it exits, amphp's
 * destructors shut these connections down for every process that holds them: the other workers and the parent would see
 * them closed. So the worker first closes its copies, which leaves the connections open.
 *
 * @internal
 */
final readonly class ForkIpcHub implements IpcHub
{
    private LocalIpcHub $hub;

    private int|false $owner;

    /** @var WeakMap<ResourceSocket, true> */
    private WeakMap $accepted;

    public function __construct()
    {
        $this->hub = new LocalIpcHub();
        $this->owner = getmypid();
        $this->accepted = new WeakMap();
    }

    #[Override]
    public function accept(string $key, ?Cancellation $cancellation = null): ResourceSocket
    {
        $socket = $this->hub->accept($key, $cancellation);
        $this->accepted[$socket] = true;

        return $socket;
    }

    /**
     * ForkContext::start() calls it in the worker only, to connect to the parent
     */
    #[Override]
    public function getUri(): string
    {
        if (getmypid() !== $this->owner) {
            foreach ($this->accepted as $socket => $_) {
                $resource = $socket->getResource();

                if (is_resource($resource)) {
                    fclose($resource);
                }
            }
        }

        return $this->hub->getUri();
    }

    #[Override]
    public function generateKey(): string
    {
        return $this->hub->generateKey();
    }

    #[Override]
    public function close(): void
    {
        $this->hub->close();
    }

    #[Override]
    public function isClosed(): bool
    {
        return $this->hub->isClosed();
    }

    #[Override]
    public function onClose(Closure $onClose): void
    {
        $this->hub->onClose($onClose);
    }
}
