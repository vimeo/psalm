<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Attribute;

/**
 * Marks a property that UnserializeMemoryUsageSuppressionTrait::__serialize() leaves out, such as a memoized value:
 * the unserialized object gets the property's default
 *
 * @internal
 * @psalm-immutable
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class NotSerialized
{
}
