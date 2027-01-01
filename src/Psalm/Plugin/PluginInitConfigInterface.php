<?php

declare(strict_types=1);

namespace Psalm\Plugin;

/**
 * A plugin that changes the config file `psalm --init` creates
 *
 * @api
 * @psalm-mutable
 */
interface PluginInitConfigInterface extends PluginInterface
{
    /**
     * Called by `psalm --init` alone, before the plugin is used, and possibly twice. Psalm keeps all the changes or, if
     * they break the config, hide a part of the project or lower a security issue, none.
     */
    public function configureInit(InitConfig $init): void;
}
