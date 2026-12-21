<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler;

use Psalm\Plugin\EventHandler\Event\AfterClassLikeAnalysisEvent;

/**
 * @api
 */
interface AfterClassLikeAnalysisInterface
{
    /**
     * Called after a class-like has been checked
     *
     * @return null|false Whether to continue
     *  + `null` continues with next event handler
     *  + `false` stops event handling
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ReturnTypeHint
     */
    public static function afterStatementAnalysis(AfterClassLikeAnalysisEvent $event);
}
