<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler;

use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;

/**
 * @api
 */
interface AfterExpressionAnalysisInterface
{
    /**
     * Called after an expression has been checked
     *
     * @return null|false Whether to continue
     *  + `null` continues with next event handler
     *  + `false` stops event handling, and may skip the code after the expression, up to the end of the function
     */
    public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool;
}
