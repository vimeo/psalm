<?php

declare(strict_types=1);

namespace Psalm\CodeLocation;

use Psalm\CodeLocation;
use Psalm\FileSource;

/**
 * @psalm-immutable
 * @api
 */
final class DocblockTypeLocation extends CodeLocation
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        FileSource $file_source,
        int $file_start,
        int $file_end,
        int $line_number,
    ) {
        $this->raw_file_start = $file_start;
        $this->raw_file_end = $file_end;
        $this->position = ($line_number + 1) << self::RAW_LINE_SHIFT | self::END_EXCLUDED;

        $this->file_path = $file_source->getFilePath();
        $this->file_name = $file_source->getFileName();
    }
}
