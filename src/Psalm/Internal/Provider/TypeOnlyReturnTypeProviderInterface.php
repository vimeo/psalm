<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Override;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type\Union;

/**
 * A return type provider of Psalm's own that isn't asked when a plugin gives the type: it reports no issues, and the
 * type it gives has no data flow. Those belong in a FunctionCallEffectsInterface.
 *
 * @internal
 * @psalm-mutable
 */
interface TypeOnlyReturnTypeProviderInterface extends FunctionReturnTypeProviderInterface
{
    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union;
}
