<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\TypeNode;

use function spl_object_id;

/**
 * Finds a recursive type alias, without unfolding it. A type that is held many times is searched once.
 *
 * @internal
 */
final class RecursiveUnionFinder extends TypeFinder
{
    /** @var array<int, true> by the object id of the types, all of which the searched one holds */
    private array $searched = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof RecursiveUnion) {
            return self::STOP_TRAVERSAL;
        }

        $object_id = spl_object_id($type);

        if (isset($this->searched[$object_id])) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        $this->searched[$object_id] = true;

        return null;
    }
}
