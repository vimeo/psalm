<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Internal\Type\TypeParser;
use Psalm\Type\Atomic;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * Whether a type holds, at any depth, a class constant, type alias or other type that is only known once the
 * codebase has been scanned
 *
 * @internal
 */
final class ContainsUnresolvedReferenceVisitor extends TypeVisitor
{
    private bool $contains_unresolved_reference = false;

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof Atomic && TypeParser::hasUnresolvedReference($type)) {
            $this->contains_unresolved_reference = true;
            return self::STOP_TRAVERSAL;
        }

        return null;
    }

    public function matches(): bool
    {
        return $this->contains_unresolved_reference;
    }
}
