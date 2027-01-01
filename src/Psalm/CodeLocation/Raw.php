<?php

declare(strict_types=1);

namespace Psalm\CodeLocation;

use Psalm\CodeLocation;

use function substr;
use function substr_count;

/**
 * @psalm-immutable
 * @api
 */
final class Raw extends CodeLocation
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        string $file_contents,
        string $file_path,
        string $file_name,
        int $file_start,
        int $file_end,
    ) {
        $this->raw_file_start = $file_start;
        $this->raw_file_end = $file_end;
        $this->file_path = $file_path;
        $this->file_name = $file_name;
        $line_number = substr_count(substr($file_contents, 0, $this->raw_file_start), "\n") + 1;
        $this->position = ($line_number + 1) << self::RAW_LINE_SHIFT;
    }
}
