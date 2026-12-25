<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Tests\TemporaryDirectory;

use function array_map;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_dir;
use function json_encode;
use function mkdir;
use function realpath;
use function rmdir;
use function unlink;

use const GLOB_BRACE;
use const JSON_THROW_ON_ERROR;

/**
 * Runs Psalm on projects whose autoloader requires files that declare functions of the packages Psalm requires.
 */
final class ConflictingAutoloaderTest extends TestCase
{
    use PsalmRunnerTrait;

    private string $project_dir;

    #[Override]
    protected function setUp(): void
    {
        $this->project_dir = (string) realpath(TemporaryDirectory::create('PsalmConflictingAutoloader_'));
        $this->write('psalm.xml', <<<'XML'
            <?xml version="1.0"?>
            <psalm errorLevel="1" runTaintAnalysis="false" findUnusedCode="false" resolveFromConfigFile="true"
                autoloader="loaded.php" xmlns="https://getpsalm.org/schema/config">
                <projectFiles><directory name="src"/></projectFiles>
            </psalm>
            XML);
        $this->write('loaded.php', '<?php');
    }

    #[Override]
    protected function tearDown(): void
    {
        self::removeDirectory($this->project_dir);
    }

    public function testAnotherMajorVersionOfAPackageOfPsalmDeclaresAFunctionInAnotherFile(): void
    {
        // amphp/sync 2 declares createChannelPair(int): array and synchronized() in src/functions.php
        $this->installPackage('amphp/sync', 'lib/functions.php', <<<'PHP'
            <?php
            namespace Amp\Sync
            {
                use function strlen;

                function &createChannelPair(string $two): string
                {
                    $two = "{$two}${two}";

                    return $two;
                }

                function call(): int
                {
                    return strlen('two');
                }
            }
            PHP);
        $this->write('src/run.php', <<<'PHP'
            <?php
            namespace Acme;

            echo \Amp\Sync\createChannelPair('two'), \Amp\Sync\call();
            \Amp\Sync\synchronized();
            PHP);

        $output = $this->analyse(true);

        self::assertStringContainsString('UndefinedFunction', $output);
        self::assertStringContainsString('Function Amp\Sync\synchronized does not exist', $output);
        self::assertStringContainsString('1 errors', $output);
    }

    public function testPsalmLoadsItsOwnVersionOfAFileOfTheSameName(): void
    {
        // amphp/sync 2 declares createChannelPair(int): array in the same file
        $this->installPackage('amphp/sync', 'src/functions.php', <<<'PHP'
            <?php
            namespace Amp\Sync;

            function createChannelPair(string $one): string
            {
                return $one;
            }
            PHP);
        $this->write('loaded.php', <<<'PHP'
            <?php
            file_put_contents(
                __DIR__ . '/loaded.txt',
                (new ReflectionFunction('Amp\Sync\createChannelPair'))->getFileName(),
            );
            PHP);
        $this->write('src/run.php', "<?php\nnamespace Acme;\n\necho \\Amp\\Sync\\createChannelPair('one');\n");

        self::assertStringContainsString('No errors found!', $this->analyse());
        self::assertSame(
            realpath(dirname(__DIR__, 2) . '/vendor/amphp/sync/src/functions.php'),
            file_get_contents($this->project_dir . '/loaded.txt'),
        );
    }

    public function testAConstantIsNotDeclaredTwice(): void
    {
        $this->installPackage(
            'amphp/process',
            'lib/functions.php',
            "<?php\nnamespace Amp\\Process;\n\nconst IS_WINDOWS = 'one';\n",
        );
        $this->write('src/run.php', "<?php\nnamespace Acme;\n\necho strlen(\\Amp\\Process\\IS_WINDOWS);\n");

        $output = $this->analyse();

        self::assertStringNotContainsString('already defined', $output);
        self::assertStringContainsString('No errors found!', $output);
    }

    public function testThePackageOfPsalmIsTheAnalysedProject(): void
    {
        $this->write('composer.json', '{"name": "amphp/sync", "autoload": {"files": ["src/functions.php"]}}');
        $this->write('src/functions.php', <<<'PHP'
            <?php
            namespace Amp\Sync;

            function createChannelPair(string $dev): string
            {
                return $dev;
            }

            echo createChannelPair('dev');
            PHP);
        $this->dumpAutoload();

        self::assertStringContainsString('No errors found!', $this->analyse());
    }

    public function testAFileThatDeclaresNoFunctionOfPsalmIsStillRequired(): void
    {
        $this->write('composer.json', '{"autoload": {"files": ["init.php"]}}');
        $this->write('init.php', <<<'PHP'
            <?php
            namespace Amp\Sync;

            use function Amp\Sync\createChannelPair;

            final class Channels
            {
                public function createChannelPair(): void {}
            }

            $create = function (): void {};

            if (!\function_exists('Amp\Sync\createChannelPair')) {
                \define('ACME_GUARDED', true);
            }

            function acme_helper(): int
            {
                return 1;
            }
            PHP);
        $this->write('loaded.php', <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/loaded.txt', (string) \Amp\Sync\acme_helper());
            PHP);
        $this->write('src/run.php', "<?php\nnamespace Acme;\n\necho \\Amp\\Sync\\acme_helper(), \\ACME_GUARDED;\n");
        $this->dumpAutoload();

        self::assertStringContainsString('No errors found!', $this->analyse());
        self::assertSame('1', file_get_contents($this->project_dir . '/loaded.txt'));
    }

    private function installPackage(string $name, string $file, string $code): void
    {
        $this->write('package/composer.json', json_encode(
            ['name' => $name, 'version' => '1.0.0', 'autoload' => ['files' => [$file]]],
            JSON_THROW_ON_ERROR,
        ));
        $this->write('package/' . $file, $code);
        $this->write('composer.json', json_encode([
            'require' => [$name => '1.0.0'],
            'repositories' => [
                ['type' => 'path', 'url' => 'package', 'options' => ['symlink' => false]],
                ['packagist.org' => false],
            ],
        ], JSON_THROW_ON_ERROR));

        self::newProcess(['composer', 'install', '--no-interaction', '--no-plugins'], $this->project_dir)->mustRun();
    }

    private function dumpAutoload(): void
    {
        self::newProcess(['composer', 'dump-autoload', '--no-interaction', '--no-plugins'], $this->project_dir)
            ->mustRun();
    }

    private function analyse(bool $has_issues = false): string
    {
        $result = $this->runPsalm(['--no-cache', '--no-progress'], $this->project_dir, $has_issues, false);

        return $result['STDOUT'] . $result['STDERR'];
    }

    private function write(string $path, string $contents): void
    {
        $dir = dirname($this->project_dir . '/' . $path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($this->project_dir . '/' . $path, $contents);
    }

    private static function removeDirectory(string $dir): void
    {
        foreach (array_map('strval', (array) glob($dir . '/{,.}[!.]*', GLOB_BRACE)) as $entry) {
            if (is_dir($entry)) {
                self::removeDirectory($entry);
            } else {
                unlink($entry);
            }
        }

        rmdir($dir);
    }
}
