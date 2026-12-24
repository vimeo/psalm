<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

use function array_push;
use function count;
use function is_string;
use function min;

use const PHP_INT_MAX;

/**
 * @internal
 */
final class ArrayCreationInfo
{
    /**
     * @var list<Atomic>
     */
    public array $item_key_atomic_types = [];

    /**
     * The key type of each item whose key is an expression, to report what is invalid in each of them
     *
     * @var list<Union>
     */
    public array $written_item_key_types = [];

    /**
     * @var list<Atomic>
     */
    public array $item_value_atomic_types = [];

    /**
     * @var array<int|string, Union>
     */
    public array $property_types = [];

    /**
     * The key and value types of the items added at keys that aren't known, see addItemsAtUnknownKeys()
     *
     * @var list<array{Union, Union}>
     */
    public array $items_at_unknown_keys = [];

    /**
     * @var array<string, true>
     */
    public array $class_strings = [];

    public bool $can_create_objectlike = true;

    /**
     * The keys that a later item can't set without being reported as a duplicate. The string keys of an unpacked
     * array are left out: a later item overrides them, as with array_merge().
     *
     * @var array<int|string, true>
     */
    public array $array_keys = [];

    /**
     * Holds the integer offset of the *last* element added
     *
     * -1 may mean no elements have been added yet, but can also mean there's an element with offset -1
     */
    public int $int_offset = -1;

    /**
     * Whether $int_offset is exact: once an array of unknown length with integer keys is unpacked,
     * it is only a lower bound, and the items added after it get no known key
     */
    public bool $int_offset_known = true;

    /**
     * Whether $int_offset is a lower bound when it isn't exact: an item whose key may be the first integer key, of
     * any negative value, leaves the keys after it unbounded (see $int_key_seen)
     */
    public bool $int_offset_bounded = true;

    /**
     * Whether an item with an integer key has been added: before that, $int_offset is no offset yet. From PHP 8.0,
     * the first of them being negative gives the next implicit key after it, as `[-42 => 'a', 'b']` is `[-42, -41]`.
     */
    public bool $int_key_seen = false;

    public bool $all_list = true;

    /**
     * Records an item with an explicit integer key
     *
     * @param bool $negative_keys_count whether the implicit key after the first integer key, when it is negative,
     *                                  follows it (PHP >= 8.0)
     * @return bool whether the key is the one directly after the offset, a list item when it is not negative
     * @psalm-capabilities read-props|write-this-props
     */
    public function addExplicitIntKey(int $key, bool $negative_keys_count): bool
    {
        $follows = false;

        if (!$this->int_offset_bounded) {
            $this->int_offset = $key;
            $this->int_offset_bounded = true;
        } elseif ($key > $this->int_offset) {
            $follows = $key >= 0 && $key - 1 === $this->int_offset;
            $this->int_offset = $key;
        } elseif ($negative_keys_count && !$this->int_key_seen) {
            $this->int_offset = $key;
        }

        $this->int_key_seen = true;

        return $follows;
    }

    /**
     * Records an item with a key of unknown value: one that may be an integer moves the next implicit key to an
     * unknown one
     *
     * @param bool $negative_keys_count see addExplicitIntKey()
     */
    public function addUnknownKey(Codebase $codebase, Union $key_type, bool $negative_keys_count): void
    {
        if (!UnionTypeComparator::canExpressionTypesBeIdentical($codebase, Type::getInt(), $key_type)
            && !UnionTypeComparator::canExpressionTypesBeIdentical($codebase, Type::getNumericString(), $key_type)
        ) {
            return;
        }

        $min_key = self::getMinIntKey($key_type);

        if ($min_key === false) {
            return;
        }

        $this->int_offset_known = false;

        $negative_key_counts = !$this->int_key_seen && $negative_keys_count;

        if ($key_type->isInt()) {
            // the next implicit key is past this one
            if ($min_key === null) {
                $this->int_offset_bounded = $this->int_offset_bounded && !$negative_key_counts;
            } elseif ($negative_key_counts || !$this->int_offset_bounded || $min_key > $this->int_offset) {
                $this->int_offset = $min_key;
                $this->int_offset_bounded = true;
            }

            $this->int_key_seen = true;
        } elseif ($negative_key_counts) {
            // the next implicit key is past this one if it is an integer
            if ($min_key === null) {
                $this->int_offset_bounded = false;
            } elseif ($min_key < $this->int_offset) {
                $this->int_offset = $min_key;
            }
        }
    }

    /**
     * The least integer a key of type $key_type may be, null if it has no lower bound, or false if none of its values
     * is an integer key (`'05'|'x'` stays a string)
     *
     * @psalm-pure
     */
    private static function getMinIntKey(Union $key_type): int|false|null
    {
        $min_key = false;

        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralInt) {
                $int_key = $atomic_type->value;
            } elseif ($atomic_type instanceof TIntRange && $atomic_type->min_bound !== null) {
                $int_key = $atomic_type->min_bound;
            } elseif ($atomic_type instanceof TLiteralString) {
                $int_key = ArrayAnalyzer::getLiteralArrayKeyInt($atomic_type->value);

                if ($int_key === false) {
                    continue;
                }
            } else {
                return null;
            }

            $min_key = $min_key === false ? $int_key : min($min_key, $int_key);
        }

        return $min_key;
    }

    /**
     * The key of an item appended once $int_offset isn't exact
     *
     * @psalm-capabilities read-props
     */
    public function getAppendedIntKeyType(): TInt|TIntRange
    {
        return $this->int_offset_bounded ? new TIntRange($this->int_offset + 1, null) : new TInt();
    }

    /**
     * @var array<string, DataFlowNode>
     */
    public array $parent_taint_nodes = [];

    /**
     * The nodes of the unpacked items, whose paths are added once the keys they end up at are
     * known, with the parent nodes of the arrays unpacked, whether some of their items end up at an
     * unknown key, and the lowest key of their items in a command (see ShellCommandTaints), if bounded
     *
     * @var list<array{DataFlowNode, array<string, DataFlowNode>, bool, ?int}>
     */
    public array $unpacked_nodes = [];

    /** Whether the array is the command of a call (see ShellCommandTaints), or that of a script */
    public bool $is_command = false;

    /** Whether ReflectionReference::fromArrayElement() only inspects the references in this array */
    public bool $is_read_only_ref_array = false;

    public bool $can_be_empty = true;

    /**
     * Whether a key may be another one than its type says (see Atomic::$from_type_variable)
     */
    public bool $has_key_from_type_variable = false;

    /**
     * Appends in place: re-creating the list for every item makes analysing an array literal quadratic in its size
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addItemKeyTypes(Union $key_type): void
    {
        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            $this->item_key_atomic_types[] = $atomic_type;
        }
    }

    /**
     * @see addItemKeyTypes()
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addItemValueTypes(Union $value_type): void
    {
        foreach ($value_type->getAtomicTypes() as $atomic_type) {
            $this->item_value_atomic_types[] = $atomic_type;
        }
    }

    /**
     * Adds items written under keys that aren't known: a key of unknown value, or the items of an unpacked array
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addItemsAtUnknownKeys(Union $key_type, Union $value_type): void
    {
        $this->addItemKeyTypes($key_type);
        $this->addItemValueTypes($value_type);
        $this->items_at_unknown_keys[] = [$key_type, $value_type];
    }

    /**
     * Adds an item of a constant expression, for which nothing is reported
     *
     * @param Union|null $key_type null for an item without a key, appended to the array
     * @return bool false when the item can't be appended, past the key PHP_INT_MAX
     */
    public function addConstantItem(Codebase $codebase, ?Union $key_type, Union $value_type): bool
    {
        $this->can_be_empty = false;
        $key = null;
        $is_list_item = false;

        if ($key_type === null) {
            if ($this->int_offset === PHP_INT_MAX) {
                return false;
            }

            $this->int_key_seen = true;
            $is_list_item = true;

            if ($this->int_offset_known) {
                $key = ++$this->int_offset;
            }

            $key_type = new Union([$key !== null ? new TLiteralInt($key) : $this->getAppendedIntKeyType()]);
        } else {
            $key_type = self::castConstantKeyType($key_type);
            $key_atomic_type = $key_type->isSingleAtomic() ? $key_type->getSingleAtomic() : null;
            $negative_keys_count = $codebase->analysis_php_version_id >= 8_00_00;

            if ($key_atomic_type instanceof TLiteralInt) {
                $key = $key_atomic_type->value;
                $is_list_item = $this->addExplicitIntKey($key, $negative_keys_count);
            } elseif ($key_atomic_type instanceof TLiteralString) {
                $key = $key_atomic_type->value;

                if ($key_atomic_type instanceof TLiteralClassString) {
                    $this->class_strings[$key] = true;
                }
            } else {
                $this->addUnknownKey($codebase, $key_type, $negative_keys_count);
            }
        }

        $this->all_list = $this->all_list && $is_list_item;

        if ($key !== null) {
            if (isset($this->property_types[$key])
                || count($this->property_types) <= $codebase->config->max_shaped_array_size
            ) {
                $this->property_types[$key] = $value_type;

                return true;
            }

            if ($this->can_create_objectlike) {
                Perf\Collector::cap('shaped_array.size');
            }
        }

        $this->can_create_objectlike = false;
        $this->addItemKeyTypes($key_type);
        $this->addItemValueTypes($value_type);

        return true;
    }

    /**
     * Adds the items of an array unpacked in a constant expression, for which nothing is reported
     *
     * @return bool false when they aren't known, or can't be appended past the key PHP_INT_MAX
     */
    public function addConstantUnpackedArray(Union $unpacked_type): bool
    {
        $atomic_type = null;

        foreach ($unpacked_type->getAtomicTypes() as $part) {
            // unpacking null or a scalar throws; the arrays of a union are combined into one
            if (!$part instanceof TNull && !$part instanceof Scalar) {
                if ($atomic_type !== null) {
                    return false;
                }

                $atomic_type = $part;
            }
        }

        if ($atomic_type instanceof TKeyedArray) {
            if (!$this->addConstantUnpackedShape($atomic_type)) {
                return false;
            }

            $this->can_be_empty = $this->can_be_empty && !$atomic_type->isNonEmpty();
            $rest = $atomic_type->fallback_params;
        } elseif ($atomic_type instanceof TArray) {
            $this->can_be_empty = $this->can_be_empty && !$atomic_type instanceof TNonEmptyArray;
            $rest = $atomic_type->type_params;
        } else {
            return false;
        }

        if ($rest === null || $rest[0]->isNever()) {
            return true;
        }

        $this->can_create_objectlike = false;

        if ($rest[0]->hasString()) {
            $this->all_list = false;
        }

        if (ArrayAnalyzer::canHoldAnInt($rest[0])) {
            $this->int_offset_known = false;
            $this->int_key_seen = true;
        }

        foreach (self::castConstantKeyType($rest[0])->getAtomicTypes() as $key_atomic_type) {
            // the integer keys are renumbered
            $this->item_key_atomic_types[] = $key_atomic_type instanceof TInt ? new TInt() : $key_atomic_type;
        }

        $this->addItemValueTypes($rest[1]);

        return true;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addConstantUnpackedShape(TKeyedArray $shape): bool
    {
        [$int_offsets_unknown, $combined_int_value] = $this->int_offset_known
            ? ArrayAnalyzer::getUnpackedShapeIntKeyInfo($shape)
            : [false, null];

        foreach ($shape->properties as $key => $value_type) {
            if (is_string($key)) {
                $this->all_list = false;

                if (isset($shape->class_strings[$key])) {
                    $this->class_strings[$key] = true;
                }

                // where an optional item is missing, the array keeps the one it has at that key
                if ($value_type->possibly_undefined && isset($this->property_types[$key])) {
                    $previous_type = $this->property_types[$key];
                    $value_type = Type::combineUnionTypes($previous_type, $value_type->setPossiblyUndefined(false))
                        ->setPossiblyUndefined($previous_type->possibly_undefined);
                }

                $this->property_types[$key] = $value_type;

                continue;
            }

            if ($this->int_offset === PHP_INT_MAX) {
                return false;
            }

            $this->int_key_seen = true;

            // an optional item may be missing, or a non-list shape's int keys may have unknown order and count, so
            // the length is unknown
            if ($value_type->possibly_undefined || $int_offsets_unknown) {
                $this->int_offset_known = false;
            }

            if ($this->int_offset_known) {
                $this->property_types[++$this->int_offset] = $combined_int_value ?? $value_type;
            } else {
                $this->can_create_objectlike = false;
                $this->item_key_atomic_types[] = $this->getAppendedIntKeyType();
                $this->addItemValueTypes($value_type);
            }
        }

        return true;
    }

    /**
     * The type of the array of a constant expression: a shape if each of its keys is known
     */
    public function getConstantArrayType(): Union
    {
        if ($this->can_create_objectlike) {
            return $this->property_types === []
                ? Type::getEmptyArray()
                : new Union([$this->getKeyedArrayType($this->property_types, null)]);
        }

        foreach ($this->property_types as $key => $value_type) {
            $this->item_key_atomic_types[] = match (true) {
                !is_string($key) => new TLiteralInt($key),
                isset($this->class_strings[$key]) => new TLiteralClassString($key),
                default => Type::getAtomicStringFromLiteral($key),
            };
            $this->addItemValueTypes($value_type);
        }

        if ($this->item_key_atomic_types === [] || $this->item_value_atomic_types === []) {
            return Type::getEmptyArray();
        }

        $value_type = TypeCombiner::combine($this->item_value_atomic_types);

        if ($this->all_list) {
            return $this->can_be_empty ? Type::getList($value_type) : Type::getNonEmptyList($value_type);
        }

        $type_params = [TypeCombiner::combine($this->item_key_atomic_types), $value_type];

        return new Union([$this->can_be_empty ? new TArray($type_params) : new TNonEmptyArray($type_params)]);
    }

    /**
     * @param non-empty-array<int|string, Union> $property_types
     * @param array{Union, Union}|null $fallback_params
     * @psalm-capabilities read-props
     */
    public function getKeyedArrayType(array $property_types, ?array $fallback_params): TArray|TKeyedArray
    {
        $atomic_type = TKeyedArray::make($property_types, $this->class_strings, $fallback_params, $this->all_list);

        return !$this->can_be_empty && $atomic_type instanceof TKeyedArray ? $atomic_type->setNonEmpty() : $atomic_type;
    }

    /**
     * The type of the keys PHP makes of those written, e.g. `''` of `null`, `1` of `true` and `5` of `'5'`
     */
    private static function castConstantKeyType(Union $key_type): Union
    {
        $cast_types = [];
        $changed = false;

        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TInt || $atomic_type instanceof TString || $atomic_type instanceof TArrayKey) {
                $cast_types[] = $atomic_type;
                continue;
            }

            $changed = true;

            if ($atomic_type instanceof TNull) {
                $cast_types[] = Type::getAtomicStringFromLiteral('');
            } else {
                array_push($cast_types, ...ArrayFetchAnalyzer::getOffsetCastTypes($atomic_type));
            }
        }

        return ArrayAnalyzer::castArrayKeyType($changed ? TypeCombiner::combine($cast_types) : $key_type);
    }
}
