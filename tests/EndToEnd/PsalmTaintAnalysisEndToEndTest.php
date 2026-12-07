<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function copy;
use function file_put_contents;
use function json_decode;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Tests the taint analysis of the psalm command,
 * by launching a new process as if invoked by a real user.
 */
final class PsalmTaintAnalysisEndToEndTest extends PsalmEndToEndTestCase
{
    public function testTainting(): void
    {
        $this->runPsalmInit(1);
        $result = $this->runPsalm(['--taint-analysis'], self::$tmpDir, true);

        $this->assertStringContainsString('TaintedHtml', $result['STDOUT']);
        $this->assertStringContainsString('TaintedTextWithQuotes', $result['STDOUT']);
        $this->assertStringContainsString('4 errors', $result['STDOUT']);
        $this->assertStringContainsString('Psalm can automatically fix', $result['STDOUT']);
        $this->assertStringContainsString('--alter --issues=InvalidReturnType', $result['STDOUT']);
        $this->assertSame(2, $result['CODE']);
    }

    /**
     * A partial taint analysis deep-scans the file declaring a method a class named by the files it analyzes
     * inherits, whose body it analyzes again for that class: the classes the body names, like Other here, are
     * scanned, and what the body passes from its argument to its result is found.
     */
    public function testPartialTaintAnalysisOfACallOfAnInheritedMethod(): void
    {
        foreach (['Base', 'Other', 'Child', 'Use'] as $name) {
            copy(
                __DIR__ . '/../fixtures/PartialRunOfAnInheritedMethod/src/' . $name . '.php',
                self::$tmpDir . '/src/' . $name . '.php',
            );
        }

        $this->runPsalmInit(1);

        $result = $this->runPartialTaintAnalysis(['src/Use.php']);
        $this->assertStringNotContainsString('Could not get class storage', $result);
        $this->assertStringContainsString('TaintedHtml', $result);

        $result = $this->runPartialTaintAnalysis(['src/Use.php', 'src/Child.php']);
        $this->assertStringContainsString('TaintedHtml', $result);
    }

    public function testTaintTraceUsesTheScannedDeclarationOfAPreloadedFunction(): void
    {
        file_put_contents(self::$tmpDir . '/psalm.xml', <<<'XML'
            <psalm runTaintAnalysis="false" findUnusedCode="false">
                <projectFiles><directory name="src" /></projectFiles>
            </psalm>
            XML);
        $definition = self::$tmpDir . '/src/Preloaded.php';
        file_put_contents($definition, <<<'PHP'
            <?php
            function format_input(string $value): string
            {
                return $value;
            }

            /** @psalm-taint-source system_secret */
            function preloaded_secret(): string
            {
                return 'secret';
            }
            PHP);
        file_put_contents(self::$tmpDir . '/src/FileWithErrors.php', <<<'PHP'
            <?php
            $value = $_GET['value'] ?? '';
            if (is_string($value)) {
                echo format_input($value);
                if ($value === preloaded_secret()) {
                    echo 'match';
                }
            }
            PHP);
        file_put_contents(self::$tmpDir . '/src/Other.php', '<?php function other(): void {}');

        $first_output = null;
        foreach ([1, 2] as $threads) {
            $process = self::newProcess(
                [
                    PHP_BINARY,
                    '-d',
                    'auto_prepend_file=' . $definition,
                    $this->psalm,
                    '--taint-analysis',
                    '--no-cache',
                    '--no-progress',
                    '--output-format=json',
                    '--threads=' . $threads,
                    '--scan-threads=1',
                ],
                self::$tmpDir,
                self::agentEnvVarsToUnset(),
            );
            $process->run();
            $output = $process->getOutput();
            $this->assertSame(2, $process->getExitCode(), $output . $process->getErrorOutput());
            if ($first_output !== null) {
                $this->assertSame($first_output, $output);
            }
            $first_output = $output;

            /** @var list<array{type: string, taint_trace: list<array{label: string, file_name?: string}>}> $issues */
            $issues = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            $taint = array_column($issues, 'taint_trace', 'type');
            $this->assertArrayHasKey('TaintedHtml', $taint);
            $trace = array_column($taint['TaintedHtml'], 'file_name', 'label');
            $file_name = 'src/Preloaded.php';
            $this->assertSame($file_name, $trace['format_input#1'] ?? null);
            $this->assertSame($file_name, $trace['format_input'] ?? null);

            $this->assertArrayHasKey('TaintedTimingComparison', $taint);
            $trace = array_column($taint['TaintedTimingComparison'], 'file_name', 'label');
            $this->assertSame($file_name, $trace['preloaded_secret'] ?? null);
        }
    }

    public function testTaintingWithoutInit(): void
    {
        $result = $this->runPsalm(['--taint-analysis'], self::$tmpDir, true, false);

        $this->assertStringContainsString('TaintedHtml', $result['STDOUT']);
        $this->assertStringContainsString('TaintedTextWithQuotes', $result['STDOUT']);
        $this->assertStringContainsString('4 errors', $result['STDOUT']);
        $this->assertSame(2, $result['CODE']);
    }

    public function testNoTaintAnalysisSkipsTheTaintAnalysisTheConfigTurnsOn(): void
    {
        $this->runPsalmInit(1);

        $result = $this->runPsalm([], self::$tmpDir, true);
        $this->assertStringContainsString('TaintedHtml', $result['STDOUT']);
        $this->assertStringContainsString('4 errors', $result['STDOUT']);

        $result = $this->runPsalm(['--no-taint-analysis'], self::$tmpDir, true);
        $this->assertStringNotContainsString('Tainted', $result['STDOUT']);
        $this->assertStringContainsString('2 errors', $result['STDOUT']);
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideOptionsThatNeedTaintAnalysis')]
    public function testNoTaintAnalysisCannotBeCombinedWithAnOptionThatNeedsTaintAnalysis(array $args): void
    {
        $this->runPsalmInit(1);

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--no-progress', '--no-taint-analysis', ...$args],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString(
            '--no-taint-analysis cannot be combined with --taint-analysis, --track-tainted-input,'
                . ' --security-analysis or --dump-taint-graph',
            $process->getErrorOutput(),
        );
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function provideOptionsThatNeedTaintAnalysis(): iterable
    {
        yield '--taint-analysis' => [['--taint-analysis']];
        yield '--track-tainted-input' => [['--track-tainted-input']];
        yield '--security-analysis' => [['--security-analysis']];
        yield '--dump-taint-graph' => [['--dump-taint-graph=taints.dot']];
    }

    public function testTaintGraphDumping(): void
    {
        $this->runPsalmInit(1);
        $result = $this->runPsalm(
            [
                '--taint-analysis',
                '--dump-taint-graph=' . self::$tmpDir . '/taints.dot',
            ],
            self::$tmpDir,
            true,
        );

        $this->assertSame(2, $result['CODE']);
        $this->assertFileEquals(
            __DIR__ . '/../fixtures/expected_taint_graph.dot',
            self::$tmpDir . '/taints.dot',
        );
    }

    /**
     * What a taint analysis of the files $files of the project prints
     *
     * @param list<string> $files
     */
    private function runPartialTaintAnalysis(array $files): string
    {
        $process = self::newProcess(
            [
                PHP_BINARY,
                $this->psalm,
                '--output-format=console',
                '--monochrome',
                '--no-progress',
                '--no-cache',
                '--taint-analysis',
                ...$files,
            ],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        return $process->getOutput() . $process->getErrorOutput();
    }
}
