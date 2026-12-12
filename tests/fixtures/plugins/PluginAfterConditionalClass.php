<?php

declare(strict_types=1);

namespace Psalm\Tests\Fixtures\Plugins;

use Override;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;

use const PHP_VERSION_ID;

if (PHP_VERSION_ID < 8_00_00) {
    final class PluginPolyfill
    {
    }
}

final class PluginAfterConditionalClass implements AfterExpressionAnalysisInterface
{
    #[Override]
    public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
    {
        return null;
    }
}
