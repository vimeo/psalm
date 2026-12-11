<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function array_map;
use function array_unique;
use function array_values;
use function assert;
use function explode;
use function file;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_dir;
use function mkdir;
use function realpath;
use function rmdir;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;

use const FILE_IGNORE_NEW_LINES;
use const GLOB_BRACE;
use const PHP_BINARY;

/**
 * Runs Psalm on a project whose autoloader changes an ini setting, the way swoole/library turns on the library of
 * ext-swoole. Psalm loads the autoloader before it restarts PHP, and the restarted process loads it again.
 */
final class AutoloaderIniSettingTest extends TestCase
{
    use PsalmRunnerTrait;

    private string $project_dir;

    #[Override]
    protected function setUp(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'PsalmAutoloaderIni_');
        assert($tmp !== false);
        unlink($tmp);
        mkdir($tmp);
        $this->project_dir = (string) realpath($tmp);
        mkdir($this->project_dir . '/src');

        file_put_contents($this->project_dir . '/composer.json', <<<'JSON'
            {
                "autoload": {
                    "psr-4": {"Acme\\": "src/"},
                    "files": ["init.php"]
                }
            }
            JSON);
        file_put_contents($this->project_dir . '/psalm.xml', <<<'XML'
            <?xml version="1.0"?>
            <psalm errorLevel="1" runTaintAnalysis="false" findUnusedCode="false" resolveFromConfigFile="true"
                xmlns="https://getpsalm.org/schema/config">
                <projectFiles><directory name="src"/></projectFiles>
            </psalm>
            XML);
        file_put_contents($this->project_dir . '/init.php', <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/user_agents.txt', ini_get('user_agent') . "\n", FILE_APPEND);

            if (ini_get('user_agent') === 'set by the autoloader') {
                throw new RuntimeException('The autoloader found its own ini setting');
            }

            ini_set('user_agent', 'set by the autoloader');
            PHP);
        file_put_contents($this->project_dir . '/src/Example.php', <<<'PHP'
            <?php
            namespace Acme;

            final class Example
            {
                public function id(int $i): int
                {
                    return $i;
                }
            }
            PHP);

        (new Process(['composer', 'dump-autoload', '--no-plugins'], $this->project_dir, null, null, 120))->mustRun();
    }

    #[Override]
    protected function tearDown(): void
    {
        self::removeDirectory($this->project_dir);
    }

    public function testTheRestartedProcessStartsWithTheIniSettingsTheAutoloaderFound(): void
    {
        // opcache.enable_cli=0 makes Psalm restart whether or not opcache is loaded
        $process = self::newProcess(
            [
                PHP_BINARY,
                '-d',
                'opcache.enable_cli=0',
                $this->psalm,
                '--output-format=console',
                '--no-cache',
                '--threads=1',
            ],
            $this->project_dir,
            self::agentEnvVarsToUnset(),
        );
        $process->mustRun();

        self::assertStringContainsString('No errors found!', $process->getOutput());
        // the autoloader ran before the restart and in the restarted process, both times with the setting before it
        $user_agents = file($this->project_dir . '/user_agents.txt', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($user_agents);
        self::assertCount(2, $user_agents);
        self::assertSame($user_agents[0], $user_agents[1]);
        self::assertNotSame('set by the autoloader', $user_agents[0]);
    }

    public function testTheRestartedProcessKeepsAnIniSettingOfTheCommandLine(): void
    {
        $process = self::newProcess(
            [
                PHP_BINARY,
                '-d',
                'user_agent=from the command line',
                $this->psalm,
                '--output-format=console',
                '--no-cache',
                '--threads=1',
            ],
            $this->project_dir,
            self::agentEnvVarsToUnset(),
        );
        $process->mustRun();

        self::assertStringContainsString('No errors found!', $process->getOutput());
        self::assertSame(
            ['from the command line'],
            array_values(array_unique(explode("\n", trim((string) file_get_contents(
                $this->project_dir . '/user_agents.txt',
            ))))),
        );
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
