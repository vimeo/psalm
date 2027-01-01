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
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\AtomicKind;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Issue\ParadoxicalCondition;
use Psalm\Issue\UnhandledMatchCondition;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualBooleanOr;
use Psalm\Node\Expr\BinaryOp\VirtualIdentical;
use Psalm\Node\Expr\BinaryOp\VirtualNotIdentical;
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
use Psalm\Storage\Assertion\IsType;
use Psalm\Type;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_map;
use function array_reverse;
use function array_slice;
use function count;
use function intdiv;
use function spl_object_id;
use function str_starts_with;
use function substr;

/**
 * @internal
 */
final class MatchAnalyzer
{
    /**
     * On an arm of a `match (true)`, the properties that the evaluation of the arm and of those after it forgot, by id
     */
    public const FORGOTTEN_FROM_ARM = 'forgottenFromArm';

    /**
     * On the body of the default arm of a match, the id of the variable holding its subject
     */
    public const DEFAULT_OF_SUBJECT = 'defaultOfSubject';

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
        $is_match_on_a_bool = AssertionFinder::isBoolLiteral($stmt->cond);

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
            if ($arm->conds !== null && $arm->conds !== []) {
                $arms[] = [$arm->conds, $arm];
                $all_conds = [...$all_conds, ...$arm->conds];
            } else {
                $ternary = $arm->body;
            }
        }

        $has_default = $ternary !== null;

        // a default that runs for no value of the subject throws nothing, as the default of a switch
        if ($ternary !== null && $switch_var_id !== null) {
            $ternary->setAttribute(self::DEFAULT_OF_SUBJECT, $switch_var_id);
        }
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

        $arm_ternaries = [];

        foreach (array_reverse($arms) as [$conds, $arm]) {
            $ternary = new VirtualTernary(
                self::getArmCondition($conds, $match_condition, $arm->getAttributes()),
                $arm->body,
                $ternary,
                $arm->getAttributes(),
            );
            $arm_ternaries[] = [$arm, $ternary];
        }

        $suppressed_issues = $statements_analyzer->getSuppressedIssues();

        if (!isset($suppressed_issues['RedundantCondition'])) {
            $statements_analyzer->addSuppressedIssues(['RedundantCondition']);
        }

        if (!isset($suppressed_issues['RedundantConditionGivenDocblockType'])) {
            $statements_analyzer->addSuppressedIssues(['RedundantConditionGivenDocblockType']);
        }

        // the arms narrow the subject for what follows the match, but its exhaustiveness is judged on the type it had
        $subject_type_before_arms = $switch_var_id !== null && !$match_condition instanceof VirtualFuncCall
            ? $context->vars_in_scope[$switch_var_id] ?? null
            : null;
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

        if ($is_match_on_a_bool) {
            $node_data = $statements_analyzer->node_data;

            foreach ($arm_ternaries as [$arm, $arm_ternary]) {
                $arm->setAttribute(self::FORGOTTEN_FROM_ARM, $node_data->getVarIdsWrittenByCall($arm_ternary));
                self::recordPropertiesForgottenByConditions($node_data, $arm_ternary->cond);
            }
        } else {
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

        // nothing reads the temporary variable after the match
        if ($switch_var_id !== null && str_starts_with($switch_var_id, '$__tmp_switch__')) {
            $context->clauses = Context::filterClauses($switch_var_id, $context->clauses);
        }

        $stmt_expr_type = $statements_analyzer->node_data->getType($ternary);

        $statements_analyzer->node_data->setType($stmt, $stmt_expr_type ?? Type::getMixed());

        $context->inside_call = $was_inside_call;

        return true;
    }

    /**
     * The formula of a `match (true)` reads the conditions of its arms, not the comparisons made here to analyse them:
     * gives each condition after an `||` the properties its evaluation forgot (see
     * AndAnalyzer::recordPropertiesForgottenBy())
     */
    private static function recordPropertiesForgottenByConditions(
        NodeDataProvider $node_data,
        PhpParser\Node\Expr $node,
    ): void {
        if ($node instanceof VirtualBooleanOr) {
            self::recordPropertiesForgottenByConditions($node_data, $node->left);
            self::recordPropertiesForgottenByConditions($node_data, $node->right);

            $first_right_cond = $node->right;

            while ($first_right_cond instanceof VirtualBooleanOr) {
                $first_right_cond = $first_right_cond->left;
            }

            if ($first_right_cond instanceof VirtualIdentical) {
                $node_data->setVarIdsWrittenByCall(
                    $first_right_cond->right,
                    $node_data->getVarIdsWrittenByCall($node->right),
                );
            }
        }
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
        $attributes = $match_condition->getAttributes();

        // an array of more values than the config allows is not a shape, and `in_array()` over it
        // says nothing of the values left out by its negation
        if (count($all_conds) > $codebase->config->max_shaped_array_size) {
            Perf\Collector::cap('match.chain');

            // analysed as a whole, each `||` of the chain would narrow the subject by every value before it
            $analyzed_conditions = array_map(
                static fn(PhpParser\Node\Expr $cond): PhpParser\Node\Expr =>
                    new VirtualIdentical($match_condition, $cond, $attributes),
                $all_conds,
            );
            $all_match_condition = self::joinWithOr($analyzed_conditions, $attributes);
        } else {
            $all_match_condition = self::getConditionOfAllArms($all_conds, $match_condition, $attributes);
            $analyzed_conditions = [$all_match_condition];
        }

        // every condition was checked in its arm already, with what the arms before it leave
        IssueBuffer::startRecording();

        foreach ($analyzed_conditions as $analyzed_condition) {
            ExpressionAnalyzer::analyze($statements_analyzer, $analyzed_condition, $context);
        }

        IssueBuffer::clearRecordingLevel();
        IssueBuffer::stopRecording();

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
        if ($reconcilable_types !== []) {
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

            if ($unhandled_type !== null
                && self::isUnhandledTypeReported($statements_analyzer, $unhandled_type, $all_conds)
            ) {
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
     * else is left, and when no arm may match them through a value that is not known (`$a => 1, !$a => 2`)
     *
     * @param non-empty-list<PhpParser\Node\Expr> $all_conds
     * @psalm-capabilities read-props
     */
    private static function isUnhandledTypeReported(
        StatementsAnalyzer $statements_analyzer,
        Union $type,
        array $all_conds,
    ): bool {
        $only_null_or_bool = !$type->isUnionEmpty()
            && array_all($all_conds, static function (PhpParser\Node\Expr $cond) use ($statements_analyzer): bool {
                $cond_type = $statements_analyzer->node_data->getType($cond);

                return $cond_type !== null
                    && $cond_type->isSingleAtomic()
                    && AtomicKind::isSingleValue($cond_type->getSingleAtomic());
            });

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNull) {
                $only_null_or_bool = $only_null_or_bool && !$type->hasFlag(Union::IGNORE_NULLABLE_ISSUES);
            } elseif ($atomic_type instanceof TBool) {
                $only_null_or_bool = $only_null_or_bool
                    && !($atomic_type instanceof TFalse && $type->hasFlag(Union::IGNORE_FALSABLE_ISSUES));
            } elseif (AtomicKind::isSingleValue($atomic_type)) {
                return true;
            } else {
                $only_null_or_bool = false;
            }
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
            && $statements_analyzer->codebase->functions->getCalledFunctionAmong(
                $cond->name,
                $statements_analyzer,
                ['get_class', 'gettype', 'get_debug_type', 'count', 'sizeof'],
            ) !== null
            && !$cond->isPartialFunctionApplication()
            && $cond->getArgs()
            && !array_any(
                array_slice($cond->getArgs(), 1),
                static fn(PhpParser\Node\Arg $arg): bool =>
                    self::isWriting($statements_analyzer, $arg->value, $context),
            )
        ) {
            $args = $cond->getArgs();
            $first_arg = $args[0];

            [$variable, $var_id] = self::getVariableHoldingValue($statements_analyzer, $first_arg->value, $context)
                ?? self::keepInTemporaryVariable($statements_analyzer, $first_arg->value, $context);

            $args[0] = new VirtualArg(
                $variable,
                false,
                $first_arg->unpack,
                $first_arg->getAttributes(),
                $first_arg->name,
            );

            return [new VirtualFuncCall($cond->name, $args, $cond->getAttributes()), $var_id];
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
        $var_id = ExpressionIdentifier::getExtendedVarId($variable, $context->self, $statements_analyzer);

        if ($var_id === null || self::isWriting($statements_analyzer, $variable, $context)) {
            return null;
        }

        // an offset of an object or a magic property may not read what was assigned to it
        if ($variable !== $expr
            && !$variable instanceof PhpParser\Node\Expr\Variable
            && ($context->vars_in_scope[$var_id] ?? null)?->getId()
                !== $statements_analyzer->node_data->getType($expr)?->getId()
        ) {
            return null;
        }

        return [$variable, $var_id];
    }

    /**
     * Whether evaluating the expression again could give something else, as it writes a variable (`$a[$i++]`)
     */
    private static function isWriting(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $context,
    ): bool {
        return FormulaGenerator::getAssignedVarIds(
            $expr,
            $context->self,
            $statements_analyzer->node_data,
        ) !== [];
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

        if (AssertionFinder::getReceiversOfNullsafeLinks(FormulaGenerator::getChainWithItsValue($expr)) !== []) {
            self::addClausesOfNullsafeChain($statements_analyzer, $context, $var_id, $expr);
        }

        return [new VirtualVariable(substr($var_id, 1), $expr->getAttributes()), $var_id];
    }

    /**
     * Ties the temporary variable to the nullsafe chain it holds: where it is not null, `$a?->b !== null` holds
     */
    private static function addClausesOfNullsafeChain(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_id,
        PhpParser\Node\Expr $chain,
    ): void {
        $attributes = $chain->getAttributes();
        $object_id = spl_object_id($chain);
        $null = new IsType(new TNull());

        $not_null_clauses = FormulaGenerator::getFormula(
            $object_id,
            $object_id,
            new VirtualNotIdentical(
                $chain,
                new VirtualConstFetch(new VirtualFullyQualified(['null']), $attributes),
                $attributes,
            ),
            $context->self,
            $statements_analyzer,
        );

        $clauses = Algebra::combineOredClauses(
            [new Clause([$var_id => [(string) $null => $null]], $object_id, $object_id)],
            $not_null_clauses,
            $object_id,
        );

        $context->clauses = [
            ...$context->clauses,
            // a link of the chain may write a receiver that was read before it: `$a?->b($a)`, by reference
            ...FormulaGenerator::withoutClausesOfVarsAssignedIn(
                $clauses,
                $chain,
                $context->self,
                $statements_analyzer->node_data,
            ),
        ];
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

            if (!$cond_type?->isSingleAtomic() || $cond_type->hasFlag(Union::FROM_DOCBLOCK)) {
                continue;
            }

            $value = $cond_type->getSingleAtomic();

            if (!AtomicKind::isSingleValue($value)) {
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

        return self::joinWithOr(
            array_map(
                static fn(PhpParser\Node\Expr $cond): PhpParser\Node\Expr =>
                    new VirtualIdentical($match_condition, $cond, $cond->getAttributes()),
                $conds,
            ),
            $attributes,
        );
    }

    /**
     * @param non-empty-list<PhpParser\Node\Expr> $conditions
     * @param array<string, mixed> $attributes
     */
    private static function joinWithOr(array $conditions, array $attributes): PhpParser\Node\Expr
    {
        $joined = $conditions[0];

        foreach (array_slice($conditions, 1) as $condition) {
            $joined = new VirtualBooleanOr($joined, $condition, $attributes);
        }

        return $joined;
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
