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
 * Internal representation of a conditional return type in phpdoc. For example ($param1 is int ? int : string)
 *
 * @psalm-immutable
 * @api
 */
final class TConditional extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;
    public function __construct(
        public string $param_name,
        public string $defining_class,
        public Union $as_type,
        public Union $conditional_type,
        public Union $if_type,
        public Union $else_type,
        bool $from_docblock = false,
        /** The type the condition is on, when it isn't the template, as `value-of<T>` in `value-of<T> is string` */
        public ?Union $subject_type = null,
        /**
         * Whether a value of the condition may still be of the else branch: the condition is wider than the value it
         * stands for, as `string` for a `static::NAME` a subclass may override
         */
        public bool $is_condition_widened = false,
    ) {
        parent::__construct($from_docblock);
    }

    public function setTypes(
        ?Union $as_type,
        ?Union $conditional_type = null,
        ?Union $if_type = null,
        ?Union $else_type = null,
    ): self {
        $as_type ??= $this->as_type;
        $conditional_type ??= $this->conditional_type;
        $if_type ??= $this->if_type;
        $else_type ??= $this->else_type;

        if ($as_type === $this->as_type
            && $conditional_type === $this->conditional_type
            && $if_type === $this->if_type
            && $else_type === $this->else_type
        ) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->as_type = $as_type;
        $cloned->conditional_type = $conditional_type;
        $cloned->if_type = $if_type;
        $cloned->else_type = $else_type;
        return $cloned;
    }

    public function setIsConditionWidened(): self
    {
        if ($this->is_condition_widened) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->is_condition_widened = true;
        return $cloned;
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return 'TConditional<'
            . ($this->subject_type !== null
                ? $this->subject_type->getId()
                : $this->param_name . ':' . $this->defining_class)
            . ' is ' . $this->conditional_type->getId()
            . ' ? ' . $this->if_type->getId()
            . ' : ' . $this->else_type->getId()
            . '>';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getAssertionString(): string
    {
        return '';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return '('
            . ($this->subject_type !== null ? $this->subject_type->getId($exact) : $this->param_name)
            . ' is ' . $this->conditional_type->getId($exact)
            . ' ? ' . $this->if_type->getId($exact)
            . ' : ' . $this->else_type->getId($exact)
            . ')';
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
     * @param array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        if ($use_phpdoc_format) {
            return '';
        }

        $to_string = static fn(Union $type): string => $type->toNamespacedString(
            $namespace,
            $aliased_classes,
            $this_class,
            false,
        );

        return '('
            . ($this->subject_type !== null ? $to_string($this->subject_type) : $this->param_name)
            . ' is ' . $to_string($this->conditional_type)
            . ' ? ' . $to_string($this->if_type)
            . ' : ' . $to_string($this->else_type)
            . ')';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['subject_type', 'conditional_type', 'if_type', 'else_type'];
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
        $conditional = TemplateInferredTypeReplacer::replace(
            $this->conditional_type,
            $template_result,
            $codebase,
        );
        if ($conditional === $this->conditional_type) {
            return $this;
        }
        return new static(
            $this->param_name,
            $this->defining_class,
            $this->as_type,
            $conditional,
            $this->if_type,
            $this->else_type,
            $this->from_docblock,
            $this->subject_type,
            $this->is_condition_widened,
        );
    }
}
