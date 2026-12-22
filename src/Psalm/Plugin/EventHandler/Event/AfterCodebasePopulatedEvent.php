<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use Psalm\Codebase;

/**
 * @psalm-immutable
 * @api
 */
final class AfterCodebasePopulatedEvent
{
    /**
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
    ) {
    }

    public function getCodebase(): Codebase
    {
        return $this->codebase;
    }
}
