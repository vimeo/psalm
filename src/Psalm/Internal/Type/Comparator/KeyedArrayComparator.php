<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\PropertyAccessAnalyzer;
use Psalm\Internal\TypeVisitor\MixedToTypeVariableReplacer;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TDependentGetDebugType;
use Psalm\Type\Atomic\TDependentGetType;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonDecimalIntString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTraitString;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_filter;
use function array_values;
use function count;
use function in_array;
use function is_int;
use function is_string;
use function strcasecmp;
use function strlen;

/**
 * @internal
 */
final class KeyedArrayComparator
{
    /** How many optional keys of an input shape are tried one by one against a union of shapes */
    private const MAX_OPTIONAL_KEY_SPLITS = 3;

    public static function isContainedBy(
        Codebase $codebase,
        TKeyedArray $input_type_part,
        TKeyedArray $container_type_part,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality = true,
    ): bool {
        if ($container_type_part->is_callable
            && !$input_type_part->is_callable
            && CallableTypeComparator::isLiteralPairOfNoMethod($codebase, $input_type_part)
        ) {
            return false;
        }

        $container_shapes = $container_type_part->disjoint_shapes ?? $container_type_part->disjoint_shapes_beside_empty;

        if ($container_shapes !== null) {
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
                $allow_float_int_equality,
            );
        }

        if ($atomic_comparison_result?->mismatch_reasons !== null && $input_type_part->hasDisjointMembers()) {
            return self::isUnionOfShapesContainedBy(
                $codebase,
                $input_type_part,
                $container_type_part,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
            );
        }

        $input_fallback_params = $input_type_part->fallback_params;
        $container_fallback_params = $container_type_part->fallback_params;

        if ($container_type_part->is_list
            && !$input_type_part->is_list
            && ($container_fallback_params !== null || $input_fallback_params === null)
        ) {
            if ($atomic_comparison_result
                && ArrayTypeComparator::canBeList(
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

        $all_types_contain = true;

        $input_properties = $input_type_part->properties;
        foreach ($container_type_part->properties as $key => $container_property_type) {
            if (!isset($input_properties[$key])) {
                // an item of unknown key, as one keyed by a constant of an unknown class, may be this one
                if ($input_fallback_params !== null
                    && MixedToTypeVariableReplacer::isUnknown($input_fallback_params[0])
                    && self::isPartContainedBy(
                        $codebase,
                        $input_fallback_params[1],
                        $container_property_type->setPossiblyUndefined(false),
                        $allow_interface_equality,
                        null,
                        $allow_float_int_equality,
                    )
                ) {
                    continue;
                }

                if (!$container_property_type->possibly_undefined) {
                    $all_types_contain = false;

                    if (!$atomic_comparison_result) {
                        return false;
                    }

                    if ($input_fallback_params === null
                        || !self::canFallbackHaveKey($codebase, $container_type_part, $key, $input_fallback_params[0])
                    ) {
                        // the input never has the key, so none of its values fits
                        $atomic_comparison_result->mergeFailedPart(
                            new TypeComparisonResult(),
                            $atomic_comparison_result->mismatch_reasons !== null
                                ? new MismatchReason(MismatchKind::Missing, $key, $container_type_part)
                                : null,
                        );
                    } else {
                        $atomic_comparison_result->addMismatchReason(
                            MismatchKind::PossiblyUndefined,
                            $key,
                            $container_type_part,
                        );
                    }

                    continue;
                }

                // an unsealed input may hold the key, with a value of the type of its other items (a sealed
                // container compares them as a whole below)
                if ($container_fallback_params !== null
                    && $input_fallback_params !== null
                    && !self::isUndeclaredKeyContainedBy(
                        $codebase,
                        $input_fallback_params,
                        $key,
                        $container_type_part,
                        $allow_interface_equality,
                        $atomic_comparison_result,
                        $allow_float_int_equality,
                    )
                ) {
                    $all_types_contain = false;
                }

                continue;
            }

            $input_property_type = $input_properties[$key];
            unset($input_properties[$key]);

            $may_be_missing = $input_property_type->possibly_undefined && !$container_property_type->possibly_undefined;

            if ($may_be_missing) {
                $all_types_contain = false;

                if (!$atomic_comparison_result) {
                    return false;
                }

                $atomic_comparison_result->addMismatchReason(
                    MismatchKind::PossiblyUndefined,
                    $key,
                    $container_type_part,
                );

                // the value, when set, must still fit
                $input_property_type = $input_property_type->setPossiblyUndefined(false);
            }

            if (!self::isPartContainedBy(
                $codebase,
                $input_property_type,
                $container_property_type,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
                !$may_be_missing,
                $container_type_part,
                $key,
            )) {
                if (!$atomic_comparison_result) {
                    return false;
                }

                $all_types_contain = false;
            }
        }

        if ($container_fallback_params === null) {
            if ($input_properties !== []) {
                if (!$atomic_comparison_result) {
                    return false;
                }

                foreach ($input_properties as $key => $input_property_type) {
                    if (!$input_property_type->possibly_undefined) {
                        $atomic_comparison_result->has_undeclared_key = true;
                    }

                    $atomic_comparison_result->addMismatchReason(
                        MismatchKind::Unexpected,
                        $key,
                        $input_type_part,
                    );
                }

                return false;
            }

            // the keys an unsealed input may hold beyond those it declares fit as an array<K, V> would, and an item of
            // unknown key may be one the container declares
            if ($input_fallback_params !== null
                && !(MixedToTypeVariableReplacer::isUnknown($input_fallback_params[0])
                    && array_any(
                        $container_type_part->properties,
                        static fn(Union $container_property_type): bool => self::isPartContainedBy(
                            $codebase,
                            $input_fallback_params[1],
                            $container_property_type->setPossiblyUndefined(false),
                            $allow_interface_equality,
                            null,
                            $allow_float_int_equality,
                        ),
                    ))
            ) {
                $fallback_comparison = new TypeComparisonResult();

                if (!ArrayTypeComparator::isContainedBy(
                    $codebase,
                    new TArray($input_fallback_params),
                    $container_type_part,
                    $allow_interface_equality,
                    $fallback_comparison,
                    $allow_float_int_equality,
                )) {
                    $all_types_contain = false;
                    $atomic_comparison_result?->mergeFailedPart($fallback_comparison);
                }

                $atomic_comparison_result?->addTypeVariableBounds($fallback_comparison);
            }
        } else {
            if (!self::arePropertiesContainedByFallback(
                $codebase,
                $input_properties,
                $input_type_part,
                $container_fallback_params,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
            )) {
                if (!$atomic_comparison_result) {
                    return false;
                }

                $all_types_contain = false;
            }

            foreach ($input_fallback_params ?? [] as $i => $input_param) {
                if (!self::isPartContainedBy(
                    $codebase,
                    $input_param,
                    $container_fallback_params[$i],
                    $allow_interface_equality,
                    $atomic_comparison_result,
                    $allow_float_int_equality,
                )) {
                    $all_types_contain = false;
                }
            }
        }

        // only the empty array the input may be doesn't fit
        if ($all_types_contain && $container_type_part->is_non_empty && !$input_type_part->isNonEmpty()) {
            if ($atomic_comparison_result) {
                $atomic_comparison_result->type_coerced = true;
            }

            return false;
        }

        // no list has the keys of `array{0: int, 2: int}`, even if some of its keys fit
        if (!$all_types_contain
            && $atomic_comparison_result?->type_coerced
            && !AtomicTypeComparator::listCanHaveTheRequiredKeysOf(
                $codebase,
                $input_type_part,
                $container_type_part,
                for_coercion: true,
            )
        ) {
            $atomic_comparison_result->type_coerced = false;
        }

        return $all_types_contain;
    }

    /**
     * Whether the value an array may hold under a key it doesn't declare fits what the container declares for it
     *
     * @param array{Union, Union} $input_params the types of the keys the array doesn't declare and of their values
     */
    public static function isUndeclaredKeyContainedBy(
        Codebase $codebase,
        array $input_params,
        int|string $key,
        TKeyedArray $container,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality,
    ): bool {
        return !UnionTypeComparator::isContainedBy(
            $codebase,
            is_string($key) ? Type::getString($key) : Type::getInt(false, $key),
            $input_params[0],
        )
            || self::isPartContainedBy(
                $codebase,
                $input_params[1],
                $container->properties[$key],
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
                named_shape: $container,
                key: $key,
            );
    }

    /**
     * Whether the entries of the input the container doesn't declare fit the type of its other items
     *
     * @param array<array-key, Union> $input_properties
     * @param array{Union, Union} $fallback_params
     */
    private static function arePropertiesContainedByFallback(
        Codebase $codebase,
        array $input_properties,
        TKeyedArray $input_shape,
        array $fallback_params,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality,
    ): bool {
        [$key_type, $value_type] = $fallback_params;
        // treat fallback params as possibly undefined
        // otherwise comparison below would fail for list{0?:int} <=> list{...<int<0,max>, int>}
        // as the latter `int` is not marked as possibly_undefined
        $value_type = $value_type->setPossiblyUndefined(true);
        $all_contained = true;

        foreach ($input_properties as $key => $input_property_type) {
            $key_is_contained = self::isPartContainedBy(
                $codebase,
                is_string($key) ? Type::getString($key) : Type::getInt(false, $key),
                $key_type,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
                named_shape: $input_shape,
                key: $key,
                is_key: true,
            );
            if (!$key_is_contained && !$atomic_comparison_result) {
                return false;
            }

            $reasons = $atomic_comparison_result?->mismatch_reasons;

            if (!self::isPartContainedBy(
                $codebase,
                $input_property_type,
                $value_type,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
                named_shape: $input_shape,
                key: $key,
            )) {
                if (!$atomic_comparison_result) {
                    return false;
                }

                $all_contained = false;
            }

            if (!$key_is_contained) {
                $all_contained = false;

                // the value type of the fallback is not that of a key the container rules out
                $atomic_comparison_result->mismatch_reasons = $reasons;
            }
        }

        return $all_contained;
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
        bool $allow_float_int_equality,
    ): bool {
        $all_contained = true;
        $collects_reasons = $atomic_comparison_result?->mismatch_reasons !== null;
        // the reasons every input shape that fits no container shape gives: those of one of them would read as those
        // of the whole input
        $failed_shapes_reasons = null;
        $fitting_shapes = [];

        foreach ($input_shapes as $input_shape) {
            // the same union of shapes handed on as it is
            if (in_array($input_shape, $container_shapes, true)) {
                $fitting_shapes[] = $input_shape;

                continue;
            }

            $fit_comparison = new TypeComparisonResult();
            $failed_comparison = new TypeComparisonResult();
            if ($collects_reasons) {
                $failed_comparison->mismatch_reasons = [];
            }

            if (self::fitsOneShape(
                $codebase,
                $input_shape,
                $container_shapes,
                $allow_interface_equality,
                $fit_comparison,
                $allow_float_int_equality,
                $failed_comparison,
            ) || self::areSplitShapesContainedBy(
                $codebase,
                $input_shape,
                $container_shapes,
                $container_holds_empty,
                $allow_interface_equality,
                $fit_comparison,
                self::MAX_OPTIONAL_KEY_SPLITS,
                $allow_float_int_equality,
            )) {
                if ($atomic_comparison_result) {
                    if ($fit_comparison->to_string_cast) {
                        $atomic_comparison_result->to_string_cast = true;
                    }
                    $atomic_comparison_result->addTypeVariableBounds($fit_comparison);
                }

                $fitting_shapes[] = $input_shape;

                continue;
            }

            if (!$atomic_comparison_result) {
                return false;
            }

            $all_contained = false;
            $atomic_comparison_result->mergeFailedPart($failed_comparison);

            if ($collects_reasons) {
                $failed_shapes_reasons = $failed_shapes_reasons === null
                    ? $failed_comparison->mismatch_reasons ?? []
                    : MismatchReason::getCommon($failed_shapes_reasons, $failed_comparison->mismatch_reasons ?? []);
            }
        }

        if ($atomic_comparison_result && $failed_shapes_reasons !== null) {
            $atomic_comparison_result->mismatch_reasons = $failed_shapes_reasons === []
                ? null
                : self::getReasonsOfTheValue($failed_shapes_reasons, $fitting_shapes);
        }

        return $all_contained;
    }

    /**
     * The reasons the shapes that do not fit give, as they hold for a value that may also be one of the shapes that
     * fit: a key those have is only possibly undefined, and a reason about the value of a key they have would name
     * only a part of its type, so there are no reasons then.
     *
     * @param non-empty-list<MismatchReason> $reasons
     * @param list<TKeyedArray> $fitting_shapes
     * @return ?non-empty-list<MismatchReason>
     * @psalm-pure
     */
    private static function getReasonsOfTheValue(array $reasons, array $fitting_shapes): ?array
    {
        if ($fitting_shapes === []) {
            return $reasons;
        }

        $reasons_of_the_value = [];

        foreach ($reasons as $reason) {
            $fitting_shapes_have_key = false;

            foreach ($fitting_shapes as $fitting_shape) {
                if (isset($fitting_shape->properties[$reason->name]) || $fitting_shape->fallback_params !== null) {
                    $fitting_shapes_have_key = true;

                    break;
                }
            }

            if (!$fitting_shapes_have_key) {
                $reasons_of_the_value[] = $reason;
            } elseif ($reason->kind === MismatchKind::Missing) {
                $reasons_of_the_value[] = new MismatchReason(
                    MismatchKind::PossiblyUndefined,
                    $reason->name,
                    $reason->owner,
                );
            } elseif ($reason->kind === MismatchKind::NotContained) {
                return null;
            } else {
                $reasons_of_the_value[] = $reason;
            }
        }

        // the shapes that fit may need other changes to fit with them
        return MismatchReason::amongOthers($reasons_of_the_value);
    }

    /**
     * Compares a union of shapes, as the comparison that does not explain a mismatch does, with their keys combined.
     * The combined keys would name the mismatch of none of the shapes: the reasons are those each shape that does not
     * fit gives.
     */
    private static function isUnionOfShapesContainedBy(
        Codebase $codebase,
        TKeyedArray $input_type_part,
        TKeyedArray $container_type_part,
        bool $allow_interface_equality,
        TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality,
    ): bool {
        if (self::isContainedBy(
            $codebase,
            $input_type_part,
            $container_type_part,
            $allow_interface_equality,
            $atomic_comparison_result->stopRecordingReasons(),
            $allow_float_int_equality,
        )) {
            return true;
        }

        $shapes_comparison = new TypeComparisonResult();
        $shapes_comparison->mismatch_reasons = [];

        self::areShapesContainedBy(
            $codebase,
            $input_type_part->disjoint_shapes_beside_empty ?? $input_type_part->getDisjointShapes(),
            [$container_type_part],
            $container_type_part->getMinCount() === 0,
            $allow_interface_equality,
            $shapes_comparison,
            $allow_float_int_equality,
        );

        $reasons = $shapes_comparison->mismatch_reasons ?? [];

        if ($input_type_part->disjoint_shapes_beside_empty !== null) {
            // the empty array has nothing wrong but the keys it lacks, which may be more than those the shapes lack
            $reasons = MismatchReason::amongOthers(array_values(array_filter(
                $reasons,
                static fn(MismatchReason $reason): bool => $reason->kind === MismatchKind::Missing,
            )));
        }

        $atomic_comparison_result->mismatch_reasons = $reasons === [] ? null : $reasons;

        return false;
    }

    /**
     * Whether an unsealed array may have a key it does not declare, through its fallback key type. It may unless each
     * part of the key type is proven to exclude the PHP value of the key: a key too long for a literal type, a class
     * string, a template, key-of<T>… prove nothing.
     */
    public static function canFallbackHaveKey(
        Codebase $codebase,
        TKeyedArray $named_shape,
        int|string $key,
        Union $fallback_key_type,
    ): bool {
        $is_class_key = isset($named_shape->class_strings[$key]);
        $literal_key = is_string($key) && !$is_class_key && strlen($key) < Config::getInstance()->max_string_length
            ? new Union([TLiteralString::make($key)])
            : null;

        foreach ($fallback_key_type->getAtomicTypes() as $fallback_key_part) {
            $excludes_key = match (true) {
                $fallback_key_part instanceof TLiteralInt => $fallback_key_part->value !== $key,
                $fallback_key_part instanceof TIntRange => is_string($key) || !$fallback_key_part->contains($key),
                $fallback_key_part instanceof TInt => is_string($key),
                $fallback_key_part instanceof TLiteralClassString => false,
                // a numeric string is cast to an int key
                $fallback_key_part instanceof TLiteralString => $is_class_key
                    // a class name is the same whatever the case it is written in
                    ? strcasecmp($fallback_key_part->value, (string) $key) !== 0
                    : $fallback_key_part->value !== (string) $key,
                $fallback_key_part instanceof TString
                    && !$fallback_key_part instanceof TClassString
                    && !$fallback_key_part instanceof TCallableString
                    && !$fallback_key_part instanceof TTraitString
                    && !$fallback_key_part instanceof TDependentGetClass
                    && !$fallback_key_part instanceof TDependentGetType
                    && !$fallback_key_part instanceof TDependentGetDebugType
                        // a string key that spells an int in decimal is stored as that int
                        => (is_int($key) && $fallback_key_part instanceof TNonDecimalIntString)
                            || ($literal_key !== null && !UnionTypeComparator::isContainedBy(
                                $codebase,
                                $literal_key,
                                new Union([$fallback_key_part]),
                            )),
                default => false,
            };

            if (!$excludes_key) {
                return true;
            }
        }

        return false;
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
        bool $allow_float_int_equality,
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
            if ($properties !== []) {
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
                    $allow_float_int_equality,
                )
                    && !self::areSplitShapesContainedBy(
                        $codebase,
                        $part,
                        $container_shapes,
                        $container_holds_empty,
                        $allow_interface_equality,
                        $split_comparison,
                        $splits_left - 1,
                        $allow_float_int_equality,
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
     * @param ?TypeComparisonResult $failed_comparison takes what any of the shapes it does not fit says of the
     *                                                 mismatch, and the reasons they all give if it has reasons
     */
    private static function fitsOneShape(
        Codebase $codebase,
        TKeyedArray $input_shape,
        array $container_shapes,
        bool $allow_interface_equality,
        TypeComparisonResult $fit_comparison,
        bool $allow_float_int_equality,
        ?TypeComparisonResult $failed_comparison = null,
    ): bool {
        $collects_reasons = $failed_comparison?->mismatch_reasons !== null;
        $common_reasons = null;
        $cast_comparison = null;

        foreach ($container_shapes as $container_shape) {
            $shape_comparison = new TypeComparisonResult();
            if ($collects_reasons) {
                $shape_comparison->mismatch_reasons = [];
            }

            if (self::isContainedBy(
                $codebase,
                $input_shape,
                $container_shape,
                $allow_interface_equality,
                $shape_comparison,
                $allow_float_int_equality,
            )) {
                if ($shape_comparison->to_string_cast !== true) {
                    $fit_comparison->addTypeVariableBounds($shape_comparison);

                    return true;
                }

                $cast_comparison ??= $shape_comparison;

                continue;
            }

            if ($failed_comparison === null) {
                continue;
            }

            // an input that always has a key the shape lacks is no parent type of it
            if ($shape_comparison->type_coerced && !$shape_comparison->has_undeclared_key) {
                $failed_comparison->type_coerced = true;
            }
            if ($shape_comparison->type_coerced_from_mixed) {
                $failed_comparison->type_coerced_from_mixed = true;
            }
            if ($shape_comparison->type_coerced_from_as_mixed) {
                $failed_comparison->type_coerced_from_as_mixed = true;
            }
            if ($shape_comparison->type_coerced_from_scalar) {
                $failed_comparison->type_coerced_from_scalar = true;
            }
            if ($shape_comparison->scalar_type_match_found) {
                $failed_comparison->scalar_type_match_found = true;
            }

            // a reason holds whichever shape the input was meant for only if every shape gives it
            if ($collects_reasons) {
                $common_reasons = $common_reasons === null
                    ? $shape_comparison->mismatch_reasons ?? []
                    : MismatchReason::getCommon($common_reasons, $shape_comparison->mismatch_reasons ?? []);
                $failed_comparison->mismatch_reasons = $common_reasons;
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
     * @param ?TKeyedArray $named_shape the shape that names the part by $key, if a mismatch of it is to be named
     * @param bool $is_key whether the part is $key itself, compared with the container's fallback key type
     */
    private static function isPartContainedBy(
        Codebase $codebase,
        Union $input_part,
        Union $container_part,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality,
        bool $check_parent_type = false,
        ?TKeyedArray $named_shape = null,
        int|string $key = 0,
        bool $is_key = false,
    ): bool {
        $part_comparison = $atomic_comparison_result ? new TypeComparisonResult() : null;
        if ($part_comparison && $named_shape && $atomic_comparison_result?->mismatch_reasons !== null) {
            $part_comparison->mismatch_reasons = [];
        }

        $is_contained = UnionTypeComparator::isContainedBy(
            $codebase,
            $input_part,
            $container_part,
            $input_part->ignore_nullable_issues,
            $input_part->ignore_falsable_issues,
            $part_comparison,
            $allow_interface_equality,
            $allow_float_int_equality,
        );

        if (!$atomic_comparison_result || !$part_comparison) {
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
                    $allow_float_int_equality,
                )
                    || $inverse_part_comparison->type_coerced_from_scalar
                ) {
                    $part_comparison->type_coerced = true;
                }
            }

            if (!$named_shape || $atomic_comparison_result->mismatch_reasons === null) {
                $reason = null;
            } elseif ($is_key) {
                // the comparison may reject a key the fallback key type allows: a class string, a key too long
                // for a literal type
                $reason = self::canFallbackHaveKey($codebase, $named_shape, $key, $container_part)
                    ? null
                    : new MismatchReason(MismatchKind::Unexpected, $key, $named_shape);
            } else {
                $reason = new MismatchReason(
                    MismatchKind::NotContained,
                    $key,
                    $named_shape,
                    TypeVariableResolver::resolveForMessage($container_part, $codebase, from_call: null),
                    TypeVariableResolver::resolveForMessage($input_part, $codebase),
                    $part_comparison->mismatch_reasons === [] ? null : $part_comparison->mismatch_reasons,
                );
            }

            $atomic_comparison_result->mergeFailedPart($part_comparison, $reason);
        }

        $atomic_comparison_result->addTypeVariableBounds($part_comparison);

        return $is_contained;
    }

    /**
     * Whether an object has the properties of an object shape
     */
    public static function isContainedByObjectWithProperties(
        Codebase $codebase,
        TNamedObject|TObjectWithProperties|TTemplateParam|TIterable $input_type_part,
        TObjectWithProperties $container_type_part,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality,
    ): bool {
        return self::arePropertiesContainedBy(
            $codebase,
            self::getIntersectionMembers($input_type_part),
            $container_type_part,
            $allow_interface_equality,
            $atomic_comparison_result,
            $allow_float_int_equality,
        );
    }

    /**
     * Whether an object of all of $input_members has the properties of a shape
     *
     * @param list<Atomic> $input_members
     */
    private static function arePropertiesContainedBy(
        Codebase $codebase,
        array $input_members,
        TObjectWithProperties $container_type_part,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality,
    ): bool {
        foreach ($input_members as $offset => $input_member) {
            if (!$input_member instanceof TTemplateParam) {
                continue;
            }

            unset($input_members[$offset]);

            // a template is of any of the types of its bound that are objects
            return array_all(
                array_filter(
                    $input_member->as->getAtomicTypes(),
                    static fn(Atomic $type): bool => $type->isObjectType(),
                ) ?: [new TObject()],
                static fn(Atomic $type): bool => self::arePropertiesContainedBy(
                    $codebase,
                    [...array_values($input_members), ...self::getIntersectionMembers($type)],
                    $container_type_part,
                    $allow_interface_equality,
                    $atomic_comparison_result,
                    $allow_float_int_equality,
                ),
            );
        }

        // the value has the properties of every class and object shape of an intersection
        $input_property_types = [];

        foreach ($input_members as $input_member) {
            if ($input_member instanceof TObjectWithProperties) {
                $member_properties = $input_member->properties;
            } elseif ($input_member instanceof TNamedObject) {
                $member_properties = self::coerceToObjectWithProperties(
                    $codebase,
                    $input_member,
                    $container_type_part,
                )->properties ?? [];
            } else {
                continue;
            }

            foreach ($member_properties as $property_name => $property_type) {
                $input_property_types[$property_name][] = $property_type;
            }
        }

        $all_types_contain = true;

        foreach ($container_type_part->properties as $property_name => $container_property_type) {
            if (!isset($input_property_types[$property_name])) {
                if (!$container_property_type->possibly_undefined) {
                    $all_types_contain = false;
                }

                continue;
            }

            if (!self::isPropertyContainedBy(
                $codebase,
                $input_property_types[$property_name],
                $container_property_type,
                $allow_interface_equality,
                $atomic_comparison_result,
                $allow_float_int_equality,
            )) {
                $all_types_contain = false;
            }

            if (!$all_types_contain && !$atomic_comparison_result) {
                return false;
            }
        }

        return $all_types_contain;
    }

    /**
     * @return non-empty-list<Atomic>
     * @psalm-pure
     */
    private static function getIntersectionMembers(Atomic $type): array
    {
        return $type instanceof TNamedObject
            || $type instanceof TObjectWithProperties
            || $type instanceof TTemplateParam
            || $type instanceof TIterable
                ? [$type, ...array_values($type->extra_types)]
                : [$type];
    }

    /**
     * Whether a property that is of each of $input_property_types, one per member of an intersection, fits: one
     * member that fits is enough, and it is a coercion only if every member can hold the container's type.
     *
     * @param non-empty-list<Union> $input_property_types
     */
    private static function isPropertyContainedBy(
        Codebase $codebase,
        array $input_property_types,
        Union $container_property_type,
        bool $allow_interface_equality,
        ?TypeComparisonResult $atomic_comparison_result,
        bool $allow_float_int_equality,
    ): bool {
        $failed_comparison = new TypeComparisonResult();
        $value_fits = false;

        foreach ($input_property_types as $input_property_type) {
            $may_be_missing = $input_property_type->possibly_undefined && !$container_property_type->possibly_undefined;
            $member_comparison = $atomic_comparison_result ? new TypeComparisonResult() : null;

            if (self::isPartContainedBy(
                $codebase,
                $may_be_missing ? $input_property_type->setPossiblyUndefined(false) : $input_property_type,
                $container_property_type,
                $allow_interface_equality,
                $member_comparison,
                $allow_float_int_equality,
                !$may_be_missing,
            )) {
                if (!$may_be_missing) {
                    if ($atomic_comparison_result && $member_comparison) {
                        if ($member_comparison->to_string_cast) {
                            $atomic_comparison_result->to_string_cast = true;
                        }
                        $atomic_comparison_result->addTypeVariableBounds($member_comparison);
                    }

                    return true;
                }

                $value_fits = true;
            } elseif ($member_comparison) {
                $failed_comparison->mergeFailedPart($member_comparison);
                $failed_comparison->addTypeVariableBounds($member_comparison);
            }
        }

        // a value that fits, of a property that may be missing, says nothing of the other properties
        if (!$value_fits) {
            $atomic_comparison_result?->mergeFailedPart($failed_comparison);
            $atomic_comparison_result?->addTypeVariableBounds($failed_comparison);
        }

        return false;
    }

    /**
     * The properties of the object shape that an object of the class has, with the types a read of them gives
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

        $properties = [];

        foreach ($container_type_part->properties as $property_name => $_) {
            $property_type = self::getReadPropertyType($codebase, $storage, (string) $property_name, $input_type_part);

            if ($property_type !== null) {
                $properties[$property_name] = $property_type;
            }
        }

        return new TObjectWithProperties($properties);
    }

    /**
     * The type the class gives to `$o->foo` read outside of it, null if it can't be read there
     */
    private static function getReadPropertyType(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $property_name,
        TNamedObject $object_type,
    ): ?Union {
        if (isset($class_storage->appearing_property_ids[$property_name])) {
            $property_id = $class_storage->name . '::$' . $property_name;
            $property_storage = $codebase->properties->findStorage($property_id);

            if ($property_storage === null) {
                return Type::getMixed();
            }

            if ($property_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC
                && !$property_storage->is_static
            ) {
                $property_type = $codebase->properties->getPropertyType($property_id, false);

                return $property_type === null
                    ? Type::getMixed()
                    : AtomicPropertyFetchAnalyzer::localizeReadType(
                        $codebase,
                        $property_type,
                        $object_type,
                        $class_storage,
                        $codebase->classlike_storage_provider->get(
                            $class_storage->declaring_property_ids[$property_name],
                        ),
                        $property_id,
                    );
            }
        }

        // a `@property` is readable as the fetch of the property finds it
        if (isset($class_storage->pseudo_property_get_types['$' . $property_name])
            && (isset($class_storage->declaring_method_ids['__get'])
                || PropertyAccessAnalyzer::hasPseudoPropertiesWithoutMagicMethod($codebase, $class_storage))
        ) {
            return AtomicPropertyFetchAnalyzer::getPseudoPropertyReadType(
                $codebase,
                $class_storage,
                $property_name,
                $object_type,
                null,
            );
        }

        return null;
    }
}
