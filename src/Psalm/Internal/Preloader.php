<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Progress\Progress;

use function class_exists;
use function str_starts_with;

/** @internal */
final class Preloader
{
    private static bool $preloaded = false;

    private static bool $preloaded_parser = false;

    /**
     * Loads the classes before a worker pool forks, so that the workers share them instead of each loading its own
     * copy. Call it only when a pool will fork: otherwise it only loads classes the run may never use.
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

    /**
     * Loads the classes of php-parser before the plugins and the autoloader of the project run: they can register
     * another version of it, as the autoloader of rector/rector does. A run without a worker pool needs only this.
     */
    public static function preloadParser(): void
    {
        if (self::$preloaded || self::$preloaded_parser) {
            return;
        }

        foreach (PreloaderList::CLASSES as $class) {
            if (str_starts_with($class, 'PhpParser\\')) {
                class_exists($class);
            }
        }

        self::$preloaded_parser = true;
    }
}
