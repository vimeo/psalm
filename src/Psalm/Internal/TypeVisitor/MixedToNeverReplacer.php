<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * Replaces the unknown parts of a type by never, which fits every type, so that only the known parts can fail to fit
 * one (`array{a: mixed, b: 1}` becomes `array{a: never, b: 1}`)
 *
 * The types of callables are left as they are: a callable whose parameter takes never fits fewer types.
 *
 * @internal
 */
final class MixedToNeverReplacer extends MutableTypeVisitor
{
    /**
     * @psalm-pure
     */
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
        if ($type instanceof TMixed) {
            $type = new TNever();
        }

        return $type instanceof TClosure || $type instanceof TCallable ? self::DONT_TRAVERSE_CHILDREN : null;
    }
}
