<?php

declare(strict_types=1);

namespace Psalm\Tests\Loop;

use Override;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;

/**
 * Counts the analyses of the calls to counted(): one per pass over the loop body that holds it
 */
final class PassCounter implements AfterExpressionAnalysisInterface
{
    public static int $count = 0;

    #[Override]
    public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
    {
        $expr = $event->getExpr();

        if ($expr instanceof FuncCall && $expr->name instanceof Name && $expr->name->toLowerString() === 'counted') {
            ++self::$count;
        }

        return null;
    }
}
