<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\TypeNode;

/**
 * Finds a key or the count of the list, however deeply nested (see TIntRange::$dependent_list_key and
 * TIntRange::$dependent_list_count)
 *
 * @internal
 */
final class KeyOfListFinder extends TypeFinder
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly string $list_var_id,
        private readonly bool $count_only = false,
    ) {
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        return $type instanceof TIntRange
            && (($type->dependent_list_key === $this->list_var_id && !$this->count_only)
                || $type->dependent_list_count === $this->list_var_id)
            ? self::STOP_TRAVERSAL
            : null;
    }
}
