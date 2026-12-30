<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * Turns the type of a value, and of the values it contains, like the elements of an array, into that of one something
 * else holds too, which is neither new nor state of the closure only.
 *
 * The types of callables are left as they are: that their calls return fresh values does not depend on who holds the
 * callable.
 *
 * @internal
 */
final class FreshnessForgetter extends MutableTypeVisitor
{
    /** Whether anything was fresh */
    public bool $forgot = false;

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof Union && (($type->flags & Union::REFERENCE_FREE) !== 0 || ($type->flags & Union::CLOSURE_STATE) !== 0)) {
            $this->forgot = true;
            $type = $type->setProperties(['reference_free' => false, 'closure_state' => false]);
        }

        return $type instanceof TClosure || $type instanceof TCallable ? self::DONT_TRAVERSE_CHILDREN : null;
    }
}
