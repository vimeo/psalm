<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\TypeNode;

/**
 * Replaces the recursive unions inside a type with mixed, as they are written: combining the types next to them would
 * unfold them without end
 *
 * @internal
 */
final class RecursionToMixedReplacer extends MutableTypeVisitor
{
    /**
     * @template T as TypeNode
     * @param T $node
     * @param-out T $node
     * @psalm-suppress ReferenceConstraintViolation a recursive union is replaced by another union
     */
    #[Override]
    public function traverse(TypeNode &$node): bool
    {
        if ($node instanceof RecursiveUnion) {
            // that of an item tells a list from a non-empty list
            $node = Type::getMixed()->setPossiblyUndefined($node->possibly_undefined);

            return true;
        }

        return parent::traverse($node);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        return null;
    }
}
