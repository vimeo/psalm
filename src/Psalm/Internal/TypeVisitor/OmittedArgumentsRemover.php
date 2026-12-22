<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * Removes the type arguments of the classes that another type names without any
 *
 * @internal
 */
final class OmittedArgumentsRemover extends MutableTypeVisitor
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(private readonly Union $other_type)
    {
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TGenericObject
            && (new ContainsBareClassVisitor($type->value))->isIn($this->other_type)
        ) {
            $type = new TNamedObject(
                $type->value,
                $type->is_static,
                $type->definite_class,
                $type->extra_types,
                $type->from_docblock,
            );
        }

        return null;
    }
}
