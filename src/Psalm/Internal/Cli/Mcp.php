<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use Phar;
use Psalm\Config;
use Psalm\Internal\CliUtils;
use Psalm\Internal\Composer;
use Psalm\Internal\ErrorHandler;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Mcp\McpServer;
use Psalm\Internal\Mcp\ProcessGroup;
use Psalm\Internal\Mcp\Session;
use Psalm\Internal\Mcp\SharedSession;
use Psalm\Internal\Mcp\Worker;
use Psalm\Internal\Mcp\WorkerTools;
use Psalm\Report;

use function array_diff_key;
use function array_filter;
use function array_key_exists;
use function array_slice;
use function array_values;
use function chdir;
use function dirname;
use function extension_loaded;
use function gc_disable;
use function is_string;
use function realpath;
use function setlocale;
use function time;

use const DIRECTORY_SEPARATOR;
use const LC_CTYPE;
use const PHP_BINARY;
use const PHP_EOL;

// phpcs:disable PSR1.Files.SideEffects

require_once __DIR__ . '/../ErrorHandler.php';
require_once __DIR__ . '/../CliUtils.php';
require_once __DIR__ . '/../Composer.php';
require_once __DIR__ . '/../IncludeCollector.php';
require_once __DIR__ . '/../Mcp/ProcessGroup.php';

/**
 * @internal
 */
final class Mcp
{
    public const LONG_OPTIONS = [
        'config:',
        'help',
        'ignore-baseline',
        'php-version:',
        'root:',
        'threads:',
        'use-baseline:',
        'use-ini-defaults',
        'version',
        // the process that keeps the codebase, see WorkerTools
        'worker',
    ];

    /**
     * @param array<int,string> $argv
     */
    public static function run(array $argv): void
    {
        ProcessGroup::enter();
        CliUtils::checkRuntimeRequirements();
        gc_disable();
        ErrorHandler::install($argv);

        $valid_short_options = ['h', 'v', 'c:', 'r:'];

        $args = array_slice($argv, 1);

        CliUtils::rejectUnrecognisedOptions($args, $valid_short_options, self::LONG_OPTIONS, ['--mcp']);

        $options = CliUtils::getOptions($args, $valid_short_options, self::LONG_OPTIONS);

        // stdout carries the protocol, so PHP's own errors go to stderr
        CliUtils::setMemoryLimit($options);

        CliUtils::syncShortOptions($options, [
            'help' => 'h',
            'version' => 'v',
            'config' => 'c',
            'root' => 'r',
        ]);

        CliUtils::rejectSeveralConfigs($options);

        if (array_key_exists('h', $options)) {
            echo <<<HELP
            Usage:
                psalm-mcp [options]

            Runs a Model Context Protocol server on stdin/stdout that gives AI agents Psalm's analysis:
            the issues of files or of the whole project, the type of the code at a position, definitions,
            references, and the documentation of issue types. It keeps the codebase in memory like the
            language server, and picks up the files an agent changes on disk before every tool call. When the
            config, the dependencies or a file that a plugin declares change, it loads the project again.

            Options:
                -h, --help
                    Display this help message

                -v, --version
                    Display the Psalm version

                -c, --config=psalm.xml
                    Path to a psalm.xml configuration file. Run psalm --init to create one.

                -r, --root
                    If running Psalm globally you'll need to specify a project root. Defaults to cwd

                --use-baseline=PATH
                    Use a baseline other than the one in the config

                --ignore-baseline
                    Report the issues of the baseline too

                --php-version=PHP_VERSION
                    The PHP version to analyse the code for, as in psalm --php-version

                --threads=INT|auto|-INT|INT%
                    The number of threads to scan and analyse with. `auto` (the default) uses the threads setting of
                    the config, or else one thread per CPU Psalm may use (within a CPU limit of the container). `-2` is
                    two fewer than those CPUs, `50%` half of them.

                --use-ini-defaults
                    Use PHP-provided ini defaults for memory and error display. Without it, the PSALM_MEMORY_LIMIT
                    environment variable sets the memory limit of each process, else there is none

            HELP;

            exit;
        }

        $current_dir = CliUtils::getCurrentDir($options);

        $vendor_dir = CliUtils::getVendorDir($current_dir);

        $is_worker = array_key_exists('worker', $options);
        $started_at = time();

        $include_collector = new IncludeCollector();

        // only the worker needs the project's autoloader: without one the server says so when a tool is called
        $autoloaders = CliUtils::loadAutoloaders(
            $include_collector,
            $current_dir,
            isset($options['r']),
            $vendor_dir,
            $is_worker,
        );

        if (array_key_exists('v', $options)) {
            echo 'Psalm ' . PSALM_VERSION . PHP_EOL;
            exit;
        }

        if (!$is_worker) {
            $path_to_config = CliUtils::getPathToConfig($options);

            (new McpServer(new WorkerTools(
                self::getWorkerCommand($argv),
                self::getChangeCommand('--alter', $options, $path_to_config, $current_dir),
                self::getChangeCommand('--refactor', $options, $path_to_config, $current_dir),
                $current_dir,
                $path_to_config !== null,
                self::getSharedPath($options, $current_dir),
            )))->run();
            exit;
        }

        CliUtils::createRestarter('PSALM')->check();

        setlocale(LC_CTYPE, 'C');

        $config = CliUtils::initializeConfig(
            CliUtils::getPathToConfig($options),
            $current_dir,
            Report::TYPE_CONSOLE,
            $autoloaders,
        );
        $config->setIncludeCollector($include_collector);

        $setup_files = self::getSetupFiles($config, $current_dir, $vendor_dir);

        if ($config->resolve_from_config_file) {
            $current_dir = $config->base_dir;
            chdir($current_dir);
        }

        require_once __DIR__ . '/Psalm.php';

        $threads = Psalm::getThreads($options, $config, false);
        $scan_threads = Psalm::getThreads($options, $config, true);

        CliUtils::printConfigWarningsToStderr($config);

        (new Worker(Session::create(
            $config,
            $current_dir,
            $options,
            $setup_files,
            $started_at,
            $threads,
            $scan_threads,
        )))->run();
    }

    /**
     * Where a language server that analyses the project like this server would listen
     *
     * @param array<string,string|false|list<string|false>> $options
     */
    private static function getSharedPath(array $options, string $current_dir): ?string
    {
        if (array_diff_key($options, ['r' => true, 'root' => true, 'use-ini-defaults' => true]) !== []) {
            return null;
        }

        $config = Config::locateConfigFile($current_dir);

        // the paths of the tools are relative to the root
        return $config !== null && realpath(dirname($config)) === realpath($current_dir)
            ? SharedSession::getPath($config)
            : null;
    }

    /**
     * The files that decide what Psalm loads, whether they exist or not
     *
     * @return list<string>
     */
    public static function getSetupFiles(Config $config, string $current_dir, string $vendor_dir): array
    {
        $composer_dir = CliUtils::makeAbsolute($vendor_dir, $current_dir) . DIRECTORY_SEPARATOR . 'composer'
            . DIRECTORY_SEPARATOR;

        $files = [
            Composer::getJsonFilePath($current_dir),
            Composer::getLockFilePath($current_dir),
            $composer_dir . 'installed.json',
        ];

        foreach (['classmap', 'files', 'namespaces', 'psr4', 'static'] as $map) {
            $files[] = $composer_dir . 'autoload_' . $map . '.php';
        }

        if ($config->source_filename !== null) {
            $files[] = $config->source_filename;
        }

        $phar = self::getPhar();

        if ($phar !== '') {
            $files[] = $phar;
        }

        return $files;
    }

    private static function getPhar(): string
    {
        return extension_loaded('phar') ? Phar::running(false) : '';
    }

    /**
     * This command, as the worker. The arguments are the operator's, and proc_open() passes them as arguments, not to
     * a shell.
     *
     * @param array<int,string> $argv
     * @return list<string>
     * @psalm-taint-escape shell
     */
    private static function getWorkerCommand(array $argv): array
    {
        $phar = self::getPhar();

        return [
            PHP_BINARY,
            ...($phar !== '' ? [$phar, '--mcp'] : [dirname(__DIR__, 4) . '/psalm-mcp']),
            '--worker',
            ...array_values(array_filter(
                array_slice($argv, 1),
                static fn(string $argument): bool => $argument !== '--mcp',
            )),
        ];
    }

    /**
     * The `psalm` run that changes files, with the options of this server that apply to it. They are the operator's
     * options, passed on to the same tool, and proc_open() passes them as arguments, not to a shell.
     *
     * @param array<string,string|false|list<string|false>> $options
     * @return list<string>
     * @psalm-taint-escape shell
     */
    private static function getChangeCommand(
        string $mode,
        array $options,
        ?string $path_to_config,
        string $current_dir,
    ): array {
        $phar = self::getPhar();

        $command = [
            PHP_BINARY,
            $phar !== '' ? $phar : dirname(__DIR__, 4) . '/psalm',
            $mode,
            '--no-progress',
            '--monochrome',
            '--root=' . $current_dir,
        ];

        if ($path_to_config !== null) {
            $command[] = '--config=' . $path_to_config;
        }

        foreach (['php-version', 'threads'] as $option) {
            if (isset($options[$option]) && is_string($options[$option])) {
                $command[] = '--' . $option . '=' . $options[$option];
            }
        }

        return $command;
    }
}
