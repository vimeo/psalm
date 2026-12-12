<?php

declare(strict_types=1);

namespace Psalm\Tests\Fixtures\Plugins;

use Psalm\Internal\Scanner\FileScanner;

use function class_exists;

use const PHP_VERSION_ID;

require_once __DIR__ . '/ExistingClass.php';

if (PHP_VERSION_ID < 8_00_00) {
    final class ScannerPolyfill
    {
    }
}

if (!class_exists(ExistingClass::class)) {
    final class ExistingClass
    {
    }
}

final class ScannerAfterConditionalClass extends FileScanner
{
}
