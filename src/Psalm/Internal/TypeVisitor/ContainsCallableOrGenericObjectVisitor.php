<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\TypeNode;

/**
 * @internal
 */
final class ContainsCallableOrGenericObjectVisitor extends TypeFinder
{
    /**
     * @psalm-pure
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        return $type instanceof TCallable || $type instanceof TClosure || $type instanceof TGenericObject
            ? self::STOP_TRAVERSAL
            : null;
    }
}
