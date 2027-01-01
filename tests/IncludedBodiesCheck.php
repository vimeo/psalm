<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Closure;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\IncludedBodies;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\IssueBuffer;

use function array_slice;
use function count;

/**
 * Analyses the bodies IncludedBodies doesn't analyse again, and reports those that give an issue or a taint the earlier
 * analyses didn't give
 */
final class IncludedBodiesCheck
{
    /**
     * @param Closure(string): void $report
     */
    public static function install(Codebase $codebase, Closure $report): void
    {
        IncludedBodies::$check = static function (string $body_id, Closure $analyze) use ($codebase, $report): void {
            static $is_checking = false;

            // a function declared in the body being checked: its flows go in the graph of that body
            if ($is_checking) {
                $analyze();

                return;
            }

            $is_checking = true;
            $issues_before = IssueBuffer::getAllIssuesData();
            $graph = $codebase->taint_flow_graph;

            if ($graph !== null) {
                $codebase->taint_flow_graph = new TaintFlowGraph();
            }

            try {
                $analyze();
                $body_graph = $codebase->taint_flow_graph;
            } finally {
                $codebase->taint_flow_graph = $graph;
                $is_checking = false;
            }

            foreach (IssueBuffer::getAllIssuesData() as $file_path => $issues) {
                foreach (array_slice($issues, count($issues_before[$file_path] ?? [])) as $issue) {
                    $report($body_id . ': ' . $issue->type . ' at ' . $file_path . ':' . $issue->line_from
                        . ': ' . $issue->message);
                }
            }

            $unknown = $graph === null ? null : $body_graph?->findUnknownIn($graph);

            if ($unknown !== null) {
                $report($body_id . ': taint graph: ' . $unknown);
            }
        };
    }
}
