<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Closure;
use Psalm\Internal\Type\Comparator\IntegerRangeComparator;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonFalsyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\Union;

use function array_any;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_reverse;
use function array_values;
use function count;
use function in_array;
use function max;
use function min;
use function str_contains;

use const PHP_INT_MAX;

/**
 * Widens the types that each pass over the body of a loop makes grow, and that the passes would never settle
 *
 * @internal
 */
final class LoopTypeWidener
{
    private const MAX_FLAG_SETS = 128;

    /**
     * The variables whose int range at the end of an iteration, or that of an array value they hold, goes past the
     * ints it started it with, with that side moved to the next of the bounds, or unbounded
     *
     * @param array<string, Union> $vars_at_start
     * @param array<string, Union> $vars_at_end
     * @param ?list<int> $bounds sorted
     * @return array<string, Union>
     */
    public static function getWidenedIntRanges(
        array $vars_at_start,
        array $vars_at_end,
        ?array $bounds,
        TypeVariableTracker $type_variable_tracker,
    ): array {
        $widened_var_types = [];

        foreach ($vars_at_end as $var_id => $end_type) {
            if (!isset($vars_at_start[$var_id])) {
                continue;
            }

            $widened_type = self::widenIntRanges(
                $vars_at_start[$var_id],
                $end_type,
                $bounds,
                $type_variable_tracker,
            );

            if ($widened_type !== $end_type) {
                $widened_var_types[$var_id] = $widened_type;
            }
        }

        return $widened_var_types;
    }

    /**
     * The variables with a literal string at the end of an iteration that they didn't start it with, or an array value
     * that has one, with their literals widened to any literal string, a non-empty one if none is empty
     *
     * @param array<string, Union> $vars_at_start
     * @param array<string, Union> $vars_at_end
     * @return array<string, Union>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getWidenedStrings(array $vars_at_start, array $vars_at_end, bool $only_extended): array
    {
        $widened_var_types = [];

        foreach ($vars_at_end as $var_id => $end_type) {
            if (!isset($vars_at_start[$var_id])) {
                continue;
            }

            $widened_type = self::widenGrowingStrings($vars_at_start[$var_id], $end_type, $only_extended);

            if ($widened_type !== $end_type) {
                $widened_var_types[$var_id] = $widened_type;
            }
        }

        return $widened_var_types;
    }

    /**
     * @param bool $only_extended whether a literal must contain one of the start to be a growing one, rather than one
     *                            of a finite set (`$token["state"] = "end"`)
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function widenGrowingStrings(
        Union $start_type,
        Union $end_type,
        bool $only_extended,
        ?Union $start_items = null,
    ): Union {
        // what is below a recursive alias is written in it: no pass makes it grow
        if ($start_type->getRecursiveParts() !== null || $end_type->getRecursiveParts() !== null) {
            return $end_type;
        }

        $items = self::getListItems($start_type);
        $end_type = self::widenArrayValues(
            $start_type,
            $end_type,
            static fn(Union $start_value, Union $end_value): Union
                => self::widenGrowingStrings($start_value, $end_value, true, $items),
        );

        $start_values = [];

        foreach ($start_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TLiteralString) {
                $start_values[] = $atomic->value;
            }
        }

        if ($start_values === []) {
            return $end_type;
        }

        $grows = false;
        $end_values = [];
        $non_empty_start_values = array_filter($start_values, static fn(string $value): bool => $value !== '');
        // otherwise, what is left after an iteration
        $non_empty = !$only_extended || !in_array('', $start_values, true);
        $types = [];

        foreach ($end_type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TLiteralString) {
                $types[] = $atomic;

                continue;
            }

            $end_values[] = $atomic->value;
            $non_empty = $non_empty && $atomic->value !== '';

            $grows = $grows || (!in_array($atomic->value, $start_values, true)
                && !isset($start_items?->getAtomicTypes()[$atomic->getKey()])
                && (!$only_extended
                    || $non_empty_start_values === []
                    || array_any(
                        $non_empty_start_values,
                        static fn(string $value): bool => str_contains($atomic->value, $value),
                    )));
        }

        if (!$grows) {
            return $end_type;
        }

        $types[] = match (true) {
            !$non_empty => new TNonspecificLiteralString(),
            in_array('0', $only_extended ? [...$start_values, ...$end_values] : $end_values, true)
                => new TNonEmptyNonspecificLiteralString(),
            default => new TNonFalsyNonspecificLiteralString(),
        };

        return $end_type->setTypes($types);
    }

    /**
     * A list each pass makes longer (`$l = array_merge($l, [3, 4])`) would be longer still on the iterations not
     * analysed, and the passes stop before the union of its lengths gets too long to keep them apart: the elements
     * past those all its lists have are widened to any number of them.
     *
     * @param array<string, Union> $vars_at_start
     * @param array<string, Union> $vars_at_end
     * @param array<string, Union> $widened_var_types
     * @return array<string, Union>
     * @psalm-capabilities read-props|write-this-props
     */
    public static function getWidenedLists(
        array $vars_at_start,
        array $vars_at_end,
        array $widened_var_types,
    ): array {
        foreach ($vars_at_end as $var_id => $end_type) {
            if (!isset($vars_at_start[$var_id])) {
                continue;
            }

            $type = $widened_var_types[$var_id] ?? $end_type;
            $widened_type = self::widenGrowingLists($vars_at_start[$var_id], $type);

            if ($widened_type !== $type) {
                $widened_var_types[$var_id] = $widened_type;
            }
        }

        return $widened_var_types;
    }

    /**
     * @psalm-capabilities read-props|write-this-props
     */
    private static function widenGrowingLists(Union $start_type, Union $end_type): Union
    {
        $longest_start_list = null;

        foreach ($start_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray && $atomic->is_list) {
                if (!$atomic->isSealed()) {
                    return $end_type;
                }

                $longest_start_list = max($longest_start_list ?? 0, count($atomic->properties));
            } elseif ($atomic instanceof TArray && $atomic->isEmptyArray()) {
                $longest_start_list ??= 0;
            }
        }

        if ($longest_start_list === null) {
            return $end_type;
        }

        $lists = [];
        $other_types = [];
        $grows = false;

        foreach ($end_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray && $atomic->is_list && !$atomic->is_callable) {
                $lists[] = $atomic;
                $grows = $grows || ($atomic->isSealed() && count($atomic->properties) > $longest_start_list);
            } elseif ($atomic instanceof TArray && $atomic->isEmptyArray()) {
                $lists[] = null;
            } else {
                $other_types[] = $atomic;
            }
        }

        if (!$grows) {
            return $end_type;
        }

        $kept_count = PHP_INT_MAX;

        foreach ($lists as $list) {
            $kept_count = min($kept_count, $list === null ? 0 : $list->getMinCount());
        }

        $kept_properties = [];
        $widened_value = null;

        foreach ($lists as $list) {
            if ($list === null) {
                continue;
            }

            foreach ($list->properties as $offset => $value) {
                if ($offset < $kept_count) {
                    $kept_properties[$offset] = Type::combineUnionTypes($kept_properties[$offset] ?? null, $value);
                } else {
                    $widened_value = Type::combineUnionTypes(
                        $widened_value,
                        $value->setPossiblyUndefined(false, false),
                    );
                }
            }

            if ($list->fallback_params !== null) {
                $widened_value = Type::combineUnionTypes($widened_value, $list->fallback_params[1]);
            }
        }

        if ($widened_value === null) {
            return $end_type;
        }

        $other_types[] = $kept_properties === []
            ? Type::getListAtomic($widened_value)
            : TKeyedArray::make($kept_properties, null, [Type::getListKey(), $widened_value], true);

        return $end_type->setTypes($other_types);
    }

    /**
     * What the arrays of the type hold, null without one
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getArrayItems(Union $type): ?Union
    {
        $items = null;

        foreach (self::getArrayValues($type) as $value) {
            $items = Type::combineUnionTypes($items, $value->setPossiblyUndefined(false, false));
        }

        return $items;
    }

    /**
     * What the lists of the type hold: a literal that only moves to another item (`$l = ['a', ...$l]`) is not a new one
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getListItems(Union $type): ?Union
    {
        return array_any(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof TKeyedArray && !$atomic->is_list,
        ) ? null : self::getArrayItems($type);
    }

    /**
     * Whether the type is made of shapes kept apart, at any level
     *
     * @psalm-capabilities read-props|write-this-props
     */
    public static function hasDisjointShapes(Union $type): bool
    {
        return array_any(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof TKeyedArray && $atomic->hasDisjointMembers(),
        ) || array_any(
            $type instanceof RecursiveUnion ? [] : self::getArrayValues($type),
            self::hasDisjointShapes(...),
        );
    }

    /**
     * Any value instead of the literals the variable did not start with
     */
    public static function widenNewLiterals(Union $start_type, Union $end_type): Union
    {
        $start_items = self::getListItems($start_type);
        $end_type = self::widenArrayValues(
            $start_type,
            $end_type,
            static fn(Union $start_value, Union $end_value): Union => self::widenNewLiterals(
                Type::combineUnionTypes($start_value, $start_items),
                $end_value,
            ),
        );
        $types = [];
        $has_new_literals = false;

        foreach ($end_type->getAtomicTypes() as $key => $atomic) {
            $is_new = !isset($start_type->getAtomicTypes()[$key]);
            $types[] = match (true) {
                $is_new && $atomic instanceof TLiteralInt => new TInt(),
                $is_new && $atomic instanceof TLiteralString => $atomic->value !== ''
                    ? new TNonEmptyNonspecificLiteralString()
                    : new TNonspecificLiteralString(),
                default => $atomic,
            };
            $has_new_literals = $has_new_literals || ($is_new
                && ($atomic instanceof TLiteralInt || $atomic instanceof TLiteralString));
        }

        return $has_new_literals
            ? $end_type->setTypes(Type::combineUnionTypes(new Union($types), null)->getAtomicTypes())
            : $end_type;
    }

    /**
     * What a loop that only adds to a variable leaves in it: any number of what one iteration adds
     *
     * @param array<int, true> $pushed_levels the levels at which it is pushed to, 1 for the variable itself
     * @param bool $is_settled whether another iteration leaves nothing else in the shapes kept apart
     */
    public static function getTypeAddedTo(
        Union $start_type,
        Union $end_type,
        array $pushed_levels,
        bool $is_settled,
        TypeVariableTracker $type_variable_tracker,
    ): Union {
        if ($end_type->hasArray()) {
            return self::widenPushedLists($end_type, $pushed_levels, 1, $is_settled, $start_type);
        }

        $start_int = $start_type->isSingleAtomic() ? $start_type->getSingleAtomic() : null;
        $end_range = $end_type->isSingleAtomic() ? $end_type->getSingleAtomic() : null;

        if ($start_int instanceof TInt && $end_range instanceof TIntRange) {
            $start_range = TIntRange::convertToIntRange($start_int);

            // the next iterations go on from there the same way
            if ($start_range->min_bound !== null && $end_range->min_bound !== null
                && $end_range->min_bound >= $start_range->min_bound
            ) {
                return $end_type->setTypes([new TIntRange($end_range->min_bound, null)]);
            }

            if ($start_range->max_bound !== null && $end_range->max_bound !== null
                && $end_range->max_bound <= $start_range->max_bound
            ) {
                return $end_type->setTypes([new TIntRange(null, $end_range->max_bound)]);
            }
        }

        $start = ['' => $start_type];
        $end = ['' => $end_type];

        return self::getWidenedIntRanges($start, $end, null, $type_variable_tracker)['']
            ?? self::getWidenedStrings($start, $end, false)['']
            ?? ($end_type->allIntLiterals() && !$end_type->equals($start_type)
                ? self::getTypeOfFlags($start_type, $end_type)
                : self::widenNewStrings($start_type, $end_type));
    }

    /**
     * The strings the next iterations add to when the variable started as none (`$a = 5; while ($b) { $a .= 'x'; }`)
     */
    private static function widenNewStrings(Union $start_type, Union $end_type): Union
    {
        return $start_type->hasString() || !$end_type->hasLiteralString()
            ? $end_type
            : self::widenNewLiterals($start_type, $end_type);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function widenFlags(Union $start_type, Union $end_type): Union
    {
        $end_type = self::widenArrayValues($start_type, $end_type, self::widenFlags(...));

        return $start_type->allIntLiterals() && $end_type->allIntLiterals()
            && array_diff_key($end_type->getAtomicTypes(), $start_type->getAtomicTypes()) !== []
            ? self::getTypeOfFlags($start_type, $end_type)
            : $end_type;
    }

    /**
     * What any number of iterations changing flags may leave (`$flags |= 1`, `$flags ^= 5`): any set of their bits
     *
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getTypeOfFlags(Union $start_type, Union $end_type): Union
    {
        if (!$start_type->allIntLiterals()) {
            return $end_type->setTypes([new TInt()]);
        }

        $all_bits = 0;
        $sets_held = [];

        foreach ([...$start_type->getLiteralInts(), ...$end_type->getLiteralInts()] as $int) {
            $all_bits |= $int->value;
            $sets_held[$int->value] = true;
        }

        $bits = [];

        for ($bit = 1; $bit > 0 && $bit <= $all_bits; $bit <<= 1) {
            if (($all_bits & $bit) !== 0) {
                $bits[] = $bit;
            }
        }

        // an int mask holds all of them already
        if ($all_bits >= 0 && count($sets_held) === 2 ** count($bits)) {
            return Type::combineUnionTypes($end_type, $start_type);
        }

        $sets = $all_bits >= 0 && $bits !== []
            ? TypeParser::getComputedIntsFromMask($bits, max_sets: self::MAX_FLAG_SETS)
            : null;

        return $end_type->setTypes($sets ?? [new TInt()]);
    }

    /**
     * @param array<int, true> $pushed_levels
     */
    private static function widenPushedLists(
        Union $type,
        array $pushed_levels,
        int $level,
        bool $is_settled,
        ?Union $start_type = null,
    ): Union {
        $types = [];
        $has_deeper_levels = $pushed_levels !== [] && max(array_keys($pushed_levels)) > $level;

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                $properties = $atomic->properties;
                $fallback_params = $atomic->fallback_params;

                if ($has_deeper_levels) {
                    $properties = array_map(
                        static fn(Union $value): Union
                            => self::widenPushedLists($value, $pushed_levels, $level + 1, $is_settled),
                        $properties,
                    );

                    if ($fallback_params !== null) {
                        $fallback_params[1] = self::widenPushedLists(
                            $fallback_params[1],
                            $pushed_levels,
                            $level + 1,
                            $is_settled,
                        );
                    }
                }

                if ($atomic->is_list && !$atomic->is_callable && isset($pushed_levels[$level])) {
                    $value = $fallback_params[1] ?? null;
                    $start_list = $start_type?->isSingleAtomic() === true ? $start_type->getSingleAtomic() : null;
                    $start_items = $start_list instanceof TKeyedArray && $start_list->is_list
                        ? array_filter(
                            $start_list->properties,
                            static fn(Union $property): bool
                                => !$property->possibly_undefined,
                        )
                        : [];

                    foreach (array_diff_key($properties, $start_items) as $property) {
                        $value = Type::combineUnionTypes($value, $property->setPossiblyUndefined(false, false));
                    }

                    $kept_items = array_intersect_key($properties, $start_items);
                    // the items before those pushed stay known
                    $atomic = match (true) {
                        $value === null => $atomic,
                        $kept_items !== [] && !$atomic->hasDisjointMembers() => TKeyedArray::make(
                            $kept_items,
                            null,
                            [Type::getListKey(), $value],
                            true,
                        ),
                        $atomic->isNonEmpty() => Type::getNonEmptyListAtomic($value),
                        default => Type::getListAtomic($value),
                    };
                } elseif ($has_deeper_levels || (!$is_settled && $atomic->hasDisjointMembers())) {
                    $widened_atomic = TKeyedArray::make(
                        $properties,
                        $atomic->class_strings,
                        $fallback_params,
                        $atomic->is_list,
                    );
                    // another iteration may add what this one did not when the loop has not settled: the shapes are
                    // no longer disjoint
                    $atomic = $is_settled
                        ? self::keepShapesApart(
                            $atomic,
                            $widened_atomic,
                            static fn(Union $shape): Union
                                => self::widenPushedLists($shape, $pushed_levels, $level, $is_settled),
                        )
                        : $widened_atomic;
                }
            } elseif ($atomic instanceof TArray && $has_deeper_levels) {
                $atomic = $atomic->setTypeParams([
                    $atomic->type_params[0],
                    self::widenPushedLists($atomic->type_params[1], $pushed_levels, $level + 1, $is_settled),
                ]);
            }

            $types[] = $atomic;
        }

        return $type->setTypes($types);
    }

    /**
     * A value each pass nests once more (`$node = ['next' => $node]`) would be nested deeper still on the iterations
     * not analysed: below the depth it started with, the keys it nests under can hold any array.
     *
     * @param array<string, Union> $vars_at_start
     * @param array<string, Union> $vars_at_end
     * @param array<string, Union> $widened_var_types
     * @return array<string, Union>
     * @psalm-capabilities read-props|write-this-props
     */
    public static function getWidenedNestedArrays(
        array $vars_at_start,
        array $vars_at_end,
        array $widened_var_types,
    ): array {
        foreach ($vars_at_end as $var_id => $end_type) {
            if (!isset($vars_at_start[$var_id])) {
                continue;
            }

            $type = $widened_var_types[$var_id] ?? $end_type;
            $start_depth = self::getArrayDepth($vars_at_start[$var_id]);

            // an empty array the end holds may be any other one
            if ($start_depth === null || $vars_at_start[$var_id]->isEmptyArray()) {
                continue;
            }

            $end_depth = self::getArrayDepth($type);

            if ($end_depth === null || $end_depth <= $start_depth) {
                continue;
            }

            $growing_keys = self::getNestingKeys($vars_at_start[$var_id], $vars_at_start[$var_id], $type, []);

            if ($growing_keys === []) {
                continue;
            }

            $widened_type = self::widenArraysBelow(
                $type,
                self::getArrayDepth($vars_at_start[$var_id], $growing_keys) ?? 0,
                $growing_keys,
                [],
            );

            if (!$widened_type->equals($type)) {
                $widened_var_types[$var_id] = $widened_type;
            }
        }

        return $widened_var_types;
    }

    /**
     * null if the type holds arrays of any depth (`array<array-key, mixed>`)
     *
     * @param array<string, true>|null $keys only the arrays under these keys; a shape holding none is no level
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getArrayDepth(Union $type, ?array $keys = null): ?int
    {
        // each read of a recursive alias unfolds it once more
        if ($type->getRecursiveParts() !== null) {
            return null;
        }

        $values = self::getArrayValues($type);
        $depth = $values === [] ? 0 : 1;

        if ($keys !== null) {
            $values = array_intersect_key($values, $keys);

            if ($values === []
                && !array_any($type->getAtomicTypes(), static fn(Atomic $atomic): bool => $atomic instanceof TArray)
            ) {
                $depth = 0;
            }
        }

        foreach ($values as $value) {
            if ($value->isMixed()) {
                return null;
            }

            $inner_depth = self::getArrayDepth($value, $keys);

            if ($inner_depth === null) {
                return null;
            }

            $depth = max($depth, $inner_depth + 1);
        }

        return $depth;
    }

    /**
     * The values of the arrays of the type, by key: `k` and the key of a shape, `*` for the other keys
     *
     * @return array<string, Union>
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getArrayValues(Union $type): array
    {
        $values = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                foreach ($atomic->properties as $key => $value) {
                    $values['k' . $key] = Type::combineUnionTypes($values['k' . $key] ?? null, $value);
                }

                if ($atomic->fallback_params !== null) {
                    $values['*'] = Type::combineUnionTypes($values['*'] ?? null, $atomic->fallback_params[1]);
                }
            } elseif ($atomic instanceof TArray) {
                $values['*'] = Type::combineUnionTypes($values['*'] ?? null, $atomic->type_params[1]);
            }
        }

        return $values;
    }

    /**
     * The keys under which the type at the end of a pass holds again, at the same place or deeper, an array it held
     * at the start (`['next' => $node]`), with the keys leading to that place
     *
     * @param array<string, true> $path_keys
     * @return array<string, true>
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getNestingKeys(Union $whole_start, Union $start, Union $end, array $path_keys): array
    {
        $start_values = self::getArrayValues($start);

        if ($start_values === []) {
            return [];
        }

        $nesting_keys = [];

        foreach (self::getArrayValues($end) as $key => $end_value) {
            if (self::holdsAll($end_value, $start) || self::holdsAll($end_value, $whole_start)) {
                $nesting_keys += $path_keys + [$key => true];
            }

            if (isset($start_values[$key])) {
                $nesting_keys += self::getNestingKeys(
                    $whole_start,
                    $start_values[$key],
                    $end_value,
                    $path_keys + [$key => true],
                );
            }
        }

        return $nesting_keys;
    }

    /**
     * @psalm-pure
     */
    private static function holdsAll(Union $type, Union $held): bool
    {
        $ids = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            $ids[$atomic->getId()] = true;
        }

        foreach ($held->getAtomicTypes() as $atomic) {
            if (!isset($ids[$atomic->getId()])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, true> $growing_keys
     * @param list<TKeyedArray> $upper_shapes the shapes the value nests in
     * @psalm-capabilities read-props|write-this-props
     */
    private static function widenArraysBelow(Union $type, int $depth, array $growing_keys, array $upper_shapes): Union
    {
        $types = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                $properties = [];
                $holds_growing_key = false;
                // the later nodes: at the depth the passes stop, the shape stands for any of them
                $all_properties = $depth === 0
                    ? self::addLaterNodeProperties($atomic, $upper_shapes, $growing_keys)
                    : $atomic->properties;
                $inner_upper_shapes = [...$upper_shapes, $atomic];

                foreach ($all_properties as $key => $value) {
                    if (isset($growing_keys['k' . $key])) {
                        $holds_growing_key = true;
                        $value = $depth === 0
                            ? Type::combineUnionTypes($value, Type::getArray())
                            : self::widenArraysBelow($value, $depth - 1, $growing_keys, $inner_upper_shapes);
                    }

                    $properties[$key] = $value;
                }

                // what the value nests in: the next iterations nest arrays it does not know in its place
                $atomic = $depth === 0 && !$holds_growing_key
                    ? Type::getArrayAtomic()
                    : $atomic->setProperties($properties);
            } elseif ($atomic instanceof TArray && isset($growing_keys['*'])) {
                $atomic = $atomic->setTypeParams([
                    $atomic->type_params[0],
                    $depth === 0
                        ? Type::combineUnionTypes($atomic->type_params[1], Type::getArray())
                        : self::widenArraysBelow($atomic->type_params[1], $depth - 1, $growing_keys, $upper_shapes),
                ]);
            }

            $types[] = $atomic;
        }

        return $type->setTypes($types);
    }

    /**
     * The properties of the shape with those of the shapes above it that nest under the same keys: a key one of them
     * lacks is optional
     *
     * @param list<TKeyedArray> $upper_shapes
     * @param array<string, true> $growing_keys
     * @return non-empty-array<array-key, Union>
     * @psalm-capabilities read-props|write-this-props
     */
    private static function addLaterNodeProperties(TKeyedArray $shape, array $upper_shapes, array $growing_keys): array
    {
        $properties = $shape->properties;

        if ($shape->fallback_params !== null) {
            return $properties;
        }

        $nesting_keys = array_intersect_key($growing_keys, self::getArrayValues(new Union([$shape])));

        foreach ($upper_shapes as $upper_shape) {
            if ($upper_shape->is_list !== $shape->is_list
                || $upper_shape->fallback_params !== null
                || array_intersect_key($growing_keys, self::getArrayValues(new Union([$upper_shape])))
                    !== $nesting_keys
            ) {
                continue;
            }

            foreach ($upper_shape->properties as $key => $value) {
                if (isset($nesting_keys['k' . $key])) {
                    continue;
                }

                $properties[$key] = isset($properties[$key])
                    ? Type::combineUnionTypes($properties[$key], $value)
                    : $value->setPossiblyUndefined(true);
            }

            foreach ($properties as $key => $value) {
                if (!isset($upper_shape->properties[$key])) {
                    $properties[$key] = $value->setPossiblyUndefined(true);
                }
            }
        }

        return $properties;
    }

    /**
     * Literals are left alone: they come from assignments, so the passes reach all of them.
     *
     * @param ?list<int> $bounds sorted
     * @param array<string, true> $widening the objects whose type arguments are being widened, those of a class a type
     *     holds together: one that is in itself (`$nodes[$parent]->add($nodes[$id])`) is left as it is in there
     */
    private static function widenIntRanges(
        Union $start_type,
        Union $end_type,
        ?array $bounds,
        TypeVariableTracker $type_variable_tracker,
        array $widening = [],
    ): Union {
        // what is below a recursive alias is written in it: no pass makes it grow
        if ($start_type->getRecursiveParts() !== null || $end_type->getRecursiveParts() !== null) {
            return $end_type;
        }

        $end_type = self::widenArrayValues(
            $start_type,
            $end_type,
            static fn(Union $start_value, Union $end_value): Union => self::widenIntRanges(
                $start_value,
                $end_value,
                $bounds,
                $type_variable_tracker,
                $widening,
            ),
        );
        $end_type = self::widenTypeArgumentIntRanges(
            $start_type,
            $end_type,
            $bounds,
            $type_variable_tracker,
            $widening,
        );

        $start_bounds = self::getIntBounds($start_type);

        if ($start_bounds === null) {
            return $end_type;
        }

        [$start_min, $start_max] = $start_bounds;

        $widen_min = false;
        $widen_max = false;
        // a range growing in a gap between the ints of the start type is merged with them
        $fill_gaps = false;

        foreach ($end_type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TIntRange) {
                continue;
            }

            if ($start_min !== null && ($atomic->min_bound === null || $atomic->min_bound < $start_min)) {
                $widen_min = true;
            }

            if ($start_max !== null && ($atomic->max_bound === null || $atomic->max_bound > $start_max)) {
                $widen_max = true;
            }

            if (!$fill_gaps && !self::isInOneIntOf($atomic, $start_type)) {
                $fill_gaps = true;
            }
        }

        if (!$widen_min && !$widen_max && !$fill_gaps) {
            return $end_type;
        }

        [$end_min, $end_max] = self::getIntBounds($end_type) ?? [null, null];

        $types = array_filter(
            $end_type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => !$atomic instanceof TInt,
        );

        $min = TIntRange::getNewLowestBound($start_min, $end_min);
        $max = TIntRange::getNewHighestBound($start_max, $end_max);

        if ($widen_min) {
            $min = $min === null || $bounds === null ? null : self::getBoundBeyond($bounds, $min, false);
        }

        if ($widen_max) {
            $max = $max === null || $bounds === null ? null : self::getBoundBeyond($bounds, $max, true);
        }

        $types[] = ($min === null && $max === null ? new TInt() : new TIntRange($min, $max))
            ->setFromTypeVariable($end_type->isFromTypeVariable());

        return $end_type->setTypes($types);
    }

    /**
     * The ints of a combined type have gaps between them, so a range in their union is in one of them
     *
     * @psalm-pure
     */
    private static function isInOneIntOf(TIntRange $range, Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TInt
                && IntegerRangeComparator::isContainedBy($range, TIntRange::convertToIntRange($atomic))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Closure[_](Union): Union $widen given each of the shapes $array keeps apart
     * @psalm-capabilities read-props
     */
    private static function keepShapesApart(
        TKeyedArray $array,
        TKeyedArray|TArray $widened_array,
        Closure $widen,
    ): TKeyedArray|TArray {
        if ($widened_array === $array || !$widened_array instanceof TKeyedArray || !$array->hasDisjointMembers()) {
            return $widened_array;
        }

        $shapes = [];
        $may_be_empty = false;

        foreach ($array->getDisjointMembers() as $member) {
            if ($member instanceof TArray) {
                $may_be_empty = true;

                continue;
            }

            $shape = $widen(new Union([$member]))->getSingleAtomic();

            if (!$shape instanceof TKeyedArray) {
                return $widened_array;
            }

            $shapes[$shape->getId()] = $shape;
        }

        return $may_be_empty
            ? $widened_array->setDisjointShapesBesideEmpty(array_values($shapes))
            : $widened_array->setDisjointShapes(array_values($shapes));
    }

    /**
     * @param Closure[_](Union, Union): Union $widen given what an array value started the pass with, and what it ended
     *                                               with
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function widenArrayValues(Union $start_type, Union $end_type, Closure $widen): Union
    {
        // the types declared by reference to themselves have no end
        if ($end_type instanceof RecursiveUnion) {
            return $end_type;
        }

        $types = [];
        $changed = false;

        foreach ($end_type->getAtomicTypes() as $key => $atomic) {
            if ($atomic instanceof TKeyedArray && !$atomic->is_callable) {
                $properties = [];

                foreach ($atomic->properties as $offset => $property) {
                    $start_property = self::getArrayValueType($start_type, $offset);
                    $properties[$offset] = $start_property === null ? $property : $widen($start_property, $property);
                }

                $fallback_params = $atomic->fallback_params;

                if ($fallback_params !== null) {
                    $start_value = self::getArrayValueType($start_type, null);

                    if ($start_value !== null) {
                        $fallback_params = [$fallback_params[0], $widen($start_value, $fallback_params[1])];
                    }
                }

                $widened_atomic = self::keepShapesApart(
                    $atomic,
                    $atomic->withItems($properties, $fallback_params),
                    static fn(Union $shape): Union => self::widenArrayValues($start_type, $shape, $widen),
                );

                if ($widened_atomic !== $atomic) {
                    $atomic = $widened_atomic;
                    $changed = true;
                }
            } elseif ($atomic instanceof TArray) {
                $start_value = self::getArrayValueType($start_type, null);

                if ($start_value !== null) {
                    $value = $widen($start_value, $atomic->type_params[1]);

                    if ($value !== $atomic->type_params[1]) {
                        $atomic = $atomic->setTypeParams([$atomic->type_params[0], $value]);
                        $changed = true;
                    }
                }
            }

            $types[$key] = $atomic;
        }

        return $changed ? $end_type->setTypes($types) : $end_type;
    }

    /**
     * @param ?list<int> $bounds sorted
     * @param array<string, true> $widening see widenIntRanges()
     */
    private static function widenTypeArgumentIntRanges(
        Union $start_type,
        Union $end_type,
        ?array $bounds,
        TypeVariableTracker $type_variable_tracker,
        array $widening,
    ): Union {
        $types = [];
        $changed = false;
        $widened_type_params = [];

        foreach ($end_type->getAtomicTypes() as $key => $atomic) {
            if ($atomic instanceof TGenericObject) {
                // the objects of the class the type holds are one object with the widened arguments
                $type_params = $widened_type_params[$atomic->value][count($atomic->type_params)]
                    ??= self::getWidenedTypeParams(
                        $start_type,
                        $end_type,
                        $atomic,
                        $bounds,
                        $type_variable_tracker,
                        $widening,
                    );

                if ($type_params !== []) {
                    $atomic = $atomic->setTypeParams($type_params);
                    $key = $atomic->getKey();
                    $changed = true;
                }
            }

            $types[$key] = $atomic;
        }

        return $changed ? $end_type->setTypes($types) : $end_type;
    }

    /**
     * The type arguments of the objects of the class of $object, all of them combined, widened; none if they don't grow
     *
     * @param ?list<int> $bounds sorted
     * @param array<string, true> $widening see widenIntRanges()
     * @return list<Union>
     */
    private static function getWidenedTypeParams(
        Union $start_type,
        Union $end_type,
        TGenericObject $object,
        ?array $bounds,
        TypeVariableTracker $type_variable_tracker,
        array $widening,
    ): array {
        $start_params = self::getGenericObjectTypeParams($start_type, $object);
        $end_params = self::getGenericObjectTypeParams($end_type, $object);

        if ($start_params === null || $end_params === null) {
            return [];
        }

        $objects_id = '';

        foreach ($end_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TGenericObject && $atomic->value === $object->value) {
                $objects_id .= '|' . $atomic->getId();
            }
        }

        if (isset($widening[$objects_id])) {
            return [];
        }

        $widening[$objects_id] = true;
        $type_params = [];

        foreach ($end_params as $i => $end_param) {
            $type_params[] = self::widenIntRanges(
                $start_params[$i],
                self::getGrowingLiteralIntsAsRange($start_params[$i], $end_param),
                $bounds,
                $type_variable_tracker,
                $widening,
            );
        }

        /** @psalm-suppress LooseEqualityComparison widening gives new objects, compares their types */
        if ($type_params == $end_params) {
            return [];
        }

        foreach ($type_params as $i => $type_param) {
            $type_params[$i] = self::getWidenedTypeVariable(
                $object->type_params[$i],
                $type_param,
                $type_variable_tracker,
            ) ?? $type_param;
        }

        return $type_params;
    }

    /**
     * The type arguments the objects of the class of $object the type holds have, all of them combined, with what
     * their type variables stand for, null if it holds none or their arguments are not those of $object
     *
     * @return ?non-empty-list<Union>
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getGenericObjectTypeParams(Union $type, TGenericObject $object): ?array
    {
        $type_params = null;

        foreach ($type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TGenericObject
                || $atomic->value !== $object->value
                || count($atomic->type_params) !== count($object->type_params)
            ) {
                continue;
            }

            $atomic_type_params = array_map(
                static fn(Union $type_param): Union => TypeVariableTracker::resolveTypeVariables($type_param, null),
                $atomic->type_params,
            );

            if ($type_params === null) {
                $type_params = $atomic_type_params;

                continue;
            }

            foreach ($type_params as $i => $type_param) {
                $type_params[$i] = Type::combineUnionTypes($type_param, $atomic_type_params[$i]);
            }
        }

        return $type_params;
    }

    /**
     * A type variable for the widened argument of an object whose argument was one, so that it stays open to a wider
     * type (`Collection<int<2, max>>` given as a `Collection<int>`), or null if it wasn't
     *
     * @psalm-capabilities read-props|write-this-props|write-props
     */
    private static function getWidenedTypeVariable(
        Union $type_param,
        Union $widened_type_param,
        TypeVariableTracker $type_variable_tracker,
    ): ?Union {
        foreach ($type_param->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TTypeVariable) {
                // the values of the iterations not analysed are only supposed: they aren't checked against the bounds
                // of the variable
                $bounds = new TypeVariableBounds(
                    [new TemplateBound($widened_type_param, pos: $atomic->bounds->lower_bounds[0]->pos ?? null)],
                    [],
                    $atomic->bounds->from_call ?? false,
                );

                return new Union([new TTypeVariable($type_variable_tracker->addVariable($bounds), $bounds)]);
            }
        }

        return null;
    }

    /**
     * Literal ints that go past those the type started with are the next ones of a chain a pass can't follow to
     * its end (`Collection<R>` of a `map()` adding 1): they are the range they span, to be widened as one
     *
     * @psalm-pure
     */
    private static function getGrowingLiteralIntsAsRange(Union $start_type, Union $end_type): Union
    {
        $start_bounds = self::getIntBounds($start_type);
        $end_bounds = self::getIntBounds($end_type);

        if ($start_bounds === null
            || $end_bounds === null
            || $start_bounds[0] === null
            || $start_bounds[1] === null
            || $end_bounds[0] === null
            || $end_bounds[1] === null
            || ($end_bounds[0] >= $start_bounds[0] && $end_bounds[1] <= $start_bounds[1])
        ) {
            return $end_type;
        }

        foreach ($end_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TInt && !$atomic instanceof TLiteralInt) {
                return $end_type;
            }
        }

        $types = array_filter(
            $end_type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => !$atomic instanceof TInt,
        );
        $types[] = new TIntRange(min($start_bounds[0], $end_bounds[0]), max($start_bounds[1], $end_bounds[1]));

        return $end_type->setTypes($types);
    }

    /**
     * What the arrays of a type hold at an offset, or at the offsets their shapes don't list for null; null if it
     * holds no array that has it
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getArrayValueType(Union $type, int|string|null $offset): ?Union
    {
        $value_type = null;

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                if ($offset !== null && isset($atomic->properties[$offset])) {
                    $atomic_value_type = $atomic->properties[$offset];
                } elseif ($atomic->fallback_params !== null) {
                    $atomic_value_type = $atomic->fallback_params[1];
                } else {
                    continue;
                }
            } elseif ($atomic instanceof TArray) {
                $atomic_value_type = $atomic->type_params[1];
            } else {
                continue;
            }

            $value_type = Type::combineUnionTypes($value_type, $atomic_value_type);
        }

        return $value_type;
    }

    /**
     * Whether the ints of a type are bounded where those of another one go further
     *
     * @psalm-pure
     */
    public static function hasNarrowerInts(Union $type, Union $wider_type): bool
    {
        [$min, $max] = self::getIntBounds($type) ?? [null, null];
        [$wider_min, $wider_max] = self::getIntBounds($wider_type) ?? [$min, $max];

        return ($min !== null && ($wider_min === null || $wider_min < $min))
            || ($max !== null && ($wider_max === null || $wider_max > $max));
    }

    /**
     * The first of the sorted bounds at or past a value, upwards or downwards; null if there is none
     *
     * @param list<int> $bounds
     * @psalm-pure
     */
    private static function getBoundBeyond(array $bounds, int $value, bool $upwards): ?int
    {
        if (!$upwards) {
            $bounds = array_reverse($bounds);
        }

        foreach ($bounds as $bound) {
            if ($upwards ? $bound >= $value : $bound <= $value) {
                return $bound;
            }
        }

        return null;
    }

    /**
     * The lowest and highest of the ints a type holds, null for an unbounded side, or null if it holds no int
     *
     * @return ?array{?int, ?int}
     * @psalm-pure
     */
    public static function getIntBounds(Union $type): ?array
    {
        $bounds = null;

        foreach ($type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TInt) {
                continue;
            }

            $range = TIntRange::convertToIntRange($atomic);

            if ($bounds === null) {
                $bounds = [$range->min_bound, $range->max_bound];

                continue;
            }

            $bounds = [
                TIntRange::getNewLowestBound($bounds[0], $range->min_bound),
                TIntRange::getNewHighestBound($bounds[1], $range->max_bound),
            ];
        }

        return $bounds;
    }
}
