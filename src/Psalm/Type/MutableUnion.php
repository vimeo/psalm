<?php

declare(strict_types=1);

namespace Psalm\Type;

use Override;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\StringRefinement;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\TypeVisitor\FromDocblockSetter;
use Psalm\Type;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTrue;

use function str_starts_with;

/**
 * @api
 */
final class MutableUnion implements TypeNode
{
    use UnionTrait;

    /**
     * @var non-empty-array<string, Atomic>
     */
    private array $types;

    /**
     * Whether the type originated in a docblock
     */
    public bool $from_docblock = false;

    /**
     * Whether a condition that says nothing of the kind of the value narrowed a type that originated in a docblock, or
     * an operation gave a kind of value that depends on such a type
     *
     * On never, whether only a docblock says that the conditions leave no value
     */
    public bool $kind_from_docblock = false;

    /**
     * Whether only a docblock says that the value is none of the values the type leaves out, see Union
     */
    public bool $excludes_by_docblock = false;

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
     * Whether the value was reached from global state
     */
    public bool $from_global_state = false;

    /**
     * Whether an included file Psalm doesn't analyze may have written into this empty array
     */
    public bool $possibly_filled_by_include = false;

    /**
     * Whether this item of an array was derived from the array for an assertion on one of its offsets
     */
    public bool $possibly_missing_offset = false;

    /**
     * Whether this item of an array was asserted to be in the array
     */
    public bool $offset_asserted_set = false;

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
     * Whether the value is state of the closure being analysed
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

    public bool $different = false;

    public bool $propagate_parent_nodes = false;

    /**
     * @psalm-external-mutation-free
     * @param non-empty-array<Atomic>  $types
     */
    public function setTypes(array $types): self
    {
        $this->literal_float_types = [];
        $this->literal_int_types = [];
        $this->literal_string_types = [];
        $this->typed_class_strings = [];
        $this->checked = false;
        $this->bustCache();

        $from_docblock = false;
        $keyed_types = [];

        foreach ($types as $type) {
            $key = $type->getKey();
            $keyed_types[$key] = $type;
            $this->registerSideMaps($key, $type);

            $from_docblock = $from_docblock || $type->from_docblock;
        }

        $this->types = $keyed_types;
        $this->from_docblock = $from_docblock;

        return $this;
    }

    /**
     * @psalm-external-mutation-free
     */
    private function registerSideMaps(string $key, Atomic $type): void
    {
        if ($type instanceof TLiteralInt) {
            $this->literal_int_types[$key] = $type;
        } elseif ($type instanceof TLiteralString) {
            $this->literal_string_types[$key] = $type;
        } elseif ($type instanceof TLiteralFloat) {
            $this->literal_float_types[$key] = $type;
        } elseif ($type instanceof TClassString
            && ($type->as_type || $type instanceof TTemplateParamClass)
        ) {
            $this->typed_class_strings[$key] = $type;
        } elseif ($type instanceof TNever) {
            $this->explicit_never = true;
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addType(Atomic $type): self
    {
        $type_key = $type->getKey();

        if ($type instanceof TLiteralString || $type instanceof TLiteralInt || $type instanceof TLiteralFloat) {
            // a literal contains no other type
        } elseif ($type instanceof TString && ($refinements = StringRefinement::get($type)) !== null) {
            // drop the literals and class-strings the added type contains
            foreach ($this->literal_string_types as $key => $literal_string_type) {
                if (((StringRefinement::get($literal_string_type) ?? 0) & $refinements) === $refinements) {
                    unset($this->literal_string_types[$key], $this->types[$key]);
                }
            }
            if ($refinements === 0) {
                // template class-strings stay, they are needed to infer their template
                foreach ($this->typed_class_strings as $key => $typed_class_string) {
                    if (!$typed_class_string instanceof TTemplateParamClass) {
                        unset($this->typed_class_strings[$key], $this->types[$key]);
                    }
                }
            }
        } elseif ($type::class === TClassString::class && !$type->as_type && $type_key === 'class-string') {
            foreach ($this->literal_string_types as $key => $literal_string_type) {
                if ($literal_string_type instanceof TLiteralClassString) {
                    unset($this->literal_string_types[$key], $this->types[$key]);
                }
            }
            foreach ($this->typed_class_strings as $key => $typed_class_string) {
                if (!$typed_class_string instanceof TTemplateParamClass
                    && str_starts_with($key, 'class-string<')
                ) {
                    unset($this->typed_class_strings[$key], $this->types[$key]);
                }
            }
        } elseif ($type instanceof TInt && $this->literal_int_types) {
            //we remove any literal that is already included in a wider type
            $int_type_in_range = TIntRange::convertToIntRange($type);
            foreach ($this->literal_int_types as $key => $literal_int_type) {
                if ($int_type_in_range->contains($literal_int_type->value)) {
                    unset($this->literal_int_types[$key], $this->types[$key]);
                }
            }
        } elseif ($type instanceof TFloat) {
            foreach ($this->literal_float_types as $key => $_) {
                unset($this->literal_float_types[$key], $this->types[$key]);
            }
        }

        $this->types[$type_key] = $type;
        $this->registerSideMaps($type_key, $type);
        $this->bustCache();

        return $this;
    }

    /**
     * Removes the type of the given key. If there is none, `string`, `int` and `float` remove the literals of that
     * type, and `string` the class-strings too. `lowercase-string`, `literal-string` and `non-empty-string` have the
     * key `string` too, and `literal-int` the key `int`: check that the key exists before removing one.
     *
     * @return bool whether there was a type of that very key
     * @psalm-external-mutation-free
     */
    public function removeType(string $type_string): bool
    {
        if (isset($this->types[$type_string])) {
            unset(
                $this->types[$type_string],
                $this->literal_string_types[$type_string],
                $this->literal_int_types[$type_string],
                $this->literal_float_types[$type_string],
                $this->typed_class_strings[$type_string],
            );

            $this->bustCache();

            return true;
        }

        $narrower_types = match ($type_string) {
            'string' => [
                ...$this->literal_string_types,
                ...$this->typed_class_strings,
                'class-string' => true,
                'interface-string' => true,
                'enum-string' => true,
                'trait-string' => true,
            ],
            'int' => $this->literal_int_types,
            'float' => $this->literal_float_types,
            default => [],
        };

        foreach ($narrower_types as $key => $_) {
            $this->removeType($key);
        }

        return false;
    }

    public function setFromDocblock(bool $fromDocblock = true): self
    {
        $this->from_docblock = $fromDocblock;
        $this->kind_from_docblock = false;
        $this->excludes_by_docblock = false;

        (new FromDocblockSetter($fromDocblock))->traverseArray($this->types);

        return $this;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function bustCache(): void
    {
        $this->id = null;
        $this->exact_id = null;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function substitute(Union|MutableUnion $old_type, Union|MutableUnion|null $new_type = null): self
    {
        if ($this->hasMixed() && !$this->isEmptyMixed()) {
            return $this;
        }

        foreach ($old_type->getAtomicTypes() as $old_type_part) {
            if ($this->removeType($old_type_part->getKey())) {
                continue;
            }

            // a part narrower than the half (`'a'` of `array-key`) leaves the whole type
            if ($old_type_part instanceof TFalse) {
                $this->keepOtherHalf('bool', 'true', new TTrue());
            } elseif ($old_type_part instanceof TTrue) {
                $this->keepOtherHalf('bool', 'false', new TFalse());
            } elseif ($old_type_part instanceof TNamedObject
                && $old_type_part->value === 'Traversable'
                && !$old_type_part->extra_types
            ) {
                $this->keepOtherHalf('iterable', 'array', Type::getArrayAtomic());
            } elseif ($old_type_part::class === TArray::class) {
                $this->keepOtherHalf('iterable', 'Traversable', new TNamedObject('Traversable'));
            } elseif ($old_type_part::class === TString::class) {
                $this->keepOtherHalf('array-key', 'int', new TInt());
            } elseif ($old_type_part::class === TInt::class) {
                $this->keepOtherHalf('array-key', 'string', new TString());
            }
        }

        if ($new_type) {
            // like in Type::combineUnionTypes(), a null or false that only one of the types ignores is still reported
            $this->ignore_nullable_issues = $this->ignore_nullable_issues
                ? $new_type->ignore_nullable_issues || !$new_type->isNullable()
                : $new_type->ignore_nullable_issues && !$this->isNullable();
            $this->ignore_falsable_issues = $this->ignore_falsable_issues
                ? $new_type->ignore_falsable_issues || !$new_type->isFalsable()
                : $new_type->ignore_falsable_issues && !$this->isFalsable();

            foreach ($new_type->getAtomicTypes() as $key => $new_type_part) {
                if (!isset($this->types[$key])
                    || ($new_type_part instanceof Scalar
                        && $new_type_part::class === $this->types[$key]::class)
                ) {
                    $this->types[$key] = $new_type_part;
                } else {
                    $this->types[$key] = TypeCombiner::combine([$new_type_part, $this->types[$key]])->getSingleAtomic();
                }

                $this->registerSideMaps($key, $this->types[$key]);
            }
        } elseif ($this->isUnionEmpty()) {
            $this->types['mixed'] = new TMixed();
        }

        $this->bustCache();

        return $this;
    }

    /**
     * Replaces a type made of two halves, one of which is removed, by the other half
     *
     * @psalm-external-mutation-free
     */
    private function keepOtherHalf(string $whole_key, string $other_half_key, Atomic $other_half): void
    {
        if (isset($this->types[$whole_key]) && !isset($this->types[$other_half_key])) {
            $this->removeType($whole_key);
            $this->types[$other_half_key] = $other_half;
        }
    }

    /**
     * @psalm-mutation-free
     */
    public function getBuilder(): self
    {
        return $this;
    }

    /**
     * @psalm-mutation-free
     */
    public function freeze(): Union
    {
        return new Union($this->types, $this->getNonDefaultProperties());
    }

    /**
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingAnyTypeHint
     */
    #[Override]
    public static function visitMutable(MutableTypeVisitor $visitor, &$node, bool $cloned): bool
    {
        $result = true;
        $changed = false;
        foreach ($node->types as &$type) {
            $type_orig = $type;
            $result = $visitor->traverse($type);
            $changed = $changed || $type_orig !== $type;
            if (!$result) {
                break;
            }
        }
        unset($type);

        if ($changed) {
            $node->setTypes($node->types);
        }

        return $result;
    }
}
