<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use Amp\Process\Process;

use function function_exists;
use function getenv;
use function posix_kill;
use function posix_setpgid;
use function putenv;

use const SIGKILL;

/**
 * Stops a process together with the ones it started: Psalm restarts itself without Xdebug in a child process, and
 * analyses in forked workers. Not on Windows, nor without the posix extension.
 *
 * NOTE: the commands use it before the autoloader is registered
 *
 * @internal
 */
final class ProcessGroup
{
    private const ENV = 'PSALM_MCP_PROCESS_GROUP';

    /**
     * Called by the started process
     */
    public static function enter(): void
    {
        if (getenv(self::ENV) !== '1' || !function_exists('posix_setpgid')) {
            return;
        }

        posix_setpgid(0, 0);
        // the processes it starts stay in the group
        putenv(self::ENV);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env in addition to the variables of this process
     * @psalm-taint-sink shell $command
     */
    public static function start(array $command, ?string $directory = null, array $env = []): Process
    {
        return Process::start($command, $directory, [...getenv(), ...$env, self::ENV => '1']);
    }

    public static function kill(Process $process): void
    {
        if (function_exists('posix_kill')) {
            @posix_kill(-$process->getPid(), SIGKILL);
        }

        $process->kill();
    }
}
