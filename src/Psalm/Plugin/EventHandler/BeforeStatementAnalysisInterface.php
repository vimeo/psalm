<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler;

use Psalm\Plugin\EventHandler\Event\BeforeStatementAnalysisEvent;

/**
 * @api
 */
interface BeforeStatementAnalysisInterface
{
    /**
     * Called before a statement has been checked
     *
     * @return null|false Whether to continue
     *  + `null` continues with next event handler
     *  + `false` skips the statement and the ones after it in the same block
     */
    public static function beforeStatementAnalysis(BeforeStatementAnalysisEvent $event): ?bool;
}
