<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;
use Psalm\Type\Union;

/**
 * @internal
 */
final class ContainsParentNodesVisitor extends TypeVisitor
{
    private bool $matches = false;

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if (!$type instanceof Union) {
            return null;
        }

        $recursive_parts = $type->getRecursiveParts();

        if ($type->parent_nodes !== []
            // what an alias names holds no data flow
            || ($recursive_parts !== null && self::anyMatches($recursive_parts))
        ) {
            $this->matches = true;

            return self::STOP_TRAVERSAL;
        }

        return $recursive_parts !== null ? self::DONT_TRAVERSE_CHILDREN : null;
    }

    /**
     * Whether a type inside one of $types has parent nodes
     *
     * @param list<Atomic> $types
     * @psalm-pure
     */
    public static function anyMatches(array $types): bool
    {
        $visitor = new self();

        foreach ($types as $type) {
            if (!$type instanceof TTypeAlias) {
                $visitor->traverse($type);
            }
        }

        return $visitor->matches;
    }
}
