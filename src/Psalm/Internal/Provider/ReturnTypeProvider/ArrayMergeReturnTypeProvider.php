<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function array_values;
use function count;
use function is_int;
use function is_string;

/**
 * @internal
 */
final class ArrayMergeReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_merge', 'array_merge_recursive', 'array_replace'];
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        if (!$statements_source instanceof StatementsAnalyzer
            || !$call_args
        ) {
            return Type::getMixed();
        }

        $function_id = $event->getFunctionId();
        $codebase = $statements_source->getCodebase();

        $args = [];
        $never_type = null;
        foreach ($call_args as $call_arg) {
            $call_arg_type = $statements_source->node_data->getType($call_arg->value);
            if (CastAnalyzer::cantExist($call_arg_type)) {
                $never_type = CastAnalyzer::getNeverFrom($call_arg_type);
                if (!$never_type->hasFlag(Union::KIND_FROM_DOCBLOCK)) {
                    return $never_type;
                }
            }

            $args[] = [$call_arg_type, $call_arg->unpack];
        }

        if ($never_type !== null) {
            return $never_type;
        }

        // the shapes kept apart in an argument are merged one at a time, with each shape of the other arguments
        $arg_lists = [[]];
        foreach ($args as [$arg_type, $unpack]) {
            if ($arg_type === null) {
                return $function_id === 'array_merge_recursive' ? null : Type::getArray();
            }

            // a template is merged, or unpacked, as its bound
            $arg_lists = self::addArg($arg_lists, ArrayAnalyzer::getUnpackedType($codebase, $arg_type), $unpack);
        }

        if (count($arg_lists) === 1) {
            return self::getReturnTypeForArgList($arg_lists[0], $function_id, $codebase);
        }

        $return_types = [];
        foreach ($arg_lists as $arg_list) {
            $return_type = self::getReturnTypeForArgList($arg_list, $function_id, $codebase);
            if ($return_type === null) {
                return null;
            }

            $return_types = [...$return_types, ...array_values($return_type->getAtomicTypes())];
        }

        return TypeCombiner::combine($return_types, $codebase);
    }

    /**
     * Adds an argument to each list of arguments, once for each shape kept apart in it. An unpacked list of a known
     * length adds its items, each as an argument.
     *
     * @param non-empty-list<list<array{Union, bool}>> $arg_lists
     * @return non-empty-list<list<array{Union, bool}>>
     * @psalm-pure
     */
    private static function addArg(array $arg_lists, Union $type, bool $unpack): array
    {
        $next_arg_lists = [];

        foreach (ArrayAnalyzer::getTypePerDisjointShape($type) as $shape_type) {
            $unpacked_list = $unpack && $shape_type->isSingleAtomic() ? $shape_type->getSingleAtomic() : null;

            if (!$unpacked_list instanceof TKeyedArray
                || $unpacked_list->getMinCount() !== $unpacked_list->getMaxCount()
            ) {
                foreach ($arg_lists as $arg_list) {
                    $next_arg_lists[] = [...$arg_list, [$shape_type, $unpack]];
                }

                continue;
            }

            $shape_arg_lists = $arg_lists;
            foreach ($unpacked_list->properties as $item_type) {
                $shape_arg_lists = self::addArg($shape_arg_lists, $item_type, false);
            }

            $next_arg_lists = [...$next_arg_lists, ...$shape_arg_lists];
        }

        if (count($next_arg_lists) > ArrayAnalyzer::MAX_SHAPE_COMBINATIONS) {
            $next_arg_lists = [];
            foreach ($arg_lists as $arg_list) {
                $next_arg_lists[] = [...$arg_list, [$type, $unpack]];
            }
        }

        return $next_arg_lists;
    }

    /**
     * The types of the arrays an unpacked argument passes, whether their number is unknown, and whether there may be
     * none; null when it isn't an array
     *
     * @return array{list<Atomic>, bool, bool}|null
     * @psalm-capabilities read-props
     */
    private static function getUnpackedTypeParts(Atomic $type_part): ?array
    {
        if ($type_part instanceof TKeyedArray && $type_part->getMinCount() === $type_part->getMaxCount()) {
            $unpacked_type_parts = [];
            foreach ($type_part->properties as $t) {
                $unpacked_type_parts = [...$unpacked_type_parts, ...array_values($t->getAtomicTypes())];
            }

            return [$unpacked_type_parts, false, false];
        }

        $value_type = ArrayType::infer($type_part)?->value;

        return $value_type === null
            ? null
            : [array_values($value_type->getAtomicTypes()), true, !ArrayType::isNonEmpty($type_part)];
    }

    /**
     * The values under a key several arrays have, merged as array_merge_recursive() merges them: one that isn't an
     * array is put into a list first. The int keys of the first value are kept and the others appended after them,
     * which equals merging only if they are surely 0, 1, 2..., as in a list
     *
     * @param non-empty-list<Union> $values
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function mergeSharedValues(array $values, Codebase $codebase): ?Union
    {
        $args = [];

        foreach ($values as $i => $value) {
            // merging what a recursive alias names may merge the same types again
            if ($value->hasFlag(Union::POSSIBLY_UNDEFINED) || $value->getRecursiveParts() !== null) {
                return null;
            }

            $array = $value->isSingleAtomic() ? $value->getSingleAtomic() : null;

            if ($array instanceof TArray && $array->isEmptyArray()) {
                continue;
            }

            if ($array instanceof TKeyedArray) {
                if ($i === 0 && !$array->is_list) {
                    if ($array->fallback_params !== null) {
                        return null;
                    }

                    $next_int_key = 0;

                    foreach ($array->properties as $key => $item) {
                        if (!is_int($key)) {
                            continue;
                        }

                        if ($key !== $next_int_key || $item->hasFlag(Union::POSSIBLY_UNDEFINED)) {
                            return null;
                        }

                        $next_int_key++;
                    }
                }

                $args[] = [$value, false];

                continue;
            }

            foreach ($value->getAtomicTypes() as $atomic) {
                if (!$atomic instanceof Scalar && !$atomic instanceof TNull) {
                    return null;
                }
            }

            $args[] = [new Union([TKeyedArray::make([$value], is_list: true)]), false];
        }

        return self::getReturnTypeForArgList($args, 'array_merge_recursive', $codebase);
    }

    /**
     * array_merge_recursive() merges the values of a string key that several arrays have, where the first of them has
     * the key: a value that isn't an array goes into a list. Merging then equals merging the arrays with that merged
     * value instead. Null when an array may have string keys not known, or when a value under a shared key may be
     * missing, an object or an array of unknown keys, or holds an array or not. The int keys not known are appended.
     *
     * @param list<array{Union, bool}> $args
     * @return list<array{Union, bool}>|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function mergeValuesOfSharedKeys(array $args, Codebase $codebase): ?array
    {
        $keyed_arrays = [];
        $values_by_key = [];

        foreach ($args as [$call_arg_type, $unpack]) {
            $keyed_array = !$unpack && $call_arg_type->isSingleAtomic() ? $call_arg_type->getSingleAtomic() : null;

            if ($keyed_array instanceof TArray && $keyed_array->isEmptyArray()) {
                continue;
            }

            if (!$keyed_array instanceof TKeyedArray
                || ($keyed_array->fallback_params !== null && !$keyed_array->fallback_params[0]->isInt())
            ) {
                return null;
            }

            $keyed_arrays[] = $keyed_array;

            foreach ($keyed_array->properties as $key => $value) {
                if (is_string($key)) {
                    $values_by_key[$key][] = $value;
                }
            }
        }

        $merged_args = [];
        $merged_keys = [];

        foreach ($keyed_arrays as $keyed_array) {
            $properties = $keyed_array->properties;

            foreach ($properties as $key => $_) {
                if (!is_string($key) || count($values_by_key[$key]) === 1) {
                    continue;
                }

                if (isset($merged_keys[$key])) {
                    unset($properties[$key]);

                    continue;
                }

                $merged_value = self::mergeSharedValues($values_by_key[$key], $codebase);

                if ($merged_value === null) {
                    return null;
                }

                $properties[$key] = $merged_value;
                $merged_keys[$key] = true;
            }

            if ($properties) {
                $merged_args[] = [new Union([$keyed_array->setProperties($properties)]), false];
            } elseif ($keyed_array->fallback_params !== null) {
                $merged_args[] = [new Union([new TArray($keyed_array->fallback_params)]), false];
            }
        }

        return $merged_args;
    }

    /**
     * @param list<array{Union, bool}> $args the type of each argument, and whether it is unpacked
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getReturnTypeForArgList(array $args, string $function_id, Codebase $codebase): ?Union
    {
        if ($function_id === 'array_merge_recursive') {
            $args = self::mergeValuesOfSharedKeys($args, $codebase);

            if ($args === null) {
                return null;
            }
        }

        $merged_array = new MergedArray($function_id === 'array_replace', $codebase);

        foreach ($args as [$call_arg_type, $unpack]) {
            foreach ($call_arg_type->getAtomicTypes() as $type_part) {
                $unpacked = $unpack ? self::getUnpackedTypeParts($type_part) : [[$type_part], false, false];

                if ($unpacked === null) {
                    return Type::getArray();
                }

                [$merged_types, $any_number, $possibly_none] = $unpacked;

                foreach ($merged_types as $merged_type) {
                    if ($merged_type instanceof TKeyedArray) {
                        $merged_array->addShape($merged_type, $any_number, $possibly_none);
                    } elseif ($merged_type instanceof TArray) {
                        $merged_array->addArray($merged_type, $possibly_none);
                    } elseif ($merged_type instanceof TMixed && $merged_type->from_loop_isset) {
                        $merged_array->addArray(
                            new TArray([Type::getArrayKey(), Type::getMixed(true)]),
                            $possibly_none,
                        );
                    } elseif (!($merged_type instanceof TFalse && $call_arg_type->hasFlag(Union::IGNORE_FALSABLE_ISSUES))
                        && !($merged_type instanceof TNull && $call_arg_type->hasFlag(Union::IGNORE_NULLABLE_ISSUES))
                    ) {
                        return Type::getArray();
                    }
                }
            }
        }

        return $merged_array->getType();
    }
}
