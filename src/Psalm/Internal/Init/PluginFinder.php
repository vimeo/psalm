<?php

declare(strict_types=1);

namespace Psalm\Internal\Init;

use Composer\InstalledVersions;
use Psalm\Config;
use Psalm\Internal\Composer;

use function array_diff;
use function array_key_exists;
use function array_keys;
use function file_get_contents;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function ltrim;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_split;
use function strcasecmp;
use function strtolower;
use function trim;
use function uksort;

/**
 * The plugins that have a say in the config `psalm --init` creates
 *
 * @internal
 * @psalm-type Plugin = array{class: string, is_enabled: bool, is_required: bool}
 */
final class PluginFinder
{
    private const OTHER_INTERFACES = [
        'PluginEntryPointInterface',
        'PluginFileExtensionsInterface',
        'PluginFileReadsInterface',
        'PluginFixableIssuesInterface',
    ];

    /**
     * Those Psalm enables itself, those the project requires, and those installed next to Psalm (in tools/psalm, or
     * with a global Psalm), which may not be for this project
     *
     * @param Config $config the default config, loaded
     * @return array<string, Plugin> by package
     */
    public static function find(Config $config): array
    {
        $enabled = [];
        foreach ($config->getPluginClasses() as ['class' => $class]) {
            $enabled[strtolower(ltrim($class, '\\'))] = $class;
        }

        $required = self::readRequirements($config->getProjectRoot());
        $next_to_psalm = [];
        foreach (InstalledVersions::getAllRawData() as $installed) {
            // the phar and a checkout of Psalm have the first-party plugins, which Psalm enables itself
            if ($installed['root']['name'] !== 'vimeo/psalm') {
                $next_to_psalm += self::readRequirements($installed['root']['install_path']);
            }
        }

        $plugins = [];
        $without_package = $enabled;
        foreach ($config->getInstalledPackages() as ['name' => $name, 'plugin_class' => $class]) {
            if ($class === null) {
                continue;
            }

            $key = strtolower(ltrim($class, '\\'));
            $is_enabled = array_key_exists($key, $enabled);
            $is_required = array_key_exists(strtolower($name), $required);
            if ($is_enabled || $is_required || array_key_exists(strtolower($name), $next_to_psalm)) {
                $plugins[$name] = ['class' => $class, 'is_enabled' => $is_enabled, 'is_required' => $is_required];
                unset($without_package[$key]);
            }
        }

        foreach ($without_package as $class) {
            $plugins[$class] = ['class' => $class, 'is_enabled' => true, 'is_required' => false];
        }

        // the order in composer.json decides nothing
        uksort($plugins, strcasecmp(...));

        return $plugins;
    }

    /**
     * False only if the class says itself that it implements other interfaces alone: with a parent or an interface that
     * isn't known, it may implement PluginInitInterface. This doesn't run its code.
     */
    public static function mayConfigureInit(Config $config, string $class): bool
    {
        $file = $config->getComposerFilePathForClassLike(ltrim($class, '\\'));
        $name = preg_quote((string) preg_replace('/^.*\\\\/', '', $class), '/');
        $code = is_string($file) ? (string) @file_get_contents($file) : '';
        if (preg_match('/^(?:final )?class ' . $name . ' implements\s+([\w\s,]+)\{/m', $code, $matches) !== 1) {
            return true;
        }

        return array_diff((array) preg_split('/[\s,]+/', trim($matches[1] ?? '')), self::OTHER_INTERFACES) !== [];
    }

    /**
     * @return array<string, true> by the lowercase name of the package
     */
    private static function readRequirements(string $dir): array
    {
        $path = Composer::getJsonFilePath($dir);
        $composer_json = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($composer_json)) {
            return [];
        }

        $requirements = [];
        foreach (['require', 'require-dev'] as $section) {
            if (isset($composer_json[$section]) && is_array($composer_json[$section])) {
                foreach (array_keys($composer_json[$section]) as $name) {
                    $requirements[strtolower((string) $name)] = true;
                }
            }
        }

        return $requirements;
    }
}
