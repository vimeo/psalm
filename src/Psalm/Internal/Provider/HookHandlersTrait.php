<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Closure;
use Psalm\Internal\Perf;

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

    /**
     * @param Closure(TEvent): TResult $handler
     */
    public function registerClosure(string $name, Closure $handler): void
    {
        $hook = substr(self::class, strlen(__NAMESPACE__) + 1, -strlen('Provider'));

        $this->handlers[strtolower($name)][] = Perf\Collector::wrap($handler, $hook);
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
