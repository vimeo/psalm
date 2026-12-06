<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * @internal
 */
final class ContainsTypeVariableVisitor extends TypeVisitor
{
    private bool $contains_type_variable = false;

    /**
     * @param string|null $name the variable to look for, any variable when null
     * @psalm-mutation-free
     */
    public function __construct(private readonly ?string $name = null)
    {
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TTypeVariable && ($this->name === null || $type->name === $this->name)) {
            $this->contains_type_variable = true;
            return self::STOP_TRAVERSAL;
        }

        return null;
    }

    public function matches(): bool
    {
        return $this->contains_type_variable;
    }
}
