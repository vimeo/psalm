<?php

declare(strict_types=1);

namespace Billing\Plugin;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Issue\PluginIssue;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterFunctionLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterFunctionLikeAnalysisEvent;

final class UnauditedChange extends PluginIssue implements AfterFunctionLikeAnalysisInterface
{
    public static function afterStatementAnalysis(AfterFunctionLikeAnalysisEvent $event): ?bool
    {
        $method = $event->getStmt();
        if (!$method instanceof ClassMethod || $method->name->name !== 'charge') {
            return null;
        }

        $audit = (new NodeFinder())->findFirst(
            $method->stmts ?? [],
            static fn(Node $node): bool => $node instanceof MethodCall
                && $node->name instanceof Identifier
                && $node->name->name === 'audit',
        );

        if ($audit === null) {
            IssueBuffer::maybeAdd(new self(
                'charge() does not call audit()',
                new CodeLocation($event->getStatementsSource(), $method->name),
            ));
        }

        return null;
    }
}
