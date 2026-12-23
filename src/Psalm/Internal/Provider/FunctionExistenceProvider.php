<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Plugin\EventHandler\Event\FunctionExistenceProviderEvent;
use Psalm\Plugin\EventHandler\FunctionExistenceProviderInterface;
use Psalm\StatementsSource;

use function is_subclass_of;
use function strtolower;

/**
 * @internal
 */
final class FunctionExistenceProvider
{
    /** @use HookHandlersTrait<FunctionExistenceProviderEvent, ?bool> */
    use HookHandlersTrait;

    /**
     * @param class-string $class
     */
    public function registerClass(string $class): void
    {
        if (is_subclass_of($class, FunctionExistenceProviderInterface::class, true)) {
            $this->registerHandler($class::getFunctionIds(), $class::doesFunctionExist(...));
        }
    }

    public function doesFunctionExist(
        StatementsSource $statements_source,
        string $function_id,
    ): ?bool {
        foreach ($this->handlers[strtolower($function_id)] ?? [] as $function_handler) {
            $event = new FunctionExistenceProviderEvent(
                $statements_source,
                $function_id,
            );
            $function_exists = $function_handler($event);

            if ($function_exists !== null) {
                return $function_exists;
            }
        }

        return null;
    }
}
