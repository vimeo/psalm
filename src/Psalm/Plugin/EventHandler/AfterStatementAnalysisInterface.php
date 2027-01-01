<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler;

use Psalm\Plugin\EventHandler\Event\AfterStatementAnalysisEvent;

/**
 * @api
 */
interface AfterStatementAnalysisInterface
{
    /**
     * Called after a statement has been checked
     *
     * @return null|false Whether to continue
     *  + `null` continues with next event handler
     *  + `false` skips the code after the statement, up to the end of the function
     */
    public static function afterStatementAnalysis(AfterStatementAnalysisEvent $event): ?bool;
}
