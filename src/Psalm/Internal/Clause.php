<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\Any;
use Psalm\Storage\Assertion\ArrayKeyExists;
use Psalm\Storage\Assertion\HasExactCount;
use Psalm\Storage\Assertion\InArray;
use Psalm\Storage\Assertion\IsClassEqual;
use Psalm\Storage\Assertion\IsEqualIsset;
use Psalm\Storage\Assertion\IsIdentical;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Storage\Assertion\IsLooselyEqual;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotLooselyEqual;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\NestedAssertions;
use Psalm\Storage\Assertion\NonEmpty;
use Psalm\Storage\Assertion\NotInArray;
use Psalm\Storage\Assertion\NotNestedAssertions;
use Psalm\Storage\ImmutableNonCloneableTrait;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Stringable;

use function array_diff_key;
use function array_keys;
use function assert;
use function count;
use function hash;
use function implode;
use function ksort;
use function reset;
use function serialize;
use function str_starts_with;
use function substr;

/**
 * @internal
 * @psalm-immutable
 */
final class Clause implements Stringable
{
    use ImmutableNonCloneableTrait;

    public int $creating_object_id;

    /**
     * An array of strings of the form
     * [
     *     '$a' => ['falsy'],
     *     '$b' => ['!falsy'],
     *     '$c' => ['!null'],
     *     '$d' => ['string', 'int']
     * ]
     *
     * representing the formula
     *
     * !$a || $b || $c !== null || is_string($d) || is_int($d)
     *
     * Every assertion is keyed by its string form, which is how clauses are compared
     * (see {@see Clause::contains()} and {@see Algebra::simplifyCNF()}).
     *
     * @var array<string, non-empty-array<string, Assertion>>
     */
    public array $possibilities;

    /**
     * An array of things that are not true
     * [
     *     '$a' => ['!falsy'],
     *     '$b' => ['falsy'],
     *     '$c' => ['null'],
     *     '$d' => ['!string', '!int']
     * ]
     * represents the formula
     *
     * $a && !$b && $c === null && !is_string($d) && !is_int($d)
     *
     * @var array<string, non-empty-list<Assertion>>|null
     */
    public ?array $impossibilities = null;

    /**
     * Whether some possibilities couldn't be negated, and are missing from the impossibilities
     */
    public bool $partial_negation = false;

    public bool $wedge;

    public bool $reconcilable;

    public string $hash;

    /**
     * Whether the clause is one of the assertions a call declares for its result. Several assertions of one call on
     * a variable are one guard, so none of them is reported as redundant on its own.
     */
    public bool $from_call_assertions = false;

    /**
     * @param array<string, non-empty-array<string, Assertion>>  $possibilities
     * @param array<string, bool> $redefined_vars
     */
    public function __construct(
        array $possibilities,
        public int $creating_conditional_id,
        int $creating_object_id,
        bool $wedge = false,
        bool $reconcilable = true,
        public bool $generated = false,
        public array $redefined_vars = [],
        bool $from_call_assertions = false,
    ) {
        if ($wedge) {
            $this->hash = 'w' . $creating_object_id;
        } else {
            if (count($possibilities) > 1) {
                ksort($possibilities);
            }

            $possibility_strings = [];

            foreach ($possibilities as $i => $v) {
                if (count($v) > 1) {
                    ksort($v);
                }
                $possibility_strings[$i] = array_keys($v);
            }

            $data = serialize($possibility_strings);

            // a clause that is not reconcilable is not the same as one with the same possibilities from another
            // condition: it also holds what the condition says about its other disjuncts
            $this->hash = ($reconcilable ? '' : 'u' . $creating_object_id . ':') . hash('xxh128', $data);
        }

        $this->possibilities = $possibilities;
        $this->wedge = $wedge;
        $this->reconcilable = $reconcilable;
        $this->creating_object_id = $creating_object_id;
        $this->from_call_assertions = $from_call_assertions;
    }

    /**
     * @psalm-mutation-free
     */
    public function contains(Clause $other_clause): bool
    {
        if (count($other_clause->possibilities) > count($this->possibilities)) {
            return false;
        }

        foreach ($other_clause->possibilities as $var => $_) {
            if (!isset($this->possibilities[$var])) {
                return false;
            }
        }

        foreach ($other_clause->possibilities as $var => $possible_types) {
            if (array_diff_key($possible_types, $this->possibilities[$var])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The string of the assertion without what only tells comparisons apart: the operand or array it was compared
     * with, the whole of a long literal string a type is checked against, and the exact type of an equality
     * (`=class-string` for `$x === $cs`)
     *
     * @psalm-pure
     */
    public static function getAssertionDisplayString(Assertion $assertion): string
    {
        if ($assertion instanceof IsIdentical) {
            return '=' . $assertion->type->getAssertionString();
        }

        if ($assertion instanceof IsNotIdentical) {
            return '!=' . $assertion->type->getAssertionString();
        }

        if ($assertion instanceof IsLooselyEqual) {
            return '~' . $assertion->type->getAssertionString();
        }

        if ($assertion instanceof IsNotLooselyEqual) {
            return '!~' . $assertion->type->getAssertionString();
        }

        if ($assertion instanceof InArray || $assertion instanceof NotInArray) {
            return (string) new ($assertion::class)($assertion->type);
        }

        if ($assertion instanceof IsType) {
            return $assertion->type->getId();
        }

        if ($assertion instanceof IsNotType) {
            return '!' . $assertion->type->getId();
        }

        return (string) $assertion;
    }

    /**
     * Whether an assertion of the clause compares with the variable or something under it, or has a nested assertion of
     * it: a change of the variable leaves the comparison unknown
     *
     * @psalm-mutation-free
     */
    public function comparesWith(string $var_id): bool
    {
        foreach ($this->possibilities as $assertions) {
            foreach ($assertions as $assertion) {
                if ($assertion instanceof IsIdentical
                    || $assertion instanceof IsNotIdentical
                    || $assertion instanceof IsLooselyEqual
                    || $assertion instanceof IsNotLooselyEqual
                ) {
                    $comparand = $assertion->comparand;
                } elseif ($assertion instanceof InArray || $assertion instanceof NotInArray) {
                    $comparand = $assertion->haystack;

                    // `$a[$k]` is another array once `$k` changes (see Algebra::getTruthsFromFormula())
                    if ($comparand !== null && ExpressionIdentifier::dependsOnVar($comparand, $var_id)) {
                        return true;
                    }
                } elseif (($assertion instanceof NestedAssertions || $assertion instanceof NotNestedAssertions)
                    && self::nestedAssertionsMention($assertion->assertions, $var_id)
                ) {
                    return true;
                } else {
                    continue;
                }

                if ($comparand !== null
                    && ($comparand === $var_id
                        || str_starts_with($comparand, $var_id . '[')
                        || str_starts_with($comparand, $var_id . '->')
                        || (str_starts_with($comparand, '#')
                            && ExpressionIdentifier::dependsOnVar($comparand, $var_id)))
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether nested assertions (what `$a = $b` in a condition says of `$b`, and of `$c` in `$a = ($b = $c)`) are
     * about the variable or something under it
     *
     * @param array<string, list<list<Assertion>>> $assertions
     * @psalm-pure
     */
    private static function nestedAssertionsMention(array $assertions, string $var_id): bool
    {
        foreach ($assertions as $nested_var_id => $anded_assertions) {
            if ($nested_var_id === $var_id || ExpressionIdentifier::dependsOnVar($nested_var_id, $var_id)) {
                return true;
            }

            foreach ($anded_assertions as $orred_assertions) {
                foreach ($orred_assertions as $assertion) {
                    if (($assertion instanceof NestedAssertions || $assertion instanceof NotNestedAssertions)
                        && self::nestedAssertionsMention($assertion->assertions, $var_id)
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function __toString(): string
    {
        $clause_strings = [];

        foreach ($this->possibilities as $var_id => $values) {
            if (str_starts_with($var_id, '*')) {
                $var_id = '<expr>';
            }

            $var_id_clauses = [];
            foreach ($values as $value) {
                $value = self::getAssertionDisplayString($value);
                if ($value === 'falsy') {
                    $var_id_clauses[] = '!'.$var_id;
                    continue;
                }

                if ($value === '!falsy') {
                    $var_id_clauses[] = $var_id;
                    continue;
                }

                $negate = false;

                if (str_starts_with($value, '!')) {
                    $negate = true;
                    $value  = substr($value, 1);
                }

                if (str_starts_with($value, '=')) {
                    $value = substr($value, 1);
                }

                if ($negate) {
                    $var_id_clauses[] = $var_id.' is not '.$value;
                    continue;
                }

                $var_id_clauses[] = $var_id.' is '.$value;
            }

            if (count($var_id_clauses) > 1) {
                $clause_strings[] = '('.implode(') || (', $var_id_clauses).')';
            } else {
                $clause_strings[] = reset($var_id_clauses);
            }
        }

        if (count($clause_strings) > 1) {
            return '(' . implode(') || (', $clause_strings) . ')';
        }

        assert($clause_strings !== []);

        return reset($clause_strings);
    }

    /**
     * What is assigned to an offset or a property of a mixed variable is not tracked, so a clause on one says nothing
     * of it. Where the variable may be unset and the clause only holds if it is set, it says that instead.
     *
     * @param array<string, bool> $mixed_vars whether each mixed variable may be unset
     * @param array<string, mixed> $tracked_var_ids the variables in scope before the condition: an item of a mixed
     *                                              variable held there is tracked, as an earlier narrowing of it
     *                                              (`isset($a[$k])`) is, and its clause is kept. So is the clause of
     *                                              an item the condition checks where it is set (see
     *                                              FormulaGenerator::getItemsCheckedWhereSet()). `[]` forgets them all
     */
    public function forgetItemsOfMixedVars(
        array $mixed_vars,
        int $cond_object_id,
        array $tracked_var_ids,
    ): self {
        $possibilities = [];

        foreach ($this->possibilities as $key => $assertions) {
            if (isset($tracked_var_ids[$key])) {
                $possibilities[$key] = $assertions;

                continue;
            }

            foreach ($mixed_vars as $mixed_var_id => $may_be_unset) {
                if (!str_starts_with($key, $mixed_var_id . '[') && !str_starts_with($key, $mixed_var_id . '-')) {
                    continue;
                }

                if (!$may_be_unset) {
                    return new self([], $cond_object_id, $cond_object_id, true);
                }

                foreach ($assertions as $assertion) {
                    if (!$assertion instanceof IsIsset
                        && !$assertion instanceof IsEqualIsset
                        && !$assertion instanceof NonEmpty
                        && !$assertion instanceof ArrayKeyExists
                    ) {
                        return new self([], $cond_object_id, $cond_object_id, true);
                    }
                }

                $possibilities[$mixed_var_id] = ['=isset' => new IsEqualIsset()];

                continue 2;
            }

            $possibilities[$key] = $assertions;
        }

        if ($possibilities === $this->possibilities) {
            return $this;
        }

        // not written in the condition, so not redundant with what is already known
        return new self(
            $possibilities,
            $this->creating_conditional_id,
            $this->creating_object_id,
            $this->wedge,
            $this->reconcilable,
            true,
            $this->redefined_vars,
            $this->from_call_assertions,
        );
    }

    /**
     * The clause with the ids of conditional $from_conditional_id replaced by $to_conditional_id, for a formula
     * reused for another conditional
     */
    public function withConditionalId(int $from_conditional_id, int $to_conditional_id): self
    {
        if ($this->creating_conditional_id !== $from_conditional_id
            && $this->creating_object_id !== $from_conditional_id
        ) {
            return $this;
        }

        $creating_conditional_id = $this->creating_conditional_id === $from_conditional_id
            ? $to_conditional_id
            : $this->creating_conditional_id;
        $creating_object_id = $this->creating_object_id === $from_conditional_id
            ? $to_conditional_id
            : $this->creating_object_id;

        // only the hash of a wedge or of a clause that is not reconcilable holds an id
        if (!$this->wedge && $this->reconcilable) {
            $clause = clone $this;
            $clause->creating_conditional_id = $creating_conditional_id;
            $clause->creating_object_id = $creating_object_id;

            return $clause;
        }

        return new self(
            $this->possibilities,
            $creating_conditional_id,
            $creating_object_id,
            $this->wedge,
            $this->reconcilable,
            $this->generated,
            $this->redefined_vars,
            $this->from_call_assertions,
        );
    }

    /**
     * The clause as one that isn't redundant with what is already known
     */
    public function asGenerated(): self
    {
        $clause = clone $this;
        $clause->generated = true;

        return $clause;
    }

    /**
     * The clause with other possibilities for a variable, or without the variable if there are none
     *
     * @param array<string, Assertion> $var_possibilities
     * @param int|null $conditional_id the conditional of the new clause, 0 for none, null for that of this clause
     * @return self|null null if nothing is left of the clause
     */
    public function withVarPossibilities(
        string $var_id,
        array $var_possibilities,
        ?int $conditional_id = null,
    ): ?self {
        $possibilities = $this->possibilities;

        if ($var_possibilities !== []) {
            $possibilities[$var_id] = $var_possibilities;
        } else {
            unset($possibilities[$var_id]);
        }

        if ($possibilities === []) {
            return null;
        }

        return new self(
            $possibilities,
            $conditional_id ?? $this->creating_conditional_id,
            $this->creating_object_id,
            $this->wedge,
            $this->reconcilable,
            $this->generated,
            $this->redefined_vars,
            $this->from_call_assertions,
        );
    }

    /**
     * The clause as one of the assertions a call declares for its result
     */
    public function asCallAssertion(): self
    {
        if ($this->from_call_assertions) {
            return $this;
        }

        $clause = clone $this;
        $clause->from_call_assertions = true;

        return $clause;
    }

    public function calculateNegation(): self
    {
        if ($this->impossibilities !== null) {
            return $this;
        }

        $impossibilities = [];
        $partial_negation = false;

        foreach ($this->possibilities as $var_id => $possibility) {
            $impossibility = [];

            foreach ($possibility as $type) {
                $negation = $type->getNegation();

                // an assertion that holds one way has no negation
                if ($negation instanceof Any && !$type instanceof Any) {
                    $partial_negation = true;

                    continue;
                }

                // `$a !== $b` being false makes the two identical, so `$a` has the type of `$b`: this is so for a
                // comparison with an operand, not for `$a === $b` being false, nor for an assertion of a docblock
                if (!$type->hasEquality()
                    || $type instanceof IsNotType
                    || ($type instanceof IsNotIdentical && $type->comparand !== null)
                    // an object whose class is not the one compared with: only a final class is then excluded
                    || $type instanceof IsClassEqual
                    // a count is an integer: it is not the one compared with where the comparison fails
                    || $type instanceof HasExactCount
                    || (($inner_type = $type->getAtomicType())
                        && ($inner_type instanceof TLiteralInt
                            || $inner_type instanceof TLiteralFloat
                            || $inner_type instanceof TLiteralString
                            || $inner_type instanceof TClassConstant
                            || $inner_type instanceof TEnumCase
                            || ($inner_type instanceof TNull
                                && ($type instanceof IsLooselyEqual || $type instanceof IsNotLooselyEqual))
                            || ($inner_type instanceof TNamedObject && $inner_type->is_static)))
                ) {
                    $impossibility[] = $negation;
                } else {
                    $partial_negation = true;
                }
            }

            if ($impossibility !== []) {
                $impossibilities[$var_id] = $impossibility;
            }
        }

        $clause = clone $this;

        $clause->impossibilities = $impossibilities;
        $clause->partial_negation = $partial_negation;

        return $clause;
    }
}
