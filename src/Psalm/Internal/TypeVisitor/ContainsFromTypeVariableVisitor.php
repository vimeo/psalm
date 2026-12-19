<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * @internal
 */
final class ContainsFromTypeVariableVisitor extends TypeVisitor
{
    private bool $matches = false;

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof Atomic && $type->isFromTypeVariable()) {
            $this->matches = true;

            return self::STOP_TRAVERSAL;
        }

        // what an object holds is read through its members
        return $type instanceof TNamedObject ? self::DONT_TRAVERSE_CHILDREN : null;
    }

    /**
     * @psalm-mutation-free
     */
    public function matches(): bool
    {
        return $this->matches;
    }
}
