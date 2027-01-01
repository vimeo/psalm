<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Exception;
use Override;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function assert;
use function closedir;
use function copy;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function getcwd;
use function glob;
use function is_dir;
use function is_string;
use function json_decode;
use function mkdir;
use function opendir;
use function preg_replace;
use function readdir;
use function rmdir;
use function str_replace;
use function substr_count;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function var_export;

use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;
use const PHP_EOL;

/**
 * Tests some of the most important use cases of the psalm and psalter commands, by launching a new
 * process as if invoked by a real user.
 *
 * This is primarily intended to test the code in `psalm`, `src/psalm.php` and related files.
 */
final class PsalmEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    private static string $tmpDir;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        self::$tmpDir = tempnam(sys_get_temp_dir(), 'PsalmEndToEndTest_');
        assert(self::$tmpDir !== false);
        unlink(self::$tmpDir);
        mkdir(self::$tmpDir);

        $getcwd = getcwd();
        if (!is_string($getcwd)) {
            throw new Exception('Couldn\'t get working directory');
        }

        copy(__DIR__ . '/../fixtures/DummyProjectWithErrors/composer.json', self::$tmpDir . '/composer.json');

        $process = new Process(['composer', 'install', '--no-plugins'], self::$tmpDir, null, null, 120);
        $process->mustRun();
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        self::recursiveRemoveDirectory(self::$tmpDir);
        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        mkdir(self::$tmpDir . '/src');

        copy(
            __DIR__ . '/../fixtures/DummyProjectWithErrors/src/FileWithErrors.php',
            self::$tmpDir . '/src/FileWithErrors.php',
        );
        parent::setUp();
    }

    #[Override]
    public function tearDown(): void
    {
        @unlink(self::$tmpDir . '/psalm.xml');

        $baseline_files = glob(self::$tmpDir . '/*baseline*.xml');
        assert($baseline_files !== false);
        foreach ($baseline_files as $baseline_file) {
            unlink($baseline_file);
        }

        if (file_exists(self::$tmpDir . '/cache')) {
            self::recursiveRemoveDirectory(self::$tmpDir . '/cache');
        }

        if (file_exists(self::$tmpDir . '/src')) {
            self::recursiveRemoveDirectory(self::$tmpDir . '/src');
        }

        parent::tearDown();
    }

    public function testHelpReturnsMessage(): void
    {
        $this->assertStringContainsString('Usage:', $this->runPsalm(['--help'], self::$tmpDir)['STDOUT']);
    }

    public function testInit(): void
    {
        $this->assertStringStartsWith(
            'Calculating best config level based on project files',
            $this->runPsalmInit()['STDOUT'],
        );
        $this->assertFileExists(self::$tmpDir . '/psalm.xml');
    }

    public function testInitReportsMissingAutoloadDirectoriesWithoutCrashing(): void
    {
        $project_dir = tempnam(sys_get_temp_dir(), 'PsalmEndToEndMissingAutoload_');
        assert($project_dir !== false);
        unlink($project_dir);
        mkdir($project_dir);

        try {
            file_put_contents(
                $project_dir . '/composer.json',
                '{"autoload": {"psr-4": {"App\\\\": "missing/"}}}',
            );
            mkdir($project_dir . '/vendor');
            file_put_contents($project_dir . '/vendor/autoload.php', "<?php\n");

            $process = new Process([PHP_BINARY, $this->psalm, '--init'], $project_dir, self::agentEnvVarsToUnset());
            $process->run();
        } finally {
            self::recursiveRemoveDirectory($project_dir);
        }

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString(
            'Could not located any PSR-0 or PSR-4-compatible paths',
            $process->getErrorOutput(),
        );
        $this->assertStringNotContainsString('Uncaught', $process->getErrorOutput());
    }

    public function testAlter(): void
    {
        $this->runPsalmInit();

        $this->assertStringContainsString(
            'No errors found!',
            $this->runPsalm(['--alter', '--issues=all'], self::$tmpDir, false, true)['STDOUT'],
        );

        $this->assertSame(0, $this->runPsalm([], self::$tmpDir)['CODE']);
    }

    public function testPsalter(): void
    {
        $this->runPsalmInit();
        (new Process([PHP_BINARY, $this->psalter, '--alter', '--issues=InvalidReturnType'], self::$tmpDir))->mustRun();
        $this->assertSame(0, $this->runPsalm([], self::$tmpDir)['CODE']);
    }

    public function testPsalm(): void
    {
        $this->runPsalmInit(1);
        $result = $this->runPsalm([], self::$tmpDir, true);
        $this->assertStringContainsString(
            'Target PHP version: 7.1 (inferred from composer.json)',
            $result['STDERR'],
        );
        $this->assertStringContainsString('InvalidReturnType', $result['STDOUT']);
        $this->assertStringContainsString('InvalidReturnStatement', $result['STDOUT']);
        $this->assertStringContainsString('2 errors', $result['STDOUT']);
        $this->assertSame(2, $result['CODE']);
    }

    public function testStatisticsOfANonConsoleFormatGoToStderr(): void
    {
        $this->runPsalmInit(1);
        $psalmXml = file_get_contents(self::$tmpDir . '/psalm.xml');
        $psalmXml = str_replace('<psalm', '<psalm runTaintAnalysis="false"', (string) $psalmXml);
        file_put_contents(self::$tmpDir . '/psalm.xml', $psalmXml);

        /** @param list<string> $args */
        $run = function (array $args): Process {
            $process = new Process(
                [PHP_BINARY, $this->psalm, '-c=' . self::$tmpDir . '/psalm.xml', '--no-cache', '--output-format=json', ...$args],
                null,
                self::agentEnvVarsToUnset(),
            );
            $process->run();
            $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());

            return $process;
        };

        $plain = $run([]);
        $with_stats = $run(['--stats', '--debug-performance']);

        $this->assertNotNull(json_decode($with_stats->getOutput(), true));
        $this->assertSame($plain->getOutput(), $with_stats->getOutput());
        $this->assertStringContainsString('Checks took', $with_stats->getErrorOutput());
        $this->assertStringContainsString('Psalm was able to infer types for', $with_stats->getErrorOutput());
        $this->assertStringContainsString("-----------------\n", $with_stats->getErrorOutput());
        $this->assertStringContainsString("\nPerformance\n", $with_stats->getErrorOutput());
        $this->assertStringNotContainsString("\e[", $with_stats->getErrorOutput());
        $this->assertStringContainsString('Checks took', $plain->getErrorOutput());
        $this->assertStringNotContainsString("-----------------\n", $plain->getErrorOutput());
        $this->assertStringNotContainsString('Performance', $plain->getErrorOutput());

        $quiet = $run(['--no-progress', '--stats', '--debug-performance']);

        $this->assertSame($plain->getOutput(), $quiet->getOutput());
        $this->assertSame('', $quiet->getErrorOutput());
    }

    public function testPsalmWithPHPVersionOverride(): void
    {
        $this->runPsalmInit(1);
        $result = $this->runPsalm(['--php-version=8.0'], self::$tmpDir, true);
        $this->assertStringContainsString(
            'Target PHP version: 8.0 (set by CLI argument)',
            $result['STDERR'],
        );
    }

    public function testPsalmWithPHPVersionFromConfig(): void
    {
        $this->runPsalmInit(1, '7.4');
        $result = $this->runPsalm([], self::$tmpDir, true);
        $this->assertStringContainsString(
            'Target PHP version: 7.4 (set by config file)',
            $result['STDERR'],
        );
    }

    /*
    public function testPsalmDiff(): void
    {
        copy(__DIR__ . '/../fixtures/DummyProjectWithErrors/diff_composer.lock', self::$tmpDir . '/composer.lock');

        $this->runPsalmInit(1);
        $result = $this->runPsalm(['--diff', '-m'], self::$tmpDir, true);
        $this->assertStringContainsString('InvalidReturnType', $result['STDOUT']);
        $this->assertStringContainsString('InvalidReturnStatement', $result['STDOUT']);
        $this->assertStringContainsString('2 errors', $result['STDOUT']);
        $this->assertStringContainsString('E', $result['STDERR']);

        $this->assertSame(2, $result['CODE']);

        $result = $this->runPsalm(['--diff', '-m'], self::$tmpDir, true);

        $this->assertStringContainsString('InvalidReturnType', $result['STDOUT']);
        $this->assertStringContainsString('InvalidReturnStatement', $result['STDOUT']);
        $this->assertStringContainsString('2 errors', $result['STDOUT']);
        $this->assertStringNotContainsString('E', $result['STDERR']);

        $this->assertSame(2, $result['CODE']);

        @unlink(self::$tmpDir . '/composer.lock');
    }*/

    public function testTainting(): void
    {
        $this->runPsalmInit(1);
        $result = $this->runPsalm(['--taint-analysis'], self::$tmpDir, true);

        $this->assertStringContainsString('TaintedHtml', $result['STDOUT']);
        $this->assertStringContainsString('TaintedTextWithQuotes', $result['STDOUT']);
        $this->assertStringContainsString('2 errors', $result['STDOUT']);
        $this->assertSame(2, $result['CODE']);
    }

    public function testPsalmSetBaseline(): void
    {
        $this->runPsalmInit(1);
        $this->runPsalm(['--set-baseline'], self::$tmpDir, true);

        $this->assertSame(0, $this->runPsalm([], self::$tmpDir)['CODE']);
    }

    public function testPsalmSetBaselineWithArgument(): void
    {
        $this->runPsalmInit(1);
        $this->runPsalm(['--set-baseline=psalm-custom-baseline.xml'], self::$tmpDir, true);

        $this->assertSame(0, $this->runPsalm([], self::$tmpDir)['CODE']);
    }

    public function testPsalmSetBaselineWithUseBaselineKeepsConfig(): void
    {
        $this->runPsalmInit(1);
        $this->runPsalm(['--set-baseline'], self::$tmpDir, true);
        $config_before = file_get_contents(self::$tmpDir . '/psalm.xml');
        $other_baseline = self::$tmpDir . '/psalm-other-baseline.xml';

        $this->runPsalm(['--use-baseline=' . $other_baseline, '--set-baseline=' . $other_baseline], self::$tmpDir);

        $this->assertFileExists($other_baseline);
        $this->assertSame($config_before, file_get_contents(self::$tmpDir . '/psalm.xml'));
    }

    public function testPsalmSetBaselineWithoutArgumentWritesUseBaselineFile(): void
    {
        $this->runPsalmInit(1);
        $config_before = file_get_contents(self::$tmpDir . '/psalm.xml');
        $run_baseline = self::$tmpDir . '/psalm-run-baseline.xml';

        $this->runPsalm(['--use-baseline=' . $run_baseline, '--set-baseline'], self::$tmpDir);

        $this->assertFileExists($run_baseline);
        $this->assertSame($config_before, file_get_contents(self::$tmpDir . '/psalm.xml'));
    }

    public function testTaintingWithoutInit(): void
    {
        $result = $this->runPsalm(['--taint-analysis'], self::$tmpDir, true, false);

        $this->assertStringContainsString('TaintedHtml', $result['STDOUT']);
        $this->assertStringContainsString('TaintedTextWithQuotes', $result['STDOUT']);
        $this->assertStringContainsString('2 errors', $result['STDOUT']);
        $this->assertSame(2, $result['CODE']);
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

    public function testLegacyConfigWithoutresolveFromConfigFile(): void
    {
        $this->runPsalmInit(1);
        $psalmXmlContent = file_get_contents(self::$tmpDir . '/psalm.xml');
        assert($psalmXmlContent !== false);
        $count = 0;
        $psalmXmlContent = (string) preg_replace('/resolveFromConfigFile="true"/', 'resolveFromConfigFile="false"', $psalmXmlContent, -1, $count);
        $this->assertEquals(1, $count);

        file_put_contents(self::$tmpDir . '/src/psalm.xml', $psalmXmlContent);

        $process = new Process([PHP_BINARY, $this->psalm, '--config=src/psalm.xml'], self::$tmpDir);
        $process->run();
        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('InvalidReturnType', $process->getOutput());
    }

    public function testPsalmWithNoProgressDoesNotProduceOutputOnStderr(): void
    {
        $this->runPsalmInit();

        $psalmXml = file_get_contents(self::$tmpDir . '/psalm.xml');
        assert($psalmXml !== false);
        $psalmXml = (string) preg_replace('/findUnusedCode="(true|false)"/', '', $psalmXml, 1);
        file_put_contents(self::$tmpDir . '/psalm.xml', $psalmXml);

        $result = $this->runPsalm(['--no-progress'], self::$tmpDir);

        $this->assertSame('', $result['STDERR']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideCommandsThatReadTheMemoryLimitVariable(): iterable
    {
        yield 'psalm' => ['psalm'];
        yield 'psalter' => ['psalter'];
        yield 'psalm-refactor' => ['psalm-refactor'];
        yield 'psalm-language-server' => ['psalm-language-server'];
    }

    /**
     * @dataProvider provideCommandsThatReadTheMemoryLimitVariable
     */
    public function testTheMemoryLimitVariableIsApplied(string $command): void
    {
        [$process, $memory_limit] = $this->runRecordingTheMemoryLimit($command, [], [], '512M');

        $this->assertSame('512M', $memory_limit, $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function provideMemoryLimitPrecedence(): iterable
    {
        yield 'the option wins over the variable' => [['--memory-limit=1G'], '512M', '1G'];
        yield 'an empty variable counts as unset' => [[], '', '-1'];
        yield '--use-ini-defaults ignores the variable' => [['--use-ini-defaults'], '512M', '64M'];
    }

    /**
     * @dataProvider provideMemoryLimitPrecedence
     * @param list<string> $args
     */
    public function testMemoryLimitPrecedence(array $args, string $variable, string $expected): void
    {
        [$process, $memory_limit] = $this->runRecordingTheMemoryLimit(
            'psalm',
            $args,
            // a maximum of php.ini would replace -1
            ['-d', 'max_memory_limit=-1', '-d', 'memory_limit=64M'],
            $variable,
        );

        $this->assertSame($expected, $memory_limit, $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function provideInvalidMemoryLimits(): iterable
    {
        yield 'variable' => [[], 'abc', 'PSALM_MEMORY_LIMIT: cannot set the memory limit to "abc"'];
        yield 'option' => [['--memory-limit=4GB'], '', '--memory-limit: cannot set the memory limit to "4GB"'];
    }

    /**
     * @dataProvider provideInvalidMemoryLimits
     * @param list<string> $args
     */
    public function testAnInvalidMemoryLimitIsAnError(array $args, string $variable, string $message): void
    {
        [$process] = $this->runRecordingTheMemoryLimit('psalm', $args, [], $variable);

        $this->assertSame(1, $process->getExitCode(), $process->getOutput());
        $this->assertSame($message . PHP_EOL, $process->getErrorOutput());
    }

    /**
     * @requires PHP >= 8.5.0
     */
    public function testAMemoryLimitAboveTheMaximumIsReportedOnceAndTheRunGoesOn(): void
    {
        $this->runPsalmInit(1);

        // a whole run, as Psalm may restart itself and read the variable again
        $process = new Process(
            [PHP_BINARY, '-d', 'max_memory_limit=8G', $this->psalm, '--no-cache', '--no-progress'],
            self::$tmpDir,
            ['PSALM_MEMORY_LIMIT' => '14G'] + self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(1, substr_count($process->getErrorOutput(), 'PSALM_MEMORY_LIMIT: Failed to set memory_limit'));
        $this->assertContains($process->getExitCode(), [0, 2], $process->getErrorOutput());
    }

    /**
     * @param list<string> $args
     * @param list<string> $php_options
     * @return array{Process, string} the process and the memory limit it ended with
     */
    private function runRecordingTheMemoryLimit(
        string $command,
        array $args,
        array $php_options,
        string $variable,
    ): array {
        $memory_limit_file = self::$tmpDir . '/memory-limit.txt';
        $prepend_file = self::$tmpDir . '/memory-limit-prepend.php';
        file_put_contents(
            $prepend_file,
            "<?php\nregister_shutdown_function(static function (): void {\n"
                . "    file_put_contents(\n"
                . "        " . var_export($memory_limit_file, true) . ", (string) ini_get('memory_limit')\n"
                . "    );\n"
                . "});\n",
        );

        try {
            $process = new Process(
                [
                    PHP_BINARY,
                    ...$php_options,
                    '-d',
                    'auto_prepend_file=' . $prepend_file,
                    __DIR__ . '/../../' . $command,
                    ...$args,
                    '--root=missing-project',
                ],
                self::$tmpDir,
                ['PSALM_MEMORY_LIMIT' => $variable] + self::agentEnvVarsToUnset(),
            );
            $process->run();

            return [$process, (string) file_get_contents($memory_limit_file)];
        } finally {
            unlink($prepend_file);

            if (file_exists($memory_limit_file)) {
                unlink($memory_limit_file);
            }
        }
    }

    public function testRefactorAcceptsNoProgressOption(): void
    {
        $process = new Process(
            [
                PHP_BINARY,
                __DIR__ . '/../../psalm-refactor',
                '--no-progress',
                '--help',
            ],
            self::$tmpDir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('', $process->getErrorOutput());
    }

    /**
     * @return array{STDOUT: string, STDERR: string, CODE: int|null}
     */
    private function runPsalmInit(?int $level = null, ?string $php_version = null): array
    {
        $args = ['--init'];

        if ($level) {
            $args[] = 'src';
            $args[] = (string)$level;
        }

        $ret = $this->runPsalm($args, self::$tmpDir, false, false);

        $psalm_config_contents = file_get_contents(self::$tmpDir . '/psalm.xml');
        assert($psalm_config_contents !== false);
        $psalm_config_contents = str_replace(
            'errorLevel="1"',
            'errorLevel="1" '
            . 'cacheDirectory="' . self::$tmpDir . '/cache" '
            . ($php_version ? ('phpVersion="' . $php_version . '"') : ''),
            $psalm_config_contents,
        );
        file_put_contents(self::$tmpDir . '/psalm.xml', $psalm_config_contents);

        return $ret;
    }

    /** from comment by itay at itgoldman dot com at
     * https://www.php.net/manual/en/function.rmdir.php#117354
     */
    private static function recursiveRemoveDirectory(string $src): void
    {
        $dir = opendir($src);
        assert($dir !== false);
        while (false !== ($file = readdir($dir))) {
            if (($file !== '.') && ($file !== '..')) {
                $full = $src . DIRECTORY_SEPARATOR . $file;
                if (is_dir($full)) {
                    self::recursiveRemoveDirectory($full);
                } else {
                    unlink($full);
                }
            }
        }
        closedir($dir);
        rmdir($src);
    }
}
