<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * Finds a part of a type that only a docblock declares, like the values of a native `array` declared `list<int>`
 *
 * @internal
 */
final class FromDocblockFinder extends TypeFinder
{
    /**
     * @psalm-pure
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if (($type instanceof Union && ($type->flags & Union::FROM_DOCBLOCK) !== 0)
            || ($type instanceof Atomic && $type->from_docblock)
            || ($type instanceof TKeyedArray && $type->refines_native_array)
        ) {
            return self::STOP_TRAVERSAL;
        }

        return null;
    }
}
