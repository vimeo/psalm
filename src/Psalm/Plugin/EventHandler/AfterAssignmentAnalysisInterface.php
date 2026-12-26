<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler;

use Psalm\Plugin\EventHandler\Event\AfterAssignmentAnalysisEvent;

/**
 * @internal
 * @psalm-mutable
 */
interface AfterAssignmentAnalysisInterface
{
    /**
     * Called after a value was assigned to a target: once for each target of a destructuring or a `foreach`
     */
    public static function afterAssignmentAnalysis(AfterAssignmentAnalysisEvent $event): void;
}
