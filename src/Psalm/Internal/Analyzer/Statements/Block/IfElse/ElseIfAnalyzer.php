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
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\OrAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Perf;
use Psalm\Internal\Scope\IfScope;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Storage\Assertion\IsNotIsset;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_column;
use function array_diff_assoc;
use function array_filter;
use function array_key_first;
use function array_merge;
use function array_values;
use function count;
use function in_array;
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
        // what the condition of the if reconciled isn't established where it is false
        $else_context->reconciled_expression_clauses = [];

        $pre_cond_clauses = $else_context->clauses;
        $pre_cond_remove_vars = $else_context->parent_remove_vars;
        $pre_cond_vars_possibly_in_scope = $else_context->vars_possibly_in_scope;
        $phantom_classes_before_cond = $else_context->phantom_classes;

        // the else of an `||` is analysed again from where the condition started, not from where it ended
        $pre_condition_context = count(FormulaGenerator::getExprsEvaluatedWhere($elseif->cond, false)) > 1
            ? clone $else_context
            : null;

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
            $post_if_context = $if_conditional_scope->post_if_context;
            $cond_referenced_var_ids = $if_conditional_scope->cond_referenced_var_ids;
            $assigned_in_conditional_var_ids = $if_conditional_scope->assigned_in_conditional_var_ids;
        } catch (ScopeAnalysisException) {
            return false;
        }

        $changed_by_condition = self::forgetWhatTheConditionChanged(
            $else_context,
            $elseif_context,
            $post_if_context,
            $if_scope,
            $pre_cond_remove_vars,
        );

        // the condition is evaluated whether or not the body runs: what its operands changed is changed after the if
        // too, whatever the types the body leaves
        $outer_context->releaseKeysReleasedIn($elseif_context);
        $outer_context->removeClausesOfVarsChangedWith($elseif_context->parent_remove_vars);

        // the following elseifs and the else run where this condition is false
        $else_context->phantom_classes = [
            ...$phantom_classes_before_cond,
            ...GuardedClasses::unknownWhenResult($statements_analyzer, $elseif->cond, false),
        ];
        $else_context->phantom_functions += GuardedClasses::functionsWhenResult(
            $statements_analyzer,
            $elseif->cond,
            false,
        );

        // the condition is analysed on a copy of $else_context where the earlier conditions being false narrow
        // it: what the condition assigns is assigned for the elseifs and the else after it too
        foreach ($assigned_in_conditional_var_ids as $var_id => $offset) {
            if (isset($post_if_context->vars_in_scope[$var_id])) {
                if ($offset !== 0 && !isset($pre_cond_vars_possibly_in_scope[$var_id])) {
                    $if_scope->vars_defined_by_elseif_conds[$var_id] = true;
                }

                $else_context->vars_in_scope[$var_id] = $post_if_context->vars_in_scope[$var_id];
                $else_context->vars_possibly_in_scope[$var_id] = true;
                $if_scope->elseif_cond_assigned_var_ids[$var_id] = $offset;
            }
        }

        $else_context->types_assigned_in_try = $post_if_context->types_assigned_in_try;

        // the variables only some paths through the condition assign may have changed too
        $changed_var_ids = FormulaGenerator::getAssignedVarIds(
            $elseif->cond,
            $outer_context->self,
            $statements_analyzer->node_data,
        ) + $assigned_in_conditional_var_ids;

        self::forgetWhatWasSaidOfPreviousValues($else_context, $if_scope, $changed_var_ids + $changed_by_condition);
        IfConditionalAnalyzer::narrowVarsWhereFalse($statements_analyzer, $if_conditional_scope, $else_context);

        // the else runs when every operand of an `||` was evaluated and falsy, so what they assigned is known there
        if ($pre_condition_context !== null) {
            IfAnalyzer::addConditionallyAssignedVarsToContext(
                $statements_analyzer,
                $elseif->cond,
                $pre_condition_context,
                $else_context,
                $assigned_in_conditional_var_ids,
                !OrAnalyzer::isOr($elseif->cond),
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

        $entry_clauses = IfConditionalAnalyzer::withoutClausesOfChangedVars(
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
                    $pre_cond_clauses,
                    $elseif_context->clauses,
                ),
            ];
        }

        // this will see whether any of the clauses in set A conflict with the clauses in set B
        AlgebraAnalyzer::checkForParadox(
            self::withoutIssetsReportedFromTheType(
                $entry_clauses,
                $elseif_clauses,
                $if_conditional_scope->pre_condition_vars_in_scope,
            ),
            $elseif_clauses,
            $statements_analyzer,
            $elseif->cond,
            $assigned_in_conditional_var_ids,
        );

        IfConditionalAnalyzer::setBodyClauses($elseif_context, $entry_clauses, $simplified_clauses);

        try {
            $if_scope->negated_clauses = Algebra::simplifyCNF(
                [...$if_scope->negated_clauses, ...$get_negated_clauses()],
            );
        } catch (ComplicatedExpressionException) {
            // only what the earlier conditions being false say is known
        }

        $active_elseif_types = [];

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

        $newly_reconciled_var_ids = [];

        // if the elseif has an || in the conditional, we cannot easily reason about it
        if ($reconcilable_elseif_types !== []) {
            $types_before = $elseif_context->vars_in_scope;

            [$elseif_context->vars_in_scope, $elseif_context->references_in_scope] = Reconciler::reconcileKeyedTypes(
                $reconcilable_elseif_types,
                AndAnalyzer::removeIssetOfAssignedItems(
                    AndAnalyzer::removeAssertionsCheckedByTheAnd($elseif->cond, $active_elseif_types),
                    $assigned_in_conditional_var_ids,
                ),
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

            if ($newly_reconciled_var_ids !== []) {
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

        $if_scope->final_actions = array_merge($final_actions, $if_scope->final_actions);

        if (in_array(ScopeAnalyzer::ACTION_NONE, $final_actions, true)) {
            $if_scope->phantom_classes_of_blocks[] = $elseif_context->phantom_classes;
        }

        // update the parent context as necessary
        if (!$has_leaving_statements) {
            $branch_nodes = [$elseif->cond, ...$elseif->stmts];

            $outer_context->detachReferencesReboundIn($elseif_context, $statements_analyzer, $branch_nodes);

            IfAnalyzer::updateIfScope(
                $statements_analyzer,
                $if_scope,
                $elseif_context,
                $outer_context,
                array_merge($new_stmts_assigned_var_ids, $assigned_in_conditional_var_ids),
                $elseif_context->possibly_assigned_var_ids,
                $newly_reconciled_var_ids,
                assigned_in_conditional_var_ids: $assigned_in_conditional_var_ids,
                branch_nodes: $branch_nodes,
            );

            if ($if_scope->reasonable_clauses) {
                // the clauses of the condition about what the elseif body assigned don't hold after it
                $elseif_exit_clauses = Context::filterClausesOfAssignedVars(
                    $simplified_clauses,
                    $new_stmts_assigned_var_ids,
                    $elseif_context,
                    $statements_analyzer,
                );

                $if_scope->reasonable_clauses = $elseif_exit_clauses !== []
                    ? Algebra::combineOredClauses(
                        $if_scope->reasonable_clauses,
                        $elseif_exit_clauses,
                        $elseif_cond_id,
                    )
                    : [];

                // each `&&` in the condition of an elseif multiplies them
                if (count($if_scope->reasonable_clauses) > Algebra::MAX_FORMULA_CLAUSES) {
                    $outer_clause_hashes = array_column($outer_context->clauses, 'hash');

                    // the code after the if has the outer clauses anyway, and what follows from them
                    $if_scope->reasonable_clauses = array_values(array_filter(
                        Algebra::simplifyCNF([...$if_scope->reasonable_clauses, ...$outer_context->clauses]),
                        static fn(Clause $clause): bool => !in_array($clause->hash, $outer_clause_hashes, true),
                    ));

                    if (count($if_scope->reasonable_clauses) > Algebra::MAX_FORMULA_CLAUSES) {
                        Perf\Collector::cap('elseif.too_many_clauses');

                        $if_scope->reasonable_clauses = [];
                    }
                }
            }
        } else {
            $if_scope->reasonable_clauses = [];
        }

        if (!$has_ending_statements) {
            $if_scope->recordVarsPossiblyInScope($elseif_context, $outer_context, $has_leaving_statements);
        }

        if (!$has_leaving_statements) {
            $outer_context->mergeVariableChecks($elseif_context);
        }

        if ($outer_context->collect_exceptions) {
            $outer_context->mergeExceptions($elseif_context);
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
            $else_context->removeVarFromConflictingClauses($var_id, is_written: false);
        }

        foreach ($else_context->getItemsForgottenIn($post_condition_context, $parent_remove_vars) as $var_id) {
            $else_context->remove($var_id, false);
            $else_context->vars_possibly_in_scope[$var_id] = true;
        }

        $changed_var_ids = array_diff_assoc($else_context->parent_remove_vars, $parent_remove_vars);

        // what the earlier conditions being false narrowed and the condition left as it was stays narrowed
        if ($changed_var_ids !== []) {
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
     * An isset() that failed and is tested again is reported when the type is known to be null
     *
     * @param list<Clause> $entry_clauses
     * @param list<Clause> $cond_clauses
     * @param array<string, Union> $types
     * @return list<Clause>
     * @psalm-pure
     */
    private static function withoutIssetsReportedFromTheType(
        array $entry_clauses,
        array $cond_clauses,
        array $types,
    ): array {
        $null_var_ids_tested = [];

        foreach ($cond_clauses as $clause) {
            foreach ($clause->possibilities as $var_id => $assertions) {
                if (isset($types[$var_id])
                    && $types[$var_id]->isNull()
                    && array_any($assertions, static fn(Assertion $assertion): bool => $assertion instanceof IsIsset)
                ) {
                    $null_var_ids_tested[$var_id] = true;
                }
            }
        }

        if ($null_var_ids_tested === []) {
            return $entry_clauses;
        }

        return array_values(array_filter(
            $entry_clauses,
            static fn(Clause $clause): bool => count($clause->possibilities) !== 1
                || !isset($null_var_ids_tested[array_key_first($clause->possibilities)])
                || !array_all(
                    $clause->possibilities[array_key_first($clause->possibilities)],
                    static fn(Assertion $assertion): bool => $assertion instanceof IsNotIsset,
                ),
        ));
    }

    /**
     * What the earlier conditions being false said of the variables that changed is about their previous values
     *
     * @param array<string, int|true> $changed_var_ids see IfConditionalAnalyzer::isChangedByAny()
     */
    private static function forgetWhatWasSaidOfPreviousValues(
        Context $else_context,
        IfScope $if_scope,
        array $changed_var_ids,
    ): void {
        if ($changed_var_ids === []) {
            return;
        }

        $still_holds = /** @psalm-pure */ static function (Clause $clause) use ($changed_var_ids): bool {
            foreach ($clause->possibilities as $var_id => $_) {
                if (IfConditionalAnalyzer::isChangedByAny($var_id, $changed_var_ids)) {
                    return false;
                }
            }

            foreach ($changed_var_ids as $var_id => $written) {
                // 0 also marks a property a call may have written
                if (($written !== 0 || !ExpressionIdentifier::isPlainVarId($var_id))
                    && $clause->comparesWith($var_id)
                ) {
                    return false;
                }
            }

            return true;
        };

        $else_context->clauses = array_values(array_filter($else_context->clauses, $still_holds));
        $if_scope->negated_clauses = array_values(array_filter($if_scope->negated_clauses, $still_holds));
    }
}
