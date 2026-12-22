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
use function array_combine;
use function array_fill;
use function array_keys;
use function array_map;
use function assert;
use function basename;
use function count;
use function defined;
use function dirname;
use function explode;
use function extension_loaded;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function fread;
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
use function php_ini_loaded_file;
use function php_ini_scanned_files;
use function posix_geteuid;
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
use function stream_select;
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
use const JSON_UNESCAPED_SLASHES;
use const LOCK_EX;
use const LOCK_UN;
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
        $this->assertSame(0, $envelope['protocol']);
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

        $initialized = $ask(['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 0]]);
        $this->assertSame(0, $initialized['result']['protocol'] ?? null, json_encode($initialized, JSON_THROW_ON_ERROR));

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
            $answer = $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 0]]);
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
        $initialized = $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 0]]);
        $this->assertSame(0, $initialized['result']['protocol'] ?? $initialized);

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
     * @return array{id?: int|string|null, result?: array<array-key, mixed>, error?: array{message: string, data: array{kind: string}}}
     */
    private function readMessage(Process $server): array
    {
        $deadline = microtime(true) + 120.0;
        do {
            // before the output is read: what a server wrote before it ended counts
            $is_running = $server->isRunning();
            $this->server_output .= $server->getIncrementalOutput();
            usleep(10_000);
        } while ($is_running && !str_contains($this->server_output, "\n") && microtime(true) < $deadline);

        [$line, $this->server_output] = explode("\n", $this->server_output, 2) + ['', ''];

        /** @var array{id?: int|string|null, result?: array<array-key, mixed>, error?: array{message: string, data: array{kind: string}}} */
        return json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testAPhpThatCannotForkIsRefusedByTheServerAndAnsweredByTheCommand(): void
    {
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        $overlay = ['src/A.php' => str_replace('public function', 'private function', self::A)];
        $expected = [$this->overlay($overlay), $this->overlay($overlay, [], true)];

        [$server, $input] = $this->startServer([PHP_BINARY, ...self::FORKLESS, $this->psalm, '--overlay-server']);
        $initialized = $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 0]]);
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

    public function testNoCacheIsCreated(): void
    {
        $this->writeFiles(['A.php' => self::A]);

        [$kind] = $this->failure(['--overlay=src/A.php=src/A.php']);
        $this->assertSame('references_not_recorded', $kind);
        if (self::serverRuns()) {
            $answer = $this->askNewServer(self::analyzeMessage(1, ['src/A.php' => self::A]));
            $this->assertSame('references_not_recorded', $answer['error']['data']['kind'] ?? $answer);
        }
        $this->assertDirectoryDoesNotExist($this->project . '/cache');

        // PHP keeps the compiled code of Psalm in the directory the recording run created, if it did
        $this->recordReferences();
        foreach ((array) glob($this->project . '/cache/*/opcache', GLOB_ONLYDIR) as $directory) {
            self::removeDirectory((string) $directory);
        }
        $this->overlay(['src/A.php' => self::A]);
        if (self::serverRuns()) {
            $answer = $this->askNewServer(self::analyzeMessage(1, ['src/A.php' => self::A]));
            $this->assertSame([], $answer['result']['new_issues'] ?? $answer);
        }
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

        $overlay = ['src/B.php' => sprintf($caller, 'B', '$v->get();')];
        [$code, $envelope] = $this->overlay($overlay);

        $this->assertSame(['src/B.php'], $envelope['analyzed_files']);
        $this->assertSame([0, []], [$code, $envelope['new_issues']]);
        if (self::serverRuns()) {
            $answer = $this->askNewServer(self::analyzeMessage(1, $overlay));
            $this->assertSame($envelope, $answer['result'] ?? $answer);
        }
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
        $server = $input = null;
        if (self::serverRuns()) {
            [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server']);
            $answer = $this->ask($server, $input, self::analyzeMessage(1, ['src/A.php' => self::A]));
            $this->assertSame([], $answer['result']['new_issues'] ?? $answer);
        }

        file_put_contents($this->project . '/' . $file, '<?php class Added {}');

        [$kind, $message] = $this->failure(['--overlay=src/A.php=src/A.php']);
        $this->assertSame('references_stale', $kind);
        $this->assertStringContainsString($file . ' ' . $reason, str_replace('\\', '/', $message));

        if ($server !== null && $input !== null) {
            $this->assertProjectChanged($server, $input, basename($file), ['src/A.php' => self::A]);
            $this->stopServer($server, $input);
        }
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
     *
     * @param list<string> $php_options
     */
    #[TestWith([[]])]
    #[TestWith([self::FORKLESS])]
    public function testAFileThatChangesDuringAFreshRunIsNoAnswer(array $php_options): void
    {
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
                    if (getenv("PSALM_OVERLAY_PASS") === "1") {
                        file_put_contents(__DIR__ . "/src/UseFn.php", " ", FILE_APPEND);
                    }
                }
            }');
        $this->recordReferences([], $php_options);

        $process = self::newProcess(
            [PHP_BINARY, ...$php_options, $this->psalm, '--overlays-from=-', '--output-format=json', '--no-progress',
                '--threads=1'],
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

        // relative paths name the same files on every transport
        if (self::serverRuns()) {
            [$server, $input] = $this->startServer([...$command, '--overlay-server']);
            $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 0]]);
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

    #[TestWith([9])]
    #[TestWith([15])]
    public function testNothingOutlivesAServerThatWasKilled(int $signal): void
    {
        $this->skipWithoutServer();
        $this->writeSlowProject();
        $this->recordReferences();

        // the configuration given by its absolute path, so that the processes of the server can be found
        $config = $this->project . '/psalm.xml';
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '-c', $config, '--overlay-server'], 'fresh');
        $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 0]]);
        $input->write(self::encodeMessage(self::analyzeMessage(2, ['src/functions.php' => self::slowFunctions('string')])));
        $this->waitForProcessesOf($config, true, $server, '--overlays-from=-');

        $server->signal($signal);
        $this->waitForProcessesOf($config, false);
        $this->assertSame('', $this->getProcessesOf($config));
    }

    /**
     * It reads nothing while it scans, so the end of its input does not stop it
     *
     * @param string|false $allow_xdebug see startServer()
     */
    #[TestWith([2, false])]
    #[TestWith([15, false])]
    #[TestWith([9, false])]
    #[TestWith([15, '1'])]
    #[TestWith([9, '1'])]
    public function testASignalStopsTheServerWithTheProcessThatScans(int $signal, string|false $allow_xdebug): void
    {
        $this->skipWithoutServer();
        $this->writeSlowProject();
        $this->recordReferences();

        [$server] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server'], 'hangs', $allow_xdebug);
        $scanning = $this->waitForTheProject($server);
        $server->signal($signal);
        while ($server->isRunning()) {
            usleep(10_000);
        }

        if ($signal !== 9) {
            $this->assertSame(255, $server->getExitCode(), $server->getErrorOutput());
        }
        $this->assertSame('', $server->getOutput());
        $this->assertEnds($scanning);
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
        $lines = self::encodeMessage(['id' => 0, 'method' => 'initialize', 'params' => ['protocol' => 0]]);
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
        $initialized = $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 0]]);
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
        $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 0]]);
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
     * The passes have read the project by then
     */
    public function testAFileThatChangesAfterThePassesLeavesTheAnswerAndTheServer(): void
    {
        $this->skipWithoutServer();
        // the pass with the overlay stops the snapshot, which goes on after the pass has ended and the file has changed
        file_put_contents($this->project . '/LateEditPlugin.php', '<?php
            use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
            final class LateEditPlugin implements \Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface {
                public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void {
                    if (!$event->getCodebase()->methodExists("App\\\\A::added")) {
                        return;
                    }
                    $pass = posix_getpid();
                    $snapshot = posix_getppid();
                    posix_kill($snapshot, SIGSTOP);
                    if (pcntl_fork() === 0) {
                        pcntl_alarm(0);
                        while (posix_getppid() === $pass) {
                            usleep(1_000);
                        }
                        file_put_contents(__DIR__ . "/src/A.php", " ", FILE_APPEND);
                        posix_kill($snapshot, SIGCONT);
                        posix_kill(posix_getpid(), SIGKILL);
                    }
                }
            }');
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="LateEditPlugin.php" /></plugins></psalm>',
            self::CONFIG,
        ));
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server']);
        $add = static fn(string $method): array => [
            'src/A.php' => str_replace('public function foo', "public function $method(): void {} public function foo", self::A),
        ];
        // the server keeps the pass without the overlay, so the second request only runs the other one
        foreach (['other', 'added'] as $id => $method) {
            $answer = $this->ask($server, $input, self::analyzeMessage($id, $add($method)));
            $this->assertSame([], $answer['result']['new_issues'] ?? $answer, $method);
        }

        $this->assertProjectChanged($server, $input, 'A.php changed', $add('other'));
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
        // what it includes includes another file
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<xi:include href="issues.xml" xmlns:xi="http://www.w3.org/2001/XInclude"/></psalm>',
            self::CONFIG,
        ));
        file_put_contents(
            $this->project . '/issues.xml',
            '<issueHandlers xmlns="https://getpsalm.org/schema/config">'
                . '<xi:include href="issue.xml" xmlns:xi="http://www.w3.org/2001/XInclude"/></issueHandlers>',
        );
        file_put_contents($this->project . '/issue.xml', self::getIssueHandler('info'));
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
        yield 'a file the config includes' => [
            'issue.xml',
            self::getIssueHandler('suppress'),
            'psalm.xml changed, or a file it includes',
        ];
    }

    public function testAnEditedPluginIsAChangeAndItsOverlayIsRefused(): void
    {
        $this->skipWithoutServer();
        file_put_contents(
            $this->project . '/composer.json',
            '{"autoload": {"psr-4": {"App\\\\": "src/", "Tools\\\\": "tools/"}}}',
        );
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $this->project)->mustRun();
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><pluginClass class="Tools\Plugin" /></plugins></psalm>',
            self::CONFIG,
        ));
        mkdir($this->project . '/tools');
        $plugin_files = [
            'tools/Plugin.php' => '<?php namespace Tools;
                final class Plugin implements \Psalm\Plugin\PluginEntryPointInterface {
                    public function __invoke(
                        \Psalm\Plugin\RegistrationInterface $registration,
                        ?\SimpleXMLElement $config = null,
                    ): void {}
                }',
            // the plugin can load it at any time
            'tools/Helper.php' => '<?php namespace Tools; final class Helper {}',
        ];
        foreach ($plugin_files as $path => $contents) {
            file_put_contents($this->project . '/' . $path, $contents);
        }
        $a = '<?php namespace App; final class A { public const X = 1; }';
        $this->writeFiles(['A.php' => $a]);
        $this->recordReferences();
        $body = ['src/A.php' => $a . ' // changed'];
        $fresh = ['src/A.php' => str_replace('1', '2', $a)];

        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server']);
        $answer = $this->ask($server, $input, self::analyzeMessage(1, $body));
        $this->assertSame('S0', $answer['result']['strategy'] ?? $answer);
        $answer = $this->ask($server, $input, self::analyzeMessage(2, $fresh));
        $this->assertSame('S3-fresh', $answer['result']['strategy'] ?? $answer);

        foreach ($plugin_files as $path => $contents) {
            // Psalm would run the file as it is on disk
            $answer = $this->ask($server, $input, self::analyzeMessage(3, [$path => $contents . ' // changed']));
            $this->assertSame('invalid_overlay', $answer['error']['data']['kind'] ?? $answer);

            file_put_contents($this->project . '/' . $path, $contents . ' // changed');
            $this->assertProjectChanged($server, $input, basename($path) . ' changed', $body, $fresh);
            file_put_contents($this->project . '/' . $path, $contents);
        }

        $answer = $this->ask($server, $input, self::analyzeMessage(4, $body));
        $this->assertSame('S0', $answer['result']['strategy'] ?? $answer);
        $this->stopServer($server, $input);
    }

    /**
     * @psalm-pure
     */
    private static function getIssueHandler(string $level): string
    {
        return '<InvalidReturnStatement xmlns="https://getpsalm.org/schema/config" errorLevel="' . $level . '"/>';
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

        $initialized = $this->ask($server, $input, ['id' => 0, 'method' => 'initialize', 'params' => ['protocol' => 0]]);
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
        $initialize = ['id' => 0, 'method' => 'initialize', 'params' => ['protocol' => 0]];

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

    /**
     * Each pass of the server, and the one with the overlay of the command, runs in a forked process
     */
    #[TestWith(['overlay', false])]
    #[TestWith(['overlay', true])]
    #[TestWith(['base', true])]
    public function testAForkedPassThatUsesUpItsMemorySaysSo(string $pass, bool $server): void
    {
        $this->skipWithoutServer();
        file_put_contents($this->project . '/HungryPlugin.php', '<?php
            use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
            final class HungryPlugin implements \Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface {
                public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void {
                    $pass = $event->getCodebase()->methodExists("App\\\\A::added") ? "overlay" : "base";
                    if (is_file(__DIR__ . "/hungry-" . $pass)) {
                        ini_set("memory_limit", (string) (memory_get_usage(true) + (1 << 24)));
                        for ($objects = [];; $objects[] = new stdClass());
                    }
                }
            }');
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="HungryPlugin.php" /></plugins></psalm>',
            self::CONFIG,
        ));
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();
        file_put_contents($this->project . '/hungry-' . $pass, '');
        $a = str_replace('public function foo', 'public function added(): void {} public function foo', self::A);

        if ($server) {
            [$process, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server']);
            $error = $this->ask($process, $input, self::analyzeMessage(1, ['src/A.php' => $a]))['error'] ?? null;
            $this->assertIsArray($error);
            $failure = [$error['data']['kind'], $error['message']];

            // the server goes on
            unlink($this->project . '/hungry-' . $pass);
            $answer = $this->ask($process, $input, self::analyzeMessage(2, ['src/A.php' => $a]));
            $this->assertSame([], $answer['result']['new_issues'] ?? $answer);
            $this->stopServer($process, $input);
        } else {
            file_put_contents($this->project . '/overlay.txt', $a);
            $failure = $this->failure(['--overlay=src/A.php=overlay.txt']);
        }

        $this->assertSame('memory_limit', $failure[0]);
        $this->assertStringContainsString('Allowed memory size', $failure[1]);
    }

    /**
     * A process that ended stays a zombie where nothing reaps it, as in a container without an init process
     */
    private function assertEnds(int $pid, float $seconds = 1.5): void
    {
        $give_up = microtime(true) + $seconds;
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
        $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 0]]);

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
        $this->ask($server, $input, ['id' => 1, 'method' => 'initialize', 'params' => ['protocol' => 0]]);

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
        // nothing it started outlives it, but for the moment a fresh process takes to find that its owner is gone
        $give_up = microtime(true) + 1.0;
        do {
            $ps = self::newProcess(['ps', '-axww', '-o', 'command='], $this->project);
            $ps->mustRun();
        } while (str_contains($ps->getOutput(), $config) && microtime(true) < $give_up);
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

    public function testTheFreshProcessUsesTheThreadsOfTheCommand(): void
    {
        $this->writeSlowProject();
        $this->recordReferences();
        $overlay = ['src/functions.php' => self::slowFunctions('string')];

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlays-from=-', '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_TEST_SLOW' => 'fresh-arguments'],
            json_encode(self::analyzeMessage(1, $overlay)['params'], JSON_THROW_ON_ERROR),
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
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        $this->assertStringContainsString('"strategy":"S3-fresh"', $process->getOutput());

        if (self::serverRuns()) {
            $params = ['overlays' => [['path' => 'src/A.php', 'replacement' => 'mutant.php']]];
            $answer = $this->askNewServer(['id' => 1, 'method' => 'analyze', 'params' => $params]);
            $this->assertSame(['S3-fresh', []], [
                $answer['result']['strategy'] ?? $answer,
                $answer['result']['new_issues'] ?? $answer,
            ]);
        }
    }

    /**
     * The request is larger than a pipe holds, and the process stops before it reads it
     */
    public function testAFreshProcessThatDoesNotReadTheRequestKeepsItsKind(): void
    {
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

        [, $envelope] = $this->overlay(
            ['src/functions.php' => self::slowFunctions('string')],
            [...$env, 'PSALM_TEST_SLOW' => 'extensions'],
        );

        $this->assertSame('S3-fresh', $envelope['strategy']);
        $extensions = (string) file_get_contents($this->project . '/extensions.txt');
        $this->assertStringContainsString('Zend OPcache', $extensions);
        $this->assertSame($extensions, file_get_contents($this->project . '/fresh-extensions.txt'));
    }

    public function testTheFreshProcessHasTheJitOfTheRestartedOne(): void
    {
        $level = '<?php namespace App; final class Level { public const LOW = 1; }';
        $this->writeFiles(['A.php' => self::A, 'Level.php' => $level]);
        $record = self::newProcess(
            [PHP_BINARY, $this->psalm, '--record-references', '--no-progress', '--threads=1', '--force-jit'],
            $this->project,
            self::agentEnvVarsToUnset(),
        );
        $record->run();
        if (str_contains($record->getErrorOutput(), 'JIT is not available')) {
            $this->markTestSkipped('This PHP has no JIT');
        }
        $this->assertContains($record->getExitCode(), [0, 2], $record->getErrorOutput());

        $overlay = ['src/Level.php' => str_replace('1', '2', $level)];
        [$code, $envelope] = $this->overlay($overlay, options: ['--force-jit']);

        $this->assertSame([0, 'S3-fresh'], [$code, $envelope['strategy']]);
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

    public function testTheFreshProcessOfTheServerUsesOneThread(): void
    {
        $this->skipWithoutServer();
        $this->writeSlowProject();
        $this->recordReferences();

        // up to three requests at once
        [$server, $input] = $this->startServer(
            [PHP_BINARY, $this->psalm, '--overlay-server', '--threads=3', '--scan-threads=3'],
            'fresh-arguments',
        );
        $answer = $this->ask($server, $input, self::analyzeMessage(1, ['src/functions.php' => self::slowFunctions('string')]));
        $this->assertSame('S3-fresh', $answer['result']['strategy'] ?? $answer);
        $this->stopServer($server, $input);

        $arguments = (string) file_get_contents($this->project . '/arguments.txt');
        $this->assertStringContainsString('--threads=1', $arguments);
        $this->assertStringNotContainsString('threads=3', $arguments);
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
            $fresh = getenv("PSALM_OVERLAY_PASS") === "1";
            if ($slow === "fresh-fails" && $fresh) {
                throw new \\RuntimeException("the fresh process fails while it loads the project");
            }
            if ($slow === "fresh-dies" && $fresh) {
                posix_kill(posix_getpid(), 9);
            }
            if ($slow === "fresh-arguments" && $fresh) {
                file_put_contents(dirname(__DIR__) . "/arguments.txt", implode(" ", $_SERVER["argv"]));
            }
            if ($slow === "extensions") {
                // the process that restarts writes them first, the restarted one after it
                file_put_contents(
                    dirname(__DIR__) . ($fresh ? "/fresh-extensions.txt" : "/extensions.txt"),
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
     * @return array{id?: int|string|null, result?: array<array-key, mixed>, error?: array{message: string, data: array{kind: string}}}
     */
    private function ask(Process $server, InputStream $input, array $message): array
    {
        $input->write(self::encodeMessage($message));

        return $this->readMessage($server);
    }

    /**
     * @param array<string, mixed> $message
     * @return array{id?: int|string|null, result?: array<array-key, mixed>, error?: array{message: string, data: array{kind: string}}}
     */
    private function askNewServer(array $message): array
    {
        [$server, $input] = $this->startServer([PHP_BINARY, $this->psalm, '--overlay-server']);
        $answer = $this->ask($server, $input, $message);
        $this->stopServer($server, $input);

        return $answer;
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

        if (self::serverRuns()) {
            $message = self::analyzeMessage(1, $overlays);
            $message['params']['whole_project'] = $whole_project;
            $answer = $this->askNewServer($message);
            $this->assertSame($envelope, $answer['result'] ?? $answer);
        }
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
     * @param array<string, string> $env
     */
    private function recordReferences(array $options = [], array $php_options = [], array $env = []): void
    {
        $process = self::newProcess(
            [PHP_BINARY, ...$php_options, $this->psalm, '--record-references', '--no-progress', '--threads=1', ...$options],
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
