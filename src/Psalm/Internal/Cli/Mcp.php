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
use function fwrite;
use function gc_disable;
use function is_array;
use function is_string;
use function realpath;
use function setlocale;
use function time;

use const DIRECTORY_SEPARATOR;
use const LC_CTYPE;
use const PHP_BINARY;
use const PHP_EOL;
use const STDERR;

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

        $valid_long_options = [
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

        $args = array_slice($argv, 1);

        CliUtils::rejectUnrecognisedOptions($args, $valid_short_options, $valid_long_options, ['--mcp']);

        $options = CliUtils::getOptions($args, $valid_short_options, $valid_long_options);

        // stdout carries the protocol, so PHP's own errors go to stderr
        CliUtils::setMemoryLimit($options);

        CliUtils::syncShortOptions($options, [
            'help' => 'h',
            'version' => 'v',
            'config' => 'c',
            'root' => 'r',
        ]);

        if (isset($options['c']) && is_array($options['c'])) {
            fwrite(STDERR, 'Too many config files provided' . PHP_EOL);
            exit(1);
        }

        if (array_key_exists('h', $options)) {
            echo <<<HELP
            Usage:
                psalm-mcp [options]

            Runs a Model Context Protocol server on stdin/stdout that gives AI agents Psalm's analysis:
            the issues of files or of the whole project, the type of the code at a position, definitions,
            references, and the documentation of issue types. It keeps the codebase in memory like the
            language server, and picks up the files an agent changes on disk before every tool call. When the
            config or the dependencies change, it loads the project again.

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

                --threads=INT
                    The number of threads to scan and analyse with. Defaults to the CPU count

                --use-ini-defaults
                    Use PHP-provided ini defaults for memory and error display

            HELP;

            exit;
        }

        $current_dir = CliUtils::getCurrentDir($options);

        $vendor_dir = CliUtils::getVendorDir($current_dir);

        $is_worker = array_key_exists('worker', $options);
        $started_at = time();

        $include_collector = new IncludeCollector();

        // Only the worker analyses, so only it loads the project's autoloader: without one, it says so when a tool is
        // called. The server loads Psalm's alone, since Composer keys the files of the autoload by package and path:
        // the project's copy of a package that Psalm also uses would stand in for Psalm's, in another version (an
        // older amphp/ipc, whose connect() has no $serializer).
        $autoloaders = $is_worker
            ? CliUtils::loadAutoloaders($include_collector, $current_dir, isset($options['r']), $vendor_dir)
            : CliUtils::requireAutoloaders(dirname(__DIR__, 4), false, 'vendor', false);

        if (array_key_exists('v', $options)) {
            echo 'Psalm ' . PSALM_VERSION . PHP_EOL;
            exit;
        }

        if (!$is_worker) {
            $path_to_config = CliUtils::getPathToConfig($options);

            (new McpServer(new WorkerTools(
                self::getWorkerCommand($argv),
                self::getPsalmCommand($options, $path_to_config, $current_dir),
                self::getChangeCommand('--alter', ['php-version', 'threads'], $options, $path_to_config, $current_dir),
                self::getChangeCommand('--refactor', ['threads'], $options, $path_to_config, $current_dir),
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

        (new Worker(Session::create(
            $config,
            $current_dir,
            $options,
            $setup_files,
            $started_at,
            Psalm::getThreads($options, $config, false),
            Psalm::getThreads($options, $config, true),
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
        $composer_dir = $current_dir . DIRECTORY_SEPARATOR . $vendor_dir . DIRECTORY_SEPARATOR . 'composer'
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
     * The `psalm` run that checks the whole project, with the options of this server that apply to it. They are the
     * operator's options, passed on to the same tool, and proc_open() passes them as arguments, not to a shell.
     *
     * @param array<string,string|false|list<string|false>> $options
     * @return list<string>
     * @psalm-taint-escape shell
     */
    private static function getPsalmCommand(array $options, ?string $path_to_config, string $current_dir): array
    {
        $phar = self::getPhar();

        $command = [
            PHP_BINARY,
            $phar !== '' ? $phar : dirname(__DIR__, 4) . '/psalm',
            '--no-progress',
            '--monochrome',
            '--output-format=console',
            '--root=' . $current_dir,
        ];

        if ($path_to_config !== null) {
            $command[] = '--config=' . $path_to_config;
        }

        foreach (['use-baseline', 'php-version', 'threads'] as $option) {
            if (isset($options[$option]) && is_string($options[$option])) {
                $command[] = '--' . $option . '=' . $options[$option];
            }
        }

        if (isset($options['ignore-baseline'])) {
            $command[] = '--ignore-baseline';
        }

        return $command;
    }

    /**
     * The `psalm` run that changes files, with the options of this server that apply to it, see getPsalmCommand()
     *
     * @param list<string> $supported_options
     * @param array<string,string|false|list<string|false>> $options
     * @return list<string>
     * @psalm-taint-escape shell
     */
    private static function getChangeCommand(
        string $mode,
        array $supported_options,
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

        foreach ($supported_options as $option) {
            if (isset($options[$option]) && is_string($options[$option])) {
                $command[] = '--' . $option . '=' . $options[$option];
            }
        }

        return $command;
    }
}
