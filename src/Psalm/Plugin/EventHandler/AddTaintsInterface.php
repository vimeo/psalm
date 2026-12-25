<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler;

use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;

/**
 * @api
 */
interface AddTaintsInterface
{
    /**
     * Called to see what taints should be added, only when taint analysis runs
     */
    public static function addTaints(AddRemoveTaintsEvent $event): int;
}
