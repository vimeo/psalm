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

use function count;
use function end;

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
        $count = $stmt->num instanceof PhpParser\Node\Scalar\Int_? $stmt->num->value : 1;

        if ($context->break_types && $count > count($context->break_types)) {
            IssueBuffer::maybeAdd(
                new ContinueOutsideLoop(
                    'Cannot \'continue\' ' . $count . ' levels, only ' . count($context->break_types)
                        . ' enclosing loop or switch structure(s)',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSource()->getSuppressedIssues(),
            );
        }

        [$target_index, , $target_scope] = BreakAnalyzer::getJumpTarget($context, $count);

        if ($target_index >= 0 && $context->break_types[$target_index] === 'switch') {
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
        }

        // `continue N` that targets a switch leaves it like `break N`
        if ($count > 1 && $target_index >= 0 && $context->break_types[$target_index] === 'switch') {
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
            if ($context->break_types
                && end($context->break_types) === 'switch'
                && $count < 2
            ) {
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

            if ($context->finally_scope) {
                foreach ($context->vars_in_scope as $var_id => $type) {
                    if (isset($context->finally_scope->vars_in_scope[$var_id])) {
                        $context->finally_scope->vars_in_scope[$var_id] = Type::combineUnionTypes(
                            $context->finally_scope->vars_in_scope[$var_id],
                            $type,
                            $statements_analyzer->getCodebase(),
                        );
                    } else {
                        $context->finally_scope->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true, true);
                    }
                }
            }
        }

        $context->has_returned = true;
    }
}
