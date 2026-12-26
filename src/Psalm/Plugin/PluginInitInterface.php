<?php

declare(strict_types=1);

namespace Psalm\Plugin;

/**
 * A plugin that adds to the config file `psalm --init` creates. Psalm asks the plugins it enables because the project
 * requires their library.
 *
 * @api
 * @psalm-mutable
 */
interface PluginInitInterface extends PluginInterface
{
    /**
     * Only `psalm --init` calls it, before `__invoke()` and possibly more than once. With `--error-level` it never
     * calls `__invoke()`. The project may be broken: read its files, but don't run its code.
     */
    public function getInitConfig(PluginInitContext $context): PluginInitConfig;
}
