<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;
use Psalm\Type\Union;

/**
 * Counts the unions of a type, and stops at the first one past $max_size
 *
 * @internal
 */
final class ExceedsSizeVisitor extends TypeVisitor
{
    private int $size = 0;

    /** @psalm-mutation-free */
    private function __construct(
        private readonly int $max_size,
    ) {
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        // a generic list holds its value type twice
        if ($type instanceof TKeyedArray && $type->isGenericList() && $type->fallback_params !== null) {
            return $this->traverse($type->fallback_params[1]) ? self::DONT_TRAVERSE_CHILDREN : self::STOP_TRAVERSAL;
        }

        return $type instanceof Union && ++$this->size > $this->max_size ? self::STOP_TRAVERSAL : null;
    }

    /**
     * @psalm-pure
     */
    public static function exceeds(TypeNode $type, int $max_size): bool
    {
        return !(new self($max_size))->traverse($type);
    }
}
