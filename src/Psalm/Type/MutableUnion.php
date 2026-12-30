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
     * @param non-empty-array<Atomic> $types
     * @return non-empty-array<string, Atomic>
     * @psalm-pure
     */
    private static function packTypes(array $types): array
    {
        $keyed_types = [];

        foreach ($types as $type) {
            $keyed_types[$type->getKey()] = $type;
        }

        return $keyed_types;
    }

    /**
     * The flags of the type: a bit of each of the constants of Union, packed in one property as there are millions
     * of unions
     */
    public int $flags = Union::DEFAULT_FLAGS;

    /**
     * Set when the value is a bit set: declared as `int-mask` or `int-mask-of`, or derived from one
     * with `&`, `|` or `^`. It holds every bit the value may have. Such a value may only be compared
     * by value with 0 (no bit set) or with all of these bits, see IntMaskComparison.
     */
    public ?int $int_mask_bits = null;

    /**
     * Which class the type was initialised in
     */
    public ?string $initialized_class = null;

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

    /**
     * @psalm-external-mutation-free
     * @param non-empty-array<Atomic>  $types
     */
    public function setTypes(array $types): self
    {
        $this->flags &= ~Union::CHECKED;
        $this->bustCache();

        $from_docblock = false;
        $keyed_types = [];

        foreach ($types as $type) {
            $key = $type->getKey();
            $keyed_types[$key] = $type;

            if ($type instanceof TNever) {
                $this->flags |= Union::EXPLICIT_NEVER;
            }

            $from_docblock = $from_docblock || $type->from_docblock;
        }

        $this->types = $keyed_types;
        $this->flags = $from_docblock ? $this->flags | Union::FROM_DOCBLOCK : $this->flags & ~Union::FROM_DOCBLOCK;

        return $this;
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
            foreach ($this->getLiteralStrings() as $key => $literal_string_type) {
                if (((StringRefinement::get($literal_string_type) ?? 0) & $refinements) === $refinements) {
                    unset($this->types[$key]);
                }
            }
            if ($refinements === 0) {
                // template class-strings stay, they are needed to infer their template
                foreach ($this->getTypedClassStrings() as $key => $typed_class_string) {
                    if (!$typed_class_string instanceof TTemplateParamClass) {
                        unset($this->types[$key]);
                    }
                }
            }
        } elseif ($type::class === TClassString::class && !$type->as_type && $type_key === 'class-string') {
            foreach ($this->getLiteralStrings() as $key => $literal_string_type) {
                if ($literal_string_type instanceof TLiteralClassString) {
                    unset($this->types[$key]);
                }
            }
            foreach ($this->getTypedClassStrings() as $key => $typed_class_string) {
                if (!$typed_class_string instanceof TTemplateParamClass
                    && str_starts_with($key, 'class-string<')
                ) {
                    unset($this->types[$key]);
                }
            }
        } elseif ($type instanceof TInt) {
            //we remove any literal that is already included in a wider type
            $int_type_in_range = null;
            foreach ($this->getLiteralInts() as $key => $literal_int_type) {
                $int_type_in_range ??= TIntRange::convertToIntRange($type);
                if ($int_type_in_range->contains($literal_int_type->value)) {
                    unset($this->types[$key]);
                }
            }
        } elseif ($type instanceof TFloat) {
            foreach ($this->getLiteralFloats() as $key => $_) {
                unset($this->types[$key]);
            }
        }

        $this->types[$type_key] = $type;
        if ($type instanceof TNever) {
            $this->flags |= Union::EXPLICIT_NEVER;
        }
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
            unset($this->types[$type_string]);

            $this->bustCache();

            return true;
        }

        $narrower_types = match ($type_string) {
            'string' => [
                ...$this->getLiteralStrings(),
                ...$this->getTypedClassStrings(),
                'class-string' => true,
                'interface-string' => true,
                'enum-string' => true,
                'trait-string' => true,
            ],
            'int' => $this->getLiteralInts(),
            'float' => $this->getLiteralFloats(),
            default => [],
        };

        foreach ($narrower_types as $key => $_) {
            $this->removeType($key);
        }

        return false;
    }

    public function setFromDocblock(bool $fromDocblock = true): self
    {
        $this->flags = $fromDocblock ? $this->flags | Union::FROM_DOCBLOCK : $this->flags & ~Union::FROM_DOCBLOCK;
        $this->flags &= ~Union::KIND_FROM_DOCBLOCK;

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
            $this->flags = (($this->flags & Union::IGNORE_NULLABLE_ISSUES) !== 0
                ? ($new_type->flags & Union::IGNORE_NULLABLE_ISSUES) !== 0 || !$new_type->isNullable()
                : ($new_type->flags & Union::IGNORE_NULLABLE_ISSUES) !== 0 && !$this->isNullable())
                    ? $this->flags | Union::IGNORE_NULLABLE_ISSUES
                    : $this->flags & ~Union::IGNORE_NULLABLE_ISSUES;
            $this->flags = (($this->flags & Union::IGNORE_FALSABLE_ISSUES) !== 0
                ? ($new_type->flags & Union::IGNORE_FALSABLE_ISSUES) !== 0 || !$new_type->isFalsable()
                : ($new_type->flags & Union::IGNORE_FALSABLE_ISSUES) !== 0 && !$this->isFalsable())
                    ? $this->flags | Union::IGNORE_FALSABLE_ISSUES
                    : $this->flags & ~Union::IGNORE_FALSABLE_ISSUES;

            foreach ($new_type->getAtomicTypes() as $key => $new_type_part) {
                if (!isset($this->types[$key])
                    || ($new_type_part instanceof Scalar
                        && $new_type_part::class === $this->types[$key]::class)
                ) {
                    $this->types[$key] = $new_type_part;
                } else {
                    $this->types[$key] = TypeCombiner::combine([$new_type_part, $this->types[$key]])->getSingleAtomic();
                }

                if ($this->types[$key] instanceof TNever) {
                    $this->flags |= Union::EXPLICIT_NEVER;
                }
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
