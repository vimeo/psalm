<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;

/**
 * Frees the keys and the count of the list, however deeply nested, of their binding to it (see
 * TIntRange::$dependent_list_key and TIntRange::$dependent_list_count)
 *
 * @internal
 */
final class KeyOfListReleaser extends MutableTypeVisitor
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        // null for every list: out of the function it was made in, the id of a list means nothing
        private readonly ?string $list_var_id,
        // only the count, a key of the list stays one when the list grows
        private readonly bool $count_only = false,
    ) {
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (!$type instanceof TIntRange) {
            return null;
        }

        $releases_key = $type->dependent_list_key !== null
            && !$this->count_only
            && ($this->list_var_id === null || $type->dependent_list_key === $this->list_var_id);
        $releases_count = $type->dependent_list_count !== null
            && ($this->list_var_id === null || $type->dependent_list_count === $this->list_var_id);

        if ($releases_key || $releases_count) {
            $type = new TIntRange(
                $type->min_bound,
                $type->max_bound,
                $type->from_docblock,
                $releases_key ? null : $type->dependent_list_key,
                $releases_count ? null : $type->dependent_list_count,
            );
        }

        return null;
    }
}
