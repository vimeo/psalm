<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;

/**
 * Marks the `static` in a type an argument gives a template as resolved: it is the late static class of the caller,
 * which the class a call is made on doesn't change
 *
 * @internal
 */
final class CallerStaticResolver extends MutableTypeVisitor
{
    /**
     * @return self::STOP_TRAVERSAL|self::DONT_TRAVERSE_CHILDREN|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TNamedObject && $type->is_static && !$type->is_static_resolved) {
            $type = $type->setIsStatic(true, true);
        }

        return null;
    }
}
