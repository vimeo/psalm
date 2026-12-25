<?php

declare(strict_types=1);

namespace Psalm\Config;

use Composer\Autoload\ClassLoader;
use JsonException;
use Psalm\Config;
use Psalm\Exception\ConfigCreationException;
use Psalm\Exception\ConfigException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Composer;
use Psalm\Internal\PluginInitConfigs;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\PluginIssue;
use Psalm\Plugin\PluginInitConfig;
use Psalm\Plugin\PluginInitContext;
use Symfony\Component\Filesystem\Path;

use function array_filter;
use function array_merge;
use function array_sum;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function explode;
use function file_exists;
use function file_get_contents;
use function glob;
use function htmlspecialchars;
use function implode;
use function is_a;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function json_decode;
use function ksort;
use function ltrim;
use function max;
use function min;
use function preg_match;
use function preg_replace;
use function realpath;
use function sort;
use function str_replace;
use function strtolower;
use function strtr;

use const DIRECTORY_SEPARATOR;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;
use const GLOB_NOSORT;
use const JSON_THROW_ON_ERROR;

/** @internal */
final class Creator
{
    private const TEMPLATE = '<?xml version="1.0"?>
<psalm
    errorLevel="1"
    resolveFromConfigFile="true"
    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xmlns="https://getpsalm.org/schema/config"
    xsi:schemaLocation="https://getpsalm.org/schema/config vendor/vimeo/psalm/config.xsd"
    findUnusedBaselineEntry="true"
    findUnusedCode="true"
>
    <projectFiles>
        <directory name="src" />
        <ignoreFiles>
            <directory name="vendor" />
        </ignoreFiles>
    </projectFiles>
</psalm>
';

    /**
     * Enables the plugins of the libraries that composer.json requires, and nothing else
     */
    private const PLUGIN_PROBE = '<?xml version="1.0"?>
<psalm resolveFromConfigFile="true" xmlns="https://getpsalm.org/schema/config">
    <projectFiles><directory name="." /></projectFiles>
</psalm>
';

    /**
     * Asks the plugins of the project what they add to its new config
     *
     * @param list<ClassLoader> $autoloaders
     * @throws ConfigException
     */
    public static function getPluginInitConfig(
        string $current_dir,
        ?string $suggested_dir,
        array $autoloaders,
    ): PluginInitConfig {
        $config = Config::loadFromXML($current_dir, self::PLUGIN_PROBE);
        $config->setComposerClassLoader($autoloaders);

        return $config->getPluginInitConfig(new PluginInitContext($current_dir, $suggested_dir));
    }

    /**
     * @return non-empty-string
     */
    public static function getContents(
        string $current_dir,
        ?string $suggested_dir,
        int $level,
        string $vendor_dir,
        PluginInitConfig $init = new PluginInitConfig(),
    ): string {
        $plugin_paths = $suggested_dir === null ? self::getExistingNodes($current_dir, $init->projectFiles) : [];

        try {
            $paths = self::getPaths($current_dir, $suggested_dir);
        } catch (ConfigCreationException $e) {
            if ($plugin_paths === []) {
                throw $e;
            }
            $paths = [];
        }

        if (Path::isAbsolute($vendor_dir) && Path::isBasePath($current_dir, $vendor_dir)) {
            $vendor_dir = Path::makeRelative($vendor_dir, $current_dir);
        }

        // an absolute path left is outside the project, so none of its files is analysed
        $ignored = !Path::isAbsolute($vendor_dir) && is_dir($current_dir . DIRECTORY_SEPARATOR . $vendor_dir)
            ? [self::getNode('directory', $vendor_dir)]
            : [];

        // the source directory of the command line wins over a plugin that ignores it: compared as FileFilter does, by
        // the real path in any case
        $source_path = strtolower((string) realpath($current_dir . DIRECTORY_SEPARATOR . ($suggested_dir ?? '')));
        $plugin_ignored = self::getExistingNodes($current_dir, array_filter(
            $init->ignoreFiles,
            static fn(string $path): bool => $suggested_dir === null || !Path::isBasePath(
                strtolower((string) realpath(Path::makeAbsolute($path, $current_dir))),
                $source_path,
            ),
        ));

        /** @var non-empty-string */
        return strtr(self::TEMPLATE, [
            'errorLevel="1"' => 'errorLevel="' . $level . '"',
            // both are true by default
            'findUnusedCode="true"' => 'findUnusedCode="' . ($init->findUnusedCode === false ? 'false' : 'true') . '"'
                . ($init->ensureOverrideAttribute === false ? "\n    ensureOverrideAttribute=\"false\"" : ''),
            '<directory name="src" />' => implode("\n        ", self::mergeNodes($paths, $plugin_paths)),
            // what a plugin ignores is often generated, so it may not exist in the next checkout
            '<ignoreFiles>' => $plugin_ignored === [] ? '<ignoreFiles>' : '<ignoreFiles allowMissingFiles="true">',
            '<directory name="vendor" />' => implode("\n            ", self::mergeNodes($ignored, $plugin_ignored)),
            '</psalm>' => self::getPluginElements($init) . '</psalm>',
        ]);
    }

    /**
     * The contents that getContents() gave for level 1, with another level
     *
     * @param non-empty-string $contents
     * @return non-empty-string
     * @psalm-pure
     */
    public static function withLevel(string $contents, int $level): string
    {
        // no value can hold this text: its quotes would be escaped
        /** @var non-empty-string */
        return str_replace('errorLevel="1"', 'errorLevel="' . $level . '"', $contents);
    }

    /**
     * @psalm-pure
     */
    private static function getPluginElements(PluginInitConfig $init): string
    {
        $handlers = [];
        foreach ($init->issueLevels as $issue_class => $level) {
            $name = PluginInitConfigs::getHandlerName($issue_class);
            $element = is_a($issue_class, PluginIssue::class, true) ? 'PluginIssue name="' . $name . '"' : $name;
            $handlers[] = '<' . $element . ' errorLevel="' . $level . '" />';
        }

        $functions = [];
        foreach ($init->forbiddenFunctions as $function) {
            $functions[] = '<function name="' . self::escape($function) . '" />';
        }

        $elements = '';
        foreach (['issueHandlers' => $handlers, 'forbiddenFunctions' => $functions] as $name => $nodes) {
            if ($nodes !== []) {
                $elements .= "    <$name>\n        " . implode("\n        ", self::mergeNodes([], $nodes))
                    . "\n    </$name>\n";
            }
        }

        return $elements;
    }

    /**
     * @param list<string> $nodes
     * @param list<string> $plugin_nodes
     * @return list<string> $nodes as they are if no plugin adds to them
     * @psalm-pure
     */
    private static function mergeNodes(array $nodes, array $plugin_nodes): array
    {
        if ($plugin_nodes !== []) {
            $nodes = array_unique([...$nodes, ...$plugin_nodes]);
            sort($nodes);
        }

        return $nodes;
    }

    /**
     * @param array<string> $paths
     * @return list<string>
     */
    private static function getExistingNodes(string $current_dir, array $paths): array
    {
        $nodes = [];
        foreach ($paths as $path) {
            $absolute_path = Path::makeAbsolute($path, $current_dir);
            // on Windows no relative path leads to another drive
            $name = Path::isAbsolute($path) && !Path::isBasePath($current_dir, $absolute_path)
                ? $absolute_path
                : Path::makeRelative($absolute_path, $current_dir);

            if (is_dir($absolute_path)) {
                $nodes[] = self::getNode('directory', $name === '' ? '.' : $name);
            } elseif (is_file($absolute_path)) {
                $nodes[] = self::getNode('file', $name);
            }
        }

        return $nodes;
    }

    /**
     * @param 'directory'|'file' $type
     * @psalm-pure
     */
    private static function getNode(string $type, string $path): string
    {
        return '<' . $type . ' name="' . self::escape($path) . '" />';
    }

    /**
     * @psalm-pure
     */
    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE);
    }

    public static function createBareConfig(string $current_dir, string $vendor_dir): Config
    {
        return Config::loadFromXML($current_dir, self::getContents($current_dir, null, 1, $vendor_dir));
    }

    /**
     * @param array<IssueData>  $issues
     * @param array<class-string<CodeIssue>, Config::REPORT_*> $issue_levels those the config sets
     * @psalm-mutation-free
     */
    public static function getLevel(array $issues, int $counted_types, array $issue_levels = []): int
    {
        $config_levels = [];
        foreach ($issue_levels as $issue_class => $level) {
            $config_levels[$issue_class::getIssueType()] = $level;
        }

        if ($counted_types === 0) {
            $counted_types = 1;
        }

        $issues_at_level = [];

        foreach ($issues as $issue) {
            $issue_type = $issue->type;
            $issue_level = $issue->error_level;

            if ($issue_level < 1) {
                continue;
            }

            // the config gives it this severity at every level; from the parent type an issue only takes over info
            if (($config_levels[$issue_type] ?? null) === $issue->severity
                || ($issue->severity === IssueData::SEVERITY_INFO
                    && ($config_levels[Config::getParentIssueType($issue_type) ?? ''] ?? null) === Config::REPORT_INFO)
            ) {
                continue;
            }

            // exclude some directories that are probably ignorable
            if (preg_match('~(?:^|/)(?:vendor|stubs?)/~', str_replace('\\', '/', $issue->file_name))) {
                continue;
            }

            if (!isset($issues_at_level[$issue_level][$issue_type])) {
                $issues_at_level[$issue_level][$issue_type] = 0;
            }

            $issues_at_level[$issue_level][$issue_type] += 100 / $counted_types;
        }

        $max_level = 0;

        foreach ($issues_at_level as $level => $issues) {
            // the order of the issues may change how the sum is rounded
            ksort($issues);

            // ignore any issues where < 0.1% of expressions are affected
            $filtered_issues = array_filter(
                $issues,
                static fn($amount): bool => $amount > 0.1,
            );

            if (array_sum($filtered_issues) > 0.5) {
                $max_level = max($max_level, $level);
            }
        }

        // 8 is the most lenient level, although an issue can have it as its error level
        return min($max_level + 1, 8);
    }

    /**
     * @return non-empty-list<string>
     */
    public static function getPaths(string $current_dir, ?string $suggested_dir): array
    {
        $replacements = [];

        if ($suggested_dir !== null) {
            if (is_dir($current_dir . DIRECTORY_SEPARATOR . $suggested_dir)) {
                $replacements[] = self::getNode('directory', $suggested_dir);
            } else {
                $bad_dir_path = $current_dir . DIRECTORY_SEPARATOR . $suggested_dir;

                throw new ConfigCreationException(
                    'The given path "' . $bad_dir_path . '" does not appear to be a directory',
                );
            }
        } elseif (is_dir($current_dir . DIRECTORY_SEPARATOR . 'src')) {
            $replacements[] = '<directory name="src" />';
        } else {
            $composer_json_location = Composer::getJsonFilePath($current_dir);

            if (!file_exists($composer_json_location)) {
                throw new ConfigCreationException(
                    'Problem during source autodiscovery - could not find composer.json during initialization. '
                    . 'If your project doesn\'t use Composer autoloader you will need to run '
                    . '`psalm --init source_folder`, e.g. `psalm --init library` if your source files '
                    . 'reside in `library` folder',
                );
            }
            try {
                $composer_json_contents = file_get_contents($composer_json_location);
                assert($composer_json_contents !== false);
                $composer_json = json_decode(
                    $composer_json_contents,
                    true,
                    512,
                    JSON_THROW_ON_ERROR,
                );
            } catch (JsonException $e) {
                throw new ConfigCreationException(
                    'Invalid composer.json at ' . $composer_json_location . ': ' . $e->getMessage(),
                    0,
                    $e,
                );
            }
            if (!is_array($composer_json)) {
                throw new ConfigCreationException('Invalid composer.json at ' . $composer_json_location);
            }

            $replacements = self::getPsr4Or0Paths($current_dir, $composer_json);

            if ($replacements === []) {
                throw new ConfigCreationException(
                    'Could not located any PSR-0 or PSR-4-compatible paths in ' . $composer_json_location,
                );
            }
        }

        return $replacements;
    }

    /**
     * @return list<string>
     * @psalm-suppress MixedAssignment
     * @psalm-suppress MixedArgument
     */
    private static function getPsr4Or0Paths(string $current_dir, array $composer_json): array
    {
        $psr_paths = array_merge(
            $composer_json['autoload']['psr-4'] ?? [],
            $composer_json['autoload']['psr-0'] ?? [],
        );

        if ($psr_paths === []) {
            return self::guessPhpFileDirs($current_dir);
        }

        $nodes = [];

        foreach ($psr_paths as $paths) {
            if (!is_array($paths)) {
                $paths = [$paths];
            }

            foreach ($paths as $path) {
                if (!is_string($path)) {
                    continue;
                }

                if ($path === '') {
                    $nodes = [...$nodes, ...self::guessPhpFileDirs($current_dir)];

                    continue;
                }

                $path = (string) preg_replace('@[/\\\]$@', '', $path, 1);

                if (!is_dir(Path::isAbsolute($path) ? $path : $current_dir . DIRECTORY_SEPARATOR . $path)) {
                    continue;
                }

                if ($path !== 'tests') {
                    $nodes[] = self::getNode('directory', $path);
                }
            }
        }

        $nodes = array_unique($nodes);

        sort($nodes);

        return $nodes;
    }

    /**
     * @return list<string>
     */
    private static function guessPhpFileDirs(string $current_dir): array
    {
        $nodes = [];

        /** @var string[] */
        $php_files = [
            ...glob($current_dir . DIRECTORY_SEPARATOR . '*.php', GLOB_NOSORT) ?: [],
            ...glob($current_dir . DIRECTORY_SEPARATOR . '**/*.php', GLOB_NOSORT) ?: [],
            ...glob($current_dir . DIRECTORY_SEPARATOR . '**/**/*.php', GLOB_NOSORT) ?: [],
        ];

        foreach ($php_files as $php_file) {
            $php_file = str_replace($current_dir . DIRECTORY_SEPARATOR, '', $php_file);

            // on Windows, glob() keeps the "/" of the pattern after the directory's "\"
            $parts = explode('/', ltrim(str_replace(DIRECTORY_SEPARATOR, '/', $php_file), '/'));

            if ($parts[0] === 'vendor' || $parts[0] === 'tests') {
                continue;
            }

            if (count($parts) === 1) {
                $nodes[] = self::getNode('file', $php_file);
            } else {
                $nodes[] = self::getNode('directory', $parts[0]);
            }
        }

        return array_values(array_unique($nodes));
    }
}
