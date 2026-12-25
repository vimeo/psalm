<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\CodeLocation;
use Psalm\Plugin\EventHandler\Event\MethodExistenceProviderEvent;
use Psalm\Plugin\EventHandler\MethodExistenceProviderInterface;
use Psalm\StatementsSource;

use function strtolower;

/**
 * @internal
 */
final class MethodExistenceProvider
{
    /** @use HookHandlersTrait<MethodExistenceProviderEvent, ?bool> */
    use HookHandlersTrait;

    /**
     * @param class-string<MethodExistenceProviderInterface> $class
     */
    public function registerClass(string $class): void
    {
        $this->registerHandler($class::getClassLikeNames(), $class::doesMethodExist(...));
    }

    public function doesMethodExist(
        string $fq_classlike_name,
        string $method_name_lowercase,
        ?StatementsSource $source = null,
        ?CodeLocation $code_location = null,
    ): ?bool {
        foreach ($this->handlers[strtolower($fq_classlike_name)] ?? [] as $method_handler) {
            $event = new MethodExistenceProviderEvent(
                $fq_classlike_name,
                $method_name_lowercase,
                $source,
                $code_location,
            );
            $method_exists = $method_handler($event);

            if ($method_exists !== null) {
                return $method_exists;
            }
        }

        return null;
    }
}
