<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\Atomic\TShapeWithConstantKeys;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * Collects the intersections and the shapes with class constant keys of a type that were deferred until the class
 * constants and type aliases they refer to are known
 *
 * @internal
 */
final class DeferredTypeCollector extends TypeVisitor
{
    /**
     * @var list<TIntersection|TShapeWithConstantKeys>
     */
    private array $types = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if (!$type instanceof TIntersection && !$type instanceof TShapeWithConstantKeys) {
            return null;
        }

        $this->types[] = $type;

        return self::DONT_TRAVERSE_CHILDREN;
    }

    /**
     * @return list<TIntersection|TShapeWithConstantKeys>
     * @psalm-mutation-free
     */
    public function getTypes(): array
    {
        return $this->types;
    }
}
