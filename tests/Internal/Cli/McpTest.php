<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Internal\Cli\Mcp;

use const DIRECTORY_SEPARATOR;

final class McpTest extends TestCase
{
    #[DataProvider('provideVendorDirs')]
    public function testSetupFilesAreInTheVendorDir(string $vendor_dir, string $vendor_path): void
    {
        $config = Config::loadFromXML(__DIR__, '<?xml version="1.0"?><psalm></psalm>');

        self::assertContains(
            $vendor_path . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'installed.json',
            Mcp::getSetupFiles($config, __DIR__, $vendor_dir),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function provideVendorDirs(): iterable
    {
        yield 'relative' => ['vendor', __DIR__ . DIRECTORY_SEPARATOR . 'vendor'];
        yield 'absolute' => ['/deps/vendor', '/deps/vendor'];
    }
}
