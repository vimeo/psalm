<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\BinaryOp;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Exception\ComplicatedExpressionException;
use Psalm\Exception\ScopeAnalysisException;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\AlgebraAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfConditionalAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfElse\IfAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfElseAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Provider\NegatedLeftReconciliation;
use Psalm\Internal\Scope\IfScope;
use Psalm\Node\Expr\VirtualBooleanNot;
use Psalm\Node\Stmt\VirtualExpression;
use Psalm\Node\Stmt\VirtualIf;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\NestedAssertions;
use Psalm\Storage\Assertion\NotNestedAssertions;
use Psalm\Type;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_diff_assoc;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_merge;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function reset;
use function spl_object_id;

/**
 * @internal
 */
final class OrAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
        Context $context,
        bool $from_stmt = false,
    ): bool {
        $statements_analyzer->node_data->forgetFormula($stmt);
        $statements_analyzer->node_data->forgetNegatedLeftReconciliation($stmt);

        if ($from_stmt) {
            $fake_if_stmt = new VirtualIf(
                new VirtualBooleanNot($stmt->left, $stmt->left->getAttributes()),
                [
                    'stmts' => [
                        new VirtualExpression(
                            $stmt->right,
                        ),
                    ],
                ],
                $stmt->getAttributes(),
            );

            return IfElseAnalyzer::analyze($statements_analyzer, $fake_if_stmt, $context) !== false;
        }

        $codebase = $statements_analyzer->getCodebase();

        $pre_phantom_classes = $context->phantom_classes;

        $post_leaving_if_context = null;
        $if_conditional_scope = null;

        $context->calculateClauseNegations();
        $pre_left_clauses = $context->clauses;
        $pre_left_remove_vars = $context->parent_remove_vars;

        // we cap this at max depth of 4 to prevent quadratic behaviour
        // when analysing <expr> || <expr> || <expr> || <expr> || <expr>
        if (!self::isOr($stmt->left)
            || !self::isOr($stmt->left->left)
            || !self::isOr($stmt->left->left->left)
        ) {
            $if_scope = new IfScope();

            try {
                $if_conditional_scope = IfConditionalAnalyzer::analyze(
                    $statements_analyzer,
                    $stmt->left,
                    $context,
                    $codebase,
                    $if_scope,
                    $context->branch_point ?: (int) $stmt->getAttribute('startFilePos'),
                );

                $left_context = $if_conditional_scope->if_context;

                // the left operand was analysed in this context, which only marked what it changed
                $context->removeClausesOfVarsChangedSince($pre_left_remove_vars);

                $left_referenced_var_ids = $if_conditional_scope->cond_referenced_var_ids;
                $left_assigned_var_ids = $if_conditional_scope->assigned_in_conditional_var_ids;

                if ($left_assigned_var_ids
                    && count(FormulaGenerator::getExprsEvaluatedWhere($stmt->left, false)) > 1
                ) {
                    $post_leaving_if_context = clone $context;
                }
            } catch (ScopeAnalysisException) {
                return false;
            }
        } else {
            $pre_referenced_var_ids = $context->cond_referenced_var_ids;
            $pre_assigned_var_ids = $context->assigned_var_ids;
            $if_body_context = $context->if_body_context;
            $was_inside_conditional = $context->inside_conditional;

            $post_leaving_if_context = clone $context;

            $context->cond_referenced_var_ids = [];
            $context->assigned_var_ids = [];
            $context->if_body_context = null;
            $context->inside_conditional = true;

            if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->left, $context) === false) {
                return false;
            }

            $context->inside_conditional = $was_inside_conditional;

            $left_context = clone $context;

            $context->if_body_context = $if_body_context;
            $context->removeClausesOfVarsChangedSince($pre_left_remove_vars);

            $left_referenced_var_ids = $context->cond_referenced_var_ids;
            $left_assigned_var_ids = $context->assigned_var_ids;

            $context->cond_referenced_var_ids = [...$pre_referenced_var_ids, ...$left_referenced_var_ids];
            $context->assigned_var_ids = [...$pre_assigned_var_ids, ...$left_assigned_var_ids];
        }

        $left_referenced_var_ids = AndAnalyzer::removeAssignedVarIds($left_referenced_var_ids, $left_assigned_var_ids);

        $left_cond_id = spl_object_id($stmt->left);

        $left_clauses = FormulaGenerator::getFormula(
            $left_cond_id,
            $left_cond_id,
            $stmt->left,
            $context->self,
            $statements_analyzer,
            $codebase,
        );

        try {
            $negated_left_clauses = FormulaGenerator::getNegatedFormula(
                $left_clauses,
                $stmt->left,
                $left_cond_id,
                $context->self,
                $statements_analyzer,
                $codebase,
                true,
            );
        } catch (ComplicatedExpressionException) {
            return false;
        }

        if ($left_context->reconciled_expression_clauses) {
            $reconciled_expression_clauses = $left_context->reconciled_expression_clauses;

            $negated_left_clauses = array_values(
                array_filter(
                    $negated_left_clauses,
                    static fn(Clause $c): bool => !in_array($c->hash, $reconciled_expression_clauses, true),
                ),
            );

            if (count($negated_left_clauses) === 1
                && $negated_left_clauses[0]->wedge
                && !$negated_left_clauses[0]->possibilities
            ) {
                $negated_left_clauses = [];
            }
        }

        $clauses_for_right_analysis = Algebra::simplifyCNF(
            [
                ...$context->getClausesForNextOperand($pre_left_clauses, $pre_left_remove_vars),
                ...$negated_left_clauses,
            ],
        );

        $active_negated_type_assertions = [];

        $negated_type_assertions = Algebra::getTruthsFromFormula(
            $clauses_for_right_analysis,
            $left_cond_id,
            $left_referenced_var_ids,
            $active_negated_type_assertions,
        );

        $changed_var_ids = [];

        $right_context = clone $context;

        if ($if_conditional_scope !== null) {
            IfConditionalAnalyzer::narrowVarsWhereFalse($statements_analyzer, $if_conditional_scope, $right_context);
        }

        // the classes the right side is only reached for when they exist, and those of checks on the left whose
        // result GuardedClasses doesn't follow, which every check adds (the left context no longer has those of a
        // negated check: they are missing where the left holds)
        $right_context->phantom_classes = [
            ...$pre_phantom_classes,
            ...GuardedClasses::notCheckedIn(
                array_diff_key($context->phantom_classes + $left_context->phantom_classes, $pre_phantom_classes),
                $stmt->left,
            ),
            ...GuardedClasses::unknownWhenResult($stmt->left, false, $codebase),
        ];

        $right_context->phantom_functions += GuardedClasses::functionsWhenResult($stmt->left, false);

        // the classes checked with class_exists() on the left are checked after the condition too
        $context->phantom_classes = array_merge($context->phantom_classes, $left_context->phantom_classes);

        if ($left_assigned_var_ids && $post_leaving_if_context) {
            IfAnalyzer::addConditionallyAssignedVarsToContext(
                $statements_analyzer,
                $stmt->left,
                $post_leaving_if_context,
                $right_context,
                $left_assigned_var_ids,
                !self::isOr($stmt->left),
            );
        }

        if ($negated_type_assertions) {
            // while in an or, we allow scope to boil over to support
            // statements of the form if ($x === null || $x->foo())
            self::reconcileNegatedLeft(
                $statements_analyzer,
                $stmt,
                $negated_type_assertions,
                // the types of the variables the condition assigns already assume the part before it
                AndAnalyzer::removeAssignedVarIds($active_negated_type_assertions, $left_assigned_var_ids),
                $right_context,
                $changed_var_ids,
                $left_referenced_var_ids,
                $left_context->inside_loop,
                !$context->inside_negation,
            );
        }

        $right_context->clauses = $clauses_for_right_analysis;

        if ($changed_var_ids) {
            $partitioned_clauses = Context::removeReconciledClauses($right_context->clauses, $changed_var_ids);
            $right_context->clauses = $partitioned_clauses[0];

            foreach ($partitioned_clauses[1] as $clause) {
                $right_context->reconciled_expression_clauses[] = $clause->hash;
            }

            $partitioned_clauses = Context::removeReconciledClauses($context->clauses, $changed_var_ids);

            foreach ($partitioned_clauses[1] as $clause) {
                $context->reconciled_expression_clauses[] = $clause->hash;
            }

            // the clauses the context had about a variable the left operand assigns are stale, the other ones still
            // hold after the expression (`$has = $b !== null; $has || $c;` keeps what `$has` says about `$b`)
            $context->clauses = Context::removeReconciledClauses(
                $context->clauses,
                array_intersect_key($changed_var_ids, $left_assigned_var_ids),
            )[0];
        }

        $right_context->if_body_context = null;

        $right_context->cond_referenced_var_ids = [];
        $right_context->assigned_var_ids = [];

        $pre_right_remove_vars = $right_context->parent_remove_vars;

        if (!self::analyzeRight($statements_analyzer, $stmt->right, $right_context)) {
            return false;
        }

        $context->phantom_classes = array_merge($context->phantom_classes, $right_context->phantom_classes);

        // what a right side that never returns changes is never seen after the expression
        if (!$right_context->has_returned) {
            $context->removeClausesOfVarsChangedIn($right_context);
        }

        $right_referenced_var_ids = $right_context->cond_referenced_var_ids;
        $right_assigned_var_ids = $right_context->assigned_var_ids;

        $right_cond_id = spl_object_id($stmt->right);

        $right_clauses = FormulaGenerator::getFormula(
            $right_cond_id,
            $right_cond_id,
            $stmt->right,
            $context->self,
            $statements_analyzer,
            $codebase,
        );

        self::reportRightAssertions(
            $statements_analyzer,
            $stmt,
            $context,
            $right_context,
            $clauses_for_right_analysis,
            $right_clauses,
        );

        $lasting_left_clauses = self::getLastingClauses(
            $left_clauses,
            array_diff_assoc($left_context->parent_remove_vars, $pre_left_remove_vars),
            $left_assigned_var_ids,
        );

        if (!$right_context->has_returned) {
            $context->mergeChangesOfPossiblySkippedBranch($right_context, $pre_right_remove_vars, $codebase);
            $context->intersectNullArrayOffsets($right_context);
            $context->intersectReleasedReferences($right_context);
        } elseif (!$context->has_returned) {
            // the expression only ends where the left side holds
            $changed_var_ids = self::applyClauses($statements_analyzer, $context, $lasting_left_clauses);
            $context->clauses = AlgebraAnalyzer::removeReconciledClauses(
                [...$context->clauses, ...$lasting_left_clauses],
                $changed_var_ids,
                $context->vars_in_scope,
                $statements_analyzer,
            )[0];
        }

        if ($context->inside_conditional) {
            $context->updateChecks($right_context);
        }

        $context->cond_referenced_var_ids = [...$context->cond_referenced_var_ids, ...$right_referenced_var_ids];
        $context->assigned_var_ids = [...$context->assigned_var_ids, ...$right_assigned_var_ids];

        if ($context->if_body_context) {
            self::mergeIntoIfBody(
                $statements_analyzer,
                $context->if_body_context,
                $context,
                $left_context,
                $right_context,
                $lasting_left_clauses,
                $right_clauses,
                $left_assigned_var_ids,
                $right_assigned_var_ids,
                $pre_left_remove_vars,
                $pre_right_remove_vars,
            );
        }

        $context->vars_possibly_in_scope = [
            ...$right_context->vars_possibly_in_scope,
            ...$context->vars_possibly_in_scope,
        ];

        return true;
    }

    private static function analyzeRight(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $right,
        Context $right_context,
    ): bool {
        $pre_vars_in_scope = $right_context->vars_in_scope;
        $pre_remove_vars = $right_context->parent_remove_vars;

        if (ExpressionAnalyzer::analyze($statements_analyzer, $right, $right_context) === false) {
            return false;
        }

        AndAnalyzer::recordPropertiesForgottenBy(
            $statements_analyzer,
            $right,
            $right_context,
            $pre_vars_in_scope,
            $pre_remove_vars,
        );

        IfConditionalAnalyzer::handleParadoxicalCondition($statements_analyzer, $right, $right_context);

        return true;
    }

    /**
     * Reports the assertions of the right operand that are redundant or never hold where the left one is false
     *
     * @param list<Clause> $clauses_for_right_analysis
     * @param list<Clause> $right_clauses
     */
    private static function reportRightAssertions(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
        Context $context,
        Context $right_context,
        array $clauses_for_right_analysis,
        array $right_clauses,
    ): void {
        $right_referenced_var_ids = $right_context->cond_referenced_var_ids;

        $clauses_for_right_analysis = Context::removeReconciledClauses(
            $clauses_for_right_analysis,
            $right_context->assigned_var_ids,
        )[0];

        $combined_right_clauses = Algebra::simplifyCNF(
            [...$clauses_for_right_analysis, ...$right_clauses],
        );

        $active_right_type_assertions = [];

        $right_type_assertions = Algebra::getTruthsFromFormula(
            $combined_right_clauses,
            spl_object_id($stmt->right),
            $right_referenced_var_ids,
            $active_right_type_assertions,
        );

        // the reconciliation only reports the assertions of the right side: its types are not used
        if (array_intersect_key($active_right_type_assertions, $right_referenced_var_ids)
            || self::hasNestedAssertions($right_type_assertions)
        ) {
            [$right_type_assertions, $active_right_type_assertions] = self::withoutExcludedLiterals(
                $statements_analyzer->node_data->getNegatedLeftReconciliation($stmt),
                $right_type_assertions,
                $active_right_type_assertions,
                $right_context->vars_in_scope,
            );

            $right_changed_var_ids = [];

            Reconciler::reconcileKeyedTypes(
                $right_type_assertions,
                $active_right_type_assertions,
                $right_context->vars_in_scope,
                $right_context->references_in_scope,
                $right_changed_var_ids,
                $right_referenced_var_ids,
                $statements_analyzer,
                [],
                $context->inside_loop,
                new CodeLocation($statements_analyzer->getSource(), $stmt->right),
                $context->inside_negation,
            );
        }
    }

    /**
     * Reports the assertions of the right operand that are redundant or never hold where the left one is false
     *
     * @param list<Clause> $clauses_for_right_analysis
     * @param list<Clause> $right_clauses
     */
    private static function reportRightAssertions(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
        Context $context,
        Context $right_context,
        array $clauses_for_right_analysis,
        array $right_clauses,
    ): void {
        $right_referenced_var_ids = $right_context->cond_referenced_var_ids;

        $clauses_for_right_analysis = Context::removeReconciledClauses(
            $clauses_for_right_analysis,
            $right_context->assigned_var_ids,
        )[0];

        $combined_right_clauses = Algebra::simplifyCNF(
            [...$clauses_for_right_analysis, ...$right_clauses],
        );

        $active_right_type_assertions = [];

        $right_type_assertions = Algebra::getTruthsFromFormula(
            $combined_right_clauses,
            spl_object_id($stmt->right),
            $right_referenced_var_ids,
            $active_right_type_assertions,
        );

        // the reconciliation only reports the assertions of the right side: its types are not used
        if (array_intersect_key($active_right_type_assertions, $right_referenced_var_ids)
            || self::hasNestedAssertions($right_type_assertions)
        ) {
            [$right_type_assertions, $active_right_type_assertions] = self::withoutExcludedLiterals(
                $statements_analyzer->node_data->getNegatedLeftReconciliation($stmt),
                $right_type_assertions,
                $active_right_type_assertions,
                $right_context->vars_in_scope,
            );

            $right_changed_var_ids = [];

            Reconciler::reconcileKeyedTypes(
                $right_type_assertions,
                $active_right_type_assertions,
                $right_context->vars_in_scope,
                $right_context->references_in_scope,
                $right_changed_var_ids,
                $right_referenced_var_ids,
                $statements_analyzer,
                [],
                $context->inside_loop,
                new CodeLocation($statements_analyzer->getSource(), $stmt->right),
                $context->inside_negation,
            );
        }
    }

    /**
     * Gives the context of the body of an if what the operands of its condition changed: the body runs where the left
     * side held, or where the right one ran and held
     *
     * @param list<Clause> $lasting_left_clauses
     * @param list<Clause> $right_clauses
     * @param array<string, int> $left_assigned_var_ids
     * @param array<string, int> $right_assigned_var_ids
     * @param array<string, int> $pre_left_remove_vars
     * @param array<string, int> $pre_right_remove_vars
     */
    private static function mergeIntoIfBody(
        StatementsAnalyzer $statements_analyzer,
        Context $if_body_context,
        Context $context,
        Context $left_context,
        Context $right_context,
        array $lasting_left_clauses,
        array $right_clauses,
        array $left_assigned_var_ids,
        array $right_assigned_var_ids,
        array $pre_left_remove_vars,
        array $pre_right_remove_vars,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $right_changed_vars = array_diff_assoc($right_context->parent_remove_vars, $pre_right_remove_vars);

        if ($right_changed_vars) {
            $right_vars_in_scope = $right_context->vars_in_scope;

            self::applyClauses(
                $statements_analyzer,
                $right_context,
                self::getLastingClauses($right_clauses, $right_changed_vars, $right_assigned_var_ids),
                $right_changed_vars,
            );

            // `never` would not keep, once combined, that a variable only the right side defines may be undefined
            foreach (array_diff_key($right_changed_vars, $left_context->vars_in_scope) as $var_id => $_) {
                if (isset($right_vars_in_scope[$var_id]) && $right_context->vars_in_scope[$var_id]->isNever()) {
                    $right_context->vars_in_scope[$var_id] = $right_vars_in_scope[$var_id];
                }
            }
        }

        $if_body_context->mergeChangesOfPossiblySkippedBranch($left_context, $pre_left_remove_vars, $codebase);

        foreach ($left_context->vars_in_scope as $var_id => $type) {
            $right_type = $right_context->vars_in_scope[$var_id] ?? null;

            // the left operand always runs: the body sees what the operands assigned, not what was before
            if (isset($left_assigned_var_ids[$var_id])
                || ($right_type !== null && !isset($if_body_context->vars_in_scope[$var_id]))
            ) {
                $if_body_context->vars_in_scope[$var_id] = $right_type !== null && !$right_context->has_returned
                    ? Type::combineUnionTypes($right_type, $type, $codebase)
                    : $type;
            }
        }

        $if_body_context->null_array_offsets_read = $left_context->null_array_offsets_read;
        $if_body_context->released_references = $left_context->released_references;

        if (!$right_context->has_returned) {
            if ($right_changed_vars) {
                self::applyClauses(
                    $statements_analyzer,
                    $if_body_context,
                    $lasting_left_clauses,
                    $right_changed_vars,
                );
            }

            $if_body_context->mergeChangesOfPossiblySkippedBranch(
                $right_context,
                $pre_right_remove_vars,
                $codebase,
            );
            $if_body_context->intersectNullArrayOffsets($right_context);
            $if_body_context->intersectReleasedReferences($right_context);
        } elseif (!$context->has_returned) {
            self::applyClauses($statements_analyzer, $if_body_context, $lasting_left_clauses);
        }

        $if_body_context->cond_referenced_var_ids = [
            ...$context->cond_referenced_var_ids,
            ...$if_body_context->cond_referenced_var_ids,
        ];

        $if_body_context->assigned_var_ids = [
            ...$context->assigned_var_ids,
            ...$if_body_context->assigned_var_ids,
        ];

        $if_body_context->updateChecks($context);
    }

    /**
     * Reconciles the negation of the left side in the context of the right side
     *
     * In `$s === 'a' || $s === 'b' || $s === 'c'`, the negated left side of the last `||` excludes `'a'` and `'b'`
     * from `$s`, and that of the `||` on its left already excluded `'a'` from the same type: its result is taken
     * instead of reconciling that assertion again, which would make a chain of n comparisons cost n² reconciliations.
     * The issues those assertions report were reported there, at the same position.
     *
     * @param array<string, list<list<Assertion>>> $negated_type_assertions
     * @param array<string, array<int, array<int, Assertion>>> $active_negated_type_assertions
     * @param array<string, bool> $changed_var_ids
     * @param array<string, bool> $left_referenced_var_ids
     */
    private static function reconcileNegatedLeft(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
        array $negated_type_assertions,
        array $active_negated_type_assertions,
        Context $right_context,
        array &$changed_var_ids,
        array $left_referenced_var_ids,
        bool $inside_loop,
        bool $negated,
    ): void {
        $existing_types = $right_context->vars_in_scope;
        $new_types = $negated_type_assertions;
        $active_new_types = $active_negated_type_assertions;
        $reused_changed_var_ids = [];

        $below = $statements_analyzer->node_data->getNegatedLeftReconciliation($stmt->left);
        $statements_analyzer->node_data->forgetNegatedLeftReconciliation($stmt->left);

        // a nested assertion narrows other variables than its own, in the same reconciliation
        $isolated = !$right_context->references_in_scope && !self::hasNestedAssertions($negated_type_assertions);

        if ($below
            && $isolated
            && $below->inside_loop === $inside_loop
            && $below->negated === $negated
        ) {
            $below_keys = null;

            foreach ($below->vars as $var_id => $reconciled) {
                [$type_before, $assertions, $active_offsets, $referenced, $type, $changed] = $reconciled;
                $parts = $new_types[$var_id] ?? [];
                $count = count($assertions);
                $active_parts = $active_new_types[$var_id] ?? [];

                $excluded = self::getExcludedLiterals($var_id, $parts);

                if ($excluded === null
                    || count($excluded) < $count
                    || !isset($existing_types[$var_id])
                    || !self::isSameType($existing_types[$var_id], $type_before)
                ) {
                    continue;
                }

                foreach ($assertions as $offset => $assertion) {
                    $excluded_assertion = $excluded[$offset] ?? null;

                    if ($excluded_assertion === null
                        || !self::isSameAssertion($excluded_assertion, $assertion)
                        // an assertion reports issues where it is active on a referenced variable
                        || (isset($left_referenced_var_ids[$var_id], $active_parts[$offset])
                            && !($referenced && isset($active_offsets[$offset])))
                    ) {
                        continue 2;
                    }
                }

                // the keys stay the same: only the types of variables already in both are written
                $below_keys ??= [...$existing_types, ...$new_types];

                if (self::isInOtherKey($var_id, $below_keys)) {
                    continue;
                }

                $existing_types[$var_id] = $type;
                // an operand on another variable adds nothing to exclude from this one
                self::dropFirstAssertions($new_types, $active_new_types, $var_id, $count);

                if ($changed) {
                    $reused_changed_var_ids[$var_id] = true;
                }
            }
        }

        [$vars_in_scope, $references_in_scope] = Reconciler::reconcileKeyedTypes(
            $new_types,
            $active_new_types,
            $existing_types,
            $right_context->references_in_scope,
            $changed_var_ids,
            $left_referenced_var_ids,
            $statements_analyzer,
            [],
            $inside_loop,
            new CodeLocation($statements_analyzer, $stmt->left),
            $negated,
        );

        $changed_var_ids += $reused_changed_var_ids;

        $vars = [];
        $scope_keys = null;

        if ($isolated) {
            foreach ($negated_type_assertions as $var_id => $parts) {
                $type_before = $right_context->vars_in_scope[$var_id] ?? null;
                $type = $vars_in_scope[$var_id] ?? null;

                if ($type_before === null
                    || $type === null
                    || $type_before->possibly_undefined
                    || $type_before->isFromTypeVariable()
                    || $type->failed_reconciliation
                    || $type->isNever()
                ) {
                    continue;
                }

                $excluded = self::getExcludedLiterals($var_id, $parts);

                if ($excluded === null) {
                    continue;
                }

                // what is reconciled for an item or a property of the variable changes it too
                $scope_keys ??= [...$right_context->vars_in_scope, ...$negated_type_assertions];

                if (self::isInOtherKey($var_id, $scope_keys)) {
                    continue;
                }

                $active_offsets = [];

                foreach ($active_negated_type_assertions[$var_id] ?? [] as $offset => $_) {
                    $active_offsets[$offset] = true;
                }

                $vars[$var_id] = [
                    $type_before,
                    $excluded,
                    $active_offsets,
                    isset($left_referenced_var_ids[$var_id]),
                    $type,
                    isset($changed_var_ids[$var_id]),
                ];
            }
        }

        $statements_analyzer->node_data->setNegatedLeftReconciliation(
            $stmt,
            new NegatedLeftReconciliation($inside_loop, $negated, $vars),
        );

        $right_context->vars_in_scope = $vars_in_scope;
        $right_context->references_in_scope = $references_in_scope;
    }

    /**
     * The assertions to reconcile in the context of the right side once it was analysed, without the literals the
     * negated left side already excluded from a type the right side left as it was: excluding them again changes
     * nothing, and they report no issue there
     *
     * @param array<string, list<list<Assertion>>> $new_types
     * @param array<string, array<int, array<int, Assertion>>> $active_new_types
     * @param array<string, Union> $existing_types
     * @return array{array<string, list<list<Assertion>>>, array<string, array<int, array<int, Assertion>>>}
     * @psalm-pure
     */
    private static function withoutExcludedLiterals(
        ?NegatedLeftReconciliation $reconciliation,
        array $new_types,
        array $active_new_types,
        array $existing_types,
    ): array {
        if ($reconciliation === null) {
            return [$new_types, $active_new_types];
        }

        foreach ($reconciliation->vars as $var_id => [, $assertions, , , $type]) {
            $parts = $new_types[$var_id] ?? [];
            $count = count($assertions);
            $active_parts = $active_new_types[$var_id] ?? [];

            if (count($parts) < $count || ($existing_types[$var_id] ?? null) !== $type) {
                continue;
            }

            foreach ($assertions as $offset => $assertion) {
                $part = $parts[$offset] ?? [];
                $part_assertion = reset($part);

                if (count($part) !== 1
                    || !$part_assertion instanceof IsNotIdentical
                    || !self::isSameAssertion($part_assertion, $assertion)
                    || isset($active_parts[$offset])
                ) {
                    continue 2;
                }
            }

            self::dropFirstAssertions($new_types, $active_new_types, $var_id, $count);
        }

        return [$new_types, $active_new_types];
    }

    /**
     * @param array<string, list<list<Assertion>>> $new_types
     * @param array<string, array<int, array<int, Assertion>>> $active_new_types
     * @psalm-capabilities write-refs
     */
    private static function dropFirstAssertions(
        array &$new_types,
        array &$active_new_types,
        string $var_id,
        int $count,
    ): void {
        $parts = array_slice($new_types[$var_id] ?? [], $count);
        $active_parts = [];

        foreach ($active_new_types[$var_id] ?? [] as $offset => $part) {
            if ($offset >= $count) {
                $active_parts[$offset - $count] = $part;
            }
        }

        unset($new_types[$var_id], $active_new_types[$var_id]);

        if ($parts) {
            $new_types[$var_id] = $parts;
        }

        if ($active_parts) {
            $active_new_types[$var_id] = $active_parts;
        }
    }

    /**
     * The literals the assertions exclude from a variable, null unless each assertion excludes one: reconciled one
     * after the other, the result of the first ones doesn't depend on the others
     *
     * @param list<list<Assertion>> $parts
     * @return list<IsNotIdentical>|null
     * @psalm-pure
     */
    private static function getExcludedLiterals(string $var_id, array $parts): ?array
    {
        if ($var_id === '$this' || !ExpressionIdentifier::isPlainVarId($var_id)) {
            return null;
        }

        $excluded = [];

        foreach ($parts as $part) {
            $assertion = reset($part);

            if (count($part) !== 1
                || !$assertion instanceof IsNotIdentical
                || !($assertion->type instanceof TLiteralInt
                    // the exclusions of '' are reconciled before the ones of '0'
                    || ($assertion->type instanceof TLiteralString
                        && $assertion->type->value !== ''
                        && $assertion->type->value !== '0'))
            ) {
                return null;
            }

            $excluded[] = $assertion;
        }

        return $excluded;
    }

    /**
     * Whether another key contains the variable: the reconciliation of the variable removes what was known of it, and
     * the reconciliation of an item or property of the variable changes the variable
     *
     * @param array<string, mixed> $keys
     * @psalm-pure
     */
    private static function isInOtherKey(string $var_id, array $keys): bool
    {
        foreach ($keys as $key => $_) {
            if (ExpressionIdentifier::dependsOnVar($key, $var_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, list<list<Assertion>>> $new_types
     * @psalm-pure
     */
    private static function hasNestedAssertions(array $new_types): bool
    {
        foreach ($new_types as $parts) {
            foreach ($parts as $part) {
                foreach ($part as $assertion) {
                    if ($assertion instanceof NestedAssertions || $assertion instanceof NotNestedAssertions) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function isSameAssertion(IsNotIdentical $a, IsNotIdentical $b): bool
    {
        return $a === $b || ($a->of_operands === $b->of_operands && (string) $a === (string) $b);
    }

    /**
     * @psalm-pure
     */
    private static function isSameType(Union $a, Union $b): bool
    {
        /** @psalm-suppress LooseEqualityComparison compares the types of two objects */
        return $a === $b
            || ($a->getId() === $b->getId()
                && array_keys($a->getAtomicTypes()) === array_keys($b->getAtomicTypes())
                && $a == $b);
    }

    /**
     * The clauses of an operand that still hold once it was evaluated: a call can change what was checked before it
     * (`$this->a !== null && $this->reset()`). Those of the variables it assigns are already about the new value.
     *
     * @param list<Clause> $clauses
     * @param array<string, int> $changed_vars
     * @param array<string, int> $assigned_var_ids 0 marks what isn't written
     * @return list<Clause>
     * @psalm-pure
     */
    private static function getLastingClauses(array $clauses, array $changed_vars, array $assigned_var_ids): array
    {
        $changed_vars = array_diff_key($changed_vars, array_filter($assigned_var_ids));

        if (!$changed_vars) {
            return $clauses;
        }

        return array_values(array_filter(
            $clauses,
            static fn(Clause $c): bool => count(AndAnalyzer::removeAssignedVarIds($c->possibilities, $changed_vars))
                === count($c->possibilities),
        ));
    }

    /**
     * Gives a context the types its variables, or the given ones, have where the clauses hold
     *
     * @param list<Clause> $clauses
     * @param array<string, int>|null $var_ids
     * @return array<string, bool> the variables whose type changed
     */
    public static function applyClauses(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $clauses,
        ?array $var_ids = null,
    ): array {
        $truths = Algebra::getTruthsFromFormula(Algebra::simplifyCNF($clauses));

        if ($var_ids !== null) {
            $truths = array_intersect_key($truths, $var_ids);
        }

        $changed_var_ids = [];

        [$vars_in_scope, $references_in_scope] = Reconciler::reconcileKeyedTypes(
            $truths,
            [],
            $context->vars_in_scope,
            $context->references_in_scope,
            $changed_var_ids,
            [],
            $statements_analyzer,
            $statements_analyzer->getTemplateTypeMap() ?? [],
            $context->inside_loop,
            null,
            $context->inside_negation,
        );

        if ($var_ids === null) {
            $context->vars_in_scope = $vars_in_scope;
            $context->references_in_scope = $references_in_scope;

            return $changed_var_ids;
        }

        // an assertion on a variable can narrow others (`$is_int = is_int($a)`), and those are not asked for
        foreach ($truths as $var_id => $_) {
            if (isset($vars_in_scope[$var_id])) {
                $context->vars_in_scope[$var_id] = $vars_in_scope[$var_id];
            }
        }

        return $changed_var_ids;
    }

    /**
     * @psalm-assert-if-true PhpParser\Node\Expr\BinaryOp\BooleanOr|PhpParser\Node\Expr\BinaryOp\LogicalOr $expr
     * @psalm-pure
     */
    public static function isOr(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr;
    }
}
