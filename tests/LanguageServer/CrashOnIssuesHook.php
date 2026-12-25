<?php

declare(strict_types=1);

namespace Psalm\Tests\LanguageServer;

use Override;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;
use RuntimeException;

/**
 * Makes the analysis of a file fail once issues were found in it
 */
final class CrashOnIssuesHook implements AfterFileAnalysisInterface
{
    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
    {
        if (IssueBuffer::getIssuesDataForFile($event->getStatementsSource()->getFilePath()) !== []) {
            throw new RuntimeException('Analysis failed');
        }
    }
}
