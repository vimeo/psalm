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
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Issue\ParadoxicalCondition;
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
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_filter;
use function array_map;
use function array_reverse;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function intdiv;
use function spl_object_id;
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

        // the conditions of `match (true)` and `match (false)` are assertions on their own
        $is_match_on_a_bool = $stmt->cond instanceof PhpParser\Node\Expr\ConstFetch
            && in_array($stmt->cond->name->toString(), ['true', 'false'], true);

        [$match_condition, $switch_var_id] = $is_match_on_a_bool
            ? [$stmt->cond, null]
            : self::getSubject($statements_analyzer, $stmt->cond, $context);

        if ($stmt->arms === []) {
            IssueBuffer::maybeAdd(
                new UnhandledMatchCondition(
                    'This match expression does not match anything',
                    new CodeLocation($statements_analyzer, $stmt->cond),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return false;
        }

        $arms = [];
        $all_conds = [];
        $ternary = null;

        foreach ($stmt->arms as $arm) {
            if ($arm->conds) {
                $arms[] = [$arm->conds, $arm];
                $all_conds = [...$all_conds, ...$arm->conds];
            } else {
                $ternary = $arm->body;
            }
        }

        $has_default = $ternary !== null;
        $ternary ??= new VirtualThrow(
            new VirtualNew(
                new VirtualFullyQualified(
                    'UnhandledMatchError',
                    $stmt->getAttributes(),
                ),
                [],
                $stmt->getAttributes(),
            ),
        );

        foreach (array_reverse($arms) as [$conds, $arm]) {
            $ternary = new VirtualTernary(
                self::getArmCondition($conds, $match_condition, $arm->getAttributes()),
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
        $context_before_arms = $switch_var_id !== null && !$has_default ? clone $context : null;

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
        }

        if ($switch_var_id !== null && $context_before_arms !== null && $all_conds !== []) {
            self::checkExhaustiveness(
                $statements_analyzer,
                $stmt,
                $match_condition,
                $switch_var_id,
                $all_conds,
                $context_before_arms,
            );
        }

        $stmt_expr_type = $statements_analyzer->node_data->getType($ternary);

        $statements_analyzer->node_data->setType($stmt, $stmt_expr_type ?? Type::getMixed());

        $context->inside_call = $was_inside_call;

        return true;
    }

    /**
     * Reports the values of the subject that no arm of a match without default handles
     *
     * @param non-empty-list<PhpParser\Node\Expr> $all_conds
     */
    private static function checkExhaustiveness(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Match_ $stmt,
        PhpParser\Node\Expr $match_condition,
        string $switch_var_id,
        array $all_conds,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;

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

        $suppressed_issues = $statements_analyzer->getSuppressedIssues();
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

            [$vars_in_scope_reconciled, $_] = Reconciler::reconcileKeyedTypes(
                $reconcilable_types,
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

            $unhandled_type = $vars_in_scope_reconciled[$switch_var_id] ?? null;

            if ($unhandled_type !== null && self::isUnhandledTypeReported($unhandled_type)) {
                IssueBuffer::maybeAdd(
                    new UnhandledMatchCondition(
                        'This match expression is not exhaustive - consider values ' . $unhandled_type->getId(),
                        new CodeLocation($statements_analyzer, $stmt->cond),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }
    }

    /**
     * A match can't list every value of an open type like `string`: null and booleans are only reported when nothing
     * else is left
     *
     * @psalm-mutation-free
     */
    private static function isUnhandledTypeReported(Union $type): bool
    {
        $only_null_or_bool = true;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (self::isLiteralValue($atomic_type)) {
                return true;
            }

            $only_null_or_bool = $only_null_or_bool
                && ($atomic_type instanceof TNull && !$type->ignore_nullable_issues
                    || $atomic_type instanceof TBool
                        && !($atomic_type instanceof TFalse && $type->ignore_falsable_issues));
        }

        return $only_null_or_bool;
    }

    /**
     * What the arms compare to their values, and the id of the variable they narrow: the condition is evaluated once,
     * so one that is not a mere read is replaced by the variable holding its value
     *
     * @return array{PhpParser\Node\Expr, string|null}
     */
    private static function getSubject(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $cond,
        Context $context,
    ): array {
        $subject = self::getVariableHoldingValue($statements_analyzer, $cond, $context);

        if ($subject !== null) {
            return $subject;
        }

        if ($cond instanceof PhpParser\Node\Expr\ClassConstFetch
            && $cond->name instanceof PhpParser\Node\Identifier
            && $cond->name->toLowerString() === 'class'
        ) {
            return [$cond, null];
        }

        if ($cond instanceof PhpParser\Node\Expr\FuncCall
            && $cond->name instanceof PhpParser\Node\Name
            && in_array(
                $cond->name->toLowerString(),
                ['get_class', 'gettype', 'get_debug_type', 'count', 'sizeof'],
                true,
            )
            && !$cond->isPartialFunctionApplication()
            && $cond->getArgs()
        ) {
            $args = $cond->getArgs();
            $first_arg = $args[0];

            $arg_subject = self::getVariableHoldingValue($statements_analyzer, $first_arg->value, $context);

            [$variable, $var_id] = $arg_subject
                ?? self::keepInTemporaryVariable($statements_analyzer, $first_arg->value, $context);

            $args[0] = new VirtualArg(
                $variable,
                false,
                $first_arg->unpack,
                $first_arg->getAttributes(),
                $first_arg->name,
            );

            return [new VirtualFuncCall($cond->name, $args, $cond->getAttributes()), $arg_subject ? null : $var_id];
        }

        $subject = self::keepInTemporaryVariable($statements_analyzer, $cond, $context);

        // `match (empty($a)) { true => ..., false => ... }`: each arm asserts what the condition tests
        if ($context->vars_in_scope[$subject[1]]->isBool()) {
            AssignmentAnalyzer::addClausesOfBoolCondition(
                $statements_analyzer,
                $context,
                $subject[1],
                spl_object_id($subject[0]),
                $cond,
            );
        }

        return $subject;
    }

    /**
     * @return array{PhpParser\Node\Expr, string}|null the variable and its id
     */
    private static function getVariableHoldingValue(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $context,
    ): ?array {
        $variable = ExpressionIdentifier::getVariableHoldingValue($expr);
        $var_id = ExpressionIdentifier::getExtendedVarId($variable, null, $statements_analyzer);

        // what an assignment to an offset of an object or to a magic property leaves there is not known
        if ($var_id === null || ($variable !== $expr && !isset($context->vars_in_scope[$var_id]))) {
            return null;
        }

        return [$variable, $var_id];
    }

    /**
     * @return array{VirtualVariable, string} the variable and its id
     */
    private static function keepInTemporaryVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $context,
    ): array {
        $var_id = '$__tmp_switch__' . (int) $expr->getAttribute('startFilePos');

        $context->vars_in_scope[$var_id] = $statements_analyzer->node_data->getType($expr) ?? Type::getMixed();

        return [new VirtualVariable(substr($var_id, 1), $expr->getAttributes()), $var_id];
    }

    /** @psalm-pure */
    private static function isLiteralValue(Atomic $type): bool
    {
        return $type instanceof TLiteralInt
            || $type instanceof TLiteralString
            || $type instanceof TLiteralFloat
            || $type instanceof TEnumCase;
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

            if (!self::isLiteralValue($value)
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
