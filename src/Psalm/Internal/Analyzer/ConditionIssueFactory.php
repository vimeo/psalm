<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Psalm\CodeLocation;
use Psalm\Issue\DocblockTypeContradiction;
use Psalm\Issue\RedundantCondition;
use Psalm\Issue\RedundantConditionGivenDocblockType;
use Psalm\Issue\TypeDoesNotContainType;

/**
 * @psalm-pure
 * @internal
 */
final class ConditionIssueFactory
{
    /**
     * The issue of a condition that always holds (redundant) or never does
     *
     * @param bool $from_docblock whether only a docblock says so
     * @psalm-pure
     */
    public static function create(
        bool $redundant,
        bool $from_docblock,
        string $message,
        CodeLocation $code_location,
        string $dupe_key,
    ): RedundantConditionGivenDocblockType|RedundantCondition|DocblockTypeContradiction|TypeDoesNotContainType {
        if ($redundant) {
            return $from_docblock
                ? new RedundantConditionGivenDocblockType($message, $code_location, $dupe_key)
                : new RedundantCondition($message, $code_location, $dupe_key);
        }

        return $from_docblock
            ? new DocblockTypeContradiction($message, $code_location, $dupe_key)
            : new TypeDoesNotContainType($message, $code_location, $dupe_key);
    }
}
