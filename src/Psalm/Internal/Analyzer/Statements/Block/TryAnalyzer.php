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
use Psalm\Internal\Analyzer\Statements\Expression\ThrowAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Scope\FinallyScope;
use Psalm\Internal\Scope\TryScope;
use Psalm\Issue\InvalidCatch;
use Psalm\Issue\InvalidScope;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_diff;
use function array_diff_assoc;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_merge;
use function array_merge_recursive;
use function array_shift;
use function array_unique;
use function array_values;
use function in_array;
use function is_string;
use function preg_match;
use function strpos;
use function strtolower;

use const PHP_INT_MAX;

/**
 * @internal
 */
final class TryAnalyzer
{
    /**
     * @return  false|null
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\TryCatch $stmt,
        Context $context,
    ): ?bool {
        $catch_actions = [];
        $all_catches_leave = true;

        $codebase = $statements_analyzer->codebase;

        foreach ($stmt->catches as $i => $catch) {
            $catch_actions[$i] = ScopeAnalyzer::getControlActions(
                $catch->stmts,
                $statements_analyzer->node_data,
                [],
            );
            $all_catches_leave = $all_catches_leave && !in_array(ScopeAnalyzer::ACTION_NONE, $catch_actions[$i], true);
        }

        $existing_thrown_exceptions = $context->possibly_thrown_exceptions;

        /**
         * @var array<string, array<array-key, CodeLocation>> $context->possibly_thrown_exceptions
         */
        $context->possibly_thrown_exceptions = [];

        $old_context = clone $context;

        $try_context = clone $context;

        if ($codebase->alter_code && $try_context->branch_point === null) {
            $try_context->branch_point = (int) $stmt->getAttribute('startFilePos');
        }

        if ($stmt->finally) {
            $try_context->finally_scope = new FinallyScope($try_context->vars_in_scope, $context->try_scope);
        }

        $assigned_var_ids = $try_context->assigned_var_ids;
        $context->assigned_var_ids = [];

        $was_inside_try = $context->inside_try;
        $outer_try_scope = $context->try_scope;
        $try_scope = new TryScope($old_context);
        $try_scope->outer = $outer_try_scope;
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

        $context->inside_try = true;
        $context->try_scope = $try_scope;

        // a try nested in the body leaves through the finally of this one too
        $outer_finally_scope = $context->finally_scope;

        if ($outer_finally_scope === null && $outer_try_scope === null) {
            $context->types_assigned_in_try = [];
        }

        $context->finally_scope = $try_context->finally_scope;

        // a break leaving a switch around the try runs the finally first: what the breaks in the try hold is set
        // aside until the finally is analyzed
        $case_scopes = [];

        for ($case_scope = $stmt->finally ? $context->case_scope : null; $case_scope;) {
            $case_scopes[] = [$case_scope, $case_scope->break_vars];
            $case_scope->break_vars = null;
            $case_scope = $case_scope->outer_case_scope;
        }

        if ($statements_analyzer->analyze($stmt->stmts, $context) === false) {
            return false;
        }

        // a catch may write items too, whose records the end of the body takes part in merging
        $try_end_context = $context->arrays_before_item_writes || $stmt->catches ? clone $context : null;

        $context->finally_scope = $outer_finally_scope;
        $context->inside_try = $was_inside_try;
        $context->try_scope = $outer_try_scope;

        $context->has_returned = false;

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
        $try_block_never_completes = !in_array(ScopeAnalyzer::ACTION_NONE, $try_block_control_actions, true);

        $newly_assigned_var_ids = $context->assigned_var_ids;

        $context->assigned_var_ids = array_merge(
            $assigned_var_ids,
            $newly_assigned_var_ids,
        );

        // the finally is entered from anywhere in the body only by an exception no catch takes: when they take every
        // one, it is entered from where the body ends and from the catches
        $catches_all = TryScope::areCatchingEveryException($try_scope->catch_classes);
        // a statement of the body that leaves it for the finally takes the variables as they are there
        $enters_finally_from_body_end = $catches_all && !self::leavesThroughFinally($stmt->stmts);
        $try_end_vars_in_scope = $context->vars_in_scope;

        // the try body and each catch going on may leave a mixed variable with the value of another assignment
        $mixed_assignment_offsets = $try_block_never_completes
            ? []
            : StatementsAnalyzer::getMixedAssignmentOffsets($context);

        $checks_of_try = [];

        foreach ($context->vars_in_scope as $var_id => $type) {
            if (!isset($try_context->vars_in_scope[$var_id])) {
                $try_context->vars_in_scope[$var_id] = $type;
                $is_check = ($var_id[0] ?? '') === '#';

                if ($is_check && !$type->possibly_undefined) {
                    $checks_of_try[$var_id] = true;
                }

                // a property that was fetched in the try is not a variable that may have not been defined
                $context->vars_in_scope[$var_id] = self::isProperty($var_id)
                    && !$is_check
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

        if ($try_context->finally_scope) {
            $vars_entering_finally = $enters_finally_from_body_end ? $try_end_vars_in_scope : $context->vars_in_scope;

            foreach ($vars_entering_finally as $var_id => $type) {
                // what an item or a property held before the try is not known, so what the end of the body gives it
                // is not all it may hold: the type of what it belongs to tells
                if (!isset($try_context->finally_scope->vars_in_scope[$var_id])
                    && FinallyScope::isUnknownBeforeTry($var_id)) {
                    continue;
                }

                $try_context->finally_scope->vars_in_scope[$var_id] = Type::combineUnionTypes(
                    $try_context->finally_scope->vars_in_scope[$var_id] ?? null,
                    $type,
                    $statements_analyzer->codebase,
                );
            }
        }

        $try_context->vars_possibly_in_scope = $context->vars_possibly_in_scope;
        // what was checked before the try does not hold in a catch for a variable the body changed
        $try_scope->addChanges($context->parent_remove_vars);
        $try_context->parent_remove_vars = $try_scope->parent_remove_vars;
        $try_context->possibly_thrown_exceptions = $context->possibly_thrown_exceptions;

        $try_leaves_loop = $context->loop_scope
            && $context->loop_scope->final_actions
            && !in_array(ScopeAnalyzer::ACTION_NONE, $context->loop_scope->final_actions, true);

        // a variable the body assigns only right before a return, which can't throw, is never seen so by a catch
        $assigned_before_a_return = self::getVarsOnlyAssignedBeforeAReturn($stmt->stmts);
        $newly_assigned_var_ids = array_diff_key($newly_assigned_var_ids, $assigned_before_a_return);

        // a variable the body assigns and then unsets may still be set where an exception leaves the body
        foreach ($newly_assigned_var_ids as $var_id => $_) {
            $try_context->vars_possibly_in_scope[$var_id] = true;
        }

        if (!$all_catches_leave) {
            // the code after the try is also reached from a catch, which an exception thrown anywhere in the body
            // enters: the clauses of the body hold only where it ended normally
            $context->clauses = $old_context->clauses;

            foreach ($newly_assigned_var_ids as $assigned_var_id => $_) {
                $context->removeVarFromConflictingClauses($assigned_var_id);
            }

            // a branch of the body keeps the clauses that hold at its end, not where an exception may leave it
            $context->removeClausesOfVarsChangedSince(
                array_intersect_key($context->parent_remove_vars, $assigned_before_a_return)
                    + $old_context->parent_remove_vars,
            );
        } else {
            foreach ($newly_assigned_var_ids as $assigned_var_id => $_) {
                $try_context->removeVarFromConflictingClauses($assigned_var_id);
            }
        }

        // at this point we have two contexts – $context, in which it is assumed that everything was fine,
        // and $try_context - which allows all variables to have the union of the values before and after
        // the try was applied
        $original_context = clone $try_context;

        foreach ($try_scope->overwritten_parent_nodes as $try_var_id => $overwritten_parent_nodes) {
            foreach (array_filter([$original_context, $try_context->finally_scope]) as $try_exit_context) {
                if (isset($try_exit_context->vars_in_scope[$try_var_id])) {
                    $try_exit_context->vars_in_scope[$try_var_id] = $try_exit_context->vars_in_scope[$try_var_id]
                        ->setParentNodes(
                            $try_exit_context->vars_in_scope[$try_var_id]->parent_nodes + $overwritten_parent_nodes,
                        );
                }
            }
        }

        $issues_to_suppress = [
            'RedundantCondition',
            'RedundantConditionGivenDocblockType',
            'TypeDoesNotContainNull',
            'TypeDoesNotContainType',
        ];

        $finally_vars_possibly_in_scope = $try_context->vars_possibly_in_scope;

        // the code after the try is reached only where the checks of the body were made when every catch leaves
        $definitely_newly_assigned_var_ids = $newly_assigned_var_ids + ($all_catches_leave ? $checks_of_try : []);
        $has_continuing_catch = false;
        $continuing_catch_contexts = [];
        $earlier_catch_classes = [];

        // what the catches throw runs the finally and leaves the try
        $try_scope->catch_classes = [];

        foreach ($stmt->catches as $i => $catch) {
            $catch_context = clone $original_context;
            $catch_context->has_returned = false;
            $catch_context->try_scope = $try_scope;
            $changed_var_ids = $newly_assigned_var_ids;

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

                foreach ($try_scope->catch_classes_by_catch[$i] as $catch_class) {
                    if (!ThrowAnalyzer::mayBeCaughtBy($codebase, $throw['type'], $catch_class)) {
                        continue;
                    }

                    $catch_context->detachReferencesReboundWhere(
                        $throw['references_in_scope'],
                        $statements_analyzer,
                        $stmt->stmts,
                    );

                    foreach ($thrown_vars_in_scope as $try_var_id => $type) {
                        if (isset($catch_context->vars_in_scope[$try_var_id])) {
                            $catch_context->vars_in_scope[$try_var_id] = Type::combineUnionTypes(
                                $catch_context->vars_in_scope[$try_var_id],
                                $type,
                                $codebase,
                            );
                        } elseif (preg_match('/^\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $try_var_id) === 1) {
                            // the other ones (properties, array items) have a type without being in scope
                            $catch_context->vars_in_scope[$try_var_id] = $type;
                            $catch_context->vars_possibly_in_scope[$try_var_id] = true;
                        }

                        $changed_var_ids[$try_var_id] = true;
                    }

                    break;
                }
            }

            // what the variables hold where the body may throw, also when it assigns them again later
            foreach ($try_scope->thrown_types as $var_id => $type) {
                if (isset($catch_context->vars_in_scope[$var_id])) {
                    $catch_context->vars_in_scope[$var_id] = Type::combineUnionTypes(
                        $catch_context->vars_in_scope[$var_id],
                        $type,
                        $codebase,
                    );
                } elseif (preg_match('/^\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $var_id) === 1) {
                    // a variable the body assigns only in a branch that returns
                    $catch_context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true, true);
                    $catch_context->vars_possibly_in_scope[$var_id] = true;
                }
            }

            $earlier_catch_classes = [...$earlier_catch_classes, ...$try_scope->catch_classes_by_catch[$i]];

            // an exception this catch throws takes them to the catches around the try
            $try_scope->var_ids_changed_before_catch = $changed_var_ids;

            foreach ($catch_context->vars_in_scope as $var_id => $type) {
                if (!isset($old_context->vars_in_scope[$var_id])
                    && ($var_id[0] ?? '') !== '#'
                    && (strpos($var_id, '->') !== false || strpos($var_id, '::$') !== false)
                    && strpos($var_id, '[') === false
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

                if ($original_context->check_classes) {
                    ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                        $statements_analyzer,
                        $fq_catch_class,
                        new CodeLocation($statements_analyzer, $catch_type, $context->include_location),
                        $context,
                        $statements_analyzer->getSuppressedIssues(),
                        new ClassLikeNameOptions(true, context: $context),
                    );
                }

                if (($codebase->classExists($fq_catch_class, null, $context)
                        && strtolower($fq_catch_class) !== 'exception'
                        && !($codebase->classExtends($fq_catch_class, 'Exception')
                            || $codebase->classImplements($fq_catch_class, 'Throwable')))
                    || ($codebase->interfaceExists($fq_catch_class, null, $context)
                        && strtolower($fq_catch_class) !== 'throwable'
                        && !$codebase->interfaceExtends($fq_catch_class, 'Throwable'))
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

                $fq_catch_classes[] = $fq_catch_class;
            }

            if ($catch_context->collect_exceptions) {
                foreach ($fq_catch_classes as $fq_catch_class) {
                    $fq_catch_class_lower = strtolower($fq_catch_class);

                    foreach ($catch_context->possibly_thrown_exceptions as $exception_fqcln => $_) {
                        $exception_fqcln_lower = strtolower($exception_fqcln);

                        if ($exception_fqcln_lower === $fq_catch_class_lower
                            || ($codebase->classExists($exception_fqcln, null, $context)
                                && $codebase->classExtendsOrImplements($exception_fqcln, $fq_catch_class))
                            || ($codebase->interfaceExists($exception_fqcln, null, $context)
                                && $codebase->interfaceExtends($exception_fqcln, $fq_catch_class))
                        ) {
                            unset($original_context->possibly_thrown_exceptions[$exception_fqcln]);
                            unset($context->possibly_thrown_exceptions[$exception_fqcln]);
                            unset($catch_context->possibly_thrown_exceptions[$exception_fqcln]);
                        }
                    }
                }

                $catch_context->possibly_thrown_exceptions = [];
            }

            // discard all clauses because crazy stuff may have happened in try block
            $catch_context->clauses = [];

            if ($catch->var
                && is_string($catch->var->name)
                && !($catch->var->name === 'this' && IssueBuffer::acceptsOrRecords(
                    new InvalidScope(
                        'Cannot re-assign $this',
                        new CodeLocation($statements_analyzer, $catch->var),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                ))
            ) {
                $catch_var_id = '$' . $catch->var->name;

                // a closure binds the variable it captured by reference
                AssignmentAnalyzer::markCapturedByRefWrite($statements_analyzer, $catch_context, $catch->var);

                $catch_context->vars_in_scope[$catch_var_id] = new Union(
                    array_map(
                        static fn(string $fq_catch_class): TNamedObject => new TNamedObject(
                            $fq_catch_class,
                            false,
                            false,
                            strtolower($fq_catch_class) !== 'throwable'
                                && $codebase->interfaceExists($fq_catch_class, null, $context)
                                && !$codebase->interfaceExtends($fq_catch_class, 'Throwable')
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

                $location = new CodeLocation($statements_analyzer, $catch->var);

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

            $suppressed_issues = $statements_analyzer->getSuppressedIssues();

            foreach ($issues_to_suppress as $issue_to_suppress) {
                if (!in_array($issue_to_suppress, $suppressed_issues, true)) {
                    $statements_analyzer->addSuppressedIssues([$issue_to_suppress]);
                }
            }

            if ($try_end_context) {
                self::rememberArraysBeforeItemWritesInCatch(
                    $catch_context,
                    $try_end_context,
                    $old_context,
                    $try_scope,
                    $codebase,
                );
            }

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

            // recalculate in case there's a no-return clause
            $catch_actions[$i] = ScopeAnalyzer::getControlActions(
                $catch->stmts,
                $statements_analyzer->node_data,
                [],
            );

            foreach ($issues_to_suppress as $issue_to_suppress) {
                if (!in_array($issue_to_suppress, $suppressed_issues, true)) {
                    $statements_analyzer->removeSuppressedIssues([$issue_to_suppress]);
                }
            }

            /** @var array<string, bool> */
            $new_catch_assigned_var_ids = $catch_context->assigned_var_ids;

            $catch_context->assigned_var_ids += $old_catch_assigned_var_ids;

            foreach (array_diff_key($try_scope->caught_types, $new_catch_assigned_var_ids) as $var_id => $type) {
                self::addTypeToFinally($catch_context, $var_id, $type, $codebase);
            }

            if ($catch_context->collect_exceptions) {
                $context->mergeExceptions($catch_context);
            }

            $catch_doesnt_leave_parent_scope = in_array(ScopeAnalyzer::ACTION_NONE, $catch_actions[$i], true);

            // a catch that breaks or continues goes on after the loop or switch around the try
            if (array_diff($catch_actions[$i], [ScopeAnalyzer::ACTION_END, ScopeAnalyzer::ACTION_RETURN]) !== []) {
                $context->removeClausesOfVarsChangedIn($catch_context);
            }

            if ($catch_doesnt_leave_parent_scope) {
                $context->mergeVariableChecks($catch_context);
                $context->intersectNullArrayOffsets($catch_context);
                $context->intersectReleasedReferences($catch_context);

                $mixed_assignment_offsets = array_merge_recursive(
                    $mixed_assignment_offsets,
                    StatementsAnalyzer::getMixedAssignmentOffsets($catch_context),
                );

                $definitely_newly_assigned_var_ids = array_intersect_key(
                    $new_catch_assigned_var_ids,
                    $definitely_newly_assigned_var_ids,
                );

                // when the try block always ends, the first catch that goes on gives the variables, and the other
                // ones are combined with it
                $is_first_continuing_catch = $try_block_never_completes
                    && !$has_continuing_catch;

                if ($try_block_never_completes && $has_continuing_catch) {
                    foreach ($context->vars_in_scope as $var_id => $type) {
                        if (!isset($catch_context->vars_in_scope[$var_id])) {
                            $context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true, true);
                        }
                    }
                }

                $has_continuing_catch = true;
                $continuing_catch_contexts[] = $catch_context;

                foreach ($catch_context->vars_in_scope as $var_id => $type) {
                    if ($is_first_continuing_catch) {
                        $context->vars_in_scope[$var_id] = $type;
                    } elseif ($try_block_never_completes) {
                        $context->vars_in_scope[$var_id] = isset($context->vars_in_scope[$var_id])
                            ? Type::combineUnionTypes($context->vars_in_scope[$var_id], $type)
                            : $type->setPossiblyUndefined(true, true);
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
                    $original_context->parent_remove_vars,
                ) as $forgotten_var_id) {
                    $context->remove($forgotten_var_id, false);
                }

                $context->vars_possibly_in_scope = array_merge(
                    $catch_context->vars_possibly_in_scope,
                    $context->vars_possibly_in_scope,
                );

                // what a catch that goes on assigns is possibly assigned after the try
                $context->possibly_assigned_var_ids += $catch_context->possibly_assigned_var_ids;

                // an exception thrown after this try takes them to the catches around it, even from a branch that never
                // reaches the end of their body
                foreach (array_intersect_key($catch_context->vars_in_scope, $changed_var_ids) as $var_id => $type) {
                    $outer_try_scope?->addOverwrittenNodes($var_id, $type->parent_nodes);
                }
            } else {
                // a catch that leaves still runs the finally block, but the code after the try is not reached from it
                $finally_vars_possibly_in_scope += $catch_context->vars_possibly_in_scope;
            }

            $try_context->finally_scope?->addVarsAtExit($catch_context->vars_in_scope, $statements_analyzer->codebase);
        }

        if ($continuing_catch_contexts) {
            self::mergeArraysBeforeItemWritesAfterTry(
                $context,
                $try_end_context,
                $try_block_never_completes,
                $continuing_catch_contexts,
                $old_context,
                $codebase,
            );
        }

        if ($context->loop_scope
            && !$try_leaves_loop
            && !in_array(ScopeAnalyzer::ACTION_NONE, $context->loop_scope->final_actions, true)
        ) {
            $context->loop_scope->final_actions[] = ScopeAnalyzer::ACTION_NONE;
        }

        $finally_has_returned = false;
        if ($stmt->finally) {
            if ($try_context->finally_scope) {
                $finally_context = clone $context;
                $finally_context->inside_finally = true;
                $finally_context->vars_possibly_in_scope += $finally_vars_possibly_in_scope;

                $finally_context->assigned_var_ids = [];
                $finally_context->possibly_assigned_var_ids = [];

                $finally_context->vars_in_scope = $try_context->finally_scope->vars_in_scope;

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

                $statements_analyzer->analyze($stmt->finally->stmts, $finally_context);

                // the code after the try is not reached from where a throw or a return left it: only what the finally
                // changed is
                $finally_context->parent_remove_vars = array_diff_assoc(
                    $finally_context->parent_remove_vars,
                    $try_scope->parent_remove_vars,
                );

                ClosureAnalyzer::addCapturedByRefTypesAfterFinally(
                    $statements_analyzer,
                    $try_context->finally_scope,
                    $finally_context,
                );

                // after the try, a variable the finally assigns holds what the block leaves from that state: the types
                // $finally_context ends with come from the exceptions that go through it too
                $finally_assigned_var_ids = $finally_context->assigned_var_ids
                    + $finally_context->possibly_assigned_var_ids;

                if ($finally_assigned_var_ids !== []) {
                    $statements_analyzer->node_data->startTrial();
                    $edits_before = IssueBuffer::startDiscardedRecording();

                    try {
                        $statements_analyzer->analyze($stmt->finally->stmts, $post_try_context);
                    } finally {
                        IssueBuffer::stopDiscardedRecording($edits_before);
                        $statements_analyzer->node_data->rollbackTrial();
                    }
                }

                // an exception goes on from this finally to the one around it
                if ($context->finally_scope !== null && !$finally_context->has_returned) {
                    foreach ($finally_context->vars_in_scope as $var_id => $type) {
                        if (isset($context->types_assigned_in_try[$var_id])
                            || $type !== ($old_context->vars_in_scope[$var_id] ?? null)
                        ) {
                            self::addTypeToFinally($context, $var_id, $type, $codebase);
                        }
                    }
                }

                // the code after the try runs after the finally
                $context->mergeVariableChecks($finally_context);
                $context->intersectNullArrayOffsets($finally_context);
                $context->intersectReleasedReferences($finally_context);
                $context->removeClausesOfVarsChangedIn($finally_context);

                foreach ($case_scopes as [$case_scope, $break_vars_before_try]) {
                    if (!$finally_context->has_returned) {
                        $case_scope->applyFinallyToBreaks($finally_context, $codebase);
                    }

                    $case_scope->addEarlierBreakVars($break_vars_before_try);
                }

                foreach ($try_context->finally_scope->returns as $pending_return) {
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

                $try_context->finally_scope->returns = [];

                $finally_has_returned = $finally_context->has_returned;

                $try_scope->types_assigned_by_finally = $finally_has_returned
                    ? null
                    : array_intersect_key($finally_context->vars_in_scope, $finally_context->assigned_var_ids);

                foreach ($finally_assigned_var_ids as $var_id => $_) {
                    $type_after_finally = $post_try_context->vars_in_scope[$var_id]
                        ?? $finally_context->vars_in_scope[$var_id]
                        ?? null;

                    if ($type_after_finally !== null) {
                        $context->vars_in_scope[$var_id] = $type_after_finally;
                    }
                }

                // what the finally forgot by assigning its object, array or key isn't known after the try
                foreach ($context->getItemsForgottenIn(
                    $post_try_context,
                    $context->parent_remove_vars,
                ) as $forgotten_var_id) {
                    $context->remove($forgotten_var_id, false);
                }
            }
        }

        if (!$stmt->finally) {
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

        foreach ($definitely_newly_assigned_var_ids as $var_id => $_) {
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

        foreach ($existing_thrown_exceptions as $possibly_thrown_exception => $codelocations) {
            foreach ($codelocations as $hash => $codelocation) {
                $context->possibly_thrown_exceptions[$possibly_thrown_exception][$hash] = $codelocation;
            }
        }

        $context->has_returned = ($try_block_never_completes && $all_catches_leave) || $finally_has_returned;

        return null;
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
     * After the try, the records of the body hold only merged with those of the catches that go on
     *
     * @param non-empty-list<Context> $continuing_catch_contexts
     */
    private static function mergeArraysBeforeItemWritesAfterTry(
        Context $context,
        ?Context $try_end_context,
        bool $try_block_never_completes,
        array $continuing_catch_contexts,
        Context $old_context,
        Codebase $codebase,
    ): void {
        if ($try_block_never_completes) {
            $end_contexts = $continuing_catch_contexts;
        } elseif ($try_end_context) {
            $end_contexts = [$try_end_context, ...$continuing_catch_contexts];
        } else {
            return;
        }

        IfElseAnalyzer::mergeArraysBeforeItemWrites(
            $context,
            $end_contexts,
            $old_context->vars_in_scope,
            $codebase,
        );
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
            [$array_before, $array_type_id, $array_var_id] = $item_write;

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

        foreach ($exprs as $expr) {
            if (!self::cannotThrow($expr)) {
                return true;
            }
        }

        return false;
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
        $visitor = new class () extends PhpParser\NodeVisitorAbstract {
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
                } elseif ($this->isLoop($node)) {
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
                if ($this->isLoop($node)) {
                    $this->loop_depth--;
                }

                return null;
            }

            /**
             * @psalm-pure
             */
            private function isLoop(PhpParser\Node $node): bool
            {
                return $node instanceof PhpParser\Node\Stmt\For_
                    || $node instanceof PhpParser\Node\Stmt\Foreach_
                    || $node instanceof PhpParser\Node\Stmt\While_
                    || $node instanceof PhpParser\Node\Stmt\Do_
                    || $node instanceof PhpParser\Node\Stmt\Switch_;
            }
        };

        (new PhpParser\NodeTraverser($visitor))->traverse($stmts);

        return $visitor->leaves;
    }

    /**
     * A property that was fetched in the try is not a variable that may have not been defined
     *
     * @psalm-pure
     */
    private static function isProperty(string $var_id): bool
    {
        return (strpos($var_id, '->') !== false || strpos($var_id, '::$') !== false)
            && strpos($var_id, '[') === false;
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
