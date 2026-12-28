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
        $this->registerOwnHandler(
            DomDocumentPropertyTypeProvider::getClassLikeNames(),
            DomDocumentPropertyTypeProvider::getPropertyType(...),
        );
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
        if (!$this->has($fq_classlike_name)) {
            return null;
        }

        $class_name = strtolower($fq_classlike_name);
        $event = new PropertyTypeProviderEvent(
            $fq_classlike_name,
            $property_name,
            $read_mode,
            $source,
            $context,
        );

        return $this->ask($this->handlers[$class_name] ?? [], $event)
            ?? $this->ask($this->own_handlers[$class_name] ?? [], $event)
            ?? $this->ask($this->meta_handlers[$class_name] ?? [], $event);
    }
}
