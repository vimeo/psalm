<?php

declare(strict_types=1);

namespace Psalm\Storage\Assertion;

use Override;
use Psalm\Storage\Assertion;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;

/**
 * @psalm-immutable
 * @api
 */
final class IsNotIdentical extends Assertion
{
    use UnserializeMemoryUsageSuppressionTrait;
    /**
     * @param ?string $comparand what the value is compared with, when its type has more than one value
     * @param bool $of_operands the assertion is on an operand of `$a !== $b`: it says nothing where the operands
     *  differ, and where they don't, the operand has the type
     * @param bool $is_negatable false for an equality assertion of a docblock (`=5`), which doesn't say anything where
     *  the condition is false
     */
    public function __construct(
        public readonly Atomic $type,
        public readonly ?string $comparand = null,
        public readonly bool $of_operands = false,
        public readonly bool $is_negatable = true,
    ) {
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function isNegation(): bool
    {
        return true;
    }

    #[Override]
    public function getNegation(): Assertion
    {
        return $this->is_negatable
            ? new IsIdentical($this->type, $this->comparand, $this->of_operands)
            : new Any();
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function hasEquality(): bool
    {
        return true;
    }

    public function __toString(): string
    {
        return '!=' . IsType::getTypeKey($this->type)
            . ($this->comparand === null ? '' : '@' . $this->comparand)
            . ($this->is_negatable ? '' : ' (one way)');
    }

    #[Override]
    public function getAtomicType(): ?Atomic
    {
        return $this->type;
    }

    /**
     * @return static
     */
    #[Override]
    public function setAtomicType(Atomic $type): self
    {
        return new static($type, $this->comparand, $this->of_operands, $this->is_negatable);
    }

    #[Override]
    public function isNegationOf(Assertion $assertion): bool
    {
        return $assertion instanceof IsIdentical
            && IsType::getTypeKey($this->type) === IsType::getTypeKey($assertion->type)
            && $this->comparand === $assertion->comparand;
    }
}
