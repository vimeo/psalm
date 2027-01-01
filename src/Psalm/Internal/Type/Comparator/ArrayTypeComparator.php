<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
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
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_any;
use function array_filter;
use function array_key_first;
use function assert;
use function count;
use function is_int;
use function reset;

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
        bool $allow_float_int_equality,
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
        bool $allow_float_int_equality,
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

        if ($input_type_part instanceof TClassStringMap) {
            $input_type_part = self::getArrayOfMap($input_type_part);
        }

        if ($container_type_part instanceof TClassStringMap) {
            $container_type_part = self::getArrayOfMap($container_type_part);
        }

        if ($container_type_part instanceof TKeyedArray) {
            return self::isArrayContainedByShape(
                $codebase,
                $input_type_part instanceof TKeyedArray ? $input_type_part->getGenericArrayType() : $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
            );
        }

        if (self::isEmptyArray($input_type_part) && !$container_type_part instanceof TNonEmptyArray) {
            return true;
        }

        $input_values = null;

        if ($input_type_part instanceof TKeyedArray) {
            $container_value = $container_type_part->type_params[1];
            // recursive types being unfolded are only compared by their ids, even with mixed
            $accepts_any_value = $container_value->isVanillaMixed() && !TypeExpander::isUnfoldingAny();

            // each value fits on its own: combined, the values may merge shapes the container keeps apart, or make the
            // null of one value look like a part of the mixed of another
            if (!$accepts_any_value
                && count($input_type_part->properties) + ($input_type_part->fallback_params === null ? 0 : 1) > 1
                && (self::containsDisjointShapes($container_value)
                    || self::holdsAMixedNextToANullOrFalse($input_type_part))
            ) {
                $input_values = self::getValues($input_type_part);
            }

            // combining the types of the items is costly: when the combined type is only checked for `never`, the
            // type of any item does
            $input_type_part = ($accepts_any_value || $input_values !== null) && !self::hasNeverItem($input_type_part)
                ? $input_type_part->getGenericArrayTypeHolding(
                    $input_type_part->properties[array_key_first($input_type_part->properties)],
                )
                : $input_type_part->getGenericArrayType();
        }

        return self::isArrayContainedByArray(
            $codebase,
            $input_type_part,
            $input_values,
            $container_type_part,
            $allow_interface_equality,
            $atomic_comparison_result,
            $allow_float_int_equality,
        );
    }

    private static function canHaveTheRequiredKeysOf(Codebase $codebase, TArray $input, TKeyedArray $shape): bool
    {
        foreach ($shape->properties as $key => $property) {
            if (!$property->possibly_undefined
                && !KeyedArrayComparator::canFallbackHaveKey($codebase, $shape, $key, $input->type_params[0])
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The array is a coercion if it fits the shape once the types of key the shape never has are left out: it may
     * hold no key of them
     */
    private static function coerceWhenTheKeysTheShapeHasFit(
        Codebase $codebase,
        TArray $input,
        TKeyedArray $shape,
        bool $allow_interface_equality,
        TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality,
    ): void {
        $input_key_type = $input->type_params[0];
        $input_key_atomic_types = $input_key_type->getAtomicTypes();

        // a template key is compared through the types it stands for
        while (count($input_key_atomic_types) === 1
            && ($template_key_type = reset($input_key_atomic_types)) instanceof TTemplateParam
        ) {
            $input_key_type = $template_key_type->as;
            $input_key_atomic_types = $input_key_type->getAtomicTypes();
        }

        $shape_key_type = $shape->getGenericKeyType();
        $key_types = array_filter(
            $input_key_atomic_types,
            static fn(Atomic $key_type): bool => UnionTypeComparator::canExpressionTypesBeIdentical(
                $codebase,
                new Union([$key_type]),
                $shape_key_type,
            ),
        );

        if ($key_types === [] || count($key_types) === count($input_key_atomic_types)) {
            return;
        }

        $comparison_result = new TypeComparisonResult();

        if (self::isArrayContainedByArray(
            $codebase,
            new TArray([$input_key_type->setTypes($key_types), $input->type_params[1]]),
            null,
            $shape->getGenericArrayType(),
            $allow_interface_equality,
            $comparison_result,
            $allow_float_int_equality,
        )) {
            $atomic_comparison_result->type_coerced = true;
        } elseif ($comparison_result->type_coerced) {
            $atomic_comparison_result->type_coerced = true;
            $atomic_comparison_result->type_coerced_from_mixed = $comparison_result->type_coerced_from_mixed;
        }
    }

    /**
     * Whether an array that declares no key fits a shape
     */
    private static function isArrayContainedByShape(
        Codebase $codebase,
        TArray $input,
        TKeyedArray $container,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality,
    ): bool {
        $is_empty_array = self::isEmptyArray($input);

        if ($is_empty_array && !$container->isNonEmpty()) {
            return true;
        }

        $input_shape = self::getShapeOfLiteralKeys($input);

        if ($input_shape !== null) {
            return KeyedArrayComparator::isContainedBy(
                $codebase,
                $input_shape,
                $container,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
            );
        }

        if ($container->is_list && !$is_empty_array) {
            if ($atomic_comparison_result
                && self::canBeList(
                    $codebase,
                    $input,
                    $container,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                )
            ) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if (!self::isArrayContainedByArray(
            $codebase,
            $input,
            null,
            $container->getGenericArrayType(),
            $allow_interface_equality,
            $atomic_comparison_result,
            $allow_float_int_equality,
        )) {
            if ($atomic_comparison_result && !$atomic_comparison_result->type_coerced) {
                self::coerceWhenTheKeysTheShapeHasFit(
                    $codebase,
                    $input,
                    $container,
                    $allow_interface_equality,
                    $atomic_comparison_result,
                    $allow_float_int_equality,
                );
            }

            if ($atomic_comparison_result?->type_coerced
                && !self::canHaveTheRequiredKeysOf($codebase, $input, $container)
            ) {
                $atomic_comparison_result->type_coerced = false;
            }

            return false;
        }

        // the array isn't known to have the keys the shape requires
        if (array_any($container->properties, static fn(Union $property): bool => !$property->possibly_undefined)) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        if ($container->fallback_params === null) {
            return true;
        }

        $all_types_contain = true;

        foreach ($container->properties as $key => $property) {
            // the array may be a shape written to under an unknown key, whose types are combined: only a value that
            // is never one of the key is a mismatch
            if (!UnionTypeComparator::canExpressionTypesBeIdentical(
                $codebase,
                $input->type_params[1],
                $property,
            ) && !KeyedArrayComparator::isUndeclaredKeyContainedBy(
                $codebase,
                $input->type_params,
                $key,
                $container,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
            )) {
                $all_types_contain = false;
            }
        }

        return $all_types_contain;
    }

    /**
     * The shape of an array whose keys are all known
     *
     * @psalm-capabilities read-props
     */
    private static function getShapeOfLiteralKeys(TArray $array): ?TKeyedArray
    {
        [$key_type, $value_type] = $array->type_params;

        if ($value_type->isNever()) {
            return null;
        }

        $properties = [];

        foreach ($key_type->getAtomicTypes() as $atomic_key_type) {
            if (!$atomic_key_type instanceof TLiteralString && !$atomic_key_type instanceof TLiteralInt) {
                return null;
            }

            $properties[$atomic_key_type->value] = $value_type->setPossiblyUndefined(true);
        }

        $shape = TKeyedArray::make($properties);
        assert($shape instanceof TKeyedArray);

        return $array instanceof TNonEmptyArray ? $shape->setNonEmpty() : $shape;
    }

    /**
     * An array whose values can't exist is empty, whatever its keys
     *
     * @psalm-pure
     */
    private static function isEmptyArray(TArray|TKeyedArray $array): bool
    {
        return $array instanceof TArray && !$array instanceof TNonEmptyArray && $array->isEmptyArray();
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getArrayOfMap(TClassStringMap $map): TArray
    {
        return new TArray([$map->getStandinKeyParam(), $map->value_param]);
    }

    /**
     * @param ?non-empty-list<Union> $input_values the types of the values, when each is compared on its own
     */
    private static function isArrayContainedByArray(
        Codebase $codebase,
        TArray $input_type_part,
        ?array $input_values,
        TArray $container_type_part,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality,
    ): bool {
        $all_types_contain = true;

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

            // a string key is held as an int when it is a decimal int string: a key read from such an array, with a
            // string part beside its int, may be given for it, but a key that is only an int may not
            if ($i === 0 && $input_param->hasString()) {
                $container_param = ArrayAnalyzer::getHeldKeyType($codebase, $container_param);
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
                        if (!$atomic_comparison_result) {
                            return false;
                        }

                        $all_types_contain = false;
                    }
                } elseif ($atomic_comparison_result) {
                    $atomic_comparison_result->to_string_cast = $atomic_comparison_result->to_string_cast === true
                        || $param_comparison_result->to_string_cast === true;
                }

                $atomic_comparison_result?->addTypeVariableBounds($param_comparison_result);
            }
        }

        if ($container_type_part instanceof TNonEmptyArray && !$input_type_part instanceof TNonEmptyArray) {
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
        bool $allow_float_int_equality,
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
     * Whether a value of the array is a mixed and another one may be null or false, which the combined value would take
     * for a part of the mixed
     *
     * @psalm-pure
     * @internal
     */
    public static function holdsAMixedNextToANullOrFalse(TKeyedArray $array): bool
    {
        $values = self::getValues($array);

        foreach ($values as $i => $value) {
            $types = $value->getAtomicTypes();

            if (!isset($types['mixed']) || $types['mixed']::class !== TMixed::class) {
                continue;
            }

            foreach ($values as $j => $other_value) {
                if ($j !== $i && ($other_value->isNullable() || $other_value->isFalsable())) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return non-empty-list<Union>
     * @psalm-pure
     * @internal
     */
    public static function getValues(TKeyedArray $array): array
    {
        $values = [];
        foreach ($array->properties as $property) {
            $values[] = $property->setPossiblyUndefined(false);
        }
        if ($array->fallback_params !== null) {
            $values[] = $array->fallback_params[1];
        }

        return $values;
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
