<?php

declare(strict_types=1);

namespace Psalm\Internal\Init;

use Amp\ByteStream\BufferedReader;
use Amp\CancelledException;
use Amp\Future;
use Amp\Process\Process;
use Amp\Process\ProcessException;
use Amp\TimeoutCancellation;
use Composer\Autoload\ClassLoader;
use Phar;
use Psalm\Config;
use Psalm\Internal\Cli\Psalm;
use Psalm\Internal\ErrorHandler;
use Psalm\Internal\Mcp\ProcessGroup;
use Psalm\Plugin\InitConfig;
use Psalm\Plugin\PluginInitInterface;
use Throwable;

use function Amp\ByteStream\buffer;
use function Amp\async;
use function array_map;
use function chdir;
use function dirname;
use function extension_loaded;
use function fgets;
use function function_exists;
use function fwrite;
use function hrtime;
use function json_decode;
use function json_encode;
use function pcntl_alarm;
use function preg_match;
use function str_starts_with;
use function strlen;
use function substr;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const STDIN;
use const STDOUT;

/**
 * The process that runs what the plugins, and the classes they name, do while `psalm --init` creates the config: PHP
 * can't catch an exit(), a fatal error or an endless loop, and none of them may stop the init. It answers one request
 * after the other. If a request ends it, the next one starts it again.
 *
 * @internal
 * @psalm-import-type ChangeData from ConfigChange
 * @psalm-type Request = array{
 *     load?: string,
 *     ask?: string,
 *     source_paths?: list<string>,
 *     check?: non-empty-string,
 *     original?: non-empty-string,
 *     source_dir?: ?string,
 * }
 * @psalm-type Answer = array{error?: string, changes?: list<ChangeData>, notes?: list<string>}
 */
final class InitWorker
{
    /** Starts a line of the protocol: a plugin may write to STDOUT too */
    private const PREFIX = "\0psalm-init:";

    /** Seconds until the process is ready, which takes the autoloader of the project */
    private const START_TIMEOUT = 60.0;

    /** Seconds for each request */
    private const TIMEOUT = 10.0;

    /** Seconds until a process that was killed has ended */
    private const STOP_TIMEOUT = 5.0;

    /** Bytes of a line, or of STDERR */
    private const MAX_OUTPUT = 10_000_000;

    private const CONFIG = '<psalm xmlns="https://getpsalm.org/schema/config" loadLibraryPlugins="false">'
        . '<projectFiles><directory name="." /></projectFiles></psalm>';

    /** In the process: the config without the plugins is always the same */
    private static ?ConfigGuard $guard = null;

    private ?Process $process = null;

    /** @var ?Future<string> */
    private ?Future $stderr = null;

    private ?BufferedReader $stdout = null;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly string $current_dir,
        private readonly float $timeout = self::TIMEOUT,
    ) {
    }

    /**
     * @param list<string> $source_paths see InitConfig
     * @throws ProcessException if the process doesn't start
     */
    public function ask(string $class, array $source_paths): PluginAnswer
    {
        $error = $this->request(['load' => $class])['error'] ?? null;
        if ($error !== null) {
            return new PluginAnswer(error: $error, is_loadable: false);
        }

        $answer = $this->request(['ask' => $class, 'source_paths' => $source_paths]);

        return new PluginAnswer(
            array_map(ConfigChange::fromData(...), $answer['changes'] ?? []),
            $answer['notes'] ?? [],
            $answer['error'] ?? null,
        );
    }

    /**
     * @param ?string $source_dir the directory given to `psalm --init`
     * @param non-empty-string $original the config without the changes of the plugins
     * @param non-empty-string $contents
     * @return ?string what is wrong with the config, if anything: see ConfigGuard
     * @throws ProcessException if the process doesn't start
     */
    public function check(?string $source_dir, string $original, string $contents): ?string
    {
        $answer = $this->request(['check' => $contents, 'original' => $original, 'source_dir' => $source_dir]);

        return $answer['error'] ?? null;
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            ProcessGroup::kill($this->process);
            try {
                // on Windows, kill() doesn't wait, and the directory of the project is in use until the process ends
                $this->process->join(new TimeoutCancellation(self::STOP_TIMEOUT));
            } catch (Throwable) {
                // the init goes on without it
            }
        }
        $this->process = null;
    }

    /**
     * @param Request $request
     * @return Answer
     * @throws ProcessException if the process doesn't start
     */
    private function request(array $request): array
    {
        if ($this->process === null) {
            $this->start();
        }

        $stdin = $this->process?->getStdin();
        $line = json_encode($request, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        async(static fn() => $stdin?->write($line))->ignore();

        try {
            return $this->read($this->timeout);
        } catch (Throwable $e) {
            return ['error' => $this->getReason($e)];
        }
    }

    /**
     * @throws ProcessException
     */
    private function start(): void
    {
        $phar = extension_loaded('phar') ? Phar::running(false) : '';

        try {
            $this->process = ProcessGroup::start(
                [PHP_BINARY, $phar === '' ? dirname(__DIR__, 4) . '/psalm' : $phar],
                $this->current_dir,
                [Psalm::INIT_WORKER_ENV => '1'],
            );
            $stderr = $this->process->getStderr();
            $this->stderr = async(static fn(): string => buffer($stderr, null, self::MAX_OUTPUT))->ignore();
            $this->stdout = new BufferedReader($this->process->getStdout());
            $this->read(self::START_TIMEOUT);
        } catch (Throwable $e) {
            throw new ProcessException($this->process === null ? $e->getMessage() : $this->getReason($e), 0, $e);
        }
    }

    /**
     * Stops the process, and says why there is no answer
     */
    private function getReason(Throwable $e): string
    {
        $this->stop();
        if ($e instanceof CancelledException) {
            return 'no answer within ' . (int) $this->timeout . ' seconds';
        }

        try {
            // what the plugin started may keep the pipe open
            $output = (string) $this->stderr?->await(new TimeoutCancellation(1.0));
        } catch (Throwable) {
            $output = '';
        }

        return preg_match('/^Psalm stopped while [^\n]*?: (.*)/m', $output, $matches) === 1
            ? $matches[1]
            : 'its process ended without an answer';
    }

    /**
     * @return Answer
     * @throws CancelledException if there is none in time
     */
    private function read(float $timeout): array
    {
        $deadline = hrtime(true) + (int) ($timeout * 1e9);
        do {
            // a plugin that never stops writing leaves no time to the timer
            $seconds = (float) ($deadline - hrtime(true)) / 1e9;
            if ($seconds <= 0) {
                throw new CancelledException();
            }
            $line = (string) $this->stdout?->readUntil("\n", new TimeoutCancellation($seconds), self::MAX_OUTPUT);
        } while (!str_starts_with($line, self::PREFIX));

        /** @var Answer */
        return json_decode(substr($line, strlen(self::PREFIX)), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * What the process does
     *
     * @param list<ClassLoader> $autoloaders
     */
    public static function serve(string $current_dir, array $autoloaders): never
    {
        $config = Config::loadFromXML($current_dir, self::CONFIG);
        $config->setComposerClassLoader($autoloaders);
        self::send([]);

        while (true) {
            // the process that started this one wrote it, see request()
            /** @psalm-taint-escape input */
            $line = fgets(STDIN);
            if ($line === false) {
                exit(0);
            }

            /** @var Request $request */
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            // ends the process even if the user has stopped the one that would do it
            if (function_exists('pcntl_alarm')) {
                pcntl_alarm((int) self::TIMEOUT + 5);
            }
            // a plugin may have changed it
            chdir($current_dir);

            $answer = [];
            try {
                ErrorHandler::runProjectCode(
                    'creating the config',
                    static function () use (&$answer, $request, $current_dir, $autoloaders, $config): void {
                        $answer = self::answer($request, $current_dir, $autoloaders, $config);
                    },
                );
            } catch (Throwable $e) {
                $reason = $e->getPrevious() ?? $e;
                $answer = ['error' => $reason->getMessage() === '' ? $reason::class : $reason->getMessage()];
            }
            self::send($answer);
        }
    }

    /**
     * @param Request $request
     * @param list<ClassLoader> $autoloaders
     */
    private static function answer(array $request, string $current_dir, array $autoloaders, Config $config): array
    {
        if (isset($request['load'])) {
            $config->loadPlugin(null, $request['load']);

            return [];
        }

        if (isset($request['ask'])) {
            $plugin = $config->loadPlugin(null, $request['ask']);
            $init = new InitConfig($current_dir, $request['source_paths'] ?? []);
            if ($plugin instanceof PluginInitInterface) {
                $plugin->configureInit($init);
            }

            return ['changes' => $init->psalm->getChanges(), 'notes' => $init->getNotes()];
        }

        if (!isset($request['check'], $request['original'])) {
            return ['error' => 'an unknown request'];
        }

        self::$guard ??= new ConfigGuard(
            $current_dir,
            $request['source_dir'] ?? null,
            $request['original'],
            $autoloaders,
        );
        $problem = self::$guard->findProblem($request['check']);

        return $problem === null ? [] : ['error' => $problem];
    }

    private static function send(array $message): void
    {
        fwrite(
            STDOUT,
            "\n" . self::PREFIX . json_encode($message, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n",
        );
    }
}
