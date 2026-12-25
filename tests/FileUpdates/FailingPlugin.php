<?php

declare(strict_types=1);

namespace Psalm\Tests\FileUpdates;

use Override;
use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;
use RuntimeException;

/**
 * Makes the analysis of each file fail until $fails is false
 */
final class FailingPlugin implements AfterFileAnalysisInterface
{
    public static bool $fails = true;

    #[Override]
    public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
    {
        if (self::$fails) {
            throw new RuntimeException('The plugin failed');
        }
    }
}
