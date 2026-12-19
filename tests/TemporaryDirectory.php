<?php

declare(strict_types=1);

namespace Psalm\Tests;

use RuntimeException;

use function bin2hex;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

use const DIRECTORY_SEPARATOR;

/**
 * An empty directory of the caller's own in the temp directory. A file of tempnam() deleted to make room for one is
 * no such directory: on Windows tempnam() keeps three characters of the prefix and a 16-bit number, and a test running
 * in parallel gets the freed name too.
 */
final class TemporaryDirectory
{
    public static function create(string $prefix): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));

            // mkdir() fails on a name that is taken
            if (@mkdir($dir)) {
                return $dir;
            }
        }

        throw new RuntimeException('Could not create a temporary directory for ' . $prefix);
    }
}
