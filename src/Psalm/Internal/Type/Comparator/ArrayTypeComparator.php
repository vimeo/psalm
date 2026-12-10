<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Internal\TypeVisitor\ContainsDisjointShapesVisitor;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

use function assert;
use function count;

/**
 * @internal
 */
final class ArrayTypeComparator
{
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
    ): bool {
        $all_types_contain = true;

        $is_empty_array = $input_type_part->equals(
            new TArray([
                new Union([new TNever()]),
                new Union([new TNever()]),
            ]),
            false,
        );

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
            if ($atomic_comparison_result) {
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

        // the keys and the values of a generic array are named in the reasons of a mismatch: those of the generic
        // array a shape or a class-string-map is compared as are not its own
        $named_array = $container_type_part instanceof TArray
            && !$input_type_part instanceof TClassStringMap
            && $atomic_comparison_result?->mismatch_reasons !== null
            ? $container_type_part
            : null;

        if ($container_type_part instanceof TKeyedArray) {
            $container_type_part = $container_type_part->getGenericArrayType();
        }

        $keyed_input = null;

        if ($input_type_part instanceof TKeyedArray) {
            $keyed_input = $input_type_part;
            $input_type_part = $input_type_part->getGenericArrayType();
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

        // each value fits on its own: combined, the values may merge shapes the container keeps apart
        if ($keyed_input !== null
            && count($keyed_input->properties) + ($keyed_input->fallback_params === null ? 0 : 1) > 1
            && self::containsDisjointShapes($container_type_part->type_params[1])
        ) {
            $input_values = [];
            foreach ($keyed_input->properties as $property) {
                $input_values[] = $property->setPossiblyUndefined(false);
            }
            if ($keyed_input->fallback_params !== null) {
                $input_values[] = $keyed_input->fallback_params[1];
            }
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
                if ($named_array && $input_values === null) {
                    $param_comparison_result->mismatch_reasons = [];
                }

                if (!UnionTypeComparator::isContainedBy(
                    $codebase,
                    $input_part,
                    $container_param,
                    $input_part->ignore_nullable_issues,
                    $input_part->ignore_falsable_issues,
                    $param_comparison_result,
                    $allow_interface_equality,
                )) {
                    $atomic_comparison_result?->mergeFailedPart(
                        $param_comparison_result,
                        // the values of a shape compared one by one are no values of the generic array
                        $named_array && $input_values === null && !$param_comparison_result->type_coerced_from_as_mixed
                            ? new MismatchReason(
                                MismatchKind::NotContained,
                                $i,
                                $named_array,
                                $container_param,
                                $input_part,
                                $param_comparison_result->mismatch_reasons === []
                                    ? null
                                    : $param_comparison_result->mismatch_reasons,
                                false,
                                $i === 0 ? MismatchPart::Keys : MismatchPart::Values,
                            )
                            : null,
                    );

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

        if ($container_type_part instanceof TNonEmptyArray
            && !$input_type_part instanceof TNonEmptyArray
        ) {
            if ($atomic_comparison_result) {
                if ($all_types_contain) {
                    $atomic_comparison_result->type_coerced = true;
                }

                // the input may hold no values
                $atomic_comparison_result->stopRecordingReasons();
            }

            return false;
        }

        return $all_types_contain;
    }

    /**
     * @psalm-pure
     */
    public static function containsDisjointShapes(Union $type): bool
    {
        $visitor = new ContainsDisjointShapesVisitor();
        $visitor->traverseArray($type->getAtomicTypes());

        return $visitor->matches();
    }
}
