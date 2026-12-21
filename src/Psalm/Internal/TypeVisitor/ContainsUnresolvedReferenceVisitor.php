<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Internal\Type\TypeParser;
use Psalm\Type\Atomic;
use Psalm\Type\TypeNode;

/**
 * Whether a type holds, at any depth, a class constant, type alias or other type that is only known once the
 * codebase has been scanned
 *
 * @internal
 */
final class ContainsUnresolvedReferenceVisitor extends TypeFinder
{
    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof Atomic && TypeParser::hasUnresolvedReference($type)) {
            return self::STOP_TRAVERSAL;
        }

        return null;
    }
}
