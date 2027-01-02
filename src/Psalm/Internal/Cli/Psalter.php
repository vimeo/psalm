<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use AssertionError;
use Psalm\Exception\UnsupportedIssueToFixException;
use Psalm\Internal\CliUtils;
use Psalm\Internal\ErrorHandler;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\IssueBuffer;
use Psalm\Report;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_shift;
use function array_slice;
use function array_values;
use function assert;
use function chdir;
use function count;
use function explode;
use function file_exists;
use function file_get_contents;
use function filter_var;
use function fwrite;
use function gc_collect_cycles;
use function gc_disable;
use function implode;
use function in_array;
use function is_array;
use function is_dir;
use function is_string;
use function microtime;
use function pathinfo;
use function preg_last_error_msg;
use function preg_split;
use function realpath;
use function rtrim;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

use const DIRECTORY_SEPARATOR;
use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_BOOLEAN;
use const PATHINFO_EXTENSION;
use const PHP_EOL;
use const STDERR;

// phpcs:disable PSR1.Files.SideEffects

require_once __DIR__ . '/../ErrorHandler.php';
require_once __DIR__ . '/../CliUtils.php';
require_once __DIR__ . '/../Composer.php';
require_once __DIR__ . '/../IncludeCollector.php';
require_once __DIR__ . '/../../IssueBuffer.php';

/**
 * @internal
 */
final class Psalter
{
    private const SHORT_OPTIONS =  ['f:', 'm', 'h', 'r:', 'c:'];

    public const LONG_OPTIONS = [
        'help', 'debug', 'debug-by-line', 'debug-emitted-issues', 'config:', 'file:', 'root:', 'monochrome',
        'plugin:', 'issues:', 'list-supported-issues', 'php-version:', 'dry-run', 'no-diff', 'safe-types::',
        'find-unused-code', 'threads:', 'scan-threads:', 'codeowner:',
        'allow-backwards-incompatible-changes:',
        'add-newline-between-docblock-annotations:',
        'no-cache',
        'no-progress',
        'memory-limit:',
        'use-ini-defaults',
    ];

    /** @param array<int,string> $argv */
    public static function run(array $argv): void
    {
        CliUtils::checkRuntimeRequirements();
        $argv = CliUtils::chosenByOperator($argv);
        gc_collect_cycles();
        gc_disable();

        ErrorHandler::install($argv);

        $args = array_slice($argv, 1);

        // get options from command line
        $options = CliUtils::getOptions($args, self::SHORT_OPTIONS, self::LONG_OPTIONS);

        // --alter is an option of psalm, which forwards the call to psalter
        CliUtils::rejectUnrecognisedOptions($args, self::SHORT_OPTIONS, self::LONG_OPTIONS, ['--alter']);

        CliUtils::setMemoryLimit($options);

        CliUtils::syncShortOptions($options, [
            'help' => 'h',
            'monochrome' => 'm',
            'config' => 'c',
            'root' => 'r',
            'file' => 'f',
        ]);

        CliUtils::rejectSeveralConfigs($options);

        if (array_key_exists('h', $options)) {
            echo <<<HELP
            Usage:
                psalter [options] [file...]

            Options:
                -h, --help
                    Display this help message

                --debug, --debug-by-line, --debug-emitted-issues
                    Debug information

                -f, --file=FILE
                    Path to a file to update

                -c, --config=psalm.xml
                    Path to a psalm.xml configuration file. Run psalm --init to create one.

                --use-ini-defaults
                    Use PHP-provided ini defaults for memory and error display

                --memory-limit=LIMIT
                    Use a specific memory limit for each process. Cannot be combined with --use-ini-defaults.
                    Without it, the PSALM_MEMORY_LIMIT environment variable sets the limit, else there is none

                -m, --monochrome
                    Enable monochrome output.
                    Auto-enabled when NO_COLOR is set to a non-empty value, when
                    TERM=dumb, when stdout is not a terminal, or when an AI coding
                    agent is driving the shell.
                    FORCE_COLOR set to a non-empty value forces colors on instead.

                --no-progress
                    Disable the progress indicator.
                    Auto-enabled when an AI coding agent is driving the shell
                    (CI always keeps its phase breadcrumbs).

                -r, --root
                    If running Psalm globally you'll need to specify a project root. Defaults to cwd

                --plugin=PATH
                    Executes a plugin, an alternative to using the Psalm config

                --dry-run
                    Does not write the changes, and exits with code 2 if there are any.

                --no-diff
                    Does not print the diff, only the list of changed files

                --safe-types[=BOOL]
                    Only update PHP types when the new type information comes from other PHP types,
                    as opposed to type information that just comes from docblocks.
                    LooseEqualityComparison keeps the comparisons of docblock types by default: use
                    --safe-types=false to replace them too.

                --php-version=PHP_MAJOR_VERSION.PHP_MINOR_VERSION

                --issues=IssueType1,IssueType2
                    If any issues can be fixed automatically, Psalm will update the codebase. To fix as many issues as
                    possible, use --issues=all

                --list-supported-issues
                    Display the list of issues that psalter knows how to fix

                --find-unused-code
                    Include unused code as a candidate for removal

                --threads=INT|auto|-INT|INT%
                    If greater than one, Psalm will run the scan and analysis on multiple threads,
                    speeding things up.
                    `auto` (the default) uses the threads setting of the config, or else one thread per CPU Psalm
                    may use (within a CPU limit of the container). `-2` is two fewer than those CPUs, `50%` half of
                    them.

                --scan-threads=INT|auto|-INT|INT%
                    If greater than one, Psalm will run the scan on multiple threads, speeding things up
                    (if specified, takes priority over the --threads flag).
                    `auto` (the default) uses the scanThreads setting of the config, or else one thread per CPU
                    Psalm may use. `-INT` and `INT%` are as for --threads.

                --codeowner=[codeowner]
                    You can specify a GitHub code ownership group, and only that owner's code will be updated.

                --allow-backwards-incompatible-changes=BOOL
                    Allow Psalm modify method signatures that could break code outside the project. Defaults to true.

                --add-newline-between-docblock-annotations=BOOL
                    Whether to add or not add a new line between docblock annotations. Defaults to true.

                --no-cache
                    Runs Psalm without using cache

            HELP;

            exit;
        }

        if (!isset($options['issues']) &&
            !isset($options['list-supported-issues']) &&
            !isset($options['plugin'])
        ) {
            fwrite(
                STDERR,
                'Please specify the issues you want to fix with --issues=IssueOne,IssueTwo or --issues=all, '
                . 'or provide a plugin that has its own manipulations with --plugin=path/to/plugin.php'
                . PHP_EOL,
            );
            exit(1);
        }

        $current_dir = CliUtils::getCurrentDir($options);

        $vendor_dir = CliUtils::getVendorDir($current_dir);

        // capture environment before registering autoloader (it may destroy it)
        IssueBuffer::captureServer($_SERVER);

        $include_collector = new IncludeCollector();
        $autoloaders = CliUtils::loadAutoloaders(
            $include_collector,
            $current_dir,
            isset($options['r']),
            $vendor_dir,
        );

        // If Xdebug is enabled, restart without it
        CliUtils::createRestarter('PSALTER')->check();

        $paths_to_check = CliUtils::getPathsToCheck($options['f'] ?? null);

        $path_to_config = CliUtils::getPathToConfig($options);

        $config = CliUtils::initializeConfig(
            $path_to_config,
            $current_dir,
            Report::TYPE_CONSOLE,
            $autoloaders,
        );

        if (isset($options['no-cache'])) {
            $config->cache_directory = null;
        }

        $config->setIncludeCollector($include_collector);

        if ($config->resolve_from_config_file) {
            $current_dir = $config->base_dir;
            chdir($current_dir);
        }
        
        $plugins = [];

        if (isset($options['plugin'])) {
            $plugins = $options['plugin'];

            if (!is_array($plugins)) {
                $plugins = [$plugins];
            }
        }

        // before the caches, which are keyed on the plugins
        /** @var string $plugin_path */
        foreach ($plugins as $plugin_path) {
            $config->addPluginPath($plugin_path);
        }

        $project_analyzer = CliUtils::createAlterProjectAnalyzer(
            $config,
            $options,
            $current_dir,
            CliUtils::runningInCI(),
        );
        $file_provider = $project_analyzer->getCodebase()->file_provider;

        if (array_key_exists('list-supported-issues', $options)) {
            echo implode(',', $project_analyzer->getAllIssuesToFix()) . PHP_EOL;
            exit();
        }

        if (array_key_exists('issues', $options)) {
            if (!is_string($options['issues']) || !$options['issues']) {
                fwrite(STDERR, 'Expecting a comma-separated list of issues' . PHP_EOL);
                exit(1);
            }

            $issues = explode(',', $options['issues']);

            $keyed_issues = [];

            foreach ($issues as $issue) {
                $keyed_issues[$issue] = true;
            }
        } else {
            $keyed_issues = [];
        }

        if (isset($options['codeowner'])) {
            $codeowner_files = self::loadCodeowners($file_provider, $current_dir);

            $desired_codeowners = is_array($options['codeowner']) ? $options['codeowner'] : [$options['codeowner']];

            $files_for_codeowners = self::loadCodeownersFiles($desired_codeowners, $codeowner_files);
            $paths_to_check = is_array($paths_to_check) ?
                self::keepFilesWithinPaths($files_for_codeowners, $paths_to_check) :
                $files_for_codeowners;
        }

        $allow_backwards_incompatible_changes = self::parseBoolOption(
            $options,
            'allow-backwards-incompatible-changes',
        );

        if ($allow_backwards_incompatible_changes !== null) {
            $project_analyzer->getCodebase()->allow_backwards_incompatible_changes
                = $allow_backwards_incompatible_changes;
        }

        $add_newline_between_annotations = self::parseBoolOption(
            $options,
            'add-newline-between-docblock-annotations',
        );

        if ($add_newline_between_annotations !== null) {
            ParsedDocblock::addNewLineBetweenAnnotations($add_newline_between_annotations);
        }

        $find_unused_code = array_key_exists('find-unused-code', $options);

        foreach ($keyed_issues as $issue_name => $_) {
            // MissingParamType requires the scanning of all files to inform possible params
            if (str_contains($issue_name, 'Unused')
                || $issue_name === 'MissingParamType'
                || $issue_name === 'UnnecessaryVarAnnotation'
                || $issue_name === 'all'
            ) {
                $find_unused_code = true;
                break;
            }
        }

        if ($find_unused_code) {
            $project_analyzer->getCodebase()->reportUnusedCode();
        }

        if (isset($keyed_issues['UnusedPsalmSuppress']) || isset($keyed_issues['all'])) {
            $project_analyzer->trackUnusedSuppressions();
        }

        $project_analyzer->alterCodeAfterCompletion(
            array_key_exists('dry-run', $options),
            // without a value it means true
            ($options['safe-types'] ?? null) === false ? true : self::parseBoolOption($options, 'safe-types'),
            !array_key_exists('no-diff', $options),
        );

        if ($keyed_issues === ['all' => true]) {
            $project_analyzer->setAllIssuesToFix();
        } else {
            try {
                $project_analyzer->setIssuesToFix($keyed_issues);
            } catch (UnsupportedIssueToFixException $e) {
                fwrite(STDERR, $e->getMessage() . PHP_EOL);
                exit(1);
            }
        }

        $start_time = microtime(true);

        if ($paths_to_check === null || count($paths_to_check) > 1 || $find_unused_code) {
            if ($paths_to_check !== null && $paths_to_check !== []) {
                $files_to_update = [];

                foreach ($paths_to_check as $path_to_check) {
                    if (!is_dir($path_to_check)) {
                        $files_to_update[] = (string) realpath($path_to_check);
                    } else {
                        foreach ($file_provider->getFilesInDir($path_to_check, ['php']) as $php_file_path) {
                            $files_to_update[] = $php_file_path;
                        }
                    }
                }

                $project_analyzer->getCodebase()->analyzer->setFilesToUpdate($files_to_update);
            }

            $project_analyzer->check($current_dir);
        } else {
            $project_analyzer->checkPaths($paths_to_check);
        }

        foreach ($project_analyzer->getCodebase()->analyzer->getFilesLeftUnchanged() as $file_path) {
            fwrite(
                STDERR,
                'Warning: ' . str_replace('\\', '/', $config->shortenFileName($file_path))
                    . ' is left unchanged, as an error keeps Psalm from reading all its code' . PHP_EOL,
            );
        }

        IssueBuffer::finish($project_analyzer, false, $start_time);
    }

    /**
     * The value of an option like --allow-backwards-incompatible-changes=BOOL, null if it isn't given
     */
    private static function parseBoolOption(array $options, string $name): ?bool
    {
        if (!isset($options[$name])) {
            return null;
        }

        $value = filter_var($options[$name], FILTER_VALIDATE_BOOLEAN, ['flags' => FILTER_NULL_ON_FAILURE]);

        if ($value === null) {
            fwrite(STDERR, '--' . $name . ' expects a boolean value [true|false|1|0]' . PHP_EOL);
            exit(1);
        }

        return $value;
    }

    /** @return array<string, array<int, string>> */
    private static function loadCodeowners(FileProvider $file_provider, string $root_dir): array
    {
        if (file_exists($root_dir . '/CODEOWNERS')) {
            $codeowners_file_path = (string) realpath($root_dir . '/CODEOWNERS');
        } elseif (file_exists($root_dir . '/.github/CODEOWNERS')) {
            $codeowners_file_path = (string) realpath($root_dir . '/.github/CODEOWNERS');
        } elseif (file_exists($root_dir . '/docs/CODEOWNERS')) {
            $codeowners_file_path = (string) realpath($root_dir . '/docs/CODEOWNERS');
        } else {
            fwrite(STDERR, 'Cannot use --codeowner without a CODEOWNERS file' . PHP_EOL);
            exit(1);
        }

        $codeowners_file = file_get_contents($codeowners_file_path);
        assert($codeowners_file !== false);

        $codeowner_lines = array_map(
            static function (string $line): array {
                $line_parts = preg_split('/\s+/', $line);
                if ($line_parts === false) {
                    throw new AssertionError("An error occurred: ".preg_last_error_msg());
                }

                $file_selector = substr(array_shift($line_parts), 1);
                return [$file_selector, $line_parts];
            },
            array_filter(
                explode("\n", $codeowners_file),
                static function (string $line): bool {
                    $line = trim($line);

                    // currently we don’t match wildcard files or files that could appear anywhere
                    // in the repo
                    return $line && $line[0] === '/' && !str_contains($line, '*');
                },
            ),
        );

        $codeowner_files = [];

        foreach ($codeowner_lines as [$path, $owners]) {
            $path = realpath($root_dir . DIRECTORY_SEPARATOR . $path);

            if ($path === false) {
                continue;
            }

            foreach ($owners as $i => $owner) {
                $owners[$i] = strtolower($owner);
            }

            if (!is_dir($path)) {
                if (pathinfo($path, PATHINFO_EXTENSION) === 'php') {
                    $codeowner_files[$path] = $owners;
                }
            } else {
                foreach ($file_provider->getFilesInDir($path, ['php']) as $php_file_path) {
                    $codeowner_files[$php_file_path] = $owners;
                }
            }
        }

        if ($codeowner_files === []) {
            fwrite(STDERR, 'Could not find any available entries in CODEOWNERS' . PHP_EOL);
            exit(1);
        }

        return $codeowner_files;
    }

    /**
     * @param array<string, array<int, string>> $codeowner_files
     * @return list<string>
     */
    private static function loadCodeownersFiles(array $desired_codeowners, array $codeowner_files): array
    {
        $paths_to_check = [];
        /** @psalm-suppress MixedAssignment */
        foreach ($desired_codeowners as $desired_codeowner) {
            if (!is_string($desired_codeowner)) {
                fwrite(STDERR, 'Invalid --codeowner ' . (string) $desired_codeowner . PHP_EOL);
                exit(1);
            }

            if (!str_starts_with($desired_codeowner, '@')) {
                fwrite(STDERR, '--codeowner option must start with @' . PHP_EOL);
                exit(1);
            }

            $matched_file = false;

            foreach ($codeowner_files as $file_path => $owners) {
                if (in_array(strtolower($desired_codeowner), $owners, true)) {
                    $paths_to_check[] = $file_path;
                    $matched_file = true;
                }
            }

            if (!$matched_file) {
                fwrite(STDERR, 'User/group ' . $desired_codeowner . ' does not own any PHP files' . PHP_EOL);
                exit(1);
            }
        }

        return $paths_to_check;
    }

    /**
     * The files owned by the requested codeowners that lie inside the explicitly requested paths
     *
     * @param list<string> $owned_files
     * @param list<string> $paths
     * @return list<string>
     */
    private static function keepFilesWithinPaths(array $owned_files, array $paths): array
    {
        $files = array_values(array_filter(
            $owned_files,
            static function (string $owned_file) use ($paths): bool {
                foreach ($paths as $path) {
                    $directory_prefix = rtrim($path, '/\\') . DIRECTORY_SEPARATOR;

                    if ($owned_file === $path || str_starts_with($owned_file, $directory_prefix)) {
                        return true;
                    }
                }

                return false;
            },
        ));

        if ($files === []) {
            fwrite(STDERR, 'No PHP file in the given paths is owned by the requested --codeowner' . PHP_EOL);
            exit(1);
        }

        return $files;
    }
}
