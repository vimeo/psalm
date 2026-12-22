<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block\IfElse;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\ComplicatedExpressionException;
use Psalm\Exception\ScopeAnalysisException;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\AlgebraAnalyzer;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\BranchWrites;
use Psalm\Internal\Analyzer\Statements\Block\IfConditionalAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfElseAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\AndAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\GuardedClasses;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Perf;
use Psalm\Internal\Scope\IfScope;
use Psalm\Type\Reconciler;

use function array_diff_assoc;
use function array_diff_key;
use function array_filter;
use function array_merge;
use function array_values;
use function count;
use function in_array;
use function preg_match;
use function preg_quote;
use function spl_object_id;

/**
 * @internal
 */
final class ElseIfAnalyzer
{
    /**
     * @return false|null
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\ElseIf_ $elseif,
        IfScope $if_scope,
        Context $else_context,
        Context $outer_context,
        Codebase $codebase,
        int $branch_point,
    ): ?bool {
        $pre_conditional_context = clone $else_context;
        $phantom_classes_before_cond = $else_context->phantom_classes;

        try {
            $if_conditional_scope = IfConditionalAnalyzer::analyze(
                $statements_analyzer,
                $elseif->cond,
                $else_context,
                $codebase,
                $if_scope,
                $branch_point,
                true,
            );

            $elseif_context = $if_conditional_scope->if_context;
            $cond_referenced_var_ids = $if_conditional_scope->cond_referenced_var_ids;
            $assigned_in_conditional_var_ids = $if_conditional_scope->assigned_in_conditional_var_ids;
        } catch (ScopeAnalysisException) {
            return false;
        }

        $changed_by_condition = self::forgetWhatTheConditionChanged(
            $else_context,
            $elseif_context,
            $if_conditional_scope->post_if_context,
            $if_scope,
            $pre_conditional_context->parent_remove_vars,
        );

        // the condition is evaluated whether or not the body runs: what its operands changed is changed after the if
        // too, whatever the types the body leaves
        $outer_context->releaseKeysReleasedIn($elseif_context);
        $outer_context->removeClausesOfVarsChangedWith($elseif_context->parent_remove_vars);

        // the following elseifs and the else run where this condition is false
        $else_context->phantom_classes = [
            ...$phantom_classes_before_cond,
            ...GuardedClasses::unknownWhenResult($elseif->cond, false, $codebase),
        ];

        // the condition is analysed on a copy of $else_context where the earlier conditions being false narrow
        // it: what the condition assigns is assigned for the elseifs and the else after it too
        $post_if_context = $if_conditional_scope->post_if_context;

        foreach ($assigned_in_conditional_var_ids as $var_id => $offset) {
            if (isset($post_if_context->vars_in_scope[$var_id])) {
                $else_context->vars_in_scope[$var_id] = $post_if_context->vars_in_scope[$var_id];
                $else_context->vars_possibly_in_scope[$var_id] = true;
                $if_scope->elseif_cond_assigned_var_ids[$var_id] = $offset;
            }
        }

        // the variables only some paths through the condition assign may have changed too
        $changed_var_ids = $assigned_in_conditional_var_ids + FormulaGenerator::getAssignedVarIds(
            $elseif->cond,
            $outer_context->self,
            $statements_analyzer->node_data,
        );

        self::forgetWhatWasSaidOfPreviousValues($else_context, $if_scope, $changed_var_ids + $changed_by_condition);

        // the else runs when every operand of an `||` was evaluated and falsy, so what they assigned is known there
        if (array_filter($assigned_in_conditional_var_ids) !== []
            && ($elseif->cond instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
                || $elseif->cond instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr)
        ) {
            IfAnalyzer::addConditionallyAssignedVarsToContext(
                $statements_analyzer,
                $elseif->cond,
                clone $pre_conditional_context,
                $else_context,
                $assigned_in_conditional_var_ids,
            );

            foreach (array_filter($assigned_in_conditional_var_ids) as $var_id => $offset) {
                if (isset($else_context->vars_in_scope[$var_id])) {
                    $if_scope->elseif_cond_assigned_var_ids[$var_id] ??= $offset;
                }
            }
        }

        $elseif_cond_id = spl_object_id($elseif->cond);

        [$elseif_clauses, $get_negated_clauses, $simplified_clauses] = IfConditionalAnalyzer::getConditionClauses(
            $statements_analyzer,
            $elseif->cond,
            $elseif_cond_id,
            $elseif_context,
            $else_context,
            $codebase,
            false,
            $if_conditional_scope->pre_condition_vars_in_scope,
        );

        $entry_clauses = self::withoutClausesOfChangedVars(
            $if_conditional_scope->entry_clauses,
            $changed_var_ids,
            $elseif_cond_id,
        );

        // the clauses the condition's own assignments added are about the new value
        if ($if_conditional_scope->if_context_follows_cond) {
            $entry_clauses = [
                ...$entry_clauses,
                ...IfConditionalAnalyzer::getClausesAddedByCondition(
                    $elseif->cond,
                    $pre_conditional_context->clauses,
                    $elseif_context->clauses,
                ),
            ];
        }

        // this will see whether any of the clauses in set A conflict with the clauses in set B
        AlgebraAnalyzer::checkForParadox(
            $entry_clauses,
            $elseif_clauses,
            $statements_analyzer,
            $elseif->cond,
            $assigned_in_conditional_var_ids,
        );

        $elseif_clauses = $simplified_clauses;

        $elseif_context->clauses = $entry_clauses
            ? Algebra::simplifyCNF([...$entry_clauses, ...$elseif_clauses])
            : $elseif_clauses;

        if ($elseif_context->reconciled_expression_clauses) {
            $reconciled_expression_clauses = $elseif_context->reconciled_expression_clauses;

            $elseif_context->clauses = array_values(
                array_filter(
                    $elseif_context->clauses,
                    static fn(Clause $c): bool => !in_array($c->hash, $reconciled_expression_clauses, true),
                ),
            );
        }

        $active_elseif_types = [];
        $negated_clauses = null;

        try {
            $reconcilable_elseif_types = Algebra::getTruthsFromFormula(
                $elseif_context->clauses,
                $elseif_cond_id,
                $cond_referenced_var_ids,
                $active_elseif_types,
            );

            $cond_referenced_var_ids = IfAnalyzer::withoutVarsOfEntryClauses(
                $entry_clauses,
                $reconcilable_elseif_types,
                $active_elseif_types,
                $cond_referenced_var_ids,
                true,
            );

            $negated_clauses = $get_negated_clauses();
            $negated_elseif_types = Algebra::getTruthsFromFormula($negated_clauses);
        } catch (ComplicatedExpressionException) {
            $reconcilable_elseif_types = [];
            $negated_elseif_types = [];
        }

        foreach ($negated_elseif_types as $var_id => $negated_types) {
            $if_scope->negated_types[$var_id] = [...$if_scope->negated_types[$var_id] ?? [], ...$negated_types];
        }

        $newly_reconciled_var_ids = [];

        // if the elseif has an || in the conditional, we cannot easily reason about it
        if ($reconcilable_elseif_types) {
            $types_before = $elseif_context->vars_in_scope;

            [$elseif_context->vars_in_scope, $elseif_context->references_in_scope] = Reconciler::reconcileKeyedTypes(
                $reconcilable_elseif_types,
                AndAnalyzer::removeAssertionsCheckedByTheAnd($elseif->cond, $active_elseif_types),
                $elseif_context->vars_in_scope,
                $elseif_context->references_in_scope,
                $newly_reconciled_var_ids,
                $cond_referenced_var_ids,
                $statements_analyzer,
                $statements_analyzer->getTemplateTypeMap() ?: [],
                $elseif_context->inside_loop,
                new CodeLocation(
                    $statements_analyzer,
                    $elseif->cond instanceof PhpParser\Node\Expr\BooleanNot
                        ? $elseif->cond->expr
                        : $elseif->cond,
                    $outer_context->include_location,
                ),
            );

            if ($newly_reconciled_var_ids) {
                IfAnalyzer::forgetWhatDependsOnReconciledVars(
                    $statements_analyzer,
                    $elseif_context,
                    $newly_reconciled_var_ids,
                    $types_before,
                    $cond_referenced_var_ids,
                    $reconcilable_elseif_types,
                );
            }
        }

        $old_elseif_context = clone $elseif_context;

        $pre_stmts_assigned_var_ids = $elseif_context->assigned_var_ids;
        $elseif_context->assigned_var_ids = [];
        $pre_stmts_possibly_assigned_var_ids = $elseif_context->possibly_assigned_var_ids;
        $elseif_context->possibly_assigned_var_ids = [];

        if ($statements_analyzer->analyze(
            $elseif->stmts,
            $elseif_context,
        ) === false
        ) {
            return false;
        }

        $outer_context->removeClausesOfVarsChangedIn($elseif_context, $statements_analyzer);

        $new_stmts_assigned_var_ids = $elseif_context->assigned_var_ids;
        $elseif_context->assigned_var_ids = $new_stmts_assigned_var_ids + $pre_stmts_assigned_var_ids;

        $new_stmts_possibly_assigned_var_ids = $elseif_context->possibly_assigned_var_ids;
        $elseif_context->possibly_assigned_var_ids =
            $pre_stmts_possibly_assigned_var_ids + $new_stmts_possibly_assigned_var_ids;

        $final_actions = $elseif_context->isUnreachableForThis()
            ? [ScopeAnalyzer::ACTION_END]
            : ScopeAnalyzer::getControlActions(
                $elseif->stmts,
                $statements_analyzer->node_data,
                [],
            );
        // has a return/throw at end
        $has_ending_statements = $final_actions === [ScopeAnalyzer::ACTION_END];
        $has_leaving_statements = ScopeAnalyzer::leavesScope($final_actions);

        IfElseAnalyzer::mergeByRefConstraints(
            $statements_analyzer,
            $outer_context,
            $old_elseif_context,
            $elseif_context,
            $if_scope,
            $elseif,
            $has_ending_statements,
        );

        $has_break_statement = $final_actions === [ScopeAnalyzer::ACTION_BREAK];
        $has_continue_statement = $final_actions === [ScopeAnalyzer::ACTION_CONTINUE];

        $if_scope->final_actions = array_merge($final_actions, $if_scope->final_actions);

        if (in_array(ScopeAnalyzer::ACTION_NONE, $final_actions, true)) {
            $if_scope->phantom_classes_of_blocks[] = $elseif_context->phantom_classes;
        }

        // update the parent context as necessary
        if (!$has_leaving_statements) {
            IfAnalyzer::updateIfScope(
                $statements_analyzer,
                $if_scope,
                $elseif_context,
                $outer_context,
                array_merge($new_stmts_assigned_var_ids, $assigned_in_conditional_var_ids),
                $new_stmts_possibly_assigned_var_ids,
                $newly_reconciled_var_ids,
                assigned_in_conditional_var_ids: $assigned_in_conditional_var_ids,
                branch_nodes: [$elseif->cond, ...$elseif->stmts],
            );

            // the clauses of the condition about what the elseif body assigned don't hold after it
            $elseif_exit_clauses = Context::filterClausesOfAssignedVars(
                $elseif_clauses,
                $new_stmts_assigned_var_ids,
                $elseif_context,
                $statements_analyzer,
            );

            $reasonable_clause_count = count($if_scope->reasonable_clauses);

            if ($reasonable_clause_count
                && $reasonable_clause_count <= Algebra::MAX_COMBINATIONS
                && $elseif_exit_clauses
            ) {
                $if_scope->reasonable_clauses = Algebra::combineOredClauses(
                    $if_scope->reasonable_clauses,
                    $elseif_exit_clauses,
                    $elseif_cond_id,
                );
            } else {
                if ($reasonable_clause_count > Algebra::MAX_COMBINATIONS && $elseif_exit_clauses) {
                    Perf\Collector::cap('elseif.too_many_clauses');
                }

                $if_scope->reasonable_clauses = [];
            }
        } else {
            $if_scope->reasonable_clauses = [];
        }

        if (!$has_ending_statements) {
            self::recordVarsPossiblyInScope(
                $if_scope,
                $outer_context,
                $elseif_context,
                $new_stmts_possibly_assigned_var_ids,
                $has_leaving_statements,
                $has_continue_statement || $has_break_statement,
            );
        }

        if (!$has_leaving_statements) {
            $outer_context->mergeVariableChecks($elseif_context);
        }

        if ($outer_context->collect_exceptions) {
            $outer_context->mergeExceptions($elseif_context);
        }

        try {
            $if_scope->negated_clauses = Algebra::simplifyCNF(
                [
                    ...$if_scope->negated_clauses,
                    ...$negated_clauses ?? $get_negated_clauses(),
                ],
            );
        } catch (ComplicatedExpressionException) {
            $if_scope->negated_clauses = [];
        }

        IfAnalyzer::trackReferencesOfBranch(
            $statements_analyzer,
            $outer_context,
            $old_elseif_context,
            $elseif_context,
            $has_ending_statements,
            $if_scope,
        );

        return null;
    }

    /**
     * The condition may have been analysed on a copy of the context of the elseifs and the else after it: what it
     * changed (a property a call writes, an alias) is changed for them too
     *
     * @param array<string, int> $parent_remove_vars the stamps before the condition
     * @return array<string, int> the variables the condition changed
     */
    private static function forgetWhatTheConditionChanged(
        Context $else_context,
        Context $elseif_context,
        Context $post_condition_context,
        IfScope $if_scope,
        array $parent_remove_vars,
    ): array {
        foreach (array_diff_assoc($elseif_context->parent_remove_vars, $parent_remove_vars) as $var_id => $_) {
            $else_context->removeVarFromConflictingClauses($var_id);
        }

        foreach ($else_context->getItemsForgottenIn($post_condition_context, $parent_remove_vars) as $var_id) {
            $else_context->remove($var_id, false);
            $else_context->vars_possibly_in_scope[$var_id] = true;
        }

        $changed_var_ids = array_diff_assoc($else_context->parent_remove_vars, $parent_remove_vars);

        // what the earlier conditions being false narrowed and the condition left as it was stays narrowed
        if ($changed_var_ids) {
            foreach ($post_condition_context->vars_in_scope as $var_id => $type) {
                if (isset($changed_var_ids[$var_id]) || BranchWrites::isItemOfAny($var_id, $changed_var_ids)) {
                    $else_context->vars_in_scope[$var_id] = $type;
                    $else_context->vars_possibly_in_scope[$var_id] = true;
                    $if_scope->vars_changed_by_elseif_conds[$var_id] = true;
                }
            }
        }

        return $changed_var_ids;
    }

    /**
     * @param array<string, bool> $new_stmts_possibly_assigned_var_ids
     */
    private static function recordVarsPossiblyInScope(
        IfScope $if_scope,
        Context $outer_context,
        Context $elseif_context,
        array $new_stmts_possibly_assigned_var_ids,
        bool $has_leaving_statements,
        bool $leaves_by_break_or_continue,
    ): void {
        $vars_possibly_in_scope = array_diff_key(
            $elseif_context->vars_possibly_in_scope,
            $outer_context->vars_possibly_in_scope,
        );

        if ($has_leaving_statements && $elseif_context->loop_scope) {
            if (!$leaves_by_break_or_continue) {
                $if_scope->new_vars_possibly_in_scope = [
                    ...$vars_possibly_in_scope,
                    ...$if_scope->new_vars_possibly_in_scope,
                ];
                $if_scope->possibly_assigned_var_ids += $new_stmts_possibly_assigned_var_ids;
            }

            $elseif_context->loop_scope->vars_possibly_in_scope += $vars_possibly_in_scope;
        } elseif (!$has_leaving_statements) {
            // updateIfScope() recorded what the branch possibly assigned
            $if_scope->new_vars_possibly_in_scope = [
                ...$vars_possibly_in_scope,
                ...$if_scope->new_vars_possibly_in_scope,
            ];
        }
    }

    /**
     * @param array<string, mixed> $changed_var_ids
     */
    private static function forgetWhatWasSaidOfPreviousValues(
        Context $else_context,
        IfScope $if_scope,
        array $changed_var_ids,
    ): void {
        foreach ($changed_var_ids as $var_id => $_) {
            // what the earlier conditions being false said of it is about its previous value
            $else_context->clauses = Context::filterClauses($var_id, $else_context->clauses);
            $if_scope->negated_clauses = Context::filterClauses($var_id, $if_scope->negated_clauses);

            $descendant_pattern = '/^' . preg_quote($var_id, '/') . '[\[\-]/';

            foreach ($if_scope->negated_types as $negated_var_id => $_) {
                if ($negated_var_id === $var_id || preg_match($descendant_pattern, $negated_var_id)) {
                    unset($if_scope->negated_types[$negated_var_id]);
                }
            }
        }
    }

    /**
     * @param list<Clause> $clauses
     * @param array<string, mixed> $changed_var_ids
     * @return list<Clause>
     * @psalm-pure
     */
    private static function withoutClausesOfChangedVars(array $clauses, array $changed_var_ids, int $cond_id): array
    {
        if (!$changed_var_ids) {
            return $clauses;
        }

        $changed_var_patterns = [];

        foreach ($changed_var_ids as $var_id => $_) {
            $changed_var_patterns[] = '/^' . preg_quote($var_id, '/') . '(\[|-|$)/';
        }

        $remaining_clauses = [];

        foreach ($clauses as $c) {
            foreach ($c->possibilities as $key => $_value) {
                foreach ($changed_var_patterns as $changed_var_pattern) {
                    if (preg_match($changed_var_pattern, $key)) {
                        $c = new Clause([], $cond_id, $cond_id, true);
                        break 2;
                    }
                }
            }

            $remaining_clauses[] = $c;
        }

        return $remaining_clauses;
    }
}
