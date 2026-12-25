<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TEmptyScalar;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNonEmptyScalar;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;

/**
 * @internal
 */
final class ScalarTypeComparator
{
    public static function isContainedBy(
        Codebase $codebase,
        Scalar $input_type_part,
        Scalar $container_type_part,
        bool $allow_interface_equality = false,
        bool $allow_float_int_equality = true,
        ?TypeComparisonResult $atomic_comparison_result = null,
    ): bool {
        // the same literal or boolean type, which the checks below accept
        if ($input_type_part::class === $container_type_part::class
            && ($input_type_part instanceof TBool
                || ($input_type_part instanceof TLiteralInt
                    && $container_type_part instanceof TLiteralInt
                    && $input_type_part->value === $container_type_part->value)
                || ($input_type_part::class === TLiteralString::class
                    && $container_type_part instanceof TLiteralString
                    && $input_type_part->value === $container_type_part->value))
        ) {
            return true;
        }

        if ($container_type_part::class === TString::class
            && $input_type_part instanceof TString
        ) {
            return true;
        }

        if ($container_type_part::class === TInt::class
            && $input_type_part instanceof TInt
        ) {
            return true;
        }

        if ($container_type_part::class === TBool::class
            && $input_type_part instanceof TBool
        ) {
            return true;
        }

        if ($container_type_part::class === TFloat::class
            && $input_type_part instanceof TFloat
        ) {
            return true;
        }

        // -0.0 === 0.0
        if ($input_type_part instanceof TLiteralFloat && $container_type_part instanceof TLiteralFloat) {
            return $input_type_part->value === $container_type_part->value
                || $input_type_part->getKey() === $container_type_part->getKey();
        }

        if ($input_type_part instanceof TString && $container_type_part instanceof TString) {
            return StringTypeComparator::isContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $atomic_comparison_result,
            );
        }

        if ($input_type_part instanceof TInt && $container_type_part instanceof TInt) {
            return self::isIntContainedByInt($input_type_part, $container_type_part, $atomic_comparison_result);
        }

        if ($container_type_part instanceof TNonspecificLiteralString
            || $container_type_part instanceof TNonspecificLiteralInt
        ) {
            if ($atomic_comparison_result
                && ($input_type_part instanceof TScalar
                    || $input_type_part instanceof TArrayKey
                    || $input_type_part instanceof TNumeric)
            ) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        // from https://wiki.php.net/rfc/scalar_type_hints_v5:
        //
        // > int types can resolve a parameter type of float
        if ($input_type_part instanceof TInt
            && $container_type_part instanceof TFloat
            && !$container_type_part instanceof TLiteralFloat
            && $allow_float_int_equality
        ) {
            return true;
        }

        if ($container_type_part instanceof TArrayKey
            && ($input_type_part instanceof TInt
                || $input_type_part instanceof TString)
        ) {
            return true;
        }

        if ($input_type_part instanceof TArrayKey &&
            ($container_type_part instanceof TInt || $container_type_part instanceof TString)
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_mixed = true;
                $atomic_comparison_result->scalar_type_match_found = !$container_type_part->from_docblock;
            }

            return false;
        }

        if ($container_type_part instanceof TEmptyScalar || $container_type_part instanceof TNonEmptyScalar) {
            $wants_empty = $container_type_part instanceof TEmptyScalar;

            if ($wants_empty ? $input_type_part->isFalsy() : $input_type_part->isTruthy()) {
                return true;
            }

            if ($atomic_comparison_result
                && !($wants_empty ? $input_type_part->isTruthy() : $input_type_part->isFalsy())
            ) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if (($input_type_part instanceof TEmptyScalar && $container_type_part->isTruthy())
            || ($input_type_part instanceof TNonEmptyScalar && $container_type_part->isFalsy())
        ) {
            return false;
        }

        if ($container_type_part instanceof TScalar) {
            return true;
        }

        if ($input_type_part::class === TFloat::class && $container_type_part instanceof TLiteralFloat) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_scalar = true;
            }

            return false;
        }

        if (self::isSameOrRefined($input_type_part, $container_type_part)) {
            return true;
        }

        if ($container_type_part instanceof TNumeric
            && $input_type_part->isNumericType()
        ) {
            return true;
        }

        // a string may be numeric
        if ($container_type_part instanceof TNumeric
            && $input_type_part instanceof TString
            && !$input_type_part instanceof TLiteralString
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        // a numeric is a numeric-string or a numeric literal for some of its values only, so it is only coerced
        if ($input_type_part instanceof TNumeric
            && $container_type_part->isNumericType()
            && ($container_type_part instanceof TNumericString || self::isLiteral($container_type_part))
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->scalar_type_match_found = !$container_type_part->from_docblock;
            }

            return false;
        }

        self::recordScalarMismatch($input_type_part, $container_type_part, $atomic_comparison_result);

        return false;
    }

    private static function isIntContainedByInt(
        TInt $input_type_part,
        TInt $container_type_part,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        if ($container_type_part instanceof TLiteralInt) {
            if ($input_type_part instanceof TLiteralInt) {
                return $input_type_part->value === $container_type_part->value;
            }

            if ($atomic_comparison_result
                && TIntRange::convertToIntRange($input_type_part)->contains($container_type_part->value)
            ) {
                $atomic_comparison_result->type_coerced = true;
                // a more precise type than `int` is still reported as an array offset
                $atomic_comparison_result->type_coerced_from_scalar = $input_type_part::class === TInt::class;
            }

            return false;
        }

        if ($container_type_part instanceof TNonspecificLiteralInt) {
            if ($input_type_part instanceof TLiteralInt || $input_type_part instanceof TNonspecificLiteralInt) {
                return true;
            }

            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if ($container_type_part instanceof TIntRange) {
            if ($input_type_part instanceof TLiteralInt) {
                return $container_type_part->contains($input_type_part->value);
            }

            $input_range = TIntRange::convertToIntRange($input_type_part);

            if (IntegerRangeComparator::isContainedBy($input_range, $container_type_part)) {
                return true;
            }

            if ($atomic_comparison_result
                && TIntRange::intersectIntRanges($input_range, $container_type_part) !== null
            ) {
                $atomic_comparison_result->type_coerced = true;
                $atomic_comparison_result->type_coerced_from_scalar = !$input_type_part instanceof TIntRange;
            }

            return false;
        }

        if (self::isSameOrRefined($input_type_part, $container_type_part)) {
            return true;
        }

        self::recordScalarMismatch($input_type_part, $container_type_part, $atomic_comparison_result);

        return false;
    }

    /**
     * Types that share a Union slot key are not always related: a subclass refines its parent, not the reverse
     *
     * @psalm-pure
     */
    private static function isSameOrRefined(Scalar $input_type_part, Scalar $container_type_part): bool
    {
        return $input_type_part instanceof $container_type_part
            && $input_type_part->getKey() === $container_type_part->getKey();
    }

    /**
     * @psalm-pure
     */
    private static function isLiteral(Scalar $type): bool
    {
        return $type instanceof TLiteralInt || $type instanceof TLiteralString || $type instanceof TLiteralFloat;
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function recordScalarMismatch(
        Scalar $input_type_part,
        Scalar $container_type_part,
        ?TypeComparisonResult $atomic_comparison_result,
    ): void {
        if (!$atomic_comparison_result) {
            return;
        }

        // a `bool` may be the `true` or `false` of the container
        $atomic_comparison_result->type_coerced = $input_type_part instanceof TScalar
            || ($input_type_part::class === TBool::class && $container_type_part instanceof TBool);

        if (!self::isLiteral($container_type_part)) {
            $atomic_comparison_result->type_coerced_from_scalar = $input_type_part instanceof TScalar;
            $atomic_comparison_result->scalar_type_match_found = !$container_type_part->from_docblock;
        }
    }
}
