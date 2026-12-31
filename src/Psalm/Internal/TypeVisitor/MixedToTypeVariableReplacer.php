<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * Replaces the unknown parts of a type by a type variable without bounds, which fits every type, so that only the known
 * parts can fail to fit one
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
        if ($type instanceof TMixed) {
            $type = new TTypeVariable('`_unknown');
        }

        return null;
    }
}
