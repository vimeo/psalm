<?php

declare(strict_types=1);

namespace ShimBeforeAFilePlugin;

use Override;
use Psalm\Plugin\EventHandler\AfterAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterAnalysisEvent;

if (!\interface_exists(ShimmedInterface::class, false)) {
    /** A shim declared in a condition before the class of the plugin */
    interface ShimmedInterface
    {
    }
}

/** @psalm-suppress UnusedClass */
final class ShimBeforeTheHook implements AfterAnalysisInterface
{
    #[Override]
    public static function afterAnalysis(AfterAnalysisEvent $event): void
    {
    }
}
