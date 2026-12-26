<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Tests\TemporaryDirectory;
use Symfony\Component\Process\Process;

use function file_get_contents;
use function file_put_contents;
use function glob;
use function json_decode;
use function mkdir;
use function str_repeat;
use function str_replace;
use function substr_count;
use function symlink;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_EOL;

/**
 * Runs psalm with --type-report on a project with more files than threads, so that workers analyse them
 */
final class TypeReportEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    /** More than 80 bytes with any directory before them, which a type is cut at */
    private const LONG_PATH = '/a/path/that/is/long/enough/for/the/text/of/its/type/to/be/cut/before/the/end/of/it';

    private string $project_dir;

    /** @var list<string> */
    private array $directories = [];

    #[Override]
    protected function setUp(): void
    {
        $this->project_dir = $this->createProject('TypeReport_');
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            Config::removeCacheDirectory($directory);
        }
    }

    public function testTheReportIsTheSameForAnyThreadsCacheAndDirectory(): void
    {
        $other_dir = $this->createProject('TypeReportInADirectoryWithAMuchLongerName_' . str_repeat('x', 40));

        $reports = [
            'no cache' => $this->getReport($this->project_dir, ['--no-cache', '--threads=1'], '1.jsonl'),
            'workers' => $this->getReport($this->project_dir, ['--no-cache', '--threads=3'], '2.jsonl'),
            'cold cache' => $this->getReport($this->project_dir, ['--threads=3'], '3.jsonl'),
            'warm cache' => $this->getReport($this->project_dir, ['--threads=3'], '4.jsonl'),
            'warm cache, no workers' => $this->getReport($this->project_dir, ['--threads=1'], '5.jsonl'),
            'another directory' => $this->getReport($other_dir, ['--no-cache', '--threads=3'], '6.jsonl'),
        ];

        foreach ($reports as $run => $report) {
            $this->assertSame($reports['no cache'], $report, $run);
        }

        $report = $reports['no cache'];
        $this->assertStringStartsWith('{"format":"psalm-types","version":1}' . "\n", $report);
        // the trait, whose users are analysed by several workers
        $this->assertStringContainsString(
            '"in":"App\\\\T::me","kind":"return","expr":"","types":[{"type":"App\\\\A0&static","classes":["App\\\\A0"]},'
                . '{"type":"App\\\\A1&static","classes":["App\\\\A1"]},',
            $report,
        );
        $this->assertStringContainsString(
            '"expr":"$path = __DIR__ . \'' . self::LONG_PATH . '\'","type":"\'{root}/src/a/path/that',
            $report,
        );
        $this->assertStringContainsString('"type":"App\\\\A0@anonymous"', $report);
        $this->assertStringContainsString('{"type":"non-falsy-string","classes":["Mode"]}', $report);
        $this->assertSame([], glob($this->project_dir . '/*.tmp'));
    }

    public function testTheIssuesAreTheSameWithTheReport(): void
    {
        $arguments = ['--no-cache', '--threads=1', '--output-format=json'];

        $without = $this->runInProject($this->project_dir, $arguments);
        $this->assertFileDoesNotExist($this->project_dir . '/types.jsonl');
        $with = $this->runInProject($this->project_dir, [...$arguments, '--type-report=types.jsonl']);
        $this->assertFileExists($this->project_dir . '/types.jsonl');

        $this->assertSame(2, $without->getExitCode(), $without->getErrorOutput());
        $this->assertSame(2, $with->getExitCode(), $with->getErrorOutput());
        $this->assertStringContainsString('InvalidReturnType', $without->getOutput());
        $this->assertSame($without->getOutput(), $with->getOutput());
    }

    public function testAReportOfTheIssuesNamedTypesHasTheIssues(): void
    {
        $process = $this->runInProject(
            $this->project_dir,
            ['--no-cache', '--threads=1', '--report=types.json', '--type-report=types.jsonl'],
        );

        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
        $issues = json_decode(
            (string) file_get_contents($this->project_dir . '/types.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $this->assertIsArray($issues);
        $this->assertIsArray($issues[0]);
        $this->assertSame('InvalidReturnType', $issues[0]['type']);
        $this->assertStringStartsWith(
            '{"format":"psalm-types"',
            (string) file_get_contents($this->project_dir . '/types.jsonl'),
        );
    }

    public function testAnEarlierReportIsReplaced(): void
    {
        file_put_contents($this->project_dir . '/types.jsonl', str_repeat("an earlier report\n", 10_000));

        $this->runInProject($this->project_dir, ['--no-cache', '--threads=1', '--type-report=types.jsonl']);
        $report = (string) file_get_contents($this->project_dir . '/types.jsonl');

        $this->assertStringStartsWith('{"format":"psalm-types"', $report);
        $this->assertSame(0, substr_count($report, 'an earlier report'));
    }

    public function testADirectoryAboveASymlinkIsThatOfItsTarget(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Making a symlink needs a privilege on Windows');
        }

        $other_dir = $this->createProject('TypeReportTarget_');
        symlink($other_dir . '/src', $this->project_dir . '/link');

        $this->runInProject($this->project_dir, ['--no-cache', '--threads=1', '--type-report=link/../types.jsonl']);
        unlink($this->project_dir . '/link');

        $this->assertFileDoesNotExist($this->project_dir . '/types.jsonl');
        $this->assertFileExists($other_dir . '/types.jsonl');
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('provideRejectedArguments')]
    public function testARunThatCannotWriteTheReportIsRejected(array $arguments, string $error, int $exit_code): void
    {
        $process = $this->runInProject($this->project_dir, ['--no-cache', '--no-progress', ...$arguments]);

        $this->assertSame($exit_code, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        // a path that exists has the separator of the platform, another one has `/`
        $this->assertSame(
            str_replace(['{project}', DIRECTORY_SEPARATOR], [$this->project_dir, '/'], $error) . PHP_EOL,
            str_replace(DIRECTORY_SEPARATOR, '/', $process->getErrorOutput()),
        );
        $this->assertSame('', $process->getOutput());
    }

    /**
     * @return iterable<string, array{list<string>, string, int}>
     * @psalm-pure
     */
    public static function provideRejectedArguments(): iterable
    {
        yield 'the path of the issues' => [
            ['--type-report=types.json', '--report=./src/../types.json'],
            'Cannot write the type report: --report writes to the same file',
            1,
        ];
        yield 'the path of the map' => [
            ['--type-report=types.json', '--generate-json-map=types.json'],
            'Cannot write the type report: --generate-json-map writes to the same file',
            1,
        ];
        yield 'the path of the stubs' => [
            ['--type-report=types.php', '--generate-stubs=types.php'],
            'Cannot write the type report: --generate-stubs writes to the same file',
            1,
        ];
        yield 'a path that only differs in case' => [
            ['--type-report=types.json', '--report=Types.json'],
            'Cannot write the type report: --report writes to the same file',
            1,
        ];
        yield 'no such directory' => [
            ['--type-report=none/types.jsonl'],
            'Cannot write the type report: the directory {project}/none does not exist',
            1,
        ];
        yield 'a directory' => [
            ['--type-report=src'],
            'Cannot write the type report: {project}/src is not a file',
            1,
        ];
        yield 'given twice' => [
            ['--type-report=a.jsonl', '--type-report=b.jsonl'],
            '--type-report takes one path',
            1,
        ];
        yield 'a time limit' => [
            ['--type-report=types.jsonl', '--timeout=60'],
            '--timeout cannot be used with --type-report',
            1,
        ];
    }

    public function testAnOverlayRunIsRejected(): void
    {
        $process = $this->runInProject(
            $this->project_dir,
            ['--overlay=src/A0.php=src/A1.php', '--type-report=types.jsonl'],
        );

        $this->assertSame(255, $process->getExitCode(), $process->getOutput());
        $this->assertStringContainsString(
            '--type-report cannot be used with overlays',
            $process->getErrorOutput(),
        );
    }

    /**
     * @param list<string> $arguments
     */
    private function getReport(string $directory, array $arguments, string $name): string
    {
        // the report of an earlier run would hide that this one has none
        $path = $directory . '/' . $name;
        $this->assertFileDoesNotExist($path);
        $process = $this->runInProject($directory, [...$arguments, '--type-report=' . $name]);
        $this->assertSame(2, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        return (string) file_get_contents($path);
    }

    /**
     * @param list<string> $arguments
     */
    private function runInProject(string $directory, array $arguments): Process
    {
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, ...$arguments],
            $directory,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        return $process;
    }

    private function createProject(string $prefix): string
    {
        $directory = TemporaryDirectory::create($prefix);
        $this->directories[] = $directory;
        mkdir($directory . '/src');

        file_put_contents(
            $directory . '/psalm.xml',
            '<?xml version="1.0"?><psalm errorLevel="1" findUnusedCode="false" cacheDirectory="cache">'
                . '<projectFiles><directory name="src"/></projectFiles></psalm>',
        );
        file_put_contents(
            $directory . '/src/T.php',
            '<?php namespace App; trait T {
                public function me(): static { $me = $this; return $me; }
                public function make(): object { return new class { public function m() { return \\MODE; } }; }
            }',
        );
        // only the analysis of this file knows the type of the constant
        file_put_contents(
            $directory . '/src/Mode.php',
            '<?php define("MODE", getenv("X") ?: "a"); final class Mode { use App\\T; }',
        );

        for ($i = 0; $i < 8; $i++) {
            file_put_contents($directory . "/src/A$i.php", "<?php
                namespace App;
                class A$i {
                    use T;
                    public function path(): string {
                        \$path = __DIR__ . '" . self::LONG_PATH . "';
                        return \$path;
                    }
                    public function child(): self {
                        return new class extends A$i {};
                    }
                    /** @return list<int> */
                    public function loop(int \$n): array {
                        \$list = [];
                        for (\$i = 0; \$i < \$n; \$i++) { \$list[] = \$i; }
                        return \$list;
                    }
                    public function wrong(): int { return 'a'; }
                }");
        }

        return $directory;
    }
}
