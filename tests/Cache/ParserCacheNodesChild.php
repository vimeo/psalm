<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

/**
 * Has a private property of its parent, which it can't see
 *
 * @psalm-immutable
 */
final class ParserCacheNodesChild extends ParserCacheNodesParent
{
}
