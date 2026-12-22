<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\ClassStringMapTemplateRenamer;
use Psalm\Internal\TypeVisitor\ContainsDisjointShapesVisitor;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

use function array_any;
use function array_key_first;
use function assert;
use function count;
use function is_int;

/**
 * @internal
 */
final class ArrayTypeComparator
{
    /**
     * Whether an array that is not a list could be the list: it may have int keys, and its values are those of the
     * list or coerce to them
     *
     * @internal
     */
    public static function canBeList(
        Codebase $codebase,
        TArray|TKeyedArray $input_type_part,
        TKeyedArray $list,
        bool $allow_interface_equality,
        bool $allow_float_int_equality = true,
    ): bool {
        if ($input_type_part instanceof TKeyedArray) {
            foreach ($input_type_part->properties as $key => $_) {
                if (!is_int($key)) {
                    return false;
                }
            }

            $key_type = $input_type_part->fallback_params[0] ?? null;
            $value_type = $input_type_part->getGenericValueType();
        } else {
            [$key_type, $value_type] = $input_type_part->type_params;
        }

        if ($key_type !== null
            && !UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $key_type, Type::getInt())
        ) {
            return false;
        }

        $comparison_result = new TypeComparisonResult();

        return UnionTypeComparator::isContainedBy(
            $codebase,
            $value_type,
            $list->getGenericValueType(),
            false,
            false,
            $comparison_result,
            $allow_interface_equality,
            $allow_float_int_equality,
        ) || $comparison_result->type_coerced === true;
    }

    /**
     * @param TArray|TKeyedArray|TClassStringMap $input_type_part
     * @param TArray|TKeyedArray|TClassStringMap $container_type_part
     */
    public static function isContainedBy(
        Codebase $codebase,
        Atomic $input_type_part,
        Atomic $container_type_part,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality = true,
    ): bool {
        if ($input_type_part instanceof TClassStringMap
            && $container_type_part instanceof TClassStringMap
            && $input_type_part->param_name !== $container_type_part->param_name
        ) {
            return self::isMapWithOtherNameContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
            );
        }

        $all_types_contain = true;

        // an array whose values can't exist is empty, whatever its keys
        $is_empty_array = $input_type_part instanceof TArray
            && !$input_type_part instanceof TNonEmptyArray
            && $input_type_part->type_params[1]->isNever();

        if ($is_empty_array
            && (($container_type_part instanceof TArray
                    && !$container_type_part instanceof TNonEmptyArray)
                || ($container_type_part instanceof TKeyedArray
                    && !$container_type_part->isNonEmpty())
            )
        ) {
            return true;
        }

        if ($container_type_part instanceof TKeyedArray
            && $input_type_part instanceof TArray
            && !$input_type_part->type_params[1]->isNever()
        ) {
            $all_string_int_literals = true;

            $properties = [];

            $value = $input_type_part->type_params[1]->setPossiblyUndefined(true);

            foreach ($input_type_part->type_params[0]->getAtomicTypes() as $atomic_key_type) {
                if ($atomic_key_type instanceof TLiteralString || $atomic_key_type instanceof TLiteralInt) {
                    $properties[$atomic_key_type->value] = $value;
                } else {
                    $all_string_int_literals = false;
                }
            }

            if ($all_string_int_literals && $properties) {
                $shape = TKeyedArray::make($properties);
                assert($shape instanceof TKeyedArray);

                return KeyedArrayComparator::isContainedBy(
                    $codebase,
                    $input_type_part instanceof TNonEmptyArray ? $shape->setNonEmpty() : $shape,
                    $container_type_part,
                    $allow_interface_equality,
                    $atomic_comparison_result,
                    $allow_float_int_equality,
                );
            }
        }

        if ($container_type_part instanceof TKeyedArray
            && $container_type_part->is_list
            && !$is_empty_array
            && (
                ($input_type_part instanceof TKeyedArray
                && !$input_type_part->is_list)
                || $input_type_part instanceof TArray
            )
        ) {
            if ($atomic_comparison_result
                && self::canBeList(
                    $codebase,
                    $input_type_part,
                    $container_type_part,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                )
            ) {
                $atomic_comparison_result->type_coerced = true;
            }
            return false;
        }

        if ($container_type_part instanceof TKeyedArray
            && $container_type_part->is_list
            && $input_type_part instanceof TClassStringMap
        ) {
            return false;
        }

        // a generic array isn't known to have the keys a shape requires
        $lacks_required_key = false;

        if ($container_type_part instanceof TKeyedArray) {
            if ($input_type_part instanceof TArray) {
                foreach ($container_type_part->properties as $property) {
                    if (!$property->possibly_undefined) {
                        $lacks_required_key = true;
                        break;
                    }
                }
            }

            $container_type_part = $container_type_part->getGenericArrayType();
        }

        if ($input_type_part instanceof TClassStringMap) {
            $input_type_part = new TArray([
                $input_type_part->getStandinKeyParam(),
                $input_type_part->value_param,
            ]);
        }

        if ($container_type_part instanceof TClassStringMap) {
            $container_type_part = new TArray([
                $container_type_part->getStandinKeyParam(),
                $container_type_part->value_param,
            ]);
        }

        $input_values = null;

        if ($input_type_part instanceof TKeyedArray) {
            $container_value = $container_type_part->type_params[1];
            // recursive types being unfolded are only compared by their ids, even with mixed
            $accepts_any_value = $container_value->isVanillaMixed() && !TypeExpander::isUnfoldingAny();

            // each value fits on its own: combined, the values may merge shapes the container keeps apart
            if (!$accepts_any_value
                && count($input_type_part->properties) + ($input_type_part->fallback_params === null ? 0 : 1) > 1
                && self::containsDisjointShapes($container_value)
            ) {
                $input_values = [];
                foreach ($input_type_part->properties as $property) {
                    $input_values[] = $property->setPossiblyUndefined(false);
                }
                if ($input_type_part->fallback_params !== null) {
                    $input_values[] = $input_type_part->fallback_params[1];
                }
            }

            // combining the types of the items is costly: when the combined type is only checked for `never`, the
            // type of any item does
            $input_type_part = ($accepts_any_value || $input_values !== null) && !self::hasNeverItem($input_type_part)
                ? $input_type_part->getGenericArrayTypeHolding(
                    $input_type_part->properties[array_key_first($input_type_part->properties)],
                )
                : $input_type_part->getGenericArrayType();
        }

        foreach ($input_type_part->type_params as $i => $input_param) {
            $container_param = $container_type_part->type_params[$i];

            if ($i === 0
                && $input_param->hasMixed()
                && $container_param->hasString()
                && $container_param->hasInt()
            ) {
                continue;
            }

            if ($input_param->isNever()) {
                if ($container_type_part instanceof TNonEmptyArray) {
                    return false;
                }

                continue;
            }

            foreach ($i === 1 && $input_values !== null ? $input_values : [$input_param] as $input_part) {
                $param_comparison_result = new TypeComparisonResult();

                if (!UnionTypeComparator::isContainedBy(
                    $codebase,
                    $input_part,
                    $container_param,
                    $input_part->ignore_nullable_issues,
                    $input_part->ignore_falsable_issues,
                    $param_comparison_result,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                )) {
                    $atomic_comparison_result?->mergeFailedPart($param_comparison_result);

                    if (!$param_comparison_result->type_coerced_from_as_mixed) {
                        $all_types_contain = false;
                    }
                } else {
                    if ($atomic_comparison_result) {
                        $atomic_comparison_result->to_string_cast
                            = $atomic_comparison_result->to_string_cast === true
                                || $param_comparison_result->to_string_cast === true;
                    }
                }

                $atomic_comparison_result?->addTypeVariableBounds($param_comparison_result);
            }
        }

        if ($lacks_required_key
            || ($container_type_part instanceof TNonEmptyArray
                && !$input_type_part instanceof TNonEmptyArray)
        ) {
            if ($all_types_contain && $atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        return $all_types_contain;
    }

    /**
     * @psalm-pure
     */
    private static function hasNeverItem(TKeyedArray $array): bool
    {
        return ($array->fallback_params !== null && $array->fallback_params[1]->isNever())
            || array_any($array->properties, static fn(Union $property): bool => $property->isNever());
    }

    /**
     * Compares two class-string-maps whose templates have different names
     */
    private static function isMapWithOtherNameContainedBy(
        Codebase $codebase,
        TClassStringMap $input,
        TClassStringMap $container,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality = true,
    ): bool {
        // a name no map inside these can declare: it would otherwise hide the template, or be taken for it
        $shared_name = $input->param_name . '=' . $container->param_name;

        $is_contained = self::isContainedBy(
            $codebase,
            ClassStringMapTemplateRenamer::rename($input, $shared_name),
            ClassStringMapTemplateRenamer::rename($container, $shared_name),
            $allow_interface_equality,
            $atomic_comparison_result,
            $allow_float_int_equality,
        );

        // the bounds outlive the comparison, and issues print them
        foreach ($atomic_comparison_result->type_variable_lower_bounds ?? [] as [$_, $bound]) {
            $bound->type = ClassStringMapTemplateRenamer::renameIn($bound->type, $shared_name, $input->param_name);
        }

        foreach ($atomic_comparison_result->type_variable_upper_bounds ?? [] as [$_, $bound]) {
            $bound->type = ClassStringMapTemplateRenamer::renameIn($bound->type, $shared_name, $container->param_name);
        }

        return $is_contained;
    }

    /**
     * @psalm-pure
     */
    public static function containsDisjointShapes(Union $type): bool
    {
        // comparing each value on its own is right in any case
        return $type->getRecursiveParts() !== null
            || (new ContainsDisjointShapesVisitor())->isInAny($type->getAtomicTypes());
    }
}
