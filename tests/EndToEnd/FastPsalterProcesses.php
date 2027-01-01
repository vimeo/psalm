<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use Symfony\Component\Process\Process;

use function basename;
use function extension_loaded;
use function in_array;

/**
 * Runs `psalter` and `psalm-refactor` without restarting PHP to apply the opcache settings, which a run on a few files
 * does not repay.
 *
 * Test cases that call asAUserWould() run them as they are: those on what has to go through the restart, such as the
 * exit code and the arguments.
 *
 * @psalm-require-extends PsalmEndToEndTestCase
 */
trait FastPsalterProcesses
{
    private static bool $asAUser = false;

    #[Override]
    public function setUp(): void
    {
        self::$asAUser = false;
        parent::setUp();
    }

    protected static function asAUserWould(): void
    {
        self::$asAUser = true;
    }

    /**
     * @param list<string> $command
     * @param array<string, string|false>|null $env
     */
    #[Override]
    protected static function newProcess(
        array $command,
        ?string $cwd = null,
        ?array $env = null,
        ?string $input = null,
    ): Process {
        // the restart also unloads Xdebug
        if (!self::$asAUser
            && !extension_loaded('xdebug')
            && in_array(basename($command[1] ?? ''), ['psalter', 'psalm-refactor'], true)
        ) {
            $env = ($env ?? []) + ['PSALTER_ALLOW_XDEBUG' => '1', 'PSALM_ALLOW_XDEBUG' => '1'];
        }

        return parent::newProcess($command, $cwd, $env, $input);
    }
}
