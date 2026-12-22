<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TypeNode;

/**
 * Finds a class named without type arguments
 *
 * @internal
 */
final class ContainsBareClassVisitor extends TypeFinder
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(private readonly string $class_name)
    {
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type::class === TNamedObject::class && $type->value === $this->class_name) {
            return self::STOP_TRAVERSAL;
        }

        return null;
    }
}
