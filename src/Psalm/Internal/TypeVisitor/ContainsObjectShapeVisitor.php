<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\TypeNode;

/**
 * @internal
 */
final class ContainsObjectShapeVisitor extends TypeFinder
{
    /**
     * @psalm-pure
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        return $type instanceof TObjectWithProperties ? self::STOP_TRAVERSAL : null;
    }
}
