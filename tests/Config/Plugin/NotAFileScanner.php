<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin;

/**
 * Named as the scanner of a file extension, though it doesn't extend FileScanner
 *
 * @psalm-pure
 */
final class NotAFileScanner
{
}
