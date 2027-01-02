<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\ScopeAnalysisException;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfElse\ElseAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfElse\ElseIfAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfElse\IfAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\GuardedClasses;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\OrAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Scope\IfConditionalScope;
use Psalm\Internal\Scope\IfScope;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Issue\ConflictingReferenceConstraint;
use Psalm\IssueBuffer;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\ArrayKeyExists;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\IsIdentical;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\NestedAssertions;
use Psalm\Storage\Assertion\NotNestedAssertions;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_any;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function reset;
use function str_contains;
use function strpbrk;
use function strtolower;

/**
 * @internal
 */
final class IfElseAnalyzer
{
    /**
     * System of type substitution and deletion
     *
     * for example
     *
     * x: A|null
     *
     * if (x)
     *   (x: A)
     *   x = B  -- effects: remove A from the type of x, add B
     * else
     *   (x: null)
     *   x = C  -- effects: remove null from the type of x, add C
     *
     *
     * x: A|null
     *
     * if (!x)
     *   (x: null)
     *   throw new Exception -- effects: remove null from the type of x
     *
     * @return null|false
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\If_ $stmt,
        Context $context,
    ): ?bool {
        $codebase = $statements_analyzer->codebase;

        $if_scope = new IfScope();

        $pre_if_vars = $context->vars_in_scope;
        $pre_if_assigned_var_ids = $context->assigned_var_ids;

        // We need to clone the original context for later use if we're exiting in this if conditional
        if ($stmt->cond instanceof PhpParser\Node\Expr\BinaryOp
            || ($stmt->cond instanceof PhpParser\Node\Expr\BooleanNot
                && $stmt->cond->expr instanceof PhpParser\Node\Expr\BinaryOp)
        ) {
            $final_actions = ScopeAnalyzer::getControlActions(
                $stmt->stmts,
                null,
                [],
                is_analysed: false,
            );

            $has_leaving_statements = ScopeAnalyzer::leavesScope($final_actions);

            if ($has_leaving_statements) {
                $if_scope->post_leaving_if_context = clone $context;
            }
        }

        $pre_cond_reconciled_clauses = $context->reconciled_expression_clauses;
        $pre_cond_clauses = $context->clauses;
        $pre_cond_remove_vars = $context->parent_remove_vars;
        $pre_cond_vars = $context->vars_in_scope;
        $else_evaluates_operands = count(FormulaGenerator::getExprsEvaluatedWhere($stmt->cond, false)) > 1;

        // the else of an `||` is analysed again from where the condition started, not from where it ended
        $pre_condition_context = !$if_scope->post_leaving_if_context && $else_evaluates_operands
            ? clone $context
            : null;

        try {
            $branch_point = $context->branch_point ?: (int) $stmt->getAttribute('startFilePos');

            $if_conditional_scope = self::analyzeCondition(
                $statements_analyzer,
                $stmt,
                $context,
                $codebase,
                $if_scope,
                $branch_point,
            );

            // this is the context for stuff that happens within the `if` block
            $if_context = $if_conditional_scope->if_context;

            // this is the context for stuff that happens after the `if` block
            $post_if_context = $if_conditional_scope->post_if_context;
            $assigned_in_conditional_var_ids = $if_conditional_scope->assigned_in_conditional_var_ids;
        } catch (ScopeAnalysisException) {
            return false;
        }

        if ($else_evaluates_operands) {
            // each branch defines what the operands assign: the body as they left it, the else as derived below
            foreach (array_diff_key($assigned_in_conditional_var_ids, $pre_cond_vars) as $var_id => $_) {
                if (isset($if_context->vars_in_scope[$var_id])
                    && ($context->vars_in_scope[$var_id]->possibly_undefined ?? false)
                    && ExpressionIdentifier::isPlainVarId($var_id)
                ) {
                    unset($context->vars_in_scope[$var_id], $post_if_context->vars_in_scope[$var_id]);
                }
            }
        }

        $reassigned_var_ids = FormulaGenerator::getVarsAssignedByOredRightSides(
            $stmt->cond,
            $context->self,
            $statements_analyzer->node_data,
        );

        if ($if_scope->post_leaving_if_context) {
            self::applyCalleeEffectsOfCondition(
                $statements_analyzer,
                $if_scope->post_leaving_if_context,
                $post_if_context,
                $assigned_in_conditional_var_ids,
            );
        }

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

        // without an else, they don't hold after the if
        $if_scope->reasonable_clauses = $stmt->else || $stmt->elseifs ? $if_context->clauses : [];
        $if_negated_clauses = $if_scope->negated_clauses;

        $pre_assignment_else_redefined_vars = self::getVarsRedefinedByTheElse(
            $statements_analyzer,
            $stmt,
            $context,
            $post_if_context,
            $if_scope,
        );

        // check the if
        if (IfAnalyzer::analyze(
            $statements_analyzer,
            $stmt,
            $if_scope,
            $if_conditional_scope,
            $if_context,
            $context,
            $pre_assignment_else_redefined_vars,
        ) === false) {
            return false;
        }

        // this has to go on a separate line because the phar compactor messes with precedence
        $scope_to_clone = $if_scope->post_leaving_if_context ?? $post_if_context;
        $else_context = clone $scope_to_clone;
        $else_context->phantom_functions += GuardedClasses::functionsWhenResult(
            $statements_analyzer,
            $stmt->cond,
            false,
        );
        IfConditionalAnalyzer::narrowVarsWhereFalse($statements_analyzer, $if_conditional_scope, $else_context);

        // the else runs when every operand of an `||` was evaluated and falsy, so what they assigned is known there
        $else_rederived_var_ids = array_fill_keys(array_keys($reassigned_var_ids), 1);

        if ($stmt->else || $stmt->elseifs) {
            $else_rederived_var_ids += $assigned_in_conditional_var_ids;
        }

        if ($pre_condition_context !== null) {
            IfAnalyzer::addConditionallyAssignedVarsToContext(
                $statements_analyzer,
                $stmt->cond,
                $pre_condition_context,
                $else_context,
                $else_rederived_var_ids,
                !OrAnalyzer::isOr($stmt->cond),
            );
        }
        $else_context->clauses = $if_scope->withoutClausesStaledByTheCondition($else_context->clauses);
        $else_context->clauses = $if_scope->addNegatedClauses($else_context->clauses);

        // check the elseifs
        foreach ($stmt->elseifs as $i => $elseif) {
            if ($i > 0) {
                // the condition of the previous elseif is false here, like that of the if
                $else_context->clauses = $if_scope->addNegatedClauses($else_context->clauses);
                $if_scope->negated_types = Algebra::getTruthsFromFormula($else_context->clauses);
            }

            if (ElseIfAnalyzer::analyze(
                $statements_analyzer,
                $elseif,
                $if_scope,
                $else_context,
                $context,
                $codebase,
                $branch_point,
            ) === false) {
                return false;
            }
        }

        // whether the if and every elseif leave: what follows then only runs once every condition is false
        $conditional_blocks_leave = ScopeAnalyzer::leavesScope($if_scope->final_actions);

        if ($stmt->else && $codebase->alter_code && $else_context->branch_point === null) {
            $else_context->branch_point = (int) $stmt->getAttribute('startFilePos');
        }

        if (ElseAnalyzer::analyze(
            $statements_analyzer,
            $stmt->else,
            $if_scope,
            $else_context,
            $context,
            $stmt->cond,
        ) === false) {
            return false;
        }

        $statements_analyzer->node_data->setImplicitElseImpossible($stmt, $if_scope->implicit_else_is_impossible);

        if ($conditional_blocks_leave && !$stmt->elseifs) {
            $context->clauses = $else_context->clauses;
            $context->phantom_functions += $else_context->phantom_functions;
            foreach ($else_context->vars_in_scope as $var_id => $type) {
                $context->vars_in_scope[$var_id] = $type;
            }

            // the negated clauses leave out what a right side of an `||` reassigns: the else derived its type instead
            self::removeMixedAssignmentsOfNarrowedVars(
                $statements_analyzer,
                $if_conditional_scope,
                [
                    ...$pre_assignment_else_redefined_vars,
                    ...array_intersect_key($else_context->vars_in_scope, $reassigned_var_ids),
                ],
            );
        } elseif ($conditional_blocks_leave) {
            if (!$stmt->else) {
                $context->phantom_classes += $else_context->phantom_classes;

                self::removeMixedAssignmentsOfNarrowedVars(
                    $statements_analyzer,
                    $if_conditional_scope,
                    $else_context->getRedefinedVars($context->vars_in_scope, true),
                );
            }

            $context->phantom_files += $else_context->phantom_files;
            $context->negated_phantom_files += $else_context->negated_phantom_files;
            $context->phantom_functions += $else_context->phantom_functions;
            $context->addConstantsOf($else_context);
        } elseif ($stmt->else) {
            $context->phantom_functions += self::getFunctionsCheckedByRemainingBranches(
                $statements_analyzer,
                $stmt,
                $stmt->else,
            );
        }

        if ($context->loop_scope) {
            $context->loop_scope->final_actions = array_unique(
                array_merge(
                    $context->loop_scope->final_actions,
                    $if_scope->final_actions,
                ),
            );
        }

        $vars_possibly_in_scope_before_if = $context->vars_possibly_in_scope;

        $context->vars_possibly_in_scope = [
            ...$context->vars_possibly_in_scope,
            ...$if_scope->new_vars_possibly_in_scope,
        ];

        $context->possibly_assigned_var_ids = [
            ...$context->possibly_assigned_var_ids,
            ...$if_scope->possibly_assigned_var_ids,
        ];

        // every way to the end of the if goes through a branch, the implicit else included
        if ($if_scope->null_array_offsets_read !== null) {
            $context->null_array_offsets_read = $if_scope->null_array_offsets_read;
        }

        if ($if_scope->released_references !== null) {
            $context->keepReferencesReleasedOnEveryPath($if_scope->released_references);
        }

        // vars can only be defined/redefined if there was an else (defined in every block)
        $context->assigned_var_ids = array_merge(
            $context->assigned_var_ids,
            $if_scope->assigned_var_ids ?: [],
        );

        self::addNewVars(
            $statements_analyzer,
            $context,
            $if_scope,
            $pre_if_vars,
            $vars_possibly_in_scope_before_if,
            $assigned_in_conditional_var_ids,
        );

        $vars_before_redefinitions = $context->vars_in_scope;

        if ($if_scope->redefined_vars !== null && $if_scope->redefined_vars !== []) {
            foreach ($if_scope->redefined_vars as $var_id => $type) {
                $previous_type = $context->vars_in_scope[$var_id] ?? null;

                // a variable no branch assigns keeps its type as if it wasn't redefined, with the data flow of the
                // branches
                if ($previous_type
                    && isset($if_scope->data_flow_only_redefined_vars[$var_id])
                    && !isset($if_scope->possibly_assigned_var_ids[$var_id])
                    && !isset($if_scope->updated_vars[$var_id])
                ) {
                    $context->vars_in_scope[$var_id] = $previous_type->setParentNodes($type->parent_nodes);
                    continue;
                }

                // the type a branch left in an offset or a property it bound to something else (assigning the variable
                // detaches them) is not written through the old binding
                if ((str_contains($var_id, '[') || str_contains($var_id, '->'))
                    && self::isReboundInABranch($context, $if_scope->end_contexts, $var_id)
                ) {
                    $context->removePossibleReference($var_id);
                }

                $context->vars_in_scope[$var_id] = $type;
                $if_scope->updated_vars[$var_id] = true;

                if ($if_scope->reasonable_clauses) {
                    $if_scope->reasonable_clauses = Context::filterClauses(
                        $var_id,
                        $if_scope->reasonable_clauses,
                        $type,
                        $statements_analyzer,
                    );
                }
            }
        }

        if ($if_scope->reasonable_clauses
            && (count($if_scope->reasonable_clauses) > 1 || !$if_scope->reasonable_clauses[0]->wedge)
        ) {
            $context->clauses = Algebra::simplifyCNF(
                [...$if_scope->reasonable_clauses, ...$context->clauses],
            );
        }

        if ($if_scope->possibly_redefined_vars) {
            $stmt_writes = new BranchWrites([$stmt], $statements_analyzer);

            foreach ($if_scope->possibly_redefined_vars as $var_id => $type) {
                if (isset($context->vars_in_scope[$var_id])) {
                    if (!$type->failed_reconciliation
                        && !isset($if_scope->updated_vars[$var_id])
                    ) {
                        self::mergeTypeOfBranches($statements_analyzer, $context, $var_id, $type, $stmt_writes);
                    } else {
                        $updated_type = $context->vars_in_scope[$var_id]->addParentNodes($type->parent_nodes);

                        // what a later branch writes (`elseif`, `else`) is not in the type the first branch's
                        // update left, nor that a branch unset the variable
                        if (!$type->failed_reconciliation
                            && !$type->hasMixed()
                            && isset($if_scope->possibly_assigned_var_ids[$var_id])
                            && (($type->possibly_undefined && !$updated_type->possibly_undefined)
                                || !UnionTypeComparator::isContainedBy($codebase, $type, $updated_type))
                        ) {
                            $updated_type = Type::combineUnionTypes($updated_type, $type, $codebase);

                            if ($var_id !== '$this'
                                || !self::isOfTheSameClasses($context->vars_in_scope[$var_id], $updated_type)
                            ) {
                                $context->removeDescendents($var_id, $updated_type, $type, $statements_analyzer);
                            }
                        }

                        $context->vars_in_scope[$var_id] = $updated_type;
                    }
                }
            }
        }

        if ($statements_analyzer->taint_flow_graph) {
            self::keepTaintsNarrowedInTheBranches($context, $if_scope);
        }

        self::keepWhatTheBranchesLeave(
            $context,
            $vars_before_redefinitions,
            $if_scope,
            $if_context,
            $pre_cond_remove_vars,
            $codebase,
        );

        self::addBranchAssignmentOffsets($context, $if_scope);

        self::addClausesOfEveryBranch(
            $context,
            $if_scope->end_contexts,
            $pre_cond_clauses,
            $statements_analyzer,
            $pre_if_assigned_var_ids,
        );

        if (in_array($if_context, $if_scope->end_contexts, true)) {
            self::addConditionallyDefinedVarClauses(
                $context,
                $if_context,
                $stmt->else || $stmt->elseifs
                    ? self::withoutClausesChangedInOtherBranches(
                        $if_negated_clauses,
                        $if_context,
                        $post_if_context,
                        $if_scope->end_contexts,
                    )
                    : $if_negated_clauses,
                $pre_if_vars,
            );
        }

        if (!$stmt->elseifs) {
            self::addClausesOfValuesTheBranchesAssign(
                $context,
                $if_scope,
                $if_context,
                $else_context,
                $post_if_context,
                $if_negated_clauses,
            );
        }

        if (!$stmt->else && !$stmt->elseifs) {
            self::removeMixedAssignmentsOfNarrowedVars(
                $statements_analyzer,
                $if_conditional_scope,
                self::getVarsTypedByTheIf($if_scope, $if_context, $else_context, $context, $post_if_context),
            );
        }

        if (!in_array(ScopeAnalyzer::ACTION_NONE, $if_scope->final_actions, true)) {
            $context->has_returned = true;
        }

        return null;
    }

    /**
     * The variables the negated condition narrows where there is an else, real or implicit: those are the variables of
     * the if we can safely change
     *
     * @return array<string, Union>
     */
    private static function getVarsRedefinedByTheElse(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\If_ $stmt,
        Context $context,
        Context $post_if_context,
        IfScope $if_scope,
    ): array {
        if (!$if_scope->negated_types) {
            return [];
        }

        $else_context = clone $post_if_context;
        $changed_var_ids = [];

        [$else_context->vars_in_scope, $else_context->references_in_scope] = Reconciler::reconcileKeyedTypes(
            $if_scope->negated_types,
            [],
            $else_context->vars_in_scope,
            $else_context->references_in_scope,
            $changed_var_ids,
            [],
            $statements_analyzer,
            $statements_analyzer->getTemplateTypeMap() ?: [],
            $context->inside_loop,
            $context->check_variables
                ? new CodeLocation(
                    $statements_analyzer,
                    $stmt->cond instanceof PhpParser\Node\Expr\BooleanNot
                        ? $stmt->cond->expr
                        : $stmt->cond,
                    $context->include_location,
                ) : null,
        );

        // the implicit else reconciles the same types at the same location: a variable it would add takes the
        // data flow the if body gave it, so it is reconciled again
        if (!$stmt->else && !array_diff_key($else_context->vars_in_scope, $post_if_context->vars_in_scope)) {
            $if_scope->negated_types_reconciliation = [
                $if_scope->negated_types,
                $post_if_context->vars_in_scope,
                $post_if_context->references_in_scope,
                $context->inside_loop,
                $context->check_variables,
                $else_context->vars_in_scope,
                $else_context->references_in_scope,
                $changed_var_ids,
            ];
        }

        $else_context->vars_in_scope = array_intersect_key($else_context->vars_in_scope, $changed_var_ids);

        return $else_context->getRedefinedVars($context->vars_in_scope, true);
    }

    /**
     * Gives the context the variables that the branches reaching the end of the if type
     *
     * @param array<string, Union> $pre_if_vars
     * @param array<string, bool> $vars_possibly_in_scope_before_if
     * @param array<string, int> $assigned_in_conditional_var_ids
     */
    public static function addNewVars(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        IfScope $if_scope,
        array $pre_if_vars,
        array $vars_possibly_in_scope_before_if,
        array $assigned_in_conditional_var_ids,
    ): void {
        foreach ($if_scope->unknown_offsets as $var_id => $_) {
            unset($context->vars_in_scope[$var_id], $context->vars_possibly_in_scope[$var_id]);
        }

        if ($if_scope->new_vars !== null && $if_scope->new_vars !== []) {
            $new_vars = IfAnalyzer::typesOfCheckedMixedItems(
                $if_scope->new_vars,
                static fn(string $var_id): bool => isset($if_scope->new_vars_with_assignments[$var_id])
                    || isset($assigned_in_conditional_var_ids[$var_id])
                    || BranchWrites::isItemOfAny($var_id, $assigned_in_conditional_var_ids),
                $pre_if_vars,
            );

            foreach ($new_vars as $var_id => $type) {
                // a variable every branch assigns no longer holds what it held before: only the use of variables
                // is tracked through the assignments made before then (a branch defining it by narrowing, like
                // the implicit else of `if (empty($a)) { $a = 1; }`, keeps it, and its taints). What a branch
                // assigns flows through the type it gives the variable
                if (isset($vars_possibly_in_scope_before_if[$var_id])
                    && $statements_analyzer->data_flow_graph
                    && ($statements_analyzer->data_flow_graph instanceof VariableUseGraph
                        || !isset($if_scope->assigned_var_ids[$var_id]))
                ) {
                    $type = $type->addParentNodes(
                        $statements_analyzer->getParentNodesForPossiblyUndefinedVariable($var_id),
                    );
                }

                $context->vars_in_scope[$var_id] = $type;
            }
        }

        foreach ($if_scope->partial_new_vars as $var_id => $type) {
            if (isset($context->vars_in_scope[$var_id])) {
                continue;
            }

            if (isset($if_scope->untyped_new_vars[$var_id])) {
                // what the branches that don't type it assigned flows to the uses too
                $type = Type::getMixed()->setParentNodes([
                    ...$type->parent_nodes,
                    ...$if_scope->untyped_new_vars[$var_id],
                ]);
            }

            $context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true);
        }
    }

    /**
     * Whether the variable, bound by reference in the context, is bound differently at the end of a branch
     *
     * @param list<Context> $end_contexts
     * @psalm-mutation-free
     */
    private static function isReboundInABranch(Context $context, array $end_contexts, string $var_id): bool
    {
        $referenced_id = $context->references_in_scope[$var_id] ?? null;

        if ($referenced_id === null && !($context->referenced_counts[$var_id] ?? 0)) {
            return false;
        }

        foreach ($end_contexts as $end_context) {
            if (($end_context->references_in_scope[$var_id] ?? null) !== $referenced_id) {
                return true;
            }

            foreach ($context->references_in_scope as $reference_id => $id) {
                if ($id === $var_id && ($end_context->references_in_scope[$reference_id] ?? null) !== $var_id) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Merges the type that the branches may leave a variable with into the type it had before the `if`
     */
    private static function mergeTypeOfBranches(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_id,
        Union $branch_type,
        BranchWrites $stmt_writes,
    ): void {
        $type_before = $context->vars_in_scope[$var_id];
        $branch_type = IfAnalyzer::widenCheckedMixedItems(
            $statements_analyzer,
            $context,
            $branch_type,
            $type_before,
            $var_id,
            $stmt_writes,
        );
        $combined_type = Type::combineUnionTypes($type_before, $branch_type, $statements_analyzer->codebase);

        if (!$combined_type->equals($type_before, true, false)
            && !self::isOfTheSameClasses($type_before, $combined_type)
        ) {
            $context->removeDescendents($var_id, $combined_type, $branch_type, $statements_analyzer);
        }

        $context->vars_in_scope[$var_id] = $combined_type;
    }

    /**
     * After `if (!preg_match('/^[a-z]+$/D', $x)) { $x = ''; }`, no branch leaves in `$x` what it held before the if
     * with all its taints. As the check doesn't change the type, only the data flow of the branches tells it.
     */
    private static function keepTaintsNarrowedInTheBranches(Context $context, IfScope $if_scope): void
    {
        // those a branch changed, and those the condition tests: only narrowed, they are not redefined
        $var_ids = $if_scope->possibly_redefined_vars + $if_scope->negated_types;

        foreach ($var_ids as $var_id => $_) {
            if (!isset($context->vars_in_scope[$var_id])) {
                continue;
            }

            $parent_nodes = [];

            foreach ($if_scope->end_contexts as $end_context) {
                if (!isset($end_context->vars_in_scope[$var_id])) {
                    continue 2;
                }

                $parent_nodes = DataFlowNode::combineParentNodes(
                    $parent_nodes,
                    $end_context->vars_in_scope[$var_id]->parent_nodes,
                );
            }

            foreach ($parent_nodes as $parent_node) {
                $narrowed_node_id = $parent_node->getNarrowedNodeId();

                // every branch narrowed the value from before the if or replaced it
                if ($narrowed_node_id !== null
                    && !isset($parent_nodes[$narrowed_node_id])
                    && isset($context->vars_in_scope[$var_id]->parent_nodes[$narrowed_node_id])
                ) {
                    $context->vars_in_scope[$var_id] = $context->vars_in_scope[$var_id]
                        ->setParentNodes($parent_nodes);
                    break;
                }
            }
        }
    }

    /**
     * An offset, a property or a remembered call is known after the if as the branches reaching its end leave it: not
     * at all once one of them forgot it or the type Context::update() left, and as they all leave it when the
     * redefinition of a variable a branch wrote to dropped it (a variable only narrowed is narrowed again, which
     * forgets it)
     *
     * @param array<string, Union> $vars_before_redefinitions
     * @param array<string, int> $parent_remove_vars_before_if
     */
    private static function keepWhatTheBranchesLeave(
        Context $context,
        array $vars_before_redefinitions,
        IfScope $if_scope,
        Context $if_context,
        array $parent_remove_vars_before_if,
        Codebase $codebase,
    ): void {
        // the variables the context and every branch have stay as they are
        $settled_vars = $context->vars_in_scope;

        foreach ($if_scope->end_contexts as $end_context) {
            $settled_vars = array_intersect_key($settled_vars, $end_context->vars_in_scope);
        }

        $unsettled_vars = array_diff_key($vars_before_redefinitions + $context->vars_in_scope, $settled_vars);

        foreach ($unsettled_vars as $var_id => $_) {
            if (!str_contains($var_id, '[')
                && !str_contains($var_id, '->')
                && !ExpressionIdentifier::isFunctionCallId($var_id)
            ) {
                continue;
            }

            $end_types = [];

            foreach ($if_scope->end_contexts as $end_context) {
                if (!isset($end_context->vars_in_scope[$var_id])) {
                    // a call made in the condition is missing from a branch that started before it: only a change of
                    // one of its arguments forgets it
                    if (self::isForgottenIn($end_context, $var_id, $parent_remove_vars_before_if)
                        || (isset($if_scope->updated_vars[$var_id])
                            && isset($if_context->vars_in_scope[$var_id])
                            && !ExpressionIdentifier::isFunctionCallId($var_id))
                    ) {
                        // what was bound to it by reference stays bound together
                        $context->removePossibleReference($var_id);
                    }

                    continue 2;
                }

                $end_types[] = $end_context->vars_in_scope[$var_id];
            }

            if ($end_types
                && !isset($context->vars_in_scope[$var_id])
                && BranchWrites::isItemOfAny($var_id, $if_scope->possibly_assigned_var_ids)
            ) {
                $context->vars_in_scope[$var_id] = Type::combineUnionTypeArray($end_types, $codebase);
            }
        }

        self::mergeArraysBeforeItemWrites(
            $context,
            $if_scope->end_contexts,
            $vars_before_redefinitions,
            $codebase,
        );
    }

    /**
     * After `if (!isset($a[$k])) { $a[$k] = []; }`, the items of the array but `$a[$k]` are those it had before the
     * write in the branches that write to the item, and those it has in the other branches. An item known before that a
     * branch forgot is not known after the `if` either. The same holds where a try and its catches meet.
     *
     * @param list<Context> $end_contexts
     * @param array<string, Union> $vars_before
     */
    public static function mergeArraysBeforeItemWrites(
        Context $context,
        array $end_contexts,
        array $vars_before,
        Codebase $codebase,
    ): void {
        $array_var_ids = [];
        $arrays_before = [];
        $keys_added = [];

        foreach ($end_contexts as $i => $end_context) {
            $arrays_before[$i] = [];

            foreach ($end_context->arrays_before_item_writes as $item_var_id => $item_write) {
                [$array_before, $array_type_id, $array_var_id, , $key_added] = $item_write;

                if (isset($end_context->vars_in_scope[$array_var_id])
                    && $end_context->vars_in_scope[$array_var_id]->getId() === $array_type_id
                    && $end_context->isItemOfItsLastWrite($item_var_id)
                ) {
                    $array_var_ids[$item_var_id] = $array_var_id;
                    $arrays_before[$i][$item_var_id] = $array_before;
                    $keys_added[$item_var_id] = $key_added || ($keys_added[$item_var_id] ?? false);
                }
            }
        }

        $context->arrays_before_item_writes = [];

        foreach ($array_var_ids as $item_var_id => $array_var_id) {
            $merged_array_before = null;

            foreach ($end_contexts as $i => $end_context) {
                $array_before = $arrays_before[$i][$item_var_id]
                    ?? self::getArrayHeldAsItem($end_context->vars_in_scope, $array_var_id, $array_var_ids, $codebase);

                if ($array_before === null
                    || (isset($vars_before[$item_var_id]) && !isset($end_context->vars_in_scope[$item_var_id]))
                ) {
                    continue 2;
                }

                $merged_array_before = Type::combineUnionTypes($merged_array_before, $array_before, $codebase);
            }

            $array_type = self::getArrayHeldAsItem($context->vars_in_scope, $array_var_id, $array_var_ids, $codebase);

            if ($merged_array_before !== null && $array_type !== null) {
                $context->arrays_before_item_writes[$item_var_id] = [
                    $merged_array_before,
                    $array_type->getId(),
                    $array_var_id,
                    $context->parent_remove_vars,
                    $keys_added[$item_var_id] ?? false,
                ];
            }
        }
    }

    /**
     * An array the scope doesn't hold on its own but as an item of another one is any item of that one
     *
     * @param array<string, Union> $vars_in_scope
     * @param array<string, string> $holding_array_var_ids
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getArrayHeldAsItem(
        array $vars_in_scope,
        string $array_var_id,
        array $holding_array_var_ids,
        Codebase $codebase,
    ): ?Union {
        if (isset($vars_in_scope[$array_var_id])) {
            return $vars_in_scope[$array_var_id];
        }

        $holding_array = isset($holding_array_var_ids[$array_var_id])
            ? self::getArrayHeldAsItem(
                $vars_in_scope,
                $holding_array_var_ids[$array_var_id],
                $holding_array_var_ids,
                $codebase,
            )
            : null;

        if ($holding_array === null) {
            return null;
        }

        $items = [];

        foreach ($holding_array->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                $items[] = $atomic->getGenericValueType();
            } elseif ($atomic instanceof TArray) {
                $items[] = $atomic->type_params[1];
            } else {
                return null;
            }
        }

        return Type::combineUnionTypeArray($items, $codebase);
    }

    /**
     * Whether a branch that no longer has the variable forgot it since the stamps $parent_remove_vars were taken: it
     * changed something the variable depends on (its variable, a key), or forgot it after a call. A variable it unset
     * is not forgotten, nor one it only narrowed the variable of
     *
     * @param array<string, int> $parent_remove_vars
     * @psalm-mutation-free
     */
    private static function isForgottenIn(Context $branch_context, string $var_id, array $parent_remove_vars): bool
    {
        return self::isForgottenSince(
            $branch_context->parent_remove_vars,
            $parent_remove_vars,
            $var_id,
            isset($branch_context->vars_possibly_in_scope[$var_id]),
        );
    }

    /**
     * The rule of isForgottenIn() for the stamps $stamps of a way out of a branch
     *
     * @param array<string, int> $stamps
     * @param array<string, int> $parent_remove_vars the stamps before the branch
     * @psalm-pure
     */
    public static function isForgottenSince(
        array $stamps,
        array $parent_remove_vars,
        string $var_id,
        bool $is_possibly_in_scope,
    ): bool {
        return array_any(
            $stamps,
            static fn(int $stamp, string $changed_var_id): bool
                => $stamp !== ($parent_remove_vars[$changed_var_id] ?? null)
                && ($changed_var_id === $var_id
                    ? $is_possibly_in_scope
                    : ExpressionIdentifier::dependsOnVar($var_id, $changed_var_id)),
        );
    }

    /**
     * What the branches reaching the end of the if all learnt is known after it. A clause from before the if that the
     * context no longer has was about a value the condition or a branch changed. A branch without a clause learnt by
     * another still has it when the type of one of its variables there makes it true, e.g. a branch that assigns an
     * object to a variable the others know is not null.
     *
     * @param list<Context> $end_contexts
     * @param list<Clause> $pre_cond_clauses
     * @param array<string, int> $pre_if_assigned_var_ids
     */
    public static function addClausesOfEveryBranch(
        Context $context,
        array $end_contexts,
        array $pre_cond_clauses,
        ?StatementsAnalyzer $statements_analyzer = null,
        array $pre_if_assigned_var_ids = [],
    ): void {
        if ($end_contexts === []) {
            return;
        }

        $candidate_clauses = [];
        foreach ($end_contexts as $end_context) {
            foreach ($end_context->clauses as $clause) {
                if (!$clause->wedge) {
                    $candidate_clauses[$clause->hash] = $clause;
                }
            }
        }

        foreach ([...$context->clauses, ...$pre_cond_clauses] as $clause) {
            unset($candidate_clauses[$clause->hash]);
        }

        $common_clauses = [];
        foreach ($candidate_clauses as $hash => $clause) {
            foreach ($end_contexts as $end_context) {
                if (!self::branchHasClause($end_context, $clause)
                    && ($statements_analyzer === null
                        || !self::branchTypesSatisfyClause(
                            $statements_analyzer,
                            $end_context,
                            $clause,
                            $pre_if_assigned_var_ids,
                        ))
                ) {
                    continue 2;
                }
            }

            $common_clauses[$hash] = $clause;
        }

        if ($common_clauses !== []) {
            $context->clauses = Algebra::simplifyCNF([...$context->clauses, ...array_values($common_clauses)]);
        }
    }

    /**
     * @psalm-mutation-free
     */
    private static function branchHasClause(Context $end_context, Clause $clause): bool
    {
        foreach ($end_context->clauses as $branch_clause) {
            if ($branch_clause->hash === $clause->hash) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the type the branch assigned to a variable of the clause makes one of its assertions always true
     *
     * @param array<string, int> $pre_if_assigned_var_ids
     */
    private static function branchTypesSatisfyClause(
        StatementsAnalyzer $statements_analyzer,
        Context $end_context,
        Clause $clause,
        array $pre_if_assigned_var_ids,
    ): bool {
        if (!$clause->reconcilable) {
            return false;
        }

        foreach ($clause->possibilities as $var_id => $assertions) {
            // only what the if assigned: the type of anything else may have been widened back to what its
            // declaration says, which doesn't say e.g. that a property is not set yet
            $var_type = isset($end_context->assigned_var_ids[$var_id])
                && $end_context->assigned_var_ids[$var_id] !== ($pre_if_assigned_var_ids[$var_id] ?? null)
                    ? $end_context->vars_in_scope[$var_id] ?? null
                    : null;

            if ($var_type === null || $var_type->possibly_undefined || $var_type->hasMixed()) {
                continue;
            }

            foreach ($assertions as $assertion) {
                // about the types of other variables
                if ($assertion instanceof NestedAssertions || $assertion instanceof NotNestedAssertions) {
                    continue;
                }

                $failed_reconciliation = Reconciler::RECONCILIATION_OK;

                $negated_type = AssertionReconciler::reconcile(
                    $assertion->getNegation(),
                    $var_type,
                    $var_id,
                    $statements_analyzer,
                    false,
                    [],
                    null,
                    [],
                    $failed_reconciliation,
                );

                if ($negated_type->isNever()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The clauses of the negated condition that still hold at the end of the branches run when it is false
     *
     * @param list<Clause> $negated_clauses
     * @param list<Context> $end_contexts
     * @return list<Clause>
     */
    public static function withoutClausesChangedInOtherBranches(
        array $negated_clauses,
        Context $if_context,
        Context $post_if_context,
        array $end_contexts,
    ): array {
        foreach ($end_contexts as $end_context) {
            if ($end_context === $if_context) {
                continue;
            }

            foreach ($end_context->parent_remove_vars as $var_id => $stamp) {
                if ($stamp !== ($post_if_context->parent_remove_vars[$var_id] ?? null)) {
                    $negated_clauses = Context::filterClauses($var_id, $negated_clauses);
                }
            }
        }

        return $negated_clauses;
    }

    /**
     * A variable only the if assigns is defined whenever its condition held: `!cond || defined($x)`, added as one
     * clause per clause of the negated condition, so that the same condition checked again defines it.
     *
     * @param list<Clause> $negated_clauses
     * @param array<string, Union> $pre_if_vars
     */
    public static function addConditionallyDefinedVarClauses(
        Context $context,
        Context $if_context,
        array $negated_clauses,
        array $pre_if_vars,
    ): void {
        $defined = new ArrayKeyExists();
        $assertions = [];

        foreach (array_diff_key($context->vars_in_scope, $pre_if_vars) as $var_id => $type) {
            if ($type->possibly_undefined
                && !$type->possibly_undefined_from_try
                && isset($if_context->vars_in_scope[$var_id])
                && !$if_context->vars_in_scope[$var_id]->possibly_undefined
                && strpbrk($var_id, '[-:') === false
            ) {
                $assertions[$var_id] = $defined;
            }
        }

        $new_clauses = self::getGuardedClauses($negated_clauses, $assertions);

        if ($new_clauses !== []) {
            $context->clauses = Algebra::simplifyCNF([...$context->clauses, ...$new_clauses]);
        }
    }

    /**
     * `guard || assertion` for each variable's assertion, one clause per clause of the guard: none if one of these is
     * a wedge or can't be reconciled, and none for a variable the guard names
     *
     * @param list<Clause> $guard_clauses
     * @param array<string, Assertion> $assertions
     * @return list<Clause>
     * @psalm-pure
     */
    private static function getGuardedClauses(array $guard_clauses, array $assertions): array
    {
        foreach ($guard_clauses as $guard_clause) {
            if ($guard_clause->wedge || !$guard_clause->reconcilable) {
                return [];
            }
        }

        $new_clauses = [];

        foreach ($assertions as $var_id => $assertion) {
            foreach ($guard_clauses as $guard_clause) {
                if (isset($guard_clause->possibilities[$var_id])) {
                    continue 2;
                }
            }

            foreach ($guard_clauses as $guard_clause) {
                $possibilities = $guard_clause->possibilities;
                $possibilities[$var_id] = [(string) $assertion => $assertion];

                $new_clauses[] = new Clause(
                    $possibilities,
                    $guard_clause->creating_conditional_id,
                    $guard_clause->creating_object_id,
                );
            }
        }

        return $new_clauses;
    }

    /**
     * A variable each branch leaves with one value has that value whenever the branch's condition held:
     * `!cond || $x === value` for the if and `cond || $x === value` for the else, so that a flag checked later tells
     * which branch ran (and what it defined)
     *
     * @param list<Clause> $if_negated_clauses
     */
    private static function addClausesOfValuesTheBranchesAssign(
        Context $context,
        IfScope $if_scope,
        Context $if_context,
        Context $else_context,
        Context $post_if_context,
        array $if_negated_clauses,
    ): void {
        $branches = [];

        if (in_array($if_context, $if_scope->end_contexts, true)) {
            $branches[] = [
                $if_context,
                self::withoutClausesChangedInOtherBranches(
                    $if_negated_clauses,
                    $if_context,
                    $post_if_context,
                    $if_scope->end_contexts,
                ),
            ];
        }

        if (in_array($else_context, $if_scope->end_contexts, true)) {
            $branches[] = [
                $else_context,
                self::withoutClausesChangedInOtherBranches(
                    $if_scope->cond_clauses,
                    $else_context,
                    $post_if_context,
                    $if_scope->end_contexts,
                ),
            ];
        }

        $new_clauses = [];

        foreach ($branches as [$branch_context, $guard_clauses]) {
            $assertions = [];

            foreach ($context->vars_in_scope as $var_id => $type) {
                if (isset($branch_context->vars_in_scope[$var_id])
                    && strpbrk($var_id, '[-:') === false
                    && ($assertion = self::getAssertionOfTheValue(
                        $branch_context->vars_in_scope[$var_id],
                        $type,
                    )) !== null
                ) {
                    $assertions[$var_id] = $assertion;
                }
            }

            $new_clauses = [...$new_clauses, ...self::getGuardedClauses($guard_clauses, $assertions)];
        }


        if ($new_clauses !== []) {
            $context->clauses = Algebra::simplifyCNF([...$context->clauses, ...$new_clauses]);
        }
    }

    /**
     * The assertion a condition checking the value a way into the code after a branching leaves a variable with
     * makes, if it is one literal and the variable may have another after the branching. A value only a docblock gives
     * makes none: a check contradicting it would be reported as a TypeDoesNotContainType, not as a
     * DocblockTypeContradiction.
     *
     * @psalm-pure
     */
    public static function getAssertionOfTheValue(Union $branch_type, Union $type): ?Assertion
    {
        $atomics = $branch_type->getAtomicTypes();

        if ($branch_type->possibly_undefined
            || $branch_type->from_docblock
            || count($atomics) !== 1
            || $branch_type->getId() === $type->getId()
        ) {
            return null;
        }

        $atomic = reset($atomics);

        if ($atomic->from_docblock) {
            return null;
        }

        if ($atomic instanceof TTrue || $atomic instanceof TFalse) {
            if ($type->isBool()) {
                return $atomic instanceof TTrue ? new Truthy() : new Falsy();
            }

            return new IsType($atomic);
        }

        if ($atomic instanceof TNull) {
            return new IsType($atomic);
        }

        if ($atomic instanceof TLiteralInt || $atomic instanceof TLiteralString) {
            return new IsIdentical($atomic);
        }

        return null;
    }

    /**
     * The context the code after a leaving if starts from is taken before its condition, so it misses what the calls of
     * the condition did: the properties and memoized calls an impure call forgets, the properties a callee sets
     * (recorded as assigned at offset 0), and the calls the condition memoizes. The variables the condition assigns
     * itself are derived again from it (IfAnalyzer::addConditionallyAssignedVarsToContext()).
     *
     * @param array<string, int> $assigned_in_conditional_var_ids
     */
    private static function applyCalleeEffectsOfCondition(
        StatementsAnalyzer $statements_analyzer,
        Context $post_leaving_if_context,
        Context $post_if_context,
        array $assigned_in_conditional_var_ids,
    ): void {
        foreach ($post_leaving_if_context->vars_in_scope as $var_id => $_) {
            $post_cond_type = $post_if_context->vars_in_scope[$var_id] ?? null;

            if ($post_cond_type === null) {
                $post_leaving_if_context->remove($var_id, false);
                $post_leaving_if_context->vars_possibly_in_scope[$var_id] = true;
            } elseif (($assigned_in_conditional_var_ids[$var_id] ?? null) === 0
                && (str_contains($var_id, '->') || str_contains($var_id, '::'))
            ) {
                $post_leaving_if_context->vars_in_scope[$var_id] = $post_cond_type;
            } else {
                continue;
            }

            $post_leaving_if_context->clauses = Context::filterClauses(
                $var_id,
                $post_leaving_if_context->clauses,
                $post_cond_type,
                $statements_analyzer,
            );
        }

        foreach ($post_if_context->vars_in_scope as $var_id => $post_cond_type) {
            if (!isset($post_leaving_if_context->vars_in_scope[$var_id])
                && ExpressionIdentifier::isFunctionCallId($var_id)
            ) {
                $post_leaving_if_context->vars_in_scope[$var_id] = $post_cond_type;
            }
        }
    }

    /**
     * Each branch reaching the end of the if may leave a mixed variable with the value of another assignment
     */
    private static function addBranchAssignmentOffsets(Context $context, IfScope $if_scope): void
    {
        foreach ($if_scope->possibly_assigned_var_ids as $var_id => $_) {
            unset($context->branch_assigned_var_offsets[$var_id]);

            if (!isset($context->vars_in_scope[$var_id])
                || !$context->vars_in_scope[$var_id]->hasMixed()
            ) {
                continue;
            }

            $offsets = [];

            foreach ($if_scope->end_contexts as $end_context) {
                if (!isset($end_context->vars_in_scope[$var_id])) {
                    continue 2;
                }

                if ($end_context->vars_in_scope[$var_id]->hasMixed()) {
                    $offsets = [...$offsets, ...StatementsAnalyzer::getAssignmentOffsets($end_context, $var_id)];
                }
            }

            if ($offsets && isset($context->assigned_var_ids[$var_id])) {
                $context->branch_assigned_var_offsets[$var_id] = [
                    $context->assigned_var_ids[$var_id],
                    array_values(array_unique($offsets)),
                ];
            }
        }
    }

    /**
     * `if (!is_string($a)) { $a = ""; }`: the condition types the mixed variable where it is false, and the if
     * assigns it again where it is true, so what it held before is typed whatever the if assigns
     *
     * @return array<string, Union>
     * @psalm-capabilities read-props
     */
    private static function getVarsTypedByTheIf(
        IfScope $if_scope,
        Context $if_context,
        Context $else_context,
        Context $context,
        Context $post_if_context,
    ): array {
        $typed_vars = [];

        foreach ($if_context->assigned_var_ids as $var_id => $assignment_position) {
            // assigned in the if, not only before it
            if ($assignment_position !== ($post_if_context->assigned_var_ids[$var_id] ?? null)
                && isset($context->vars_in_scope[$var_id], $else_context->vars_in_scope[$var_id])
                && !$else_context->vars_in_scope[$var_id]->hasMixed()
                && !self::leavesAMixedAssignment($if_scope, $if_context, $post_if_context, $var_id)
            ) {
                $typed_vars[$var_id] = $else_context->vars_in_scope[$var_id];
            }
        }

        return $typed_vars;
    }

    /**
     * Whether the if reaches its end with the variable still mixed from an assignment made before it. An offset of 0
     * marks a variable a call narrowed in a condition: which assignment it holds is not known.
     *
     * @psalm-capabilities read-props
     */
    private static function leavesAMixedAssignment(
        IfScope $if_scope,
        Context $if_context,
        Context $post_if_context,
        string $var_id,
    ): bool {
        return in_array($if_context, $if_scope->end_contexts, true)
            && isset($if_context->vars_in_scope[$var_id])
            && $if_context->vars_in_scope[$var_id]->hasMixed()
            && array_intersect(
                [0, ...StatementsAnalyzer::getAssignmentOffsets($post_if_context, $var_id)],
                StatementsAnalyzer::getAssignmentOffsets($if_context, $var_id),
            );
    }

    /**
     * Whether the conditions call a method that writes a property, which counts as assigned without a position: the
     * loops around the if don't agree on what that call assigned
     *
     * @psalm-pure
     */
    private static function callsAMethodWritingAProperty(IfConditionalScope $if_conditional_scope): bool
    {
        foreach ($if_conditional_scope->assigned_in_conditional_var_ids as $var_id => $assignment_position) {
            if ($assignment_position === 0 && str_contains($var_id, '->')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A mixed variable that is narrowed by the conditions it is checked against is not reported where it is
     * assigned: the first use of the variable is the check.
     *
     * @param array<string, Union> $narrowed_vars
     */
    private static function removeMixedAssignmentsOfNarrowedVars(
        StatementsAnalyzer $statements_analyzer,
        IfConditionalScope $if_conditional_scope,
        array $narrowed_vars,
    ): void {
        $post_if_context = $if_conditional_scope->post_if_context;
        $enclosing_loops = !self::callsAMethodWritingAProperty($if_conditional_scope);

        foreach ($narrowed_vars as $var_id => $reconciled_type) {
            if (isset($post_if_context->vars_in_scope[$var_id])
                && $post_if_context->vars_in_scope[$var_id]->hasMixed()
                && !$reconciled_type->hasMixed()
            ) {
                $statements_analyzer->removeMixedAssignments($post_if_context, $var_id, $enclosing_loops);
            }
        }
    }

    /**
     * A class that doesn't exist is only known to be there in the block run when `class_exists()` (or the like)
     * is true, and in the elseifs, the else and after the if where the condition is false
     *
     * @throws ScopeAnalysisException
     */
    private static function analyzeCondition(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\If_ $stmt,
        Context $context,
        Codebase $codebase,
        IfScope $if_scope,
        int $branch_point,
    ): IfConditionalScope {
        $phantom_classes_before_cond = $context->phantom_classes;

        $edits_before = $stmt->getAttribute('rechecksSwitchCaseCondition')
            ? IssueBuffer::startDiscardedRecording(is_trial: true)
            : null;
        $used_suppressions = $edits_before === null ? [] : IssueBuffer::getUsedSuppressions();

        try {
            $if_conditional_scope = IfConditionalAnalyzer::analyze(
                $statements_analyzer,
                $stmt->cond,
                $context,
                $codebase,
                $if_scope,
                $branch_point,
                true,
            );
        } finally {
            if ($edits_before !== null) {
                IssueBuffer::stopDiscardedRecording($edits_before);
                IssueBuffer::restoreUsedSuppressions($used_suppressions);
            }
        }

        $context->phantom_classes = [
            ...$phantom_classes_before_cond,
            ...GuardedClasses::unknownWhenResult($statements_analyzer, $stmt->cond, false),
        ];

        // the elseifs and the else run where the condition is false too
        $if_conditional_scope->post_if_context->phantom_classes = $context->phantom_classes;

        return $if_conditional_scope;
    }

    /**
     * Whether a branch only intersected the objects of a variable with interfaces or `callable-object`, which doesn't
     * change the type of their properties, or only changed what an object shape records of them (e.g. that a property
     * is unset): the variable is of the same classes before and after
     *
     * @psalm-pure
     */
    private static function isOfTheSameClasses(Union $before, Union $after): bool
    {
        $classes = [];

        foreach ($before->getAtomicTypes() as $atomic_type) {
            $class = self::getObjectClass($atomic_type);

            if ($class === null) {
                return false;
            }

            $classes[$class] = true;
        }

        foreach ($after->getAtomicTypes() as $atomic_type) {
            $class = self::getObjectClass($atomic_type);

            if ($class === null || !isset($classes[$class])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Applies to what follows the if the constraints one of its blocks leaves on the variables it passes by reference.
     *
     * Of two constraints one of which contains the other, the narrowest is kept. A type wider than the one declared for
     * what the variable is a reference to still conflicts with it: the call may leave in it a value it can't hold.
     *
     * Nothing runs after a block that leaves the function: its body only conflicts with the constraints from before it.
     *
     * @param Context $old_block_context the block after its condition, before its body
     */
    public static function mergeByRefConstraints(
        StatementsAnalyzer $statements_analyzer,
        Context $outer_context,
        Context $old_block_context,
        Context $block_context,
        IfScope $if_scope,
        PhpParser\Node\Stmt\If_|PhpParser\Node\Stmt\ElseIf_|PhpParser\Node\Stmt\Else_ $block,
        bool $has_ending_statements,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $block_stmts = $block->stmts;

        if (IfAnalyzer::leavesForGood($outer_context, $has_ending_statements)) {
            if ($block_context->byref_constraints !== $old_block_context->byref_constraints) {
                self::mergeByRefConstraints(
                    $statements_analyzer,
                    clone $old_block_context,
                    $old_block_context,
                    $block_context,
                    new IfScope(),
                    $block,
                    false,
                );
            }

            $block_context = $old_block_context;
            $block_stmts = [];
        }

        $if_scope->references_rebound_in_blocks
            += $outer_context->mergeConstraintsOfReferencesReboundIn($block_context, $block_stmts, $codebase);

        foreach ($block_context->byref_constraints as $var_id => $constraint) {
            if (isset($if_scope->references_rebound_in_blocks[$var_id])) {
                continue;
            }

            $outer_constraint = $outer_context->byref_constraints[$var_id] ?? null;

            if (!$constraint->type
                || !$outer_constraint?->type
                || UnionTypeComparator::isContainedBy($codebase, $constraint->type, $outer_constraint->type)
            ) {
                $outer_context->byref_constraints[$var_id] = $constraint;
            } elseif (!UnionTypeComparator::isContainedBy($codebase, $outer_constraint->type, $constraint->type)
                || ($outer_constraint->declared_type
                    && !UnionTypeComparator::isContainedBy(
                        $codebase,
                        $constraint->type,
                        $outer_constraint->declared_type,
                    ))
            ) {
                IssueBuffer::maybeAdd(
                    new ConflictingReferenceConstraint(
                        'There is more than one pass-by-reference constraint on ' . $var_id
                            . ' between ' . $constraint->type->getId()
                            . ' and ' . $outer_constraint->type->getId(),
                        new CodeLocation($statements_analyzer, $block, $outer_context->include_location, true),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }
    }

    /**
     * The lowercase class of an object, `stdclass` for the shape of a `(object) [...]` object and `object` for a shape
     * of an object of any class
     *
     * @psalm-pure
     */
    private static function getObjectClass(Atomic $atomic_type): ?string
    {
        if ($atomic_type instanceof TNamedObject) {
            return strtolower($atomic_type->value);
        }

        if ($atomic_type instanceof TObjectWithProperties) {
            foreach ($atomic_type->getIntersectionTypes() as $intersection_type) {
                if ($intersection_type instanceof TNamedObject
                    && strtolower($intersection_type->value) === 'stdclass'
                ) {
                    return 'stdclass';
                }
            }

            return $atomic_type->extra_types === [] ? 'object' : null;
        }

        return null;
    }

    /**
     * The functions one of which is known to exist after the if: the else leaves, and so does each branch whose
     * condition doesn't check any
     *
     * @return array<lowercase-string, true>
     */
    private static function getFunctionsCheckedByRemainingBranches(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\If_ $stmt,
        PhpParser\Node\Stmt\Else_ $else,
    ): array {
        $branches = [$stmt, ...$stmt->elseifs];
        $checked_functions = array_map(
            static fn(PhpParser\Node\Stmt\If_|PhpParser\Node\Stmt\ElseIf_ $branch): array
                => GuardedClasses::functionsWhenResult($statements_analyzer, $branch->cond, true),
            $branches,
        );

        if (!array_filter($checked_functions) || !self::leaves($statements_analyzer, $else->stmts)) {
            return [];
        }

        $functions = [];

        foreach ($branches as $i => $branch) {
            if (self::leaves($statements_analyzer, $branch->stmts)) {
                continue;
            }

            if ($checked_functions[$i] === []) {
                return [];
            }

            $functions += $checked_functions[$i];
        }

        return $functions;
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     * @psalm-capabilities read-props
     */
    private static function leaves(StatementsAnalyzer $statements_analyzer, array $stmts): bool
    {
        return ScopeAnalyzer::leavesScope(
            ScopeAnalyzer::getControlActions($stmts, $statements_analyzer->node_data, []),
        );
    }
}
