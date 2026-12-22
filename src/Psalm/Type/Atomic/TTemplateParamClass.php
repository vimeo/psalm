<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Type;
use Psalm\Type\Union;

use function count;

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

        return $this->getKind() . '<' . $this->param_name . ':' . $this->defining_class
            . ' as ' . ($this->template_bound?->getId($exact)
                ?? $this->union_bound?->getId($exact)
                ?? ($this->as_type ? $this->as_type->getId($exact) : $this->as)) . '>';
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
            $union_bound,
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
