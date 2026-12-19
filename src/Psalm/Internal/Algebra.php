<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Exception\ComplicatedExpressionException;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\Any;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\InArray;
use Psalm\Storage\Assertion\IsGreaterThan;
use Psalm\Storage\Assertion\IsGreaterThanOrEqualTo;
use Psalm\Storage\Assertion\IsIdentical;
use Psalm\Storage\Assertion\IsLessThan;
use Psalm\Storage\Assertion\IsLessThanOrEqualTo;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\NonEmptyCountable;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Type;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TResource;
use UnexpectedValueException;

use function array_filter;
use function array_key_first;
use function array_keys;
use function array_pop;
use function array_values;
use function assert;
use function count;
use function in_array;
use function str_starts_with;
use function strcspn;
use function substr;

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

            if ($new_orred_types) {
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

        // avoid strict duplicates
        foreach ($clauses as $clause) {
            $cloned_clauses[$clause->hash] = $clause;
        }

        // the loop below only removes possibilities: one that no clause has now is never found
        $present_possibilities = [];

        foreach ($cloned_clauses as $clause) {
            foreach ($clause->possibilities as $var_id => $var_possibilities) {
                foreach ($var_possibilities as $possibility_key => $_) {
                    $present_possibilities[$var_id][$possibility_key] = true;
                }
            }
        }

        // remove impossible types
        foreach ($cloned_clauses as $clause_a_hash => $clause_a) {
            if (!$clause_a->reconcilable || $clause_a->wedge) {
                continue;
            }
            $clause_a_count = count($clause_a->possibilities);
            $clause_var = array_key_first($clause_a->possibilities);

            if ($clause_var === null || $clause_a_count !== 1 || count($clause_a->possibilities[$clause_var]) !== 1) {
                $clause_a_keys = array_keys($clause_a->possibilities);

                foreach ($cloned_clauses as $clause_b) {
                    if ($clause_a === $clause_b || !$clause_b->reconcilable || $clause_b->wedge) {
                        continue;
                    }

                    // the same count and first key are needed for the same keys, and are cheaper to compare
                    if (count($clause_b->possibilities) === $clause_a_count
                        && array_key_first($clause_b->possibilities) === $clause_var
                        && ($clause_a_count === 1 || $clause_a_keys === array_keys($clause_b->possibilities))
                    ) {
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
                            unset($cloned_clauses[$clause_a_hash]);

                            $clause_a = $clause_a->removePossibilities($opposing_keys[0]);

                            if (!$clause_a) {
                                continue 2;
                            }

                            $cloned_clauses[$clause_a->hash] = $clause_a;
                            $clause_a_hash = $clause_a->hash;
                            $clause_a_keys = array_keys($clause_a->possibilities);
                            $clause_a_count = count($clause_a_keys);
                            $clause_var = array_key_first($clause_a->possibilities);
                        }
                    }
                }

                continue;
            }

            $only_possibilities = $clause_a->possibilities[$clause_var];
            $only_key = array_key_first($only_possibilities);
            $only_type = $only_possibilities[$only_key];

            // the key is the string of the assertion: for the commonest ones, that of the negation follows from it
            $negated_clause_type_string = match (true) {
                $only_type instanceof IsType, $only_type instanceof IsIdentical, $only_type instanceof Falsy
                    => '!' . $only_key,
                $only_type instanceof IsNotType, $only_type instanceof IsNotIdentical, $only_type instanceof Truthy
                    => substr($only_key, 1),
                default => (string) $only_type->getNegation(),
            };
            $remove_negation = isset($present_possibilities[$clause_var][$negated_clause_type_string]);

            // a variable that is an object, a scalar, an array, an iterable, a callable or a resource is not null
            $remove_null = isset($present_possibilities[$clause_var]['null'])
                && $only_type instanceof IsType
                && ($only_type->type instanceof TNamedObject
                    || $only_type->type instanceof TObject
                    || $only_type->type instanceof Scalar
                    || $only_type->type instanceof TArray
                    || $only_type->type instanceof TKeyedArray
                    || $only_type->type instanceof TIterable
                    || $only_type->type instanceof TCallable
                    || $only_type->type instanceof TResource);

            if (!$remove_negation && !$remove_null) {
                continue;
            }

            foreach ($cloned_clauses as $clause_b_hash => $clause_b) {
                if ($clause_a === $clause_b || !$clause_b->reconcilable || $clause_b->wedge) {
                    continue;
                }

                if (isset($clause_b->possibilities[$clause_var])) {
                    $clause_var_possibilities = $clause_b->possibilities[$clause_var];
                    $has_negation = $remove_negation && isset($clause_var_possibilities[$negated_clause_type_string]);
                    $has_null = $remove_null && isset($clause_var_possibilities['null']);

                    if ($has_negation || $has_null) {
                        if ($has_negation) {
                            unset($clause_var_possibilities[$negated_clause_type_string]);
                        }

                        if ($has_null) {
                            unset($clause_var_possibilities['null']);
                        }

                        if (!$clause_var_possibilities) {
                            $updated_clause = $clause_b->removePossibilities($clause_var);

                            // nothing is left of the clause: it contradicts the unit clause, and both stay
                            // for the reconciler to find the contradiction
                            if (!$updated_clause) {
                                continue;
                            }

                            unset($cloned_clauses[$clause_b_hash]);

                            $cloned_clauses[$updated_clause->hash] = $updated_clause;
                        } else {
                            unset($cloned_clauses[$clause_b_hash]);

                            $updated_clause = $clause_b->addPossibilities(
                                $clause_var,
                                $clause_var_possibilities,
                            );

                            $cloned_clauses[$updated_clause->hash] = $updated_clause;
                        }
                    }
                }
            }
        }

        // a clause contains another only if it has the other's first possibility
        $containable_clauses = [];
        $clauses_without_possibilities = [];

        foreach ($cloned_clauses as $clause_b) {
            if (!$clause_b->reconcilable || $clause_b->wedge) {
                continue;
            }

            $first_var_id = array_key_first($clause_b->possibilities);

            if ($first_var_id === null) {
                $clauses_without_possibilities[] = $clause_b;
            } else {
                $first_possibility_key = array_key_first($clause_b->possibilities[$first_var_id]);
                $containable_clauses[$first_var_id][$first_possibility_key][] = $clause_b;
            }
        }

        $simplified_clauses = [];

        foreach ($cloned_clauses as $clause_a) {
            if (!$clause_a->wedge) {
                foreach ($clauses_without_possibilities as $clause_b) {
                    if ($clause_a !== $clause_b && $clause_a->contains($clause_b)) {
                        continue 2;
                    }
                }

                foreach ($clause_a->possibilities as $var_id => $var_possibilities) {
                    foreach ($var_possibilities as $possibility_key => $_) {
                        foreach ($containable_clauses[$var_id][$possibility_key] ?? [] as $clause_b) {
                            if ($clause_a !== $clause_b && $clause_a->contains($clause_b)) {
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

            // two clauses on one variable resolve to a clause without possibilities, which would have made both
            // redundant above: only a pair with a clause on several variables can remove a resolvent
            $all_indexes = array_keys($clauses);
            $several_variables_indexes = array_keys(array_filter(
                $clauses,
                static fn(Clause $clause): bool => count($clause->possibilities) > 1,
            ));

            for ($i = 0; $i < $clause_count; $i++) {
                $clause_a = $clauses[$i];

                if (!$clause_a->reconcilable || $clause_a->wedge || !isset($simplified_clauses[$clause_a->hash])) {
                    continue;
                }

                $other_indexes = count($clause_a->possibilities) > 1 ? $all_indexes : $several_variables_indexes;

                foreach ($other_indexes as $k) {
                    if ($k <= $i) {
                        continue;
                    }

                    $clause_b = $clauses[$k];

                    // a clause that was removed as a resolvent is no parent of another resolvent
                    if (!$clause_b->reconcilable || $clause_b->wedge || !isset($simplified_clauses[$clause_b->hash])) {
                        continue;
                    }

                    $common_negated_keys = [];

                    foreach ($clause_a->possibilities as $common_key => $a_possibilities) {
                        if (!isset($clause_b->possibilities[$common_key]) || count($a_possibilities) !== 1) {
                            continue;
                        }

                        $b_possibilities = $clause_b->possibilities[$common_key];

                        if (count($b_possibilities) === 1
                            && $a_possibilities[array_key_first($a_possibilities)]->isNegationOf(
                                $b_possibilities[array_key_first($b_possibilities)],
                            )
                        ) {
                            $common_negated_keys[] = $common_key;
                        }
                    }

                    // the resolvent of clauses that clash on two keys is a tautology
                    if (count($common_negated_keys) === 1) {
                        $new_possibilities = [];

                        foreach ($clause_a->possibilities as $var_id => $possibilities) {
                            if (in_array($var_id, $common_negated_keys, true)) {
                                continue;
                            }

                            if (!isset($new_possibilities[$var_id])) {
                                $new_possibilities[$var_id] = $possibilities;
                            } else {
                                $new_possibilities[$var_id] += $possibilities;
                            }
                        }

                        foreach ($clause_b->possibilities as $var_id => $possibilities) {
                            if (in_array($var_id, $common_negated_keys, true)) {
                                continue;
                            }

                            if (!isset($new_possibilities[$var_id])) {
                                $new_possibilities[$var_id] = $possibilities;
                            } else {
                                $new_possibilities[$var_id] += $possibilities;
                            }
                        }

                        $conflict_clause = (new Clause(
                            $new_possibilities,
                            $clause_a->creating_conditional_id,
                            $clause_a->creating_conditional_id,
                            false,
                            true,
                            true,
                            [],
                        ));

                        // a resolvent on one variable (`$c is A || $c is B`) says more than its parents, which each
                        // name another variable: only the reconciler can use it
                        if (count($new_possibilities) > 1) {
                            unset($simplified_clauses[$conflict_clause->hash]);
                        }
                    }
                }
            }
        }

        return array_values($simplified_clauses);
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

        if ($clauses === []) {
            return [];
        }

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

                // if there's only one possible type, return it
                if (count($possible_types) === 1) {
                    $possible_type = array_pop($possible_types);

                    if (isset($truths[$var]) && !isset($clause->redefined_vars[$var])) {
                        $truths[$var][] = [$possible_type];
                    } else {
                        $truths[$var] = [[$possible_type]];
                    }

                    if ($creating_conditional_id && $creating_conditional_id === $clause->creating_conditional_id) {
                        if (!isset($active_truths[$var])) {
                            $active_truths[$var] = [];
                        }

                        $active_truths[$var][count($truths[$var]) - 1] = [$possible_type];
                    }
                } else {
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
                        $active_truths[$var] ??= [];
                        $active_truths[$var][count($truths[$var]) - 1] = $things_that_can_be_said;
                    }
                }
            }
        }

        foreach ($truths as $var => $anded_types) {
            $has_list_or_array = false;
            foreach ($anded_types as $orred_types) {
                foreach ($orred_types as $assertion) {
                    if ($assertion->isNegation()) {
                        continue;
                    }

                    if (!isset($assertion->type)) {
                        continue;
                    }

                    if ($assertion->type instanceof TArray
                        || $assertion->type instanceof TKeyedArray) {
                        $has_list_or_array = true;
                        // list/array are collapsed, therefore there can only be 1 and we can abort
                        // otherwise we would have to remove them all individually
                        // e.g. array<string, string> cannot be array<int, float>
                        break 2;
                    }
                }
            }

            if ($has_list_or_array === false) {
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
                    if (!isset($assertion->type)
                        || !($assertion->type instanceof TArray || $assertion->type instanceof TKeyedArray)
                    ) {
                        continue;
                    }

                    if (!$assertion->isNegation()) {
                        $has_array_type = $has_array_type || $assertion instanceof IsType;
                    } elseif (count($orred_types) === 1 || !self::isAnyArray($assertion->type)) {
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

        $complexity_upper_bound = count($seed_clauses);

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

                        if (isset($new_clause_possibilities[$var])) {
                            $new_clause_possibilities[$var][$impossible_type_string] = $impossible_type;

                            foreach ($new_clause_possibilities[$var] as $ak => $av) {
                                foreach ($new_clause_possibilities[$var] as $bk => $bv) {
                                    if ($ak === $bk) {
                                        break;
                                    }

                                    /**
                                     * @psalm-suppress LooseEqualityComparison PHP turns the numeric key of a literal
                                     * int into an int
                                     */
                                    if ($ak != $impossible_type_string && $bk != $impossible_type_string) {
                                        continue;
                                    }

                                    if ($av->isNegationOf($bv)) {
                                        continue 3;
                                    }
                                }
                            }
                        } else {
                            $new_clause_possibilities[$var] = [$impossible_type_string => $impossible_type];
                        }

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
        // each pair of clauses makes a clause, and simplifyCNF() gives up on more than MAX_COMBINATIONS of them
        if (count($left_clauses) * count($right_clauses) > self::MAX_COMBINATIONS) {
            Perf\Collector::cap('algebra.combine_ored_clauses');

            return [new Clause([], $conditional_object_id, $conditional_object_id, true)];
        }

        $clauses = [];
        // operands with several clauses give the same clause for several pairs: an || chain of k such operands
        // would otherwise grow to 2^k clauses
        $clause_hashes = [];

        $all_wedges = true;
        $has_wedge = false;

        foreach ($left_clauses as $left_clause) {
            foreach ($right_clauses as $right_clause) {
                $all_wedges = $all_wedges && ($left_clause->wedge && $right_clause->wedge);
                $has_wedge = $has_wedge || ($left_clause->wedge && $right_clause->wedge);
            }
        }

        if ($all_wedges) {
            return [new Clause([], $conditional_object_id, $conditional_object_id, true)];
        }

        foreach ($left_clauses as $left_clause) {
            foreach ($right_clauses as $right_clause) {
                if ($left_clause->wedge && $right_clause->wedge) {
                    // handled below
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
                    if (isset($right_clause->redefined_vars[$var])
                        || isset($right_clause->redefined_vars[substr($var, 0, strcspn($var, '[-'))])
                    ) {
                        // the left disjunct is about the previous value: the clause no longer lists all disjuncts
                        $can_reconcile = false;

                        continue;
                    }

                    if (isset($possibilities[$var])) {
                        $possibilities[$var] += $possible_types;
                    } else {
                        $possibilities[$var] = $possible_types;
                    }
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

                if (!isset($clause_hashes[$clause->hash])) {
                    $clause_hashes[$clause->hash] = true;
                    $clauses[] = $clause;
                }
            }
        }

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

        unset($clauses);

        if (!$clauses_with_impossibilities) {
            $cond_id = self::$synthetic_id--;
            return [new Clause([], $cond_id, $cond_id, true)];
        }

        $impossible_clauses = self::groupImpossibilities($clauses_with_impossibilities);

        if (!$impossible_clauses) {
            $cond_id = self::$synthetic_id--;
            return [new Clause([], $cond_id, $cond_id, true)];
        }

        if (count($clauses_with_impossibilities) === 1
            && count($impossible_clauses) <= self::MAX_FORMULA_CLAUSES
        ) {
            // the unit clauses of one negated clause: simplifyCNF() would only drop duplicates
            $negated = [];

            foreach ($impossible_clauses as $impossible_clause) {
                $negated[$impossible_clause->hash] = $impossible_clause;
            }

            $negated = array_values($negated);
        } else {
            $negated = self::simplifyCNF($impossible_clauses);
        }

        if (!$negated) {
            $cond_id = self::$synthetic_id--;
            return [new Clause([], $cond_id, $cond_id, true)];
        }

        if ($partial) {
            $cond_id = self::$synthetic_id--;
            $negated[] = new Clause([], $cond_id, $cond_id, true);
        }

        return $negated;
    }
}
