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

use function array_any;
use function array_column;
use function array_filter;
use function array_key_first;
use function array_keys;
use function array_merge;
use function array_values;
use function count;
use function implode;
use function preg_match;
use function preg_quote;
use function reset;
use function spl_object_id;
use function str_starts_with;
use function strpbrk;

/**
 * @internal
 */
final class AlgebraAnalyzer
{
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
        return $failed_reconciliation === Reconciler::RECONCILIATION_EMPTY
            || $narrowed_type->isUnionEmpty()
            || $narrowed_type->isNever()
            || !UnionTypeComparator::isContainedBy($codebase, $narrowed_type, $type)
            || UnionTypeComparator::isContainedBy($codebase, $type, $narrowed_type);
    }

    /**
     * The variable of a clause that is only `isset($var)`, when it is a plain local one: `isset($a['k'])` and
     * `isset($o->p)` can be true while the value is null (`ArrayAccess::offsetExists()`, `__isset()`)
     *
     * @psalm-pure
     */
    private static function getIssetVarId(Clause $clause): ?string
    {
        $assertion = self::getSingleAssertion($clause);

        return $assertion !== null
            && $assertion[1] instanceof IsIsset
            && str_starts_with($assertion[0], '$')
            && strpbrk($assertion[0], '[-:') === false
                ? $assertion[0]
                : null;
    }

    /**
     * The variable of a clause that is only `$var !== null`
     *
     * @psalm-pure
     */
    private static function getNotNullVarId(Clause $clause): ?string
    {
        $assertion = self::getSingleAssertion($clause);

        return $assertion !== null
            && $assertion[1] instanceof IsNotType
            && $assertion[1]->type instanceof TNull
                ? $assertion[0]
                : null;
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
     * @param array<string, int> $var_ids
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
        PhpParser\Node $stmt,
        array $new_assigned_var_ids,
        bool $formula_2_is_of_stmt = true,
    ): void {
        $formula_1_hashes = [];

        foreach ($formula_1 as $formula_1_clause) {
            $formula_1_hashes[$formula_1_clause->hash] = true;
        }

        $formula_2_hashes = [];

        $isset_var_ids = [];

        foreach ($formula_1 as $formula_1_clause) {
            $isset_var_id = self::getIssetVarId($formula_1_clause);

            if ($isset_var_id !== null) {
                $isset_var_ids[$isset_var_id] = true;
            }
        }

        foreach ($formula_2 as $formula_2_clause) {
            $hash = $formula_2_clause->hash;

            $not_null_var_id = self::getNotNullVarId($formula_2_clause);

            if (!$formula_2_clause->generated
                && !$formula_2_clause->wedge
                && $formula_2_clause->reconcilable
                && (isset($formula_1_hashes[$hash])
                    || isset($formula_2_hashes[$hash])
                    // isset($x) already says that $x is not null
                    || ($not_null_var_id !== null && isset($isset_var_ids[$not_null_var_id])))
                && !self::testsAnyVar($formula_2_clause, $new_assigned_var_ids)
                && !self::hasUnidentifiedPossibility($formula_2_clause)
                && !self::testsSymbolCheckVar($formula_2_clause)
            ) {
                IssueBuffer::maybeAdd(
                    new RedundantCondition(
                        $formula_2_clause . ' has already been asserted',
                        new CodeLocation($statements_analyzer, $stmt),
                        'already asserted ' . $formula_2_clause,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            $formula_2_hashes[$hash] = true;

            $isset_var_id = self::getIssetVarId($formula_2_clause);

            if ($isset_var_id !== null) {
                $isset_var_ids[$isset_var_id] = true;
            }
        }

        // no clause of $formula_1, or of a part of it, can imply a clause of a negation, and the operands of an ||
        // before one are false where it is evaluated
        if (!self::hasImplyingClause($formula_1) && count(self::getOrOperands($stmt)) < 2) {
            return;
        }

        $operand_formulas = null;
        $implying_formula = $formula_1;

        try {
            $negated_formula2 = Algebra::negateFormula($formula_2, true);
        } catch (ComplicatedExpressionException) {
            if (!$formula_2_is_of_stmt || !$stmt instanceof PhpParser\Node\Expr) {
                return;
            }

            // the negation of an || is that of each of its operands, which is much smaller than the negation of its CNF
            $operand_formulas = self::getNegatedOrOperandFormulas($stmt, $statements_analyzer);

            if ($operand_formulas === null || $operand_formulas === []) {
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

        // a condition with an operand of an || that can never be true is no paradox as a whole, but the operand is
        // dead code
        $operand_formulas ??= self::getNegatedOrOperandFormulas($stmt, $statements_analyzer);

        if ($operand_formulas === null || $operand_formulas === []) {
            return;
        }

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

            $operand_formula_1 = $assigned_var_ids === [] ? $established_formula : array_values(array_filter(
                $established_formula,
                static function (Clause $clause) use ($assigned_var_ids): bool {
                    foreach ($clause->possibilities as $key => $_) {
                        foreach (array_keys($assigned_var_ids) as $assigned_var_id) {
                            if (preg_match('/^' . preg_quote($assigned_var_id, '/') . '(\[|-|$)/', $key)) {
                                return false;
                            }
                        }
                    }

                    return true;
                },
            ));

            $operand_implication = self::findImplication($operand_formula_1, $negated_operand_formula);

            if ($operand_implication !== null
                && !self::isImpossibleByTypes($statements_analyzer, $operand)
            ) {
                self::reportParadox($statements_analyzer, $operand, $operand_implication[0], $operand_implication[1]);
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
     * The operands of the `||` the expression is, each with its negated formula: none for any other expression, null
     * if one of them is too complicated to negate
     *
     * @return list<array{PhpParser\Node\Expr, list<Clause>}>|null
     */
    private static function getNegatedOrOperandFormulas(
        PhpParser\Node $stmt,
        StatementsAnalyzer $statements_analyzer,
    ): ?array {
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
                return null;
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
    private static function getOrOperands(PhpParser\Node $expr): array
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
     * Whether findImplication() can find an implication of one of the clauses
     *
     * @param list<Clause> $formula
     * @psalm-pure
     */
    private static function hasImplyingClause(array $formula): bool
    {
        foreach ($formula as $clause) {
            if ($clause->reconcilable && !$clause->wedge && !self::hasUnidentifiedPossibility($clause)) {
                return true;
            }
        }

        return false;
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
        $implying_clause_count = 0;
        $negated_clause_count = 0;
        $first_implication = null;

        foreach ($negated_formula2 as $negated_clause_2) {
            if (!$negated_clause_2->reconcilable || $negated_clause_2->wedge) {
                continue;
            }

            ++$negated_clause_count;

            foreach ($formula_1 as $clause_1) {
                if ($negated_clause_2 === $clause_1
                    || !$clause_1->reconcilable
                    || $clause_1->wedge
                    || self::hasUnidentifiedPossibility($clause_1)
                ) {
                    continue;
                }

                $negated_clause_2_contains_1_possibilities = true;

                foreach ($clause_1->possibilities as $key => $keyed_possibilities) {
                    if (!isset($negated_clause_2->possibilities[$key])) {
                        $negated_clause_2_contains_1_possibilities = false;
                        break;
                    }

                    /** @psalm-suppress LooseEqualityComparison the same assertions, in any order */
                    if ($negated_clause_2->possibilities[$key] != $keyed_possibilities) {
                        $negated_clause_2_contains_1_possibilities = false;
                        break;
                    }
                }

                if ($negated_clause_2_contains_1_possibilities) {
                    ++$implying_clause_count;
                    $first_implication ??= [$negated_clause_2, $clause_1];

                    break;
                }
            }
        }

        return $first_implication !== null && $implying_clause_count === $negated_clause_count
            ? $first_implication
            : null;
    }

    private static function reportParadox(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node $stmt,
        Clause $negated_clause_2,
        Clause $clause_1,
    ): void {
        $mini_formula_2 = Algebra::negateFormula([$negated_clause_2], true);

        if (!$mini_formula_2[0]->wedge) {
            if (count($mini_formula_2) > 1) {
                $paradox_message = 'Condition ((' . implode(') && (', $mini_formula_2) . '))'
                    . ' contradicts a previously-established condition (' . $clause_1 . ')';
            } else {
                $paradox_message = 'Condition (' . $mini_formula_2[0] . ')'
                    . ' contradicts a previously-established condition (' . $clause_1 . ')';
            }
        } else {
            $paradox_message = 'Condition not(' . $negated_clause_2 . ')'
                . ' contradicts a previously-established condition (' . $clause_1 . ')';
        }

        IssueBuffer::maybeAdd(
            new ParadoxicalCondition(
                $paradox_message,
                new CodeLocation($statements_analyzer, $stmt),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }
}
