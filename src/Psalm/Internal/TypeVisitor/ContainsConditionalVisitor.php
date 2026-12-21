<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\TypeNode;

/**
 * @internal
 */
final class ContainsConditionalVisitor extends TypeFinder
{
    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TConditional) {
            return self::STOP_TRAVERSAL;
        }

        return null;
    }
}
