<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner\UnresolvedConstant;

use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

/**
 * @internal
 * @psalm-immutable
 */
final class ClassConstant extends UnresolvedConstantComponent
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param bool $is_self whether the class is written `self`: the one of a trait is the class using it
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $fqcln,
        public readonly string $name,
        public readonly bool $is_self = false,
    ) {
    }
}
