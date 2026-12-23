<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\DoesNotHaveArrayValue;
use Psalm\Storage\Assertion\HasArrayValue;
use Psalm\Storage\Assertion\IsIdentical;
use Psalm\Storage\Assertion\IsNotLooselyEqual;
use Psalm\Storage\Assertion\IsType;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_key_first;
use function count;

/**
 * Narrows an array type from `in_array($singleton, $array, $strict)`.
 *
 * @internal
 */
final class ArrayValueAssertionReconciler
{
    /**
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    public static function reconcile(
        HasArrayValue|DoesNotHaveArrayValue $assertion,
        Union $existing_var_type,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
        int &$failed_reconciliation,
    ): Union {
        $value_assertion = self::getValueAssertion($assertion);
        $kept_types = [];

        foreach ($existing_var_type->getAtomicTypes() as $key => $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                $bound = self::reconcileValue($assertion, $atomic_type->as, $statements_analyzer, $inside_loop);
                $narrowed_type = $bound === null ? null : $atomic_type->replaceAs($bound);
            } elseif (!$atomic_type instanceof TArray && !$atomic_type instanceof TKeyedArray) {
                $narrowed_type = $atomic_type;
            } elseif ($assertion instanceof HasArrayValue) {
                $narrowed_type = $atomic_type instanceof TArray
                    ? self::getArrayWithValue($value_assertion, $atomic_type, $statements_analyzer, $inside_loop)
                    : self::getShapeWithValue($value_assertion, $atomic_type, $statements_analyzer, $inside_loop);
            } else {
                $narrowed_type = $atomic_type instanceof TArray
                    ? self::getArrayWithoutValue($value_assertion, $atomic_type, $statements_analyzer, $inside_loop)
                    : self::getShapeWithoutValue($value_assertion, $atomic_type, $statements_analyzer, $inside_loop);
            }

            if ($narrowed_type !== null) {
                $kept_types[$key] = $narrowed_type;
            }
        }

        if ($kept_types === []) {
            $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;

            return Type::getNever();
        }

        return $existing_var_type->setTypes($kept_types);
    }

    /**
     * What the assertion says of the value found, or of every value when it is not found. Null when it says nothing:
     * `==` has cross-type coercions (numeric strings, PHP 7.4 string == 0, SimpleXMLElement), so any value may be the
     * one that a non-strict in_array() finds.
     *
     * @psalm-pure
     */
    private static function getValueAssertion(HasArrayValue|DoesNotHaveArrayValue $assertion): ?Assertion
    {
        $value_type = $assertion->value_type;

        if (!$assertion->strict) {
            return $assertion instanceof HasArrayValue ? null : new IsNotLooselyEqual($value_type);
        }

        $is_value = $value_type instanceof TNull || $value_type instanceof TTrue || $value_type instanceof TFalse
            ? new IsType($value_type)
            : new IsIdentical($value_type);

        return $assertion instanceof HasArrayValue ? $is_value : $is_value->getNegation();
    }

    private static function getArrayWithValue(
        ?Assertion $value_assertion,
        TArray $array,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
    ): ?TNonEmptyArray {
        $value_type = $array->type_params[1];

        if (self::reconcileValue($value_assertion, $value_type, $statements_analyzer, $inside_loop) === null) {
            return null;
        }

        return $array instanceof TNonEmptyArray
            ? $array
            : new TNonEmptyArray($array->type_params, from_docblock: $array->from_docblock);
    }

    private static function getShapeWithValue(
        ?Assertion $value_assertion,
        TKeyedArray $shape,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
    ): ?Atomic {
        $matching_properties = [];

        foreach ($shape->properties as $key => $property) {
            $matching_property = self::reconcileValue(
                $value_assertion,
                $property->setPossiblyUndefined(false, false),
                $statements_analyzer,
                $inside_loop,
            );

            if ($matching_property !== null) {
                $matching_properties[$key] = $matching_property;
            }
        }

        $fallback_matches = $shape->fallback_params !== null
            && self::reconcileValue(
                $value_assertion,
                $shape->fallback_params[1],
                $statements_analyzer,
                $inside_loop,
            ) !== null;

        if ($matching_properties === [] && !$fallback_matches) {
            return null;
        }

        $properties = $shape->properties;
        $first_matching_key = array_key_first($matching_properties);

        if ($shape->is_list) {
            // the value is at the first matching key or after it, and a list has no gap
            foreach ($properties as $key => $property) {
                $properties[$key] = $property->setPossiblyUndefined(false, false);

                if ($key === $first_matching_key) {
                    break;
                }
            }
        }

        if ($first_matching_key !== null && count($matching_properties) === 1 && !$fallback_matches) {
            $properties[$first_matching_key]
                = $matching_properties[$first_matching_key]->setPossiblyUndefined(false, false);
        }

        $shape = $shape->setProperties($properties);

        return $shape instanceof TKeyedArray ? SimpleAssertionReconciler::getNonEmptyShape($shape) : $shape;
    }

    private static function getArrayWithoutValue(
        ?Assertion $value_assertion,
        TArray $array,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
    ): ?TArray {
        if ($array->isEmptyArray()) {
            return $array;
        }

        [$key_type, $value_type] = $array->type_params;
        $kept_value_type = self::reconcileValue($value_assertion, $value_type, $statements_analyzer, $inside_loop);

        if ($kept_value_type === null) {
            return $array instanceof TNonEmptyArray ? null : Type::getEmptyArrayAtomic();
        }

        return $kept_value_type->getId() === $value_type->getId()
            ? $array
            : $array->setTypeParams([$key_type, $kept_value_type]);
    }

    private static function getShapeWithoutValue(
        ?Assertion $value_assertion,
        TKeyedArray $shape,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
    ): TKeyedArray|TArray|null {
        $properties = [];
        $fallback_params = $shape->fallback_params;
        $class_strings = $shape->class_strings;

        foreach ($shape->properties as $key => $property) {
            $value_type = $property->setPossiblyUndefined(false, false);
            $kept_value_type = self::reconcileValue($value_assertion, $value_type, $statements_analyzer, $inside_loop);

            if ($kept_value_type !== null) {
                $properties[$key] = $kept_value_type->getId() === $value_type->getId()
                    ? $property
                    : $kept_value_type->setPossiblyUndefined(
                        $property->possibly_undefined,
                        $property->possibly_undefined_from_try,
                    );
                continue;
            }

            if (!$property->possibly_undefined) {
                return null;
            }

            unset($class_strings[$key]);

            if ($shape->is_list) {
                // a list without this key ends before it
                $fallback_params = null;
                break;
            }
        }

        if ($fallback_params !== null) {
            $kept_value_type = self::reconcileValue(
                $value_assertion,
                $fallback_params[1],
                $statements_analyzer,
                $inside_loop,
            );

            if ($kept_value_type === null) {
                $fallback_params = null;
            } elseif ($kept_value_type->getId() !== $fallback_params[1]->getId()) {
                $fallback_params[1] = $kept_value_type;
            }
        }

        if ($properties === $shape->properties && $fallback_params === $shape->fallback_params) {
            return $shape;
        }

        if ($properties === []) {
            if ($fallback_params === null) {
                return $shape->isNonEmpty() ? null : Type::getEmptyArrayAtomic();
            }

            return $shape->isNonEmpty()
                ? new TNonEmptyArray($fallback_params, from_docblock: $shape->from_docblock)
                : new TArray($fallback_params, $shape->from_docblock);
        }

        $new_shape = TKeyedArray::make(
            $properties,
            $class_strings === [] ? null : $class_strings,
            $fallback_params,
            $shape->is_list,
            $shape->from_docblock,
        );

        return $new_shape instanceof TKeyedArray
            ? $new_shape->keepFlagsOf($shape)->setNextKey($shape->next_key)
            : $new_shape;
    }

    /**
     * The type once the assertion holds, or null when no value is left
     */
    private static function reconcileValue(
        ?Assertion $assertion,
        Union $type,
        StatementsAnalyzer $statements_analyzer,
        bool $inside_loop,
    ): ?Union {
        if ($type->isNever() || $type->isUnionEmpty()) {
            return null;
        }

        if ($assertion === null) {
            return $type;
        }

        $failed_reconciliation = Reconciler::RECONCILIATION_OK;
        $reconciled_type = AssertionReconciler::reconcile(
            $assertion,
            $type,
            null,
            $statements_analyzer,
            $inside_loop,
            [],
            null,
            [],
            $failed_reconciliation,
        );

        return $failed_reconciliation === Reconciler::RECONCILIATION_EMPTY
            || $reconciled_type->isNever()
            || $reconciled_type->isUnionEmpty()
            ? null
            : $reconciled_type;
    }
}
