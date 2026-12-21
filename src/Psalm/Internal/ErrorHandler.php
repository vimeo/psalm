<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Internal\Crash\CrashReport;
use RuntimeException;
use Throwable;

use function error_reporting;
use function fwrite;
use function implode;
use function ini_set;
use function set_error_handler;
use function set_exception_handler;

use const E_ALL;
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
