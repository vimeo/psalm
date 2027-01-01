<?php

declare(strict_types=1);

namespace Psalm\Storage\Assertion;

use Override;
use Psalm\Storage\Assertion;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TString;

use function array_map;
use function implode;

/**
 * The value passes a `ctype_*()` check: it is a string of $string_type, or an int of one of $int_ranges (PHP reads an
 * int from -128 to 255 as the code of a character, and any other int as its decimal digits). It can't carry
 * $removed_taints, that need other characters.
 *
 * @psalm-immutable
 * @api
 */
final class PassesCtype extends Assertion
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

    #[Override]
    public function getNegation(): FailsCtype
    {
        return new FailsCtype($this->string_type, $this->int_ranges, $this->removed_taints);
    }

    public function __toString(): string
    {
        $types = array_map(
            static fn(Atomic $type): string => $type->getId(),
            [...$this->int_ranges, $this->string_type],
        );

        return implode('|', $types);
    }

    #[Override]
    public function isNegationOf(Assertion $assertion): bool
    {
        return $assertion instanceof FailsCtype && (string) $assertion === '!' . (string) $this;
    }
}
