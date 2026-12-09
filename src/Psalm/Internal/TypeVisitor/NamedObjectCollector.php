<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * Collects the named objects and class constants of a type, at any depth
 *
 * @internal
 */
final class NamedObjectCollector extends TypeVisitor
{
    /**
     * @var list<TNamedObject>
     */
    private array $named_objects = [];

    /**
     * @var list<TClassConstant>
     */
    private array $class_constants = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TNamedObject) {
            $this->named_objects[] = $type;
        } elseif ($type instanceof TClassConstant) {
            $this->class_constants[] = $type;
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

    /**
     * @return list<TClassConstant>
     * @psalm-mutation-free
     */
    public function getClassConstants(): array
    {
        return $this->class_constants;
    }
}
