<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

/**
 * denotes a template parameter that has been previously specified in a `@template` tag.
 *
 * @psalm-immutable
 * @api
 */
final class TTemplateParam extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;
    use HasIntersectionTrait;

    /**
     * @param array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties> $extra_types
     * @param ?Union $super the lower bound of the template (`@template T super Cat`) as the class the type is expanded
     *     for sees it, or null where the type isn't expanded yet, or the template has none. It is no part of what the
     *     type is, as the template has one lower bound.
     */
    public function __construct(
        public string $param_name,
        public Union $as,
        public string $defining_class,
        array $extra_types = [],
        bool $from_docblock = false,
        public ?Union $super = null,
    ) {
        $this->extra_types = $extra_types;
        parent::__construct($from_docblock);
    }

    /**
     * @return static
     */
    public function replaceAs(Union $as): self
    {
        if ($as === $this->as) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->as = $as;
        return $cloned;
    }

    /**
     * @return static
     */
    public function replaceSuper(?Union $super): self
    {
        if ($super === $this->super) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->super = $super;
        return $cloned;
    }

    /**
     * Whether the value can be null: the bound of the template and of every template it is intersected with has null
     * or is `mixed`, one of them has null, and it isn't intersected with a class (`T as ?Node` and `Node` give a Node)
     */
    public function canBeNull(): bool
    {
        return self::canEveryBoundBe($this->getIntersectedBounds(), 'null');
    }

    /**
     * Whether the value can be false, as canBeNull() tells about null
     */
    public function canBeFalse(): bool
    {
        return self::canEveryBoundBe($this->getIntersectedBounds(), 'false');
    }

    /**
     * The bounds of the template and of every template it is intersected with, or null when it is intersected with
     * another type, which is never null or false
     *
     * @return non-empty-list<Union>|null
     */
    public function getIntersectedBounds(): ?array
    {
        $bounds = [$this->as];

        foreach ($this->extra_types as $extra_type) {
            if (!$extra_type instanceof self) {
                return null;
            }

            $bounds[] = $extra_type->as;
        }

        return $bounds;
    }

    /**
     * @param non-empty-list<Union>|null $bounds
     * @param 'null'|'false' $type
     * @psalm-pure
     */
    private static function canEveryBoundBe(?array $bounds, string $type): bool
    {
        if ($bounds === null) {
            return false;
        }

        $has_type = false;

        foreach ($bounds as $bound) {
            if ($type === 'null' ? $bound->isNullable() : $bound->isFalsable()) {
                $has_type = true;
            } elseif (!self::isMixedBound($bound)) {
                return false;
            }
        }

        return $has_type;
    }

    /**
     * @psalm-pure
     */
    private static function isMixedBound(Union $bound): bool
    {
        foreach ($bound->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TMixed || $atomic instanceof TNonEmptyMixed) {
                return false;
            }
        }

        return true;
    }

    /**
     * The same template is a different type once narrowed: `T as Node` is not `T as U`.
     */
    #[Override]
    public function equals(Atomic $other_type, bool $ensure_source_equality): bool
    {
        return $other_type instanceof self
            && $other_type->param_name === $this->param_name
            && $other_type->defining_class === $this->defining_class
            && $other_type->as->equals($this->as, $ensure_source_equality, false)
            && $this->intersectionTypesEqual($other_type->extra_types, $ensure_source_equality);
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        if ($include_extra && $this->extra_types) {
            return $this->param_name . ':' . $this->defining_class . '&' . $this->getIntersectionTypesKey();
        }

        return $this->param_name . ':' . $this->defining_class;
    }

    #[Override]
    public function getAssertionString(): string
    {
        return $this->as->getId();
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        // a template of a callable type is declared by the callable it is in, which prints it
        if (CallableTemplates::isOwner($this->defining_class)) {
            return $exact ? $this->param_name . $this->getIntersectionTypesId($exact) : $this->param_name;
        }

        if (!$exact) {
            return $this->param_name;
        }

        if ($this->extra_types) {
            return '(' . $this->param_name . ':' . $this->defining_class . ' as ' . $this->as->getId($exact)
                . ')' . $this->getIntersectionTypesId($exact);
        }

        return $this->param_name . ':' . $this->defining_class . ' as ' . $this->as->getId($exact);
    }

    /**
     * @param  array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        if ($use_phpdoc_format) {
            return $this->as->toNamespacedString(
                $namespace,
                $aliased_classes,
                $this_class,
                true,
            );
        }

        $intersection_types = $this->getNamespacedIntersectionTypes(
            $namespace,
            $aliased_classes,
            $this_class,
            false,
        );

        return $this->param_name . $intersection_types;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['as', 'extra_types'];
    }

    /**
     * @return static
     */
    #[Override]
    public function replaceTemplateTypesWithArgTypes(
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): self {
        $intersection = $this->replaceIntersectionTemplateTypesWithArgTypes($template_result, $codebase);
        if ($intersection === null) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->extra_types = $intersection;
        return $cloned;
    }
}
