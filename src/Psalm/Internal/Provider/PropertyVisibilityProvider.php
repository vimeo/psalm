<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Plugin\EventHandler\Event\PropertyVisibilityProviderEvent;
use Psalm\Plugin\EventHandler\PropertyVisibilityProviderInterface;
use Psalm\StatementsSource;

use function strtolower;

/**
 * @internal
 */
final class PropertyVisibilityProvider
{
    /** @use HookHandlersTrait<PropertyVisibilityProviderEvent, ?bool> */
    use HookHandlersTrait;

    /**
     * @param class-string<PropertyVisibilityProviderInterface> $class
     */
    public function registerClass(string $class): void
    {
        $this->registerHandler($class::getClassLikeNames(), $class::isPropertyVisible(...));
    }

    public function isPropertyVisible(
        StatementsSource $source,
        string $fq_classlike_name,
        string $property_name,
        bool $read_mode,
        Context $context,
        CodeLocation $code_location,
    ): ?bool {
        foreach ($this->handlers[strtolower($fq_classlike_name)] ?? [] as $property_handler) {
            $event = new PropertyVisibilityProviderEvent(
                $source,
                $fq_classlike_name,
                $property_name,
                $read_mode,
                $context,
                $code_location,
            );
            $property_visible = $property_handler($event);

            if ($property_visible !== null) {
                return $property_visible;
            }
        }

        return null;
    }
}
