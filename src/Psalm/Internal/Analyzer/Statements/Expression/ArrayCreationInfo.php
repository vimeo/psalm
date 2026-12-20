<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Union;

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

    /** Whether the array is the command of a call (see ShellCommandTaints) */
    public bool $is_command = false;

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
}
