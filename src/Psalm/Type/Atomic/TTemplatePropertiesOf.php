<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

/**
 * Represents the type used when using TPropertiesOf when the type of the array is a template
 *
 * @psalm-immutable
 * @api
 */
final class TTemplatePropertiesOf extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;
    /**
     * @param TPropertiesOf::VISIBILITY_*|null $visibility_filter
     */
    public function __construct(
        public string $param_name,
        public string $defining_class,
        public TTemplateParam $as,
        public ?int $visibility_filter,
        bool $from_docblock = false,
    ) {
        parent::__construct($from_docblock);
    }

    /**
     * Its key leaves out the bound of the template, which a condition may have narrowed
     */
    #[Override]
    public function equals(Atomic $other_type, bool $ensure_source_equality): bool
    {
        return $other_type instanceof self
            && $other_type->getKey() === $this->getKey()
            && $other_type->as->equals($this->as, $ensure_source_equality);
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        // as for a template, the scope tells templates of the same name apart
        return TPropertiesOf::tokenNameForFilter($this->visibility_filter)
            . '<' . $this->param_name . ':' . $this->defining_class . '>';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        if (!$exact) {
            return TPropertiesOf::tokenNameForFilter($this->visibility_filter) . '<' . $this->param_name . '>';
        }

        return TPropertiesOf::tokenNameForFilter($this->visibility_filter) . '<' . $this->as->getId($exact) . '>';
    }

    /**
     * @param  array<lowercase-string, string> $aliased_classes
     * @psalm-pure
     */
    #[Override]
    public function toPhpString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        int $analysis_php_version_id,
    ): string {
        return 'array';
    }

    #[Override]
    public function replaceTemplateTypesWithArgTypes(
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): static {
        $param = new TTemplateParam(
            $this->as->param_name,
            TemplateInferredTypeReplacer::replace(
                new Union([$this->as]),
                $template_result,
                $codebase,
            ),
            $this->as->defining_class,
        );
        if ($param->as === $this->as->as) {
            return $this;
        }
        return new self(
            $this->param_name,
            $this->defining_class,
            $param,
            $this->visibility_filter,
        );
    }

    /**
     * Written with its template, not the bound of the template
     *
     * @param array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        return TPropertiesOf::tokenNameForFilter($this->visibility_filter) . '<' . $this->param_name . '>';
    }
}
