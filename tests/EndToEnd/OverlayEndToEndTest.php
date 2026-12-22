<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use FilesystemIterator;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

use function array_column;
use function array_fill;
use function array_keys;
use function assert;
use function count;
use function defined;
use function dirname;
use function explode;
use function extension_loaded;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function function_exists;
use function fwrite;
use function getenv;
use function glob;
use function hash_file;
use function implode;
use function is_dir;
use function is_file;
use function is_resource;
use function json_decode;
use function json_encode;
use function ksort;
use function microtime;
use function mkdir;
use function posix_geteuid;
use function posix_kill;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function realpath;
use function rmdir;
use function sort;
use function str_contains;
use function str_repeat;
use function str_replace;
use function stream_get_contents;
use function stream_select;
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
use const JSON_UNESCAPED_SLASHES;
use const LOCK_EX;
use const LOCK_UN;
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

    /** The options of a PHP that cannot fork, as on Windows */
    private const FORKLESS = ['-d', 'disable_functions=pcntl_fork'];

    private const USE_FN = '<?php namespace App; final class UseFn { public function f(): int { return helper(1); } }';

    private string $project;

    /** What the server wrote after the last message read */
    private string $server_output = '';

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
            ['protocol', 'new_issues', 'analyzed_files', 'not_checked', 'not_modelled', 'strategy'],
            array_keys($envelope),
        );
        $this->assertSame(1, $envelope['protocol']);
        $this->assertSame(['src/A.php', 'src/B.php'], $envelope['analyzed_files']);
        $this->assertSame(['unused_code'], $envelope['not_checked']);
        $this->assertSame([], $envelope['not_modelled']);
        $this->assertSame('S1', $envelope['strategy']);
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

    public function testServerAnswersLikeTheCommand(): void
    {
        $this->skipWithoutServer();
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        $overlay = ['src/A.php' => str_replace('public function', 'private function', self::A)];
        [, $expected] = $this->overlay($overlay);
        $params = ['overlays' => [['path' => 'src/A.php', 'contents' => $overlay['src/A.php']]]];

        $input = new InputStream();
        $server = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlay-server', '--threads=2', '--no-progress'],
            $this->project,
            self::agentEnvVarsToUnset(),
        );
        $server->setInput($input);
        $server->start();

        $ask = function (array $message) use ($input, $server): array {
            $input->write(json_encode(['jsonrpc' => '2.0', ...$message], JSON_THROW_ON_ERROR) . "\n");

            return $this->readMessage($server);
        };

        $initialized = $ask(['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 1]]);
        $this->assertSame(1, $initialized['result']['protocol'] ?? null, json_encode($initialized, JSON_THROW_ON_ERROR));

        $this->assertSame($expected, $ask(['id' => 2, 'method' => 'analyze', 'params' => $params])['result'] ?? null);

        // a new snapshot answers from then on, the same way
        $this->assertSame([], $ask(['id' => 3, 'method' => 'projectChanged', 'params' => []])['result'] ?? null);
        $this->assertSame($expected, $ask(['id' => 4, 'method' => 'analyze', 'params' => $params])['result'] ?? null);

        $deleted = $ask(['id' => 5, 'method' => 'analyze', 'params' => [
            'overlays' => [['path' => 'src/A.php', 'deleted' => true]],
        ]]);
        $this->assertSame('unsupported', $deleted['error']['data']['kind'] ?? null);

        // an id still in flight is not taken again
        $analyze = ['id' => 7, 'method' => 'analyze', 'params' => $params];
        $input->write(self::encodeMessage($analyze) . self::encodeMessage($analyze));
        $this->assertSame('invalid_request', $this->readMessage($server)['error']['data']['kind'] ?? null);
        $this->assertSame($expected, $this->readMessage($server)['result'] ?? null);

        $ask(['id' => 6, 'method' => 'shutdown']);
        $input->close();
        $server->wait();
        $this->assertSame(0, $server->getExitCode(), $server->getErrorOutput());
    }

    public function testTheIdentityOfTheProjectChangesWithItsFiles(): void
    {
        $this->skipWithoutServer();
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server']);
        $get_identity = function () use ($server, $input): string {
            $answer = $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 1]]);
            $identity = $answer['result']['identity'] ?? null;
            $this->assertIsString($identity, json_encode($answer, JSON_THROW_ON_ERROR));
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $identity);

            return $identity;
        };

        $identity = $get_identity();
        // a new snapshot of the same project
        $this->ask($server, $input, ['id' => 2, 'method' => 'projectChanged', 'params' => []]);
        $this->assertSame($identity, $get_identity());

        $this->writeFiles(['B.php' => self::B . "\n"]);
        $this->recordReferences();
        $this->ask($server, $input, ['id' => 3, 'method' => 'projectChanged', 'params' => []]);
        $this->assertNotSame($identity, $get_identity());
        $this->stopServer($server, $input);
    }

    /**
     * @param string $printer what prints, without a newline: a file Composer loads into every process, or a plugin in
     *      every pass
     */
    #[TestWith(['autoload'])]
    #[TestWith(['plugin'])]
    public function testWhatTheProjectPrintsIsNoPartOfAnAnswer(string $printer): void
    {
        $this->skipWithoutServer();
        $this->writeSlowProject();
        $functions = self::slowFunctions('int');
        $options = [];
        if ($printer === 'autoload') {
            $functions .= ' echo "the project prints";';
            $this->writeFiles(['functions.php' => $functions]);
        } else {
            file_put_contents($this->project . '/PrintingPlugin.php', '<?php
                use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
                final class PrintingPlugin implements \Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface {
                    public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void {
                        echo "the plugin prints";
                    }
                }');
            $options = ['--plugin=PrintingPlugin.php'];
        }
        $this->recordReferences($options);

        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server', ...$options]);
        $initialized = $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 1]]);
        $this->assertSame(1, $initialized['result']['protocol'] ?? $initialized);

        $overlays = [
            'S0' => ['src/UseFn.php' => str_replace('helper(1)', 'helper(2)', self::USE_FN)],
            // in a process of its own, which loads the project too
            'S3-fresh' => ['src/functions.php' => str_replace('int $i', 'int $i, int $j = 0', $functions)],
        ];
        $id = 1;
        foreach ($overlays as $strategy => $overlay) {
            $answer = $this->ask($server, $input, self::analyzeMessage(++$id, $overlay));
            $this->assertSame([$id, $strategy], [$answer['id'] ?? null, $answer['result']['strategy'] ?? $answer]);
        }
        $this->stopServer($server, $input);
    }

    /**
     * The next message of the server
     *
     * @return array{id?: int|string|null, result?: array<array-key, mixed>, error?: array{data: array{kind: string}}}
     */
    private function readMessage(Process $server): array
    {
        $deadline = microtime(true) + 120.0;
        while (!str_contains($this->server_output, "\n") && microtime(true) < $deadline) {
            $this->server_output .= $server->getIncrementalOutput();
            usleep(10_000);
        }

        [$line, $this->server_output] = explode("\n", $this->server_output, 2) + ['', ''];

        /** @var array{id?: int|string|null, result?: array<array-key, mixed>, error?: array{data: array{kind: string}}} */
        return json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testAPhpThatCannotForkIsRefusedByTheServerAndAnsweredByTheCommand(): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        $overlay = ['src/A.php' => str_replace('public function', 'private function', self::A)];
        $expected = [$this->overlay($overlay), $this->overlay($overlay, [], true)];

        [$server, $input] = $this->startServer([PHP_BINARY, ...self::FORKLESS, $this->psalm, '--overlay-server']);
        $initialized = $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 1]]);
        $this->assertSame('unsupported', $initialized['error']['data']['kind'] ?? null);
        $this->stopServer($server, $input);

        // the caches are keyed on the functions PHP has
        $this->recordReferences([], self::FORKLESS);
        $this->assertSame($expected, [
            $this->overlay($overlay, [], false, [], self::FORKLESS),
            $this->overlay($overlay, [], true, [], self::FORKLESS),
        ]);
    }

    /**
     * A plugin that keeps something for the rest of its process, here that it reported its issue, finds the same in
     * the pass with the overlays and in the one without them
     *
     * @param list<string> $php_options
     */
    #[DataProvider('provideProcessesOfPasses')]
    public function testNoProcessRunsThePluginsForTwoPasses(array $php_options, string $path, string $contents): void
    {
        $this->writeSlowProject();
        file_put_contents($this->project . '/OncePlugin.php', '<?php
            use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
            final class OncePlugin implements \Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface {
                private static bool $reported = false;
                public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void {
                    if (self::$reported) {
                        return;
                    }
                    self::$reported = true;
                    $path = $event->getCodebase()->config->base_dir . DIRECTORY_SEPARATOR . "src"
                        . DIRECTORY_SEPARATOR . "UseFn.php";
                    $location = new \Psalm\CodeLocation\Raw((string) file_get_contents($path), $path, "src/UseFn.php", 0, 5);
                    \Psalm\IssueBuffer::maybeAdd(new OnceIssue("once per process", $location));
                }
            }
            final class OnceIssue extends \Psalm\Issue\PluginIssue {}');
        $options = ['--plugin=OncePlugin.php'];
        $this->recordReferences($options, $php_options);

        [$code, $envelope] = $this->overlay([$path => $contents], [], false, $options, $php_options);

        $this->assertSame([[], 0], [self::summarize($envelope), $code]);
    }

    /**
     * @return iterable<string, array{list<string>, string, string}>
     * @psalm-pure
     */
    public static function provideProcessesOfPasses(): iterable
    {
        $body = ['src/UseFn.php', str_replace('helper(1)', 'helper(2)', self::USE_FN)];
        $fresh = ['src/functions.php', str_replace('int $i', 'int $i, int $j = 0', self::slowFunctions('int'))];

        yield 'without fork' => [self::FORKLESS, ...$body];
        yield 'fresh' => [[], ...$fresh];
        yield 'fresh without fork' => [self::FORKLESS, ...$fresh];
    }

    public function testAnOverlayThatIsNotUtf8ReachesTheFreshProcess(): void
    {
        $this->writeSlowProject();
        // the name of a function in ISO-8859-1
        $functions = str_replace('helper', "caf\xE9", self::slowFunctions('int'));
        $this->writeFiles([
            'functions.php' => $functions,
            'UseFn.php' => str_replace('helper', "caf\xE9", self::USE_FN),
        ]);
        $this->recordReferences();
        file_put_contents($this->project . '/replacement.php', str_replace('int $i', 'int $i, int $j = 0', $functions));

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlay=src/functions.php=replacement.php', '--output-format=json',
                '--no-progress', '--threads=1'],
            $this->project,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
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
        [, $all_files] = $this->overlay($overlay, [], true);
        $this->assertSame(['src/A.php', 'src/B.php', 'src/C.php'], $all_files['analyzed_files']);
        $this->assertSame(['S2', 'whole'], [$envelope['strategy'], $all_files['strategy']]);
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
        $overlay = ['src/A.php' => str_replace('public function foo', 'private function foo', $a)];

        [, $envelope] = $this->overlay($overlay);
        // C references A, but not foo()
        $this->assertSame(['src/A.php', 'src/B.php'], $envelope['analyzed_files']);
        $this->assertSame([['InaccessibleMethod', 'src/B.php', 'error']], self::summarize($envelope));

        // every project file, to compare with
        [, $all_files] = $this->overlay($overlay, [], true);
        $this->assertSame(['src/A.php', 'src/B.php', 'src/C.php'], $all_files['analyzed_files']);
        $this->assertSame(['S1', 'whole'], [$envelope['strategy'], $all_files['strategy']]);
        $this->assertSame($envelope['new_issues'], $all_files['new_issues']);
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

        // each pass sees the preloaded class
        [$code, $envelope] = $this->overlay(
            ['src/A.php' => str_replace('return $this->base();', 'return $this->base(1);', $a)],
        );
        $this->assertSame(2, $code);
        $this->assertSame([['TooManyArguments', 'src/A.php', 'error']], self::summarize($envelope));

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

        // relative paths name the same files on every transport
        if (self::serverRuns()) {
            [$server, $input] = $this->startServer([...$command, '--overlay-server']);
            $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 1]]);
            $answer = $this->ask($server, $input, ['id' => 2, 'method' => 'analyze', 'params' => $params]);
            $this->assertSame($envelope, $answer['result'] ?? $answer);
            $this->stopServer($server, $input);
        }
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

    /**
     * Where it cannot fork, `--overlay-server` answers every request with `unsupported`, see
     * testAPhpThatCannotForkIsRefusedByTheServerAndAnsweredByTheCommand()
     */
    private function skipWithoutServer(): void
    {
        if (!self::serverRuns()) {
            $this->markTestSkipped('--overlay-server needs pcntl and posix (Linux or macOS)');
        }
    }

    /**
     * @psalm-pure
     */
    private static function serverRuns(): bool
    {
        return !defined('PHP_WINDOWS_VERSION_MAJOR')
            && extension_loaded('pcntl')
            && extension_loaded('posix')
            && function_exists('pcntl_fork');
    }

    /**
     * @return string an overlay of src/A.php with 600 issues, more than a pipe holds
     */
    private function writeProjectWithLongAnswers(): string
    {
        $methods = '';
        for ($i = 0; $i < 300; $i++) {
            $methods .= "    public function m$i(): int { return $i; }\n";
        }
        $a = "<?php\nnamespace App;\n\nfinal class A\n{\n" . $methods . "}\n";
        $this->writeFiles(['A.php' => $a]);
        $this->recordReferences();

        return (string) preg_replace('/return (\d+);/', 'return "$1";', $a);
    }

    public function testTheServerEndsWithoutAClientThatReads(): void
    {
        $this->skipWithoutServer();
        $overlay = $this->writeProjectWithLongAnswers();

        $env = getenv();
        foreach (self::agentEnvVarsToUnset() as $name => $_) {
            unset($env[$name]);
        }
        $server = proc_open(
            [PHP_BINARY, $this->psalm, '--overlay-server', '--no-progress'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->project . '/stderr.txt', 'w']],
            $pipes,
            $this->project,
            $env,
        );
        assert(is_resource($server));
        fwrite($pipes[0], self::encodeMessage(self::analyzeMessage(1, ['src/A.php' => $overlay])));

        // once the answer fills the pipe
        $read = [$pipes[1]];
        $write = $except = null;
        $this->assertSame(1, stream_select($read, $write, $except, 60));
        usleep(200_000);
        fclose($pipes[0]);

        $deadline = microtime(true) + 15.0;
        do {
            usleep(50_000);
            $status = proc_get_status($server);
        } while ($status['running'] && microtime(true) < $deadline);
        if ($status['running']) {
            posix_kill($status['pid'], 9);
        }
        fclose($pipes[1]);
        proc_close($server);

        $stderr = (string) file_get_contents($this->project . '/stderr.txt');
        $this->assertSame([false, 0], [$status['running'], $status['exitcode']], $stderr);
    }

    public function testATimeoutOfYearsIsNoProblem(): void
    {
        $this->skipWithoutServer();
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server']);

        $analyze = self::analyzeMessage(1, ['src/A.php' => self::A]);
        $analyze['params']['timeout_ms'] = 101_000_000_000;
        $this->assertArrayHasKey('result', $this->ask($server, $input, $analyze));
        $this->stopServer($server, $input);
    }

    public function testNothingOutlivesAServerThatWasKilled(): void
    {
        $this->skipWithoutServer();
        $this->writeSlowProject();
        $this->recordReferences();

        // the configuration given by its absolute path, so that the processes of the server can be found
        $config = $this->project . '/psalm.xml';
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '-c', $config, '--overlay-server'], 'fresh');
        $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 1]]);
        $input->write(self::encodeMessage(self::analyzeMessage(2, ['src/functions.php' => self::slowFunctions('string')])));
        $this->waitForProcessesOf($config, true, $server, '--overlays-from=-');

        $server->signal(9);
        $this->waitForProcessesOf($config, false);
        $this->assertSame('', $this->getProcessesOf($config));
    }

    /**
     * Until a process of the project runs, or none does
     */
    private function waitForProcessesOf(
        string $config,
        bool $running,
        ?Process $server = null,
        string $argument = '',
    ): void {
        $deadline = microtime(true) + 10.0;
        while (str_contains($this->getProcessesOf($config), $argument === '' ? $config : $argument) !== $running
            && microtime(true) < $deadline
        ) {
            // the request reaches the server while its output is read
            $this->server_output .= $server?->getIncrementalOutput() ?? '';
            usleep(50_000);
        }
    }

    public function testServerAnswersPipelinedRequestsLargerThanThePipes(): void
    {
        $this->skipWithoutServer();
        $overlay = $this->writeProjectWithLongAnswers() . '// ' . str_repeat('x', 200_000);
        $requests = 8;
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server', '--threads=2']);
        $lines = self::encodeMessage(['id' => 0, 'method' => 'initialize', 'params' => ['protocol' => 1]]);
        for ($id = 1; $id <= $requests; $id++) {
            $lines .= self::encodeMessage(['id' => $id, 'method' => 'analyze', 'params' => [
                'overlays' => [['path' => 'src/A.php', 'contents' => $overlay]],
            ]]);
        }
        $input->write($lines);

        $answered = [];
        for ($i = 0; $i <= $requests; $i++) {
            $message = $this->readMessage($server);
            $answered[(int) ($message['id'] ?? -1)] = count((array) ($message['result']['new_issues'] ?? []));
        }
        ksort($answered);

        $this->assertSame([0, ...array_fill(1, $requests, 600)], $answered);
        $this->stopServer($server, $input);
    }

    public function testServerAnswersWithTheConfigErrorOfTheSnapshot(): void
    {
        $this->skipWithoutServer();
        $this->writeFiles(['A.php' => self::A]);
        file_put_contents($this->project . '/psalm.xml', '<?xml version="1.0"?><psalm><notAnOption /></psalm>');

        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server']);
        $initialized = $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 1]]);
        $this->assertSame('config', $initialized['error']['data']['kind'] ?? null);

        $analyzed = $this->ask($server, $input, ['id' => 2, 'method' => 'analyze', 'params' => [
            'overlays' => [['path' => 'src/A.php', 'contents' => self::A]],
        ]]);
        $this->assertSame('config', $analyzed['error']['data']['kind'] ?? null);
        $this->stopServer($server, $input);
    }

    public function testServerAnswersConfigForABaselineItCannotRead(): void
    {
        $this->skipWithoutServer();
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();

        [$server, $input] = $this->startServer(
            [PHP_BINARY, $this->psalm, '--overlay-server', '--use-baseline=missing.xml'],
        );
        $analyzed = $this->ask($server, $input, ['id' => 1, 'method' => 'analyze', 'params' => [
            'overlays' => [['path' => 'src/A.php', 'contents' => self::A]],
        ]]);

        $this->assertSame('config', $analyzed['error']['data']['kind'] ?? null);
        $this->assertStringContainsString(
            'Could not read the baseline: missing.xml does not exist or is not readable.',
            json_encode($analyzed, JSON_THROW_ON_ERROR),
        );
        $this->stopServer($server, $input);
    }

    #[TestWith(['--clear-cache'])]
    #[TestWith(['--consolidate-cache'])]
    public function testTheCacheIsFreeWhileTheServerRuns(string $option): void
    {
        $this->skipWithoutServer();
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server']);
        $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 1]]);
        $analyze = ['method' => 'analyze', 'params' => ['overlays' => [
            ['path' => 'src/A.php', 'contents' => str_replace('public function', 'private function', self::A)],
        ]]];
        $before = $this->ask($server, $input, ['id' => 2, ...$analyze])['result'] ?? null;
        $this->assertNotNull($before);
        // of other files, so that the server has not kept the pass without the overlays
        $analyze_b = ['method' => 'analyze', 'params' => ['overlays' => [
            ['path' => 'src/B.php', 'contents' => str_replace('foo()', 'bar()', self::B)],
        ]]];
        [, $expected_b] = $this->overlay(['src/B.php' => str_replace('foo()', 'bar()', self::B)]);

        $command = self::newProcess([PHP_BINARY, $this->psalm, $option], $this->project, self::agentEnvVarsToUnset());
        $command->start();
        $deadline = microtime(true) + 20.0;
        while ($command->isRunning() && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $this->assertFalse($command->isRunning(), 'it waits for the server');
        $this->assertSame(0, $command->getExitCode(), $command->getErrorOutput());

        $this->assertSame($before, $this->ask($server, $input, ['id' => 3, ...$analyze])['result'] ?? null);
        $this->assertSame($expected_b, $this->ask($server, $input, ['id' => 4, ...$analyze_b])['result'] ?? null);
        $this->stopServer($server, $input);
    }

    /**
     * @param string $path of a file the request does not analyse
     */
    #[DataProvider('provideProjectChanges')]
    public function testNoAnswerIsAboutAProjectThatChanged(string $path, string $contents, string $change): void
    {
        $this->skipWithoutServer();
        $c = '<?php namespace App; final class C { public function f(B $b): int { return $b->useA(new A()); } }';
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B, 'C.php' => $c]);
        $this->recordReferences();
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server']);
        $overlay = ['src/C.php' => str_replace('f(B $b): int', 'f(B $b): string', $c)];
        $analyze = ['method' => 'analyze', 'params' => [
            'overlays' => [['path' => 'src/C.php', 'contents' => $overlay['src/C.php']]],
        ]];
        $before = $this->ask($server, $input, ['id' => 1, ...$analyze]);
        $this->assertSame(['src/C.php'], $before['result']['analyzed_files'] ?? $before);

        file_put_contents($this->project . '/' . $path, $contents);
        $this->recordReferences();

        // the server has kept the pass without the overlays, but not the project it was about
        $changed = $this->ask($server, $input, ['id' => 2, ...$analyze]);
        $this->assertSame('project_changed', $changed['error']['data']['kind'] ?? $changed);
        $this->assertStringContainsString($change, json_encode($changed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        $this->ask($server, $input, ['id' => 3, 'method' => 'projectChanged', 'params' => []]);
        [, $expected] = $this->overlay($overlay);
        $this->assertSame($expected, $this->ask($server, $input, ['id' => 4, ...$analyze])['result'] ?? null);
        $this->stopServer($server, $input);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function provideProjectChanges(): iterable
    {
        yield 'a file' => ['src/B.php', str_replace('final class', 'class', self::B), 'src/B.php changed'];
        yield 'a new file' => ['src/D.php', '<?php namespace App; final class D {}', 'src/D.php is new'];
        yield 'the config' => ['psalm.xml', str_replace('errorLevel="1"', 'errorLevel="2"', self::CONFIG), 'psalm.xml changed'];
    }

    public function testPassesTakeTurnsWhereThereIsMemoryForOne(): void
    {
        $this->skipWithoutServer();
        [$server, $input] = $this->startServerWithMemoryForOnePass();
        $overlays = [
            1 => ['src/A.php' => str_replace('public function', 'private function', self::A)],
            2 => ['src/B.php' => str_replace('foo()', 'bar()', self::B)],
        ];
        $lines = '';
        foreach ($overlays as $id => $overlay) {
            $lines .= self::encodeMessage(self::analyzeMessage($id, $overlay));
        }
        $input->write($lines);

        $answers = [];
        foreach ($overlays as $_) {
            $answer = $this->readMessage($server);
            $answers[(int) ($answer['id'] ?? 0)] = $answer['result'] ?? $answer;
        }
        $passes = $this->takePassLog();
        $this->stopServer($server, $input);

        ksort($answers);
        $this->assertSame(
            [1 => $this->overlay($overlays[1])[1], 2 => $this->overlay($overlays[2])[1]],
            $answers,
        );
        // no pass starts before the one before it has ended
        $this->assertSame(str_repeat('start end ', 4), $passes);
    }

    public function testARequestThatWaitsForMemoryTimesOutAndIsCancelled(): void
    {
        $this->skipWithoutServer();
        [$server, $input] = $this->startServerWithMemoryForOnePass();
        $overlay = ['src/A.php' => str_replace('public function', 'private function', self::A)];
        $waiting = self::analyzeMessage(2, $overlay);
        $waiting['params']['timeout_ms'] = 200;

        $input->write(self::encodeMessage(self::analyzeMessage(1, $overlay)) . self::encodeMessage($waiting)
            . self::encodeMessage(self::analyzeMessage(3, $overlay))
            . self::encodeMessage(['method' => '$/cancel', 'params' => ['id' => 3]]));

        $outcomes = [];
        for ($i = 0; $i < 3; $i++) {
            $answer = $this->readMessage($server);
            $outcomes[(int) ($answer['id'] ?? 0)] = $answer['error']['data']['kind'] ?? 'answered';
        }
        $this->assertSame([3 => 'cancelled', 2 => 'timeout', 1 => 'answered'], $outcomes);
        $this->assertSame('start end start end ', $this->takePassLog(), 'the others started no pass');

        // and left their room to the next one
        $this->assertArrayHasKey('result', $this->ask($server, $input, self::analyzeMessage(4, $overlay)));
        $this->stopServer($server, $input);
    }

    public function testAServerWithoutMemoryForAPassSaysSo(): void
    {
        $this->skipWithoutServer();
        $this->writePassLogProject();
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server', '--memory-limit=256M']);

        $initialized = $this->ask($server, $input, ['id' => 0, 'method' => 'initialize', 'params' => ['protocol' => 1]]);
        $this->assertSame('memory_limit', $initialized['error']['data']['kind'] ?? $initialized);
        $answer = $this->ask($server, $input, self::analyzeMessage(1, ['src/A.php' => self::A]));
        $this->assertSame('memory_limit', $answer['error']['data']['kind'] ?? $answer);
        $this->assertSame('', $this->takePassLog());
        $this->stopServer($server, $input);
    }

    /**
     * @return array{Process, InputStream}
     */
    private function startServerWithMemoryForOnePass(): array
    {
        $this->writePassLogProject();
        $command = [PHP_BINARY, $this->psalm, '--overlay-server', '--threads=3'];
        $initialize = ['id' => 0, 'method' => 'initialize', 'params' => ['protocol' => 1]];

        // the server says how much it needs
        [$server, $input] = $this->startServer([...$command, '--memory-limit=256M']);
        $refused = json_encode($this->ask($server, $input, $initialize), JSON_THROW_ON_ERROR);
        $this->stopServer($server, $input);
        $this->assertSame(1, preg_match('/needs (\d+) MB.* allows 256 MB/', $refused, $matches), $refused);

        // the memory of a run varies a little
        [$server, $input] = $this->startServer([...$command, '--memory-limit=' . ((int) $matches[1] + 10) . 'M']);
        $this->ask($server, $input, $initialize);

        return [$server, $input];
    }

    /**
     * With a plugin that logs each pass, which takes half a second
     */
    private function writePassLogProject(): void
    {
        file_put_contents($this->project . '/PassLogPlugin.php', '<?php
            use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
            final class PassLogPlugin implements \Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface {
                public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void {
                    file_put_contents(__DIR__ . "/pass.log", "start ", FILE_APPEND);
                    usleep(500_000);
                    file_put_contents(__DIR__ . "/pass.log", "end ", FILE_APPEND);
                }
            }');
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="PassLogPlugin.php" /></plugins></psalm>',
            self::CONFIG,
        ));
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        $this->takePassLog();
    }

    private function takePassLog(): string
    {
        $log = $this->project . '/pass.log';
        if (!is_file($log)) {
            return '';
        }

        $passes = (string) file_get_contents($log);
        unlink($log);

        return $passes;
    }

    /**
     * @param array<string, string> $overlays path => contents
     * @return array{id: int, method: string, params: array<string, mixed>}
     * @psalm-pure
     */
    private static function analyzeMessage(int $id, array $overlays): array
    {
        $params = ['overlays' => []];
        foreach ($overlays as $path => $contents) {
            $params['overlays'][] = ['path' => $path, 'contents' => $contents];
        }

        return ['id' => $id, 'method' => 'analyze', 'params' => $params];
    }

    public function testAForkThatFailsFailsTheRequestAndNotTheServer(): void
    {
        $this->skipWithoutServer();
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('The system does not limit the processes of root');
        }

        // the pass with the overlay finds the class below, and lets the snapshot start no process from then on
        file_put_contents($this->project . '/NoForkPlugin.php', '<?php
            use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
            final class NoForkPlugin implements \Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface {
                public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void {
                    if ($event->getStorage()->name === "App\\\\NoFork") {
                        posix_kill(posix_getppid(), SIGUSR1);
                    }
                }
            }
            pcntl_signal(SIGUSR1, static function (): void {
                $hard = posix_getrlimit()["hard maxproc"];
                posix_setrlimit(POSIX_RLIMIT_NPROC, 1, is_int($hard) ? $hard : POSIX_RLIMIT_INFINITY);
            });');
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="NoForkPlugin.php" /></plugins></psalm>',
            self::CONFIG,
        ));
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server']);

        $overlay = ['src/A.php' => self::A . ' final class NoFork {}'];
        foreach ([1, 2] as $id) {
            $answer = $this->ask($server, $input, self::analyzeMessage($id, $overlay));
            $this->assertSame('worker_failed', $answer['error']['data']['kind'] ?? $answer);
            $this->assertStringContainsString('Could not fork', json_encode($answer, JSON_THROW_ON_ERROR));
        }
        $this->stopServer($server, $input);
    }

    public function testTheServerHasTheDisabledFunctionsOfItsPhp(): void
    {
        $this->skipWithoutServer();
        $php_options = ['-d', 'disable_functions=phpinfo'];
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences([], $php_options);

        // the caches are keyed on them
        [$server, $input] = $this->startServer([PHP_BINARY, ...$php_options, $this->psalm, '--overlay-server']);
        $answer = $this->ask($server, $input, self::analyzeMessage(1, ['src/A.php' => self::A]));
        $this->assertSame([], $answer['result']['new_issues'] ?? $answer);
        $this->stopServer($server, $input);
    }

    public function testProjectChangedFailsLikeTheSnapshotItStarts(): void
    {
        $this->skipWithoutServer();
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server']);
        $analyze = self::analyzeMessage(1, ['src/A.php' => self::A]);
        $this->assertArrayHasKey('result', $this->ask($server, $input, $analyze));

        $this->writeFiles(['B.php' => self::B . "\n"]);
        $changed = ['id' => 2, 'method' => 'projectChanged', 'params' => []];
        foreach ([$changed, $analyze] as $message) {
            $answer = $this->ask($server, $input, $message);
            $this->assertSame('references_stale', $answer['error']['data']['kind'] ?? $answer);
        }

        // the server tries again by itself, seconds later
        $this->recordReferences();
        $deadline = microtime(true) + 30.0;
        do {
            usleep(200_000);
            $answer = $this->ask($server, $input, $analyze);
        } while (!isset($answer['result']) && microtime(true) < $deadline);
        $this->assertArrayHasKey('result', $answer);
        $this->stopServer($server, $input);
    }

    public function testARunThatUsesUpItsMemorySaysSo(): void
    {
        $this->writeSlowProject();
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlay=src/UseFn.php=src/UseFn.php', '--output-format=json',
                '--no-progress', '--threads=1', '--memory-limit=64M'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_TEST_SLOW' => 'memory'],
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('memory_limit', self::decodeError($process->getOutput()), $process->getOutput());
    }

    public function testAConfigEditedWhileTheServerWaitsForTheCacheIsAChange(): void
    {
        $this->skipWithoutServer();
        $functions = $this->writeProjectThatSaysItLoads();
        $this->recordReferences();

        $lock = $this->lockParserCache();
        [$server, $input] = $this->startServerThatLoadsTheProject();
        file_put_contents($this->project . '/psalm.xml', str_replace('errorLevel="1"', 'errorLevel="2"', self::CONFIG));
        self::unlock($lock);

        $fresh = ['src/functions.php' => str_replace('int $i', 'int $i, int $j = 0', $functions)];
        $this->assertProjectChanged($server, $input, 'psalm.xml changed', ['src/UseFn.php' => self::USE_FN], $fresh);
        $this->stopServer($server, $input);
    }

    public function testAConfigEditedWhileItLoadsIsAChange(): void
    {
        $this->skipWithoutServer();
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        // Psalm has read the config when it looks for this class
        $this->writeFiles(['SlowIssue.php' => '<?php namespace App;
            if (getenv("PSALM_TEST_SLOW") === "config") {
                touch(dirname(__DIR__) . "/loaded.txt");
                usleep(2_000_000);
            }
            final class SlowIssue extends \Psalm\Issue\PluginIssue {}']);
        $config = str_replace(
            '</psalm>',
            '<unsuppressibleIssues><issue name="App\SlowIssue" /></unsuppressibleIssues></psalm>',
            self::CONFIG,
        );
        file_put_contents($this->project . '/psalm.xml', $config);
        $this->recordReferences();

        [$server, $input] = $this->startServerThatLoadsTheProject('config', 0);
        file_put_contents($this->project . '/psalm.xml', str_replace('errorLevel="1"', 'errorLevel="2"', $config));

        $this->assertProjectChanged($server, $input, 'psalm.xml changed', ['src/A.php' => self::A]);
        $this->stopServer($server, $input);
    }

    public function testABaselineEditedAndRecordedWhileTheServerStartsIsAChange(): void
    {
        $this->skipWithoutServer();
        $this->writeProjectThatSaysItLoads();
        file_put_contents(
            $this->project . '/psalm.xml',
            str_replace('cacheDirectory=', 'errorBaseline="baseline.xml" cacheDirectory=', self::CONFIG),
        );
        $baseline = '<?xml version="1.0" encoding="UTF-8"?><files psalm-version="dev"></files>';
        file_put_contents($this->project . '/baseline.xml', $baseline);
        $this->recordReferences();

        $lock = $this->lockParserCache();
        [$server, $input] = $this->startServerThatLoadsTheProject();
        file_put_contents($this->project . '/baseline.xml', $baseline . "\n");
        // what the server then finds recorded is about the new baseline
        $this->recordReferences(['--no-file-cache']);
        self::unlock($lock);

        $this->assertProjectChanged($server, $input, 'baseline.xml changed', ['src/UseFn.php' => self::USE_FN]);
        $this->stopServer($server, $input);
    }

    /**
     * @return string the contents of src/functions.php, which Composer loads into every process
     */
    private function writeProjectThatSaysItLoads(): string
    {
        $this->writeSlowProject();
        $functions = self::slowFunctions('int') . ' touch(dirname(__DIR__) . "/loaded.txt");';
        $this->writeFiles(['functions.php' => $functions]);

        return $functions;
    }

    /**
     * A server whose snapshot has begun to load the project
     *
     * @param int $microseconds to wait after that: the config comes right after the project
     * @return array{Process, InputStream}
     */
    private function startServerThatLoadsTheProject(?string $slow = null, int $microseconds = 1_000_000): array
    {
        $loaded = $this->project . '/loaded.txt';
        if (is_file($loaded)) {
            unlink($loaded);
        }

        // without a restart, so that the project loads once
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server'], $slow, '1');
        $deadline = microtime(true) + 30.0;
        while (!is_file($loaded) && microtime(true) < $deadline) {
            $server->getIncrementalOutput();
            usleep(10_000);
        }
        $this->assertFileExists($loaded);
        usleep($microseconds);

        return [$server, $input];
    }

    /**
     * @return resource for unlock(): a server waits for it once it has read the config and the baseline
     */
    private function lockParserCache(): mixed
    {
        $locks = glob($this->project . '/cache/*/php-parser/*/lock');
        $this->assertNotFalse($locks);
        $this->assertCount(1, $locks);
        $lock = fopen($locks[0], 'r');
        $this->assertNotFalse($lock);
        $this->assertTrue(flock($lock, LOCK_EX));

        return $lock;
    }

    /**
     * @param resource $lock
     */
    private static function unlock(mixed $lock): void
    {
        // the processes started meanwhile have a copy of the descriptor: closing this one would leave the lock
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    /**
     * @param array<string, string> ...$requests
     */
    private function assertProjectChanged(
        Process $server,
        InputStream $input,
        string $change,
        array ...$requests,
    ): void {
        foreach ($requests as $i => $overlays) {
            $answer = $this->ask($server, $input, self::analyzeMessage((int) $i + 1, $overlays));
            $this->assertSame('project_changed', $answer['error']['data']['kind'] ?? $answer);
            $this->assertStringContainsString($change, json_encode($answer, JSON_THROW_ON_ERROR));
        }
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

    public function testServerDeadlineCountsWhileTheSnapshotStarts(): void
    {
        $this->skipWithoutServer();
        $this->writeSlowProject();
        $this->recordReferences();

        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server'], 'all');
        $start = microtime(true);
        $answer = $this->ask($server, $input, ['id' => 1, 'method' => 'analyze', 'params' => [
            'overlays' => [['path' => 'src/UseFn.php', 'contents' => self::USE_FN]],
            'timeout_ms' => 100,
        ]]);

        $this->assertSame('timeout', $answer['error']['data']['kind'] ?? null);
        $this->assertLessThan(0.1 + 0.5, microtime(true) - $start);
        $this->stopServer($server, $input);
    }

    public function testServerDeadlineCountsWhileTheRequestWaits(): void
    {
        $this->skipWithoutServer();
        $this->writeSlowProject();
        $this->recordReferences();

        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server', '--threads=1'], 'fresh');
        $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 1]]);

        // a new function signature takes a fresh process, which starts slowly, and the only thread
        $input->write(self::encodeMessage(['id' => 2, 'method' => 'analyze', 'params' => [
            'overlays' => [['path' => 'src/functions.php', 'contents' => self::slowFunctions('string')]],
        ]]));
        $start = microtime(true);
        $answer = $this->ask($server, $input, ['id' => 3, 'method' => 'analyze', 'params' => [
            'overlays' => [['path' => 'src/UseFn.php', 'contents' => self::USE_FN]],
            'timeout_ms' => 100,
        ]]);

        $this->assertSame(3, $answer['id'] ?? null);
        $this->assertSame('timeout', $answer['error']['data']['kind'] ?? null);
        $this->assertLessThan(0.1 + 0.5, microtime(true) - $start);
        $this->readMessage($server);
        $this->stopServer($server, $input);
    }

    public function testServerAnswersAReusedIdWithItsOwnAnswer(): void
    {
        $this->skipWithoutServer();
        $this->writeSlowProject();
        $this->recordReferences();

        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server'], 'all');
        $timed_out = $this->ask($server, $input, ['id' => 7, 'method' => 'analyze', 'params' => [
            'overlays' => [['path' => 'src/UseFn.php', 'contents' => self::USE_FN]],
            'timeout_ms' => 50,
        ]]);
        $this->assertSame('timeout', $timed_out['error']['data']['kind'] ?? null);

        // the id has its answer: a new request may take it, and the late answer to the first one is not its answer
        $answer = $this->ask($server, $input, ['id' => 7, 'method' => 'analyze', 'params' => [
            'overlays' => [['path' => 'src/UseFn.php', 'contents' => self::USE_FN]],
        ]]);

        $this->assertSame(7, $answer['id'] ?? null);
        $this->assertSame([], $answer['result']['new_issues'] ?? null, json_encode($answer, JSON_THROW_ON_ERROR));
        $this->stopServer($server, $input);
    }

    public function testServerCancellationStopsTheFreshProcess(): void
    {
        $this->skipWithoutServer();
        $this->writeSlowProject();
        $this->recordReferences();

        // the configuration given by its absolute path, so that the processes of the request can be found
        $config = $this->project . '/psalm.xml';
        [$server, $input] = $this->startServer(
            [PHP_BINARY, $this->psalm, '-c', $config, '--overlay-server', '--threads=1'],
            'fresh',
        );
        $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 1]]);

        $input->write(self::encodeMessage(['id' => 2, 'method' => 'analyze', 'params' => [
            'overlays' => [['path' => 'src/functions.php', 'contents' => self::slowFunctions('string')]],
            'timeout_ms' => 30_000,
        ]]));
        // once the fresh process runs, and is still starting
        $this->waitForProcessesOf($config, true, $server, '--overlays-from=-');
        $this->assertStringContainsString('--overlays-from=-', $this->getProcessesOf($config));
        $cancelled = $this->ask($server, $input, ['method' => '$/cancel', 'params' => ['id' => 2]]);
        $this->assertSame('cancelled', $cancelled['error']['data']['kind'] ?? null);

        usleep(200_000);
        $this->assertStringNotContainsString('--overlays-from=-', $this->getProcessesOf($config));
        $this->stopServer($server, $input);
    }

    /**
     * The command lines of the processes that name the needle
     */
    private function getProcessesOf(string $needle): string
    {
        $ps = self::newProcess(['ps', '-axww', '-o', 'command='], $this->project);
        $ps->mustRun();

        return self::grepLines($ps->getOutput(), $needle);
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
        $plugins = ['ConfigPlugin.php', 'OptionPlugin.php', 'psalm/phpunit'];

        $body = ['src/UseFn.php' => str_replace('helper(1)', 'helper(2)', self::USE_FN)];
        [$code, $envelope] = $this->overlay($body, [], false, $options);
        $this->assertSame([0, $plugins], [$code, $envelope['not_modelled'] ?? null]);

        [$code, $envelope] = $this->overlay($body, [], true, $options);
        $this->assertSame([0, [], $plugins], [$code, $envelope['not_checked'], $envelope['not_modelled'] ?? null]);

        // a new signature of an autoloaded function takes a new process
        $signature = ['src/functions.php' => str_replace('int $i', 'int $i, int $j = 0', self::slowFunctions('int'))];
        [$code, $envelope] = $this->overlay($signature, [], false, $options);
        $this->assertSame('S3-fresh', $envelope['strategy']);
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

    /**
     * @psalm-pure
     */
    private static function grepLines(string $text, string $needle): string
    {
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            if (str_contains($line, $needle)) {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param list<string> $php_options
     */
    #[TestWith([[]])]
    #[TestWith([self::FORKLESS])]
    public function testDeadlineStopsTheFreshProcess(array $php_options): void
    {
        if (!self::hasWatchdog()) {
            $this->markTestSkipped('The time limit of PHP does not count the time a process sleeps');
        }

        $this->writeSlowProject();
        $this->recordReferences([], $php_options);

        // the configuration given by its absolute path, so that the processes of this run can be found
        $config = $this->project . '/psalm.xml';
        $process = self::newProcess(
            [PHP_BINARY, ...$php_options, $this->psalm, '-c', $config, '--overlays-from=-', '--output-format=json',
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

    #[TestWith(['fresh-fails', 'config'])]
    #[TestWith(['fresh-dies', 'worker_failed'])]
    public function testTheFreshProcessFailureKeepsItsKind(string $slow, string $kind): void
    {
        if ($slow === 'fresh-dies' && !function_exists('posix_kill')) {
            $this->markTestSkipped('Needs posix to send a signal');
        }

        $this->writeSlowProject();
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlays-from=-', '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_TEST_SLOW' => $slow],
            json_encode(['overlays' => [[
                'path' => 'src/functions.php',
                'contents' => self::slowFunctions('string'),
            ]]], JSON_THROW_ON_ERROR),
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        // what the fresh process was doing when it failed, if it could say so
        $this->assertSame($kind, self::decodeError($process->getOutput()), $process->getOutput());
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
     * @param string $trace an x for every process that ran the function
     */
    #[DataProvider('provideAnswers')]
    public function testAShutdownFunctionOfTheProjectDoesNotChangeTheExitCode(
        int $code,
        array $arguments,
        string $trace,
    ): void {
        $this->writeSlowProject();
        $this->recordReferences();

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
        $this->assertSame($trace, file_get_contents($this->project . '/shutdown.txt'));
    }

    /**
     * @return iterable<string, array{int, list<string>, string}>
     * @psalm-pure
     */
    public static function provideAnswers(): iterable
    {
        // on Windows, the pass without the overlays is a process that ends by itself; elsewhere it is killed
        $trace = DIRECTORY_SEPARATOR === '/' ? 'xx' : 'xxx';

        yield 'no new error' => [0, ['--overlay=src/UseFn.php=src/UseFn.php'], $trace];
        yield 'failure' => [255, ['--overlay=src/UseFn.php=missing.php'], 'xx'];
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
            $fresh = getenv("PSALM_OVERLAY_PASS") === "1";
            if ($slow === "fresh-fails" && $fresh) {
                throw new \\RuntimeException("the fresh process fails while it loads the project");
            }
            if ($slow === "fresh-dies" && $fresh) {
                posix_kill(posix_getpid(), 9);
            }
            $restarted = str_starts_with((string) getenv("PSALM_ALLOW_XDEBUG"), "internal|");
            if ($slow === "restarted-exits" && $restarted) {
                pcntl_exec("/bin/sh", ["-c", "exit 1"]);
            }
            if ($slow === "shutdown") {
                register_shutdown_function(static function (): never {
                    file_put_contents(dirname(__DIR__) . "/shutdown.txt", "x", FILE_APPEND);
                    exit(2);
                });
            }
            if ($slow === "memory") {
                $lines = [];
                while (true) {
                    $lines[] = str_repeat("x", 100);
                }
            }
            if ($slow === "all"
                || ($slow === "restarted" && $restarted)
                || ($slow === "fresh" && $fresh)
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
     * @param list<string> $command
     * @param string|null $slow see writeSlowProject()
     * @param string|false $allow_xdebug '1' for a snapshot that does not restart without Xdebug and with opcache
     * @return array{Process, InputStream}
     */
    private function startServer(array $command, ?string $slow = null, string|false $allow_xdebug = false): array
    {
        $input = new InputStream();
        $server = self::newProcess(
            [...$command, '--no-progress'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_ALLOW_XDEBUG' => $allow_xdebug, 'PSALM_TEST_SLOW' => $slow ?? false],
        );
        $server->setInput($input);
        $server->start();

        return [$server, $input];
    }

    /**
     * @param array<string, mixed> $message
     * @return array{id?: int|string|null, result?: array<array-key, mixed>, error?: array{data: array{kind: string}}}
     */
    private function ask(Process $server, InputStream $input, array $message): array
    {
        $input->write(self::encodeMessage($message));

        return $this->readMessage($server);
    }

    private function stopServer(Process $server, InputStream $input): void
    {
        $this->ask($server, $input, ['id' => 'stop', 'method' => 'shutdown']);
        $input->close();
        $server->wait();
        $this->assertSame(0, $server->getExitCode(), $server->getErrorOutput());
    }

    /**
     * @param array<string, mixed> $message
     * @psalm-pure
     */
    private static function encodeMessage(array $message): string
    {
        return json_encode(['jsonrpc' => '2.0', ...$message], JSON_THROW_ON_ERROR) . "\n";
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

    /** @param array<string, string> $files */
    private function writeFiles(array $files): void
    {
        foreach ($files as $name => $contents) {
            file_put_contents($this->project . '/src/' . $name, $contents);
        }
    }

    /**
     * @param list<string> $options
     * @param list<string> $php_options
     */
    private function recordReferences(array $options = [], array $php_options = []): void
    {
        $process = self::newProcess(
            [PHP_BINARY, ...$php_options, $this->psalm, '--record-references', '--no-progress', '--threads=1', ...$options],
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
     * @param list<string> $php_options
     * @return array{int|null, array<string, mixed>} exit code, envelope
     */
    private function overlay(
        array $overlays,
        array $env = [],
        bool $whole_project = false,
        array $options = [],
        array $php_options = [],
    ): array {
        $manifest = [];
        foreach ($overlays as $path => $contents) {
            $manifest[] = ['path' => $path, 'contents' => $contents];
        }

        $process = self::newProcess(
            // with assertions, as CI runs Psalm
            [PHP_BINARY, '-d', 'zend.assertions=1', ...$php_options, $this->psalm, '--overlays-from=-', '--output-format=json',
                '--no-progress', '--threads=1', ...$options],
            $this->project,
            [...self::agentEnvVarsToUnset(), ...$env],
            json_encode(['overlays' => $manifest, 'whole_project' => $whole_project], JSON_THROW_ON_ERROR),
        );
        $process->run();

        $this->assertContains($process->getExitCode(), [0, 2], $process->getErrorOutput() . $process->getOutput());

        /** @var array<string, mixed> $envelope */
        $envelope = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        return [$process->getExitCode(), $envelope];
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
