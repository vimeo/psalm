<?php

declare(strict_types=1);

namespace Psalm\CodeLocation;

use PhpParser;
use Psalm\CodeLocation;

use function substr;
use function substr_count;

/**
 * @psalm-immutable
 * @api
 */
final class ParseErrorLocation extends CodeLocation
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        PhpParser\Error $error,
        string $file_contents,
        string $file_path,
        string $file_name,
    ) {
        /** @psalm-suppress PossiblyUndefinedStringArrayOffset */
        $this->raw_file_start = (int)$error->getAttributes()['startFilePos'];
        /** @psalm-suppress PossiblyUndefinedStringArrayOffset */
        $this->raw_file_end = (int)$error->getAttributes()['endFilePos'];
        $this->file_path = $file_path;
        $this->file_name = $file_name;
        $line_number = substr_count(substr($file_contents, 0, $this->raw_file_start), "\n") + 1;
        $this->position = ($line_number + 1) << self::RAW_LINE_SHIFT;
    }
}
