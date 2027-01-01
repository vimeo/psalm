<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * @internal
 */
final class RecursiveUnionCollector extends TypeVisitor
{
    /** @var array<string, RecursiveUnion> */
    private array $unions = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof RecursiveUnion) {
            $this->unions[$type->getId()] = $type;
        }

        return null;
    }

    /**
     * The recursive unions $type is or holds, at any depth
     *
     * @return array<string, RecursiveUnion>
     * @psalm-pure
     */
    public static function collect(TypeNode $type): array
    {
        $collector = new self();
        $collector->traverse($type);

        return $collector->unions;
    }
}
