<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * @internal
 */
final class NamedObjectCollector extends TypeVisitor
{
    /**
     * @var list<TNamedObject>
     */
    private array $named_objects = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TNamedObject) {
            $this->named_objects[] = $type;
        }

        return null;
    }

    /**
     * @return list<TNamedObject>
     * @psalm-mutation-free
     */
    public function getNamedObjects(): array
    {
        return $this->named_objects;
    }
}
