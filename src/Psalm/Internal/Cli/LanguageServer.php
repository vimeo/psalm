<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use LanguageServerProtocol\MessageType;
use Psalm\Config;
use Psalm\Internal\CliUtils;
use Psalm\Internal\ErrorHandler;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\LanguageServer\ClientConfiguration;
use Psalm\Internal\LanguageServer\LanguageServer as LanguageServerLanguageServer;
use Psalm\Internal\LanguageServer\PathMapper;
use Psalm\Report;

use function array_key_exists;
use function array_slice;
use function chdir;
use function explode;
use function filter_var;
use function fwrite;
use function gc_disable;
use function is_numeric;
use function is_string;
use function setlocale;
use function str_contains;
use function strlen;

use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_BOOLEAN;
use const LC_CTYPE;
use const PHP_EOL;
use const STDERR;

// phpcs:disable PSR1.Files.SideEffects

require_once __DIR__ . '/../ErrorHandler.php';
require_once __DIR__ . '/../CliUtils.php';
require_once __DIR__ . '/../Composer.php';
require_once __DIR__ . '/../IncludeCollector.php';
require_once __DIR__ . '/../LanguageServer/ClientConfiguration.php';

/**
 * @internal
 */
final class LanguageServer
{
    public const LONG_OPTIONS = [
        'config:',
        'find-dead-code',
        'help',
        'root:',
        'scan-threads:',
        'map-folder::',
        'use-ini-defaults',
        'version',
        'tcp:',
        'tcp-server',
        'disable-on-change::',
        'use-baseline:',
        'enable-autocomplete::',
        'enable-code-actions::',
        'enable-provide-diagnostics::',
        'enable-provide-hover::',
        'enable-provide-signature-help::',
        'enable-provide-document-symbols::',
        'enable-provide-definition::',
        'show-diagnostic-warnings::',
        'in-memory::',
        'disable-xdebug::',
        'on-change-debounce-ms::',
        'on-open-debounce-ms::',
        'use-extended-diagnostic-codes',
        'verbose',
    ];

    /**
     * @param array<int,string> $argv
     */
    public static function run(array $argv): void
    {
        CliUtils::checkRuntimeRequirements();
        $argv = CliUtils::chosenByOperator($argv);
        gc_disable();
        ErrorHandler::install($argv);
        $valid_short_options = [
            'h',
            'v',
            'c:',
            'r:',
        ];

        $args = array_slice($argv, 1);

        CliUtils::rejectUnrecognisedOptions(
            $args,
            $valid_short_options,
            self::LONG_OPTIONS,
            ['--language-server'],
        );

        // get options from command line
        $options = CliUtils::getOptions($args, $valid_short_options, self::LONG_OPTIONS);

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
                psalm-language-server [options]

            Options:
                -h, --help
                    Display this help message

                -v, --version
                    Display the Psalm version

                -c, --config=psalm.xml
                    Path to a psalm.xml configuration file. Run psalm --init to create one.

                -r, --root
                    If running Psalm globally you'll need to specify a project root. Defaults to cwd

                --scan-threads=INT|auto|-INT|INT%
                    The number of threads to scan the project with. `auto` (the default) uses the scanThreads setting of
                    the config, or else one thread per CPU Psalm may use (within a CPU limit of the container). `-2` is
                    two fewer than those CPUs, `50%` half of them.

                --map-folder[=SERVER_FOLDER:CLIENT_FOLDER]
                    Specify folder to map between the client and the server. Use this when the client
                    and server have different views of the filesystem (e.g. in a docker container).
                    Defaults to mapping the rootUri provided by the client to the server's cwd,
                    or `-r` if provided.

                    No mapping is done when this option is not specified.

                --find-dead-code
                    Look for dead code

                --use-ini-defaults
                    Use PHP-provided ini defaults for memory and error display. Without it, the PSALM_MEMORY_LIMIT
                    environment variable sets the memory limit of each process, else there is none

                --use-baseline=PATH
                    Allows you to use a baseline other than the default baseline provided in your config

                --tcp=url
                    Use TCP mode (by default Psalm uses STDIO)

                --tcp-server
                    Use TCP in server mode (default is client)

                --disable-on-change[=line-number-threshold]
                    If added, the language server will not respond to onChange events.
                    You can also specify a line count over which Psalm will not run on-change events.

                --enable-code-actions[=BOOL]
                    Enables or disables code actions. Default is true.

                --enable-provide-diagnostics[=BOOL]
                    Enables or disables providing diagnostics. Default is true.

                --enable-autocomplete[=BOOL]
                    Enables or disables autocomplete on methods and properties. Default is true.

                --enable-provide-hover[=BOOL]
                    Enables or disables providing hover. Default is true.

                --enable-provide-signature-help[=BOOL]
                    Enables or disables providing signature help. Default is true.

                --enable-provide-document-symbols[=BOOL]
                    Enables or disables providing document symbols. Default is true.

                --enable-provide-definition[=BOOL]
                    Enables or disables providing definition. Default is true.

                --show-diagnostic-warnings[=BOOL]
                    Enables or disables showing diagnostic warnings. Default is true.

                --use-extended-diagnostic-codes (DEPRECATED)
                    Enables sending help uri links with the code in diagnostic messages.

                --on-change-debounce-ms=[INT]
                    The number of milliseconds to debounce onChange events.

                --on-open-debounce-ms=[INT]
                    The number of milliseconds to debounce onOpen events.

                --disable-xdebug[=BOOL]
                    Disable xdebug for performance reasons. Enable for debugging

                --in-memory[=BOOL]
                    Use in-memory mode. Default is false. Experimental.

                --verbose
                    Will send log messages to the client with information.

            HELP;

            exit;
        }

        $current_dir = CliUtils::getCurrentDir($options);

        $vendor_dir = CliUtils::getVendorDir($current_dir);

        $include_collector = new IncludeCollector();

        $autoloaders = CliUtils::loadAutoloaders(
            $include_collector,
            $current_dir,
            isset($options['r']),
            $vendor_dir,
            !array_key_exists('v', $options),
        );

        if (array_key_exists('v', $options)) {
            echo 'Psalm ' . PSALM_VERSION . PHP_EOL;
            exit;
        }

        $ini_handler = CliUtils::createRestarter('PSALM');

        // If Xdebug is enabled, restart without it based on cli
        if (self::getBoolOption($options, 'disable-xdebug', true)) {
            $ini_handler->check();
        }

        setlocale(LC_CTYPE, 'C');

        $path_mapper = self::createPathMapper($options, $current_dir);

        $path_to_config = CliUtils::getPathToConfig($options);

        if (isset($options['tcp']) && !is_string($options['tcp'])) {
            fwrite(STDERR, 'tcp url should be a string' . PHP_EOL);
            exit(1);
        }

        $config = CliUtils::initializeConfig(
            $path_to_config,
            $current_dir,
            Report::TYPE_CONSOLE,
            $autoloaders,
        );
        $config->setIncludeCollector($include_collector);

        if ($config->resolve_from_config_file) {
            $current_dir = $config->base_dir;
            chdir($current_dir);
        }

        $config->setServerMode();

        $inMemory = self::getBoolOption($options, 'in-memory', false);

        if ($inMemory) {
            $config->cache_directory = null;
        } else {
            $cache_directory = $config->getCacheDirectory();

            if ($cache_directory !== null) {
                Config::removeCacheDirectory($cache_directory);
            }
        }

        require_once __DIR__ . '/Psalm.php';

        $scan_threads = Psalm::getThreads($options, $config, true);

        CliUtils::printConfigWarningsToStderr($config);

        LanguageServerLanguageServer::run(
            $config,
            self::createClientConfiguration($options, $config),
            $current_dir,
            $path_mapper,
            $inMemory,
            $scan_threads,
        );
    }

    /**
     * @param array<string,string|false|list<string|false>> $options
     * @psalm-capabilities read-props
     */
    public static function createClientConfiguration(array $options, Config $config): ClientConfiguration
    {
        $clientConfiguration = new ClientConfiguration();

        if (isset($options['use-baseline']) && is_string($options['use-baseline'])) {
            $clientConfiguration->baseline = $options['use-baseline'];
        }

        $clientConfiguration->onchangeLineLimit = self::getOnchangeLineLimit($options);

        if (isset($options['on-change-debounce-ms']) && is_numeric($options['on-change-debounce-ms'])) {
            $clientConfiguration->onChangeDebounceMs = (int) $options['on-change-debounce-ms'];
        }

        if (isset($options['on-open-debounce-ms']) && is_numeric($options['on-open-debounce-ms'])) {
            $clientConfiguration->onOpenDebounceMs = (int) $options['on-open-debounce-ms'];
        }

        $clientConfiguration->provideDefinition = self::getBoolOption($options, 'enable-provide-definition', true);
        $clientConfiguration->provideSignatureHelp
            = self::getBoolOption($options, 'enable-provide-signature-help', true);
        $clientConfiguration->provideDocumentSymbols
            = self::getBoolOption($options, 'enable-provide-document-symbols', true);
        $clientConfiguration->provideHover = self::getBoolOption($options, 'enable-provide-hover', true);
        $clientConfiguration->provideDiagnostics = self::getBoolOption($options, 'enable-provide-diagnostics', true);
        $clientConfiguration->provideCodeActions = self::getBoolOption($options, 'enable-code-actions', true);
        $clientConfiguration->provideCompletion = self::getBoolOption($options, 'enable-autocomplete', true);
        $clientConfiguration->hideWarnings = !self::getBoolOption($options, 'show-diagnostic-warnings', true);

        if (isset($options['find-dead-code']) || $config->find_unused_code) {
            $clientConfiguration->findUnusedCode = 'auto';
        }

        if (isset($options['find-dead-code'])) {
            $clientConfiguration->findUnusedVariables = true;
        }

        $clientConfiguration->logLevel = isset($options['verbose']) ? MessageType::LOG : MessageType::INFO;

        $clientConfiguration->TCPServerAddress = isset($options['tcp']) && is_string($options['tcp'])
            ? $options['tcp']
            : null;
        $clientConfiguration->TCPServerMode = isset($options['tcp-server']);

        return $clientConfiguration;
    }

    /**
     * The value of an option like --in-memory[=BOOL]: true without a value, and $default when it isn't given or its
     * value isn't a boolean
     *
     * @param array<string,string|false|list<string|false>> $options
     * @psalm-pure
     */
    public static function getBoolOption(array $options, string $name, bool $default): bool
    {
        $value = $options[$name] ?? null;

        if ($value === false) {
            return true;
        }

        return is_string($value)
            ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default
            : $default;
    }

    /**
     * The line limit of --disable-on-change: 0 when the option is given without a value, so that no change is
     * analyzed, the given line count when it has one, and null (no limit) when it isn't given
     *
     * @param array<string,string|false|list<string|false>> $options
     * @psalm-pure
     */
    public static function getOnchangeLineLimit(array $options): ?int
    {
        if (!isset($options['disable-on-change'])) {
            return null;
        }

        $value = $options['disable-on-change'];

        if ($value === false) {
            return 0;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    /** @param array<string,string|false|list<string|false>> $options */
    private static function createPathMapper(array $options, string $server_start_dir): PathMapper
    {
        if (!isset($options['map-folder'])) {
            // dummy no-op mapper
            return new PathMapper('/', '/');
        }

        $map_folder = $options['map-folder'];

        if ($map_folder === false) {
            // autoconfigured mapper
            return new PathMapper($server_start_dir, null);
        }

        if (is_string($map_folder)) {
            if (!str_contains($map_folder, ':')) {
                fwrite(
                    STDERR,
                    'invalid format for --map-folder option' . PHP_EOL,
                );
                exit(1);
            }
            [$server_dir, $client_dir] = explode(':', $map_folder, 2);
            if (!strlen($server_dir) || !strlen($client_dir)) {
                fwrite(
                    STDERR,
                    'invalid format for --map-folder option, '
                    . 'neither SERVER_FOLDER nor CLIENT_FOLDER can be empty' . PHP_EOL,
                );
                exit(1);
            }
            return new PathMapper($server_dir, $client_dir);
        }

        fwrite(
            STDERR,
            '--map-folder option can only be specified once' . PHP_EOL,
        );
        exit(1);
    }
}
