<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Psalm\Storage\ImmutableNonCloneableTrait;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

/**
 * A step of the taint trace of an issue ({@see IssueData::$taint_trace}).
 *
 * @psalm-immutable
 * @api
 */
final class DataFlowNodeData
{
    use ImmutableNonCloneableTrait;
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $label,
        public readonly int $line_from,
        public readonly int $line_to,
        public readonly string $file_name,
        public readonly string $file_path,
        public readonly string $snippet,
        public readonly int $from,
        public readonly int $to,
        public readonly int $snippet_from,
        public readonly int $column_from,
        public readonly int $column_to,
    ) {
    }
}
