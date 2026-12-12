<?php

declare(strict_types=1);

namespace Psalm\Tests\Fixtures\Plugins;

use Override;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;

use function class_exists;

use const PHP_VERSION_ID;

require_once __DIR__ . '/ExistingClass.php';

if (PHP_VERSION_ID < 8_00_00) {
    final class PluginPolyfill
    {
    }
}

if (!class_exists(ExistingClass::class)) {
    final class ExistingClass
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
