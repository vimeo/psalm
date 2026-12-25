<?php

declare(strict_types=1);

namespace Psalm\Plugin;

use SimpleXMLElement;

/**
 * A plugin that says which files it chooses to read: with the file functions of PHP, with `include`, by loading the
 * classes of the project, or with `Codebase::getFileContents()`. The code that the events and storages of Psalm give it
 * does not count.
 *
 * Psalm keys its caches on the contents of these files and refuses an overlay of one. The answer of an overlay analysis
 * lists every enabled plugin in `plugins_with_unknown_reads` that does not return PluginFileReads::only().
 *
 * @api
 * @psalm-mutable
 */
interface PluginFileReadsInterface extends PluginInterface
{
    /**
     * Called on every start, before every other method of the plugin and before Psalm opens the caches that depend on
     * the answer, possibly more than once in a process. There is no Codebase yet, and the answer cannot depend on what
     * `__invoke()` does. It should name the files, not read them: psalm-mcp asks again before each of its answers.
     */
    public function getFileReads(?SimpleXMLElement $config = null): PluginFileReads;
}
