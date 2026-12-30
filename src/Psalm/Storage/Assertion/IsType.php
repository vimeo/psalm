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
     * @param ?string $comparand when set, the check that says the value is of some unknown type within $type (the `T`
     *  of a `Handler<covariant Node>`): not being of it says nothing
     * @param bool $from_docblock whether an `@psalm-assert-if-true` or `@psalm-assert-if-false` says so
     */
    public function __construct(
        public readonly Atomic $type,
        public readonly ?string $comparand = null,
        public readonly bool $from_docblock = false,
    ) {
    }

    #[Override]
    public function getNegation(): IsNotType
    {
        return new IsNotType($this->type, $this->comparand, $this->from_docblock);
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
    public function getAtomicType(): Atomic
    {
        return $this->type;
    }

    #[Override]
    public function setAtomicType(Atomic $type): static
    {
        return new self($type, $this->comparand, $this->from_docblock);
    }

    #[Override]
    public function isNegationOf(Assertion $assertion): bool
    {
        return $assertion instanceof IsNotType
            && self::getTypeKey($this->type) === self::getTypeKey($assertion->type)
            && $this->comparand === $assertion->comparand;
    }
}
