<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Tests\TemporaryDirectory;
use Symfony\Component\Process\Process;

use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function json_decode;
use function mkdir;
use function str_replace;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_EOL;

/**
 * Runs psalm with --timeout on a project whose plugin makes the analysis of some files wait for the deadline or hang
 */
final class PsalmTimeoutEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    private const PLUGIN = <<<'PHP'
        <?php

        use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
        use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;
        use Psalm\Plugin\PluginEntryPointInterface;
        use Psalm\Plugin\RegistrationInterface;

        final class SlowFiles implements PluginEntryPointInterface, AfterFileAnalysisInterface
        {
            public function __invoke(RegistrationInterface $registration, ?SimpleXMLElement $config = null): void
            {
                $registration->registerHooksFromClass(self::class);
            }

            public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
            {
                $file = basename($event->getStatementsSource()->getFilePath());

                if ($file === getenv('WAITS_FOR_THE_DEADLINE')) {
                    $deadline = (int) explode(':', (string) getenv('PSALM_DEADLINE'))[0];
                    while (hrtime(true) < $deadline) {
                        usleep(10_000);
                    }
                } elseif ($file === getenv('HANGS')) {
                    sleep(60);
                }
            }
        }

        PHP;

    private string $project_dir;

    #[Override]
    protected function setUp(): void
    {
        $this->project_dir = TemporaryDirectory::create('PsalmTimeoutEndToEnd_');
        mkdir($this->project_dir . '/src');

        foreach (['a', 'b', 'c', 'd'] as $name) {
            file_put_contents($this->project_dir . "/src/$name.php", "<?php\nfunction $name(): int { return '$name'; }\n");
        }

        file_put_contents($this->project_dir . '/SlowFiles.php', self::PLUGIN);
        file_put_contents(
            $this->project_dir . '/psalm.xml',
            '<?xml version="1.0"?><psalm errorLevel="1" findUnusedCode="false">'
                . '<projectFiles><directory name="src"/></projectFiles>'
                . '<issueHandlers><InvalidReturnType errorLevel="suppress"/></issueHandlers>'
                . '<plugins><plugin filename="SlowFiles.php"/></plugins></psalm>',
        );
    }

    #[Override]
    protected function tearDown(): void
    {
        Config::removeCacheDirectory($this->project_dir);
    }

    public function testTheAnalysisStoppedAtTheDeadlineReportsTheFilesItAnalysed(): void
    {
        $process = $this->runPsalmOnFourFiles(['--threads=1'], ['WAITS_FOR_THE_DEADLINE' => 'a.php']);

        $this->assertSame(124, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame(
            self::getIssueLine('a') . "\n",
            $process->getOutput(),
            $process->getErrorOutput(),
        );
        $this->assertSame(
            'Analysis stopped after 20s (timeout) during ANALYSIS: 1/4 files analyzed' . "\n",
            $process->getErrorOutput(),
        );
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAWorkerHangingAtTheDeadlineIsKilledWithoutLosingTheFilesItAnalysed(): void
    {
        // the trait is analysed with a.php, but its issue is one of t.php, which no task analyses
        file_put_contents(
            $this->project_dir . '/src/a.php',
            "<?php\nfunction a(): int { return 'a'; }\nfinal class UsesT { use T; }\n",
        );
        file_put_contents(
            $this->project_dir . '/src/t.php',
            "<?php\ntrait T { public function fromTrait(): void { undefined_function(); } }\n",
        );

        // the first worker analyses a.php, then c.php, while the second waits in b.php
        $process = $this->runPsalmOnFourFiles(
            ['--threads=2'],
            ['WAITS_FOR_THE_DEADLINE' => 'b.php', 'HANGS' => 'c.php'],
        );

        $this->assertSame(124, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame(
            self::getIssueLine('a') . "\n" . self::getIssueLine('b') . "\n"
                . 'ERROR src/t.php:2:47 UndefinedFunction: Function undefined_function does not exist, consider enabling '
                . 'the allFunctionsGlobal config option if scanning legacy codebases' . "\n",
            $process->getOutput(),
            $process->getErrorOutput(),
        );
        $this->assertSame(
            'Analysis stopped after 20s (timeout) during ANALYSIS: 2/5 files analyzed; in flight: src'
                . DIRECTORY_SEPARATOR . 'c.php' . "\n",
            $process->getErrorOutput(),
        );
    }

    public function testARunStoppedWhileScanningAnalysesNothing(): void
    {
        $process = $this->runPsalmPastTheDeadline(['--no-progress', '--output-format=json', '--report=report.sarif']);

        /** @var array{runs: list<array{invocations?: mixed}>} $sarif */
        $sarif = json_decode(
            (string) file_get_contents($this->project_dir . '/report.sarif'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertSame(124, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame('[]' . "\n", $process->getOutput());
        $this->assertSame(
            'Analysis stopped after 5s (timeout) during SCAN: no files analyzed' . "\n",
            $process->getErrorOutput(),
        );
        $this->assertSame(
            [
                [
                    'executionSuccessful' => false,
                    'toolExecutionNotifications' => [
                        [
                            'level' => 'error',
                            'message' => ['text' => 'Analysis stopped after 5s (timeout) during SCAN: no files analyzed'],
                        ],
                    ],
                ],
            ],
            $sarif['runs'][0]['invocations'] ?? null,
        );
    }

    public function testARunStoppedWhileScanningEndsTheAnalysisPhase(): void
    {
        $process = $this->runPsalmPastTheDeadline(['--long-progress', '--output-format=compact']);

        $this->assertSame(124, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertMatchesRegularExpression(
            '/Analyzing files\.\.\.\R+Analysis took [0-9.]+ seconds\.\R/',
            $process->getErrorOutput(),
        );
    }

    public function testARunStoppedWhileScanningPrintsNoStatistics(): void
    {
        $process = $this->runPsalmPastTheDeadline(['--no-progress', '--output-format=json', '--stats']);

        $this->assertSame(124, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame('[]' . "\n", $process->getOutput());
        $this->assertStringNotContainsString('-----------------', $process->getErrorOutput());
        $this->assertStringEndsWith(
            'Analysis stopped after 5s (timeout) during SCAN: no files analyzed' . "\n",
            $process->getErrorOutput(),
        );
    }

    public function testAStoppedRunIsNotSentToShepherd(): void
    {
        $report_file = str_replace('\\', '/', $this->project_dir) . '/shepherd.json';

        $process = $this->runPsalmPastTheDeadline(
            [
                // the warning is a line of the progress
                '--long-progress',
                '--output-format=compact',
                // file:///C:/... on Windows
                '--shepherd=file://' . (str_starts_with($report_file, '/') ? '' : '/') . $report_file,
            ],
            [
                'GITHUB_ACTIONS' => 'true',
                'GITHUB_REF' => 'refs/heads/master',
                'GITHUB_REPOSITORY' => 'psalm/example',
            ],
        );

        $this->assertSame(124, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertFalse(file_exists($report_file));
        $this->assertStringContainsString(
            'Results not sent to Shepherd: the analysis stopped at its --timeout',
            $process->getErrorOutput(),
        );
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideRejectedArguments')]
    public function testATimeoutThatCannotBeKeptIsRejected(array $args, string $expected): void
    {
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress', ...$args],
            $this->project_dir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame($expected . PHP_EOL, $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     * @psalm-pure
     */
    public static function provideRejectedArguments(): iterable
    {
        yield 'no seconds' => [['--timeout=0'], '--timeout expects a number of seconds, once'];
        yield 'given twice' => [['--timeout=5', '--timeout=6'], '--timeout expects a number of seconds, once'];
        yield 'a baseline' => [
            ['--timeout=5', '--set-baseline=psalm-baseline.xml'],
            '--timeout cannot be used with --set-baseline',
        ];
        yield 'a new config' => [['--timeout=5', '--init'], '--timeout cannot be used with --init'];
        yield 'a new config, short option' => [['--timeout=5', '-i'], '--timeout cannot be used with -i'];
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     */
    private function runPsalmOnFourFiles(array $args, array $env): Process
    {
        $process = self::newProcess(
            [
                PHP_BINARY,
                $this->psalm,
                '--no-cache',
                '--no-progress',
                // the run reaches the analysis well within it, JIT compilation and preloading included
                '--timeout=20',
                '--output-format=compact',
                '--monochrome',
                '--no-suggestions',
                ...$args,
            ],
            $this->project_dir,
            $env + self::agentEnvVarsToUnset(),
        );
        $process->run();

        return $process;
    }

    /**
     * Runs Psalm with a deadline that has passed, as a restarted process gets it
     *
     * @param list<string> $args
     * @param array<string, string> $env
     */
    private function runPsalmPastTheDeadline(array $args, array $env = []): Process
    {
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--no-cache', '--threads=1', '--timeout=5', ...$args],
            $this->project_dir,
            ['PSALM_DEADLINE' => '1:5'] + $env + self::agentEnvVarsToUnset(),
        );
        $process->run();

        return $process;
    }

    /**
     * @psalm-pure
     */
    private static function getIssueLine(string $name): string
    {
        return "ERROR src/$name.php:2:28 InvalidReturnStatement: The inferred type '"
            . "'$name'' does not match the declared return type 'int' for $name";
    }
}
