<?php

declare(strict_types=1);

namespace Psalm\Plugin;

use SimpleXMLElement;

/**
 * Declares the inputs that affect a plugin's cached analysis results.
 *
 * A compatible plugin produces the same result for a file given the same source, Psalm's symbol information
 * and its declared inputs. It must not require every file to be analyzed in the current process, or report
 * project-wide issues based on which files were analyzed. It must enumerate all files it reads outside
 * Psalm's normal analysis, including files that may be missing and appear in a later run.
 *
 * @api
 * @psalm-mutable
 */
interface IncrementalAnalysisPluginInterface extends PluginEntryPointInterface
{
    /**
     * Runs before plugin hooks. Paths are absolute or relative to the project root. Return an opaque fingerprint
     * for any state outside those files, such as effective configuration. Return null to require a full run.
     *
     * @return array{files?: list<string>, fingerprint?: string}|null
     */
    public function getIncrementalAnalysisInputs(?SimpleXMLElement $config): ?array;
}
