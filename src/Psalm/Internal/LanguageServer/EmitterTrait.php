<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer;

use Override;

use function array_search;

/**
 * Event Emitter Trait
 *
 * This trait contains all the basic functions to implement an
 * EventEmitterInterface.
 *
 * Using the trait + interface allows you to add EventEmitter capabilities
 * without having to change your base-class.
 *
 * @psalm-mutable
 * @copyright Copyright (C) fruux GmbH (https://fruux.com/)
 * @author Evert Pot (http://evertpot.com/)
 * @license http://sabre.io/license/ Modified BSD License
 * @internal
 */
trait EmitterTrait
{
    /**
     * @var array<string, array<int, callable>>
     */
    private array $listeners = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function on(string $eventName, callable $callBack): void
    {
        $this->listeners[$eventName][] = $callBack;
    }

    /**
     * @param list<mixed> $arguments
     */
    #[Override]
    public function emit(string $eventName, array $arguments = []): void
    {
        foreach ($this->listeners[$eventName] ?? [] as $listener) {
            $listener(...$arguments);
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function removeListener(string $eventName, callable $listener): bool
    {
        $index = array_search($listener, $this->listeners[$eventName] ?? [], true);
        if ($index === false) {
            return false;
        }

        unset($this->listeners[$eventName][$index]);

        return true;
    }
}
