<?php

declare(strict_types=1);

namespace Psalm\Tests\fixtures\Algebra;

use Override;
use Psalm\Storage\Assertion;

/**
 * Counts how many times it is compared with another one, and how many times it is negated
 */
final class CountingAssertion extends Assertion
{
    private static int $comparisons = 0;

    private static int $negations = 0;

    public function __construct(private readonly string $name, private readonly bool $negated = false)
    {
    }

    public static function resetComparisons(): void
    {
        self::$comparisons = 0;
    }

    public static function getComparisons(): int
    {
        return self::$comparisons;
    }

    public static function resetNegations(): void
    {
        self::$negations = 0;
    }

    public static function getNegations(): int
    {
        return self::$negations;
    }

    #[Override]
    public function getNegation(): Assertion
    {
        self::$negations++;

        return new self($this->name, !$this->negated);
    }

    #[Override]
    public function isNegationOf(Assertion $assertion): bool
    {
        self::$comparisons++;

        return $assertion instanceof self
            && $assertion->name === $this->name
            && $assertion->negated !== $this->negated;
    }

    #[Override]
    public function __toString(): string
    {
        return ($this->negated ? '!' : '') . $this->name;
    }
}
