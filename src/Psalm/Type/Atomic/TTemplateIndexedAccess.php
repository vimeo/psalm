<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

/**
 * Represents `T[offset]`: what a template bound to an array gives at the offset
 *
 * @psalm-immutable
 * @api
 */
final class TTemplateIndexedAccess extends Atomic
{
    use IndexedAccessOperandTrait;
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param ?Union $as the array template or its bound, as in `value-of<T>`, which holds every `T[offset]`
     */
    public function __construct(
        public string $array_param_name,
        public Union $offset,
        public string $defining_class,
        bool $from_docblock = false,
        public ?Union $as = null,
    ) {
        parent::__construct($from_docblock);
    }

    /**
     * `value-of<T>`, which holds what `T[offset]` is, when the bound of `T` is known
     */
    public function getValueOf(): ?TTemplateValueOf
    {
        return $this->as === null
            ? null
            : new TTemplateValueOf($this->array_param_name, $this->defining_class, $this->as, $this->from_docblock);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['offset'];
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        // as for a template, the scope tells templates of the same name apart
        return $this->array_param_name . ':' . $this->defining_class . '[' . self::getOperandKey($this->offset) . ']';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return $this->array_param_name . '[' . self::printOperand($this->offset, $exact) . ']';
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
        $offset = self::printOperand($this->offset, true, $namespace, $aliased_classes, $this_class);

        return $this->array_param_name . '[' . $offset . ']';
    }

    /**
     * @param array<lowercase-string, string> $aliased_classes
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
     * @psalm-pure
     */
    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return false;
    }
}
