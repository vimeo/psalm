<?php

declare(strict_types=1);

namespace Psalm\Internal\PluginManager;

use Psalm\Config;
use Psalm\Internal\ConfigEditor;
use RuntimeException;

/**
 * @internal
 */
final class ConfigFile
{
    private string $path;

    public function __construct(
        private readonly string $current_dir,
        ?string $explicit_path,
    ) {
        if ($explicit_path) {
            $this->path = $explicit_path;
        } else {
            $path = Config::locateConfigFile($current_dir);
            if (!$path) {
                throw new RuntimeException('Cannot find Psalm config');
            }
            $this->path = $path;
        }
    }

    public function getConfig(): Config
    {
        return Config::loadFromXMLFile($this->path, $this->current_dir);
    }

    public function removePlugin(string $plugin_class): void
    {
        $editor = ConfigEditor::open($this->path);
        $editor->removePlugin($plugin_class);
        $editor->save();
    }

    public function addPlugin(string $plugin_class): void
    {
        $editor = ConfigEditor::open($this->path);
        $editor->addPlugin($plugin_class);
        $editor->save();
    }
}
