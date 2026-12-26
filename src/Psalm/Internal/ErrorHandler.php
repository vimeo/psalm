<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Internal\Crash\CrashReport;
use RuntimeException;
use Throwable;

use function array_slice;
use function count;
use function dirname;
use function end;
use function error_get_last;
use function error_reporting;
use function fwrite;
use function get_included_files;
use function implode;
use function in_array;
use function ini_set;
use function register_shutdown_function;
use function set_error_handler;
use function set_exception_handler;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;
use const E_ALL;
use const E_COMPILE_ERROR;
use const E_CORE_ERROR;
use const E_DEPRECATED;
use const E_ERROR;
use const E_PARSE;
use const E_USER_DEPRECATED;
use const E_USER_ERROR;
use const PHP_EOL;
use const STDERR;

/**
 * @internal
 */
final class ErrorHandler
{
    private static bool $exceptions_enabled = true;

    private static string $args = '';

    /**
     * What the code of the project that is running does, and how many files were included before it ran
     *
     * @var array{description: string, included_files: int}|null
     */
    private static ?array $project_code = null;

    private static bool $shutdown_function_registered = false;

    private static ?int $unfinished_exit_status = null;

    /**
     * @param array<int,string> $argv
     */
    public static function install(array $argv = []): void
    {
        self::$args = implode(' ', $argv);
        self::setErrorReporting();
        self::installErrorHandler();
        self::installExceptionHandler();
    }

    /**
     * @template T
     * @param callable():T $f
     * @return T
     */
    public static function runWithExceptionsSuppressed(callable $f)
    {
        try {
            self::$exceptions_enabled = false;
            return $f();
        } finally {
            self::$exceptions_enabled = true;
        }
    }

    /**
     * Runs code of the project or of a plugin, which may end the process with an `exit` or a fatal error: Psalm
     * then says so and fails, as a run that stops there has analysed nothing
     *
     * @template T
     * @param string $description What the code does, as in "Psalm stopped while <description>"
     * @param callable():T $f
     * @return T
     */
    public static function runProjectCode(string $description, callable $f)
    {
        self::registerShutdownFunction();

        $outer_project_code = self::$project_code;
        self::$project_code = ['description' => $description, 'included_files' => count(get_included_files())];

        try {
            return $f();
        } finally {
            // not run by an exit or a fatal error
            self::$project_code = $outer_project_code;
        }
    }

    /**
     * Until this is called with null, the process ends with this status, whatever ends it: a crash, or an exit() of a
     * plugin, also in a shutdown function
     */
    public static function setUnfinishedExitStatus(?int $exit_status): void
    {
        self::$unfinished_exit_status = $exit_status;
        self::registerShutdownFunction();
    }

    /**
     * For a process that ends with a message of its own while the project's code runs
     */
    public static function forgetProjectCode(): void
    {
        self::$project_code = null;
    }

    /**
     * Done before the first code of the project runs: an exit() in a shutdown function skips those registered later
     */
    private static function registerShutdownFunction(): void
    {
        if (!self::$shutdown_function_registered) {
            self::$shutdown_function_registered = true;
            register_shutdown_function(self::onShutdown(...));
        }
    }

    private static function onShutdown(): void
    {
        if (self::$project_code !== null) {
            self::reportProjectCodeThatEndedTheProcess(self::$project_code);

            exit(self::$unfinished_exit_status ?? 1);
        }

        if (self::$unfinished_exit_status !== null) {
            exit(self::$unfinished_exit_status);
        }
    }

    /**
     * Uses no class: loading one could run the autoloader that ended the process again
     *
     * @param array{description: string, included_files: int} $project_code
     */
    private static function reportProjectCodeThatEndedTheProcess(array $project_code): void
    {
        $message = 'Psalm stopped while ' . $project_code['description'] . ': ';

        $error = error_get_last();
        if ($error !== null
            && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)
        ) {
            $message .= $error['message'] . ' in ' . $error['file'] . ':' . $error['line'];
        } else {
            $message .= 'the code it ran called exit() or die().';

            $included_files = array_slice(get_included_files(), $project_code['included_files']);
            if ($included_files !== []) {
                $message .= ' The last file it included is ' . end($included_files);
            }
        }

        fwrite(STDERR, PHP_EOL . $message . PHP_EOL);
    }

    /**
     * Prevents instantiations
     *
     * @psalm-mutation-free
     */
    private function __construct()
    {
    }

    private static function setErrorReporting(): void
    {
        error_reporting(E_ALL);
        // stdout carries the report, or the protocol of a server
        ini_set('display_errors', 'stderr');
    }

    private static function installErrorHandler(): void
    {
        set_error_handler(static function (
            int $error_code,
            string $error_message,
            string $error_filename = 'unknown',
            int $error_line = -1,
        ): bool {
            if (($error_code & (E_DEPRECATED | E_USER_DEPRECATED))
                && !str_starts_with($error_filename, dirname(__DIR__) . DIRECTORY_SEPARATOR)
            ) {
                // about code of the project or of a package, which works. PHP raises those of the compiler only when it
                // compiles the file, not when opcache has it: thrown, they would make a run differ from the next one
                return true;
            }

            if (ErrorHandler::$exceptions_enabled && ($error_code & error_reporting())) {
                throw new RuntimeException(
                    'PHP Error: ' . $error_message
                    . ' in ' . $error_filename . ':' . $error_line
                    . ' for command with CLI args "' . ErrorHandler::$args . '"',
                    $error_code,
                );
            }
            // let PHP handle suppressed errors how it sees fit
            return false;
        });
    }

    private static function installExceptionHandler(): void
    {
        /**
         * If there is an uncaught exception, print a report of it to stderr: the message of a file that changed
         * during the run, the report of a crash in a file, or the whole chain of the exception with its backtrace,
         * then exit with a non-zero exit code to indicate failure.
         */
        set_exception_handler(static function (Throwable $throwable): never {
            if ($throwable instanceof FileChangedDuringRunException) {
                fwrite(STDERR, PHP_EOL . $throwable->getMessage() . PHP_EOL);
                exit(1);
            }

            try {
                CrashReport::print($throwable, ErrorHandler::$args);
            } catch (Throwable) {
                // Psalm's autoloader comes after the project's, which may fail to load the classes of the report
                fwrite(STDERR, PHP_EOL . 'Uncaught ' . $throwable->__toString() . PHP_EOL);
            }

            exit(1);
        });
    }
}
