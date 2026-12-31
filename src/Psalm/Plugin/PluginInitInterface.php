<?php

declare(strict_types=1);

namespace Psalm\Plugin;

/**
 * A plugin that changes the config file `psalm --init` creates
 *
 * @api
 * @psalm-mutable
 */
interface PluginInitInterface extends PluginInterface
{
    /**
     * Only called by `psalm --init`, in a process that all plugins share and that is not the one of the init. Each
     * plugin has 10 seconds. Read the files of the project, but don't boot it: it may be broken. A plugin that finds
     * nothing it knows changes nothing.
     */
    public function configureInit(InitConfig $init): void;
}
