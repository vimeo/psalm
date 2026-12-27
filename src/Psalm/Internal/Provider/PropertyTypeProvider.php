<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Context;
use Psalm\Internal\Provider\PropertyTypeProvider\DomDocumentPropertyTypeProvider;
use Psalm\Plugin\EventHandler\Event\PropertyTypeProviderEvent;
use Psalm\Plugin\EventHandler\PropertyTypeProviderInterface;
use Psalm\StatementsSource;
use Psalm\Type\Union;

use function is_subclass_of;
use function strtolower;

/**
 * @internal
 */
final class PropertyTypeProvider
{
    /** @use HookHandlersTrait<PropertyTypeProviderEvent, ?Union> */
    use HookHandlersTrait;

    public function __construct()
    {
        $this->registerClass(DomDocumentPropertyTypeProvider::class);

        $this->markHandlersAsOwn();
    }

    /**
     * @param class-string $class
     */
    public function registerClass(string $class): void
    {
        if (is_subclass_of($class, PropertyTypeProviderInterface::class, true)) {
            $this->registerHandler($class::getClassLikeNames(), $class::getPropertyType(...));
        }
    }

    public function getPropertyType(
        string $fq_classlike_name,
        string $property_name,
        bool $read_mode,
        ?StatementsSource $source = null,
        ?Context $context = null,
    ): ?Union {
        foreach ($this->handlers[strtolower($fq_classlike_name)] ?? [] as $property_handler) {
            $event = new PropertyTypeProviderEvent(
                $fq_classlike_name,
                $property_name,
                $read_mode,
                $source,
                $context,
            );
            $property_type = $property_handler($event);

            if ($property_type !== null) {
                return $property_type;
            }
        }

        return null;
    }
}
