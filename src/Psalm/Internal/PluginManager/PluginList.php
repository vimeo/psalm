<?php

declare(strict_types=1);

namespace Psalm\Internal\PluginManager;

use InvalidArgumentException;
use RuntimeException;

use function array_any;
use function array_filter;
use function array_find;
use function array_flip;
use function array_keys;
use function array_search;
use function str_contains;

use const ARRAY_FILTER_USE_KEY;

/**
 * @internal
 */
final class PluginList
{
    /** @var ?array<string,string> [pluginClass => packageName] */
    private ?array $all_plugins = null;

    /** @var ?array<string,?string> [pluginClass => ?packageName] */
    private ?array $enabled_plugins = null;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly ?ConfigFile $config_file,
        private readonly ComposerLock $composer_lock,
    ) {
    }

    /**
     * @return array<string,?string> [pluginClass => ?packageName, ...]
     */
    public function getEnabled(): array
    {
        if ($this->enabled_plugins === null) {
            $this->enabled_plugins = [];
            if ($this->config_file) {
                foreach ($this->config_file->getConfig()->getPluginClasses() as $plugin_entry) {
                    $plugin_class = $plugin_entry['class'];
                    $this->enabled_plugins[$plugin_class] = $this->findPluginPackage($plugin_class);
                }
            }
        }

        return $this->enabled_plugins;
    }

    /**
     * @return array<string,string> [pluginClass => packageName]
     */
    public function getAvailable(): array
    {
        return array_filter(
            $this->getAll(),
            fn(string $class): bool => !$this->isEnabled($class),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @return array<string,string> [pluginClass => packageName]
     */
    public function getAll(): array
    {
        if (null === $this->all_plugins) {
            $this->all_plugins = array_flip($this->composer_lock->getPlugins());
        }

        return $this->all_plugins;
    }

    public function resolvePluginClass(string $class_or_package): string
    {
        if (!str_contains($class_or_package, '/')) {
            return $class_or_package; // must be a class then
        }

        // pluginClass => ?pluginPackage
        $plugin_classes = $this->getAll();

        $class = array_search($class_or_package, $plugin_classes, true);

        if (false === $class) {
            throw new InvalidArgumentException('Unknown plugin: ' . $class_or_package);
        }

        return $class;
    }

    public function findPluginPackage(string $class): ?string
    {
        return array_find(
            $this->getAll(),
            static fn(string $_, string $plugin_class): bool => ConfigFile::isSameClass($plugin_class, $class),
        );
    }

    public function isEnabled(string $class): bool
    {
        return array_any(
            array_keys($this->getEnabled()),
            static fn(string $enabled_class): bool => ConfigFile::isSameClass($enabled_class, $class),
        );
    }

    public function enable(string $class): void
    {
        if (!$this->config_file) {
            throw new RuntimeException('Cannot find Psalm config');
        }

        $this->config_file->addPlugin($class);
        $this->enabled_plugins = null;
    }

    /**
     * Removes the plugin from the config file
     *
     * @return bool whether the plugin is still enabled: by loadLibraryPlugins, or by a file the config includes
     */
    public function disable(string $class): bool
    {
        if (!$this->config_file) {
            throw new RuntimeException('Cannot find Psalm config');
        }

        $this->config_file->removePlugin($class);
        $this->enabled_plugins = null;

        return $this->isEnabled($class);
    }
}
