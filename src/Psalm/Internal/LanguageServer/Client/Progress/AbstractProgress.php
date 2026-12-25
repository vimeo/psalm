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

    /** @var self::STATUS_* */
    private string $status = self::STATUS_INACTIVE;

    final public function begin(string $title, string $message): void
    {
        $this->changeStatus(self::STATUS_INACTIVE, self::STATUS_ACTIVE);
        $this->notifyBegin($title, $message);
    }

    final public function update(string $message): void
    {
        $this->changeStatus(self::STATUS_ACTIVE, self::STATUS_ACTIVE);
        $this->notifyUpdate($message);
    }

    final public function end(string $message): void
    {
        $this->changeStatus(self::STATUS_ACTIVE, self::STATUS_FINISHED);
        $this->notifyEnd($message);
    }

    abstract protected function notifyBegin(string $title, string $message): void;

    abstract protected function notifyUpdate(string $message): void;

    abstract protected function notifyEnd(string $message): void;

    /**
     * @param self::STATUS_* $from
     * @param self::STATUS_* $to
     * @psalm-external-mutation-free
     */
    private function changeStatus(string $from, string $to): void
    {
        if ($this->status !== $from) {
            throw new LogicException("The progress is $this->status, not $from");
        }

        $this->status = $to;
    }
}
