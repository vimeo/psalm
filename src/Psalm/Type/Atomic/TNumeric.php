<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;

/**
 * Denotes the `numeric` type (which can also result from an `is_numeric` check).
 *
 * @psalm-immutable
 * @api
 */
class TNumeric extends Scalar
{
    /**
     * @psalm-pure
     */
    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return 'numeric';
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getId(bool $exact = true): string
    {
        return 'numeric';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return false;
    }
}
