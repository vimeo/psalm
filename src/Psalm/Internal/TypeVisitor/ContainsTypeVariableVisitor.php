<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\TypeNode;

/**
 * @internal
 */
final class ContainsTypeVariableVisitor extends TypeFinder
{
    /**
     * @param string|null $name the variable to look for, any variable when null
     * @psalm-mutation-free
     */
    public function __construct(private readonly ?string $name = null)
    {
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TTypeVariable && ($this->name === null || $type->name === $this->name)) {
            return self::STOP_TRAVERSAL;
        }

        return null;
    }
}
