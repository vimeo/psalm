<?php

declare(strict_types=1);

namespace Psalm\Storage\Assertion;

use Override;
use Psalm\Storage\Assertion;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Union;

/**
 * @psalm-immutable
 * @api
 */
final class InArray extends Assertion
{
    use UnserializeMemoryUsageSuppressionTrait;
    /**
     * @param ?string $haystack the array the value is looked up in
     * @param ?Union $always_held the values of $type that the array holds for sure: a value not in it is none of them
     */
    public function __construct(
        public readonly Union $type,
        public readonly ?string $haystack = null,
        public readonly ?Union $always_held = null,
    ) {
    }

    #[Override]
    public function getNegation(): NotInArray
    {
        return new NotInArray($this->type, $this->haystack, $this->always_held);
    }

    public function __toString(): string
    {
        return 'in-array-' . $this->type->getId()
            . ($this->always_held === null ? '' : '-holding-' . $this->always_held->getId())
            . ($this->haystack === null ? '' : '@' . $this->haystack);
    }

    #[Override]
    public function isNegationOf(Assertion $assertion): bool
    {
        return $assertion instanceof NotInArray
            && $this->type->getId() === $assertion->type->getId()
            && $this->always_held?->getId() === $assertion->always_held?->getId()
            && $this->haystack === $assertion->haystack;
    }
}
