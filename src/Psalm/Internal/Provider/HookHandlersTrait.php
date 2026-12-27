<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Closure;
use Psalm\Internal\Perf;

use function strlen;
use function strtolower;
use function substr;

/**
 * The handlers of a provider hook, by the lowercase name of the function or class they are registered for: the answer
 * of a plugin comes before Psalm's own, and that one before an override of `.phpstorm.meta.php`
 *
 * @internal
 * @template TEvent of object
 * @template TResult
 */
trait HookHandlersTrait
{
    /** @var array<lowercase-string, list<Closure(TEvent): TResult>> those of plugins */
    private array $handlers = [];

    /** @var array<lowercase-string, list<Closure(TEvent): TResult>> */
    private array $own_handlers = [];

    /** @var array<lowercase-string, list<Closure(TEvent): TResult>> */
    private array $meta_handlers = [];

    /**
     * @param Closure(TEvent): TResult $handler
     */
    public function registerClosure(string $name, Closure $handler): void
    {
        $this->handlers[strtolower($name)][] = self::wrapHandler($handler);
    }

    /**
     * Registers an override of `.phpstorm.meta.php`
     *
     * @param Closure(TEvent): TResult $handler
     */
    public function registerMetaClosure(string $name, Closure $handler): void
    {
        $this->meta_handlers[strtolower($name)][] = self::wrapHandler($handler);
    }

    /**
     * @param Closure(TEvent): TResult $handler
     * @return Closure(TEvent): TResult
     */
    private static function wrapHandler(Closure $handler): Closure
    {
        return Perf\Collector::wrap(
            $handler,
            substr(self::class, strlen(__NAMESPACE__) + 1, -strlen('Provider')),
        );
    }

    /**
     * @param array<string> $names
     * @param Closure(TEvent): TResult $handler
     */
    private function registerOwnHandler(array $names, Closure $handler): void
    {
        $handler = self::wrapHandler($handler);

        foreach ($names as $name) {
            $this->own_handlers[strtolower($name)][] = $handler;
        }
    }

    /**
     * The first answer of the handlers that isn't null
     *
     * @param list<Closure[_](TEvent): TResult> $handlers
     * @param TEvent $event
     * @return TResult|null
     * @psalm-pure
     */
    private function ask(array $handlers, object $event): mixed
    {
        foreach ($handlers as $handler) {
            $answer = $handler($event);

            if ($answer !== null) {
                return $answer;
            }
        }

        return null;
    }

    /**
     * @psalm-mutation-free
     */
    public function has(string $name): bool
    {
        $name = strtolower($name);

        return isset($this->handlers[$name]) || isset($this->own_handlers[$name]) || isset($this->meta_handlers[$name]);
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
