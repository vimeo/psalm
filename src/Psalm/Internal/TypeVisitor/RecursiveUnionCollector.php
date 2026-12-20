<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;
use Psalm\Type\Union;

/**
 * @internal
 */
final class RecursiveUnionCollector extends TypeVisitor
{
    /** @var array<string, Union> */
    private array $unions = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof Union && $type->getRecursiveParts() !== null) {
            $this->unions[$type->getId()] = $type;
        }

        return null;
    }

    /**
     * The recursive unions $type is or holds, at any depth
     *
     * @return array<string, Union>
     * @psalm-pure
     */
    public static function collect(TypeNode $type): array
    {
        $collector = new self();
        $collector->traverse($type);

        return $collector->unions;
    }
}
