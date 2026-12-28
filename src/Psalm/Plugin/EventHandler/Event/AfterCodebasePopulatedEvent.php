<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler\Event;

use Psalm\Codebase;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionStorage;

/**
 * @api
 */
final readonly class AfterCodebasePopulatedEvent
{
    /**
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        private Codebase $codebase,
    ) {
    }

    /**
     * @psalm-mutation-free
     */
    public function getCodebase(): Codebase
    {
        return $this->codebase;
    }

    /**
     * Says that only command-line processes load the class-like or the function (e.g. those of a test suite), so its
     * code only runs from the command line, whatever it overrides. It also holds for the class-likes extending or
     * implementing it, but not for the classes using it as a trait. Unlike `@psalm-cli-only`, it doesn't make Psalm
     * report the code calling it.
     */
    public function markAsCliOnlyLoaded(ClassLikeStorage|FunctionStorage $storage): void
    {
        $storage->cli_only_loaded = true;
    }
}
