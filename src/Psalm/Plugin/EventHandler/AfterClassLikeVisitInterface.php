<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler;

use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;

/**
 * @api
 */
interface AfterClassLikeVisitInterface
{
    /**
     * @return void
     */
    public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event);
}
