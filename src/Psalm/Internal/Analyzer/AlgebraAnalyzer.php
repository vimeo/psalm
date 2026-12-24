<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Exception\ComplicatedExpressionException;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Clause;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Issue\ParadoxicalCondition;
use Psalm\Issue\RedundantCondition;
use Psalm\IssueBuffer;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\InArray;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\MatchesPattern;
use Psalm\Storage\Assertion\NotInArray;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;
use WeakMap;

use function array_any;
use function array_column;
use function array_diff_key;
use function array_filter;
use function array_key_first;
use function array_merge;
use function array_values;
use function count;
use function implode;
use function reset;
use function spl_object_id;

/**
 * @internal
 */
final class AlgebraAnalyzer
{
    /**
     * What isCertain() found for each type, by the statements analyzer whose templates it was reconciled with: each
     * condition reconciling a variable checks again every clause naming it
     *
     * @var WeakMap<StatementsAnalyzer, array<string, bool>>|null
     */
    private static ?WeakMap $certainties = null;

    /**
     * Context::removeReconciledClauses() for the variables a condition's reconciliation changed, keeping the clauses
     * the new types do not express: `$x` truthy makes an `int|null` an `int`, which can still be falsy
     *
     * @param list<Clause> $clauses
     * @param array<string, bool> $changed_var_ids
     * @param array<string, Union> $vars_in_scope
     * @return array{list<Clause>, list<Clause>}
     */
    public static function removeReconciledClauses(
        array $clauses,
        array $changed_var_ids,
        array $vars_in_scope,
        StatementsAnalyzer $statements_analyzer,
    ): array {
        [$included_clauses, $rejected_clauses] = Context::removeReconciledClauses($clauses, $changed_var_ids);

        $expressed_clauses = [];

        foreach ($rejected_clauses as $clause) {
            if (self::isExpressedByTypes($clause, $vars_in_scope, $statements_analyzer)) {
                $expressed_clauses[] = $clause;
            } else {
                $included_clauses[] = $clause;
            }
        }

        return [$included_clauses, $expressed_clauses];
    }

    /**
     * Whether the types make the clause certain. A lone assertion is only checked when it is `Truthy`/`Falsy`: types
     * can't express that an int or a float is not zero. A clause linking several variables
     * (`!$is_array || is_array($x)`) is only known not to be when each of its assertions holds for some of the values
     * of its variable's type, and not for others
     *
     * @param array<string, Union> $vars_in_scope
     */
    private static function isExpressedByTypes(
        Clause $clause,
        array $vars_in_scope,
        StatementsAnalyzer $statements_analyzer,
    ): bool {
        if (count($clause->possibilities) === 1) {
            $assertion = self::getSingleAssertion($clause);

            return $assertion === null
                || !($assertion[1] instanceof Truthy || $assertion[1] instanceof Falsy)
                || self::isCertain($assertion[0], $assertion[1], $vars_in_scope, $statements_analyzer);
        }

        foreach ($clause->possibilities as $var_id => $possibilities) {
            // several assertions on one variable can be implied as a whole
            if (count($possibilities) !== 1
                || self::isCertain($var_id, reset($possibilities), $vars_in_scope, $statements_analyzer)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the assertion may hold for every value of the variable's type, or for none: only false when it is known
     * to hold for some of them and not for others, or when the variable has no type yet (the property of an object
     * the condition narrows)
     *
     * @param array<string, Union> $vars_in_scope
     */
    private static function isCertain(
        string $var_id,
        Assertion $possibility,
        array $vars_in_scope,
        StatementsAnalyzer $statements_analyzer,
    ): bool {
        $type = $vars_in_scope[$var_id] ?? null;

        if ($type === null) {
            return false;
        }

        // reconciling a type variable records bounds on it
        if (array_any(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof TTypeVariable,
        )) {
            return true;
        }

        self::$certainties ??= new WeakMap();
        $certainties = self::$certainties[$statements_analyzer] ?? [];
        // an isset() of a possibly undefined variable narrows it, which its id doesn't say
        $key = $var_id . ' ' . $possibility->__toString() . ' ' . (int) $type->possibly_undefined . ' '
            . $type->getId();

        if (!isset($certainties[$key])) {
            $certainties[$key] = self::reconcileWithCertainty($var_id, $possibility, $type, $statements_analyzer);
            self::$certainties[$statements_analyzer] = $certainties;
        }

        return $certainties[$key];
    }

    private static function reconcileWithCertainty(
        string $var_id,
        Assertion $possibility,
        Union $type,
        StatementsAnalyzer $statements_analyzer,
    ): bool {
        $failed_reconciliation = Reconciler::RECONCILIATION_OK;

        // truthiness is uncertain when its negation narrows the type. The negations of the other assertions are not
        // all exact: they are uncertain when they narrow the type themselves
        $is_truthiness = $possibility instanceof Truthy || $possibility instanceof Falsy;

        $narrowed_type = AssertionReconciler::reconcile(
            $is_truthiness ? $possibility->getNegation() : $possibility,
            $type,
            $var_id,
            $statements_analyzer,
            false,
            $statements_analyzer->getTemplateTypeMap() ?? [],
            null,
            [],
            $failed_reconciliation,
        );

        $codebase = $statements_analyzer->codebase;

        // the assertion is only known to be uncertain when this narrows the type: the reconciler may return the
        // asserted type or an empty union instead of never when it is impossible, or the type unchanged when it
        // can't tell
        return $narrowed_type === $type
            || $failed_reconciliation === Reconciler::RECONCILIATION_EMPTY
            || $narrowed_type->isUnionEmpty()
            || $narrowed_type->isNever()
            || !UnionTypeComparator::isContainedBy($codebase, $narrowed_type, $type)
            || UnionTypeComparator::isContainedBy($codebase, $type, $narrowed_type);
    }

    /**
     * Whether the clause is only `$var !== null`, and an earlier one only `isset($var)`. This is for a plain variable:
     * `isset($a['k'])` and `isset($o->p)` can be true while the value is null (`ArrayAccess::offsetExists()`,
     * `__isset()`)
     *
     * @param list<Clause> $earlier_clauses
     * @psalm-pure
     */
    private static function isNotNullAfterIsset(Clause $clause, array $earlier_clauses): bool
    {
        $assertion = self::getSingleAssertion($clause);

        if ($assertion === null
            || !$assertion[1] instanceof IsNotType
            || !$assertion[1]->type instanceof TNull
            || !ExpressionIdentifier::isPlainVarId($assertion[0])
        ) {
            return false;
        }

        foreach ($earlier_clauses as $earlier_clause) {
            $earlier_assertion = self::getSingleAssertion($earlier_clause);

            if ($earlier_assertion !== null
                && $earlier_assertion[0] === $assertion[0]
                && $earlier_assertion[1] instanceof IsIsset
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The variable and the assertion of a clause that has no other possibility
     *
     * @return array{string, Assertion}|null
     * @psalm-pure
     */
    private static function getSingleAssertion(Clause $clause): ?array
    {
        if (count($clause->possibilities) !== 1) {
            return null;
        }

        $var_id = array_key_first($clause->possibilities);

        return count($clause->possibilities[$var_id]) === 1
            ? [$var_id, reset($clause->possibilities[$var_id])]
            : null;
    }

    /**
     * Whether the clause tests one of the variables, an item or property of one, or an item whose key is one
     * (`$a[$i]` for `$i`)
     *
     * @param array<string, int|true> $var_ids
     * @psalm-pure
     */
    private static function testsAnyVar(Clause $clause, array $var_ids): bool
    {
        foreach ($clause->possibilities as $key => $_) {
            if (isset($var_ids[$key])) {
                return true;
            }

            foreach ($var_ids as $var_id => $_) {
                if (ExpressionIdentifier::dependsOnVar($key, $var_id)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * These assertions don't say which pattern or array they were made from: two equal ones are not the same condition
     *
     * @psalm-pure
     */
    private static function hasUnidentifiedPossibility(Clause $clause): bool
    {
        foreach ($clause->possibilities as $keyed_possibilities) {
            foreach ($keyed_possibilities as $possibility) {
                if ($possibility instanceof InArray
                    || $possibility instanceof NotInArray
                    || $possibility instanceof MatchesPattern
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the clause tests a pseudo-variable of a symbol or extension check (see Context::isSymbolCheckVarId())
     *
     * @psalm-pure
     */
    private static function testsSymbolCheckVar(Clause $clause): bool
    {
        foreach ($clause->possibilities as $key => $_) {
            if (Context::isSymbolCheckVarId($key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * This looks to see if there are any clauses in one formula that contradict
     * clauses in another formula, or clauses that duplicate previous clauses
     *
     * e.g.
     * if ($a) { }
     * elseif ($a) { }
     *
     * @param  list<Clause>   $formula_1
     * @param  list<Clause>   $formula_2
     * @param  array<string, int>  $new_assigned_var_ids
     * @param  bool  $formula_2_is_of_stmt whether $formula_2 is the formula of $stmt, and not of a comparison of it
     */
    public static function checkForParadox(
        array $formula_1,
        array $formula_2,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        array $new_assigned_var_ids,
        bool $formula_2_is_of_stmt = true,
    ): void {
        self::reportRepeatedClauses($formula_1, $formula_2, $statements_analyzer, $stmt, $new_assigned_var_ids);

        // the operands of an || before one are false where it is evaluated
        if (!self::canImplyNegationOf($formula_1, $formula_2) && self::getOrOperands($stmt) === []) {
            return;
        }

        $operand_formulas = null;
        $implying_formula = $formula_1;

        try {
            $negated_formula2 = Algebra::negateFormula($formula_2, true);
        } catch (ComplicatedExpressionException) {
            if (!$formula_2_is_of_stmt) {
                return;
            }

            // the negation of an || is that of each of its operands, which is much smaller than the negation of its CNF
            $operand_formulas = self::getNegatedOrOperandFormulas($stmt, $statements_analyzer);

            if ($operand_formulas === []) {
                return;
            }

            $negated_formula2 = array_merge(...array_column($operand_formulas, 1));

            // what was established of a variable an operand assigns is about its old value
            $implying_formula = FormulaGenerator::withoutClausesOfVarsAssignedIn(
                $formula_1,
                $stmt,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer->node_data,
            );
        }

        $implication = self::findImplication($implying_formula, $negated_formula2);

        if ($implication !== null) {
            self::reportParadox($statements_analyzer, $stmt, $implication[0], $implication[1]);

            return;
        }

        self::reportImpossibleOperands(
            $formula_1,
            $operand_formulas ?? self::getNegatedOrOperandFormulas($stmt, $statements_analyzer),
            $statements_analyzer,
        );
    }

    /**
     * Reports the clauses of $formula_2 that $formula_1, or an earlier clause of $formula_2, already has
     *
     * @param  list<Clause>   $formula_1
     * @param  list<Clause>   $formula_2
     * @param  array<string, int>  $new_assigned_var_ids
     */
    private static function reportRepeatedClauses(
        array $formula_1,
        array $formula_2,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        array $new_assigned_var_ids,
    ): void {
        $asserted_hashes = [];

        foreach ($formula_1 as $clause) {
            $asserted_hashes[$clause->hash] = true;
        }

        $earlier_clauses = $formula_1;

        foreach ($formula_2 as $clause) {
            if (!$clause->generated
                && !$clause->wedge
                && $clause->reconcilable
                && (isset($asserted_hashes[$clause->hash])
                    || self::isNotNullAfterIsset($clause, $earlier_clauses))
                && !self::testsAnyVar($clause, $new_assigned_var_ids)
                && !self::hasUnidentifiedPossibility($clause)
                && !self::testsSymbolCheckVar($clause)
            ) {
                $clause_string = (string) $clause;

                IssueBuffer::maybeAdd(
                    new RedundantCondition(
                        $clause_string . ' has already been asserted',
                        new CodeLocation($statements_analyzer, $stmt),
                        'already asserted ' . $clause_string,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            $asserted_hashes[$clause->hash] = true;
            $earlier_clauses[] = $clause;
        }
    }

    /**
     * A condition with an operand of an || that can never be true is no paradox as a whole, but the operand is dead
     * code
     *
     * @param list<Clause> $formula_1
     * @param list<array{PhpParser\Node\Expr, list<Clause>}> $operand_formulas see getNegatedOrOperandFormulas()
     */
    private static function reportImpossibleOperands(
        array $formula_1,
        array $operand_formulas,
        StatementsAnalyzer $statements_analyzer,
    ): void {
        $assigned_var_ids = [];
        $false_operands_formula = [];

        foreach ($operand_formulas as [$operand, $negated_operand_formula]) {
            // an operand reads the variables it and the operands before it assign as assigned, not as established
            $assigned_var_ids += FormulaGenerator::getAssignedVarIds(
                $operand,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer->node_data,
            );

            // a call may change what an operand before it said of an object
            $operand_has_call = (new PhpParser\NodeFinder())->findFirst(
                $operand,
                static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\CallLike
                    || $node instanceof PhpParser\Node\Expr\Include_
                    || $node instanceof PhpParser\Node\Expr\Eval_,
            ) !== null;

            // an operand is evaluated where the operands before it are false, unless it changes what they said
            $established_formula = $operand_has_call ? $formula_1 : [...$formula_1, ...$false_operands_formula];

            if ($assigned_var_ids !== []) {
                $established_formula = array_values(array_filter(
                    $established_formula,
                    static fn(Clause $clause): bool => !self::testsAnyVar($clause, $assigned_var_ids),
                ));
            }

            $implication = self::findImplication($established_formula, $negated_operand_formula);

            if ($implication !== null && !self::isImpossibleByTypes($statements_analyzer, $operand)) {
                self::reportParadox($statements_analyzer, $operand, $implication[0], $implication[1]);
            }

            $false_operands_formula = $operand_has_call
                ? []
                : [...$false_operands_formula, ...$negated_operand_formula];
        }
    }

    /**
     * Whether the types of the two sides of an identity comparison, where the operand is evaluated, have no value in
     * common: the comparison is then reported as impossible already
     */
    private static function isImpossibleByTypes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $operand,
    ): bool {
        if (!$operand instanceof PhpParser\Node\Expr\BinaryOp\Identical) {
            return false;
        }

        $left_type = $statements_analyzer->node_data->getType($operand->left);
        $right_type = $statements_analyzer->node_data->getType($operand->right);

        return $left_type
            && $right_type
            && !UnionTypeComparator::canExpressionTypesBeIdentical(
                $statements_analyzer->codebase,
                $left_type,
                $right_type,
            );
    }

    /**
     * The operands of the `||` the expression is, each with its negated formula: none for any other expression, or if
     * one of them is too complicated to negate
     *
     * @return list<array{PhpParser\Node\Expr, list<Clause>}>
     */
    private static function getNegatedOrOperandFormulas(
        PhpParser\Node\Expr $stmt,
        StatementsAnalyzer $statements_analyzer,
    ): array {
        $operand_formulas = [];

        foreach (self::getOrOperands($stmt) as $operand) {
            $operand_id = spl_object_id($operand);

            try {
                $operand_formula = FormulaGenerator::getFormula(
                    $operand_id,
                    $operand_id,
                    $operand,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                    $statements_analyzer->codebase,
                );
                $operand_formulas[] = [$operand, Algebra::negateFormula($operand_formula, true)];
            } catch (ComplicatedExpressionException) {
                return [];
            }
        }

        return $operand_formulas;
    }

    /**
     * The operands of the `||` the expression is, as of `a || b || c`: none for any other expression
     *
     * @return list<PhpParser\Node\Expr>
     * @psalm-capabilities read-props
     */
    private static function getOrOperands(PhpParser\Node\Expr $expr): array
    {
        if (!$expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            && !$expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            return [];
        }

        $operands = [];

        foreach ([$expr->left, $expr->right] as $side) {
            $side_operands = self::getOrOperands($side);
            $operands = [...$operands, ...($side_operands !== [] ? $side_operands : [$side])];
        }

        return $operands;
    }

    /**
     * Whether findImplication() can find an implication of a clause of the negation of $formula_2, which only has
     * variables of $formula_2
     *
     * @param list<Clause> $formula_1
     * @param list<Clause> $formula_2
     * @psalm-pure
     */
    private static function canImplyNegationOf(array $formula_1, array $formula_2): bool
    {
        $vars = [];

        foreach ($formula_2 as $clause) {
            $vars += $clause->possibilities;
        }

        foreach ($formula_1 as $clause) {
            if (array_diff_key($clause->possibilities, $vars) === [] && self::canImply($clause)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function canImply(Clause $clause): bool
    {
        return $clause->reconcilable && !$clause->wedge && !self::hasUnidentifiedPossibility($clause);
    }

    /**
     * The condition is impossible when the established clauses imply every clause of its negation: the first of the
     * negated clauses and the established clause implying it, or null
     *
     * @param list<Clause> $formula_1
     * @param list<Clause> $negated_formula2
     * @return array{Clause, Clause}|null
     * @psalm-pure
     */
    private static function findImplication(array $formula_1, array $negated_formula2): ?array
    {
        $first_implication = null;

        foreach ($negated_formula2 as $negated_clause) {
            if (!$negated_clause->reconcilable || $negated_clause->wedge) {
                continue;
            }

            $implying_clause = self::findImplyingClause($formula_1, $negated_clause);

            if ($implying_clause === null) {
                return null;
            }

            $first_implication ??= [$negated_clause, $implying_clause];
        }

        return $first_implication;
    }

    /**
     * @param list<Clause> $formula
     * @psalm-pure
     */
    private static function findImplyingClause(array $formula, Clause $implied_clause): ?Clause
    {
        foreach ($formula as $clause) {
            foreach ($clause->possibilities as $key => $possibilities) {
                /** @psalm-suppress LooseEqualityComparison the same assertions, in any order */
                if (!isset($implied_clause->possibilities[$key])
                    || $implied_clause->possibilities[$key] != $possibilities
                ) {
                    continue 2;
                }
            }

            if (self::canImply($clause)) {
                return $clause;
            }
        }

        return null;
    }

    private static function reportParadox(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Clause $negated_clause_2,
        Clause $clause_1,
    ): void {
        $mini_formula_2 = Algebra::negateFormula([$negated_clause_2], true);

        $condition = match (true) {
            $mini_formula_2[0]->wedge => 'not(' . (string) $negated_clause_2 . ')',
            count($mini_formula_2) > 1 => '((' . implode(') && (', $mini_formula_2) . '))',
            default => '(' . (string) $mini_formula_2[0] . ')',
        };

        IssueBuffer::maybeAdd(
            new ParadoxicalCondition(
                'Condition ' . $condition
                    . ' contradicts a previously-established condition (' . (string) $clause_1 . ')',
                new CodeLocation($statements_analyzer, $stmt),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }
}
