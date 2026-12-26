<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use function register_shutdown_function;

/**
 * Until a `--test` run ends itself, it ends with 255, whatever ends it: a crash, or an exit() of the project or of a
 * plugin. A shutdown function of theirs that calls exit() doesn't hide a failure either; a destructor that does still
 * wins, as PHP then skips the remaining ones. Loaded before the autoloaders, so that it covers them.
 *
 * @internal
 */
final class TestExitGuard
{
    /** null if this isn't a test run */
    private static ?int $exit_status = null;

    /** Ends the process with $exit_status when PHP destructs it */
    private static ?self $guard = null;

    /**
     * @psalm-mutation-free
     */
    private function __construct(private readonly bool $is_last)
    {
    }

    /**
     * PHP destructs what is left after the shutdown functions, even if one of them called exit(). An object that a
     * destructor creates comes after all others, so what they clean up is gone.
     */
    public function __destruct()
    {
        if (!$this->is_last) {
            self::$guard = new self(true);

            return;
        }

        exit((int) self::$exit_status);
    }

    /**
     * To be called before the first code of the project runs: an exit() in a shutdown function skips the later ones
     */
    public static function arm(): void
    {
        self::$exit_status = 255;

        register_shutdown_function(static function (): void {
            // not before: a fatal error keeps PHP from destructing the objects there are
            if (self::$exit_status !== 0) {
                self::$guard = new self(false);
            }
        });
    }

    /**
     * @psalm-capabilities read-globals
     */
    public static function isArmed(): bool
    {
        return self::$exit_status !== null;
    }

    /**
     * What a test run ends with from now on. With 0, a shutdown function can still make it fail.
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public static function setExitStatus(int $exit_status): void
    {
        if (self::isArmed()) {
            self::$exit_status = $exit_status;
        }
    }
}
