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
use Psalm\Internal\Clause;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Issue\ParadoxicalCondition;
use Psalm\Issue\PossiblyUnhandledMatchCondition;
use Psalm\Issue\UnhandledMatchCondition;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualBooleanOr;
use Psalm\Node\Expr\BinaryOp\VirtualIdentical;
use Psalm\Node\Expr\VirtualArray;
use Psalm\Node\Expr\VirtualBooleanNot;
use Psalm\Node\Expr\VirtualConstFetch;
use Psalm\Node\Expr\VirtualFuncCall;
use Psalm\Node\Expr\VirtualNew;
use Psalm\Node\Expr\VirtualTernary;
use Psalm\Node\Expr\VirtualThrow;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\Name\VirtualFullyQualified;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualArrayItem;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_any;
use function array_filter;
use function array_map;
use function array_merge;
use function array_reverse;
use function array_shift;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function intdiv;
use function spl_object_id;
use function str_starts_with;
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

        // with the class of `self::$a` resolved, as the assertions of the arms are
        $switch_var_id = ExpressionIdentifier::getExtendedVarId(
            $stmt->cond,
            $context->self,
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
                && $stmt->cond->name->toLowerString() === 'class'
            ) {
                // do nothing
            } elseif ($is_match_on_a_bool) {
                // do nothing
            } else {
                $switch_var_id = '$__tmp_switch__' . (int) $stmt->cond->getAttribute('startFilePos');

                $condition_type = $statements_analyzer->node_data->getType($stmt->cond) ?? Type::getMixed();

                $context->vars_in_scope[$switch_var_id] = $condition_type;

                $match_condition = new VirtualVariable(
                    substr($switch_var_id, 1),
                    $stmt->cond->getAttributes(),
                );

                // `match (empty($a)) { true => ..., false => ... }`: each arm asserts what the condition tests
                if ($condition_type->isBool()) {
                    AssignmentAnalyzer::addClausesOfBoolCondition(
                        $statements_analyzer,
                        $context,
                        $switch_var_id,
                        spl_object_id($match_condition),
                        $stmt->cond,
                    );
                }
            }
        }

        $arms = [];
        $last_arm = null;

        foreach ($stmt->arms as $arm) {
            if ($arm->conds === null) {
                $last_arm = $arm;
            } else {
                $arms[] = $arm;
            }
        }

        $arms = array_reverse($arms);
        $last_arm ??= array_shift($arms);

        if (!$last_arm) {
            IssueBuffer::maybeAdd(
                new UnhandledMatchCondition(
                    'This match expression does not match anything',
                    new CodeLocation($statements_analyzer, $match_condition),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return false;
        }

        if ($last_arm->conds === null || $last_arm->conds === []) {
            $ternary = $last_arm->body;
        } else {
            $ternary = new VirtualTernary(
                self::getArmCondition($last_arm->conds, $match_condition, $last_arm->getAttributes()),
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
                self::getArmCondition($arm->conds, $match_condition, $arm->getAttributes()),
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
        $vars_in_scope_before_arms = $context->vars_in_scope;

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

        if (!$is_match_on_a_bool) {
            foreach ($stmt->arms as $arm) {
                self::checkRepeatedValues($statements_analyzer, $arm->conds ?? [], $subject_type_before_arms);
            }
        } elseif ($last_arm->conds !== null
            && $last_arm->conds !== []
            && $stmt->cond->name->toLowerString() === 'true'
        ) {
            self::checkConditionsAreExhaustive($statements_analyzer, $stmt, $context, $vars_in_scope_before_arms);
        }

        if ($switch_var_id && $last_arm->conds !== null && $last_arm->conds !== []) {
            $codebase = $statements_analyzer->codebase;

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
                $all_match_condition = self::getConditionOfAllArms(
                    $all_conds,
                    $match_condition,
                    $match_condition->getAttributes(),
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

                // a subject that is not a variable (`$a->b`, `f($a)`) is not in the scope
                $subject_type = $subject_type_before_arms ?? $statements_analyzer->node_data->getType($stmt->cond);

                if ($subject_type) {
                    $vars_in_scope_before_arms[$switch_var_id] = self::replaceTemplatesWithTheirBounds($subject_type);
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

                $unhandled_type = $vars_in_scope_reconciled[$switch_var_id] ?? null;

                // a mixed subject is left to the Mixed* issues
                if ($unhandled_type !== null && !$unhandled_type->isNever() && !$unhandled_type->isMixed()) {
                    // a value of these types is one the arms could list
                    $unhandled_values = array_any(
                        $unhandled_type->getAtomicTypes(),
                        static fn(Atomic $type): bool => $type instanceof TLiteralInt
                            || $type instanceof TLiteralString
                            || $type instanceof TLiteralFloat
                            || $type instanceof TEnumCase
                            || $type instanceof TTrue
                            || $type instanceof TFalse
                            || $type instanceof TNull,
                    );

                    IssueBuffer::maybeAdd(
                        $unhandled_values
                            ? new UnhandledMatchCondition(
                                'This match expression is not exhaustive - consider values '
                                    . $unhandled_type->getId(),
                                new CodeLocation($statements_analyzer, $match_condition),
                            )
                            : new PossiblyUnhandledMatchCondition(
                                'This match expression may not be exhaustive - consider values '
                                    . $unhandled_type->getId(),
                                new CodeLocation($statements_analyzer, $match_condition),
                            ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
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

        $statements_analyzer->node_data->setType($stmt, $stmt_expr_type ?? Type::getMixed());

        $context->inside_call = $was_inside_call;

        return true;
    }

    /**
     * The type with each template replaced by its bound: the arms exclude the values of the bound, not of the template
     *
     * @psalm-pure
     */
    private static function replaceTemplatesWithTheirBounds(Union $type): Union
    {
        if (!$type->hasTemplate()) {
            return $type;
        }

        $atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                foreach (self::replaceTemplatesWithTheirBounds($atomic_type->as)->getAtomicTypes() as $bound_type) {
                    $atomic_types[] = $bound_type;
                }
            } else {
                $atomic_types[] = $atomic_type;
            }
        }

        return new Union($atomic_types);
    }

    /**
     * Reports a `match (true)` without a default arm unless no value of the variables its conditions test can fail
     * them all
     *
     * @param array<string, Union> $vars_in_scope_before_arms
     */
    private static function checkConditionsAreExhaustive(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Match_ $stmt,
        Context $context,
        array $vars_in_scope_before_arms,
    ): void {
        $none_of_the_conditions = null;

        foreach ($stmt->arms as $arm) {
            foreach ($arm->conds ?? [] as $cond) {
                $none_of_the_conditions = $none_of_the_conditions
                    ? new VirtualBooleanOr($none_of_the_conditions, $cond, $cond->getAttributes())
                    : $cond;
            }
        }

        if ($none_of_the_conditions === null) {
            return;
        }

        $none_of_the_conditions = new VirtualBooleanNot($none_of_the_conditions, $stmt->cond->getAttributes());
        $codebase = $statements_analyzer->codebase;

        $clauses = FormulaGenerator::getFormula(
            spl_object_id($none_of_the_conditions),
            spl_object_id($none_of_the_conditions),
            $none_of_the_conditions,
            $context->self,
            $statements_analyzer,
            $codebase,
            false,
            false,
        );

        $simplified_clauses = Algebra::simplifyCNF($clauses);

        // the conditions contradict each other's negation: one of them always holds
        if (array_any($simplified_clauses, static fn(Clause $clause): bool => $clause->possibilities === [])) {
            return;
        }

        $reconcilable_types = Algebra::getTruthsFromFormula($simplified_clauses);

        // nothing is known of what the conditions test
        if ($reconcilable_types === []) {
            return;
        }

        $changed_var_ids = [];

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

        foreach ($reconcilable_types as $var_id => $_) {
            if (isset($vars_in_scope_reconciled[$var_id])
                && ($vars_in_scope_reconciled[$var_id]->isNever() || $vars_in_scope_reconciled[$var_id]->isMixed())
            ) {
                return;
            }
        }

        IssueBuffer::maybeAdd(
            new PossiblyUnhandledMatchCondition(
                'This match expression may not be exhaustive - all its conditions may be false',
                new CodeLocation($statements_analyzer, $stmt->cond),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Reports the values an arm lists twice, unless the type of the subject can exclude the value: the analysis of the
     * second comparison reported it as impossible then
     *
     * @param array<PhpParser\Node\Expr> $conds
     */
    private static function checkRepeatedValues(
        StatementsAnalyzer $statements_analyzer,
        array $conds,
        ?Union $subject_type,
    ): void {
        $values = [];

        foreach ($conds as $cond) {
            $cond_type = $statements_analyzer->node_data->getType($cond);

            if (!$cond_type?->isSingleAtomic() || $cond_type->from_docblock) {
                continue;
            }

            $value = $cond_type->getSingleAtomic();

            if (!$value instanceof TLiteralInt
                && !$value instanceof TLiteralString
                && !$value instanceof TLiteralFloat
                && !$value instanceof TEnumCase
                && !$value instanceof TNull
                && !$value instanceof TTrue
                && !$value instanceof TFalse
            ) {
                continue;
            }

            $key = $value->getKey();

            if (!isset($values[$key])) {
                $values[$key] = true;
                continue;
            }

            if ($subject_type) {
                $other_values = AssertionReconciler::reconcile(
                    new IsNotIdentical($value),
                    $subject_type,
                    null,
                    $statements_analyzer,
                    false,
                    [],
                );

                if ($other_values->isNever()
                    || !UnionTypeComparator::canExpressionTypesBeIdentical(
                        $statements_analyzer->codebase,
                        $other_values,
                        $cond_type,
                    )
                ) {
                    continue;
                }
            }

            IssueBuffer::maybeAdd(
                new ParadoxicalCondition(
                    $value->getId() . ' is already one of the values of this match arm',
                    new CodeLocation($statements_analyzer, $cond),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * An `||` chain, where each condition keeps its own location and clause key, and narrows what it tests whatever the
     * subject is: `in_array()` narrows only its needle
     *
     * @param non-empty-list<PhpParser\Node\Expr> $conds
     * @param array<string, mixed> $attributes
     */
    private static function getArmCondition(
        array $conds,
        PhpParser\Node\Expr $match_condition,
        array $attributes,
    ): PhpParser\Node\Expr {
        $middle = intdiv(count($conds), 2);
        $left = array_slice($conds, 0, $middle);
        $right = array_slice($conds, $middle);

        // each condition of a chain excludes the values of all those before it: halves keep a long one from taking
        // quadratically many exclusions
        if ($middle > 4 && $left !== [] && $right !== []) {
            return new VirtualBooleanOr(
                self::getArmCondition($left, $match_condition, $attributes),
                self::getArmCondition($right, $match_condition, $attributes),
                $attributes,
            );
        }

        $conditional = null;

        foreach ($conds as $cond) {
            $cond_identical = new VirtualIdentical($match_condition, $cond, $cond->getAttributes());

            $conditional = $conditional
                ? new VirtualBooleanOr($conditional, $cond_identical, $attributes)
                : $cond_identical;
        }

        return $conditional;
    }

    /**
     * @param non-empty-list<PhpParser\Node\Expr> $conds
     * @param array<string, mixed> $attributes
     */
    private static function getConditionOfAllArms(
        array $conds,
        PhpParser\Node\Expr $match_condition,
        array $attributes,
    ): PhpParser\Node\Expr {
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
}
