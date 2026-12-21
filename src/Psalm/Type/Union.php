<?php

declare(strict_types=1);

namespace Psalm\Type;

use LogicException;
use Override;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\SerializedProperties;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\FromDocblockSetter;
use Psalm\Internal\TypeVisitor\FromTypeVariableMarker;
use Psalm\Storage\ImmutableNonCloneableTrait;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TTypeAlias;

use function array_keys;
use function array_values;
use function implode;
use function ksort;

/**
 * @psalm-immutable
 * @psalm-type TProperties=array{
 *      from_docblock?: bool,
 *      from_calculation?: bool,
 *      from_array_key?: bool,
 *      int_mask_bits?: ?int,
 *      from_property?: bool,
 *      from_static_property?: bool,
 *      from_global_state?: bool,
 *      possibly_filled_by_include?: bool,
 *      possibly_missing_offset?: bool,
 *      initialized?: bool,
 *      initialized_class?: ?string,
 *      checked?: bool,
 *      failed_reconciliation?: bool,
 *      ignore_nullable_issues?: bool,
 *      ignore_falsable_issues?: bool,
 *      ignore_isset?: bool,
 *      possibly_undefined?: bool,
 *      possibly_undefined_from_try?: bool,
 *      explicit_never?: bool,
 *      had_template?: bool,
 *      from_template_default?: bool,
 *      by_ref?: bool,
 *      reference_free?: bool,
 *      closure_state?: bool,
 *      allow_mutations?: bool,
 *      has_mutations?: bool,
 *      different?: bool,
 *      parent_nodes?: array<string, DataFlowNode>,
 *      propagate_parent_nodes?: bool,
 *      recursive_parts?: non-empty-list<Atomic>,
 *      id?: string,
 *      exact_id?: string
 * }
 * @api
 */
final class Union implements TypeNode
{
    use ImmutableNonCloneableTrait;
    use UnionTrait;
    use UnserializeMemoryUsageSuppressionTrait {
        __serialize as private serializeProperties;
    }

    /** the properties a recursive union computes when one of them is first read */
    private const UNFOLDED_PROPERTIES = [
        'types' => true,
        'literal_string_types' => true,
        'typed_class_strings' => true,
        'literal_int_types' => true,
        'literal_float_types' => true,
    ];

    /**
     * The types of a union inside a recursive type alias, where the aliases are not unfolded. Reading the atomic types
     * unfolds them one level.
     *
     * @var non-empty-list<Atomic>|null
     */
    private ?array $recursive_parts = null;

    /**
     * A union of recursive aliases, and possibly other types, that is unfolded when its atomic types are read. With a
     * mixed part, or only never ones, it is the union of that part, so a recursive union is neither.
     *
     * @internal
     * @param non-empty-list<Atomic> $parts
     * @param TProperties $properties
     * @psalm-pure
     */
    public static function makeRecursive(array $parts, array $properties = []): self
    {
        $parts_by_id = [];

        foreach ($parts as $part) {
            if ($part instanceof TMixed) {
                return new self([$part], $properties);
            }

            if ($part instanceof TNever) {
                continue;
            }

            $id = $part instanceof TTypeAlias
                ? $part->declaring_fq_classlike_name . '::' . $part->alias_name
                : $part->getId();
            $parts_by_id[$id] = $part;
        }

        if ($parts_by_id === []) {
            return new self($parts, $properties);
        }

        ksort($parts_by_id);

        $id = implode('|', array_keys($parts_by_id));
        $parts = array_values($parts_by_id);

        $union = new self($parts, ['recursive_parts' => $parts, 'id' => $id, 'exact_id' => $id] + $properties);
        // __get() gives them
        unset(
            $union->types,
            $union->literal_string_types,
            $union->typed_class_strings,
            $union->literal_int_types,
            $union->literal_float_types,
        );

        return $union;
    }

    /**
     * @internal
     * @return non-empty-list<Atomic>|null
     * @psalm-mutation-free
     */
    public function getRecursiveParts(): ?array
    {
        return $this->recursive_parts;
    }

    /**
     * Gives the properties that depend on the atomic types of a recursive union, which makeRecursive() leaves unset
     *
     * @psalm-mutation-free
     */
    public function __get(string $name): mixed
    {
        if ($this->recursive_parts === null || !isset(self::UNFOLDED_PROPERTIES[$name])) {
            throw new LogicException('Undefined property ' . self::class . '::$' . $name);
        }

        /** @psalm-suppress ImpureMethodCall Cache */
        return TypeExpander::unfoldRecursive($this)->$name;
    }

    /**
     * @psalm-mutation-free
     */
    public function __isset(string $name): bool
    {
        return $this->recursive_parts !== null && isset(self::UNFOLDED_PROPERTIES[$name]);
    }

    /**
     * @psalm-mutation-free
     */
    public function __serialize(): array
    {
        $properties = $this->serializeProperties();

        if ($this->recursive_parts !== null) {
            $properties[SerializedProperties::UNSET_KEY] = array_keys(self::UNFOLDED_PROPERTIES);
        }

        return $properties;
    }

    /**
     * @psalm-readonly
     * @var non-empty-array<string, Atomic>
     */
    private array $types;

    /**
     * Whether the type originated in a docblock
     */
    public bool $from_docblock = false;

    /**
     * Whether the type originated from integer calculation
     */
    public bool $from_calculation = false;

    /**
     * Whether the type holds a string key read from an array. PHP casts keys like `'5'` to ints, so the value may be
     * an int.
     */
    public bool $from_array_key = false;

    /**
     * Set when the value is a bit set: declared as `int-mask` or `int-mask-of`, or derived from one
     * with `&`, `|` or `^`. It holds every bit the value may have. Such a value may only be compared
     * by value with 0 (no bit set) or with all of these bits, see IntMaskComparison.
     */
    public ?int $int_mask_bits = null;

    /**
     * Whether the type originated from a property
     *
     * This helps turn isset($foo->bar) into a different sort of issue
     */
    public bool $from_property = false;

    /**
     * Whether the type originated from *static* property
     *
     * Unlike non-static properties, static properties have no prescribed place
     * like __construct() to be initialized in
     */
    public bool $from_static_property = false;

    /**
     * Whether the value was reached from global state: read from a static property, a
     * superglobal or a `global` variable, returned by a callee that reads globals, or fetched
     * from such a value. Mutating it needs the write-globals capability.
     */
    public bool $from_global_state = false;

    /**
     * Whether an included file Psalm doesn't analyze may have written into this empty array, so that reading an item of
     * it gives a value Psalm doesn't know rather than none
     */
    public bool $possibly_filled_by_include = false;

    /**
     * Whether this item of an array was derived from the array for an assertion on one of its offsets: it is what a
     * read of the item gives, which isn't reported possibly undefined, but the array may not have it
     */
    public bool $possibly_missing_offset = false;

    /**
     * Whether the property that this type has been derived from has been initialized in a constructor
     */
    public bool $initialized = true;

    /**
     * Which class the type was initialised in
     */
    public ?string $initialized_class = null;

    /**
     * Whether or not the type has been checked yet
     */
    public bool $checked = false;

    public bool $failed_reconciliation = false;

    /**
     * Whether or not to ignore issues with possibly-null values
     */
    public bool $ignore_nullable_issues = false;

    /**
     * Whether or not to ignore issues with possibly-false values
     */
    public bool $ignore_falsable_issues = false;

    /**
     * Whether or not to ignore issues with isset on this type
     */
    public bool $ignore_isset = false;

    /**
     * Whether or not this variable is possibly undefined
     */
    public bool $possibly_undefined = false;

    /**
     * Whether or not this variable is possibly undefined
     */
    public bool $possibly_undefined_from_try = false;

    /**
     * whether this type had never set explicitly
     * since it's the bottom type, it's combined into everything else and lost
     */
    public bool $explicit_never = false;

    /**
     * Whether or not this union had a template, since replaced
     */
    public bool $had_template = false;

    /**
     * Whether or not this union comes from a template "as" default
     */
    public bool $from_template_default = false;

    /**
     * @var array<string, TLiteralString>
     */
    private array $literal_string_types = [];

    /**
     * @var array<string, TClassString>
     */
    private array $typed_class_strings = [];

    /**
     * @var array<string, TLiteralInt>
     */
    private array $literal_int_types = [];

    /**
     * @var array<string, TLiteralFloat>
     */
    private array $literal_float_types = [];

    /**
     * True if the type was passed or returned by reference, or if the type refers to an object's
     * property or an item in an array. Note that this is not true for locally created references
     * that don't refer to properties or array items (see Context::$references_in_scope).
     */
    public bool $by_ref = false;

    public bool $reference_free = false;

    /**
     * Whether the value is state of the closure being analysed: a closure captured it from the
     * scope that created it (it was reference-free there), so only that scope and the closure hold
     * it, as a class instance holds the objects it creates. Writing it needs write-this-props.
     */
    public bool $closure_state = false;

    public bool $allow_mutations = true;

    public bool $has_mutations = true;

    /**
     * This is a cache of getId on non-exact mode
     */
    private ?string $id = null;

    /**
     * This is a cache of getId on exact mode
     */
    private ?string $exact_id = null;


    /**
     * @var array<string, DataFlowNode>
     */
    public array $parent_nodes = [];

    public bool $propagate_parent_nodes = false;

    public bool $different = false;

    /**
     * @param TProperties $properties
     * @return static
     */
    public function setProperties(array $properties): self
    {
        $obj = null;
        foreach ($properties as $key => $value) {
            if ($this->{$key} !== $value) {
                if ($obj === null) {
                    $obj = clone $this;
                }
                $obj->{$key} = $value;
            }
        }
        return $obj ?? $this;
    }

    /**
     * Sets Atomic::$from_type_variable of all the types, however deeply nested
     *
     * @internal
     * @psalm-suppress ImpureMethodCall FromTypeVariableMarker clones what it changes
     */
    public function setFromTypeVariable(bool $from_type_variable, bool $marks_numbers = true): self
    {
        $type = $this;
        (new FromTypeVariableMarker($from_type_variable, $marks_numbers))->traverse($type);
        return $type;
    }

    /**
     * @return static
     */
    public function setDifferent(bool $different): self
    {
        if ($different === $this->different) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->different = $different;
        return $cloned;
    }

    /**
     * @param array<string, DataFlowNode>|list<DataFlowNode> $parent_nodes keyed by their ids, or a list of them
     * @return static
     */
    public function setParentNodes(array $parent_nodes, bool $propagate_changes = false): self
    {
        $parent_nodes = self::keyParentNodes($parent_nodes);
        if ($parent_nodes === $this->parent_nodes) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->parent_nodes = $parent_nodes;
        $cloned->propagate_parent_nodes = $propagate_changes;
        return $cloned;
    }


    /**
     * @param array<string, DataFlowNode>|list<DataFlowNode> $parent_nodes keyed by their ids, or a list of them
     * @return static
     */
    public function addParentNodes(array $parent_nodes): self
    {
        if (!$parent_nodes) {
            return $this;
        }
        $parent_nodes = DataFlowNode::combineParentNodes($this->parent_nodes, self::keyParentNodes($parent_nodes));
        if ($parent_nodes === $this->parent_nodes) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->parent_nodes = $parent_nodes;
        return $cloned;
    }

    /**
     * The nodes keyed by their ids: plugins may give a list of nodes, whose ids are internal
     *
     * @param array<string, DataFlowNode>|list<DataFlowNode> $parent_nodes
     * @return array<string, DataFlowNode>
     * @psalm-capabilities read-props
     */
    private static function keyParentNodes(array $parent_nodes): array
    {
        $keyed = [];
        foreach ($parent_nodes as $parent_node) {
            $keyed[$parent_node->id] = $parent_node;
        }

        return $keyed;
    }

    /** @return static */
    public function setPossiblyUndefined(bool $possibly_undefined, ?bool $from_try = null): self
    {
        $from_try ??= $this->possibly_undefined_from_try;
        if ($this->possibly_undefined === $possibly_undefined
            && $this->possibly_undefined_from_try === $from_try
        ) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->possibly_undefined = $possibly_undefined;
        $cloned->possibly_undefined_from_try = $from_try;
        return $cloned;
    }

    /** @return static */
    public function setByRef(bool $by_ref): static
    {
        if ($by_ref === $this->by_ref) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->by_ref = $by_ref;
        return $cloned;
    }

    /**
     * @psalm-mutation-free
     * @param non-empty-array<Atomic>  $types
     */
    public function setTypes(array $types): self
    {
        if ($types === $this->types) {
            return $this;
        }

        // the constructor computes it from the new types
        $properties = $this->getNonDefaultProperties();
        unset($properties['from_docblock']);

        return new self($types, $properties);
    }

    /**
     * The type with a plain `mixed` instead of the one of a value known to be a number
     *
     * @internal
     * @psalm-mutation-free
     */
    public function forgetMixedNumber(): self
    {
        // a recursive union is never mixed
        $mixed = $this->recursive_parts === null ? $this->types['mixed'] ?? null : null;

        if (!$mixed instanceof TMixed || !$mixed->is_number) {
            return $this;
        }

        return $this->setTypes(['mixed' => new TMixed($mixed->from_loop_isset, $mixed->from_docblock)] + $this->types);
    }

    /**
     * @psalm-mutation-free
     * @psalm-return-fresh
     */
    public function getBuilder(): MutableUnion
    {
        return new MutableUnion($this->types, $this->getNonDefaultProperties());
    }

    /**
     * @psalm-mutation-free
     */
    public function setFromDocblock(bool $fromDocblock = true): self
    {
        $cloned = clone $this;
        /** @psalm-suppress ImpureMethodCall Acting on clone */
        (new FromDocblockSetter($fromDocblock))->traverse($cloned);
        return $cloned;
    }

    /**
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingAnyTypeHint
     */
    #[Override]
    public static function visitMutable(MutableTypeVisitor $visitor, &$node, bool $cloned): bool
    {
        $recursive_parts = $node->recursive_parts;
        $result = true;
        $changed = false;
        $types = $recursive_parts ?? $node->types;
        foreach ($types as &$type) {
            // an alias can't hold a template, or anything else to replace: only the types next to it can
            if ($recursive_parts !== null && $type instanceof TTypeAlias) {
                continue;
            }

            $type_orig = $type;
            $result = $visitor->traverse($type);
            $changed = $changed || $type_orig !== $type;
            if (!$result) {
                break;
            }
        }
        unset($type);

        if ($changed) {
            $node = $recursive_parts === null
                ? $node->setTypes($types)
                : self::makeRecursive(array_values($types), $node->getNonDefaultProperties());
        }

        return $result;
    }
}
