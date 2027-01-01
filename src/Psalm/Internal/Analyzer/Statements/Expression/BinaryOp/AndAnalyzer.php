<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\BinaryOp;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\AlgebraAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\BranchWrites;
use Psalm\Internal\Analyzer\Statements\Block\IfConditionalAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfElse\IfAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\IfElseAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Node\Stmt\VirtualExpression;
use Psalm\Node\Stmt\VirtualIf;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Storage\Assertion\IsNotIsset;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_any;
use function array_diff;
use function array_diff_assoc;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function count;
use function implode;
use function in_array;
use function sort;
use function spl_object_id;
use function str_contains;
use function str_starts_with;

/**
 * @internal
 */
final class AndAnalyzer
{
    /**
     * The assertions of the left operand that the `&&` checked against the types before it, by variable
     */
    public const CHECKED_LEFT_ASSERTIONS = 'checkedLeftAssertions';

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
        Context $context,
        bool $from_stmt = false,
    ): bool {
        $statements_analyzer->node_data->forgetFormula($stmt);

        if ($from_stmt) {
            $fake_if_stmt = new VirtualIf(
                $stmt->left,
                [
                    'stmts' => [
                        new VirtualExpression(
                            $stmt->right,
                        ),
                    ],
                ],
                $stmt->getAttributes(),
            );

            return IfElseAnalyzer::analyze($statements_analyzer, $fake_if_stmt, $context) !== false;
        }

        $context->calculateClauseNegations();
        $pre_left_clauses = $context->clauses;

        $analysed_first_operand = $context->analysed_first_operand;
        $context->analysed_first_operand = null;
        $is_left_analysed = $analysed_first_operand !== null && $analysed_first_operand[0] === $stmt->left;

        if ($is_left_analysed) {
            $left_context = $analysed_first_operand[1];
        } else {
            $left_context = clone $context;
            $left_context->analysed_first_operand = $analysed_first_operand;
            $left_context->inside_logical_operand = true;
            $left_context->is_and_operand_of_and = self::isAnd($stmt->left);

            $left_context->cond_referenced_var_ids = [];
            $left_context->assigned_var_ids = [];

            /** @var list<string> $left_context->reconciled_expression_clauses */
            $left_context->reconciled_expression_clauses = [];
        }

        // the right side of `!($a || $b) && ...` is analysed from where the left one started: both operands ran
        $pre_left_context = IfConditionalAnalyzer::isWorthAnalyzingAgain($statements_analyzer, $stmt->left)
            ? clone $context
            : null;

        if (!$is_left_analysed
            && ExpressionAnalyzer::analyze($statements_analyzer, $stmt->left, $left_context) === false
        ) {
            return false;
        }

        $left_context->clauses = $left_context->getClausesForNextOperand(
            $context->clauses,
            $context->parent_remove_vars,
        );

        // a nested `&&` leaves what holds after it, without what it assigns where it is true
        $vars_assigned_in_left = self::getVarsAssignedInAnd($stmt->left, $left_context);

        IfConditionalAnalyzer::handleParadoxicalCondition($statements_analyzer, $stmt->left, $left_context);

        $codebase = $statements_analyzer->getCodebase();

        $left_cond_id = spl_object_id($stmt->left);

        $left_clauses = FormulaGenerator::getFormula(
            $left_cond_id,
            $left_cond_id,
            $stmt->left,
            $context->self,
            $statements_analyzer,
            $codebase,
        );

        foreach ($left_context->vars_in_scope as $var_id => $type) {
            if (isset($left_context->assigned_var_ids[$var_id])
                // the property of an isset() that asks whether it was set (see InstancePropertyFetchAnalyzer)
                || ($type->ignore_isset
                    && !isset($context->vars_in_scope[$var_id])
                    && str_contains($var_id, '->'))
            ) {
                $context->vars_in_scope[$var_id] = $type;
            }
        }

        // assigned one by one, which keeps the references between variables
        foreach ($vars_assigned_in_left as $var_id => $type) {
            $context->vars_in_scope[$var_id] = $type;
        }

        $context->vars_possibly_in_scope = [
            ...$context->vars_possibly_in_scope,
            ...$left_context->vars_possibly_in_scope,
        ];

        // the left side always runs, so the offsets it read are read after the expression too
        $context->null_array_offsets_read = $left_context->null_array_offsets_read;
        $context->released_references = $left_context->released_references;

        $left_referenced_var_ids = $left_context->cond_referenced_var_ids;
        $context->cond_referenced_var_ids = array_merge($context->cond_referenced_var_ids, $left_referenced_var_ids);

        $left_assigned_var_ids = [
            ...array_diff_key($left_context->assigned_var_ids, $context->assigned_var_ids),
            ...array_fill_keys(array_keys($vars_assigned_in_left), 0),
        ];

        // the left side always runs, so what its assignments made stale is stale after it too
        $left_removed_vars = array_diff_assoc($left_context->parent_remove_vars, $context->parent_remove_vars);
        $left_changed_var_ids = [...$left_assigned_var_ids, ...$left_removed_vars];

        $left_referenced_var_ids = self::removeAssignedVarIds($left_referenced_var_ids, $left_changed_var_ids);

        self::forgetWhatAssignmentsMadeStale($context, $left_context->vars_in_scope, $left_changed_var_ids);

        self::updateVarsPossiblyAssignedInLeft(
            $context,
            $left_context,
            array_diff_key($left_removed_vars, $vars_assigned_in_left),
        );

        $simplified_clauses = Algebra::simplifyCNF(self::withoutReconciledExpressionClauses(
            array_merge($left_context->clauses, $left_clauses),
            $left_context->reconciled_expression_clauses,
        ));

        $active_left_assertions = [];

        $left_type_assertions = Algebra::getTruthsFromFormula(
            $simplified_clauses,
            $left_cond_id,
            $left_referenced_var_ids,
            $active_left_assertions,
        );

        $changed_var_ids = [];

        $right_context = self::getRightContext(
            $context,
            $left_context,
            $vars_assigned_in_left,
            $left_type_assertions !== [],
        );

        if ($pre_left_context !== null) {
            self::addVarsAssignedWhereLeftHolds($statements_analyzer, $stmt->left, $pre_left_context, $right_context);
        }

        if ($left_type_assertions !== []) {
            $types_before_left = $right_context->vars_in_scope;

            // while in an and, we allow scope to boil over to support
            // statements of the form if ($x && $x->foo())
            [$right_context->vars_in_scope, $right_context->references_in_scope] =
                Reconciler::reconcileKeyedTypes(
                    $left_type_assertions,
                    self::checkLeftAssertions(
                        $stmt,
                        $active_left_assertions,
                        $left_changed_var_ids,
                        $left_referenced_var_ids,
                    ),
                    $right_context->vars_in_scope,
                    $context->references_in_scope,
                    $changed_var_ids,
                    $left_referenced_var_ids,
                    $statements_analyzer,
                    $statements_analyzer->getTemplateTypeMap() ?: [],
                    $context->inside_loop,
                    new CodeLocation($statements_analyzer->getSource(), $stmt->left),
                    $context->inside_negation,
                );

            if ($changed_var_ids !== []) {
                IfAnalyzer::readAgainWhatDependsOnReconciledVars(
                    $statements_analyzer,
                    $right_context,
                    $changed_var_ids,
                    $types_before_left,
                    // what the left side asserts through a variable (`$set = isset($a[$k]); $set && ...`) is as set
                    // as what it reads
                    $left_referenced_var_ids + array_fill_keys(array_keys($left_type_assertions), true),
                    $left_type_assertions,
                );
            }
        }

        $right_context->inside_logical_operand = true;
        $right_context->is_and_operand_of_and = self::isAnd($stmt->right);
        self::guardClassesOfRight($statements_analyzer, $stmt->left, $context, $right_context);

        $partitioned_clauses = AlgebraAnalyzer::removeReconciledClauses(
            [...$left_context->clauses, ...$left_clauses],
            $changed_var_ids,
            $right_context->vars_in_scope,
            $statements_analyzer,
        );

        $right_context->clauses = $partitioned_clauses[0];

        $pre_right_assigned_var_ids = $right_context->assigned_var_ids;
        $pre_right_remove_vars = $right_context->parent_remove_vars;
        $pre_right_vars_in_scope = $right_context->vars_in_scope;
        $pre_right_phantom_files = $right_context->phantom_files;

        if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->right, $right_context) === false) {
            return false;
        }

        $context->mergeExceptions($left_context);
        $context->mergeExceptions($right_context);

        IfConditionalAnalyzer::handleParadoxicalCondition($statements_analyzer, $stmt->right, $right_context);

        $right_removed_vars = array_diff_assoc($right_context->parent_remove_vars, $pre_right_remove_vars);

        $right_forgotten_properties = self::recordPropertiesForgottenBy(
            $statements_analyzer,
            $stmt->right,
            $right_context,
            $pre_right_vars_in_scope,
            $pre_right_remove_vars,
        );

        $context->intersectNullArrayOffsets($right_context);
        $context->intersectReleasedReferences($right_context);
        $context->removeClausesOfVarsChangedIn($left_context);

        // what the assignments of the left side say of their variables holds whatever the result
        if ($left_context->assigned_var_ids) {
            foreach ($left_context->clauses as $clause) {
                if (!in_array($clause, $pre_left_clauses, true)
                    && !array_any(
                        array_keys($right_removed_vars),
                        static fn(string $var_id): bool => Context::filterClauses($var_id, [$clause]) === [],
                    )
                ) {
                    $context->clauses[] = $clause;
                }
            }
        }

        // what a right side that never returns changes is never seen after the expression
        if (!$right_context->has_returned) {
            $context->removeClausesOfVarsChangedIn($right_context);
        }

        $context->cond_referenced_var_ids = array_merge(
            $right_context->cond_referenced_var_ids,
            $left_context->cond_referenced_var_ids,
        );

        $context->vars_possibly_in_scope = array_merge(
            $right_context->vars_possibly_in_scope,
            $left_context->vars_possibly_in_scope,
        );

        self::forgetOutdatedPhantomFiles($left_context, $right_context, $pre_right_phantom_files, [
            ...array_filter(
                array_diff_assoc($right_context->assigned_var_ids, $pre_right_assigned_var_ids),
                // an argument converted to the type of its parameter
                static fn(int $offset): bool => $offset !== 0,
            ),
            ...$right_forgotten_properties,
        ]);

        if ($context->inside_logical_operand) {
            // an enclosing `&&` leaves out those that don't hold (see GuardedClasses)
            $context->phantom_classes += $right_context->phantom_classes;
        }

        if ($context->inside_conditional) {
            self::mergeSymbolAndFileChecks($context, $right_context);
        } elseif ($context->is_and_operand_of_and) {
            self::passChecksToEnclosingAnd($stmt, $context, $left_context, $right_context);
        }

        if ($context->inside_conditional) {
            $context->assigned_var_ids = array_merge(
                $left_context->assigned_var_ids,
                $right_context->assigned_var_ids,
            );
        }

        if ($context->if_body_context && !$context->inside_negation) {
            // the body context gets them instead
            $context->vars_assigned_in_and = [];
            $context->vars_assigned_always_in_and = [];
            $context->vars_in_scope = $right_context->vars_in_scope;

            self::updateIfBodyContext(
                $statements_analyzer,
                $context->if_body_context,
                $context,
                $right_context,
                $left_assigned_var_ids,
                $left_changed_var_ids,
                $pre_right_assigned_var_ids,
                $right_removed_vars,
                $changed_var_ids,
                [...$left_context->clauses, ...$left_clauses],
                $partitioned_clauses[1],
                $simplified_clauses,
            );
        } else {
            $vars_assigned_in_right = self::getVarsAssignedInAnd($stmt->right, $right_context);

            $context->vars_in_scope = $left_context->vars_in_scope;

            // the right operand is skipped when the left one is false
            $context->mergeChangesOfPossiblySkippedBranch($right_context, $pre_right_remove_vars, $codebase);

            // an enclosing `&&` gives its right operand what both sides assign, as the right side leaves it (which
            // may change it without assigning it, or forget it, like the keys of an array it reassigned)
            $context->vars_assigned_in_and = [
                ...array_intersect_key(
                    $right_context->vars_in_scope,
                    $vars_assigned_in_left
                        + $left_context->assigned_var_ids
                        + array_diff_assoc($right_context->assigned_var_ids, $pre_right_assigned_var_ids),
                ),
                ...$vars_assigned_in_right,
            ];

            $context->vars_assigned_always_in_and = self::getVarsAssignedAlwaysInAnd($stmt->left, $left_context);
        }

        return true;
    }

    /**
     * What the left side only assigns on some paths (in an arm of a ternary) may have changed too
     *
     * @param array<string, mixed> $possibly_assigned_vars
     */
    private static function updateVarsPossiblyAssignedInLeft(
        Context $context,
        Context $left_context,
        array $possibly_assigned_vars,
    ): void {
        foreach ($possibly_assigned_vars as $var_id => $_) {
            if (isset($context->vars_in_scope[$var_id], $left_context->vars_in_scope[$var_id])) {
                $context->vars_in_scope[$var_id] = $left_context->vars_in_scope[$var_id];
            }
        }
    }

    /**
     * @param array<string, Union> $vars_assigned_in_left
     */
    private static function getRightContext(
        Context $context,
        Context $left_context,
        array $vars_assigned_in_left,
        bool $left_asserts_types,
    ): Context {
        if ($left_asserts_types) {
            $right_context = clone $context;
            // what the left side guards (function_exists(), class_exists(), defined()...) holds for the right one
            self::mergeSymbolAndFileChecks($right_context, $left_context);

            return $right_context;
        }

        $right_context = clone $left_context;

        foreach ($vars_assigned_in_left as $var_id => $type) {
            $right_context->vars_in_scope[$var_id] = $type;
        }

        return $right_context;
    }

    /**
     * @param list<Clause> $clauses
     * @param array<string|int> $reconciled_expression_clauses their hashes
     * @return list<Clause>
     * @psalm-pure
     */
    private static function withoutReconciledExpressionClauses(
        array $clauses,
        array $reconciled_expression_clauses,
    ): array {
        if ($reconciled_expression_clauses === []) {
            return $clauses;
        }

        $clauses = array_values(
            array_filter(
                $clauses,
                static fn(Clause $c): bool => !in_array($c->hash, $reconciled_expression_clauses, true),
            ),
        );

        return count($clauses) === 1 && $clauses[0]->wedge && !$clauses[0]->possibilities ? [] : $clauses;
    }

    private static function addVarsAssignedWhereLeftHolds(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $left,
        Context $pre_left_context,
        Context $right_context,
    ): void {
        $assigned_var_ids = FormulaGenerator::getAssignedVarIds(
            $left,
            $right_context->self,
            $statements_analyzer->node_data,
        );

        IfAnalyzer::addConditionallyAssignedVarsToContext(
            $statements_analyzer,
            $left,
            $pre_left_context,
            $right_context,
            array_fill_keys(array_keys($assigned_var_ids), 1),
            true,
            true,
        );
    }

    /**
     * The classes the right side is only reached for when they exist, and those of checks on the left whose result
     * GuardedClasses doesn't follow (`(bool) class_exists(A::class)`), which every check adds
     */
    private static function guardClassesOfRight(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $left,
        Context $context,
        Context $right_context,
    ): void {
        $right_context->phantom_classes = [
            ...$context->phantom_classes,
            ...GuardedClasses::notCheckedIn(
                $statements_analyzer,
                array_diff_key($right_context->phantom_classes, $context->phantom_classes),
                $left,
            ),
            ...GuardedClasses::unknownWhenResult($statements_analyzer, $left, true),
        ];
    }

    /**
     * The file checked before the right operand may not be the one that a variable it writes names now
     *
     * @param array<string, bool> $pre_right_phantom_files
     * @param array<string, int|true> $written_var_ids
     */
    private static function forgetOutdatedPhantomFiles(
        Context $left_context,
        Context $right_context,
        array $pre_right_phantom_files,
        array $written_var_ids,
    ): void {
        $outdated_phantom_files = array_diff_key(
            $pre_right_phantom_files,
            self::removeAssignedVarIds($pre_right_phantom_files, $written_var_ids),
        );

        foreach ([$left_context, $right_context] as $operand_context) {
            $operand_context->phantom_files = array_diff_key(
                $operand_context->phantom_files,
                $outdated_phantom_files,
            );
        }
    }

    /**
     * Records the properties whose narrowed type the calls of a right operand or of a branch of a ternary, analysed in
     * $context, made Psalm forget: what the left operand or the condition tested of them is about their old value (see
     * FormulaGenerator::combineAndedClauses())
     *
     * @param array<string, Union> $pre_vars_in_scope
     * @param array<string, int> $pre_remove_vars
     * @return array<string, true>
     */
    public static function recordPropertiesForgottenBy(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $context,
        array $pre_vars_in_scope,
        array $pre_remove_vars,
    ): array {
        $forgotten = [];

        foreach (array_diff_assoc($context->parent_remove_vars, $pre_remove_vars) as $var_id => $_) {
            // a property still holding the object a call only changed keeps its type
            if (isset($pre_vars_in_scope[$var_id])
                && ($context->vars_in_scope[$var_id] ?? null) !== $pre_vars_in_scope[$var_id]
                && (str_contains($var_id, '->') || str_contains($var_id, '::'))
            ) {
                $forgotten[$var_id] = true;
            }
        }

        $statements_analyzer->node_data->setVarIdsWrittenByCall($expr, $forgotten);

        return $forgotten;
    }

    /**
     * Gives the right operand of the enclosing `&&` what the operands check, except those that may hold where their
     * check fails (`!function_exists('f')`, `defined('A') === false`)
     */
    private static function passChecksToEnclosingAnd(
        PhpParser\Node\Expr\BinaryOp $stmt,
        Context $context,
        Context $left_context,
        Context $right_context,
    ): void {
        $left_holds = self::holdsOnlyWithItsChecks($stmt->left);

        if (!self::holdsOnlyWithItsChecks($stmt->right)) {
            if ($left_holds) {
                self::mergeSymbolAndFileChecks($context, $left_context);
            }

            return;
        }

        if (!$left_holds) {
            $right_context->phantom_functions = array_diff_key(
                $right_context->phantom_functions,
                $left_context->phantom_functions,
            );
            $right_context->phantom_files = array_diff_key(
                $right_context->phantom_files,
                $left_context->phantom_files,
            );
            $right_context->constants = array_diff_key($right_context->constants, $left_context->constants);
        }

        self::mergeSymbolAndFileChecks($context, $right_context);
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function holdsOnlyWithItsChecks(PhpParser\Node\Expr $operand): bool
    {
        if ($operand instanceof PhpParser\Node\Expr\ErrorSuppress) {
            $operand = $operand->expr;
        }

        return $operand instanceof PhpParser\Node\Expr\FuncCall || self::isAnd($operand);
    }

    /**
     * Adds what is known to exist where the operand holds, because it checked it (function_exists(), class_exists(),
     * defined(), file_exists()...)
     */
    private static function mergeSymbolAndFileChecks(Context $context, Context $operand_context): void
    {
        $context->updateChecks($operand_context);
        $context->phantom_classes += $operand_context->phantom_classes;
        $context->negated_phantom_classes += $operand_context->negated_phantom_classes;
        $context->phantom_functions += $operand_context->phantom_functions;
        // a negated check holds where the file is missing
        $context->phantom_files += array_diff_key(
            $operand_context->phantom_files,
            $operand_context->negated_phantom_files,
        );
    }

    /**
     * What the left operand of an `&&` assigns: it always runs, so this holds whenever the `&&` is evaluated, even in a
     * negation
     *
     * @return array<string, Union>
     * @psalm-capabilities read-props
     */
    private static function getVarsAssignedAlwaysInAnd(PhpParser\Node\Expr $left, Context $left_context): array
    {
        while ($left instanceof PhpParser\Node\Expr\BooleanNot) {
            $left = $left->expr;
        }

        if (self::isAnd($left)) {
            return $left_context->vars_assigned_always_in_and;
        }

        // the spread leaves the references between variables out
        return [...array_intersect_key($left_context->vars_in_scope, $left_context->assigned_var_ids)];
    }

    /**
     * What the `&&` an operand is (or is the negation of) assigns that holds where the operand is true: all of it,
     * but only what its left operand assigns for a negation, as the right operand may not have run
     *
     * @return array<string, Union>
     * @psalm-capabilities read-props
     */
    private static function getVarsAssignedInAnd(PhpParser\Node\Expr $operand, Context $operand_context): array
    {
        $negated = false;

        while ($operand instanceof PhpParser\Node\Expr\BooleanNot) {
            $operand = $operand->expr;
            $negated = !$negated;
        }

        if (!self::isAnd($operand)) {
            return [];
        }

        return $negated ? $operand_context->vars_assigned_always_in_and : $operand_context->vars_assigned_in_and;
    }

    /**
     * The operand of a chain of `&&` that is always evaluated, or the expression itself if it is not an `&&`
     *
     * @psalm-mutation-free
     */
    public static function getFirstOperand(PhpParser\Node\Expr $expr): PhpParser\Node\Expr
    {
        while (self::isAnd($expr)) {
            $expr = $expr->left;
        }

        return $expr;
    }

    /**
     * @psalm-assert-if-true PhpParser\Node\Expr\BinaryOp\BooleanAnd|PhpParser\Node\Expr\BinaryOp\LogicalAnd $expr
     * @psalm-pure
     */
    private static function isAnd(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd;
    }

    /**
     * Removes what an operand forgot because an assignment made it stale, an offset or property named by an assigned
     * variable (`$a[$k]` for `$k`, see Context::removeDescendents()), from a context the operand was not analysed in
     *
     * @param array<string, Union> $vars_in_scope_after the variables left after the operand
     * @param array<string, int> $assigned_var_ids
     */
    private static function forgetWhatAssignmentsMadeStale(
        Context $context,
        array $vars_in_scope_after,
        array $assigned_var_ids,
    ): void {
        foreach ($assigned_var_ids as $assigned_var_id => $stamp) {
            $context->forgetTypesMadeStale($assigned_var_id, $stamp);

            foreach ($context->vars_in_scope as $var_id => $_) {
                if (!isset($vars_in_scope_after[$var_id])
                    && ExpressionIdentifier::dependsOnVar($var_id, $assigned_var_id)
                ) {
                    $context->remove($var_id, false);
                }
            }
        }
    }

    /**
     * Drops the assigned variables and the keys nested in them, which the left side already narrowed.
     *
     * @template TValue
     * @param array<string, TValue> $referenced_var_ids
     * @param array<string, mixed> $assigned_var_ids
     * @return array<string, TValue>
     * @psalm-pure
     */
    public static function removeAssignedVarIds(array $referenced_var_ids, array $assigned_var_ids): array
    {
        foreach ($referenced_var_ids as $referenced_var_id => $_) {
            foreach ($assigned_var_ids as $assigned_var_id => $__) {
                if ($referenced_var_id === $assigned_var_id
                    || BranchWrites::isItemOf($referenced_var_id, $assigned_var_id)
                ) {
                    unset($referenced_var_ids[$referenced_var_id]);
                    break;
                }
            }
        }

        return $referenced_var_ids;
    }

    /**
     * The active assertions of a condition without the isset() of an item of a variable the condition assigns: the
     * type of the variable assumes the whole condition, so it can't show that the item was set before
     *
     * @param array<string, array<int, array<int, Assertion>>> $active_assertions
     * @param array<string, mixed> $assigned_var_ids
     * @return array<string, array<int, array<int, Assertion>>>
     * @psalm-pure
     */
    public static function removeIssetOfAssignedItems(array $active_assertions, array $assigned_var_ids): array
    {
        foreach ($active_assertions as $var_id => $orred_assertions_list) {
            if (!BranchWrites::isItemOfAny($var_id, $assigned_var_ids)) {
                continue;
            }

            foreach ($orred_assertions_list as $offset => $orred_assertions) {
                if (array_any(
                    $orred_assertions,
                    static fn(Assertion $assertion): bool => $assertion instanceof IsIsset
                        || $assertion instanceof IsNotIsset,
                )) {
                    unset($active_assertions[$var_id][$offset]);
                }
            }
        }

        return $active_assertions;
    }

    /**
     * The assertions of the left operand that the `&&` checks, without those an `&&` on the left reported already.
     * The pass of the whole condition (IfAnalyzer) leaves all of them to this `&&`.
     *
     * @param array<string, array<int, array<int, Assertion>>> $active_left_assertions
     * @param array<string, int> $left_changed_var_ids
     * @param array<string, bool> $left_referenced_var_ids
     * @return array<string, array<int, array<int, Assertion>>>
     */
    private static function checkLeftAssertions(
        PhpParser\Node\Expr\BinaryOp $stmt,
        array $active_left_assertions,
        array $left_changed_var_ids,
        array $left_referenced_var_ids,
    ): array {
        // the types of the variables the condition assigns already assume the part before it
        $checked_left_assertions = self::removeAssignedVarIds($active_left_assertions, $left_changed_var_ids);

        // the Reconciler reports only about the variables the operand references
        $stmt->setAttribute(
            self::CHECKED_LEFT_ASSERTIONS,
            array_intersect_key($checked_left_assertions, $left_referenced_var_ids),
        );

        return self::removeAssertionsCheckedByTheAnd($stmt->left, $checked_left_assertions);
    }

    /**
     * The active assertions of a condition without those of the left operand of its `&&`s that the `&&`s checked
     * already, at that operand. The pass of the condition, or of an outer `&&`, takes them from the `&&` this way once
     *
     * @param array<string, array<int, array<int, Assertion>>> $active_assertions
     * @return array<string, array<int, array<int, Assertion>>>
     */
    public static function removeAssertionsCheckedByTheAnd(PhpParser\Node\Expr $cond, array $active_assertions): array
    {
        if (!self::isAnd($cond)) {
            return $active_assertions;
        }

        /** @var array<string, array<int, array<int, Assertion>>> $checked_assertions */
        $checked_assertions = $cond->getAttribute(self::CHECKED_LEFT_ASSERTIONS, []);
        // read once, so that a later analysis of the node in which the `&&` checks nothing doesn't find it
        $cond->setAttribute(self::CHECKED_LEFT_ASSERTIONS, []);

        foreach ($checked_assertions as $var_id => $checked_orred_assertions) {
            $checked_ids = array_map(self::getOrredAssertionsId(...), $checked_orred_assertions);

            foreach ($active_assertions[$var_id] ?? [] as $offset => $orred_assertions) {
                if (in_array(self::getOrredAssertionsId($orred_assertions), $checked_ids, true)) {
                    unset($active_assertions[$var_id][$offset]);
                }
            }
        }

        // an `&&` on the right checked its left operand when it was reached
        return self::removeAssertionsCheckedByTheAnd($cond->right, $active_assertions);
    }

    /**
     * @param array<int, Assertion> $orred_assertions
     * @psalm-pure
     */
    private static function getOrredAssertionsId(array $orred_assertions): string
    {
        $ids = array_map(static fn(Assertion $assertion): string => (string) $assertion, $orred_assertions);
        sort($ids);

        return implode('|', $ids);
    }

    /**
     * Gives the context of the body of an if what both operands of its condition leave: the body runs where both held
     *
     * @param array<string, int> $left_assigned_var_ids
     * @param array<string, int> $left_changed_var_ids
     * @param array<string, int> $pre_right_assigned_var_ids
     * @param array<string, int> $right_removed_vars
     * @param array<string, bool> $changed_var_ids
     * @param list<Clause> $clauses_after_left
     * @param list<Clause> $reconciled_left_clauses
     * @param list<Clause> $simplified_clauses
     */
    private static function updateIfBodyContext(
        StatementsAnalyzer $statements_analyzer,
        Context $if_body_context,
        Context $context,
        Context $right_context,
        array $left_assigned_var_ids,
        array $left_changed_var_ids,
        array $pre_right_assigned_var_ids,
        array $right_removed_vars,
        array $changed_var_ids,
        array $clauses_after_left,
        array $reconciled_left_clauses,
        array $simplified_clauses,
    ): void {
        // offset 0 records what no assignment of the condition writes (an argument a call coerces to its
        // parameter type, a property the callee writes): the condition has no clause about its new value
        $right_assigned_var_ids = array_filter(
            array_diff_key($right_context->assigned_var_ids, $pre_right_assigned_var_ids),
            static fn(int $offset): bool => $offset !== 0,
        );

        self::forgetWhatAssignmentsMadeStale(
            $if_body_context,
            $context->vars_in_scope,
            [...$left_changed_var_ids, ...$right_assigned_var_ids, ...$right_removed_vars],
        );

        $deferred_placeholder_vars = self::getDeferredLoopPlaceholderVars(
            $context->inside_loop,
            $context->loop_scope->written_root_var_ids ?? [],
            $changed_var_ids,
            $if_body_context->vars_in_scope,
            $left_assigned_var_ids,
            $right_assigned_var_ids,
            $right_context->vars_in_scope,
        );

        $if_body_context->vars_in_scope = [
            ...$if_body_context->vars_in_scope,
            ...($deferred_placeholder_vars !== []
                ? array_diff_key($context->vars_in_scope, $deferred_placeholder_vars)
                : $context->vars_in_scope
            ),
        ];

        // the body runs where both sides ran
        $if_body_context->null_array_offsets_read = $right_context->null_array_offsets_read;
        $if_body_context->released_references = $right_context->released_references;

        $if_body_context->cond_referenced_var_ids = [
            ...$if_body_context->cond_referenced_var_ids,
            ...$context->cond_referenced_var_ids,
        ];

        $if_body_context->assigned_var_ids = [
            ...$if_body_context->assigned_var_ids,
            ...$context->assigned_var_ids,
        ];

        // clauses simplification derived from the reconciled ones (a nullsafe call's receiver) are applied too
        $reconciled_clauses = [
            ...$reconciled_left_clauses,
            ...AlgebraAnalyzer::removeReconciledClauses(
                $simplified_clauses,
                $changed_var_ids,
                $right_context->vars_in_scope,
                $statements_analyzer,
            )[1],
        ];

        if ($deferred_placeholder_vars !== []) {
            [$reconciled_clauses] = Context::removeReconciledClauses($reconciled_clauses, $deferred_placeholder_vars);
        }

        $reconciled_hashes = array_map(static fn(Clause $c): string => $c->hash, $reconciled_clauses);

        if ($right_assigned_var_ids !== []) {
            // but not the left side's clauses on a variable the right side reassigns, here or in a nested `&&`:
            // they are about its old value, and the clauses with the same hash are about the new one
            $old_value_hashes = array_map(
                static fn(Clause $c): string => $c->hash,
                array_filter(
                    [...$clauses_after_left, ...$simplified_clauses],
                    static fn(Clause $c): bool => array_any(
                        array_keys($c->possibilities),
                        static fn(string $var_id): bool => isset($right_assigned_var_ids[$var_id])
                            || BranchWrites::isItemOfAny($var_id, $right_assigned_var_ids),
                    ),
                ),
            );

            $if_body_context->reconciled_expression_clauses = array_values(array_diff(
                $if_body_context->reconciled_expression_clauses,
                $old_value_hashes,
            ));
            $reconciled_hashes = array_diff($reconciled_hashes, $old_value_hashes);
        }

        $if_body_context->reconciled_expression_clauses = [
            ...$if_body_context->reconciled_expression_clauses,
            ...$reconciled_hashes,
        ];

        $if_body_context->vars_possibly_in_scope = [
            ...$if_body_context->vars_possibly_in_scope,
            ...$context->vars_possibly_in_scope,
        ];

        self::mergeSymbolAndFileChecks($if_body_context, $context);
    }

    /**
     * @param array<string, true> $loop_written_root_var_ids
     * @param array<string, bool> $changed_var_ids
     * @param array<string, Union> $if_body_vars_in_scope
     * @param array<string, int> $left_assigned_var_ids
     * @param array<string, int> $right_assigned_var_ids
     * @param array<string, Union> $right_vars_in_scope
     * @return array<string, true>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getDeferredLoopPlaceholderVars(
        bool $inside_loop,
        array $loop_written_root_var_ids,
        array $changed_var_ids,
        array $if_body_vars_in_scope,
        array $left_assigned_var_ids,
        array $right_assigned_var_ids,
        array $right_vars_in_scope,
    ): array {
        if (!$inside_loop || !$loop_written_root_var_ids) {
            return [];
        }

        $deferred = [];
        foreach (array_keys($changed_var_ids) as $var_id) {
            if (isset($if_body_vars_in_scope[$var_id])
                || isset($left_assigned_var_ids[$var_id])
                || isset($right_assigned_var_ids[$var_id])
                || !str_starts_with($var_id, '$')
            ) {
                continue;
            }

            $parts = Reconciler::breakUpPathIntoParts($var_id);
            if (!isset($loop_written_root_var_ids[$parts[0]])
                || array_intersect($parts, ['->', '::$'])
            ) {
                continue;
            }

            $right_type = $right_vars_in_scope[$var_id] ?? null;
            if ($right_type !== null
                && $right_type->isSingleAtomic()
                && ($single = $right_type->getSingleAtomic()) instanceof TMixed
                && $single->from_loop_isset
            ) {
                $deferred[$var_id] = true;
            }
        }

        return $deferred;
    }
}
