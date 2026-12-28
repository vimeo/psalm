<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Phar;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\PluginManager\ConfigFile;
use Psalm\Report;

use function extension_loaded;
use function file_get_contents;
use function in_array;
use function is_dir;
use function is_file;
use function preg_match;
use function preg_replace;
use function scandir;
use function str_ends_with;
use function str_replace;
use function trim;

/**
 * Tells how to teach Psalm the WordPress functions, in a WordPress project where nothing does
 *
 * @internal
 */
final class WordPressPluginHint
{
    private const PACKAGE = 'humanmade/psalm-plugin-wordpress';

    private const PLUGIN_CLASS = 'PsalmWordPress\\Plugin';

    /**
     * The text to print after the run, or null if there is nothing to tell
     */
    public static function get(ProjectAnalyzer $project_analyzer): ?string
    {
        $report_options = $project_analyzer->stdout_report_options;

        if (!$report_options
            || !$report_options->show_suggestions
            || !($report_options->agent_output
                || in_array($report_options->format, [Report::TYPE_CONSOLE, Report::TYPE_PHP_STORM], true))
            // psalm/phar conflicts with vimeo/psalm, which the plugin requires
            || (extension_loaded('phar') && Phar::running())
        ) {
            return null;
        }

        $codebase = $project_analyzer->getCodebase();

        foreach ($codebase->config->getPluginClasses() as ['class' => $class]) {
            if (ConfigFile::isSameClass($class, self::PLUGIN_CLASS)) {
                return null;
            }
        }

        // known from <stubs>, a plugin file or --plugin
        if ($codebase->functions->hasStubbedFunction('add_action')) {
            return null;
        }

        $mark = self::findWordPressMark($codebase->config->getProjectRoot());

        // WordPress itself declares the function in its code
        if ($mark === null || $codebase->functions->isDeclaredInCode('add_action', $codebase->scanner)) {
            return null;
        }

        $intro = "\nThis looks like a WordPress project (" . $mark . ").\n"
            . "Psalm doesn't know the WordPress functions. ";

        foreach ($codebase->config->getInstalledPackages() as $package) {
            if ($package['plugin_class'] !== null
                && ConfigFile::isSameClass($package['plugin_class'], self::PLUGIN_CLASS)
            ) {
                return $intro . "Enable the installed plugin that adds them:\n"
                    . '  vendor/bin/psalm-plugin enable ' . $package['name'] . "\n";
            }
        }

        return $intro . "Install and enable the plugin that adds them:\n"
            . '  composer require --dev ' . self::PACKAGE . "\n"
            . '  vendor/bin/psalm-plugin enable ' . self::PACKAGE . "\n";
    }

    /**
     * What makes the directory a WordPress installation, theme or plugin
     */
    private static function findWordPressMark(string $root): ?string
    {
        if (is_dir($root . '/wp-includes')) {
            return 'wp-includes directory';
        }

        if (self::hasHeader($root . '/style.css', 'Theme Name')) {
            return 'style.css has a "Theme Name:" header';
        }

        // a hint must not fail the run: a directory that can't be listed, or a file that can't be read, has no mark
        foreach (@scandir($root) ?: [] as $file) {
            if (str_ends_with($file, '.php') && self::hasHeader($root . '/' . $file, 'Plugin Name')) {
                return $file . ' has a "Plugin Name:" header';
            }
        }

        return null;
    }

    /**
     * Whether the file has the header, read as get_file_data() of WordPress reads it
     */
    private static function hasHeader(string $path, string $header): bool
    {
        if (!is_file($path)) {
            return false;
        }

        $start = str_replace("\r", "\n", (string) @file_get_contents($path, false, null, 0, 8_192));

        preg_match('/^(?:[ \t]*<\?(?:php)?)?[ \t\/*#@]*' . $header . ':(.*)$/mi', $start, $matches);

        return trim((string) preg_replace('/\s*(?:\*\/|\?>).*/', '', $matches[1] ?? '')) !== '';
    }
}
