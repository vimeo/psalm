<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use LanguageServerProtocol\ClientInfo;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Preloader;
use Psalm\Tests\Progress\EchoProgress;

use function class_exists;
use function ob_end_clean;
use function ob_get_clean;
use function ob_start;

final class PreloaderTest extends TestCase
{
    // Preloader remembers that it ran, in a static property
    #[RunInSeparateProcess]
    public function testPreloadingPrintsASingleLine(): void
    {
        ob_start();
        Preloader::preload(2, 2, new EchoProgress());
        $output = (string) ob_get_clean();

        $this->assertMatchesRegularExpression('/^Preloading took \d+(\.\d+)? seconds\.\n\n$/', $output);
    }

    #[RunInSeparateProcess]
    public function testPreloadsWhenOnlyTheScanForks(): void
    {
        ob_start();
        Preloader::preload(1, 2, new EchoProgress());
        ob_end_clean();

        $this->assertTrue(class_exists(ClientInfo::class, false));
    }

    #[RunInSeparateProcess]
    public function testDoesNotPreloadWithoutWorkers(): void
    {
        ob_start();
        Preloader::preload(1, 1, new EchoProgress());
        $output = (string) ob_get_clean();

        $this->assertSame('', $output);
        $this->assertFalse(class_exists(ClientInfo::class, false));
    }
}
