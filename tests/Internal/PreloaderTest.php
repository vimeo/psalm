<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Preloader;
use Psalm\Internal\PreloaderList;
use Psalm\Progress\VoidProgress;

use function class_exists;
use function interface_exists;
use function trait_exists;

final class PreloaderTest extends TestCase
{
    // Preloader remembers that it ran, in a static property
    #[RunInSeparateProcess]
    public function testLoadsTheClasses(): void
    {
        // the list is generated, so the test takes the first class of it that is not loaded yet
        $unloaded = null;

        foreach (PreloaderList::CLASSES as $class) {
            if (!self::isLoaded($class)) {
                $unloaded = $class;

                break;
            }
        }

        $this->assertNotNull($unloaded);

        Preloader::preload(new VoidProgress());

        $this->assertTrue(self::isLoaded($unloaded));
    }

    /**
     * @psalm-pure
     */
    private static function isLoaded(string $class): bool
    {
        return class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false);
    }
}
