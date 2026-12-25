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
final class IsNotType extends Assertion
{
    use UnserializeMemoryUsageSuppressionTrait;
    /**
     * @param ?string $comparand see {@see IsType}: not being of a type that is not known says nothing
     */
    public function __construct(public readonly Atomic $type, public readonly ?string $comparand = null)
    {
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
        return new IsType($this->type, $this->comparand);
    }

    public function __toString(): string
    {
        return '!' . IsType::getTypeKey($this->type) . ($this->comparand === null ? '' : '@' . $this->comparand);
    }

    #[Override]
    public function hasEquality(): bool
    {
        return $this->comparand !== null;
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
        return new static($type, $this->comparand);
    }

    #[Override]
    public function isNegationOf(Assertion $assertion): bool
    {
        return $assertion instanceof IsType
            && IsType::getTypeKey($this->type) === IsType::getTypeKey($assertion->type)
            && $this->comparand === $assertion->comparand;
    }
}
