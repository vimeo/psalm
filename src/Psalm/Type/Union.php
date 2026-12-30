<?php

declare(strict_types=1);

namespace Psalm\Type;

use Override;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\TypeVisitor\FromDocblockSetter;
use Psalm\Internal\TypeVisitor\FromTypeVariableMarker;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TTypeAlias;

use function array_key_first;
use function array_keys;
use function array_values;
use function count;
use function implode;
use function ksort;

/**
 * @psalm-immutable
 * @psalm-type TProperties=array{
 *      flags?: int,
 *      from_docblock?: bool,
 *      kind_from_docblock?: bool,
 *      from_calculation?: bool,
 *      from_array_key?: bool,
 *      int_mask_bits?: ?int,
 *      from_property?: bool,
 *      from_static_property?: bool,
 *      from_global_state?: bool,
 *      possibly_filled_by_include?: bool,
 *      possibly_missing_offset?: bool,
 *      offset_asserted_set?: bool,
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
 *      propagate_parent_nodes?: bool
 * }
 * @psalm-inheritors RecursiveUnion
 * @api
 */
class Union implements TypeNode
{
    use UnionTrait;
    use UnserializeMemoryUsageSuppressionTrait;

    public const DEFAULT_FLAGS = self::INITIALIZED | self::ALLOW_MUTATIONS | self::HAS_MUTATIONS;

    /**
     * The names of the flags in the properties the constructor and setProperties() take => their bits
     */
    public const FLAGS = [
        'from_docblock' => self::FROM_DOCBLOCK,
        'kind_from_docblock' => self::KIND_FROM_DOCBLOCK,
        'from_calculation' => self::FROM_CALCULATION,
        'from_array_key' => self::FROM_ARRAY_KEY,
        'from_property' => self::FROM_PROPERTY,
        'from_static_property' => self::FROM_STATIC_PROPERTY,
        'from_global_state' => self::FROM_GLOBAL_STATE,
        'possibly_filled_by_include' => self::POSSIBLY_FILLED_BY_INCLUDE,
        'possibly_missing_offset' => self::POSSIBLY_MISSING_OFFSET,
        'offset_asserted_set' => self::OFFSET_ASSERTED_SET,
        'initialized' => self::INITIALIZED,
        'checked' => self::CHECKED,
        'failed_reconciliation' => self::FAILED_RECONCILIATION,
        'ignore_nullable_issues' => self::IGNORE_NULLABLE_ISSUES,
        'ignore_falsable_issues' => self::IGNORE_FALSABLE_ISSUES,
        'ignore_isset' => self::IGNORE_ISSET,
        'possibly_undefined' => self::POSSIBLY_UNDEFINED,
        'possibly_undefined_from_try' => self::POSSIBLY_UNDEFINED_FROM_TRY,
        'explicit_never' => self::EXPLICIT_NEVER,
        'had_template' => self::HAD_TEMPLATE,
        'from_template_default' => self::FROM_TEMPLATE_DEFAULT,
        'by_ref' => self::BY_REF,
        'reference_free' => self::REFERENCE_FREE,
        'closure_state' => self::CLOSURE_STATE,
        'allow_mutations' => self::ALLOW_MUTATIONS,
        'has_mutations' => self::HAS_MUTATIONS,
        'propagate_parent_nodes' => self::PROPAGATE_PARENT_NODES,
        'different' => self::DIFFERENT,
    ];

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

        $union = new RecursiveUnion(array_values($parts_by_id), $properties);
        $union->id = implode('|', array_keys($parts_by_id));
        $union->exact_id = $union->id;
        // RecursiveUnion::__get() gives it
        unset($union->types);

        return $union;
    }

    /**
     * @internal
     * @param non-empty-list<Atomic> $parts
     * @psalm-mutation-free
     */
    public function setRecursiveParts(array $parts): self
    {
        return self::makeRecursive($parts, $this->getNonDefaultProperties());
    }

    /**
     * @psalm-mutation-free
     */
    protected function __clone()
    {
    }

    /**
     * A property RecursiveUnion can't read, as it is private
     *
     * @psalm-pure
     */
    protected static function readProperty(self $union, string $name): mixed
    {
        return $union->{$name};
    }

    /**
     * The atomic types by key, or the only one: most unions have one, and an array takes more room than the union
     *
     * @psalm-readonly
     * @var Atomic|non-empty-array<string, Atomic>
     */
    private Atomic|array $types;

    /**
     * @param non-empty-array<Atomic> $types
     * @return Atomic|non-empty-array<string, Atomic>
     * @psalm-pure
     */
    private static function packTypes(array $types): Atomic|array
    {
        if (count($types) === 1) {
            return $types[array_key_first($types)];
        }

        $keyed_types = [];

        foreach ($types as $type) {
            $keyed_types[$type->getKey()] = $type;
        }

        return count($keyed_types) === 1 ? $keyed_types[array_key_first($keyed_types)] : $keyed_types;
    }

    /**
     * The flags of the type: a bit of each of the constants of Union, packed in one property as there are millions
     * of unions
     */
    public int $flags = self::DEFAULT_FLAGS;

    /**
     * Whether the type originated in a docblock
     */
    public const FROM_DOCBLOCK = 1 << 0;

    /**
     * Whether a condition that says nothing of the kind of the value (`if ($s)`, `isset($a[$k])`) narrowed a type
     * that originated in a docblock: the value is not empty, but only the docblock says that it is a string or an array
     *
     * Also whether it is the result of an operation whose kind depends on such types (`$a | $b`, `max(1, $a)`)
     *
     * On never, whether only a docblock says that the conditions leave no value
     */
    public const KIND_FROM_DOCBLOCK = 1 << 1;

    /**
     * Whether the type originated from integer calculation
     */
    public const FROM_CALCULATION = 1 << 2;

    /**
     * Whether the type holds a string key read from an array. PHP casts keys like `'5'` to ints, so the value may be
     * an int.
     */
    public const FROM_ARRAY_KEY = 1 << 3;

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
    public const FROM_PROPERTY = 1 << 4;

    /**
     * Whether the type originated from *static* property
     *
     * Unlike non-static properties, static properties have no prescribed place
     * like __construct() to be initialized in
     */
    public const FROM_STATIC_PROPERTY = 1 << 5;

    /**
     * Whether the value was reached from global state: read from a static property, a
     * superglobal or a `global` variable, returned by a callee that reads globals, or fetched
     * from such a value. Mutating it needs the write-globals capability.
     */
    public const FROM_GLOBAL_STATE = 1 << 6;

    /**
     * Whether an included file Psalm doesn't analyze may have written into this empty array, so that reading an item of
     * it gives a value Psalm doesn't know rather than none
     */
    public const POSSIBLY_FILLED_BY_INCLUDE = 1 << 7;

    /**
     * Whether this item of an array was derived from the array for an assertion on one of its offsets: it is what a
     * read of the item gives, which isn't reported possibly undefined, but the array may not have it
     */
    public const POSSIBLY_MISSING_OFFSET = 1 << 8;

    /**
     * Whether this item of an array was asserted to be in the array (`isset($a[$k])`, `array_key_exists($k, $a)`): the
     * array has it under the key its id names, even where the type of the array doesn't tell which keys it has
     */
    public const OFFSET_ASSERTED_SET = 1 << 9;

    /**
     * Whether the property that this type has been derived from has been initialized in a constructor
     */
    public const INITIALIZED = 1 << 10;

    /**
     * Which class the type was initialised in
     */
    public ?string $initialized_class = null;

    /**
     * Whether or not the type has been checked yet
     */
    public const CHECKED = 1 << 11;

    public const FAILED_RECONCILIATION = 1 << 12;

    /**
     * Whether or not to ignore issues with possibly-null values
     */
    public const IGNORE_NULLABLE_ISSUES = 1 << 13;

    /**
     * Whether or not to ignore issues with possibly-false values
     */
    public const IGNORE_FALSABLE_ISSUES = 1 << 14;

    /**
     * Whether or not to ignore issues with isset on this type
     */
    public const IGNORE_ISSET = 1 << 15;

    /**
     * Whether or not this variable is possibly undefined
     */
    public const POSSIBLY_UNDEFINED = 1 << 16;

    /**
     * Whether or not this variable is possibly undefined
     */
    public const POSSIBLY_UNDEFINED_FROM_TRY = 1 << 17;

    /**
     * whether this type had never set explicitly
     * since it's the bottom type, it's combined into everything else and lost
     */
    public const EXPLICIT_NEVER = 1 << 18;

    /**
     * Whether or not this union had a template, since replaced
     */
    public const HAD_TEMPLATE = 1 << 19;

    /**
     * Whether or not this union comes from a template "as" default
     */
    public const FROM_TEMPLATE_DEFAULT = 1 << 20;

    /**
     * True if the type was passed or returned by reference, or if the type refers to an object's
     * property or an item in an array. Note that this is not true for locally created references
     * that don't refer to properties or array items (see Context::$references_in_scope).
     */
    public const BY_REF = 1 << 21;

    public const REFERENCE_FREE = 1 << 22;

    /**
     * Whether the value is state of the closure being analysed: a closure captured it from the
     * scope that created it (it was reference-free there), so only that scope and the closure hold
     * it, as a class instance holds the objects it creates. Writing it needs write-this-props.
     */
    public const CLOSURE_STATE = 1 << 23;

    public const ALLOW_MUTATIONS = 1 << 24;

    public const HAS_MUTATIONS = 1 << 25;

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

    public const PROPAGATE_PARENT_NODES = 1 << 26;

    public const DIFFERENT = 1 << 27;

    /**
     * @param TProperties $properties
     * @return static
     */
    public function setProperties(array $properties): self
    {
        $obj = null;
        $flags = $this->flags;
        foreach ($properties as $key => $value) {
            if (isset(self::FLAGS[$key])) {
                $flags = $value ? $flags | self::FLAGS[$key] : $flags & ~self::FLAGS[$key];
            } elseif ($this->{$key} !== $value) {
                $obj ??= clone $this;
                $obj->{$key} = $value;
            }
        }
        if ($flags !== $this->flags) {
            $obj ??= clone $this;
            $obj->flags = $flags;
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
        if ($different === (($this->flags & self::DIFFERENT) !== 0)) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->flags = $different ? $cloned->flags | self::DIFFERENT : $cloned->flags & ~self::DIFFERENT;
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
        $cloned->flags = $propagate_changes
            ? $cloned->flags | self::PROPAGATE_PARENT_NODES
            : $cloned->flags & ~self::PROPAGATE_PARENT_NODES;
        return $cloned;
    }


    /**
     * @param array<string, DataFlowNode>|list<DataFlowNode> $parent_nodes keyed by their ids, or a list of them
     * @return static
     */
    public function addParentNodes(array $parent_nodes): self
    {
        if ($parent_nodes === []) {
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
        foreach ($parent_nodes as $id => $parent_node) {
            if ($id !== $parent_node->id) {
                $keyed = [];
                foreach ($parent_nodes as $node) {
                    $keyed[$node->id] = $node;
                }

                return $keyed;
            }
        }

        /** @var array<string, DataFlowNode> */
        return $parent_nodes;
    }

    /** @return static */
    public function setPossiblyUndefined(bool $possibly_undefined, ?bool $from_try = null): self
    {
        $from_try ??= ($this->flags & self::POSSIBLY_UNDEFINED_FROM_TRY) !== 0;
        if ((($this->flags & self::POSSIBLY_UNDEFINED) !== 0) === $possibly_undefined
            && (($this->flags & self::POSSIBLY_UNDEFINED_FROM_TRY) !== 0) === $from_try
        ) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->flags = $possibly_undefined
            ? $cloned->flags | self::POSSIBLY_UNDEFINED
            : $cloned->flags & ~self::POSSIBLY_UNDEFINED;
        $cloned->flags = $from_try
            ? $cloned->flags | self::POSSIBLY_UNDEFINED_FROM_TRY
            : $cloned->flags & ~self::POSSIBLY_UNDEFINED_FROM_TRY;
        return $cloned;
    }

    public function setByRef(bool $by_ref): static
    {
        if ($by_ref === (($this->flags & self::BY_REF) !== 0)) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->flags = $by_ref ? $cloned->flags | self::BY_REF : $cloned->flags & ~self::BY_REF;
        return $cloned;
    }

    /**
     * @psalm-mutation-free
     * @param non-empty-array<Atomic>  $types
     */
    public function setTypes(array $types): self
    {
        $current_types = $this->types;

        if ($current_types instanceof Atomic
            ? count($types) === 1 && $types[array_key_first($types)] === $current_types
            : $types === $current_types
        ) {
            return $this;
        }

        // the constructor computes it from the new types
        $properties = $this->getNonDefaultProperties();
        $properties['flags'] = $this->flags & ~self::FROM_DOCBLOCK;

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
        $mixed = $this->getAtomicType('mixed');

        if (!$mixed instanceof TMixed || !$mixed->is_number) {
            return $this;
        }

        return $this->setTypes(['mixed' => new TMixed($mixed->from_loop_isset, $mixed->from_docblock)] + $this->getAtomicTypes());
    }

    /**
     * @psalm-mutation-free
     * @psalm-return-fresh
     */
    public function getBuilder(): MutableUnion
    {
        return new MutableUnion($this->getAtomics(), $this->getNonDefaultProperties());
    }

    /**
     * @psalm-mutation-free
     */
    public function setFromDocblock(bool $fromDocblock = true): self
    {
        $cloned = clone $this;
        $cloned->flags &= ~self::KIND_FROM_DOCBLOCK;
        /** @psalm-suppress ImpureMethodCall Acting on clone */
        (new FromDocblockSetter($fromDocblock))->traverse($cloned);
        return $cloned;
    }

    /**
     * @param-out self $node
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingAnyTypeHint
     */
    #[Override]
    public static function visitMutable(MutableTypeVisitor $visitor, &$node, bool $cloned): bool
    {
        $result = true;
        $changed = false;
        $types = $node->getAtomics();
        foreach ($types as $key => $type) {
            $type_orig = $type;
            $result = $visitor->traverse($type);
            if ($type !== $type_orig) {
                $types[$key] = $type;
                $changed = true;
            }
            if (!$result) {
                break;
            }
        }

        if ($changed) {
            $node = $node->setTypes($types);
        }

        return $result;
    }
}
