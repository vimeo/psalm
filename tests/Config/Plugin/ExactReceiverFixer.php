<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin;

use Override;
use PhpParser\Node\Expr\MethodCall;
use Psalm\FileManipulation;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;

/**
 * Renames the methods called on an object that can only be an `A`
 */
final class ExactReceiverFixer implements AfterExpressionAnalysisInterface
{
    #[Override]
    public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
    {
        $expr = $event->getExpr();

        if ($expr instanceof MethodCall
            && $event->getStatementsSource()->getNodeTypeProvider()->getType($expr->var)?->getId() === 'A'
        ) {
            $event->setFileReplacements([
                new FileManipulation(
                    (int) $expr->name->getAttribute('startFilePos'),
                    (int) $expr->name->getAttribute('endFilePos') + 1,
                    'modern',
                ),
            ]);
        }

        return null;
    }
}
