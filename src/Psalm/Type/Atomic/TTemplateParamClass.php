<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Type;
use Psalm\Type\Union;

use function array_map;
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
     * @param ?non-empty-list<TNamedObject> $narrowed_bounds the classes of a template bounded by several (`T of A|B`)
     *     an assertion narrowed the class-string to, null until one does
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
                ?? ($this->as_type ? $this->as_type->getId($exact) : $this->as)) . '>';
    }

    /**
     * The class-string of the template with the template it is bounded by replaced by $bound
     */
    public function replaceTemplateBound(Union $bound): self
    {
        $bound_atomic_type = $bound->isSingleAtomic() ? $bound->getSingleAtomic() : null;
        $bound_template = $bound_atomic_type instanceof TTemplateParam ? $bound_atomic_type : null;

        // the class a template bound stands for is the one its own bound names
        $bound_class = $bound_template !== null
            ? ($bound_template->as->isSingleAtomic() ? $bound_template->as->getSingleAtomic() : null)
            : $bound_atomic_type;

        if (!$bound_class instanceof TNamedObject) {
            $bound_class = null;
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
                $this->as_type !== null => new Union([$this->as_type]),
                default => Type::getObject(),
            },
            $this->defining_class,
        );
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
        if ($this->is_interface || $this->is_enum) {
            return $this->getKind() . '<' . $this->param_name . '>';
        }

        return $this->param_name . '::class';
    }

    /**
     * @psalm-mutation-free
     */
    private function getKind(): string
    {
        if ($this->is_interface) {
            return 'interface-string';
        }

        return $this->is_enum ? 'enum-string' : 'class-string';
    }
}
