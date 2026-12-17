<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\TypeAlias;

use Psalm\Internal\Type\TypeAlias;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;

/**
 * @internal
 * @psalm-immutable
 */
final class ClassTypeAlias implements TypeAlias
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param list<Atomic> $replacement_atomic_types
     * @param ?int $int_mask_bits the bits of an `int-mask<...>` of literals, which the replacement types no longer show
     *                            (see Union::$int_mask_bits)
     * @psalm-mutation-free
     */
    public function __construct(
        public array $replacement_atomic_types,
        public ?int $int_mask_bits = null,
        /** Whether the alias gives capabilities by the ones it excludes (`!io`), which the replacement types don't show */
        public bool $excludes_capabilities = false,
    ) {
    }
}
