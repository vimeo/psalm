<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * Expands what the conditional types of a return type test, which is about the params, and nothing else: their
 * results stay as written
 *
 * @internal
 */
final class ConditionExpander extends MutableTypeVisitor
{
    public function __construct(
        private readonly Codebase $codebase,
        private readonly string $self_class,
        private readonly TNamedObject $static_type,
        private readonly ?string $parent_class,
        private readonly bool $final,
    ) {
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (!$type instanceof TConditional) {
            return null;
        }

        if (TypeExpander::hasLateStaticConstant(
            $this->codebase,
            $type->conditional_type,
            $this->self_class,
            $this->static_type,
            $this->final,
        )) {
            $type = $type->setIsConditionWidened();
        }

        $type = $type->setTypes($this->expand($type->as_type), $this->expand($type->conditional_type));

        return null;
    }

    private function expand(Union $type): Union
    {
        return TypeExpander::expandUnion(
            $this->codebase,
            $type,
            $this->self_class,
            $this->static_type,
            $this->parent_class,
            true,
            false,
            $this->final,
        );
    }
}
