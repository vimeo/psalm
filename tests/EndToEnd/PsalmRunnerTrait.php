<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Symfony\Component\Process\Process;

use function array_merge;
use function array_unshift;
use function file_put_contents;
use function in_array;
use function register_shutdown_function;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;

/** @psalm-mutable */
trait PsalmRunnerTrait
{
    /**
     * Seconds a Psalm process may run: a cold run on a slow CI runner (Windows) can take longer than the 60 default
     */
    protected const PROCESS_TIMEOUT = 300;

    protected string $psalm = __DIR__ . '/../../psalm';

    protected string $psalter = __DIR__ . '/../../psalter';

    protected string $psalmRefactor = __DIR__ . '/../../psalm-refactor';

    /**
     * Agent-harness environment variables that, when present in the developer
     * shell, would otherwise auto-switch Psalm to VoidProgress / monochrome.
     * Passing each as `false` to Symfony Process unsets it for the child
     * process, giving tests a deterministic default-output run.
     *
     * Kept in sync with CliUtils::runningUnderAiAgent().
     *
     * @return array<string, false>
     * @psalm-pure
     */
    protected static function agentEnvVarsToUnset(): array
    {
        return [
            'CLAUDECODE' => false,
            'CLAUDE_CODE' => false,
            'CURSOR_AGENT' => false,
            'CURSOR_TRACE_ID' => false,
            'GEMINI_CLI' => false,
            'CODEX_SANDBOX' => false,
            'CODEX_THREAD_ID' => false,
            'AUGMENT_AGENT' => false,
            'CLINE_ACTIVE' => false,
            'OPENCODE_CLIENT' => false,
            'OPENCODE' => false,
            'AMP_CURRENT_THREAD_ID' => false,
            'TRAE_AI_SHELL_ID' => false,
            'COPILOT_CLI' => false,
            'ANTIGRAVITY_AGENT' => false,
            'PI_CODING_AGENT' => false,
            'REPL_ID' => false,
            'AI_AGENT' => false,
            'AGENT' => false,
            'NO_COLOR' => false,
            'FORCE_COLOR' => false,
        ];
    }

    /**
     * A process that may run for PROCESS_TIMEOUT seconds, not Symfony's default 60
     *
     * @param list<string> $command
     * @param array<string, string|false>|null $env
     */
    protected static function newProcess(
        array $command,
        ?string $cwd = null,
        ?array $env = null,
        ?string $input = null,
    ): Process {
        // the developer's own limit must not reach the process under test
        $env = ($env ?? []) + ['PSALM_MEMORY_LIMIT' => false];

        if ($input === null || DIRECTORY_SEPARATOR !== '\\') {
            return new Process($command, $cwd, $env, $input, self::PROCESS_TIMEOUT);
        }

        // stream_select() of PHP on Windows can take a pipe for never writable: it calls getsockopt() with the numbers of
        // descriptors, and such a number can equal the handle of that pipe. Symfony then never writes the input.
        $file = (string) tempnam(sys_get_temp_dir(), 'psalm_stdin');
        file_put_contents($file, $input);
        register_shutdown_function(static fn(): bool => @unlink($file));

        return Process::fromShellCommandline(
            (new Process($command))->getCommandLine() . ' < "${:PSALM_TEST_STDIN}"',
            $cwd,
            $env + ['PSALM_TEST_STDIN' => $file],
            null,
            self::PROCESS_TIMEOUT,
        );
    }

    /**
     * @param list<string> $args
     * @return array{STDOUT: string, STDERR: string, CODE: int|null}
     */
    protected function runPsalm(
        array $args,
        string $workingDir,
        bool $shouldFail = false,
        bool $relyOnConfigDir = true,
    ): array {
        // Ensure CI agnostic output
        if (!in_array('--init', $args, true) && !in_array('--alter', $args, true)) {
            array_unshift($args, '--output-format=console');
        }

        // As config files all contain `resolveFromConfigFile="true"` Psalm
        // shouldn't need to be run from the same directory that the code being
        // analysed exists in.

        // Windows doesn't read shabangs, so to allow this to work on windows
        // we run `php psalm` rather than just `psalm`.

        if ($relyOnConfigDir) {
            $process = self::newProcess(
                array_merge([PHP_BINARY, $this->psalm, '-c=' . $workingDir . '/psalm.xml'], $args),
                null,
                self::agentEnvVarsToUnset(),
            );
        } else {
            $process = self::newProcess(
                array_merge([PHP_BINARY, $this->psalm], $args),
                $workingDir,
                self::agentEnvVarsToUnset(),
            );
        }

        if (!$shouldFail) {
            $process->mustRun();
        } else {
            $process->run();
            $this->assertEquals(
                2,
                $process->getExitCode(),
                "Expected Psalm to report errors\n" . $process->getErrorOutput() . $process->getOutput(),
            );
        }

        return [
            'STDOUT' => $process->getOutput(),
            'STDERR' => $process->getErrorOutput(),
            'CODE' => $process->getExitCode(),
        ];
    }
}
