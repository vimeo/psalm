<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

/**
 * Represents `X[offset]`: what the type `X` gives at the offset, until the templates, class constants and type
 * aliases it depends on are known. `T[offset]` with a template `T` alone is a {@see TTemplateIndexedAccess}.
 *
 * @psalm-immutable
 * @api
 */
final class TIndexedAccess extends Atomic
{
    use IndexedAccessOperandTrait;
    use UnserializeMemoryUsageSuppressionTrait;

    public function __construct(
        public Union $array_type,
        public Union $offset,
        bool $from_docblock = false,
    ) {
        parent::__construct($from_docblock);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['array_type', 'offset'];
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return '(' . self::getOperandKey($this->array_type) . ')[' . self::getOperandKey($this->offset) . ']';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return $this->printArrayType(self::printOperand($this->array_type, $exact))
            . '[' . self::printOperand($this->offset, $exact) . ']';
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
        return $this->printArrayType(
            self::printOperand($this->array_type, true, $namespace, $aliased_classes, $this_class),
        ) . '[' . self::printOperand($this->offset, true, $namespace, $aliased_classes, $this_class) . ']';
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

    /**
     * @return static
     */
    public function setTypes(Union $array_type, Union $offset): self
    {
        if ($array_type === $this->array_type && $offset === $this->offset) {
            return $this;
        }

        $cloned = clone $this;
        $cloned->array_type = $array_type;
        $cloned->offset = $offset;

        return $cloned;
    }

    /**
     * `[` binds to the type before it: only a shape, a generic array, a type alias or another offset stands there
     * without parentheses
     */
    private function printArrayType(string $array_type): string
    {
        $atomic_type = $this->array_type->isSingleAtomic() ? $this->array_type->getSingleAtomic() : null;

        return ($atomic_type instanceof TKeyedArray && !$atomic_type->hasDisjointMembers())
            || $atomic_type instanceof TArray
            || $atomic_type instanceof TTypeAlias
            || $atomic_type instanceof TClassConstant
            || $atomic_type instanceof self
            || $atomic_type instanceof TTemplateIndexedAccess
            ? $array_type
            : '(' . $array_type . ')';
    }
}
