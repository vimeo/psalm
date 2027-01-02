<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block;

use Override;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ThrowAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Scope\CaseScope;
use Psalm\Internal\Scope\FinallyScope;
use Psalm\Internal\Scope\TryScope;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\InvalidCatch;
use Psalm\Issue\InvalidScope;
use Psalm\Issue\UnreachableCatch;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_count_values;
use function array_diff;
use function array_diff_assoc;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect_assoc;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_merge;
use function array_merge_recursive;
use function array_shift;
use function array_slice;
use function array_splice;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_string;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function strtolower;

use const ARRAY_FILTER_USE_BOTH;
use const PHP_INT_MAX;

/**
 * @internal
 */
final class TryAnalyzer
{
    /**
     * Native classes added after some of their subclasses: on an older PHP, a catch of one takes nothing
     */
    private const NATIVE_PARENTS_NEWER_THAN_SUBCLASSES = [
        'throwable' => 7_00_00,
        'compileerror' => 7_03_00,
    ];

    private const ISSUES_SUPPRESSED_IN_CATCHES = [
        'RedundantCondition',
        'RedundantConditionGivenDocblockType',
        'TypeDoesNotContainNull',
        'TypeDoesNotContainType',
    ];

    /**
     * @return  false|null
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\TryCatch $stmt,
        Context $context,
    ): ?bool {
        $codebase = $statements_analyzer->codebase;

        $old_context = clone $context;

        $context->possibly_thrown_exceptions = [];

        $try_context = clone $context;

        if ($codebase->alter_code && $try_context->branch_point === null) {
            $try_context->branch_point = (int) $stmt->getAttribute('startFilePos');
        }

        if ($stmt->finally) {
            $try_context->finally_scope = new FinallyScope(
                Context::copyVarsInScope($try_context->vars_in_scope),
                $context->try_scope,
            );
            $try_context->finally_scope->case_scopes = self::setAsideBreaks($context->case_scope);
        }

        $assigned_var_ids = $try_context->assigned_var_ids;
        $context->assigned_var_ids = [];

        $was_inside_try = $context->inside_try;
        $outer_try_scope = $context->try_scope;
        $try_scope = self::createTryScope($statements_analyzer, $stmt, $old_context);

        $context->inside_try = true;
        $context->try_scope = $try_scope;

        // a try nested in the body leaves through the finally of this one too
        $outer_finally_scope = $context->finally_scope;

        if ($outer_finally_scope === null && $outer_try_scope === null) {
            $context->types_assigned_in_try = [];
        }

        $context->finally_scope = $try_context->finally_scope;

        if ($statements_analyzer->analyze($stmt->stmts, $context) === false) {
            return false;
        }

        $try_end_context = clone $context;

        $context->finally_scope = $outer_finally_scope;
        $context->inside_try = $was_inside_try;
        $context->try_scope = $outer_try_scope;

        $context->has_returned = false;
        $context->included_files = [];

        // the contexts of the catches are cloned from the one before the try: the references the try body rebinds
        // stay bound there
        $try_context->detachReferencesReboundIn($context, $statements_analyzer, $stmt->stmts);
        // an exception may be thrown while one released before the try is bound back
        $try_context->released_references = Context::withoutReferencesReboundIn(
            $try_context->released_references,
            $stmt->stmts,
        );

        $try_block_control_actions = ScopeAnalyzer::getControlActions(
            $stmt->stmts,
            $statements_analyzer->node_data,
            [],
        );

        // the code after the try is only reached through a catch
        $try_block_never_completes = ScopeAnalyzer::leavesScope($try_block_control_actions);

        $newly_assigned_var_ids = $context->assigned_var_ids;

        $context->assigned_var_ids = array_merge(
            $assigned_var_ids,
            $newly_assigned_var_ids,
        );

        // the finally is entered from anywhere in the body only by an exception no catch takes: when they take every
        // one, it is entered from where the body ends and from the catches
        $catches_all = TryScope::areCatchingEveryException($try_scope->catch_classes);

        // the try body and each catch going on may leave a mixed variable with the value of another assignment
        $mixed_assignment_offsets = $try_block_never_completes
            ? []
            : StatementsAnalyzer::getMixedAssignmentOffsets($context);

        $checks_of_try = self::addVarsOfBodyToTryContext($try_context, $context, $old_context);

        if ($try_context->finally_scope) {
            self::addVarsOfBodyToFinally(
                $try_context->finally_scope,
                // a statement of the body that leaves it for the finally takes the variables as they are there
                $catches_all && !self::leavesThroughFinally($stmt->stmts)
                    ? $try_end_context->vars_in_scope
                    : $context->vars_in_scope,
                $codebase,
            );
        }

        $try_context->vars_possibly_in_scope = $context->vars_possibly_in_scope;
        // what was checked before the try does not hold in a catch for a variable the body changed
        $try_scope->addChanges($context->parent_remove_vars);
        $try_context->markVarsChangedWith($try_scope->parent_remove_vars);
        $try_context->possibly_thrown_exceptions = $context->possibly_thrown_exceptions;

        $try_leaves_loop = $context->loop_scope && ScopeAnalyzer::leavesScope($context->loop_scope->final_actions);

        // a variable the body assigns only right before a return, which can't throw, is never seen so by a catch
        $assigned_before_a_return = self::getVarsOnlyAssignedBeforeAReturn($stmt->stmts);
        $newly_assigned_var_ids = array_diff_key($newly_assigned_var_ids, $assigned_before_a_return);

        // a variable the body assigns and then unsets may still be set where an exception leaves the body
        foreach ($newly_assigned_var_ids as $var_id => $_) {
            $try_context->vars_possibly_in_scope[$var_id] = true;
        }

        // a branch of the body keeps the clauses that hold at its end, not where an exception may leave it
        $unseen_changes = array_intersect_key($context->parent_remove_vars, $assigned_before_a_return);

        // at this point we have two contexts – $context, in which it is assumed that everything was fine,
        // and $try_context - which allows all variables to have the union of the values before and after
        // the try was applied
        $original_context = clone $try_context;

        self::addOverwrittenNodes($original_context->vars_in_scope, $try_scope);

        if ($try_context->finally_scope) {
            self::addOverwrittenNodes($try_context->finally_scope->vars_in_scope, $try_scope);
        }

        $finally_vars_possibly_in_scope = $try_context->vars_possibly_in_scope;

        // the code after the try is reached only where the checks of the body were made unless a catch goes on
        $definitely_newly_assigned_var_ids = $newly_assigned_var_ids + $checks_of_try;
        $defined_var_ids = $definitely_newly_assigned_var_ids;
        $continuing_catch_contexts = [];

        // what the catches throw runs the finally and leaves the try
        $try_scope->catch_classes = [];

        foreach ($stmt->catches as $i => $catch) {
            $catch_context = self::createCatchContext(
                $statements_analyzer,
                $stmt,
                $i,
                $try_scope,
                $context,
                $original_context,
                $old_context,
                $newly_assigned_var_ids,
            );

            $added_suppressions = array_values(
                array_diff(self::ISSUES_SUPPRESSED_IN_CATCHES, $statements_analyzer->getSuppressedIssues()),
            );
            $statements_analyzer->addSuppressedIssues($added_suppressions);

            self::rememberArraysBeforeItemWritesInCatch(
                $catch_context,
                $try_end_context,
                $old_context,
                $try_scope,
                $codebase,
            );

            if ($catches_all && $try_context->finally_scope) {
                self::addVarsOfCatchToFinally(
                    $try_context->finally_scope,
                    $catch,
                    $catch_context,
                    $old_context,
                    $codebase,
                );
            }

            $old_catch_assigned_var_ids = $catch_context->assigned_var_ids;

            $catch_context->assigned_var_ids = [];

            $statements_analyzer->analyze($catch->stmts, $catch_context);

            // once the catch is analysed, a call that never returns is known
            $catch_actions = ScopeAnalyzer::getControlActions(
                $catch->stmts,
                $statements_analyzer->node_data,
                [],
            );

            $statements_analyzer->removeSuppressedIssues($added_suppressions);

            /** @var array<string, bool> */
            $new_catch_assigned_var_ids = $catch_context->assigned_var_ids;

            $catch_context->assigned_var_ids += $old_catch_assigned_var_ids;

            foreach (array_diff_key($try_scope->caught_types, $new_catch_assigned_var_ids) as $var_id => $type) {
                self::addTypeToFinally($catch_context, $var_id, $type, $codebase);
            }

            if ($catch_context->collect_exceptions) {
                $context->mergeExceptions($catch_context);
            }

            $catch_doesnt_leave_parent_scope = !ScopeAnalyzer::leavesScope($catch_actions);

            // a catch that breaks or continues goes on after the loop or switch around the try
            if (array_diff($catch_actions, [ScopeAnalyzer::ACTION_END, ScopeAnalyzer::ACTION_RETURN]) !== []) {
                $context->removeClausesOfVarsChangedIn($catch_context);
            }

            if ($catch_doesnt_leave_parent_scope) {
                if ($continuing_catch_contexts === []) {
                    self::dropClausesOfBody($context, $old_context, $newly_assigned_var_ids, $unseen_changes);
                }

                self::mergeContinuingCatch(
                    $context,
                    $catch_context,
                    $original_context->parent_remove_vars,
                    $try_block_never_completes,
                    $continuing_catch_contexts === [],
                );
                $continuing_catch_contexts[] = $catch_context;

                $mixed_assignment_offsets = array_merge_recursive(
                    $mixed_assignment_offsets,
                    StatementsAnalyzer::getMixedAssignmentOffsets($catch_context),
                );

                $definitely_newly_assigned_var_ids = array_intersect_key(
                    $new_catch_assigned_var_ids,
                    $definitely_newly_assigned_var_ids,
                );

                // the catch assigns them, or makes sure they are set: `if (!isset($x)) { $x = 3; }`
                foreach ($defined_var_ids as $var_id => $_) {
                    if (!isset($new_catch_assigned_var_ids[$var_id])
                        && !self::isDefined($catch_context, $var_id)
                    ) {
                        unset($defined_var_ids[$var_id]);
                    }
                }

                // an exception thrown after this try takes them to the catches around it, even from a branch that never
                // reaches the end of their body
                foreach (array_intersect_key(
                    $catch_context->vars_in_scope,
                    $try_scope->var_ids_changed_before_catch,
                ) as $var_id => $type) {
                    $outer_try_scope?->addOverwrittenNodes($var_id, $type->parent_nodes);
                }
            } else {
                // a catch that leaves still runs the finally block, but the code after the try is not reached from it
                $finally_vars_possibly_in_scope += $catch_context->vars_possibly_in_scope;
            }

            $try_context->finally_scope?->addVarsAtExit($catch_context->vars_in_scope, $statements_analyzer->codebase);
        }

        if ($continuing_catch_contexts !== []) {
            // after the try, the records of the body hold only merged with those of the catches that go on
            IfElseAnalyzer::mergeArraysBeforeItemWrites(
                $context,
                $try_block_never_completes
                    ? $continuing_catch_contexts
                    : [$try_end_context, ...$continuing_catch_contexts],
                $old_context->vars_in_scope,
                $codebase,
            );
        }

        if ($context->loop_scope
            && !$try_leaves_loop
            && !in_array(ScopeAnalyzer::ACTION_NONE, $context->loop_scope->final_actions, true)
        ) {
            $context->loop_scope->final_actions[] = ScopeAnalyzer::ACTION_NONE;
        }

        // a variable the body assigns and a catch that goes on neither assigns nor makes sure is set is only possibly
        // assigned after the try
        foreach (array_diff_key($newly_assigned_var_ids, $defined_var_ids) as $var_id => $_) {
            if (!isset($assigned_var_ids[$var_id])) {
                unset($context->assigned_var_ids[$var_id]);
            }

            $context->possibly_assigned_var_ids[$var_id] = true;
        }

        // before the finally, which may assign them again
        $jumps_back = $statements_analyzer->addVarsOfJumpsBack(
            $stmt,
            $context,
            $old_context->parent_remove_vars,
            $definitely_newly_assigned_var_ids,
        );

        $finally_has_returned = false;

        if ($stmt->finally && $try_context->finally_scope) {
            $finally_has_returned = self::analyzeFinally(
                $statements_analyzer,
                $stmt->finally,
                $context,
                $old_context,
                $try_context->finally_scope,
                $try_scope,
                $finally_vars_possibly_in_scope,
            );
        }

        if (!$stmt->finally) {
            self::setMixedAssignmentOffsets($context, $mixed_assignment_offsets);
        }

        self::defineVars($context, $defined_var_ids);

        $context->mergeExceptions($old_context);

        $context->has_returned = ($try_block_never_completes && $continuing_catch_contexts === [] && !$jumps_back)
            || $finally_has_returned;

        if ($stmt->finally && $context->has_returned) {
            $statements_analyzer->markVariablesLeftToIncludersUsed($context);
        }

        return null;
    }

    /**
     * A break leaving a switch around the try runs the finally first: what the breaks in the try and its catches hold
     * is set aside until the finally is analyzed
     *
     * @return list<array{CaseScope, ?array<string, Union>, int}> each case a break may leave, with what its breaks
     *                                                           before the try hold and how many break reference
     *                                                           snapshots were already recorded
     */
    private static function setAsideBreaks(?CaseScope $case_scope): array
    {
        $case_scopes = [];

        while ($case_scope) {
            $case_scopes[] = [
                $case_scope,
                $case_scope->break_vars,
                count($case_scope->references_in_scope_at_breaks),
            ];
            $case_scope->break_vars = null;
            $case_scope = $case_scope->outer_case_scope;
        }

        return $case_scopes;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function createTryScope(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\TryCatch $stmt,
        Context $old_context,
    ): TryScope {
        $codebase = $statements_analyzer->codebase;

        $try_scope = new TryScope($old_context);
        $try_scope->outer = $old_context->try_scope;
        $try_scope->has_finally = $stmt->finally !== null;

        foreach ($stmt->catches as $catch_i => $catch) {
            foreach ($catch->types as $catch_type) {
                $catch_class = $codebase->classlikes->getUnAliasedNameLc(
                    ClassLikeAnalyzer::getFQCLNFromNameObject($catch_type, $statements_analyzer->getAliases()),
                );

                $try_scope->catch_classes[] = $catch_class;
                $try_scope->catch_classes_by_catch[$catch_i][] = $catch_class;
            }
        }

        return $try_scope;
    }

    /**
     * An exception may be thrown before an assignment of the body: where it leads, the variables may hold the values
     * they had before it
     *
     * @param array<string, Union> $vars_in_scope
     * @param-out array<string, Union> $vars_in_scope
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function addOverwrittenNodes(array &$vars_in_scope, TryScope $try_scope): void
    {
        foreach ($try_scope->overwritten_parent_nodes as $var_id => $overwritten_parent_nodes) {
            if (isset($vars_in_scope[$var_id])) {
                $vars_in_scope[$var_id] = $vars_in_scope[$var_id]->setParentNodes(
                    $vars_in_scope[$var_id]->parent_nodes + $overwritten_parent_nodes,
                );
            }
        }
    }

    /**
     * @param array<string, list<int>> $mixed_assignment_offsets the assignments whose value each mixed variable may
     *                                                           hold after the try
     */
    private static function setMixedAssignmentOffsets(Context $context, array $mixed_assignment_offsets): void
    {
        foreach ($mixed_assignment_offsets as $var_id => $offsets) {
            unset($context->branch_assigned_var_offsets[$var_id]);

            if (isset($context->assigned_var_ids[$var_id], $context->vars_in_scope[$var_id])
                && $context->vars_in_scope[$var_id]->hasMixed()
            ) {
                $context->branch_assigned_var_offsets[$var_id] = [
                    $context->assigned_var_ids[$var_id],
                    array_values(array_unique($offsets)),
                ];
            }
        }
    }

    /**
     * @param array<string, Union> $vars_in_scope
     */
    private static function addVarsOfBodyToFinally(
        FinallyScope $finally_scope,
        array $vars_in_scope,
        Codebase $codebase,
    ): void {
        foreach ($vars_in_scope as $var_id => $type) {
            // what an item or a property held before the try is not known, so what the end of the body gives it is not
            // all it may hold: the type of what it belongs to tells
            if (!isset($finally_scope->vars_in_scope[$var_id]) && FinallyScope::isUnknownBeforeTry($var_id)) {
                continue;
            }

            $finally_scope->vars_in_scope[$var_id] = Type::combineUnionTypes(
                $finally_scope->vars_in_scope[$var_id] ?? null,
                $type,
                $codebase,
            );
        }
    }

    /**
     * The code after the try is also reached from a catch that goes on, which an exception thrown anywhere in the body
     * enters: the clauses of the body hold only where it ended normally
     *
     * @param array<string, int> $newly_assigned_var_ids
     * @param array<string, int> $unseen_changes the changes of the body that no exception leaves it after
     */
    private static function dropClausesOfBody(
        Context $context,
        Context $old_context,
        array $newly_assigned_var_ids,
        array $unseen_changes,
    ): void {
        $context->clauses = $old_context->clauses;
        // the clauses from before the try may name the keys of a list that changed since
        $context->releaseKeysReleasedOn(
            $context->list_key_bound_lists,
            [[$context->parent_remove_vars, $context->vars_in_scope]],
            $old_context->parent_remove_vars,
        );

        foreach ($newly_assigned_var_ids as $assigned_var_id => $_) {
            $context->removeVarFromConflictingClauses($assigned_var_id);
        }

        $context->removeClausesOfVarsChangedSince($unseen_changes + $old_context->parent_remove_vars);
    }

    /**
     * @param array<PhpParser\Node\Stmt> $try_stmts
     * @param list<string> $catch_classes
     * @param list<string> $earlier_catch_classes the ones of the catches before this one
     * @return array<string, true> the variables changed where an exception the catch takes is thrown
     */
    private static function addThrownVarsToCatch(
        StatementsAnalyzer $statements_analyzer,
        array $try_stmts,
        TryScope $try_scope,
        array $catch_classes,
        array $earlier_catch_classes,
        Context $catch_context,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $changed_var_ids = [];

        // what a branch that throws assigned is there for the catches that can take its exception, also those that
        // never go on
        foreach ($try_scope->throws as $throw) {
            // a catch before this one takes it
            if (ThrowAnalyzer::isAlwaysCaught($codebase, $earlier_catch_classes, $throw['type'])) {
                continue;
            }

            $thrown_vars_in_scope = TryScope::getVarsAfterFinallyBlocks(
                $throw['vars_in_scope'],
                $throw['left_try_scopes'],
            );

            if ($thrown_vars_in_scope === null) {
                continue;
            }

            if (!array_any(
                $catch_classes,
                static fn(string $catch_class): bool
                    => ThrowAnalyzer::mayBeCaughtBy($codebase, $throw['type'], $catch_class),
            )) {
                continue;
            }

            $catch_context->detachReferencesReboundWhere(
                $throw['references_in_scope'],
                $statements_analyzer,
                $try_stmts,
            );

            foreach ($thrown_vars_in_scope as $try_var_id => $type) {
                self::addThrownTypeToCatch($catch_context, $try_var_id, $type, $type, $codebase);
                $changed_var_ids[$try_var_id] = true;
            }
        }

        // what the variables hold where the body may throw, also when it assigns them again later
        foreach ($try_scope->thrown_types as $var_id => $type) {
            self::addThrownTypeToCatch(
                $catch_context,
                $var_id,
                $type,
                // a variable the body assigns only in a branch that returns
                $type->setPossiblyUndefined(true, true),
                $codebase,
            );
        }

        return $changed_var_ids;
    }

    /**
     * Where an exception leaves the body, the variables hold what they held before it or at its end
     *
     * @return array<string, true> the checks the body made
     */
    private static function addVarsOfBodyToTryContext(
        Context $try_context,
        Context $context,
        Context $old_context,
    ): array {
        $checks_of_try = [];

        foreach ($context->vars_in_scope as $var_id => $type) {
            if (!isset($try_context->vars_in_scope[$var_id])) {
                $try_context->vars_in_scope[$var_id] = $type;
                $is_check = ($var_id[0] ?? '') === '#';

                if ($is_check && !$type->possibly_undefined) {
                    $checks_of_try[$var_id] = true;
                }

                // a property that was fetched in the try is not a variable that may have not been defined, and neither
                // is a remembered call: a catch that lacks it drops it where the code after the try is merged
                $context->vars_in_scope[$var_id] = self::isRememberedCallId($var_id)
                    || (self::isProperty($var_id) && !$is_check)
                    ? $type
                    : $type->setPossiblyUndefined(true, true);
            } else {
                $try_context->vars_in_scope[$var_id] = Type::combineUnionTypes(
                    $try_context->vars_in_scope[$var_id],
                    $type,
                );
            }
        }

        // what the try forgot by assigning its object or array isn't known where an exception leaves it either
        foreach ($old_context->getItemsForgottenIn($context, $old_context->parent_remove_vars) as $forgotten_var_id) {
            $try_context->remove($forgotten_var_id, false);

            if ($try_context->finally_scope) {
                unset($try_context->finally_scope->vars_in_scope[$forgotten_var_id]);
            }
        }

        return $checks_of_try;
    }

    /**
     * @param array<string, int> $newly_assigned_var_ids
     */
    private static function createCatchContext(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\TryCatch $stmt,
        int $catch_index,
        TryScope $try_scope,
        Context $context,
        Context $original_context,
        Context $old_context,
        array $newly_assigned_var_ids,
    ): Context {
        $catch_context = clone $original_context;
        $catch_context->has_returned = false;
        $catch_context->try_scope = $try_scope;

        // an exception this catch throws takes them to the catches around the try
        $try_scope->var_ids_changed_before_catch = $newly_assigned_var_ids + self::addThrownVarsToCatch(
            $statements_analyzer,
            $stmt->stmts,
            $try_scope,
            $try_scope->catch_classes_by_catch[$catch_index],
            array_merge(...array_slice($try_scope->catch_classes_by_catch, 0, $catch_index)),
            $catch_context,
        );

        // a variable the body assigns in a branch that returns or throws is not in the assigned ids at the end of
        // the body, but a remembered call on it may still be stale in the catch
        $reassigned_var_ids = $try_scope->var_ids_changed_before_catch
            + array_fill_keys(array_keys($try_scope->thrown_types), true);

        self::addVarsBeforeTryToCatch($catch_context, $old_context, $newly_assigned_var_ids, $reassigned_var_ids);
        self::enterCatch(
            $statements_analyzer,
            $stmt,
            $stmt->catches[$catch_index],
            $catch_context,
            $context,
            $original_context,
        );

        return $catch_context;
    }

    private static function enterCatch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\TryCatch $stmt,
        PhpParser\Node\Stmt\Catch_ $catch,
        Context $catch_context,
        Context $context,
        Context $original_context,
    ): void {
        $fq_catch_classes = self::getCaughtClasses(
            $statements_analyzer,
            $stmt,
            $catch,
            $context,
            $original_context->check_classes,
        );

        self::removeCaughtExceptions(
            $fq_catch_classes,
            [$original_context, $context],
            $catch_context,
            $statements_analyzer->codebase,
        );

        // discard all clauses because crazy stuff may have happened in try block
        $catch_context->clauses = [];

        if ($catch->var) {
            self::assignCaughtException(
                $statements_analyzer,
                $catch->var,
                $fq_catch_classes,
                $catch_context,
                $context,
            );
        }
    }

    /**
     * What the body and every catch that goes on assign is defined after the try
     *
     * @param array<string, bool|int> $var_ids
     */
    private static function defineVars(Context $context, array $var_ids): void
    {
        foreach ($var_ids as $var_id => $_) {
            if (isset($context->vars_in_scope[$var_id])) {
                if ($context->vars_in_scope[$var_id]->possibly_undefined_from_try) {
                    $context->vars_in_scope[$var_id] =
                        $context->vars_in_scope[$var_id]->setPossiblyUndefined(
                            false,
                            false,
                        );
                }
            }
        }
    }

    /**
     * @psalm-mutation-free
     */
    private static function isDefined(Context $context, string $var_id): bool
    {
        $type = $context->vars_in_scope[$var_id] ?? null;

        return $type !== null && !$type->possibly_undefined && !$type->possibly_undefined_from_try;
    }

    /**
     * A catch is entered from anywhere in the body: the variables may also hold what they held before the try
     *
     * @param array<string, int> $newly_assigned_var_ids
     * @param array<string, mixed> $reassigned_var_ids
     */
    private static function addVarsBeforeTryToCatch(
        Context $catch_context,
        Context $old_context,
        array $newly_assigned_var_ids,
        array $reassigned_var_ids,
    ): void {
        foreach ($catch_context->vars_in_scope as $var_id => $type) {
            // a call the body made may not have run where the exception was thrown, and a call whose argument the
            // body reassigned may hold the value from before the reassignment: the catch does not know either
            if (self::isRememberedCallId($var_id)
                && (!isset($old_context->vars_in_scope[$var_id])
                    || self::dependsOnAnyVarId($var_id, $reassigned_var_ids))
            ) {
                unset($catch_context->vars_in_scope[$var_id]);
            } elseif (!isset($old_context->vars_in_scope[$var_id])
                && ($var_id[0] ?? '') !== '#'
                && (str_contains($var_id, '->') || str_contains($var_id, '::$'))
                && !str_contains($var_id, '[')
            ) {
                // a property or a memoized call is not a variable that may not be defined: what the body only
                // fetched or checked is not known where it threw, what it assigned is
                if (isset($newly_assigned_var_ids[$var_id])) {
                    $catch_context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(
                        $type->possibly_undefined,
                        false,
                    );
                } else {
                    unset($catch_context->vars_in_scope[$var_id]);
                }
            } elseif (!isset($old_context->vars_in_scope[$var_id])) {
                $catch_context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(
                    $catch_context->vars_in_scope[$var_id]->possibly_undefined,
                    true,
                );
            } else {
                $catch_context->vars_in_scope[$var_id] = Type::combineUnionTypes(
                    $type,
                    $old_context->vars_in_scope[$var_id],
                );
            }
        }
    }

    /**
     * The code after the try is also reached from the end of the catch
     *
     * @param array<string, int> $parent_remove_vars what the catch started with
     */
    private static function mergeContinuingCatch(
        Context $context,
        Context $catch_context,
        array $parent_remove_vars,
        bool $try_block_never_completes,
        bool $is_first_continuing_catch,
    ): void {
        $context->mergeVariableChecks($catch_context);
        $context->intersectNullArrayOffsets($catch_context);
        $context->intersectReleasedReferences($catch_context);

        // when the try block always ends, the first catch that goes on gives the variables, and the other
        // ones are combined with it
        $gives_the_variables = $try_block_never_completes && $is_first_continuing_catch;

        if ($try_block_never_completes && !$is_first_continuing_catch) {
            foreach ($context->vars_in_scope as $var_id => $type) {
                if (!isset($catch_context->vars_in_scope[$var_id])) {
                    $context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true, true);
                }
            }
        }

        // a remembered call this catch does not have is not known after the try either
        foreach ($context->vars_in_scope as $var_id => $_) {
            if (self::isRememberedCallId($var_id) && !isset($catch_context->vars_in_scope[$var_id])) {
                unset($context->vars_in_scope[$var_id]);
            }
        }

        foreach ($catch_context->vars_in_scope as $var_id => $type) {
            if ($gives_the_variables) {
                $context->vars_in_scope[$var_id] = $type;
            } elseif ($try_block_never_completes) {
                if (isset($context->vars_in_scope[$var_id])) {
                    $context->vars_in_scope[$var_id] = Type::combineUnionTypes($context->vars_in_scope[$var_id], $type);
                } elseif (!self::isRememberedCallId($var_id)) {
                    // a remembered call that only this catch knows is not added: the catches before it do not
                    $context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true, true);
                }
            } elseif (isset($context->vars_in_scope[$var_id])) {
                $context->vars_in_scope[$var_id] = Type::combineUnionTypes(
                    $context->vars_in_scope[$var_id],
                    $type,
                );
            }
        }

        // what a catch that goes on forgot by assigning its object or array isn't known after the try
        foreach ($context->getItemsForgottenIn(
            $catch_context,
            $parent_remove_vars,
        ) as $forgotten_var_id) {
            $context->remove($forgotten_var_id, false);
        }

        $context->vars_possibly_in_scope = array_merge(
            $catch_context->vars_possibly_in_scope,
            $context->vars_possibly_in_scope,
        );

        // what a catch that goes on assigns is possibly assigned after the try
        $context->possibly_assigned_var_ids += $catch_context->possibly_assigned_var_ids;
    }

    /**
     * @param non-empty-list<string> $fq_catch_classes
     * @param list<Context> $contexts the ones the exceptions the catch takes no longer leave
     */
    private static function removeCaughtExceptions(
        array $fq_catch_classes,
        array $contexts,
        Context $catch_context,
        Codebase $codebase,
    ): void {
        if (!$catch_context->collect_exceptions) {
            return;
        }

        foreach ($catch_context->possibly_thrown_exceptions as $exception_fqcln => $_) {
            foreach ($fq_catch_classes as $fq_catch_class) {
                if (strtolower($exception_fqcln) === strtolower($fq_catch_class)
                    || ($codebase->classOrInterfaceExists($exception_fqcln, null, $catch_context)
                        && TypeExpander::isOrExtends($codebase, $exception_fqcln, $fq_catch_class))
                ) {
                    foreach ($contexts as $context) {
                        unset($context->possibly_thrown_exceptions[$exception_fqcln]);
                    }

                    break;
                }
            }
        }

        $catch_context->possibly_thrown_exceptions = [];
    }

    /**
     * Adds what a variable holds where the body may throw to what it holds in a catch
     *
     * @param Union $type_if_unknown what a variable the catch does not know yet holds
     */
    private static function addThrownTypeToCatch(
        Context $catch_context,
        string $var_id,
        Union $type,
        Union $type_if_unknown,
        Codebase $codebase,
    ): void {
        if (isset($catch_context->vars_in_scope[$var_id])) {
            $catch_context->vars_in_scope[$var_id] = Type::combineUnionTypes(
                $catch_context->vars_in_scope[$var_id],
                $type,
                $codebase,
            );
        } elseif (preg_match('/^\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $var_id) === 1) {
            // the other ones (properties, array items) have a type without being in scope
            $catch_context->vars_in_scope[$var_id] = $type_if_unknown;
            $catch_context->vars_possibly_in_scope[$var_id] = true;
        }
    }

    /**
     * @return non-empty-list<string>
     */
    private static function getCaughtClasses(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\TryCatch $stmt,
        PhpParser\Node\Stmt\Catch_ $catch,
        Context $context,
        bool $check_classes,
    ): array {
        $codebase = $statements_analyzer->codebase;

        $fq_catch_classes = [];

        if (!$catch->types) {
            throw new UnexpectedValueException('Very bad');
        }

        foreach ($catch->types as $catch_type) {
            $fq_catch_class = ClassLikeAnalyzer::getFQCLNFromNameObject(
                $catch_type,
                $statements_analyzer->getAliases(),
            );

            $fq_catch_class = $codebase->classlikes->getUnAliasedName($fq_catch_class);

            if ($codebase->alter_code && $fq_catch_class) {
                $codebase->classlikes->handleClassLikeReferenceInMigration(
                    $codebase,
                    $statements_analyzer,
                    $catch_type,
                    $fq_catch_class,
                    $context,
                );
            }

            if ($check_classes) {
                ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                    $statements_analyzer,
                    $fq_catch_class,
                    new CodeLocation($statements_analyzer, $catch_type, $context->include_location),
                    $context,
                    $statements_analyzer->getSuppressedIssues(),
                    new ClassLikeNameOptions(true, context: $context),
                );
            }

            if ($codebase->classOrInterfaceExists($fq_catch_class, null, $context)
                && !TypeExpander::isOrExtends($codebase, $fq_catch_class, 'Throwable')
                && !$codebase->classlikes->hasUnknownParent($fq_catch_class)
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidCatch(
                        'Class/interface ' . $fq_catch_class . ' cannot be caught',
                        new CodeLocation($statements_analyzer, $stmt),
                        $fq_catch_class,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            if ($check_classes) {
                self::checkCaughtBefore($statements_analyzer, $stmt, $catch, $catch_type, $fq_catch_class, $context);
            }

            $fq_catch_classes[] = $fq_catch_class;
        }

        return $fq_catch_classes;
    }

    /**
     * A class an earlier catch of the try takes, itself or as a parent, never reaches this catch
     */
    private static function checkCaughtBefore(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\TryCatch $stmt,
        PhpParser\Node\Stmt\Catch_ $catch,
        PhpParser\Node\Name $catch_type,
        string $fq_catch_class,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if (!$codebase->classOrInterfaceExists($fq_catch_class, null, $context)) {
            return;
        }

        foreach ($stmt->catches as $earlier_catch) {
            if ($earlier_catch === $catch) {
                return;
            }

            foreach ($earlier_catch->types as $earlier_catch_type) {
                $earlier_catch_class = $codebase->classlikes->getUnAliasedName(
                    ClassLikeAnalyzer::getFQCLNFromNameObject($earlier_catch_type, $statements_analyzer->getAliases()),
                );

                if ($codebase->classOrInterfaceExists($earlier_catch_class, null, $context)
                    && $codebase->analysis_php_version_id
                        >= (self::NATIVE_PARENTS_NEWER_THAN_SUBCLASSES[strtolower($earlier_catch_class)] ?? 0)
                    && TypeExpander::isOrExtends($codebase, $fq_catch_class, $earlier_catch_class)
                ) {
                    IssueBuffer::maybeAdd(
                        new UnreachableCatch(
                            $fq_catch_class . ' is already caught by the earlier catch of ' . $earlier_catch_class,
                            new CodeLocation($statements_analyzer, $catch_type, $context->include_location),
                            $fq_catch_class,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );

                    return;
                }
            }
        }
    }

    /**
     * @param non-empty-list<string> $fq_catch_classes
     */
    private static function assignCaughtException(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $var,
        array $fq_catch_classes,
        Context $catch_context,
        Context $context,
    ): void {
        if (!is_string($var->name)
            || ($var->name === 'this' && IssueBuffer::acceptsOrRecords(
                new InvalidScope(
                    'Cannot re-assign $this',
                    new CodeLocation($statements_analyzer, $var),
                ),
                $statements_analyzer->getSuppressedIssues(),
            ))
        ) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $catch_var_id = '$' . $var->name;

        // a closure binds the variable it captured by reference
        AssignmentAnalyzer::markCapturedByRefWrite($statements_analyzer, $catch_context, $var);

        $catch_context->vars_in_scope[$catch_var_id] = new Union(
            array_map(
                static fn(string $fq_catch_class): TNamedObject => new TNamedObject(
                    $fq_catch_class,
                    false,
                    false,
                    $codebase->interfaceExists($fq_catch_class, null, $context)
                        && !TypeExpander::isOrExtends($codebase, $fq_catch_class, 'Throwable')
                            ? ['Throwable' => new TNamedObject('Throwable')]
                            : [],
                ),
                $fq_catch_classes,
            ),
        );

        // removes dependent vars from $context
        $catch_context->removeDescendents(
            $catch_var_id,
            $catch_context->vars_in_scope[$catch_var_id],
            $catch_context->vars_in_scope[$catch_var_id],
            $statements_analyzer,
        );

        $catch_context->vars_possibly_in_scope[$catch_var_id] = true;

        $location = new CodeLocation($statements_analyzer, $var);

        if (!$statements_analyzer->hasVariable($catch_var_id)) {
            $statements_analyzer->registerVariable(
                $catch_var_id,
                $location,
                $catch_context->branch_point,
            );
        } else {
            $statements_analyzer->registerVariableAssignment(
                $catch_var_id,
                $location,
            );
        }

        if ($statements_analyzer->data_flow_graph) {
            $catch_var_node = DataFlowNode::getForAssignment($catch_var_id, $location);

            $catch_context->vars_in_scope[$catch_var_id] =
                $catch_context->vars_in_scope[$catch_var_id]->addParentNodes([
                    $catch_var_node->id => $catch_var_node,
                ])
            ;

            $statements_analyzer->data_flow_graph->addPath(
                $catch_var_node,
                DataFlowNode::getForVariableUse(),
                'variable-use',
            );
        }

        ArrayAssignmentAnalyzer::updateArraysHoldingBoundItem(
            $statements_analyzer,
            $catch_context,
            $catch_var_id,
            $location,
        );

        $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        if ($taint_flow_graph) {
            // the analysis does not follow an exception from where it is thrown to where it is caught: what
            // it holds (its message, the arguments in its trace) may come from any data, which dumping it
            // (print_r(), var_export()) prints. The variable's own node is the source: a node specialized to
            // the catch would make the calls on the exception specialized to it, which every call of the
            // same method elsewhere reaches through their shared node.
            $taint_flow_graph->addSource(
                DataFlowNode::getForAssignment($catch_var_id, $location)->setTaints(
                    $statements_analyzer->codebase->getInputTaints(),
                ),
            );
        }
    }

    /**
     * @param array<string, bool> $vars_possibly_in_scope the ones where the body or a catch may enter the finally
     * @return bool whether the finally always leaves
     */
    private static function analyzeFinally(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Finally_ $finally,
        Context $context,
        Context $old_context,
        FinallyScope $finally_scope,
        TryScope $try_scope,
        array $vars_possibly_in_scope,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        $finally_context = clone $context;
        $finally_context->inside_finally = true;
        $finally_context->vars_possibly_in_scope += $vars_possibly_in_scope;

        $finally_context->assigned_var_ids = [];
        $finally_context->possibly_assigned_var_ids = [];
        $finally_context->possibly_thrown_exceptions = [];

        // __clone() only separates the variables of a context with references
        $finally_context->vars_in_scope = $finally_context->references_in_scope === []
            ? Context::copyVarsWithoutReferences($finally_scope->vars_in_scope)
            : $finally_scope->vars_in_scope;

        // the finally may run from anywhere in the body: dropped without marking them changed, the clauses
        // still hold after the try, which is only reached from the end of the body or of a catch
        foreach ($context->parent_remove_vars as $var_id => $stamp) {
            if (($old_context->parent_remove_vars[$var_id] ?? null) !== $stamp) {
                $finally_context->clauses = Context::filterClauses($var_id, $finally_context->clauses);
            }
        }

        // the state the code after the try starts from: the end of the try or of a catch that goes on
        $post_try_context = clone $context;
        $post_try_context->inside_finally = true;
        $post_try_context->assigned_var_ids = [];
        $post_try_context->possibly_assigned_var_ids = [];

        $try_scope->addChanges($context->parent_remove_vars);
        $finally_context->parent_remove_vars = $try_scope->parent_remove_vars;
        $vars_possibly_in_scope_before_finally = $finally_context->vars_possibly_in_scope;

        // the breaks in the finally record their own state, apart from the ones that still have to go through it
        $pending_breaks = [];

        foreach ($finally_scope->case_scopes as [$case_scope, , $references_count_before_try]) {
            $pending_breaks[] = [
                $case_scope->break_vars,
                array_splice($case_scope->references_in_scope_at_breaks, $references_count_before_try),
            ];
            $case_scope->break_vars = null;
        }

        $vars_at_finally_start = $finally_context->vars_in_scope;

        $statements_analyzer->analyze($finally->stmts, $finally_context);

        // the code after the try is not reached from where a throw or a return left it: only what the finally
        // changed is
        $finally_context->parent_remove_vars = array_diff_assoc(
            $finally_context->parent_remove_vars,
            $try_scope->parent_remove_vars,
        );

        ClosureAnalyzer::addCapturedByRefTypesAfterFinally(
            $statements_analyzer,
            $finally_scope,
            $finally_context,
        );

        // after the try, a variable the finally assigns holds what the block leaves from that state: the types
        // $finally_context ends with come from the exceptions that go through it too
        $finally_assigned_var_ids = $finally_context->assigned_var_ids
            + $finally_context->possibly_assigned_var_ids;

        // a variable the finally only narrows or proves set, by a check that leaves the block where it fails, is so
        // after the try too, and so is a property or an item only the finally reads, or only the try and the finally
        // (the finally does not start from what the try knows of it); a plain variable only the finally knows is one a
        // catch that leaves defines
        $finally_narrowed_var_ids = array_filter(
            $finally_context->vars_in_scope,
            static fn(Union $type, string $var_id): bool => !isset($finally_assigned_var_ids[$var_id])
                && (isset($vars_at_finally_start[$var_id])
                    ? isset($context->vars_in_scope[$var_id])
                        && ($vars_at_finally_start[$var_id]->getId() !== $type->getId()
                            || ($vars_at_finally_start[$var_id]->possibly_undefined && !$type->possibly_undefined))
                    : !ExpressionIdentifier::isPlainVarId($var_id)
                        && (!isset($context->vars_in_scope[$var_id])
                            || $context->vars_in_scope[$var_id]->getId() !== $type->getId())),
            ARRAY_FILTER_USE_BOTH,
        );

        // the finally does not know, and so does not mark as changed, a property only narrowed in the try: a call that
        // may write it leaves another mark, unless it is static
        if ($finally_assigned_var_ids !== []
            || $finally_narrowed_var_ids !== []
            || array_any(
                $context->vars_in_scope,
                static fn(Union $_, string $var_id): bool => isset($finally_context->parent_remove_vars[$var_id])
                    || (!isset($finally_scope->vars_in_scope[$var_id])
                        && ($finally_context->parent_remove_vars !== [] || str_contains($var_id, '::'))),
            )
        ) {
            self::analyzeFinallyAgain($statements_analyzer, $finally, $post_try_context);
        }

        foreach ($finally_scope->case_scopes as $i => [$case_scope, $break_vars_before_try]) {
            [$break_vars, $break_references_list] = $pending_breaks[$i];

            // a finally that always leaves discards the break
            if ($finally_context->has_returned) {
                $break_vars = null;
            }

            if ($break_vars !== null) {
                $break_vars = self::getVarsAfterFinallyFromBreak(
                    $statements_analyzer,
                    $finally,
                    $context,
                    $case_scope,
                    $break_vars,
                    $break_references_list,
                );
            }

            $case_scope->addEarlierBreakVars($break_vars);
            $case_scope->addEarlierBreakVars($break_vars_before_try);
        }

        // an exception goes on from this finally to the one around it, or to a catch
        if (($context->finally_scope !== null || $context->try_scope !== null) && !$finally_context->has_returned) {
            foreach ($finally_context->vars_in_scope as $var_id => $type) {
                if (isset($context->types_assigned_in_try[$var_id])
                    || $type !== ($old_context->vars_in_scope[$var_id] ?? null)
                ) {
                    self::addTypeToCatches($context, $var_id, $type, $codebase);
                    self::addTypeToFinally($context, $var_id, $type, $codebase);
                }
            }
        }

        // a finally that always leaves discards the exception of the body or of a catch
        if ($finally_context->has_returned) {
            $context->possibly_thrown_exceptions = [];
        }

        $context->mergeExceptions($finally_context);

        // the code after the try runs after the finally
        $context->mergeVariableChecks($finally_context);
        $context->intersectNullArrayOffsets($finally_context);
        $context->intersectReleasedReferences($finally_context);
        $context->removeClausesOfVarsChangedIn($finally_context);

        // a `finally` that leaves replaces the returns before it
        foreach ($finally_context->has_returned ? [] : $finally_scope->returns as $pending_return) {
            $pending_return = $pending_return->afterFinally(
                $finally_context->vars_in_scope,
                $finally_context->assigned_var_ids,
            );

            if ($context->finally_scope !== null) {
                $context->finally_scope->returns[] = $pending_return;
            } else {
                $pending_return->record();
            }
        }

        // a break or a continue lands with what the finally assigned, after the finally around it if it leaves it too
        $vars_possibly_assigned_by_finally = array_diff_key(
            $finally_context->vars_possibly_in_scope,
            $vars_possibly_in_scope_before_finally,
        ) + array_intersect_key($finally_context->vars_possibly_in_scope, $finally_assigned_var_ids);

        foreach ($finally_context->has_returned ? [] : $finally_scope->jump_targets as [$target_loop, $continues]) {
            $target_loop->vars_possibly_in_scope += $vars_possibly_assigned_by_finally;

            if ($continues) {
                $target_loop->addTypesAssignedAfterContinue(
                    array_intersect_key($finally_context->vars_in_scope, $vars_possibly_assigned_by_finally),
                );
            }

            if ($context->finally_scope !== null
                && $context->finally_scope !== $target_loop->loop_parent_context->finally_scope
            ) {
                $context->finally_scope->jump_targets[] = [$target_loop, $continues];
            }
        }

        $try_scope->types_assigned_by_finally = $finally_context->has_returned
            ? null
            : array_intersect_key($finally_context->vars_in_scope, $finally_context->assigned_var_ids);

        // a property a call in the finally may have written holds what the finally narrows it to after the call
        $finally_changed_var_ids = array_diff_assoc(
            $post_try_context->parent_remove_vars,
            $context->parent_remove_vars,
        );

        $finally_changed_var_ids += $finally_narrowed_var_ids;

        foreach ($finally_assigned_var_ids
            + array_intersect_key($finally_changed_var_ids, $post_try_context->vars_in_scope) as $var_id => $_) {
            $type_after_finally = $post_try_context->vars_in_scope[$var_id]
                ?? $finally_context->vars_in_scope[$var_id]
                ?? null;

            if ($type_after_finally !== null) {
                $context->vars_in_scope[$var_id] = $type_after_finally;
                $context->vars_possibly_in_scope[$var_id] = true;
            }
        }

        $context->assigned_var_ids = [...$context->assigned_var_ids, ...$finally_context->assigned_var_ids];
        $context->possibly_assigned_var_ids += $finally_context->possibly_assigned_var_ids;

        // what the finally forgot by assigning its object, array or key isn't known after the try
        $forgotten_var_ids = $context->getItemsForgottenIn($post_try_context, $context->parent_remove_vars);

        // static properties, superglobals and remembered calls too
        foreach ($finally_changed_var_ids as $var_id => $_) {
            if (isset($context->vars_in_scope[$var_id], $post_try_context->vars_possibly_in_scope[$var_id])
                && !isset($post_try_context->vars_in_scope[$var_id])
                && (!ExpressionIdentifier::isPlainVarId($var_id) || VariableFetchAnalyzer::isSuperGlobal($var_id))
            ) {
                $forgotten_var_ids[] = $var_id;
            }
        }

        foreach ($forgotten_var_ids as $forgotten_var_id) {
            $context->remove($forgotten_var_id, false);
            // forgotten, not unset: the scopes around the try forget it too
            $context->vars_possibly_in_scope[$forgotten_var_id] = true;
        }

        return $finally_context->has_returned;
    }

    /**
     * The finally is analyzed from one more state it is entered with, without reporting its issues twice
     */
    private static function analyzeFinallyAgain(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Finally_ $finally,
        Context $context,
    ): void {
        $statements_analyzer->node_data->startTrial();
        $edits_before = IssueBuffer::startDiscardedRecording();
        $taint_flow_graph = $statements_analyzer->codebase->taint_flow_graph;
        $outer_paths = $taint_flow_graph?->startOtherState();

        try {
            $statements_analyzer->analyze($finally->stmts, $context);
        } finally {
            $taint_flow_graph?->endAnalysis($outer_paths);
            IssueBuffer::stopDiscardedRecording($edits_before);
            $statements_analyzer->node_data->rollbackTrial();
        }
    }

    /**
     * What a pending break holds once the finally has run from its state
     *
     * @param array<string, Union> $break_vars
     * @param list<array<string, string>> $break_references_list
     * @return array<string, Union>
     */
    private static function getVarsAfterFinallyFromBreak(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Finally_ $finally,
        Context $context,
        CaseScope $case_scope,
        array $break_vars,
        array $break_references_list,
    ): array {
        $break_references = $break_references_list === []
            ? []
            : array_intersect_assoc(...$break_references_list);

        $break_context = clone $context;
        $break_context->case_scope = null;
        $break_context->inside_finally = true;
        $break_context->assigned_var_ids = [];
        $break_context->possibly_assigned_var_ids = [];
        $break_context->clauses = [];
        $break_context->references_in_scope = $break_references;
        $break_context->referenced_counts = array_count_values($break_references);
        // what changed before the breaks, not on the paths of the try that go on after them
        $break_context->parent_remove_vars = $case_scope->parent_remove_vars_at_breaks;

        // bind variables that were references to each other at the break so a write through one updates the other
        foreach ($break_references as $reference_id => $referenced_id) {
            $referenced_id = $break_context->getReferencedVarId($referenced_id);

            if (isset($break_vars[$reference_id], $break_vars[$referenced_id])) {
                $break_vars[$reference_id] = &$break_vars[$referenced_id];
            }
        }

        $break_context->vars_in_scope = $break_vars;

        self::analyzeFinallyAgain($statements_analyzer, $finally, $break_context);

        foreach ($break_context->assigned_var_ids + $break_context->possibly_assigned_var_ids as $var_id => $_) {
            $case_scope->vars_possibly_in_scope_at_breaks[$var_id] = true;
        }

        $case_scope->addChangesAtBreak($break_context->parent_remove_vars);
        $case_scope->references_in_scope_at_breaks[] = $break_context->references_in_scope;

        // copied one by one again: the variables the finally binds by reference share a slot
        $vars_after_finally = [];

        foreach ($break_context->vars_in_scope as $var_id => $type) {
            $vars_after_finally[$var_id] = $type;
        }

        return $vars_after_finally;
    }

    /**
     * An exception the statement throws enters the finally of the try it is in with what the variables hold before the
     * statement, even if they are assigned again later. The condition or the iterator of a loop may also throw after a
     * run of its body.
     */
    public static function addThrownTypesToFinally(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt $stmt,
        Context $context,
        bool $after_loop = false,
    ): void {
        if ($context->finally_scope === null && $context->try_scope === null) {
            return;
        }

        // the statements nested in this one start from empty $context->assigned_var_ids
        foreach ($context->assigned_var_ids + $context->possibly_assigned_var_ids as $var_id => $_) {
            if (isset($context->vars_in_scope[$var_id])) {
                $context->types_assigned_in_try[$var_id] = $context->vars_in_scope[$var_id];
            }
        }

        if ((!$after_loop && $stmt instanceof PhpParser\Node\Stmt\Do_)
            || !self::mayThrowOutsideNestedStatements($stmt, $context)
        ) {
            return;
        }

        foreach ($context->types_assigned_in_try as $var_id => $assigned_type) {
            $type = $context->vars_in_scope[$var_id] ?? null;

            if ($type !== null) {
                // a union keeps what a branch narrows mixed to next to it: `mixed|string`
                $type = $assigned_type->hasMixed() && !$type->hasMixed() ? $assigned_type : $type;

                // the catches that take what a throw throws are known from its type
                if (!($stmt instanceof PhpParser\Node\Stmt\Expression
                    && $stmt->expr instanceof PhpParser\Node\Expr\Throw_)
                ) {
                    self::addTypeToCatches($context, $var_id, $type, $statements_analyzer->codebase);
                }

                self::addTypeToFinally($context, $var_id, $type, $statements_analyzer->codebase);
            }
        }
    }

    /**
     * A catch gets the array the end of the body left, combined with the one before the try and those where the body
     * may throw. Its items but one the end of the body wrote to are those it had before the writes, so that another
     * write to the item replaces what the body wrote there
     */
    private static function rememberArraysBeforeItemWritesInCatch(
        Context $catch_context,
        Context $try_end_context,
        Context $old_context,
        TryScope $try_scope,
        Codebase $codebase,
    ): void {
        if ($try_end_context->arrays_before_item_writes === []) {
            return;
        }

        $holding_array_var_ids = array_map(
            static fn(array $item_write): string => $item_write[2],
            $try_end_context->arrays_before_item_writes,
        );

        $thrown_vars = [$try_scope->thrown_types];

        foreach ($try_scope->throws as $throw) {
            $thrown_vars[] = TryScope::getVarsAfterFinallyBlocks($throw['vars_in_scope'], $throw['left_try_scopes'])
                ?? [];
        }

        foreach ($try_end_context->arrays_before_item_writes as $item_var_id => $item_write) {
            [$array_before, $array_type_id, $array_var_id, , $key_added] = $item_write;

            $array_before_try = IfElseAnalyzer::getArrayHeldAsItem(
                $old_context->vars_in_scope,
                $array_var_id,
                $holding_array_var_ids,
                $codebase,
            );

            if ($array_before_try === null
                || !isset($try_end_context->vars_in_scope[$array_var_id], $catch_context->vars_in_scope[$array_var_id])
                || $try_end_context->vars_in_scope[$array_var_id]->getId() !== $array_type_id
                || !$try_end_context->isItemOfItsLastWrite($item_var_id)
            ) {
                continue;
            }

            $arrays_before = [$array_before_try, $array_before];

            foreach ($thrown_vars as $vars_in_scope) {
                $thrown_array = IfElseAnalyzer::getArrayHeldAsItem(
                    $vars_in_scope,
                    $array_var_id,
                    $holding_array_var_ids,
                    $codebase,
                );

                if ($thrown_array !== null) {
                    $arrays_before[] = $thrown_array;
                }
            }

            $catch_context->arrays_before_item_writes[$item_var_id] = [
                Type::combineUnionTypeArray($arrays_before, $codebase),
                $catch_context->vars_in_scope[$array_var_id]->getId(),
                $array_var_id,
                $catch_context->parent_remove_vars,
                $key_added,
            ];
        }
    }

    /**
     * Adds what a variable holds where an exception may be thrown to the tries around, up to the first one whose
     * catches take every exception
     */
    private static function addTypeToCatches(Context $context, string $var_id, Union $type, Codebase $codebase): void
    {
        for ($try_scope = $context->try_scope; $try_scope !== null; $try_scope = $try_scope->outer) {
            // the catches of a try are analysed after its body: what its catch bodies throw goes to the tries around
            if ($try_scope->catch_classes !== []) {
                $try_scope->thrown_types[$var_id] = Type::combineUnionTypes(
                    $try_scope->thrown_types[$var_id] ?? null,
                    $type,
                    $codebase,
                );

                if (TryScope::areCatchingEveryException($try_scope->catch_classes)) {
                    return;
                }
            }

            // what the finally assigns is not known where the exception is thrown
            if ($try_scope->has_finally) {
                return;
            }
        }
    }

    /**
     * Adds what a variable holds where an exception is thrown to the finally it enters, or to the first try around that
     * catches every exception before it
     */
    private static function addTypeToFinally(Context $context, string $var_id, Union $type, Codebase $codebase): void
    {
        $finally_scope = $context->finally_scope;

        if ($finally_scope === null) {
            return;
        }

        $try_scope = $context->try_scope;

        while ($try_scope !== null && $try_scope !== $finally_scope->outer_try_scope) {
            if (TryScope::areCatchingEveryException($try_scope->catch_classes)) {
                $try_scope->caught_types[$var_id] = Type::combineUnionTypes(
                    $try_scope->caught_types[$var_id] ?? null,
                    $type,
                    $codebase,
                );

                return;
            }

            $try_scope = $try_scope->outer;
        }

        $finally_scope->addVarsAtExit([$var_id => $type], $codebase);
    }

    /**
     * Whether the statement may throw before, between or after the statements nested in it
     *
     * @psalm-capabilities read-props
     */
    private static function mayThrowOutsideNestedStatements(PhpParser\Node\Stmt $stmt, Context $context): bool
    {
        if ($stmt instanceof PhpParser\Node\Stmt\Nop
            || $stmt instanceof PhpParser\Node\Stmt\Block
            || $stmt instanceof PhpParser\Node\Stmt\TryCatch
            || $stmt instanceof PhpParser\Node\Stmt\Break_
            || $stmt instanceof PhpParser\Node\Stmt\Continue_
        ) {
            return false;
        }

        if ($stmt instanceof PhpParser\Node\Stmt\If_) {
            $exprs = [$stmt->cond];

            foreach ($stmt->elseifs as $elseif) {
                $exprs[] = $elseif->cond;
            }
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Switch_) {
            $exprs = [$stmt->cond];

            foreach ($stmt->cases as $case) {
                $exprs[] = $case->cond;
            }
        } elseif ($stmt instanceof PhpParser\Node\Stmt\For_) {
            $exprs = [...$stmt->init, ...$stmt->cond, ...$stmt->loop];
        } elseif ($stmt instanceof PhpParser\Node\Stmt\While_ || $stmt instanceof PhpParser\Node\Stmt\Do_) {
            $exprs = [$stmt->cond];
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Foreach_) {
            // an iterator may throw
            if ($stmt->expr instanceof PhpParser\Node\Expr\Variable
                && (!is_string($stmt->expr->name)
                    || !isset($context->vars_in_scope['$' . $stmt->expr->name])
                    || !$context->vars_in_scope['$' . $stmt->expr->name]->isArray())
            ) {
                return true;
            }

            $exprs = [$stmt->expr];
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Expression
            || $stmt instanceof PhpParser\Node\Stmt\Return_
        ) {
            $exprs = [$stmt->expr];
        } else {
            return true;
        }

        return array_any($exprs, static fn(?PhpParser\Node\Expr $expr): bool => !self::cannotThrow($expr));
    }

    /**
     * The variables the statements use only in an assignment followed by a `return` that can't throw
     * (`if ($c) { $x = null; return; }`), looking into the branches of an `if`
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @return array<string, true>
     */
    private static function getVarsOnlyAssignedBeforeAReturn(array $stmts): array
    {
        $assigned_var_ids = [];
        $other_nodes = [];

        self::collectAssignmentsBeforeAReturn($stmts, $assigned_var_ids, $other_nodes);

        if ($assigned_var_ids === []) {
            return [];
        }

        $vars = (new PhpParser\NodeFinder())->findInstanceOf($other_nodes, PhpParser\Node\Expr\Variable::class);

        foreach ($vars as $var) {
            if (is_string($var->name)) {
                unset($assigned_var_ids['$' . $var->name]);
            }
        }

        return $assigned_var_ids;
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param array<string, true> $assigned_var_ids
     * @param list<PhpParser\Node> $other_nodes the nodes of the statements outside of those assignments
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function collectAssignmentsBeforeAReturn(
        array $stmts,
        array &$assigned_var_ids,
        array &$other_nodes,
    ): void {
        $stmts = array_values($stmts);

        foreach ($stmts as $i => $stmt) {
            $next_stmt = $stmts[$i + 1] ?? null;

            if ($stmt instanceof PhpParser\Node\Stmt\Expression
                && $stmt->expr instanceof PhpParser\Node\Expr\Assign
                && $stmt->expr->var instanceof PhpParser\Node\Expr\Variable
                && is_string($stmt->expr->var->name)
                && $next_stmt instanceof PhpParser\Node\Stmt\Return_
                && self::cannotThrow($next_stmt->expr)
            ) {
                $assigned_var_ids['$' . $stmt->expr->var->name] = true;
                $other_nodes[] = $stmt->expr->expr;
            } elseif ($stmt instanceof PhpParser\Node\Stmt\If_) {
                $other_nodes[] = $stmt->cond;
                self::collectAssignmentsBeforeAReturn($stmt->stmts, $assigned_var_ids, $other_nodes);

                foreach ($stmt->elseifs as $elseif) {
                    $other_nodes[] = $elseif->cond;
                    self::collectAssignmentsBeforeAReturn($elseif->stmts, $assigned_var_ids, $other_nodes);
                }

                if ($stmt->else) {
                    self::collectAssignmentsBeforeAReturn($stmt->else->stmts, $assigned_var_ids, $other_nodes);
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Block) {
                self::collectAssignmentsBeforeAReturn($stmt->stmts, $assigned_var_ids, $other_nodes);
            } else {
                $other_nodes[] = $stmt;
            }
        }
    }

    /**
     * An exception thrown in a catch enters the finally, after the assignments that can't throw it starts with
     */
    private static function addVarsOfCatchToFinally(
        FinallyScope $finally_scope,
        PhpParser\Node\Stmt\Catch_ $catch,
        Context $catch_context,
        Context $old_context,
        Codebase $codebase,
    ): void {
        $assigned_first = self::getVarsAssignedFirst($catch->stmts);
        $vars_at_exit = [];

        foreach ($catch_context->vars_in_scope as $var_id => $type) {
            if (isset($assigned_first[$var_id])) {
                continue;
            }

            if (!isset($old_context->vars_in_scope[$var_id]) && !self::isProperty($var_id)) {
                $type = $type->setPossiblyUndefined(true, true);
            }

            $vars_at_exit[$var_id] = $type;
        }

        $finally_scope->addVarsAtExit($vars_at_exit, $codebase);
    }

    /**
     * Whether a statement, in a nested one or not, may leave for the finally from the middle of the statements: a
     * break or continue only does when it exits more loops or switches than enclose it inside the statements, and
     * nothing inside a function or a class does
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     */
    private static function leavesThroughFinally(array $stmts): bool
    {
        $visitor = new class extends PhpParser\NodeVisitorAbstract {
            public bool $leaves = false;

            private int $loop_depth = 0;

            /**
             * @psalm-capabilities read-props|write-this-props|write-refs
             */
            #[Override]
            public function enterNode(PhpParser\Node $node): ?int
            {
                if ($node instanceof PhpParser\Node\FunctionLike || $node instanceof PhpParser\Node\Stmt\ClassLike) {
                    return PhpParser\NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                // a generator destroyed while suspended at a yield runs the finally too
                if ($node instanceof PhpParser\Node\Stmt\Return_
                    || $node instanceof PhpParser\Node\Expr\Throw_
                    || $node instanceof PhpParser\Node\Expr\Yield_
                    || $node instanceof PhpParser\Node\Expr\YieldFrom
                    || $node instanceof PhpParser\Node\Stmt\Goto_
                ) {
                    $this->leaves = true;
                } elseif ($node instanceof PhpParser\Node\Stmt\Break_
                    || $node instanceof PhpParser\Node\Stmt\Continue_
                ) {
                    // a level that isn't a literal int is not known
                    $levels = $node->num === null ? 1 : ($node->num instanceof PhpParser\Node\Scalar\Int_
                        ? $node->num->value
                        : PHP_INT_MAX);

                    if ($levels > $this->loop_depth) {
                        $this->leaves = true;
                    }
                } elseif (DoAnalyzer::isLoopOrSwitch($node)) {
                    $this->loop_depth++;
                }

                return null;
            }

            /**
             * @psalm-capabilities read-props|write-this-props|write-refs
             */
            #[Override]
            public function leaveNode(PhpParser\Node $node): null
            {
                if (DoAnalyzer::isLoopOrSwitch($node)) {
                    $this->loop_depth--;
                }

                return null;
            }
        };

        (new PhpParser\NodeTraverser($visitor))->traverse($stmts);

        return $visitor->leaves;
    }

    /**
     * A function or method call whose result the analysis remembers
     *
     * @psalm-pure
     */
    private static function isRememberedCallId(string $var_id): bool
    {
        return ExpressionIdentifier::isFunctionCallId($var_id)
            || (str_contains($var_id, '->') && str_ends_with($var_id, ')'));
    }

    /**
     * @param array<string, mixed> $var_ids
     * @psalm-pure
     */
    private static function dependsOnAnyVarId(string $key, array $var_ids): bool
    {
        foreach ($var_ids as $var_id => $_) {
            if (ExpressionIdentifier::dependsOnVar($key, $var_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A property that was fetched in the try is not a variable that may have not been defined
     *
     * @psalm-pure
     */
    private static function isProperty(string $var_id): bool
    {
        return (str_contains($var_id, '->') || str_contains($var_id, '::$'))
            && !str_contains($var_id, '[');
    }

    /**
     * The variables the statements assign before anything that can throw
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param-out bool $none_throws whether none of the statements can throw
     * @return array<string, true>
     * @psalm-capabilities read-props|write-refs
     */
    private static function getVarsAssignedFirst(array $stmts, ?bool &$none_throws = null): array
    {
        $assigned_var_ids = [];
        $none_throws = false;

        while (($stmt = array_shift($stmts)) !== null) {
            if ($stmt instanceof PhpParser\Node\Stmt\Nop) {
                continue;
            }

            // the statements of a block run in place
            if ($stmt instanceof PhpParser\Node\Stmt\Block) {
                $stmts = [...$stmt->stmts, ...$stmts];
                continue;
            }

            // what every branch assigns first, when no condition can throw
            if ($stmt instanceof PhpParser\Node\Stmt\If_) {
                $branches = [$stmt->stmts];
                $conds = [$stmt->cond];

                foreach ($stmt->elseifs as $elseif) {
                    $branches[] = $elseif->stmts;
                    $conds[] = $elseif->cond;
                }

                if (!array_all($conds, self::cannotThrow(...))) {
                    break;
                }

                $every_branch_var_ids = self::getVarsAssignedFirst($stmt->else->stmts ?? [], $no_branch_throws);

                foreach ($branches as $branch) {
                    $every_branch_var_ids = array_intersect_key(
                        $every_branch_var_ids,
                        self::getVarsAssignedFirst($branch, $branch_none_throws),
                    );
                    $no_branch_throws = $no_branch_throws && $branch_none_throws;
                }

                $assigned_var_ids += $every_branch_var_ids;

                if (!$no_branch_throws) {
                    break;
                }

                continue;
            }

            if (!$stmt instanceof PhpParser\Node\Stmt\Expression
                || !$stmt->expr instanceof PhpParser\Node\Expr\Assign
                || !$stmt->expr->var instanceof PhpParser\Node\Expr\Variable
                || !is_string($stmt->expr->var->name)
                || !self::cannotThrow($stmt->expr->expr)
            ) {
                break;
            }

            $assigned_var_ids['$' . $stmt->expr->var->name] = true;
        }

        $none_throws = $stmt === null;

        return $assigned_var_ids;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function cannotThrow(?PhpParser\Node\Expr $expr): bool
    {
        if ($expr instanceof PhpParser\Node\Scalar\InterpolatedString) {
            foreach ($expr->parts as $part) {
                if (!$part instanceof PhpParser\Node\InterpolatedStringPart && !self::cannotThrow($part)) {
                    return false;
                }
            }

            return true;
        }

        if ($expr === null
            || $expr instanceof PhpParser\Node\Scalar
            || $expr instanceof PhpParser\Node\Expr\Variable
            || ($expr instanceof PhpParser\Node\Expr\ConstFetch
                && in_array(strtolower($expr->name->toString()), ['true', 'false', 'null'], true))
        ) {
            return true;
        }

        if ($expr instanceof PhpParser\Node\Expr\Assign
            || $expr instanceof PhpParser\Node\Expr\AssignOp\Coalesce
        ) {
            return $expr->var instanceof PhpParser\Node\Expr\Variable && self::cannotThrow($expr->expr);
        }

        if ($expr instanceof PhpParser\Node\Expr\PreInc
            || $expr instanceof PhpParser\Node\Expr\PostInc
            || $expr instanceof PhpParser\Node\Expr\PreDec
            || $expr instanceof PhpParser\Node\Expr\PostDec
        ) {
            return $expr->var instanceof PhpParser\Node\Expr\Variable;
        }

        if ($expr instanceof PhpParser\Node\Expr\BooleanNot || $expr instanceof PhpParser\Node\Expr\Empty_) {
            return self::cannotThrow($expr->expr);
        }

        if ($expr instanceof PhpParser\Node\Expr\Isset_) {
            return array_all($expr->vars, self::cannotThrow(...));
        }

        if ($expr instanceof PhpParser\Node\Expr\Ternary) {
            return self::cannotThrow($expr->cond) && self::cannotThrow($expr->if) && self::cannotThrow($expr->else);
        }

        if ($expr instanceof PhpParser\Node\Expr\UnaryMinus) {
            return $expr->expr instanceof PhpParser\Node\Scalar\Int_
                || $expr->expr instanceof PhpParser\Node\Scalar\Float_;
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Smaller
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\SmallerOrEqual
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Greater
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual
        ) {
            return self::cannotThrow($expr->left) && self::cannotThrow($expr->right);
        }

        if ($expr instanceof PhpParser\Node\Expr\Array_) {
            foreach ($expr->items as $item) {
                if (!self::cannotThrow($item->key) || !self::cannotThrow($item->value) || $item->unpack) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }
}
