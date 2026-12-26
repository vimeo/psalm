<?php

declare(strict_types=1);

namespace Psalm\Plugin;

use Psalm\Config;
use Psalm\Issue\CodeIssue;

/**
 * What a plugin wants in the config file `psalm --init` creates (see PluginInitInterface). Name the arguments: later
 * versions of Psalm may add some.
 *
 * A path names a file or a directory, relative to the project directory. It can't contain `*`. Psalm leaves out a path
 * that doesn't exist. A setting that is null, or that two plugins want different values for, keeps Psalm's default.
 *
 * @api
 * @psalm-immutable
 */
final readonly class PluginInitConfig
{
    /**
     * @param list<string> $projectFiles analysed in addition to what Psalm finds itself: src, or else the autoload
     *                                   directories of composer.json
     * @param list<string> $ignoreFiles ignored in addition to the vendor directory
     * @param array<class-string<CodeIssue>, Config::REPORT_*> $issueLevels
     * @param list<string> $forbiddenFunctions
     * @param list<string> $notes lines to print after the config file is created
     */
    public function __construct(
        public array $projectFiles = [],
        public array $ignoreFiles = [],
        public ?bool $findUnusedCode = null,
        public ?bool $ensureOverrideAttribute = null,
        public array $issueLevels = [],
        public array $forbiddenFunctions = [],
        public array $notes = [],
    ) {
    }
}
