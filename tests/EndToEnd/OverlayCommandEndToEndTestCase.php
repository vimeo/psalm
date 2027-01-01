<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function assert;
use function fclose;
use function function_exists;
use function getenv;
use function hash_file;
use function is_resource;
use function ksort;
use function proc_open;
use function str_contains;

use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;

/**
 * What the tests of the command around the analysis share
 */
abstract class OverlayCommandEndToEndTestCase extends OverlayEndToEndTestCase
{
    protected const USE_FN = '<?php namespace App; final class UseFn { public function f(): int { return helper(1); } }';

    /**
     * Whether the deadline interrupts a run within milliseconds, see OverlayExitGuard
     *
     * @psalm-pure
     */
    protected static function hasWatchdog(): bool
    {
        return function_exists('pcntl_fork') && function_exists('pcntl_async_signals') && function_exists('posix_kill');
    }

    /**
     * @param resource|array{string, string} $output
     * @param list<string> $arguments
     * @return array{resource, array<int, resource>}
     */
    protected function open(mixed $output, array $arguments): array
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
     * Composer loads functions.php into every Psalm process: it does what PSALM_TEST_SLOW names, mostly sleep
     */
    protected function writeSlowProject(): void
    {
        $this->autoloadFunctions();
        $this->writeFiles(['functions.php' => self::slowFunctions('int'), 'UseFn.php' => self::USE_FN]);
    }

    /**
     * @psalm-pure
     */
    protected static function slowFunctions(string $return_type): string
    {
        return '<?php namespace App;
            $slow = getenv("PSALM_TEST_SLOW");
            if ($slow === "fresh-fails" && getenv("PSALM_OVERLAY_FRESH") === "1") {
                throw new \\RuntimeException("the fresh process fails while it loads the project");
            }
            if ($slow === "fresh-arguments" && getenv("PSALM_OVERLAY_FRESH") === "1") {
                file_put_contents(dirname(__DIR__) . "/arguments.txt", implode(" ", $_SERVER["argv"]));
            }
            if ($slow === "extensions") {
                // the process that restarts writes them first, the restarted one after it
                file_put_contents(
                    dirname(__DIR__) . (getenv("PSALM_OVERLAY_FRESH") === "1" ? "/fresh-extensions.txt" : "/extensions.txt"),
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
            if ($slow === "all"
                || ($slow === "restarted" && $restarted)
                || ($slow === "fresh" && getenv("PSALM_OVERLAY_FRESH") === "1")
            ) {
                usleep(2_000_000);
            }
            function helper(int $i): ' . $return_type . ' { return ' . ($return_type === 'int' ? '$i' : '(string) $i')
            . '; }';
    }

    /** @return array<string, string> */
    protected function cacheInventory(): array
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
}
