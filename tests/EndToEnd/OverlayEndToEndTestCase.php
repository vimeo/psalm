<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use FilesystemIterator;
use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Tests\TemporaryDirectory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;

use function assert;
use function file_put_contents;
use function is_dir;
use function json_decode;
use function json_encode;
use function mkdir;
use function rmdir;
use function sort;
use function unlink;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Runs `psalm --overlay` as a process, the way Infection runs it.
 *
 * The tests are split over several classes so that ParaTest, which runs a test file per process,
 * can run them in parallel.
 */
abstract class OverlayEndToEndTestCase extends TestCase
{
    use PsalmRunnerTrait;

    protected const CONFIG = <<<'XML'
        <?xml version="1.0"?>
        <psalm errorLevel="1" findUnusedCode="false" runTaintAnalysis="false" cacheDirectory="cache">
            <projectFiles><directory name="src" /></projectFiles>
        </psalm>
        XML;

    protected const A = <<<'PHP'
        <?php
        namespace App;

        class A
        {
            public function foo(): int
            {
                return 1;
            }
        }
        PHP;

    protected const B = <<<'PHP'
        <?php
        namespace App;

        final class B
        {
            public function useA(A $a): int
            {
                return $a->foo();
            }
        }
        PHP;

    /** What each project starts as */
    private static string $template = '';

    private static ?string $recorded_project = null;

    protected string $project;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        self::$template = TemporaryDirectory::create('PsalmOverlayTest_');
        mkdir(self::$template . '/src');
        file_put_contents(self::$template . '/composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}}');
        self::newProcess(['composer', 'dump-autoload', '--quiet'], self::$template)->mustRun();
        file_put_contents(self::$template . '/psalm.xml', self::CONFIG);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        self::removeDirectory(self::$template);
        if (self::$recorded_project !== null) {
            self::removeDirectory(self::$recorded_project);
            self::$recorded_project = null;
        }
    }

    #[Override]
    public function setUp(): void
    {
        $this->project = TemporaryDirectory::create('PsalmOverlayTest_');
        (new Filesystem())->mirror(self::$template, $this->project);
    }

    #[Override]
    public function tearDown(): void
    {
        if ($this->project !== self::$recorded_project) {
            self::removeDirectory($this->project);
        }
    }

    /**
     * A project with A and B, recorded once per class: for a test that changes nothing in it
     */
    protected function useRecordedProject(): void
    {
        if (self::$recorded_project === null) {
            $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
            $this->recordReferences();
            self::$recorded_project = $this->project;

            return;
        }

        self::removeDirectory($this->project);
        $this->project = self::$recorded_project;
    }

    /**
     * As a project declares its functions: Composer loads src/functions.php into every process
     */
    protected function autoloadFunctions(): void
    {
        file_put_contents(
            $this->project . '/composer.json',
            '{"autoload": {"psr-4": {"App\\\\": "src/"}, "files": ["src/functions.php"]}}',
        );
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $this->project)->mustRun();
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @return array{string, string} the kind and the message of the error the command answers with exit code 255
     */
    protected function failure(array $arguments, array $env = []): array
    {
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--output-format=json', '--no-progress', '--threads=1', ...$arguments],
            $this->project,
            [...self::agentEnvVarsToUnset(), ...$env],
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        /** @var array{error: array{kind: string, message: string}} $answer */
        $answer = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        return [$answer['error']['kind'], $answer['error']['message']];
    }

    /** @param array<string, string> $files */
    protected function writeFiles(array $files): void
    {
        foreach ($files as $name => $contents) {
            file_put_contents($this->project . '/src/' . $name, $contents);
        }
    }

    /**
     * @param list<string> $options
     * @param array<string, string> $env
     */
    protected function recordReferences(array $options = [], array $env = []): void
    {
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--record-references', '--no-progress', '--threads=1', ...$options],
            $this->project,
            [...self::agentEnvVarsToUnset(), ...$env],
        );
        $process->run();
        $this->assertContains($process->getExitCode(), [0, 2], $process->getErrorOutput());
    }

    /**
     * @param array<string, string> $overlays original path => new contents
     * @param array<string, string|false> $env
     * @param list<string> $options
     * @return array{int|null, array<string, mixed>, string} exit code, envelope, STDERR
     */
    protected function overlay(
        array $overlays,
        array $env = [],
        bool $whole_project = false,
        array $options = [],
    ): array {
        $manifest = [];
        foreach ($overlays as $path => $contents) {
            $manifest[] = ['path' => $path, 'contents' => $contents];
        }

        $process = self::newProcess(
            // with assertions, as CI runs Psalm
            [PHP_BINARY, '-d', 'zend.assertions=1', $this->psalm, '--overlays-from=-', '--output-format=json',
                '--no-progress', '--threads=1', ...$options],
            $this->project,
            [...self::agentEnvVarsToUnset(), ...$env],
            json_encode(['overlays' => $manifest, 'whole_project' => $whole_project], JSON_THROW_ON_ERROR),
        );
        $process->run();

        $this->assertContains($process->getExitCode(), [0, 2], $process->getErrorOutput() . $process->getOutput());

        /** @var array<string, mixed> $envelope */
        $envelope = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        return [$process->getExitCode(), $envelope, $process->getErrorOutput()];
    }

    /**
     * @param array<string, mixed> $envelope
     * @return list<array{string, string, string}>
     */
    protected static function summarize(array $envelope): array
    {
        $summary = [];
        /** @var array{type: string, file_name: string, severity: string} $issue */
        foreach ($envelope['new_issues'] as $issue) {
            $summary[] = [$issue['type'], $issue['file_name'], $issue['severity']];
        }
        sort($summary);

        return $summary;
    }

    /**
     * @psalm-pure
     */
    protected static function decodeError(string $output): ?string
    {
        /** @var array{error?: array{kind: string}} $answer */
        $answer = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        return $answer['error']['kind'] ?? null;
    }

    protected static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            assert($file instanceof SplFileInfo);
            $file->isDir() ? rmdir((string) $file) : unlink((string) $file);
        }
        rmdir($dir);
    }
}
