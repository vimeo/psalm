<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function is_int;
use function is_string;

/**
 * @internal
 */
final class TypeCombination
{
    /** @var array<string, Atomic> */
    public array $value_types = [];

    /** @var array<string, TNamedObject>|null */
    public ?array $named_object_types = [];

    /**
     * Whether object shapes intersected with classes are combined as their classes, as some have no class in common
     */
    public bool $class_shapes_apart = false;

    /**
     * The generic objects that have nothing but the widest of their purity arguments (`Stringable[impure]`): every
     * subtype of one of them is one of them
     *
     * @var array<string, true>
     */
    public array $widest_generic_objects = [];

    /** @var list<Union> */
    public array $array_type_params = [];

    /** @var array<string, non-empty-list<Union>> */
    public array $builtin_type_params = [];

    /** @var array<string, non-empty-list<Union>> */
    public array $object_type_params = [];

    /** @var array<string, array<int, TypeArgumentProjection>> */
    public array $object_projections = [];

    /**
     * How many generic objects were combined under a key, and for each offset how many of them left the argument out:
     * an argument is left out in the union only when every one of them left it out
     *
     * @var array<string, int>
     */
    public array $object_member_counts = [];

    /** @var array<string, array<int, array<string, int>>> how many types have each projection that isn't unknown */
    public array $object_known_counts = [];

    /** @var array<string, bool> */
    public array $object_static = [];

    /** @var array<string, bool> */
    public array $object_static_resolved = [];

    /** @var array<int, bool>|null */
    public ?array $array_min_counts = [];

    public bool $array_sometimes_filled = false;

    public bool $array_always_filled = true;

    /** @var array<string|int, Union> */
    public array $objectlike_entries = [];

    /**
     * The literal strings and ints of the entries of objectlike_entries that only hold literals, as combining
     * them so far gives them, keyed by type key. The type of such an entry holds its flags, not its literals.
     *
     * @var array<string|int, array{array<string, TLiteralString>, array<string, TLiteralInt>}>
     */
    public array $objectlike_entry_literals = [];

    /**
     * The parent nodes of the entries of objectlike_entries that have many, as combining them once per array would
     * go through all of them each time. The type of such an entry holds none.
     *
     * @var array<string|int, array<string, DataFlowNode>>
     */
    public array $objectlike_entry_parent_nodes = [];

    /** @var array<string, bool> */
    public array $objectlike_class_string_keys = [];

    /**
     * The keyed arrays that were combined, or null when they cannot be kept apart.
     *
     * @var list<TKeyedArray>|null
     */
    public ?array $objectlike_shapes = [];

    public ?Union $objectlike_key_type = null;

    public ?Union $objectlike_value_type = null;

    /**
     * Whether every unsealed keyed array has the same fallback key type.
     */
    public bool $objectlike_same_fallback_key = true;

    /**
     * Whether a sealed keyed array was combined.
     */
    public bool $objectlike_some_sealed = false;

    /**
     * Whether a keyed array that is a list was combined.
     */
    public bool $objectlike_some_list = false;

    /**
     * Keys that a keyed array does not declare, mapped to whether every keyed array lacking the key is unsealed.
     *
     * @var array<string|int, bool>
     */
    public array $objectlike_missing_keys = [];

    /**
     * Keys of objectlike_entries that a sealed keyed array lacking them would still change: the others are
     * already possibly undefined and, while objectlike_same_fallback_key holds, missing from a sealed array.
     *
     * @var array<string|int, true>
     */
    public array $objectlike_unsettled_keys = [];

    /**
     * What iterating over any of the iterables combined may do (arrays do nothing).
     */
    public ?Union $iterable_purity = null;

    public bool $empty_mixed = false;

    public bool $non_empty_mixed = false;

    public ?bool $mixed_from_loop_isset = null;

    /** Whether every mixed type combined is a number */
    public bool $mixed_is_number = true;

    /** @var array<string, TLiteralString>|null */
    public ?array $strings = [];

    /** @var array<string, TLiteralInt>|null */
    public ?array $ints = [];

    /**
     * The sorted ranges with gaps between them that the int range in value_types is the hull of, or none
     *
     * @var list<TIntRange>
     */
    public array $int_ranges = [];

    /** @var array<string, TLiteralFloat>|null */
    public ?array $floats = [];

    /** @var array<string, TNamedObject|TObject> */
    public array $class_string_types = [];

    /**
     * [is_interface, is_enum] shared by every class-string merged into the same `class_string_types` key.
     * Holds only non-plain kinds; an absent key means a plain class-string.
     *
     * @var array<string, array{bool, bool}>
     */
    public array $class_string_kinds = [];

    /** Whether one of the types combined is an intersection */
    public bool $has_extra_types = false;

    /**
     * What the generic objects and the iterables combined under a key are intersected with: only what all of them are
     *
     * @var array<string, array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject>>
     */
    public array $extra_types_by_key = [];

    public ?bool $all_arrays_lists = null;

    public ?bool $all_arrays_callable = null;

    public ?bool $all_arrays_class_string_maps = null;

    /** @var array<string, bool> */
    public array $class_string_map_names = [];

    /** @var array<string, ?TNamedObject> */
    public array $class_string_map_as_types = [];

    public ?Union $class_string_map_value_param = null;

    /**
     * @psalm-assert-if-true !null $this->objectlike_key_type
     * @psalm-assert-if-true !null $this->objectlike_value_type
     * @param array-key $k
     * @psalm-mutation-free
     */
    public function fallbackKeyContains($k): bool
    {
        if (!$this->objectlike_key_type) {
            return false;
        }
        foreach ($this->objectlike_key_type->getAtomicTypes() as $t) {
            if ($t instanceof TArrayKey) {
                return true;
            }

            if ($t instanceof TLiteralInt || $t instanceof TLiteralString) {
                if ($t->value === $k) {
                    return true;
                }
            } elseif ($t instanceof TIntRange) {
                if (is_int($k) && $t->contains($k)) {
                    return true;
                }
            } elseif ($t instanceof TString && is_string($k)) {
                return true;
            } elseif ($t instanceof TInt && is_int($k)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the fallback key type holds the key for sure: a refined string or int type may not.
     *
     * @param array-key $k
     * @psalm-mutation-free
     */
    public function fallbackKeyAlwaysContains($k): bool
    {
        if (!$this->objectlike_key_type) {
            return false;
        }
        foreach ($this->objectlike_key_type->getAtomicTypes() as $t) {
            if ($t::class === TArrayKey::class) {
                return true;
            }

            if ($t instanceof TLiteralInt || $t instanceof TLiteralString) {
                if ($t->value === $k) {
                    return true;
                }
            } elseif ($t instanceof TIntRange) {
                if (is_int($k) && $t->contains($k)) {
                    return true;
                }
            } elseif ($t::class === TString::class && is_string($k)) {
                return true;
            } elseif ($t::class === TNonEmptyString::class && is_string($k) && $k !== '') {
                return true;
            } elseif ($t::class === TInt::class && is_int($k)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The projections of the generic object combined under a key: an argument left out, or inferred, stays so only
     * when it is in every object combined under the key
     *
     * @return array<int, TypeArgumentProjection>
     * @psalm-mutation-free
     */
    public function getProjections(string $key): array
    {
        $projections = $this->object_projections[$key] ?? [];

        foreach ($projections as $offset => $projection) {
            $count = $this->object_known_counts[$key][$offset][$projection->name] ?? 0;

            if (!$projection->isUnknown() && $count !== ($this->object_member_counts[$key] ?? 0)) {
                unset($projections[$offset]);
            }
        }

        return $projections;
    }
}
