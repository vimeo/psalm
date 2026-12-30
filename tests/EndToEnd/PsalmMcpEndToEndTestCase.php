<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use FilesystemIterator;
use Override;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function exec;
use function fclose;
use function fgets;
use function file_get_contents;
use function file_put_contents;
use function fwrite;
use function getenv;
use function is_resource;
use function json_decode;
use function json_encode;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function str_replace;
use function stream_select;
use function time;
use function touch;
use function uniqid;
use function unlink;
use function usleep;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Runs psalm-mcp in a copy of the DummyProjectWithErrors fixture and talks to it as an MCP client
 */
abstract class PsalmMcpEndToEndTestCase extends PsalmEndToEndTestCase
{
    protected const GREETER = <<<'PHP'
    <?php
    namespace Acme\SampleProject;

    final class Greeter
    {
        public function name(?User $user): string
        {
            return $user->getName();
        }
    }

    final class User
    {
        public function getName(): string
        {
            return 'a';
        }
    }

    PHP;

    /** @var resource|null */
    protected $process = null;

    /** @var resource|closed-resource|null */
    protected $stdin = null;

    /** @var array{1?: resource} */
    protected array $pipes = [];

    protected string $stderr = '';

    protected int $id = 0;

    /**
     * The files of the dependencies get an older time: the server loads the project again if one of them was written in
     * the second it started
     */
    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::$tmpDir . '/vendor', FilesystemIterator::SKIP_DOTS),
        ) as $file) {
            touch($file->getPathname(), time() - 60);
        }
    }

    #[Override]
    public function tearDown(): void
    {
        if (is_resource($this->stdin)) {
            fclose($this->stdin);
        }

        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }

        $this->process = null;
        $this->stdin = null;
        @unlink($this->stderr);

        parent::tearDown();
    }

    protected function initPsalmWithoutUnusedVariables(): string
    {
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        file_put_contents(
            $file,
            "<?php\nfunction f(int \$a): int { \$unused = 5; return \$a; }\nfinal class Unused {}\n",
        );
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm findUnusedVariablesAndParams="false"', $config),
        );

        return $file;
    }

    /**
     * The processes that the server runs
     *
     * @return list<string>
     */
    protected function workerPids(): array
    {
        $status = is_resource($this->process) ? proc_get_status($this->process) : ['pid' => 0];
        exec('pgrep -P ' . $status['pid'], $pids);

        return $pids;
    }

    /**
     * @param callable(): bool $condition
     */
    protected function waitFor(callable $condition, int $seconds = 10): void
    {
        for ($i = 0; $i < $seconds * 20 && !$condition(); $i++) {
            usleep(50_000);
        }
    }

    protected function initPsalm(): void
    {
        $this->runPsalmInit(1);
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace('<psalm', '<psalm runTaintAnalysis="false"', $config));
    }

    /**
     * @param list<string> $command the PHP script and its arguments
     * @param array<string, string> $env
     */
    protected function startServer(array $command = [__DIR__ . '/../../psalm-mcp'], array $env = []): void
    {
        // one file per server: on Windows, a file deleted while a process still has it open can't be created
        // again until that process exits, and the wrapper amphp starts the whole-project run with can outlive the server
        $this->stderr = self::$tmpDir . '/mcp-stderr-' . uniqid() . '.txt';

        // a file, so that a full pipe can't block the server
        $process = proc_open(
            [PHP_BINARY, ...$command],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->stderr, 'w']],
            $pipes,
            self::$tmpDir,
            [...self::getServerEnvironment(), ...$env],
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start psalm-mcp');
        }

        if (!isset($pipes[0], $pipes[1])) {
            throw new RuntimeException('psalm-mcp has no pipes');
        }

        $this->process = $process;
        $this->stdin = $pipes[0];
        $this->pipes = [1 => $pipes[1]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected function callTool(string $name, array $arguments): string
    {
        $result = $this->request('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $text = self::string($result, 'content', 0, 'text');
        $this->assertFalse(self::at($result, 'isError'), $text);

        // the separator in paths depends on how Psalm found the file, not only on the system
        return str_replace(['src\\', 'vendor\\'], ['src/', 'vendor/'], $text);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected function callFailingTool(string $name, array $arguments): string
    {
        $result = $this->request('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $text = self::string($result, 'content', 0, 'text');
        $this->assertTrue(self::at($result, 'isError'), $text);

        return $text;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<array-key, mixed>
     */
    protected function request(string $method, array $params = []): array
    {
        $id = ++$this->id;
        $this->send(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params]);

        $response = $this->readResponse();
        $this->assertSame($id, self::at($response, 'id'));
        /** @var mixed $result */
        $result = self::at($response, 'result');
        $this->assertIsArray($result);

        return $result;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function readResponse(): array
    {
        $line = $this->readLine();
        if ($line === null) {
            throw new RuntimeException('psalm-mcp stopped: ' . (string) file_get_contents($this->stderr));
        }

        /** @var mixed $response */
        $response = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($response, $line);

        return $response;
    }

    /**
     * The next line of the output, null once the server closed it
     */
    protected function readLine(): ?string
    {
        if (!isset($this->pipes[1])) {
            throw new RuntimeException('psalm-mcp is not running');
        }

        $read = [$this->pipes[1]];
        $write = null;
        $except = null;
        if (stream_select($read, $write, $except, self::PROCESS_TIMEOUT) !== 1) {
            throw new RuntimeException('psalm-mcp did not answer: ' . (string) file_get_contents($this->stderr));
        }

        $line = fgets($this->pipes[1]);

        return $line === false ? null : $line;
    }

    /**
     * @param array<string, mixed> $message
     */
    protected function send(array $message): void
    {
        if (!is_resource($this->stdin)) {
            throw new RuntimeException('psalm-mcp is not running');
        }

        fwrite($this->stdin, json_encode($message, JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * The environment of this process, without the variables that tell Psalm an agent runs it
     *
     * @return array<string, string>
     */
    protected static function getServerEnvironment(): array
    {
        $env = getenv();
        foreach (self::agentEnvVarsToUnset() as $name => $_) {
            unset($env[$name]);
        }

        return $env;
    }

    /**
     * The value under the keys, failing the test if one is missing
     */
    protected static function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            /** @var mixed $value */
            $value = $value[$key];
        }

        return $value;
    }

    protected static function string(mixed $value, string|int ...$keys): string
    {
        /** @var mixed $value */
        $value = self::at($value, ...$keys);
        self::assertIsString($value);

        return $value;
    }
}
