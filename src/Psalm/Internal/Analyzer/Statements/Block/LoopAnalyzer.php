<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block;

use PhpParser;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Exception\ComplicatedExpressionException;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\Perf;
use Psalm\Internal\PhpVisitor\AssignmentMapVisitor;
use Psalm\Internal\PhpVisitor\NodeCleanerVisitor;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Scope\LoopScope;
use Psalm\Internal\Type\Comparator\IntegerRangeComparator;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TypeVariableBounds;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Internal\TypeVisitor\ContainsTypeVariableVisitor;
use Psalm\Internal\TypeVisitor\DetailsMissingFromIdCollector;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\MissingDependency;
use Psalm\Issue\MixedIssue;
use Psalm\Issue\PossiblyUndefinedVariable;
use Psalm\Issue\UndefinedClass;
use Psalm\Issue\UndefinedDocblockClass;
use Psalm\Issue\UndefinedVariable;
use Psalm\Issue\UnhandledMatchCondition;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualBooleanAnd;
use Psalm\Storage\Assertion;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_merge;
use function array_reverse;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_numeric;
use function is_string;
use function max;
use function min;
use function preg_match_all;
use function reset;
use function sort;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strcspn;
use function strrpos;
use function strtolower;
use function substr;

use const ARRAY_FILTER_USE_KEY;
use const PHP_INT_MAX;

/**
 * @internal
 */
final class LoopAnalyzer
{
    /**
     * Checks an array of statements in a loop
     *
     * @param  list<PhpParser\Node\Stmt>    $stmts
     * @param  list<PhpParser\Node\Expr>    $pre_conditions
     * @param  PhpParser\Node\Expr[]        $post_expressions
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        array $stmts,
        array $pre_conditions,
        array $post_expressions,
        LoopScope $loop_scope,
        ?Context &$continue_context = null,
        bool $is_do = false,
        bool $always_enters_loop = false,
        bool $only_last_condition_decides = false,
    ): void {
        $traverser = new PhpParser\NodeTraverser;

        $loop_context = $loop_scope->loop_context;
        $loop_parent_context = $loop_scope->loop_parent_context;

        $loop_nodes = [...$pre_conditions, ...$stmts, ...$post_expressions];

        ConstFetchAnalyzer::declareLoopConstants($statements_analyzer, $loop_context, $loop_nodes);

        $assignment_mapper = new AssignmentMapVisitor($loop_context->self);
        $traverser->addVisitor($assignment_mapper);

        $traverser->traverse($loop_nodes);

        $assignment_map = $assignment_mapper->getAssignmentMap();

        // a remembered call (`strpos($s, 'a')`) given what the loop writes is made again with what an iteration left,
        // even when the type of what it wrote stays the same
        foreach ($assignment_mapper->getWrittenVarIds() as $var_id => $_) {
            $loop_context->forgetFunctionCallsDependingOn($var_id);
        }

        $loop_scope->assigned_root_var_ids = ($loop_parent_context->loop_scope->assigned_root_var_ids ?? [])
            + $assignment_mapper->getAssignedVarIds();

        $assignment_depth = 0;

        $always_assigned_before_loop_body_vars = [];

        $pre_condition_clauses = [];

        $codebase = $statements_analyzer->codebase;

        $inner_do_context = null;

        // the variables evaluating the condition writes, with what they hold once it is evaluated
        $condition_written_var_ids = [];

        // only the last of the comma separated conditions of a for decides whether the loop goes on
        $first_deciding_condition = $only_last_condition_decides ? count($pre_conditions) - 1 : 0;

        // as for an `if`, a condition of several (`while ($a && $b)`) keeps what it says of an item of a mixed
        // variable (see FormulaGenerator::forgetItemsOfMixedVarsOf())
        $forgets_mixed_items = count($pre_conditions) === 1;

        if ($pre_conditions) {
            foreach ($pre_conditions as $i => $pre_condition) {
                if ($i < $first_deciding_condition) {
                    $pre_condition_clauses[$i] = [];

                    continue;
                }

                $pre_condition_id = spl_object_id($pre_condition);

                // built again once the condition is analysed (see applyPreConditionToLoopContext()), so not cached
                $pre_condition_clauses[$i] = FormulaGenerator::getFormula(
                    $pre_condition_id,
                    $pre_condition_id,
                    $pre_condition,
                    $loop_context->self,
                    $statements_analyzer,
                    $codebase,
                    cache: false,
                );
            }
        } else {
            $always_assigned_before_loop_body_vars = Context::getNewOrUpdatedVarIds(
                $loop_parent_context,
                $loop_context,
            );
        }

        $final_actions = ScopeAnalyzer::getControlActions(
            $stmts,
            $statements_analyzer->node_data,
            [],
        );

        $does_always_break = $final_actions === [ScopeAnalyzer::ACTION_BREAK];

        // whether an iteration can go on to the next one from the end of the body, not only from a `continue`
        $body_end_is_reached = $loop_scope->iterations_are_closure_calls
            || in_array(ScopeAnalyzer::ACTION_NONE, $final_actions, true);

        if ($assignment_map) {
            $first_var_id = array_keys($assignment_map)[0];

            $assignment_depth = self::getAssignmentMapDepth($first_var_id, $assignment_map);
        }

        // what an iteration defines otherwise is seen by the next one
        if ($assignment_depth === 0 && $assignment_mapper->getDefinedVarIds()) {
            $assignment_depth = 1;
        }

        if ($assignment_depth === 0 || $does_always_break) {
            $statements_analyzer->resumeAnalysis();

            $continue_context = clone $loop_context;
            $continue_context->loop_scope = $loop_scope;

            if (!$is_do) {
                foreach ($pre_conditions as $condition_offset => $pre_condition) {
                    self::applyPreConditionToLoopContext(
                        $statements_analyzer,
                        $pre_condition,
                        $pre_condition_clauses[$condition_offset],
                        $continue_context,
                        $loop_parent_context,
                        false,
                        written_var_ids: $condition_written_var_ids,
                        decides: $condition_offset >= $first_deciding_condition,
                        changed_var_ids_in_condition: $loop_scope->vars_changed_by_condition,
                        forgets_mixed_items: $forgets_mixed_items,
                    );
                }
            }

            $continue_context->protected_var_ids = $loop_scope->protected_var_ids;

            $loop_scope->vars_at_breaks = null;
            $loop_scope->vars_at_continues = null;

            self::forgetBranchAssignmentsInTheLoop($continue_context, $stmts, $loop_scope);
            if (Perf\Collector::$enabled) {
                Perf\Collector::work('loop.body_passes');
            }
            $statements_analyzer->analyze($stmts, $continue_context, null, $loop_scope->body_start);
            self::forgetWhatTheCodeNotAnalysedWrites($statements_analyzer, $continue_context);
            // the conditions and the next pass don't run right after what the body assigned
            $loop_scope->pass_assigned_types = [];
            self::updateLoopScopeContexts(
                $loop_scope,
                $loop_context,
                $continue_context,
                $loop_parent_context,
                $body_end_is_reached,
            );

            // a body that always breaks never gets to the condition or the post-expressions
            self::analyzeLoopEnd(
                $statements_analyzer,
                $pre_conditions,
                $pre_condition_clauses,
                $post_expressions,
                $does_always_break ? $loop_context : $continue_context,
                $loop_parent_context,
                $is_do && !$does_always_break,
                $inner_do_context,
                $condition_written_var_ids,
                $forgets_mixed_items,
            );

            $loop_parent_context->vars_possibly_in_scope += $continue_context->vars_possibly_in_scope;

            self::keepNullArrayOffsetsReadOnEveryPath($loop_parent_context, $continue_context, $loop_scope);

            if ($loop_scope->final_actions !== [ScopeAnalyzer::ACTION_BREAK]) {
                $loop_scope->addReferencesAtPassEnd($continue_context);
            }
        } else {
            $original_parent_context = clone $loop_parent_context;
            $original_protected_var_ids = $loop_parent_context->protected_var_ids;

            $analyzer = $statements_analyzer->codebase->analyzer;

            $original_mixed_counts = $analyzer->getMixedCountsForFile($statements_analyzer->getFilePath());

            // record all the vars that existed before we did the first pass through the loop
            $pre_loop_context = clone $loop_context;

            $type_variable_tracker = $statements_analyzer->type_variable_tracker;
            $bounds_before_loop = $type_variable_tracker->snapshotBounds();
            $bounds_at_kept_pass_start = $bounds_before_loop;

            // the types the variables the loop defines start an iteration with
            $loop_var_types_at_start = [];
            $unset_in_loop_vars = [];
            $forgotten_in_loop_vars = [];
            $possibly_defined_in_loop_vars = [];

            $outermost_loop_scope = $loop_scope;

            while ($outermost_loop_scope->loop_parent_context->loop_scope) {
                $outermost_loop_scope = $outermost_loop_scope->loop_parent_context->loop_scope;
            }

            $first_node = $stmts[0] ?? $pre_conditions[0] ?? null;

            // an inner loop analysed again by a pass of a loop around it starts with what the variables it defines held
            // where its last pass started, which saves the passes getting there again at each nesting level. What a
            // break leaves is taken from the first pass, as the first iteration does it (see BreakAnalyzer), so a loop
            // with a break starts over.
            $loop_id = $outermost_loop_scope !== $loop_scope
                && $first_node
                && !in_array(ScopeAnalyzer::ACTION_BREAK, $final_actions, true)
                    ? spl_object_id($first_node)
                    : null;

            if ($loop_id !== null && isset($outermost_loop_scope->inner_loop_start_vars[$loop_id])) {
                [$start_types, $start_possibly_defined] = $outermost_loop_scope->inner_loop_start_vars[$loop_id];

                foreach ($start_types as $var_id => $type) {
                    if (!isset($loop_context->vars_in_scope[$var_id])) {
                        $loop_var_types_at_start[$var_id] = $type;
                        $loop_context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true);
                        $loop_context->vars_possibly_in_scope[$var_id] = true;
                    }
                }

                foreach ($start_possibly_defined as $var_id => $_) {
                    if (!isset($loop_context->vars_possibly_in_scope[$var_id])) {
                        $possibly_defined_in_loop_vars[$var_id] = true;
                        $loop_context->vars_possibly_in_scope[$var_id] = true;
                    }
                }
            }

            $edits_before_loop = FileManipulationBuffer::getEdits();
            IssueBuffer::startRecording();
            $statements_analyzer->resumeAnalysis();

            // what the condition writes is recorded by the passes below, which start with the values before the loop
            // too: in a loop, this first evaluation does not know the bounds of what it computes, so it is only kept
            // when no pass evaluates the condition again
            $first_condition_written_var_ids = [];

            if (!$is_do) {
                foreach ($pre_conditions as $condition_offset => $pre_condition) {
                    self::applyPreConditionToLoopContext(
                        $statements_analyzer,
                        $pre_condition,
                        $pre_condition_clauses[$condition_offset],
                        $loop_context,
                        $loop_parent_context,
                        false,
                        written_var_ids: $first_condition_written_var_ids,
                        decides: $condition_offset >= $first_deciding_condition,
                        changed_var_ids_in_condition: $loop_scope->vars_changed_by_condition,
                        forgets_mixed_items: $forgets_mixed_items,
                    );
                }
            }

            $continue_context = clone $loop_context;

            $continue_context->loop_scope = $loop_scope;

            $continue_context->protected_var_ids = $loop_scope->protected_var_ids;

            $loop_scope->vars_at_breaks = null;
            $loop_scope->vars_at_continues = null;

            self::forgetBranchAssignmentsInTheLoop($continue_context, $stmts, $loop_scope);
            if (Perf\Collector::$enabled) {
                Perf\Collector::work('loop.body_passes');
            }
            $statements_analyzer->analyze($stmts, $continue_context, null, $loop_scope->body_start);
            $first_assigned_after_stop = array_diff_key(
                self::forgetWhatTheCodeNotAnalysedWrites($statements_analyzer, $continue_context),
                $pre_loop_context->vars_in_scope,
            );
            // the conditions and the next pass don't run right after what the body assigned
            $loop_scope->pass_assigned_types = [];

            self::updateLoopScopeContexts(
                $loop_scope,
                $loop_context,
                $continue_context,
                $original_parent_context,
                $body_end_is_reached,
            );

            $continue_context->protected_var_ids = $original_protected_var_ids;

            $assigned_by_condition = self::analyzeLoopEnd(
                $statements_analyzer,
                $pre_conditions,
                $pre_condition_clauses,
                $post_expressions,
                $continue_context,
                $loop_parent_context,
                $is_do,
                $inner_do_context,
                $first_condition_written_var_ids,
                $forgets_mixed_items,
            );

            $always_assigned_before_loop_body_vars = array_unique(
                [...$assigned_by_condition, ...$always_assigned_before_loop_body_vars],
            );

            $recorded_issues = IssueBuffer::clearRecordingLevel();
            IssueBuffer::stopRecording();

            $first_pass_issues = $recorded_issues;
            $issues_at_stops = self::getIssuesAtStop($statements_analyzer, $recorded_issues);

            // the data flow of the last pass is linked to the reads of the first one by one more pass
            $max_passes = $assignment_depth;
            $data_flow_pass_added = false;
            $widening_passes = 0;
            $string_passes = 0;
            $growing_string_var_ids = [];
            $propagation_passes = 0;
            $feeding_var_ids = $assignment_mapper->getFeedingVarIds();
            $max_propagation_passes = count($feeding_var_ids);
            $previously_changed_feeding_var_ids = [];
            $bitwise_var_ids = $assignment_mapper->getBitwiseVarIds();
            $bitwise_passes = 0;
            $widening_bounds = null;
            // what the code not analysed writes may no longer be in the context, which is no change of its own
            $force_pass = $statements_analyzer->analysis_stopped;
            // what the variables held where the pass being checked started, before the conditions
            $pass_start_types = self::copyWithoutReferences($pre_loop_context->vars_in_scope);
            $settled = false;

            for ($i = 0; $i < $max_passes; ++$i) {
                $vars_to_remove = [];
                // what the variables known before the loop start the next pass with
                $next_pass_types = [];

                // what the post-expressions (`$i++`) assign starts the next iteration, after the continues
                $post_expression_var_ids = self::getAssignedVarIds($post_expressions, $continue_context->self);

                $loop_scope->iteration_count++;

                $has_changes = $loop_scope->iterations_are_closure_calls && self::addTypesAtClosureReturns(
                    $statements_analyzer,
                    $loop_scope,
                    $continue_context,
                    $pass_start_types,
                );

                // a key taken from a list is no key of it where the next iteration starts once the list, or a variable
                // of its offset, changed: in the body, or as a foreach assigns its key and value
                foreach ($loop_scope->iteration_var_ids as $var_id => $_) {
                    $continue_context->releaseKeysBoundToList($var_id);
                }

                $parent_remove_vars_before_pass = $pre_loop_context->parent_remove_vars;
                $continue_context->releaseKeysReleasedOn(
                    $continue_context->list_key_bound_lists,
                    $loop_scope->getPathsToNextIteration(),
                    $parent_remove_vars_before_pass,
                );

                if ($pre_loop_context->releaseKeysReleasedOn(
                    $continue_context->list_key_bound_lists,
                    [[$continue_context->parent_remove_vars, $continue_context->vars_in_scope]],
                )) {
                    $has_changes = true;
                }

                // reset the $continue_context to what it was before we started the analysis,
                // but union the types with what's in the loop scope

                foreach ($continue_context->vars_in_scope as $var_id => $type) {
                    if (in_array($var_id, $always_assigned_before_loop_body_vars, true)) {
                        // the loop assigns them again before the next pass (see below): what this one narrowed them to
                        // (`if (!$v) break;`) is no change, unless they are bound by reference (`$k =& $v`), where
                        // assigning one assigns the other
                        if ((!isset($pre_loop_context->vars_in_scope[$var_id])
                                || !$type->equals($pre_loop_context->vars_in_scope[$var_id]))
                            && (isset($continue_context->references_in_scope[$var_id])
                                || isset($continue_context->references_to_external_scope[$var_id])
                                || in_array($var_id, $continue_context->references_in_scope, true))
                        ) {
                            $has_changes = true;
                        }

                        continue;
                    }

                    if (isset($original_parent_context->vars_in_scope[$var_id])
                        // what assigning the loop variables forgot (`$a[$k]` for a foreach key `$k`, `$v['k']` for a
                        // foreach value `$v`) is not restored
                        && isset($pre_loop_context->vars_in_scope[$var_id])
                    ) {
                        // the end of a body that returns or throws doesn't go on to the next iteration: only its
                        // continues do, with what they redefined
                        if (!$body_end_is_reached && !isset($post_expression_var_ids[$var_id])) {
                            $type = $loop_scope->possibly_redefined_loop_vars[$var_id]
                                ?? $original_parent_context->vars_in_scope[$var_id];
                            $continue_context->vars_in_scope[$var_id] = $type;
                        }

                        $next_type = $type;
                        $clause_count = count($pre_loop_context->clauses);

                        if (!$type->equals($original_parent_context->vars_in_scope[$var_id])) {
                            // widen the foreach context type with the initial context type
                            $next_type = Type::combineUnionTypes(
                                $next_type,
                                $original_parent_context->vars_in_scope[$var_id],
                            );

                            // if there's a change, invalidate related clauses
                            $pre_loop_context->removeVarFromConflictingClauses($var_id);

                            $loop_parent_context->possibly_assigned_var_ids[$var_id] = true;
                        }

                        if (isset($loop_context->vars_in_scope[$var_id])
                            && !$type->equals($loop_context->vars_in_scope[$var_id])
                        ) {
                            // widen the foreach context type with the initial context type
                            $next_type = Type::combineUnionTypes($next_type, $loop_context->vars_in_scope[$var_id]);

                            // if there's a change, invalidate related clauses
                            $pre_loop_context->removeVarFromConflictingClauses($var_id);
                        }

                        // a pass that would start as the last one did goes the same way, so the variable keeps
                        // what the last one left in it: `$a` assigned in a loop entered with `$a` possibly undefined
                        // starts the next pass possibly undefined again. A reference may have been bound in the
                        // meantime (`$b =& $a`), which its type doesn't show.
                        if ($next_type !== $type) {
                            $next_pass_types[$var_id] = $next_type;

                            if (isset($continue_context->references_in_scope[$var_id])
                                || isset($continue_context->references_to_external_scope[$var_id])
                                || in_array($var_id, $continue_context->references_in_scope, true)
                                || count($pre_loop_context->clauses) !== $clause_count
                                || !isset($pass_start_types[$var_id])
                                || !self::startTheSame($next_type, $pass_start_types[$var_id])
                            ) {
                                $has_changes = true;
                            }
                        }
                    } else {
                        // the next iteration starts with what this one left in the variable (see below)
                        if (self::isLoopVar($var_id)
                            && (!isset($loop_var_types_at_start[$var_id])
                                || !self::startTheSame(
                                    $type->setPossiblyUndefined(false),
                                    $loop_var_types_at_start[$var_id],
                                ))
                        ) {
                            $has_changes = true;
                        }

                        $vars_to_remove[] = $var_id;
                    }
                }

                $clause_count = count($pre_loop_context->clauses);

                // a clause on what the loop writes holds where it starts, not where the next iteration does, even when
                // the write leaves the type as it was (`mixed`)
                foreach ($assignment_mapper->getWrittenVarIds() as $var_id => $_) {
                    $pre_loop_context->removeVarFromConflictingClauses($var_id);
                }

                // and so does one on a property a call in the body wrote (`$this->p`). Stamps on variables are left
                // out: they also come from narrowing one (iterating it in a nested foreach) or passing it to a
                // callable that may take it by reference
                $changed_var_stamps = [];

                foreach ($continue_context->parent_remove_vars as $var_id => $stamp) {
                    if (str_contains($var_id, '->') || str_contains($var_id, '::')) {
                        $changed_var_stamps[$var_id] = $stamp;
                    }
                }

                $pre_loop_context->removeClausesOfVarsChangedWith($changed_var_stamps);

                if (count($pre_loop_context->clauses) !== $clause_count) {
                    $has_changes = true;
                }

                foreach ($original_parent_context->vars_in_scope as $var_id => $_) {
                    if (isset($continue_context->vars_in_scope[$var_id])) {
                        continue;
                    }

                    if (self::isLoopVar($var_id)) {
                        // a variable the body unset is gone where the next iteration starts only if the body ran:
                        // it's possibly undefined there
                        if (!isset($unset_in_loop_vars[$var_id])) {
                            $unset_in_loop_vars[$var_id] = true;
                            $has_changes = true;
                        }
                    } elseif (!isset($forgotten_in_loop_vars[$var_id])) {
                        // what the body forgot of a property, an offset or a call result (a function wrote the
                        // property through its parameter) is not known where the next iteration starts either
                        $forgotten_in_loop_vars[$var_id] = true;
                        $has_changes = true;
                    }
                }

                // a variable an iteration only possibly defines (a foreach over a possibly empty array, the right
                // operand of `||`) is possibly defined where the next one starts
                foreach ($continue_context->vars_possibly_in_scope as $var_id => $_) {
                    if (!isset($continue_context->vars_in_scope[$var_id])
                        && !isset($pre_loop_context->vars_possibly_in_scope[$var_id])
                        && !isset($possibly_defined_in_loop_vars[$var_id])
                        && self::isLoopVar($var_id)
                    ) {
                        $possibly_defined_in_loop_vars[$var_id] = true;
                        $has_changes = true;
                    }
                }

                foreach ($unset_in_loop_vars as $var_id => $_) {
                    if (!isset($continue_context->vars_in_scope[$var_id])) {
                        $continue_context->vars_in_scope[$var_id]
                            = $original_parent_context->vars_in_scope[$var_id]->setPossiblyUndefined(true);
                    }
                }

                // the variables the loop defines are possibly defined where the next iteration starts, holding what
                // an iteration left in them where it ended or continued: the other ones defined in the loop go
                foreach ($loop_scope->possibly_defined_loop_vars as $var_id => $type) {
                    if (!isset($continue_context->vars_in_scope[$var_id])
                        && !isset($original_parent_context->vars_in_scope[$var_id])
                        && !in_array($var_id, $always_assigned_before_loop_body_vars, true)
                        && !$is_do
                    ) {
                        $vars_to_remove[] = $var_id;

                        // only a `continue` defines it
                        if (self::isLoopVar($var_id)
                            && (!isset($loop_var_types_at_start[$var_id])
                                || !self::startTheSame(
                                    $type->setPossiblyUndefined(false),
                                    $loop_var_types_at_start[$var_id],
                                ))
                        ) {
                            $has_changes = true;
                        }
                    }
                }

                $body_has_returned = $continue_context->has_returned;
                $continue_context->has_returned = false;

                $loop_parent_context->vars_possibly_in_scope += $continue_context->vars_possibly_in_scope;

                self::keepNullArrayOffsetsReadOnEveryPath($loop_parent_context, $continue_context, $loop_scope);

                if ($loop_scope->final_actions !== [ScopeAnalyzer::ACTION_BREAK]) {
                    $loop_scope->addReferencesAtPassEnd($continue_context);
                }

                // if there are no changes to the types, no need to re-examine
                if (!$has_changes && !$force_pass) {
                    $settled = true;

                    break;
                }

                $force_pass = false;

                foreach ($next_pass_types as $var_id => $next_type) {
                    $continue_context->vars_in_scope[$var_id] = $next_type;
                }

                foreach ($vars_to_remove as $var_id) {
                    if (!self::isLoopVar($var_id) || isset($continue_context->references_in_scope[$var_id])) {
                        $continue_context->removePossibleReference($var_id);

                        continue;
                    }

                    // the end of a body that returns or throws doesn't go on to the next iteration: only its
                    // continues do
                    $at_end = $body_has_returned ? null : $continue_context->vars_in_scope[$var_id] ?? null;
                    $at_continues = $loop_scope->possibly_defined_loop_vars[$var_id] ?? null;

                    if (!$at_end && !$at_continues) {
                        $continue_context->remove($var_id);

                        continue;
                    }

                    $loop_var_types_at_start[$var_id] = Type::combineUnionTypes($at_end, $at_continues)
                        ->setPossiblyUndefined(false);
                    $continue_context->vars_in_scope[$var_id] = $loop_var_types_at_start[$var_id]
                        ->setPossiblyUndefined(true);
                    $continue_context->vars_possibly_in_scope[$var_id] = true;
                }

                $continue_context->clauses = $pre_loop_context->clauses;
                $continue_context->byref_constraints = $pre_loop_context->byref_constraints;

                if ($loop_scope->iterations_are_closure_calls) {
                    self::startNextClosureCall($loop_scope, $continue_context, $pre_loop_context);
                }

                $vars_at_iteration_start = self::copyWithoutReferences($continue_context->vars_in_scope);
                $pass_start_types = $vars_at_iteration_start;

                $analyzer->setMixedCountsForFile($statements_analyzer->getFilePath(), $original_mixed_counts);
                $bounds_at_kept_pass_start = $type_variable_tracker->snapshotBounds();
                // like their issues, the edits of the passes before the last one are dropped
                FileManipulationBuffer::restoreEdits($edits_before_loop);
                IssueBuffer::startRecording();
                $statements_analyzer->resumeAnalysis();

                // what a pass computed of the condition (the assertions of its operands too) and of the body is no
                // longer true of the next one
                $traverser = new PhpParser\NodeTraverser;

                $traverser->addVisitor(
                    new NodeCleanerVisitor(
                        $statements_analyzer->node_data,
                    ),
                );
                $traverser->traverse([...$pre_conditions, ...$stmts]);

                if (!$is_do) {
                    foreach ($pre_conditions as $condition_offset => $pre_condition) {
                        self::applyPreConditionToLoopContext(
                            $statements_analyzer,
                            $pre_condition,
                            $pre_condition_clauses[$condition_offset],
                            $continue_context,
                            $loop_parent_context,
                            false,
                            written_var_ids: $condition_written_var_ids,
                            decides: $condition_offset >= $first_deciding_condition,
                            changed_var_ids_in_condition: $loop_scope->vars_changed_by_condition,
                            forgets_mixed_items: $forgets_mixed_items,
                        );
                    }
                }

                foreach ($always_assigned_before_loop_body_vars as $var_id) {
                    if ((!isset($continue_context->vars_in_scope[$var_id])
                            || self::differ(
                                $continue_context->vars_in_scope[$var_id],
                                $pre_loop_context->vars_in_scope[$var_id],
                            )
                            || $continue_context->vars_in_scope[$var_id]->from_docblock
                                !== $pre_loop_context->vars_in_scope[$var_id]->from_docblock
                            // the value of an iteration is not the one the last one ended with
                            || array_keys($continue_context->vars_in_scope[$var_id]->parent_nodes)
                                !== array_keys($pre_loop_context->vars_in_scope[$var_id]->parent_nodes)
                        )
                    ) {
                        if (isset($pre_loop_context->vars_in_scope[$var_id])) {
                            $continue_context->vars_in_scope[$var_id] = $pre_loop_context->vars_in_scope[$var_id];
                        } else {
                            $continue_context->removePossibleReference($var_id);
                        }
                    }
                }

                $continue_context->clauses = $pre_loop_context->clauses;

                $continue_context->protected_var_ids = $loop_scope->protected_var_ids;

                // only compared when the pass may be followed by one for the data-flow graph
                $vars_at_pass_start = $statements_analyzer->data_flow_graph && !$data_flow_pass_added
                    ? self::copyWithoutReferences($continue_context->vars_in_scope)
                    : [];

                $loop_scope->vars_at_breaks = null;
                $loop_scope->vars_at_continues = null;

                self::forgetBranchAssignmentsInTheLoop($continue_context, $stmts, $loop_scope);
                if (Perf\Collector::$enabled) {
                    Perf\Collector::work('loop.body_passes');
                }
                $statements_analyzer->analyze($stmts, $continue_context, null, $loop_scope->body_start);
                self::forgetWhatTheCodeNotAnalysedWrites($statements_analyzer, $continue_context);
                // the conditions and the next pass don't run right after what the body assigned
                $loop_scope->pass_assigned_types = [];

                self::updateLoopScopeContexts(
                    $loop_scope,
                    $loop_context,
                    $continue_context,
                    $original_parent_context,
                    $body_end_is_reached,
                );

                $continue_context->protected_var_ids = $original_protected_var_ids;

                self::analyzeLoopEnd(
                    $statements_analyzer,
                    $pre_conditions,
                    $pre_condition_clauses,
                    $post_expressions,
                    $continue_context,
                    $loop_parent_context,
                    $is_do,
                    $inner_do_context,
                    $condition_written_var_ids,
                    $forgets_mixed_items,
                );

                $recorded_issues = IssueBuffer::clearRecordingLevel();

                IssueBuffer::stopRecording();

                $issues_at_stops += self::getIssuesAtStop($statements_analyzer, $recorded_issues);

                // a range the passes keep shifting (`$i += rand(1, 3)`) would go further on the iterations not
                // analysed: its bound is moved to the next int the loop compares it with (`if ($i < 10) $i++`) and
                // the body analysed once more with it. The pass after that one starts with what the widened pass
                // ended with, which gets back the bounds the body enforces (`$i = min(10, $i + 1)`). A range that
                // still goes past that is widened again, and then unbounded.
                if ($i + 1 === $max_passes && $widening_passes < 4) {
                    $widened_var_types = [];

                    if ($widening_passes !== 1) {
                        $vars_at_start = array_diff_key(
                            $vars_at_iteration_start,
                            array_flip($always_assigned_before_loop_body_vars),
                        );
                        $vars_at_end = self::getVarsStartingNextIteration(
                            $continue_context,
                            $loop_scope,
                            $post_expressions,
                        );

                        $widened_var_types = self::getWidenedIntRanges(
                            $vars_at_start,
                            $vars_at_end,
                            null,
                            $type_variable_tracker,
                        );

                        if ($widened_var_types && $widening_passes !== 3) {
                            $widening_bounds ??= self::getWideningBounds($loop_nodes);

                            $widened_var_types = self::getWidenedIntRanges(
                                $vars_at_start,
                                $vars_at_end,
                                $widening_bounds,
                                $type_variable_tracker,
                            );
                        }

                        $widened_var_types = self::getWidenedLists($vars_at_start, $vars_at_end, $widened_var_types);
                        $widened_var_types = self::getWidenedNestedArrays(
                            $vars_at_start,
                            $vars_at_end,
                            $widened_var_types,
                        );
                    }

                    if ($widened_var_types || $widening_passes === 1) {
                        // in place: a variable keeps the references it shares
                        foreach ($widened_var_types as $var_id => $widened_type) {
                            $continue_context->vars_in_scope[$var_id] = $widened_type;
                        }
                        ++$max_passes;
                        ++$widening_passes;
                        // the pass after the widened one only goes on if that one changed something: started as it did,
                        // it would go the same way
                        $force_pass = $widened_var_types !== [];
                    } else {
                        $widening_passes = 4;
                    }
                }

                // a string each pass changes (`$s .= 'a'`) would be another one still on the iterations not analysed.
                // One more pass tells it from one the passes were too few to settle (`$s = 'ab'`); if it changes
                // again its literals are widened to any literal string
                if ($i + 1 === $max_passes && $string_passes < 2) {
                    $widened_strings = self::getWidenedStrings(
                        array_diff_key($vars_at_iteration_start, array_flip($always_assigned_before_loop_body_vars)),
                        self::getVarsStartingNextIteration($continue_context, $loop_scope, $post_expressions),
                    );

                    if ($string_passes === 0 && $widened_strings) {
                        $growing_string_var_ids = $widened_strings;
                        ++$max_passes;
                    } elseif ($string_passes === 1) {
                        $widened_strings = array_intersect_key($widened_strings, $growing_string_var_ids);

                        foreach ($widened_strings as $var_id => $widened_type) {
                            $continue_context->vars_in_scope[$var_id] = $widened_type;
                        }

                        if ($widened_strings) {
                            ++$max_passes;
                            $force_pass = true;
                        }
                    }

                    ++$string_passes;
                }

                // the passes counted from the assignment map don't cover every chain of copies (`$a = $b; $b = $c;
                // $c = "s";`): a type still changing in the last pass is carried to the variables it goes into by
                // one more pass. Along a chain, the variables a pass changes aren't those the previous one changed:
                // the same ones changing again keep changing on their own (`$e[$k] = [$e[$k] ?? null]`) and would
                // never settle.
                if ($i + 1 === $max_passes && $propagation_passes < $max_propagation_passes) {
                    $changed_feeding_var_ids = self::getChangedVarIds(
                        $feeding_var_ids,
                        $vars_at_iteration_start,
                        self::getVarsStartingNextIteration($continue_context, $loop_scope, $post_expressions),
                    );

                    if ($changed_feeding_var_ids
                        && $changed_feeding_var_ids !== $previously_changed_feeding_var_ids
                    ) {
                        ++$max_passes;
                        ++$propagation_passes;
                    }

                    $previously_changed_feeding_var_ids = $changed_feeding_var_ids;
                }

                // each pass of `$flags |= $flag` can combine one more literal into the others. Eight more passes
                // are enough for independent flags to outgrow the literals a union keeps and become an int
                if ($i + 1 === $max_passes
                    && $bitwise_passes < 8
                    && self::getChangedVarIds(
                        $bitwise_var_ids,
                        $vars_at_iteration_start,
                        self::getVarsStartingNextIteration($continue_context, $loop_scope, $post_expressions),
                    )
                ) {
                    ++$max_passes;
                    ++$bitwise_passes;
                }

                if ($i + 1 === $max_passes
                    && !$data_flow_pass_added
                    && $statements_analyzer->data_flow_graph
                    && self::hasNewParentNodes($vars_at_pass_start, $continue_context->vars_in_scope)
                    // the variables each pass starts over are the same at the start of the next one
                    && self::hasChangesBesides(
                        $always_assigned_before_loop_body_vars,
                        $vars_at_pass_start,
                        $continue_context->vars_in_scope,
                    )
                ) {
                    ++$max_passes;
                    $data_flow_pass_added = true;
                    $force_pass = true;
                }
            }

            // the check before a pass adds what the previous one possibly defined: the last pass has none after it
            $loop_parent_context->vars_possibly_in_scope += $continue_context->vars_possibly_in_scope;

            if ($loop_scope->final_actions !== [ScopeAnalyzer::ACTION_BREAK]) {
                if (!$settled) {
                    $loop_scope->addReferencesAtPassEnd($continue_context);
                } elseif ($i === 0) {
                    // the body was only analysed with the references it starts the first iteration with
                    $loop_scope->references_in_scope_at_iteration_ends[] = $pre_loop_context->references_in_scope;
                }
            }

            // kept for the next analysis of this loop when the variables it defines no longer change; a variable the
            // body unsets would also have to start possibly undefined
            if ($loop_id !== null) {
                if ($unset_in_loop_vars
                    || (!$settled && !self::doLoopVarsEndAsTheyStarted(
                        $continue_context,
                        $loop_scope,
                        $loop_var_types_at_start,
                        $original_parent_context,
                        $always_assigned_before_loop_body_vars,
                    ))
                ) {
                    unset($outermost_loop_scope->inner_loop_start_vars[$loop_id]);
                } else {
                    $outermost_loop_scope->inner_loop_start_vars[$loop_id] = [
                        $loop_var_types_at_start,
                        $possibly_defined_in_loop_vars,
                    ];
                }
            }

            if (!$condition_written_var_ids) {
                $condition_written_var_ids = $first_condition_written_var_ids;
            }

            // like their issues, the bounds the passes before the last one gave the type variables minted before the
            // loop are dropped: the last pass records them again with the types the loop leaves. They stay until then,
            // as the last pass reads them before recording its own (a value taken from a collection a previous
            // iteration filled).
            $type_variable_tracker->discardBoundsRecordedBetween(
                $bounds_before_loop,
                $bounds_at_kept_pass_start,
            );

            $stopping_node = $statements_analyzer->stopping_node;

            if ($stopping_node !== null) {
                $recorded_issues = self::mergeIssuesAtStop(
                    $issues_at_stops[spl_object_id($stopping_node)] ?? [],
                    $recorded_issues,
                    $stopping_node,
                );
            }

            if ($recorded_issues) {
                $first_pass_mixed_issues = $statements_analyzer->analysis_stopped
                    ? self::getMixedIssues($first_pass_issues)
                    : [];

                foreach ($recorded_issues as $recorded_issue) {
                    // a value only mixed because the code that assigns it isn't analysed
                    if ($statements_analyzer->analysis_stopped
                        && self::isDueToAMixedValue($recorded_issue)
                        && (!isset($first_pass_mixed_issues[self::getIssueKey($recorded_issue)])
                            || self::isAboutOneOf($recorded_issue, $first_assigned_after_stop))
                    ) {
                        continue;
                    }

                    // if we're not in any loops then this will just result in the issue being emitted
                    IssueBuffer::bubbleUp($recorded_issue);
                }
            }
        }

        $does_sometimes_break = in_array(ScopeAnalyzer::ACTION_BREAK, $loop_scope->final_actions, true);
        $does_always_break = $loop_scope->final_actions === [ScopeAnalyzer::ACTION_BREAK];

        // the body is analysed in the continue context: the loop context does not get what it rebinds
        foreach ($loop_scope->references_in_scope_at_exits as $references_in_scope_at_exit) {
            $loop_parent_context->detachReferencesReboundWhere(
                $references_in_scope_at_exit,
                $statements_analyzer,
                $loop_nodes,
            );
        }

        $loop_parent_context->mergeConstraintsOfReferencesReboundIn(
            $continue_context,
            $loop_nodes,
            $statements_analyzer->codebase,
        );

        $left_by_breaks_or_an_iteration = [];

        if ($does_sometimes_break) {
            foreach ($loop_scope->possibly_redefined_loop_parent_vars as $var => $type) {
                $type_at_breaks = $is_do ? $loop_scope->getTypeAtBreaks($var) : null;

                // the body of a do-while always runs: the loop is left with what the breaks or the end of an
                // iteration leave, not with what the variable held before it or where an iteration starts
                if ($type_at_breaks !== null) {
                    $loop_parent_context->vars_in_scope[$var] = Type::combineUnionTypes($type, $type_at_breaks);
                    $left_by_breaks_or_an_iteration[$var] = true;
                } else {
                    $loop_parent_context->vars_in_scope[$var] = Type::combineUnionTypes(
                        $type,
                        $loop_parent_context->vars_in_scope[$var],
                    );
                }

                $loop_parent_context->possibly_assigned_var_ids[$var] = true;
            }
        }

        foreach ($loop_scope->forgotten_at_breaks as $var_id => $_) {
            $loop_parent_context->remove($var_id, false);
        }

        foreach ($loop_parent_context->vars_in_scope as $var_id => $type) {
            if (!isset($loop_context->vars_in_scope[$var_id])) {
                continue;
            }

            if (!isset($left_by_breaks_or_an_iteration[$var_id])
                && self::differ($loop_context->vars_in_scope[$var_id], $type)
            ) {
                $loop_parent_context->vars_in_scope[$var_id] = Type::combineUnionTypes(
                    $loop_parent_context->vars_in_scope[$var_id],
                    $loop_context->vars_in_scope[$var_id],
                );

                $loop_parent_context->removeVarFromConflictingClauses($var_id);
            } else {
                $loop_parent_context->vars_in_scope[$var_id]
                    = $loop_parent_context->vars_in_scope[$var_id]->addParentNodes(
                        $loop_context->vars_in_scope[$var_id]->parent_nodes,
                    )
                ;
            }
        }

        // an iteration that always returns or throws doesn't go on to leave the loop
        if (!$does_always_break
            && ($body_end_is_reached || in_array(ScopeAnalyzer::ACTION_CONTINUE, $loop_scope->final_actions, true))
        ) {
            foreach ($loop_parent_context->vars_in_scope as $var_id => $type) {
                if (!isset($continue_context->vars_in_scope[$var_id])) {
                    $loop_parent_context->removePossibleReference($var_id);
                    continue;
                }

                if ($continue_context->vars_in_scope[$var_id]->hasMixed()) {
                    $continue_context->vars_in_scope[$var_id]
                        = $continue_context->vars_in_scope[$var_id]->addParentNodes(
                            $loop_parent_context->vars_in_scope[$var_id]->parent_nodes,
                        )
                    ;

                    // a mixed value the loop condition narrowed (`non-empty-mixed`) is not narrowed where the loop
                    // is left, and a narrowed mixed the loop assigned may not hold the type before the loop, which is
                    // still there where the loop is left before it ran: they are combined
                    $loop_parent_context->vars_in_scope[$var_id] = $loop_parent_context->vars_in_scope[$var_id]
                        ->hasMixed()
                        || !$continue_context->vars_in_scope[$var_id]->isVanillaMixed()
                        ? Type::combineUnionTypes(
                            $loop_parent_context->vars_in_scope[$var_id],
                            $continue_context->vars_in_scope[$var_id],
                        )
                        : self::getMixedAfterLoop(
                            $loop_parent_context->vars_in_scope[$var_id],
                            $continue_context->vars_in_scope[$var_id],
                        );

                    // what the clauses say of a variable the loop did not change still holds where it is left
                    if (($continue_context->parent_remove_vars[$var_id] ?? 0)
                        > ($loop_parent_context->parent_remove_vars[$var_id] ?? 0)
                    ) {
                        $loop_parent_context->removeVarFromConflictingClauses($var_id);
                    }

                    continue;
                }

                if (self::differ($continue_context->vars_in_scope[$var_id], $type)) {
                    $loop_parent_context->vars_in_scope[$var_id] = Type::combineUnionTypes(
                        $loop_parent_context->vars_in_scope[$var_id],
                        $continue_context->vars_in_scope[$var_id],
                    );

                    $loop_parent_context->removeVarFromConflictingClauses($var_id);
                } else {
                    $loop_parent_context->vars_in_scope[$var_id] =
                        $loop_parent_context->vars_in_scope[$var_id]->setParentNodes([
                            ...$loop_parent_context->vars_in_scope[$var_id]->parent_nodes,
                            ...$continue_context->vars_in_scope[$var_id]->parent_nodes,
                        ])
                    ;
                }
            }
        }

        $loop_scope->condition_written_vars = $condition_written_var_ids;

        self::markVarsUnsetAtJumpsPossiblyUndefined(
            $loop_parent_context,
            $loop_scope,
            $pre_conditions,
            $post_expressions,
        );

        // all the comma separated conditions of a for are evaluated, but only the first operand of the && of a while
        foreach ($only_last_condition_decides ? $pre_conditions : array_slice($pre_conditions, 0, 1) as $evaluated) {
            self::addAlwaysWrittenVarIds(
                $evaluated,
                $loop_context->self,
                $statements_analyzer,
                $loop_scope->condition_always_written_var_ids,
            );
        }

        if ($pre_conditions && $pre_condition_clauses && (!$does_sometimes_break || $left_by_breaks_or_an_iteration)) {
            // if the loop contains an assertion and there are no break statements, we can negate that assertion
            // and apply it to the current context

            $deciding_condition = null;

            foreach ($pre_conditions as $i => $pre_condition) {
                if (!$only_last_condition_decides || $i === count($pre_conditions) - 1) {
                    $deciding_condition = $deciding_condition
                        ? new VirtualBooleanAnd($deciding_condition, $pre_condition, $pre_condition->getAttributes())
                        : $pre_condition;
                }
            }

            try {
                $negated_pre_condition_clauses = $deciding_condition
                    ? FormulaGenerator::getNegatedFormula(
                        array_merge(...$pre_condition_clauses),
                        $deciding_condition,
                        spl_object_id($deciding_condition),
                        $loop_context->self,
                        $statements_analyzer,
                        $codebase,
                    )
                    : [];
            } catch (ComplicatedExpressionException) {
                $negated_pre_condition_clauses = [];
            }

            // what the condition says of an item of a mixed variable was forgotten, but once the condition is false
            // the variable is set (`while (!isset($a["k"]))`), as after `if (!isset($a["k"])) return;`
            if ($forgets_mixed_items && $deciding_condition) {
                $deciding_condition_id = spl_object_id($deciding_condition);

                $negated_pre_condition_clauses = [
                    ...$negated_pre_condition_clauses,
                    ...FormulaGenerator::getNegatedSetMixedVarClausesOf(
                        FormulaGenerator::getFormula(
                            $deciding_condition_id,
                            $deciding_condition_id,
                            $deciding_condition,
                            $loop_context->self,
                            $statements_analyzer,
                            $codebase,
                            cache: false,
                        ),
                        $deciding_condition,
                        $loop_parent_context,
                        $deciding_condition_id,
                        $statements_analyzer,
                        $codebase,
                    ),
                ];
            }

            $negated_pre_condition_types = Algebra::getTruthsFromFormula($negated_pre_condition_clauses);

            if (!$does_sometimes_break) {
                $loop_scope->exit_truths = $negated_pre_condition_types;
            }

            // a do-while is left after its body, where its condition is not yet assumed; a while or for loop is also
            // left before its body ever runs: the parent context holds the types of both ways out, but what the
            // condition writes holds what evaluating it left on either
            $exit_context = $loop_parent_context;

            // with a break, the loop is also left by the breaks: the types they leave are kept, and the condition's
            // exit is the end of the body with the condition false
            if ($does_sometimes_break) {
                $exit_context = clone $loop_parent_context;

                foreach ($left_by_breaks_or_an_iteration as $var_id => $_) {
                    $end_of_body_type = ($inner_do_context ?? $continue_context)->vars_in_scope[$var_id] ?? null;

                    if ($end_of_body_type !== null && isset($exit_context->vars_in_scope[$var_id])) {
                        $exit_context->vars_in_scope[$var_id] = $end_of_body_type;
                    }
                }
            }

            self::applyExitTruths(
                $statements_analyzer,
                $negated_pre_condition_types,
                $is_do ? ($inner_do_context ?? $continue_context) : $loop_parent_context,
                $is_do ? [] : $condition_written_var_ids,
                $loop_scope->condition_always_written_var_ids,
                $is_do ? null : $loop_scope->vars_changed_by_condition,
                $exit_context,
                $does_sometimes_break ? null : new CodeLocation($statements_analyzer, $pre_conditions[0]),
            );

            if ($does_sometimes_break) {
                foreach ($left_by_breaks_or_an_iteration as $var_id => $_) {
                    $type_at_breaks = $loop_scope->getTypeAtBreaks($var_id);

                    if ($type_at_breaks !== null && isset($exit_context->vars_in_scope[$var_id])) {
                        $loop_parent_context->vars_in_scope[$var_id] = Type::combineUnionTypes(
                            $type_at_breaks,
                            $exit_context->vars_in_scope[$var_id],
                        );
                    }
                }
            }

            // a loop without a break is left once the condition is false, and then both operands of an `||` ran
            if (!$is_do) {
                $written_when_false_types = [];

                if ($deciding_condition) {
                    self::addWrittenWhenFalseTypes(
                        $deciding_condition,
                        $loop_context->self,
                        $statements_analyzer,
                        $written_when_false_types,
                    );
                }

                foreach ($written_when_false_types as $var_id => $type) {
                    if (!isset($loop_parent_context->vars_in_scope[$var_id])) {
                        $loop_parent_context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(false);
                    } elseif ($loop_parent_context->vars_in_scope[$var_id]->possibly_undefined) {
                        $loop_parent_context->vars_in_scope[$var_id]
                            = $loop_parent_context->vars_in_scope[$var_id]->setPossiblyUndefined(false);
                    }

                    unset($loop_parent_context->vars_possibly_in_scope[$var_id]);
                }
            }
        }

        if ($always_enters_loop) {
            // Variables assigned before the loop body (e.g. a foreach key/value)
            // that are never reassigned inside the body are guaranteed to hold
            // their loop-assigned type after the loop, even if it breaks or
            // continues, so they must not be merged back to their pre-loop type.
            $always_assigned_unmodified_vars = array_values(array_filter(
                $always_assigned_before_loop_body_vars,
                static fn(string $var_id): bool => !isset($assignment_map[$var_id]),
            ));

            self::setLoopVars(
                $continue_context,
                $loop_parent_context,
                $loop_scope,
                $always_assigned_unmodified_vars,
                is_left_after_an_iteration: $pre_conditions === [],
            );

            // a loop entered at least once whose body always returns or throws never goes on after it; a call of a
            // function that never returns is only known to do so once the body was analysed
            if ($pre_conditions === []
                && ScopeAnalyzer::getControlActions($stmts, $statements_analyzer->node_data, []) === [
                    ScopeAnalyzer::ACTION_END,
                ]
                && !ScopeAnalyzer::containsGoto($stmts)
            ) {
                $loop_parent_context->has_returned = true;
            }
        }

        $loop_parent_context->releaseKeysReleasedOn(
            $continue_context->list_key_bound_lists,
            $loop_scope->getPathsOut($continue_context),
        );
        $loop_parent_context->removeClausesOfVarsChangedIn($loop_context);
        $loop_parent_context->removeClausesOfVarsChangedIn($continue_context);
        // a break or continue out of a nested scope that does not end in the loop body, such as a switch case left
        // through its breaks, changed these
        $loop_parent_context->removeClausesOfVarsChangedWith($loop_scope->parent_remove_vars_at_jumps);

        if ($inner_do_context) {
            // what the condition throws is thrown by the loop too
            $inner_do_context->mergeExceptions($continue_context);
            $continue_context = $inner_do_context;
        }

        // Track references set in the loop to make sure they aren't reused later
        $loop_parent_context->updateReferencesPossiblyFromConfusingScope(
            $continue_context,
            $statements_analyzer,
        );

        self::keepReferencesReleasedOnEveryPath(
            $loop_parent_context,
            $loop_scope,
            [...$pre_conditions, ...$post_expressions],
            $always_enters_loop,
        );
    }

    /**
     * A variable unset before a `break` or a `continue` is possibly undefined after the loop, unless the conditions
     * or post-expressions evaluated after the `continue` may assign it
     *
     * @param list<PhpParser\Node\Expr> $pre_conditions
     * @param array<PhpParser\Node\Expr> $post_expressions
     */
    private static function markVarsUnsetAtJumpsPossiblyUndefined(
        Context $loop_parent_context,
        LoopScope $loop_scope,
        array $pre_conditions,
        array $post_expressions,
    ): void {
        $assigned_after_continue = $loop_scope->vars_at_continues !== null
            ? self::getAssignedVarIds([...$pre_conditions, ...$post_expressions], $loop_parent_context->self)
            : [];

        foreach ($loop_parent_context->vars_in_scope as $var_id => $type) {
            if ($type->possibly_undefined || !self::isLoopVar($var_id)) {
                continue;
            }

            // unset before one jump and set at the others is possibly undefined too
            if (($loop_scope->vars_at_breaks !== null
                    && !$loop_scope->breaks_through_finally
                    && (!isset($loop_scope->vars_at_breaks[$var_id])
                        || $loop_scope->vars_at_breaks[$var_id]->possibly_undefined))
                || ($loop_scope->vars_at_continues !== null
                    && !$loop_scope->continues_through_finally
                    && (!isset($loop_scope->vars_at_continues[$var_id])
                        || $loop_scope->vars_at_continues[$var_id]->possibly_undefined)
                    && !isset($assigned_after_continue[$var_id]))
            ) {
                $loop_parent_context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true);
            }
        }
    }

    /**
     * After the loop, an offset was read only if it was read where the loop isn't entered, at the end of the body and
     * at every `break` and `continue`
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function keepNullArrayOffsetsReadOnEveryPath(
        Context $loop_parent_context,
        Context $continue_context,
        LoopScope $loop_scope,
    ): void {
        $loop_parent_context->intersectNullArrayOffsets($continue_context);

        if ($loop_scope->null_array_offsets_read_at_jumps !== null) {
            $loop_parent_context->null_array_offsets_read = array_intersect_key(
                $loop_parent_context->null_array_offsets_read,
                $loop_scope->null_array_offsets_read_at_jumps,
            );
        }
    }

    /**
     * After the loop, a reference was released only if it was released at the end of each pass over the body, at every
     * `break` and `continue`, and before the loop unless it is always entered
     *
     * @param array<PhpParser\Node\Expr> $exprs_after_the_body
     */
    private static function keepReferencesReleasedOnEveryPath(
        Context $loop_parent_context,
        LoopScope $loop_scope,
        array $exprs_after_the_body,
        bool $always_enters_loop,
    ): void {
        $released_references = $loop_scope->released_references ?? [];

        // iterations that start with other references than the analysed ones may bind a released one back
        foreach ($loop_scope->references_in_scope_at_iteration_ends as $references_in_scope) {
            /** @psalm-suppress LooseEqualityComparison the same references, in any order */
            if ($references_in_scope != $loop_scope->references_in_scope_at_iteration_ends[0]) {
                $released_references = [];
            }
        }

        if (!$always_enters_loop) {
            $released_references = array_intersect_key(
                $released_references,
                $loop_parent_context->released_references,
            );
        }

        $loop_parent_context->keepReferencesReleasedOnEveryPath(
            Context::withoutReferencesReboundIn($released_references, $exprs_after_the_body),
        );
    }

    /**
     * A copy of the types of a context that writes through a reference don't change: a copied array shares its PHP
     * references with the original
     *
     * @param array<string, Union> $vars_in_scope
     * @return array<string, Union>
     * @psalm-pure
     */
    private static function copyWithoutReferences(array $vars_in_scope): array
    {
        return array_map(static fn(Union $type): Union => $type, $vars_in_scope);
    }

    /**
     * @param array<string, Union> $before
     * @param array<string, Union> $after
     * @psalm-pure
     */
    private static function hasNewParentNodes(array $before, array $after): bool
    {
        foreach ($after as $var_id => $type) {
            if ($type->parent_nodes
                && isset($before[$var_id])
                && array_diff_key($type->parent_nodes, $before[$var_id]->parent_nodes)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a variable other than $var_ids has another type, or a new data flow node, in $after than in $before
     *
     * @param array<string> $var_ids
     * @param array<string, Union> $before
     * @param array<string, Union> $after
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function hasChangesBesides(array $var_ids, array $before, array $after): bool
    {
        $after = array_diff_key($after, array_flip($var_ids));

        return self::hasNewParentNodes($before, $after)
            || self::getChangedVarIds(array_fill_keys(array_keys($after), true), $before, $after) !== [];
    }

    /**
     * Whether a loop condition is a literal that is always truthy (`true`, `1`): the loop is then only left by a break
     */
    public static function isAlwaysTruthyCondition(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $condition,
    ): bool {
        return SimpleTypeInferer::infer(
            $statements_analyzer->codebase,
            new NodeDataProvider(),
            $condition,
            $statements_analyzer->getAliases(),
            $statements_analyzer,
        )?->isAlwaysTruthy() ?? false;
    }

    /**
     * A pass runs the assignments of the loop again: the assignments that reached a variable after a branch in the
     * previous pass no longer do once it is assigned at the same place
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     */
    private static function forgetBranchAssignmentsInTheLoop(
        Context $continue_context,
        array $stmts,
        LoopScope $loop_scope,
    ): void {
        $loop_start = $loop_scope->body_start ?? ($stmts ? reset($stmts)->getStartFilePos() : 0);

        foreach ($continue_context->branch_assigned_var_offsets as $var_id => [$assignment_after_branches]) {
            if ($assignment_after_branches >= $loop_start) {
                unset($continue_context->branch_assigned_var_offsets[$var_id]);
            }
        }
    }

    /**
     * @param array<string, Union> $init_var_types
     * @param array<string, int> $assigned_var_ids
     * @param list<PhpParser\Node\Expr> $pre_conditions
     * @param PhpParser\Node\Expr[] $post_expressions
     */
    public static function analyzeForOrWhile(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\For_|PhpParser\Node\Stmt\While_ $stmt,
        Context $context,
        bool $while_true,
        array $init_var_types,
        array $assigned_var_ids,
        array $pre_conditions,
        array $post_expressions,
    ): void {
        $pre_context = null;

        if ($while_true) {
            $pre_context = clone $context;
        }

        // the variables the condition is first evaluated with
        $entry_vars_in_scope = $context->vars_in_scope;
        $vars_possibly_in_scope_before_loop = $context->vars_possibly_in_scope;

        $for_context = clone $context;

        $for_context->inside_loop = true;
        $for_context->break_types[] = 'loop';

        $codebase = $statements_analyzer->codebase;

        if ($codebase->alter_code && $for_context->branch_point === null) {
            $for_context->branch_point = (int) $stmt->getAttribute('startFilePos');
        }

        $loop_scope = new LoopScope($for_context, $context);
        /** @var array<string, true>|null $closure_by_ref_var_ids */
        $closure_by_ref_var_ids = $stmt->getAttribute(LoopScope::CLOSURE_CALLS_ATTRIBUTE);

        if ($closure_by_ref_var_ids !== null) {
            $loop_scope->iterations_are_closure_calls = true;
            $loop_scope->closure_by_ref_var_ids = $closure_by_ref_var_ids;
        }
        // what the conditions assign runs before every run of the statements
        $loop_scope->body_start = $pre_conditions && !$while_true ? $pre_conditions[0]->getStartFilePos() : null;

        $loop_scope->protected_var_ids = array_merge(
            $assigned_var_ids,
            $context->protected_var_ids,
        );

        self::analyze(
            $statements_analyzer,
            $stmt->stmts,
            $pre_conditions,
            $post_expressions,
            $loop_scope,
            $inner_loop_context,
            false,
            false,
            $stmt instanceof PhpParser\Node\Stmt\For_,
        );

        if (!$inner_loop_context) {
            throw new UnexpectedValueException('There should be an inner loop context');
        }

        $always_enters_loop = $while_true
            || self::doesEnterLoop($statements_analyzer, $stmt, $init_var_types)
            || self::isConditionTrueOnEntry(
                $statements_analyzer,
                $context,
                $pre_conditions,
                // all the `&&` operands of a while hold where it is entered, only the last comma condition of a for
                $stmt instanceof PhpParser\Node\Stmt\For_ ? array_slice($pre_conditions, -1) : $pre_conditions,
                $entry_vars_in_scope,
                $vars_possibly_in_scope_before_loop,
            );

        if ($always_enters_loop) {
            self::keepReferencesReleasedOnEveryPath(
                $context,
                $loop_scope,
                [...$pre_conditions, ...$post_expressions],
                true,
            );
        }

        $can_leave_loop = !$while_true
            || in_array(ScopeAnalyzer::ACTION_BREAK, $loop_scope->final_actions, true);

        if ($always_enters_loop && $can_leave_loop) {
            self::setLoopVars($inner_loop_context, $context, $loop_scope, is_only_left_by_break: $while_true);

            if (!$while_true && !in_array(ScopeAnalyzer::ACTION_BREAK, $loop_scope->final_actions, true)) {
                // the loop is left after an iteration, once the condition evaluated again is false
                self::applyExitTruths(
                    $statements_analyzer,
                    $loop_scope->exit_truths,
                    $context,
                    $loop_scope->condition_written_vars,
                    $loop_scope->condition_always_written_var_ids,
                    $loop_scope->vars_changed_by_condition,
                    $context,
                    null,
                );
            }
        }

        if ($can_leave_loop) {
            self::addVarsWrittenByTheExitingCondition($context, $loop_scope);

            // the condition is evaluated before the loop is left, whatever happens in the body: all the
            // comma separated expressions of a for, but only the first operand of the && of a while
            $evaluated_conditions = $stmt instanceof PhpParser\Node\Stmt\For_
                ? $pre_conditions
                : array_slice($pre_conditions, 0, 1);

            $defined_here = [];

            $is_only_left_by_the_condition = !in_array(ScopeAnalyzer::ACTION_BREAK, $loop_scope->final_actions, true);

            foreach ($evaluated_conditions as $evaluated_condition) {
                self::setVarsAssignedInCondition(
                    $statements_analyzer,
                    $evaluated_condition,
                    $context,
                    $inner_loop_context,
                    $loop_scope->exit_truths,
                    $defined_here,
                    $is_only_left_by_the_condition,
                );
            }
        }

        $for_context->loop_scope = null;

        if ($can_leave_loop) {
            $context->vars_possibly_in_scope = [
                ...$context->vars_possibly_in_scope,
                ...$for_context->vars_possibly_in_scope,
            ];

            self::addVarsPossiblyDefinedInLoop(
                $context,
                $inner_loop_context,
                $loop_scope,
                $vars_possibly_in_scope_before_loop,
                $while_true,
            );

            self::addVarsDefinedByTheLoop($context, $entry_vars_in_scope, $stmt);
        } elseif ($pre_context) {
            $context->vars_possibly_in_scope = $pre_context->vars_possibly_in_scope;
        }

        $context->mergeVariableChecks($inner_loop_context);

        if ($loop_scope->jumps_skip_variable_checks) {
            $context->check_variables = false;
        }

        // nothing after the loop runs if no break leaves it, or if it is always entered and its body always returns or
        // throws; a goto may leave it either way
        if ((!$can_leave_loop
                || ($always_enters_loop
                    && ScopeAnalyzer::getControlActions($stmt->stmts, $statements_analyzer->node_data, []) === [
                        ScopeAnalyzer::ACTION_END,
                    ]))
            && !ScopeAnalyzer::containsGoto($stmt->stmts)
        ) {
            $context->has_returned = true;
        }

        if ($context->collect_exceptions) {
            $context->mergeExceptions($for_context);
            $context->mergeExceptions($inner_loop_context);
        }
    }

    /**
     * A variable defined on every way out of the loop (`while (true)` left by breaks, a foreach always entered) is
     * assigned by it, as by a statement of the code around it (a try counts on that). Which of its assignments it
     * holds is not known: a mixed one being typed later removes the MixedAssignment of its first appearance, as for a
     * variable the loop does not assign
     *
     * @param array<string, Union> $entry_vars_in_scope
     */
    public static function addVarsDefinedByTheLoop(
        Context $context,
        array $entry_vars_in_scope,
        PhpParser\Node\Stmt $stmt,
    ): void {
        foreach ($context->vars_in_scope as $var_id => $type) {
            if (!isset($context->assigned_var_ids[$var_id])
                && !$type->possibly_undefined
                && (!isset($entry_vars_in_scope[$var_id]) || $entry_vars_in_scope[$var_id]->possibly_undefined)
            ) {
                $loop_start = (int) $stmt->getAttribute('startFilePos');

                $context->assigned_var_ids[$var_id] = $loop_start;
                $context->branch_assigned_var_offsets[$var_id] = [$loop_start, []];
            }
        }
    }

    /**
     * A loop that a break leaves too is left where its condition is false with what evaluating the condition wrote
     * (`$t--`), which neither what the body ends with nor what the breaks leave holds
     */
    public static function addVarsWrittenByTheExitingCondition(Context $context, LoopScope $loop_scope): void
    {
        if (!in_array(ScopeAnalyzer::ACTION_BREAK, $loop_scope->final_actions, true)) {
            return;
        }

        foreach ($loop_scope->condition_written_vars as $var_id => $type) {
            if (!isset($context->vars_in_scope[$var_id])) {
                continue;
            }

            $type_at_breaks = $loop_scope->vars_at_breaks[$var_id] ?? null;

            // a variable every evaluation of the condition writes holds what the breaks leave or what the condition
            // wrote, not what it held before the loop or where an iteration ended
            if ($type_at_breaks !== null
                && isset($loop_scope->condition_always_written_var_ids[$var_id])
                && !$loop_scope->breaks_through_finally
                && !$type_at_breaks->isNever()
                && !$type_at_breaks->possibly_undefined
            ) {
                $context->vars_in_scope[$var_id] = Type::combineUnionTypes($type_at_breaks, $type)
                    ->addParentNodes($context->vars_in_scope[$var_id]->parent_nodes);

                continue;
            }

            $context->vars_in_scope[$var_id] = Type::combineUnionTypes($context->vars_in_scope[$var_id], $type);
        }
    }

    /**
     * Narrows the variables of the context to what the condition being false says of them where the loop is left
     *
     * @param array<string, list<list<Assertion>>> $exit_truths
     * @param array<string, Union> $condition_written_vars what the variables the condition writes hold where the loop
     *                                                    is left, rather than what the exit context says
     * @param array<string, true>|null $vars_changed_by_condition a property the body forgot is narrowed too, unless
     *                                                            the condition may have changed it after testing it;
     *                                                            null to narrow only what is known of the context
     */
    private static function applyExitTruths(
        StatementsAnalyzer $statements_analyzer,
        array $exit_truths,
        Context $exit_context,
        array $condition_written_vars,
        array $always_written_var_ids,
        ?array $vars_changed_by_condition,
        Context $context,
        ?CodeLocation $code_location,
    ): void {
        $exit_vars = $exit_context->vars_in_scope;
        $overridden_var_ids = [];

        foreach ($condition_written_vars as $var_id => $type) {
            if (isset($exit_vars[$var_id])) {
                $exit_vars[$var_id] = $type;
                $overridden_var_ids[$var_id] = true;
            }
        }

        $changed_var_ids = [];

        [$vars_in_scope_reconciled, $_] = Reconciler::reconcileKeyedTypes(
            $exit_truths,
            [],
            $exit_vars,
            $exit_context->references_in_scope,
            $changed_var_ids,
            [],
            $statements_analyzer,
            [],
            true,
            $code_location,
        );

        // what the condition says of an offset or a property narrows the variable it is read from
        foreach ($vars_in_scope_reconciled as $var_id => $type) {
            if (isset($exit_vars[$var_id]) && $type !== $exit_vars[$var_id]) {
                $changed_var_ids[$var_id] = true;
            }
        }

        // a write the condition can skip (`$a && $n-- > 0`) leaves the value the variable had before, which the
        // condition being false narrows too
        $skipped_write_var_ids = array_diff_key($overridden_var_ids, $always_written_var_ids);
        $vars_in_scope_with_skipped_writes = [];

        if ($skipped_write_var_ids) {
            $skipped_write_changed_var_ids = [];

            [$vars_in_scope_with_skipped_writes, $_] = Reconciler::reconcileKeyedTypes(
                $exit_truths,
                [],
                $exit_context->vars_in_scope,
                $exit_context->references_in_scope,
                $skipped_write_changed_var_ids,
                [],
                $statements_analyzer,
                [],
                true,
                null,
            );
        }

        // what the condition wrote is the value the loop is left with, whether or not its being false narrows it
        foreach ($changed_var_ids + $overridden_var_ids as $var_id => $_) {
            if (isset($vars_in_scope_reconciled[$var_id])
                && (isset($context->vars_in_scope[$var_id])
                    || ($vars_changed_by_condition !== null
                        && (str_contains($var_id, '->') || str_contains($var_id, '::$'))
                        && !isset($vars_changed_by_condition[$var_id])
                        && !array_any(
                            $vars_changed_by_condition,
                            static fn(bool $_, string $changed_var_id): bool
                                => ExpressionIdentifier::dependsOnVar($var_id, $changed_var_id),
                        )))
            ) {
                $context->vars_in_scope[$var_id] = isset($skipped_write_var_ids[$var_id])
                    ? Type::combineUnionTypes(
                        $vars_in_scope_with_skipped_writes[$var_id] ?? $exit_context->vars_in_scope[$var_id],
                        $vars_in_scope_reconciled[$var_id],
                    )
                    : $vars_in_scope_reconciled[$var_id];
            }

            $context->removeVarFromConflictingClauses($var_id);
        }
    }

    /**
     * The variables the expression writes whenever it is false: both operands of an `||` ran, but not the right
     * operand of an `&&`
     *
     * @param array<string, Union> $assigned_types
     */
    private static function addWrittenWhenFalseTypes(
        PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        StatementsAnalyzer $statements_analyzer,
        array &$assigned_types,
    ): void {
        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            self::addWrittenWhenFalseTypes($expr->left, $this_class_name, $statements_analyzer, $assigned_types);
            self::addWrittenWhenFalseTypes($expr->right, $this_class_name, $statements_analyzer, $assigned_types);

            return;
        }

        $var_ids = [];

        self::addAlwaysWrittenVarIds($expr, $this_class_name, $statements_analyzer, $var_ids, $assigned_types);
    }

    /**
     * The variables the expression writes whenever it is evaluated: not in the right operand of a short-circuiting
     * operator
     *
     * @param array<string, true> $var_ids
     * @param array<string, Union> $assigned_types gets the types the assignments give the variables
     */
    private static function addAlwaysWrittenVarIds(
        PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        StatementsAnalyzer $statements_analyzer,
        array &$var_ids,
        array &$assigned_types = [],
    ): void {
        if ($expr instanceof PhpParser\Node\Expr\Assign
            || $expr instanceof PhpParser\Node\Expr\AssignRef
            || ($expr instanceof PhpParser\Node\Expr\AssignOp
                && !$expr instanceof PhpParser\Node\Expr\AssignOp\Coalesce)
        ) {
            self::addAlwaysWrittenVarIds(
                $expr->expr,
                $this_class_name,
                $statements_analyzer,
                $var_ids,
                $assigned_types,
            );
        } elseif ($expr instanceof PhpParser\Node\Expr\BooleanNot
            || $expr instanceof PhpParser\Node\Expr\Cast
            || $expr instanceof PhpParser\Node\Expr\UnaryMinus
            || $expr instanceof PhpParser\Node\Expr\UnaryPlus
        ) {
            self::addAlwaysWrittenVarIds(
                $expr->expr,
                $this_class_name,
                $statements_analyzer,
                $var_ids,
                $assigned_types,
            );

            return;
        } elseif ($expr instanceof PhpParser\Node\Expr\BinaryOp) {
            self::addAlwaysWrittenVarIds(
                $expr->left,
                $this_class_name,
                $statements_analyzer,
                $var_ids,
                $assigned_types,
            );

            if (!$expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                && !$expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
                && !$expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
                && !$expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
                && !$expr instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            ) {
                self::addAlwaysWrittenVarIds(
                    $expr->right,
                    $this_class_name,
                    $statements_analyzer,
                    $var_ids,
                    $assigned_types,
                );
            }

            return;
        } elseif (($expr instanceof PhpParser\Node\Expr\FuncCall
                || $expr instanceof PhpParser\Node\Expr\MethodCall
                || $expr instanceof PhpParser\Node\Expr\StaticCall
                || $expr instanceof PhpParser\Node\Expr\New_)
            && !$expr->isFirstClassCallable()
        ) {
            // the arguments of a call are evaluated, and those passed by reference written
            foreach ($expr->getArgs() as $arg) {
                self::addAlwaysWrittenVarIds(
                    $arg->value,
                    $this_class_name,
                    $statements_analyzer,
                    $var_ids,
                    $assigned_types,
                );

                if ($statements_analyzer->node_data->isWrittenByReference($arg->value)) {
                    $var_id = ExpressionIdentifier::getExtendedVarId(
                        $arg->value,
                        $this_class_name,
                        $statements_analyzer,
                    );

                    if ($var_id !== null) {
                        $var_ids[$var_id] = true;
                    }
                }
            }

            return;
        } elseif (!$expr instanceof PhpParser\Node\Expr\PreInc
            && !$expr instanceof PhpParser\Node\Expr\PreDec
            && !$expr instanceof PhpParser\Node\Expr\PostInc
            && !$expr instanceof PhpParser\Node\Expr\PostDec
        ) {
            return;
        }

        $var_id = ExpressionIdentifier::getExtendedVarId($expr->var, $this_class_name, $statements_analyzer);

        if ($var_id !== null) {
            $var_ids[$var_id] = true;

            if ($expr instanceof PhpParser\Node\Expr\Assign
                && ($assigned_type = $statements_analyzer->node_data->getType($expr)) !== null
            ) {
                $assigned_types[$var_id] = $assigned_type;
            }
        }
    }

    /**
     * Defines the variables the expression assigns whenever it is evaluated, with the type of what they are assigned
     * (and what the condition being false says of it, where the loop is only left by the condition)
     *
     * @param array<string, list<list<Assertion>>> $exit_truths
     * @param array<string, true> $defined_here the variables an earlier assignment of the conditions defined: a later
     *                                           one overrides them
     * @param bool $is_only_left_by_the_condition whether no break leaves the loop: a variable that existed before
     *                                            the loop then holds what the condition assigned as well
     */
    private static function setVarsAssignedInCondition(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $context,
        Context $inner_loop_context,
        array $exit_truths,
        array &$defined_here,
        bool $is_only_left_by_the_condition,
    ): void {
        if ($expr instanceof PhpParser\Node\Expr\Assign || $expr instanceof PhpParser\Node\Expr\AssignRef) {
            // the value is evaluated before it is assigned
            self::setVarsAssignedInCondition(
                $statements_analyzer,
                $expr->expr,
                $context,
                $inner_loop_context,
                $exit_truths,
                $defined_here,
                $is_only_left_by_the_condition,
            );

            if ($expr->var instanceof PhpParser\Node\Expr\Variable && is_string($expr->var->name)) {
                $var_id = '$' . $expr->var->name;
                $assigned_type = $statements_analyzer->node_data->getType($expr->expr);

                if ($assigned_type
                    && !$is_only_left_by_the_condition
                    && isset($context->vars_in_scope[$var_id])
                    && !isset($defined_here[$var_id])
                    && isset($inner_loop_context->vars_in_scope[$var_id])
                ) {
                    // a break leaves the loop too: the variable holds what the break or the condition left
                    $context->vars_in_scope[$var_id] = Type::combineUnionTypes(
                        $context->vars_in_scope[$var_id],
                        $assigned_type->setParentNodes($inner_loop_context->vars_in_scope[$var_id]->parent_nodes),
                    );
                } elseif ($assigned_type
                    && isset($inner_loop_context->vars_in_scope[$var_id])
                ) {
                    // the loop was left because the condition is false: that is true of what was assigned
                    if (isset($exit_truths[$var_id])) {
                        $changed_var_ids = [];

                        [$reconciled_vars, $_] = Reconciler::reconcileKeyedTypes(
                            [$var_id => $exit_truths[$var_id]],
                            [],
                            [$var_id => $assigned_type],
                            [],
                            $changed_var_ids,
                            [],
                            $statements_analyzer,
                            [],
                            true,
                            new CodeLocation($statements_analyzer, $expr),
                        );

                        $assigned_type = $reconciled_vars[$var_id] ?? $assigned_type;
                    }

                    // the type of the value, with the data flow of the variable
                    $context->vars_in_scope[$var_id] = $assigned_type->setParentNodes(
                        $inner_loop_context->vars_in_scope[$var_id]->parent_nodes,
                    );
                    $defined_here[$var_id] = true;
                }
            }
        } elseif ($expr instanceof PhpParser\Node\Expr\BooleanNot || $expr instanceof PhpParser\Node\Expr\Cast) {
            self::setVarsAssignedInCondition(
                $statements_analyzer,
                $expr->expr,
                $context,
                $inner_loop_context,
                $exit_truths,
                $defined_here,
                $is_only_left_by_the_condition,
            );
        } elseif ($expr instanceof PhpParser\Node\Expr\BinaryOp) {
            self::setVarsAssignedInCondition(
                $statements_analyzer,
                $expr->left,
                $context,
                $inner_loop_context,
                $exit_truths,
                $defined_here,
                $is_only_left_by_the_condition,
            );

            // the right operand of a short-circuiting operator may not be evaluated
            if (!$expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                && !$expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
                && !$expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
                && !$expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
                && !$expr instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            ) {
                self::setVarsAssignedInCondition(
                    $statements_analyzer,
                    $expr->right,
                    $context,
                    $inner_loop_context,
                    $exit_truths,
                    $defined_here,
                    $is_only_left_by_the_condition,
                );
            }
        }
    }

    /**
     * A variable the loop defines on some of the ways out of it is possibly undefined after the loop, and holds what
     * those ways out left in it
     *
     * @param array<string, bool> $vars_possibly_in_scope_before_loop the ones possibly defined before the loop with
     *                                                                 no known type keep none
     * @param bool $is_only_left_by_break whether the loop is only left by a break (`while (true)`)
     */
    public static function addVarsPossiblyDefinedInLoop(
        Context $context,
        Context $inner_context,
        LoopScope $loop_scope,
        array $vars_possibly_in_scope_before_loop,
        bool $is_only_left_by_break = false,
    ): void {
        $is_left_after_an_iteration = !$is_only_left_by_break
            && $loop_scope->final_actions !== [ScopeAnalyzer::ACTION_BREAK];

        foreach ($context->vars_possibly_in_scope as $var_id => $_) {
            // a pseudo-variable (an extension check) that only some ways out set says nothing after the loop
            if (!str_starts_with($var_id, '$')
                || isset($context->vars_in_scope[$var_id])
                || isset($vars_possibly_in_scope_before_loop[$var_id])
                || !self::isLoopVar($var_id)
                || isset($inner_context->references_in_scope[$var_id])
            ) {
                continue;
            }

            $at_breaks = $loop_scope->vars_at_breaks[$var_id] ?? null;
            $at_continues = $loop_scope->vars_at_continues[$var_id] ?? null;

            // a finally run on the way out changes what the variable holds after the loop
            if (($at_breaks && $loop_scope->breaks_through_finally)
                || ($at_continues && $loop_scope->continues_through_finally)
            ) {
                continue;
            }

            // the end of a body that returns or throws is not a way out of the loop
            $at_end = $inner_context->has_returned ? null : $inner_context->vars_in_scope[$var_id] ?? null;

            $types = array_values(array_filter(
                $is_left_after_an_iteration ? [$at_breaks, $at_end, $at_continues] : [$at_breaks],
            ));

            if ($types) {
                $context->vars_in_scope[$var_id] = Type::combineUnionTypeArray($types, null)
                    ->setPossiblyUndefined(true);
            }
        }
    }

    /**
     * @param list<string> $always_assigned_before_loop_body_vars
     * @param bool $is_only_left_by_break whether the loop is only left by a break (`while (true)`): the variables then
     *                                    hold what they held at the breaks, not what an iteration ended with
     * @param bool $is_left_after_an_iteration whether the loop is left once an iteration ends, with no condition
     *                                         narrowing what it ends with (`foreach`)
     */
    public static function setLoopVars(
        Context $inner_context,
        Context $context,
        LoopScope $loop_scope,
        array $always_assigned_before_loop_body_vars = [],
        bool $is_only_left_by_break = false,
        bool $is_left_after_an_iteration = false,
    ): void {
        if ($is_only_left_by_break
            && $loop_scope->vars_at_breaks !== null
            && !$loop_scope->breaks_through_finally
        ) {
            foreach ($context->vars_in_scope as $var_id => $_) {
                if (!isset($loop_scope->vars_at_breaks[$var_id]) && self::isLoopVar($var_id)) {
                    // unset at every break
                    $context->remove($var_id);
                }
            }

            foreach ($loop_scope->vars_at_breaks as $var_id => $type) {
                $defined_in_loop_type = $loop_scope->possibly_defined_loop_parent_vars[$var_id] ?? null;

                if ($type->isNever()) {
                    // the passes over the body found no value at the breaks: what an iteration ends with is kept
                    if ($defined_in_loop_type && isset($inner_context->vars_in_scope[$var_id])) {
                        $context->vars_in_scope[$var_id] = Type::combineUnionTypes(
                            $inner_context->vars_in_scope[$var_id],
                            $defined_in_loop_type,
                        );
                    }

                    continue;
                }

                if ($defined_in_loop_type) {
                    // possibly undefined after the loop if a break of any pass leaves it undefined
                    if ($defined_in_loop_type->possibly_undefined) {
                        $type = $type->setPossiblyUndefined(true);
                    }
                } elseif (!isset($context->vars_in_scope[$var_id])) {
                    continue;
                }

                // a property or offset missing at a break is unknown there, not unset
                if ($type->possibly_undefined && !self::isLoopVar($var_id)) {
                    continue;
                }

                if (isset($inner_context->vars_in_scope[$var_id])) {
                    $type = $type->addParentNodes($inner_context->vars_in_scope[$var_id]->parent_nodes);
                }

                if (isset($context->vars_in_scope[$var_id])) {
                    $type = $type->addParentNodes($context->vars_in_scope[$var_id]->parent_nodes);
                }

                $context->vars_in_scope[$var_id] = $type;
            }

            return;
        }

        $has_break = in_array(ScopeAnalyzer::ACTION_BREAK, $loop_scope->final_actions, true);
        $has_continue = in_array(ScopeAnalyzer::ACTION_CONTINUE, $loop_scope->final_actions, true);

        foreach ($inner_context->vars_in_scope as $var_id => $type) {
            // if there are break statements in the loop it's not certain
            // that the loop has finished executing, so the assertions at the end
            // the loop in the while conditional may not hold.
            // This does not apply to variables assigned before the loop body
            // (e.g. a foreach key/value), which are guaranteed to be assigned at
            // the start of every iteration, even one that breaks or continues.
            if (($has_break || $has_continue)
                && !in_array($var_id, $always_assigned_before_loop_body_vars, true)
            ) {
                $break_type = $loop_scope->possibly_defined_loop_parent_vars[$var_id] ?? null;

                if ($break_type) {
                    if (isset($loop_scope->unknown_offsets[$var_id])
                        || (!self::isLoopVar($var_id)
                            && $type->possibly_undefined !== $break_type->possibly_undefined)
                    ) {
                        // an offset or a property only some of the ways out of the loop know: the type of the array
                        // or the declared type of the property tells
                        unset($context->vars_in_scope[$var_id], $context->vars_possibly_in_scope[$var_id]);
                    } else {
                        $context->vars_in_scope[$var_id] = Type::combineUnionTypes($type, $break_type);
                    }
                } elseif (!$has_break
                    && !$loop_scope->continues_through_finally
                    && isset($loop_scope->vars_at_continues[$var_id])
                ) {
                    // an iteration ends at the end of the body or at a continue: a variable defined at both is
                    // defined after the loop
                    $is_possibly_undefined = $type->possibly_undefined
                        || $loop_scope->vars_at_continues[$var_id]->possibly_undefined;

                    if (isset($loop_scope->possibly_defined_loop_vars[$var_id])) {
                        // the type already holds what the continues left, but a property or offset missing at a
                        // continue is unknown there, not unset
                        if (!$is_possibly_undefined || self::isLoopVar($var_id)) {
                            $context->vars_in_scope[$var_id] = $type->setPossiblyUndefined($is_possibly_undefined);
                        }
                    } elseif (!$is_possibly_undefined && isset($context->vars_in_scope[$var_id])) {
                        // a loop that is entered holds what an iteration ends with, at the end of the body or at a
                        // continue, not what it held before the loop
                        $context->vars_in_scope[$var_id] = ($is_left_after_an_iteration
                            ? Type::combineUnionTypes($type, $loop_scope->vars_at_continues[$var_id])
                            : $type
                        )->setPossiblyUndefined(false);
                    }
                }
            } else {
                // a variable assigned before the body holds after the loop what an iteration ended with, at the end
                // of the body, at a break or at a continue
                if ($has_break && !$loop_scope->breaks_through_finally
                    && isset($loop_scope->vars_at_breaks[$var_id])
                ) {
                    $type = Type::combineUnionTypes($type, $loop_scope->vars_at_breaks[$var_id]);
                }

                if ($has_continue && !$loop_scope->continues_through_finally
                    && isset($loop_scope->vars_at_continues[$var_id])
                ) {
                    $type = Type::combineUnionTypes($type, $loop_scope->vars_at_continues[$var_id]);
                }

                $context->vars_in_scope[$var_id] = $type;
            }
        }
    }

    /**
     * Whether the condition holds the first time it is evaluated, as the types of the variables before the loop rule
     * out its negation: `while ($value instanceof Link)` inside `if ($value instanceof Link)`
     *
     * @param list<PhpParser\Node\Expr> $evaluated_conditions the conditions that run before the loop is entered
     * @param list<PhpParser\Node\Expr> $conditions the conditions that all hold where the loop is entered
     * @param array<string, Union> $entry_vars_in_scope
     * @param array<string, bool> $entry_vars_possibly_in_scope
     */
    private static function isConditionTrueOnEntry(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $evaluated_conditions,
        array $conditions,
        array $entry_vars_in_scope,
        array $entry_vars_possibly_in_scope,
    ): bool {
        // what the conditions change is not known on entry
        if ($conditions === []
            || (new PhpParser\NodeFinder())->findFirst(
                $evaluated_conditions,
                static fn(PhpParser\Node $node): bool => ExpressionIdentifier::isVarWrite($node)
                    || $node instanceof PhpParser\Node\Expr\CallLike,
            ) !== null
        ) {
            return false;
        }

        foreach ($conditions as $condition) {
            if (!self::isNegationRuledOut(
                $statements_analyzer,
                $context,
                $condition,
                $entry_vars_in_scope,
                $entry_vars_possibly_in_scope,
            )) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the types of the variables rule out that the condition is false
     *
     * @param array<string, Union> $vars_in_scope
     * @param array<string, bool> $vars_possibly_in_scope
     */
    private static function isNegationRuledOut(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $condition,
        array $vars_in_scope,
        array $vars_possibly_in_scope,
    ): bool {
        $condition_id = spl_object_id($condition);

        try {
            $negated_clauses = Algebra::negateFormula(FormulaGenerator::getFormula(
                $condition_id,
                $condition_id,
                $condition,
                $context->self,
                $statements_analyzer,
                $statements_analyzer->codebase,
                cache: false,
            ));
        } catch (ComplicatedExpressionException) {
            return false;
        }

        $active_truths = [];
        $negated_truths = Algebra::getTruthsFromFormula($negated_clauses, $condition_id, active_truths: $active_truths);

        if ($negated_truths === []) {
            return false;
        }

        foreach ($negated_truths as $var_id => $_) {
            if (!isset($vars_in_scope[$var_id])) {
                $root_var_id = substr($var_id, 0, strcspn($var_id, '[-:'));

                // a variable a function never defined, and what is read from it, is null
                if (!$statements_analyzer->getSource() instanceof FunctionLikeAnalyzer
                    || !$context->check_variables
                    || !str_starts_with($root_var_id, '$')
                    || isset($vars_in_scope[$root_var_id])
                    || isset($vars_possibly_in_scope[$root_var_id])
                    || !self::isLoopVar($root_var_id)
                    || $root_var_id === '$this'
                ) {
                    return false;
                }

                $vars_in_scope[$var_id] = Type::getNull();
            }
        }

        $changed_var_ids = [];

        [$reconciled_vars] = Reconciler::reconcileKeyedTypes(
            $negated_truths,
            $active_truths,
            $vars_in_scope,
            [],
            $changed_var_ids,
            [],
            $statements_analyzer,
            [],
            false,
            null,
        );

        // the condition is false for none of the values the variables can have
        foreach ($negated_truths as $var_id => $_) {
            if (isset($reconciled_vars[$var_id]) && $reconciled_vars[$var_id]->isNever()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, Union> $init_var_types
     * @psalm-capabilities read-props
     */
    private static function doesEnterLoop(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\For_|PhpParser\Node\Stmt\While_ $stmt,
        array $init_var_types,
    ): bool {
        $always_enters_loop = false;

        if ($stmt instanceof PhpParser\Node\Stmt\While_) {
            if ($cond_type = $statements_analyzer->node_data->getType($stmt->cond)) {
                $always_enters_loop = $cond_type->isAlwaysTruthy();
            }

            return $always_enters_loop || (
                $stmt->cond instanceof PhpParser\Node\Expr\BinaryOp
                && self::isConditionTrueForInitValue($statements_analyzer, $stmt->cond, $init_var_types)
            );
        }

        foreach ($stmt->cond as $cond) {
            if ($cond_type = $statements_analyzer->node_data->getType($cond)) {
                $always_enters_loop = $cond_type->isAlwaysTruthy();
            }

            if (count($stmt->init) === 1
                && count($stmt->cond) === 1
                && $cond instanceof PhpParser\Node\Expr\BinaryOp
                && self::isConditionTrueForInitValue($statements_analyzer, $cond, $init_var_types)
            ) {
                $always_enters_loop = true;
                break;
            }
        }

        return $always_enters_loop;
    }

    /**
     * Whether `$i < 10`, `++$i <= $n`, `--$i > 0` ... holds the first time it is evaluated, as `$i` is an int before
     * the loop and the other side an int (or a numeric string literal) whose bounds tell
     *
     * @param array<string, Union> $init_var_types
     * @psalm-capabilities read-props
     */
    private static function isConditionTrueForInitValue(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $cond,
        array $init_var_types,
    ): bool {
        $cond_value = $statements_analyzer->node_data->getType($cond->right);
        if (!$cond_value) {
            return false;
        }

        // a non-numeric string is compared as a string since PHP 8, and as 0 before
        if ($cond_value->isSingleStringLiteral()) {
            $value = $cond_value->getSingleStringLiteral()->value;

            if (!is_numeric($value)) {
                return false;
            }

            $right_bounds = [$value, $value];
        } else {
            $right_bounds = $cond_value->isInt() ? self::getIntBounds($cond_value) : null;

            if ($right_bounds === null) {
                return false;
            }
        }

        $variable = $cond->left;
        $adjustment = 0;
        if ($variable instanceof PhpParser\Node\Expr\PreInc) {
            $variable = $variable->var;
            $adjustment = 1;
        } elseif ($variable instanceof PhpParser\Node\Expr\PreDec) {
            $variable = $variable->var;
            $adjustment = -1;
        }

        if (!$variable instanceof PhpParser\Node\Expr\Variable
            || !is_string($variable->name)
            || !isset($init_var_types[$variable->name])
            || !$init_var_types[$variable->name]->isInt()
            || !($left_bounds = self::getIntBounds($init_var_types[$variable->name]))
        ) {
            return false;
        }

        [$left_min, $left_max] = $left_bounds;
        [$right_min, $right_max] = $right_bounds;

        $left_min = $left_min === null ? null : $left_min + $adjustment;
        $left_max = $left_max === null ? null : $left_max + $adjustment;

        return match (true) {
            $cond instanceof PhpParser\Node\Expr\BinaryOp\Smaller
                => $left_max !== null && $right_min !== null && $left_max < $right_min,
            $cond instanceof PhpParser\Node\Expr\BinaryOp\SmallerOrEqual
                => $left_max !== null && $right_min !== null && $left_max <= $right_min,
            $cond instanceof PhpParser\Node\Expr\BinaryOp\Greater
                => $left_min !== null && $right_max !== null && $left_min > $right_max,
            $cond instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual
                => $left_min !== null && $right_max !== null && $left_min >= $right_max,
            default => false,
        };
    }

    /**
     * Whether the variables the loop defines end the last pass with what they started it with, as the check before
     * the next pass sees them
     *
     * @param array<string, Union> $loop_var_types_at_start
     * @param array<string> $always_assigned_before_loop_body_vars
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function doLoopVarsEndAsTheyStarted(
        Context $continue_context,
        LoopScope $loop_scope,
        array $loop_var_types_at_start,
        Context $original_parent_context,
        array $always_assigned_before_loop_body_vars,
    ): bool {
        foreach ($continue_context->vars_in_scope as $var_id => $_) {
            if (self::isLoopVar($var_id)
                && !isset($original_parent_context->vars_in_scope[$var_id])
                && !in_array($var_id, $always_assigned_before_loop_body_vars, true)
                && !isset($loop_var_types_at_start[$var_id])
            ) {
                return false;
            }
        }

        foreach ($loop_var_types_at_start as $var_id => $start_type) {
            $at_end = $continue_context->has_returned ? null : $continue_context->vars_in_scope[$var_id] ?? null;
            $at_continues = $loop_scope->possibly_defined_loop_vars[$var_id] ?? null;

            if ((!$at_end && !$at_continues)
                || !self::startTheSame(
                    Type::combineUnionTypes($at_end, $at_continues)->setPossiblyUndefined(false),
                    $start_type,
                )
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The next call of the closure starts with what a call left in the variables it captures by reference, and in
     * their offsets and properties, wherever it ended (see ClosureAnalyzer::$captured_by_ref_types_at_return), not
     * only at the end of the body
     *
     * @param array<string, Union> $pass_start_types
     * @return bool whether the next call no longer knows an offset or a property this one started with
     */
    private static function addTypesAtClosureReturns(
        StatementsAnalyzer $statements_analyzer,
        LoopScope $loop_scope,
        Context $continue_context,
        array $pass_start_types,
    ): bool {
        $closure = $statements_analyzer->getSource();

        if (!$closure instanceof ClosureAnalyzer || !$closure->captured_by_ref_types_at_return) {
            return false;
        }

        $has_changes = false;

        foreach ($continue_context->vars_in_scope as $var_id => $type) {
            $root_var_id = substr($var_id, 0, strcspn($var_id, '[-'));

            if (!isset(
                $loop_scope->closure_by_ref_var_ids[$root_var_id],
                $closure->captured_by_ref_types_at_return[$root_var_id],
            )) {
                continue;
            }

            $type = $closure->getTypeWithTypesAtExits($type, $var_id, $statements_analyzer->codebase);

            if ($type === null) {
                $continue_context->remove($var_id, false);
                $has_changes = $has_changes || isset($pass_start_types[$var_id]);
            } else {
                $continue_context->vars_in_scope[$var_id] = $type;
            }
        }

        return $has_changes;
    }

    /**
     * A call of the closure starts with what the closure was created with in its params, locals, `$this` and by-value
     * uses: only what it captures by reference carries over from the previous call
     */
    private static function startNextClosureCall(
        LoopScope $loop_scope,
        Context $continue_context,
        Context $pre_loop_context,
    ): void {
        foreach ($continue_context->vars_in_scope + $continue_context->vars_possibly_in_scope as $var_id => $_) {
            if (isset($loop_scope->closure_by_ref_var_ids[substr($var_id, 0, strcspn($var_id, '[-'))])) {
                continue;
            }

            if (isset($pre_loop_context->vars_in_scope[$var_id])) {
                $continue_context->vars_in_scope[$var_id] = $pre_loop_context->vars_in_scope[$var_id];
            } elseif (!isset($pre_loop_context->vars_possibly_in_scope[$var_id])) {
                $continue_context->remove($var_id);
            }
        }
    }

    /**
     * A variable the loop can define, rather than an array item, a property or a static property of one, or a
     * superglobal, which the loop only reads (and which is always defined)
     *
     * @psalm-pure
     */
    private static function isLoopVar(string $var_id): bool
    {
        return !str_contains($var_id, '[')
            && !ExpressionIdentifier::isFunctionCallId($var_id)
            && !str_contains($var_id, '->')
            && !str_contains($var_id, '::')
            && !VariableFetchAnalyzer::isSuperGlobal($var_id);
    }

    /**
     * @param bool $body_end_is_reached whether an iteration can go on from the end of the body, not only from a
     *                                  `continue`
     */
    private static function updateLoopScopeContexts(
        LoopScope $loop_scope,
        Context $loop_context,
        Context $continue_context,
        Context $pre_outer_context,
        bool $body_end_is_reached,
    ): void {
        if (!in_array(ScopeAnalyzer::ACTION_CONTINUE, $loop_scope->final_actions, true)) {
            $loop_context->vars_in_scope = $pre_outer_context->vars_in_scope;
        } else {
            $updated_loop_vars = [];

            foreach ($loop_scope->redefined_loop_vars as $var => $type) {
                $continue_context->vars_in_scope[$var] = $type;
                $updated_loop_vars[$var] = true;
            }

            foreach ($loop_scope->possibly_redefined_loop_vars as $var => $type) {
                if ($continue_context->hasVariable($var)) {
                    if (!isset($updated_loop_vars[$var])) {
                        $continue_context->vars_in_scope[$var] = Type::combineUnionTypes(
                            $continue_context->vars_in_scope[$var],
                            $type,
                        );
                    } else {
                        $continue_context->vars_in_scope[$var] =
                            $continue_context->vars_in_scope[$var]->addParentNodes($type->parent_nodes);
                    }
                }
            }

            // variables defined in the loop body keep what a `continue` assigned them too
            foreach ($loop_scope->possibly_defined_loop_vars as $var => $type) {
                if ($continue_context->hasVariable($var)) {
                    $continue_context->vars_in_scope[$var] = Type::combineUnionTypes(
                        $continue_context->vars_in_scope[$var],
                        $type,
                    );
                }
            }

            // what the body narrows after a `continue` doesn't hold where that `continue` goes on (a `finally` it goes
            // through changes what it left)
            if ($loop_scope->vars_at_continues !== null && !$loop_scope->continues_through_finally) {
                foreach ($continue_context->vars_in_scope as $var => $type) {
                    $at_continues = $loop_scope->vars_at_continues[$var] ?? $type->setPossiblyUndefined(true);

                    // a property or an offset not known at every `continue` is forgotten, as after an `if`
                    if (!self::isLoopVar($var) && $at_continues->possibly_undefined) {
                        $continue_context->forgetKeepingReferencesPossiblyBound($var);
                    } else {
                        $continue_context->vars_in_scope[$var] = Type::combineUnionTypes($type, $at_continues);
                    }
                }

                // no iteration goes on from the end of a body that returns or throws
                if ($continue_context->has_returned && !$loop_scope->iterations_are_closure_calls) {
                    foreach ($loop_scope->vars_at_continues as $var => $at_continues) {
                        // writing to a variable bound to another one there (`$a = &$b; return;`) changes both
                        if ((self::isLoopVar($var) || !$at_continues->possibly_undefined)
                            && !isset($continue_context->references_in_scope[$var])
                            && !in_array($var, $continue_context->references_in_scope, true)
                        ) {
                            $continue_context->vars_in_scope[$var] = $at_continues;
                        }
                    }
                }

                // a variable unset by the end of the body is defined where a `continue` kept it
                foreach ($loop_scope->vars_at_continues as $var => $at_continues) {
                    if (!isset($continue_context->vars_in_scope[$var]) && self::isLoopVar($var)) {
                        $continue_context->vars_in_scope[$var] = $at_continues->setPossiblyUndefined(
                            $at_continues->possibly_undefined || $body_end_is_reached,
                        );
                    }
                }
            }
        }

        // merge vars possibly in scope at the end of each loop
        $loop_context->vars_possibly_in_scope = [
            ...$loop_context->vars_possibly_in_scope,
            ...$loop_scope->vars_possibly_in_scope,
        ];
    }

    /**
     * The variables a do-while condition changed belong to the context the loop is left with, with the type they
     * were given. The operands of `&&` after the first are skipped when an earlier one is false, so their
     * variables may keep the type they had at the end of the body.
     *
     * @param array<string, Union> $vars_after_condition
     */
    private static function applyVarsAfterCondition(
        Context $inner_do_context,
        array $vars_after_condition,
        bool $may_be_skipped,
    ): void {
        foreach ($vars_after_condition as $var_id => $type) {
            if (!$may_be_skipped) {
                $inner_do_context->vars_in_scope[$var_id] = $type;
            } elseif (isset($inner_do_context->vars_in_scope[$var_id])) {
                $inner_do_context->vars_in_scope[$var_id] = Type::combineUnionTypes(
                    $inner_do_context->vars_in_scope[$var_id],
                    $type,
                );
            } else {
                $inner_do_context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true);
            }
        }
    }

    /**
     * Analyses what runs after the body: the condition of a do-while, then the post-expressions of a for
     *
     * @param  list<PhpParser\Node\Expr> $pre_conditions
     * @param  array<int, list<Clause>> $pre_condition_clauses
     * @param  PhpParser\Node\Expr[] $post_expressions
     * @param  array<string, Union> $written_var_ids
     * @return list<string> the variables the condition of a do-while always assigns
     */
    private static function analyzeLoopEnd(
        StatementsAnalyzer $statements_analyzer,
        array $pre_conditions,
        array &$pre_condition_clauses,
        array $post_expressions,
        Context $context,
        Context $loop_parent_context,
        bool $is_do,
        ?Context &$inner_do_context,
        array &$written_var_ids,
        bool $forgets_mixed_items,
    ): array {
        $assigned_var_ids = [];

        $body_stopped = $statements_analyzer->analysis_stopped;

        if ($body_stopped) {
            IssueBuffer::startRecording();
        }

        if ($is_do) {
            $inner_do_context = clone $context;

            foreach ($pre_conditions as $condition_offset => $pre_condition) {
                $vars_after_condition = [];

                $assigned_var_ids = [...self::applyPreConditionToLoopContext(
                    $statements_analyzer,
                    $pre_condition,
                    $pre_condition_clauses[$condition_offset],
                    $context,
                    $loop_parent_context,
                    $is_do,
                    $vars_after_condition,
                    $written_var_ids,
                    forgets_mixed_items: $forgets_mixed_items,
                ), ...$assigned_var_ids];

                self::applyVarsAfterCondition($inner_do_context, $vars_after_condition, $condition_offset > 0);
            }
        }

        foreach (array_values($post_expressions) as $offset => $post_expression) {
            $analysed = ExpressionAnalyzer::analyze($statements_analyzer, $post_expression, $context);

            if ($statements_analyzer->stopsAt($post_expression, $analysed === false)) {
                $statements_analyzer->analysis_stopped = true;
                self::forgetWhatIsWrittenIn(array_slice($post_expressions, $offset), $context);

                break;
            }
        }

        if ($body_stopped) {
            $issues = IssueBuffer::clearRecordingLevel();
            IssueBuffer::stopRecording();
            $forgotten_var_ids = self::getWrittenVarIds(
                $statements_analyzer->unanalyzed_statements,
                $context->self,
            );

            foreach ($issues as $issue) {
                // what the code not analysed assigns isn't known here
                if (!self::isDueToAMixedValue($issue)
                    && !(($issue instanceof UndefinedVariable || $issue instanceof PossiblyUndefinedVariable)
                        && self::isAboutOneOf($issue, $forgotten_var_ids))
                ) {
                    IssueBuffer::bubbleUp($issue);
                }
            }
        }

        return $assigned_var_ids;
    }

    /**
     * @param  list<Clause>  $pre_condition_clauses the formula of the condition, empty when it doesn't decide whether
     *                                              the loop goes on: built again once the condition is analysed, since
     *                                              what it says can depend on the types of its operands (`$i < $max`)
     * @param  array<string, Union> $vars_after_condition the variables the condition changes, for a do-while
     * @param  array<string, Union> $written_var_ids gets the variables evaluating the condition writes, with what they
     *                                               hold once it is evaluated
     * @param  array<string, true> $changed_var_ids_in_condition gets the variables evaluating the condition changes or
     *                                                           forgets
     * @param  bool $decides whether the body only runs where the condition is true (not a comma separated condition
     *                       of a for before the last one)
     * @return list<string>
     */
    private static function applyPreConditionToLoopContext(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $pre_condition,
        array &$pre_condition_clauses,
        Context $loop_context,
        Context $outer_context,
        bool $is_do,
        array &$vars_after_condition = [],
        array &$written_var_ids = [],
        array &$changed_var_ids_in_condition = [],
        bool $decides = true,
        bool $forgets_mixed_items = false,
    ): array {
        $vars_before_condition = $is_do ? self::copyWithoutReferences($loop_context->vars_in_scope) : [];
        $pre_referenced_var_ids = $loop_context->cond_referenced_var_ids;
        $loop_context->cond_referenced_var_ids = [];

        $condition_start = (int) $pre_condition->getAttribute('startFilePos');
        $condition_end = (int) $pre_condition->getAttribute('endFilePos');

        // what the condition assigned in a previous pass is assigned again, not before it (see vars_assigned_in_and)
        $assigned_by_previous_evaluation = array_filter(
            $loop_context->assigned_var_ids,
            static fn(int $offset): bool => $offset >= $condition_start && $offset <= $condition_end,
        );
        $loop_context->assigned_var_ids = array_diff_key(
            $loop_context->assigned_var_ids,
            $assigned_by_previous_evaluation,
        );

        $was_inside_conditional = $loop_context->inside_conditional;
        $stamps_before_condition = $loop_context->parent_remove_vars;

        $loop_context->inside_conditional = true;

        $analysed = ExpressionAnalyzer::analyze($statements_analyzer, $pre_condition, $loop_context);

        $loop_context->assigned_var_ids += $assigned_by_previous_evaluation;
        $loop_context->inside_conditional = $was_inside_conditional;

        if ($statements_analyzer->stopsAt($pre_condition, $analysed === false)) {
            $statements_analyzer->analysis_stopped = true;

            return [];
        }

        foreach ($loop_context->parent_remove_vars as $var_id => $stamp) {
            if ($stamp !== ($stamps_before_condition[$var_id] ?? 0)) {
                $changed_var_ids_in_condition[$var_id] = true;
            }
        }

        if ($pre_condition_clauses !== []) {
            // not cached: the types of the operands can change from one pass to the next
            $pre_condition_clauses = FormulaGenerator::getFormula(
                spl_object_id($pre_condition),
                spl_object_id($pre_condition),
                $pre_condition,
                $loop_context->self,
                $statements_analyzer,
                $statements_analyzer->codebase,
                cache: false,
            );

            if ($forgets_mixed_items) {
                $pre_condition_clauses = FormulaGenerator::forgetItemsOfMixedVarsOf(
                    $pre_condition_clauses,
                    $pre_condition,
                    $loop_context,
                    spl_object_id($pre_condition),
                );
            }
        }

        // the variables as the condition leaves them, before the truths of the condition narrow them
        if ($is_do) {
            foreach ($loop_context->vars_in_scope as $var_id => $type) {
                if (!isset($vars_before_condition[$var_id]) || $vars_before_condition[$var_id] !== $type) {
                    $vars_after_condition[$var_id] = $type;
                }
            }
        }

        // a variable is assigned at the position of the assignment; what it holds once the condition is evaluated,
        // before the condition is assumed true, is what the loop is left with, whichever pass evaluated it
        foreach ($loop_context->assigned_var_ids as $written_var_id => $assigned_offset) {
            if ($assigned_offset >= $condition_start && $assigned_offset <= $condition_end) {
                foreach ($loop_context->vars_in_scope as $var_id => $type) {
                    if ($var_id === $written_var_id || BranchWrites::isItemOf($var_id, $written_var_id)) {
                        $written_var_ids[$var_id] = Type::combineUnionTypes($written_var_ids[$var_id] ?? null, $type);
                    }
                }
            }
        }

        // where an `&&` is true, both of its operands ran: what they assigned is defined, even if it was not where the
        // right one may have been skipped
        if ($decides
            && ($pre_condition instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                || $pre_condition instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd)
        ) {
            foreach ($loop_context->vars_assigned_in_and as $var_id => $_) {
                if (isset($loop_context->vars_in_scope[$var_id])) {
                    $loop_context->vars_in_scope[$var_id] = $loop_context->vars_in_scope[$var_id]
                        ->setPossiblyUndefined(false);
                }
            }
        }

        $new_referenced_var_ids = $loop_context->cond_referenced_var_ids;
        $loop_context->cond_referenced_var_ids = array_merge($pre_referenced_var_ids, $new_referenced_var_ids);

        $always_assigned_before_loop_body_vars = Context::getNewOrUpdatedVarIds($outer_context, $loop_context);

        $loop_context->clauses = Algebra::simplifyCNF(
            [...$outer_context->clauses, ...$pre_condition_clauses],
        );

        $active_while_types = [];

        $reconcilable_while_types = Algebra::getTruthsFromFormula(
            $loop_context->clauses,
            spl_object_id($pre_condition),
            $new_referenced_var_ids,
            $active_while_types,
        );

        if ($reconcilable_while_types) {
            $changed_var_ids = [];

            [$loop_context->vars_in_scope, $loop_context->references_in_scope] = Reconciler::reconcileKeyedTypes(
                $reconcilable_while_types,
                $active_while_types,
                $loop_context->vars_in_scope,
                $loop_context->references_in_scope,
                $changed_var_ids,
                $new_referenced_var_ids,
                $statements_analyzer,
                [],
                true,
                new CodeLocation($statements_analyzer, $pre_condition),
            );
        }

        if ($is_do) {
            return [];
        }

        foreach ($always_assigned_before_loop_body_vars as $var_id) {
            $loop_context->clauses = Context::filterClauses(
                $var_id,
                $loop_context->clauses,
                null,
                $statements_analyzer,
            );
        }

        return $always_assigned_before_loop_body_vars;
    }

    /**
     * @param array<string, array<string, bool>>   $assignment_map
     * @psalm-pure
     */
    private static function getAssignmentMapDepth(string $first_var_id, array $assignment_map): int
    {
        $max_depth = 0;

        $assignment_var_ids = $assignment_map[$first_var_id];
        unset($assignment_map[$first_var_id]);

        foreach ($assignment_var_ids as $assignment_var_id => $_) {
            $depth = 1;

            if (isset($assignment_map[$assignment_var_id])) {
                $depth = 1 + self::getAssignmentMapDepth($assignment_var_id, $assignment_map);
            }

            if ($depth > $max_depth) {
                $max_depth = $depth;
            }
        }

        return $max_depth;
    }

    /**
     * What the variables hold where an iteration goes on to the next one: the end of the body, or only its
     * `continue`s when the body never gets to its end (`return`, `break`, `throw`), followed by the post
     * expressions of a `for`
     *
     * @param array<PhpParser\Node\Expr> $post_expressions
     * @return array<string, Union>
     */
    private static function getVarsStartingNextIteration(
        Context $continue_context,
        LoopScope $loop_scope,
        array $post_expressions,
    ): array {
        if (!$continue_context->has_returned) {
            return $continue_context->vars_in_scope;
        }

        if (!in_array(ScopeAnalyzer::ACTION_CONTINUE, $loop_scope->final_actions, true)) {
            return [];
        }

        return array_intersect_key(
            $continue_context->vars_in_scope,
            self::getAssignedVarIds($post_expressions, $continue_context->self),
        )
            + $loop_scope->possibly_redefined_loop_vars
            + $loop_scope->possibly_defined_loop_vars;
    }

    /**
     * @param array<PhpParser\Node\Expr> $exprs
     * @return array<string, true>
     */
    private static function getAssignedVarIds(array $exprs, ?string $this_class_name): array
    {
        if (!$exprs) {
            return [];
        }

        $assignment_mapper = new AssignmentMapVisitor($this_class_name);
        $traverser = new PhpParser\NodeTraverser;
        $traverser->addVisitor($assignment_mapper);
        $traverser->traverse($exprs);

        return $assignment_mapper->getAssignedVarIds();
    }

    /**
     * The ints a range shifted in a loop is widened to before it is unbounded: those the loop compares with
     * (`$i < 10`, `case 10:`) or clamps to (`min($i, 10)`), each with its neighbours to cover `<` and `<=`. The other
     * literals (`array_splice($a, $i, 1)`, `continue 2`) bound nothing, and would only widen a range one int a pass.
     *
     * @param array<PhpParser\Node> $nodes
     * @return list<int>
     */
    private static function getWideningBounds(array $nodes): array
    {
        $operands = [];

        foreach ((new NodeFinder())->find($nodes, static fn(PhpParser\Node $node): bool =>
            $node instanceof PhpParser\Node\Expr\BinaryOp\Smaller
            || $node instanceof PhpParser\Node\Expr\BinaryOp\SmallerOrEqual
            || $node instanceof PhpParser\Node\Expr\BinaryOp\Greater
            || $node instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual
            || $node instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $node instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
            || $node instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $node instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
            || $node instanceof PhpParser\Node\Expr\BinaryOp\Spaceship
            || $node instanceof PhpParser\Node\Expr\FuncCall
            || $node instanceof PhpParser\Node\Stmt\Case_
            || $node instanceof PhpParser\Node\MatchArm) as $node
        ) {
            if ($node instanceof PhpParser\Node\Expr\BinaryOp) {
                $operands[] = $node->left;
                $operands[] = $node->right;
            } elseif ($node instanceof PhpParser\Node\Expr\FuncCall) {
                if ($node->name instanceof PhpParser\Node\Name
                    && in_array($node->name->toLowerString(), ['min', 'max'], true)
                    && !$node->isFirstClassCallable()
                ) {
                    foreach ($node->getArgs() as $arg) {
                        $operands[] = $arg->value;
                    }
                }
            } elseif ($node instanceof PhpParser\Node\Stmt\Case_) {
                if ($node->cond) {
                    $operands[] = $node->cond;
                }
            } elseif ($node instanceof PhpParser\Node\MatchArm) {
                foreach ($node->conds ?? [] as $cond) {
                    $operands[] = $cond;
                }
            }
        }

        $bounds = [];

        foreach ($operands as $operand) {
            if ($operand instanceof PhpParser\Node\Expr\UnaryMinus) {
                $operand = $operand->expr;
            }

            if (!$operand instanceof PhpParser\Node\Scalar\Int_ || $operand->value >= PHP_INT_MAX - 1) {
                continue;
            }

            foreach ([$operand->value, -$operand->value] as $value) {
                $bounds[$value - 1] = true;
                $bounds[$value] = true;
                $bounds[$value + 1] = true;
            }
        }

        $bounds = array_keys($bounds);
        sort($bounds);

        return $bounds;
    }

    /**
     * The variables whose int range at the end of an iteration, or that of an array value they hold, goes past the
     * ints it started it with, with that side moved to the next of the bounds, or unbounded
     *
     * @param array<string, Union> $vars_at_start
     * @param array<string, Union> $vars_at_end
     * @param ?list<int> $bounds sorted
     * @return array<string, Union>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function getWidenedIntRanges(
        array $vars_at_start,
        array $vars_at_end,
        ?array $bounds,
        TypeVariableTracker $type_variable_tracker,
    ): array {
        $widened_var_types = [];

        foreach ($vars_at_end as $var_id => $end_type) {
            if (!isset($vars_at_start[$var_id])) {
                continue;
            }

            $widened_type = self::widenIntRanges(
                $vars_at_start[$var_id],
                $end_type,
                $bounds,
                $type_variable_tracker,
            );

            if ($widened_type !== $end_type) {
                $widened_var_types[$var_id] = $widened_type;
            }
        }

        return $widened_var_types;
    }

    /**
     * The variables with a literal string at the end of an iteration that they didn't start it with, with their
     * literals widened to any literal string, a non-empty one if none is empty
     *
     * @param array<string, Union> $vars_at_start
     * @param array<string, Union> $vars_at_end
     * @return array<string, Union>
     * @psalm-pure
     */
    private static function getWidenedStrings(array $vars_at_start, array $vars_at_end): array
    {
        $widened_var_types = [];

        foreach ($vars_at_end as $var_id => $end_type) {
            if (!isset($vars_at_start[$var_id])) {
                continue;
            }

            $widened_type = self::widenGrowingStrings($vars_at_start[$var_id], $end_type);

            if ($widened_type !== $end_type) {
                $widened_var_types[$var_id] = $widened_type;
            }
        }

        return $widened_var_types;
    }

    /**
     * @psalm-pure
     */
    private static function widenGrowingStrings(Union $start_type, Union $end_type): Union
    {
        $start_values = [];

        foreach ($start_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TLiteralString) {
                $start_values[] = $atomic->value;
            }
        }

        if ($start_values === []) {
            return $end_type;
        }

        $grows = false;
        $non_empty = !in_array('', $start_values, true);
        $types = [];

        foreach ($end_type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TLiteralString) {
                $types[] = $atomic;

                continue;
            }

            $non_empty = $non_empty && $atomic->value !== '';

            $grows = $grows || !in_array($atomic->value, $start_values, true);
        }

        if (!$grows) {
            return $end_type;
        }

        $types[] = $non_empty ? new TNonEmptyNonspecificLiteralString() : new TNonspecificLiteralString();

        return $end_type->setTypes($types);
    }

    /**
     * A list each pass makes longer (`$l = array_merge($l, [3, 4])`) would be longer still on the iterations not
     * analysed, and the passes stop before the union of its lengths gets too long to keep them apart: the elements
     * past those all its lists have are widened to any number of them.
     *
     * @param array<string, Union> $vars_at_start
     * @param array<string, Union> $vars_at_end
     * @param array<string, Union> $widened_var_types
     * @return array<string, Union>
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getWidenedLists(
        array $vars_at_start,
        array $vars_at_end,
        array $widened_var_types,
    ): array {
        foreach ($vars_at_end as $var_id => $end_type) {
            if (!isset($vars_at_start[$var_id])) {
                continue;
            }

            $type = $widened_var_types[$var_id] ?? $end_type;
            $widened_type = self::widenGrowingLists($vars_at_start[$var_id], $type);

            if ($widened_type !== $type) {
                $widened_var_types[$var_id] = $widened_type;
            }
        }

        return $widened_var_types;
    }

    /**
     * @psalm-capabilities read-props|write-this-props
     */
    private static function widenGrowingLists(Union $start_type, Union $end_type): Union
    {
        $longest_start_list = null;

        foreach ($start_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray && $atomic->is_list) {
                if (!$atomic->isSealed()) {
                    return $end_type;
                }

                $longest_start_list = max($longest_start_list ?? 0, count($atomic->properties));
            } elseif ($atomic instanceof TArray && $atomic->isEmptyArray()) {
                $longest_start_list ??= 0;
            }
        }

        if ($longest_start_list === null) {
            return $end_type;
        }

        $lists = [];
        $other_types = [];
        $grows = false;

        foreach ($end_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray && $atomic->is_list && !$atomic->is_callable) {
                $lists[] = $atomic;
                $grows = $grows || ($atomic->isSealed() && count($atomic->properties) > $longest_start_list);
            } elseif ($atomic instanceof TArray && $atomic->isEmptyArray()) {
                $lists[] = null;
            } else {
                $other_types[] = $atomic;
            }
        }

        if (!$grows) {
            return $end_type;
        }

        $kept_count = PHP_INT_MAX;

        foreach ($lists as $list) {
            $kept_count = min($kept_count, $list === null ? 0 : $list->getMinCount());
        }

        $kept_properties = [];
        $widened_value = null;

        foreach ($lists as $list) {
            if ($list === null) {
                continue;
            }

            foreach ($list->properties as $offset => $value) {
                if ($offset < $kept_count) {
                    $kept_properties[$offset] = Type::combineUnionTypes($kept_properties[$offset] ?? null, $value);
                } else {
                    $widened_value = Type::combineUnionTypes(
                        $widened_value,
                        $value->setPossiblyUndefined(false),
                    );
                }
            }

            if ($list->fallback_params !== null) {
                $widened_value = Type::combineUnionTypes($widened_value, $list->fallback_params[1]);
            }
        }

        if ($widened_value === null) {
            return $end_type;
        }

        $other_types[] = $kept_properties === []
            ? Type::getListAtomic($widened_value)
            : TKeyedArray::make($kept_properties, null, [Type::getListKey(), $widened_value], true);

        return $end_type->setTypes($other_types);
    }

    /**
     * A value each pass nests once more (`$node = ['next' => $node]`) would be nested deeper still on the iterations
     * not analysed: below the depth it started with, the keys it nests under can hold any array.
     *
     * @param array<string, Union> $vars_at_start
     * @param array<string, Union> $vars_at_end
     * @param array<string, Union> $widened_var_types
     * @return array<string, Union>
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getWidenedNestedArrays(
        array $vars_at_start,
        array $vars_at_end,
        array $widened_var_types,
    ): array {
        foreach ($vars_at_end as $var_id => $end_type) {
            if (!isset($vars_at_start[$var_id])) {
                continue;
            }

            $type = $widened_var_types[$var_id] ?? $end_type;
            $start_depth = self::getArrayDepth($vars_at_start[$var_id]);
            $end_depth = self::getArrayDepth($type);

            if ($start_depth === null || $end_depth === null || $end_depth <= $start_depth) {
                continue;
            }

            $growing_keys = self::getNestingKeys($vars_at_start[$var_id], $vars_at_start[$var_id], $type, []);

            if ($growing_keys === []) {
                continue;
            }

            $widened_type = self::widenArraysBelow(
                $type,
                self::getArrayDepth($vars_at_start[$var_id], $growing_keys) ?? 0,
                $growing_keys,
                [],
            );

            if (!$widened_type->equals($type)) {
                $widened_var_types[$var_id] = $widened_type;
            }
        }

        return $widened_var_types;
    }

    /**
     * null if the type holds arrays of any depth (`array<array-key, mixed>`)
     *
     * @param array<string, true>|null $keys only the arrays under these keys; a shape holding none is no level
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getArrayDepth(Union $type, ?array $keys = null): ?int
    {
        $values = self::getArrayValues($type);
        $depth = $values === [] ? 0 : 1;

        if ($keys !== null) {
            $values = array_intersect_key($values, $keys);

            if ($values === []
                && !array_any($type->getAtomicTypes(), static fn(Atomic $atomic): bool => $atomic instanceof TArray)
            ) {
                $depth = 0;
            }
        }

        foreach ($values as $value) {
            if ($value->isMixed()) {
                return null;
            }

            $inner_depth = self::getArrayDepth($value, $keys);

            if ($inner_depth === null) {
                return null;
            }

            $depth = max($depth, $inner_depth + 1);
        }

        return $depth;
    }

    /**
     * The values of the arrays of the type, by key: `k` and the key of a shape, `*` for the other keys
     *
     * @return array<string, Union>
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getArrayValues(Union $type): array
    {
        $values = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                foreach ($atomic->properties as $key => $value) {
                    $values['k' . $key] = Type::combineUnionTypes($values['k' . $key] ?? null, $value);
                }

                if ($atomic->fallback_params !== null) {
                    $values['*'] = Type::combineUnionTypes($values['*'] ?? null, $atomic->fallback_params[1]);
                }
            } elseif ($atomic instanceof TArray) {
                $values['*'] = Type::combineUnionTypes($values['*'] ?? null, $atomic->type_params[1]);
            }
        }

        return $values;
    }

    /**
     * The keys under which the type at the end of a pass holds again, at the same place or deeper, an array it held
     * at the start (`['next' => $node]`), with the keys leading to that place
     *
     * @param array<string, true> $path_keys
     * @return array<string, true>
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getNestingKeys(Union $whole_start, Union $start, Union $end, array $path_keys): array
    {
        $start_values = self::getArrayValues($start);

        if ($start_values === []) {
            return [];
        }

        $nesting_keys = [];

        foreach (self::getArrayValues($end) as $key => $end_value) {
            if (self::holdsAll($end_value, $start) || self::holdsAll($end_value, $whole_start)) {
                $nesting_keys += $path_keys + [$key => true];
            }

            if (isset($start_values[$key])) {
                $nesting_keys += self::getNestingKeys(
                    $whole_start,
                    $start_values[$key],
                    $end_value,
                    $path_keys + [$key => true],
                );
            }
        }

        return $nesting_keys;
    }

    /**
     * @psalm-pure
     */
    private static function holdsAll(Union $type, Union $held): bool
    {
        $ids = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            $ids[$atomic->getId()] = true;
        }

        foreach ($held->getAtomicTypes() as $atomic) {
            if (!isset($ids[$atomic->getId()])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, true> $growing_keys
     * @param list<TKeyedArray> $upper_shapes the shapes the value nests in
     * @psalm-capabilities read-props|write-this-props
     */
    private static function widenArraysBelow(Union $type, int $depth, array $growing_keys, array $upper_shapes): Union
    {
        $types = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                $properties = [];
                $holds_growing_key = false;
                // the later nodes: at the depth the passes stop, the shape stands for any of them
                $all_properties = $depth === 0
                    ? self::addLaterNodeProperties($atomic, $upper_shapes, $growing_keys)
                    : $atomic->properties;
                $inner_upper_shapes = [...$upper_shapes, $atomic];

                foreach ($all_properties as $key => $value) {
                    if (isset($growing_keys['k' . $key])) {
                        $holds_growing_key = true;
                        $value = $depth === 0
                            ? Type::combineUnionTypes($value, Type::getArray())
                            : self::widenArraysBelow($value, $depth - 1, $growing_keys, $inner_upper_shapes);
                    }

                    $properties[$key] = $value;
                }

                // what the value nests in: the next iterations nest arrays it does not know in its place
                $atomic = $depth === 0 && !$holds_growing_key
                    ? Type::getArrayAtomic()
                    : $atomic->setProperties($properties);
            } elseif ($atomic instanceof TArray && isset($growing_keys['*'])) {
                $atomic = $atomic->setTypeParams([
                    $atomic->type_params[0],
                    $depth === 0
                        ? Type::combineUnionTypes($atomic->type_params[1], Type::getArray())
                        : self::widenArraysBelow($atomic->type_params[1], $depth - 1, $growing_keys, $upper_shapes),
                ]);
            }

            $types[] = $atomic;
        }

        return $type->setTypes($types);
    }

    /**
     * The properties of the shape with those of the shapes above it that nest under the same keys: a key one of them
     * lacks is optional
     *
     * @param list<TKeyedArray> $upper_shapes
     * @param array<string, true> $growing_keys
     * @return non-empty-array<array-key, Union>
     * @psalm-capabilities read-props|write-this-props
     */
    private static function addLaterNodeProperties(TKeyedArray $shape, array $upper_shapes, array $growing_keys): array
    {
        $properties = $shape->properties;

        if ($shape->fallback_params !== null) {
            return $properties;
        }

        $nesting_keys = array_intersect_key($growing_keys, self::getArrayValues(new Union([$shape])));

        foreach ($upper_shapes as $upper_shape) {
            if ($upper_shape->is_list !== $shape->is_list
                || $upper_shape->fallback_params !== null
                || array_intersect_key($growing_keys, self::getArrayValues(new Union([$upper_shape])))
                    !== $nesting_keys
            ) {
                continue;
            }

            foreach ($upper_shape->properties as $key => $value) {
                if (isset($nesting_keys['k' . $key])) {
                    continue;
                }

                $properties[$key] = isset($properties[$key])
                    ? Type::combineUnionTypes($properties[$key], $value)
                    : $value->setPossiblyUndefined(true);
            }

            foreach ($properties as $key => $value) {
                if (!isset($upper_shape->properties[$key])) {
                    $properties[$key] = $value->setPossiblyUndefined(true);
                }
            }
        }

        return $properties;
    }

    /**
     * Literals are left alone: they come from assignments, so the passes reach all of them.
     *
     * @param ?list<int> $bounds sorted
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function widenIntRanges(
        Union $start_type,
        Union $end_type,
        ?array $bounds,
        TypeVariableTracker $type_variable_tracker,
    ): Union {
        $end_type = self::widenArrayValueIntRanges($start_type, $end_type, $bounds, $type_variable_tracker);

        $start_bounds = self::getIntBounds($start_type);

        if ($start_bounds === null) {
            return $end_type;
        }

        [$start_min, $start_max] = $start_bounds;

        $widen_min = false;
        $widen_max = false;
        // a range growing in a gap between the ints of the start type is merged with them
        $fill_gaps = false;

        foreach ($end_type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TIntRange) {
                continue;
            }

            if ($start_min !== null && ($atomic->min_bound === null || $atomic->min_bound < $start_min)) {
                $widen_min = true;
            }

            if ($start_max !== null && ($atomic->max_bound === null || $atomic->max_bound > $start_max)) {
                $widen_max = true;
            }

            if (!$fill_gaps && !self::isInOneIntOf($atomic, $start_type)) {
                $fill_gaps = true;
            }
        }

        if (!$widen_min && !$widen_max && !$fill_gaps) {
            return $end_type;
        }

        [$end_min, $end_max] = self::getIntBounds($end_type) ?? [null, null];

        $types = array_filter(
            $end_type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => !$atomic instanceof TInt,
        );

        $min = $start_min === null || $end_min === null ? null : min($start_min, $end_min);
        $max = $start_max === null || $end_max === null ? null : max($start_max, $end_max);

        if ($widen_min) {
            $min = $min === null || $bounds === null ? null : self::getBoundBeyond($bounds, $min, false);
        }

        if ($widen_max) {
            $max = $max === null || $bounds === null ? null : self::getBoundBeyond($bounds, $max, true);
        }

        $types[] = ($min === null && $max === null ? new TInt() : new TIntRange($min, $max))
            ->setFromTypeVariable($end_type->isFromTypeVariable());

        return $end_type->setTypes($types);
    }

    /**
     * The ints of a combined type have gaps between them, so a range in their union is in one of them
     *
     * @psalm-pure
     */
    private static function isInOneIntOf(TIntRange $range, Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TInt
                && IntegerRangeComparator::isContainedBy($range, TIntRange::convertToIntRange($atomic))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param ?list<int> $bounds sorted
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function widenArrayValueIntRanges(
        Union $start_type,
        Union $end_type,
        ?array $bounds,
        TypeVariableTracker $type_variable_tracker,
    ): Union {
        $types = [];
        $changed = false;
        $widened_type_variables = [];

        foreach ($end_type->getAtomicTypes() as $key => $atomic) {
            if ($atomic instanceof TKeyedArray && !$atomic->is_callable) {
                $properties = [];

                foreach ($atomic->properties as $offset => $property) {
                    $start_property = self::getArrayValueType($start_type, $offset);

                    $properties[$offset] = $start_property === null
                        ? $property
                        : self::widenIntRanges($start_property, $property, $bounds, $type_variable_tracker);
                }

                $fallback_params = $atomic->fallback_params;

                if ($fallback_params !== null) {
                    $start_value = self::getArrayValueType($start_type, null);

                    if ($start_value !== null) {
                        $fallback_params = [
                            $fallback_params[0],
                            self::widenIntRanges(
                                $start_value,
                                $fallback_params[1],
                                $bounds,
                                $type_variable_tracker,
                            ),
                        ];
                    }
                }

                if ($properties !== $atomic->properties || $fallback_params !== $atomic->fallback_params) {
                    $atomic = TKeyedArray::make(
                        $properties,
                        $atomic->class_strings,
                        $fallback_params,
                        $atomic->is_list,
                        $atomic->from_docblock,
                    );
                    $changed = true;
                }
            } elseif ($atomic instanceof TGenericObject) {
                $start_params = self::getGenericObjectTypeParams($start_type, $atomic);
                $end_params = self::getGenericObjectTypeParams($end_type, $atomic);

                if ($start_params !== null && $end_params !== null) {
                    $type_params = [];

                    foreach ($end_params as $i => $end_param) {
                        $type_params[] = self::widenIntRanges(
                            $start_params[$i],
                            self::getGrowingLiteralIntsAsRange($start_params[$i], $end_param),
                            $bounds,
                            $type_variable_tracker,
                        );
                    }

                    /** @psalm-suppress LooseEqualityComparison widening gives new objects, compares their types */
                    if ($type_params != $end_params) {
                        foreach ($type_params as $i => $type_param) {
                            $type_params[$i] = $widened_type_variables[$atomic->value][$i]
                                ??= self::getWidenedTypeVariable(
                                    $atomic->type_params[$i],
                                    $type_param,
                                    $type_variable_tracker,
                                )
                                ?? $type_param;
                        }

                        // the objects of the class the type holds are one object with the widened arguments
                        $atomic = $atomic->setTypeParams($type_params);
                        $key = $atomic->getKey();
                        $changed = true;
                    }
                }
            } elseif ($atomic instanceof TArray) {
                $start_value = self::getArrayValueType($start_type, null);

                if ($start_value !== null) {
                    $value = self::widenIntRanges(
                        $start_value,
                        $atomic->type_params[1],
                        $bounds,
                        $type_variable_tracker,
                    );

                    if ($value !== $atomic->type_params[1]) {
                        $atomic = $atomic->setTypeParams([$atomic->type_params[0], $value]);
                        $changed = true;
                    }
                }
            }

            $types[$key] = $atomic;
        }

        return $changed ? $end_type->setTypes($types) : $end_type;
    }

    /**
     * The type arguments the objects of the class of $object the type holds have, all of them combined, with what
     * their type variables stand for, null if it holds none or their arguments are not those of $object
     *
     * @return ?non-empty-list<Union>
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getGenericObjectTypeParams(Union $type, TGenericObject $object): ?array
    {
        $type_params = null;

        foreach ($type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TGenericObject
                || $atomic->value !== $object->value
                || count($atomic->type_params) !== count($object->type_params)
            ) {
                continue;
            }

            $atomic_type_params = array_map(
                static fn(Union $type_param): Union => TypeVariableTracker::resolveTypeVariables($type_param, null),
                $atomic->type_params,
            );

            if ($type_params === null) {
                $type_params = $atomic_type_params;

                continue;
            }

            foreach ($type_params as $i => $type_param) {
                $type_params[$i] = Type::combineUnionTypes($type_param, $atomic_type_params[$i]);
            }
        }

        return $type_params;
    }

    /**
     * A type variable for the widened argument of an object whose argument was one, so that it stays open to a wider
     * type (`Collection<int<2, max>>` given as a `Collection<int>`), or null if it wasn't
     *
     * @psalm-capabilities read-props|write-this-props|write-props
     */
    private static function getWidenedTypeVariable(
        Union $type_param,
        Union $widened_type_param,
        TypeVariableTracker $type_variable_tracker,
    ): ?Union {
        foreach ($type_param->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TTypeVariable) {
                // the values of the iterations not analysed are only supposed: they aren't checked against the bounds
                // of the variable
                $bounds = new TypeVariableBounds(
                    [new TemplateBound($widened_type_param, pos: $atomic->bounds->lower_bounds[0]->pos ?? null)],
                    [],
                    $atomic->bounds->from_call ?? false,
                );

                return new Union([new TTypeVariable($type_variable_tracker->addVariable($bounds), $bounds)]);
            }
        }

        return null;
    }

    /**
     * Literal ints that go past those the type started with are the next ones of a chain a pass can't follow to
     * its end (`Collection<R>` of a `map()` adding 1): they are the range they span, to be widened as one
     *
     * @psalm-pure
     */
    private static function getGrowingLiteralIntsAsRange(Union $start_type, Union $end_type): Union
    {
        $start_bounds = self::getIntBounds($start_type);
        $end_bounds = self::getIntBounds($end_type);

        if ($start_bounds === null
            || $end_bounds === null
            || $start_bounds[0] === null
            || $start_bounds[1] === null
            || $end_bounds[0] === null
            || $end_bounds[1] === null
            || ($end_bounds[0] >= $start_bounds[0] && $end_bounds[1] <= $start_bounds[1])
        ) {
            return $end_type;
        }

        foreach ($end_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TInt && !$atomic instanceof TLiteralInt) {
                return $end_type;
            }
        }

        $types = array_filter(
            $end_type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => !$atomic instanceof TInt,
        );
        $types[] = new TIntRange(min($start_bounds[0], $end_bounds[0]), max($start_bounds[1], $end_bounds[1]));

        return $end_type->setTypes($types);
    }

    /**
     * What the arrays of a type hold at an offset, or at the offsets their shapes don't list for null; null if it
     * holds no array that has it
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getArrayValueType(Union $type, int|string|null $offset): ?Union
    {
        $value_type = null;

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                if ($offset !== null && isset($atomic->properties[$offset])) {
                    $atomic_value_type = $atomic->properties[$offset];
                } elseif ($atomic->fallback_params !== null) {
                    $atomic_value_type = $atomic->fallback_params[1];
                } else {
                    continue;
                }
            } elseif ($atomic instanceof TArray) {
                $atomic_value_type = $atomic->type_params[1];
            } else {
                continue;
            }

            $value_type = Type::combineUnionTypes($value_type, $atomic_value_type);
        }

        return $value_type;
    }

    /**
     * The first of the sorted bounds at or past a value, upwards or downwards; null if there is none
     *
     * @param list<int> $bounds
     * @psalm-pure
     */
    private static function getBoundBeyond(array $bounds, int $value, bool $upwards): ?int
    {
        if (!$upwards) {
            $bounds = array_reverse($bounds);
        }

        foreach ($bounds as $bound) {
            if ($upwards ? $bound >= $value : $bound <= $value) {
                return $bound;
            }
        }

        return null;
    }

    /**
     * The lowest and highest of the ints a type holds, null for an unbounded side, or null if it holds no int
     *
     * @return ?array{?int, ?int}
     * @psalm-pure
     */
    private static function getIntBounds(Union $type): ?array
    {
        $bounds = null;

        foreach ($type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TInt) {
                continue;
            }

            $range = TIntRange::convertToIntRange($atomic);

            if ($bounds === null) {
                $bounds = [$range->min_bound, $range->max_bound];

                continue;
            }

            $bounds = [
                $bounds[0] === null || $range->min_bound === null ? null : min($bounds[0], $range->min_bound),
                $bounds[1] === null || $range->max_bound === null ? null : max($bounds[1], $range->max_bound),
            ];
        }

        return $bounds;
    }

    /**
     * The given variables whose type at the end of an iteration isn't covered by the one it started with
     *
     * @param array<string, true> $var_ids
     * @param array<string, Union> $vars_at_start
     * @param array<string, Union> $vars_at_end
     * @return array<string, true>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getChangedVarIds(
        array $var_ids,
        array $vars_at_start,
        array $vars_at_end,
    ): array {
        $changed_var_ids = [];

        foreach ($var_ids as $var_id => $_) {
            if (!isset($vars_at_end[$var_id])) {
                continue;
            }

            if (!isset($vars_at_start[$var_id])) {
                if (!self::isReadWithItsDeclaredType($var_id, $vars_at_start, $vars_at_end)) {
                    $changed_var_ids[$var_id] = true;
                }

                continue;
            }

            if (self::differ(
                Type::combineUnionTypes($vars_at_start[$var_id], $vars_at_end[$var_id]),
                $vars_at_start[$var_id],
            )) {
                $changed_var_ids[$var_id] = true;
            }
        }

        return $changed_var_ids;
    }

    /**
     * Whether a property not in scope is read with its declared type, which covers what the loop assigns to it. The
     * type of a property of an object with type variables (`new Box(0)`) is their bounds, which an assignment widens.
     *
     * @param array<string, Union> $vars_at_start
     * @param array<string, Union> $vars_at_end
     * @psalm-pure
     */
    private static function isReadWithItsDeclaredType(string $var_id, array $vars_at_start, array $vars_at_end): bool
    {
        if (!str_contains($var_id, '->') && !str_contains($var_id, '::')) {
            return false;
        }

        while (($arrow = strrpos($var_id, '->')) !== false) {
            $var_id = substr($var_id, 0, $arrow);
            $object_type = $vars_at_end[$var_id] ?? $vars_at_start[$var_id] ?? null;

            if ($object_type !== null) {
                $visitor = new ContainsTypeVariableVisitor();
                $visitor->traverse($object_type);

                if ($visitor->matches()) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The mixed type a loop leaves a variable with, which stands for the type before the loop too: it is only known to
     * be a number if that one is
     *
     * @psalm-pure
     */
    private static function getMixedAfterLoop(Union $type_before, Union $mixed): Union
    {
        if (!$mixed->isMixedNumber()
            || array_all(
                $type_before->getAtomicTypes(),
                static fn(Atomic $type): bool => $type instanceof TInt
                    || $type instanceof TFloat
                    || $type instanceof TNull,
            )
        ) {
            return $mixed;
        }

        return $mixed->forgetMixedNumber();
    }

    /**
     * Whether a pass starting with either type goes the same way: each pass makes new data-flow nodes, with the
     * same ids
     *
     * @psalm-pure
     */
    private static function startTheSame(Union $type, Union $other_type): bool
    {
        return $type->equals($other_type, true, false)
            && !array_diff_key($type->parent_nodes, $other_type->parent_nodes)
            && !array_diff_key($other_type->parent_nodes, $type->parent_nodes);
    }

    /**
     * Types that read the same may still differ: closures made from different functions or methods do, and so do
     * an empty array an unanalyzed include may have filled, what comes from a type variable, arrays of different
     * known sizes and mixed values of which one is known to be a number
     *
     * @psalm-pure
     */
    private static function differ(Union $type, Union $other_type): bool
    {
        if ($type === $other_type) {
            return false;
        }

        return $type->getId() !== $other_type->getId()
            || $type->possibly_undefined !== $other_type->possibly_undefined
            || $type->possibly_filled_by_include !== $other_type->possibly_filled_by_include
            || $type->from_array_key !== $other_type->from_array_key
            || $type->reference_free !== $other_type->reference_free
            || $type->closure_state !== $other_type->closure_state
            || $type->allow_mutations !== $other_type->allow_mutations
            || array_diff_key($type->getAtomicTypes(), $other_type->getAtomicTypes()) !== []
            || array_diff_key($other_type->getAtomicTypes(), $type->getAtomicTypes()) !== []
            || $type->containsFromTypeVariable() !== $other_type->containsFromTypeVariable()
            || self::getDetailsMissingFromId($type) !== self::getDetailsMissingFromId($other_type);
    }

    /**
     * @return list<array{int|null, int|null}|bool>
     * @psalm-pure
     */
    private static function getDetailsMissingFromId(Union $type): array
    {
        $collector = new DetailsMissingFromIdCollector();
        $collector->traverse($type);

        return $collector->getDetails();
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isDueToAMixedValue(CodeIssue $issue): bool
    {
        return $issue instanceof MixedIssue
            || ($issue instanceof UnhandledMatchCondition && str_contains($issue->message, 'mixed'));
    }

    /**
     * @param array<CodeIssue> $issues
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getMixedIssues(array $issues): array
    {
        $mixed_issues = [];

        foreach ($issues as $issue) {
            if (self::isDueToAMixedValue($issue)) {
                $mixed_issues[self::getIssueKey($issue)] = true;
            }
        }

        return $mixed_issues;
    }

    /**
     * The issues of the node a pass stopped at, by the object id of that node
     *
     * @param array<CodeIssue> $issues
     * @return array<int, list<CodeIssue>>
     */
    private static function getIssuesAtStop(StatementsAnalyzer $statements_analyzer, array $issues): array
    {
        $stopping_node = $statements_analyzer->stopping_node;

        if ($stopping_node === null) {
            return [];
        }

        $issues_at_stop = [];

        foreach ($issues as $issue) {
            if (self::isIssueIn($issue, $stopping_node)) {
                $issues_at_stop[] = $issue;
            }
        }

        return [spl_object_id($stopping_node) => $issues_at_stop];
    }

    /**
     * The value the analysis stopped for may be another one in the last pass, which then reports what isn't wrong
     * with the first one. Of the node it stopped at, the first pass that did gives the missing classes, and the other
     * issues are those both passes report.
     *
     * @param list<CodeIssue> $issues_at_stop the issues of the first pass that stopped there
     * @param array<CodeIssue> $issues
     * @return list<CodeIssue>
     */
    private static function mergeIssuesAtStop(
        array $issues_at_stop,
        array $issues,
        PhpParser\Node $stopping_node,
    ): array {
        $keys_at_stop = array_map(self::getIssueKey(...), $issues_at_stop);
        $issues_before = [];
        $other_issues = [];

        foreach ($issues as $issue) {
            if ($issue->code_location->raw_file_start < $stopping_node->getStartFilePos()) {
                $issues_before[] = $issue;
            } elseif (!self::isIssueIn($issue, $stopping_node)
                || (!self::isOfAMissingClass($issue) && in_array(self::getIssueKey($issue), $keys_at_stop, true))
            ) {
                $other_issues[] = $issue;
            }
        }

        return [
            ...$issues_before,
            ...array_values(array_filter($issues_at_stop, self::isOfAMissingClass(...))),
            ...$other_issues,
        ];
    }

    /**
     * @psalm-pure
     */
    private static function isOfAMissingClass(CodeIssue $issue): bool
    {
        return $issue instanceof UndefinedClass
            || $issue instanceof UndefinedDocblockClass
            || $issue instanceof MissingDependency;
    }

    private static function isIssueIn(CodeIssue $issue, PhpParser\Node $node): bool
    {
        return $issue->code_location->raw_file_start >= $node->getStartFilePos()
            && $issue->code_location->raw_file_end <= $node->getEndFilePos() + 1;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getIssueKey(CodeIssue $issue): string
    {
        return $issue::class . ':' . $issue->code_location->raw_file_start . '-' . $issue->code_location->raw_file_end;
    }

    /**
     * The next iteration starts with what the code after the one the analysis stopped at leaves
     *
     * @return array<string, true> the variables that this code may assign, and that the body doesn't assign before it
     */
    private static function forgetWhatTheCodeNotAnalysedWrites(
        StatementsAnalyzer $statements_analyzer,
        Context $continue_context,
    ): array {
        if (!$statements_analyzer->analysis_stopped) {
            return [];
        }

        return self::forgetWhatIsWrittenIn($statements_analyzer->unanalyzed_statements, $continue_context);
    }

    /**
     * @param array<PhpParser\Node> $nodes
     * @return array<string, true> the variables that the nodes may assign, and that nothing assigned in the context
     */
    private static function forgetWhatIsWrittenIn(array $nodes, Context $context): array
    {
        $written_var_ids = self::getWrittenVarIds($nodes, $context->self);

        $node_finder = new PhpParser\NodeFinder();

        if ($node_finder->findFirst($nodes, self::mayWriteAnyVariable(...)) !== null) {
            $written_var_ids += array_filter(
                $context->vars_in_scope,
                static fn(string $var_id): bool => $var_id !== '$this',
                ARRAY_FILTER_USE_KEY,
            );
        }

        $calls = $node_finder->findFirst(
            $nodes,
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\CallLike,
        ) !== null;

        if ($calls) {
            // the globals among them
            $written_var_ids += $context->references_to_external_scope;
        }

        foreach ($context->references_in_scope as $reference_id => $referenced_id) {
            // a closure that is called may write what it captured by reference
            if ($calls || isset($written_var_ids[$reference_id]) || isset($written_var_ids[$referenced_id])) {
                $written_var_ids[$reference_id] = true;
                $written_var_ids[$referenced_id] = true;
            }
        }

        $first_assigned_var_ids = [];

        foreach ($written_var_ids as $var_id => $_) {
            if (isset($context->vars_in_scope[$var_id])) {
                $context->removeDescendents($var_id, $context->vars_in_scope[$var_id]);
                $context->vars_in_scope[$var_id] = Type::getMixed();
            } elseif ($var_id !== '$this' && self::isLoopVar($var_id)) {
                $context->vars_in_scope[$var_id] = Type::getMixed()->setPossiblyUndefined(true);
                $context->vars_possibly_in_scope[$var_id] = true;
            }

            if (!isset($context->assigned_var_ids[$var_id])) {
                $first_assigned_var_ids[$var_id] = true;
            }
        }

        if ($calls) {
            $context->removeMutableObjectVars();
        }

        return $first_assigned_var_ids;
    }

    /**
     * @param array<PhpParser\Node> $nodes
     * @return array<string, true> the variables that the nodes may write
     */
    private static function getWrittenVarIds(array $nodes, ?string $this_class_name): array
    {
        $visitor = new AssignmentMapVisitor($this_class_name);
        $traverser = new PhpParser\NodeTraverser;
        $traverser->addVisitor($visitor);
        $traverser->traverse($nodes);

        return $visitor->getWrittenVarIds() + $visitor->getDefinedVarIds() + $visitor->getByRefArgVarIds();
    }

    /**
     * @param array<string, true> $var_ids
     * @psalm-capabilities read-props
     */
    private static function isAboutOneOf(CodeIssue $issue, array $var_ids): bool
    {
        if ($var_ids === []) {
            return false;
        }

        preg_match_all('/\$\w+/', $issue->code_location->getSelectedText(), $matches);

        return array_intersect_key($var_ids, array_flip($matches[0] ?? [])) !== [];
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function mayWriteAnyVariable(PhpParser\Node $node): bool
    {
        return $node instanceof PhpParser\Node\Expr\Include_
            || $node instanceof PhpParser\Node\Expr\Eval_
            || ($node instanceof PhpParser\Node\Expr\FuncCall
                && $node->name instanceof PhpParser\Node\Name
                && strtolower($node->name->name) === 'extract')
            || ($node instanceof PhpParser\Node\Expr\Variable && !is_string($node->name));
    }
}
