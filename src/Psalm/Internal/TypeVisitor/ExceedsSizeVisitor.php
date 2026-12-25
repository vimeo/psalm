<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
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
