<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block\IfElse;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\AlgebraAnalyzer;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\BranchWrites;
use Psalm\Internal\Analyzer\Statements\Block\IfElseAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\AndAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Scope\IfConditionalScope;
use Psalm\Internal\Scope\IfScope;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualBooleanOr;
use Psalm\Node\Expr\VirtualBooleanNot;
use Psalm\Node\Expr\VirtualFuncCall;
use Psalm\Node\Name\VirtualFullyQualified;
use Psalm\Node\VirtualArg;
use Psalm\Storage\Assertion;
use Psalm\Type;
use Psalm\Type\Atomic\TEmptyMixed;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_any;
use function array_diff;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_key_first;
use function array_key_last;
use function array_keys;
use function array_merge;
use function count;
use function in_array;
use function is_int;
use function spl_object_id;
use function str_contains;
use function str_ends_with;
use function str_starts_with;

use const ARRAY_FILTER_USE_KEY;

/**
 * @internal
 */
final class IfAnalyzer
{
    /**
     * The variables referenced by a condition, without those whose type the clauses holding before it settle
     *
     * @param list<Clause> $entry_clauses
     * @param array<string, list<list<Assertion>>> $reconcilable_types
     * @param array<string, array<int, array<int, Assertion>>> $active_types
     * @param array<string, bool> $cond_referenced_var_ids
     * @param bool $keep_vars_the_condition_asserts the entry clauses only get in the way when they assert
     *                                              something of a variable the condition doesn't
     * @return array<string, bool>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function withoutVarsOfEntryClauses(
        array $entry_clauses,
        array $reconcilable_types,
        array $active_types,
        array $cond_referenced_var_ids,
        bool $keep_vars_the_condition_asserts,
    ): array {
        $omit_keys = [];

        foreach ($entry_clauses as $clause) {
            $omit_keys += array_intersect_key($cond_referenced_var_ids, $clause->possibilities);
        }

        if ($omit_keys === []) {
            return $cond_referenced_var_ids;
        }

        $omit_keys = array_diff_key($omit_keys, Algebra::getTruthsFromFormula($entry_clauses));

        if ($keep_vars_the_condition_asserts) {
            foreach ($reconcilable_types as $var_id => $anded_types) {
                if (count(array_intersect_key($anded_types, $active_types[$var_id] ?? [])) === count($anded_types)) {
                    unset($omit_keys[$var_id]);
                }
            }
        }

        return array_diff_key($cond_referenced_var_ids, $omit_keys);
    }

    /**
     * @param  array<string, Union> $pre_assignment_else_redefined_vars
     * @return false|null
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\If_ $stmt,
        IfScope $if_scope,
        IfConditionalScope $if_conditional_scope,
        Context $if_context,
        Context $outer_context,
        array $pre_assignment_else_redefined_vars,
    ): ?bool {
        $cond_referenced_var_ids = $if_conditional_scope->cond_referenced_var_ids;

        $restored_var_ids = self::restoreVarsWhereFallenThrough($stmt, $if_context);

        $active_if_types = [];

        $reconcilable_if_types = Algebra::getTruthsFromFormula(
            $if_context->clauses,
            spl_object_id($stmt->cond),
            $cond_referenced_var_ids,
            $active_if_types,
        );

        // the cases a switch falls through are checked by the conditions of the case they fall into
        $cond_referenced_var_ids = self::withoutVarsOfEntryClauses(
            $outer_context->clauses,
            $reconcilable_if_types,
            $active_if_types,
            $cond_referenced_var_ids,
            !$stmt->getAttribute('switchFallthrough'),
        );

        $changed_var_ids = [];
        $entry_types = $if_context->vars_in_scope;

        // if the if has an || in the conditional, we cannot easily reason about it
        if ($reconcilable_if_types !== []) {
            [$if_context->vars_in_scope, $if_context->references_in_scope] = Reconciler::reconcileKeyedTypes(
                $reconcilable_if_types,
                AndAnalyzer::removeIssetOfAssignedItems(
                    AndAnalyzer::removeAssertionsCheckedByTheAnd($stmt->cond, $active_if_types),
                    $if_conditional_scope->assigned_in_conditional_var_ids,
                ),
                $if_context->vars_in_scope,
                $if_context->references_in_scope,
                $changed_var_ids,
                $cond_referenced_var_ids,
                $statements_analyzer,
                $statements_analyzer->getTemplateTypeMap() ?: [],
                $if_context->inside_loop,
                $outer_context->check_variables
                    ? new CodeLocation(
                        $statements_analyzer,
                        $stmt->cond instanceof PhpParser\Node\Expr\BooleanNot
                            ? $stmt->cond->expr
                            : $stmt->cond,
                        $outer_context->include_location,
                    ) : null,
            );

            foreach ($reconcilable_if_types as $var_id => $_) {
                $if_context->vars_possibly_in_scope[$var_id] = true;
            }

            if ($changed_var_ids !== []) {
                self::forgetWhatDependsOnReconciledVars(
                    $statements_analyzer,
                    $if_context,
                    $changed_var_ids,
                    $entry_types,
                    $cond_referenced_var_ids,
                    $reconcilable_if_types,
                );
            }
        }

        $narrowed_var_ids = self::forgetWhatDependsOnVarsNarrowedInTheCondition(
            $statements_analyzer,
            $if_context,
            $entry_types,
            $changed_var_ids,
            $if_conditional_scope,
            $cond_referenced_var_ids,
        );

        self::narrowRestoredVars(
            $statements_analyzer,
            $stmt->cond,
            $if_context,
            $restored_var_ids,
            $reconcilable_if_types,
        );

        $outer_context->vars_possibly_in_scope =
            $if_context->vars_possibly_in_scope + $outer_context->vars_possibly_in_scope;

        $old_if_context = clone $if_context;

        $codebase = $statements_analyzer->codebase;

        $assigned_var_ids = $if_context->assigned_var_ids;
        $possibly_assigned_var_ids = $if_context->possibly_assigned_var_ids;
        $if_context->assigned_var_ids = [];
        $if_context->possibly_assigned_var_ids = $restored_var_ids;

        if ($statements_analyzer->analyze(
            $stmt->stmts,
            $if_context,
        ) === false
        ) {
            return false;
        }

        $outer_context->removeClausesOfVarsChangedIn($if_context, $statements_analyzer);

        $final_actions = $if_context->isUnreachableForThis()
            ? [ScopeAnalyzer::ACTION_END]
            : ScopeAnalyzer::getControlActions(
                $stmt->stmts,
                $statements_analyzer->node_data,
                [],
            );
        // has a return/throw at end
        $has_ending_statements = $final_actions === [ScopeAnalyzer::ACTION_END];

        $has_leaving_statements = ScopeAnalyzer::leavesScope($final_actions);

        $if_scope->final_actions = $final_actions;

        if (in_array(ScopeAnalyzer::ACTION_NONE, $final_actions, true)) {
            $if_scope->phantom_classes_of_blocks[] = $if_context->phantom_classes;
        }

        $new_assigned_var_ids = $if_context->assigned_var_ids;
        $new_possibly_assigned_var_ids = $if_context->possibly_assigned_var_ids;

        $if_context->assigned_var_ids = array_merge($assigned_var_ids, $new_assigned_var_ids);
        $if_context->possibly_assigned_var_ids = array_merge(
            $possibly_assigned_var_ids,
            $new_possibly_assigned_var_ids,
        );

        IfElseAnalyzer::mergeByRefConstraints(
            $statements_analyzer,
            $outer_context,
            $old_if_context,
            $if_context,
            $if_scope,
            $stmt,
            $has_ending_statements,
        );

        if (!$has_leaving_statements) {
            $outer_context->detachReferencesReboundIn($if_context, $statements_analyzer, $stmt->stmts);

            self::updateIfScope(
                $statements_analyzer,
                $if_scope,
                $if_context,
                $outer_context,
                array_merge($new_assigned_var_ids, $if_conditional_scope->assigned_in_conditional_var_ids),
                $new_possibly_assigned_var_ids,
                $narrowed_var_ids,
                assigned_in_conditional_var_ids: $if_conditional_scope->assigned_in_conditional_var_ids,
                branch_nodes: $stmt->stmts,
            );

            if ($if_scope->reasonable_clauses) {
                // remove all reasonable clauses that would be negated by the if stmts
                $if_scope->reasonable_clauses = Context::filterClausesOfAssignedVars(
                    $if_scope->reasonable_clauses,
                    $new_assigned_var_ids,
                    $if_context,
                    $statements_analyzer,
                );
            }
        } else {
            $if_scope->reasonable_clauses = [];

            // unlike its assignments, the constants a `defined()` of the condition recorded exist after it
            $if_scope->post_leaving_if_context?->addConstantsOf($outer_context);

            // If we're assigning inside
            if ($if_scope->post_leaving_if_context) {
                self::addConditionallyAssignedVarsToContext(
                    $statements_analyzer,
                    $stmt->cond,
                    $if_scope->post_leaving_if_context,
                    $outer_context,
                    // the variables only some paths through the condition assign may have changed too
                    FormulaGenerator::getAssignedVarIds(
                        $stmt->cond,
                        $outer_context->self,
                        $statements_analyzer->node_data,
                    ) + $if_conditional_scope->assigned_in_conditional_var_ids,
                    // nothing else narrows what the condition tested when it assigns no variable for sure
                    !array_filter($if_conditional_scope->assigned_in_conditional_var_ids),
                );
            }
        }

        // update the parent context as necessary, but only if we can safely reason about type negation.
        // We only update vars that changed both at the start of the if block and then again by an assignment
        // in the if statement. A variable the condition defines is typed from what every branch leaves in it.
        $vars_to_update = array_keys(array_diff_key(
            array_intersect_key($pre_assignment_else_redefined_vars, $if_scope->negated_types),
            array_diff_key($if_conditional_scope->assigned_in_conditional_var_ids, $outer_context->vars_in_scope),
        ));

        if ($vars_to_update !== []) {
            // update() replaces the part of the type that enters the if, which is only known when the code skipping
            // the if cannot see the same values (unlike with `if ($b || $a === null)`). Without an else, the type
            // after the if is then the one at the end of its body or at the start of the implicit else. A mixed
            // type, which update() cannot split either, and a type the body leaves as it is are left to it.
            $overlapping_var_ids = $stmt->else || $stmt->elseifs ? [] : array_filter(
                $vars_to_update,
                static function (string $var_id) use (
                    $old_if_context,
                    $if_context,
                    $pre_assignment_else_redefined_vars,
                    $codebase,
                ): bool {
                    $if_type = $old_if_context->vars_in_scope[$var_id] ?? null;
                    $else_type = $pre_assignment_else_redefined_vars[$var_id];

                    return $if_type !== null
                        && !($if_context->vars_in_scope[$var_id] ?? null)?->equals($if_type)
                        && !$if_type->hasMixed()
                        && !$else_type->hasMixed()
                        && !$else_type->isNever()
                        && !$else_type->failed_reconciliation
                        && UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $if_type, $else_type);
                },
            );

            $outer_context->update(
                $old_if_context,
                $if_context,
                $has_leaving_statements,
                array_diff($vars_to_update, $overlapping_var_ids),
                $if_scope->updated_vars,
                $codebase,
            );

            // after a leaving if, the code continues from the else, whose type IfElseAnalyzer applies
            if (!$has_leaving_statements) {
                foreach ($overlapping_var_ids as $var_id) {
                    if ($if_context->hasVariable($var_id)) {
                        $outer_context->vars_in_scope[$var_id] = Type::combineUnionTypes(
                            $if_context->vars_in_scope[$var_id],
                            $pre_assignment_else_redefined_vars[$var_id],
                            $codebase,
                        );
                        $if_scope->updated_vars[$var_id] = true;
                    }
                }
            }
        }

        if (!$has_leaving_statements) {
            $if_scope->recordVarsPossiblyInScope($if_context, $outer_context);
            $outer_context->mergeVariableChecks($if_context);
        }

        if ($outer_context->collect_exceptions) {
            $outer_context->mergeExceptions($if_context);
        }

        self::trackReferencesOfBranch(
            $statements_analyzer,
            $outer_context,
            $old_if_context,
            $if_context,
            $has_ending_statements,
            $if_scope,
        );

        return null;
    }

    /**
     * The statements of a case that falls through run before the conditions of the next cases, so without what these
     * assign
     *
     * @return array<string, bool> the variables given back the type from before those conditions
     */
    private static function restoreVarsWhereFallenThrough(PhpParser\Node\Stmt\If_ $stmt, Context $if_context): array
    {
        /** @var array<string, ?Union> $restore_vars */
        $restore_vars = $stmt->getAttribute('switchFallthroughRestoreVars', []);
        $restored_var_ids = [];

        foreach ($restore_vars as $var_id => $restored_type) {
            if ($restored_type === null) {
                unset($if_context->vars_in_scope[$var_id]);
            } else {
                $if_context->vars_in_scope[$var_id] = $restored_type;
            }

            $restored_var_ids[$var_id] = true;
        }

        return $restored_var_ids;
    }

    /**
     * The clauses of the context lack those that narrowed the type a restored variable had while the condition was
     * analysed, as the left of an `&&` does
     *
     * @param array<string, bool> $restored_var_ids
     * @param array<string, mixed> $reconciled_types the variables narrowed by the clauses of the context
     */
    private static function narrowRestoredVars(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $cond,
        Context $if_context,
        array $restored_var_ids,
        array $reconciled_types,
    ): void {
        $var_ids = array_diff_key($restored_var_ids, $reconciled_types);
        $var_ids = array_intersect_key($var_ids, $if_context->vars_in_scope);

        if ($var_ids === []) {
            return;
        }

        $cond_id = spl_object_id($cond);
        $truths = array_intersect_key(
            Algebra::getTruthsFromFormula(FormulaGenerator::getFormula(
                $cond_id,
                $cond_id,
                $cond,
                $if_context->self,
                $statements_analyzer,
                $statements_analyzer->codebase,
            )),
            $var_ids,
        );

        if ($truths === []) {
            return;
        }

        $changed_var_ids = [];

        // without a location, as the case reported what is wrong with its condition
        [$if_context->vars_in_scope, $if_context->references_in_scope] = Reconciler::reconcileKeyedTypes(
            $truths,
            [],
            $if_context->vars_in_scope,
            $if_context->references_in_scope,
            $changed_var_ids,
            [],
            $statements_analyzer,
            $statements_analyzer->getTemplateTypeMap() ?? [],
            $if_context->inside_loop,
        );
    }

    /**
     * After the condition of a branch narrowed some variables, removes the clauses it settled and updates the other
     * variables that depend on them
     *
     * @param array<string, bool> $reconciled_var_ids
     * @param array<string, Union> $types_before
     * @param array<string, bool> $cond_referenced_var_ids
     * @param array<string, mixed> $asserted_types the types the condition asserted, by variable id
     */
    public static function forgetWhatDependsOnReconciledVars(
        StatementsAnalyzer $statements_analyzer,
        Context $branch_context,
        array $reconciled_var_ids,
        array $types_before,
        array $cond_referenced_var_ids,
        array $asserted_types,
    ): void {
        $branch_context->clauses = AlgebraAnalyzer::removeReconciledClauses(
            $branch_context->clauses,
            $reconciled_var_ids,
            $branch_context->vars_in_scope,
            $statements_analyzer,
        )[0];

        self::readAgainWhatDependsOnReconciledVars(
            $statements_analyzer,
            $branch_context,
            $reconciled_var_ids,
            $types_before,
            $cond_referenced_var_ids,
            $asserted_types,
        );
    }

    /**
     * After a condition narrowed some variables, updates the other variables that depend on them: `$this->function`
     * once `$this` is narrowed
     *
     * @param array<string, bool> $reconciled_var_ids
     * @param array<string, Union> $types_before
     * @param array<string, mixed> $cond_referenced_var_ids only the keys are read
     * @param array<string, mixed> $asserted_types the types the condition asserted, by variable id
     */
    public static function readAgainWhatDependsOnReconciledVars(
        StatementsAnalyzer $statements_analyzer,
        Context $branch_context,
        array $reconciled_var_ids,
        array $types_before,
        array $cond_referenced_var_ids,
        array $asserted_types,
    ): void {
        $codebase = $statements_analyzer->codebase;

        foreach ($reconciled_var_ids as $changed_var_id => $_) {
            // an array whose shape changed because the condition narrowed one of its offsets keeps its other offsets
            if (isset($types_before[$changed_var_id])
                && $types_before[$changed_var_id]->isArray()
                && array_any(
                    array_keys($reconciled_var_ids),
                    static fn(string $reconciled_var_id): bool => str_starts_with(
                        $reconciled_var_id,
                        $changed_var_id . '[',
                    ),
                )
            ) {
                continue;
            }

            foreach ($branch_context->vars_in_scope as $var_id => $_) {
                // the cheap checks come first: this runs for every variable in scope and every variable narrowed
                if (str_contains($var_id, $changed_var_id)
                    && !array_key_exists($var_id, $reconciled_var_ids)
                    && !array_key_exists($var_id, $cond_referenced_var_ids)
                    && Reconciler::dependsOnNarrowedVar(
                        $codebase,
                        $var_id,
                        $changed_var_id,
                        $branch_context->vars_in_scope,
                    )
                    // an asserted offset of an array keeps its type, unless the narrowed var is its index or it is
                    // mixed. One of anything else (a string, a callable) is read again from what that was narrowed to
                    && (!isset($asserted_types[$var_id])
                        || str_contains($var_id, '[' . $changed_var_id . ']')
                        || $branch_context->vars_in_scope[$var_id]->isMixed()
                        || !isset($branch_context->vars_in_scope[$changed_var_id])
                        || !$branch_context->vars_in_scope[$changed_var_id]->isArray())
                    && !Reconciler::narrowingKeepsDescendant(
                        $codebase,
                        $types_before[$changed_var_id] ?? null,
                        $branch_context->vars_in_scope[$changed_var_id] ?? null,
                        $changed_var_id,
                        $var_id,
                    )
                ) {
                    Reconciler::updateDependentVarOfBranch($codebase, $branch_context, $var_id, $changed_var_id);
                }
            }
        }
    }

    /**
     * Whether no code of the function runs after a branch: a catch or a finally may run after a return or a throw
     *
     * @psalm-mutation-free
     */
    public static function leavesForGood(Context $outer_context, bool $has_ending_statements): bool
    {
        return $has_ending_statements && !$outer_context->inside_try && !$outer_context->finally_scope;
    }

    /**
     * Track references set in a branch to make sure they aren't reused later: after a return or a throw, only a catch
     * or a finally can reuse those of its body
     *
     * @param Context $old_branch_context the branch after its condition, before its body
     * @param IfScope|null $if_scope null for an implicit else
     * @psalm-capabilities read-props|write-props
     */
    public static function trackReferencesOfBranch(
        StatementsAnalyzer $statements_analyzer,
        Context $outer_context,
        Context $old_branch_context,
        Context $branch_context,
        bool $has_ending_statements,
        ?IfScope $if_scope,
    ): void {
        $leaves_for_good = self::leavesForGood($outer_context, $has_ending_statements);

        $outer_context->updateReferencesPossiblyFromConfusingScope(
            $leaves_for_good ? $old_branch_context : $branch_context,
            $statements_analyzer,
        );

        if (!$leaves_for_good) {
            $if_scope?->keepReferencesReleasedIn($branch_context);
        }
    }

    /**
     * Gives $post_if_context the types that the variables the condition assigns have where it has $cond_result: every
     * expression that ran there is asserted in turn, from the context before the condition
     *
     * @param array<string, int|true> $assigned_in_conditional_var_ids
     * @param bool $keeps_mixed_assignments see NodeDataProvider::startTrial()
     */
    public static function addConditionallyAssignedVarsToContext(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $cond,
        Context $post_leaving_if_context,
        Context $post_if_context,
        array $assigned_in_conditional_var_ids,
        bool $keeps_mixed_assignments,
        bool $cond_result = false,
    ): void {
        // this filters out coercions to expected types in ArgumentAnalyzer
        $assigned_in_conditional_var_ids = array_filter($assigned_in_conditional_var_ids);

        if ($assigned_in_conditional_var_ids === []) {
            return;
        }

        // if there was no assignment in the first expression it's safe to proceed
        $statements_analyzer->node_data->startTrial($keeps_mixed_assignments);
        $edits_before = IssueBuffer::startDiscardedRecording(is_trial: true);

        try {
            foreach (FormulaGenerator::getExprsEvaluatedWhere($cond, $cond_result) as [$expr, $result]) {
                if ($result) {
                    $asserted_expr = $expr;
                } elseif ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd) {
                    $asserted_expr = new VirtualBooleanOr(
                        self::negateExpr($expr->left),
                        self::negateExpr($expr->right),
                        $expr->getAttributes(),
                    );
                } else {
                    $asserted_expr = self::negateExpr($expr);
                }

                $fake_assert = new VirtualFuncCall(
                    new VirtualFullyQualified('assert'),
                    [new VirtualArg(
                        $asserted_expr,
                        false,
                        false,
                        $expr->getAttributes(),
                    )],
                    $expr->getAttributes(),
                );

                $post_leaving_if_context->inside_negation = !$post_leaving_if_context->inside_negation;

                ExpressionAnalyzer::analyze(
                    $statements_analyzer,
                    $fake_assert,
                    $post_leaving_if_context,
                );

                $post_leaving_if_context->inside_negation = !$post_leaving_if_context->inside_negation;
            }
        } finally {
            IssueBuffer::stopDiscardedRecording($edits_before);
            $statements_analyzer->node_data->rollbackTrial();
        }

        foreach ($assigned_in_conditional_var_ids as $var_id => $_) {
            if (isset($post_leaving_if_context->vars_in_scope[$var_id])) {
                $post_if_context->vars_in_scope[$var_id] = $post_leaving_if_context->vars_in_scope[$var_id];
            }
        }
    }

    private static function negateExpr(PhpParser\Node\Expr $expr): PhpParser\Node\Expr
    {
        if ($expr instanceof PhpParser\Node\Expr\BooleanNot) {
            return $expr->expr;
        }

        return new VirtualBooleanNot($expr, $expr->getAttributes());
    }

    /**
     * The variables the condition already narrowed while it was analysed (the left side of an `&&` narrows the right
     * one, and the branch) are not changed by the reconciliation: what depends on them and the condition didn't narrow
     * after them, or the reconciliation didn't narrow, is read again from their new type
     *
     * @param array<string, Union> $entry_types the types of the branch before the reconciliation
     * @param array<string, bool> $changed_var_ids the variables the reconciliation changed
     * @param array<string, bool> $cond_referenced_var_ids
     * @return array<string, bool> the variables the reconciliation changed, and those the condition narrowed without
     *     writing them
     */
    public static function forgetWhatDependsOnVarsNarrowedInTheCondition(
        StatementsAnalyzer $statements_analyzer,
        Context $branch_context,
        array $entry_types,
        array $changed_var_ids,
        IfConditionalScope $if_conditional_scope,
        array $cond_referenced_var_ids,
    ): array {
        $pre_condition_types = $if_conditional_scope->pre_condition_vars_in_scope;
        $changed_by_condition = [];
        $narrowed_var_ids = [];

        foreach ($entry_types as $var_id => $type) {
            if (isset($pre_condition_types[$var_id]) && $type->equals($pre_condition_types[$var_id], false, false)) {
                continue;
            }

            $changed_by_condition[$var_id] = true;

            if (!isset($changed_var_ids[$var_id])
                && isset($pre_condition_types[$var_id])
                && !self::isWrittenByTheCondition($var_id, $if_conditional_scope->assigned_in_conditional_var_ids)
            ) {
                $narrowed_var_ids[$var_id] = true;
            }
        }

        // an array whose shape changed because the condition narrowed one of its offsets keeps its other offsets
        $forgotten_var_ids = array_filter(
            $narrowed_var_ids,
            static fn(string $var_id): bool => !array_any(
                array_keys($changed_by_condition),
                static fn(string $changed_var_id): bool => str_starts_with($changed_var_id, $var_id . '['),
            ),
            ARRAY_FILTER_USE_KEY,
        );

        if ($forgotten_var_ids !== []) {
            self::forgetWhatDependsOnReconciledVars(
                $statements_analyzer,
                $branch_context,
                $forgotten_var_ids,
                $pre_condition_types,
                $cond_referenced_var_ids + $changed_by_condition + $changed_var_ids,
                [],
            );
        }

        return $changed_var_ids + $narrowed_var_ids;
    }

    /**
     * @param array<string, int> $assigned_in_conditional_var_ids
     * @psalm-pure
     */
    private static function isWrittenByTheCondition(string $var_id, array $assigned_in_conditional_var_ids): bool
    {
        foreach ($assigned_in_conditional_var_ids as $assigned_var_id => $_) {
            if ($assigned_var_id === $var_id || BranchWrites::isItemOf($assigned_var_id, $var_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, int>    $assigned_var_ids
     * @param  array<string, bool>   $possibly_assigned_var_ids
     * @param  array<string, bool>   $newly_reconciled_var_ids
     * @param  array<string, int>    $assigned_in_conditional_var_ids
     * @param  array<PhpParser\Node> $branch_nodes the code of the branch
     */
    public static function updateIfScope(
        StatementsAnalyzer $statements_analyzer,
        IfScope $if_scope,
        Context $if_context,
        Context $outer_context,
        array $assigned_var_ids,
        array $possibly_assigned_var_ids,
        array $newly_reconciled_var_ids,
        array $assigned_in_conditional_var_ids,
        array $branch_nodes,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $if_scope->addBranchReachingTheEnd($if_context);

        $branch_writes = new BranchWrites($branch_nodes, $statements_analyzer);
        $redefined_vars = $if_context->getRedefinedVars($outer_context->vars_in_scope);

        foreach ($redefined_vars as $var_id => $type) {
            if ($type->equals($outer_context->vars_in_scope[$var_id], true, false)) {
                $if_scope->data_flow_only_redefined_vars[$var_id] = true;
            }
        }

        self::recordNewVars(
            $statements_analyzer,
            $if_scope,
            $if_context,
            $outer_context,
            $assigned_var_ids,
            $possibly_assigned_var_ids,
            $assigned_in_conditional_var_ids,
            $branch_nodes,
            $branch_writes,
        );

        // the branches after the condition of an elseif have what it assigned
        foreach ($if_scope->elseif_cond_assigned_var_ids as $var_id => $_) {
            $possibly_assigned_var_ids[$var_id] = true;
        }

        $possibly_redefined_vars = $redefined_vars;

        foreach ($possibly_assigned_var_ids as $var_id => $_) {
            if (!isset($outer_context->vars_in_scope[$var_id])) {
                continue;
            }

            if (isset($if_context->vars_in_scope[$var_id])) {
                // the branch may assign the type from before the if, part of which the update of the if removed
                if (isset($if_scope->updated_vars[$var_id])) {
                    $possibly_redefined_vars[$var_id] = $if_context->vars_in_scope[$var_id];
                }
            } elseif (ExpressionIdentifier::isPlainVarId($var_id)) {
                // a variable the branch unset is possibly undefined afterwards
                $possibly_redefined_vars[$var_id] = Type::getNever()->setPossiblyUndefined(true);
            }
        }

        foreach ($possibly_redefined_vars as $var_id => $type) {
            // the type from before the if has the values of a type that is only narrowed, unless the update of the if
            // removed them
            if (!isset($possibly_assigned_var_ids[$var_id])
                && !isset($assigned_in_conditional_var_ids[$var_id])
                && isset($newly_reconciled_var_ids[$var_id])
                && !isset($if_scope->updated_vars[$var_id])
            ) {
                unset($possibly_redefined_vars[$var_id]);
            } elseif (isset($outer_context->vars_in_scope[$var_id])
                && !isset($assigned_in_conditional_var_ids[$var_id])
                && self::isNarrowedMixed($codebase, $type, $outer_context->vars_in_scope[$var_id])
                && !$branch_writes->mayAssignAsAWhole($var_id)
            ) {
                // with the data flow of the branch only: where the variable keeps the nodes it had before, another
                // way past the if keeps them, and when every other branch leaves, a type narrowed away from taints
                // (see Reconciler) would get them back
                $possibly_redefined_vars[$var_id] = $outer_context->vars_in_scope[$var_id]
                    ->setParentNodes($type->parent_nodes);
            }
        }

        if ($if_scope->assigned_var_ids === null) {
            $if_scope->assigned_var_ids = $assigned_var_ids;
        } else {
            $if_scope->assigned_var_ids = array_intersect_key($assigned_var_ids, $if_scope->assigned_var_ids);
        }

        $if_scope->possibly_assigned_var_ids += $possibly_assigned_var_ids;

        if ($if_scope->redefined_vars === null) {
            $if_scope->redefined_vars = $redefined_vars;
            $if_scope->possibly_redefined_vars = $possibly_redefined_vars;
        } else {
            foreach ($if_scope->redefined_vars as $redefined_var => $type) {
                if (!isset($redefined_vars[$redefined_var])) {
                    unset($if_scope->redefined_vars[$redefined_var]);
                } else {
                    $if_scope->redefined_vars[$redefined_var] = Type::combineUnionTypes(
                        $redefined_vars[$redefined_var],
                        $type,
                        $codebase,
                    );

                    $outer_type = $outer_context->vars_in_scope[$redefined_var] ?? null;

                    // a value that is fresh in every branch but not before, like `new B` and a null, isn't redefined:
                    // the type from before is kept, without the freshness
                    if ($outer_type !== null
                        && $if_scope->redefined_vars[$redefined_var]
                            ->setProperties(['reference_free' => $outer_type->reference_free])
                            ->equals($outer_type)
                    ) {
                        unset($if_scope->redefined_vars[$redefined_var]);
                    }
                }
            }

            foreach ($possibly_redefined_vars as $var => $type) {
                $if_scope->possibly_redefined_vars[$var] = Type::combineUnionTypes(
                    $type,
                    $if_scope->possibly_redefined_vars[$var] ?? null,
                    $codebase,
                );
            }
        }
    }

    /**
     * Records the variables that a branch reaching the end of the if (or of the ternary) has and the outer context
     * doesn't, for IfElseAnalyzer::addNewVars()
     *
     * @param array<string, int> $assigned_var_ids
     * @param array<string, bool> $possibly_assigned_var_ids
     * @param array<string, int> $assigned_in_conditional_var_ids
     * @param array<PhpParser\Node> $branch_nodes the code of the branch
     */
    public static function recordNewVars(
        StatementsAnalyzer $statements_analyzer,
        IfScope $if_scope,
        Context $if_context,
        Context $outer_context,
        array $assigned_var_ids,
        array $possibly_assigned_var_ids,
        array $assigned_in_conditional_var_ids,
        array $branch_nodes,
        BranchWrites $branch_writes,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $new_vars = array_diff_key($if_context->vars_in_scope, $outer_context->vars_in_scope);

        foreach ($new_vars as $new_var => $type) {
            self::recordNewVarAssignment(
                $if_scope,
                $new_var,
                $assigned_in_conditional_var_ids,
                $branch_writes,
            );

            // only variables the branch defines: `$a->b` and `$a['b']` are narrowings of an expression, `isset($a)`
            // doesn't define `$a`, and the type of a variable possibly defined before the branch (by an earlier
            // iteration) or by its condition (which the paths skipping the branch evaluate too) isn't all in it.
            // The paths skipping an elseif go through another elseif or the else, which has what they give it.
            if (!ExpressionIdentifier::isPlainVarId($new_var)
                || (!isset($if_scope->vars_defined_by_elseif_conds[$new_var])
                    && (isset($outer_context->vars_possibly_in_scope[$new_var])
                        || isset($assigned_in_conditional_var_ids[$new_var])
                        || (!isset($assigned_var_ids[$new_var])
                            && !isset($possibly_assigned_var_ids[$new_var])
                            && !$branch_writes->mayAssignAsAWhole($new_var, true))))
            ) {
                continue;
            }

            $if_scope->partial_new_vars[$new_var] = isset($if_scope->partial_new_vars[$new_var])
                ? Type::combineUnionTypes($if_scope->partial_new_vars[$new_var], $type, $codebase)
                : $type;
        }

        $branch_range = $branch_nodes !== []
            ? [
                $branch_nodes[array_key_first($branch_nodes)]->getStartFilePos(),
                $branch_nodes[array_key_last($branch_nodes)]->getEndFilePos(),
            ]
            : null;

        foreach ($if_context->vars_possibly_in_scope as $var_id => $_) {
            if (!isset($if_context->vars_in_scope[$var_id])
                && (!isset($outer_context->vars_possibly_in_scope[$var_id])
                    || isset($if_scope->vars_defined_by_elseif_conds[$var_id]))
            ) {
                // the assignments of the branch, not those another branch overwrote
                $if_scope->untyped_new_vars[$var_id] = [
                    ...$if_scope->untyped_new_vars[$var_id] ?? [],
                    ...$branch_range
                        ? $statements_analyzer->getParentNodesForPossiblyUndefinedVariable($var_id, $branch_range)
                        : [],
                ];
            }
        }

        if ($if_scope->new_vars === null) {
            $if_scope->new_vars = $new_vars;
        } else {
            foreach ($if_scope->new_vars as $new_var => $type) {
                if (!isset($if_context->vars_in_scope[$new_var])) {
                    unset($if_scope->new_vars[$new_var]);
                } elseif (str_ends_with($new_var, ']')
                    && $type->possibly_undefined !== $if_context->vars_in_scope[$new_var]->possibly_undefined
                ) {
                    unset($if_scope->new_vars[$new_var]);
                    $if_scope->unknown_offsets[$new_var] = true;
                } else {
                    $if_scope->new_vars[$new_var] = Type::combineUnionTypes(
                        $type,
                        $if_context->vars_in_scope[$new_var],
                        $codebase,
                    );
                }
            }
        }
    }

    /**
     * Whether the type a branch leaves a mixed variable with only narrows it, as when the branch only checked it or
     * wrote at some of its offsets: the variable is still just mixed after the branch, and merging the narrowed type
     * back in would only produce a `mixed|Foo` union
     */
    public static function isNarrowedMixed(Codebase $codebase, Union $branch_type, Union $outer_type): bool
    {
        return $outer_type->hasMixed()
            && (!$branch_type->possibly_undefined || $outer_type->possibly_undefined)
            && UnionTypeComparator::isContainedBy($codebase, $branch_type, $outer_type);
    }

    /**
     * Gives the mixed items of a shape that a statement only narrowed the type they had before it, as isNarrowedMixed()
     * does for a variable: `array{i: string}` is `array{i: mixed}` again
     */
    public static function widenCheckedMixedItems(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Union $branch_type,
        Union $outer_type,
        string $var_id,
        BranchWrites $stmt_writes,
    ): Union {
        $outer_atomics = $outer_type->getAtomicTypes();
        $types = $branch_type->getAtomicTypes();

        foreach ($types as $type_key => $atomic) {
            $outer_atomic = $outer_atomics[$type_key] ?? null;

            if ($atomic instanceof TKeyedArray) {
                // the properties of disjoint shapes are those of all of them
                if (!$outer_atomic instanceof TKeyedArray
                    || $atomic->hasDisjointMembers()
                    || $outer_atomic->hasDisjointMembers()
                ) {
                    continue;
                }
            } elseif (!$atomic instanceof TObjectWithProperties || !$outer_atomic instanceof TObjectWithProperties) {
                continue;
            }

            $properties = $atomic->properties;

            foreach ($properties as $key => $item_type) {
                $outer_item_type = $outer_atomic->properties[$key] ?? null;

                if ($outer_item_type === null || $item_type === $outer_item_type || $item_type->isMixed()) {
                    continue;
                }

                $item_id = $atomic instanceof TKeyedArray
                    ? $var_id . '[' . (is_int($key) ? $key : ExpressionIdentifier::quoteOffset($key)) . ']'
                    : $var_id . '->' . $key;

                if (!self::isNarrowedMixed($statements_analyzer->codebase, $item_type, $outer_item_type)) {
                    $properties[$key] = self::widenCheckedMixedItems(
                        $statements_analyzer,
                        $context,
                        $item_type,
                        $outer_item_type,
                        $item_id,
                        $stmt_writes,
                    );
                } elseif (!isset($context->references_in_scope[$item_id])
                    // the statement may write it through a reference to it
                    && ($context->referenced_counts[$item_id] ?? 0) === 0
                    && !$stmt_writes->mayAssignAsAWhole($item_id, true, true)
                ) {
                    $properties[$key] = $outer_item_type->setParentNodes($item_type->parent_nodes);
                }
            }

            if ($properties && $properties !== $atomic->properties) {
                $types[$type_key] = $atomic->setProperties($properties);
            }
        }

        return $types === $branch_type->getAtomicTypes() ? $branch_type : $branch_type->setTypes($types);
    }

    /**
     * The type of an item first read in the statement when its branches only checked part of its mixed type: the
     * atoms of the merged type the item already had before the statement, and those its narrowed mixed doesn't cover
     *
     * @param array<string, Union> $pre_statement_vars
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function typeOfCheckedMixedItem(
        string $var_id,
        Union $type,
        bool $assigned_as_a_whole,
        array $pre_statement_vars,
    ): ?Union {
        if (!str_contains($var_id, '[')
            || !$type->hasMixed()
            || $type->isMixed()
            || $assigned_as_a_whole
        ) {
            return null;
        }

        $type_before = Reconciler::getPathType($var_id, $pre_statement_vars) ?? Type::getMixed();

        if (!$type_before->hasMixed()) {
            return null;
        }

        $atomic_types = $type->getAtomicTypes();
        $atomic_types_before = $type_before->getAtomicTypes();
        $types = array_intersect_key($atomic_types, $atomic_types_before);

        if (!isset($types['mixed'], $atomic_types_before['mixed'])) {
            return null;
        }

        $mixed = $types['mixed'];

        // an empty or a non-empty mixed may not cover what the branches checked for, unless the item was only that
        if ($mixed::class !== $atomic_types_before['mixed']::class || count($atomic_types_before) > 1) {
            foreach (array_diff_key($atomic_types, $types) as $key => $atomic) {
                if ($mixed instanceof TEmptyMixed && !$atomic->isFalsy()) {
                    $types[$key] = $atomic;
                } elseif ($mixed instanceof TNonEmptyMixed && !$atomic->isTruthy()) {
                    $types['mixed'] = new TMixed();
                }
            }
        }

        return $type->setTypes($types);
    }

    /**
     * @param array<string, Union> $new_vars
     * @param callable[_](string): bool $assigned_as_a_whole
     * @param array<string, Union> $pre_statement_vars
     * @return array<string, Union>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function typesOfCheckedMixedItems(
        array $new_vars,
        callable $assigned_as_a_whole,
        array $pre_statement_vars,
    ): array {
        foreach ($new_vars as $var_id => $type) {
            $new_vars[$var_id] = self::typeOfCheckedMixedItem(
                $var_id,
                $type,
                $assigned_as_a_whole($var_id),
                $pre_statement_vars,
            ) ?? $type;
        }

        return $new_vars;
    }

    /**
     * Records whether the branch assigns a new array item, in its condition or its statements
     *
     * @param array<string, int> $assigned_in_conditional_var_ids
     */
    private static function recordNewVarAssignment(
        IfScope $if_scope,
        string $var_id,
        array $assigned_in_conditional_var_ids,
        BranchWrites $branch_writes,
    ): void {
        if (!str_contains($var_id, '[')) {
            return;
        }

        foreach ($assigned_in_conditional_var_ids as $assigned_var_id => $_) {
            if ($assigned_var_id === $var_id
                || BranchWrites::isItemOf($var_id, $assigned_var_id)
                || BranchWrites::isItemOf($assigned_var_id, $var_id)
            ) {
                $if_scope->new_vars_with_assignments[$var_id] = true;
                return;
            }
        }

        if ($branch_writes->mayAssignAsAWhole($var_id, true, true)) {
            $if_scope->new_vars_with_assignments[$var_id] = true;
        }
    }
}
