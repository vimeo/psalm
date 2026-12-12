<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

/**
 * Metadata a plugin could store in an attribute of a node, which can't be cloned
 *
 * @psalm-immutable
 */
final class ParserCacheNodesUncloneable
{
    public function __construct(public readonly string $value)
    {
    }

    private function __clone()
    {
    }
}
