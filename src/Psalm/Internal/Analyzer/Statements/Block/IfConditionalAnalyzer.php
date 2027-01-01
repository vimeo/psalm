<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block;

use Closure;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\ComplicatedExpressionException;
use Psalm\Exception\ScopeAnalysisException;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\AlgebraAnalyzer;
use Psalm\Internal\Analyzer\ConditionIssueFactory;
use Psalm\Internal\Analyzer\Statements\Block\IfElse\IfAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\AndAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\CoalesceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\GuardedClasses;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Perf;
use Psalm\Internal\Scope\IfConditionalScope;
use Psalm\Internal\Scope\IfScope;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\IssueBuffer;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Storage\Assertion\IsNotIsset;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Type;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_any;
use function array_diff;
use function array_diff_assoc;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function spl_object_id;
use function str_contains;
use function str_starts_with;

use const ARRAY_FILTER_USE_KEY;

/**
 * @internal
 */
final class IfConditionalAnalyzer
{
    private const MAX_NESTED_CONDITIONS = 4;

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $cond,
        Context $outer_context,
        Codebase $codebase,
        IfScope $if_scope,
        int $branch_point,
        bool $report_negation_at_operand = false,
    ): IfConditionalScope {
        $entry_clauses = [];
        $condition_context = $outer_context;
        $negated_phantom_classes_before_cond = $outer_context->negated_phantom_classes;
        $phantom_functions_before_cond = $outer_context->phantom_functions;

        // used when evaluating elseifs
        if ($if_scope->negated_clauses) {
            $entry_clauses = [...$outer_context->clauses, ...$if_scope->negated_clauses];

            if ($if_scope->negated_types) {
                $changed_var_ids = [];

                [$vars_reconciled, $references_reconciled] = Reconciler::reconcileKeyedTypes(
                    $if_scope->negated_types,
                    [],
                    $outer_context->vars_in_scope,
                    $outer_context->references_in_scope,
                    $changed_var_ids,
                    [],
                    $statements_analyzer,
                    [],
                    $outer_context->inside_loop,
                    new CodeLocation(
                        $statements_analyzer,
                        $cond instanceof PhpParser\Node\Expr\BooleanNot
                            ? $cond->expr
                            : $cond,
                        $outer_context->include_location,
                        false,
                    ),
                );

                if ($changed_var_ids !== []) {
                    $outer_context = clone $outer_context;
                    $outer_context->vars_in_scope = $vars_reconciled;
                    $outer_context->references_in_scope = $references_reconciled;

                    $entry_clauses = array_values(
                        array_filter(
                            $entry_clauses,
                            static fn(Clause $c): bool => count($c->possibilities) > 1
                                || $c->wedge
                                || (count($c->possibilities) > 0
                                    && (!isset($changed_var_ids[array_key_first($c->possibilities)])
                                        || self::isIssetUnknownToTheType($c, $vars_reconciled))
                                ),
                        ),
                    );
                }
            }
        }

        // get the first expression in the if, which should be evaluated on its own
        // this allows us to update the context of $matches in
        // if (!preg_match('/a/', 'aa', $matches)) {
        //   exit
        // }
        // echo $matches[0];
        $externally_applied_if_cond_expr = self::getDefinitelyEvaluatedExpression($cond, true);

        $internally_applied_if_cond_expr = self::getDefinitelyEvaluatedExpression($cond, false);

        // any operand of `!($a && $b)` may be the last one evaluated before the body, as before the code after the if
        $pre_negated_and_context = self::isNegatedAnd($cond) ? clone $outer_context : null;

        if ($pre_negated_and_context !== null) {
            $externally_applied_if_cond_expr = $cond;
            $internally_applied_if_cond_expr = $cond;
        }

        $if_context_follows_cond = $internally_applied_if_cond_expr === $externally_applied_if_cond_expr;

        // `$a || $b`, and `$a` in `$a && $b`, are analysed once, for the body of the if and for the code after it
        $analyzes_first_operand_once = !$if_context_follows_cond
            && AndAnalyzer::getFirstOperand($cond) === $externally_applied_if_cond_expr
            && !self::startsWithNegatedOrComparedCondition($externally_applied_if_cond_expr)
            // what the operands of a negated `&&` change stays out of the body
            && ExpressionAnalyzer::passesIfBodyContext($cond, $outer_context->inside_negation);

        if ($analyzes_first_operand_once) {
            $outer_context->calculateClauseNegations();
        }

        $pre_condition_vars_in_scope = $outer_context->vars_in_scope;

        $referenced_var_ids = $outer_context->cond_referenced_var_ids;
        $outer_context->cond_referenced_var_ids = [];

        $pre_assigned_var_ids = $outer_context->assigned_var_ids;
        $outer_context->assigned_var_ids = [];

        $pre_remove_vars = $outer_context->parent_remove_vars;

        // the body of `!($a || $b)` is analysed from where the condition started: both operands ran before it
        $pre_condition_context = self::isTrueOnlyAfterANegatedOr($cond) ? clone $outer_context : null;

        $if_context = $if_context_follows_cond ? null : clone $outer_context;
        $was_inside_conditional = $outer_context->inside_conditional;

        $outer_context->inside_conditional = true;

        $if_conditional_context = null;
        $enclosing_if_body_context = $outer_context->if_body_context;
        $was_inside_general_use = $outer_context->inside_general_use;

        if ($analyzes_first_operand_once && $if_context !== null) {
            $if_conditional_context = clone $if_context;
            $outer_context->if_body_context = $if_context;
            // as BinaryOpAnalyzer does for the operands of an `&&`
            $outer_context->inside_general_use = true;
        }

        $was_analyzed = ExpressionAnalyzer::analyze(
            $statements_analyzer,
            $externally_applied_if_cond_expr,
            $outer_context,
        );

        $context_after_first_operand = $analyzes_first_operand_once ? clone $outer_context : null;
        $outer_context->if_body_context = $enclosing_if_body_context;
        $outer_context->inside_general_use = $was_inside_general_use;

        if ($if_context !== null) {
            // the operands analysed from now on only write to this body, not to that of the enclosing condition
            $if_context->if_body_context = null;
        }

        if (!$was_analyzed) {
            throw new ScopeAnalysisException();
        }

        $first_cond_assigned_var_ids = $outer_context->assigned_var_ids;
        $outer_context->assigned_var_ids = array_merge(
            $pre_assigned_var_ids,
            $first_cond_assigned_var_ids,
        );

        $first_cond_referenced_var_ids = $outer_context->cond_referenced_var_ids;
        $outer_context->cond_referenced_var_ids = array_merge(
            $referenced_var_ids,
            $first_cond_referenced_var_ids,
        );

        $outer_context->inside_conditional = $was_inside_conditional;

        $if_context ??= clone $outer_context;

        if ($pre_negated_and_context !== null) {
            $if_context->forgetSymbolAndFileChecksSince($pre_negated_and_context);
        }

        $analyzes_cond_apart = $internally_applied_if_cond_expr !== $cond
            || $externally_applied_if_cond_expr !== $cond;

        if (!$analyzes_cond_apart) {
            $if_conditional_context = $if_context;
        } else {
            $if_conditional_context ??= clone $if_context;

            // here we set up a context specifically for the statements in the first `if`, which can
            // be affected by statements in the if condition
            $if_conditional_context->if_body_context = $if_context;
        }
        if ($codebase->alter_code) {
            $if_context->branch_point = $branch_point;
        }

        if ($outer_context->phantom_functions !== $phantom_functions_before_cond) {
            // the functions that exist where the condition holds may be missing in the else and after the if
            $outer_context->phantom_functions = $phantom_functions_before_cond + array_diff_key(
                $outer_context->phantom_functions,
                GuardedClasses::functionsWhenResult($statements_analyzer, $cond, true),
            );
        }

        // we need to clone the current context so our ongoing updates
        // to $outer_context don't mess with elseif/else blocks
        $post_if_context = clone $outer_context;

        // the condition may have been analysed on a copy of the context it was given
        $condition_context->phantom_classes += $outer_context->phantom_classes;
        $condition_context->negated_phantom_classes += $outer_context->negated_phantom_classes;
        $condition_context->phantom_functions += $outer_context->phantom_functions;
        $condition_context->phantom_files = $outer_context->phantom_files;
        $condition_context->negated_phantom_files = $outer_context->negated_phantom_files;

        $condition_context->addConstantsOf($outer_context);

        // where a negated condition about a class holds, the class is missing
        $if_context->demoteNegatedPhantomClasses($negated_phantom_classes_before_cond);

        // and so is a method that exists only where the condition is false; a function may be declared by the body
        $if_context->phantom_functions = array_diff_key(
            $if_context->phantom_functions,
            array_filter(
                array_diff_key(
                    GuardedClasses::functionsWhenResult($statements_analyzer, $cond, false),
                    GuardedClasses::functionsWhenResult($statements_analyzer, $cond, true),
                    $phantom_functions_before_cond,
                ),
                static fn(string $function_id): bool => str_starts_with($function_id, '::'),
                ARRAY_FILTER_USE_KEY,
            ),
        );

        $cond_referenced_var_ids = $first_cond_referenced_var_ids;
        $assigned_in_conditional_var_ids = $first_cond_assigned_var_ids;

        if ($analyzes_cond_apart) {
            $pre_cond_remove_vars = $if_conditional_context->parent_remove_vars;

            if ($context_after_first_operand !== null && $externally_applied_if_cond_expr === $cond) {
                $if_conditional_context = $context_after_first_operand;
            } else {
                $if_conditional_context->assigned_var_ids = [];
                $if_conditional_context->cond_referenced_var_ids = [];
                $if_conditional_context->inside_conditional = true;

                if ($context_after_first_operand !== null) {
                    // as AndAnalyzer, which only looks at those of the operand
                    $context_after_first_operand->reconciled_expression_clauses = array_slice(
                        $context_after_first_operand->reconciled_expression_clauses,
                        count($if_conditional_context->reconciled_expression_clauses),
                    );
                    $if_conditional_context->analysed_first_operand = [
                        $externally_applied_if_cond_expr,
                        $context_after_first_operand,
                    ];
                }

                if (ExpressionAnalyzer::analyze($statements_analyzer, $cond, $if_conditional_context) === false) {
                    throw new ScopeAnalysisException();
                }
            }

            $condition_context->mergeExceptions($if_conditional_context);

            // the operands analysed only here may be skipped, so what they write or forget may have changed after
            // the condition
            $post_if_context->mergeChangesOfPossiblySkippedBranch(
                $if_conditional_context,
                $pre_cond_remove_vars,
                $codebase,
            );
            $outer_context->mergeChangesOfPossiblySkippedBranch(
                $if_conditional_context,
                $pre_cond_remove_vars,
                $codebase,
            );

            // what the operands analysed only here changed is dropped by the analyser of the condition once checked,
            // and by the scope enclosing an elseif once its body was analysed
            $outer_context->markVarsChangedWith($if_conditional_context->parent_remove_vars);
            $if_context->releaseKeysReleasedIn($if_conditional_context);
            $if_context->markVarsChangedWith($if_conditional_context->parent_remove_vars);

            $cond_referenced_var_ids = array_merge(
                $first_cond_referenced_var_ids,
                $if_conditional_context->cond_referenced_var_ids,
            );

            $assigned_in_conditional_var_ids = array_merge(
                $first_cond_assigned_var_ids,
                $if_conditional_context->assigned_var_ids,
            );
        }

        $if_context->phantom_functions += GuardedClasses::functionsWhenResult($statements_analyzer, $cond, true);

        $types_where_false = self::applySkippableAssignments(
            $statements_analyzer,
            $cond,
            $outer_context,
            $if_context,
            $post_if_context,
            $pre_condition_vars_in_scope,
        );

        if ($pre_condition_context !== null) {
            IfAnalyzer::addConditionallyAssignedVarsToContext(
                $statements_analyzer,
                $cond,
                $pre_condition_context,
                $if_context,
                $assigned_in_conditional_var_ids,
                true,
                true,
            );
        }

        // an exception thrown in a branch enters the catches and the finally with what the condition assigned, even if
        // the branch assigns it again (0 marks what isn't written)
        if ($post_if_context->try_scope !== null || $post_if_context->finally_scope !== null) {
            foreach (array_filter($assigned_in_conditional_var_ids) as $var_id => $_) {
                if (isset($post_if_context->vars_in_scope[$var_id])) {
                    $type = $post_if_context->vars_in_scope[$var_id];
                    $if_context->types_assigned_in_try[$var_id] = $type;
                    $post_if_context->types_assigned_in_try[$var_id] = $type;
                }
            }
        }

        $newish_var_ids = array_fill_keys(
            array_keys(array_diff_key(
                $if_conditional_context->vars_in_scope,
                $pre_condition_vars_in_scope,
                $cond_referenced_var_ids,
                $assigned_in_conditional_var_ids,
            )),
            true,
        );

        self::handleParadoxicalCondition(
            $statements_analyzer,
            $cond,
            $if_conditional_context,
            true,
            $report_negation_at_operand,
        );

        // get all the var ids that were referenced in the conditional, but not assigned or otherwise changed in it (a
        // write to an offset of theirs): the operands after the change checked them against the new type already
        $cond_referenced_var_ids = array_diff_key(
            $cond_referenced_var_ids,
            $assigned_in_conditional_var_ids,
            array_diff_assoc($outer_context->parent_remove_vars, $pre_remove_vars),
        );

        $cond_referenced_var_ids = [...$newish_var_ids, ...$cond_referenced_var_ids];

        return new IfConditionalScope(
            $if_context,
            $post_if_context,
            $cond_referenced_var_ids,
            $assigned_in_conditional_var_ids,
            $entry_clauses,
            $pre_condition_vars_in_scope,
            $if_context_follows_cond,
            $types_where_false,
        );
    }

    /**
     * An assignment the condition may skip (the right of an `&&`) leaves the earlier type possible: gives the contexts
     * after the condition the types its assignments leave
     *
     * @param array<string, Union> $pre_condition_vars_in_scope
     * @return array<string, Union> the variables that the condition may assign, where it is false
     */
    private static function applySkippableAssignments(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $cond,
        Context $outer_context,
        Context $if_context,
        Context $post_if_context,
        array $pre_condition_vars_in_scope,
    ): array {
        $assignments = self::getAssignmentsInCondition($cond);
        $assigns_by_var_id = self::getAssignedTypesByVarId($statements_analyzer, $assignments, $outer_context->self);
        $types_where_false = self::getTypesWhereFalse(
            $statements_analyzer,
            $cond,
            $outer_context,
            $pre_condition_vars_in_scope,
        );

        foreach ($assigns_by_var_id as $assigned_var_id => $assigned_types) {
            if (!isset($post_if_context->vars_in_scope[$assigned_var_id])) {
                continue;
            }

            [$true_states, $false_states] = self::getAssignmentStates(
                $statements_analyzer,
                $cond,
                $assigned_var_id,
                $outer_context->self,
                ['earlier' => [0, null]],
            );

            if (isset($true_states['earlier']) || isset($false_states['earlier'])) {
                $post_if_context->vars_in_scope[$assigned_var_id] = Type::combineUnionTypeArray(
                    [$post_if_context->vars_in_scope[$assigned_var_id], ...array_values($assigned_types)],
                    $statements_analyzer->codebase,
                );
                $outer_context->vars_in_scope[$assigned_var_id] = $post_if_context->vars_in_scope[$assigned_var_id];
            }

            // where the assignment may be skipped, the body is only reached on some paths
            if (!isset($true_states['earlier'])
                || self::isWrittenOtherwise(
                    $statements_analyzer,
                    $cond,
                    $assigned_var_id,
                    $assignments,
                    $outer_context->self,
                )
            ) {
                continue;
            }

            // it only narrows what the analysis of the condition already left for the body
            $body_type = self::getTypeAfterStates(
                $statements_analyzer,
                $true_states,
                $pre_condition_vars_in_scope[$assigned_var_id] ?? null,
                $assigned_types,
                $outer_context->inside_loop,
            );

            if ($body_type !== null
                && isset($if_context->vars_in_scope[$assigned_var_id])
                && UnionTypeComparator::isContainedBy(
                    $statements_analyzer->codebase,
                    $body_type,
                    $if_context->vars_in_scope[$assigned_var_id],
                )
            ) {
                $if_context->vars_in_scope[$assigned_var_id] = $body_type;
            }
        }

        return $types_where_false;
    }

    /**
     * Narrows the variables that the condition may assign, in a context that follows it where it is false
     */
    public static function narrowVarsWhereFalse(
        StatementsAnalyzer $statements_analyzer,
        IfConditionalScope $if_conditional_scope,
        Context $context,
    ): void {
        $narrowed_types = self::getNarrowedTypesWhereFalse(
            $statements_analyzer,
            $if_conditional_scope->types_where_false,
            $context->vars_in_scope,
        );

        foreach ($narrowed_types as $var_id => $type) {
            $context->vars_in_scope[$var_id] = $type;
        }
    }

    /**
     * Those of $types_where_false, see getTypesWhereFalse(), that narrow the type of their variable
     *
     * @param array<string, Union> $types_where_false
     * @param array<string, Union> $vars_in_scope
     * @return array<string, Union>
     */
    public static function getNarrowedTypesWhereFalse(
        StatementsAnalyzer $statements_analyzer,
        array $types_where_false,
        array $vars_in_scope,
    ): array {
        $narrowed_types = [];

        foreach ($types_where_false as $var_id => $type) {
            $type_after_condition = $vars_in_scope[$var_id] ?? null;

            if ($type_after_condition !== null
                && !$type->hasMixed()
                && !$type->equals($type_after_condition, false, false)
                && UnionTypeComparator::isContainedBy($statements_analyzer->codebase, $type, $type_after_condition)
            ) {
                $narrowed_types[$var_id] = $type;
            }
        }

        return $narrowed_types;
    }

    /**
     * The types, where the analysed condition is false, of the variables it may assign or leave as they were before
     *
     * @param array<string, Union> $pre_condition_vars_in_scope
     * @return array<string, Union>
     */
    public static function getTypesWhereFalse(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $cond,
        Context $context,
        array $pre_condition_vars_in_scope,
    ): array {
        $types_where_false = [];
        $assignments = self::getAssignmentsInCondition($cond);
        $assigns_by_var_id = self::getAssignedTypesByVarId($statements_analyzer, $assignments, $context->self);

        foreach ($assigns_by_var_id as $var_id => $assigned_types) {
            // another expression of the condition may write a property, or a variable through a reference
            if (!ExpressionIdentifier::isPlainVarId($var_id)
                || isset($context->references_in_scope[$var_id])
                || ($context->referenced_counts[$var_id] ?? 0) !== 0
            ) {
                continue;
            }

            [, $false_states] = self::getAssignmentStates(
                $statements_analyzer,
                $cond,
                $var_id,
                $context->self,
                ['earlier' => [0, null]],
            );

            if (!isset($false_states['earlier'])
                || self::isWrittenOtherwise($statements_analyzer, $cond, $var_id, $assignments, $context->self)
            ) {
                continue;
            }

            $type = self::getTypeAfterStates(
                $statements_analyzer,
                $false_states,
                $pre_condition_vars_in_scope[$var_id] ?? null,
                $assigned_types,
                $context->inside_loop,
            );

            if ($type !== null) {
                $types_where_false[$var_id] = $type;
            }
        }

        return $types_where_false;
    }

    /**
     * Checks the condition of an if or a ternary against the clauses that held before it, sets the clauses its body
     * starts with and the clauses and types of its negation
     *
     * @param list<Clause> $pre_cond_clauses the clauses of the context before the condition
     * @param list<string|int> $pre_cond_reconciled_clauses
     * @param array<string, int> $pre_cond_remove_vars
     */
    public static function applyConditionClauses(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $cond,
        Context $context,
        Context $if_context,
        IfScope $if_scope,
        Codebase $codebase,
        array $pre_cond_clauses,
        array $pre_cond_reconciled_clauses,
        array $pre_cond_remove_vars,
        IfConditionalScope $if_conditional_scope,
    ): void {
        $assigned_in_conditional_var_ids = $if_conditional_scope->assigned_in_conditional_var_ids;
        $cond_object_id = spl_object_id($cond);

        [$if_clauses, $get_negated_clauses, $simplified_if_clauses] = self::getConditionClauses(
            $statements_analyzer,
            $cond,
            $cond_object_id,
            $if_context,
            $context,
            $codebase,
            true,
            $if_conditional_scope->pre_condition_vars_in_scope,
        );

        $entry_clauses = $context->clauses;

        // the clauses the condition's own assignments added are about the new value, even one that was there before
        $cond_added_clauses = $assigned_in_conditional_var_ids === []
            ? []
            : self::getClausesAddedByCondition($cond, $pre_cond_clauses, $entry_clauses);

        $kept_pre_cond_hashes = [];

        foreach ([
            ...$cond_added_clauses,
            ...FormulaGenerator::withoutClausesOfVarsAssignedIn(
                $pre_cond_clauses,
                $cond,
                $context->self,
                $statements_analyzer->node_data,
            ),
        ] as $kept_clause) {
            $kept_pre_cond_hashes[$kept_clause->hash] = true;
        }

        foreach ($pre_cond_clauses as $pre_cond_clause) {
            if (!isset($kept_pre_cond_hashes[$pre_cond_clause->hash])) {
                $if_scope->clause_hashes_staled_by_condition[$pre_cond_clause->hash] = true;
            }
        }

        // what the earlier conditions said of a variable the condition assigns is not true of the new value: the
        // body does not get those clauses (the paradox check below drops them per operand by itself)
        $body_entry_clauses = self::withoutClausesOfChangedVars(
            $entry_clauses,
            $assigned_in_conditional_var_ids,
            $cond_object_id,
            $cond_added_clauses,
        );

        // the clauses the condition has already reconciled are not established independently of it
        $already_reconciled_clauses = [
            ...$if_context->reconciled_expression_clauses,
            ...array_diff($context->reconciled_expression_clauses, $pre_cond_reconciled_clauses),
        ];

        // this will see whether any of the clauses in set A conflict with the clauses in set B
        AlgebraAnalyzer::checkForParadox(
            $already_reconciled_clauses !== []
                ? array_values(array_filter(
                    $entry_clauses,
                    static fn(Clause $c): bool => !in_array($c->hash, $already_reconciled_clauses, true),
                ))
                : $entry_clauses,
            $if_clauses,
            $statements_analyzer,
            $cond,
            $assigned_in_conditional_var_ids,
        );

        $context->removeClausesOfVarsChangedSince($pre_cond_remove_vars);

        self::setBodyClauses($if_context, $body_entry_clauses, $simplified_if_clauses);

        try {
            $if_scope->negated_clauses = $get_negated_clauses();
        } catch (ComplicatedExpressionException) {
            $if_scope->negated_clauses = [];
        }

        $negated_referenced_var_ids = [];

        $if_scope->negated_types = Algebra::getTruthsFromFormula(
            $if_scope->addNegatedClauses(
                $context->getClausesForNextOperand($pre_cond_clauses, $pre_cond_remove_vars),
            ),
            $cond_object_id,
            $negated_referenced_var_ids,
            $if_scope->active_negated_types,
        );
    }

    /**
     * Gives the body the clauses that held before the condition and those of the condition, without the ones the
     * operands of the condition reconciled
     *
     * @param list<Clause> $entry_clauses
     * @param list<Clause> $cond_clauses
     */
    public static function setBodyClauses(Context $body_context, array $entry_clauses, array $cond_clauses): void
    {
        $clauses = $entry_clauses !== []
            ? Algebra::simplifyCNF([...$entry_clauses, ...$cond_clauses])
            : $cond_clauses;

        $reconciled_expression_clauses = $body_context->reconciled_expression_clauses;

        if ($reconciled_expression_clauses !== []) {
            $clauses = array_values(array_filter(
                $clauses,
                static fn(Clause $c): bool => !in_array($c->hash, $reconciled_expression_clauses, true),
            ));

            if (count($clauses) === 1 && $clauses[0]->wedge && !$clauses[0]->possibilities) {
                $clauses = [];
            }

            // the body may test a new value of the variable in the same way
            $body_context->reconciled_expression_clauses = [];
        }

        $body_context->clauses = $clauses;
    }

    /**
     * The clauses of the condition, where a clause on an offset or a property of a variable that is mixed in the body
     * is unknown, a function returning those of its negation, and the clauses simplified
     *
     * @param array<string, Union> $pre_condition_vars_in_scope
     * @return array{list<Clause>, Closure(): list<Clause>, list<Clause>}
     */
    public static function getConditionClauses(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $cond,
        int $cond_object_id,
        Context $if_context,
        Context $context,
        Codebase $codebase,
        bool $rebuild_when_too_complicated,
        array $pre_condition_vars_in_scope,
    ): array {
        // whether each mixed variable may be unset
        $mixed_vars = [];

        foreach ($if_context->vars_in_scope as $var_id => $type) {
            if ($type->isMixed() && isset($context->vars_in_scope[$var_id])) {
                $mixed_vars[$var_id] = $type->possibly_undefined || $type->possibly_undefined_from_try;
            }
        }

        $cond_clauses = FormulaGenerator::getFormula(
            $cond_object_id,
            $cond_object_id,
            $cond,
            $context->self,
            $statements_analyzer,
            $codebase,
        );

        if (count($cond_clauses) > Algebra::MAX_FORMULA_CLAUSES) {
            Perf\Collector::cap('if.too_many_clauses');

            $cond_clauses = [];
        }

        $tracked_var_ids = $mixed_vars === []
            ? $pre_condition_vars_in_scope
            : FormulaGenerator::getItemsCheckedWhereSet($cond_clauses) + $pre_condition_vars_in_scope;

        $if_clauses = [];
        foreach ($cond_clauses as $clause) {
            $mixed_vars = array_diff_key($mixed_vars, $clause->possibilities);

            $if_clauses[] = $clause->forgetItemsOfMixedVars($mixed_vars, $cond_object_id, $tracked_var_ids);
        }

        $simplified_if_clauses = Algebra::simplifyCNF($if_clauses);

        $get_negated_clauses = static fn(): array => [
            ...FormulaGenerator::getNegatedFormula(
                $simplified_if_clauses,
                $cond,
                $cond_object_id,
                $context->self,
                $statements_analyzer,
                $codebase,
                $rebuild_when_too_complicated,
            ),
            ...FormulaGenerator::getNegatedSetMixedVarClauses(
                $cond_clauses,
                $mixed_vars,
                $cond,
                $cond_object_id,
                $context->self,
                $statements_analyzer,
                $codebase,
            ),
        ];

        return [$if_clauses, $get_negated_clauses, $simplified_if_clauses];
    }

    /**
     * Whether testing again what the clause says is not reported from the type: that a property or an item is not set,
     * or that an item or a property of unknown type is
     *
     * @param array<string, Union> $types
     * @psalm-pure
     */
    private static function isIssetUnknownToTheType(Clause $clause, array $types): bool
    {
        foreach ($clause->possibilities as $var_id => $assertions) {
            foreach ($assertions as $assertion) {
                if (!($assertion instanceof IsNotIsset && !ExpressionIdentifier::isPlainVarId($var_id))
                    && !($assertion instanceof IsIsset
                        && (str_contains($var_id, '[') || ($types[$var_id] ?? null)?->hasMixed()))
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The clauses, where one about a variable that changed (see isChangedByAny()) is unknown
     *
     * @param list<Clause> $clauses
     * @param array<string, int|true> $changed_var_ids
     * @param list<Clause> $clauses_of_new_values clauses to keep: they are about the variables after the change
     * @return list<Clause>
     * @psalm-pure
     */
    public static function withoutClausesOfChangedVars(
        array $clauses,
        array $changed_var_ids,
        int $cond_object_id,
        array $clauses_of_new_values = [],
    ): array {
        if ($changed_var_ids === []) {
            return $clauses;
        }

        $remaining_clauses = [];

        foreach ($clauses as $clause) {
            if (!in_array($clause, $clauses_of_new_values, true)) {
                foreach ($clause->possibilities as $key => $_) {
                    if (self::isChangedByAny($key, $changed_var_ids)) {
                        $clause = new Clause([], $cond_object_id, $cond_object_id, true);
                        break;
                    }
                }
            }

            $remaining_clauses[] = $clause;
        }

        return $remaining_clauses;
    }

    /**
     * Whether what is known of $var_id is stale once the variables change: it is one of them, an item or property of
     * one, or an item whose key is one. A variable marked 0 is only narrowed (`f($i)` with an `int` parameter), so it
     * is still the same key
     *
     * @param array<string, int|true> $changed_var_ids
     * @psalm-pure
     */
    public static function isChangedByAny(string $var_id, array $changed_var_ids): bool
    {
        return array_any(
            $changed_var_ids,
            static fn(int|bool $written, string $changed_var_id): bool => $var_id === $changed_var_id
                || ($written === 0 && ExpressionIdentifier::isPlainVarId($changed_var_id)
                    ? BranchWrites::isItemOf($var_id, $changed_var_id)
                    : ExpressionIdentifier::dependsOnVar($var_id, $changed_var_id)),
        );
    }

    /**
     * The clauses that analysing the condition added to the context: what its own assignments say of the new values.
     * A clause of a variable the condition always assigns is new even if an identical one was there before: the
     * assignment removed the old ones.
     *
     * @param list<Clause> $pre_condition_clauses
     * @param list<Clause> $clauses
     * @return list<Clause>
     */
    public static function getClausesAddedByCondition(
        PhpParser\Node\Expr $cond,
        array $pre_condition_clauses,
        array $clauses,
    ): array {
        $pre_condition_hashes = [];

        foreach ($pre_condition_clauses as $clause) {
            $pre_condition_hashes[$clause->hash] = true;
        }

        $always_assigned_var_ids = [];

        foreach (self::getAssignmentsInCondition($cond, true) as $assign) {
            if ($assign instanceof PhpParser\Node\Expr\Assign
                && $assign->var instanceof PhpParser\Node\Expr\Variable
                && is_string($assign->var->name)
            ) {
                $always_assigned_var_ids['$' . $assign->var->name] = true;
            }
        }

        return array_values(array_filter(
            $clauses,
            static fn(Clause $clause): bool => !isset($pre_condition_hashes[$clause->hash])
                || array_intersect_key($clause->possibilities, $always_assigned_var_ids) !== [],
        ));
    }

    /**
     * Whether the condition is only true after both operands of an `||` it negates, or of an `&&` it compares with
     * `true`, were evaluated.
     *
     * @psalm-mutation-free
     */
    private static function isTrueOnlyAfterANegatedOr(PhpParser\Node\Expr $cond): bool
    {
        if ($cond instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $cond instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
        ) {
            return self::isTrueOnlyAfterANegatedOr($cond->left) || self::isTrueOnlyAfterANegatedOr($cond->right);
        }

        return count(FormulaGenerator::getExprsEvaluatedWhere($cond, true)) > 1;
    }

    /**
     * Whether the condition is true where an `&&` is false
     *
     * @psalm-mutation-free
     */
    private static function isNegatedAnd(PhpParser\Node\Expr $cond): bool
    {
        [[$expr, $result]] = $evaluated = FormulaGenerator::getExprsEvaluatedWhere($cond, true);

        return !$result
            && count($evaluated) === 1
            && ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd);
    }

    /**
     * Whether to analyse the operand of an `&&` or the condition of a loop again to derive the variables it assigns.
     * Each level of a nested condition would double the analyses of the levels in it, so not while one is analysed
     * again, nor for a deeply nested one.
     *
     * @psalm-mutation-free
     */
    public static function isWorthAnalyzingAgain(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $cond,
    ): bool {
        return !$statements_analyzer->node_data->isTrialInProgress()
            && self::isTrueOnlyAfterANegatedOr($cond)
            && !self::nestsConditionsDeeperThan($cond, self::MAX_NESTED_CONDITIONS);
    }

    /**
     * Whether more than $depth `!` or comparisons apply to an `&&` or an `||` inside one another
     *
     * @psalm-mutation-free
     */
    private static function nestsConditionsDeeperThan(PhpParser\Node\Expr $expr, int $depth): bool
    {
        if ($expr instanceof PhpParser\Node\Expr\BooleanNot) {
            return self::isAndOrOr($expr->expr) && $depth === 0
                || self::nestsConditionsDeeperThan($expr->expr, $depth - (int) self::isAndOrOr($expr->expr));
        }

        if (!$expr instanceof PhpParser\Node\Expr\BinaryOp) {
            return false;
        }

        foreach ([$expr->left, $expr->right] as $operand) {
            $is_compared_condition = !self::isAndOrOr($expr) && self::isAndOrOr($operand);

            if ($is_compared_condition && $depth === 0
                || self::nestsConditionsDeeperThan($operand, $depth - (int) $is_compared_condition)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function isAndOrOr(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr;
    }

    /**
     * Whether the first operand applies a `!` or a comparison to an `&&` or an `||`. Analysed for the body, the `&&` of
     * `!(($a && $b) || $c) || $d` would give the code after the condition what only holds where it is true.
     *
     * @psalm-mutation-free
     */
    private static function startsWithNegatedOrComparedCondition(PhpParser\Node\Expr $expr): bool
    {
        while ($expr instanceof PhpParser\Node\Expr\BinaryOp && self::isAndOrOr($expr)) {
            $expr = $expr->left;
        }

        return self::nestsConditionsDeeperThan($expr, 0);
    }

    /**
     * Returns statements that are definitely evaluated before any statements after the end of the
     * if/elseif/else blocks, or before any statements inside the if block
     *
     * @psalm-capabilities read-props
     */
    private static function getDefinitelyEvaluatedExpression(
        PhpParser\Node\Expr $stmt,
        bool $after_if,
    ): PhpParser\Node\Expr {
        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Identical
        ) {
            foreach ([[$stmt->left, $stmt->right], [$stmt->right, $stmt->left]] as [$operand, $compared]) {
                if ($operand instanceof PhpParser\Node\Expr\ConstFetch && $operand->name->getParts() === ['true']) {
                    $inner_stmt = self::getDefinitelyEvaluatedExpression($compared, $after_if);

                    // without the comparison, the same operand would be analysed twice
                    return $inner_stmt === $compared ? $stmt : $inner_stmt;
                }
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp) {
            // the left side of `&&` is evaluated before anything after the if, that of `||` before its block
            if ($after_if
                ? ($stmt instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                    || $stmt instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd)
                : ($stmt instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
                    || $stmt instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr)
            ) {
                return self::getDefinitelyEvaluatedExpression($stmt->left, $after_if);
            }

            return $stmt;
        }

        if ($stmt instanceof PhpParser\Node\Expr\BooleanNot) {
            $inner_stmt = self::getDefinitelyEvaluatedExpression($stmt->expr, !$after_if);

            if ($inner_stmt !== $stmt->expr) {
                return $inner_stmt;
            }
        }

        return $stmt;
    }

    /**
     * @param bool $report_negation_at_operand whether the types `!$a` asserts are reconciled at the location of `$a`
     */
    public static function handleParadoxicalCondition(
        StatementsAnalyzer  $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        ?Context $context = null,
        bool $emit_redundant_with_assignation = false,
        bool $report_negation_at_operand = false,
    ): void {
        $compared_stmt = $stmt;

        while ($compared_stmt instanceof PhpParser\Node\Expr\BooleanNot) {
            $compared_stmt = $compared_stmt->expr;
        }

        // what a comparison asserts of its operands is checked where they are reconciled
        if (BinaryOpAnalyzer::isComparison($compared_stmt)) {
            return;
        }

        $type = $statements_analyzer->node_data->getType($stmt);

        if ($type === null) {
            return;
        }

        $is_always_falsy = $type->isAlwaysFalsy();

        if (!$is_always_falsy && !$type->isAlwaysTruthy()) {
            if (!$stmt instanceof PhpParser\Node\Expr\BooleanNot) {
                ExpressionAnalyzer::checkRiskyTruthyFalsyComparison($type, $statements_analyzer, $stmt, $context);
            }

            return;
        }

        if (!$is_always_falsy && $stmt instanceof PhpParser\Node\Expr\Assign && !$emit_redundant_with_assignation) {
            return;
        }

        $message = 'Operand of type ' . $type->getId() . ' is always ' . ($is_always_falsy ? 'falsy' : 'truthy');
        $dupe_key = $type->getId() . ' falsy';
        $reported_stmt = $stmt;

        // the negation of a variable is reported as Reconciler reports it, which makes it the same issue
        if ($stmt instanceof PhpParser\Node\Expr\BooleanNot
            && ($operand_type = $statements_analyzer->node_data->getType($compared_stmt)) !== null
            && ($operand_id = ExpressionIdentifier::getExtendedVarId(
                $compared_stmt,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            )) !== null
        ) {
            $message = ($type->from_docblock ? 'Docblock-defined type ' : 'Type ') . $operand_type->getId()
                . ' for '
                . CoalesceAnalyzer::getDisplayName(
                    $operand_id,
                    new CodeLocation($statements_analyzer, $compared_stmt),
                )
                . ' is ' . ($operand_type->isAlwaysFalsy() ? 'always' : 'never') . ' falsy';
            $dupe_key = $operand_type->getId() . ' falsy';

            if ($report_negation_at_operand) {
                $reported_stmt = $stmt->expr;
            }
        }

        $location = new CodeLocation($statements_analyzer, $reported_stmt);

        IssueBuffer::maybeAdd(
            ConditionIssueFactory::create(!$is_always_falsy, $type->from_docblock, $message, $location, $dupe_key),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * @param list<PhpParser\Node\Expr\Assign|PhpParser\Node\Expr\AssignOp\Coalesce> $assignments
     * @return array<string, array<int, Union>> the type of each assignment, by variable and by the id of its node
     */
    private static function getAssignedTypesByVarId(
        StatementsAnalyzer $statements_analyzer,
        array $assignments,
        ?string $self,
    ): array {
        $assigns_by_var_id = [];

        foreach ($assignments as $assign) {
            $var_id = ExpressionIdentifier::getExtendedVarId($assign->var, $self, $statements_analyzer);
            $type = $statements_analyzer->node_data->getType($assign);

            if ($var_id !== null && $type !== null) {
                $assigns_by_var_id[$var_id][spl_object_id($assign)] = $type;
            }
        }

        return $assigns_by_var_id;
    }

    /**
     * Whether something else than the assignments writes the variable or an item of it: a call it is passed to by
     * reference, a destructuring, `++`...
     *
     * @param list<PhpParser\Node\Expr\Assign|PhpParser\Node\Expr\AssignOp\Coalesce> $assignments
     */
    private static function isWrittenOtherwise(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $cond,
        string $var_id,
        array $assignments,
        ?string $self,
    ): bool {
        $assigned_exprs = array_map(
            static fn(PhpParser\Node\Expr\Assign|PhpParser\Node\Expr\AssignOp\Coalesce $assign): PhpParser\Node\Expr
                => $assign->var,
            $assignments,
        );

        foreach (FormulaGenerator::getWrittenExprs([$cond], false, $statements_analyzer->node_data) as $written) {
            $written_id = is_string($written)
                ? $written
                : ExpressionIdentifier::getExtendedVarId($written, $self, $statements_analyzer);

            if ($written_id !== null
                && ($written_id === $var_id
                    ? !in_array($written, $assigned_exprs, true)
                    : (str_starts_with($written_id, $var_id . '[') || BranchWrites::isItemOf($var_id, $written_id)))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The type a variable the condition may assign has where the condition has a result: the earlier type where
     * the assignment is skipped, the assigned type where it runs and nothing after it tests the variable, the part
     * the condition needs where it tests the assignment itself.
     *
     * @param array<string, array{int, ?Assertion}> $states those of the result, see getAssignmentStates()
     * @param array<int, Union> $assigned_types the type of each assignment, by the id of its node
     * @return ?Union null when the paths can't be told
     */
    private static function getTypeAfterStates(
        StatementsAnalyzer $statements_analyzer,
        array $states,
        ?Union $earlier_type,
        array $assigned_types,
        bool $inside_loop,
    ): ?Union {
        $types = [];

        foreach ($states as $state => [$assign_id, $assertion]) {
            $type = $state === 'earlier' ? $earlier_type : $assigned_types[$assign_id] ?? null;

            if ($type === null) {
                return null;
            }

            if ($assertion !== null) {
                $type = AssertionReconciler::reconcile($assertion, $type, null, $statements_analyzer, $inside_loop, []);

                if ($type->isNever()) {
                    continue;
                }
            }

            $types[] = $type;
        }

        return $types === [] ? null : Type::combineUnionTypeArray($types, $statements_analyzer->codebase);
    }

    /**
     * What the variable is after the expression, where it is true and where it is false: `earlier` when it is not
     * assigned yet, else the id of the assignment that gave it its value and what is known of that value.
     *
     * @param array<string, array{int, ?Assertion}> $incoming
     * @return array{array<string, array{int, ?Assertion}>, array<string, array{int, ?Assertion}>}
     */
    private static function getAssignmentStates(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        string $var_id,
        ?string $self,
        array $incoming,
    ): array {
        // the value of `$a ??= $b` is the value `$a` has afterwards, like that of `$a = $b`
        if (($expr instanceof PhpParser\Node\Expr\Assign || $expr instanceof PhpParser\Node\Expr\AssignOp\Coalesce)
            && ExpressionIdentifier::getExtendedVarId($expr->var, $self, $statements_analyzer) === $var_id
        ) {
            $assign_id = spl_object_id($expr);

            return [
                ["truthy#$assign_id" => [$assign_id, new Truthy()]],
                ["falsy#$assign_id" => [$assign_id, new Falsy()]],
            ];
        }

        $assign = $expr instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
                ? FormulaGenerator::getOperandComparedWithNull($expr)
                : null;

        if (($assign instanceof PhpParser\Node\Expr\Assign || $assign instanceof PhpParser\Node\Expr\AssignOp\Coalesce)
            && ExpressionIdentifier::getExtendedVarId($assign->var, $self, $statements_analyzer) === $var_id
        ) {
            $assign_id = spl_object_id($assign);
            $null = ["null#$assign_id" => [$assign_id, new IsType(new TNull())]];
            $not_null = ["not-null#$assign_id" => [$assign_id, new IsNotType(new TNull())]];

            return $expr instanceof PhpParser\Node\Expr\BinaryOp\Identical ? [$null, $not_null] : [$not_null, $null];
        }

        /**
         * @param array<string, array{int, ?Assertion}> $states
         * @return array{array<string, array{int, ?Assertion}>, array<string, array{int, ?Assertion}>}
         */
        $states_of = static fn(PhpParser\Node\Expr $operand, array $states): array => self::getAssignmentStates(
            $statements_analyzer,
            $operand,
            $var_id,
            $self,
            $states,
        );

        if ($expr instanceof PhpParser\Node\Expr\BooleanNot) {
            [$true_states, $false_states] = $states_of($expr->expr, $incoming);

            return [$false_states, $true_states];
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
        ) {
            [$left_true, $left_false] = $states_of($expr->left, $incoming);
            [$right_true, $right_false] = $states_of($expr->right, $left_true);

            return [$right_true, $left_false + $right_false];
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            [$left_true, $left_false] = $states_of($expr->left, $incoming);
            [$right_true, $right_false] = $states_of($expr->right, $left_false);

            return [$left_true + $right_true, $right_false];
        }

        if ($expr instanceof PhpParser\Node\Expr\Ternary) {
            [$cond_true, $cond_false] = $states_of($expr->cond, $incoming);

            // `$a ?: $b` is the value of `$a` where that is truthy
            [$if_true, $if_false] = $expr->if !== null ? $states_of($expr->if, $cond_true) : [$cond_true, []];
            [$else_true, $else_false] = $states_of($expr->else, $cond_false);

            return [$if_true + $else_true, $if_false + $else_false];
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\Coalesce) {
            [$left_true, $left_false] = $states_of($expr->left, $incoming);
            // the right operand only runs where the left one is null
            [$right_true, $right_false] = $states_of($expr->right, $left_false + $left_true);

            return [$left_true + $right_true, $left_false + $right_false];
        }

        // any other expression: an assignment in a part it may skip (a nested ternary, `&&`, `??`, `match`, `?->`)
        // leaves the incoming states possible
        $full_states = [];
        $unconditional_assignments = null;

        foreach (self::getAssignmentsInCondition($expr) as $assign) {
            if (ExpressionIdentifier::getExtendedVarId($assign->var, $self, $statements_analyzer) === $var_id) {
                $assign_id = spl_object_id($assign);
                $full_states["full#$assign_id"] = [$assign_id, null];
                $unconditional_assignments ??= self::getAssignmentsInCondition($expr, true);

                if (!in_array($assign, $unconditional_assignments, true)
                    && !self::isOverwrittenByAnUnconditionalAssignment(
                        $statements_analyzer,
                        $assign,
                        $unconditional_assignments,
                        $var_id,
                        $self,
                    )
                ) {
                    $full_states += $incoming;
                }
            }
        }

        if ($full_states !== []) {
            return [$full_states, $full_states];
        }

        return [$incoming, $incoming];
    }

    /**
     * Whether an assignment that may be skipped is in the value of an assignment of the same variable that always runs
     * (`$a = match (...) { f($a = 1) => ... }`): the value of the outer one is what the variable is after both
     *
     * @param list<PhpParser\Node\Expr\Assign|PhpParser\Node\Expr\AssignOp\Coalesce> $unconditional_assignments
     */
    private static function isOverwrittenByAnUnconditionalAssignment(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Assign|PhpParser\Node\Expr\AssignOp\Coalesce $assign,
        array $unconditional_assignments,
        string $var_id,
        ?string $self,
    ): bool {
        foreach ($unconditional_assignments as $outer) {
            if ($outer !== $assign
                && ExpressionIdentifier::getExtendedVarId($outer->var, $self, $statements_analyzer) === $var_id
                && (new PhpParser\NodeFinder())->findFirst(
                    $outer->expr,
                    static fn(PhpParser\Node $node): bool => $node === $assign,
                ) !== null
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param bool $only_unconditional leave out assignments in a part of the expression that may not run
     * @return list<PhpParser\Node\Expr\Assign|PhpParser\Node\Expr\AssignOp\Coalesce>
     */
    private static function getAssignmentsInCondition(
        PhpParser\Node\Expr $cond,
        bool $only_unconditional = false,
    ): array {
        $assignments = [];
        self::addAssignmentsInCondition($cond, $only_unconditional, $assignments);

        return $assignments;
    }

    /**
     * @param list<PhpParser\Node\Expr\Assign|PhpParser\Node\Expr\AssignOp\Coalesce> $assignments
     * @param-out list<PhpParser\Node\Expr\Assign|PhpParser\Node\Expr\AssignOp\Coalesce> $assignments
     */
    private static function addAssignmentsInCondition(
        PhpParser\Node $node,
        bool $only_unconditional,
        array &$assignments,
    ): void {
        // most nodes: they assign nothing and hold no other node
        if (($node instanceof PhpParser\Node\Expr\Variable && is_string($node->name))
            || $node instanceof PhpParser\Node\Name
            || $node instanceof PhpParser\Node\Identifier
        ) {
            return;
        }

        if ($node instanceof PhpParser\Node\Expr\Closure
            || $node instanceof PhpParser\Node\Expr\ArrowFunction
            || $node instanceof PhpParser\Node\Stmt\ClassLike
        ) {
            return;
        }

        // `$a ??= $b` always gives `$a` its value, but its right operand may not run
        if ($node instanceof PhpParser\Node\Expr\AssignOp\Coalesce) {
            $assignments[] = $node;
        }

        if ($only_unconditional) {
            $first_operand = match (true) {
                $node instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd,
                $node instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr,
                $node instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd,
                $node instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr,
                $node instanceof PhpParser\Node\Expr\BinaryOp\Coalesce => $node->left,
                $node instanceof PhpParser\Node\Expr\Ternary,
                $node instanceof PhpParser\Node\Expr\Match_ => $node->cond,
                $node instanceof PhpParser\Node\Expr\AssignOp\Coalesce,
                $node instanceof PhpParser\Node\Expr\NullsafePropertyFetch,
                $node instanceof PhpParser\Node\Expr\NullsafeMethodCall => $node->var,
                default => null,
            };

            // the other operands may not run
            if ($first_operand !== null) {
                self::addAssignmentsInCondition($first_operand, true, $assignments);

                return;
            }
        }

        if ($node instanceof PhpParser\Node\Expr\Assign) {
            $assignments[] = $node;
        }

        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed $sub_node */
            $sub_node = $node->{$name};

            if ($sub_node instanceof PhpParser\Node) {
                self::addAssignmentsInCondition($sub_node, $only_unconditional, $assignments);
            } elseif (is_array($sub_node)) {
                /** @var mixed $item */
                foreach ($sub_node as $item) {
                    if ($item instanceof PhpParser\Node) {
                        self::addAssignmentsInCondition($item, $only_unconditional, $assignments);
                    }
                }
            }
        }
    }
}
