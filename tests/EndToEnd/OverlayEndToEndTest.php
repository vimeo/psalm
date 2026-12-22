<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use FilesystemIterator;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

use function array_column;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_values;
use function assert;
use function basename;
use function dirname;
use function explode;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function glob;
use function hash_file;
use function in_array;
use function is_dir;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function microtime;
use function mkdir;
use function posix_kill;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function sort;
use function str_contains;
use function str_replace;
use function stream_get_contents;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function touch;
use function unlink;
use function usleep;
use function var_export;

use const DIRECTORY_SEPARATOR;
use const GLOB_ONLYDIR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * `psalm --overlay`, run as a process the way Infection runs it
 */
final class OverlayEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    private const CONFIG = <<<'XML'
        <?xml version="1.0"?>
        <psalm errorLevel="1" findUnusedCode="false" runTaintAnalysis="false" cacheDirectory="cache">
            <projectFiles><directory name="src" /></projectFiles>
        </psalm>
        XML;

    private const A = <<<'PHP'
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

    private const B = <<<'PHP'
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

    private const USE_FN = '<?php namespace App; final class UseFn { public function f(): int { return helper(1); } }';

    private string $project;

    #[Override]
    public function setUp(): void
    {
        $project = tempnam(sys_get_temp_dir(), 'PsalmOverlayTest_');
        assert($project !== false);
        unlink($project);
        $this->project = $project;
        mkdir($this->project . '/src', 0777, true);
        file_put_contents($this->project . '/composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}}');
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $this->project)->mustRun();
        file_put_contents($this->project . '/psalm.xml', self::CONFIG);
    }

    #[Override]
    public function tearDown(): void
    {
        self::removeDirectory($this->project);
    }

    public function testNewErrorExitsTwoWithTheEnvelope(): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();

        [$code, $envelope] = $this->overlay(['src/A.php' => str_replace('public function', 'private function', self::A)]);

        $this->assertSame(2, $code);
        $this->assertSame(
            ['protocol', 'new_issues', 'analyzed_files', 'not_checked', 'not_modelled'],
            array_keys($envelope),
        );
        $this->assertSame(1, $envelope['protocol']);
        $this->assertSame(['src/A.php', 'src/B.php'], $envelope['analyzed_files']);
        $this->assertSame(['unused_code'], $envelope['not_checked']);
        $this->assertSame([], $envelope['not_modelled']);
        $this->assertSame([['InaccessibleMethod', 'src/B.php', 'error']], self::summarize($envelope));
    }

    public function testNoNewErrorExitsZero(): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();

        [$code, $envelope] = $this->overlay(['src/A.php' => "<?php\n// shifted\n" . substr(self::A, 6)]);

        $this->assertSame(0, $code);
        $this->assertSame([], $envelope['new_issues']);
    }

    public function testPreExistingErrorIsNotNew(): void
    {
        $with_error = str_replace('return 1;', 'return "1";', self::A);
        $this->writeFiles(['A.php' => $with_error, 'B.php' => self::B]);
        $this->recordReferences();

        // the line of the issue moves, its snippet changes: neither makes it new
        [$code, $envelope] = $this->overlay([
            'src/A.php' => str_replace('return "1";', "\n        return  \"1\";", $with_error),
        ]);

        $this->assertSame(0, $code);
        $this->assertSame([], $envelope['new_issues']);
    }

    #[DataProvider('provideLiterals')]
    public function testAnotherLiteralInAPreExistingErrorIsNotNew(string $signature, string $old, string $new): void
    {
        $with_error = str_replace(['foo(): int', 'return 1;'], [$signature, 'return ' . $old . ';'], self::A);
        $this->writeFiles(['A.php' => $with_error]);
        $this->recordReferences();

        [$code, $envelope] = $this->overlay(['src/A.php' => str_replace($old, $new, $with_error)]);

        $this->assertSame(0, $code);
        $this->assertSame([], $envelope['new_issues']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function provideLiterals(): iterable
    {
        yield 'another number' => ['foo(): int', '"1"', '"2"'];
        yield 'another path' => ['foo(bool $b): string', '$b ? "/admin" : null', '$b ? "/administration" : null'];
    }

    public function testNoForkPathGivesTheSameAnswer(): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        $overlay = ['src/A.php' => str_replace('public function', 'private function', self::A)];

        $this->assertSame(
            $this->overlay($overlay),
            $this->overlay($overlay, ['PSALM_OVERLAY_NO_FORK' => '1']),
        );
    }

    public function testSignatureChangeAnalysesTheDependentsTheIndexNames(): void
    {
        $a = '<?php namespace App; class A { public function foo(): int { return 1; } }';
        $this->writeFiles([
            'A.php' => $a,
            'B.php' => '<?php namespace App; final class B { public function f(A $a): int { return $a->foo(); } }',
            'C.php' => '<?php namespace App; final class C { public function f(): int { return 1; } }',
        ]);
        $this->recordReferences();
        $overlay = ['src/A.php' => str_replace('foo(): int { return 1; }', 'foo(): string { return ""; }', $a)];

        [, $envelope] = $this->overlay($overlay);
        // C references nothing of A
        $this->assertSame(['src/A.php', 'src/B.php'], $envelope['analyzed_files']);
        $this->assertSame(
            [['InvalidReturnStatement', 'src/B.php', 'error'], ['InvalidReturnType', 'src/B.php', 'error']],
            self::summarize($envelope),
        );

        // every project file, to compare with
        [, $all_files] = $this->overlay($overlay, ['PSALM_OVERLAY_SIGNATURE_SCOPE' => 'project']);
        $this->assertSame(['src/A.php', 'src/B.php', 'src/C.php'], $all_files['analyzed_files']);
        $this->assertSame($envelope['new_issues'], $all_files['new_issues']);
    }

    public function testVisibilityChangeAnalysesTheReferencesOfTheMember(): void
    {
        $a = '<?php namespace App; class A { public function foo(): int { return 1; } public function bar(): void {} }';
        $this->writeFiles([
            'A.php' => $a,
            'B.php' => '<?php namespace App; final class B { public function f(A $a): int { return $a->foo(); } }',
            'C.php' => '<?php namespace App; final class C { public function f(A $a): void { $a->bar(); } }',
        ]);
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlays-from=-', '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_OVERLAY_VERIFY' => '1'],
            json_encode(['overlays' => [[
                'path' => 'src/A.php',
                'contents' => str_replace('public function foo', 'private function foo', $a),
            ]]], JSON_THROW_ON_ERROR),
        );
        $process->run();
        /** @var array{analyzed_files: list<string>, new_issues: list<array<string, mixed>>} $envelope */
        $envelope = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        // C references A, but not foo()
        $this->assertSame(['src/A.php', 'src/B.php'], $envelope['analyzed_files']);
        $this->assertSame([['InaccessibleMethod', 'src/B.php', 'error']], self::summarize($envelope));
        // the answer every file that references A gives
        $this->assertStringContainsString('"verify":"same"', $process->getErrorOutput());
    }

    public function testCacheIsNotWritten(): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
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

    public function testAnEditedStubFileMakesTheIndexStale(): void
    {
        file_put_contents($this->project . '/stub.phpstub', '<?php class StubBase {}');
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<stubs><file name="stub.phpstub" /></stubs></psalm>',
            self::CONFIG,
        ));
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();

        file_put_contents($this->project . '/stub.phpstub', '<?php class StubBase { public int $x = 1; }');

        [$kind, $message] = $this->failure(['--overlay=src/A.php=src/A.php']);
        $this->assertSame('references_stale', $kind);
        $this->assertStringContainsString('stub.phpstub changed', $message);
    }

    /**
     * The changed file is one that only the run itself finds
     *
     * @param array<string, string> $files
     * @param array{string, ?string} $change a file and its contents once the references are recorded
     */
    #[DataProvider('provideInputsOfTheRun')]
    public function testAChangedInputThatTheConfigDoesNotNameMakesTheIndexStale(
        string $config,
        array $files,
        array $change,
    ): void {
        file_put_contents($this->project . '/psalm.xml', $config);
        $this->writeProject([], [...$files, 'src/A.php' => self::A]);
        $this->recordReferences();
        $this->assertSame([], $this->overlay(['src/A.php' => self::A])[1]['new_issues']);

        file_put_contents($this->project . '/' . $change[0], $change[1]);

        [$kind, $message] = $this->failure(['--overlay=src/A.php=src/A.php']);
        $this->assertSame('references_stale', $kind);
        $this->assertStringContainsString($change[0] . ' changed', $message);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, array{string, string}}>
     * @psalm-pure
     */
    public static function provideInputsOfTheRun(): iterable
    {
        $with_plugin = str_replace(
            '</psalm>',
            '<plugins><pluginClass class="App\\Plugin\\Plugin" /></plugins></psalm>',
            str_replace('name="src" />', 'name="src" /><ignoreFiles><directory name="src/Plugin" /></ignoreFiles>', self::CONFIG),
        );
        $plugin = '<?php namespace App\\Plugin;
            final class Plugin implements \\Psalm\\Plugin\\PluginEntryPointInterface {
                public function __invoke(
                    \\Psalm\\Plugin\\RegistrationInterface $registration,
                    ?\\SimpleXMLElement $config = null,
                ): void {
                    array_map($registration->addStubFile(...), glob(dirname(__DIR__, 2) . "/stubs/*.phpstub"));
                }
            }';
        $stubs = ['src/Plugin/Plugin.php' => $plugin, 'stubs/one.phpstub' => '<?php class One {}'];

        yield 'stub a plugin registers' => [
            $with_plugin,
            $stubs,
            ['stubs/one.phpstub', '<?php class One { public int $x = 1; }'],
        ];
        yield 'stub a plugin registers since the references were recorded' => [
            $with_plugin,
            $stubs,
            ['stubs/two.phpstub', '<?php class Two {}'],
        ];

        $meta = '<?php namespace PHPSTORM_META { override(\\App\\make(0), map(["a" => \\App\\A::class])); }';
        yield '.phpstorm.meta.php' => [
            self::CONFIG,
            ['.phpstorm.meta.php' => $meta],
            ['.phpstorm.meta.php', str_replace('"a"', '"b"', $meta)],
        ];
        yield 'new file in the directory .phpstorm.meta.php' => [
            self::CONFIG,
            ['.phpstorm.meta.php/one.meta.php' => $meta],
            ['.phpstorm.meta.php/two.meta.php', $meta],
        ];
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
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();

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
        // the configuration and the scan alone take longer; without pcntl PHP's time limit counts whole seconds
        $this->assertLessThan(self::hasWatchdog() ? 0.25 + 0.5 : 1.0 + 1.0, $elapsed);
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

    public function testNotCheckedListsWhatTheConfigRuns(): void
    {
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<issueHandlers><ClassMustBeFinal errorLevel="suppress" /></issueHandlers></psalm>',
            self::CONFIG,
        ));
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();

        [, $envelope] = $this->overlay(['src/A.php' => str_replace('public function', 'private function', self::A)]);

        $this->assertSame([], $envelope['not_checked']);
    }

    public function testNotModelledListsThePlugins(): void
    {
        $this->writeSlowProject();
        // Psalm enables the plugin of a library the project requires
        file_put_contents($this->project . '/composer.json', str_replace(
            '{"autoload"',
            '{"require-dev": {"phpunit/phpunit": "*"}, "autoload"',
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
        $plugins = ['ConfigPlugin.php', 'OptionPlugin.php', 'psalm/phpunit'];

        $body = ['src/UseFn.php' => str_replace('helper(1)', 'helper(2)', self::USE_FN)];
        [$code, $envelope] = $this->overlay($body, $debug, false, $options);
        $this->assertSame([0, $plugins], [$code, $envelope['not_modelled'] ?? null]);

        [$code, $envelope] = $this->overlay($body, $debug, true, $options);
        $this->assertSame([0, [], $plugins], [$code, $envelope['not_checked'], $envelope['not_modelled'] ?? null]);

        // a new signature of an autoloaded function takes a new process
        $signature = ['src/functions.php' => str_replace('int $i', 'int $i, int $j = 0', self::slowFunctions('int'))];
        [$code, $envelope, $stderr] = $this->overlay($signature, $debug, false, $options);
        $this->assertStringContainsString('"strategy":"S3-fresh"', $stderr);
        $this->assertSame([0, $plugins], [$code, $envelope['not_modelled'] ?? null]);
    }

    public function testAnAnswerThatCannotBeWrittenExits255(): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();

        $env = getenv();
        foreach (self::agentEnvVarsToUnset() as $name => $_) {
            unset($env[$name]);
        }
        $process = proc_open(
            [PHP_BINARY, $this->psalm, '--overlay=src/A.php=src/A.php', '--output-format=json', '--no-progress'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->project,
            $env,
        );
        assert(is_resource($process));
        // nobody reads the answer
        fclose($pipes[0]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(255, proc_close($process), $stderr);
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
        // nothing it started outlives it
        $ps = self::newProcess(['ps', '-axww', '-o', 'command='], $this->project);
        $ps->mustRun();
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
     * Composer loads functions.php into every Psalm process: it sleeps in those that PSALM_TEST_SLOW names
     */
    private function writeSlowProject(): void
    {
        file_put_contents(
            $this->project . '/composer.json',
            '{"autoload": {"psr-4": {"App\\\\": "src/"}, "files": ["src/functions.php"]}}',
        );
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $this->project)->mustRun();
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
            $restarted = str_starts_with((string) getenv("PSALM_ALLOW_XDEBUG"), "internal|");
            if ($slow === "restarted-exits" && $restarted) {
                register_shutdown_function(static function (): never { exit(1); });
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

    public function testAMissingBaselineIsAConfigFailure(): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();

        $this->assertSame(
            ['config', 'Could not read the baseline: missing.xml does not exist or is not readable. '
                . 'Create it with --set-baseline=missing.xml'],
            $this->failure(['--overlay=src/A.php=src/A.php', '--use-baseline=missing.xml']),
        );
    }

    /**
     * @param list<string> $arguments
     * @return array{string, string} the kind and the message of the error the command answers with exit code 255
     */
    private function failure(array $arguments): array
    {
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--output-format=json', '--no-progress', '--threads=1', ...$arguments],
            $this->project,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        /** @var array{error: array{kind: string, message: string}} $answer */
        $answer = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        return [$answer['error']['kind'], $answer['error']['message']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('provideFailures')]
    public function testFailuresExit255WithTheirKind(string $kind, bool $record, array $arguments): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        if ($record) {
            $this->recordReferences();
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
        yield 'path argument' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', 'src']];
        yield 'baseline update' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--update-baseline']];
        yield 'overlay of the config' => ['invalid_overlay', true, ['--overlay=psalm.xml=psalm.xml']];
        yield 'deadline' => ['timeout', true, ['--overlay=src/A.php=src/B.php', '--overlay-timeout=0.001']];
        yield 'global cache removal' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--clear-global-cache']];
        yield 'cache consolidation' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--consolidate-cache']];
        yield 'report file' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--report=report.json']];
        yield 'performance profile' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--profile']];
        yield 'version' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--version']];
        yield 'file option' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '-f', 'missing.php']];
        yield 'reference cache off' => ['invalid_request', true, ['--overlay=src/A.php=src/A.php', '--no-reference-cache']];
    }

    /**
     * The dependents the reference index finds, and the files a change reaches without an edge
     *
     * @param array<string, string> $files
     * @param array<string, string> $overlays
     * @param list<array{string, string, string}> $expected type, file, severity
     * @param bool $whole_project whether the request asks for every project file
     */
    #[DataProvider('provideDependents')]
    public function testIssuesInDependentFiles(
        array $files,
        array $overlays,
        array $expected,
        bool $whole_project = false,
    ): void {
        $this->writeFiles($files);

        if (isset($files['functions.php'])) {
            // as a project declares its functions
            file_put_contents(
                $this->project . '/composer.json',
                '{"autoload": {"psr-4": {"App\\\\": "src/"}, "files": ["src/functions.php"]}}',
            );
            self::newProcess(['composer', 'dump-autoload', '--quiet'], $this->project)->mustRun();
        }

        $this->recordReferences();

        [, $envelope] = $this->overlay($overlays, [], $whole_project);

        $this->assertSame($expected, self::summarize($envelope));
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: array<string, string>,
     *     2: list<array{string, string, string}>, 3?: bool}>
     * @psalm-pure
     */
    public static function provideDependents(): iterable
    {
        $a = '<?php namespace App; class A { public function foo(): void {} public const Y = 10; }';

        yield 'caller in a trait' => [
            [
                'A.php' => $a,
                'T.php' => '<?php namespace App; trait T { public function viaTrait(A $a): void { $a->foo(); } }',
                'C.php' => '<?php namespace App; final class C { use T; }',
            ],
            ['src/A.php' => str_replace('public function foo', 'private function foo', $a)],
            [['InaccessibleMethod', 'src/T.php', 'error']],
        ];

        yield 'constant expression of another class' => [
            [
                'A.php' => $a,
                'B.php' => '<?php namespace App; final class B { public const X = A::Y * 2; }',
                'D.php' => '<?php namespace App; final class D { public function f(): bool { return B::X === 20; } }',
            ],
            ['src/A.php' => str_replace('Y = 10', 'Y = 11', $a)],
            [['TypeDoesNotContainType', 'src/D.php', 'error']],
        ];

        yield 'imported type alias' => [
            [
                'A.php' => '<?php namespace App; /** @psalm-type TA = array{a: int} */ final class A {}',
                'Imp.php' => '<?php namespace App;
                    /** @psalm-import-type TA from A */
                    final class Imp {
                        /** @param TA $x */
                        public function f(array $x): int { return $x["a"]; }
                    }',
            ],
            ['src/A.php' => '<?php namespace App; /** @psalm-type TA = array{a: string} */ final class A {}'],
            [['InvalidReturnStatement', 'src/Imp.php', 'error'], ['InvalidReturnType', 'src/Imp.php', 'error']],
        ];

        yield 'function signature' => [
            [
                'functions.php' => '<?php namespace App; function helper(int $i): int { return $i; }',
                'UseFn.php' => '<?php namespace App; final class UseFn { public function f(): int { return helper(1); } }',
            ],
            ['src/functions.php' => '<?php namespace App; function helper(int $i): string { return (string) $i; }'],
            [['InvalidReturnStatement', 'src/UseFn.php', 'error'], ['InvalidReturnType', 'src/UseFn.php', 'error']],
        ];

        yield 'function signature, whole project' => [
            [
                'functions.php' => '<?php namespace App; function helper(int $i): int { return $i; }',
                'UseFn.php' => '<?php namespace App; final class UseFn { public function f(): int { return helper(1); } }',
            ],
            ['src/functions.php' => '<?php namespace App; function helper(int $i): string { return (string) $i; }'],
            [['InvalidReturnStatement', 'src/UseFn.php', 'error'], ['InvalidReturnType', 'src/UseFn.php', 'error']],
            true,
        ];

        // the process has loaded the file as it is on disk: what the overlay removes is not taken from it
        yield 'function removed from an autoloaded file' => [
            [
                'functions.php' => '<?php
                    if (!function_exists("windows_os")) { function windows_os(): bool { return false; } }
                    if (!function_exists("unix_os")) { function unix_os(): bool { return true; } }',
                'UseFn.php' => '<?php namespace App; final class UseFn { public function f(): bool { return windows_os(); } }',
            ],
            ['src/functions.php' => '<?php
                    if (!function_exists("unix_os")) { function unix_os(): bool { return true; } }'],
            [['MixedReturnStatement', 'src/UseFn.php', 'error'], ['UndefinedFunction', 'src/UseFn.php', 'error']],
        ];

        yield 'constant removed from an autoloaded file' => [
            [
                'functions.php' => '<?php namespace App; const LIMIT = 1; function helper(): int { return 1; }',
                'UseFn.php' => '<?php namespace App; final class UseFn { public function f(): int { return LIMIT; } }',
            ],
            ['src/functions.php' => '<?php namespace App; function helper(): int { return 1; }'],
            [['MixedReturnStatement', 'src/UseFn.php', 'error'], ['UndefinedConstant', 'src/UseFn.php', 'error']],
        ];

        yield 'constant with a computed name removed from an autoloaded file' => [
            [
                'functions.php' => '<?php namespace App; define(__NAMESPACE__ . "\\\\LIMIT", 3); function helper(): int { return 1; }',
                'UseFn.php' => '<?php namespace App; final class UseFn { public function f(): int { return LIMIT; } }',
            ],
            ['src/functions.php' => '<?php namespace App; function helper(): int { return 1; }'],
            [['MixedReturnStatement', 'src/UseFn.php', 'error'], ['UndefinedConstant', 'src/UseFn.php', 'error']],
        ];

        yield 'constant with a computed name renamed in an autoloaded file' => [
            [
                'functions.php' => '<?php namespace App; define(__NAMESPACE__ . "\\\\LIMIT", 3); function helper(): int { return 1; }',
                'UseFn.php' => '<?php namespace App; final class UseFn { public function f(): int { return LIMIT; } }',
            ],
            ['src/functions.php' => '<?php namespace App;
                define(__NAMESPACE__ . "\\\\MAXIMUM", 3); function helper(): int { return 1; }'],
            [['MixedReturnStatement', 'src/UseFn.php', 'error'], ['UndefinedConstant', 'src/UseFn.php', 'error']],
        ];

        yield 'constant with a null value removed from an autoloaded file' => [
            [
                'functions.php' => '<?php namespace App; const OPTIONAL_LIMIT = null; function helper(): int { return 1; }',
                'UseFn.php' => '<?php namespace App; final class UseFn { public function f(): ?int { return OPTIONAL_LIMIT; } }',
            ],
            ['src/functions.php' => '<?php namespace App; function helper(): int { return 1; }'],
            [['MixedReturnStatement', 'src/UseFn.php', 'error'], ['UndefinedConstant', 'src/UseFn.php', 'error']],
        ];

        yield 'constant with a null value renamed in an autoloaded file' => [
            [
                'functions.php' => '<?php namespace App; const OPTIONAL_LIMIT = null; function helper(): int { return 1; }',
                'UseFn.php' => '<?php namespace App; final class UseFn { public function f(): ?int { return OPTIONAL_LIMIT; } }',
            ],
            ['src/functions.php' => '<?php namespace App; const OPTIONAL_MAXIMUM = null; function helper(): int { return 1; }'],
            [['MixedReturnStatement', 'src/UseFn.php', 'error'], ['UndefinedConstant', 'src/UseFn.php', 'error']],
        ];

        // the call is to App\define: PHP_OS stays what PHP defines
        yield 'call removed to a function of the project named define' => [
            [
                'functions.php' => '<?php namespace App;
                    function define(string $name, int $value): void {}
                    define("PHP_OS", 99);
                    function helper(): int { return 1; }',
                'UseFn.php' => '<?php namespace App; final class UseFn { public function f(): string { return PHP_OS; } }',
            ],
            ['src/functions.php' => '<?php namespace App;
                    function define(string $name, int $value): void {}
                    function helper(): int { return 1; }'],
            [],
        ];

        yield 'first-class callables in an ordinary and an autoloaded file' => [
            [
                'functions.php' => '<?php namespace App; function helper(string $s): int { return (strlen(...))($s); }',
                'A.php' => '<?php namespace App; final class A { public function f(): int { return (strlen(...))("a"); } }',
            ],
            [
                'src/functions.php' => '<?php namespace App;
                    function helper(string $s): int { return (strlen(...))($s . "x"); }',
                'src/A.php' => '<?php namespace App;
                    final class A { public function f(): int { return (strlen(...))("b"); } }',
            ],
            [],
        ];

        yield 'new declaration resolves an undefined reference' => [
            [
                'A.php' => $a,
                'UsesMissing.php' => '<?php namespace App;
                    final class UsesMissing {
                        /** @psalm-suppress UndefinedClass, MixedInferredReturnType, MixedReturnStatement */
                        public function f(): int { return Missing::bar(); }
                    }',
            ],
            ['src/A.php' => $a . ' final class Missing { public static function bar(): string { return ""; } }'],
            [['InvalidReturnStatement', 'src/UsesMissing.php', 'error'], ['InvalidReturnType', 'src/UsesMissing.php', 'error']],
        ];

        yield 'property set in the parent constructor' => [
            [
                'P.php' => '<?php namespace App;
                    abstract class P {
                        public function __construct() { $this->configure(); }
                        abstract protected function configure(): void;
                    }',
                'Ch.php' => '<?php namespace App;
                    final class Ch extends P {
                        public int $x;
                        protected function configure(): void { $this->x = 1; }
                    }',
            ],
            ['src/P.php' => '<?php namespace App;
                    abstract class P {
                        public function __construct() {}
                        abstract protected function configure(): void;
                    }'],
            [['PropertyNotSetInConstructor', 'src/Ch.php', 'error']],
        ];

        yield 'variable of a file included through another' => [
            [
                'k.php' => '<?php $x = "a";',
                'j.php' => '<?php require __DIR__ . "/k.php";',
                'i.php' => '<?php require __DIR__ . "/j.php"; echo strlen($x);',
            ],
            ['src/k.php' => '<?php $x = [];'],
            [['InvalidArgument', 'src/i.php', 'error']],
        ];
    }

    /**
     * The answer has the errors that a run of the changed project reports and one of the project does not
     *
     * @param list<string> $autoloaded_files the `files` of the autoloader, in the order it includes them
     * @param array<string, string> $files
     * @param array<string, string> $overlays
     * @param list<string>|string $expected the types of the new errors, or a part of the message of an answer that is
     *      `unsupported`
     */
    #[DataProvider('provideProjects')]
    public function testAnswersLikeTwoRuns(
        array $autoloaded_files,
        array $files,
        array $overlays,
        array|string $expected,
    ): void {
        $this->writeProject($autoloaded_files, $files);
        $this->recordReferences();

        if (is_string($expected)) {
            $arguments = [];
            foreach ($overlays as $path => $contents) {
                $replacement = $this->project . '/replacement-' . basename($path);
                file_put_contents($replacement, $contents);
                $arguments[] = '--overlay=' . $path . '=' . $replacement;
            }
            [$kind, $message] = $this->failure($arguments);
            $this->assertSame('unsupported', $kind);
            $this->assertStringContainsString($expected, $message);

            return;
        }

        [$code, $envelope] = $this->overlay($overlays);
        $new_errors = $this->getNewErrorsOfTwoRuns($files, $overlays);
        $this->assertSame($expected, array_column($new_errors, 0));
        /** @var list<array<string, mixed>> $new_issues */
        $new_issues = $envelope['new_issues'];
        $this->assertSame($new_errors, self::describeErrors($new_issues));
        $this->assertSame($expected ? 2 : 0, $code);
    }

    /**
     * @return iterable<string, array{list<string>, array<string, string>, array<string, string>, list<string>|string}>
     * @psalm-pure
     */
    public static function provideProjects(): iterable
    {
        $invalid_return = ['InvalidReturnStatement', 'InvalidReturnType'];
        $returns_derived = '<?php namespace App;
            final class U { /** @return 1 */ public function f(): int { return \DERIVED; } }';

        yield 'constant of a constant of another autoloaded file' => [
            ['src/base.php', 'src/derived.php'],
            [
                'src/base.php' => '<?php const BASE = 1;',
                'src/derived.php' => '<?php const DERIVED = BASE;',
                'src/U.php' => $returns_derived,
            ],
            ['src/base.php' => '<?php const BASE = 2;'],
            $invalid_return,
        ];

        yield 'constant of a constant of an autoloaded file scanned later' => [
            ['src/z_base.php', 'src/a_derived.php'],
            [
                'src/z_base.php' => '<?php const BASE = 1;',
                'src/a_derived.php' => '<?php const DERIVED = BASE;',
                'src/U.php' => $returns_derived,
            ],
            ['src/z_base.php' => '<?php const BASE = 2;'],
            $invalid_return,
        ];

        yield 'constant computed with a constant of an autoloaded file scanned later' => [
            ['src/z_base.php', 'src/a_derived.php'],
            [
                'src/z_base.php' => '<?php const BASE = 1;',
                'src/a_derived.php' => '<?php define("DERIVED", BASE + 1);',
                'src/U.php' => $returns_derived,
            ],
            ['src/z_base.php' => '<?php const BASE = 2;'],
            'src/a_derived.php tells the value of the constant DERIVED',
        ];

        $defines_in_method = '<?php namespace App;
            final class Boot { public static function run(): void { define("BASE", 1); } }
            Boot::run();';
        yield 'constant of a constant that a method of an autoloaded file scanned later defines' => [
            ['src/z_base.php', 'src/a_derived.php'],
            [
                'src/z_base.php' => $defines_in_method,
                'src/a_derived.php' => '<?php const DERIVED = BASE;',
                'src/U.php' => $returns_derived,
            ],
            ['src/z_base.php' => str_replace('1', '2', $defines_in_method)],
            $invalid_return,
        ];

        yield 'constant of a namespace in a file that is not autoloaded' => [
            [],
            [
                'src/A.php' => '<?php namespace App; const BASE = 1;',
                'src/z.php' => '<?php namespace App; final class Z {
                    public const X = \App\BASE;
                    /** @return 1 */
                    public function f(): int { return self::X; }
                }',
            ],
            ['src/A.php' => '<?php namespace App; const BASE = 2;'],
            $invalid_return,
        ];

        yield 'deprecated constant of an autoloaded file' => [
            ['src/base.php'],
            [
                'src/base.php' => '<?php const DERIVED = 1;',
                'src/U.php' => $returns_derived,
            ],
            ['src/base.php' => '<?php /** @deprecated */ const DERIVED = 1;'],
            ['DeprecatedConstant'],
        ];

        $defines_result = '<?php namespace App; function val(): int { return 1; } define("App\DERIVED", val());';
        yield 'constant with the result of a function' => [
            ['src/base.php'],
            ['src/base.php' => $defines_result, 'src/U.php' => $returns_derived],
            ['src/base.php' => str_replace('return 1', 'return 2', $defines_result)],
            'src/base.php tells the value of the constant App\DERIVED',
        ];

        yield 'constant with the result of a function of the overlaid file' => [
            ['src/functions.php', 'src/base.php'],
            [
                'src/functions.php' => '<?php function val(): int { return 1; }',
                'src/base.php' => '<?php function define_derived(int $value): void { define("DERIVED", $value); }
                    define_derived(val());',
                'src/U.php' => $returns_derived,
            ],
            ['src/functions.php' => '<?php function val(): int { return 2; }'],
            'src/base.php tells the value of the constant DERIVED',
        ];

        yield 'new constant with the result of a function' => [
            ['src/base.php'],
            ['src/base.php' => '<?php function val(): int { return 1; }'],
            ['src/base.php' => '<?php function val(): int { return 1; } define("DERIVED", val());'],
            'src/base.php tells the value of the constant DERIVED',
        ];

        $body = '<?php namespace App;
            const CUR = E::A->value;
            const NUMBER = 1;
            function helper(int $i): int { return $i; }';
        yield 'function body beside constants the scan resolves later and a constant of a library' => [
            ['vendor/acme/lib/boot.php', 'src/functions.php'],
            [
                'vendor/acme/lib/boot.php' => '<?php define("ACME_ID", uniqid());',
                'src/functions.php' => $body,
                'src/E.php' => '<?php namespace App; enum E: string { case A = "a"; case B = "b"; }',
                'src/U.php' => '<?php namespace App;
                    final class U { /** @return "a" */ public function f(): string { return CUR; } }',
            ],
            ['src/functions.php' => str_replace('return $i', 'return -$i', $body)],
            [],
        ];

        yield 'constant beside constants the scan resolves later and a constant of a library' => [
            ['vendor/acme/lib/boot.php', 'src/functions.php', 'src/current.php'],
            [
                'vendor/acme/lib/boot.php' => '<?php define("ACME_ID", uniqid()); define("ACME_LEVEL", random_int(1, 9));',
                'src/functions.php' => $body,
                'src/current.php' => '<?php const CURRENT = \App\E::A->value; defined("ACME_LEVEL") || define("ACME_LEVEL", 1);',
                'src/E.php' => '<?php namespace App; enum E: string { case A = "a"; case B = "b"; }',
                'src/U.php' => '<?php namespace App;
                    final class U {
                        /** @return "a" */
                        public function f(): string { return CUR; }
                        /** @return "a" */
                        public function current(): string { return CURRENT; }
                        public function level(): int { return ACME_LEVEL; }
                        /** @return 1 */
                        public function g(): int { return NUMBER; }
                    }',
            ],
            ['src/functions.php' => str_replace('NUMBER = 1', 'NUMBER = 2', $body)],
            $invalid_return,
        ];

        // the process has one of the two values the scan knows
        $either = '<?php
            if (getenv("PSALM_TEST_MODE") === "a") { define("MODE", 1); } else { define("MODE", 2); }
            final class K { public static function k(): int { return 1; } }';
        yield 'signature in an autoloaded file with a constant that has one of two values' => [
            ['src/base.php'],
            [
                'src/base.php' => $either,
                'src/U.php' => '<?php namespace App; final class U {
                    public function f(): int { return \K::k(); }
                    public function g(): bool { return MODE === 1; }
                }',
            ],
            ['src/base.php' => str_replace('k(): int { return 1;', 'k(): string { return "1";', $either)],
            $invalid_return,
        ];

        yield 'int-mask in place of the ints it stands for' => [
            [],
            [
                'src/M.php' => '<?php namespace App; final class M {
                    /** @return 0|1|2|3|4|5|6|7 */
                    public static function f(): int { return 1; }
                }',
                'src/U.php' => '<?php namespace App;
                    final class U { public function f(): bool { return M::f() === 3; } }',
            ],
            ['src/M.php' => '<?php namespace App; final class M {
                    /** @return int-mask<1, 2, 4> */
                    public static function f(): int { return 1; }
                }'],
            ['IntMaskComparison'],
        ];

        $interface_and_parent = [
            'src/I.php' => '<?php namespace App; interface I { public function i(): int; }',
            'src/Base.php' => '<?php namespace App;
                abstract class Base implements I { public function i(): int { return 1; } }',
        ];

        // its name has its position
        $anonymous = '<?php namespace App; final class A {
            public function f(): I {
                echo 1;
                return new class extends Base { #[\Override] public function i(): int { return 2; } };
            }
        }';
        yield 'body before an anonymous class with a parent' => [
            [],
            [...$interface_and_parent, 'src/A.php' => $anonymous],
            ['src/A.php' => str_replace('echo 1;', 'echo 10; echo strlen(5);', $anonymous)],
            ['InvalidScalarArgument'],
        ];

        $renamed = '<?php namespace App;
            final class Child extends Base { #[\Override] public function i(): int { return 2; } }';
        yield 'renamed class with a parent' => [
            [],
            [
                ...$interface_and_parent,
                'src/A.php' => $renamed,
                'src/U.php' => '<?php namespace App;
                    final class U { public function f(): int { return (new Child())->i(); } }',
            ],
            ['src/A.php' => str_replace('Child', 'Renamed', $renamed)],
            ['UndefinedClass'],
        ];

        $aliased = [
            'src/Original.php' => '<?php namespace App;
                abstract class Original { public function one(): int { return 1; } }',
            'src/aliases.php' => '<?php class_alias(\App\Original::class, "App\Alias"); function noop(): void {}',
            'src/U.php' => '<?php namespace App;
                final class U { public function f(Alias $alias): int { return $alias->one(); } }',
        ];
        $without_alias = ['src/aliases.php' => '<?php function noop(): void {}'];

        yield 'removed class_alias of a class of another file' => [
            [],
            $aliased,
            $without_alias,
            ['UnanalyzedCode', 'UndefinedClass'],
        ];

        yield 'removed class_alias of a parent class' => [
            [],
            [
                ...$aliased,
                'src/z.php' => '<?php namespace App;
                    final class Z extends Alias { public function g(): int { return $this->one(); } }',
            ],
            $without_alias,
            ['UnanalyzedCode', 'UnanalyzedCode', 'UndefinedClass', 'UndefinedClass'],
        ];

        yield 'class_alias of another class' => [
            [],
            [
                ...$aliased,
                'src/Other.php' => '<?php namespace App;
                    abstract class Other { public function one(): string { return ""; } }',
            ],
            ['src/aliases.php' => '<?php class_alias(\App\Other::class, "App\Alias"); function noop(): void {}'],
            $invalid_return,
        ];

        yield 'removed class_alias of an autoloaded file' => [
            ['src/aliases.php'],
            $aliased,
            $without_alias,
            'src/aliases.php, and a class_alias() in it cannot be undone',
        ];

        yield 'function body beside the class_alias of an autoloaded file' => [
            ['src/aliases.php'],
            $aliased,
            ['src/aliases.php' => '<?php class_alias(\App\Original::class, "App\Alias"); function noop(): void { echo 1; }'],
            [],
        ];
    }

    /**
     * @param list<string> $autoloaded_files
     * @param array<string, string> $files
     */
    private function writeProject(array $autoloaded_files, array $files): void
    {
        $filesystem = new Filesystem();
        foreach ($files as $path => $contents) {
            $filesystem->dumpFile($this->project . '/' . $path, $contents);
        }

        file_put_contents(
            $this->project . '/composer.json',
            json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/'], 'files' => $autoloaded_files]], JSON_THROW_ON_ERROR),
        );
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $this->project)->mustRun();
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $overlays
     * @return list<array{string, string, string}> see describeErrors()
     */
    private function getNewErrorsOfTwoRuns(array $files, array $overlays): array
    {
        $errors = [];
        foreach ([$overlays, array_intersect_key($files, $overlays)] as $written) {
            foreach ($written as $path => $contents) {
                file_put_contents($this->project . '/' . $path, $contents);
            }

            $process = self::newProcess(
                [PHP_BINARY, $this->psalm, '--no-cache', '--output-format=json', '--no-progress', '--threads=1'],
                $this->project,
                self::agentEnvVarsToUnset(),
            );
            $process->run();
            $this->assertContains($process->getExitCode(), [0, 2], $process->getErrorOutput());
            /** @var list<array<string, mixed>> $issues */
            $issues = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $errors[] = self::describeErrors($issues);
        }

        return array_values(array_filter(
            $errors[0],
            static fn(array $error): bool => !in_array($error, $errors[1], true),
        ));
    }

    /**
     * The type, file and message of the errors, without the position that the name of an anonymous class contains
     *
     * @param list<array<string, mixed>> $issues
     * @return list<array{string, string, string}>
     * @psalm-pure
     */
    private static function describeErrors(array $issues): array
    {
        $errors = [];
        foreach ($issues as $issue) {
            if ($issue['severity'] === 'error') {
                $errors[] = [
                    (string) $issue['type'],
                    (string) $issue['file_name'],
                    (string) preg_replace('/_php_\d+_\d+/', '_php', (string) $issue['message']),
                ];
            }
        }
        sort($errors);

        return $errors;
    }

    /** @param array<string, string> $files */
    private function writeFiles(array $files): void
    {
        foreach ($files as $name => $contents) {
            file_put_contents($this->project . '/src/' . $name, $contents);
        }
    }

    /** @param list<string> $options */
    private function recordReferences(array $options = []): void
    {
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--record-references', '--no-progress', '--threads=1', ...$options],
            $this->project,
            self::agentEnvVarsToUnset(),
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
    private function overlay(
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
    private static function summarize(array $envelope): array
    {
        $summary = [];
        /** @var array{type: string, file_name: string, severity: string} $issue */
        foreach ($envelope['new_issues'] as $issue) {
            $summary[] = [$issue['type'], $issue['file_name'], $issue['severity']];
        }
        sort($summary);

        return $summary;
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

    /**
     * @psalm-pure
     */
    private static function decodeError(string $output): ?string
    {
        /** @var array{error?: array{kind: string}} $answer */
        $answer = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        return $answer['error']['kind'] ?? null;
    }

    private static function removeDirectory(string $dir): void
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
