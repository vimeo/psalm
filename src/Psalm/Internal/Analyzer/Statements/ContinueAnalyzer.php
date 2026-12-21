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
use Psalm\Type;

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
        [$target_index, , $target_scope] = BreakAnalyzer::getJumpTarget($context, $count);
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

            // `continue N` that targets a switch leaves it like `break N`
            if ($count > 1) {
                BreakAnalyzer::analyze(
                    $statements_analyzer,
                    new PhpParser\Node\Stmt\Break_($stmt->num, $stmt->getAttributes()),
                    $context,
                );

                return;
            }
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
            if ($targets_switch) {
                $loop_scope->final_actions[] = ScopeAnalyzer::ACTION_LEAVE_SWITCH;
                // `continue` leaves a switch like `break`
                $context->case_scope?->addBreak($context);
            } else {
                $loop_scope->final_actions[] = ScopeAnalyzer::ACTION_CONTINUE;
                $loop_scope->addJump($context);
                $loop_scope->addContinue($context);
                $loop_scope->references_in_scope_at_iteration_ends[] = $context->references_in_scope;
            }

            $redefined_vars = $context->getRedefinedVars($loop_scope->loop_parent_context->vars_in_scope);

            foreach ($loop_scope->redefined_loop_vars as $redefined_var => $type) {
                if (!isset($redefined_vars[$redefined_var])) {
                    unset($loop_scope->redefined_loop_vars[$redefined_var]);
                } else {
                    $loop_scope->redefined_loop_vars[$redefined_var] = Type::combineUnionTypes(
                        $redefined_vars[$redefined_var],
                        $type,
                    );
                }
            }

            foreach ($redefined_vars as $var => $type) {
                $loop_scope->possibly_redefined_loop_vars[$var] = Type::combineUnionTypes(
                    $type,
                    $loop_scope->possibly_redefined_loop_vars[$var] ?? null,
                );
            }

            // what the next iteration may start with in the variables the loop defines (see LoopAnalyzer)
            foreach ($context->vars_in_scope as $var => $type) {
                // a variable possibly undefined before the loop counts as undefined, as in BreakAnalyzer
                if (!isset($loop_scope->loop_parent_context->vars_in_scope[$var])
                    || $loop_scope->loop_parent_context->vars_in_scope[$var]->possibly_undefined
                ) {
                    $loop_scope->possibly_defined_loop_vars[$var] = Type::combineUnionTypes(
                        $type,
                        $loop_scope->possibly_defined_loop_vars[$var] ?? null,
                    );
                }
            }

            $context->finally_scope?->addVarsAtExit($context->vars_in_scope, $statements_analyzer->codebase);
        }

        $context->has_returned = true;
    }
}
