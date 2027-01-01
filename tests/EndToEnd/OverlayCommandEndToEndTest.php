<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psalm\Tests\Config\Plugin\FactsPlugin;
use Symfony\Component\Filesystem\Path;

use function array_column;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function getenv;
use function glob;
use function json_decode;
use function json_encode;
use function mkdir;
use function realpath;
use function str_replace;
use function unlink;
use function var_export;

use const GLOB_ONLYDIR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * The command around the analysis: its options, config and cache, and what outdates a recording
 */
final class OverlayCommandEndToEndTest extends OverlayCommandEndToEndTestCase
{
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
}
