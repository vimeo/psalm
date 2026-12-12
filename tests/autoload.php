<?php

declare(strict_types=1);

use DG\BypassFinals;
use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;

require __DIR__ . '/../vendor/autoload.php';

// Rewriting a file is slow (token_get_all() on each one that loads, the CallMaps included), so only the final
// classes the tests extend or mock are rewritten.
BypassFinals::enable();
BypassFinals::allowPaths(array_map(
    static fn(string $class_path): string => '*/src/Psalm/' . $class_path . '.php',
    [
        'Codebase',
        'Config',
        'Internal/Analyzer/ProjectAnalyzer',
        'Internal/Codebase/Analyzer',
        'Internal/EventDispatcher',
        'Internal/PluginManager/ComposerLock',
        'Internal/PluginManager/ConfigFile',
        'Internal/PluginManager/PluginList',
        'Internal/PluginManager/PluginListFactory',
        'Internal/Provider/FileReferenceCacheProvider',
    ],
));

// Psalm's own CLI runs with the cycle collector off. Its runs inside an analysis walk the big live heap of the codebase
// again and again, so the garbage of a test is collected once, when the test finishes.
gc_disable();
EventFacade::instance()->registerSubscriber(new class implements FinishedSubscriber {
    public function notify(Finished $event): void
    {
        gc_collect_cycles();
    }
});

// Psalm's config reads the paths to check from the command line (see CliUtils::getPathsToCheck()).
// The command line of a ParaTest worker holds ParaTest's own options, with paths to files it hasn't
// written yet: drop them, as the worker has read them already.
if (getenv('PARATEST') !== false && isset($GLOBALS['argv']) && is_array($GLOBALS['argv'])) {
    $GLOBALS['argv'] = array_slice($GLOBALS['argv'], 0, 1);
    $_SERVER['argv'] = $GLOBALS['argv'];
}
