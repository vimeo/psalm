<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Union;

use function ksort;
use function max;

use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * @psalm-pure
 * @internal
 */
final class IntegerRangeComparator
{
    /**
     * This method is used to check if an integer range can be contained in another
     *
     * @psalm-pure
     */
    public static function isContainedBy(
        TIntRange $input_type_part,
        TIntRange $container_type_part,
    ): bool {
        return ($container_type_part->min_bound ?? PHP_INT_MIN) <= ($input_type_part->min_bound ?? PHP_INT_MIN)
            && ($container_type_part->max_bound ?? PHP_INT_MAX) >= ($input_type_part->max_bound ?? PHP_INT_MAX);
    }

    /**
     * This method is used to check if an integer range can be contained by multiple int types
     * Worst case scenario, the input is `int<-50,max>` and container is `-50|int<-49,50>|positive-int|57`
     *
     * @psalm-pure
     */
    public static function isContainedByUnion(
        TIntRange $input_type_part,
        Union $container_type,
    ): bool {
        $container_atomic_types = $container_type->getAtomicTypes();

        // `int` or `literal-int`
        if (isset($container_atomic_types['int'])) {
            return true;
        }

        $max_by_min = [];
        foreach ($container_atomic_types as $container_atomic_type) {
            if ($container_atomic_type instanceof TLiteralInt) {
                $min = $container_atomic_type->value;
                $max = $container_atomic_type->value;
            } elseif ($container_atomic_type instanceof TIntRange) {
                $min = $container_atomic_type->min_bound ?? PHP_INT_MIN;
                $max = $container_atomic_type->max_bound ?? PHP_INT_MAX;
            } else {
                continue;
            }

            $max_by_min[$min] = max($max, $max_by_min[$min] ?? $max);
        }

        ksort($max_by_min);

        $input_max = $input_type_part->max_bound ?? PHP_INT_MAX;
        $first_uncovered = $input_type_part->min_bound ?? PHP_INT_MIN;

        foreach ($max_by_min as $min => $max) {
            if ($min > $first_uncovered) {
                return false;
            }

            if ($max >= $input_max) {
                return true;
            }

            $first_uncovered = max($first_uncovered, $max + 1);
        }

        return false;
    }
}
