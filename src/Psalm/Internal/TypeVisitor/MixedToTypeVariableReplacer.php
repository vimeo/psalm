<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_all;

/**
 * Replaces the unknown parts of a type by a type variable without bounds, which fits every type, so that only the known
 * parts can fail to fit one
 *
 * An array of unknown keys and values is unknown as a whole: it may be a list, or have the keys of a shape. So is a
 * list of unknown items that may be empty: it may hold any number of them.
 *
 * The types of callables are left as they are: a mixed there is what the function declares, not an unknown value.
 *
 * @internal
 */
final class MixedToTypeVariableReplacer extends MutableTypeVisitor
{
    private const NAME = '`_unknown';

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
                && $type->type_params[0]->isArrayKey()
                && $type->type_params[1]->hasMixed())
            || ($type instanceof TKeyedArray
                && $type->is_list
                && $type->fallback_params !== null
                && $type->fallback_params[1]->hasMixed()
                && array_all($type->properties, static fn(Union $item): bool => $item->possibly_undefined))
        ) {
            $type = new TTypeVariable(self::NAME);
        }

        return $type instanceof TClosure || $type instanceof TCallable ? self::DONT_TRAVERSE_CHILDREN : null;
    }

    /**
     * Whether $type is what replace() makes of an unknown part
     *
     * @psalm-mutation-free
     */
    public static function isUnknown(Union $type): bool
    {
        return $type->isSingle() && $type->getSingleAtomic() instanceof TTypeVariable
            && $type->getSingleAtomic()->name === self::NAME;
    }
}
