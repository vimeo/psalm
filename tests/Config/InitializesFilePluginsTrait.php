<?php

declare(strict_types=1);

namespace Psalm\Tests\Config;

use Psalm\Internal\Analyzer\ProjectAnalyzer;

/**
 * Psalm deep-scans the file of a `<plugin filename="...">`, then each file its code leads to: over 500 files of Psalm
 * and its dependencies, which takes most of the time of a test. The code under test names none of these classes, so
 * they are not scanned here. The end-to-end tests load file plugins as a user does.
 */
trait InitializesFilePluginsTrait
{
    private static function initializeFilePlugins(ProjectAnalyzer $project_analyzer): void
    {
        $scanner = $project_analyzer->getCodebase()->scanner;
        $queue = $scanner->takeQueue();
        $project_analyzer->getCodebase()->config->initializePlugins($project_analyzer);
        $scanner->takeQueue();
        $scanner->restoreQueue($queue);
    }
}
