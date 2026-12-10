<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use WeakReference;

final class WorkerResult
{
    /** @var WeakReference<self>|null */
    private static ?WeakReference $previous = null;

    public readonly bool $hadLivePredecessor;

    public function __construct(public readonly int $pid)
    {
        $this->hadLivePredecessor = false;
    }

    /**
     * @return array{pid: int}
     * @psalm-capabilities read-props
     */
    public function __serialize(): array
    {
        return ['pid' => $this->pid];
    }

    /** @param array{pid: int} $data */
    public function __unserialize(array $data): void
    {
        $this->pid = $data['pid'];
        $this->hadLivePredecessor = self::$previous?->get() !== null;
        self::$previous = WeakReference::create($this);
    }
}
