<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Exception\ScopeAnalysisException;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\AlgebraAnalyzer;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfConditionalAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfElse\IfAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfElseAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\AndAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\GuardedClasses;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\OrAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Scope\IfConditionalScope;
use Psalm\Internal\Scope\IfScope;
use Psalm\Internal\Scope\TernaryBranch;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Node\Expr\VirtualTernary;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Type;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_diff_assoc;
use function array_diff_key;
use function array_fill_keys;
use function array_intersect_key;
use function array_keys;
use function count;
use function in_array;
use function spl_object_id;

/**
 * @internal
 */
final class TernaryAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Ternary $stmt,
        Context $context,
    ): bool {
        if ($stmt instanceof VirtualTernary) {
            return self::analyzeTernary($statements_analyzer, $stmt, $context);
        }

        // a written ternary is only in isset mode at the root of a fetch chain (`(isset($a) ? $a : $b->c)->d ?? 1`),
        // which PHP evaluates normally; the ternary made for a `?->` fetch keeps the mode
        $was_inside_isset = $context->inside_isset;
        $context->inside_isset = false;

        try {
            return self::analyzeTernary($statements_analyzer, $stmt, $context);
        } finally {
            $context->inside_isset = $was_inside_isset;
        }
    }

    private static function analyzeTernary(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Ternary $stmt,
        Context $context,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        $if_scope = new IfScope();

        $context->calculateClauseNegations();
        $pre_cond_vars = $context->vars_in_scope;
        $pre_cond_assigned_var_ids = $context->assigned_var_ids;
        $pre_cond_clauses = $context->clauses;
        $pre_cond_reconciled_clauses = $context->reconciled_expression_clauses;
        $pre_cond_remove_vars = $context->parent_remove_vars;

        try {
            // the else of an `||` is analysed again from where the condition started, not from where it ended
            $pre_condition_context = count(FormulaGenerator::getExprsEvaluatedWhere($stmt->cond, false)) > 1
                ? clone $context
                : null;

            // `!$array` and `empty($array)` don't give the array they compare
            if ($stmt->if === null
                && $stmt->else instanceof PhpParser\Node\Expr\Array_
                && $stmt->else->items === []
                && !$stmt->cond instanceof PhpParser\Node\Expr\BooleanNot
                && !$stmt->cond instanceof PhpParser\Node\Expr\Empty_
            ) {
                $stmt->cond->setAttribute(ExpressionAnalyzer::REPLACED_BY_EMPTY_ARRAY_ATTRIBUTE, true);
            }

            $if_conditional_scope = IfConditionalAnalyzer::analyze(
                $statements_analyzer,
                $stmt->cond,
                $context,
                $codebase,
                $if_scope,
                $context->branch_point ?? $statements_analyzer->statement_start,
            );

            // this is the context for stuff that happens within the first operand of the ternary
            $if_context = $if_conditional_scope->if_context;

            $cond_referenced_var_ids = $if_conditional_scope->cond_referenced_var_ids;
            $assigned_in_conditional_var_ids = $if_conditional_scope->assigned_in_conditional_var_ids;
        } catch (ScopeAnalysisException) {
            return false;
        }

        $reassigned_var_ids = FormulaGenerator::getVarsAssignedByOredRightSides(
            $stmt->cond,
            $context->self,
            $statements_analyzer->node_data,
        );

        IfConditionalAnalyzer::applyConditionClauses(
            $statements_analyzer,
            $stmt->cond,
            $context,
            $if_context,
            $if_scope,
            $codebase,
            $pre_cond_clauses,
            $pre_cond_reconciled_clauses,
            $pre_cond_remove_vars,
            $if_conditional_scope,
        );

        // the `??` that each case of a switch compares with isn't in the code
        $reports_redundancy = !$stmt->getAttribute('switchCaseCondition');

        $active_if_types = [];

        $reconcilable_if_types = Algebra::getTruthsFromFormula(
            $if_context->clauses,
            spl_object_id($stmt->cond),
            $cond_referenced_var_ids,
            $active_if_types,
        );

        $changed_var_ids = [];

        if ($reconcilable_if_types !== []) {
            [$if_context->vars_in_scope, $if_context->references_in_scope] = Reconciler::reconcileKeyedTypes(
                $reconcilable_if_types,
                $reports_redundancy
                    ? AndAnalyzer::removeIssetOfAssignedItems(
                        AndAnalyzer::removeAssertionsCheckedByTheAnd($stmt->cond, $active_if_types),
                        $assigned_in_conditional_var_ids,
                    )
                    : [],
                $if_context->vars_in_scope,
                $if_context->references_in_scope,
                $changed_var_ids,
                $cond_referenced_var_ids,
                $statements_analyzer,
                $statements_analyzer->getTemplateTypeMap() ?: [],
                $if_context->inside_loop,
                new CodeLocation($statements_analyzer, $stmt->cond),
            );

            if ($changed_var_ids !== []) {
                $if_context->clauses = AlgebraAnalyzer::removeReconciledClauses(
                    $if_context->clauses,
                    $changed_var_ids,
                    $if_context->vars_in_scope,
                    $statements_analyzer,
                )[0];
            }
        }

        // variables bound by reference would change with those of the branch
        $if_start_vars = $if_context->references_in_scope
            ? Context::copyVarsInScope($if_context->vars_in_scope)
            : $if_context->vars_in_scope;
        $if_start_assigned_var_ids = $if_context->assigned_var_ids;

        $t_else_context = clone $context;
        IfConditionalAnalyzer::narrowVarsWhereFalse($statements_analyzer, $if_conditional_scope, $t_else_context);

        // the else runs when every operand of an `||` was evaluated and falsy, so what they assigned is known there
        $else_rederived_var_ids = array_fill_keys(array_keys($reassigned_var_ids), 1)
            + $assigned_in_conditional_var_ids;

        if ($pre_condition_context !== null) {
            IfAnalyzer::addConditionallyAssignedVarsToContext(
                $statements_analyzer,
                $stmt->cond,
                $pre_condition_context,
                $t_else_context,
                $else_rederived_var_ids,
                !OrAnalyzer::isOr($stmt->cond),
            );
        }

        if ($stmt->if) {
            $pre_if_vars_in_scope = $if_context->vars_in_scope;
            $pre_if_remove_vars = $if_context->parent_remove_vars;

            if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->if, $if_context) === false) {
                return false;
            }

            AndAnalyzer::recordPropertiesForgottenBy(
                $statements_analyzer,
                $stmt->if,
                $if_context,
                $pre_if_vars_in_scope,
                $pre_if_remove_vars,
            );

            $context->cond_referenced_var_ids += $if_context->cond_referenced_var_ids;
        }

        $t_else_context->clauses = $if_scope->addNegatedClauses(
            $t_else_context->getClausesForNextOperand($pre_cond_clauses, $pre_cond_remove_vars),
        );

        $changed_var_ids = [];

        if ($if_scope->negated_types) {
            $active_else_types = $reports_redundancy ? $if_scope->active_negated_types : [];
            if ($pre_condition_context !== null) {
                // the else derives the assigned types by replaying the operands on the falsy path
                $active_else_types = AndAnalyzer::removeAssignedVarIds(
                    $active_else_types,
                    $else_rederived_var_ids,
                );
            }

            [$t_else_context->vars_in_scope, $t_else_context->references_in_scope] = Reconciler::reconcileKeyedTypes(
                $if_scope->negated_types,
                $active_else_types,
                $t_else_context->vars_in_scope,
                $t_else_context->references_in_scope,
                $changed_var_ids,
                $cond_referenced_var_ids,
                $statements_analyzer,
                $statements_analyzer->getTemplateTypeMap() ?: [],
                $t_else_context->inside_loop,
                new CodeLocation($statements_analyzer, $stmt->else),
            );

            if ($changed_var_ids !== []) {
                $t_else_context->clauses = AlgebraAnalyzer::removeReconciledClauses(
                    $t_else_context->clauses,
                    $changed_var_ids,
                    $t_else_context->vars_in_scope,
                    $statements_analyzer,
                )[0];
            }
        }

        $else_start_vars = $t_else_context->references_in_scope
            ? Context::copyVarsInScope($t_else_context->vars_in_scope)
            : $t_else_context->vars_in_scope;
        $else_start_assigned_var_ids = $t_else_context->assigned_var_ids;

        $pre_else_vars_in_scope = $t_else_context->vars_in_scope;
        $pre_else_remove_vars = $t_else_context->parent_remove_vars;

        if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->else, $t_else_context) === false) {
            return false;
        }

        // an operand that throws doesn't reach the end of the ternary, but its exception leaves the expression, unless
        // it is the default of a match that no value of the subject gets to
        $context->mergeExceptions($if_context);

        /** @var string|null $match_subject_id */
        $match_subject_id = $stmt->else->getAttribute(MatchAnalyzer::DEFAULT_OF_SUBJECT);

        if ($match_subject_id === null
            || ($pre_else_vars_in_scope[$match_subject_id] ?? null)?->isNever() !== true
        ) {
            $context->mergeExceptions($t_else_context);
        }

        AndAnalyzer::recordPropertiesForgottenBy(
            $statements_analyzer,
            $stmt->else,
            $t_else_context,
            $pre_else_vars_in_scope,
            $pre_else_remove_vars,
        );

        // a branch that never finishes (throw, exit) leaves the other one as the only way past the ternary
        $if_type = $stmt->if ? $statements_analyzer->node_data->getType($stmt->if) : null;
        $else_type = $statements_analyzer->node_data->getType($stmt->else);
        $if_exits = ScopeAnalyzer::neverReturns($if_type);
        $else_exits = ScopeAnalyzer::neverReturns($else_type);

        $if_branch = new TernaryBranch(
            $if_context,
            $stmt->if,
            $if_start_vars,
            $if_start_assigned_var_ids,
            $assigned_in_conditional_var_ids,
            $statements_analyzer,
        );
        $else_branch = new TernaryBranch(
            $t_else_context,
            $stmt->else,
            $else_start_vars,
            $else_start_assigned_var_ids,
            $else_rederived_var_ids,
            $statements_analyzer,
        );

        self::mergeBranches(
            $statements_analyzer,
            $context,
            $if_scope,
            $if_conditional_scope,
            match (true) {
                // when both exit, the code after the ternary never runs, whatever it gets
                $if_exits === $else_exits => [$if_branch, $else_branch],
                $if_exits => [$else_branch],
                default => [$if_branch],
            },
            $pre_cond_vars,
            $pre_cond_clauses,
            $pre_cond_remove_vars,
            $pre_cond_assigned_var_ids,
        );

        if ($if_exits !== $else_exits) {
            $context->phantom_functions += GuardedClasses::functionsWhenResult(
                $statements_analyzer,
                $stmt->cond,
                $else_exits,
            );
        }

        self::setResultType($statements_analyzer, $stmt, $context);

        return true;
    }

    /**
     * Gives the outer context what the branches reaching the end of the ternary leave
     *
     * @param non-empty-list<TernaryBranch> $branches
     * @param array<string, Union> $pre_cond_vars
     * @param list<Clause> $pre_cond_clauses
     * @param array<string, int> $pre_cond_remove_vars
     * @param array<string, int> $pre_cond_assigned_var_ids
     */
    private static function mergeBranches(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        IfScope $if_scope,
        IfConditionalScope $if_conditional_scope,
        array $branches,
        array $pre_cond_vars,
        array $pre_cond_clauses,
        array $pre_cond_remove_vars,
        array $pre_cond_assigned_var_ids,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $assigned_in_conditional_var_ids = $if_conditional_scope->assigned_in_conditional_var_ids;

        foreach ($branches as $branch) {
            $context->removeClausesOfVarsChangedIn($branch->context, $statements_analyzer);

            // what a branch forgot by assigning its object or array isn't known after the ternary
            foreach ($context->getItemsForgottenIn($branch->context, $pre_cond_remove_vars) as $forgotten_var_id) {
                $context->remove($forgotten_var_id, false);
            }
        }

        foreach ($branches as $branch) {
            $context->detachReferencesReboundIn($branch->context, $statements_analyzer, $branch->nodes);

            if (count($branches) > 1) {
                $context->mergeConstraintsOfReferencesReboundIn($branch->context, $branch->nodes, $codebase);
            }
        }

        $assigned_var_ids = null;

        foreach ($branches as $branch) {
            // the branches start with the assignments made before the ternary
            $branch_assigned_var_ids = array_diff_assoc($branch->context->assigned_var_ids, $context->assigned_var_ids);

            $context->keepReferencesPossiblyBoundIn($branch->context);
            $if_scope->addBranchReachingTheEnd($branch->context);

            IfAnalyzer::recordNewVars(
                $statements_analyzer,
                $if_scope,
                $branch->context,
                $context,
                $branch_assigned_var_ids,
                array_diff_key($branch->context->possibly_assigned_var_ids, $context->possibly_assigned_var_ids),
                $assigned_in_conditional_var_ids,
                $branch->nodes,
                $branch->writes,
            );

            $assigned_var_ids = $assigned_var_ids === null
                ? $branch_assigned_var_ids
                : array_intersect_key($assigned_var_ids, $branch_assigned_var_ids);
        }

        // the variables assigned wherever the ternary completes
        $if_scope->assigned_var_ids = $assigned_var_ids;

        if (count($branches) > 1) {
            // what both branches only know from the condition (`isset($a['k'])`) isn't kept: it was only checked
            foreach ($if_scope->new_vars ?? [] as $var_id => $_) {
                foreach ($branches as $branch) {
                    if (!$branch->leavesUntouched($var_id)) {
                        continue 2;
                    }
                }

                unset($if_scope->new_vars[$var_id]);
            }

            self::mergeChangedVars($statements_analyzer, $context, $branches, $assigned_var_ids);
        } else {
            $branch_vars = $branches[0]->context->vars_in_scope;
            $changed_vars = $branches[0]->context->getRedefinedVars(
                $context->vars_in_scope,
                false,
                $context->references_in_scope,
            )
                + array_intersect_key($assigned_var_ids, $branch_vars);

            foreach ($changed_vars as $var_id => $_) {
                $context->vars_in_scope[$var_id] = $branch_vars[$var_id];
            }
        }

        // an enclosing ternary needs to know them too
        foreach ($branches as $branch) {
            $assigned_var_ids = array_intersect_key($assigned_var_ids, $branch->context->vars_in_scope);
        }

        foreach ($assigned_var_ids as $var_id => $assigned_at) {
            $context->assigned_var_ids[$var_id] = $assigned_at;
        }

        IfElseAnalyzer::addNewVars(
            $statements_analyzer,
            $context,
            $if_scope,
            $pre_cond_vars,
            $context->vars_possibly_in_scope,
            $assigned_in_conditional_var_ids,
        );

        foreach ($if_scope->end_contexts as $branch_context) {
            $context->mergeVariableChecks($branch_context);
            $context->vars_possibly_in_scope += $branch_context->vars_possibly_in_scope;
            // an enclosing ternary needs to know what either branch possibly assigned
            $context->possibly_assigned_var_ids += $branch_context->possibly_assigned_var_ids;
            $context->cond_referenced_var_ids += $branch_context->cond_referenced_var_ids;
        }

        // every way past the ternary goes through one of its branches
        $context->null_array_offsets_read = $if_scope->null_array_offsets_read ?? [];
        $context->keepReferencesReleasedOnEveryPath($if_scope->released_references ?? []);

        // inside a condition, the clauses about the variables it changed are still there
        if ($context->inside_conditional) {
            return;
        }

        IfElseAnalyzer::addClausesOfEveryBranch(
            $context,
            $if_scope->end_contexts,
            $pre_cond_clauses,
            $statements_analyzer,
            $pre_cond_assigned_var_ids,
        );

        if (in_array($if_conditional_scope->if_context, $if_scope->end_contexts, true)) {
            IfElseAnalyzer::addConditionallyDefinedVarClauses(
                $context,
                $if_conditional_scope->if_context,
                IfElseAnalyzer::withoutClausesChangedInOtherBranches(
                    $if_scope->negated_clauses,
                    $if_conditional_scope->if_context,
                    $if_conditional_scope->post_if_context,
                    $if_scope->end_contexts,
                ),
                $pre_cond_vars,
            );
        }
    }

    /**
     * Merges into the outer context the variables it has that one of the two branches, or both, changed
     *
     * @param non-empty-list<TernaryBranch> $branches
     * @param array<string, int> $assigned_var_ids the variables both branches assign
     */
    private static function mergeChangedVars(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $branches,
        array $assigned_var_ids,
    ): void {
        /** @var array<string, non-empty-list<TernaryBranch>> $branches_by_var_id */
        $branches_by_var_id = [];

        foreach ($branches as $branch) {
            $changed_vars = $branch->context->getRedefinedVars(
                $context->vars_in_scope,
                false,
                $context->references_in_scope,
            )
                + array_intersect_key($assigned_var_ids, $branch->context->vars_in_scope, $context->vars_in_scope);

            foreach ($changed_vars as $var_id => $_) {
                $branches_by_var_id[$var_id][] = $branch;
            }
        }

        foreach ($branches_by_var_id as $var_id => $changing_branches) {
            $outer_type = $context->vars_in_scope[$var_id];
            $changed_in_both = count($changing_branches) > 1;
            $only_narrowed = true;
            $keeps_outer_mixed = $outer_type->hasMixed();
            $has_mixed = false;

            foreach ($changing_branches as $branch) {
                $only_narrowed = $only_narrowed && self::isOnlyNarrowed($branch, $var_id);
                $keeps_outer_mixed = $keeps_outer_mixed
                    && self::keepsOuterMixedType($statements_analyzer, $context, $branch, $var_id);
                $has_mixed = $has_mixed || $branch->context->vars_in_scope[$var_id]->hasMixed();
            }

            // when both branches change it and none leaves it mixed, the union of their types is all it can be
            if ($only_narrowed || ($keeps_outer_mixed && ($has_mixed || !$changed_in_both))) {
                $type = $outer_type;

                foreach ($changing_branches as $branch) {
                    $type = $type->addParentNodes($branch->context->vars_in_scope[$var_id]->parent_nodes);
                }
            } else {
                $type = $changed_in_both ? null : $outer_type;

                foreach ($changing_branches as $branch) {
                    $type = Type::combineUnionTypes($type, $branch->context->vars_in_scope[$var_id]);
                }
            }

            $context->vars_in_scope[$var_id] = $type;
        }
    }

    /**
     * A mixed variable that a branch only narrowed, or wrote at some of its offsets, is still just mixed after the
     * ternary: merging the narrowed type back in would only produce a `mixed|Foo` union, as IfAnalyzer avoids
     */
    private static function keepsOuterMixedType(
        StatementsAnalyzer $statements_analyzer,
        Context $outer_context,
        TernaryBranch $branch,
        string $var_id,
    ): bool {
        $codebase = $statements_analyzer->codebase;
        $outer_type = $outer_context->vars_in_scope[$var_id];
        $branch_context = $branch->context;
        $branch_type = $branch_context->vars_in_scope[$var_id];

        // the branch context starts as a copy of the outer one, which can have assigned the variable earlier
        if (($branch_context->assigned_var_ids[$var_id] ?? null) === ($outer_context->assigned_var_ids[$var_id] ?? null)
            && isset($branch_context->possibly_assigned_var_ids[$var_id])
                === isset($outer_context->possibly_assigned_var_ids[$var_id])
        ) {
            return UnionTypeComparator::isContainedBy($codebase, $branch_type, $outer_type);
        }

        return !isset($branch->cond_assigned_var_ids[$var_id])
            && IfAnalyzer::isNarrowedMixed($codebase, $branch_type, $outer_type)
            && !$branch->writes->mayAssignAsAWhole($var_id);
    }

    /**
     * Whether only the condition narrowed the variable in this branch, which then left it untouched. It keeps its
     * outer type, as IfAnalyzer does: the condition doesn't change its value, and the narrowing says nothing about the
     * paths through the other branch
     *
     * @psalm-capabilities read-props
     */
    private static function isOnlyNarrowed(TernaryBranch $branch, string $var_id): bool
    {
        return !isset($branch->cond_assigned_var_ids[$var_id]) && $branch->leavesUntouched($var_id);
    }

    private static function setResultType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Ternary $stmt,
        Context $context,
    ): void {
        $lhs_type = null;
        $stmt_cond_type = $statements_analyzer->node_data->getType($stmt->cond);
        if ($stmt->if) {
            $lhs_type = $statements_analyzer->node_data->getType($stmt->if);
        } elseif ($stmt_cond_type) {
            $if_return_type_reconciled = AssertionReconciler::reconcile(
                new Truthy(),
                $stmt_cond_type,
                '',
                $statements_analyzer,
                $context->inside_loop,
                [],
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
            );

            $lhs_type = $if_return_type_reconciled;
        }

        if ($lhs_type && ($stmt_else_type = $statements_analyzer->node_data->getType($stmt->else))) {
            $stmt_type = match (true) {
                $stmt_cond_type?->isAlwaysFalsy() => $stmt_else_type,
                $stmt_cond_type?->isAlwaysTruthy() => $lhs_type,
                default => Type::combineUnionTypes($lhs_type, $stmt_else_type),
            };

            if ($stmt_cond_type?->isFromTypeVariable()) {
                // its type doesn't tell which of them the value is
                $stmt_type = $stmt_type->addParentNodes([
                    ...($stmt->if ? $lhs_type : $stmt_cond_type)->parent_nodes,
                    ...$stmt_else_type->parent_nodes,
                ])->setFromTypeVariable(true);
            }
        } else {
            $stmt_type = Type::getMixed();
        }

        $statements_analyzer->node_data->setType($stmt, $stmt_type);
    }
}
