<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\StringRefinement;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

use function array_merge;
use function array_values;
use function count;
use function is_int;
use function is_string;
use function max;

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
        foreach ($call_args as $call_arg) {
            if (!($call_arg_type = $statements_source->node_data->getType($call_arg->value))) {
                return $function_id === 'array_merge_recursive' ? null : Type::getArray();
            }

            // a template is merged, or unpacked, as its bound
            $args[] = [ArrayAnalyzer::getUnpackedType($codebase, $call_arg_type), $call_arg->unpack];
        }

        // the shapes kept apart in an argument are merged one at a time, with each shape of the other arguments
        $arg_lists = [[]];
        foreach ($args as [$arg_type, $unpack]) {
            $arg_lists = self::addArg($arg_lists, $arg_type, $unpack);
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
                || $unpacked_list->fallback_params !== null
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
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getUnpackedTypeParts(Atomic $type_part): ?array
    {
        if ($type_part instanceof TKeyedArray) {
            if (!$type_part->fallback_params && $type_part->getMinCount() === $type_part->getMaxCount()) {
                $unpacked_type_parts = [];
                foreach ($type_part->properties as $t) {
                    $unpacked_type_parts = [...$unpacked_type_parts, ...array_values($t->getAtomicTypes())];
                }

                return [$unpacked_type_parts, false, !$type_part->isNonEmpty()];
            }

            return [
                array_values($type_part->getGenericValueType()->getAtomicTypes()),
                true,
                !$type_part->isNonEmpty(),
            ];
        }

        if ($type_part instanceof TArray) {
            return [
                array_values($type_part->type_params[1]->getAtomicTypes()),
                true,
                !$type_part instanceof TNonEmptyArray,
            ];
        }

        return null;
    }

    /**
     * The type of a key a merged array has, or may have: where it doesn't, the key keeps the values the earlier arrays
     * whose keys aren't known may have under it. Such a key is new, as it would replace the known value otherwise.
     * array_merge() appends int keys, so only string keys reach here for it
     *
     * @param list<array{Union, Union}> $sources
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function addValuesOfSources(array $sources, int|string $key, Union $type): Union
    {
        if (!$type->possibly_undefined) {
            return $type;
        }

        foreach ($sources as [$key_type, $value_type]) {
            if (self::canHoldKey($key_type, $key)) {
                $type = Type::combineUnionTypes($type, $value_type)->setPossiblyUndefined(true);
            }
        }

        return $type;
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
            if ($value->possibly_undefined || $value->getRecursiveParts() !== null) {
                return null;
            }

            $array = $value->isSingleAtomic() ? $value->getSingleAtomic() : null;

            if ($array instanceof TArray && $array->isEmptyArray()) {
                $args[] = [$value, false];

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

                        if ($key !== $next_int_key || $item->possibly_undefined) {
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
                $keyed_arrays[] = null;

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
            if ($keyed_array === null) {
                $merged_args[] = [Type::getEmptyArray(), false];

                continue;
            }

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
            } else {
                $merged_args[] = [Type::getEmptyArray(), false];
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

        return self::getReturnTypeForArgs($args, $function_id, $codebase);
    }

    /**
     * @param list<array{Union, bool}> $args the type of each argument, and whether it is unpacked
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getReturnTypeForArgs(array $args, string $function_id, Codebase $codebase): Union
    {
        $is_replace = $function_id === 'array_replace';

        $inner_value_types = [];
        $inner_key_types = [];

        $generic_properties = [];
        $class_strings = [];
        $all_keyed_arrays = true;
        $all_int_offsets = true;
        $all_nonempty_lists = true;
        $any_nonempty = false;
        $all_empty = true;

        $max_keyed_array_size = 0;
        // whether array_merge() appends an item under a new int key: such a merge adds keys each time it runs
        $appends_items = false;

        // after an array with an unknown number of int keys, the elements of the next lists land at unknown positions
        $offsets_unknown = false;

        // the key and value types of the merged arrays whose keys aren't known
        $generic_sources = [];

        foreach ($args as [$call_arg_type, $unpack]) {
            $arg_has_unknown_length = false;

            foreach ($call_arg_type->getAtomicTypes() as $type_part) {
                $unpacked = $unpack ? self::getUnpackedTypeParts($type_part) : [[$type_part], false, false];

                if ($unpacked === null) {
                    return Type::getArray();
                }

                [$unpacked_type_parts, $unpacking_indefinite_number_of_args, $unpacking_possibly_empty] = $unpacked;

                foreach ($unpacked_type_parts as $unpacked_type_part) {
                    if (($unpacked_type_part instanceof TFalse
                            && $call_arg_type->ignore_falsable_issues)
                        || ($unpacked_type_part instanceof TNull
                            && $call_arg_type->ignore_nullable_issues)
                    ) {
                        continue;
                    }

                    if ($unpacked_type_part instanceof TKeyedArray) {
                        $all_empty = false;

                        $max_keyed_array_size = max(
                            $max_keyed_array_size,
                            count($unpacked_type_part->properties),
                        );

                        if ($unpacked_type_part->fallback_params !== null) {
                            $generic_properties = self::addFallbackToKnownKeys(
                                $generic_properties,
                                $unpacked_type_part,
                                $unpacked_type_part->fallback_params,
                                $is_replace,
                                $codebase,
                            );
                        }

                        // a shape that is not a list does not order its int keys: only a single one has a known offset
                        $shape_offsets_unknown = $offsets_unknown
                            || (!$unpacked_type_part->is_list
                                && (ArrayAnalyzer::hasSeveralIntKeys($unpacked_type_part)
                                    || ($unpacked_type_part->fallback_params !== null
                                        && ArrayAnalyzer::canHoldAnInt($unpacked_type_part->fallback_params[0]))));

                        $added_inner_values = false;
                        foreach ($unpacked_type_part->properties as $key => $type) {
                            if (!$type->possibly_undefined && !$unpacking_possibly_empty) {
                                $any_nonempty = true;
                            }
                            if (is_string($key)) {
                                $all_int_offsets = false;
                            } elseif (!$is_replace) {
                                if ($unpacking_indefinite_number_of_args
                                    || $type->possibly_undefined
                                    || $shape_offsets_unknown
                                ) {
                                    $added_inner_values = true;
                                    foreach ($type->getAtomicTypes() as $atomic_type) {
                                        $inner_value_types[] = $atomic_type;
                                    }
                                } else {
                                    $generic_properties[] = $type;
                                    $appends_items = true;
                                }
                                continue;
                            }

                            if (is_string($key) && isset($unpacked_type_part->class_strings[$key])) {
                                $class_strings[$key] = true;
                            }

                            if (!isset($generic_properties[$key]) || (
                                !$type->possibly_undefined
                                    && !$unpacking_possibly_empty
                            )) {
                                if ($unpacking_possibly_empty) {
                                    $type = $type->setPossiblyUndefined(true);
                                }
                                $generic_properties[$key] = self::addValuesOfSources($generic_sources, $key, $type);
                            } else {
                                $was_possibly_undefined = $generic_properties[$key]->possibly_undefined;

                                $generic_properties[$key] = Type::combineUnionTypes(
                                    $generic_properties[$key],
                                    $type,
                                    $codebase,
                                    false,
                                    true,
                                    TypeCombiner::LITERAL_LIMIT,
                                    $was_possibly_undefined,
                                );
                            }
                        }

                        if (!$unpacked_type_part->is_list) {
                            $all_nonempty_lists = false;

                            // array_replace() keeps the keys, so a shape that is not a list stays unlisted
                            if ($is_replace) {
                                $all_int_offsets = false;
                            }
                        }

                        if ($added_inner_values) {
                            $arg_has_unknown_length = true;
                            $all_keyed_arrays = false;
                            $inner_key_types []= new TInt;
                        }

                        if ($unpacked_type_part->fallback_params !== null) {
                            $generic_sources[] = $unpacked_type_part->fallback_params;
                            $arg_has_unknown_length = $arg_has_unknown_length
                                || ArrayAnalyzer::canHoldAnInt($unpacked_type_part->fallback_params[0]);
                            $all_keyed_arrays = false;
                            $inner_value_types = array_merge(
                                $inner_value_types,
                                array_values($unpacked_type_part->fallback_params[1]->getAtomicTypes()),
                            );
                            $inner_key_types = array_merge(
                                $inner_key_types,
                                array_values($unpacked_type_part->fallback_params[0]->getAtomicTypes()),
                            );
                        }

                        continue;
                    }

                    if ($unpacked_type_part instanceof TMixed
                        && $unpacked_type_part->from_loop_isset
                    ) {
                        $unpacked_type_part = new TArray([
                            Type::getArrayKey(),
                            Type::getMixed(true),
                        ]);
                    }

                    if ($unpacked_type_part instanceof TArray) {
                        if ($unpacked_type_part->isEmptyArray()) {
                            continue;
                        }

                        // an array of unknown keys may hold any key merged before it
                        $generic_properties = self::addValueToKnownKeys(
                            $generic_properties,
                            $unpacked_type_part->type_params[1],
                            $codebase,
                        );

                        $generic_sources[] = $unpacked_type_part->type_params;
                        $all_keyed_arrays = false;
                        $all_nonempty_lists = false;
                        $arg_has_unknown_length = $arg_has_unknown_length
                            || ArrayAnalyzer::canHoldAnInt($unpacked_type_part->type_params[0]);

                        // array_replace() keeps the keys, so only array_merge() renumbers int keys into a list
                        if ($is_replace || !$unpacked_type_part->type_params[0]->isInt()) {
                            $all_int_offsets = false;
                        }

                        if ($unpacked_type_part instanceof TNonEmptyArray && !$unpacking_possibly_empty) {
                            $any_nonempty = true;
                        }
                    } else {
                        return Type::getArray();
                    }

                    $all_empty = false;

                    $inner_key_types = array_merge(
                        $inner_key_types,
                        array_values($unpacked_type_part->type_params[0]->getAtomicTypes()),
                    );
                    $inner_value_types = array_merge(
                        $inner_value_types,
                        array_values($unpacked_type_part->type_params[1]->getAtomicTypes()),
                    );
                }
            }

            if ($arg_has_unknown_length) {
                $offsets_unknown = true;
            }
        }

        return self::createReturnType(
            $generic_properties,
            $class_strings,
            $inner_key_types,
            $inner_value_types,
            $max_keyed_array_size,
            $appends_items,
            $all_keyed_arrays,
            $all_nonempty_lists,
            $all_int_offsets,
            $any_nonempty,
            $all_empty,
            $codebase,
        );
    }

    /**
     * The unknown keys of a shape may be any key merged before it that the shape does not list. array_merge() appends
     * int keys, so only array_replace() replaces them
     *
     * @param array<array-key, Union> $generic_properties
     * @param array{Union, Union} $fallback_params
     * @return array<array-key, Union>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function addFallbackToKnownKeys(
        array $generic_properties,
        TKeyedArray $keyed_array,
        array $fallback_params,
        bool $is_replace,
        Codebase $codebase,
    ): array {
        [$fallback_key_type, $fallback_value_type] = $fallback_params;

        foreach ($generic_properties as $key => $known_type) {
            if (($is_replace || is_string($key))
                && !isset($keyed_array->properties[$key])
                && self::canHoldKey($fallback_key_type, $key)
            ) {
                $generic_properties[$key] = Type::combineUnionTypes(
                    $known_type,
                    $fallback_value_type,
                    $codebase,
                );
            }
        }

        return $generic_properties;
    }

    /**
     * @param array<array-key, Union> $generic_properties
     * @return array<array-key, Union>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function addValueToKnownKeys(array $generic_properties, Union $value_type, Codebase $codebase): array
    {
        foreach ($generic_properties as $key => $known_type) {
            $generic_properties[$key] = Type::combineUnionTypes($known_type, $value_type, $codebase);
        }

        return $generic_properties;
    }

    /**
     * The type of the merged array, from the keys and values collected from the arguments
     *
     * @param array<array-key, Union> $generic_properties
     * @param array<string, true> $class_strings
     * @param list<Atomic> $inner_key_types
     * @param list<Atomic> $inner_value_types
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function createReturnType(
        array $generic_properties,
        array $class_strings,
        array $inner_key_types,
        array $inner_value_types,
        int $max_keyed_array_size,
        bool $appends_items,
        bool $all_keyed_arrays,
        bool $all_nonempty_lists,
        bool $all_int_offsets,
        bool $any_nonempty,
        bool $all_empty,
        Codebase $codebase,
    ): Union {
        $inner_key_type = null;
        $inner_value_type = null;

        if ($inner_key_types) {
            $inner_key_type = TypeCombiner::combine($inner_key_types, $codebase, true);
        }

        if ($inner_value_types) {
            $inner_value_type = TypeCombiner::combine($inner_value_types, $codebase);
        }

        $generic_property_count = count($generic_properties);

        // a merge that adds no key to its biggest shape keeps that shape whatever its size. One that appends no item
        // returns the union of its arguments' keys, so running it again on its result adds no key: it keeps the shape
        // up to maxShapedArraySize keys
        if ($generic_properties
            && ($generic_property_count <= $max_keyed_array_size
                || ($generic_property_count < 64
                    && ($generic_property_count < $max_keyed_array_size * 2
                        || $generic_property_count < 16))
                || (!$appends_items && $generic_property_count <= $codebase->config->max_shaped_array_size))
        ) {
            $objectlike = TKeyedArray::make(
                $generic_properties,
                $class_strings ?: null,
                $all_keyed_arrays || $inner_key_type === null || $inner_value_type === null
                    ? null
                    : [$inner_key_type, $inner_value_type],
                $all_nonempty_lists || $all_int_offsets,
            );

            return new Union([$objectlike]);
        }

        // a shape too big to keep goes into the generic array
        if ($generic_properties) {
            if ($generic_property_count > $codebase->config->max_shaped_array_size) {
                Perf\Collector::cap('shaped_array.size');
            }

            $shape = TKeyedArray::make($generic_properties, $class_strings ?: null);
            [$shape_key_type, $shape_value_type] = $shape instanceof TKeyedArray
                ? [$shape->getGenericKeyType(), $shape->getGenericValueType()]
                : $shape->type_params;
            $inner_key_types = array_merge($inner_key_types, array_values($shape_key_type->getAtomicTypes()));
            $inner_value_types = array_merge($inner_value_types, array_values($shape_value_type->getAtomicTypes()));

            $inner_key_type = TypeCombiner::combine($inner_key_types, $codebase, true);
            $inner_value_type = TypeCombiner::combine($inner_value_types, $codebase);
        }

        if ($all_empty) {
            return Type::getEmptyArray();
        }

        if ($inner_value_type) {
            if ($all_int_offsets) {
                if ($any_nonempty) {
                    return Type::getNonEmptyList(
                        $inner_value_type,
                    );
                }

                return Type::getList($inner_value_type);
            }

            $inner_key_type ??= Type::getArrayKey();

            if ($any_nonempty) {
                return new Union([
                    new TNonEmptyArray([
                        $inner_key_type,
                        $inner_value_type,
                    ]),
                ]);
            }

            return new Union([
                new TArray([
                    $inner_key_type,
                    $inner_value_type,
                ]),
            ]);
        }

        return Type::getArray();
    }

    /**
     * Whether a key type can hold the key. Psalm types a key that PHP casts to an int, like `'5'`, as an int, so int
     * types hold only int keys and string types only string keys. Literal, int range and refined string types can also
     * rule a key out; any other type, a template or a class-string among them, may hold it.
     *
     * @param array-key $key
     * @psalm-pure
     */
    private static function canHoldKey(Union $key_type, int|string $key): bool
    {
        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TInt) {
                $holds_key = is_int($key)
                    && (!$atomic_type instanceof TLiteralInt || $atomic_type->value === $key)
                    && (!$atomic_type instanceof TIntRange || $atomic_type->contains($key));
            } elseif (!$atomic_type instanceof TString) {
                $holds_key = true;
            } elseif (is_int($key)) {
                $holds_key = false;
            } elseif ($atomic_type instanceof TLiteralClassString) {
                $holds_key = true;
            } elseif ($atomic_type instanceof TLiteralString) {
                $holds_key = $atomic_type->value === $key;
            } else {
                $refinements = StringRefinement::get($atomic_type);
                $holds_key = $refinements === null
                    || $refinements === 0
                    || ($refinements & ~StringRefinement::getOfValue($key)) === 0;
            }

            if ($holds_key) {
                return true;
            }
        }

        return false;
    }
}
