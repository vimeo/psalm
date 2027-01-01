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
final readonly class TemplateTag
{
    /**
     * @param int $offset the offset of the tag in the docblock
     * @param int $line_number the line of the file the tag is on
     */
    public function __construct(
        public string $name,
        public ?string $upper_bound,
        public ?string $lower_bound,
        public ?string $default,
        public TemplateVariance $variance,
        public int $offset,
        public int $line_number,
    ) {
    }
}
