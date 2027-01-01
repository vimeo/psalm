<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * Replaces the unknown parts of a type by a type variable without bounds, which fits every type, so that only the known
 * parts can fail to fit one
 *
 * An array of unknown keys and values is unknown as a whole: it may be a list, or have the keys of a shape.
 *
 * The types of callables are left as they are: a mixed there is what the function declares, not an unknown value.
 *
 * @internal
 */
final class MixedToTypeVariableReplacer extends MutableTypeVisitor
{
    public static function replace(Union $type): Union
    {
        (new self())->traverse($type);

        return $type;
    }

    /**
     * @psalm-capabilities write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TMixed
            || $type instanceof TArrayKey
            || ($type instanceof TArray
                && !$type instanceof TNonEmptyArray
                && $type->type_params[0]->isArrayKey()
                && $type->type_params[1]->isMixed())
        ) {
            $type = new TTypeVariable('`_unknown');
        }

        return $type instanceof TClosure || $type instanceof TCallable ? self::DONT_TRAVERSE_CHILDREN : null;
    }
}
