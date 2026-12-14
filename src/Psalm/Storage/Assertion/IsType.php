<?php

declare(strict_types=1);

namespace Psalm\Storage\Assertion;

use Override;
use Psalm\Storage\Assertion;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TLiteralString;

use function mb_strlen;

/**
 * @psalm-immutable
 * @api
 */
final class IsType extends Assertion
{
    use UnserializeMemoryUsageSuppressionTrait;
    /**
     * @param ?string $comparand the check that says the value is of a type within $type that is not known (the `T` of
     *  a `Handler<covariant Node>`), null when $type is the type checked: the negation says nothing then
     */
    public function __construct(public readonly Atomic $type, public readonly ?string $comparand = null)
    {
    }

    #[Override]
    public function getNegation(): Assertion
    {
        return new IsNotType($this->type, $this->comparand);
    }

    public function __toString(): string
    {
        return self::getTypeKey($this->type) . ($this->comparand === null ? '' : '@' . $this->comparand);
    }

    #[Override]
    public function hasEquality(): bool
    {
        return $this->comparand !== null;
    }

    /**
     * The id of the type, but with the whole of a literal string that the id would cut short
     *
     * @internal
     * @psalm-pure
     */
    public static function getTypeKey(Atomic $type): string
    {
        return $type instanceof TLiteralString && mb_strlen($type->value) > 80
            ? $type->getAssertionString()
            : $type->getId();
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
        return $assertion instanceof IsNotType
            && self::getTypeKey($this->type) === self::getTypeKey($assertion->type)
            && $this->comparand === $assertion->comparand;
    }
}
