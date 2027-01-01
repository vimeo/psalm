<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

use function assert;
use function dirname;
use function explode;
use function extension_loaded;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fread;
use function function_exists;
use function getenv;
use function json_decode;
use function json_encode;
use function microtime;
use function php_ini_loaded_file;
use function php_ini_scanned_files;
use function posix_kill;
use function posix_mkfifo;
use function preg_match;
use function preg_replace;
use function proc_get_status;
use function sprintf;
use function str_contains;
use function str_repeat;
use function stream_get_contents;
use function stream_set_blocking;
use function trim;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_VERSION_ID;

/**
 * The processes `psalm --overlay` runs: its deadline, the signals it gets, and how it starts them
 */
final class OverlayProcessEndToEndTest extends OverlayCommandEndToEndTestCase
{
    public function testDeadlineCountsFromTheStart(): void
    {
        $this->useRecordedProject();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlay=src/A.php=src/B.php', '--overlay-timeout=0.25', '--output-format=json'],
            $this->project,
            self::agentEnvVarsToUnset(),
        );
        $start = microtime(true);
        $process->run();
        $elapsed = microtime(true) - $start;

        $this->assertSame(255, $process->getExitCode());
        $this->assertSame('timeout', self::decodeError($process->getOutput()));
        // the configuration and the scan alone take longer; without pcntl PHP's time limit counts whole seconds,
        // and Windows is slow to start the two processes
        $this->assertLessThan(self::hasWatchdog() ? 0.25 + 0.5 : 1.0 + 2.0, $elapsed);
    }

    /**
     * The code of the project that runs then has a shutdown function of its own, see ErrorHandler
     */
    #[DataProvider('provideSlowProcesses')]
    public function testATimeoutWhileTheProjectLoadsIsTheOnlyAnswer(string $slow): void
    {
        if (!self::hasWatchdog()) {
            $this->markTestSkipped('The time limit of PHP does not count the time a process sleeps');
        }

        $this->writeSlowProject();
        $this->recordReferences();

        $process = self::newProcess(
            // without opcache for the command line, Psalm restarts with it
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', $this->psalm, '--overlay=src/UseFn.php=src/UseFn.php',
                '--overlay-timeout=1.5', '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_ALLOW_XDEBUG' => false, 'PSALM_TEST_SLOW' => $slow],
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('timeout', self::decodeError($process->getOutput()), $process->getOutput());
        $this->assertStringNotContainsString('Psalm stopped while', $process->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideSlowProcesses(): iterable
    {
        yield 'first process' => ['all'];
        yield 'restarted process' => ['restarted'];
    }

    /**
     * The answer is larger than a pipe holds
     */
    public function testTheDeadlineCountsUntilTheAnswerIsRead(): void
    {
        if (!self::hasWatchdog()) {
            $this->markTestSkipped('The time limit of PHP does not count the time a process waits');
        }

        $this->writeLargeAnswer();

        $start = microtime(true);
        [$process, $pipes] = $this->open(
            ['pipe', 'w'],
            ['--overlay=src/A.php=mutant.php', '--overlay-timeout=4'],
        );
        do {
            usleep(50_000);
            $status = proc_get_status($process);
        } while ($status['running'] && microtime(true) < $start + 10.0);
        $stderr = (string) stream_get_contents($pipes[2]);

        $this->assertFalse($status['running'], 'It waits for a reader');
        $this->assertSame(255, $status['exitcode'], $stderr);
        $this->assertStringContainsString('(timeout)', $stderr);
    }

    /**
     * As the pipes of Node.js are: a write takes what fits
     */
    public function testAnAnswerIsWrittenWholeToANonBlockingOutput(): void
    {
        if (!function_exists('posix_mkfifo')) {
            $this->markTestSkipped('Needs a named pipe as the output of a process');
        }

        $this->writeLargeAnswer();

        posix_mkfifo($this->project . '/answer', 0600);
        // neither waits for the other end
        $reader = fopen($this->project . '/answer', 'r+n');
        $output = fopen($this->project . '/answer', 'w+n');
        assert($reader !== false && $output !== false);
        stream_set_blocking($reader, false);
        [$process, $pipes] = $this->open($output, ['--overlay=src/A.php=mutant.php']);
        $answer = '';
        do {
            usleep(1_000);
            $status = proc_get_status($process);
            $chunk = (string) fread($reader, 65_536);
            $answer .= $chunk;
        } while ($status['running'] || $chunk !== '');
        fclose($pipes[2]);

        $this->assertSame(2, $status['exitcode']);
        /** @var array{new_issues: list<array<string, mixed>>} $envelope */
        $envelope = json_decode($answer, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(400, $envelope['new_issues']);
    }

    private function writeLargeAnswer(): void
    {
        $a = '<?php namespace App; final class A { public function f(): void { %s } }';
        $this->writeFiles(['A.php' => sprintf($a, '')]);
        file_put_contents($this->project . '/mutant.php', sprintf($a, str_repeat("\n echo strlen([]);", 400)));
        $this->recordReferences();
    }

    /**
     * The caller stops the process it started, which may only wait for the one it restarted into
     *
     * @param list<string> $php_options
     */
    #[DataProvider('provideSignalsToTheCommand')]
    public function testASignalStopsTheCommandWithWhatItStarted(
        int $signal,
        bool $restarts,
        string $slow = 'hangs',
        array $php_options = [],
    ): void {
        if (!self::hasWatchdog()) {
            $this->markTestSkipped('Needs signals');
        }

        $this->writeSlowProject();
        $this->recordReferences();

        $process = self::newProcess(
            // without opcache for the command line, Psalm restarts with it
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', ...$php_options, $this->psalm,
                '--overlay=src/UseFn.php=src/UseFn.php', '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            [
                ...self::agentEnvVarsToUnset(),
                'PSALM_ALLOW_XDEBUG' => $restarts ? false : '1',
                'PSALM_TEST_SLOW' => $slow,
            ],
        );
        $process->start();
        $running = $this->waitForTheProject($process);

        $this->assertSame($restarts, $running !== $process->getPid());
        $process->signal($signal);
        $process->wait();

        if ($signal !== 9) {
            // proc_close() returns the number of the signal for a process that one ended: 2 is not Ctrl-C then
            $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
            if ($slow === 'ignores-signals') {
                // it had to be killed, which may be after it answered
                $this->assertSame('', $process->getOutput());
            } else {
                $this->assertSame('worker_failed', self::decodeError($process->getOutput()), $process->getOutput());
            }
        }

        $give_up = microtime(true) + 3.0;
        while (posix_kill($running, 0) && microtime(true) < $give_up) {
            usleep(50_000);
        }
        $is_running = posix_kill($running, 0);
        posix_kill($running, 9);
        $this->assertFalse($is_running, 'The process that analyses is still running');
    }

    /**
     * @return iterable<string, array{0: int, 1: bool, 2?: string, 3?: list<string>}>
     * @psalm-pure
     */
    public static function provideSignalsToTheCommand(): iterable
    {
        // the numbers, as Windows has no constants for them
        yield 'SIGINT' => [2, false];
        yield 'SIGTERM' => [15, false];
        yield 'SIGINT, restarted' => [2, true];
        yield 'SIGTERM, restarted' => [15, true];
        yield 'SIGKILL, restarted' => [9, true];
        yield 'SIGTERM that the project ignores, restarted' => [15, true, 'ignores-signals'];
        yield 'SIGTERM, restarted, with a shutdown function that hangs' => [15, true, 'hangs-in-shutdown'];
        yield 'SIGINT, without pcntl_fork()' => [2, false, 'hangs', ['-d', 'disable_functions=pcntl_fork']];
        yield 'SIGTERM, restarted without pcntl_fork()' => [
            15, true, 'hangs', ['-d', 'disable_functions=pcntl_fork'],
        ];
    }

    #[DataProvider('provideWhetherPsalmRestarts')]
    public function testASignalStopsAProcessThatWaitsForItsInput(bool $restarts): void
    {
        if (!self::hasWatchdog()) {
            $this->markTestSkipped('Needs signals');
        }

        $this->writeFiles(['A.php' => self::A]);
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', $this->psalm, '--overlays-from=-', '--output-format=json',
                '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_ALLOW_XDEBUG' => $restarts ? false : '1'],
        );
        // which nobody closes
        $process->setInput(new InputStream());
        $process->setTimeout(15.0);
        $process->start();
        // it reads the request after it loaded the project
        usleep(2_000_000);
        $process->signal(15);
        $process->wait();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('worker_failed', self::decodeError($process->getOutput()), $process->getOutput());
    }

    /**
     * A pipe may never get the input there, see newProcess()
     */
    public function testTheInputOfAProcessIsAFileOnWindows(): void
    {
        $arguments = ['a b', '"quoted"', '100%', 'a&b', '^!'];
        $process = self::newProcess(
            [PHP_BINARY, '-r', 'echo json_encode([
                stream_get_contents(STDIN),
                (fstat(STDIN)["mode"] & 0170000) === 0100000,
                array_slice($argv, 1),
            ]);', '--', ...$arguments],
            $this->project,
            self::agentEnvVarsToUnset(),
            "{\"a\": \"%PATH% é\"}\n",
        );
        $process->mustRun();

        $this->assertSame(
            ["{\"a\": \"%PATH% é\"}\n", DIRECTORY_SEPARATOR === '\\', $arguments],
            json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * A shell with job control makes the first command of a pipeline the leader of its process group
     */
    public function testTheDeadlineDoesNotStopTheOtherCommandsOfAPipeline(): void
    {
        if (!self::hasWatchdog() || !function_exists('pcntl_exec')) {
            $this->markTestSkipped('Needs signals');
        }

        $this->writeSlowProject();
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, '-r', 'posix_setpgid(0, 0);
                if (pcntl_fork() === 0) {
                    fclose(STDOUT);
                    fclose(STDERR);
                    sleep(4);
                    file_put_contents("other.txt", "ended");
                    exit;
                }
                pcntl_exec(PHP_BINARY, array_slice($argv, 1));', $this->psalm,
                '--overlay=src/UseFn.php=src/UseFn.php', '--overlay-timeout=1', '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_ALLOW_XDEBUG' => '1', 'PSALM_TEST_SLOW' => 'ignores-signals'],
        );
        $process->start();
        while ($process->isRunning()) {
            usleep(20_000);
        }
        $this->assertNotContains($process->getExitCode(), [0, 2]);

        $give_up = microtime(true) + 6.0;
        while (!file_exists($this->project . '/other.txt') && microtime(true) < $give_up) {
            usleep(50_000);
        }
        $this->assertFileExists($this->project . '/other.txt');
    }

    #[DataProvider('provideWhetherPsalmRestarts')]
    public function testTheDeadlineStopsAProcessThatWaitsForItsInput(bool $restarts): void
    {
        if (!self::hasWatchdog()) {
            $this->markTestSkipped('The time limit of PHP does not count the time a process waits');
        }

        $this->writeFiles(['A.php' => self::A]);
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', $this->psalm, '--overlays-from=-', '--overlay-timeout=1',
                '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_ALLOW_XDEBUG' => $restarts ? false : '1'],
        );
        // which nobody closes
        $process->setInput(new InputStream());
        $process->setTimeout(10.0);
        $start = microtime(true);
        $process->start();
        // wait() throws for a process that a signal ended
        while ($process->isRunning()) {
            usleep(20_000);
        }

        $this->assertLessThan(4.0, microtime(true) - $start);
        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('timeout', self::decodeError($process->getOutput()), $process->getOutput());
    }

    /**
     * @return iterable<string, array{bool}>
     * @psalm-pure
     */
    public static function provideWhetherPsalmRestarts(): iterable
    {
        yield 'restarted' => [true];
        yield 'not restarted' => [false];
    }

    /**
     * @return int the process that loads the project, see slowFunctions()
     */
    private function waitForTheProject(Process $process): int
    {
        $file = $this->project . '/running.txt';
        $give_up = microtime(true) + 10.0;
        while (!file_exists($file) && $process->isRunning() && microtime(true) < $give_up) {
            usleep(20_000);
        }
        $this->assertFileExists($file, $process->getErrorOutput());

        return (int) file_get_contents($file);
    }

    public function testDeadlineStopsTheFreshProcess(): void
    {
        if (!self::hasWatchdog() || getenv('PSALM_OVERLAY_NO_FORK') === '1') {
            $this->markTestSkipped('No fresh process starts where Psalm does not fork: the passes run in the process');
        }

        $this->writeSlowProject();
        $this->recordReferences();

        // the configuration given by its absolute path, so that the processes of this run can be found
        $config = $this->project . '/psalm.xml';
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '-c', $config, '--overlays-from=-', '--output-format=json',
                '--overlay-timeout=1.5', '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_TEST_SLOW' => 'fresh'],
            json_encode(['overlays' => [[
                'path' => 'src/functions.php',
                'contents' => self::slowFunctions('string'),
            ]]], JSON_THROW_ON_ERROR),
        );
        $start = microtime(true);
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        $this->assertJson($process->getOutput(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame('timeout', self::decodeError($process->getOutput()));
        $this->assertLessThan(1.5 + 0.5, microtime(true) - $start);
        // nothing it started outlives it, but for the moment a fresh process takes to find that its owner is gone
        $give_up = microtime(true) + 1.0;
        do {
            $ps = self::newProcess(['ps', '-axww', '-o', 'command='], $this->project);
            $ps->mustRun();
        } while (str_contains($ps->getOutput(), $config) && microtime(true) < $give_up);
        $this->assertStringNotContainsString($config, $ps->getOutput());
    }

    public function testTheFreshProcessUsesTheThreadsOfTheCommand(): void
    {
        if (!self::hasWatchdog() || getenv('PSALM_OVERLAY_NO_FORK') === '1') {
            $this->markTestSkipped('No fresh process starts where Psalm does not fork: the passes run in the process');
        }

        $this->writeSlowProject();
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlays-from=-', '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_TEST_SLOW' => 'fresh-arguments'],
            json_encode(['overlays' => [[
                'path' => 'src/functions.php',
                'contents' => self::slowFunctions('string'),
            ]]], JSON_THROW_ON_ERROR),
        );
        $process->run();

        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $this->assertStringContainsString(
            '--threads=1',
            (string) file_get_contents($this->project . '/arguments.txt'),
        );
    }

    /**
     * A one-byte é in a string literal, in a file larger than a pipe holds
     */
    public function testTheFreshProcessGetsTheContentsAsTheyAre(): void
    {
        $a = "<?php namespace App;\nfinal class A { public const X = %d; /** @return 1 */ public function f(): int {"
            . " return strlen(\"\xE9\"); } }\n// " . str_repeat('x', 200_000);
        $this->writeFiles(['A.php' => sprintf($a, 1)]);
        file_put_contents($this->project . '/mutant.php', sprintf($a, 2));
        $this->recordReferences();

        // nothing comes after the terminator, but it is allowed
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlay=src/A.php=mutant.php', '--output-format=json', '--no-progress',
                '--threads=1', '--'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_OVERLAY_DEBUG' => '1'],
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $this->assertStringContainsString('"strategy":"S3-fresh"', $process->getErrorOutput());
    }

    /**
     * The restart loads opcache where php.ini doesn't. The caches are keyed on the functions of PHP, so a fresh process
     * with other extensions finds nothing recorded.
     */
    public function testTheFreshProcessHasTheExtensionsOfTheRestartedOne(): void
    {
        if (PHP_VERSION_ID >= 80_500 || !extension_loaded('Zend OPcache')) {
            $this->markTestSkipped('Needs opcache as an extension that php.ini can leave out: PHP 8.5 always has it');
        }

        $this->writeSlowProject();
        // not options of PHP, nor an empty variable: neither reaches the processes that Psalm starts
        $env = ['PHPRC' => $this->writeIniWithoutOpcache(), 'PHP_INI_SCAN_DIR' => $this->project . '/src'];
        $this->recordReferences(env: $env);

        [, , $stderr] = $this->overlay(
            ['src/functions.php' => self::slowFunctions('string')],
            [...$env, 'PSALM_TEST_SLOW' => 'extensions', 'PSALM_OVERLAY_DEBUG' => '1'],
        );

        $this->assertStringContainsString('"strategy":"S3-fresh"', $stderr);
        $extensions = (string) file_get_contents($this->project . '/extensions.txt');
        $this->assertStringContainsString('Zend OPcache', $extensions);
        $this->assertSame($extensions, file_get_contents($this->project . '/fresh-extensions.txt'));
    }

    /**
     * The settings of this PHP, which can load opcache but doesn't
     */
    private function writeIniWithoutOpcache(): string
    {
        $ini = '';
        foreach ([(string) php_ini_loaded_file(), ...explode(',', (string) php_ini_scanned_files())] as $file) {
            $ini .= trim($file) !== '' ? (string) file_get_contents(trim($file)) . "\n" : '';
        }

        $opcache = '/^\s*zend_extension\s*=\s*"?([^"\n]*opcache[^"\n]*).*$/mi';
        if (preg_match($opcache, $ini, $matches) === 1 && Path::isAbsolute($matches[1])) {
            $ini .= 'extension_dir="' . dirname($matches[1]) . "\"\n";
        }
        $file = $this->project . '/php.ini';
        file_put_contents($file, preg_replace($opcache, '', $ini) . "display_startup_errors=0\n");

        return $file;
    }

    #[DataProvider('provideSignals')]
    public function testASignalThatStopsTheRestartedProcessIsNoAnswer(int $signal): void
    {
        if (!self::hasWatchdog()) {
            $this->markTestSkipped('Needs posix to find and signal the restarted process');
        }

        $this->writeSlowProject();
        $this->recordReferences();

        $process = self::newProcess(
            // without opcache for the command line, Psalm restarts with it
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', $this->psalm, '--overlays-from=-', '--output-format=json',
                '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_ALLOW_XDEBUG' => false, 'PSALM_TEST_SLOW' => 'all'],
            json_encode(['overlays' => [['path' => 'src/UseFn.php', 'contents' => self::USE_FN]]], JSON_THROW_ON_ERROR),
        );
        $process->start();

        $restarted = null;
        $give_up = microtime(true) + 10.0;
        while ($restarted === null && $process->isRunning() && microtime(true) < $give_up) {
            $ps = self::newProcess(['ps', '-axww', '-o', 'pid=,ppid=,command='], $this->project);
            $ps->mustRun();
            foreach (explode("\n", $ps->getOutput()) as $line) {
                if (preg_match('/^\s*(\d+)\s+(\d+)\s+(.*)$/', $line, $columns)
                    && (int) $columns[2] === $process->getPid()
                    && str_contains($columns[3], ' -dopcache.')
                ) {
                    $restarted = (int) $columns[1];
                }
            }

            usleep(50_000);
        }

        if ($restarted === null) {
            $process->stop();
            $this->markTestSkipped('Psalm did not restart');
        }

        // while it loads the project
        posix_kill($restarted, $signal);
        $process->wait();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('worker_failed', self::decodeError($process->getOutput()), $process->getOutput());
    }

    /**
     * @return iterable<string, array{int}>
     * @psalm-pure
     */
    public static function provideSignals(): iterable
    {
        // the numbers, as Windows has no constants for them
        yield 'Ctrl-C' => [2];
        yield 'the OOM killer' => [9];
    }

    /**
     * The exit code of a process that something stopped on Windows, which has no signals, is any number
     */
    public function testARestartedProcessThatEndsWithAnotherExitCodeIsNoAnswer(): void
    {
        if (!function_exists('pcntl_exec')) {
            $this->markTestSkipped('Needs pcntl to replace the restarted process');
        }

        $this->writeSlowProject();
        $this->recordReferences();

        $process = self::newProcess(
            // without opcache for the command line, Psalm restarts with it
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', $this->psalm, '--overlays-from=-', '--no-progress',
                '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_ALLOW_XDEBUG' => false, 'PSALM_TEST_SLOW' => 'restarted-exits'],
            json_encode(['overlays' => [['path' => 'src/UseFn.php', 'contents' => self::USE_FN]]], JSON_THROW_ON_ERROR),
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('(worker_failed)', $process->getErrorOutput());
    }
}
