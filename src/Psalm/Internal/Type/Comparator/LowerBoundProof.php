<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\Comparator;

use Psalm\Codebase;
use Psalm\Type\Union;

/**
 * A comparison proving that a type contains a lower bound (`@template T super Cat`) whatever its templates stand for.
 * While one runs, AtomicTypeComparator reads a template as containing only itself and what its own lower bound
 * contains, not what its upper bound allows. A comparison that holds only by a coercion proves nothing.
 *
 * @internal
 */
final class LowerBoundProof
{
    /**
     * How many proofs are running, one within another
     */
    private static int $depth = 0;

    /**
     * A comparison that holds only by constraining a type variable (of an object created without type arguments) only
     * records that constraint: it proves nothing either
     */
    public static function isContainedBy(Codebase $codebase, Union $input_type, Union $container_type): bool
    {
        self::$depth++;
        $result = new TypeComparisonResult();

        try {
            return UnionTypeComparator::isContainedBy(
                $codebase,
                $input_type,
                $container_type,
                false,
                false,
                $result,
                false,
                false,
            )
                && !$result->type_coerced
                && !$result->to_string_cast
                && !$result->callable_by_reference_mismatch
                && !$result->type_variable_lower_bounds
                && !$result->type_variable_upper_bounds;
        } finally {
            self::$depth--;
        }
    }

    /**
     * @psalm-capabilities read-globals
     */
    public static function isRunning(): bool
    {
        return self::$depth > 0;
    }
}
