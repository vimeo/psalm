<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Psalm\Type\Union;

/**
 * What is known of the "options" key given to a filter
 *
 * @psalm-immutable
 * @internal
 */
final readonly class FilterOptions
{
    /**
     * @param bool $default_possibly_undefined whether the "default" key may be absent
     * @param bool $has_unknown_bound whether a value may be out of the range because of a bound that isn't known
     * @param non-falsy-string|true|null $regexp true when it's set to a value that isn't known
     * @param '.'|','|true|null $decimal true when it's set to a value that isn't known
     */
    public function __construct(
        public ?Union $default = null,
        public bool $default_possibly_undefined = false,
        public float|int|null $min_range = null,
        public float|int|null $max_range = null,
        public bool $has_unknown_bound = false,
        public string|bool|null $regexp = null,
        public string|bool|null $decimal = null,
    ) {
    }

    public function isEmptyRange(): bool
    {
        return $this->min_range !== null && $this->max_range !== null && $this->min_range > $this->max_range;
    }

    /**
     * Whether the values from $min to $max are in the range, a null bound being infinite: null when some may not be
     */
    public function isInRange(float|int|null $min, float|int|null $max): ?bool
    {
        if (($this->min_range !== null && $max !== null && $max < $this->min_range)
            || ($this->max_range !== null && $min !== null && $min > $this->max_range)
        ) {
            return false;
        }

        return !$this->has_unknown_bound
            && ($this->min_range === null || ($min !== null && $min >= $this->min_range))
            && ($this->max_range === null || ($max !== null && $max <= $this->max_range))
            ? true
            : null;
    }
}
