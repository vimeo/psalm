<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psalm\Tests\Config\Plugin\FactsPlugin;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

use function array_column;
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
use function glob;
use function hash_file;
use function is_resource;
use function json_decode;
use function json_encode;
use function ksort;
use function microtime;
use function mkdir;
use function php_ini_loaded_file;
use function php_ini_scanned_files;
use function posix_kill;
use function posix_mkfifo;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function realpath;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function stream_get_contents;
use function stream_set_blocking;
use function time;
use function touch;
use function trim;
use function unlink;
use function usleep;
use function var_export;

use const DIRECTORY_SEPARATOR;
use const GLOB_ONLYDIR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_VERSION_ID;

/**
 * The command around the analysis: its options, config and cache, how it fails, and the processes it runs
 */
final class OverlayCommandEndToEndTest extends OverlayEndToEndTestCase
{
    private const USE_FN = '<?php namespace App; final class UseFn { public function f(): int { return helper(1); } }';

    public function testThePathsOfAnOverlayCanContainEqualsSigns(): void
    {
        mkdir($this->project . '/src/php=8.4');
        $this->writeFiles(['php=8.4/A.php' => self::A]);
        $this->recordReferences();
        file_put_contents(
            $this->project . '/mutant=1.php',
            str_replace('return 1;', 'return "1";', self::A),
        );

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlay=src/php=8.4/A.php=mutant=1.php', '--output-format=json',
                '--no-progress', '--threads=1'],
            $this->project,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        /** @var array<string, mixed> $envelope */
        $envelope = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([
            ['InvalidReturnStatement', 'src/php=8.4/A.php', 'error'],
            ['InvalidReturnType', 'src/php=8.4/A.php', 'error'],
        ], self::summarize($envelope));
    }

    public function testNoCacheIsCreated(): void
    {
        $this->writeFiles(['A.php' => self::A]);

        [$kind] = $this->failure(['--overlay=src/A.php=src/A.php']);
        $this->assertSame('references_not_recorded', $kind);
        $this->assertDirectoryDoesNotExist($this->project . '/cache');

        // PHP keeps the compiled code of Psalm in the directory the recording run created, if it did
        $this->recordReferences();
        foreach ((array) glob($this->project . '/cache/*/opcache', GLOB_ONLYDIR) as $directory) {
            self::removeDirectory((string) $directory);
        }
        $this->overlay(['src/A.php' => self::A]);
        $this->assertSame([], glob($this->project . '/cache/*/opcache'));
    }

    public function testCacheIsNotWritten(): void
    {
        $this->useRecordedProject();
        $before = $this->cacheInventory();

        $this->overlay(['src/A.php' => str_replace('public function', 'private function', self::A)]);

        $this->assertSame($before, $this->cacheInventory());
    }

    public function testPreloadedStubs(): void
    {
        file_put_contents(
            $this->project . '/preload.phpstub',
            '<?php class PreloadBase { public function base(): int { return 1; } }',
        );
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<stubs><file name="preload.phpstub" preloadClasses="true" /></stubs></psalm>',
            self::CONFIG,
        ));
        $a = '<?php namespace App; final class A extends \PreloadBase { public function f(): int { return $this->base(); } }';
        $this->writeFiles(['A.php' => $a]);
        $this->recordReferences();

        // the snapshot is scanned only, each pass populates it
        [$code, , $stderr] = $this->overlay(
            ['src/A.php' => str_replace('return $this->base();', 'return $this->base() + 1;', $a)],
            ['PSALM_OVERLAY_DEBUG' => '1'],
        );
        $this->assertSame(0, $code);
        $this->assertStringContainsString('"populated_after_scan":0}', $stderr);

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlay=preload.phpstub=preload.phpstub', '--output-format=json', '--no-progress'],
            $this->project,
            self::agentEnvVarsToUnset(),
        );
        $process->run();
        $this->assertSame(255, $process->getExitCode());
        $this->assertSame('invalid_overlay', self::decodeError($process->getOutput()));
    }

    #[TestWith(['<stubs><file name="stub.phpstub" /></stubs>'])]
    #[TestWith(['<plugins><pluginClass class="App\StubPlugin" /></plugins>'])]
    public function testAnEditedStubFileMakesTheIndexStale(string $config): void
    {
        file_put_contents($this->project . '/stub.phpstub', '<?php class StubBase {}');
        file_put_contents($this->project . '/psalm.xml', str_replace('</psalm>', $config . '</psalm>', self::CONFIG));
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B, 'StubPlugin.php' => '<?php namespace App;
            final class StubPlugin implements \Psalm\Plugin\PluginEntryPointInterface {
                public function __invoke(
                    \Psalm\Plugin\RegistrationInterface $registration,
                    ?\SimpleXMLElement $config = null,
                ): void {
                    $registration->addStubFile(dirname(__DIR__) . "/stub.phpstub");
                }
            }']);
        $this->recordReferences();

        file_put_contents($this->project . '/stub.phpstub', '<?php class StubBase { public int $x = 1; }');

        [$kind, $message] = $this->failure(['--overlay=src/A.php=src/A.php']);
        $this->assertSame('references_stale', $kind);
        $this->assertStringContainsString('stub.phpstub changed', $message);
    }

    /**
     * @param string $file what changes after the recording, outside the project files
     */
    #[DataProvider('provideFilesOutsideTheProject')]
    public function testAChangeOutsideTheProjectFilesMakesTheIndexStale(string $file, string $reason): void
    {
        file_put_contents($this->project . '/psalm.xml', str_replace(
            ['</projectFiles>', '</psalm>'],
            [
                '</projectFiles><extraFiles><directory name="lib" /></extraFiles>',
                '<stubs><directory name="stubs" /></stubs></psalm>',
            ],
            self::CONFIG,
        ));
        file_put_contents(
            $this->project . '/composer.json',
            '{"autoload": {"psr-4": {"App\\\\": "src/", "Shared\\\\": "shared/"}, "files": ["shared/helpers.php"]}}',
        );
        foreach (['lib', 'stubs', 'shared'] as $directory) {
            mkdir($this->project . '/' . $directory);
        }
        file_put_contents($this->project . '/lib/V.php', '<?php namespace Lib; class V {}');
        file_put_contents($this->project . '/stubs/a.phpstub', '<?php class StubBase {}');
        file_put_contents($this->project . '/shared/helpers.php', '<?php function shared(): int { return 1; }');
        file_put_contents($this->project . '/shared/S.php', '<?php namespace Shared; class S {}');
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $this->project)->mustRun();
        $this->writeFiles(['A.php' => self::A, 'UsesS.php' => '<?php namespace App; final class UsesS extends \Shared\S {}']);
        $this->recordReferences();
        // it answers before
        $this->overlay(['src/A.php' => self::A]);

        file_put_contents($this->project . '/' . $file, '<?php class Added {}');

        [$kind, $message] = $this->failure(['--overlay=src/A.php=src/A.php']);
        $this->assertSame('references_stale', $kind);
        $this->assertStringContainsString($file . ' ' . $reason, str_replace('\\', '/', $message));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function provideFilesOutsideTheProject(): iterable
    {
        yield 'an autoloaded file' => ['shared/helpers.php', 'changed'];
        yield 'a class the autoloader finds' => ['shared/S.php', 'changed'];
        yield 'an added extra file' => ['lib/W.php', 'was added'];
        yield 'an added stub file' => ['stubs/b.phpstub', 'was added'];
    }

    public function testRecordingAgainAfterAConsolidationReplacesTheIndex(): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        self::newProcess(
            [PHP_BINARY, $this->psalm, '--consolidate-cache'],
            $this->project,
            self::agentEnvVarsToUnset(),
        )->mustRun();

        $this->writeFiles(['A.php' => str_replace('return 1;', 'return 2;', self::A)]);
        $this->recordReferences();

        [$code] = $this->overlay(['src/A.php' => self::A]);
        $this->assertSame(0, $code);
    }

    /**
     * An answer that compares a file as it was with one as it is now is none
     */
    public function testAFileThatChangesDuringAFreshRunIsNoAnswer(): void
    {
        if (!function_exists('pcntl_fork') || getenv('PSALM_OVERLAY_NO_FORK') === '1') {
            $this->markTestSkipped('No fresh process starts where Psalm does not fork: the passes run in the process');
        }

        $this->writeSlowProject();
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="EditingPlugin.php" /></plugins></psalm>',
            self::CONFIG,
        ));
        file_put_contents($this->project . '/EditingPlugin.php', '<?php
            use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
            use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;
            final class EditingPlugin implements AfterFileAnalysisInterface {
                public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void {
                    if (getenv("PSALM_OVERLAY_FRESH") === "1") {
                        file_put_contents(__DIR__ . "/src/UseFn.php", " ", FILE_APPEND);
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
                'contents' => self::slowFunctions('string'),
            ]]], JSON_THROW_ON_ERROR),
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $this->assertSame('project_changed', self::decodeError($process->getOutput()), $process->getOutput());
    }

    public function testConfigInASubdirectory(): void
    {
        mkdir($this->project . '/cfg');
        file_put_contents(
            $this->project . '/cfg/psalm.xml',
            str_replace(['"src"', '"cache"'], ['"../src"', '"../cache"'], self::CONFIG),
        );
        unlink($this->project . '/psalm.xml');
        file_put_contents(
            $this->project . '/composer.json',
            '{"autoload": {"psr-4": {"App\\\\": "src/"}, "files": ["src/functions.php"]}}',
        );
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $this->project)->mustRun();
        $this->writeFiles([
            'functions.php' => '<?php namespace App; function helper(int $i): int { return $i; }',
            'UseFn.php' => '<?php namespace App; final class UseFn { public function f(): int { return helper(1); } }',
        ]);
        // a relative path, as `vendor/bin/psalm` is, to a script on the same drive as the project
        mkdir($this->project . '/vendor/bin', 0777, true);
        file_put_contents($this->project . '/vendor/bin/psalm', '<?php require_once '
            . var_export(Path::join((string) realpath(dirname($this->psalm)), 'src/Psalm/Internal/Cli/Psalm.php'), true)
            . '; \Psalm\Internal\Cli\Psalm::run($argv);');
        $command = [PHP_BINARY, 'vendor/bin/psalm', '-c', 'cfg/psalm.xml', '--no-progress', '--threads=1'];

        $record = self::newProcess([...$command, '--record-references'], $this->project, self::agentEnvVarsToUnset());
        $record->run();
        $this->assertContains($record->getExitCode(), [0, 2], $record->getErrorOutput());

        // a new function signature takes a new process, which runs where this one started
        $params = ['overlays' => [[
            'path' => 'src/functions.php',
            'contents' => '<?php namespace App; function helper(int $i): string { return (string) $i; }',
        ]]];
        $process = self::newProcess(
            [...$command, '--overlays-from=-', '--output-format=json'],
            $this->project,
            self::agentEnvVarsToUnset(),
            json_encode($params, JSON_THROW_ON_ERROR),
        );
        $process->run();
        $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        /** @var array<string, mixed> $envelope */
        $envelope = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(
            ['InvalidReturnStatement', 'InvalidReturnType'],
            array_column(self::summarize($envelope), 0),
        );
    }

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
     * Whether the deadline interrupts a run within milliseconds, see OverlayExitGuard
     *
     * @psalm-pure
     */
    private static function hasWatchdog(): bool
    {
        return function_exists('pcntl_fork') && function_exists('pcntl_async_signals') && function_exists('posix_kill');
    }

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

    public function testPluginsWithUnknownReadsAreListed(): void
    {
        $this->writeSlowProject();
        // Psalm enables the plugin of a library the project requires, here one that does not declare what it reads
        file_put_contents($this->project . '/composer.json', str_replace(
            '{"autoload"',
            '{"require": {"doctrine/collections": "*"}, "autoload"',
            (string) file_get_contents($this->project . '/composer.json'),
        ));
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="ConfigPlugin.php" /></plugins></psalm>',
            self::CONFIG,
        ));
        foreach (['ConfigPlugin', 'OptionPlugin'] as $class) {
            file_put_contents(
                $this->project . '/' . $class . '.php',
                '<?php final class ' . $class . ' implements \Psalm\Plugin\EventHandler\AfterFileAnalysisInterface {
                    public static function afterAnalyzeFile(
                        \Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent $event,
                    ): void {}
                }',
            );
        }
        $options = ['--plugin=OptionPlugin.php'];
        $this->recordReferences($options);
        $debug = ['PSALM_OVERLAY_DEBUG' => '1'];
        $plugins = ['ConfigPlugin.php', 'OptionPlugin.php', 'weirdan/doctrine'];

        $body = ['src/UseFn.php' => str_replace('helper(1)', 'helper(2)', self::USE_FN)];
        [$code, $envelope] = $this->overlay($body, $debug, false, $options);
        $this->assertSame([0, $plugins], [$code, $envelope['plugins_with_unknown_reads'] ?? null]);

        [$code, $envelope] = $this->overlay($body, $debug, true, $options);
        $this->assertSame([0, [], $plugins], [$code, $envelope['not_checked'], $envelope['plugins_with_unknown_reads'] ?? null]);

        // a new signature of an autoloaded function takes a new process
        $signature = ['src/functions.php' => str_replace('int $i', 'int $i, int $j = 0', self::slowFunctions('int'))];
        [$code, $envelope, $stderr] = $this->overlay($signature, $debug, false, $options);
        $this->assertStringContainsString('"strategy":"S3-fresh"', $stderr);
        $this->assertSame([0, $plugins], [$code, $envelope['plugins_with_unknown_reads'] ?? null]);
    }

    public function testAFileAPluginReadsCannotBeOverlaidAndItsChangeOutdatesTheRecording(): void
    {
        $facts = $this->project . '/facts/deprecated.txt';
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        mkdir($this->project . '/facts');
        file_put_contents($facts, '');
        $plugins = '<plugins>' . FactsPlugin::DECLARATION . '</plugins></psalm>';
        file_put_contents($this->project . '/psalm.xml', str_replace('</psalm>', $plugins, self::CONFIG));
        // the recording has a key of its own
        $options = ['--no-reflection-cache'];
        $this->recordReferences($options);

        $this->assertSame(
            ['unsupported', (string) realpath($facts)
                . ' is read by the plugin FactsPlugin: its overlay is not supported yet'],
            $this->failure(['--overlay=facts/deprecated.txt=facts/deprecated.txt', ...$options]),
        );

        file_put_contents($facts, 'App\A');
        $this->assertSame(
            'references_not_recorded',
            $this->failure(['--overlay=src/A.php=src/A.php', ...$options])[0],
        );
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
     * @param resource|array{string, string} $output
     * @param list<string> $arguments
     * @return array{resource, array<int, resource>}
     */
    private function open(mixed $output, array $arguments): array
    {
        $env = getenv();
        foreach (self::agentEnvVarsToUnset() as $name => $_) {
            unset($env[$name]);
        }
        $process = proc_open(
            [PHP_BINARY, $this->psalm, ...$arguments, '--output-format=json', '--no-progress', '--threads=1'],
            [0 => ['pipe', 'r'], 1 => $output, 2 => ['pipe', 'w']],
            $pipes,
            $this->project,
            $env,
        );
        assert(is_resource($process));
        fclose($pipes[0]);
        unset($pipes[0]);
        /** @var array<int, resource> $pipes */

        return [$process, $pipes];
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

    public function testAPathThatLooksLikeAnOverlayOptionIsAPath(): void
    {
        file_put_contents($this->project . '/--overlay=A.php', '<?php namespace App; function f(): int { return ""; }');

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress', '--threads=1', '--', '--overlay=A.php'],
            $this->project,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertStringContainsString('InvalidReturnStatement', $process->getOutput(), $process->getErrorOutput());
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

    /**
     * Composer loads functions.php into every Psalm process: it does what PSALM_TEST_SLOW names, mostly sleep
     */
    private function writeSlowProject(): void
    {
        $this->autoloadFunctions();
        $this->writeFiles(['functions.php' => self::slowFunctions('int'), 'UseFn.php' => self::USE_FN]);
    }

    /**
     * @psalm-pure
     */
    private static function slowFunctions(string $return_type): string
    {
        return '<?php namespace App;
            $slow = getenv("PSALM_TEST_SLOW");
            if ($slow === "fresh-fails" && getenv("PSALM_OVERLAY_FRESH") === "1") {
                throw new \\RuntimeException("the fresh process fails while it loads the project");
            }
            if ($slow === "fresh-arguments" && getenv("PSALM_OVERLAY_FRESH") === "1") {
                file_put_contents(dirname(__DIR__) . "/arguments.txt", implode(" ", $_SERVER["argv"]));
            }
            if ($slow === "extensions") {
                // the process that restarts writes them first, the restarted one after it
                file_put_contents(
                    dirname(__DIR__) . (getenv("PSALM_OVERLAY_FRESH") === "1" ? "/fresh-extensions.txt" : "/extensions.txt"),
                    implode(" ", get_loaded_extensions()),
                );
            }
            $restarted = str_starts_with((string) getenv("PSALM_ALLOW_XDEBUG"), "internal|");
            if ($slow === "hangs-in-shutdown") {
                register_shutdown_function(static fn() => sleep(5));
            }
            if (in_array($slow, ["hangs", "ignores-signals", "hangs-in-shutdown"], true)
                && ($restarted || getenv("PSALM_ALLOW_XDEBUG") === "1")
            ) {
                if ($slow === "ignores-signals") {
                    foreach ([SIGINT, SIGALRM, SIGTERM] as $signal) {
                        pcntl_signal($signal, SIG_IGN);
                    }
                }
                file_put_contents(dirname(__DIR__) . "/running.tmp", (string) getmypid());
                rename(dirname(__DIR__) . "/running.tmp", dirname(__DIR__) . "/running.txt");
                sleep(30);
            }
            if ($slow === "restarted-exits" && $restarted) {
                pcntl_exec("/bin/sh", ["-c", "exit 1"]);
            }
            if ($slow === "shutdown") {
                register_shutdown_function(static function (): never {
                    file_put_contents(dirname(__DIR__) . "/shutdown.txt", "x", FILE_APPEND);
                    exit(2);
                });
            }
            if ($slow === "all"
                || ($slow === "restarted" && $restarted)
                || ($slow === "fresh" && getenv("PSALM_OVERLAY_FRESH") === "1")
            ) {
                usleep(2_000_000);
            }
            function helper(int $i): ' . $return_type . ' { return ' . ($return_type === 'int' ? '$i' : '(string) $i')
            . '; }';
    }

    public function testAColdCacheIsNotRecorded(): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        // what another version of Psalm finds: no parser cache of its own
        $parser_caches = glob($this->project . '/cache/*/php-parser', GLOB_ONLYDIR);
        $this->assertNotFalse($parser_caches);
        $this->assertCount(1, $parser_caches);
        self::removeDirectory($parser_caches[0]);

        $this->assertSame(
            ['references_not_recorded', 'The cache has nothing for this config and this version of Psalm: run '
                . '`psalm --record-references` with them first'],
            $this->failure(['--overlay=src/A.php=src/A.php']),
        );
    }

    public function testTheCacheOptionsOfTheRecordingRunAreAccepted(): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $options = ['--no-file-cache', '--no-reflection-cache'];
        $this->recordReferences($options);

        $overlays = ['src/A.php' => str_replace('public function', 'private function', self::A)];
        // GitHub Actions asks for --debug
        $env = ['GITHUB_ACTIONS' => 'true', 'RUNNER_DEBUG' => '1'];
        [$code, $envelope] = $this->overlay($overlays, $env, false, $options);

        $this->assertSame(2, $code);
        $this->assertSame([['InaccessibleMethod', 'src/B.php', 'error']], self::summarize($envelope));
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

    /** @return array<string, string> */
    private function cacheInventory(): array
    {
        $inventory = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $this->project . '/cache',
            FilesystemIterator::SKIP_DOTS,
        ));
        foreach ($files as $file) {
            assert($file instanceof SplFileInfo);
            // PHP keeps the compiled code of Psalm there, not the analysis
            if (str_contains((string) $file, DIRECTORY_SEPARATOR . 'opcache' . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $inventory[(string) $file] = (string) hash_file('xxh128', (string) $file) . ' ' . $file->getMTime();
        }
        ksort($inventory);

        return $inventory;
    }
}
