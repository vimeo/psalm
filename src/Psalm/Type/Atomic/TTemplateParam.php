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

use function implode;
use function str_starts_with;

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
     */
    public function __construct(
        public string $param_name,
        public Union $as,
        public string $defining_class,
        array $extra_types = [],
        bool $from_docblock = false,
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
            return $this->param_name . ':' . $this->defining_class . '&' . implode('&', $this->extra_types);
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
        if (str_starts_with($this->defining_class, CallableTemplates::OWNER_PREFIX)) {
            $name = CallableTemplates::getPrintedName($this->param_name, $this->defining_class);

            return $exact ? $name . $this->getIntersectionTypesId($exact) : $name;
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
     * @param array<lowercase-string, string> $aliased_classes
     * @return null
     * @psalm-pure
     */
    #[Override]
    public function toPhpString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        int $analysis_php_version_id,
    ): ?string {
        return null;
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

        return (str_starts_with($this->defining_class, CallableTemplates::OWNER_PREFIX)
            ? CallableTemplates::getPrintedName($this->param_name, $this->defining_class)
            : $this->param_name) . $intersection_types;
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
     * @psalm-pure
     */
    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return false;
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
        if (!$intersection) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->extra_types = $intersection;
        return $cloned;
    }
}
