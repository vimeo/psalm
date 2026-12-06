<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;

/**
 * Sets Atomic::$from_type_variable of the atomics of a type, however deeply nested, those of numbers only if
 * $marks_numbers
 *
 * @internal
 */
final class FromTypeVariableMarker extends MutableTypeVisitor
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly bool $from_type_variable,
        private readonly bool $marks_numbers = true,
    ) {
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof Atomic
            && !$type instanceof TTypeVariable
            && ($this->marks_numbers || !($type instanceof TInt || $type instanceof TFloat))
        ) {
            $type = $type->setFromTypeVariable($this->from_type_variable);
        }

        return null;
    }
}
