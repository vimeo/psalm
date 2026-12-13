<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Cli;

use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Internal\Cli\Psalm;
use Symfony\Component\Filesystem\Filesystem;

use function basename;
use function chdir;
use function dirname;
use function getcwd;
use function mkdir;
use function realpath;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

final class FileCacheDirectoryTest extends TestCase
{
    private string $base_dir;

    private string $cwd;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $base_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-base-', true);
        mkdir($base_dir . DIRECTORY_SEPARATOR . 'src', 0777, true);
        $this->base_dir = (string) realpath($base_dir);
        $this->cwd = (string) getcwd();
    }

    #[Override]
    protected function tearDown(): void
    {
        chdir($this->cwd);
        (new Filesystem())->remove($this->base_dir);

        parent::tearDown();
    }

    public function testARelativeCacheDirectoryIsInTheBaseDirectory(): void
    {
        $config = $this->loadConfig();
        // Psalm runs from another directory than the one of its config
        chdir(__DIR__);

        $directory = (string) Psalm::getFileCacheDirectory($config);

        $this->assertSame('opcache', basename($directory));
        $this->assertSame($this->base_dir . DIRECTORY_SEPARATOR . 'cache', dirname($directory, 2));
    }

    public function testThereIsNoFileCacheWithoutACache(): void
    {
        $config = $this->loadConfig();
        $config->cache_directory = null;

        $this->assertNull(Psalm::getFileCacheDirectory($config));
    }

    private function loadConfig(): Config
    {
        return Config::loadFromXML(
            $this->base_dir,
            <<<XML
                <?xml version="1.0"?>
                <psalm cacheDirectory="cache">
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>
                XML,
        );
    }
}
