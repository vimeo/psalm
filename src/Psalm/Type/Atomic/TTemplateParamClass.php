<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Type;
use Psalm\Type\Union;

use function array_map;
use function array_shift;
use function array_values;
use function count;
use function implode;

/**
 * Denotes a `class-string` corresponding to a template parameter previously specified in a `@template` tag.
 *
 * @psalm-immutable
 * @api
 */
final class TTemplateParamClass extends TClassString
{
    /**
     * @param ?TTemplateParam $template_bound the template the template is bounded by (`@template C of U`), whose
     *     bound gives $as and $as_type
     * @param ?non-empty-list<TNamedObject> $narrowed_bounds the classes an assertion narrowed the class-string to, of
     *     the bound of its template (`T of A|B`) or within it, null until one does
     */
    public function __construct(
        public string $param_name,
        string $as,
        ?TNamedObject $as_type,
        public string $defining_class,
        bool $from_docblock = false,
        bool $is_interface = false,
        bool $is_enum = false,
        public ?TTemplateParam $template_bound = null,
        public ?array $narrowed_bounds = null,
        public ?Union $union_bound = null,
    ) {
        parent::__construct(
            $as,
            $as_type,
            false,
            $is_interface,
            $is_enum,
            $from_docblock,
        );
    }

    /**
     * The class-string of a template bounded by another template (`@template C of U`), null for any other template
     *
     * @psalm-pure
     */
    public static function ofTemplateBoundedByTemplate(
        TTemplateParam $template,
        bool $from_docblock = false,
        bool $is_interface = false,
        bool $is_enum = false,
    ): ?self {
        $bound = $template->as->isSingleAtomic() ? $template->as->getSingleAtomic() : null;

        if (!$bound instanceof TTemplateParam) {
            return null;
        }

        $bound_class = $bound->as->isSingleAtomic() ? $bound->as->getSingleAtomic() : null;

        if (!$bound_class instanceof TNamedObject) {
            $bound_class = null;
        }

        return new self(
            $template->param_name,
            $bound_class->value ?? 'object',
            $bound_class,
            $template->defining_class,
            $from_docblock,
            $is_interface,
            $is_enum,
            $bound,
        );
    }

    /**
     * The class-string of a template parameter, preserving template and union bounds
     *
     * @psalm-pure
     */
    public static function ofTemplate(
        TTemplateParam $template,
        bool $from_docblock = false,
        bool $is_interface = false,
        bool $is_enum = false,
    ): self {
        $bounded_by_template = self::ofTemplateBoundedByTemplate(
            $template,
            $from_docblock,
            $is_interface,
            $is_enum,
        );

        if ($bounded_by_template !== null) {
            return $bounded_by_template;
        }

        $as_type = null;
        $union_bound = null;

        if ($template->as->isSingleAtomic()) {
            $bound = $template->as->getSingleAtomic();
            if ($bound instanceof TNamedObject) {
                $as_type = $bound;
            }
        } elseif (!$template->as->hasMixed() && !$template->as->hasObject()) {
            $union_parts = [];

            foreach ($template->as->getAtomicTypes() as $atomic) {
                if ($atomic instanceof TNamedObject || $atomic instanceof TTemplateParam) {
                    $union_parts[] = $atomic;
                }
            }

            if (count($union_parts) === 1 && $union_parts[0] instanceof TNamedObject) {
                $as_type = $union_parts[0];
            } elseif (count($union_parts) > 1) {
                $union_bound = new Union($union_parts);
            }
        }

        return new self(
            $template->param_name,
            $as_type->value ?? 'object',
            $as_type,
            $template->defining_class,
            $from_docblock,
            $is_interface,
            $is_enum,
            union_bound: $union_bound,
        );
    }

    /**
     * The union bound of this template class-string, whether directly declared, narrowed to multiple classes, or
     * inherited through a template bound (`T of U` where `U of A|B`), null when single-class or unbounded
     */
    public function getEffectiveUnionBound(): ?Union
    {
        if ($this->narrowed_bounds !== null) {
            return count($this->narrowed_bounds) > 1 ? new Union($this->narrowed_bounds) : null;
        }

        if ($this->union_bound !== null) {
            return $this->union_bound;
        }

        if ($this->template_bound === null) {
            return null;
        }

        $bound = $this->template_bound;

        while ($bound->as->isSingleAtomic()) {
            $single = $bound->as->getSingleAtomic();
            if (!$single instanceof TTemplateParam) {
                return null;
            }
            $bound = $single;
        }

        if ($bound->as->hasMixed() || $bound->as->hasObject()) {
            return null;
        }

        $union_parts = [];

        foreach ($bound->as->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TNamedObject || $atomic instanceof TTemplateParam) {
                $union_parts[] = $atomic;
            }
        }

        return count($union_parts) > 1 ? new Union($union_parts) : null;
    }

    /**
     * The concrete classes this template class-string is bounded by, null when unbounded or not purely named objects
     *
     * @return ?non-empty-list<TNamedObject>
     */
    public function getBoundNamedObjects(): ?array
    {
        if ($this->narrowed_bounds !== null) {
            return $this->narrowed_bounds;
        }

        if ($this->as_type !== null) {
            return [$this->as_type];
        }

        $union_bound = $this->getEffectiveUnionBound();

        if ($union_bound === null) {
            return null;
        }

        $named_objects = [];
        $queue = array_values($union_bound->getAtomicTypes());

        while ($queue !== []) {
            $part = array_shift($queue);

            if ($part instanceof TNamedObject) {
                $named_objects[] = $part;
                continue;
            }

            if ($part instanceof TTemplateParam) {
                if ($part->as->hasMixed() || $part->as->hasObject()) {
                    return null;
                }
                foreach ($part->as->getAtomicTypes() as $nested) {
                    $queue[] = $nested;
                }
                continue;
            }

            return null;
        }

        return $named_objects !== [] ? $named_objects : null;
    }

    /**
     * The classes the class-string can name when its template is bounded by several, null when it names the class of
     * $as_type
     *
     * @param ?Union $declared_bound the bound the template is declared with
     * @return ?non-empty-list<TNamedObject>
     */
    public function getBoundClasses(?Union $declared_bound): ?array
    {
        if ($this->narrowed_bounds !== null) {
            return $this->narrowed_bounds;
        }

        $declared_bound ??= $this->union_bound;

        if ($declared_bound === null || $declared_bound->isSingleAtomic()) {
            return null;
        }

        $classes = [];

        foreach ($declared_bound->getAtomicTypes() as $bound_part) {
            if (!$bound_part instanceof TNamedObject) {
                return null;
            }

            $classes[] = $bound_part;
        }

        return $classes;
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return $this->getKind() . '<' . $this->param_name . ':' . $this->defining_class . '>';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        // a template of a callable type is declared by the callable it is in, which prints it
        if (CallableTemplates::isOwner($this->defining_class)) {
            return $this->getKind() . '<' . $this->param_name . '>';
        }

        // one an assertion narrowed to some of the classes of the bound (`is`) is not the one that may name any of
        // them, which is named after the first (`as`)
        if ($this->template_bound === null && $this->narrowed_bounds !== null) {
            return $this->getKind() . '<' . $this->param_name . ':' . $this->defining_class . ' is '
                . implode('|', array_map(
                    static fn(TNamedObject $bound): string => $bound->getId($exact),
                    $this->narrowed_bounds,
                )) . '>';
        }

        return $this->getKind() . '<' . $this->param_name . ':' . $this->defining_class
            . ' as ' . ($this->template_bound?->getId($exact)
                ?? $this->union_bound?->getId($exact)
                ?? ($this->as_type ? $this->as_type->getId($exact) : $this->as)) . '>';
    }

    /**
     * The class-string as one that may name any class of the bound its template is declared with, which $as_type
     * gives only the first of when there are several (`T of A|B`)
     *
     * @param ?Union $declared_bound the bound the template is declared with
     */
    public function withEveryBoundClass(?Union $declared_bound): self
    {
        if ($this->narrowed_bounds !== null || $this->template_bound !== null) {
            return $this;
        }

        $bound_classes = $this->getBoundClasses($declared_bound);

        if ($bound_classes === null) {
            return $this;
        }

        return new self(
            $this->param_name,
            $this->as,
            $this->as_type,
            $this->defining_class,
            $this->from_docblock,
            $this->is_interface,
            $this->is_enum,
            narrowed_bounds: $bound_classes,
        );
    }

    /**
     * The class-string of the template with the template it is bounded by replaced by $bound
     */
    public function replaceTemplateBound(Union $bound): self
    {
        $bound_atomic_type = $bound->isSingleAtomic() ? $bound->getSingleAtomic() : null;
        $bound_template = $bound_atomic_type instanceof TTemplateParam ? $bound_atomic_type : null;
        $union_bound = null;

        if ($bound_atomic_type === null && !$bound->hasMixed() && !$bound->hasObject()) {
            $union_parts = [];

            foreach ($bound->getAtomicTypes() as $atomic) {
                if ($atomic instanceof TNamedObject || $atomic instanceof TTemplateParam) {
                    $union_parts[] = $atomic;
                }
            }

            if (count($union_parts) === 1) {
                $bound_atomic_type = $union_parts[0];
                $bound_template = $bound_atomic_type instanceof TTemplateParam ? $bound_atomic_type : null;
            } elseif ($union_parts !== []) {
                $union_bound = new Union($union_parts);
            }
        }

        // the class a template bound stands for is the one its own bound names
        $bound_class = $bound_atomic_type;
        $extra_types = [];

        while ($bound_class instanceof TTemplateParam) {
            $extra_types += $bound_class->extra_types;
            $bound_class = $bound_class->as->isSingleAtomic() ? $bound_class->as->getSingleAtomic() : null;
        }

        if (!$bound_class instanceof TNamedObject) {
            $bound_class = null;
        } elseif ($extra_types !== []) {
            $bound_class = $bound_class->setIntersectionTypes($bound_class->extra_types + $extra_types);
        }

        return new self(
            $this->param_name,
            $bound_class->value ?? 'object',
            $bound_class,
            $this->defining_class,
            $this->from_docblock,
            $this->is_interface,
            $this->is_enum,
            $bound_template,
            union_bound: $union_bound,
        );
    }

    /**
     * The template the class-string names, as the type of an object of the class
     */
    public function getTemplateParam(): TTemplateParam
    {
        return new TTemplateParam(
            $this->param_name,
            match (true) {
                $this->template_bound !== null => new Union([$this->template_bound]),
                $this->narrowed_bounds !== null => new Union($this->narrowed_bounds),
                $this->union_bound !== null => $this->union_bound,
                $this->as_type !== null => new Union([$this->as_type]),
                default => Type::getObject(),
            },
            $this->defining_class,
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['as_type', 'union_bound'];
    }

    #[Override]
    public function getAssertionString(): string
    {
        return 'class-string<' . $this->param_name . '>';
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
        return $this->getKind() . '<' . $this->param_name . '>';
    }
}
