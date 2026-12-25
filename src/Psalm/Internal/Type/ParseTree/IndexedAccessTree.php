<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\ParseTree;

use Psalm\Internal\Type\ParseTree;

/**
 * An offset read from the type before the brackets, as in `array{a: int}['a']`: its children are that type and the
 * {@see PurityTree} holding the offset
 *
 * @internal
 */
final class IndexedAccessTree extends ParseTree
{
    public bool $terminated = false;
}
