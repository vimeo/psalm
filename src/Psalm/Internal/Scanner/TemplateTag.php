<?php

declare(strict_types=1);

namespace Psalm\Internal\Scanner;

use Psalm\Storage\TemplateVariance;

/**
 * A template as its tag declares it (`@template T of Upper super Lower = Default`). A type is an empty string when
 * nothing follows its keyword.
 *
 * @internal
 * @psalm-immutable
 */
final class TemplateTag
{
    /**
     * @param int $offset the offset of the tag in the docblock
     * @param int $line_number the line of the file the tag is on
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $upper_bound,
        public readonly ?string $lower_bound,
        public readonly ?string $default,
        public readonly TemplateVariance $variance,
        public readonly int $offset,
        public readonly int $line_number,
    ) {
    }
}
