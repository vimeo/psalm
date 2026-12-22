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
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

use function array_column;
use function array_combine;
use function array_keys;
use function array_map;
use function assert;
use function basename;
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
use function is_dir;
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
use function rmdir;
use function sort;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function stream_get_contents;
use function stream_set_blocking;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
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
        $this->assertSame(0, $envelope['protocol']);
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
        yield 'array key with an apostrophe' => ['foo(): int', '["a" => 1]["can\'t" . " stop"]', '["a" => 1][" stop"]'];
        yield 'array key with a backslash' => ['foo(): int', '["a" => 1]["App\\\\" . "B"]', '["a" => 1]["App\\\\"]'];
    }

    public function testAnotherSeparatorInAPreExistingErrorIsNotNew(): void
    {
        $csv = '<?php namespace App;
            final class Csv
            {
                /**
                 * @param array<string, string> $formats
                 * @return array<string, int>
                 */
                public function separators(array $formats): array
                {
                    $separators = [];
                    foreach ($formats as $name => $format) {
                        $separators[$name] = $format === "csv" ? "," : ";";
                    }

                    return $separators;
                }
            }';
        $this->writeFiles(['Csv.php' => $csv]);
        $this->recordReferences();

        [$code, $envelope] = $this->overlay(['src/Csv.php' => str_replace('";"', '"|"', $csv)]);

        $this->assertSame([], $envelope['new_issues']);
        $this->assertSame(0, $code);
    }

    public function testAnotherTypeInAPreExistingErrorIsNew(): void
    {
        $docs = '<?php namespace App;
            final class Docs
            {
                /**
                 * @param string $x
                 */
                public function f(int $x): void
                {
                }
            }';
        $this->writeFiles(['Docs.php' => $docs]);
        $this->recordReferences();

        [$code, $envelope] = $this->overlay(['src/Docs.php' => str_replace('@param string', '@param bool', $docs)]);

        $this->assertSame([['MismatchingDocblockParamType', 'src/Docs.php', 'error']], self::summarize($envelope));
        $this->assertSame(2, $code);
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

    public function testABuiltinCalledInANamespaceReachesNoDependent(): void
    {
        $a = '<?php namespace App; class A {
            public function foo(int $i): int { $j = abs($i); return max($j, 1); }
        }';
        $this->writeFiles(['A.php' => $a, 'B.php' => str_replace('foo()', 'foo(1)', self::B)]);
        $this->recordReferences();

        [$code, $envelope] = $this->overlay(['src/A.php' => str_replace('max($j, 1)', '$j', $a)]);

        $this->assertSame(0, $code);
        $this->assertSame(['src/A.php'], $envelope['analyzed_files']);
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

    /**
     * Psalm checks the return type of a dependency where it is called, and reports it at the first call of the project
     */
    public function testAnIssueReportedOnceForAllCallsIsNotNewAtAnotherCall(): void
    {
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</projectFiles>',
            '</projectFiles><extraFiles><directory name="lib" /></extraFiles>',
            self::CONFIG,
        ));
        mkdir($this->project . '/lib');
        file_put_contents(
            $this->project . '/lib/V.php',
            '<?php namespace Lib; class V { /** @return Missing */ public function get() { return $GLOBALS["x"]; } }',
        );
        $caller = '<?php namespace App; final class %s { public function f(\Lib\V $v): void { %s } }';
        $this->writeFiles([
            'A.php' => sprintf($caller, 'A', '$v->get();'),
            'B.php' => sprintf($caller, 'B', ''),
        ]);
        $this->recordReferences();

        [$code, $envelope] = $this->overlay(['src/B.php' => sprintf($caller, 'B', '$v->get();')]);

        $this->assertSame(['src/B.php'], $envelope['analyzed_files']);
        $this->assertSame([0, []], [$code, $envelope['new_issues']]);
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
     * @param array{string, string} $change a file and its contents once the references are recorded
     */
    #[DataProvider('provideInputsOfTheRun')]
    public function testAChangedInputThatTheConfigDoesNotNameMakesTheIndexStale(
        string $config,
        array $files,
        array $change,
    ): void {
        file_put_contents($this->project . '/psalm.xml', $config);
        $filesystem = new Filesystem();
        foreach ([...$files, 'src/A.php' => self::A] as $path => $contents) {
            $filesystem->dumpFile($this->project . '/' . $path, $contents);
        }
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
        yield 'stub a plugin registers since the references were recorded' => [
            $with_plugin,
            ['src/Plugin/Plugin.php' => $plugin, 'stubs/one.phpstub' => '<?php class One {}'],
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
     * As a project declares its functions: Composer loads src/functions.php into every process
     */
    private function autoloadFunctions(): void
    {
        file_put_contents(
            $this->project . '/composer.json',
            '{"autoload": {"psr-4": {"App\\\\": "src/"}, "files": ["src/functions.php"]}}',
        );
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $this->project)->mustRun();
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

    public function testAFileNothingScansIsNoFileOfTheProject(): void
    {
        $this->writeFiles(['A.php' => self::A]);
        file_put_contents($this->project . '/outside.php', self::B);
        $this->recordReferences();

        [$kind, $message] = $this->failure(['--overlay=outside.php=src/A.php']);

        $this->assertSame('invalid_overlay', $kind);
        $this->assertStringContainsString('outside.php is not a file Psalm analyses or scans', $message);
    }

    /**
     * There is no such file, or the file system ignores the case: then PHP gives the name of the file, or the given one
     */
    public function testAFileInAnotherCase(): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        $path = realpath($this->project . '/src/a.php');

        if ($path !== false && basename($path) === 'A.php') {
            [$code, $envelope] = $this->overlay(['src/a.php' => self::B]);

            $this->assertSame(2, $code);
            // like a normal run, which reads A.php first
            $this->assertSame([['DuplicateClass', 'src/B.php', 'error']], self::summarize($envelope));
            $this->assertSame(['src/A.php', 'src/B.php'], $envelope['analyzed_files']);

            return;
        }

        [$kind, $message] = $this->failure(['--overlay=src/a.php=src/B.php']);

        $this->assertSame($path === false ? 'unsupported' : 'invalid_overlay', $kind);
        $this->assertStringContainsString('a.php', $message);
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
     * @param array<string, string> $env
     * @return array{string, string} the kind and the message of the error the command answers with exit code 255
     */
    private function failure(array $arguments, array $env = []): array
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
        yield 'baseline that is another XML file' => ['config', true, ['--overlay=src/A.php=src/A.php', '--use-baseline=psalm.xml']];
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
     * Each of the two alone has an answer
     */
    public function testAFreshProcessCannotForgetAClassOfAnAutoloadedFile(): void
    {
        $functions = '<?php namespace App; function helper(int $i): int { return $i; } final class X {}';
        $constant = '<?php namespace App; final class A { public const Y = 1; }';
        $this->writeFiles([
            'functions.php' => $functions,
            'A.php' => $constant,
            'C.php' => '<?php namespace App;
                final class C { public function g(object $o): bool { return $o instanceof X; } }',
        ]);
        $this->autoloadFunctions();
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlays-from=-', '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            self::agentEnvVarsToUnset(),
            json_encode(['overlays' => [
                ['path' => 'src/functions.php', 'contents' => str_replace(' final class X {}', '', $functions)],
                ['path' => 'src/A.php', 'contents' => str_replace('Y = 1', 'Y = 2', $constant)],
            ]], JSON_THROW_ON_ERROR),
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('unsupported', self::decodeError($process->getOutput()), $process->getOutput());
        $this->assertStringContainsString('cannot remove the class app\\x from it', $process->getErrorOutput());
    }

    /**
     * A fresh process finds the overlay of the file, unlike one that Composer always loads
     */
    public function testAFreshProcessForgetsAClassOnlyAPluginLoads(): void
    {
        $constant = '<?php namespace App; final class A { public const Y = 1; }';
        $this->writeFiles([
            'X.php' => '<?php namespace App; final class X {}',
            'A.php' => $constant,
            'C.php' => '<?php namespace App;
                final class C { public function g(object $o): bool { return $o instanceof X; } }',
        ]);
        file_put_contents($this->project . '/LoadingPlugin.php', '<?php
            final class LoadingPlugin implements \Psalm\Plugin\PluginEntryPointInterface
            {
                public function __invoke(
                    \Psalm\Plugin\RegistrationInterface $registration,
                    ?SimpleXMLElement $config = null,
                ): void {
                    class_exists(\App\X::class);
                }
            }');
        file_put_contents(
            $this->project . '/composer.json',
            '{"autoload": {"psr-4": {"App\\\\": "src/"}, "classmap": ["LoadingPlugin.php"]}}',
        );
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $this->project)->mustRun();
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><pluginClass class="LoadingPlugin"/></plugins></psalm>',
            self::CONFIG,
        ));
        $this->recordReferences();

        [$code, $envelope] = $this->overlay([
            'src/X.php' => '<?php namespace App; final class Z {}',
            'src/A.php' => str_replace('Y = 1', 'Y = 2', $constant),
        ]);

        $this->assertSame([['UndefinedClass', 'src/C.php', 'error']], self::summarize($envelope));
        $this->assertSame(2, $code);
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
            $this->autoloadFunctions();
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

        yield 'issue in a trait that another class has already' => [
            [
                'T.php' => '<?php namespace App; trait T { public function t(): int { return strlen($this->v()); } }',
                'A.php' => '<?php namespace App; final class A { use T; public function v(): int { return 1; } }',
                'B.php' => '<?php namespace App; final class B { use T; public function v(): string { return ""; } }',
            ],
            ['src/B.php' => '<?php namespace App; final class B { use T; public function v(): int { return 1; } }'],
            [],
        ];

        yield 'issue in an included file that another file including it has already' => [
            [
                'k.php' => '<?php echo strlen($x);',
                'a.php' => '<?php $x = []; require __DIR__ . "/k.php";',
                'b.php' => '<?php $x = ""; require __DIR__ . "/k.php";',
            ],
            ['src/b.php' => '<?php $x = []; require __DIR__ . "/k.php";'],
            [],
        ];

        // the scan reports them, which reads the files as they are on disk and then the overlays
        $scan_issues = [
            'A.php' => 'final class A { public function f(): int { return 1; } public function f(): int { return 2; } }',
            'DuplicateOfA.php' => 'final class A { public function g(): int { return 1; } }',
            'functions_twice.php' => 'function twice(): int { return 1; } function twice(): int { return 2; }',
            'E.php' => 'enum E: float { case One = 1.0; }',
            'Promoted.php' => 'final class Promoted { public int $p = 1; public function __construct(public int $p) {} }',
            'Alias.php' => 'use Countable as Alias; final class Alias {}',
            'Syntax.php' => 'final class Syntax { public function f(): int { return 1 } }',
        ];
        yield 'issues of the scan, on another line' => [
            array_map(static fn(string $code): string => '<?php namespace App; ' . $code, $scan_issues),
            array_combine(
                array_map(static fn(string $file): string => 'src/' . $file, array_keys($scan_issues)),
                array_map(static fn(string $code): string => "<?php namespace App;\n\n" . $code, $scan_issues),
            ),
            [],
        ];

        yield 'method body in an autoloaded file with functions' => [
            [
                'functions.php' => '<?php namespace App; function helper(int $i): int { return $i; }
                    abstract class Base { public function twice(int $i): int { return $i * 2; } }',
                'Child.php' => '<?php namespace App;
                    final class Child extends Base { public function f(): int { return helper(1); } }',
            ],
            ['src/functions.php' => '<?php namespace App; function helper(int $i): int { return $i; }
                    abstract class Base { public function twice(int $i): int { return $i * 3; } }'],
            [],
        ];

        $x = 'final class X { public function f(): int { return 1; } }';
        yield 'removed class that another file declares too' => [
            [
                'A.php' => '<?php namespace App; final class A {} ' . $x,
                'B.php' => '<?php namespace App; ' . $x,
                'C.php' => '<?php namespace App;
                    final class C { public function g(X $x): int { return $x->f(); } }',
            ],
            ['src/A.php' => '<?php namespace App; final class A {}'],
            [],
        ];

        yield 'removed class of an autoloaded file' => [
            [
                'functions.php' => '<?php namespace App; function helper(int $i): int { return $i; } ' . $x,
                'C.php' => '<?php namespace App;
                    final class C { public function g(): bool { return new \stdClass() instanceof X; } }',
            ],
            ['src/functions.php' => '<?php namespace App; function helper(int $i): int { return $i; }'],
            [['UndefinedClass', 'src/C.php', 'error']],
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

        $d = '<?php namespace App; final class D { public static function make(): E { return new E(); } }';
        foreach ([
            'interface' => ['implements I {}', '{}', 'I', 'I'],
            'signature of __invoke()' => [
                '{ public function __invoke(): string { return ""; } }',
                '{ public function __invoke(): int { return 1; } }',
                'callable',
                'callable(): string',
            ],
            'visibility of a property' => [
                '{ public int $p = 1; }',
                '{ protected int $p = 1; }',
                'object',
                'object{p: int}',
            ],
        ] as $name => [$old, $new, $native_type, $type]) {
            yield $name . ' of a class the file only gets from another one' => [
                [
                    'B.php' => '<?php namespace App; final class B { /** @return ' . $type . ' */
                        public function f(): ' . $native_type . ' { return D::make(); } }',
                    'D.php' => $d,
                    'E.php' => '<?php namespace App; final class E ' . $old,
                    'I.php' => '<?php namespace App; interface I {}',
                ],
                ['src/E.php' => '<?php namespace App; final class E ' . $new],
                [['InvalidReturnStatement', 'src/B.php', 'error'], ['InvalidReturnType', 'src/B.php', 'error']],
            ];
        }

        yield 'removed type of a property of a class the file only gets from another one' => [
            [
                'B.php' => '<?php namespace App; final class B { /** @return object{p: int} */
                    public function f(): object { return D::make(); } }',
                'D.php' => $d,
                'E.php' => '<?php namespace App; final class E { public int $p = 1; }',
            ],
            ['src/E.php' => '<?php namespace App; final class E { public $p = 1; }'],
            [
                ['MissingPropertyType', 'src/E.php', 'error'],
                ['MixedReturnTypeCoercion', 'src/B.php', 'error'],
                ['MixedReturnTypeCoercion', 'src/B.php', 'error'],
            ],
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

        // the condition stays true once nothing the call reaches writes the property
        $e = '<?php namespace App;
            final class E {
                public ?int $p = 1;
                public function reset(): void { $this->p = null; }
                public function bump(): void { $this->reset(); }
            }';
        $f = '<?php namespace App;
            final class F {
                public function f(E $e): void {
                    if ($e->p !== null) {
                        $e->bump();
                        if ($e->p !== null) { echo "x"; }
                    }
                }
            }';

        yield 'call of a method removed' => [
            ['E.php' => $e, 'F.php' => $f],
            ['src/E.php' => str_replace('$this->reset();', '', $e)],
            [['RedundantCondition', 'src/F.php', 'error']],
        ];

        $e = str_replace('$this->reset();', 'abs(1); ucfirst($this);', $e);

        yield 'call removed to a function of the project named like a builtin' => [
            [
                'functions.php' => '<?php namespace App; function ucfirst(E $e): void { $e->p = null; }',
                'E.php' => $e,
                'F.php' => $f,
            ],
            ['src/E.php' => str_replace('ucfirst($this);', '', $e)],
            [['RedundantCondition', 'src/F.php', 'error']],
        ];

        // the condition reads the default of value(), which B does not name
        $a = '<?php namespace App;
            /** @psalm-immutable */
            final class A {
                public function __construct(private bool $state) {}
                /**
                 * @template T
                 * @param T $x
                 * @return T
                 */
                public function value(mixed $x = null): mixed { return $x; }
                /** @psalm-assert-if-true !null $this->value() */
                public function present(): bool { return $this->state; }
                /** @psalm-assert-if-true null $this->value() */
                public function missing(): bool { return $this->state; }
            }';

        yield 'parameter default of a method an assertion names' => [
            [
                'A.php' => $a,
                'B.php' => '<?php namespace App;
                    function test(A $a): int {
                        if ($a->present()) { return 1; }
                        if ($a->missing()) { return 2; }
                        return 3;
                    }',
            ],
            ['src/A.php' => str_replace('$x = null', '$x = 1', $a)],
            [['RedundantCondition', 'src/B.php', 'error']],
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

    /** @param array<string, string> $files */
    private function writeFiles(array $files): void
    {
        foreach ($files as $name => $contents) {
            file_put_contents($this->project . '/src/' . $name, $contents);
        }
    }

    /**
     * @param list<string> $options
     * @param array<string, string> $env
     */
    private function recordReferences(array $options = [], array $env = []): void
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
