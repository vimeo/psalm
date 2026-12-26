<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;

/**
 * Frees the keys and the count of the list, however deeply nested, of their binding to it (see
 * TIntRange::$dependent_list_key)
 *
 * @internal
 */
final class KeyOfListReleaser extends MutableTypeVisitor
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly string $list_var_id,
    ) {
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TIntRange
            && ($type->dependent_list_key === $this->list_var_id || $type->dependent_list_count === $this->list_var_id)
        ) {
            $type = new TIntRange(
                $type->min_bound,
                $type->max_bound,
                $type->from_docblock,
                $type->dependent_list_key === $this->list_var_id ? null : $type->dependent_list_key,
                $type->dependent_list_count === $this->list_var_id ? null : $type->dependent_list_count,
            );
        }

        return null;
    }
}
