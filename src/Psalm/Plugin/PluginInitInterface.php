<?php

declare(strict_types=1);

namespace Psalm\Plugin;

use SimpleXMLElement;

/**
 * A plugin that changes the config file `psalm --init` creates
 *
 * @api
 * @psalm-mutable
 */
interface PluginInitInterface extends PluginInterface
{
    /**
     * Called by `psalm --init` alone, before the plugin is used. Psalm keeps all the changes or, if they break the
     * config or hide a part of the project or security issues, none. Print what the user has to know.
     *
     * @param SimpleXMLElement $psalmXml a copy of the config so far, with the changes of the plugins before this one
     * @param string $projectDir the absolute path of the directory the config is created in
     */
    public function configureInit(SimpleXMLElement $psalmXml, string $projectDir): void;
}
