<?php

declare(strict_types=1);

namespace Psalm\Plugin;

/**
 * What `psalm --init` was asked to do (see PluginInitInterface)
 *
 * @api
 * @psalm-immutable
 */
final readonly class PluginInitContext
{
    /**
     * @param string $projectDir the absolute path of the directory the config file is created in
     * @param ?string $sourceDir the source directory given on the command line, relative to $projectDir. Psalm then
     *                           analyses only this directory and ignores PluginInitConfig::$projectFiles.
     */
    public function __construct(
        public string $projectDir,
        public ?string $sourceDir = null,
    ) {
    }
}
