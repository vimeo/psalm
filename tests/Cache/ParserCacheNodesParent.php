<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

/**
 * The parent of ParserCacheNodesChild
 *
 * @psalm-immutable
 */
class ParserCacheNodesParent
{
    private int $hidden = 1;

    public function getHidden(): int
    {
        return $this->hidden;
    }
}
