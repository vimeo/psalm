<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateShapeKeys;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Union;

use function array_keys;
use function count;
use function in_array;
use function is_string;

/**
 * @internal
 */
final class KeyedArrayComparator
{
    /** How many optional keys of an input shape are tried one by one against a union of shapes */
    private const MAX_OPTIONAL_KEY_SPLITS = 3;

    /**
     * @param TKeyedArray|TObjectWithProperties $input_type_part
     * @param TKeyedArray|TObjectWithProperties $container_type_part
     */
    public static function isContainedBy(
        Codebase $codebase,
        Atomic $input_type_part,
        Atomic $container_type_part,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        if ($input_type_part instanceof TObjectWithProperties && $input_type_part->template_keys) {
            $input_type_part = TemplateShapeKeys::projectKnownNames($input_type_part);
        }
        if ($container_type_part instanceof TObjectWithProperties && $container_type_part->template_keys) {
            $container_type_part = TemplateShapeKeys::projectKnownNames($container_type_part);
        }

        if ($container_type_part instanceof TKeyedArray
            && $container_type_part->is_callable
            && $input_type_part instanceof TKeyedArray
            && !$input_type_part->is_callable
            && CallableTypeComparator::isLiteralPairOfNoMethod($codebase, $input_type_part)
        ) {
            return false;
        }

        if ($container_type_part instanceof TKeyedArray
            && $container_type_part->hasDisjointMembers()
            && $input_type_part instanceof TKeyedArray
        ) {
            $container_shapes = $container_type_part->disjoint_shapes
                ?? $container_type_part->disjoint_shapes_beside_empty
                ?? [$container_type_part];
            $container_holds_empty = $container_type_part->disjoint_shapes_beside_empty !== null;
            foreach ($container_shapes as $container_shape) {
                $container_holds_empty = $container_holds_empty || $container_shape->getMinCount() === 0;
            }

            if ($input_type_part->disjoint_shapes_beside_empty !== null && !$container_holds_empty) {
                $atomic_comparison_result?->mergeFailedPart(new TypeComparisonResult());

                return false;
            }

            return self::areShapesContainedBy(
                $codebase,
                $input_type_part->disjoint_shapes_beside_empty ?? $input_type_part->getDisjointShapes(),
                $container_shapes,
                $container_holds_empty,
                $allow_interface_equality,
                $atomic_comparison_result,
            );
        }

        $container_sealed = $container_type_part instanceof TKeyedArray
            && $container_type_part->fallback_params === null;

        if ($container_type_part instanceof TKeyedArray
            && $container_type_part->is_list
            && $input_type_part instanceof TKeyedArray
            && !$input_type_part->is_list
            && !($container_sealed && $input_type_part->fallback_params !== null)
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }
            return false;
        }

        $all_types_contain = true;

        $input_properties = $input_type_part->properties;
        foreach ($container_type_part->properties as $key => $container_property_type) {
            if (!isset($input_properties[$key])) {
                if (!$container_property_type->possibly_undefined) {
                    $all_types_contain = false;

                    // a sealed array never has a key it doesn't declare, so no value of the input fits
                    if ($atomic_comparison_result
                        && $input_type_part instanceof TKeyedArray
                        && $input_type_part->fallback_params === null
                    ) {
                        $atomic_comparison_result->mergeFailedPart(new TypeComparisonResult());
                    }
                }

                continue;
            }

            $input_property_type = $input_properties[$key];
            unset($input_properties[$key]);

            if ($input_property_type->possibly_undefined
                && !$container_property_type->possibly_undefined
            ) {
                // the key may be missing, but its value, when set, must still fit
                $all_types_contain = false;

                self::isPartContainedBy(
                    $codebase,
                    $input_property_type->setPossiblyUndefined(false),
                    $container_property_type,
                    $allow_interface_equality,
                    $atomic_comparison_result,
                );

                continue;
            }

            if (!self::isPartContainedBy(
                $codebase,
                $input_property_type,
                $container_property_type,
                $allow_interface_equality,
                $atomic_comparison_result,
                true,
            )) {
                $all_types_contain = false;
            }
        }

        if ($container_type_part instanceof TObjectWithProperties) {
            // a property a template names is only known to be there as the same template's
            foreach ($container_type_part->template_properties as $key => $container_property_type) {
                $input_property_type = $input_type_part instanceof TObjectWithProperties
                    ? $input_type_part->template_properties[$key] ?? null
                    : null;

                if ($input_property_type === null
                    ? !$container_property_type->possibly_undefined
                    : !UnionTypeComparator::isContainedBy($codebase, $input_property_type, $container_property_type)
                ) {
                    $all_types_contain = false;
                }
            }
        }

        if ($container_sealed && $input_properties) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->missing_shape_fields = array_keys($input_properties);
            }
            return false;
        }

        // the keys an unsealed input may hold beyond those it declares fit a sealed container as an array<K, V> would
        if ($container_sealed
            && $input_type_part instanceof TKeyedArray
            && $input_type_part->fallback_params !== null
        ) {
            $fallback_comparison = new TypeComparisonResult();

            if (!ArrayTypeComparator::isContainedBy(
                $codebase,
                new TArray($input_type_part->fallback_params),
                $container_type_part,
                $allow_interface_equality,
                $fallback_comparison,
            )) {
                $all_types_contain = false;
                $atomic_comparison_result?->mergeFailedPart($fallback_comparison);
            }

            $atomic_comparison_result?->addTypeVariableBounds($fallback_comparison);
        }

        // check remaining $input_properties against container's fallback_params
        if ($container_type_part instanceof TKeyedArray
            && $container_type_part->fallback_params !== null
        ) {
            [$key_type, $value_type] = $container_type_part->fallback_params;
            // treat fallback params as possibly undefined
            // otherwise comparison below would fail for list{0?:int} <=> list{...<int<0,max>, int>}
            // as the latter `int` is not marked as possibly_undefined
            $value_type = $value_type->setPossiblyUndefined(true);

            foreach ($input_properties as $key => $input_property_type) {
                if (!self::isPartContainedBy(
                    $codebase,
                    is_string($key) ? Type::getString($key) : Type::getInt(false, $key),
                    $key_type,
                    $allow_interface_equality,
                    $atomic_comparison_result,
                )) {
                    $all_types_contain = false;
                }

                if (!self::isPartContainedBy(
                    $codebase,
                    $input_property_type,
                    $value_type,
                    $allow_interface_equality,
                    $atomic_comparison_result,
                )) {
                    $all_types_contain = false;
                }
            }
        }

        // finally, check input type fallback params against container type fallback params
        if ($input_type_part instanceof TKeyedArray
            && $container_type_part instanceof TKeyedArray
            && $input_type_part->fallback_params !== null
            && $container_type_part->fallback_params !== null
        ) {
            foreach ($input_type_part->fallback_params as $i => $input_param) {
                if (!self::isPartContainedBy(
                    $codebase,
                    $input_param,
                    $container_type_part->fallback_params[$i],
                    $allow_interface_equality,
                    $atomic_comparison_result,
                )) {
                    $all_types_contain = false;
                }
            }
        }

        // only the empty array the input may be doesn't fit
        if ($all_types_contain
            && $container_type_part instanceof TKeyedArray
            && $container_type_part->is_non_empty
            && $input_type_part instanceof TKeyedArray
            && !$input_type_part->isNonEmpty()
        ) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        return $all_types_contain;
    }

    /**
     * Whether each input shape fits one of the container's shapes, as a union of them would.
     *
     * @param non-empty-list<TKeyedArray> $input_shapes
     * @param list<TKeyedArray> $container_shapes
     * @param bool $container_holds_empty whether the empty array is one of the container's arrays
     */
    private static function areShapesContainedBy(
        Codebase $codebase,
        array $input_shapes,
        array $container_shapes,
        bool $container_holds_empty,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        $all_contained = true;

        foreach ($input_shapes as $input_shape) {
            // the same union of shapes handed on as it is
            if (in_array($input_shape, $container_shapes, true)) {
                continue;
            }

            $input_shape_comparison = new TypeComparisonResult();
            $all_missing_shape_fields = true;
            $cast_comparison = null;

            foreach ($container_shapes as $container_shape) {
                $shape_comparison = new TypeComparisonResult();

                if (self::isContainedBy(
                    $codebase,
                    $input_shape,
                    $container_shape,
                    $allow_interface_equality,
                    $shape_comparison,
                )) {
                    // a shape that needs a __toString() cast counts only if no other shape fits as it is
                    if ($shape_comparison->to_string_cast === true) {
                        $cast_comparison ??= $shape_comparison;

                        continue;
                    }

                    $atomic_comparison_result?->addTypeVariableBounds($shape_comparison);

                    continue 2;
                }

                $shape_coerced = $shape_comparison->type_coerced === true;
                // an input that always has a key the shape lacks is no parent type of it
                foreach ($shape_comparison->missing_shape_fields ?? [] as $key) {
                    if (isset($input_shape->properties[$key]) && !$input_shape->properties[$key]->possibly_undefined) {
                        $shape_coerced = false;
                        break;
                    }
                }

                $input_shape_comparison->type_coerced = $input_shape_comparison->type_coerced === true
                    || $shape_coerced;
                $input_shape_comparison->type_coerced_from_mixed
                    = $input_shape_comparison->type_coerced_from_mixed === true
                        || $shape_comparison->type_coerced_from_mixed === true;
                $input_shape_comparison->type_coerced_from_as_mixed
                    = $input_shape_comparison->type_coerced_from_as_mixed === true
                        || $shape_comparison->type_coerced_from_as_mixed === true;
                $input_shape_comparison->type_coerced_from_scalar
                    = $input_shape_comparison->type_coerced_from_scalar === true
                        || $shape_comparison->type_coerced_from_scalar === true;
                $input_shape_comparison->scalar_type_match_found
                    = $input_shape_comparison->scalar_type_match_found === true
                        || $shape_comparison->scalar_type_match_found === true;

                // extra keys are the reason only if every shape rejects the input for them
                if ($shape_comparison->missing_shape_fields === null) {
                    $all_missing_shape_fields = false;
                } elseif ($all_missing_shape_fields) {
                    $input_shape_comparison->missing_shape_fields ??= $shape_comparison->missing_shape_fields;
                }
            }

            if ($cast_comparison !== null) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->to_string_cast = true;
                    $atomic_comparison_result->addTypeVariableBounds($cast_comparison);
                }

                continue;
            }

            $split_comparison = new TypeComparisonResult();

            if (self::areSplitShapesContainedBy(
                $codebase,
                $input_shape,
                $container_shapes,
                $container_holds_empty,
                $allow_interface_equality,
                $split_comparison,
                self::MAX_OPTIONAL_KEY_SPLITS,
            )) {
                if ($atomic_comparison_result) {
                    $atomic_comparison_result->to_string_cast = $atomic_comparison_result->to_string_cast === true
                        || $split_comparison->to_string_cast === true;
                    $atomic_comparison_result->addTypeVariableBounds($split_comparison);
                }

                continue;
            }

            $all_contained = false;

            if (!$atomic_comparison_result) {
                return false;
            }

            $atomic_comparison_result->mergeFailedPart($input_shape_comparison);

            if ($all_missing_shape_fields
                && $input_shape_comparison->missing_shape_fields
                && !$input_shape_comparison->type_coerced
            ) {
                $atomic_comparison_result->missing_shape_fields = $input_shape_comparison->missing_shape_fields;
            }
        }

        return $all_contained;
    }

    /**
     * Whether the arrays of $input_shape that have one of its optional keys, and those that don't, each fit one of
     * the container's shapes, as when that key picks the shape.
     *
     * @param list<TKeyedArray> $container_shapes
     */
    private static function areSplitShapesContainedBy(
        Codebase $codebase,
        TKeyedArray $input_shape,
        array $container_shapes,
        bool $container_holds_empty,
        bool $allow_interface_equality,
        TypeComparisonResult $split_comparison,
        int $splits_left,
    ): bool {
        if ($splits_left === 0 || (count($input_shape->properties) < 2 && !$container_holds_empty)) {
            return false;
        }

        foreach ($input_shape->properties as $key => $property) {
            if (!$property->possibly_undefined) {
                continue;
            }

            // a key every shape has as optional picks none of them
            $picks_a_shape = false;
            foreach ($container_shapes as $container_shape) {
                if (!($container_shape->properties[$key]->possibly_undefined ?? false)) {
                    $picks_a_shape = true;
                    break;
                }
            }
            if (!$picks_a_shape) {
                continue;
            }

            // a list that has an item has those before it, and one that lacks it has none after it
            $with_properties = [];
            $properties = [];
            foreach ($input_shape->properties as $other_key => $other_property) {
                if ($other_key === $key || ($input_shape->is_list && $other_key < $key)) {
                    $with_properties[$other_key] = $other_property->setPossiblyUndefined(false);
                } else {
                    $with_properties[$other_key] = $other_property;
                }

                if ($other_key !== $key && (!$input_shape->is_list || $other_key < $key)) {
                    $properties[$other_key] = $other_property;
                }
            }
            $with_key = $input_shape->setProperties($with_properties);
            if ($properties) {
                $parts = [$with_key, $input_shape->setProperties($properties)];
            } elseif ($container_holds_empty) {
                // the arrays without the key are empty
                $parts = [$with_key];
            } else {
                return false;
            }

            foreach ($parts as $part) {
                if (!$part instanceof TKeyedArray) {
                    return false;
                }

                if (!self::fitsOneShape(
                    $codebase,
                    $part,
                    $container_shapes,
                    $allow_interface_equality,
                    $split_comparison,
                )
                    && !self::areSplitShapesContainedBy(
                        $codebase,
                        $part,
                        $container_shapes,
                        $container_holds_empty,
                        $allow_interface_equality,
                        $split_comparison,
                        $splits_left - 1,
                    )
                ) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Whether $input_shape fits one of the container's shapes; one that needs a __toString() cast counts only if no
     * other fits as it is.
     *
     * @param list<TKeyedArray> $container_shapes
     */
    private static function fitsOneShape(
        Codebase $codebase,
        TKeyedArray $input_shape,
        array $container_shapes,
        bool $allow_interface_equality,
        TypeComparisonResult $fit_comparison,
    ): bool {
        $cast_comparison = null;

        foreach ($container_shapes as $container_shape) {
            $shape_comparison = new TypeComparisonResult();

            if (self::isContainedBy(
                $codebase,
                $input_shape,
                $container_shape,
                $allow_interface_equality,
                $shape_comparison,
            )) {
                if ($shape_comparison->to_string_cast !== true) {
                    $fit_comparison->addTypeVariableBounds($shape_comparison);

                    return true;
                }

                $cast_comparison ??= $shape_comparison;
            }
        }

        if ($cast_comparison === null) {
            return false;
        }

        $fit_comparison->to_string_cast = true;
        $fit_comparison->addTypeVariableBounds($cast_comparison);

        return true;
    }

    /**
     * Compares a key or a value of the input array with the container's, and records the outcome in
     * $atomic_comparison_result.
     *
     * @param bool $check_parent_type whether a parent type given for the part is a coercion, as for a declared entry;
     *                                an extra entry or a fallback is compared as the value of an `array<K, V>`
     */
    private static function isPartContainedBy(
        Codebase $codebase,
        Union $input_part,
        Union $container_part,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $check_parent_type = false,
    ): bool {
        $part_comparison = new TypeComparisonResult();

        $is_contained = UnionTypeComparator::isContainedBy(
            $codebase,
            $input_part,
            $container_part,
            $input_part->ignore_nullable_issues,
            $input_part->ignore_falsable_issues,
            $part_comparison,
            $allow_interface_equality,
        );

        if (!$atomic_comparison_result) {
            return $is_contained;
        }

        if ($is_contained) {
            $atomic_comparison_result->to_string_cast = $atomic_comparison_result->to_string_cast === true
                || $part_comparison->to_string_cast === true;
        } else {
            if ($check_parent_type
                && !$part_comparison->type_coerced_from_scalar
                && !$part_comparison->type_coerced
            ) {
                // a parent type of the container's was given
                $inverse_part_comparison = new TypeComparisonResult();

                if (UnionTypeComparator::isContainedBy(
                    $codebase,
                    $container_part,
                    $input_part,
                    false,
                    false,
                    $inverse_part_comparison,
                    $allow_interface_equality,
                )
                    || $inverse_part_comparison->type_coerced_from_scalar
                ) {
                    $part_comparison->type_coerced = true;
                }
            }

            $atomic_comparison_result->mergeFailedPart($part_comparison);

            if ($part_comparison->missing_shape_fields) {
                $atomic_comparison_result->missing_shape_fields = $part_comparison->missing_shape_fields;
            }
        }

        $atomic_comparison_result->addTypeVariableBounds($part_comparison);

        return $is_contained;
    }

    public static function isContainedByObjectWithProperties(
        Codebase $codebase,
        TNamedObject|TObjectWithProperties $input_type_part,
        TObjectWithProperties $container_type_part,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
    ): bool {
        if ($container_type_part->template_keys) {
            $container_type_part = TemplateShapeKeys::projectKnownNames($container_type_part);
        }

        $all_types_contain = true;

        // the value has the properties of every class and object shape of an intersection
        $input_property_types = [];
        $input_template_property_types = [];

        foreach ([$input_type_part, ...$input_type_part->extra_types] as $input_member) {
            if ($input_member instanceof TObjectWithProperties) {
                if ($input_member->template_keys) {
                    $input_member = TemplateShapeKeys::projectKnownNames($input_member);
                }

                $member_properties = $input_member->properties;

                foreach ($input_member->template_properties as $key => $property_type) {
                    $input_template_property_types[$key][] = $property_type;
                }
            } elseif ($input_member instanceof TNamedObject) {
                $member_properties = self::coerceToObjectWithProperties(
                    $codebase,
                    $input_member,
                    $container_type_part,
                )?->properties ?? [];
            } else {
                continue;
            }

            foreach ($member_properties as $property_name => $property_type) {
                $input_property_types[$property_name][] = $property_type;
            }
        }

        // a class declares no property a template names, a shape only the ones of the same template
        foreach ($container_type_part->template_properties as $key => $container_property_type) {
            $is_contained = $container_property_type->possibly_undefined
                && !isset($input_template_property_types[$key]);

            foreach ($input_template_property_types[$key] ?? [] as $input_property_type) {
                if (UnionTypeComparator::isContainedBy($codebase, $input_property_type, $container_property_type)) {
                    $is_contained = true;

                    break;
                }
            }

            if (!$is_contained) {
                $all_types_contain = false;
            }
        }

        foreach ($container_type_part->properties as $property_name => $container_property_type) {
            if (!isset($input_property_types[$property_name])) {
                if (!$container_property_type->possibly_undefined) {
                    $all_types_contain = false;
                }

                continue;
            }

            // the property's value is of every member's type: one contained member is enough,
            // and a coercion is possible only if every member can hold the container type
            $is_contained = false;
            $all_members_coerced = true;

            foreach ($input_property_types[$property_name] as $input_property_type) {
                $member_comparison = new TypeComparisonResult();

                if (self::isPropertyContainedBy(
                    $codebase,
                    $input_property_type,
                    $container_property_type,
                    $allow_interface_equality,
                    $member_comparison,
                )) {
                    $is_contained = true;

                    break;
                }

                $all_members_coerced = $all_members_coerced && $member_comparison->type_coerced === true;
            }

            if ($is_contained) {
                continue;
            }

            $all_types_contain = false;

            if ($all_members_coerced && $atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }
        }

        return $all_types_contain;
    }

    /**
     * Whether a property of $input_property_type is one of $container_property_type, recording in
     * $comparison_result a container type the input type contains as a coercion
     */
    private static function isPropertyContainedBy(
        Codebase $codebase,
        Union $input_property_type,
        Union $container_property_type,
        bool $allow_interface_equality,
        TypeComparisonResult $comparison_result,
    ): bool {
        // a property that may be missing is no coercion of one that must be there
        if ($input_property_type->possibly_undefined && !$container_property_type->possibly_undefined) {
            return false;
        }

        $property_type_comparison = new TypeComparisonResult();

        if ($input_property_type->isNever()
            || UnionTypeComparator::isContainedBy(
                $codebase,
                $input_property_type,
                $container_property_type,
                false,
                false,
                $property_type_comparison,
                $allow_interface_equality,
            )
            || $property_type_comparison->type_coerced_from_scalar
        ) {
            return true;
        }

        $inverse_property_type_comparison = new TypeComparisonResult();

        if (UnionTypeComparator::isContainedBy(
            $codebase,
            $container_property_type,
            $input_property_type,
            false,
            false,
            $inverse_property_type_comparison,
            $allow_interface_equality,
        )
            || $inverse_property_type_comparison->type_coerced_from_scalar
        ) {
            $comparison_result->type_coerced = true;
        }

        return false;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function coerceToObjectWithProperties(
        Codebase $codebase,
        TNamedObject $input_type_part,
        TObjectWithProperties $container_type_part,
    ): ?TObjectWithProperties {
        $storage = $codebase->classlikes->getStorageFor($input_type_part->value);

        if (!$storage) {
            return null;
        }

        $inferred_lower_bounds = [];

        if ($input_type_part instanceof TGenericObject) {
            foreach ($storage->template_types ?? [] as $template_name => $templates) {
                foreach (array_keys($templates) as $offset => $defining_at) {
                    $inferred_lower_bounds[$template_name][$defining_at] =
                        $input_type_part->type_params[$offset];
                }
            }
        }

        foreach ($storage->template_extended_params ?? [] as $defining_at => $templates) {
            foreach ($templates as $template_name => $template_atomic) {
                $inferred_lower_bounds[$template_name][$defining_at] = $template_atomic;
            }
        }

        $properties = [];

        foreach ($storage->appearing_property_ids as $property_name => $property_id) {
            if (!isset($container_type_part->properties[$property_name])) {
                continue;
            }

            $property_type = $codebase->properties->hasStorage($property_id)
                ? $codebase->properties->getStorage($property_id)->type
                : null;

            $properties[$property_name] = $property_type ?? Type::getMixed();
        }

        // a `@property` is readable as the fetch of the property finds it: through `__get()`, or where the
        // configuration or `#[AllowDynamicProperties]` lets the docblock stand for the property
        $pseudo_properties_are_readable = $codebase->config->use_phpdoc_property_without_magic_or_parent
            || $storage->hasAttributeIncludingParents('AllowDynamicProperties', $codebase)
            || isset($storage->declaring_method_ids['__get']);

        foreach ($container_type_part->properties as $property_name => $_) {
            if ($pseudo_properties_are_readable
                && !isset($properties[$property_name])
                && isset($storage->pseudo_property_get_types['$' . $property_name])
            ) {
                $properties[$property_name] = $storage->pseudo_property_get_types['$' . $property_name];
            }
        }

        $replaced_object = TemplateInferredTypeReplacer::replace(
            new Union([
                new TObjectWithProperties($properties),
            ]),
            new TemplateResult(
                $storage->template_types ?? [],
                $inferred_lower_bounds,
            ),
            $codebase,
        );

        /** @var TObjectWithProperties */
        return $replaced_object->getSingleAtomic();
    }
}
