<?php

declare(strict_types=1);

namespace Psalm\Internal\Init;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use DOMDocument;
use DOMXPath;
use Psalm\Config;
use Psalm\Config\Creator;
use Psalm\Exception\ConfigCreationException;
use Psalm\Internal\Composer;
use Psalm\Internal\ErrorHandler;
use Psalm\Plugin\InitConfig;
use Psalm\Plugin\PluginInitConfigInterface;
use SimpleXMLElement;
use Throwable;

use function array_keys;
use function file_get_contents;
use function is_array;
use function is_file;
use function json_decode;
use function ltrim;
use function ob_get_clean;
use function ob_start;
use function preg_replace;
use function preg_replace_callback;
use function rtrim;
use function str_replace;
use function strcasecmp;
use function strtolower;
use function uksort;

use const PHP_EOL;

/**
 * The config `psalm --init` creates: the default one, which each plugin can change in turn
 *
 * @internal
 */
final class NewConfig
{
    /**
     * Leaves the config loaded, for the analysis that picks the level
     *
     * @param ?string $source_dir the directory given to `psalm --init`
     * @param ?int $level null if the analysis picks it: the config then has level 1
     * @param list<ClassLoader> $autoloaders
     * @return array{non-empty-string, string} the contents, and what to tell the user about the plugins
     * @throws ConfigCreationException
     */
    public static function create(
        string $current_dir,
        ?string $source_dir,
        ?int $level,
        string $vendor_dir,
        array $autoloaders,
    ): array {
        $no_source = null;
        try {
            $contents = Creator::getContents($current_dir, $source_dir, $level ?? 1, $vendor_dir);
        } catch (ConfigCreationException $no_source) {
            if ($source_dir !== null) {
                throw $no_source;
            }
            // a plugin may know the source
            $contents = Creator::getContents($current_dir, '.', $level ?? 1, $vendor_dir);
            /** @var non-empty-string */
            $contents = str_replace('<directory name="." />', '', $contents);
        }

        try {
            $config = Config::loadFromXML($current_dir, $contents);
        } catch (Throwable $e) {
            if ($no_source !== null || $level === null) {
                throw $no_source ?? $e;
            }

            // the project has a problem that the next run reports: an invalid composer.json, for example
            return [$contents, ''];
        }

        $config->setComposerClassLoader($autoloaders);
        [$contents, $report] = self::pipe($contents, $config, self::findPlugins($config), $source_dir);
        $files = (new SimpleXMLElement($contents))->projectFiles;
        if ($no_source !== null && !isset($files->directory) && !isset($files->file)) {
            throw $report === ''
                ? $no_source
                : new ConfigCreationException($no_source->getMessage() . PHP_EOL . rtrim($report), 0, $no_source);
        }

        Config::loadFromXML($current_dir, $contents);

        return [$contents, $report];
    }

    /**
     * @param non-empty-string $contents
     * @param Config $config the default one, loaded
     * @param array<string, array{class: string, is_enabled: bool, is_required: bool}> $plugins by package
     * @return array{non-empty-string, string} the contents, and what to tell the user
     */
    public static function pipe(string $contents, Config $config, array $plugins, ?string $source_dir): array
    {
        $guard = new ConfigGuard($config, $contents, $source_dir);
        $report = '';
        foreach ($plugins as $package => $plugin_info) {
            $class = $plugin_info['class'];
            $listed = $plugin_info['is_enabled'] ? $contents : self::enable($contents, $class);
            $changed = null;
            $is_loaded = false;
            $result = '';
            // kept for the end: Psalm may restart for the analysis, and then comes here again
            ob_start();
            try {
                $plugin = $config->loadPlugin(null, $class);
                $is_loaded = true;
                if ($plugin instanceof PluginInitConfigInterface) {
                    $changed = self::ask($plugin, $class, $listed, $config->base_dir, $guard);
                }
                if ($changed !== null) {
                    $guard->check($listed, $changed);
                    $result = 'Changed by ' . $package . PHP_EOL;
                }
            } catch (Throwable $e) {
                $changed = null;
                $message = $is_loaded ? $e->getMessage() : ($e->getPrevious() ?? $e)->getMessage();
                $result = ($is_loaded ? 'Not changed by ' : 'Could not load ') . $package . ': '
                    . preg_replace('/[[:cntrl:]\s]+/', ' ', $message) . PHP_EOL;
            }
            $report .= (string) ob_get_clean() . $result;

            // one that is only installed next to Psalm is for this project if it changes something
            $contents = $changed ?? ($plugin_info['is_required'] && $is_loaded ? $listed : $contents);
        }

        return [$contents, $report];
    }

    /**
     * @param non-empty-string $contents
     * @return ?non-empty-string the new contents, or null if the plugin changed nothing
     */
    private static function ask(
        PluginInitConfigInterface $plugin,
        string $class,
        string $contents,
        string $dir,
        ConfigGuard $guard,
    ): ?string {
        $psalmXml = new SimpleXMLElement($contents);
        $before = $psalmXml->asXML();
        ErrorHandler::runProjectCode(
            'the plugin ' . $class . ' was changing the new config',
            static function () use ($plugin, $psalmXml, $dir): void {
                $plugin->configureInit(new InitConfig($psalmXml, $dir));
            },
        );

        $guard->removeOtherPaths($psalmXml);

        return $psalmXml->asXML() === $before ? null : self::format($psalmXml);
    }

    /**
     * @param non-empty-string $contents
     * @return non-empty-string
     */
    private static function enable(string $contents, string $class): string
    {
        $psalmXml = new SimpleXMLElement($contents);
        $plugins = $psalmXml->plugins ?? $psalmXml->addChild('plugins');
        foreach ($plugins->pluginClass ?? [] as $plugin) {
            if (strcasecmp(ltrim((string) $plugin['class'], '\\'), $class) === 0) {
                return $contents; // a plugin before this one listed it
            }
        }
        $plugins?->addChild('pluginClass')?->addAttribute('class', $class);

        return self::format($psalmXml);
    }

    /**
     * As Creator writes it
     *
     * @return non-empty-string
     */
    private static function format(SimpleXMLElement $psalmXml): string
    {
        $document = new DOMDocument();
        $document->preserveWhiteSpace = false;
        $document->formatOutput = true;
        /** @var non-empty-string */
        $xml = (string) $psalmXml->asXML();
        $document->loadXML($xml);
        // a section without elements, but not an option of a plugin, whose value may be a space
        $blank = (new DOMXPath($document))->query(
            '//text()[not(normalize-space()) and not(ancestor::*[local-name()="pluginClass"])]',
        );
        foreach ($blank ?: [] as $text) {
            $text->parentNode?->removeChild($text);
        }
        // names stay readable
        $document->encoding = 'UTF-8';
        // four spaces instead of two, and one before "/>", but not in a comment or CDATA
        $skip = '(?:<!--.*?-->|<!\[CDATA\[.*?\]\]>)(*SKIP)(*FAIL)|';
        $xml = (string) preg_replace(
            ['~' . $skip . '^(?:  )+(?=<)~ms', '~' . $skip . '/>~s'],
            ['$0$0', ' />'],
            (string) $document->saveXML($document->documentElement),
        );

        // each attribute of the root element on a line of its own
        return '<?xml version="1.0"?>' . "\n" . (string) preg_replace_callback(
            '~^[^>]+~',
            static fn(array $match): string => (string) preg_replace('~ (?=[\w:]+=")~', "\n    ", $match[0]) . "\n",
            $xml,
        ) . "\n";
    }

    /**
     * Those Psalm enables itself, those the project requires, and those installed next to Psalm (in tools/psalm, or
     * with a global Psalm), which may not be for this project
     *
     * @return array<string, array{class: string, is_enabled: bool, is_required: bool}> by package
     */
    private static function findPlugins(Config $config): array
    {
        $enabled = [];
        foreach ($config->getPluginClasses() as ['class' => $class]) {
            $enabled[strtolower(ltrim($class, '\\'))] = $class;
        }

        $required = self::getRequirements($config->getProjectRoot());
        $next_to_psalm = [];
        foreach (InstalledVersions::getAllRawData() as $installed) {
            // the phar and a checkout of Psalm have the first-party plugins, which Psalm enables itself
            if ($installed['root']['name'] !== 'vimeo/psalm') {
                $next_to_psalm += self::getRequirements($installed['root']['install_path']);
            }
        }

        $plugins = [];
        foreach ($config->getInstalledPackages() as ['name' => $name, 'plugin_class' => $class]) {
            $key = strtolower(ltrim((string) $class, '\\'));
            $is_required = isset($required[strtolower($name)]);
            if ($class !== null
                && ($is_required || isset($enabled[$key]) || isset($next_to_psalm[strtolower($name)]))
            ) {
                $plugins[$name] = [
                    'class' => ltrim($class, '\\'),
                    'is_enabled' => isset($enabled[$key]),
                    'is_required' => $is_required,
                ];
                unset($enabled[$key]);
            }
        }
        foreach ($enabled as $class) {
            $plugins[$class] = ['class' => $class, 'is_enabled' => true, 'is_required' => false];
        }

        // the order in composer.json decides nothing
        uksort($plugins, strcasecmp(...));

        return $plugins;
    }

    /**
     * @return array<string, true> by the lowercase name of the package
     */
    private static function getRequirements(string $dir): array
    {
        $path = Composer::getJsonFilePath($dir);
        /** @var mixed */
        $composer_json = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $requirements = [];
        foreach (['require', 'require-dev'] as $section) {
            if (is_array($composer_json) && is_array($composer_json[$section] ?? null)) {
                foreach (array_keys($composer_json[$section]) as $name) {
                    $requirements[strtolower((string) $name)] = true;
                }
            }
        }

        return $requirements;
    }
}
