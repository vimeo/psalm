<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\TypeAlias;

use Psalm\Internal\Type\TypeAlias;
use Psalm\Storage\ImmutableNonCloneableTrait;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

/**
 * @internal
 * @psalm-immutable
 */
final class LinkableTypeAlias implements TypeAlias
{
    use ImmutableNonCloneableTrait;
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param bool $is_refused see InlineTypeAlias
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $declaring_fq_classlike_name,
        public readonly string $alias_name,
        public readonly int $line_number,
        public readonly int $start_offset,
        public readonly int $end_offset,
        public readonly ?string $as_fq_classlike_name = null,
        public readonly bool $is_refused = false,
    ) {
    }
}
