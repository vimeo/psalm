<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Plugin\EventHandler\Event\MethodCapabilitiesProviderEvent;
use Psalm\Plugin\EventHandler\MethodCapabilitiesProviderInterface;
use Psalm\StatementsSource;
use Psalm\Storage\Capabilities;

use function is_subclass_of;
use function strtolower;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class MethodCapabilitiesProvider
{
    /** @use HookHandlersTrait<MethodCapabilitiesProviderEvent, CapabilitySet|null> */
    use HookHandlersTrait;

    /**
     * @param class-string $class
     */
    public function registerClass(string $class): void
    {
        if (is_subclass_of($class, MethodCapabilitiesProviderInterface::class, true)) {
            $this->registerHandler($class::getClassLikeNames(), $class::getMethodCapabilities(...));
        }
    }

    /**
     * @return CapabilitySet|null
     */
    public function getMethodCapabilities(
        StatementsSource $statements_source,
        string $fq_classlike_name,
        string $method_name,
        string $called_fq_classlike_name,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        CodeLocation $code_location,
    ): ?int {
        foreach ($this->handlers[strtolower($fq_classlike_name)] ?? [] as $class_handler) {
            $result = $class_handler(new MethodCapabilitiesProviderEvent(
                $statements_source,
                $fq_classlike_name,
                strtolower($method_name),
                $called_fq_classlike_name,
                $stmt,
                $context,
                $code_location,
            ));

            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }
}
