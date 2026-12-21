<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer\Client\Progress;

use LogicException;

/**
 * A task shown by the client, which goes through begin(), any number of update(), and end()
 *
 * @internal
 */
abstract class AbstractProgress
{
    private const STATUS_INACTIVE = 'inactive';
    private const STATUS_ACTIVE = 'active';
    private const STATUS_FINISHED = 'finished';

    private string $status = self::STATUS_INACTIVE;

    final public function begin(string $title, string $message): void
    {
        if ($this->status === self::STATUS_ACTIVE) {
            throw new LogicException('Progress has already been started');
        }

        if ($this->status === self::STATUS_FINISHED) {
            throw new LogicException('Progress has already been finished');
        }

        $this->notifyBegin($title, $message);

        $this->status = self::STATUS_ACTIVE;
    }

    final public function update(string $message): void
    {
        $this->assertActive();
        $this->notifyUpdate($message);
    }

    final public function end(string $message): void
    {
        $this->assertActive();
        $this->notifyEnd($message);

        $this->status = self::STATUS_FINISHED;
    }

    abstract protected function notifyBegin(string $title, string $message): void;

    abstract protected function notifyUpdate(string $message): void;

    abstract protected function notifyEnd(string $message): void;

    /**
     * @psalm-capabilities read-props
     */
    private function assertActive(): void
    {
        if ($this->status === self::STATUS_FINISHED) {
            throw new LogicException('Progress has already been finished');
        }

        if ($this->status === self::STATUS_INACTIVE) {
            throw new LogicException('Progress has not been started yet');
        }
    }
}
