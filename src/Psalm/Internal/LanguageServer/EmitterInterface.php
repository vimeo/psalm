<?php

declare(strict_types=1);

namespace Psalm\Internal\LanguageServer;

/**
 * Event Emitter Interface
 *
 * Anything that accepts listeners and emits events should implement this
 * interface.
 *
 * @copyright Copyright (C) fruux GmbH (https://fruux.com/)
 * @author Evert Pot (http://evertpot.com/)
 * @license http://sabre.io/license/ Modified BSD License
 * @psalm-mutable
 */
interface EmitterInterface
{
    /**
     * Subscribe to an event.
     */
    public function on(string $eventName, callable $callBack): void;

    /**
     * Calls the listeners of an event, in the order they subscribed.
     *
     * @param list<mixed> $arguments
     */
    public function emit(string $eventName, array $arguments = []): void;

    /**
     * Removes a specific listener from an event.
     *
     * If the listener could not be found, this method will return false. If it
     * was removed it will return true.
     *
     * @psalm-suppress PossiblyUnusedReturnValue
     */
    public function removeListener(string $eventName, callable $listener): bool;
}
