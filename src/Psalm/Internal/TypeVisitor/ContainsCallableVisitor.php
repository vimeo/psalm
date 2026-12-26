<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\TypeNode;

/**
 * Tells whether a type holds a closure or a callable
 *
 * @internal
 */
final class ContainsCallableVisitor extends TypeFinder
{
    /**
     * @psalm-pure
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        return $type instanceof TClosure || $type instanceof TCallable ? self::STOP_TRAVERSAL : null;
    }
}
