<?php

declare(strict_types=1);

/** Declares the classes of other plugins, which no autoloader finds */
final class LatePluginLoader implements Psalm\Plugin\PluginInterface
{
    public function __construct()
    {
        require_once __DIR__ . '/LatePlugin.php';
        require_once __DIR__ . '/LateInputsPlugin.php';
    }
}
