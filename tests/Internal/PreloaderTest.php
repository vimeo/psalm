<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use LanguageServerProtocol\ClientCapabilities;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Preloader;
use Psalm\Progress\VoidProgress;

use function class_exists;

final class PreloaderTest extends TestCase
{
    // Preloader remembers that it ran, in a static property
    #[RunInSeparateProcess]
    public function testLoadsTheClasses(): void
    {
        $this->assertFalse(class_exists(ClientCapabilities::class, false));

        Preloader::preload(new VoidProgress());

        $this->assertTrue(class_exists(ClientCapabilities::class, false));
    }
}
