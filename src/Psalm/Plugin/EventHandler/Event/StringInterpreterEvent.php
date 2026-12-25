<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use Psalm\Codebase;

/**
 * @psalm-immutable
 * @api
 */
final readonly class StringInterpreterEvent
{
    /**
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        private string $value,
        private Codebase $codebase,
    ) {
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function getCodebase(): Codebase
    {
        return $this->codebase;
    }
}
