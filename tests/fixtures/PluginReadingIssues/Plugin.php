<?php

declare(strict_types=1);

namespace PluginReadingIssues;

use Override;
use Psalm\Internal\Analyzer\DataFlowNodeData;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Plugin\EventHandler\AfterAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterAnalysisEvent;

final class Plugin implements AfterAnalysisInterface
{
    #[Override]
    public static function afterAnalysis(AfterAnalysisEvent $event): void
    {
        foreach ($event->getIssues() as $file_issues) {
            foreach ($file_issues as $issue) {
                self::printTaintTrace($issue);
            }
        }
    }

    private static function printTaintTrace(IssueData $issue): void
    {
        echo $issue->type, ' ', $issue->file_name, ':', $issue->line_from, "\n";
        foreach ($issue->taint_trace ?? [] as $node) {
            if ($node instanceof DataFlowNodeData) {
                echo '  ', $node->label, ' ', $node->file_name, ':', $node->line_from, "\n";
            }
        }
    }
}
