<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TIndexedAccess;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\Atomic\TShapeWithConstantKeys;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * Collects the intersections, offset accesses and shapes with class constant keys of a type that were deferred until
 * the class constants and type aliases they refer to are known, and the type aliases given type arguments
 *
 * @internal
 */
final class DeferredIntersectionCollector extends TypeVisitor
{
    /**
     * @var list<TIntersection|TIndexedAccess|TShapeWithConstantKeys|TTypeAlias>
     */
    private array $intersections = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        // its type arguments are collected apart
        if ($type instanceof TTypeAlias && $type->type_params !== []) {
            $this->intersections[] = $type;

            return null;
        }

        if (!$type instanceof TIntersection
            && !$type instanceof TIndexedAccess
            && !$type instanceof TShapeWithConstantKeys
        ) {
            return null;
        }

        $this->intersections[] = $type;

        return self::DONT_TRAVERSE_CHILDREN;
    }

    /**
     * @return list<TIntersection|TIndexedAccess|TShapeWithConstantKeys|TTypeAlias>
     * @psalm-mutation-free
     */
    public function getIntersections(): array
    {
        return $this->intersections;
    }
}
