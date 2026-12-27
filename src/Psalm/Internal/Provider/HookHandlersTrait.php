<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Closure;
use Psalm\Internal\Perf;

use function array_splice;
use function count;
use function strlen;
use function strtolower;
use function substr;

/**
 * The handlers of a provider hook, by the lowercase name of the function or class they are registered for
 *
 * @internal
 * @template TEvent of object
 * @template TResult
 */
trait HookHandlersTrait
{
    /** @var array<lowercase-string, list<Closure(TEvent): TResult>> */
    private array $handlers = [];

    /** @var array<lowercase-string, int> how many handlers at the end of each list are Psalm's own */
    private array $own_handler_counts = [];

    /**
     * @param Closure(TEvent): TResult $handler
     */
    public function registerClosure(string $name, Closure $handler): void
    {
        $hook = substr(self::class, strlen(__NAMESPACE__) + 1, -strlen('Provider'));
        $name = strtolower($name);
        $handlers = $this->handlers[$name] ?? [];

        // the handlers of plugins come before Psalm's own, so a plugin can give a more precise answer
        array_splice($handlers, count($handlers) - ($this->own_handler_counts[$name] ?? 0), 0, [
            Perf\Collector::wrap($handler, $hook),
        ]);

        $this->handlers[$name] = $handlers;
    }

    /**
     * Called at the end of the constructor: the handlers registered so far are Psalm's own
     *
     * @psalm-capabilities read-props|write-this-props
     */
    private function markHandlersAsOwn(): void
    {
        foreach ($this->handlers as $name => $handlers) {
            $this->own_handler_counts[$name] = count($handlers);
        }
    }

    /**
     * @psalm-mutation-free
     */
    public function has(string $name): bool
    {
        return isset($this->handlers[strtolower($name)]);
    }

    /**
     * @param array<string> $names
     * @param Closure(TEvent): TResult $handler
     */
    private function registerHandler(array $names, Closure $handler): void
    {
        foreach ($names as $name) {
            $this->registerClosure($name, $handler);
        }
    }
}
