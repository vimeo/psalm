<?php

declare(strict_types=1);

namespace Psalm\Tests\Fixtures\Plugins;

use Psalm\Internal\Scanner\FileScanner;

use const PHP_VERSION_ID;

if (PHP_VERSION_ID < 8_00_00) {
    final class ScannerPolyfill
    {
    }
}

final class ScannerAfterConditionalClass extends FileScanner
{
}
