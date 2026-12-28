<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;

/**
 * What Psalm does at every call of a function, whoever gives the type of the call: it reports the issues of the call
 * and adds its data flow
 *
 * @internal
 * @psalm-mutable
 */
interface FunctionCallEffectsInterface
{
    /**
     * @return array<lowercase-string>
     */
    public static function getFunctionIds(): array;

    /**
     * @return array<string, DataFlowNode> the nodes the returned value comes from, by their ids; they are
     *                                     added to the type a provider gives
     */
    public static function applyCallEffects(FunctionReturnTypeProviderEvent $event): array;
}
