<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\CodeLocation;
use Psalm\Type\Union;

/**
 * Storage for property hooks ('get' & 'set') introduced in PHP 8.4
 *
 * @psalm-external-mutation-free
 * @api
 */
final class PropertyHookStorage
{
    use PackedPropertiesCompat;
    use UnserializeMemoryUsageSuppressionTrait;

    public const IS_GET = 1 << 0;

    public const IS_FINAL = 1 << 1;

    public const BY_REF = 1 << 2;

    public const IS_ABSTRACT = 1 << 3;

    /** The constants above that hold */
    public int $flags;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        bool $is_get,
        bool $is_final,
        bool $by_ref,
        public ?CodeLocation $location,
        public ?Union $param_type = null,
        bool $is_abstract = false,
    ) {
        $this->flags = ($is_get ? self::IS_GET : 0)
            | ($is_final ? self::IS_FINAL : 0)
            | ($by_ref ? self::BY_REF : 0)
            | ($is_abstract ? self::IS_ABSTRACT : 0);
    }

    /**
     * @param int $flag one of the constants of this class
     * @psalm-mutation-free
     */
    public function hasFlag(int $flag): bool
    {
        return ($this->flags & $flag) !== 0;
    }

    /**
     * @param int $flag one of the constants of this class
     * @psalm-external-mutation-free
     */
    public function setFlag(int $flag, bool $value): void
    {
        $this->flags = $value ? $this->flags | $flag : $this->flags & ~$flag;
    }
}
