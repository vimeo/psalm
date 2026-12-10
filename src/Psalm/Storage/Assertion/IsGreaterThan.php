<?php

declare(strict_types=1);

namespace Psalm\Storage\Assertion;

use Override;
use Psalm\Storage\Assertion;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

/**
 * @psalm-immutable
 * @api
 */
final class IsGreaterThan extends Assertion
{
    use UnserializeMemoryUsageSuppressionTrait;
    /**
     * @param bool $is_negatable false when the assertion is only implied by the condition rather than
     *                           equivalent to it (e.g. derived from the bounds of another int range operand),
     *                           so its negation must not be applied when the condition is false
     * @param bool $from_docblock true when the bound is only known from a docblock type
     */
    public function __construct(
        public readonly int $value,
        public readonly bool $is_negatable = true,
        public readonly bool $from_docblock = false,
    ) {
    }

    #[Override]
    public function getNegation(): Assertion
    {
        return $this->is_negatable ? new IsLessThanOrEqualTo($this->value, true, $this->from_docblock) : new Any();
    }

    #[Override]
    public function hasEquality(): bool
    {
        return !$this->is_negatable;
    }

    public function __toString(): string
    {
        return ($this->is_negatable ? '' : '=') . '>' . $this->value;
    }

    #[Override]
    public function isNegationOf(Assertion $assertion): bool
    {
        return $assertion instanceof IsLessThanOrEqualTo
            && $this->is_negatable
            && $assertion->is_negatable
            && $this->value === $assertion->value;
    }

    /**
     * @psalm-pure
     */
    public function doesFilterNullOrFalse(): bool
    {
        // null and false compare as bools, and false is greater than nothing, whatever the other operand is
        return true;
    }
}
