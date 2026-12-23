<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Storage\ImmutableNonCloneableTrait;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

/**
 * What a location reads from the contents of its file, for the few locations that are shown
 *
 * @internal
 * @psalm-immutable
 */
final class LocatedCode
{
    use ImmutableNonCloneableTrait;
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * The offsets are in bytes from the start of the file, the ends are exclusive, and the columns start at 1.
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly int $selection_start,
        public readonly int $selection_end,
        public readonly int $snippet_start,
        public readonly int $snippet_end,
        public readonly string $snippet,
        public readonly string $selected_text,
        public readonly int $column_from,
        public readonly int $column_to,
        public readonly int $end_line_number,
    ) {
    }
}
