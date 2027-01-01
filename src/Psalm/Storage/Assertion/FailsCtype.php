<?php

declare(strict_types=1);

namespace Psalm\Storage\Assertion;

use Override;
use Psalm\Storage\Assertion;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TString;

/**
 * The value fails a `ctype_*()` check (see PassesCtype). It says nothing of the type: a string of $string_type may
 * fail the check ("-5" is a numeric-string).
 *
 * @psalm-immutable
 * @api
 */
final class FailsCtype extends Assertion
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param non-empty-list<TIntRange> $int_ranges
     */
    public function __construct(
        public readonly TString $string_type,
        public readonly array $int_ranges,
        public readonly int $removed_taints = 0,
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
    public function getNegation(): PassesCtype
    {
        return new PassesCtype($this->string_type, $this->int_ranges, $this->removed_taints);
    }

    public function __toString(): string
    {
        return '!' . (string) $this->getNegation();
    }

    #[Override]
    public function isNegationOf(Assertion $assertion): bool
    {
        return $assertion instanceof PassesCtype && (string) $this === '!' . (string) $assertion;
    }
}
