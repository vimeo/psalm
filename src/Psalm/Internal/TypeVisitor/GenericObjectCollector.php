<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * @internal
 */
final class GenericObjectCollector extends TypeVisitor
{
    /**
     * @var list<TGenericObject>
     */
    private array $generic_objects = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TGenericObject) {
            $this->generic_objects[] = $type;
        }

        return null;
    }

    /**
     * @return list<TGenericObject>
     * @psalm-mutation-free
     */
    public function getGenericObjects(): array
    {
        return $this->generic_objects;
    }
}
