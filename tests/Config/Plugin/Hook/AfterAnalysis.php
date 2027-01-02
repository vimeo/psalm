<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin\Hook;

use Override;
use Psalm\Plugin\EventHandler\AfterAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterAnalysisEvent;

/**
 * @psalm-immutable
 */
final class AfterAnalysis implements AfterAnalysisInterface
{
    /**
     * Called after analysis is complete
     *
     * @psalm-mutation-free
     */
    #[Override]
    public static function afterAnalysis(AfterAnalysisEvent $event): void
    {
        $source_control_info = $event->getSourceControlInfo();
        if ($source_control_info) {
            $source_control_info->toArray();
        }
    }
}
