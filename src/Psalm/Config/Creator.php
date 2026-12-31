<?php

declare(strict_types=1);

namespace Psalm\Config;

use JsonException;
use Psalm\Config;
use Psalm\Exception\ConfigCreationException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Composer;
use SimpleXMLElement;
use Symfony\Component\Filesystem\Path;

use function array_filter;
use function array_map;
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
use function is_array;
use function is_dir;
use function is_string;
use function json_decode;
use function ksort;
use function ltrim;
use function max;
use function min;
use function preg_match;
use function preg_replace;
use function sort;
use function str_replace;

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
     * @return non-empty-string
     */
    public static function getContents(
        string $current_dir,
        ?string $suggested_dir,
        int $level,
        string $vendor_dir,
    ): string {
        $paths = self::getPaths($current_dir, $suggested_dir);

        $template = str_replace(
            '<directory name="src" />',
            implode("\n        ", $paths),
            self::TEMPLATE,
        );

        if (Path::isAbsolute($vendor_dir) && Path::isBasePath($current_dir, $vendor_dir)) {
            $vendor_dir = Path::makeRelative($vendor_dir, $current_dir);
        }

        // an absolute path left is outside the project, so none of its files is analysed
        if (!Path::isAbsolute($vendor_dir) && is_dir($current_dir . DIRECTORY_SEPARATOR . $vendor_dir)) {
            $template = str_replace(
                '<directory name="vendor" />',
                self::getNode('directory', $vendor_dir),
                $template,
            );
        } else {
            $template = str_replace(
                '<directory name="vendor" />',
                '',
                $template,
            );
        }

        /** @var non-empty-string */
        return str_replace(
            'errorLevel="1"',
            'errorLevel="' . $level . '"',
            $template,
        );
    }

    /**
     * @param 'directory'|'file' $type
     * @psalm-pure
     */
    private static function getNode(string $type, string $path): string
    {
        return '<' . $type . ' name="' . htmlspecialchars($path, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE) . '" />';
    }

    public static function createBareConfig(
        string $current_dir,
        ?string $suggested_dir,
        string $vendor_dir,
    ): Config {
        $config_contents = self::getContents($current_dir, $suggested_dir, 1, $vendor_dir);

        return Config::loadFromXML($current_dir, $config_contents);
    }

    /**
     * @param array<IssueData>  $issues
     * @param array<string, true> $handled_types the issues whose level the config sets, so that it is the same at every
     *     errorLevel
     * @psalm-mutation-free
     */
    public static function getLevel(array $issues, int $counted_types, array $handled_types = []): int
    {
        if ($counted_types === 0) {
            $counted_types = 1;
        }

        $issues_at_level = [];

        foreach ($issues as $issue) {
            $issue_type = $issue->type;
            $issue_level = $issue->error_level;

            if ($issue_level < 1 || isset($handled_types[$issue_type])) {
                continue;
            }

            // an issue takes the level of its parent if that is not an error
            if ($issue->severity === IssueData::SEVERITY_INFO
                && isset($handled_types[(string) Config::getParentIssueType($issue_type)])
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
     * The source as the command, the src directory or composer.json name it, without what is guessed from the files
     *
     * @return list<string>
     */
    public static function getDeclaredPaths(string $current_dir, ?string $suggested_dir): array
    {
        try {
            $nodes = self::getPaths($current_dir, $suggested_dir, false);
        } catch (ConfigCreationException) {
            return [];
        }

        return array_map(static fn(string $node): string => (string) (new SimpleXMLElement($node))['name'], $nodes);
    }

    /**
     * @param bool $guesses whether to look for PHP files if composer.json names no directory
     * @return non-empty-list<string>
     */
    public static function getPaths(string $current_dir, ?string $suggested_dir, bool $guesses = true): array
    {
        $replacements = [];

        if ($suggested_dir) {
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

            $replacements = self::getPsr4Or0Paths($current_dir, $composer_json, $guesses);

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
    private static function getPsr4Or0Paths(string $current_dir, array $composer_json, bool $guesses): array
    {
        $psr_paths = array_merge(
            $composer_json['autoload']['psr-4'] ?? [],
            $composer_json['autoload']['psr-0'] ?? [],
        );

        if ($psr_paths === []) {
            return $guesses ? self::guessPhpFileDirs($current_dir) : [];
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
                    $nodes = [...$nodes, ...($guesses ? self::guessPhpFileDirs($current_dir) : [])];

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
