<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Progress\Phase;
use Psalm\Progress\Progress;

use function class_exists;

/** @internal */
final class Preloader
{
    private static bool $preloaded = false;

    /**
     * Loads the classes before the worker pools fork, so that the workers share them instead of each loading its own
     * copy. Without a pool, it would only load classes the run may never use.
     */
    public static function preload(
        int $threads,
        int $scan_threads,
        ?Progress $progress = null,
        bool $hasJit = false,
    ): void {
        if (self::$preloaded || ($threads <= 1 && $scan_threads <= 1)) {
            return;
        }

        $progress?->startPhase($hasJit ? Phase::JIT_COMPILATION : Phase::PRELOADING);

        foreach (PreloaderList::CLASSES as $class) {
            class_exists($class);
        }

        $progress?->finish();
        self::$preloaded = true;
    }
}
