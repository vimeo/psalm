<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner\UnresolvedConstant;

use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Union;

/**
 * A part of a constant expression whose type is known when it is scanned, but not its value, such as `__DIR__`
 *
 * @internal
 * @psalm-immutable
 */
final class InferredType extends UnresolvedConstantComponent
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @psalm-mutation-free
     */
    public function __construct(public readonly Union $type)
    {
    }
}
