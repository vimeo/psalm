<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Tests\TemporaryDirectory;

use function dirname;
use function file_put_contents;
use function mkdir;
use function str_replace;
use function var_export;

use const PHP_BINARY;

/**
 * Psalm loads the autoloader of the project wherever Composer is told to install the packages
 */
final class VendorDirTest extends TestCase
{
    use PsalmRunnerTrait;

    private string $work_dir;

    #[Override]
    protected function setUp(): void
    {
        $this->work_dir = str_replace('\\', '/', TemporaryDirectory::create('PsalmVendorDir_'));
        mkdir($this->work_dir . '/deps');
        mkdir($this->work_dir . '/project/src', 0777, true);

        $class_loader = dirname(__DIR__, 2) . '/vendor/composer/ClassLoader.php';
        file_put_contents(
            $this->work_dir . '/deps/autoload.php',
            '<?php require_once ' . var_export($class_loader, true) . '; require_once __DIR__ . "/helper.php"; '
                . 'return new \Composer\Autoload\ClassLoader();',
        );
        file_put_contents($this->work_dir . '/deps/helper.php', '<?php function helper(): int { return 1; }');
        file_put_contents($this->work_dir . '/project/src/a.php', '<?php function f(): int { return helper(); }');
        file_put_contents(
            $this->work_dir . '/project/psalm.xml',
            '<?xml version="1.0"?><psalm errorLevel="1" findUnusedCode="false" runTaintAnalysis="false">'
                . '<projectFiles><directory name="src"/></projectFiles></psalm>',
        );
    }

    #[Override]
    protected function tearDown(): void
    {
        Config::removeCacheDirectory($this->work_dir);
    }

    /**
     * @return iterable<string, array{string, string|false}>
     * @psalm-pure
     */
    public static function provideVendorDirs(): iterable
    {
        yield 'absolute vendor-dir' => ['{"config": {"vendor-dir": "%work_dir%/deps"}}', false];
        yield 'relative vendor-dir' => ['{"config": {"vendor-dir": "../deps"}}', false];
        yield 'absolute COMPOSER_VENDOR_DIR' => ['{}', '%work_dir%/deps'];
        yield 'relative COMPOSER_VENDOR_DIR' => ['{}', '../deps'];
    }

    #[DataProvider('provideVendorDirs')]
    public function testPsalmLoadsTheAutoloaderOfTheVendorDir(string $composer_json, string|false $variable): void
    {
        file_put_contents(
            $this->work_dir . '/project/composer.json',
            str_replace('%work_dir%', $this->work_dir, $composer_json),
        );

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress'],
            $this->work_dir . '/project',
            [
                'COMPOSER_VENDOR_DIR' => $variable === false
                    ? false
                    : str_replace('%work_dir%', $this->work_dir, $variable),
            ] + self::agentEnvVarsToUnset(),
        );
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }
}
