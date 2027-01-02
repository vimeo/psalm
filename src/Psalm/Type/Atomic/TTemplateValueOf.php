<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

/**
 * Represents the type used when using TValueOf when the type of the array or enum is a template
 *
 * @psalm-immutable
 * @api
 */
final class TTemplateValueOf extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;
    public function __construct(
        public string $param_name,
        public string $defining_class,
        public Union $as,
        bool $from_docblock = false,
    ) {
        parent::__construct($from_docblock);
    }

    /**
     * Its key leaves out the bound, which a condition may have narrowed: `value-of<T as array<string, int>>` is not
     * `value-of<T as array<array-key, int>>`
     */
    #[Override]
    public function equals(Atomic $other_type, bool $ensure_source_equality): bool
    {
        return $other_type instanceof self
            && $other_type->param_name === $this->param_name
            && $other_type->defining_class === $this->defining_class
            && $other_type->as->equals($this->as, $ensure_source_equality, false);
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        // as for a template, the scope tells templates of the same name apart
        return 'value-of<' . $this->param_name . ':' . $this->defining_class . '>';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        // a template of a callable type is declared by the callable it is in, which prints it
        if (!$exact || CallableTemplates::isOwner($this->defining_class)) {
            return 'value-of<' . $this->param_name . '>';
        }

        return 'value-of<' . $this->as->getId($exact) . '>';
    }

    /**
     * @param array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        return 'value-of<' . $this->param_name . '>';
    }

    /**
     * @return static|TMixed
     */
    #[Override]
    public function replaceTemplateTypesWithArgTypes(
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): Atomic {
        $as = TemplateInferredTypeReplacer::replace(
            $this->as,
            $template_result,
            $codebase,
        );
        $mixed = $as->getAtomicTypes()['mixed'] ?? null;
        if ($mixed !== null) {
            return $mixed;
        }
        if ($as === $this->as) {
            return $this;
        }
        return new self(
            $this->param_name,
            $this->defining_class,
            $as,
        );
    }
}
