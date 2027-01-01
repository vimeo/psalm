<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Exception\ComplicatedExpressionException;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\AlgebraAnalyzer;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\IntMaskComparisonAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\TimingComparisonAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\Perf;
use Psalm\Internal\PhpVisitor\ConditionCloningVisitor;
use Psalm\Internal\Scope\CaseScope;
use Psalm\Internal\Scope\SwitchScope;
use Psalm\Internal\Type\AtomicKind;
use Psalm\Issue\ContinueOutsideLoop;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\ParadoxicalCondition;
use Psalm\Issue\RedundantCondition;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualBooleanOr;
use Psalm\Node\Expr\BinaryOp\VirtualEqual;
use Psalm\Node\Expr\BinaryOp\VirtualIdentical;
use Psalm\Node\Expr\VirtualArray;
use Psalm\Node\Expr\VirtualConstFetch;
use Psalm\Node\Expr\VirtualFuncCall;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\Name\VirtualFullyQualified;
use Psalm\Node\Scalar\VirtualInt;
use Psalm\Node\Stmt\VirtualElseIf;
use Psalm\Node\Stmt\VirtualIf;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualArrayItem;
use Psalm\Type;
use Psalm\Type\Atomic\DependentType;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TDependentGetDebugType;
use Psalm\Type\Atomic\TDependentGetType;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Reconciler;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_filter;
use function array_intersect;
use function array_intersect_key;
use function array_key_first;
use function array_map;
use function array_pop;
use function array_reverse;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function is_string;
use function preg_match;
use function reset;
use function spl_object_id;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;
use function var_export;

use const ARRAY_FILTER_USE_KEY;

/**
 * @internal
 */
final class SwitchCaseAnalyzer
{
    /**
     * @param array<string> $case_actions
     * @param non-falsy-string|null $switch_var_id
     * @return null|false
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Switch_ $stmt,
        ?string $switch_var_id,
        PhpParser\Node\Stmt\Case_ $case,
        Context $context,
        Context $original_context,
        string $case_exit_type,
        array $case_actions,
        bool $falls_through,
        SwitchScope $switch_scope,
    ): ?bool {
        self::checkCaseSeparator($statements_analyzer, $case);

        $case_context = clone $switch_scope->entry_context;

        if ($statements_analyzer->codebase->alter_code && $case_context->branch_point === null) {
            $case_context->branch_point = (int) $stmt->getAttribute('startFilePos');
        }

        $case_scope = new CaseScope($original_context->finally_scope, $original_context->case_scope);
        $case_context->case_scope = $case_scope;

        // what the earlier cases said of a variable this case condition assigns is not true of the new value
        if ($case->cond) {
            $switch_scope->negated_clauses = FormulaGenerator::withoutClausesOfVarsAssignedIn(
                $switch_scope->negated_clauses,
                $case->cond,
                $context->self,
                $statements_analyzer->node_data,
            );

            $switch_scope->fall_through_negated_clauses = FormulaGenerator::withoutClausesOfVarsAssignedIn(
                $switch_scope->fall_through_negated_clauses,
                $case->cond,
                $context->self,
                $statements_analyzer->node_data,
            );

            // they all test the same variable
            if ($switch_scope->switch_var_negations
                && !FormulaGenerator::withoutClausesOfVarsAssignedIn(
                    [reset($switch_scope->switch_var_negations)],
                    $case->cond,
                    $context->self,
                    $statements_analyzer->node_data,
                )
            ) {
                $switch_scope->switch_var_negations = [];
                $switch_scope->narrowed_by_switch_var_negations = null;
                $switch_scope->narrowed_switch_var_negation_count = 0;
            }
        }

        $entry_negations = self::getEntryNegations($switch_scope, $switch_var_id, $case);

        $entry_formula = $entry_negations
            ? Algebra::simplifyCNF([...$switch_scope->entry_context->clauses, ...$entry_negations])
            : $switch_scope->entry_context->clauses;

        self::applyEntryContext(
            $statements_analyzer,
            $switch_scope,
            $case_context,
            $case->cond !== null,
            $entry_negations ? $entry_formula : [],
        );

        $case_equality_expr = null;
        $vars_before_cond = $case_context->vars_in_scope;

        // a call is compared through a temporary variable holding its value
        $switch_condition = $switch_var_id !== null && str_starts_with($switch_var_id, '$__tmp_switch__')
            ? new VirtualVariable(substr($switch_var_id, 1), $stmt->cond->getAttributes())
            : ExpressionIdentifier::getVariableHoldingValue($stmt->cond);

        $context_before_cond = $switch_scope->fall_through_if?->stmts === []
            && AssertionFinder::isBoolLiteral($switch_condition, true)
                ? clone $case_context
                : null;

        if ($case->cond) {
            if (!self::analyzeCaseCondition(
                $statements_analyzer,
                $switch_scope,
                $stmt->cond,
                $case,
                $case_context,
                $entry_formula,
                $falls_through,
            )) {
                return false;
            }

            self::addVarsChangedByCondition(
                $statements_analyzer,
                $switch_scope,
                $case->cond,
                $context,
                $original_context,
                $case_context,
                $vars_before_cond,
            );

            TimingComparisonAnalyzer::analyzeComparison(
                $statements_analyzer,
                $case->cond,
                'case',
                $stmt->cond,
                $case->cond,
            );

            [$switch_condition, $case_equality_expr] = self::getCaseComparison(
                $statements_analyzer,
                $stmt,
                $switch_var_id,
                $switch_condition,
                $case->cond,
                $context,
                $case_context,
            );
        }

        [$label_key, $repeats_fall_through_label] = $case->cond && $case_equality_expr !== $case->cond
            ? self::checkLabelIsNew($statements_analyzer, $case->cond, $switch_scope)
            : [null, false];

        $fall_through_if = $switch_scope->fall_through_if;
        $case_stmts = $fall_through_if ? [$fall_through_if, ...$case->stmts] : $case->stmts;

        if ($falls_through) {
            if ($label_key !== null) {
                $switch_scope->fall_through_labels[$label_key] = true;
            }

            self::addFallThroughCase(
                $statements_analyzer,
                $switch_scope,
                $case,
                $case_equality_expr,
                $repeats_fall_through_label,
                $context,
            );

            return null;
        }

        $last_label_expr = $case_equality_expr;

        if ($repeats_fall_through_label) {
            $case_equality_expr = $switch_scope->leftover_case_equality_expr;

            // the statements of the cases falling through to this one run whenever it does
            if ($fall_through_if) {
                $case_stmts = [...$fall_through_if->stmts, ...$case->stmts];
                $fall_through_if = null;
            }
        } elseif ($switch_scope->leftover_case_equality_expr) {
            $case_equality_expr ??= self::getDefaultCaseCondition($case);
            $case_equality_expr = new VirtualBooleanOr(
                $switch_scope->leftover_case_equality_expr,
                $case_equality_expr,
                $case_equality_expr->getAttributes(),
            );
        }

        if ($case_equality_expr) {
            $case_equality_expr = self::simplifyCaseCondition(
                $statements_analyzer,
                $case_equality_expr,
                $switch_condition,
                $context,
                $case_context,
            );
        }

        $case_context->break_types[] = 'switch';

        $switch_scope->fall_through_if = null;
        $switch_scope->leftover_case_equality_expr = null;
        $switch_scope->fall_through_labels = [];
        $switch_scope->fall_through_negated_clauses = [];

        self::addCaseClauses(
            $statements_analyzer,
            $stmt,
            $case,
            $case_context,
            $context,
            $switch_scope,
            $switch_var_id,
            $entry_formula,
            $case_equality_expr,
        );

        self::attachFallThroughRestoreVars($fall_through_if, $switch_scope, $original_context);

        // read before the body, which may assign the variable
        $is_impossible_default = !$case->cond
            && $switch_var_id !== null
            && ($case_context->vars_in_scope[$switch_var_id] ?? null)?->isNever() === true;

        if ($fall_through_if) {
            $case_stmts = self::simplifyFallThroughIf(
                $statements_analyzer,
                $case_stmts,
                $fall_through_if,
                $last_label_expr,
                $switch_condition,
                $switch_var_id,
                $case_context,
                $switch_scope,
                $context_before_cond,
                $entry_formula,
            );
        }

        return self::analyzeCaseStatements(
            $statements_analyzer,
            $is_impossible_default,
            $case,
            $case_stmts,
            $context,
            $case_context,
            $original_context,
            $case_exit_type,
            $case_actions,
            $switch_scope,
            $case_scope,
        );
    }

    /**
     * @param array<PhpParser\Node\Stmt> $case_stmts
     * @return null|false
     */
    private static function analyzeCaseStatements(
        StatementsAnalyzer $statements_analyzer,
        bool $is_impossible_default,
        PhpParser\Node\Stmt\Case_ $case,
        array $case_stmts,
        Context $context,
        Context $case_context,
        Context $original_context,
        string $case_exit_type,
        array $case_actions,
        SwitchScope $switch_scope,
        CaseScope $case_scope,
    ): ?bool {
        $statements_analyzer->analyze($case_stmts, $case_context);

        if ($context->collect_exceptions && !$is_impossible_default) {
            $context->mergeExceptions($case_context);
        }

        if ($case_context->isUnreachableForThis()) {
            $case_exit_type = 'return_throw';
            $case_context->has_returned = true;
        } elseif ($case_context->has_returned && ($case_exit_type === 'break' || $case_exit_type === 'hybrid')) {
            // only the analysis tells that a call never returns, or that a loop never ends
            $analysed_case_actions = SwitchAnalyzer::getCaseActions($statements_analyzer, $case, $context, true);

            if (ScopeAnalyzer::leavesScope($analysed_case_actions)) {
                $case_actions = $analysed_case_actions;
                $case_exit_type = SwitchAnalyzer::getExitType($case_actions, $case_exit_type);
            }
        }

        foreach ($case_scope->references_in_scope_at_breaks as $references_in_scope_at_break) {
            $context->detachReferencesReboundWhere($references_in_scope_at_break, $statements_analyzer, $case->stmts);
        }

        // a case whose end is unreachable (return/throw, possibly in a following case it falls through to)
        // but that leaves the switch through `break` statements contributes the variables of its `break`s
        $ends_unless_breaking = $case_context->has_returned
            && $case_scope->break_vars !== null
            && ($case_scope->has_nested_statement_leaving_it
                || ($case_actions !== [ScopeAnalyzer::ACTION_LEAVE_SWITCH]
                    && ($case_exit_type !== 'break' || array_intersect(
                        [ScopeAnalyzer::ACTION_END, ScopeAnalyzer::ACTION_BREAK, ScopeAnalyzer::ACTION_CONTINUE],
                        $case_actions,
                    ))));

        if ($case_exit_type !== 'return_throw') {
            $paths = $ends_unless_breaking ? [] : [[$case_context->parent_remove_vars, $case_context->vars_in_scope]];

            if ($case_scope->break_vars !== null) {
                $paths[] = [$case_scope->parent_remove_vars_at_breaks, $case_scope->break_vars];
            }

            $context->releaseKeysReleasedOn($case_context->list_key_bound_lists, $paths);
        }

        // a case left only through its breaks forgets what they changed, not what its unreachable end did
        if ($ends_unless_breaking) {
            $context->removeClausesOfVarsChangedWith($case_scope->parent_remove_vars_at_breaks);
            // the bindings made before its breaks
            $context->keepReferencesPossiblyBoundIn($case_context);
        } elseif ($case_exit_type !== 'return_throw') {
            $context->removeClausesOfVarsChangedIn($case_context);
        }

        self::forgetVarsChangedIn(
            $case_context,
            $original_context,
            $case_scope,
            $switch_scope,
            !$case_context->has_returned && ($case_exit_type === 'break' || $case_exit_type === 'hybrid'),
        );

        if ($case_exit_type !== 'return_throw' && !$ends_unless_breaking) {
            if ($case_exit_type !== 'continue') {
                $context->detachReferencesReboundWhere(
                    $case_context->references_in_scope,
                    $statements_analyzer,
                    $case->stmts,
                );
            }

            if (self::handleNonReturningCase(
                $statements_analyzer,
                $is_impossible_default,
                $case,
                $case_stmts,
                $context,
                $case_context,
                $original_context,
                $case_exit_type,
                $switch_scope,
            ) === false) {
                return false;
            }
        }

        if ($case_scope->null_array_offsets_read_at_breaks !== null) {
            $switch_scope->addWayOut(
                $case_scope->null_array_offsets_read_at_breaks,
                $case_scope->mixed_assignment_offsets_at_breaks,
            );
        }

        if ($case_scope->released_references_at_breaks !== null) {
            $switch_scope->keepReleasedReferences($case_scope->released_references_at_breaks);
        }

        self::addBreakVars(
            $context,
            $case_context,
            $original_context,
            new BranchWrites($case_stmts, $statements_analyzer),
            $case_scope,
            $switch_scope,
            $case_exit_type,
            $ends_unless_breaking,
        );

        return null;
    }

    /**
     * Sets the clauses known inside the case, and adds its negation to those of the cases after it
     *
     * @param list<Clause> $entry_formula
     * @param non-falsy-string|null $switch_var_id
     */
    private static function addCaseClauses(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Switch_ $stmt,
        PhpParser\Node\Stmt\Case_ $case,
        Context $case_context,
        Context $context,
        SwitchScope $switch_scope,
        ?string $switch_var_id,
        array $entry_formula,
        ?PhpParser\Node\Expr $case_equality_expr,
    ): void {
        $case_clauses = $case_equality_expr
            ? self::getConditionClauses($statements_analyzer, $case_equality_expr, $context)
            : [];

        $entry_formula = self::addMissingClauses(
            $entry_formula,
            self::getSwitchVarNegationsSimplifying($switch_scope, $switch_var_id, $case_clauses),
        );

        // what the earlier conditions said of a variable the case assigns is not true of the new value
        $entry_clauses = FormulaGenerator::withoutClausesOfVarsAssignedIn(
            $entry_formula,
            $case_equality_expr,
            $context->self,
            $statements_analyzer->node_data,
        );

        if ($case_clauses && $case->cond) {
            // this will see whether any of the clauses in set A conflict with the clauses in set B
            if ($case_equality_expr === $case->cond
                || !self::isOnlyValueLeft($switch_scope, $switch_var_id, $case_clauses)
            ) {
                AlgebraAnalyzer::checkForParadox(
                    $entry_clauses,
                    $case_clauses,
                    $statements_analyzer,
                    $case->cond,
                    [],
                    $case_equality_expr === $case->cond,
                );
            }

            if (count($entry_clauses) + count($case_clauses) < 50) {
                $case_context->clauses = Algebra::simplifyCNF([...$entry_clauses, ...$case_clauses]);
            } else {
                Perf\Collector::cap('switch.too_many_case_clauses');
                $case_context->clauses = [...$entry_clauses, ...$case_clauses];
            }
        } else {
            $case_context->clauses = $entry_clauses;
        }

        self::reconcileCaseClauses($statements_analyzer, $stmt, $case, $case_context, $context, $switch_var_id);

        // a body where the variable is not one of a few values can still test it against the earlier labels
        if ($case->cond
            && $switch_var_id !== null
            && $switch_scope->switch_var_negations
            && !self::isFewValues($case_context->vars_in_scope[$switch_var_id] ?? null)
        ) {
            $case_context->clauses = self::addMissingClauses(
                $case_context->clauses,
                FormulaGenerator::withoutClausesOfVarsAssignedIn(
                    array_values($switch_scope->switch_var_negations),
                    $case_equality_expr,
                    $context->self,
                    $statements_analyzer->node_data,
                ),
            );
        }

        if ($case_clauses && $case_equality_expr) {
            foreach (self::getNegatedClauses(
                $statements_analyzer,
                $case_clauses,
                $case_equality_expr,
                $context,
            ) as $clause) {
                if ($switch_var_id !== null
                    && $clause->reconcilable
                    && !$clause->wedge
                    && count($clause->possibilities) === 1
                    && isset($clause->possibilities[$switch_var_id])
                    && count($clause->possibilities[$switch_var_id]) === 1
                ) {
                    $switch_scope->switch_var_negations[array_key_first($clause->possibilities[$switch_var_id])]
                        = $clause;
                } else {
                    $switch_scope->negated_clauses[] = $clause;
                }
            }
        }
    }

    /**
     * @return list<Clause>
     */
    private static function getConditionClauses(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $condition,
        Context $context,
    ): array {
        $condition_id = spl_object_id($condition);

        return FormulaGenerator::getFormula(
            $condition_id,
            $condition_id,
            $condition,
            $context->self,
            $statements_analyzer,
            $statements_analyzer->codebase,
            false,
            false,
        );
    }

    /**
     * The negation of $clauses, those of $condition, empty when it is too complicated
     *
     * @param list<Clause> $clauses
     * @return list<Clause>
     */
    private static function getNegatedClauses(
        StatementsAnalyzer $statements_analyzer,
        array $clauses,
        PhpParser\Node\Expr $condition,
        Context $context,
    ): array {
        try {
            return FormulaGenerator::getNegatedFormula(
                $clauses,
                $condition,
                spl_object_id($condition),
                $context->self,
                $statements_analyzer,
                $statements_analyzer->codebase,
                true,
            );
        } catch (ComplicatedExpressionException) {
            return [];
        }
    }

    /**
     * @param list<Clause> $clauses
     * @param list<Clause> $added_clauses
     * @return list<Clause>
     * @psalm-pure
     */
    private static function addMissingClauses(array $clauses, array $added_clauses): array
    {
        if ($added_clauses === []) {
            return $clauses;
        }

        $clause_hashes = [];

        foreach ($clauses as $clause) {
            $clause_hashes[$clause->hash] = true;
        }

        foreach ($added_clauses as $clause) {
            if (!isset($clause_hashes[$clause->hash])) {
                $clauses[] = $clause;
            }
        }

        return $clauses;
    }

    /**
     * Whether the earlier labels leave the switch variable nothing but the label with these clauses, like
     * `case false` after `case true`: the case is needed, although the negation of the other label says the same
     *
     * @param list<Clause> $case_clauses
     * @psalm-capabilities read-props
     */
    private static function isOnlyValueLeft(
        SwitchScope $switch_scope,
        ?string $switch_var_id,
        array $case_clauses,
    ): bool {
        if ($switch_var_id === null
            || count($case_clauses) !== 1
            || count($case_clauses[0]->possibilities) !== 1
            || count($case_clauses[0]->possibilities[$switch_var_id] ?? []) !== 1
        ) {
            return false;
        }

        $assertion = reset($case_clauses[0]->possibilities[$switch_var_id]);

        return isset($switch_scope->switch_var_negations[(string) $assertion])
            // a repeated label contradicts its own negation
            && !isset($switch_scope->switch_var_negations[(string) $assertion->getNegation()]);
    }

    /**
     * @psalm-pure
     */
    private static function isFewValues(?Type\Union $type): bool
    {
        if ($type === null) {
            return false;
        }

        foreach ($type->getAtomicTypes() as $atomic) {
            if (!AtomicKind::isSingleValue($atomic)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The negations of earlier labels that simplify one of the clauses: they repeat or negate a possibility of the
     * switch variable in it
     *
     * @param list<Clause> $clauses
     * @return list<Clause>
     * @psalm-capabilities read-props
     */
    private static function getSwitchVarNegationsSimplifying(
        SwitchScope $switch_scope,
        ?string $switch_var_id,
        array $clauses,
    ): array {
        if ($switch_var_id === null || !$switch_scope->switch_var_negations) {
            return [];
        }

        $negations = [];

        foreach ($clauses as $clause) {
            foreach ($clause->possibilities[$switch_var_id] ?? [] as $key => $assertion) {
                if (isset($switch_scope->switch_var_negations[$key])) {
                    $negations[$key] = $switch_scope->switch_var_negations[$key];
                }

                $negated_key = (string) $assertion->getNegation();

                if (isset($switch_scope->switch_var_negations[$negated_key])) {
                    $negations[$negated_key] = $switch_scope->switch_var_negations[$negated_key];
                }
            }
        }

        return array_values($negations);
    }

    /**
     * The variables and references before the switch, narrowed by the negations of the earlier labels
     *
     * @return array{array<string, Type\Union>, array<string, string>}
     */
    private static function narrowBySwitchVarNegations(
        StatementsAnalyzer $statements_analyzer,
        SwitchScope $switch_scope,
    ): array {
        $entry_context = $switch_scope->entry_context;
        $narrowed = $switch_scope->narrowed_by_switch_var_negations
            ?? [$entry_context->vars_in_scope, $entry_context->references_in_scope];

        $truths = [];

        // each new negation is applied to the variables the earlier ones narrowed
        foreach (array_slice(
            $switch_scope->switch_var_negations,
            $switch_scope->narrowed_switch_var_negation_count,
        ) as $clause) {
            foreach ($clause->possibilities as $var_id => $possibilities) {
                foreach ($possibilities as $assertion) {
                    $truths[$var_id][] = [$assertion];
                }
            }
        }

        if ($truths !== []) {
            $changed_var_ids = [];

            $narrowed = Reconciler::reconcileKeyedTypes(
                $truths,
                [],
                $narrowed[0],
                $narrowed[1],
                $changed_var_ids,
                [],
                $statements_analyzer,
                [],
                $entry_context->inside_loop,
            );
        }

        $switch_scope->narrowed_by_switch_var_negations = $narrowed;
        $switch_scope->narrowed_switch_var_negation_count = count($switch_scope->switch_var_negations);

        // a case must not write through reference slots the next cases start from
        return [$narrowed[1] ? Context::copyVarsInScope($narrowed[0]) : $narrowed[0], $narrowed[1]];
    }

    private static function addFallThroughNegation(
        StatementsAnalyzer $statements_analyzer,
        SwitchScope $switch_scope,
        PhpParser\Node\Expr $case_equality_expr,
        Context $context,
    ): void {
        $negated_clauses = self::getNegatedClauses(
            $statements_analyzer,
            self::getConditionClauses($statements_analyzer, $case_equality_expr, $context),
            $case_equality_expr,
            $context,
        );

        $switch_scope->fall_through_negated_clauses = [
            ...$switch_scope->fall_through_negated_clauses,
            ...FormulaGenerator::withoutClausesOfVarsAssignedIn(
                $negated_clauses,
                $case_equality_expr,
                $context->self,
                $statements_analyzer->node_data,
            ),
        ];
    }

    /**
     * Narrows the case context by what is known where its body runs
     *
     * @param non-falsy-string|null $switch_var_id
     */
    private static function reconcileCaseClauses(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Switch_ $stmt,
        PhpParser\Node\Stmt\Case_ $case,
        Context $case_context,
        Context $context,
        ?string $switch_var_id,
    ): void {
        $reconcilable_if_types = Algebra::getTruthsFromFormula($case_context->clauses);

        // if the if has an || in the conditional, we cannot easily reason about it
        if (!$reconcilable_if_types) {
            return;
        }

        $is_switch_true = $case->cond !== null
            && AssertionFinder::isBoolLiteral($stmt->cond, true);

        $changed_var_ids = [];

        $added_suppressions = array_diff_key(
            [
                'RedundantCondition' => 'RedundantCondition',
                'RedundantConditionGivenDocblockType' => 'RedundantConditionGivenDocblockType',
            ],
            $statements_analyzer->getSuppressedIssues(),
        );

        $statements_analyzer->addSuppressedIssues($added_suppressions);

        [$case_vars_in_scope_reconciled, $case_references_in_scope_reconciled] =
            Reconciler::reconcileKeyedTypes(
                $reconcilable_if_types,
                // the conditions of `switch (true)` are checked like those of an `if`
                $is_switch_true ? $reconcilable_if_types : [],
                $case_context->vars_in_scope,
                $case_context->references_in_scope,
                $changed_var_ids,
                $is_switch_true
                    ? $case_context->cond_referenced_var_ids
                    : ($case->cond && $switch_var_id ? [$switch_var_id => true] : []),
                $statements_analyzer,
                [],
                $case_context->inside_loop,
                new CodeLocation(
                    $statements_analyzer,
                    $case->cond ?? $case,
                    $context->include_location,
                ),
            );

        $statements_analyzer->removeSuppressedIssues($added_suppressions);

        $case_context->vars_in_scope = $case_vars_in_scope_reconciled;
        $case_context->references_in_scope = $case_references_in_scope_reconciled;
        foreach ($reconcilable_if_types as $var_id => $_) {
            $case_context->vars_possibly_in_scope[$var_id] = true;
        }

        if ($changed_var_ids !== []) {
            $case_context->clauses = AlgebraAnalyzer::removeReconciledClauses(
                $case_context->clauses,
                $changed_var_ids,
                $case_context->vars_in_scope,
                $statements_analyzer,
            )[0];
        }
    }

    /**
     * Records a case that falls through: its statements run under its condition or that of a case before it
     */
    private static function addFallThroughCase(
        StatementsAnalyzer $statements_analyzer,
        SwitchScope $switch_scope,
        PhpParser\Node\Stmt\Case_ $case,
        ?PhpParser\Node\Expr $case_equality_expr,
        bool $repeats_label,
        Context $context,
    ): void {
        if ($case_equality_expr && !$repeats_label) {
            self::addFallThroughNegation($statements_analyzer, $switch_scope, $case_equality_expr, $context);
        }

        $case_equality_expr ??= self::getDefaultCaseCondition($case);
        $group_equality_expr = $switch_scope->leftover_case_equality_expr;

        if (!$group_equality_expr) {
            $group_equality_expr = $case_equality_expr;
        } elseif (!$repeats_label) {
            $group_equality_expr = new VirtualBooleanOr(
                $group_equality_expr,
                $case_equality_expr,
                $case->cond ? $case->cond->getAttributes() : $case->getAttributes(),
            );
        }

        $switch_scope->leftover_case_equality_expr = $group_equality_expr;

        $fall_through_if = $switch_scope->fall_through_if;

        // the label of an empty case joins those before it, unless they have statements that it does not run
        if (!$case->stmts
            && $fall_through_if
            && ($repeats_label || !self::hasOwnStatements($fall_through_if))
        ) {
            $fall_through_if->cond = $group_equality_expr;

            return;
        }

        $switch_scope->fall_through_if = new VirtualIf(
            $group_equality_expr,
            ['stmts' => $fall_through_if ? [$fall_through_if, ...$case->stmts] : $case->stmts],
            [
                ...$case->getAttributes(),
                'switchFallthrough' => true,
                'switchFallthroughCondVars' => $switch_scope->cond_vars_in_scope,
            ],
        );
    }

    /**
     * Whether the case the statement was made for has statements, besides those of the cases falling through to it
     *
     * @psalm-capabilities read-props
     */
    private static function hasOwnStatements(VirtualIf $fall_through_if): bool
    {
        return count($fall_through_if->stmts) > (self::getInnerFallThroughIf($fall_through_if->stmts) ? 1 : 0);
    }

    /**
     * The conditional statements of the earlier cases falling through, which come first
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @psalm-pure
     */
    private static function getInnerFallThroughIf(array $stmts): ?VirtualIf
    {
        $first_stmt = $stmts[0] ?? null;

        return $first_stmt instanceof VirtualIf && $first_stmt->getAttribute('switchFallthrough') ? $first_stmt : null;
    }

    /**
     * @param list<Clause> $entry_formula
     */
    private static function analyzeCaseCondition(
        StatementsAnalyzer $statements_analyzer,
        SwitchScope $switch_scope,
        PhpParser\Node\Expr $switch_cond,
        PhpParser\Node\Stmt\Case_ $case,
        Context $case_context,
        array $entry_formula,
        bool $falls_through,
    ): bool {
        $cond = $case->cond;
        assert($cond !== null);

        $vars_before_cond = $case_context->vars_in_scope;
        $assigned_var_ids_before_cond = $case_context->assigned_var_ids;
        $vars_narrowed_for_cond = self::narrowForCaseCondition(
            $statements_analyzer,
            $switch_scope,
            $case_context,
            $entry_formula,
        );

        $was_inside_conditional = $case_context->inside_conditional;
        $case_context->inside_conditional = true;

        if (ExpressionAnalyzer::analyze($statements_analyzer, $cond, $case_context) === false) {
            return false;
        }

        $case_context->inside_conditional = $was_inside_conditional;
        $switches_on_true = AssertionFinder::isBoolLiteral($switch_cond, true);

        // Check truthiness before a synthetic if replays this label in the context of the whole group.
        if ($switches_on_true && $falls_through) {
            $case_suppressions = StatementsAnalyzer::getDocblockSuppressions($case);
            $fall_through_if = $switch_scope->fall_through_if;

            // Empty cases that share a virtual if also share its first label's suppressions.
            if (!$case->stmts && $fall_through_if && !self::hasOwnStatements($fall_through_if)) {
                $case_suppressions += StatementsAnalyzer::getDocblockSuppressions($fall_through_if);
            }

            $case_suppressions = array_diff_key($case_suppressions, $statements_analyzer->getSuppressedIssues());
            IssueBuffer::addUnusedDocblockSuppressions(
                $statements_analyzer->codebase,
                $statements_analyzer->getFilePath(),
                $case_suppressions,
            );
            $statements_analyzer->addSuppressedIssues($case_suppressions);

            try {
                IfConditionalAnalyzer::handleParadoxicalCondition(
                    $statements_analyzer,
                    $cond,
                    $case_context,
                    emit_redundant_with_assignation: true,
                    report_negation_at_operand: true,
                );
            } finally {
                $statements_analyzer->removeSuppressedIssues($case_suppressions);
            }
        }

        // the body can also be reached by falling through, where those conditions held
        foreach ($vars_narrowed_for_cond as $var_id => $narrowed_type) {
            if (($case_context->vars_in_scope[$var_id] ?? null) !== $narrowed_type) {
                continue;
            }

            if (isset($vars_before_cond[$var_id])) {
                $case_context->vars_in_scope[$var_id] = $vars_before_cond[$var_id];
            } else {
                unset($case_context->vars_in_scope[$var_id]);
            }
        }

        self::recordCaseConditionAssignments(
            $statements_analyzer,
            $switch_scope,
            $case_context,
            $cond,
            $assigned_var_ids_before_cond,
        );

        // any other switch compares the value of the condition, which may be true where the case doesn't match
        if ($switches_on_true) {
            $switch_scope->cond_types_where_false = IfConditionalAnalyzer::getTypesWhereFalse(
                $statements_analyzer,
                $cond,
                $case_context,
                $vars_before_cond,
            );
        }

        return true;
    }

    /**
     * Applies the negations of the conditions that fell through to the case context
     *
     * @param list<Clause> $entry_formula
     * @return array<string, Type\Union> the variables this changed, with their narrowed types
     */
    private static function narrowForCaseCondition(
        StatementsAnalyzer $statements_analyzer,
        SwitchScope $switch_scope,
        Context $case_context,
        array $entry_formula,
    ): array {
        $fall_through_clauses = $switch_scope->fall_through_negated_clauses;

        if (!$fall_through_clauses || count($fall_through_clauses) + count($entry_formula) >= 50) {
            return [];
        }

        $truths = Algebra::getTruthsFromFormula(Algebra::simplifyCNF([...$entry_formula, ...$fall_through_clauses]));

        if (!$truths) {
            return [];
        }

        $changed_var_ids = [];

        // reconciled on a copy: only the types the condition narrows are copied back, so the reference slots of
        // $case_context->vars_in_scope and the offsets of the narrowed variables stay as they were
        [$narrowed_vars] = Reconciler::reconcileKeyedTypes(
            $truths,
            [],
            $case_context->vars_in_scope,
            $case_context->references_in_scope,
            $changed_var_ids,
            [],
            $statements_analyzer,
            [],
            $case_context->inside_loop,
        );

        $narrowed = [];

        foreach ($narrowed_vars as $var_id => $type) {
            if (($case_context->vars_in_scope[$var_id] ?? null) !== $type) {
                $case_context->vars_in_scope[$var_id] = $type;
                $narrowed[$var_id] = $type;
            }
        }

        return $narrowed;
    }

    /**
     * The `get_class($x)`, `gettype($x)` or `get_debug_type($x)` call a switch over a value of that single dependent
     * type compares its cases with
     *
     * @param array<string, mixed> $attributes
     */
    private static function getDependentTypeCondition(Type\Union $switch_var_type, array $attributes): ?VirtualFuncCall
    {
        $type_statements = [];

        foreach ($switch_var_type->getAtomicTypes() as $type) {
            if ($type instanceof TDependentGetClass) {
                $function_name = 'get_class';
            } elseif ($type instanceof TDependentGetType) {
                $function_name = 'gettype';
            } elseif ($type instanceof TDependentGetDebugType) {
                $function_name = 'get_debug_type';
            } else {
                return null;
            }

            $type_statements[] = new VirtualFuncCall(
                new VirtualFullyQualified([$function_name]),
                [
                    new VirtualArg(
                        new VirtualVariable(substr($type->typeof, 1), $attributes),
                        false,
                        false,
                        $attributes,
                    ),
                ],
                $attributes,
            );
        }

        return count($type_statements) === 1 ? $type_statements[0] : null;
    }

    /**
     * The switch condition as the case $case_cond compares with it (a copy of $switch_condition, or what a condition
     * on the type of a variable depends on), and the comparison
     *
     * @return array{PhpParser\Node\Expr, PhpParser\Node\Expr}
     */
    private static function getCaseComparison(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Switch_ $stmt,
        ?string $switch_var_id,
        PhpParser\Node\Expr $switch_condition,
        PhpParser\Node\Expr $case_cond,
        Context $context,
        Context $case_context,
    ): array {
        $fake_switch_condition = $switch_condition !== $stmt->cond;

        $traverser = new PhpParser\NodeTraverser;
        $traverser->addVisitor(
            new ConditionCloningVisitor(
                $statements_analyzer->node_data,
            ),
        );

        /** @var PhpParser\Node\Expr */
        $switch_condition = $traverser->traverse([$switch_condition])[0];

        // the switch condition itself already reports a redundant `??`
        if ($switch_condition instanceof PhpParser\Node\Expr\BinaryOp\Coalesce) {
            $switch_condition->setAttribute('switchCaseCondition', true);
        }

        if ($switch_condition instanceof PhpParser\Node\Expr\Variable
            && is_string($switch_condition->name)
            && isset($context->vars_in_scope['$' . $switch_condition->name])
        ) {
            $dependent_type_condition = self::getDependentTypeCondition(
                $context->vars_in_scope['$' . $switch_condition->name],
                $stmt->cond->getAttributes(),
            );

            $switch_condition = $dependent_type_condition ?? $switch_condition;
        }

        if ($fake_switch_condition && $switch_var_id !== null) {
            // the offset of an object the condition assigns is only in scope once a case narrowed its declared type
            $switch_condition_type = isset($context->vars_in_scope[$switch_var_id])
                ? $case_context->vars_in_scope[$switch_var_id] ?? null
                : $statements_analyzer->node_data->getType($stmt->cond);

            $statements_analyzer->node_data->setType($switch_condition, $switch_condition_type ?? Type::getMixed());
        }

        if (AssertionFinder::isBoolLiteral($switch_condition, true)) {
            return [$switch_condition, $case_cond];
        }

        return [
            $switch_condition,
            self::getCaseEqualityExpr($statements_analyzer, $case_context, $stmt->cond, $switch_condition, $case_cond),
        ];
    }

    /**
     * The comparison of a case with the switch condition: `===` where `==` compares the same way, `==` otherwise.
     * A `==` between an object and a string calls the `__toString()` of the object, which for the switch is the value
     * of $switch_cond itself, even where $switch_condition is a temporary variable holding it.
     */
    private static function getCaseEqualityExpr(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $switch_cond,
        PhpParser\Node\Expr $switch_condition,
        PhpParser\Node\Expr $case_cond,
    ): VirtualIdentical|VirtualEqual {
        $switch_condition_type = $statements_analyzer->node_data->getType($switch_condition);
        $case_cond_type = $statements_analyzer->node_data->getType($case_cond);

        $is_identical = $switch_condition_type
            && $case_cond_type
            && AssertionFinder::isLooseComparisonStrict(
                $switch_condition_type,
                $case_cond_type,
                $statements_analyzer->codebase->analysis_php_version_id,
            );

        if (!$is_identical && $switch_condition_type && $case_cond_type) {
            BinaryOpAnalyzer::signalImplicitToStringComparison(
                $context,
                $statements_analyzer,
                $switch_cond,
                $case_cond,
                $switch_condition_type,
                $case_cond_type,
                $case_cond,
            );
        }

        $case_equality_expr = $is_identical
            ? new VirtualIdentical($switch_condition, $case_cond, $case_cond->getAttributes())
            : new VirtualEqual($switch_condition, $case_cond, $case_cond->getAttributes());

        IntMaskComparisonAnalyzer::analyzeBinaryOp($statements_analyzer, $case_equality_expr);

        return $case_equality_expr;
    }

    /**
     * Augments the information with data from break statements
     */
    private static function addBreakVars(
        Context $context,
        Context $case_context,
        Context $original_context,
        BranchWrites $case_writes,
        CaseScope $case_scope,
        SwitchScope $switch_scope,
        string $case_exit_type,
        bool $ends_unless_breaking,
    ): void {
        if ($case_scope->break_vars === null) {
            return;
        }

        self::addPossiblyRedefinedVars(
            $switch_scope,
            array_intersect_key($case_scope->break_vars, $context->vars_in_scope),
        );

        foreach ($original_context->vars_in_scope as $var_id => $_) {
            if (!isset($case_scope->break_vars[$var_id]) && ExpressionIdentifier::isPlainVarId($var_id)) {
                self::addPossiblyRedefinedVars($switch_scope, [$var_id => self::getUnsetType()]);
            }
        }

        $switch_scope->new_vars_possibly_in_scope = [
            ...array_diff_key($case_scope->vars_possibly_in_scope_at_breaks, $context->vars_possibly_in_scope),
            ...$switch_scope->new_vars_possibly_in_scope,
        ];

        foreach ($case_scope->break_vars as $var_id => $type) {
            // the end of the case does not know what a nested block that breaks assigned
            if (!isset($context->vars_in_scope[$var_id])
                && (isset($case_context->assigned_var_ids[$var_id]) || $case_writes->mayAssignAsAWhole($var_id))
            ) {
                $switch_scope->partial_new_vars[$var_id] = Type::combineUnionTypes(
                    $type,
                    $switch_scope->partial_new_vars[$var_id] ?? null,
                );
            }
        }

        if ($ends_unless_breaking && $switch_scope->new_vars_in_scope === null) {
            $switch_scope->new_vars_in_scope = array_diff_key($case_scope->break_vars, $context->vars_in_scope);
        } elseif ($switch_scope->new_vars_in_scope !== null) {
            self::keepNewVarsAlsoIn($switch_scope, $ends_unless_breaking
                ? $case_scope->break_vars
                : array_intersect_key($case_scope->break_vars, $case_context->vars_in_scope));
        }

        if ($switch_scope->redefined_vars !== null) {
            foreach ($switch_scope->redefined_vars as $var_id => $type) {
                if (isset($case_scope->break_vars[$var_id])) {
                    $switch_scope->redefined_vars[$var_id] = Type::combineUnionTypes(
                        $case_scope->break_vars[$var_id],
                        $type,
                    );
                } else {
                    unset($switch_scope->redefined_vars[$var_id]);
                }
            }
        } elseif ($case_exit_type === 'return_throw' || $ends_unless_breaking) {
            $switch_scope->redefined_vars = array_intersect_key($case_scope->break_vars, $context->vars_in_scope);
        }
    }

    /**
     * @param array<string, Type\Union> $vars
     */
    private static function addPossiblyRedefinedVars(SwitchScope $switch_scope, array $vars): void
    {
        foreach ($vars as $var_id => $type) {
            if (($switch_scope->settled_types[$var_id] ?? null) === $type) {
                continue;
            }

            $previous_type = $switch_scope->possibly_redefined_vars[$var_id] ?? null;

            if ($previous_type === null) {
                $switch_scope->possibly_redefined_vars[$var_id] = $type;

                continue;
            }

            $combined_type = Type::combineUnionTypes($type, $previous_type);
            $switch_scope->possibly_redefined_vars[$var_id] = $combined_type;

            // combining a type again may still change the result: `(B|C)|B` is not always `B|C` for open array shapes
            if ($combined_type->isSameAs($previous_type)) {
                $switch_scope->settled_types[$var_id] = $type;
            } else {
                unset($switch_scope->settled_types[$var_id]);
            }
        }
    }

    /**
     * Keeps, of the variables every way out of the switch so far defines, those another way out with $vars also does
     *
     * @param array<string, Type\Union> $vars
     */
    private static function keepNewVarsAlsoIn(SwitchScope $switch_scope, array $vars): void
    {
        foreach ($switch_scope->new_vars_in_scope ?? [] as $var_id => $type) {
            if (!isset($vars[$var_id])) {
                unset($switch_scope->new_vars_in_scope[$var_id]);
            } elseif (str_ends_with($var_id, ']')
                && $type->possibly_undefined !== $vars[$var_id]->possibly_undefined
            ) {
                unset($switch_scope->new_vars_in_scope[$var_id]);
                $switch_scope->unknown_offsets[$var_id] = true;
            } else {
                $switch_scope->new_vars_in_scope[$var_id] = Type::combineUnionTypes($vars[$var_id], $type);
            }
        }
    }

    /**
     * What a way out of a case that unset a variable adds to its type after the switch
     *
     * @psalm-pure
     */
    private static function getUnsetType(): Type\Union
    {
        return Type::getNever()->setPossiblyUndefined(true);
    }

    private static function forgetVarsChangedIn(
        Context $case_context,
        Context $original_context,
        CaseScope $case_scope,
        SwitchScope $switch_scope,
        bool $reaches_its_end,
    ): void {
        if ($case_scope->break_vars === null && !$reaches_its_end) {
            return;
        }

        foreach ($original_context->vars_in_scope as $var_id => $type) {
            if ((!str_contains($var_id, '[')
                    && !str_contains($var_id, '->')
                    && !ExpressionIdentifier::isFunctionCallId($var_id))
                || isset($switch_scope->forgotten_vars[$var_id])
            ) {
                continue;
            }

            $break_type = $case_scope->break_vars[$var_id] ?? null;
            $changed_at_breaks = $case_scope->break_vars !== null
                && ($break_type === null || ($break_type->possibly_undefined && !$type->possibly_undefined));

            // what a way out of the case drops counts only when it changed something the variable depends on: a
            // variable of which the case only narrowed the object is kept, as after an if
            if (($changed_at_breaks
                    && IfElseAnalyzer::isForgottenSince(
                        $case_scope->parent_remove_vars_at_breaks,
                        $original_context->parent_remove_vars,
                        $var_id,
                        isset($case_context->vars_possibly_in_scope[$var_id]),
                    ))
                || ($reaches_its_end
                    && !isset($case_context->vars_in_scope[$var_id])
                    && IfElseAnalyzer::isForgottenSince(
                        $case_context->parent_remove_vars,
                        $original_context->parent_remove_vars,
                        $var_id,
                        isset($case_context->vars_possibly_in_scope[$var_id]),
                    ))
            ) {
                $switch_scope->forgotten_vars[$var_id] = true;
            } elseif ($changed_at_breaks && $break_type !== null) {
                // it only became possibly undefined because its object was narrowed
                $case_scope->break_vars[$var_id] = $break_type->setPossiblyUndefined(false, false);
            }
        }
    }

    /**
     * @param array<PhpParser\Node\Stmt> $case_stmts
     */
    private static function handleNonReturningCase(
        StatementsAnalyzer $statements_analyzer,
        bool $is_impossible_default,
        PhpParser\Node\Stmt\Case_ $case,
        array $case_stmts,
        Context $context,
        Context $case_context,
        Context $original_context,
        string $case_exit_type,
        SwitchScope $switch_scope,
    ): ?false {
        $context->mergeConstraintsOfReferencesReboundIn(
            $case_context,
            $case_stmts,
            $statements_analyzer->codebase,
        );
        $context->keepReferencesPossiblyBoundIn($case_context);
        $switch_scope->keepReleasedReferences($case_context->released_references);

        if ($is_impossible_default) {
            IssueBuffer::maybeAdd(
                new ParadoxicalCondition(
                    'All possible case statements have been met, default is impossible here',
                    new CodeLocation($statements_analyzer, $case),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        // if we're leaving this block, add vars to outer for loop scope
        if ($case_exit_type === 'continue' || $case_exit_type === 'leave') {
            if ($case_exit_type === 'continue' && !$context->loop_scope) {
                if (IssueBuffer::accepts(
                    new ContinueOutsideLoop(
                        'Continue called when not in loop',
                        new CodeLocation($statements_analyzer, $case),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                )) {
                    return false;
                }
            }

            // the loop may be left, or go on, with the variables the case defined
            if ($context->loop_scope) {
                $context->loop_scope->vars_possibly_in_scope
                    += array_diff_key($case_context->vars_possibly_in_scope, $context->vars_possibly_in_scope);
            }
        } else {
            $switch_scope->addWayOut(
                $case_context->null_array_offsets_read,
                StatementsAnalyzer::getMixedAssignmentOffsets($case_context),
            );

            $case_redefined_vars = $case_context->getRedefinedVars($original_context->vars_in_scope);

            // a variable the case unset is possibly undefined afterwards
            foreach ($case_context->possibly_assigned_var_ids as $var_id => $_) {
                if (ExpressionIdentifier::isPlainVarId($var_id)
                    && isset($original_context->vars_in_scope[$var_id])
                    && !isset($case_context->vars_in_scope[$var_id])
                ) {
                    $case_redefined_vars[$var_id] = self::getUnsetType();
                }
            }

            self::addPossiblyRedefinedVars($switch_scope, $case_redefined_vars);

            if ($switch_scope->redefined_vars === null) {
                $switch_scope->redefined_vars = $case_redefined_vars;
            } else {
                foreach ($switch_scope->redefined_vars as $var_id => $type) {
                    if (!isset($case_redefined_vars[$var_id])) {
                        unset($switch_scope->redefined_vars[$var_id]);
                    } else {
                        $switch_scope->redefined_vars[$var_id] = Type::combineUnionTypes(
                            $type,
                            $case_redefined_vars[$var_id],
                        );
                    }
                }
            }

            $context_new_vars = array_diff_key($case_context->vars_in_scope, $context->vars_in_scope);

            // the case leaves the switch through its end
            foreach ($context_new_vars as $var_id => $type) {
                if (isset($case_context->assigned_var_ids[$var_id])) {
                    $switch_scope->partial_new_vars[$var_id] = Type::combineUnionTypes(
                        $type,
                        $switch_scope->partial_new_vars[$var_id] ?? null,
                    );
                }
            }

            if ($switch_scope->new_vars_in_scope === null) {
                $switch_scope->new_vars_in_scope = $context_new_vars;
                $switch_scope->new_vars_possibly_in_scope = array_diff_key(
                    $case_context->vars_possibly_in_scope,
                    $context->vars_possibly_in_scope,
                );
            } else {
                self::keepNewVarsAlsoIn($switch_scope, $case_context->vars_in_scope);

                $switch_scope->new_vars_possibly_in_scope = [...array_diff_key(
                    $case_context->vars_possibly_in_scope,
                    $context->vars_possibly_in_scope,
                ), ...$switch_scope->new_vars_possibly_in_scope];
            }

            // a case that jumps out of the loop doesn't go on after the switch: the loop scope keeps what its jumps did
            $context->mergeVariableChecks($case_context);
        }

        return null;
    }

    /**
     * What a value reaching this case is not, as no earlier case took it
     *
     * @return list<Clause>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getEntryNegations(
        SwitchScope $switch_scope,
        ?string $switch_var_id,
        PhpParser\Node\Stmt\Case_ $case,
    ): array {
        if (count($switch_scope->negated_clauses) >= 50) {
            Perf\Collector::cap('switch.too_many_negated_clauses');
            $negations = [];
        } else {
            $negations = $switch_scope->negated_clauses;
        }

        // the default case reconciles all of them, which reports a default no value reaches
        return [
            ...$negations,
            ...($case->cond
                ? self::getSwitchVarNegationsSimplifying(
                    $switch_scope,
                    $switch_var_id,
                    [...$switch_scope->entry_context->clauses, ...$negations],
                )
                : array_values($switch_scope->switch_var_negations)),
        ];
    }

    /**
     * @return array{?string, bool} the key of a literal label, and whether a case falling through to it has the same
     */
    private static function checkLabelIsNew(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $label,
        SwitchScope $switch_scope,
    ): array {
        $label_type = $statements_analyzer->node_data->getType($label);
        $label_atomic_type = $label_type && $label_type->isSingleAtomic() ? $label_type->getSingleAtomic() : null;
        $label_key = $label_atomic_type ? self::getLiteralKey($label_atomic_type) : null;

        // a label repeated among the cases falling through to this one adds nothing to their condition
        if (!$label_atomic_type || $label_key === null || !isset($switch_scope->fall_through_labels[$label_key])) {
            return [$label_key, false];
        }

        IssueBuffer::maybeAdd(
            new RedundantCondition(
                'Case ' . $label_atomic_type->getId() . ' repeats a case that falls through to it',
                new CodeLocation($statements_analyzer, $label),
                'case ' . $label_atomic_type->getId(),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );

        return [$label_key, true];
    }

    /**
     * @param array<PhpParser\Node\Stmt> $case_stmts starting with the statements the earlier cases fall through
     * @param list<Clause> $entry_formula
     * @return array<PhpParser\Node\Stmt>
     */
    private static function simplifyFallThroughIf(
        StatementsAnalyzer $statements_analyzer,
        array $case_stmts,
        VirtualIf $fall_through_if,
        ?PhpParser\Node\Expr $last_label_expr,
        PhpParser\Node\Expr $switch_condition,
        ?string $switch_var_id,
        Context $case_context,
        SwitchScope $switch_scope,
        ?Context $context_before_cond,
        array $entry_formula,
    ): array {
        if (AssertionFinder::isBoolLiteral($switch_condition, true)) {
            // `||` and `elseif` don't give the variables their conditions assign the same types
            if ($context_before_cond === null || $switch_scope->cond_vars_in_scope !== []) {
                // The case labels were already checked before the group narrowed their inputs.
                $current = $fall_through_if;

                do {
                    $current->setAttribute('rechecksSwitchCaseCondition', true);
                } while ($current = self::getInnerFallThroughIf($current->stmts));

                return $case_stmts;
            }

            self::splitFallThroughCondition($fall_through_if);
            self::analyzeSplitFallThroughIf(
                $statements_analyzer,
                $fall_through_if,
                $case_context,
                $context_before_cond,
                $entry_formula,
            );

            return array_slice($case_stmts, 1);
        }

        if ($switch_condition instanceof PhpParser\Node\Expr\BinaryOp\Coalesce) {
            $switch_var_id = self::compareCoalescedVarInFallThroughIfs(
                $statements_analyzer,
                $fall_through_if,
                $last_label_expr,
                $switch_condition,
                $case_context,
            );
        }

        return $last_label_expr instanceof PhpParser\Node\Expr\BinaryOp\Identical
            && $switch_var_id !== null
            && isset($case_context->vars_in_scope[$switch_var_id])
            ? self::simplifyFallThroughStatements(
                $statements_analyzer,
                $case_stmts,
                $fall_through_if,
                $last_label_expr,
                $switch_var_id,
                $case_context->vars_in_scope[$switch_var_id],
            )
            : $case_stmts;
    }

    /**
     * Turns `if ($a || $b || $c) {}` into `if ($a) {} elseif ($b) {} elseif ($c) {}`, which evaluates the same
     * conditions: the clauses of the chain, computed again for each operand, multiply with each `&&` in it
     */
    private static function splitFallThroughCondition(VirtualIf $fall_through_if): void
    {
        $conditions = self::getOredTerms($fall_through_if->cond);

        $fall_through_if->cond = array_pop($conditions);
        $fall_through_if->elseifs = array_map(
            static fn(PhpParser\Node\Expr $condition): VirtualElseIf
                => new VirtualElseIf($condition, [], $condition->getAttributes()),
            array_reverse($conditions),
        );
    }

    /**
     * The context of the case knows that one of the conditions of the group is true: this narrows what the body gets,
     * but makes a part of a condition redundant where the others can't be true. The conditions are checked without it.
     *
     * @param list<Clause> $entry_formula
     */
    private static function analyzeSplitFallThroughIf(
        StatementsAnalyzer $statements_analyzer,
        VirtualIf $fall_through_if,
        Context $case_context,
        Context $context_before_cond,
        array $entry_formula,
    ): void {
        // the context of a `default` isn't narrowed by the earlier cases yet
        self::narrowByClauses($statements_analyzer, $context_before_cond, $entry_formula);
        $context_before_cond->clauses = $entry_formula;
        $statements_analyzer->analyze([$fall_through_if], $context_before_cond);

        // an issue that is dropped doesn't make a suppression used
        $used_suppressions = IssueBuffer::getUsedSuppressions();
        $edits_before = IssueBuffer::startDiscardedRecording();
        $statements_analyzer->analyze([$fall_through_if], $case_context);
        IssueBuffer::stopDiscardedRecording($edits_before);
        IssueBuffer::restoreUsedSuppressions($used_suppressions);
    }

    /**
     * In a group of cases that doesn't hold `D`, `$a ?? D` is always `$a`: the conditions of the statements the cases
     * fall through compare `$a`, as they are analysed where it is known to be set.
     *
     * @return ?string the id of `$a`, null when nothing was changed
     */
    private static function compareCoalescedVarInFallThroughIfs(
        StatementsAnalyzer $statements_analyzer,
        VirtualIf $fall_through_if,
        ?PhpParser\Node\Expr &$last_label_expr,
        PhpParser\Node\Expr\BinaryOp\Coalesce $switch_condition,
        Context $case_context,
    ): ?string {
        $var_id = ExpressionIdentifier::getExtendedVarId($switch_condition->left, null, $statements_analyzer);
        $var_type = $var_id !== null ? $case_context->vars_in_scope[$var_id] ?? null : null;

        // comparing `$a ?? D` reports a group that `$a` can't match
        if ($last_label_expr === null
            || $var_type === null
            || $var_type->possibly_undefined
            || $var_type->isNullable()
            || $var_type->isNever()
            || self::getLabelsOtherThanDefault(
                $statements_analyzer,
                $switch_condition,
                [$last_label_expr, ...self::getOredTerms($fall_through_if->cond)],
            ) === null
        ) {
            return null;
        }

        $last_label_expr = self::compareCoalescedVar($last_label_expr);
        $if = $fall_through_if;

        do {
            $if->cond = self::compareCoalescedVar($if->cond);
        } while ($if = self::getInnerFallThroughIf($if->stmts));

        return $var_id;
    }

    /**
     * Turns the `($a ?? D) === V || ...` condition of a group of cases into `$a === V || ...`
     */
    private static function compareCoalescedVar(PhpParser\Node\Expr $expr): PhpParser\Node\Expr
    {
        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr) {
            return new VirtualBooleanOr(
                self::compareCoalescedVar($expr->left),
                self::compareCoalescedVar($expr->right),
                $expr->getAttributes(),
            );
        }

        return $expr instanceof PhpParser\Node\Expr\BinaryOp\Identical
            && $expr->left instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            ? new VirtualIdentical($expr->left->left, $expr->right, $expr->getAttributes())
            : $expr;
    }

    /**
     * The labels of a group of cases of `$a ?? D`, when `D` and all of them are literals and none is `D`: such a group
     * is only entered with `$a` set
     *
     * @param array<PhpParser\Node\Expr> $terms
     * @return ?array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getLabelsOtherThanDefault(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp\Coalesce $value,
        array $terms,
    ): ?array {
        $default = self::getLiteralLabelKey($statements_analyzer, $value->right);

        if ($default === null
            || !$value->left instanceof PhpParser\Node\Expr\Variable
            || !is_string($value->left->name)
        ) {
            return null;
        }

        $labels = [];

        foreach ($terms as $term) {
            $label = $term instanceof PhpParser\Node\Expr\BinaryOp\Identical
                ? self::getLiteralLabelKey($statements_analyzer, $term->right)
                : null;

            if ($label === null || $label === $default) {
                return null;
            }

            $labels[$label] = true;
        }

        return $labels;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getLiteralLabelKey(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
    ): ?string {
        $type = self::isLiteralOrConstant($expr) ? $statements_analyzer->node_data->getType($expr) : null;
        $atomic_type = $type && $type->isSingleAtomic() ? $type->getSingleAtomic() : null;

        return $atomic_type instanceof TLiteralString || $atomic_type instanceof TLiteralInt
            ? self::getLiteralKey($atomic_type)
            : null;
    }

    /**
     * Whether one `in_array()` narrows `$a` as the comparisons of `$a ?? D` to each label do. When the labels are all
     * that `$a` can be, it would only say that `$a` is set, and `case D` would be reported as already known.
     *
     * @psalm-capabilities read-props
     */
    private static function isNarrowedByInArray(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $value,
        PhpParser\Node\Expr $case_equality_expr,
    ): bool {
        if (!$value instanceof PhpParser\Node\Expr\BinaryOp\Coalesce) {
            return false;
        }

        $var_type = $statements_analyzer->node_data->getType($value->left);
        $labels = self::getLabelsOtherThanDefault(
            $statements_analyzer,
            $value,
            self::getOredTerms($case_equality_expr),
        );

        return $var_type !== null
            && $labels !== null
            && array_any(
                $var_type->getAtomicTypes(),
                static fn(Type\Atomic $atomic_type): bool => $atomic_type instanceof TMixed
                    || $atomic_type::class === TString::class
                    || $atomic_type::class === TInt::class
                    || (($key = self::getLiteralKey($atomic_type)) !== null && !isset($labels[$key])),
            );
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isLiteralOrConstant(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof PhpParser\Node\Scalar
            || $expr instanceof PhpParser\Node\Expr\ConstFetch
            || ($expr instanceof PhpParser\Node\Expr\ClassConstFetch && $expr->class instanceof PhpParser\Node\Name)
            || ($expr instanceof PhpParser\Node\Expr\UnaryMinus && $expr->expr instanceof PhpParser\Node\Scalar);
    }

    /**
     * Compares a value to a group of labels in one `in_array()`
     */
    private static function simplifyCaseCondition(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $case_equality_expr,
        PhpParser\Node\Expr $switch_condition,
        Context $context,
        Context $case_context,
    ): PhpParser\Node\Expr {
        if ($switch_condition instanceof PhpParser\Node\Expr\Variable
            ? !is_string($switch_condition->name) || !isset($context->vars_in_scope['$' . $switch_condition->name])
            : !self::isNarrowedByInArray($statements_analyzer, $switch_condition, $case_equality_expr)
        ) {
            return $case_equality_expr;
        }

        $new_case_equality_expr = self::simplifyCaseEqualityExpression($case_equality_expr, $switch_condition);

        if (!$new_case_equality_expr) {
            return $case_equality_expr;
        }

        $was_inside_conditional = $case_context->inside_conditional;
        $case_context->inside_conditional = true;

        ExpressionAnalyzer::analyze(
            $statements_analyzer,
            $new_case_equality_expr->getArgs()[1]->value,
            $case_context,
        );

        $case_context->inside_conditional = $was_inside_conditional;

        return $new_case_equality_expr;
    }

    private static function simplifyCaseEqualityExpression(
        PhpParser\Node\Expr $case_equality_expr,
        PhpParser\Node\Expr $needle,
    ): ?PhpParser\Node\Expr\FuncCall {
        if (!$case_equality_expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr) {
            return null;
        }

        $options = [];

        foreach (self::getOredTerms($case_equality_expr) as $term) {
            if (!$term instanceof PhpParser\Node\Expr\BinaryOp\Identical
                || ($needle instanceof PhpParser\Node\Expr\Variable
                    && (!$term->left instanceof PhpParser\Node\Expr\Variable || $term->left->name !== $needle->name))
            ) {
                return null;
            }

            $options[] = new VirtualArrayItem($term->right, null, false, $term->right->getAttributes());
        }

        return self::getInArrayCall(
            $needle,
            $options,
            $case_equality_expr->getAttributes(),
            ['switchCaseCondition' => true],
        );
    }

    /**
     * @param array<PhpParser\Node\ArrayItem> $options
     * @param array<string, mixed> $array_attributes
     * @param array<string, mixed> $call_attributes
     */
    private static function getInArrayCall(
        PhpParser\Node\Expr $needle,
        array $options,
        array $array_attributes,
        array $call_attributes,
    ): VirtualFuncCall {
        return new VirtualFuncCall(
            new VirtualFullyQualified(['in_array']),
            [
                new VirtualArg(
                    $needle,
                    false,
                    false,
                    $needle->getAttributes(),
                ),
                new VirtualArg(
                    new VirtualArray($options, $array_attributes),
                    false,
                    false,
                    $array_attributes,
                ),
                new VirtualArg(
                    new VirtualConstFetch(
                        new VirtualFullyQualified(['true']),
                    ),
                ),
            ],
            $call_attributes,
        );
    }

    /**
     * @param array<PhpParser\Node\Stmt> $case_stmts
     * @return array<PhpParser\Node\Stmt>
     */
    private static function simplifyFallThroughStatements(
        StatementsAnalyzer $statements_analyzer,
        array $case_stmts,
        VirtualIf $fall_through_if,
        PhpParser\Node\Expr\BinaryOp\Identical $last_label_expr,
        string $switch_var_id,
        Type\Union $var_type,
    ): array {
        if (!$var_type->isNever() || !self::hasOnlyStrictLabels($fall_through_if->cond)) {
            self::simplifyFallThroughConditions(
                $statements_analyzer,
                $fall_through_if,
                $last_label_expr,
                $switch_var_id,
                $var_type,
            );

            return $case_stmts;
        }

        // the group is already reported as impossible: its labels compared again would be reported as never
        while ($inner_if = self::getInnerFallThroughIf($case_stmts)) {
            $case_stmts = [...$inner_if->stmts, ...array_slice($case_stmts, 1)];
        }

        return $case_stmts;
    }

    /**
     * Turns the `$s === 'a' || $s === 'b' || ...` conditions of the statements a group of cases falls through into
     * `in_array($s, [...], true)`: analysing the chain costs the cube of its length.
     *
     * Only when the labels are distinct literals that $s can still be, and the case they fall into has a label too:
     * each comparison of the chain can then be true or false, so it reports nothing, and narrows $s like in_array().
     */
    private static function simplifyFallThroughConditions(
        StatementsAnalyzer $statements_analyzer,
        VirtualIf $fall_through_if,
        PhpParser\Node\Expr\BinaryOp\Identical $last_label_expr,
        string $switch_var_id,
        Type\Union $var_type,
    ): void {
        $ifs = [$fall_through_if];

        // a case that falls through with statements wraps the conditional statements of the cases before it
        while ($inner_if = self::getInnerFallThroughIf($ifs[count($ifs) - 1]->stmts)) {
            $ifs[] = $inner_if;
        }

        $possible_values = [];
        $possible_types = [];

        foreach ($var_type->getAtomicTypes() as $atomic_type) {
            $literal_key = self::getLiteralKey($atomic_type);

            if ($literal_key !== null) {
                $possible_values[$literal_key] = true;
            } elseif ($atomic_type::class === TString::class
                || $atomic_type::class === TInt::class
                || $atomic_type::class === TFloat::class
            ) {
                $possible_types[$atomic_type::class] = true;
            }
        }

        $seen_values = [];
        $has_default = false;

        // the chain of the outermost statements holds the labels of all the others
        foreach ([$last_label_expr, ...self::getOredTerms($fall_through_if->cond)] as $term) {
            if (!$term instanceof PhpParser\Node\Expr\BinaryOp\Identical) {
                if ($has_default || !self::isDefaultPlaceholder($term)) {
                    return;
                }

                $has_default = true;

                continue;
            }

            if (ExpressionIdentifier::getExtendedVarId($term->left, null, $statements_analyzer) !== $switch_var_id
                || !self::isLiteralOrConstant($term->right)
            ) {
                return;
            }

            $label_type = $statements_analyzer->node_data->getType($term->right);
            $label_atomic_type = $label_type && $label_type->isSingleAtomic() ? $label_type->getSingleAtomic() : null;
            $literal_key = $label_atomic_type ? self::getLiteralKey($label_atomic_type) : null;

            if ($literal_key === null
                || isset($seen_values[$literal_key])
                || (!isset($possible_values[$literal_key])
                    && !isset($possible_types[match ($label_atomic_type::class) {
                        TLiteralInt::class => TInt::class,
                        TLiteralFloat::class => TFloat::class,
                        default => TString::class,
                    }]))
            ) {
                return;
            }

            $seen_values[$literal_key] = true;
        }

        foreach ($ifs as $if) {
            $terms = self::getOredTerms($if->cond);

            if (count($terms) < 2) {
                continue;
            }

            $options = [];
            $default_term = null;
            $needle = null;

            foreach ($terms as $term) {
                if ($term instanceof PhpParser\Node\Expr\BinaryOp\Identical) {
                    $needle = $term->left;
                    $options[] = new VirtualArrayItem($term->right, null, false, $term->right->getAttributes());
                } else {
                    $default_term = $term;
                }
            }

            if ($needle === null) {
                continue;
            }

            $attributes = $if->cond->getAttributes();
            $in_array_call = self::getInArrayCall(
                $needle,
                $options,
                $attributes,
                [...$attributes, 'switchCaseCondition' => true],
            );

            $if->cond = $default_term
                ? new VirtualBooleanOr($in_array_call, $default_term, $attributes)
                : $in_array_call;
        }
    }

    /**
     * Whether a `||` chain of case conditions holds no `default` and no label compared with `==`
     *
     * @psalm-capabilities read-props
     */
    private static function hasOnlyStrictLabels(PhpParser\Node\Expr $expr): bool
    {
        return array_all(
            self::getOredTerms($expr),
            static fn(PhpParser\Node\Expr $term): bool => $term instanceof PhpParser\Node\Expr\BinaryOp\Identical,
        );
    }

    /**
     * The terms of a left-nested `||` chain, from the last one to the first
     *
     * @return non-empty-list<PhpParser\Node\Expr>
     * @psalm-capabilities read-props
     */
    private static function getOredTerms(PhpParser\Node\Expr $expr): array
    {
        $terms = [];

        while ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr) {
            $terms[] = $expr->right;
            $expr = $expr->left;
        }

        $terms[] = $expr;

        return $terms;
    }

    /**
     * The condition of a `default` label, which may or may not hold where it falls through
     */
    private static function getDefaultCaseCondition(PhpParser\Node\Stmt\Case_ $case): VirtualFuncCall
    {
        return new VirtualFuncCall(
            new VirtualFullyQualified(['rand']),
            [
                new VirtualArg(new VirtualInt(0)),
                new VirtualArg(new VirtualInt(1)),
            ],
            [...$case->getAttributes(), 'switchCaseCondition' => true],
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isDefaultPlaceholder(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof VirtualFuncCall
            && $expr->getAttribute('switchCaseCondition')
            && $expr->name instanceof PhpParser\Node\Name
            && $expr->name->toLowerString() === 'rand';
    }

    /**
     * @psalm-pure
     */
    private static function getLiteralKey(Type\Atomic $atomic_type): ?string
    {
        if ($atomic_type instanceof TLiteralString) {
            return 's' . $atomic_type->value;
        }

        if ($atomic_type instanceof TLiteralInt) {
            return 'i' . $atomic_type->value;
        }

        if ($atomic_type instanceof TLiteralFloat) {
            return 'f' . var_export($atomic_type->value, true);
        }

        return null;
    }

    /**
     * Reports a case ending with a semicolon, which PHP deprecates whatever PHP version is analysed
     */
    private static function checkCaseSeparator(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Case_ $case,
    ): void {
        $contents = $statements_analyzer->codebase->getFileContents($statements_analyzer->getFilePath());
        $after = $case->cond !== null
            ? (int) $case->cond->getAttribute('endFilePos') + 1
            : (int) $case->getAttribute('startFilePos') + strlen('default');

        if (preg_match('~\G(?:\s|/\*.*?\*/|(?://|#)[^\n]*\n)*;~As', $contents, $_, 0, $after) === 1) {
            IssueBuffer::maybeAdd(
                new DeprecatedSyntax(
                    PhpDeprecations::getDeprecatedSinceMessage('Ending a case with a semicolon', 8_05_00, 'a colon'),
                    new CodeLocation($statements_analyzer, $case),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Gives the context of a case what the conditions of the earlier ones assigned, and what holds as none matched
     *
     * @param list<Clause> $entry_formula empty when the earlier cases say nothing
     */
    private static function applyEntryContext(
        StatementsAnalyzer $statements_analyzer,
        SwitchScope $switch_scope,
        Context $case_context,
        bool $has_condition,
        array $entry_formula,
    ): void {
        // a case is only compared once the ones before it didn't match
        if ($has_condition && $switch_scope->switch_var_negations) {
            [$case_context->vars_in_scope, $case_context->references_in_scope] = self::narrowBySwitchVarNegations(
                $statements_analyzer,
                $switch_scope,
            );
        }

        self::narrowVarsWhereNotMatched($statements_analyzer, $switch_scope);

        if ($switch_scope->cond_vars_in_scope) {
            // one by one, which writes the references to them too
            foreach ($switch_scope->cond_vars_in_scope as $cond_var_id => $cond_type) {
                $case_context->vars_in_scope[$cond_var_id] = $cond_type;
                $case_context->possibly_assigned_var_ids[$cond_var_id] = true;
            }

            $case_context->vars_possibly_in_scope = [
                ...$case_context->vars_possibly_in_scope,
                ...$switch_scope->cond_vars_possibly_in_scope,
            ];
            $case_context->assigned_var_ids = [
                ...$case_context->assigned_var_ids,
                ...$switch_scope->cond_assigned_var_ids,
            ];
        }

        if ($has_condition) {
            self::narrowByClauses($statements_analyzer, $case_context, $entry_formula);
        }
    }

    /**
     * @param list<Clause> $clauses
     */
    private static function narrowByClauses(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $clauses,
    ): void {
        $truths = Algebra::getTruthsFromFormula($clauses);

        if (!$truths) {
            return;
        }

        $changed_var_ids = [];

        [$context->vars_in_scope, $context->references_in_scope] = Reconciler::reconcileKeyedTypes(
            $truths,
            [],
            $context->vars_in_scope,
            $context->references_in_scope,
            $changed_var_ids,
            [],
            $statements_analyzer,
            [],
            $context->inside_loop,
        );
    }

    /**
     * Narrows what the condition of the last case analysed may assign, for what runs once it is false
     */
    public static function narrowVarsWhereNotMatched(
        StatementsAnalyzer $statements_analyzer,
        SwitchScope $switch_scope,
    ): void {
        $narrowed_types = IfConditionalAnalyzer::getNarrowedTypesWhereFalse(
            $statements_analyzer,
            $switch_scope->cond_types_where_false,
            $switch_scope->cond_vars_in_scope,
        );

        foreach ($narrowed_types as $var_id => $type) {
            $switch_scope->cond_vars_in_scope[$var_id] = $type;
        }

        $switch_scope->cond_types_where_false = [];
    }

    /**
     * @param array<string, int> $assigned_var_ids_before_cond
     */
    private static function recordCaseConditionAssignments(
        StatementsAnalyzer $statements_analyzer,
        SwitchScope $switch_scope,
        Context $case_context,
        PhpParser\Node\Expr $case_cond,
        array $assigned_var_ids_before_cond,
    ): void {
        $cond_assigned_var_ids = FormulaGenerator::getAssignedVarIds(
            $case_cond,
            $case_context->self,
            $statements_analyzer->node_data,
        );

        foreach ($case_context->assigned_var_ids as $var_id => $offset) {
            if (($assigned_var_ids_before_cond[$var_id] ?? null) !== $offset) {
                $cond_assigned_var_ids[$var_id] = true;
                $switch_scope->cond_assigned_var_ids[$var_id] = $offset;
            }
        }

        foreach ($cond_assigned_var_ids as $var_id => $_) {
            // the last one written comes last: it is the value of the references to the same variable
            unset($switch_scope->cond_vars_in_scope[$var_id]);

            if (isset($case_context->vars_in_scope[$var_id])) {
                $switch_scope->cond_vars_in_scope[$var_id] = $case_context->vars_in_scope[$var_id];
            }

            if (isset($case_context->vars_possibly_in_scope[$var_id])) {
                $switch_scope->cond_vars_possibly_in_scope[$var_id] = true;
            }
        }
    }

    /**
     * Records on each fallthrough `VirtualIf` the pre-condition types of variables assigned in later case conditions,
     * so the fallthrough path does not see assignments from conditions it skipped.
     */
    private static function attachFallThroughRestoreVars(
        ?PhpParser\Node\Stmt $fall_through_if,
        SwitchScope $switch_scope,
        Context $original_context,
    ): void {
        if (!$fall_through_if instanceof VirtualIf || !$switch_scope->cond_vars_in_scope) {
            return;
        }

        $current = $fall_through_if;

        while (true) {
            /** @var array<string, Type\Union> $snapshot */
            $snapshot = $current->getAttribute('switchFallthroughCondVars', []);
            $restore_vars = [];

            foreach ($switch_scope->cond_vars_in_scope as $var_id => $cond_type) {
                $restored_type = $snapshot[$var_id] ?? $original_context->vars_in_scope[$var_id] ?? null;

                if ($restored_type === $cond_type) {
                    continue;
                }

                $independent_type = $restored_type
                    ? self::getTypeOnceChanged($restored_type, $switch_scope->vars_changed_by_conditions)
                    : null;

                // `$type = gettype($a)` is still the same value where only `$a` changed, which is restored itself
                if ($independent_type === $restored_type || !$independent_type?->equals($cond_type)) {
                    $restore_vars[$var_id] = $restored_type;
                }
            }

            if ($restore_vars !== []) {
                $current->setAttribute('switchFallthroughRestoreVars', $restore_vars);
            }

            $first_stmt = $current->stmts[0] ?? null;

            if (!$first_stmt instanceof VirtualIf || !$first_stmt->getAttribute('switchFallthrough')) {
                break;
            }

            $current = $first_stmt;
        }
    }

    /**
     * @param array<string, Type\Union> $vars_before_cond
     */
    private static function addVarsChangedByCondition(
        StatementsAnalyzer $statements_analyzer,
        SwitchScope $switch_scope,
        PhpParser\Node\Expr $condition,
        Context $context,
        Context $original_context,
        Context $case_context,
        array $vars_before_cond,
    ): void {
        $entry_context = $switch_scope->entry_context;
        $changed_var_ids = [];

        foreach ($case_context->parent_remove_vars as $var_id => $stamp) {
            if (($entry_context->parent_remove_vars[$var_id] ?? null) !== $stamp) {
                $changed_var_ids[$var_id] = true;
                // the next cases and what follows the switch come after the condition too
                $entry_context->forgetTypesMadeStale($var_id, $stamp);
                $original_context->forgetTypesMadeStale($var_id, $stamp);
                $context->forgetTypesMadeStale($var_id, $stamp);
            }
        }

        if (!$switch_scope->has_condition_reading_a_changed_var
            && ($changed_var_ids || $switch_scope->vars_changed_by_conditions)
        ) {
            $class_name = $statements_analyzer->getFQCLN();

            // what the condition itself assigns, or passes by reference, is known to change where it does
            $assigned_var_ids = FormulaGenerator::getAssignedVarIds(
                $condition,
                $class_name,
                $statements_analyzer->node_data,
            );
            $stale_var_ids = $switch_scope->vars_changed_by_conditions + array_filter(
                $changed_var_ids,
                static fn(string $var_id): bool
                    => !FormulaGenerator::isChangedByAnyAssigned($var_id, $assigned_var_ids),
                ARRAY_FILTER_USE_KEY,
            );

            $switch_scope->has_condition_reading_a_changed_var = $stale_var_ids
                && (new PhpParser\NodeFinder())->findFirst(
                    $condition,
                    static function (PhpParser\Node $node) use (
                        $statements_analyzer,
                        $class_name,
                        $stale_var_ids,
                    ): bool {
                        $var_id = $node instanceof PhpParser\Node\Expr
                            ? ExpressionIdentifier::getExtendedVarId($node, $class_name, $statements_analyzer)
                            : null;

                        return $var_id !== null && FormulaGenerator::isChangedByAnyAssigned($var_id, $stale_var_ids);
                    },
                ) !== null;
        }

        $switch_scope->vars_changed_by_conditions += $changed_var_ids;

        self::updateVarsAssignedByEarlierConditions($switch_scope, $case_context, $changed_var_ids);
        self::forgetItemsOfVarsChangedByCondition($switch_scope, $case_context, $vars_before_cond);
    }

    /**
     * After `case ($x = foo()) && ...`, `$x->name` is a property of another object for the next cases and the code
     * after the switch, even if the condition read it again
     *
     * @param array<string, Type\Union> $vars_before_cond
     */
    private static function forgetItemsOfVarsChangedByCondition(
        SwitchScope $switch_scope,
        Context $case_context,
        array $vars_before_cond,
    ): void {
        $entry_context = $switch_scope->entry_context;

        foreach ($vars_before_cond as $var_id => $type) {
            $type_after_cond = $case_context->vars_in_scope[$var_id] ?? null;

            if ($type_after_cond === $type
                || !IfElseAnalyzer::isForgottenSince(
                    $case_context->parent_remove_vars,
                    $entry_context->parent_remove_vars,
                    $var_id,
                    false,
                )
            ) {
                continue;
            }

            $entry_context->removePossibleReference($var_id);
            $switch_scope->narrowed_by_switch_var_negations = null;
            $switch_scope->narrowed_switch_var_negation_count = 0;

            // unless the condition assigned the item itself, after its variable
            if (($switch_scope->cond_vars_in_scope[$var_id] ?? null) !== $type_after_cond) {
                unset($switch_scope->cond_vars_in_scope[$var_id]);
            }
        }

        $entry_context->removeClausesOfVarsChangedIn($case_context);
    }

    /**
     * With `$type = gettype($a)`, the type of `$type` once `$a` is changed: it isn't the type of `$a` anymore
     *
     * @param array<string, mixed> $changed_var_ids with a `#type ...` id for the variables whose type was read
     * @psalm-pure
     */
    private static function getTypeOnceChanged(Type\Union $type, array $changed_var_ids): Type\Union
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof DependentType && isset($changed_var_ids['#type ' . $atomic_type->getVarId()])) {
                $type = Context::getTypeIndependentOf($type, $atomic_type->getVarId());
            }
        }

        return $type;
    }

    /**
     * A condition may change what an earlier one assigned out of sight: `$this->reset()` after `$this->foo = null`
     *
     * @param array<string, true> $changed_var_ids
     */
    private static function updateVarsAssignedByEarlierConditions(
        SwitchScope $switch_scope,
        Context $case_context,
        array $changed_var_ids,
    ): void {
        foreach ($switch_scope->cond_vars_in_scope as $var_id => $type) {
            // this condition assigned it, so its type is the one after the condition already
            if (($case_context->vars_in_scope[$var_id] ?? null) === $type) {
                continue;
            }

            $switch_scope->cond_vars_in_scope[$var_id] = self::getTypeOnceChanged($type, $changed_var_ids);
        }

        $changed_var_ids = array_intersect_key($changed_var_ids, $switch_scope->cond_vars_in_scope);

        if ($changed_var_ids === []) {
            return;
        }

        foreach ($changed_var_ids as $var_id => $_) {
            if (isset($case_context->vars_in_scope[$var_id])) {
                $switch_scope->cond_vars_in_scope[$var_id] = $case_context->vars_in_scope[$var_id];
            } else {
                unset($switch_scope->cond_vars_in_scope[$var_id]);
            }
        }

        $switch_scope->negated_clauses = array_values(array_filter(
            $switch_scope->negated_clauses,
            static fn(Clause $clause): bool => !FormulaGenerator::mentionsAnyAssigned($clause, $changed_var_ids),
        ));
    }
}
