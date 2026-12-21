<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler;

use Psalm\Plugin\EventHandler\Event\BeforeExpressionAnalysisEvent;

/**
 * @api
 */
interface BeforeExpressionAnalysisInterface
{
    /**
     * Called before an expression is checked
     *
     * Return `false` to skip the expression. The code after it may be skipped too, up to the end of the function.
     */
    public static function beforeExpressionAnalysis(BeforeExpressionAnalysisEvent $event): ?bool;
}
