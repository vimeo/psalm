<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Perf;
use Psalm\Issue\UnhandledMatchCondition;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualBooleanOr;
use Psalm\Node\Expr\BinaryOp\VirtualIdentical;
use Psalm\Node\Expr\VirtualArray;
use Psalm\Node\Expr\VirtualConstFetch;
use Psalm\Node\Expr\VirtualFuncCall;
use Psalm\Node\Expr\VirtualNew;
use Psalm\Node\Expr\VirtualTernary;
use Psalm\Node\Expr\VirtualThrow;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\Name\VirtualFullyQualified;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualArrayItem;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Reconciler;
use UnexpectedValueException;

use function array_any;
use function array_filter;
use function array_map;
use function array_merge;
use function array_reverse;
use function array_shift;
use function array_values;
use function count;
use function in_array;
use function spl_object_id;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class MatchAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Match_ $stmt,
        Context $context,
    ): bool {
        $was_inside_call = $context->inside_call;

        $context->inside_call = true;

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

        $match_condition = $stmt->cond;

        // the conditions of `match (true)` and `match (false)` are assertions on their own
        $is_match_on_a_bool = $stmt->cond instanceof PhpParser\Node\Expr\ConstFetch
            && in_array($stmt->cond->name->toString(), ['true', 'false'], true);

        if (!$switch_var_id) {
            if ($stmt->cond instanceof PhpParser\Node\Expr\FuncCall
                && $stmt->cond->name instanceof PhpParser\Node\Name
                && ($stmt->cond->name->getParts() === ['get_class']
                    || $stmt->cond->name->getParts() === ['gettype']
                    || $stmt->cond->name->getParts() === ['get_debug_type']
                    || $stmt->cond->name->getParts() === ['count']
                    || $stmt->cond->name->getParts() === ['sizeof'])
                && !$stmt->cond->isPartialFunctionApplication()
                && $stmt->cond->getArgs()
            ) {
                $first_arg = $stmt->cond->getArgs()[0];

                if (!$first_arg->value instanceof PhpParser\Node\Expr\Variable) {
                    $switch_var_id = '$__tmp_switch__' . (int) $first_arg->value->getAttribute('startFilePos');

                    $condition_type = $statements_analyzer->node_data->getType($first_arg->value) ?? Type::getMixed();

                    $context->vars_in_scope[$switch_var_id] = $condition_type;

                    $match_condition = new VirtualFuncCall(
                        $stmt->cond->name,
                        [
                            new VirtualArg(
                                new VirtualVariable(
                                    substr($switch_var_id, 1),
                                    $first_arg->value->getAttributes(),
                                ),
                                false,
                                false,
                                $first_arg->getAttributes(),
                            ),
                        ],
                        $stmt->cond->getAttributes(),
                    );
                }
            } elseif ($stmt->cond instanceof PhpParser\Node\Expr\ClassConstFetch
                && $stmt->cond->name instanceof PhpParser\Node\Identifier
                && $stmt->cond->name->toString() === 'class'
            ) {
                // do nothing
            } elseif ($is_match_on_a_bool) {
                // do nothing
            } elseif (self::isConditionMatchedWithBools($stmt)
                && !FormulaGenerator::getAssignedVarIds($stmt->cond, $context->self, $statements_analyzer->node_data)
            ) {
                // `match (empty($a)) { true => ..., false => ... }`: each arm asserts what the condition tests
            } else {
                $switch_var_id = '$__tmp_switch__' . (int) $stmt->cond->getAttribute('startFilePos');

                $condition_type = $statements_analyzer->node_data->getType($stmt->cond) ?? Type::getMixed();

                $context->vars_in_scope[$switch_var_id] = $condition_type;

                $match_condition = new VirtualVariable(
                    substr($switch_var_id, 1),
                    $stmt->cond->getAttributes(),
                );
            }
        }

        $arms = $stmt->arms;
        $flattened_arms = [];
        $last_arm = null;

        foreach ($arms as $arm) {
            if ($arm->conds === null) {
                $last_arm = $arm;
                continue;
            }

            // analysed once per condition, the body would see only that condition's narrowing
            if ($is_match_on_a_bool) {
                $flattened_arms[] = $arm;
                continue;
            }

            foreach ($arm->conds as $cond) {
                // conditions that share their attributes would share the clause key of an expression
                // that is not a variable
                $flattened_arms[] = new PhpParser\Node\MatchArm(
                    [$cond],
                    $arm->body,
                    $cond->getAttributes(),
                );
            }
        }

        $arms = $flattened_arms;
        $arms = array_reverse($arms);
        $last_arm ??= array_shift($arms);

        if (!$last_arm) {
            IssueBuffer::maybeAdd(
                new UnhandledMatchCondition(
                    'This match expression does not match anything',
                    new CodeLocation($statements_analyzer->getSource(), $match_condition),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return false;
        }

        $old_node_data = $statements_analyzer->node_data;

        $statements_analyzer->node_data = clone $statements_analyzer->node_data;

        if ($last_arm->conds === null || $last_arm->conds === []) {
            $ternary = $last_arm->body;
        } else {
            $ternary = new VirtualTernary(
                self::convertCondsToConditional(
                    $last_arm->conds,
                    $match_condition,
                    $last_arm->getAttributes(),
                    $is_match_on_a_bool,
                ),
                $last_arm->body,
                new VirtualThrow(
                    new VirtualNew(
                        new VirtualFullyQualified(
                            'UnhandledMatchError',
                            $stmt->getAttributes(),
                        ),
                        [],
                        $stmt->getAttributes(),
                    ),
                ),
                $stmt->getAttributes(),
            );
        }

        foreach ($arms as $arm) {
            if ($arm->conds === null || $arm->conds === []) {
                continue;
            }

            $ternary = new VirtualTernary(
                self::convertCondsToConditional(
                    $arm->conds,
                    $match_condition,
                    $arm->getAttributes(),
                    $is_match_on_a_bool,
                ),
                $arm->body,
                $ternary,
                $arm->getAttributes(),
            );
        }

        $suppressed_issues = $statements_analyzer->getSuppressedIssues();

        if (!isset($suppressed_issues['RedundantCondition'])) {
            $statements_analyzer->addSuppressedIssues(['RedundantCondition']);
        }

        if (!isset($suppressed_issues['RedundantConditionGivenDocblockType'])) {
            $statements_analyzer->addSuppressedIssues(['RedundantConditionGivenDocblockType']);
        }

        // the arms narrow the subject for what follows the match, but its exhaustiveness is judged on the type it had
        $subject_type_before_arms = $switch_var_id !== null ? ($context->vars_in_scope[$switch_var_id] ?? null) : null;

        $v = ExpressionAnalyzer::analyze($statements_analyzer, $ternary, $context);

        if (!isset($suppressed_issues['RedundantCondition'])) {
            $statements_analyzer->removeSuppressedIssues(['RedundantCondition']);
        }

        if (!isset($suppressed_issues['RedundantConditionGivenDocblockType'])) {
            $statements_analyzer->removeSuppressedIssues(['RedundantConditionGivenDocblockType']);
        }

        if ($v === false) {
            return false;
        }

        if ($switch_var_id && $last_arm->conds !== null && $last_arm->conds !== []) {
            $codebase = $statements_analyzer->getCodebase();

            $all_conds = $last_arm->conds;

            foreach ($arms as $arm) {
                if ($arm->conds === null || $arm->conds === []) {
                    throw new UnexpectedValueException('bad');
                }

                $all_conds = array_merge($arm->conds, $all_conds);
            }

            // an array of more values than the config allows is not a shape, and `in_array()` over it
            // says nothing of the values left out by its negation
            $all_match_condition_is_a_chain = count($all_conds) > $codebase->config->max_shaped_array_size;

            if ($all_match_condition_is_a_chain) {
                Perf\Collector::cap('match.chain');
            }

            $chained_conditions = [];

            if ($all_match_condition_is_a_chain) {
                $all_match_condition = null;

                foreach ($all_conds as $all_cond) {
                    $cond_identical = new VirtualIdentical(
                        $match_condition,
                        $all_cond,
                        $match_condition->getAttributes(),
                    );

                    $chained_conditions[] = $cond_identical;

                    $all_match_condition = $all_match_condition
                        ? new VirtualBooleanOr(
                            $all_match_condition,
                            $cond_identical,
                            $match_condition->getAttributes(),
                        )
                        : $cond_identical;
                }
            } else {
                $all_match_condition = self::convertCondsToConditional(
                    $all_conds,
                    $match_condition,
                    $match_condition->getAttributes(),
                    false,
                );
            }

            // each arm's comparison was checked already: checking every value against the subject again only repeats it
            $suppressed_by_the_analysis = $all_match_condition_is_a_chain
                ? [
                    'IntMaskComparison',
                    'RedundantCondition',
                    'RedundantConditionGivenDocblockType',
                    'TypeDoesNotContainType',
                    'DocblockTypeContradiction',
                ]
                : ['IntMaskComparison'];

            $analysis_suppressions = array_values(array_filter(
                $suppressed_by_the_analysis,
                static fn(string $issue_type): bool => !in_array($issue_type, $suppressed_issues, true),
            ));

            $statements_analyzer->addSuppressedIssues($analysis_suppressions);

            if ($all_match_condition_is_a_chain) {
                // analysed as a whole, each `||` of the chain would narrow the subject by every value before it
                foreach ($chained_conditions as $chained_condition) {
                    ExpressionAnalyzer::analyze($statements_analyzer, $chained_condition, $context);
                }
            } else {
                ExpressionAnalyzer::analyze($statements_analyzer, $all_match_condition, $context);
            }

            $clauses = FormulaGenerator::getFormula(
                spl_object_id($all_match_condition),
                spl_object_id($all_match_condition),
                $all_match_condition,
                $context->self,
                $statements_analyzer,
                $codebase,
                false,
                false,
            );

            $statements_analyzer->removeSuppressedIssues($analysis_suppressions);

            $reconcilable_types = Algebra::getTruthsFromFormula(
                FormulaGenerator::getNegatedFormula(
                    $clauses,
                    $all_match_condition,
                    spl_object_id($all_match_condition),
                    $context->self,
                    $statements_analyzer,
                    $codebase,
                ),
            );

            // if the if has an || in the conditional, we cannot easily reason about it
            if ($reconcilable_types) {
                $changed_var_ids = [];

                $vars_in_scope_before_arms = $context->vars_in_scope;

                if ($subject_type_before_arms) {
                    $vars_in_scope_before_arms[$switch_var_id] = $subject_type_before_arms;
                }

                [$vars_in_scope_reconciled, $_] = Reconciler::reconcileKeyedTypes(
                    $reconcilable_types,
                    [],
                    $vars_in_scope_before_arms,
                    $context->references_in_scope,
                    $changed_var_ids,
                    [],
                    $statements_analyzer,
                    [],
                    $context->inside_loop,
                    null,
                );

                if (isset($vars_in_scope_reconciled[$switch_var_id])) {
                    $array_literal_types = array_any(
                        $vars_in_scope_reconciled[$switch_var_id]->getAtomicTypes(),
                        static fn(Atomic $type): bool => $type instanceof TLiteralInt
                            || $type instanceof TLiteralString
                            || $type instanceof TLiteralFloat
                            || $type instanceof TEnumCase,
                    );

                    if ($array_literal_types) {
                        IssueBuffer::maybeAdd(
                            new UnhandledMatchCondition(
                                'This match expression is not exhaustive - consider values '
                                    . $vars_in_scope_reconciled[$switch_var_id]->getId(),
                                new CodeLocation($statements_analyzer->getSource(), $match_condition),
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }
                }
            }

            // Without a default arm, a match throws an UnhandledMatchError for any value its arms don't match: past
            // it, the subject is one of the values they match
            $match_truths = Algebra::getTruthsFromFormula($clauses);

            if (!str_starts_with($switch_var_id, '$__tmp_switch__')
                && isset($match_truths[$switch_var_id], $context->vars_in_scope[$switch_var_id])
            ) {
                $changed_var_ids = [];

                [$narrowed_vars_in_scope, $_] = Reconciler::reconcileKeyedTypes(
                    [$switch_var_id => $match_truths[$switch_var_id]],
                    [],
                    $context->vars_in_scope,
                    $context->references_in_scope,
                    $changed_var_ids,
                    [],
                    $statements_analyzer,
                    [],
                    $context->inside_loop,
                    null,
                );

                if (isset($narrowed_vars_in_scope[$switch_var_id])
                    && !$narrowed_vars_in_scope[$switch_var_id]->isNever()
                ) {
                    $context->vars_in_scope[$switch_var_id] = $narrowed_vars_in_scope[$switch_var_id];
                }
            }
        }

        $stmt_expr_type = $statements_analyzer->node_data->getType($ternary);

        $old_node_data->setType($stmt, $stmt_expr_type ?? Type::getMixed());

        $statements_analyzer->node_data = $old_node_data;

        $context->inside_call = $was_inside_call;

        return true;
    }

    /**
     * @param non-empty-list<PhpParser\Node\Expr> $conds
     * @param array<string, mixed> $attributes
     */
    private static function convertCondsToConditional(
        array $conds,
        PhpParser\Node\Expr $match_condition,
        array $attributes,
        bool $is_match_on_a_bool,
    ): PhpParser\Node\Expr {
        // in_array() narrows only its needle, and the needle of `match (true)` or `match (false)` is a constant: its
        // conditions narrow only in an `||` chain, where each keeps its own location and clause key
        if ($is_match_on_a_bool) {
            $conditional = null;

            foreach ($conds as $cond) {
                $cond_identical = new VirtualIdentical($match_condition, $cond, $cond->getAttributes());

                $conditional = $conditional
                    ? new VirtualBooleanOr($conditional, $cond_identical, $attributes)
                    : $cond_identical;
            }

            return $conditional;
        }

        if (count($conds) === 1) {
            return new VirtualIdentical(
                $match_condition,
                $conds[0],
                $attributes,
            );
        }

        $array_items = array_map(
            static fn(PhpParser\Node\Expr $cond): PhpParser\Node\ArrayItem =>
                new VirtualArrayItem($cond, null, false, $cond->getAttributes()),
            $conds,
        );

        return new VirtualFuncCall(
            new VirtualFullyQualified(['in_array']),
            [
                new VirtualArg(
                    $match_condition,
                    false,
                    false,
                    $attributes,
                ),
                new VirtualArg(
                    new VirtualArray(
                        $array_items,
                        $attributes,
                    ),
                    false,
                    false,
                    $attributes,
                ),
                new VirtualArg(
                    new VirtualConstFetch(
                        new VirtualFullyQualified(['true']),
                        $attributes,
                    ),
                    false,
                    false,
                    $attributes,
                ),
            ],
            $attributes,
        );
    }

    /**
     * Whether the subject is a test (`empty($a)`, `$a instanceof A`, `$a > 0`, `!$a`, a call) and each arm compares it
     * with `true` or `false`
     *
     * @psalm-mutation-free
     */
    private static function isConditionMatchedWithBools(PhpParser\Node\Expr\Match_ $stmt): bool
    {
        if (!$stmt->cond instanceof PhpParser\Node\Expr\Empty_
            && !$stmt->cond instanceof PhpParser\Node\Expr\Isset_
            && !$stmt->cond instanceof PhpParser\Node\Expr\Instanceof_
            && !$stmt->cond instanceof PhpParser\Node\Expr\BooleanNot
            && !$stmt->cond instanceof PhpParser\Node\Expr\BinaryOp
            && !$stmt->cond instanceof PhpParser\Node\Expr\FuncCall
        ) {
            return false;
        }

        // the subject is analysed again for each arm but the last: more than one would test it where an earlier arm
        // has narrowed it already
        $seen = [];
        $has_default = false;

        foreach ($stmt->arms as $arm) {
            if ($arm->conds === null) {
                $has_default = true;
                continue;
            }

            if (count($arm->conds) !== 1
                || !$arm->conds[0] instanceof PhpParser\Node\Expr\ConstFetch
                || !in_array($value = strtolower($arm->conds[0]->name->toString()), ['true', 'false'], true)
                || isset($seen[$value])
            ) {
                return false;
            }

            $seen[$value] = true;
        }

        return $seen !== [] && count($seen) + (int) $has_default <= 2;
    }
}
