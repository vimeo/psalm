<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Progress\Progress;

use function class_exists;

/** @internal */
final class Preloader
{
    private static bool $preloaded = false;

    /**
     * Loads the classes before a worker pool forks, so that the workers share them instead of each loading its own
     * copy. Call it only when a pool is about to fork: otherwise it only loads classes the run may never use.
     */
    public static function preload(Progress $progress): void
    {
        if (self::$preloaded) {
            return;
        }

        $progress->debug("Preloading classes for the workers\n");

        foreach (PreloaderList::CLASSES as $class) {
            class_exists($class);
        }

        self::$preloaded = true;
    }
}
