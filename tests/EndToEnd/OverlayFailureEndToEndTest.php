<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProvider;

use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function json_encode;
use function microtime;
use function proc_close;
use function str_repeat;
use function str_replace;
use function stream_get_contents;
use function time;
use function touch;
use function trim;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * How `psalm --overlay` fails: the kind of each failure and its exit code
 */
final class OverlayFailureEndToEndTest extends OverlayCommandEndToEndTestCase
{
    /**
     * @param list<string> $options
     */
    #[DataProvider('provideFailingPasses')]
    public function testAPassWithoutTheOverlaysThatFailsIsNoAnswer(
        string $failure,
        string $kind,
        string $message,
        array $options = [],
    ): void {
        if (!self::hasWatchdog() || getenv('PSALM_OVERLAY_NO_FORK') === '1') {
            $this->markTestSkipped('Where Psalm does not fork, the passes run one after the other');
        }

        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="Plugin.php" /></plugins></psalm>',
            self::CONFIG,
        ));
        // the pass with the overlay is not done when the other one fails
        file_put_contents($this->project . '/Plugin.php', <<<'PHP'
            <?php
            use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
            use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;

            final class Plugin implements AfterCodebasePopulatedInterface
            {
                public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
                {
                    $failure = getenv('PSALM_TEST_FAILURE');
                    if ($failure === false) {
                        return;
                    }

                    if ($event->getCodebase()->methodExists('App\A::added')) {
                        // it does not look whether its parent is gone: the run has to stop it
                        pcntl_alarm(0);
                        file_put_contents(__DIR__ . '/worker.tmp', getmypid());
                        rename(__DIR__ . '/worker.tmp', __DIR__ . '/worker');
                        self::wait();

                        return;
                    }

                    while (!file_exists(__DIR__ . '/worker')) {
                        usleep(10_000);
                    }
                    if ($failure === 'kill') {
                        posix_kill(getmypid(), SIGKILL);
                    }
                    if ($failure === 'throw') {
                        throw new RuntimeException('the plugin fails');
                    }
                    if ($failure === 'exit') {
                        exit(0);
                    }
                    if ($failure === 'memory') {
                        ini_set('memory_limit', (string) (memory_get_usage(true) + (1 << 24)));
                        for ($objects = [];; $objects[] = new stdClass());
                    }
                    self::wait();
                }

                // the signal that a worker gets every second ends a sleep()
                private static function wait(): void
                {
                    for ($end = microtime(true) + 90.0; microtime(true) < $end; usleep(10_000));
                }
            }
            PHP);
        $this->writeFiles(['A.php' => self::A]);
        $this->recordReferences();
        file_put_contents(
            $this->project . '/overlay.php',
            str_replace('public function foo', 'public function added(): void {} public function foo', self::A),
        );

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlay=src/A.php=overlay.php', '--output-format=json', '--no-progress',
                '--threads=1', ...$options],
            $this->project,
            // no restart: no other process answers for one that is killed
            [...self::agentEnvVarsToUnset(), 'PSALM_ALLOW_XDEBUG' => '1', 'PSALM_TEST_FAILURE' => $failure],
        );
        // less than the passes wait: the end of one must not depend on the other
        $process->setTimeout(60.0);
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame($kind, self::decodeError($process->getOutput()), $process->getOutput());
        $this->assertStringContainsString($message, $process->getOutput());
        // on a slow machine, the deadline may come before the worker starts
        if ($kind !== 'timeout' || file_exists($this->project . '/worker')) {
            $this->assertEnds((int) file_get_contents($this->project . '/worker'));
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3?: list<string>}>
     * @psalm-pure
     */
    public static function provideFailingPasses(): iterable
    {
        yield 'an exception' => ['throw', 'worker_failed', 'the plugin fails'];
        yield 'a signal' => ['kill', 'worker_failed', 'stopped'];
        yield 'an exit' => ['exit', 'worker_failed', 'stopped'];
        yield 'a fatal error' => ['memory', 'worker_failed', 'memory'];
        yield 'the deadline' => ['sleep', 'timeout', 'in time', ['--overlay-timeout=4']];
    }

    #[DataProvider('provideFailingScans')]
    public function testAFailureWhileTheProjectIsScannedIsAConfigFailure(string $failure): void
    {
        if ($failure === 'kill' && (!self::hasWatchdog() || getenv('PSALM_OVERLAY_NO_FORK') === '1')) {
            $this->markTestSkipped('Where Psalm does not fork, no process is left to answer');
        }

        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="Plugin.php" /></plugins></psalm>',
            self::CONFIG,
        ));
        file_put_contents($this->project . '/Plugin.php', <<<'PHP'
            <?php
            use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
            use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;

            final class Plugin implements AfterClassLikeVisitInterface
            {
                public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
                {
                    $failure = getenv('PSALM_TEST_FAILURE');
                    if ($failure === false || $event->getStorage()->name !== 'App\A') {
                        return;
                    }

                    if ($failure === 'kill') {
                        posix_kill(getmypid(), SIGKILL);
                    }
                    if ($failure === 'exit') {
                        exit(3);
                    }
                    throw new RuntimeException('the plugin fails');
                }
            }
            PHP);
        $this->writeFiles(['A.php' => self::A]);
        // the overlay run visits the classes again
        $options = ['--no-reflection-cache'];
        $this->recordReferences($options);

        [$kind] = $this->failure(
            ['--overlay=src/A.php=src/A.php', ...$options],
            // no restart: no other process answers for one that is killed
            ['PSALM_ALLOW_XDEBUG' => '1', 'PSALM_TEST_FAILURE' => $failure],
        );

        $this->assertSame('config', $kind);
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideFailingScans(): iterable
    {
        yield 'an exception in the scan' => ['throw'];
        yield 'an exit in the scan' => ['exit'];
        yield 'a signal in the scan' => ['kill'];
    }

    public function testWhatAHookRegistersForTheEndOfTheProcessIsNotPartOfTheAnswer(): void
    {
        if (!self::hasWatchdog() || getenv('PSALM_OVERLAY_NO_FORK') === '1') {
            $this->markTestSkipped('Where Psalm does not fork, the hook runs in the process that answers');
        }

        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="Plugin.php" /></plugins></psalm>',
            self::CONFIG,
        ));
        file_put_contents($this->project . '/Plugin.php', <<<'PHP'
            <?php
            use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
            use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;

            final class Plugin implements AfterCodebasePopulatedInterface
            {
                public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
                {
                    register_shutdown_function(static function (): void {
                        fwrite(STDOUT, "shutdown\n");
                    });
                }
            }
            PHP);
        $this->writeFiles(['A.php' => self::A]);
        $this->recordReferences();

        // decodes the whole output
        [$code] = $this->overlay(['src/A.php' => str_replace('return 1', 'return 2', self::A)]);

        $this->assertSame(0, $code);
    }

    /**
     * A process that ended stays a zombie where nothing reaps it, as in a container without an init process
     */
    private function assertEnds(int $pid): void
    {
        $give_up = microtime(true) + 1.5;
        do {
            $ps = self::newProcess(['ps', '-o', 'stat=', '-p', (string) $pid], $this->project);
            $ps->run();
            $state = trim($ps->getOutput());
        } while ($state !== '' && $state[0] !== 'Z' && microtime(true) < $give_up);

        $this->assertMatchesRegularExpression('/^(Z.*)?$/', $state);
    }

    public function testAnAnswerThatCannotBeWrittenExits255(): void
    {
        $this->useRecordedProject();
        $before = $this->cacheInventory();

        [$process, $pipes] = $this->open(['pipe', 'w'], ['--overlay=src/A.php=src/A.php']);
        // nobody reads the answer
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(255, proc_close($process), $stderr);
        // no report of a crash either
        $this->assertSame($before, $this->cacheInventory());
    }

    public function testTheFreshProcessFailureKeepsItsKind(): void
    {
        if (!self::hasWatchdog() || getenv('PSALM_OVERLAY_NO_FORK') === '1') {
            $this->markTestSkipped('No fresh process starts where Psalm does not fork: the passes run in the process');
        }

        $this->writeSlowProject();
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlays-from=-', '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_TEST_SLOW' => 'fresh-fails'],
            json_encode(['overlays' => [[
                'path' => 'src/functions.php',
                'contents' => self::slowFunctions('string'),
            ]]], JSON_THROW_ON_ERROR),
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        // what the fresh process was doing when it failed, as it answered, not the kind of every worker failure
        $this->assertSame('config', self::decodeError($process->getOutput()), $process->getOutput());
    }

    /**
     * A client stops at a config failure, as every other request would get it too
     */
    public function testACrashWhileTheFreshProcessScansTheOverlayIsNoConfigFailure(): void
    {
        if (!function_exists('pcntl_fork') || getenv('PSALM_OVERLAY_NO_FORK') === '1') {
            $this->markTestSkipped('No fresh process starts where Psalm does not fork: the passes run in the process');
        }

        $this->writeSlowProject();
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="CrashingPlugin.php" /></plugins></psalm>',
            self::CONFIG,
        ));
        file_put_contents($this->project . '/CrashingPlugin.php', '<?php
            use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
            use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
            final class CrashingPlugin implements AfterClassLikeVisitInterface {
                public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void {
                    if (getenv("PSALM_OVERLAY_FRESH") === "1" && $event->getStorage()->name === "App\Added") {
                        throw new \RuntimeException("Cannot scan App\Added");
                    }
                }
            }');
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlays-from=-', '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            self::agentEnvVarsToUnset(),
            json_encode(['overlays' => [[
                'path' => 'src/functions.php',
                'contents' => self::slowFunctions('string') . ' final class Added {}',
            ]]], JSON_THROW_ON_ERROR),
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $this->assertStringContainsString('Cannot scan App\Added', $process->getErrorOutput());
        $this->assertSame('worker_failed', self::decodeError($process->getOutput()), $process->getOutput());
    }

    /**
     * The request is larger than a pipe holds, and the process stops before it reads it
     */
    public function testAFreshProcessThatDoesNotReadTheRequestKeepsItsKind(): void
    {
        if (!self::hasWatchdog() || getenv('PSALM_OVERLAY_NO_FORK') === '1') {
            $this->markTestSkipped('No fresh process starts where Psalm does not fork: the passes run in the process');
        }

        $this->writeSlowProject();
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlays-from=-', '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_TEST_SLOW' => 'fresh-fails'],
            json_encode(['overlays' => [[
                'path' => 'src/functions.php',
                'contents' => self::slowFunctions('string') . '// ' . str_repeat('x', 200_000),
            ]]], JSON_THROW_ON_ERROR),
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('config', self::decodeError($process->getOutput()), $process->getOutput());
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('provideAnswers')]
    public function testAShutdownFunctionOfTheProjectDoesNotChangeTheExitCode(int $code, array $arguments): void
    {
        $this->writeSlowProject();
        $this->recordReferences();
        $trace = $this->project . '/shutdown.txt';

        $process = self::newProcess(
            // without opcache for the command line, Psalm restarts with it: the function is in both processes
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', $this->psalm, ...$arguments, '--output-format=json',
                '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_ALLOW_XDEBUG' => false, 'PSALM_TEST_SLOW' => 'shutdown'],
        );
        $process->run();

        $this->assertSame($code, $process->getExitCode(), $process->getErrorOutput());
        $this->assertJson($process->getOutput());
        // it runs all the same: it may have something to clean up
        $this->assertSame('xx', file_get_contents($trace));
    }

    /**
     * @return iterable<string, array{int, list<string>}>
     * @psalm-pure
     */
    public static function provideAnswers(): iterable
    {
        yield 'no new error' => [0, ['--overlay=src/UseFn.php=src/UseFn.php']];
        yield 'failure' => [255, ['--overlay=src/UseFn.php=missing.php']];
    }

    public function testAMissingPluginFileIsAConfigFailure(): void
    {
        $this->useRecordedProject();

        $this->assertSame(
            ['config', 'Cannot find plugin file missing.php'],
            $this->failure(['--overlay=src/A.php=src/A.php', '--plugin=missing.php']),
        );
    }

    public function testAMissingBaselineIsAConfigFailure(): void
    {
        $this->useRecordedProject();

        $this->assertSame(
            ['config', 'Could not read the baseline: missing.xml does not exist or is not readable. '
                . 'Create it with --set-baseline=missing.xml'],
            $this->failure(['--overlay=src/A.php=src/A.php', '--use-baseline=missing.xml']),
        );
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('provideFailures')]
    public function testFailuresExit255WithTheirKind(string $kind, bool $record, array $arguments): void
    {
        if ($record && $kind !== 'references_stale') {
            $this->useRecordedProject();
        } else {
            $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
            if ($record) {
                $this->recordReferences();
            }
        }
        $cache = $record ? $this->cacheInventory() : [];

        if ($kind === 'references_stale') {
            touch($this->project . '/src/B.php', time() + 10);
            file_put_contents($this->project . '/src/B.php', self::B . "\n");
        }

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--output-format=json', '--no-progress', '--threads=1', ...$arguments],
            $this->project,
            self::agentEnvVarsToUnset(),
            '{"overlays": [{"path": "src/A.php", "deleted": true}]}',
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        // the output is the answer alone
        $this->assertSame(
            $kind,
            self::decodeError($process->getOutput()),
        );
        if ($record) {
            $this->assertSame($cache, $this->cacheInventory());
        }
    }

    /**
     * @return iterable<string, array{string, bool, list<string>}>
     * @psalm-pure
     */
    public static function provideFailures(): iterable
    {
        yield 'no reference index' => ['references_not_recorded', false, ['--overlay=src/A.php=src/A.php']];
        yield 'stale reference index' => ['references_stale', true, ['--overlay=src/A.php=src/A.php']];
        yield 'config error before it loads' => ['config', true, ['-c', 'missing.xml', '--overlay=src/A.php=src/A.php']];
        yield 'unreadable replacement' => ['invalid_overlay', true, ['--overlay=src/A.php=missing.php']];
        yield 'deleted file' => ['unsupported', true, ['--overlays-from=-']];
        yield 'file that does not exist' => ['unsupported', true, ['--overlay=src/New.php=src/A.php']];
        yield 'equals sign in the path of a file that does not exist'
            => ['unsupported', true, ['--overlay=src/New=1.php=src/A.php']];
        yield 'no equals sign' => ['invalid_request', true, ['--overlay=src/A.php']];
        yield 'path argument' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', 'src']];
        yield 'baseline update' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--update-baseline']];
        yield 'baseline that is another XML file' => ['config', true, ['--overlay=src/A.php=src/A.php', '--use-baseline=psalm.xml']];
        yield 'overlay of the config' => ['invalid_overlay', true, ['--overlay=psalm.xml=psalm.xml']];
        yield 'overlay of a file that is not scanned'
            => ['invalid_overlay', true, ['--overlay=vendor/autoload.php=src/A.php']];
        yield 'deadline' => ['timeout', true, ['--overlay=src/A.php=src/B.php', '--overlay-timeout=0.001']];
        yield 'global cache removal' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--clear-global-cache']];
        yield 'cache consolidation' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--consolidate-cache']];
        yield 'report file' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--report=report.json']];
        yield 'performance profile' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--profile']];
        yield 'version' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--version']];
        yield 'file option' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '-f', 'missing.php']];
        yield 'reference cache off' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--no-reference-cache']];
    }
}
