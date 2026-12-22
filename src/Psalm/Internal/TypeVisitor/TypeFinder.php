<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * Tells whether a type holds, at any depth, what enterNode() stops the traversal at
 *
 * @internal
 */
abstract class TypeFinder extends TypeVisitor
{
    /**
     * @psalm-external-mutation-free
     */
    final public function isIn(TypeNode $type): bool
    {
        return !$this->traverse($type);
    }

    /**
     * @param array<TypeNode> $types
     * @psalm-external-mutation-free
     */
    final public function isInAny(array $types): bool
    {
        foreach ($types as $type) {
            if (!$this->traverse($type)) {
                return true;
            }
        }

        return false;
    }
}
