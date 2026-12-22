<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\TypeNode;

/**
 * @internal
 */
final class ContainsDisjointShapesVisitor extends TypeFinder
{
    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TKeyedArray && $type->hasDisjointMembers()) {
            return self::STOP_TRAVERSAL;
        }

        return null;
    }
}
