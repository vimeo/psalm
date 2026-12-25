<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\ParseTree;

use Psalm\Internal\Type\ParseTree;

/**
 * @internal
 */
final class EncapsulationTree extends ParseTree
{
    public bool $terminated = false;

    /** The inline type alias the brackets hold the type of, which is written where the alias is defined */
    public ?string $alias = null;
}
