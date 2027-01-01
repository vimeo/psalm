<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Issue\ContinueOutsideLoop;
use Psalm\Issue\ContinueTargetingSwitch;
use Psalm\IssueBuffer;

/**
 * @internal
 */
final class ContinueAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Continue_ $stmt,
        Context $context,
    ): void {
        $count = BreakAnalyzer::getJumpDepth($statements_analyzer, $stmt, $context);
        [$target_index, $loops_between, $target_scope] = BreakAnalyzer::getJumpTarget($context, $count);
        $targets_switch = $target_index >= 0 && $context->break_types[$target_index] === 'switch';

        if ($targets_switch) {
            // the same warning as PHP, which suggests one more level only when something encloses the switch
            $levels = $count > 1 ? ' ' . $count : '';
            IssueBuffer::maybeAdd(
                new ContinueTargetingSwitch(
                    '"continue' . $levels . '" targeting switch is equivalent to "break' . $levels . '"'
                        . ($target_index > 0 ? '. Did you mean to use "continue ' . ($count + 1) . '"?' : ''),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSource()->getSuppressedIssues(),
            );

            // it leaves the switch like `break`
            BreakAnalyzer::analyze(
                $statements_analyzer,
                new PhpParser\Node\Stmt\Break_($stmt->num, $stmt->getAttributes()),
                $context,
            );

            return;
        }

        $loop_scope = $target_scope ?? $context->loop_scope;

        if ($loop_scope === null) {
            if (!$context->break_types) {
                if (IssueBuffer::accepts(
                    new ContinueOutsideLoop(
                        'Continue call outside loop context',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSource()->getSuppressedIssues(),
                )) {
                    return;
                }
            }
        } else {
            $loop_scope->final_actions[] = ScopeAnalyzer::ACTION_CONTINUE;
            $loop_scope->addContinue($context);
            $context->loop_scope?->addPassingJump($context, $loops_between);
            BreakAnalyzer::addVarsToFinally(
                $statements_analyzer,
                $context,
                $loop_scope->loop_parent_context->finally_scope,
                $loop_scope,
                continues: true,
            );
        }

        $context->has_returned = true;
    }
}
