<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;

use function max;
use function min;

/**
 * Denotes an interval of integers between two bounds
 *
 * @psalm-immutable
 * @api
 */
final class TIntRange extends TInt
{
    public const BOUND_MIN = 'min';
    public const BOUND_MAX = 'max';

    public function __construct(
        public ?int $min_bound,
        public ?int $max_bound,
        bool $from_docblock = false,
        public ?string $dependent_list_key = null,
        // the id of the list this int is the count of
        public ?string $dependent_list_count = null,
    ) {
        parent::__construct($from_docblock);
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return 'int<' . ($this->min_bound ?? 'min') . ', ' . ($this->max_bound ?? 'max') . '>';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return 'int<' . ($this->min_bound ?? 'min') . ', ' . ($this->max_bound ?? 'max') . '>';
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
     * @param array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        return $use_phpdoc_format ?
            'int' :
            'int<' . ($this->min_bound ?? 'min') . ', ' . ($this->max_bound ?? 'max') . '>';
    }

    public function isPositive(): bool
    {
        return $this->min_bound !== null && $this->min_bound > 0;
    }

    public function isNegative(): bool
    {
        return $this->max_bound !== null && $this->max_bound < 0;
    }

    public function isPositiveOrZero(): bool
    {
        return $this->min_bound !== null && $this->min_bound >= 0;
    }

    public function isNegativeOrZero(): bool
    {
        return $this->max_bound !== null && $this->max_bound <= 0;
    }

    public function contains(int $i): bool
    {
        return ($this->min_bound === null || $this->min_bound <= $i)
            && ($this->max_bound === null || $this->max_bound >= $i);
    }

    /**
     * Returns true if every part of the Range is lesser than the given value
     */
    public function isLesserThan(int $i): bool
    {
        return $this->max_bound !== null && $this->max_bound < $i;
    }

    /**
     * Returns true if every part of the Range is greater than the given value
     */
    public function isGreaterThan(int $i): bool
    {
        return $this->min_bound !== null && $this->min_bound > $i;
    }

    /**
     * @psalm-pure
     */
    public static function getNewLowestBound(?int $bound1, ?int $bound2): ?int
    {
        if ($bound1 === null || $bound2 === null) {
            return null;
        }
        return min($bound1, $bound2);
    }

    /**
     * @psalm-pure
     */
    public static function getNewHighestBound(?int $bound1, ?int $bound2): ?int
    {
        if ($bound1 === null || $bound2 === null) {
            return null;
        }
        return max($bound1, $bound2);
    }

    /**
     * convert any int to its equivalent in int range
     *
     * @psalm-pure
     */
    public static function convertToIntRange(TInt $int_atomic): TIntRange
    {
        if ($int_atomic instanceof TIntRange) {
            return $int_atomic;
        }

        if ($int_atomic instanceof TLiteralInt) {
            return new TIntRange($int_atomic->value, $int_atomic->value);
        }

        return new TIntRange(null, null);
    }

    /**
     * The range between other bounds, still bound to the list it is a key or the count of: a narrower one is too
     *
     * @psalm-mutation-free
     */
    public function setBounds(?int $min_bound, ?int $max_bound): self
    {
        return new self($min_bound, $max_bound, false, $this->dependent_list_key, $this->dependent_list_count);
    }

    /**
     * @psalm-pure
     */
    public static function intersectIntRanges(TIntRange $int_range1, TIntRange $int_range2): ?TIntRange
    {
        if ($int_range1->min_bound === null || $int_range2->min_bound === null) {
            $new_min_bound = $int_range1->min_bound ?? $int_range2->min_bound;
        } else {
            $new_min_bound = self::getNewHighestBound($int_range1->min_bound, $int_range2->min_bound);
        }

        if ($int_range1->max_bound === null || $int_range2->max_bound === null) {
            $new_max_bound = $int_range1->max_bound ?? $int_range2->max_bound;
        } else {
            $new_max_bound = self::getNewLowestBound($int_range1->max_bound, $int_range2->max_bound);
        }

        if ($new_min_bound !== null && $new_max_bound !== null && $new_min_bound > $new_max_bound) {
            return null;
        }

        // some of the keys of a list are keys of it
        return new self(
            $new_min_bound,
            $new_max_bound,
            dependent_list_key: $int_range1->dependent_list_key ?? $int_range2->dependent_list_key,
            dependent_list_count: $int_range1->dependent_list_count ?? $int_range2->dependent_list_count,
        );
    }
}
