<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Exception\ComplicatedExpressionException;
use Psalm\Internal\Type\AtomicKind;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\Any;
use Psalm\Storage\Assertion\Empty_;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\HasArrayValue;
use Psalm\Storage\Assertion\HasAtLeastCount;
use Psalm\Storage\Assertion\HasExactCount;
use Psalm\Storage\Assertion\HasMethod;
use Psalm\Storage\Assertion\InArray;
use Psalm\Storage\Assertion\IsAClass;
use Psalm\Storage\Assertion\IsClassEqual;
use Psalm\Storage\Assertion\IsCountable;
use Psalm\Storage\Assertion\IsEqualIsset;
use Psalm\Storage\Assertion\IsGreaterThan;
use Psalm\Storage\Assertion\IsGreaterThanOrEqualTo;
use Psalm\Storage\Assertion\IsIdentical;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Storage\Assertion\IsLessThan;
use Psalm\Storage\Assertion\IsLessThanOrEqualTo;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotIsset;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\NonEmpty;
use Psalm\Storage\Assertion\NonEmptyCountable;
use Psalm\Storage\Assertion\PassesCtype;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNull;
use UnexpectedValueException;

use function array_diff_key;
use function array_filter;
use function array_key_first;
use function array_keys;
use function array_pop;
use function array_values;
use function assert;
use function count;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcspn;
use function substr;

use const COUNT_RECURSIVE;

/**
 * @internal
 */
final class Algebra
{
    // Synthetic clauses do not refer to a live AST node and cannot use its object ID.
    private static int $synthetic_id = -1;

    /**
     * The most clauses of a formula that Psalm reasons about clause by clause: simplifyCNF() compares its clauses
     * pairwise, so a condition that gives more is not carried forward
     */
    public const MAX_FORMULA_CLAUSES = 256;

    /**
     * The most clauses that combining formulas may create: a product of formulas, or the expansion of a negation.
     * simplifyCNF() gives up on a formula of more.
     */
    public const MAX_COMBINATIONS = 20_000;

    /**
     * @param array<string, non-empty-list<non-empty-list<Assertion>>>  $all_types
     * @return array<string, non-empty-list<non-empty-list<Assertion>>>
     * @psalm-pure
     */
    public static function negateTypes(array $all_types): array
    {
        $negated_types = [];

        foreach ($all_types as $key => $anded_types) {
            if (count($anded_types) > 1) {
                $new_anded_types = [];

                foreach ($anded_types as $orred_types) {
                    if (count($orred_types) !== 1) {
                        continue 2;
                    }

                    $negation = $orred_types[0]->getNegation();

                    // an assertion only implied by the expression (e.g. a bound taken from another operand)
                    // has no negation, so nothing is known when the anded assertions don't all hold
                    if ($negation instanceof Any && !$orred_types[0] instanceof Any) {
                        continue 2;
                    }

                    $new_anded_types[] = $negation;
                }

                assert($new_anded_types !== []);

                $negated_types[$key] = [$new_anded_types];
                continue;
            }

            $new_orred_types = [];

            foreach ($anded_types[0] as $orred_type) {
                $negation = $orred_type->getNegation();

                // an assertion only implied by the expression has no negation: drop it from the anded result
                if ($negation instanceof Any && !$orred_type instanceof Any) {
                    continue;
                }

                $new_orred_types[] = [$negation];
            }

            if ($new_orred_types !== []) {
                $negated_types[$key] = $new_orred_types;
            }
        }

        return $negated_types;
    }

    /**
     * This is a very simple simplification heuristic
     * for CNF formulae.
     *
     * It simplifies formulae:
     *     ($a) && ($a || $b) => $a
     *     (!$a) && (!$b) && ($a || $b || $c) => $c
     *
     * @param list<Clause>  $clauses
     * @return list<Clause>
     * @psalm-capabilities write-refs
     */
    public static function simplifyCNF(array $clauses): array
    {
        $clause_count = count($clauses);

        if ($clause_count < 2) {
            return $clauses;
        }

        if ($clause_count > self::MAX_COMBINATIONS) {
            Perf\Collector::cap('algebra.simplify_cnf.too_many_clauses');

            return [];
        }

        if ($clause_count > self::MAX_FORMULA_CLAUSES) {
            $all_has_unknown = true;

            foreach ($clauses as $clause) {
                $clause_has_unknown = false;
                foreach ($clause->possibilities as $key => $_) {
                    if (str_starts_with($key, '*')) {
                        $clause_has_unknown = true;
                        break;
                    }
                }

                if (!$clause_has_unknown) {
                    $all_has_unknown = false;
                    break;
                }
            }

            if ($all_has_unknown) {
                Perf\Collector::cap('algebra.simplify_cnf.unknown_clauses');

                return $clauses;
            }
        }

        $cloned_clauses = [];

        $only_unit_clauses = $clause_count <= self::MAX_FORMULA_CLAUSES;

        // avoid strict duplicates
        foreach ($clauses as $clause) {
            $cloned_clauses[$clause->hash] = $clause;

            $only_unit_clauses = $only_unit_clauses
                && ($clause->wedge
                    || ($clause->reconcilable
                        && count($clause->possibilities) === 1
                        && count($clause->possibilities[array_key_first($clause->possibilities)]) === 1));
        }

        // nothing can be taken out of clauses of one possibility, and none contains another
        if ($only_unit_clauses) {
            return array_values($cloned_clauses);
        }

        $cloned_clauses = self::removeImpossiblePossibilities($cloned_clauses);

        // a clause contains another only if it has the other's first possibility
        $containable_clauses = [];

        foreach ($cloned_clauses as $clause_b) {
            if (!$clause_b->reconcilable || $clause_b->wedge) {
                continue;
            }

            $first_var_id = array_key_first($clause_b->possibilities);

            if ($first_var_id !== null) {
                $first_possibility_key = array_key_first($clause_b->possibilities[$first_var_id]);
                $containable_clauses[$first_var_id][$first_possibility_key][] = $clause_b;
            }
        }

        $possibility_counts = [];
        $simplified_clauses = [];

        foreach ($cloned_clauses as $clause_a) {
            if (!$clause_a->wedge) {
                foreach ($clause_a->possibilities as $var_id => $var_possibilities) {
                    foreach ($var_possibilities as $possibility_key => $_) {
                        foreach ($containable_clauses[$var_id][$possibility_key] ?? [] as $clause_b) {
                            if ($clause_a === $clause_b) {
                                continue;
                            }

                            $a_count = $possibility_counts[$clause_a->hash]
                                ??= count($clause_a->possibilities, COUNT_RECURSIVE) - count($clause_a->possibilities);
                            $b_count = $possibility_counts[$clause_b->hash]
                                ??= count($clause_b->possibilities, COUNT_RECURSIVE) - count($clause_b->possibilities);

                            // a reconcilable clause with as many possibilities as another it contains is the same one
                            if (($a_count > $b_count || ($a_count === $b_count && !$clause_a->reconcilable))
                                && $clause_a->contains($clause_b)
                            ) {
                                continue 4;
                            }
                        }
                    }
                }
            }

            $simplified_clauses[$clause_a->hash] = $clause_a;
        }

        $clause_count = count($simplified_clauses);

        if ($clause_count > self::MAX_FORMULA_CLAUSES) {
            Perf\Collector::cap('algebra.simplify_cnf.no_resolution_pass');
        }

        // simplify (A || X) && (!A || Y) && (X || Y)
        // to
        // simplify (A || X) && (!A || Y)
        // where X and Y are sets of orred terms
        if ($clause_count > 2 && $clause_count <= self::MAX_FORMULA_CLAUSES) {
            $clauses = array_values($simplified_clauses);

            // two clauses only have a resolvent if they have single, opposite possibilities for a variable. Nothing
            // is left of the resolvent of two clauses on one variable: such a clause, of which a `match` or `switch`
            // makes one per arm, is only resolved with those on several variables
            $single_possibilities = [];
            $opposite_keys = [];
            $indexes_by_var_id = [];
            $several_variables_indexes_by_var_id = [];

            foreach ($clauses as $i => $clause) {
                if (!$clause->reconcilable || $clause->wedge) {
                    continue;
                }

                foreach ($clause->possibilities as $var_id => $possibilities) {
                    if (count($possibilities) === 1) {
                        $possibility_key = array_key_first($possibilities);
                        $single_possibilities[$var_id][$possibility_key] = $possibilities[$possibility_key];
                        $indexes_by_var_id[$var_id][$possibility_key][] = $i;

                        if (count($clause->possibilities) > 1) {
                            $several_variables_indexes_by_var_id[$var_id][$possibility_key][] = $i;
                        }
                    }
                }
            }

            foreach ($clauses as $i => $clause_a) {
                if (!$clause_a->reconcilable || $clause_a->wedge || !isset($simplified_clauses[$clause_a->hash])) {
                    continue;
                }

                $has_several_variables = count($clause_a->possibilities) > 1;
                $candidates_by_var_id = $has_several_variables
                    ? $indexes_by_var_id
                    : $several_variables_indexes_by_var_id;
                $other_indexes = [];

                foreach ($clause_a->possibilities as $var_id => $possibilities) {
                    if (count($possibilities) !== 1 || !isset($candidates_by_var_id[$var_id])) {
                        continue;
                    }

                    $possibility_key = array_key_first($possibilities);
                    // the next clauses with the same possibility are only resolved with some of the same clauses
                    $keys = $opposite_keys[(int) $has_several_variables][$var_id][$possibility_key]
                        ??= self::getOppositeKeysAfter(
                            $i,
                            $possibilities[$possibility_key],
                            $single_possibilities[$var_id],
                            $candidates_by_var_id[$var_id],
                        );

                    foreach ($keys as $opposite_key) {
                        foreach ($candidates_by_var_id[$var_id][$opposite_key] as $k) {
                            if ($k > $i) {
                                $other_indexes[$k] = true;
                            }
                        }
                    }
                }

                foreach ($other_indexes as $k => $_) {
                    $clause_b = $clauses[$k];

                    // a clause that was removed as a resolvent is no parent of another resolvent
                    if (!isset($simplified_clauses[$clause_b->hash])) {
                        continue;
                    }

                    $negated_var_id = null;

                    foreach ($clause_a->possibilities as $var_id => $a_possibilities) {
                        $b_possibilities = $clause_b->possibilities[$var_id] ?? [];

                        if (count($a_possibilities) === 1
                            && count($b_possibilities) === 1
                            && $a_possibilities[array_key_first($a_possibilities)]->isNegationOf(
                                $b_possibilities[array_key_first($b_possibilities)],
                            )
                        ) {
                            // the resolvent of clauses that clash on two variables is a tautology
                            if ($negated_var_id !== null) {
                                continue 2;
                            }

                            $negated_var_id = $var_id;
                        }
                    }

                    if ($negated_var_id === null) {
                        continue;
                    }

                    $resolvent_possibilities = $clause_a->possibilities;

                    foreach ($clause_b->possibilities as $var_id => $possibilities) {
                        if (isset($resolvent_possibilities[$var_id])) {
                            $resolvent_possibilities[$var_id] += $possibilities;
                        } else {
                            $resolvent_possibilities[$var_id] = $possibilities;
                        }
                    }

                    unset($resolvent_possibilities[$negated_var_id]);

                    // a resolvent on one variable (`$c is A || $c is B`) says more than its parents, which each
                    // name another variable: only the reconciler can use it
                    if (count($resolvent_possibilities) > 1) {
                        $resolvent = new Clause(
                            $resolvent_possibilities,
                            $clause_a->creating_conditional_id,
                            $clause_a->creating_conditional_id,
                        );

                        unset($simplified_clauses[$resolvent->hash]);
                    }
                }
            }
        }

        return array_values($simplified_clauses);
    }

    /**
     * Removes the possibilities that the clauses on a single variable rule out, until none is left to remove: what is
     * left of a clause may be on a single variable in turn, as `$b` in `!$a && ($a || $b) && (!$b || $c)`
     *
     * @param array<string, Clause> $clauses by hash
     * @return array<string, Clause>
     * @psalm-pure
     */
    private static function removeImpossiblePossibilities(array $clauses): array
    {
        // possibilities are only removed below: one that no clause has now is never found
        $present_possibilities = [];

        foreach ($clauses as $clause) {
            foreach ($clause->possibilities as $var_id => $var_possibilities) {
                foreach ($var_possibilities as $possibility_key => $possibility) {
                    $present_possibilities[$var_id][$possibility_key] = $possibility;
                }
            }
        }

        $opposed_possibilities = [];
        $pending_clauses = $clauses;

        while ($pending_clauses !== []) {
            $new_single_variable_clauses = [];

            foreach ($pending_clauses as $clause_a) {
                if (!$clause_a->reconcilable || $clause_a->wedge) {
                    continue;
                }

                $clause_var = array_key_first($clause_a->possibilities);

                if ($clause_var === null) {
                    continue;
                }

                if (count($clause_a->possibilities) !== 1 || count($clause_a->possibilities[$clause_var]) !== 1) {
                    foreach ($clause_a->possibilities as $var_id => $var_possibilities) {
                        if (count($var_possibilities) !== 1 || count($present_possibilities[$var_id]) === 1) {
                            continue;
                        }

                        $possibility_key = array_key_first($var_possibilities);

                        // no clause says the opposite of a variable otherwise
                        if ($opposed_possibilities[$var_id][$possibility_key] ??= self::isOpposed(
                            $var_possibilities[$possibility_key],
                            $present_possibilities[$var_id],
                        )) {
                            $clause_a = self::removeOpposedVariables($clause_a, $clauses);

                            break;
                        }
                    }

                    if (count($clause_a->possibilities) !== 1) {
                        continue;
                    }

                    $clause_var = array_key_first($clause_a->possibilities);
                }

                $impossible_types = self::getImpossiblePossibilities(
                    $clause_a->possibilities[$clause_var],
                    $present_possibilities[$clause_var],
                    $clause_var,
                );

                if ($impossible_types === []) {
                    continue;
                }

                foreach ($clauses as $clause_b_hash => $clause_b) {
                    if ($clause_a === $clause_b
                        || !$clause_b->reconcilable
                        || $clause_b->wedge
                        || !isset($clause_b->possibilities[$clause_var])
                    ) {
                        continue;
                    }

                    $clause_var_possibilities = array_diff_key(
                        $clause_b->possibilities[$clause_var],
                        $impossible_types,
                    );

                    if ($clause_var_possibilities === [] && count($clause_b->possibilities) === 1) {
                        // the clauses contradict each other: only the negation is removed, if it isn't all there is
                        $clause_var_possibilities = array_diff_key(
                            $clause_b->possibilities[$clause_var],
                            array_filter($impossible_types),
                        );
                    }

                    if (count($clause_var_possibilities) === count($clause_b->possibilities[$clause_var])) {
                        continue;
                    }

                    // what is left of `is_int($a) || $a === false` once `$a` is truthy is not written in the condition,
                    // so it isn't redundant with what is already known
                    $updated_clause = $clause_b->withVarPossibilities(
                        $clause_var,
                        $clause_var_possibilities,
                        $clause_var_possibilities === [] ? $clause_b->creating_conditional_id : 0,
                    );

                    // nothing is left of the clause: it contradicts the other one, and both stay
                    // for the reconciler to find the contradiction
                    if (!$updated_clause) {
                        continue;
                    }

                    unset($clauses[$clause_b_hash]);

                    if (isset($clauses[$updated_clause->hash])) {
                        continue;
                    }

                    $clauses[$updated_clause->hash] = $updated_clause;

                    if (count($updated_clause->possibilities) === 1) {
                        $new_single_variable_clauses[] = $updated_clause;
                    }
                }
            }

            $pending_clauses = $new_single_variable_clauses;
        }

        return $clauses;
    }

    /**
     * The keys of the possibilities that are the negation of the assertion, among those of a clause after $index
     *
     * @param array<string, Assertion> $possibilities
     * @param array<string, non-empty-list<int>> $indexes_by_key the clauses that have each possibility
     * @return list<string>
     * @psalm-pure
     */
    private static function getOppositeKeysAfter(
        int $index,
        Assertion $assertion,
        array $possibilities,
        array $indexes_by_key,
    ): array {
        $opposite_keys = [];

        foreach ($indexes_by_key as $possibility_key => $indexes) {
            if ($indexes[count($indexes) - 1] > $index && $assertion->isNegationOf($possibilities[$possibility_key])) {
                $opposite_keys[] = $possibility_key;
            }
        }

        return $opposite_keys;
    }

    /**
     * Whether one of the possibilities is the negation of the assertion
     *
     * @param array<string, Assertion> $possibilities
     * @psalm-pure
     */
    private static function isOpposed(Assertion $assertion, array $possibilities): bool
    {
        foreach ($possibilities as $possibility) {
            if ($assertion->isNegationOf($possibility)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The clause without the variables on which another clause, otherwise the same, says the opposite:
     * `($a || $b) && ($a || !$b)` is `$a`. It replaces the clause in $clauses.
     *
     * @param array<string, Clause> $clauses by hash
     * @psalm-capabilities write-refs
     */
    private static function removeOpposedVariables(Clause $clause_a, array &$clauses): Clause
    {
        $clause_a_count = count($clause_a->possibilities);
        $clause_a_keys = array_keys($clause_a->possibilities);
        $first_var_id = array_key_first($clause_a->possibilities);

        foreach ($clauses as $clause_b) {
            // the same count and first key are needed for the same keys, and are cheaper to compare
            if ($clause_a === $clause_b
                || !$clause_b->reconcilable
                || $clause_b->wedge
                || count($clause_b->possibilities) !== $clause_a_count
                || array_key_first($clause_b->possibilities) !== $first_var_id
                || ($clause_a_count !== 1 && $clause_a_keys !== array_keys($clause_b->possibilities))
            ) {
                continue;
            }

            $opposing_keys = [];

            foreach ($clause_a->possibilities as $key => $a_possibilities) {
                $b_possibilities = $clause_b->possibilities[$key];
                $possibility_count = count($a_possibilities);

                if ($possibility_count !== count($b_possibilities)) {
                    continue 2;
                }

                if ($possibility_count === 1) {
                    $a_key = array_key_first($a_possibilities);
                    $b_key = array_key_first($b_possibilities);

                    if ($a_key === $b_key) {
                        continue;
                    }

                    if ($a_possibilities[$a_key]->isNegationOf($b_possibilities[$b_key])) {
                        $opposing_keys[] = $key;
                        continue;
                    }
                } elseif (array_keys($a_possibilities) === array_keys($b_possibilities)) {
                    continue;
                }

                continue 2;
            }

            if (count($opposing_keys) === 1) {
                $updated_clause = $clause_a->withVarPossibilities($opposing_keys[0], []);

                // both contradictory clauses stay for the reconciler
                if (!$updated_clause) {
                    return $clause_a;
                }

                unset($clauses[$clause_a->hash]);

                $clause_a = $updated_clause;
                $clauses[$clause_a->hash] = $clause_a;
                $clause_a_keys = array_keys($clause_a->possibilities);
                $clause_a_count = count($clause_a_keys);
                $first_var_id = array_key_first($clause_a->possibilities);
            }
        }

        return $clause_a;
    }

    /**
     * The possibilities of a variable that can't hold where one of $known_possibilities does
     *
     * @param non-empty-array<string, Assertion> $known_possibilities
     * @param array<string, Assertion> $present_possibilities
     * @return array<string, bool> whether each is the negation of the known one
     * @psalm-pure
     */
    private static function getImpossiblePossibilities(
        array $known_possibilities,
        array $present_possibilities,
        string $var_id,
    ): array {
        // only those that are known
        if (count($present_possibilities) === count($known_possibilities)) {
            return [];
        }

        $impossible_types = [];
        $only_key = array_key_first($known_possibilities);
        $only_type = $known_possibilities[$only_key];

        if (count($known_possibilities) === 1) {
            // the key is the string of the assertion: for the commonest ones, that of the negation follows from it
            $negated_clause_type_string = match (true) {
                $only_type instanceof IsType, $only_type instanceof IsIdentical, $only_type instanceof Falsy
                    => '!' . $only_key,
                $only_type instanceof IsNotType, $only_type instanceof IsNotIdentical, $only_type instanceof Truthy
                    => substr($only_key, 1),
                default => (string) $only_type->getNegation(),
            };

            if (isset($present_possibilities[$negated_clause_type_string])) {
                $impossible_types[$negated_clause_type_string] = true;
            }
        }

        // not being a value only rules out that value
        if ($only_type instanceof IsNotIdentical
            || ($only_type instanceof IsNotType && !$only_type->type instanceof TNull)
        ) {
            return $impossible_types;
        }

        foreach ($present_possibilities as $possibility_key => $possibility) {
            foreach ($known_possibilities as $known_possibility) {
                if (!self::areIncompatible($known_possibility, $possibility, $var_id)) {
                    continue 2;
                }
            }

            $impossible_types[$possibility_key] ??= false;
        }

        return $impossible_types;
    }

    /**
     * Whether no value of the variable passes both assertions. The negation of an assertion is not looked for.
     *
     * @psalm-pure
     */
    private static function areIncompatible(Assertion $assertion_a, Assertion $assertion_b, string $var_id): bool
    {
        $type_a = self::getAssertedType($assertion_a);
        $type_b = self::getAssertedType($assertion_b);

        if ($type_a !== null && $type_b !== null) {
            return AtomicKind::areDisjoint($type_a, $type_b);
        }

        if ($type_a !== null) {
            return self::rulesOutType($assertion_b, $type_a, $var_id);
        }

        return $type_b !== null && self::rulesOutType($assertion_a, $type_b, $var_id);
    }

    /**
     * The type a variable has where the assertion holds. One that is not set is like a null one.
     *
     * @psalm-pure
     */
    private static function getAssertedType(Assertion $assertion): ?Atomic
    {
        if ($assertion instanceof IsType || $assertion instanceof IsIdentical) {
            return $assertion->type;
        }

        return $assertion instanceof IsNotIsset ? new TNull() : null;
    }

    /**
     * Whether an assertion that doesn't give the type of the variable fails for every value of the type
     *
     * @psalm-pure
     */
    private static function rulesOutType(Assertion $assertion, Atomic $type, string $var_id): bool
    {
        if ($assertion instanceof Truthy || $assertion instanceof NonEmpty) {
            return $type->isFalsy();
        }

        if ($assertion instanceof Falsy || $assertion instanceof Empty_) {
            // an object of a class or interface may be a falsy one of a child class, and empty() is true for an
            // offset or a magic property said not to be set, whatever reading it gives
            return AtomicKind::isSingleValue($type)
                && $type->isTruthy()
                && ($assertion instanceof Falsy || (!str_ends_with($var_id, ']') && !str_contains($var_id, '->')));
        }

        if (!$type instanceof TNull) {
            return false;
        }

        if ($assertion instanceof IsNotType) {
            // not being of a type that is not known says nothing
            return $assertion->type instanceof TNull && $assertion->comparand === null;
        }

        if ($assertion instanceof IsIsset || $assertion instanceof IsEqualIsset) {
            // isset() of an ArrayAccess offset only calls offsetExists(): offsetGet() may return null
            return !str_ends_with($var_id, ']');
        }

        if ($assertion instanceof IsGreaterThan
            || $assertion instanceof IsGreaterThanOrEqualTo
            || $assertion instanceof IsLessThan
            || $assertion instanceof IsLessThanOrEqualTo
        ) {
            return $assertion->doesFilterNullOrFalse();
        }

        return $assertion instanceof NonEmptyCountable
            || $assertion instanceof HasArrayValue
            || $assertion instanceof HasExactCount
            || $assertion instanceof HasAtLeastCount
            || $assertion instanceof IsCountable
            || $assertion instanceof HasMethod
            || $assertion instanceof IsClassEqual
            || $assertion instanceof IsAClass
            || $assertion instanceof PassesCtype;
    }

    /**
     * @psalm-pure
     */
    private static function getCommonInArrayHaystack(Clause $clause): ?string
    {
        $haystack = null;
        foreach ($clause->possibilities as $var => $assertions) {
            if (str_starts_with($var, '*')) {
                return null;
            }

            foreach ($assertions as $assertion) {
                if (!$assertion instanceof InArray
                    || $assertion->haystack === null
                    || str_starts_with($assertion->haystack, '*')
                    || ($haystack !== null && $haystack !== $assertion->haystack)
                ) {
                    return null;
                }
                $haystack = $assertion->haystack;
            }
        }

        return $haystack;
    }

    /**
     * Look for clauses with only one possible value
     *
     * doesn't infer the "unset" correctly
     *
     * @psalm-suppress MoreSpecificReturnType
     * @param list<Clause>  $clauses
     * @param array<string, bool> $cond_referenced_var_ids
     * @param array<string, array<int, array<int, Assertion>>> $active_truths
     * @return array<string, list<list<Assertion>>>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getTruthsFromFormula(
        array $clauses,
        ?int $creating_conditional_id = null,
        array &$cond_referenced_var_ids = [],
        array &$active_truths = [],
    ): array {
        $truths = [];
        $active_truths = [];
        $active_candidates = [];

        foreach ($clauses as $clause) {
            if (!$clause->reconcilable) {
                continue;
            }

            // If every alternative looks for a value in the same array, a match implies that array is not empty.
            $haystack = self::getCommonInArrayHaystack($clause);
            if ($haystack !== null) {
                $truths[$haystack][] = [new NonEmptyCountable(false)];
            }

            if (count($clause->possibilities) !== 1) {
                continue;
            }

            foreach ($clause->possibilities as $var => $possible_types) {
                if (str_starts_with($var, '*')) {
                    continue;
                }

                // if there's only one active clause, return all the non-negation clause members ORed together
                $things_that_can_be_said = array_values($possible_types);

                if ($clause->generated && count($possible_types) > 1) {
                    unset($cond_referenced_var_ids[$var]);
                }

                // every clause of the variable is true: `(X || A) && (X || B)` doesn't forget the first one
                if (isset($truths[$var]) && !isset($clause->redefined_vars[$var])) {
                    $truths[$var][] = $things_that_can_be_said;
                } else {
                    $truths[$var] = [$things_that_can_be_said];
                }

                if ($creating_conditional_id && $creating_conditional_id === $clause->creating_conditional_id) {
                    if ($clause->from_call_assertions) {
                        $active_candidates[$var][$clause->creating_object_id][count($truths[$var]) - 1]
                            = $things_that_can_be_said;
                    } else {
                        $active_truths[$var][count($truths[$var]) - 1] = $things_that_can_be_said;
                    }
                }
            }
        }

        foreach ($active_candidates as $var => $by_creator) {
            foreach ($by_creator as $candidates) {
                if (count($candidates) === 1) {
                    $active_truths[$var] = ($active_truths[$var] ?? []) + $candidates;
                }
            }
        }

        foreach ($truths as $var => $anded_types) {
            if (!self::assertsAnArray($anded_types)) {
                continue;
            }

            foreach ($anded_types as $key => $orred_types) {
                // due to type collapsing, the negation of a specific array can't be applied: next to an array type
                // the variable is asserted to have, it stands for what is not an array at all (the arrays it allows
                // can't be told apart from that type), and otherwise the group says nothing, as dropping only the
                // negation would narrow more than the condition allows. The negation of any array
                // (`$a is list || $a is not array`) is applied.
                $has_array_type = false;
                $negated_array_indexes = [];

                foreach ($orred_types as $index => $assertion) {
                    $array_type = self::getArrayType($assertion);

                    if ($array_type === null) {
                        continue;
                    }

                    if (!$assertion->isNegation()) {
                        $has_array_type = $has_array_type || $assertion instanceof IsType;
                    } elseif (count($orred_types) === 1 || !self::isAnyArray($array_type)) {
                        $negated_array_indexes[] = $index;
                    }
                }

                if ($negated_array_indexes === []) {
                    continue;
                }

                if (!$has_array_type) {
                    unset($truths[$var][$key]);
                    continue;
                }

                $not_an_array = (new IsType(new TArray([Type::getArrayKey(), Type::getMixed()])))->getNegation();

                foreach ($negated_array_indexes as $index) {
                    $truths[$var][$key][$index] = $not_an_array;
                }
            }
        }

        /** @psalm-suppress LessSpecificReturnStatement */
        return $truths;
    }

    /**
     * @param list<list<Assertion>> $anded_types
     * @psalm-capabilities read-props
     */
    private static function assertsAnArray(array $anded_types): bool
    {
        foreach ($anded_types as $orred_types) {
            foreach ($orred_types as $assertion) {
                if (!$assertion->isNegation() && self::getArrayType($assertion) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getArrayType(Assertion $assertion): TArray|TKeyedArray|null
    {
        if (!isset($assertion->type)) {
            return null;
        }

        return $assertion->type instanceof TArray || $assertion->type instanceof TKeyedArray ? $assertion->type : null;
    }

    /**
     * @psalm-pure
     */
    private static function isAnyArray(TArray|TKeyedArray $type): bool
    {
        return $type instanceof TArray
            && $type->type_params[0]->isArrayKey()
            && $type->type_params[1]->isMixed();
    }

    /**
     * @param non-empty-list<Clause>  $clauses
     * @return list<Clause>
     * @psalm-pure
     */
    public static function groupImpossibilities(array $clauses): array
    {
        $complexity = 1;

        $seed_clauses = [];

        $clause = array_pop($clauses);

        if (!$clause->wedge) {
            if ($clause->impossibilities === null) {
                throw new UnexpectedValueException('$clause->impossibilities should not be null');
            }

            foreach ($clause->impossibilities as $var => $impossible_types) {
                foreach ($impossible_types as $impossible_type) {
                    $seed_clause = new Clause(
                        [$var => [(string)$impossible_type => $impossible_type]],
                        $clause->creating_conditional_id,
                        $clause->creating_object_id,
                    );

                    $seed_clauses[] = $seed_clause;

                    ++$complexity;
                }
            }
        }

        if (!$clauses || !$seed_clauses) {
            return $seed_clauses;
        }

        self::checkCombinations(count($seed_clauses), $clauses);

        while ($clauses) {
            $clause = array_pop($clauses);

            $new_clauses = [];

            if ($clause->impossibilities === null) {
                throw new UnexpectedValueException('$clause->impossibilities should not be null');
            }

            // the same impossibility is added to every seed clause: stringify it once
            $impossible_type_strings = [];

            foreach ($clause->impossibilities as $var => $impossible_types) {
                foreach ($impossible_types as $index => $impossible_type) {
                    $impossible_type_strings[$var][$index] = (string) $impossible_type;
                }
            }

            // a seed clause that already has one of the impossibilities stays as it is: adding any other one
            // only gives a clause it subsumes, and those double the clauses with every clause grouped. So does adding
            // one to another seed clause when the result holds a kept clause
            $kept_seed_clauses = [];

            foreach ($seed_clauses as $seed_index => $grouped_clause) {
                foreach ($impossible_type_strings as $var => $var_impossible_type_strings) {
                    foreach ($var_impossible_type_strings as $impossible_type_string) {
                        if (isset($grouped_clause->possibilities[$var][$impossible_type_string])) {
                            $kept_seed_clauses[$seed_index] = new Clause(
                                $grouped_clause->possibilities,
                                $grouped_clause->creating_conditional_id,
                                $clause->creating_object_id,
                                false,
                                true,
                                true,
                                [],
                            );

                            continue 3;
                        }
                    }
                }
            }

            foreach ($seed_clauses as $seed_index => $grouped_clause) {
                if (isset($kept_seed_clauses[$seed_index])) {
                    $new_clauses[] = $kept_seed_clauses[$seed_index];

                    ++$complexity;

                    continue;
                }

                foreach ($clause->impossibilities as $var => $impossible_types) {
                    foreach ($impossible_types as $index => $impossible_type) {
                        $impossible_type_string = $impossible_type_strings[$var][$index];
                        $new_clause_possibilities = $grouped_clause->possibilities;

                        // `$a || !$a` is always true
                        foreach ($new_clause_possibilities[$var] ?? [] as $possibility) {
                            if ($impossible_type->isNegationOf($possibility)) {
                                continue 2;
                            }
                        }

                        $new_clause_possibilities[$var][$impossible_type_string] = $impossible_type;

                        $new_clause = new Clause(
                            $new_clause_possibilities,
                            $grouped_clause->creating_conditional_id,
                            $clause->creating_object_id,
                            false,
                            true,
                            true,
                            [],
                        );

                        foreach ($kept_seed_clauses as $kept_seed_clause) {
                            if ($new_clause->contains($kept_seed_clause)) {
                                continue 2;
                            }
                        }

                        $new_clauses[] = $new_clause;

                        ++$complexity;

                        if ($complexity > self::MAX_COMBINATIONS) {
                            Perf\Collector::cap('algebra.group_impossibilities.complexity');

                            throw new ComplicatedExpressionException();
                        }
                    }
                }
            }

            $seed_clauses = $new_clauses;
        }

        return $seed_clauses;
    }

    /**
     * @param list<Clause> $clauses the clauses to group with the seed clauses, negated or not
     * @throws ComplicatedExpressionException if grouping them could make too many clauses
     * @psalm-pure
     */
    private static function checkCombinations(int $seed_clause_count, array $clauses): void
    {
        $complexity_upper_bound = $seed_clause_count;

        foreach ($clauses as $clause) {
            $i = 0;
            foreach ($clause->possibilities as $p) {
                $i += count($p);
            }

            $complexity_upper_bound *= $i;

            if ($complexity_upper_bound > self::MAX_COMBINATIONS) {
                Perf\Collector::cap('algebra.group_impossibilities.upper_bound');

                throw new ComplicatedExpressionException();
            }
        }
    }

    /**
     * @param list<Clause>  $left_clauses
     * @param list<Clause>  $right_clauses
     * @return list<Clause>
     * @psalm-pure
     */
    public static function combineOredClauses(
        array $left_clauses,
        array $right_clauses,
        int $conditional_object_id,
    ): array {
        if ($left_clauses === [] || $right_clauses === []) {
            return [new Clause([], $conditional_object_id, $conditional_object_id, true)];
        }

        // each pair of clauses makes a clause, and simplifyCNF() gives up on more than MAX_COMBINATIONS of them
        if (count($left_clauses) * count($right_clauses) > self::MAX_COMBINATIONS) {
            Perf\Collector::cap('algebra.combine_ored_clauses');

            return [new Clause([], $conditional_object_id, $conditional_object_id, true)];
        }

        // operands with several clauses give the same clause for several pairs: an || chain of k such operands
        // would otherwise grow to 2^k clauses, so they are keyed by hash
        $clauses = [];
        $has_wedge = false;

        foreach ($left_clauses as $left_clause) {
            foreach ($right_clauses as $right_clause) {
                if ($left_clause->wedge && $right_clause->wedge) {
                    // handled below
                    $has_wedge = true;
                    continue;
                }

                /** @var  array<string, non-empty-array<string, Assertion>> */
                $possibilities = [];

                $can_reconcile = true;

                if ($left_clause->wedge ||
                    $right_clause->wedge ||
                    !$left_clause->reconcilable ||
                    !$right_clause->reconcilable
                ) {
                    $can_reconcile = false;
                }

                foreach ($left_clause->possibilities as $var => $possible_types) {
                    // the right side assigned the variable, or the variable holding the array or object
                    if ($right_clause->redefined_vars !== []
                        && (isset($right_clause->redefined_vars[$var])
                            || isset($right_clause->redefined_vars[substr($var, 0, strcspn($var, '[-'))]))
                    ) {
                        // the left disjunct is about the previous value: the clause no longer lists all disjuncts
                        $can_reconcile = false;

                        continue;
                    }

                    $possibilities[$var] = $possible_types;
                }

                foreach ($right_clause->possibilities as $var => $possible_types) {
                    if (isset($possibilities[$var])) {
                        $possibilities[$var] += $possible_types;
                    } else {
                        $possibilities[$var] = $possible_types;
                    }
                }

                foreach ($possibilities as $var_possibilities) {
                    if (count($var_possibilities) === 2) {
                        $vals = array_values($var_possibilities);
                        if ($vals[0]->isNegationOf($vals[1])) {
                            continue 2;
                        }
                    }

                    if (count($var_possibilities) > 1 && self::boundsCoverEveryNumber($var_possibilities)) {
                        continue 2;
                    }
                }

                $creating_conditional_id =
                    $right_clause->creating_conditional_id === $left_clause->creating_conditional_id
                    ? $right_clause->creating_conditional_id
                    : $conditional_object_id;

                $clause = new Clause(
                    $possibilities,
                    $creating_conditional_id,
                    $creating_conditional_id,
                    false,
                    $can_reconcile,
                    $right_clause->generated
                        || $left_clause->generated
                        || count($left_clauses) > 1
                        || count($right_clauses) > 1,
                    [],
                );

                $clauses[$clause->hash] ??= $clause;
            }
        }

        $clauses = array_values($clauses);

        if ($has_wedge) {
            $clauses[] = new Clause([], $conditional_object_id, $conditional_object_id, true);
        }

        return $clauses;
    }

    /**
     * Whether a lower and an upper bound among the disjuncts on one variable leave out no number, nor null, false or
     * true, which compare as bools: such a clause (`$x >= 10 || $x <= 40`) is true for every value but NaN and some
     * non-numeric strings (`"5x" >= 9` and `"5x" <= 10` are both false). An || of && of ranges
     * (`$x >= 10 && $x <= 20 || $x >= 30 && $x <= 40 || ...`) would otherwise give 2^n clauses, all but n + 1 of them
     * of this kind.
     *
     * @param array<string, Assertion> $var_possibilities
     * @psalm-pure
     */
    private static function boundsCoverEveryNumber(array $var_possibilities): bool
    {
        $lowest_lower = null;
        $lower_inclusive = false;
        $highest_upper = null;
        $upper_inclusive = false;
        // null > -1 and null < 0 are both false, as are true > 19 and true < 21
        $covers_null = false;
        $covers_true = false;

        foreach ($var_possibilities as $assertion) {
            if ($assertion instanceof IsGreaterThan || $assertion instanceof IsGreaterThanOrEqualTo) {
                // a bound only implied by the condition (not equivalent to it) may be false for any value,
                // so only the other bounds can make the clause a tautology
                if (!$assertion->is_negatable) {
                    continue;
                }

                $inclusive = $assertion instanceof IsGreaterThanOrEqualTo;
                $covers_null = $covers_null || !$assertion->doesFilterNullOrFalse();
                $covers_true = $covers_true || $inclusive || $assertion->value === 0;

                if ($lowest_lower === null
                    || $assertion->value < $lowest_lower
                    || ($assertion->value === $lowest_lower && $inclusive)
                ) {
                    $lowest_lower = $assertion->value;
                    $lower_inclusive = $inclusive;
                }
            } elseif ($assertion instanceof IsLessThan || $assertion instanceof IsLessThanOrEqualTo) {
                if (!$assertion->is_negatable) {
                    continue;
                }

                $inclusive = $assertion instanceof IsLessThanOrEqualTo;
                $covers_null = $covers_null || !$assertion->doesFilterNullOrFalse();
                $covers_true = $covers_true || ($inclusive && $assertion->value !== 0);

                if ($highest_upper === null
                    || $assertion->value > $highest_upper
                    || ($assertion->value === $highest_upper && $inclusive)
                ) {
                    $highest_upper = $assertion->value;
                    $upper_inclusive = $inclusive;
                }
            }
        }

        return $covers_null
            && $covers_true
            && $lowest_lower !== null
            && $highest_upper !== null
            && ($lowest_lower < $highest_upper
                || ($lowest_lower === $highest_upper && ($lower_inclusive || $upper_inclusive)));
    }

    /**
     * Negates a set of clauses
     * negateClauses([$a || $b]) => !$a && !$b
     * negateClauses([$a, $b]) => !$a || !$b
     * negateClauses([$a, $b || $c]) =>
     *   (!$a || !$b) &&
     *   (!$a || !$c)
     * negateClauses([$a, $b || $c, $d || $e || $f]) =>
     *   (!$a || !$b || !$d) &&
     *   (!$a || !$b || !$e) &&
     *   (!$a || !$b || !$f) &&
     *   (!$a || !$c || !$d) &&
     *   (!$a || !$c || !$e) &&
     *   (!$a || !$c || !$f)
     *
     * A clause that can't be reconciled doesn't list all its disjuncts (`$a === null || !f($a)`, with f() asserting
     * nothing when false), and an equality with a non-literal value can't be negated: the negation of what is left
     * is only implied by the negation of the formula, so a wedge is added, which keeps negating it again from
     * asserting anything. With $exact, such clauses are left out instead, which gives a formula that implies the
     * negation, as is needed to prove that a condition can never be true.
     *
     * @param list<Clause>  $clauses
     * @return non-empty-list<Clause>
     */
    public static function negateFormula(array $clauses, bool $exact = false): array
    {
        // give up on a formula that is too complicated before negating all its clauses: groupImpossibilities() starts
        // from the last one. With $exact, only the negations tell which clauses are left out
        if (!$exact && count($clauses) > 1) {
            $last_clause = array_pop($clauses)->calculateNegation();

            $seeds = $last_clause->wedge ? [] : $last_clause->impossibilities ?? [];

            self::checkCombinations(count($seeds, COUNT_RECURSIVE) - count($seeds), $clauses);

            $clauses[] = $last_clause;
        }

        $clauses_with_impossibilities = [];
        $partial = false;

        foreach ($clauses as $clause) {
            $negated_clause = $clause->calculateNegation();

            if (!$clause->reconcilable || $negated_clause->partial_negation) {
                if ($exact) {
                    continue;
                }

                $partial = true;
            }

            $clauses_with_impossibilities[] = $negated_clause;
        }

        $negated = $clauses_with_impossibilities !== []
            ? self::groupImpossibilities($clauses_with_impossibilities)
            : [];

        if (count($clauses_with_impossibilities) === 1 && count($negated) <= self::MAX_FORMULA_CLAUSES) {
            // the unit clauses of one negated clause: simplifyCNF() would only drop duplicates
            $negated_by_hash = [];

            foreach ($negated as $negated_clause) {
                $negated_by_hash[$negated_clause->hash] = $negated_clause;
            }

            $negated = array_values($negated_by_hash);
        } else {
            $negated = self::simplifyCNF($negated);
        }

        if (!$negated || $partial) {
            $cond_id = self::$synthetic_id--;
            $negated[] = new Clause([], $cond_id, $cond_id, true);
        }

        return $negated;
    }
}
