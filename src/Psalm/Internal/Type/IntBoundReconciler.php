<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\CodeLocation;
use Psalm\Storage\Assertion\IsGreaterThan;
use Psalm\Storage\Assertion\IsGreaterThanOrEqualTo;
use Psalm\Storage\Assertion\IsLessThan;
use Psalm\Storage\Assertion\IsLessThanOrEqualTo;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\MutableUnion;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function max;
use function min;

use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * Narrows a type with an integer comparison: `$a > 5` and `!($a < 6)` both keep the values of at least 6
 *
 * @internal
 */
final class IntBoundReconciler extends Reconciler
{
    /**
     * @param string[] $suppressed_issues
     */
    public static function reconcileMinBound(
        IsGreaterThan|IsGreaterThanOrEqualTo $assertion,
        Union $existing_var_type,
        bool $inside_loop,
        string $old_var_type_string,
        ?string $var_id,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
    ): Union {
        return self::reconcileBound(
            $assertion,
            true,
            $existing_var_type,
            $inside_loop,
            $old_var_type_string,
            $var_id,
            $negated,
            $code_location,
            $suppressed_issues,
        );
    }

    /**
     * @param string[] $suppressed_issues
     */
    public static function reconcileMaxBound(
        IsLessThan|IsLessThanOrEqualTo $assertion,
        Union $existing_var_type,
        bool $inside_loop,
        string $old_var_type_string,
        ?string $var_id,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
    ): Union {
        return self::reconcileBound(
            $assertion,
            false,
            $existing_var_type,
            $inside_loop,
            $old_var_type_string,
            $var_id,
            $negated,
            $code_location,
            $suppressed_issues,
        );
    }

    /**
     * Keeps the values of at least (if $is_min) or at most the bound of $assertion
     *
     * @param string[] $suppressed_issues
     */
    private static function reconcileBound(
        IsGreaterThan|IsGreaterThanOrEqualTo|IsLessThan|IsLessThanOrEqualTo $assertion,
        bool $is_min,
        Union $existing_var_type,
        bool $inside_loop,
        string $old_var_type_string,
        ?string $var_id,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
    ): Union {
        $existing_var_type = $existing_var_type->getBuilder();
        $is_strict = $assertion instanceof IsGreaterThan || $assertion instanceof IsLessThan;
        // no integer is beyond PHP_INT_MAX or PHP_INT_MIN, and moving past them would give a float
        $is_unreachable = $is_strict && $assertion->value === ($is_min ? PHP_INT_MAX : PHP_INT_MIN);
        $bound = $is_strict && !$is_unreachable
            ? $assertion->value + ($is_min ? 1 : -1)
            : $assertion->value;

        // every integer is within PHP_INT_MIN and PHP_INT_MAX
        $int_bound = $is_min ? PHP_INT_MIN : PHP_INT_MAX;
        $redundant = true;

        if ($assertion->doesFilterNullOrFalse() &&
            ($existing_var_type->hasType('null') || $existing_var_type->hasType('false'))
        ) {
            $redundant = false;
            $existing_var_type->removeType('null');
            $existing_var_type->removeType('false');
        }

        foreach ($existing_var_type->getAtomicTypes() as $atomic_type) {
            if ($is_unreachable && $atomic_type instanceof TInt) {
                $redundant = false;
                $existing_var_type->removeType($atomic_type->getKey());
            } elseif ($atomic_type instanceof TIntRange) {
                $range_bound = $is_min ? $atomic_type->min_bound : $atomic_type->max_bound;

                if ($is_min ? ($range_bound ?? $int_bound) >= $bound : ($range_bound ?? $int_bound) <= $bound) {
                    // if the whole range is within the bound, the check is redundant
                } elseif ($atomic_type->contains($bound)) {
                    // if the range contains the bound, the range must be adapted
                    $redundant = false;
                    $existing_var_type->removeType($atomic_type->getKey());
                    $narrowed_bound = $range_bound === null
                        ? $bound
                        : ($is_min ? max($range_bound, $bound) : min($range_bound, $bound));
                    $existing_var_type->addType(self::getNarrowedIntRange(
                        $is_min ? $narrowed_bound : $atomic_type->min_bound,
                        $is_min ? $atomic_type->max_bound : $narrowed_bound,
                        $atomic_type->dependent_list_key,
                    ));
                } elseif ($is_min ? $atomic_type->isLesserThan($bound) : $atomic_type->isGreaterThan($bound)) {
                    // if the range is beyond the bound, the type must be removed
                    $redundant = false;
                    $existing_var_type->removeType($atomic_type->getKey());
                }
            } elseif ($atomic_type instanceof TLiteralInt) {
                if ($is_min ? $atomic_type->value < $bound : $atomic_type->value > $bound) {
                    $redundant = false;
                    $existing_var_type->removeType($atomic_type->getKey());
                }
            } elseif ($atomic_type instanceof TInt && $bound === $int_bound) {
                // any integer is within the bound
            } elseif ($atomic_type instanceof TInt) {
                $redundant = false;
                $existing_var_type->removeType($atomic_type->getKey());
                $existing_var_type->addType($is_min ? new TIntRange($bound, null) : new TIntRange(null, $bound));
            } elseif ($atomic_type instanceof TTemplateParam) {
                $redundant = false;
                self::narrowTemplateBound(
                    $existing_var_type,
                    $atomic_type,
                    static fn(Union $template_bound): Union => self::reconcileBound(
                        $assertion,
                        $is_min,
                        $template_bound,
                        $inside_loop,
                        $old_var_type_string,
                        null,
                        $negated,
                        null,
                        $suppressed_issues,
                    ),
                );
            } else {
                // we assume that other types may have been removed (empty strings? numeric strings?)
                //It may be worth refining to improve reconciliation while keeping in mind we're on loose comparison
                $redundant = false;
            }
        }

        return self::finish(
            $existing_var_type,
            $redundant,
            $assertion,
            $inside_loop,
            $old_var_type_string,
            $var_id,
            $negated,
            $code_location,
            $suppressed_issues,
        );
    }

    /**
     * The range a comparison narrowed an integer range to: the value itself when a single one is left
     *
     * @psalm-pure
     */
    private static function getNarrowedIntRange(
        ?int $min_bound,
        ?int $max_bound,
        ?string $dependent_list_key,
    ): TIntRange|TLiteralInt {
        return $min_bound !== null && $min_bound === $max_bound
            ? new TLiteralInt($min_bound)
            : new TIntRange($min_bound, $max_bound, dependent_list_key: $dependent_list_key);
    }

    /**
     * Reports a redundant comparison, or one that leaves no type, and freezes the narrowed type
     *
     * @param string[] $suppressed_issues
     */
    private static function finish(
        MutableUnion $existing_var_type,
        bool $redundant,
        IsGreaterThan|IsGreaterThanOrEqualTo|IsLessThan|IsLessThanOrEqualTo $assertion,
        bool $inside_loop,
        string $old_var_type_string,
        ?string $var_id,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
    ): Union {
        // a non-negatable assertion is only implied by the condition, so it being redundant says nothing
        if (!$inside_loop && $redundant && $assertion->is_negatable && $var_id !== null && $code_location) {
            self::triggerIssueForImpossible(
                $existing_var_type,
                $old_var_type_string,
                $var_id,
                $assertion,
                true,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        if ($existing_var_type->isUnionEmpty()) {
            if ($var_id !== null && $code_location) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $old_var_type_string,
                    $var_id,
                    $assertion,
                    false,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }
            $existing_var_type->addType(new TNever());
        }

        return $existing_var_type->freeze();
    }
}
