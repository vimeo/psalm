<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use LanguageServerProtocol\ClientInfo;
use Override;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Preloader;
use Psalm\Progress\LongProgress;

use function class_exists;

final class PreloaderTest extends TestCase
{
    // Preloader remembers that it ran, in a static property
    #[RunInSeparateProcess]
    public function testLoadsTheClassesOnce(): void
    {
        $progress = new class extends LongProgress {
            public string $output = '';

            #[Override]
            public function debug(string $message): void
            {
                $this->output .= $message;
            }
        };
        $this->assertFalse(class_exists(ClientInfo::class, false));

        Preloader::preload($progress);
        Preloader::preload($progress);

        $this->assertTrue(class_exists(ClientInfo::class, false));
        $this->assertSame("Preloading classes for the workers\n", $progress->output);
    }
}
