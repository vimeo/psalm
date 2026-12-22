<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\ClassStringMapBoundReplacer;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TDecimalIntString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TDependentGetDebugType;
use Psalm\Type\Atomic\TDependentGetType;
use Psalm\Type\Atomic\TEmptyMixed;
use Psalm\Type\Atomic\TEmptyScalar;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntMask;
use Psalm\Type\Atomic\TIntMaskOf;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonDecimalIntString;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TSingleLetter;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTraitString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_filter;
use function array_intersect_assoc;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_shift;
use function array_slice;
use function array_values;
use function arsort;
use function assert;
use function count;
use function is_int;
use function is_numeric;
use function min;
use function strcasecmp;
use function strcspn;
use function strlen;
use function strtolower;
use function substr;
use function usort;

use const ARRAY_FILTER_USE_BOTH;

/**
 * @internal
 */
final class TypeCombiner
{
    /**
     * The union of two types when one is inside a recursive alias, null otherwise: it is combined when it is unfolded,
     * as combining the types below it could never end
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function combineRecursive(Union $type_1, Union $type_2, ?Codebase $codebase): ?Union
    {
        $parts_1 = $type_1->getRecursiveParts();
        $parts_2 = $type_2->getRecursiveParts();

        if (($parts_1 === null && $parts_2 === null)
            || $type_1->isMixed()
            || $type_2->isMixed()
        ) {
            return null;
        }

        $aliases = [];
        $others = [];

        foreach ([
            ...($parts_1 ?? array_values($type_1->getAtomicTypes())),
            ...($parts_2 ?? array_values($type_2->getAtomicTypes())),
        ] as $part) {
            if ($part instanceof TTypeAlias) {
                $aliases[] = $part;
            } else {
                $others[] = $part;
            }
        }

        if ($others !== []) {
            $others = array_values(self::combine($others, $codebase)->getAtomicTypes());
        }

        $parts = [...$aliases, ...$others];
        assert($parts !== []);

        return Union::makeRecursive($parts);
    }

    /**
     * Any greater number of int ranges and literals with gaps between them is merged across the smallest gaps
     */
    public const MAX_DISJOINT_INT_RANGES = 8;

    /**
     * Any greater number of literals of one kind is merged to their scalar type. 512 keeps every set of a 9-bit
     * mask, such as capability sets.
     */
    public const LITERAL_LIMIT = 512;

    /**
     * The number of literals an entry of the keyed arrays holds from which combineObjectlikeEntry() gathers them:
     * rebuilding fewer costs less than gathering them.
     */
    private const GATHERED_ENTRY_MIN_LITERALS = 16;

    /**
     * Combines the parts of a declared type. A type variable that stands for `never` until bound adds no value to a
     * union, but what is passed for a param of that type (`T|null`) still binds it.
     *
     * @psalm-external-mutation-free
     * @param non-empty-list<Atomic> $types
     */
    public static function combineKeepingNeverBoundVariables(array $types, ?Codebase $codebase = null): Union
    {
        $combined = self::combine($types, $codebase);

        foreach ($types as $type) {
            if ($type instanceof TTypeVariable && $type->isNeverBound() && !$combined->hasType($type->getKey())) {
                $combined = $combined->getBuilder()->addType($type)->freeze();
            }
        }

        return $combined;
    }

    /**
     * Combines types together
     *  - so `int + string = int|string`
     *  - so `array<int> + array<string> = array<int|string>`
     *  - and `array<int> + string = array<int>|string`
     *  - and `array<never> + array<never> = array<never>`
     *  - and `array<string> + array<never> = array<string>`
     *  - and `array + array<string> = array<mixed>`
     *
     * @psalm-external-mutation-free
     * @param  non-empty-list<Atomic>    $types
     * @param  int    $literal_limit any greater number of literal types than this
     *                               will be merged to a scalar
     * @param  bool   $overwrite_array_values whether $overwrite_empty_array applies to the values of the arrays too
     */
    public static function combine(
        array $types,
        ?Codebase $codebase = null,
        bool $overwrite_empty_array = false,
        bool $allow_mixed_union = true,
        int $literal_limit = self::LITERAL_LIMIT,
        bool $overwrite_array_values = true,
    ): Union {
        if (count($types) === 1) {
            return new Union([$types[0]]);
        }

        $combined = self::combineUnrelated($types, $codebase) ?? self::combineRelated(
            $types,
            $codebase,
            $overwrite_empty_array,
            $allow_mixed_union,
            $literal_limit,
            $overwrite_array_values,
        );

        foreach ($types as $type) {
            if ($type->isFromTypeVariable()) {
                return $combined->setFromTypeVariable(true);
            }
        }

        return $combined;
    }

    /**
     * @psalm-external-mutation-free
     * @param  non-empty-list<Atomic>    $types
     */
    private static function combineRelated(
        array $types,
        ?Codebase $codebase,
        bool $overwrite_empty_array,
        bool $allow_mixed_union,
        int $literal_limit,
        bool $overwrite_array_values,
    ): Union {
        $combination = new TypeCombination();

        $from_docblock = false;

        // whether every array combined is a shape or a list only a docblock gives over a native `array`
        $arrays_refine_native_array = null;

        foreach ($types as $type) {
            $from_docblock = $from_docblock || $type->from_docblock;

            if ($type instanceof TArray || $type instanceof TKeyedArray) {
                $arrays_refine_native_array = ($arrays_refine_native_array ?? true)
                    && $type instanceof TKeyedArray
                    && $type->refines_native_array;
            }

            // the shapes of an array that may be empty are combined with the empty array, as the arrays it is made of;
            // the empty array overwritten is that of a new array, never one this array may be
            $members = $type instanceof TKeyedArray
                && $type->disjoint_shapes_beside_empty !== null
                && !$overwrite_empty_array
                    ? $type->getDisjointMembers()
                    : [$type];

            foreach ($members as $member) {
                /** @psalm-suppress ImpureMethodCall */
                $result = self::scrapeTypeProperties(
                    $member,
                    $combination,
                    $codebase,
                    $overwrite_empty_array,
                    $overwrite_array_values,
                    $allow_mixed_union,
                    $literal_limit,
                );

                if ($result) {
                    if ($from_docblock) {
                        return $result->setProperties(['from_docblock' => true]);
                    }

                    return $result;
                }
            }
        }

        foreach ($combination->objectlike_entry_literals as $key => $literals) {
            $combination->objectlike_entries[$key] = self::getEntryWithLiterals(
                $combination->objectlike_entries[$key],
                $literals,
            );
        }

        if (count($combination->value_types) === 1
            && !count($combination->objectlike_entries)
            && (!$combination->array_type_params
                || ( $overwrite_empty_array
                    && $combination->array_type_params[1]->isNever()
                )
            )
            && !$combination->builtin_type_params
            && !$combination->object_type_params
            && !$combination->named_object_types
            && !$combination->strings
            && !$combination->class_string_types
            && !$combination->ints
            && !$combination->floats
        ) {
            if (isset($combination->value_types['false'])) {
                return Type::getFalse($from_docblock);
            }

            if (isset($combination->value_types['true'])) {
                return Type::getTrue($from_docblock);
            }
        } elseif (isset($combination->value_types['void']) && !self::isVoidWithOnlyNever($combination)) {
            unset($combination->value_types['void']);

            // if we're merging with another type, we cannot represent it in PHP
            $from_docblock = true;

            if (!isset($combination->value_types['null'])) {
                $combination->value_types['null'] = new TNull($from_docblock);
            }
        }

        if (isset($combination->value_types['true']) && isset($combination->value_types['false'])) {
            unset($combination->value_types['true'], $combination->value_types['false']);

            $combination->value_types['bool'] = new TBool($from_docblock);
        }

        if ($combination->array_type_params
            && (isset($combination->named_object_types['Traversable'])
                || isset($combination->builtin_type_params['Traversable']))
            && (
                isset($combination->builtin_type_params['Traversable'])
                || (isset($combination->named_object_types['Traversable'])
                    && $combination->named_object_types['Traversable']->from_docblock)
            )
            && !$combination->extra_types
            // a non-empty array is not any iterable: the union keeps it apart from the Traversable
            && !$combination->array_always_filled
        ) {
            $array_param_types = $combination->array_type_params;
            $traversable_param_types = $combination->builtin_type_params['Traversable']
                ?? [Type::getMixed(), Type::getMixed()];

            $combined_param_types = [];

            foreach ($array_param_types as $i => $array_param_type) {
                $combined_param_types[] = Type::combineUnionTypes($array_param_type, $traversable_param_types[$i]);
            }

            assert(count($combined_param_types) <= 2);

            $combination->value_types['iterable'] = new TIterable($combined_param_types);
            self::addIterablePurity(
                $combination,
                $combination->builtin_type_params['Traversable'][2] ?? Type::getImpure(),
            );

            $combination->array_type_params = [];

            unset(
                $combination->value_types['array'],
                $combination->named_object_types['Traversable'],
                $combination->builtin_type_params['Traversable'],
            );
        }

        if ($combination->empty_mixed && $combination->non_empty_mixed) {
            $combination->value_types['mixed'] = $combination->mixed_is_number
                ? TMixed::number((bool) $combination->mixed_from_loop_isset)
                : new TMixed((bool) $combination->mixed_from_loop_isset);
        }

        $new_types = [];

        if ($combination->objectlike_entries) {
            /** @psalm-suppress ImpureMethodCall */
            $new_types = self::handleKeyedArrayEntries(
                $combination,
                $overwrite_empty_array,
                $from_docblock,
            );
        }

        if ($combination->array_type_params) {
            if (count($combination->array_type_params) !== 2) {
                throw new UnexpectedValueException('Unexpected number of parameters');
            }
            /** @psalm-suppress ImpureMethodCall */
            $new_types[] = self::getArrayTypeFromGenericParams(
                $codebase,
                $combination,
                $overwrite_empty_array,
                $overwrite_array_values,
                $allow_mixed_union,
                $combination->array_type_params,
                $from_docblock,
            );
        }

        foreach ($combination->builtin_type_params as $generic_type => $generic_type_params) {
            if ($generic_type === 'iterable') {
                assert(count($generic_type_params) <= 2);
                $new_types[] = new TIterable(
                    $generic_type_params,
                    $combination->extra_types_by_key['iterable'] ?? [],
                    $from_docblock,
                );
            } else {
                $generic_object = (new TGenericObject(
                    $generic_type,
                    $generic_type_params,
                    false,
                    false,
                    $combination->extra_types_by_key[$generic_type] ?? [],
                    $from_docblock,
                ))->setProjections($combination->getProjections($generic_type));
                $new_types[] = $generic_object;

                if ($combination->named_object_types) {
                    unset($combination->named_object_types[$generic_type]);
                }
            }
        }

        foreach ($combination->object_type_params as $generic_type_key => $generic_type_params) {
            $projections = $combination->getProjections($generic_type_key);
            $generic_type = substr($generic_type_key, 0, strcspn($generic_type_key, '<[&'));

            $new_types[] = (new TGenericObject(
                $generic_type,
                $generic_type_params,
                false,
                false,
                $combination->extra_types_by_key[$generic_type_key] ?? [],
                $from_docblock,
            ))->setIsStatic(
                $combination->object_static[$generic_type] ?? false,
                $combination->object_static_resolved[$generic_type] ?? false,
            )->setProjections($projections);
        }

        if ($combination->class_string_types) {
            if ($combination->strings) {
                foreach ($combination->strings as $k => $string) {
                    if ($string instanceof TLiteralClassString) {
                        $combination->class_string_types = self::addPlainClassStringBound(
                            $combination->class_string_types,
                            $combination->class_string_kinds,
                            new TNamedObject($string->value),
                        )[0];
                        unset($combination->class_string_kinds[$string->value]);
                        unset($combination->strings[$k]);
                    }
                }
            }

            $new_types = array_merge(
                $new_types,
                self::getClassStringAtomics($combination, $combination->class_string_types, $codebase, $from_docblock),
            );
        }

        if ($combination->strings) {
            $new_types = array_merge($new_types, array_values($combination->strings));
        }

        if ($combination->ints) {
            $new_types = array_merge($new_types, array_values($combination->ints));
        }

        if ($combination->floats) {
            $new_types = array_merge($new_types, array_values($combination->floats));
        }

        // refined types (numeric-string, int<0, max>…) are stored under the same keys and must not widen to scalar
        if (isset($combination->value_types['string'])
            && isset($combination->value_types['int'])
            && isset($combination->value_types['bool'])
            && isset($combination->value_types['float'])
            && $combination->value_types['string']::class === TString::class
            && ($combination->value_types['int']::class === TInt::class
                || ($combination->value_types['int'] instanceof TIntRange
                    && $combination->value_types['int']->min_bound === null
                    && $combination->value_types['int']->max_bound === null))
        ) {
            unset(
                $combination->value_types['string'],
                $combination->value_types['int'],
                $combination->value_types['bool'],
                $combination->value_types['float'],
            );
            $combination->value_types['scalar'] = new TScalar;
        }

        if ($combination->named_object_types !== null) {
            foreach ($combination->value_types as $key => $atomic_type) {
                if ($atomic_type instanceof TEnumCase && isset($combination->named_object_types[$atomic_type->value])) {
                    unset($combination->value_types[$key]);
                }
            }
            foreach ($combination->named_object_types as $key => $named_object) {
                $combination->named_object_types[$key] = $named_object->setIsStatic(
                    $combination->object_static[$named_object->value] ?? false,
                    $combination->object_static_resolved[$named_object->value] ?? false,
                );
            }
            $combination->value_types += $combination->named_object_types;
        }

        if (($iterable = $combination->value_types['iterable'] ?? null) instanceof TIterable) {
            $combination->value_types['iterable'] = $iterable->setIntersectionTypes(
                $combination->extra_types_by_key['iterable'] ?? [],
            );
        }

        [$new_types, $has_never] = self::addValueTypes($combination, $new_types, $from_docblock);

        $new_types = self::setIterablePurity($new_types, $combination);

        if ($arrays_refine_native_array === true) {
            $new_types = array_map(
                static fn(Atomic $type): Atomic => $type instanceof TKeyedArray
                    ? $type->setRefinesNativeArray(true)
                    : $type,
                $new_types,
            );
        }

        if (!$new_types) {
            if (!$has_never) {
                throw new UnexpectedValueException('There should be types here');
            }

            $union_type = Type::getNever($from_docblock);
        } else {
            $union_type = new Union($new_types);
        }

        $union_properties = [];
        if ($from_docblock) {
            $union_properties['from_docblock'] = true;
        }

        if ($has_never) {
            $union_properties['explicit_never'] = true;
        }

        if ($union_properties !== []) {
            return $union_type->setProperties($union_properties);
        }

        return $union_type;
    }

    /**
     * Gives what combineRelated() gives for value types that can't merge and, with a codebase, at most one class, or
     * null for other types
     *
     * @param non-empty-list<Atomic> $types
     * @psalm-external-mutation-free
     */
    private static function combineUnrelated(array $types, ?Codebase $codebase): ?Union
    {
        $value_types = [];
        $named_object_types = [];
        $from_docblock = false;

        foreach ($types as $type) {
            $class = $type::class;
            $from_docblock = $from_docblock || $type->from_docblock;

            if ($type instanceof TNamedObject && $class === TNamedObject::class) {
                if ($type->extra_types
                    // The general combiner sets explicit_never for this legacy class name.
                    || $type->value === 'never'
                    || isset($value_types[$type->value])
                ) {
                    return null;
                }

                $existing = $named_object_types[$type->value] ?? null;

                if ($existing !== null) {
                    // combineRelated() keeps the first, with the staticness all of them share
                    if ($existing->is_static !== $type->is_static
                        || $existing->is_static_resolved !== $type->is_static_resolved
                    ) {
                        return null;
                    }

                    continue;
                }

                // with a codebase, a class drops its subclasses and an unknown class joins the value types
                if ($codebase !== null) {
                    if ($named_object_types !== []) {
                        return null;
                    }

                    /** @psalm-suppress ImpureMethodCall */
                    $class_exists = $codebase->classlikes->classOrInterfaceOrEnumExists($type->value);

                    if (!$class_exists) {
                        return null;
                    }
                }

                $named_object_types[$type->value] = $type;
            } elseif ($class === TString::class
                || $class === TInt::class
                || $class === TNull::class
                || $class === TFalse::class
                || $class === TBool::class
                || $class === TFloat::class
            ) {
                $type_key = $type->getKey();

                if (isset($named_object_types[$type_key])) {
                    return null;
                }

                // combineRelated() keeps the last of equal types in the first one/x27s place, but the first string,
                // or that of PHP_BINARY
                if (!isset($value_types[$type_key])
                    || !$type instanceof TString
                    || $type->is_php_binary
                ) {
                    $value_types[$type_key] = $type;
                }
            } else {
                return null;
            }
        }

        // `false|false` becomes a new `false`
        if (count($value_types) === 1 && !$named_object_types && isset($value_types['false'])) {
            return null;
        }

        if (isset($value_types['bool'])
            && (isset($value_types['false'])
                || isset($value_types['string'], $value_types['int'], $value_types['float']))
        ) {
            return null;
        }

        $new_types = [];
        foreach ($value_types as $type) {
            $new_types[] = $type->setFromDocblock($from_docblock);
        }

        // Keep the combiner's ordering of named objects after value types.
        foreach ($named_object_types as $type) {
            $new_types[] = $type->setFromDocblock($from_docblock);
        }

        return $new_types === [] ? null : new Union($new_types);
    }

    /**
     * `never` adds nothing to a union, so `void|never` stays `void` instead of becoming `null`
     *
     * @psalm-mutation-free
     */
    private static function isVoidWithOnlyNever(TypeCombination $combination): bool
    {
        return count($combination->value_types) === 2
            && isset($combination->value_types['never'])
            && $combination->named_object_types === []
            && $combination->array_type_params === []
            && $combination->builtin_type_params === []
            && $combination->object_type_params === []
            && $combination->objectlike_entries === []
            && $combination->strings === []
            && $combination->ints === []
            && $combination->floats === []
            && $combination->class_string_types === []
            && $combination->extra_types === []
            && $combination->class_string_map_names === [];
    }

    /**
     * Combines into an entry of the keyed arrays the type another keyed array gives it.
     *
     * While both only hold literal strings and ints, and the entry holds many, the literals are gathered in
     * objectlike_entry_literals and only the flags are combined: combining the literals once per array would
     * rebuild every literal held each time. Combining the gathered literals at the end gives what combining them
     * one array at a time gives.
     *
     * @psalm-external-mutation-free
     * @psalm-suppress ImpurePropertyAssignment We're not actually mutating any external instance
     */
    private static function combineObjectlikeEntry(
        TypeCombination $combination,
        string|int $key,
        Union $entry,
        Union $type,
        ?Codebase $codebase,
        bool $overwrite_empty_array,
    ): Union {
        $literals = $combination->objectlike_entry_literals[$key] ?? null;
        $gathering = $literals !== null;
        // so that adding to $literals does not copy them
        unset($combination->objectlike_entry_literals[$key]);

        // combining a type with itself keeps it as it is
        if ($entry !== $type) {
            if (!$gathering) {
                $literals = [[], []];
            }

            if (($gathering
                    || ($entry->getRecursiveParts() === null
                        && count($entry->getAtomicTypes()) >= self::GATHERED_ENTRY_MIN_LITERALS
                        && self::gatherLiterals($literals, $entry)))
                && self::gatherLiterals($literals, $type)
            ) {
                if (!$gathering) {
                    $from_docblock = false;
                    foreach ($entry->getAtomicTypes() as $atomic) {
                        $from_docblock = $from_docblock || $atomic->from_docblock;
                    }

                    // the literals of the entry are in $literals: a single one stands for them while flags combine
                    $entry = self::setEntryTypes($entry, [new TLiteralInt(0, $from_docblock)]);
                }

                $combination->objectlike_entry_literals[$key] = $literals;

                return self::setEntryTypes(
                    self::combineValues($entry, $type, $codebase, $overwrite_empty_array),
                    $entry->getAtomicTypes(),
                );
            }
        }

        if ($gathering) {
            $entry = self::getEntryWithLiterals($entry, $literals);
        }

        return self::combineValues($entry, $type, $codebase, $overwrite_empty_array);
    }

    /**
     * Combines the values of arrays. With $overwrite_empty_array, an empty array that is one of the values is
     * overwritten (the item a write created), but not the empty arrays in such a value
     *
     * @psalm-external-mutation-free
     */
    private static function combineValues(
        ?Union $combined,
        Union $type,
        ?Codebase $codebase,
        bool $overwrite_empty_array,
    ): Union {
        return $combined !== null && $overwrite_empty_array
            ? Type::combineArrayWithWrite($combined, $type, $codebase, false)
            : Type::combineUnionTypes($combined, $type, $codebase);
    }

    /**
     * Adds the literals of $type to $literals as the combiner would, or returns false and leaves them as they are
     * when $type holds something else, or flags that depend on its types, or when the literals could go past the
     * literal limit.
     *
     * @param array{array<string, TLiteralString>, array<string, TLiteralInt>} $literals
     * @psalm-external-mutation-free
     */
    private static function gatherLiterals(array &$literals, Union $type): bool
    {
        if ($type->int_mask_bits !== null || $type->failed_reconciliation || $type->getRecursiveParts() !== null) {
            return false;
        }

        $atomics = $type->getAtomicTypes();

        foreach ($atomics as $atomic) {
            if ($atomic->from_type_variable
                || ($atomic::class !== TLiteralString::class && $atomic::class !== TLiteralInt::class)
            ) {
                return false;
            }
        }

        // refused whenever the literals could reach the limit, where the combiner widens them (for any string past
        // it, even one it holds)
        if (count($literals[0]) + count($atomics) > self::LITERAL_LIMIT
            || count($literals[1]) + count($atomics) > self::LITERAL_LIMIT
        ) {
            return false;
        }

        foreach ($atomics as $type_key => $atomic) {
            if ($atomic instanceof TLiteralString) {
                $literals[0][$type_key] = $atomic;
            } elseif ($atomic instanceof TLiteralInt) {
                $literals[1][$type_key] = $atomic;
            }
        }

        return true;
    }

    /**
     * The entry whose literals were gathered, holding them
     *
     * @param array{array<string, TLiteralString>, array<string, TLiteralInt>} $literals
     * @psalm-external-mutation-free
     */
    private static function getEntryWithLiterals(Union $entry, array $literals): Union
    {
        $atomics = [...array_values($literals[0]), ...array_values($literals[1])];
        assert($atomics !== []);

        return self::setEntryTypes($entry, self::combine($atomics)->getAtomicTypes());
    }

    /**
     * @param non-empty-array<Atomic> $types
     * @psalm-pure
     */
    private static function setEntryTypes(Union $entry, array $types): Union
    {
        // setTypes() takes from_docblock from the types alone
        return $entry->setTypes($types)->setProperties(['from_docblock' => $entry->from_docblock]);
    }

    /**
     * @psalm-external-mutation-free
     * @psalm-suppress ImpurePropertyAssignment We're not actually mutating any external instance
     */
    private static function addIterablePurity(TypeCombination $combination, Union $purity): void
    {
        $combination->iterable_purity = Type::combineUnionTypes($combination->iterable_purity, $purity);
    }

    /**
     * Adds the value types of $combination to $new_types
     *
     * @param list<Atomic> $new_types
     * @return array{list<Atomic>, bool} the types, and whether `never` was left out of them
     * @psalm-mutation-free
     */
    private static function addValueTypes(TypeCombination $combination, array $new_types, bool $from_docblock): array
    {
        $has_never = isset($combination->value_types['never']);
        $never_bound_variables = [];

        foreach ($combination->value_types as $type) {
            if ($type instanceof TMixed
                && $combination->mixed_from_loop_isset
                && (count($combination->value_types) > (1 + (int) $has_never) || count($new_types) > (int) $has_never)
            ) {
                continue;
            }

            // a type variable minted for an empty construction stands for
            // `never` until something binds it, and `never` adds nothing to a
            // union: `T|Foo` for such a variable is just `Foo`
            if (($type instanceof TNever || ($type instanceof TTypeVariable && $type->isNeverBound()))
                && (count($combination->value_types) > 1 || count($new_types))
            ) {
                $has_never = $has_never || $type instanceof TNever;
                if ($type instanceof TTypeVariable) {
                    $never_bound_variables[] = $type->setFromDocblock($from_docblock);
                }
                continue;
            }

            if ($type instanceof TIntRange && $combination->int_ranges !== []) {
                foreach (self::getIntRanges($combination, $type) as $range) {
                    $new_types[] = ($range->min_bound !== null && $range->min_bound === $range->max_bound
                        ? new TLiteralInt($range->min_bound)
                        : $range
                    )->setFromDocblock($from_docblock);
                }

                continue;
            }

            $new_types[] = $type->setFromDocblock($from_docblock);
        }

        // variables that all stand for `never` until bound, and nothing else: the union is any of them
        if (!$new_types && !$has_never) {
            $new_types = $never_bound_variables;
        }

        return [$new_types, $has_never];
    }

    /**
     * Gives every iterable combined the purity of all the iterables combined.
     *
     * @param list<Atomic> $new_types
     * @return list<Atomic>
     * @psalm-mutation-free
     */
    private static function setIterablePurity(array $new_types, TypeCombination $combination): array
    {
        if ($combination->iterable_purity === null) {
            return $new_types;
        }

        foreach ($new_types as $i => $new_type) {
            if ($new_type instanceof TIterable) {
                $new_types[$i] = $new_type->setPurity($combination->iterable_purity);
            }
        }

        return $new_types;
    }

    /**
     * Keeps, of what the generic objects or iterables combined under $type_key are intersected with, only what the one
     * combined now is too: `iterable<int, string>|iterable&Countable` is not Countable
     *
     * @param array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $extra_types
     * @psalm-capabilities read-props|write-props
     */
    private static function intersectExtraTypes(
        TypeCombination $combination,
        string $type_key,
        array $extra_types,
    ): void {
        $existing = $combination->extra_types_by_key[$type_key] ?? null;

        $combination->extra_types_by_key[$type_key] = $existing === null
            ? $extra_types
            : array_filter(
                array_intersect_key($existing, $extra_types),
                static fn(Atomic $extra_type, string $key): bool
                    => $extra_type->getId() === $extra_types[$key]->getId(),
                ARRAY_FILTER_USE_BOTH,
            );
    }

    /**
     * `object` is every object, shapes included. Shapes are open, so an object matching one shape may have any
     * additional property: two shapes are only known to share the properties both declare
     *
     * @return ?TObject the type to hold, null if $existing is that already
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function combineObjects(?Atomic $existing, TObject $type, ?Codebase $codebase): ?TObject
    {
        if ($existing instanceof TObject && $existing::class === TObject::class) {
            return null;
        }

        if (!$existing instanceof TObjectWithProperties || !$type instanceof TObjectWithProperties) {
            return $type;
        }

        $properties = [];

        foreach (array_intersect_key($existing->properties, $type->properties) as $name => $property) {
            $properties[$name] = Type::combineUnionTypes($property, $type->properties[$name], $codebase);
        }

        $extra_types = array_filter(
            array_intersect_key($existing->extra_types, $type->extra_types),
            static fn(Atomic $extra_type, string $key): bool
                => $extra_type->getId() === $type->extra_types[$key]->getId(),
            ARRAY_FILTER_USE_BOTH,
        );

        return new TObjectWithProperties(
            $properties,
            array_intersect_assoc($existing->methods, $type->methods),
            $extra_types,
            $existing->from_docblock && $type->from_docblock,
        );
    }

    /**
     * The scalars a combination holds, besides a `scalar`
     *
     * @return list<Scalar>
     * @psalm-capabilities read-props
     */
    private static function getScalarTypes(TypeCombination $combination): array
    {
        $scalar_types = [];

        foreach ($combination->value_types as $key => $value_type) {
            if ($key !== 'scalar' && $value_type instanceof Scalar) {
                $scalar_types[] = $value_type;
            }
        }

        foreach ([$combination->strings, $combination->ints, $combination->floats] as $literals) {
            foreach ($literals ?? [] as $literal) {
                $scalar_types[] = $literal;
            }
        }

        return $scalar_types;
    }

    /**
     * Whether an `empty-scalar` or a `non-empty-scalar` holds the scalar
     *
     * @psalm-pure
     */
    private static function isInScalarOfATruthiness(Scalar $scalar_type, TScalar $scalar): bool
    {
        return $scalar instanceof TEmptyScalar ? $scalar_type->isFalsy() : $scalar_type->isTruthy();
    }

    /**
     * Widens an `empty-scalar` or a `non-empty-scalar` already combined to `scalar` if it doesn't hold the scalar
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function addToScalar(Scalar $type, TypeCombination $combination): void
    {
        $scalar = $combination->value_types['scalar'] ?? null;

        if ($scalar instanceof TScalar
            && $scalar::class !== TScalar::class
            && !self::isInScalarOfATruthiness($type, $scalar)
        ) {
            $combination->value_types['scalar'] = new TScalar();
        }
    }

    /**
     * @psalm-suppress ComplexMethod Unavoidably complex method
     */
    private static function scrapeTypeProperties(
        Atomic $type,
        TypeCombination $combination,
        ?Codebase $codebase,
        bool $overwrite_empty_array,
        bool $overwrite_array_values,
        bool $allow_mixed_union,
        int $literal_limit,
    ): ?Union {
        if ($type instanceof TMixed) {
            $combination->mixed_is_number = $combination->mixed_is_number && $type->is_number;

            if ($type->from_loop_isset) {
                if ($combination->mixed_from_loop_isset === null) {
                    $combination->mixed_from_loop_isset = true;
                } else {
                    return null;
                }
            } else {
                $combination->mixed_from_loop_isset = false;
            }

            if ($type instanceof TNonEmptyMixed) {
                $combination->non_empty_mixed = true;

                if ($combination->empty_mixed) {
                    return null;
                }
            } elseif ($type instanceof TEmptyMixed) {
                $combination->empty_mixed = true;

                if ($combination->non_empty_mixed) {
                    return null;
                }
            } else {
                $combination->empty_mixed = true;
                $combination->non_empty_mixed = true;
            }

            if (!$allow_mixed_union) {
                return Type::getMixed($combination->mixed_from_loop_isset);
            }
        }

        // shortcut for the most common types: no check before the scalar ones applies to them
        if ($type instanceof TString || $type instanceof TInt || $type instanceof TFloat) {
            if (isset($combination->value_types['scalar'])) {
                self::addToScalar($type, $combination);

                return null;
            }

            $type_key = $type->getKey();

            if ($type instanceof TString) {
                self::scrapeStringProperties(
                    $type_key,
                    $type,
                    $combination,
                    $codebase,
                    $literal_limit,
                );
            } elseif ($type instanceof TInt) {
                self::scrapeIntProperties(
                    $type_key,
                    $type,
                    $combination,
                    $literal_limit,
                );
            } elseif ($type instanceof TLiteralFloat) {
                if ($combination->floats !== null && count($combination->floats) < $literal_limit) {
                    $combination->floats[$type_key] = $type;
                } else {
                    if ($combination->floats !== null) {
                        Perf\Collector::cap('literals.combine.float');
                    }

                    $combination->floats = null;
                    $combination->value_types['float'] = new TFloat();
                }
            } else {
                $combination->floats = null;
                $combination->value_types['float'] = $type;
            }

            return null;
        }

        if ($type instanceof TNull) {
            $combination->value_types['null'] = $type;

            return null;
        }

        // deal with false|bool => bool
        if (($type instanceof TFalse || $type instanceof TTrue) && isset($combination->value_types['bool'])) {
            return null;
        }

        if ($type::class === TBool::class && isset($combination->value_types['false'])) {
            unset($combination->value_types['false']);
        }

        if ($type::class === TBool::class && isset($combination->value_types['true'])) {
            unset($combination->value_types['true']);
        }

        if ($type instanceof TArray && isset($combination->builtin_type_params['iterable'])) {
            $type_key = 'iterable';
        } elseif ($type instanceof TArray
            && $type->type_params[1]->isMixed()
            && isset($combination->value_types['iterable'])
        ) {
            $type_key = 'iterable';
            $combination->builtin_type_params['iterable'] = [Type::getMixed(), Type::getMixed()];
        } elseif ($type instanceof TNamedObject
            && $type->value === 'Traversable'
            && (isset($combination->builtin_type_params['iterable']) || isset($combination->value_types['iterable']))
        ) {
            $type_key = 'iterable';

            if (!isset($combination->builtin_type_params['iterable'])) {
                $combination->builtin_type_params['iterable'] = [Type::getMixed(), Type::getMixed()];
            }

            if (!$type instanceof TGenericObject) {
                $type = new TGenericObject($type->value, [Type::getMixed(), Type::getMixed()]);
            }
        } elseif ($type instanceof TNamedObject
            && ($type instanceof TGenericObject || !$type->extra_types)
            && ($type->value === 'Traversable' || $type->value === 'Generator')
        ) {
            $type_key = $type->value;
        } else {
            $type_key = $type->getKey();
        }

        if ($type_key === 'iterable'
            || $type_key === 'Traversable'
            || $type_key === 'Generator'
            || $type instanceof TGenericObject
        ) {
            self::intersectExtraTypes(
                $combination,
                $type_key,
                $type instanceof TNamedObject || $type instanceof TIterable ? $type->extra_types : [],
            );
        }

        if ($type instanceof TIterable) {
            self::addIterablePurity($combination, $type->purity);
        } elseif ($type_key === 'iterable' && $type instanceof TGenericObject) {
            // a Traversable combined into an iterable
            self::addIterablePurity($combination, $type->type_params[2] ?? Type::getImpure());
        }

        if ($type instanceof TIterable
            && $combination->array_type_params
            && ($type->has_docblock_params || $combination->array_type_params[1]->isMixed())
        ) {
            if (!isset($combination->builtin_type_params['iterable'])) {
                $combination->builtin_type_params['iterable'] = $combination->array_type_params;
            } else {
                foreach ($combination->array_type_params as $i => $array_type_param) {
                    $iterable_type_param = $combination->builtin_type_params['iterable'][$i];
                    $combination->builtin_type_params['iterable'][$i] = Type::combineUnionTypes(
                        $iterable_type_param,
                        $array_type_param,
                    );
                }
            }

            $combination->array_type_params = [];
            self::intersectExtraTypes($combination, 'iterable', []);
        }

        if ($type instanceof TIterable
            && (isset($combination->named_object_types['Traversable'])
                || isset($combination->builtin_type_params['Traversable']))
        ) {
            self::intersectExtraTypes(
                $combination,
                'iterable',
                $combination->extra_types_by_key['Traversable'] ?? [],
            );
            // the purity of an iterable is not one of its type parameters
            $traversable_params = $combination->builtin_type_params['Traversable'] ?? null;
            self::addIterablePurity($combination, $traversable_params[2] ?? Type::getImpure());
            $traversable_params = isset($traversable_params[1])
                ? [$traversable_params[0], $traversable_params[1]]
                : null;

            if (!isset($combination->builtin_type_params['iterable'])) {
                $combination->builtin_type_params['iterable']
                    = $traversable_params ?? [Type::getMixed(), Type::getMixed()];
            } elseif ($traversable_params !== null) {
                foreach ($traversable_params as $i => $array_type_param) {
                    $iterable_type_param = $combination->builtin_type_params['iterable'][$i];
                    $combination->builtin_type_params['iterable'][$i] = Type::combineUnionTypes(
                        $iterable_type_param,
                        $array_type_param,
                    );
                }
            } else {
                $combination->builtin_type_params['iterable'] = [Type::getMixed(), Type::getMixed()];
            }

            unset(
                $combination->named_object_types['Traversable'],
                $combination->builtin_type_params['Traversable'],
            );
        }

        if ($type instanceof TNamedObject
            || $type instanceof TTemplateParam
            || $type instanceof TIterable
            || $type instanceof TObjectWithProperties
        ) {
            if ($type->extra_types) {
                $combination->extra_types = array_merge(
                    $combination->extra_types,
                    $type->extra_types,
                );
            }
        }

        if ($type instanceof TNamedObject) {
            if (array_key_exists($type->value, $combination->object_static)) {
                if ($combination->object_static[$type->value] && !$type->is_static) {
                    $combination->object_static[$type->value] = false;
                }
            } else {
                $combination->object_static[$type->value] = $type->is_static;
            }

            // a static already bound to its receiver stays bound, or the next method call binds it again
            $combination->object_static_resolved[$type->value] = $type->is_static_resolved
                && ($combination->object_static_resolved[$type->value] ?? true);
        }

        if ($type instanceof TKeyedArray && $type->is_callable) {
            if (isset($combination->value_types['callable[impure]'])) {
                return null;
            }
            if ($combination->all_arrays_callable !== false) {
                $combination->all_arrays_callable = true;
            } else {
                $combination->all_arrays_callable = false;
            }
        }
        if ($type instanceof TArray && $type_key === 'array') {
            if (!$type->isEmptyArray()) {
                $combination->objectlike_shapes = null;
            }

            foreach ($type->type_params as $i => $type_param) {
                $combined_param = $combination->array_type_params[$i] ?? null;

                // See https://github.com/vimeo/psalm/pull/9439#issuecomment-1464563015
                /** @psalm-suppress PropertyTypeCoercion */
                $combination->array_type_params[$i] = self::combineValues(
                    $combined_param,
                    $type_param,
                    $codebase,
                    $overwrite_empty_array && $overwrite_array_values,
                );
            }

            if ($type instanceof TNonEmptyArray) {
                if ($combination->array_counts !== null) {
                    if ($type->count === null) {
                        $combination->array_counts = null;
                    } else {
                        $combination->array_counts[$type->count] = true;
                    }
                }

                if ($combination->array_min_counts !== null) {
                    if ($type->min_count === null) {
                        $combination->array_min_counts = null;
                    } else {
                        $combination->array_min_counts[$type->min_count] = true;
                    }
                }

                $combination->array_sometimes_filled = true;
            } else {
                $combination->array_always_filled = false;
            }

            if (!$type->isEmptyArray()) {
                $combination->all_arrays_lists = false;
                $combination->all_arrays_class_string_maps = false;
            }

            $combination->all_arrays_callable = false;
            return null;
        }

        if ($type instanceof TClassStringMap) {
            // the map's template is only kept if the result is a class-string-map again
            $type_params = [
                ClassStringMapBoundReplacer::getKeyType($type),
                ClassStringMapBoundReplacer::getValueType($type),
            ];

            foreach ($type_params as $i => $type_param) {
                // See https://github.com/vimeo/psalm/pull/9439#issuecomment-1464563015
                /** @psalm-suppress PropertyTypeCoercion */
                $combination->array_type_params[$i] = Type::combineUnionTypes(
                    $combination->array_type_params[$i] ?? null,
                    $type_param,
                    $codebase,
                    $overwrite_empty_array && $overwrite_array_values,
                );
            }

            $combination->array_always_filled = false;
            $combination->all_arrays_lists = false;
            $combination->all_arrays_callable = false;

            if ($combination->all_arrays_class_string_maps !== false) {
                $combination->all_arrays_class_string_maps = true;
                $combination->class_string_map_names[$type->param_name] = true;
                $combination->class_string_map_as_types[(string) $type->as_type] = $type->as_type;
                $combination->class_string_map_value_param = Type::combineUnionTypes(
                    $combination->class_string_map_value_param,
                    $type->value_param,
                    $codebase,
                    $overwrite_empty_array && $overwrite_array_values,
                );
            }

            return null;
        }

        if ($type instanceof TGenericObject) {
            $combination->object_member_counts[$type_key] = ($combination->object_member_counts[$type_key] ?? 0) + 1;

            foreach ($type->getProjections() as $i => $projection) {
                if (!$projection->isUnknown()) {
                    $combination->object_known_counts[$type_key][$i][$projection->name]
                        = ($combination->object_known_counts[$type_key][$i][$projection->name] ?? 0) + 1;
                }

                $combined_projection = $combination->object_projections[$type_key][$i] ?? null;

                // the union holds what any of its types holds: a `*` holds more than a left out argument
                if ($projection->isUnknown()
                    ? $combined_projection !== TypeArgumentProjection::Star
                    : !$combined_projection?->isUnknown()
                ) {
                    $combination->object_projections[$type_key][$i] = $projection;
                }
            }
        }

        if (($type instanceof TGenericObject && ($type->value === 'Traversable' || $type->value === 'Generator'))
            || ($type instanceof TIterable && $type->has_docblock_params)
            || ($type instanceof TArray && $type_key === 'iterable')
        ) {
            foreach ($type->type_params as $i => $type_param) {
                // the purity of an iterable is not one of its type parameters, see addIterablePurity()
                if ($type_key === 'iterable' && $i > 1) {
                    break;
                }

                /** @psalm-suppress PropertyTypeCoercion */
                $combination->builtin_type_params[$type_key][$i] = Type::combineUnionTypes(
                    $combination->builtin_type_params[$type_key][$i] ?? null,
                    $type_param,
                    $codebase,
                    $overwrite_empty_array && $overwrite_array_values,
                );
            }

            return null;
        }

        if ($type instanceof TGenericObject) {
            foreach ($type->type_params as $i => $type_param) {
                /** @psalm-suppress PropertyTypeCoercion */
                $combination->object_type_params[$type_key][$i] = Type::combineUnionTypes(
                    $combination->object_type_params[$type_key][$i] ?? null,
                    $type_param,
                    $codebase,
                    $overwrite_empty_array && $overwrite_array_values,
                );
            }

            if ($codebase && self::hasTheWidestPurityArguments($type, $codebase)) {
                self::absorbNamedObjectsOf($combination, $type->value, $codebase);
            }

            return null;
        }

        if ($type instanceof TKeyedArray) {
            if ($type->is_callable && isset($combination->value_types['callable[impure]'])) {
                return null;
            }

            // only sealed shapes are kept apart: an unsealed one may hold what another says, and so may a list
            // that can end before its last item or a shape that is non-empty without a required key
            if ($type->is_callable
                || $type->fallback_params !== null
                || $type->is_non_empty
                || ($type->is_list && !self::allShapeKeysAlwaysDefined($type))
            ) {
                $combination->objectlike_shapes = null;
            } elseif ($combination->objectlike_shapes !== null) {
                foreach ($type->getDisjointShapes() as $shape) {
                    $combination->objectlike_shapes = self::addDisjointShape(
                        $combination->objectlike_shapes,
                        $shape,
                        $codebase,
                    );
                    if ($combination->objectlike_shapes === null) {
                        break;
                    }
                }
            }

            $existing_objectlike_entries = (bool) $combination->objectlike_entries;
            // a sealed array lacking a settled key leaves it as it is
            $missing_entries = $type->fallback_params === null
                ? $combination->objectlike_unsettled_keys
                : $combination->objectlike_entries;
            $combination->objectlike_sealed = $combination->objectlike_sealed
                && $type->fallback_params === null;

            if ($type->fallback_params
                && $combination->objectlike_key_type
                && $combination->objectlike_key_type->getId() !== $type->fallback_params[0]->getId()
            ) {
                $combination->objectlike_same_fallback_key = false;
            }

            $has_defined_keys = false;

            $class_strings = $type->class_strings ?? [];
            foreach ($type->properties as $candidate_property_name => $candidate_property_type) {
                $value_type = $combination->objectlike_entries[$candidate_property_name] ?? null;


                if (!$value_type) {
                    $combination->objectlike_entries[$candidate_property_name] = $candidate_property_type
                        ->setPossiblyUndefined($existing_objectlike_entries
                            || $candidate_property_type->possibly_undefined);
                    if ($existing_objectlike_entries && $combination->objectlike_same_fallback_key) {
                        $combination->objectlike_missing_keys[$candidate_property_name]
                            = !$combination->objectlike_some_sealed;
                    }
                } else {
                    $combination->objectlike_entries[$candidate_property_name] = self::combineObjectlikeEntry(
                        $combination,
                        $candidate_property_name,
                        $value_type,
                        $candidate_property_type,
                        $codebase,
                        $overwrite_empty_array && $overwrite_array_values,
                    );
                    if ((!$value_type->possibly_undefined || !$candidate_property_type->possibly_undefined)
                        && $overwrite_empty_array
                    ) {
                        $combination->objectlike_entries[$candidate_property_name] =
                            $combination->objectlike_entries[$candidate_property_name]->setPossiblyUndefined(false);
                    }
                }

                if (!$candidate_property_type->possibly_undefined) {
                    $has_defined_keys = true;
                } elseif ($type->fallback_params === null) {
                    $combination->objectlike_missing_keys[$candidate_property_name] = false;
                }

                if ($value_type === null && $combination->fallbackKeyContains($candidate_property_name)) {
                    $combination->objectlike_entries[$candidate_property_name] = self::combineObjectlikeEntry(
                        $combination,
                        $candidate_property_name,
                        $combination->objectlike_entries[$candidate_property_name],
                        $combination->objectlike_value_type,
                        $codebase,
                        $overwrite_empty_array && $overwrite_array_values,
                    );
                }

                unset($missing_entries[$candidate_property_name]);

                if (is_int($candidate_property_name)) {
                    continue;
                }

                if (isset($combination->objectlike_class_string_keys[$candidate_property_name])) {
                    $combination->objectlike_class_string_keys[$candidate_property_name] =
                        $combination->objectlike_class_string_keys[$candidate_property_name]
                        && ($class_strings[$candidate_property_name] ?? false);
                } else {
                    $combination->objectlike_class_string_keys[$candidate_property_name] =
                        ($class_strings[$candidate_property_name] ?? false);
                }
            }

            if ($type->fallback_params) {
                $combination->objectlike_key_type = Type::combineUnionTypes(
                    $type->fallback_params[0],
                    $combination->objectlike_key_type,
                    $codebase,
                    $overwrite_empty_array,
                );
                $combination->objectlike_value_type = self::combineValues(
                    $combination->objectlike_value_type,
                    $type->fallback_params[1],
                    $codebase,
                    $overwrite_empty_array && $overwrite_array_values,
                );
            }

            if (!$has_defined_keys && !$type->is_non_empty) {
                $combination->array_always_filled = false;
            }

            if ($combination->array_counts !== null) {
                $combination->array_counts[count($type->properties)] = true;
            }

            if ($combination->array_min_counts !== null) {
                $min_prop_count = 0;
                foreach ($type->properties as $property) {
                    if (!$property->possibly_undefined) {
                        $min_prop_count++;
                    }
                }
                $combination->array_min_counts[$min_prop_count] = true;
            }

            foreach ($missing_entries as $k => $_) {
                $combination->objectlike_entries[$k] = $combination->objectlike_entries[$k]
                    ->setPossiblyUndefined(true);
                if ($combination->objectlike_same_fallback_key) {
                    $combination->objectlike_missing_keys[$k] = ($combination->objectlike_missing_keys[$k] ?? true)
                        && $type->fallback_params !== null;
                }
            }

            if ($type->fallback_params === null) {
                $combination->objectlike_some_sealed = true;
            }

            if ($type->is_list) {
                $combination->objectlike_some_list = true;
            }

            if ($type->fallback_params) {
                foreach ($missing_entries as $k => $_) {
                    if (!$combination->fallbackKeyContains($k)) {
                        continue;
                    }
                    $combination->objectlike_entries[$k] = self::combineObjectlikeEntry(
                        $combination,
                        $k,
                        $combination->objectlike_entries[$k],
                        $type->fallback_params[1],
                        $codebase,
                        $overwrite_empty_array && $overwrite_array_values,
                    );
                }
            }

            foreach ([$type->properties, $missing_entries] as $changed_entries) {
                foreach ($changed_entries as $k => $_) {
                    if ($combination->objectlike_entries[$k]->possibly_undefined
                        && (!$combination->objectlike_same_fallback_key
                            || ($combination->objectlike_missing_keys[$k] ?? true) === false)
                    ) {
                        unset($combination->objectlike_unsettled_keys[$k]);
                    } else {
                        $combination->objectlike_unsettled_keys[$k] = true;
                    }
                }
            }

            if (!$type->is_list) {
                $combination->all_arrays_lists = false;
            } elseif ($combination->all_arrays_lists !== false) {
                $combination->all_arrays_lists = true;
            }

            if ($type->is_callable) {
                if ($combination->all_arrays_callable !== false) {
                    $combination->all_arrays_callable = true;
                }
            } else {
                $combination->all_arrays_callable = false;
            }

            $combination->all_arrays_class_string_maps = false;

            return null;
        }

        if ($type instanceof TObject) {
            if ($type instanceof TCallableObject && isset($combination->value_types['callable[impure]'])) {
                return null;
            }

            // only a plain object holds every named object: a shape or a callable object holds some
            if (!$type instanceof TObjectWithProperties && !$type instanceof TCallableObject) {
                $combination->named_object_types = null;
            }

            $combined_object = self::combineObjects(
                $type_key === 'object' ? ($combination->value_types['object'] ?? null) : null,
                $type,
                $codebase,
            );

            if ($combined_object !== null) {
                $combination->value_types[$type_key] = $combined_object;
            }

            return null;
        }

        if ($type instanceof TIterable) {
            $combination->value_types[$type_key] = $type;

            return null;
        }

        if ($type instanceof TTemplateParam) {
            if (isset($combination->value_types[$type_key])) {
                /** @var TTemplateParam */
                $existing_template_type = $combination->value_types[$type_key];

                if (!$existing_template_type->as->equals($type->as)) {
                    // a template bounded by mixed and narrowed in one branch is bounded by mixed again
                    $existing_template_type = $existing_template_type->replaceAs(Type::combineUnionTypes(
                        $type->as,
                        $existing_template_type->as,
                        $codebase,
                        false,
                        false,
                    ));
                    $combination->value_types[$type_key] = $existing_template_type;
                }

                return null;
            }

            $combination->value_types[$type_key] = $type;

            return null;
        }

        if ($type instanceof TTemplateKeyOf || $type instanceof TTemplateValueOf) {
            $existing_type = $combination->value_types[$type_key] ?? null;

            if (($existing_type instanceof TTemplateKeyOf || $existing_type instanceof TTemplateValueOf)
                && $existing_type->defining_class === $type->defining_class
                && !$existing_type->as->equals($type->as)
            ) {
                $type = new ($type::class)(
                    $type->param_name,
                    $type->defining_class,
                    Type::combineUnionTypes($type->as, $existing_type->as, $codebase, false, false),
                    $type->from_docblock,
                );
            }

            $combination->value_types[$type_key] = $type;

            return null;
        }

        if ($type instanceof TTemplateIndexedAccess) {
            $existing_type = $combination->value_types[$type_key] ?? null;

            // the narrowed values of the array template are joined
            if ($existing_type instanceof TTemplateIndexedAccess
                && $existing_type->defining_class === $type->defining_class
                && $existing_type->as !== null
                && $type->as !== null
                && !$existing_type->as->equals($type->as)
            ) {
                $type = new TTemplateIndexedAccess(
                    $type->array_param_name,
                    $type->offset,
                    $type->defining_class,
                    $type->from_docblock,
                    Type::combineUnionTypes($type->as, $existing_type->as, $codebase, false, false),
                );
            }

            $combination->value_types[$type_key] = $type;

            return null;
        }

        if ($type instanceof TNamedObject) {
            if ($combination->named_object_types === null) {
                return null;
            }

            if (isset($combination->named_object_types[$type_key])) {
                return null;
            }

            if (!$codebase) {
                $combination->named_object_types[$type_key] = $type;

                return null;
            }

            if (!$codebase->classlikes->classOrInterfaceOrEnumExists($type_key)) {
                // write this to the main list
                $combination->value_types[$type_key] = $type;

                return null;
            }

            $is_class = $codebase->classExists($type_key);

            foreach ($combination->named_object_types as $key => $_) {
                if ($codebase->classExists($key)) {
                    if ($codebase->classExtendsOrImplements($key, $type_key)) {
                        unset($combination->named_object_types[$key]);
                        continue;
                    }

                    if ($is_class) {
                        if ($codebase->classExtends($type_key, $key)) {
                            return null;
                        }
                    }
                } else {
                    if ($codebase->interfaceExtends($key, $type_key)) {
                        unset($combination->named_object_types[$key]);
                        continue;
                    }

                    if ($is_class) {
                        if ($codebase->classImplements($type_key, $key)) {
                            return null;
                        }
                    } else {
                        if ($codebase->interfaceExtends($type_key, $key)) {
                            return null;
                        }
                    }
                }
            }

            foreach ($combination->widest_generic_objects as $generic_class => $_) {
                if (self::isSubtypeOf($type_key, $generic_class, $codebase)) {
                    return null;
                }
            }

            $combination->named_object_types[$type_key] = $type;

            return null;
        }

        if ($type instanceof TScalar) {
            // `empty-scalar` and `non-empty-scalar` hold only the falsy or truthy scalars: with another, it's `scalar`
            if ($type::class !== TScalar::class) {
                foreach (self::getScalarTypes($combination) as $scalar_type) {
                    if (!self::isInScalarOfATruthiness($scalar_type, $type)) {
                        $type = new TScalar();
                        break;
                    }
                }
            }

            $combination->strings = null;
            $combination->ints = null;
            $combination->floats = null;
            unset(
                $combination->value_types['string'],
                $combination->value_types['int'],
                $combination->value_types['bool'],
                $combination->value_types['true'],
                $combination->value_types['false'],
                $combination->value_types['float'],
            );

            if (!isset($combination->value_types[$type_key])
                || $combination->value_types[$type_key]->getId() === $type->getId()
            ) {
                $combination->value_types[$type_key] = $type;
            } else {
                $combination->value_types[$type_key] = new TScalar();
            }

            return null;
        }

        if ($type instanceof Scalar && isset($combination->value_types['scalar'])) {
            self::addToScalar($type, $combination);

            return null;
        }

        if ($type instanceof TKeyOf) {
            // unresolved: the keys it stands for aren't known yet, so it can't hold the strings and ints
            if (!isset($combination->value_types['array-key'])) {
                $combination->value_types[$type_key] = $type;
            }

            return null;
        }

        if ($type instanceof TArrayKey) {
            $combination->strings = null;
            $combination->ints = null;
            unset(
                $combination->value_types['string'],
                $combination->value_types['int'],
            );
            $combination->value_types[$type_key] = $type;

            return null;
        }

        if ($type instanceof TCapabilities) {
            // a union of capability sets is the capability set allowing all of them
            $existing = $combination->value_types['capabilities'] ?? null;
            $combination->value_types['capabilities'] = new TCapabilities(
                $type->capabilities | ($existing instanceof TCapabilities ? $existing->capabilities : 0),
                $type->from_docblock,
            );

            return null;
        }

        if ($type instanceof TCallable && $type_key === 'callable[impure]') {
            if (($combination->value_types['string'] ?? null) instanceof TCallableString) {
                unset($combination->value_types['string']);
            } elseif ($combination->objectlike_entries !== [] && $combination->all_arrays_callable) {
                $combination->objectlike_entries = [];
                $combination->objectlike_entry_literals = [];
                $combination->objectlike_unsettled_keys = [];
            } else {
                foreach ($combination->value_types as $key => $value_type) {
                    if ($value_type instanceof TCallableObject) {
                        unset($combination->value_types[$key]);
                    }
                }
            }
        }

        $combination->value_types[$type_key] = $type;
        return null;
    }

    /**
     * The string type too many literals are combined into: as specific as all of them are
     *
     * @param array<TLiteralString> $literals
     * @psalm-pure
     */
    private static function getStringOfLiterals(array $literals): TString
    {
        $non_falsy = true;

        foreach ($literals as $literal) {
            if ($literal->value === '') {
                return new TString();
            }

            $non_falsy = $non_falsy && $literal->value !== '0';
        }

        return $non_falsy ? new TNonFalsyString() : new TNonEmptyString();
    }

    /**
     * `Stringable[impure]` is every `Stringable`: a class or interface that extends it adds nothing to a union that
     * has it. Other generic objects keep their subtypes apart.
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function absorbNamedObjectsOf(
        TypeCombination $combination,
        string $generic_class,
        Codebase $codebase,
    ): void {
        $combination->widest_generic_objects[$generic_class] = true;

        foreach ($combination->named_object_types ?? [] as $key => $_) {
            if (self::isSubtypeOf($key, $generic_class, $codebase)) {
                unset($combination->named_object_types[$key]);
            }
        }
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function isSubtypeOf(string $class, string $parent, Codebase $codebase): bool
    {
        if (strcasecmp($class, $parent) === 0) {
            return false;
        }

        return $codebase->classExists($class)
            ? $codebase->classExtendsOrImplements($class, $parent)
            : $codebase->interfaceExtends($class, $parent);
    }

    /**
     * Whether each type argument is a purity argument that is the bound of its template, and no intersected type
     * narrows the object either
     *
     * @psalm-capabilities read-props
     */
    private static function hasTheWidestPurityArguments(TGenericObject $atomic, Codebase $codebase): bool
    {
        if ($atomic->extra_types !== []) {
            return false;
        }

        foreach ($atomic->type_params as $type_param) {
            if (!Capabilities::isPurityArgument($type_param)) {
                return false;
            }
        }

        if (!$codebase->classlike_storage_provider->has($atomic->value)) {
            return false;
        }

        $templates = array_values($codebase->classlike_storage_provider->get($atomic->value)->template_types ?? []);

        if (count($templates) !== count($atomic->type_params)) {
            return false;
        }

        foreach ($atomic->type_params as $i => $type_param) {
            if ($type_param->getId() !== array_values($templates[$i])[0]->getId()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rebuilds the class-string members of a combination from the bounds collected in `class_string_types`.
     *
     * @param non-empty-array<string, TNamedObject|TObject> $class_string_types
     * @return list<TClassString>
     * @psalm-external-mutation-free
     */
    private static function getClassStringAtomics(
        TypeCombination $combination,
        array $class_string_types,
        ?Codebase $codebase,
        bool $from_docblock,
    ): array {
        $has_non_specific_string = isset($combination->value_types['string'])
            && $combination->value_types['string']::class === TString::class;

        if ($has_non_specific_string) {
            return [];
        }

        $object_type = self::combine(
            array_values($class_string_types),
            $codebase,
        );

        if ($combination->class_string_kinds !== []) {
            return self::getKindAwareClassStringAtomics(
                $combination,
                $class_string_types,
                $object_type,
                $from_docblock,
            );
        }

        $class_strings = [];

        foreach ($object_type->getAtomicTypes() as $object_atomic_type) {
            if ($object_atomic_type instanceof TNamedObject) {
                $class_type = new TClassString($object_atomic_type->value, $object_atomic_type);
            } elseif ($object_atomic_type instanceof TObject) {
                $class_type = new TClassString();
            } else {
                continue;
            }

            $class_strings[] = $class_type->setFromDocblock($from_docblock);
        }

        return $class_strings;
    }

    /**
     * Like the plain rebuild, but keeps `interface-string` / `enum-string` where every merged class-string has it.
     *
     * @param non-empty-array<string, TNamedObject|TObject> $class_string_types
     * @return list<TClassString>
     * @psalm-capabilities read-props
     */
    private static function getKindAwareClassStringAtomics(
        TypeCombination $combination,
        array $class_string_types,
        Union $object_type,
        bool $from_docblock,
    ): array {
        $members = [];
        $result_keys = [];
        foreach ($object_type->getAtomicTypes() as $object_atomic_type) {
            if ($object_atomic_type instanceof TNamedObject) {
                $kind_key = self::getClassStringBoundKey($object_atomic_type);
            } elseif ($object_atomic_type instanceof TObject) {
                $kind_key = 'object';
            } else {
                continue;
            }

            $members[] = [$kind_key, $object_atomic_type];
            $result_keys[$kind_key] = true;
        }

        // bounds absorbed into a wider member constrain every member
        $absorbed_is_interface = true;
        $absorbed_is_enum = true;
        foreach ($class_string_types as $key => $_) {
            if (!isset($result_keys[$key])) {
                $kind = $combination->class_string_kinds[$key] ?? [false, false];
                $absorbed_is_interface = $absorbed_is_interface && $kind[0];
                $absorbed_is_enum = $absorbed_is_enum && $kind[1];
            }
        }

        $class_strings = [];

        foreach ($members as [$kind_key, $object_atomic_type]) {
            // a kind survives only if every class-string merged into this member has it
            $kind = $combination->class_string_kinds[$kind_key] ?? [false, false];
            $is_interface = $absorbed_is_interface && $kind[0];
            $is_enum = $absorbed_is_enum && $kind[1];

            $class_type = $object_atomic_type instanceof TNamedObject
                ? new TClassString(
                    $object_atomic_type->value,
                    $object_atomic_type,
                    false,
                    $is_interface,
                    $is_enum,
                )
                : new TClassString('object', null, false, $is_interface, $is_enum);

            $class_strings[] = $class_type->setFromDocblock($from_docblock);
        }

        return $class_strings;
    }

    /**
     * The key of a class-string bound in TypeCombination::$class_string_types and $class_string_kinds: the class, or
     * the whole intersection
     *
     * @psalm-pure
     */
    private static function getClassStringBoundKey(TNamedObject $bound): string
    {
        return $bound->extra_types === [] ? $bound->value : $bound->getKey();
    }

    /**
     * A plain class-string of a class is wider than the class-strings of its intersections, which keep their kind
     * only if the plain one has it too
     *
     * @param array<string, TNamedObject|TObject> $class_string_types
     * @param array<string, array{bool, bool}> $class_string_kinds
     * @return array{non-empty-array<string, TNamedObject|TObject>, array<string, array{bool, bool}>}
     * @psalm-pure
     */
    private static function addPlainClassStringBound(
        array $class_string_types,
        array $class_string_kinds,
        TNamedObject $bound,
    ): array {
        foreach ($class_string_types as $key => $existing) {
            if ($key === $bound->value
                || !$existing instanceof TNamedObject
                || $existing->value !== $bound->value
            ) {
                continue;
            }

            $kind = $class_string_kinds[$key] ?? [false, false];
            unset($class_string_types[$key], $class_string_kinds[$key]);

            if (isset($class_string_kinds[$bound->value])) {
                $plain_kind = $class_string_kinds[$bound->value];

                if (($plain_kind[0] && $kind[0]) || ($plain_kind[1] && $kind[1])) {
                    $class_string_kinds[$bound->value] = [$plain_kind[0] && $kind[0], $plain_kind[1] && $kind[1]];
                } else {
                    unset($class_string_kinds[$bound->value]);
                }
            }
        }

        $class_string_types[$bound->value] = $bound;

        return [$class_string_types, $class_string_kinds];
    }

    private static function scrapeClassStringProperties(TClassString $type, TypeCombination $combination): void
    {
        $kind_key = $type->as_type ? self::getClassStringBoundKey($type->as_type) : 'object';

        // a plain class-string of the first class is wider than its intersections, which it absorbs
        if ($type->as_type && isset($combination->class_string_types[$type->as_type->value])) {
            $kind_key = $type->as_type->value;
        }

        // only non-plain kinds are recorded; an absent key is a plain class-string
        if (!$type->is_interface && !$type->is_enum) {
            if (isset($combination->class_string_kinds[$kind_key])) {
                unset($combination->class_string_kinds[$kind_key]);
            }
        } elseif (isset($combination->class_string_kinds[$kind_key])) {
            $existing_kind = $combination->class_string_kinds[$kind_key];
            $is_interface = $existing_kind[0] && $type->is_interface;
            $is_enum = $existing_kind[1] && $type->is_enum;

            if ($is_interface || $is_enum) {
                $combination->class_string_kinds[$kind_key] = [$is_interface, $is_enum];
            } else {
                unset($combination->class_string_kinds[$kind_key]);
            }
        } elseif (!isset($combination->class_string_types[$kind_key])) {
            // not seen before (the key is added below), so nothing plain to preserve
            $combination->class_string_kinds[$kind_key] = [$type->is_interface, $type->is_enum];
        }

        if (!$type->as_type) {
            $combination->class_string_types['object'] = new TObject();
        } elseif ($kind_key === $type->as_type->value) {
            if (!isset($combination->class_string_types[$kind_key])) {
                [$combination->class_string_types, $combination->class_string_kinds]
                    = self::addPlainClassStringBound(
                        $combination->class_string_types ?? [],
                        $combination->class_string_kinds,
                        $type->as_type,
                    );
            }
        } else {
            // intersections that differ in their other types are kept apart
            $combination->class_string_types[$kind_key] = $type->as_type;
        }
    }

    /**
     * The class-string of a template that names a class of either, as when it is narrowed differently in two branches
     */
    private static function combineTemplateClassStrings(
        TTemplateParamClass $type_1,
        TTemplateParamClass $type_2,
        ?Codebase $codebase,
    ): TTemplateParamClass {
        if ($type_1->getId() === $type_2->getId()
            || $type_1->template_bound !== null
            || $type_2->template_bound !== null
        ) {
            return $type_2;
        }

        // a class-string of a template bounded by several classes that is not narrowed names any of them
        if ($type_1->narrowed_bounds === null && $type_2->narrowed_bounds !== null) {
            return $type_1;
        }

        if ($type_2->narrowed_bounds === null && $type_1->narrowed_bounds !== null) {
            return $type_2;
        }

        $combined_bounds = [
            ...$type_1->narrowed_bounds ?? [$type_1->as_type],
            ...$type_2->narrowed_bounds ?? [$type_2->as_type],
        ];
        $bounds = [];

        foreach ($combined_bounds as $bound) {
            if ($bound === null) {
                return $type_1->as_type === null ? $type_1 : $type_2;
            }

            $bounds[$bound->getId()] = $bound;
        }

        if ($codebase !== null) {
            foreach ($bounds as $id => $bound) {
                foreach ($bounds as $other_id => $other_bound) {
                    if ($id !== $other_id && AtomicTypeComparator::isContainedBy($codebase, $bound, $other_bound)) {
                        unset($bounds[$id]);

                        break;
                    }
                }
            }
        }

        $bounds = array_values($bounds);

        // a bound is only dropped for one that is kept
        assert($bounds !== []);

        return new TTemplateParamClass(
            $type_2->param_name,
            $bounds[0]->value,
            $bounds[0],
            $type_2->defining_class,
            $type_1->from_docblock && $type_2->from_docblock,
            $type_1->is_interface && $type_2->is_interface,
            $type_1->is_enum && $type_2->is_enum,
            narrowed_bounds: $type_2->narrowed_bounds === null && count($bounds) === 1 ? null : $bounds,
        );
    }

    private static function scrapeStringProperties(
        string $type_key,
        Atomic $type,
        TypeCombination $combination,
        ?Codebase $codebase,
        int $literal_limit,
    ): void {
        $type = self::untieDependentStrings($type, $combination);

        if ($type instanceof TCallableString && isset($combination->value_types['callable[impure]'])) {
            return;
        }

        if (isset($combination->value_types['array-key'])) {
            return;
        }

        if ($type instanceof TTemplateParamClass) {
            $existing_type = $combination->value_types[$type_key] ?? null;

            $combination->value_types[$type_key] = $existing_type instanceof TTemplateParamClass
                ? self::combineTemplateClassStrings($existing_type, $type, $codebase)
                : $type;
        } elseif ($type instanceof TClassString) {
            self::scrapeClassStringProperties($type, $combination);
        } elseif ($type instanceof TLiteralString) {
            $string_type = $combination->value_types['string'] ?? null;

            if (($string_type instanceof TDecimalIntString || $string_type instanceof TNonDecimalIntString)
                && self::isLiteralInDecimalIntString($string_type, $type)
            ) {
                // do nothing
            } elseif ($combination->strings !== null && count($combination->strings) < $literal_limit) {
                $combination->strings[$type_key] = $type;
            } elseif (($string_type instanceof TDecimalIntString || $string_type instanceof TNonDecimalIntString)
                && $combination->strings !== null
            ) {
                // too many literals to keep beside a (non-)decimal-int-string: they all join it
                Perf\Collector::cap('literals.combine.string');
                $literals = $combination->strings;
                $literals[$type_key] = $type;
                $combination->strings = null;

                foreach ($literals as $literal_key => $literal) {
                    self::scrapeStringProperties($literal_key, $literal, $combination, $codebase, $literal_limit);
                }
            } else {
                $literals = $combination->strings ?? [];
                $had_literals = $combination->strings !== null;

                if ($had_literals) {
                    Perf\Collector::cap('literals.combine.string');
                }

                $combination->strings = null;

                if (isset($combination->value_types['string'])
                    && $combination->value_types['string'] instanceof TString
                    && StringRefinement::isCombinedRefinement($combination->value_types['string'])
                ) {
                    $combination->value_types['string'] = self::combineRefinedStrings(
                        $combination->value_types['string'],
                        $type,
                    );
                } elseif ($string_type instanceof TDecimalIntString || $string_type instanceof TNonDecimalIntString) {
                    $combination->value_types['string'] = self::combineDecimalIntString($string_type, $type);
                } elseif ($string_type instanceof TCallableString && $literals !== []) {
                    // the literals kept beside a callable-string have no room left: they all join it
                    foreach ([...$literals, $type] as $literal) {
                        $string_type = self::combineRefinedStrings($string_type, $literal);
                    }

                    $combination->value_types['string'] = $string_type;
                } elseif (isset($combination->value_types['string'])
                    && $combination->value_types['string'] instanceof TNumericString
                    && !$type instanceof TLiteralClassString
                ) {
                    if (!$had_literals
                        && $type->value === ''
                        && $combination->value_types['string']::class === TNumericString::class
                    ) {
                        // stays beside the numeric-string, as when the literal is combined first
                        $combination->strings = [$type_key => $type];
                    } elseif (!is_numeric($type->value)) {
                        $combination->value_types['string'] = $type->value === ''
                            ? new TString()
                            : new TNonEmptyString();
                    }
                } elseif (isset($combination->value_types['class-string'])
                    && $type instanceof TLiteralClassString
                ) {
                    // do nothing
                } elseif ($type instanceof TLiteralClassString) {
                    $type_classlikes = $codebase
                        ? self::getClassLikes($codebase, $type->value)
                        : [];

                    $mutual = $codebase && $type_classlikes
                        ? array_intersect_key(
                            $type_classlikes,
                            self::getSharedTypes($literals, $combination->class_string_types ?? [], $codebase),
                        )
                        : [];

                    if ($mutual) {
                        $first_class = array_keys($mutual)[0];

                        [$combination->class_string_types, $combination->class_string_kinds]
                            = self::addPlainClassStringBound(
                                $combination->class_string_types ?? [],
                                $combination->class_string_kinds,
                                new TNamedObject($first_class),
                            );
                        unset($combination->class_string_kinds[$first_class]);
                    } else {
                        $combination->class_string_types['object'] = new TObject();
                        unset($combination->class_string_kinds['object']);
                    }
                } elseif (isset($combination->value_types['string'])
                    && $combination->value_types['string'] instanceof TNonspecificLiteralString
                ) {
                    if ($type->value === ''
                        && $combination->value_types['string'] instanceof TNonEmptyNonspecificLiteralString
                    ) {
                        $combination->value_types['string'] = new TNonspecificLiteralString();
                    }
                } elseif (isset($combination->value_types['string'])
                    && $combination->value_types['string'] instanceof TLowercaseString
                    && strtolower($type->value) === $type->value
                ) {
                    // do nothing
                } elseif (isset($combination->value_types['string'])
                    && $combination->value_types['string'] instanceof TNonFalsyString
                    && $type->value
                ) {
                    if ($combination->value_types['string'] instanceof TCallableString
                        && count($literals) < $literal_limit
                    ) {
                        // a literal may name a function, so it stays beside the callable-string
                        $combination->strings = $literals;
                        $combination->strings[$type_key] = $type;
                    } elseif ($combination->value_types['string']::class !== TNonFalsyString::class) {
                        // a literal isn't known to be one of the strings of a narrower type
                        $string_type = $combination->value_types['string'];

                        foreach ([...$literals, $type] as $literal) {
                            $string_type = self::combineRefinedStrings($string_type, $literal);
                        }

                        $combination->value_types['string'] = $string_type;
                    }
                } elseif (isset($combination->value_types['string'])
                    && $combination->value_types['string'] instanceof TNonFalsyString
                    && $type->value === '0'
                ) {
                    $combination->value_types['string'] = new TNonEmptyString();
                } elseif (isset($combination->value_types['string'])
                    && (
                        $combination->value_types['string'] instanceof TNonEmptyString
                        || $combination->value_types['string'] instanceof TNonEmptyNonspecificLiteralString
                    )
                    && $type->value !== ''
                ) {
                    $string_type = $combination->value_types['string'];

                    // a literal isn't known to be one of the strings of a narrower type, such as a lowercase one
                    if ($string_type::class !== TNonEmptyString::class
                        && $string_type::class !== TNonEmptyNonspecificLiteralString::class
                        && !($string_type instanceof TSingleLetter && strlen($type->value) === 1)
                    ) {
                        $combination->value_types['string'] = self::combineRefinedStrings($string_type, $type);
                    }
                } elseif ($had_literals && !isset($combination->value_types['string'])) {
                    $combination->value_types['string'] = self::getStringOfLiterals([...$literals, $type]);
                } else {
                    $combination->value_types['string'] = new TString();
                }
            }
        } else {
            $type_key = 'string';
            $had_string_type = isset($combination->value_types['string']);

            if (!isset($combination->value_types['string'])) {
                if ($combination->strings) {
                    if ($type instanceof TString && StringRefinement::isCombinedRefinement($type)) {
                        foreach ($combination->strings as $string_type) {
                            $type = self::combineRefinedStrings($type, $string_type);
                        }

                        $combination->value_types['string'] = $type;
                    } elseif ($type instanceof TDecimalIntString || $type instanceof TNonDecimalIntString) {
                        $combination->value_types['string'] = $type;
                        $combination->strings = self::removeLiteralsInDecimalIntString($type, $combination->strings);

                        return;
                    } elseif ($type instanceof TNumericString) {
                        $has_only_numeric_strings = true;
                        $has_only_non_empty_strings = true;

                        foreach ($combination->strings as $string_type) {
                            if (!is_numeric($string_type->value)) {
                                $has_only_numeric_strings = false;
                            }

                            if ($string_type->value === '') {
                                $has_only_non_empty_strings = false;
                            }
                        }

                        if ($has_only_numeric_strings) {
                            $combination->value_types['string'] = $type;
                        } elseif (count($combination->strings) === 1 && !$has_only_non_empty_strings) {
                            $combination->value_types['string'] = $type;
                            return;
                        } elseif ($has_only_non_empty_strings) {
                            $combination->value_types['string'] = new TNonEmptyString();
                        } else {
                            $combination->value_types['string'] = new TString();
                        }
                    } elseif ($type instanceof TLowercaseString) {
                        $has_non_lowercase_string = false;

                        foreach ($combination->strings as $string_type) {
                            if (strtolower($string_type->value) !== $string_type->value) {
                                $has_non_lowercase_string = true;
                                break;
                            }
                        }

                        if ($has_non_lowercase_string) {
                            $combination->value_types['string'] = new TString();
                        } else {
                            $combination->value_types['string'] = $type;
                        }
                    } elseif ($type instanceof TNonFalsyString) {
                        $has_empty_string = false;
                        $has_falsy_string = false;

                        foreach ($combination->strings as $string_type) {
                            if ($string_type->value === '') {
                                $has_empty_string = true;
                                $has_falsy_string = true;
                                break;
                            }

                            if ($string_type->value === '0') {
                                $has_falsy_string = true;
                            }
                        }

                        if ($has_empty_string) {
                            $combination->value_types['string'] = new TString();
                        } elseif ($has_falsy_string) {
                            $combination->value_types['string'] = new TNonEmptyString();
                        } elseif ($type instanceof TCallableString) {
                            $combination->value_types['string'] = $type;

                            // the literals may name functions, so they stay beside the callable-string
                            return;
                        } else {
                            $combination->value_types['string'] = $type;
                        }
                    } elseif ($type instanceof TNonEmptyString || $type instanceof TNonEmptyNonspecificLiteralString) {
                        $has_empty_string = false;

                        foreach ($combination->strings as $string_type) {
                            if ($string_type->value === '') {
                                $has_empty_string = true;
                                break;
                            }
                        }

                        $has_non_lowercase_string = false;
                        if ($type instanceof TNonEmptyLowercaseString) {
                            foreach ($combination->strings as $string_type) {
                                if (strtolower($string_type->value) !== $string_type->value) {
                                    $has_non_lowercase_string = true;
                                    break;
                                }
                            }
                        }

                        $has_longer_string = false;
                        if ($type instanceof TSingleLetter) {
                            foreach ($combination->strings as $string_type) {
                                if (strlen($string_type->value) !== 1) {
                                    $has_longer_string = true;
                                    break;
                                }
                            }
                        }

                        if ($has_empty_string) {
                            $combination->value_types['string'] = $type instanceof TNonEmptyNonspecificLiteralString
                                ? new TNonspecificLiteralString()
                                : new TString();
                        } elseif ($has_longer_string) {
                            $combination->value_types['string'] = new TNonEmptyString();
                        } elseif ($has_non_lowercase_string && $type::class !== TNonEmptyString::class) {
                            $combination->value_types['string'] = new TNonEmptyString();
                        } else {
                            $combination->value_types['string'] = $type;
                        }
                    } elseif ($type instanceof TNonspecificLiteralString) {
                        $combination->value_types['string'] = $type;
                    } else {
                        $combination->value_types[$type_key] = new TString();
                    }
                } else {
                    $combination->value_types[$type_key] = $type;
                }
            } elseif ($combination->value_types['string']::class !== TString::class) {
                if ($type::class === TString::class) {
                    $combination->value_types['string'] = $type;
                } elseif ($combination->value_types['string']::class !== $type::class) {
                    self::combineDifferentStringTypes($combination, $combination->value_types['string'], $type);
                } else {
                    // the literals beside this string type were placed when it was first added
                    return;
                }
            } elseif ($type instanceof TString && $type->is_php_binary) {
                $combination->value_types['string'] = new TString(is_php_binary: true);
            }

            $literals = $had_string_type ? $combination->strings : null;
            $string_type = $combination->value_types['string'] ?? null;

            if ($string_type instanceof TDecimalIntString || $string_type instanceof TNonDecimalIntString) {
                // the literals it doesn't contain stay beside it
                $combination->strings = self::removeLiteralsInDecimalIntString($string_type, $literals ?? []);
            } else {
                // the literals kept beside the previous string type join the new one
                $combination->strings = null;

                foreach ($literals ?? [] as $literal_key => $literal) {
                    self::scrapeStringProperties($literal_key, $literal, $combination, $codebase, $literal_limit);
                }
            }
        }
    }

    /**
     * The result of gettype(), get_debug_type() or get_class() beside another string is no longer tied to its
     * variable: replaces it by the string it stands for, in the combination and in the returned type
     */
    private static function untieDependentStrings(Atomic $type, TypeCombination $combination): Atomic
    {
        $existing_string = $combination->value_types['string'] ?? null;

        $is_same_dependent = ($type instanceof TDependentGetType || $type instanceof TDependentGetDebugType)
            && $existing_string !== null
            && $existing_string::class === $type::class
            && ($existing_string instanceof TDependentGetType || $existing_string instanceof TDependentGetDebugType)
            && $existing_string->typeof === $type->typeof;

        if (!$is_same_dependent) {
            if (($type instanceof TDependentGetType || $type instanceof TDependentGetDebugType)
                && $existing_string !== null
            ) {
                $type = $type->getReplacement();
            }

            if (($existing_string instanceof TDependentGetType || $existing_string instanceof TDependentGetDebugType)
                && !$type instanceof TLiteralString
            ) {
                $combination->value_types['string'] = $existing_string->getReplacement();
            }
        }

        // beside other strings, the class name `get_class()` gives is a non-falsy string
        $is_class_string = $type instanceof TClassString || $type instanceof TLiteralClassString;

        if ($existing_string instanceof TDependentGetClass
            && !$type instanceof TDependentGetClass
            && !$is_class_string
        ) {
            $combination->value_types['string'] = new TNonFalsyString();
        }

        if ($type instanceof TDependentGetClass
            && (($existing_string !== null && !$existing_string instanceof TDependentGetClass)
                || array_any(
                    $combination->strings ?? [],
                    static fn(TLiteralString $string): bool => !$string instanceof TLiteralClassString,
                ))
        ) {
            $type = new TNonFalsyString();
        }

        return $type;
    }

    /**
     * Combines a type of the string key with the one already there, of another class (see scrapeStringProperties())
     */
    private static function combineDifferentStringTypes(
        TypeCombination $combination,
        Atomic $kept,
        Atomic $type,
    ): void {
        if ($type instanceof TString
            && $kept instanceof TString
            && (StringRefinement::isCombinedRefinement($type)
                || StringRefinement::isCombinedRefinement($kept))
        ) {
            $combination->value_types['string'] = self::combineRefinedStrings(
                $kept,
                $type,
            );
        } elseif ($type instanceof TString
            && $kept instanceof TString
            && ($type instanceof TDecimalIntString
                || $type instanceof TNonDecimalIntString
                || $kept instanceof TDecimalIntString
                || $kept instanceof TNonDecimalIntString)
        ) {
            $combination->value_types['string'] = self::combineDecimalIntString(
                $kept,
                $type,
            );
        } elseif ($type::class === TNonEmptyString::class
            && $kept::class === TNumericString::class
        ) {
            $combination->value_types['string'] = $type;
        } elseif ($type::class === TNumericString::class
            && $kept::class === TNonEmptyString::class
        ) {
            // do nothing
        } elseif ($type::class === TNonEmptyString::class
            && $kept::class === TNonFalsyString::class
        ) {
            $combination->value_types['string'] = $type;
        } elseif ($type::class === TNonFalsyString::class
            && $kept::class === TNonEmptyString::class
        ) {
            // do nothing
        } elseif ((($type::class === TNumericString::class
                    && $kept::class === TNonFalsyString::class)
                || ($type::class === TNonFalsyString::class
                    && $kept::class === TNumericString::class))
        ) {
            // 'abc' isn't numeric, and '0' is numeric but falsy
            $combination->value_types['string'] = new TNonEmptyString();
        } elseif (($type::class === TNonEmptyString::class
                || $type::class === TNonFalsyString::class)
            && $kept::class === TNonEmptyLowercaseString::class
        ) {
            $combination->value_types['string'] = new TNonEmptyString();
        } elseif (($kept::class === TNonEmptyString::class
                || $kept::class === TNonFalsyString::class)
            && $type::class === TNonEmptyLowercaseString::class
        ) {
            $combination->value_types['string'] = new TNonEmptyString();
        } elseif ($type::class === TLowercaseString::class
            && $kept::class === TNonEmptyLowercaseString::class
        ) {
            $combination->value_types['string'] = $type;
        } elseif ($kept::class === TLowercaseString::class
            && $type::class === TNonEmptyLowercaseString::class
        ) {
            //no-change
        } elseif ($kept::class === TNonEmptyNonspecificLiteralString::class
            && $type instanceof TNonEmptyString
        ) {
            $combination->value_types['string'] = new TNonEmptyString();
        } elseif ($type::class === TNonEmptyNonspecificLiteralString::class
            && (
                $kept::class === TNonEmptyString::class
                || $kept instanceof TNonspecificLiteralString
            )
        ) {
            // do nothing
        } elseif ($type::class === TNonspecificLiteralString::class
            && $kept::class === TNonEmptyNonspecificLiteralString::class
        ) {
            $combination->value_types['string'] = $type;
        } else {
            // the refinements both types have, e.g. non-empty for a letter and a numeric-string
            $combination->value_types['string'] = $kept instanceof TString && $type instanceof TString
                ? self::combineRefinedStrings($kept, $type)
                : new TString();
        }
    }

    /**
     * The narrowest string type containing both types that its refinements can tell: the refinements both types
     * have, none for a type that has no refinements (a dependent or trait string)
     *
     * @psalm-pure
     */
    private static function combineRefinedStrings(TString $type_1, TString $type_2): TString
    {
        $refinements = StringRefinement::getImplied($type_1) & StringRefinement::getImplied($type_2);

        // a literal string type has no other refinement than being non-empty or non-falsy
        $refinements &= ($refinements & StringRefinement::LITERAL) !== 0
            ? StringRefinement::LITERAL | StringRefinement::NON_EMPTY | StringRefinement::NON_FALSY
            : ~StringRefinement::LITERAL;

        // the refinements shared by two string types always make a string type then
        $type = StringRefinement::getType($refinements);
        assert($type !== null);

        return $type;
    }

    /**
     * @psalm-pure
     */
    private static function isLiteralInDecimalIntString(TString $type, TLiteralString $literal): bool
    {
        return (ArrayAnalyzer::getLiteralArrayKeyInt($literal->value) !== false)
            === $type instanceof TDecimalIntString;
    }

    /**
     * @param array<string, TLiteralString> $literals
     * @return array<string, TLiteralString>
     * @psalm-pure
     */
    private static function removeLiteralsInDecimalIntString(TString $type, array $literals): array
    {
        foreach ($literals as $key => $literal) {
            if (self::isLiteralInDecimalIntString($type, $literal)) {
                unset($literals[$key]);
            }
        }

        return $literals;
    }

    /**
     * The narrowest string type containing both types, when one is a decimal-int-string or a non-decimal-int-string
     *
     * @psalm-pure
     */
    private static function combineDecimalIntString(TString $type_1, TString $type_2): TString
    {
        if (!$type_1 instanceof TDecimalIntString && !$type_1 instanceof TNonDecimalIntString) {
            [$type_1, $type_2] = [$type_2, $type_1];
        }

        if ($type_1::class === $type_2::class) {
            return $type_1;
        }

        if ($type_1 instanceof TNonDecimalIntString) {
            if (($type_2 instanceof TLiteralString && ArrayAnalyzer::getLiteralArrayKeyInt($type_2->value) === false)
                || $type_2 instanceof TClassString
                || $type_2 instanceof TTraitString
            ) {
                return $type_1;
            }

            return new TString();
        }

        // a decimal-int-string is a non-empty lowercase numeric string
        if ($type_2 instanceof TLiteralString) {
            if (ArrayAnalyzer::getLiteralArrayKeyInt($type_2->value) !== false) {
                return $type_1;
            }

            if (is_numeric($type_2->value)) {
                return new TNumericString();
            }

            if (strtolower($type_2->value) === $type_2->value) {
                return $type_2->value === '' ? new TLowercaseString() : new TNonEmptyLowercaseString();
            }

            return $type_2->value === '' ? new TString() : new TNonEmptyString();
        }

        if ($type_2::class === TNumericString::class
            || $type_2::class === TLowercaseString::class
            || $type_2::class === TNonEmptyLowercaseString::class
            || $type_2::class === TNonEmptyString::class
        ) {
            return $type_2;
        }

        if ($type_2 instanceof TNonEmptyString) {
            return new TNonEmptyString();
        }

        return new TString();
    }

    private static function scrapeIntProperties(
        string $type_key,
        Atomic $type,
        TypeCombination $combination,
        int $literal_limit,
    ): void {
        if (isset($combination->value_types['array-key'])) {
            return;
        }

        if ($type instanceof TLiteralInt) {
            $current_int_type = $combination->value_types['int'] ?? null;

            if ($combination->ints === null && $current_int_type instanceof TIntRange) {
                self::setIntRanges($combination, self::mergeIntRanges([
                    ...self::getIntRanges($combination, $current_int_type),
                    new TIntRange($type->value, $type->value),
                ]));

                return;
            }

            // a literal already combined adds nothing
            $is_below_limit = $combination->ints !== null
                && (isset($combination->ints[$type_key]) || count($combination->ints) < $literal_limit);
            if (!$is_below_limit && $combination->ints !== null) {
                Perf\Collector::cap('literals.combine.int');
            }

            $combination->ints[$type_key] = $type;

            if (!$is_below_limit) {
                $all_nonnegative = !array_any(
                    $combination->ints,
                    static fn($int): bool => $int->value < 0,
                );

                $combination->ints = null;

                if (!isset($combination->value_types['int'])) {
                    if ($all_nonnegative) {
                        // improvement: use min and max literals to bound
                        self::setIntRanges($combination, [new TIntRange(0, null)]);
                    } else {
                        $combination->value_types['int'] = new TNonspecificLiteralInt();
                    }
                }
            }
        } elseif ($type instanceof TIntMask || $type instanceof TIntMaskOf) {
            // unresolved: the ints it stands for aren't known yet, so it can't hold the other ints
            $combination->value_types[$type_key] = $type;
        } else {
            if ($type instanceof TNonspecificLiteralInt) {
                if ($combination->ints || !isset($combination->value_types['int'])) {
                    $combination->value_types['int'] = $type;
                } elseif (isset($combination->value_types['int'])
                    && $combination->value_types['int']::class
                    !== $type::class
                ) {
                    $combination->value_types['int'] = new TInt();
                }
            } elseif ($type instanceof TIntRange) {
                $old_type = $combination->value_types['int'] ?? null;

                if ($combination->ints) {
                    $ranges = [$type];
                    foreach ($combination->ints as $int) {
                        $ranges[] = new TIntRange($int->value, $int->value);
                    }
                    self::setIntRanges($combination, self::mergeIntRanges($ranges));
                } elseif ($old_type === null) {
                    self::setIntRanges($combination, [$type]);
                } elseif ($old_type instanceof TIntRange) {
                    self::setIntRanges($combination, self::mergeIntRanges([
                        ...self::getIntRanges($combination, $old_type),
                        $type,
                    ]));
                } else {
                    $combination->value_types['int'] = new TInt();
                }
            } else {
                $combination->value_types['int'] = $type;
            }

            $combination->ints = null;
        }
    }

    /**
     * @return non-empty-list<TIntRange>
     * @psalm-mutation-free
     */
    private static function getIntRanges(TypeCombination $combination, TIntRange $int_type): array
    {
        $ranges = $combination->int_ranges;

        if ($ranges !== []
            && $ranges[0]->min_bound === $int_type->min_bound
            && $ranges[count($ranges) - 1]->max_bound === $int_type->max_bound
        ) {
            return $ranges;
        }

        return [$int_type];
    }

    /**
     * @param non-empty-list<TIntRange> $ranges sorted, with gaps between them
     */
    private static function setIntRanges(TypeCombination $combination, array $ranges): void
    {
        if (count($ranges) > self::MAX_DISJOINT_INT_RANGES) {
            Perf\Collector::cap('int_ranges.disjoint');
            $ranges = self::closeSmallestIntRangeGaps($ranges);
        }

        if (count($ranges) === 1) {
            $combination->value_types['int'] = $ranges[0];
            $combination->int_ranges = [];

            return;
        }

        $combination->value_types['int'] = new TIntRange($ranges[0]->min_bound, $ranges[count($ranges) - 1]->max_bound);
        $combination->int_ranges = $ranges;
    }

    /**
     * Sorts ranges and merges those that overlap or touch
     *
     * @param non-empty-list<TIntRange> $ranges
     * @return non-empty-list<TIntRange>
     * @psalm-pure
     */
    private static function mergeIntRanges(array $ranges): array
    {
        usort(
            $ranges,
            static fn(TIntRange $a, TIntRange $b): int => $a->min_bound === null || $b->min_bound === null
                ? ($b->min_bound === null) <=> ($a->min_bound === null)
                : $a->min_bound <=> $b->min_bound,
        );

        $merged = [];
        $last = array_shift($ranges);

        foreach ($ranges as $range) {
            if ($last->max_bound !== null
                && $range->min_bound !== null
                && $range->min_bound > $last->max_bound
                && $range->min_bound - $last->max_bound !== 1
            ) {
                $merged[] = $last;
                $last = $range;

                continue;
            }

            $max_bound = TIntRange::getNewHighestBound($last->max_bound, $range->max_bound);

            if ($max_bound !== $last->max_bound || $range->dependent_list_key !== $last->dependent_list_key) {
                $last = new TIntRange(
                    $last->min_bound,
                    $max_bound,
                    false,
                    // the keys of a list merged with other ints are no keys of it, except 0: a write under it, even
                    // in an empty list, keeps a list
                    match (true) {
                        $last->min_bound === 0 && $max_bound === 0
                            => $last->dependent_list_key ?? $range->dependent_list_key,
                        $last->min_bound === 0 && $last->max_bound === 0 => $range->dependent_list_key,
                        $range->min_bound === 0 && $range->max_bound === 0,
                        $range->dependent_list_key === $last->dependent_list_key => $last->dependent_list_key,
                        default => null,
                    },
                );
            }
        }

        $merged[] = $last;

        return $merged;
    }

    /**
     * Merges the ranges across their smallest gaps until MAX_DISJOINT_INT_RANGES are left
     *
     * @param non-empty-list<TIntRange> $ranges sorted, with gaps between them
     * @return non-empty-list<TIntRange>
     * @psalm-pure
     */
    private static function closeSmallestIntRangeGaps(array $ranges): array
    {
        $gaps = [];
        for ($i = 1, $count = count($ranges); $i < $count; $i++) {
            // only the first range can start at min, and only the last can end at max
            $gaps[$i] = (int) $ranges[$i]->min_bound - (int) $ranges[$i - 1]->max_bound;
        }

        arsort($gaps);
        $kept_gaps = array_slice($gaps, 0, self::MAX_DISJOINT_INT_RANGES - 1, true);

        $closed = [];
        $start = $ranges[0];
        for ($i = 1; $i < $count; $i++) {
            if (isset($kept_gaps[$i])) {
                $closed[] = new TIntRange($start->min_bound, $ranges[$i - 1]->max_bound);
                $start = $ranges[$i];
            }
        }
        $closed[] = new TIntRange($start->min_bound, $ranges[$count - 1]->max_bound);

        return $closed;
    }

    /**
     * @param array<string, TLiteralString> $strings
     * @param array<string, TNamedObject|TObject> $class_string_types
     * @return array<string, bool>
     * @psalm-mutation-free
     */
    private static function getSharedTypes(array $strings, array $class_string_types, Codebase $codebase): array
    {
        /** @var array<string, bool>|null */
        $shared_classlikes = null;

        if ($strings) {
            foreach ($strings as $string_type) {
                $classlikes = self::getClassLikes($codebase, $string_type->value);

                if ($shared_classlikes === null) {
                    $shared_classlikes = $classlikes;
                } elseif ($shared_classlikes) {
                    $shared_classlikes = array_intersect_key($shared_classlikes, $classlikes);
                }
            }
        }

        if ($class_string_types) {
            foreach ($class_string_types as $value_type) {
                if ($value_type instanceof TNamedObject) {
                    $classlikes = self::getClassLikes($codebase, $value_type->value);

                    if ($shared_classlikes === null) {
                        $shared_classlikes = $classlikes;
                    } elseif ($shared_classlikes) {
                        $shared_classlikes = array_intersect_key($shared_classlikes, $classlikes);
                    }
                }
            }
        }

        return $shared_classlikes ?: [];
    }

    /**
     * @return array<string, true>
     * @psalm-mutation-free
     */
    private static function getClassLikes(Codebase $codebase, string $fq_classlike_name): array
    {
        if (!$codebase->classlike_storage_provider->has($fq_classlike_name)) {
            return [];
        }

        $class_storage = $codebase->classlike_storage_provider->get($fq_classlike_name);

        $classlikes = [];

        $classlikes[$fq_classlike_name] = true;

        foreach ($class_storage->parent_classes as $parent_class) {
            $classlikes[$parent_class] = true;
        }

        foreach ($class_storage->parent_interfaces as $parent_interface) {
            $classlikes[$parent_interface] = true;
        }

        foreach ($class_storage->class_implements as $interface) {
            $classlikes[$interface] = true;
        }

        return $classlikes;
    }

    /**
     * Adds a keyed array to those kept apart, as one shape with another where the two say the same as one.
     *
     * @param list<TKeyedArray> $shapes
     * @return list<TKeyedArray>|null null when there are too many to keep apart
     */
    private static function addDisjointShape(array $shapes, TKeyedArray $shape, ?Codebase $codebase): ?array
    {
        foreach ($shapes as $i => $existing_shape) {
            if (self::shapeHoldsShape($existing_shape, $shape, $codebase)) {
                return $shapes;
            }

            if (self::shapeHoldsShape($shape, $existing_shape, $codebase)) {
                unset($shapes[$i]);
                return self::addDisjointShape(array_values($shapes), $shape, $codebase);
            }

            $merged = self::mergeShapesDifferingInOneKey($existing_shape, $shape, $codebase);
            if ($merged !== null) {
                unset($shapes[$i]);
                return self::addDisjointShape(array_values($shapes), $merged, $codebase);
            }
        }

        $shapes[] = $shape;

        if (count($shapes) > Config::getInstance()->max_disjoint_shapes) {
            Perf\Collector::cap('shapes.disjoint');

            return null;
        }

        return $shapes;
    }

    /**
     * Keeps the shapes of a union that also holds the empty array apart, unless their combined shape is the union
     *
     * @param list<TKeyedArray> $shapes
     * @psalm-pure
     */
    private static function setDisjointShapesBesideEmpty(TKeyedArray $objectlike, array $shapes): TKeyedArray
    {
        foreach ($shapes as $shape) {
            // a shape that may be empty already holds the empty array
            if ($shape->getMinCount() === 0) {
                return $objectlike->setDisjointShapes($shapes);
            }
        }

        // a shape of one key is the union once that key is optional
        if (count($shapes) === 1 && count($shapes[0]->properties) === 1) {
            return $objectlike;
        }

        return $objectlike->setDisjointShapesBesideEmpty($shapes);
    }

    /**
     * Whether each shape kept apart in $type has all its keys, not only the shape of their combined properties.
     *
     * @psalm-pure
     */
    private static function allShapeKeysAlwaysDefined(TKeyedArray $type): bool
    {
        foreach ($type->getDisjointShapes() as $shape) {
            if (!$shape->allShapeKeysAlwaysDefined()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every array of the sealed shape $input is one of the sealed shape $container.
     */
    private static function shapeHoldsShape(TKeyedArray $container, TKeyedArray $input, ?Codebase $codebase): bool
    {
        // the keys of an array that isn't a list may be in another order
        if ($container->is_list && !$input->is_list) {
            return false;
        }

        if (($container->is_callable && !$input->is_callable)
            || ($container->is_non_empty && !$input->isNonEmpty())
        ) {
            return false;
        }

        // keys first: comparing the values costs much more
        foreach ($input->properties as $key => $input_property) {
            $container_property = $container->properties[$key] ?? null;
            if ($container_property === null
                || ($input_property->possibly_undefined && !$container_property->possibly_undefined)
            ) {
                return false;
            }
        }

        foreach ($container->properties as $key => $container_property) {
            if (!isset($input->properties[$key]) && !$container_property->possibly_undefined) {
                return false;
            }
        }

        foreach ($input->properties as $key => $input_property) {
            $container_property = $container->properties[$key];
            if ($input_property->getId() !== $container_property->getId()
                && !($codebase
                    ? self::propertyHoldsProperty($container_property, $input_property, $codebase)
                    : self::propertyHasTypesOfProperty($container_property, $input_property))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether $container holds $input without looking at classes: it has each of its types, the sealed shapes of $input
     * held by those of $container
     */
    private static function propertyHasTypesOfProperty(Union $container, Union $input): bool
    {
        if ($container->getRecursiveParts() !== null || $input->getRecursiveParts() !== null) {
            return $container->getId() === $input->getId();
        }

        $container_types = $container->getAtomicTypes();

        foreach ($input->getAtomicTypes() as $key => $input_type) {
            $container_type = $container_types[$key] ?? null;

            if ($container_type === null) {
                return false;
            }

            if ($container_type->getId() === $input_type->getId()) {
                continue;
            }

            if (!$container_type instanceof TKeyedArray
                || !$input_type instanceof TKeyedArray
                || $container_type->fallback_params !== null
                || $input_type->fallback_params !== null
            ) {
                return false;
            }

            foreach ($input_type->getDisjointShapes() as $input_shape) {
                foreach ($container_type->getDisjointShapes() as $container_shape) {
                    if (self::shapeHoldsShape($container_shape, $input_shape, null)) {
                        continue 2;
                    }
                }

                return false;
            }
        }

        return true;
    }

    /**
     * Whether every value of $input is one of $container. Shapes kept apart in $container hold only what one of them
     * holds, not all their combined properties do.
     */
    private static function propertyHoldsProperty(Union $container, Union $input, Codebase $codebase): bool
    {
        // comparing would read the types inside a recursive alias, which are not known yet
        if (TypeExpander::isUnfoldingAny()) {
            return array_all(
                $input->getRecursiveParts() ?? $input->getAtomicTypes(),
                static fn(Atomic $part): bool => array_any(
                    $container->getRecursiveParts() ?? $container->getAtomicTypes(),
                    static fn(Atomic $held): bool => $held->getId() === $part->getId(),
                ),
            );
        }

        return UnionTypeComparator::isContainedBy(
            $codebase,
            $input,
            $container,
            false,
            false,
            null,
            false,
            false,
        );
    }

    /**
     * Two sealed shapes that differ in one key hold together what one shape with both types under that key does.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function mergeShapesDifferingInOneKey(
        TKeyedArray $a,
        TKeyedArray $b,
        ?Codebase $codebase,
    ): ?TKeyedArray {
        /** @psalm-suppress LooseEqualityComparison null and [] both mean no class-string key, in any order */
        if ($a->is_list !== $b->is_list || $a->class_strings != $b->class_strings) {
            return null;
        }

        $differing_key = null;
        foreach ($a->properties + $b->properties as $key => $_) {
            $a_property = $a->properties[$key] ?? null;
            $b_property = $b->properties[$key] ?? null;
            if ($a_property !== null
                && $b_property !== null
                && $a_property->possibly_undefined === $b_property->possibly_undefined
                && $a_property->getId() === $b_property->getId()
            ) {
                continue;
            }
            if ($differing_key !== null) {
                return null;
            }
            $differing_key = $key;
        }

        if ($differing_key === null) {
            return $a;
        }

        $a_property = $a->properties[$differing_key] ?? null;
        $b_property = $b->properties[$differing_key] ?? null;
        $properties = $a->properties;
        if ($a_property !== null && $b_property !== null) {
            $properties[$differing_key] = Type::combineUnionTypes($a_property, $b_property, $codebase)
                ->setPossiblyUndefined($a_property->possibly_undefined || $b_property->possibly_undefined);
        } else {
            $properties[$differing_key] = ($a_property ?? $b_property ?? Type::getNever())
                ->setPossiblyUndefined(true);
        }

        $merged = $a->setProperties($properties);

        // a list that loses an item in the middle is no list, and no shape says that
        return $merged instanceof TKeyedArray && $merged->is_list === $a->is_list ? $merged : null;
    }

    /**
     * A non-empty list and another shape each hold some key, but none that both hold, and the result is still never
     * empty: no shape says that, so a generic non-empty array does. Only when every entry is already covered by the
     * generic key and value types, otherwise the key and value association would be lost. Shapes without a list keep
     * their optional keys.
     */
    private static function getFilledArrayOfOptionalEntries(
        TypeCombination $combination,
        ?Union $fallback_key_type,
        ?Union $fallback_value_type,
        bool $from_docblock,
    ): ?Atomic {
        if (!$combination->array_always_filled
            || !$combination->objectlike_some_list
            || $fallback_key_type === null
            || $fallback_value_type === null
        ) {
            return null;
        }

        $key_type = $fallback_key_type;
        $value_type = $fallback_value_type;
        foreach ($combination->objectlike_entries as $property_name => $property_type) {
            if (!$property_type->possibly_undefined) {
                return null;
            }

            $entry_key_type = new Union([
                is_int($property_name)
                    ? new TLiteralInt($property_name, $from_docblock)
                    : Type::getAtomicStringFromLiteral($property_name, $from_docblock),
            ]);
            $entry_value_type = $property_type->setPossiblyUndefined(false);

            // an entry that the generic type does not already cover would lose its key and value association
            if (Type::combineUnionTypes($key_type, $entry_key_type)->getId() !== $key_type->getId()
                || Type::combineUnionTypes($value_type, $entry_value_type)->getId() !== $value_type->getId()
            ) {
                return null;
            }
        }

        return $combination->all_arrays_lists
            ? Type::getNonEmptyListAtomic($value_type, $from_docblock)
            : new TNonEmptyArray([$key_type, $value_type], null, null, 'non-empty-array', $from_docblock);
    }

    /**
     * @return list<Atomic>
     */
    private static function handleKeyedArrayEntries(
        TypeCombination $combination,
        bool $overwrite_empty_array,
        bool $from_docblock,
    ): array {
        $new_types = [];

        if ($combination->array_type_params
            && $combination->array_type_params[0]->allStringLiterals()
            && $combination->array_always_filled
        ) {
            $array_value_type = $combination->array_type_params[1];

            $literal_keys = [];
            foreach ($combination->array_type_params[0]->getLiteralStrings() as $literal_key_type) {
                $key = $literal_key_type->value;
                $literal_keys[$key] = true;
                // a key is a class-string only when each array has it as one
                $combination->objectlike_class_string_keys[$key]
                    = ($combination->objectlike_class_string_keys[$key] ?? true)
                        && $literal_key_type instanceof TLiteralClassString;
            }

            // the array holds a key of its own for sure only when it has a single one
            $array_may_lack_each_key = count($literal_keys) > 1;

            // the array holds no key outside its key type: the other keys of the shapes may be missing
            foreach ($combination->objectlike_entries as $key => $objectlike_entry) {
                if (!isset($literal_keys[$key])) {
                    $combination->objectlike_entries[$key] = $objectlike_entry->setPossiblyUndefined(true);
                }
            }

            foreach ($literal_keys as $key => $_) {
                $objectlike_entry = $combination->objectlike_entries[$key] ?? null;
                // a shape that lists no such key may still hold it in its fallback
                if ($objectlike_entry === null && $combination->fallbackKeyContains($key)) {
                    $objectlike_entry = $combination->objectlike_value_type->setPossiblyUndefined(true);
                }

                $combination->objectlike_entries[$key] = $objectlike_entry !== null
                    ? Type::combineUnionTypes($objectlike_entry, $array_value_type)
                        ->setPossiblyUndefined($objectlike_entry->possibly_undefined || $array_may_lack_each_key)
                    : $array_value_type->setPossiblyUndefined(true);
            }

            $combination->array_type_params = [];
            $combination->objectlike_sealed = false;
        }

        if (!$combination->array_type_params || $combination->array_type_params[1]->isNever()) {
            if (!$overwrite_empty_array
                && $combination->array_type_params
            ) {
                foreach ($combination->objectlike_entries as &$objectlike_entry) {
                    $objectlike_entry = $objectlike_entry->setPossiblyUndefined(true);
                }
                unset($objectlike_entry);
            }

            if ($combination->objectlike_value_type
                && $combination->objectlike_same_fallback_key
                && !$combination->array_type_params
                && !$combination->all_arrays_lists
                && !$combination->all_arrays_callable
            ) {
                // a key that every array lacking it may hold in its fallback, with the fallback's type, is the fallback
                $fallback_value_type = $combination->objectlike_value_type;
                foreach ($combination->objectlike_missing_keys as $k => $only_unsealed_lack_it) {
                    $objectlike_entry = $combination->objectlike_entries[$k];
                    if ($only_unsealed_lack_it
                        && $objectlike_entry->possibly_undefined
                        && $combination->fallbackKeyAlwaysContains($k)
                        && ($objectlike_entry->hasMixed()
                            ? $fallback_value_type->hasMixed()
                            : $objectlike_entry->getId() === $fallback_value_type->getId())
                    ) {
                        unset(
                            $combination->objectlike_entries[$k],
                            $combination->objectlike_class_string_keys[$k],
                        );
                    }
                }
            }

            if ($combination->objectlike_entries) {
                $fallback_key_type = null;
                if ($combination->objectlike_key_type) {
                    $fallback_key_type = $combination->objectlike_key_type;
                } elseif ($combination->array_type_params
                    && $combination->array_type_params[0]->isArrayKey()
                ) {
                    $fallback_key_type = $combination->array_type_params[0];
                }

                $fallback_value_type = null;
                if ($combination->objectlike_value_type) {
                    $fallback_value_type = $combination->objectlike_value_type;
                } elseif ($combination->array_type_params
                    && $combination->array_type_params[1]->isMixed()
                ) {
                    $fallback_value_type = $combination->array_type_params[1];
                }

                $sealed = $combination->objectlike_sealed;

                $filled_array = !$sealed && !$combination->all_arrays_callable
                    ? self::getFilledArrayOfOptionalEntries(
                        $combination,
                        $fallback_key_type,
                        $fallback_value_type,
                        $from_docblock,
                    )
                    : null;

                if ($filled_array !== null) {
                    $objectlike = $filled_array;
                } elseif ($combination->all_arrays_callable) {
                    $objectlike = TKeyedArray::makeCallable(
                        $combination->objectlike_entries,
                        null,
                        (bool)$combination->all_arrays_lists,
                        $from_docblock,
                    );
                } else {
                    $objectlike = TKeyedArray::make(
                        $combination->objectlike_entries,
                        array_filter($combination->objectlike_class_string_keys),
                        $sealed || $fallback_key_type === null || $fallback_value_type === null
                            ? null
                            : [$fallback_key_type, $fallback_value_type],
                        (bool)$combination->all_arrays_lists,
                        $from_docblock,
                    );
                }

                if ($objectlike instanceof TKeyedArray
                    && $combination->objectlike_shapes !== null
                    && !$combination->all_arrays_callable
                ) {
                    if (!$combination->array_type_params || $overwrite_empty_array) {
                        $objectlike = $objectlike->setDisjointShapes($combination->objectlike_shapes);
                    } elseif ($combination->array_type_params[0]->isNever()) {
                        $objectlike = self::setDisjointShapesBesideEmpty($objectlike, $combination->objectlike_shapes);
                    }
                }

                if ($objectlike instanceof TKeyedArray && $combination->array_always_filled) {
                    $objectlike = $objectlike->setNonEmpty();
                }

                $new_types[] = $objectlike;
            } else {
                $key_type = $combination->objectlike_key_type ?? Type::getArrayKey();
                $value_type = $combination->objectlike_value_type ?? Type::getMixed();
                if ($combination->array_always_filled) {
                    $array_type = new TNonEmptyArray([$key_type, $value_type]);
                } else {
                    $array_type = new TArray([$key_type, $value_type]);
                }

                $new_types[] = $array_type->setFromDocblock($from_docblock);
            }

            // if we're merging an empty array with an object-like, clobber empty array
            $combination->array_type_params = [];
        }

        return $new_types;
    }

    /**
     * @param  array{Union, Union}  $generic_type_params
     */
    private static function getArrayTypeFromGenericParams(
        ?Codebase $codebase,
        TypeCombination $combination,
        bool $overwrite_empty_array,
        bool $overwrite_array_values,
        bool $allow_mixed_union,
        array $generic_type_params,
        bool $from_docblock,
    ): Atomic {
        if ($combination->objectlike_entries) {
            $objectlike_generic_type = null;
            // a write that leaves the values of the other keys as they are keeps an empty array among them
            $overwrite_values = $overwrite_empty_array && $overwrite_array_values;

            $objectlike_keys = [];
            $class_string_keys = array_filter($combination->objectlike_class_string_keys);
            // the values of the entries are lost in a mixed value type
            $value_is_mixed = $generic_type_params[1]->isMixed();

            foreach ($combination->objectlike_entries as $property_name => $property_type) {
                if (!$value_is_mixed) {
                    $objectlike_generic_type = Type::combineUnionTypes(
                        $property_type,
                        $objectlike_generic_type,
                        $codebase,
                        $overwrite_values,
                        true,
                        self::LITERAL_LIMIT,
                        false,
                    );
                }

                if (is_int($property_name)) {
                    $objectlike_keys[$property_name] = new TLiteralInt($property_name, $from_docblock);
                } elseif (isset($class_string_keys[$property_name])) {
                    $objectlike_keys[$property_name] = new TLiteralClassString($property_name, false, $from_docblock);
                } else {
                    $objectlike_keys[$property_name] = Type::getAtomicStringFromLiteral($property_name, $from_docblock);
                }
            }

            if ($combination->objectlike_value_type && !$value_is_mixed) {
                $objectlike_generic_type = Type::combineUnionTypes(
                    $combination->objectlike_value_type,
                    $objectlike_generic_type,
                    $codebase,
                    $overwrite_values,
                    true,
                    self::LITERAL_LIMIT,
                    false,
                );
            }

            $objectlike_key_type = new Union(array_values($objectlike_keys));

            $objectlike_key_type = Type::combineUnionTypes(
                $combination->objectlike_key_type,
                $objectlike_key_type,
                $codebase,
                $overwrite_empty_array,
            );

            $generic_type_params[0] = Type::combineUnionTypes(
                $generic_type_params[0],
                $objectlike_key_type,
                $codebase,
                $overwrite_empty_array,
                $allow_mixed_union,
            );

            if (!$value_is_mixed) {
                $generic_type_params[1] = Type::combineUnionTypes(
                    $generic_type_params[1],
                    $objectlike_generic_type,
                    $codebase,
                    false,
                    $allow_mixed_union,
                );
            }
        }

        if ($combination->all_arrays_callable) {
            $array_type = TKeyedArray::makeCallable($generic_type_params);
        } elseif ($combination->array_always_filled
            || ($combination->array_sometimes_filled && $overwrite_empty_array)
            || ($combination->objectlike_entries
                && $combination->objectlike_sealed
                && ($combination->array_min_counts[0] ?? false) !== true
                && $overwrite_empty_array)
        ) {
            if ($combination->all_arrays_lists) {
                if ($combination->objectlike_entries
                    && $combination->objectlike_sealed
                    && isset($combination->array_type_params[1])
                ) {
                    $array_type = TKeyedArray::make(
                        [$generic_type_params[1]],
                        null,
                        [Type::getInt(), $combination->array_type_params[1]],
                        true,
                    );
                } elseif ($combination->array_counts && count($combination->array_counts) === 1) {
                    $cnt = array_keys($combination->array_counts)[0];
                    $properties = [];
                    for ($x = 0; $x < $cnt; $x++) {
                        $properties []= $generic_type_params[1];
                    }
                    assert($properties !== []);
                    $array_type = TKeyedArray::make(
                        $properties,
                        null,
                        null,
                        true,
                    );
                } else {
                    $cnt = $combination->array_min_counts
                        ? min(array_keys($combination->array_min_counts))
                        : 0;
                    $properties = [];
                    for ($x = 0; $x < $cnt; $x++) {
                        $properties []= $generic_type_params[1];
                    }
                    if (!$properties) {
                        $properties []= $generic_type_params[1]->setPossiblyUndefined(true);
                    }
                    $array_type = TKeyedArray::make(
                        $properties,
                        null,
                        [Type::getListKey(), $generic_type_params[1]],
                        true,
                    );
                }
            } else {
                /** @psalm-suppress ArgumentTypeCoercion */
                $array_type = new TNonEmptyArray(
                    $generic_type_params,
                    null,
                    $combination->array_min_counts
                        ? min(array_keys($combination->array_min_counts))
                        : null,
                );
            }
        } else {
            if ($combination->all_arrays_class_string_maps
                && $combination->class_string_map_value_param
                && count($combination->class_string_map_as_types) === 1
                && count($combination->class_string_map_names) === 1
            ) {
                $array_type = new TClassStringMap(
                    array_keys($combination->class_string_map_names)[0],
                    array_values($combination->class_string_map_as_types)[0],
                    $combination->class_string_map_value_param,
                );
            } elseif ($combination->all_arrays_lists) {
                $array_type = Type::getListAtomic($generic_type_params[1]);
            } else {
                $array_type = new TArray($generic_type_params);
            }
        }

        return $array_type->setFromDocblock($from_docblock);
    }
}
