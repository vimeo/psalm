<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\TypeNode;

/**
 * Tells whether a type holds an object whose properties are known
 *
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
        if ($type instanceof TObjectWithProperties) {
            return self::STOP_TRAVERSAL;
        }

        // what a callable takes and returns is no value it holds
        return $type instanceof TClosure || $type instanceof TCallable ? self::DONT_TRAVERSE_CHILDREN : null;
    }
}
