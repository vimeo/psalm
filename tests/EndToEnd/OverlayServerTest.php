<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Cli\OverlayCommand;
use Psalm\Internal\Overlay\SnapshotServer;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

use function array_column;
use function array_map;
use function array_unique;
use function count;
use function explode;
use function extension_loaded;
use function fclose;
use function function_exists;
use function fwrite;
use function implode;
use function json_decode;
use function json_encode;
use function microtime;
use function preg_match_all;
use function preg_replace;
use function proc_close;
use function proc_open;
use function range;
use function realpath;
use function sort;
use function str_contains;
use function str_repeat;
use function str_replace;
use function stream_select;
use function sys_get_temp_dir;
use function uniqid;
use function usleep;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * What `psalm --overlay-server` adds to `psalm --overlay`. OverlayOracleTest compares their answers.
 *
 * @psalm-type Message = array{
 *     id?: int|string|null,
 *     result?: array{identity?: string, new_issues?: list<array<string, mixed>>, ...},
 *     error?: array{message: string, data: array{kind: string}},
 * }
 */
final class OverlayServerTest extends TestCase
{
    use PsalmRunnerTrait;

    private const CONFIG = '<psalm errorLevel="1" cacheDirectory="cache" errorBaseline="baseline.xml"
            findUnusedCode="false" runTaintAnalysis="false">
            <projectFiles><directory name="src" /></projectFiles>
            <plugins><plugin filename="plugin/Plugin.php" /></plugins>
        </psalm>';

    private const PLUGIN = '<?php
        use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
        use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
        final class Plugin implements AfterCodebasePopulatedInterface {
            public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void {
                echo getenv("PSALM_TEST_PRINTS");
                if (is_file(dirname(__DIR__) . "/crash")) {
                    unlink(dirname(__DIR__) . "/crash");
                    posix_kill(posix_getppid(), SIGKILL);
                }
            }
        }';

    /** Composer loads it into every process: a fresh one takes its time */
    private const FUNCTIONS = '<?php
        namespace App;
        const LEVEL = 1;
        function id(int $id): int { return $id; }
        echo getenv("PSALM_TEST_PRINTS");
        if (getenv("PSALM_OVERLAY_FRESH") === "1") {
            sleep((int) getenv("PSALM_TEST_SLEEP"));
            if (getenv("PSALM_TEST_FAILS") === "1") { throw new \RuntimeException("a fresh process fails"); }
        }';

    private const A = '<?php
        namespace App;
        class A { public function foo(): int { return 1; } }';

    private const B = '<?php
        namespace App;
        final class B { public function f(A $a): int { return $a->foo() + id(1); } }';

    /** An overlay of the visibility of A::foo(), and one that needs a fresh process */
    private const VISIBILITY = ['path' => 'src/A.php', 'contents' => '<?php
        namespace App;
        class A { private function foo(): int { return 1; } }'];
    private const FRESH = ['path' => 'src/functions.php', 'contents' => '<?php
        namespace App;
        const LEVEL = 1;
        function id(int $id, int $other = 0): int { return $id + $other; }'];

    private static string $project = '';

    /** Whether the project and what is recorded of it are as a test expects them */
    private static bool $is_recorded = false;

    private ?Process $server = null;

    private InputStream $input;

    /** What the server wrote after the last message read */
    private string $output = '';

    #[Override]
    public static function setUpBeforeClass(): void
    {
        $directory = sys_get_temp_dir() . '/' . uniqid('psalm-overlay-server-');
        (new Filesystem())->mkdir($directory);
        self::$project = (string) realpath($directory);
        self::write([
            'composer.json' => '{"autoload": {"psr-4": {"App\\\\": "src/"}, "files": ["src/functions.php"]}}',
        ]);
        self::newProcess(['composer', 'dump-autoload', '--quiet'], self::$project)->mustRun();
    }

    #[Override]
    protected function setUp(): void
    {
        if (!extension_loaded('pcntl') || !extension_loaded('posix') || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('The server needs pcntl and posix');
        }

        $this->input = new InputStream();
        if (!self::$is_recorded) {
            (new Filesystem())->remove(
                [self::$project . '/src', self::$project . '/plugin', self::$project . '/.phpstorm.meta.php'],
            );
            self::write([
                'psalm.xml' => self::CONFIG,
                'baseline.xml' => '<files psalm-version="dev"></files>',
                'plugin/Plugin.php' => self::PLUGIN,
                'src/functions.php' => self::FUNCTIONS,
                'src/A.php' => self::A,
                'src/B.php' => self::B,
            ]);
            $this->record();
            self::$is_recorded = true;
        }
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->server?->stop(0);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        (new Filesystem())->remove(self::$project);
        self::$is_recorded = false;
    }

    public function testRequestsRunAtOnceTimeOutAndAreCancelled(): void
    {
        // the project and a plugin print it, without a newline
        $this->start(['--threads=2'], ['PSALM_TEST_SLEEP' => '30', 'PSALM_TEST_PRINTS' => 'printed']);
        $this->send(self::analyze(1, self::FRESH), self::analyze('two', self::FRESH, 30_000));
        $this->waitForFreshProcesses(2);
        // no thread is left for it
        $this->assertSame([3, 'timeout'], self::getOutcome($this->ask(self::analyze(3, self::VISIBILITY, 100))));

        $cancel = ['method' => '$/cancel', 'params' => ['id' => 'two']];
        $this->assertSame(['two', 'cancelled'], self::getOutcome($this->ask($cancel)));
        $this->waitForFreshProcesses(1);

        // the thread is free, and the id can be used again
        $answer = $this->ask(self::analyze('two', self::VISIBILITY, 100_000_000_000));
        $this->assertSame(['InaccessibleMethod'], array_column($answer['result']['new_issues'] ?? [], 'type'));

        $this->send(['id' => 4, 'method' => 'shutdown']);
        $this->assertSame([1, 'cancelled'], self::getOutcome($this->read()));
        $this->assertSame([4, null], self::getOutcome($this->read()));
        $this->input->close();
        $this->assertSame(0, $this->server?->wait());
        $this->waitForFreshProcesses(0);
    }

    /**
     * @param array{path: string, ...} $overlay
     */
    #[TestWith([['path' => 'psalm.xml', 'contents' => ''], 'invalid_overlay'])]
    #[TestWith([['path' => 'vendor/autoload.php', 'contents' => ''], 'invalid_overlay'])]
    #[TestWith([['path' => 'src/A.php', 'deleted' => true], 'unsupported'])]
    #[TestWith([['path' => 'src/functions.php', 'contents' => '<?php namespace App; const LEVEL = 2;'], 'unsupported'])]
    #[TestWith([['path' => 'src/A.php'], 'invalid_request'])]
    public function testTheServerRefusesWhatTheCommandRefuses(array $overlay, string $kind): void
    {
        $command = $this->createProcess(
            ['--overlays-from=-', '--output-format=json'],
            [],
            json_encode(['overlays' => [$overlay]], JSON_THROW_ON_ERROR),
        );
        $command->run();
        /** @var array{error: array{kind: string, message: string}} $expected */
        $expected = json_decode($command->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($kind, $expected['error']['kind']);

        $this->start();
        $error = $this->ask(self::analyze(1, $overlay))['error'] ?? null;
        $this->assertSame([$kind, $expected['error']['message']], [$error['data']['kind'] ?? null, $error['message'] ?? null]);
    }

    /**
     * @param string $reason of the refusal
     * @param string|null $kind why a new scan fails until the references are recorded again, null if it does not
     */
    #[DataProvider('provideChanges')]
    public function testAProjectThatChangedGetsNoAnswerUntilItIsScannedAgain(
        string $path,
        string $contents,
        string $reason,
        ?string $kind = 'references_stale',
    ): void {
        $this->start();
        $before = $this->ask(self::analyze(1, self::VISIBILITY));
        $this->assertCount(1, $before['result']['new_issues'] ?? []);
        $identity = $this->ask(['id' => 2, 'method' => 'initialize'])['result']['identity'] ?? null;

        self::write([$path => $contents]);
        foreach ([self::VISIBILITY, self::FRESH, ['path' => 'src/functions.php', 'contents' => '']] as $overlay) {
            $error = $this->ask(self::analyze(3, $overlay))['error'] ?? null;
            $this->assertSame('project_changed', $error['data']['kind'] ?? null);
            $this->assertStringContainsString($reason . ')', $error['message'] ?? '');
        }

        $changed = ['id' => 4, 'method' => 'projectChanged'];
        $this->assertSame([4, $kind], self::getOutcome($this->ask($changed)));
        $this->assertSame([5, $kind], self::getOutcome($this->ask(self::analyze(5, self::VISIBILITY))));

        $this->record();
        $this->assertSame([4, null], self::getOutcome($this->ask($changed)));
        $this->assertSame($before['result'] ?? null, $this->ask(self::analyze(6, self::VISIBILITY))['result'] ?? null);
        $this->assertNotSame($identity, $this->ask(['id' => 7, 'method' => 'initialize'])['result']['identity'] ?? null);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3?: string|null}>
     * @psalm-pure
     */
    public static function provideChanges(): iterable
    {
        yield 'a file the request does not analyse' => [
            'src/functions.php', self::FUNCTIONS . "\n", '/src/functions.php changed',
        ];
        yield 'a new file' => ['src/C.php', '<?php namespace App; final class C {}', 'the set of project files changed'];
        yield 'the baseline' => ['baseline.xml', '<files psalm-version="other"></files>', 'baseline.xml changed'];
        yield 'the config' => [
            'psalm.xml', str_replace('errorLevel="1"', 'errorLevel="2"', self::CONFIG), 'psalm.xml changed',
            'references_not_recorded',
        ];
        yield 'a plugin' => [
            'plugin/Helper.php', '<?php final class Helper {}', 'a plugin changed', 'references_not_recorded',
        ];
        yield 'the PhpStorm metadata' => [
            '.phpstorm.meta.php', '<?php namespace PHPSTORM_META { override(\App\id(0), type(0)); }',
            '.phpstorm.meta.php changed', null,
        ];
    }

    #[TestWith(['--clear-cache'])]
    #[TestWith(['--consolidate-cache'])]
    public function testTheCacheIsFreeWhileTheServerRuns(string $option): void
    {
        $this->start();
        $before = $this->ask(self::analyze(1, self::VISIBILITY))['result'] ?? null;
        $this->assertNotNull($before);

        self::$is_recorded = false;
        $this->createProcess([$option])->setTimeout(60)->mustRun();

        $this->assertSame($before, $this->ask(self::analyze(2, self::VISIBILITY))['result'] ?? null);
        // files it has not analysed yet
        $overlay = ['path' => 'src/B.php', 'contents' => str_replace('foo', 'bar', self::B)];
        $answer = $this->ask(self::analyze(3, $overlay));
        $this->assertSame(
            ['MixedReturnStatement', 'UndefinedMethod'],
            array_column($answer['result']['new_issues'] ?? [], 'type'),
        );
    }

    public function testAFailureToStartAnswersEveryRequestUntilTheProjectChanges(): void
    {
        self::write(['psalm.xml' => '<psalm><notAnOption /></psalm>']);
        $this->start();
        $this->assertSame([1, 'config'], self::getOutcome($this->ask(['id' => 1, 'method' => 'initialize'])));
        $this->assertSame([2, 'config'], self::getOutcome($this->ask(self::analyze(2, self::VISIBILITY))));

        self::write(['psalm.xml' => self::CONFIG]);
        $this->assertSame([3, null], self::getOutcome($this->ask(['id' => 3, 'method' => 'projectChanged'])));
        $this->assertSame([4, null], self::getOutcome($this->ask(self::analyze(4, self::VISIBILITY))));
    }

    public function testAFreshProcessThatFailsLeavesTheServerRunning(): void
    {
        $this->start([], ['PSALM_TEST_FAILS' => '1']);

        $this->assertSame([1, 'config'], self::getOutcome($this->ask(self::analyze(1, self::FRESH))));
        $this->assertSame([2, null], self::getOutcome($this->ask(self::analyze(2, self::VISIBILITY))));
    }

    public function testACrashOfTheSnapshotProcessFailsTheRequestsItHas(): void
    {
        $this->start();
        $this->assertSame([1, null], self::getOutcome($this->ask(self::analyze(1, self::VISIBILITY))));

        // see the plugin
        self::write(['crash' => '']);
        $this->assertSame([2, 'worker_failed'], self::getOutcome($this->ask(self::analyze(2, self::VISIBILITY))));
        $this->assertSame([3, null], self::getOutcome($this->ask(self::analyze(3, self::VISIBILITY))));
    }

    /**
     * @param int $signal SIGTERM and SIGKILL, constants that Windows does not have
     */
    #[TestWith([15])]
    #[TestWith([9])]
    public function testNothingOutlivesAServerThatIsStopped(int $signal): void
    {
        $this->start([], ['PSALM_TEST_SLEEP' => '30']);
        $this->send(self::analyze(1, self::FRESH));
        $this->waitForFreshProcesses(1);

        $this->server?->signal($signal);

        $this->waitForProcesses('--overlay', 0);
        $this->assertSame('', $this->output . (string) $this->server?->getIncrementalOutput());
    }

    /**
     * Both ends of each pipe are full at some point
     */
    public function testAClientMayReadLateOrNever(): void
    {
        $methods = implode("\n", array_map(
            static fn(int $i): string => "public function m$i(): int { return $i; }",
            range(1, 300),
        ));
        $a = '<?php namespace App; class A { public function foo(): int { return 0; } ' . $methods . '}';
        self::write(['src/A.php' => $a]);
        $this->record();
        $overlay = [
            'path' => 'src/A.php',
            'contents' => preg_replace('/return (\d+);/', 'return "$1";', $a) . ' // ' . str_repeat('x', 200_000),
        ];
        $requests = array_map(static fn(int $id): array => self::analyze($id, $overlay), range(1, 6));

        $this->start();
        $this->send(...$requests);
        $answers = array_map(fn(array $_): array => $this->read(), $requests);
        $ids = array_column($answers, 'id');
        sort($ids);
        $this->assertSame(range(1, 6), $ids);
        foreach ($answers as $answer) {
            // InvalidReturnStatement and InvalidReturnType
            $this->assertCount(602, $answer['result']['new_issues'] ?? []);
        }

        $this->server?->stop(0);
        $server = proc_open(
            $this->getCommand(['--overlay-server']),
            [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            self::$project,
        );
        $this->assertNotFalse($server);
        // the server reads them, whatever waits for the client
        fwrite($pipes[0], implode('', array_map(self::encode(...), $requests)));
        $read = [$pipes[1]];
        $write = $except = null;
        $this->assertSame(1, stream_select($read, $write, $except, 60));
        fclose($pipes[0]);
        $this->waitForProcesses('--overlay-server', 0);
        fclose($pipes[1]);
        proc_close($server);
    }

    /**
     * @param array<string, mixed> $message
     */
    #[TestWith([['id' => 1, 'method' => 'unknown'], 1])]
    #[TestWith([['id' => 1, 'method' => []], null])]
    #[TestWith([['id' => [], 'method' => 'initialize'], null])]
    public function testARequestThatIsNoneIsRefused(array $message, ?int $id): void
    {
        $this->start();

        $this->assertSame([$id, 'invalid_request'], self::getOutcome($this->ask($message)));
        $this->assertSame([2, null], self::getOutcome($this->ask(['id' => 2, 'method' => 'initialize'])));
    }

    #[TestWith(['pcntl_fork', '--threads=1', 'unsupported'])]
    #[TestWith(['', '--overlay-timeout=1', 'invalid_request'])]
    public function testAServerThatCannotStartSaysWhy(string $disabled_function, string $option, string $kind): void
    {
        $server = self::newProcess(
            [PHP_BINARY, '-d', 'disable_functions=' . $disabled_function, $this->psalm, '--overlay-server', $option],
            self::$project,
        );
        $this->assertSame(255, $server->run());
        $this->assertStringContainsString('(' . $kind . ')', $server->getErrorOutput());
    }

    public function testAProjectThatDoesNotFitInTheMemoryIsRefused(): void
    {
        $this->start(['--memory-limit=256M']);

        $this->assertSame([1, 'memory_limit'], self::getOutcome($this->ask(self::analyze(1, self::VISIBILITY))));
    }

    public function testTheMemoryBoundsTheRequestsThatRunAtOnce(): void
    {
        $mb = 1_048_576;

        // 256 MB for the issues it keeps, the snapshot, and two passes that each take up to two snapshots
        $this->assertSame(0, SnapshotServer::getMaxRequests(100 * $mb, 755 * $mb));
        $this->assertSame(1, SnapshotServer::getMaxRequests(100 * $mb, 756 * $mb));
        $this->assertSame(3, SnapshotServer::getMaxRequests(100 * $mb, 1_556 * $mb));
        $this->assertGreaterThan(256 * $mb, SnapshotServer::getMachineMemory());
    }

    /**
     * The threads of the server are requests
     */
    public function testAFreshProcessOfTheServerHasOneThread(): void
    {
        $this->assertSame(
            ['--threads=1', '-c', 'psalm.xml'],
            OverlayCommand::getAnalysisArguments(
                ['psalm', '-c', 'psalm.xml', '--threads', '8', '--overlay-server', '--scan-threads=8'],
            ),
        );
    }

    /**
     * @param array<string, string> $files
     */
    private static function write(array $files): void
    {
        self::$is_recorded = false;
        foreach ($files as $path => $contents) {
            (new Filesystem())->dumpFile(self::$project . '/' . $path, $contents);
        }
    }

    private function record(): void
    {
        $process = $this->createProcess(['--record-references', '--threads=1']);
        $process->run();
        $this->assertContains($process->getExitCode(), [0, 2], $process->getErrorOutput());
    }

    /**
     * @param list<string> $arguments
     * @return list<string> with the absolute path of the config, by which waitForProcesses() finds them
     */
    private function getCommand(array $arguments): array
    {
        return [PHP_BINARY, $this->psalm, '-c', self::$project . '/psalm.xml', '--no-progress', ...$arguments];
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    private function createProcess(array $arguments, array $env = [], ?string $input = null): Process
    {
        return self::newProcess(
            $this->getCommand($arguments),
            self::$project,
            $env + self::agentEnvVarsToUnset(),
            $input,
        );
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    private function start(array $arguments = [], array $env = []): void
    {
        $this->server = $this->createProcess(['--overlay-server', ...$arguments], $env);
        $this->server->setInput($this->input);
        $this->server->start();
    }

    /**
     * @param array<string, mixed> ...$messages
     */
    private function send(array ...$messages): void
    {
        foreach ($messages as $message) {
            $this->input->write(self::encode($message));
        }
    }

    /**
     * The next message of the server
     *
     * @return Message
     */
    private function read(): array
    {
        $server = $this->server;
        $this->assertNotNull($server);
        $deadline = microtime(true) + 60.0;
        while (!str_contains($this->output, "\n") && microtime(true) < $deadline) {
            $is_running = $server->isRunning();
            $this->output .= $server->getIncrementalOutput();
            if (!$is_running) {
                break;
            }
            usleep(5_000);
        }
        $this->assertStringContainsString("\n", $this->output, $server->getErrorOutput());
        [$line, $this->output] = explode("\n", $this->output, 2) + ['', ''];

        /** @var Message */
        return json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $message
     * @return Message
     */
    private function ask(array $message): array
    {
        $this->send($message);

        return $this->read();
    }

    /**
     * @param array{path: string, ...} $overlay
     * @return array{id: int|string, method: string, params: array<string, mixed>}
     * @psalm-pure
     */
    private static function analyze(int|string $id, array $overlay, ?int $timeout_ms = null): array
    {
        return [
            'id' => $id,
            'method' => 'analyze',
            'params' => ['overlays' => [$overlay]] + ($timeout_ms === null ? [] : ['timeout_ms' => $timeout_ms]),
        ];
    }

    /**
     * @param array<string, mixed> $message
     * @psalm-pure
     */
    private static function encode(array $message): string
    {
        return json_encode(['jsonrpc' => '2.0'] + $message, JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param Message $message
     * @return array{int|string|null, string|null} its id, and the kind of its failure
     * @psalm-pure
     */
    private static function getOutcome(array $message): array
    {
        return [$message['id'] ?? null, $message['error']['data']['kind'] ?? null];
    }

    private function waitForFreshProcesses(int $count): void
    {
        $this->waitForProcesses('--overlays-from=-', $count);
    }

    /**
     * Until there are that many process groups with the option: each fresh process leads one, with its watchdog
     */
    private function waitForProcesses(string $option, int $count): void
    {
        $pattern = '~^\s*(\d+) +[^Z\s]\S* .*' . self::$project . '/psalm\.xml .*' . $option . '~m';
        $deadline = microtime(true) + 20.0;
        do {
            // which also writes its input
            $this->server?->isRunning();
            $ps = self::newProcess(['ps', '-axww', '-o', 'pgid=', '-o', 'stat=', '-o', 'command=']);
            preg_match_all($pattern, $ps->mustRun()->getOutput(), $matches);
            $groups = array_unique($matches[1]);
        } while (count($groups) !== $count && microtime(true) < $deadline);

        $this->assertCount($count, $groups, implode("\n", $matches[0]));
    }
}
