<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block;

use PhpParser;
use Psalm\Context;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfElse\IfAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Scope\SwitchScope;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Type;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_any;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_reverse;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function str_contains;
use function str_starts_with;

/**
 * @internal
 */
final class SwitchAnalyzer
{
    /**
     * @return null|false false when the analysis stopped
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Switch_ $stmt,
        Context $context,
    ): ?bool {
        // read by ScopeAnalyzer::getControlActions(); the method of a trait is analysed again for each class using it
        $stmt->setAttribute('allMatched', false);

        $was_inside_conditional = $context->inside_conditional;

        $context->inside_conditional = true;

        if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->cond, $context) === false) {
            $context->inside_conditional = $was_inside_conditional;

            return false;
        }

        $context->inside_conditional = $was_inside_conditional;

        $switch_var_id = ExpressionIdentifier::getExtendedVarId(
            $stmt->cond,
            null,
            $statements_analyzer,
        );

        [$cases, $has_fall_through] = self::getCaseExits($statements_analyzer, $stmt, $context);

        $temporary_switch_var_id = null;

        // the comparisons of a case that falls through are analysed again with those of the next one, although the
        // condition is evaluated once: the value of one that writes a variable (`$i++`) is kept aside
        if (!$switch_var_id
            && ($stmt->cond instanceof PhpParser\Node\Expr\FuncCall
                || $stmt->cond instanceof PhpParser\Node\Expr\MethodCall
                || $stmt->cond instanceof PhpParser\Node\Expr\StaticCall
                || ($has_fall_through && FormulaGenerator::getAssignedVarIds(
                    $stmt->cond,
                    $context->self,
                    $statements_analyzer->node_data,
                ))
            )
        ) {
            $temporary_switch_var_id = '$__tmp_switch__' . (int) $stmt->cond->getAttribute('startFilePos');
            $switch_var_id = $temporary_switch_var_id;

            $context->vars_in_scope[$switch_var_id]
                = $statements_analyzer->node_data->getType($stmt->cond) ?? Type::getMixed();
        }

        $original_context = clone $context;

        $switch_scope = new SwitchScope(clone $original_context);

        $was_caching_assertions = $statements_analyzer->node_data->cache_assertions;

        $statements_analyzer->node_data->cache_assertions = false;

        $has_default = false;
        $last_index = count($cases) - 1;

        foreach ($cases as $i => [$case, $case_exit_type, $case_actions]) {
            $has_default = $has_default || !$case->cond;

            if (SwitchCaseAnalyzer::analyze(
                $statements_analyzer,
                $stmt,
                $switch_var_id,
                $case,
                $context,
                $original_context,
                $case_exit_type,
                $case_actions,
                !ScopeAnalyzer::leavesScope($case_actions) && $i !== $last_index,
                $switch_scope,
            ) === false
                || $statements_analyzer->analysis_stopped
            ) {
                $statements_analyzer->node_data->cache_assertions = $was_caching_assertions;

                return false;
            }
        }

        [$unmatched_types, $unmatched_clauses] = $has_default
            ? [[], []]
            : self::getWhatHoldsWhereNoCaseMatches(
                $statements_analyzer,
                $stmt,
                $switch_var_id,
                $original_context,
                $switch_scope,
            );

        $statements_analyzer->node_data->cache_assertions = $was_caching_assertions;

        $all_options_matched = $has_default
            || array_any($unmatched_types, static fn(Union $type): bool => $type->isNever());

        // a goto may go to a label after the switch, with what the variables hold there
        $may_be_left_by_goto = ($switch_scope->redefined_vars === null || $unmatched_types)
            && ScopeAnalyzer::containsGoto($stmt->cases);

        // every case leaves what is around the switch too: the code after it only runs where no case matches
        $no_case_goes_on = $switch_scope->redefined_vars === null && !$may_be_left_by_goto;

        foreach ($switch_scope->forgotten_vars as $var_id => $_) {
            $context->removePossibleReference($var_id);
        }

        // a value matching no case leaves the variables as they were
        $assignment_offsets_before = $all_options_matched || !$switch_scope->mixed_assignment_offsets
            ? []
            : StatementsAnalyzer::getMixedAssignmentOffsets($context);

        $case_writes = new BranchWrites($stmt->cases, $statements_analyzer);

        // only update vars if there is a default or all possible cases accounted for
        // if the default has a throw/return/continue, that should be handled above
        if ($all_options_matched) {
            self::addVarsOfEveryCase(
                $statements_analyzer,
                $stmt,
                $case_writes,
                $context,
                $original_context,
                $switch_scope,
            );

            $stmt->setAttribute('allMatched', true);
        } else {
            foreach ($context->getItemsForgottenIn(
                $switch_scope->entry_context,
                $original_context->parent_remove_vars,
            ) as $var_id) {
                $type = $context->vars_in_scope[$var_id];
                $context->removePossibleReference($var_id);

                // addVarsAssignedByConditions() adds the type a condition assigned to the one the other exits leave
                if (isset($switch_scope->cond_vars_in_scope[$var_id])) {
                    $context->vars_in_scope[$var_id] = $type;
                }
            }

            $context->removeClausesOfVarsChangedIn($switch_scope->entry_context);

            foreach ($unmatched_types as $var_id => $type) {
                // where some cases go on, narrowing the variable only matters if each of them changed it, and one gave
                // it another value: otherwise they leave it, together, what it was
                if ($no_case_goes_on
                    || (!$may_be_left_by_goto
                        && isset($switch_scope->redefined_vars[$var_id], $context->vars_in_scope[$var_id])
                        && !$context->vars_in_scope[$var_id]->hasMixed()
                        && $case_writes->mayAssignAsAWhole($var_id))
                ) {
                    $context->vars_in_scope[$var_id] = $type;
                }
            }

            if ($no_case_goes_on && $unmatched_clauses) {
                $context->clauses = Algebra::simplifyCNF([
                    ...array_filter(
                        $context->clauses,
                        static fn(Clause $clause): bool => !FormulaGenerator::mentionsAnyAssigned(
                            $clause,
                            $switch_scope->vars_changed_by_conditions,
                        ),
                    ),
                    ...$unmatched_clauses,
                ]);
            }

            self::addPossiblyRedefinedVars(
                $statements_analyzer,
                $case_writes,
                $context,
                $switch_scope->possibly_redefined_vars,
            );

            self::addVarsAssignedByConditions(
                $statements_analyzer,
                $case_writes,
                $context,
                $switch_scope,
                $no_case_goes_on,
            );
        }

        // each way out of the switch may leave a mixed variable with the value of another assignment
        foreach ($switch_scope->mixed_assignment_offsets as $var_id => $offsets) {
            unset($context->branch_assigned_var_offsets[$var_id]);

            if (isset($context->assigned_var_ids[$var_id], $context->vars_in_scope[$var_id])
                && $context->vars_in_scope[$var_id]->hasMixed()
            ) {
                $context->branch_assigned_var_offsets[$var_id] = [
                    $context->assigned_var_ids[$var_id],
                    array_values(array_unique([...$offsets, ...$assignment_offsets_before[$var_id] ?? []])),
                ];
            }
        }

        // the offsets read on every way out of the cases, and, when a value may match no case, on the way past them
        if ($switch_scope->null_array_offsets_read !== null) {
            $context->null_array_offsets_read = $all_options_matched
                ? $switch_scope->null_array_offsets_read
                : array_intersect_key($context->null_array_offsets_read, $switch_scope->null_array_offsets_read);
        }

        if ($switch_scope->released_references !== null) {
            $context->keepReferencesReleasedOnEveryPath(
                $all_options_matched
                    ? $switch_scope->released_references
                    : array_intersect_key($context->released_references, $switch_scope->released_references),
            );
        }

        $context->vars_possibly_in_scope = [
            ...$context->vars_possibly_in_scope,
            ...$switch_scope->new_vars_possibly_in_scope,
        ];

        // a variable only some cases define keeps the type they give it, possibly undefined,
        // unless it was possibly defined, with no type, before the switch
        foreach ($switch_scope->partial_new_vars as $var_id => $type) {
            if (!isset($context->vars_in_scope[$var_id])
                && !isset($original_context->vars_possibly_in_scope[$var_id])
                && !str_contains($var_id, '[')
                && !str_contains($var_id, '->')
                && !str_contains($var_id, '::')
            ) {
                $context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true);
            }
        }

        if ($temporary_switch_var_id !== null) {
            unset($context->vars_in_scope[$temporary_switch_var_id]);
        }

        // no value goes past the switch only when a case always matches: a default, or every value of what it
        // switches on
        $context->has_returned = $no_case_goes_on
            && ($has_default
                || ($switch_var_id !== null && ($unmatched_types[$switch_var_id] ?? null)?->isNever() === true));

        if ($context->has_returned
            && $context->case_scope
            && array_any($cases, static fn(array $case): bool => $case[1] === 'leave')
        ) {
            $context->case_scope->has_nested_statement_leaving_it = true;
        }

        return null;
    }

    /**
     * How each case ends, as its statements tell before they are analysed: one that falls through ends as the case
     * after it does
     *
     * @return array{list<array{PhpParser\Node\Stmt\Case_, string, list<string>}>, bool} the cases with their exit type
     *     and their control actions, and whether one that is not the last falls through
     * @psalm-capabilities read-props
     */
    private static function getCaseExits(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Switch_ $stmt,
        Context $context,
    ): array {
        $cases = [];
        $has_fall_through = false;

        // the last statement always breaks, by default
        $exit_type = 'break';

        foreach (array_reverse($stmt->cases) as $case) {
            $case_actions = self::getCaseActions($statements_analyzer, $case, $context, false);
            $exit_type = self::getExitType($case_actions, $exit_type);

            $has_fall_through = $has_fall_through || ($cases && !ScopeAnalyzer::leavesScope($case_actions));
            $cases[] = [$case, $exit_type, $case_actions];
        }

        return [array_reverse($cases), $has_fall_through];
    }

    /**
     * @param Context $context the one the switch is in
     * @param bool $is_analysed whether the statements of the case are analysed: which calls never return is then known
     * @return list<string> the control actions of the case
     * @psalm-capabilities read-props
     */
    public static function getCaseActions(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Case_ $case,
        Context $context,
        bool $is_analysed,
    ): array {
        // the switches directly around this one are targets of `continue N` too, which leaves them like `break N`,
        // while a loop around them is left to the actions of the switch (a `continue` of it ends the case)
        $break_types = ['switch'];

        for ($i = count($context->break_types) - 1; $i >= 0 && $context->break_types[$i] === 'switch'; $i--) {
            $break_types = ['outer_switch', ...$break_types];
        }

        return ScopeAnalyzer::getControlActions(
            $case->stmts,
            $statements_analyzer->node_data,
            $break_types,
            is_analysed: $is_analysed,
        );
    }

    /**
     * @param list<string> $case_actions
     * @param string $exit_type_at_end how a case that only reaches its end leaves the switch
     * @psalm-pure
     */
    public static function getExitType(array $case_actions, string $exit_type_at_end): string
    {
        return match (true) {
            $case_actions === [ScopeAnalyzer::ACTION_NONE] => $exit_type_at_end,
            in_array(ScopeAnalyzer::ACTION_NONE, $case_actions, true) => 'hybrid',
            $case_actions === [ScopeAnalyzer::ACTION_END] => 'return_throw',
            $case_actions === [ScopeAnalyzer::ACTION_CONTINUE] => 'continue',
            in_array(ScopeAnalyzer::ACTION_LEAVE_SWITCH, $case_actions, true) => 'break',
            // `break 2` or more out of an enclosing structure: the case never reaches the end of the switch
            default => 'leave',
        };
    }

    /**
     * What the negated conditions of the cases say where none of them matches, but for the variables that evaluating
     * the conditions may change: it is about the values after the conditions ran, not those of the original context
     *
     * @return array{array<string, Union>, list<Clause>} the types of the variables this narrows, never where a case
     *     always matches, and the clauses that hold besides those about what the switch is on
     */
    private static function getWhatHoldsWhereNoCaseMatches(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Switch_ $stmt,
        ?string $switch_var_id,
        Context $original_context,
        SwitchScope $switch_scope,
    ): array {
        if (!$switch_scope->negated_clauses && !$switch_scope->switch_var_negations) {
            return [[], []];
        }

        [$changed_var_ids, $has_call] = self::getVarsChangedByTheConditions($statements_analyzer, $stmt);

        // one that also mentions a variable the conditions change relates the others to the value it had before
        $still_holds = static fn(Clause $clause): bool => !array_any(
            $clause->possibilities,
            static fn(array $_, string $var_id): bool
                => self::mayBeChangedByTheConditions(
                    $var_id,
                    $changed_var_ids,
                    $has_call && $var_id !== $switch_var_id,
                ),
        );

        $negated_clauses = array_values(array_filter($switch_scope->negated_clauses, $still_holds));

        $clauses = !$switch_scope->has_condition_reading_a_changed_var && count($negated_clauses) < 50
            ? array_values(array_filter(
                $negated_clauses,
                static fn(Clause $clause): bool => !$clause->wedge
                    && !FormulaGenerator::mentionsAnyAssigned($clause, $switch_scope->vars_changed_by_conditions)
                    && !array_any(
                        $clause->possibilities,
                        static fn(array $_, string $var_id): bool => str_starts_with($var_id, '$__tmp_switch__'),
                    ),
            ))
            : [];

        $truths = Algebra::getTruthsFromFormula(Algebra::simplifyCNF([
            ...array_values(array_filter($original_context->clauses, $still_holds)),
            ...$negated_clauses,
            ...array_values(array_filter($switch_scope->switch_var_negations, $still_holds)),
        ]));

        if ($truths === []) {
            return [[], $clauses];
        }

        $narrowed_var_ids = [];

        [$vars_in_scope] = Reconciler::reconcileKeyedTypes(
            $truths,
            [],
            $original_context->vars_in_scope,
            $original_context->references_in_scope,
            $narrowed_var_ids,
            [],
            $statements_analyzer,
            [],
            $original_context->inside_loop,
        );

        $types = [];

        foreach ($vars_in_scope as $var_id => $type) {
            // `isset($a['k'])` narrows `$a` too
            if (!isset($truths[$var_id]) && ($original_context->vars_in_scope[$var_id] ?? null) === $type) {
                continue;
            }

            // the types that no value is left for tell that a case always matches
            $is_kept = $type->isNever()
                ? !self::mayBeChangedByTheConditions($var_id, $changed_var_ids, $has_call)
                : !FormulaGenerator::isChangedByAnyAssigned($var_id, $switch_scope->vars_changed_by_conditions)
                    && ($var_id === $switch_var_id
                        ? !FormulaGenerator::isChangedByAnyAssigned($var_id, $changed_var_ids)
                        : !$switch_scope->has_condition_reading_a_changed_var
                            && !self::mayBeChangedByTheConditions($var_id, $changed_var_ids, $has_call));

            if ($is_kept) {
                $types[$var_id] = $type;
            }
        }

        return [$types, $clauses];
    }

    /**
     * Gives the context the variables as the cases leave them, where one of them always matches
     */
    private static function addVarsOfEveryCase(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Switch_ $stmt,
        BranchWrites $case_writes,
        Context $context,
        Context $original_context,
        SwitchScope $switch_scope,
    ): void {
        foreach ($switch_scope->unknown_offsets as $var_id => $_) {
            unset($context->vars_in_scope[$var_id], $context->vars_possibly_in_scope[$var_id]);
        }

        $new_vars = IfAnalyzer::typesOfCheckedMixedItems(
            $switch_scope->new_vars_in_scope ?? [],
            static fn(string $var_id): bool => $case_writes->mayAssignAsAWhole($var_id, true, true),
            $original_context->vars_in_scope,
        );
        $assigned_vars = [...$new_vars, ...$switch_scope->redefined_vars ?? []];

        // every way through the switch assigns these, as the branches of an if with an else do
        $assigned_offset = (int) $stmt->getAttribute('startFilePos');

        foreach ($assigned_vars as $var_id => $type) {
            $context->vars_in_scope[$var_id] = $type;
            $context->assigned_var_ids[$var_id] ??= $assigned_offset;
            $context->possibly_assigned_var_ids[$var_id] = true;
        }

        self::addPossiblyRedefinedVars(
            $statements_analyzer,
            $case_writes,
            $context,
            array_diff_key($switch_scope->possibly_redefined_vars, $assigned_vars),
        );
    }

    /**
     * @param array<string, Union> $possibly_redefined_vars
     */
    private static function addPossiblyRedefinedVars(
        StatementsAnalyzer $statements_analyzer,
        BranchWrites $case_writes,
        Context $context,
        array $possibly_redefined_vars,
    ): void {
        foreach ($possibly_redefined_vars as $var_id => $type) {
            if (isset($context->vars_in_scope[$var_id])) {
                $previous_type = $context->vars_in_scope[$var_id];
                $new_type = self::addPossiblyRedefinedType(
                    $statements_analyzer,
                    $case_writes,
                    $var_id,
                    $type,
                    $previous_type,
                );
                $context->vars_in_scope[$var_id] = $new_type;

                // a case that only narrows the variable adds nothing to its type; one that writes a part of that type
                // only adds data flow
                if ($new_type->hasFlag(Union::POSSIBLY_UNDEFINED) !== $previous_type->hasFlag(Union::POSSIBLY_UNDEFINED)
                    || $new_type->getId() !== $previous_type->getId()
                    || (!$new_type->equals($previous_type) && $case_writes->mayAssignAsAWhole($var_id, true))
                ) {
                    $context->possibly_assigned_var_ids[$var_id] = true;
                }
            }
        }
    }

    /**
     * Gives the context what the case conditions assigned, which all ran where no case matches
     */
    private static function addVarsAssignedByConditions(
        StatementsAnalyzer $statements_analyzer,
        BranchWrites $case_writes,
        Context $context,
        SwitchScope $switch_scope,
        bool $no_case_goes_on,
    ): void {
        $cond_vars_in_scope = self::narrowVarsAssignedByConditions($statements_analyzer, $context, $switch_scope);

        if ($no_case_goes_on) {
            // one by one, which writes the references to them too
            foreach ($cond_vars_in_scope as $var_id => $type) {
                $context->vars_in_scope[$var_id] = $type;
                $context->possibly_assigned_var_ids[$var_id] = true;
            }

            $context->assigned_var_ids += $switch_scope->cond_assigned_var_ids;
        } else {
            self::addPossiblyRedefinedVars(
                $statements_analyzer,
                $case_writes,
                $context,
                $cond_vars_in_scope,
            );

            foreach (array_intersect_key($cond_vars_in_scope, $switch_scope->partial_new_vars) as $var_id => $type) {
                $switch_scope->partial_new_vars[$var_id] = Type::combineUnionTypes(
                    $switch_scope->partial_new_vars[$var_id],
                    $type,
                );
            }
        }

        $context->vars_possibly_in_scope = [
            ...$context->vars_possibly_in_scope,
            ...$switch_scope->cond_vars_possibly_in_scope,
        ];
    }

    /**
     * What the case conditions assigned, narrowed by the negations of the conditions: those about the value a variable
     * had before one of them assigned it are already dropped
     *
     * @return array<string, Union>
     */
    private static function narrowVarsAssignedByConditions(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        SwitchScope $switch_scope,
    ): array {
        SwitchCaseAnalyzer::narrowVarsWhereNotMatched($statements_analyzer, $switch_scope);

        $cond_vars_in_scope = $switch_scope->cond_vars_in_scope;

        if ($cond_vars_in_scope === []) {
            return [];
        }

        $truths = Algebra::getTruthsFromFormula(Algebra::simplifyCNF([
            ...$switch_scope->negated_clauses,
            ...array_values($switch_scope->switch_var_negations),
        ]));

        if ($truths === []) {
            return $cond_vars_in_scope;
        }

        $narrowed_var_ids = [];

        [$narrowed_vars] = Reconciler::reconcileKeyedTypes(
            $truths,
            [],
            [...$context->vars_in_scope, ...$cond_vars_in_scope],
            [],
            $narrowed_var_ids,
            [],
            $statements_analyzer,
            [],
            $context->inside_loop,
        );

        foreach ($cond_vars_in_scope as $var_id => $type) {
            $cond_vars_in_scope[$var_id] = $narrowed_vars[$var_id] ?? $type;
        }

        return $cond_vars_in_scope;
    }

    /**
     * The type of a variable after the switch, from its type before and the one some cases leave it with
     */
    private static function addPossiblyRedefinedType(
        StatementsAnalyzer $statements_analyzer,
        BranchWrites $case_writes,
        string $var_id,
        Union $case_type,
        Union $type,
    ): Union {
        if ($case_type === $type) {
            return $type;
        }

        // a case that only checked the variable leaves it what it was: a narrowed `ArrayObject::class` does not
        // widen a `class-string<T>` to `ArrayObject::class|class-string<T>`. A write at an offset of a mixed variable
        // leaves it mixed, but `$a['n'] = 5` changes an `array{n: float}`
        if ((IfAnalyzer::isNarrowedMixed($statements_analyzer->codebase, $case_type, $type)
                && !$case_writes->mayAssignAsAWhole($var_id))
            || (!$case_type->hasFlag(Union::POSSIBLY_UNDEFINED)
                && !$type->hasFlag(Union::POSSIBLY_UNDEFINED)
                && UnionTypeComparator::isContainedBy($statements_analyzer->codebase, $case_type, $type)
                && !$case_writes->mayAssignAsAWhole($var_id, true))
        ) {
            return $type->addParentNodes($case_type->parent_nodes);
        }

        return Type::combineUnionTypes($case_type, $type);
    }

    /**
     * @return array{array<string, true>, bool} the variables the case conditions assign or pass by reference, and
     *     whether one of them calls something
     */
    private static function getVarsChangedByTheConditions(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Switch_ $stmt,
    ): array {
        $assigned_var_ids = [];
        $has_call = false;
        $node_finder = new PhpParser\NodeFinder();

        foreach ($stmt->cases as $case) {
            if (!$case->cond) {
                continue;
            }

            $assigned_var_ids += FormulaGenerator::getAssignedVarIds(
                $case->cond,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer->node_data,
            );

            $has_call = $has_call
                || $node_finder->findFirstInstanceOf($case->cond, PhpParser\Node\Expr\CallLike::class) !== null;
        }

        return [$assigned_var_ids, $has_call];
    }

    /**
     * @param array<string, true> $assigned_var_ids
     * @psalm-pure
     */
    private static function mayBeChangedByTheConditions(string $var_id, array $assigned_var_ids, bool $has_call): bool
    {
        // a call may write the properties it can reach
        if ($has_call && (str_contains($var_id, '->') || str_contains($var_id, '::'))) {
            return true;
        }

        return FormulaGenerator::isChangedByAnyAssigned($var_id, $assigned_var_ids);
    }
}
