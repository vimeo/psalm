<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Closure;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\IncludedBodies;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\Path;
use Psalm\IssueBuffer;
use ReflectionClass;

use function array_diff_key;
use function array_slice;
use function count;
use function is_array;

/**
 * Analyses the bodies IncludedBodies doesn't analyse again, and reports those that give an issue or a taint the earlier
 * analyses didn't give
 */
final class IncludedBodiesCheck
{
    /** What the graph only uses while the function-like is analysed, or that depends on the order of what is added */
    private const UNCHECKED = [
        'paths' => true,
        'removals' => true,
        'output_streams' => true,
        'string_starts' => true,
        'database_statements' => true,
        'url_hosts' => true,
        'taint_validations' => true,
        'taint_validations_of_calls' => true,
        'canonical_paths' => true,
        'empty_arrays' => true,
        'empty_dispatches' => true,
    ];

    /**
     * @param Closure(string): void $report
     */
    public static function install(Codebase $codebase, Closure $report): void
    {
        IncludedBodies::$check = static function (string $body_id, Closure $analyze) use ($codebase, $report): void {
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
            }

            foreach (IssueBuffer::getAllIssuesData() as $file_path => $issues) {
                foreach (array_slice($issues, count($issues_before[$file_path] ?? [])) as $issue) {
                    $report($body_id . ': ' . $issue->type . ' at ' . $file_path . ':' . $issue->line_from
                        . ': ' . $issue->message);
                }
            }

            if ($graph !== null && $body_graph !== null) {
                $known = self::getContents($graph);

                foreach (self::getContents($body_graph) as $name => $contents) {
                    $path = self::findUnknownKey($contents, $known[$name]);

                    if ($path !== null) {
                        $report($body_id . ': taint graph: ' . $name . $path);
                    }
                }
            }
        };
    }

    /**
     * @return array<string, array>
     */
    private static function getContents(TaintFlowGraph $graph): array
    {
        $contents = [];

        foreach ([TaintFlowGraph::class, DataFlowGraph::class] as $class) {
            foreach ((new ReflectionClass($class))->getProperties() as $property) {
                $value = $property->isStatic() ? null : $property->getValue($graph);

                if (is_array($value)) {
                    $contents[$property->getName()] = $value;
                }
            }
        }

        return array_diff_key($contents, self::UNCHECKED);
    }

    private static function findUnknownKey(array $contents, array $known): ?string
    {
        foreach ($contents as $key => $value) {
            if (!isset($known[$key])) {
                return '[' . $key . ']';
            }

            $known_value = $known[$key];

            // a flow takes what any of the paths between two nodes lets through
            if ($value instanceof Path
                && $known_value instanceof Path
                && (($value->added_taints & ~$known_value->added_taints) !== 0
                    || ($known_value->removed_taints & ~$value->removed_taints) !== 0)
            ) {
                return '[' . $key . '] with other taints';
            }

            $path = is_array($value) && is_array($known_value) ? self::findUnknownKey($value, $known_value) : null;

            if ($path !== null) {
                return '[' . $key . ']' . $path;
            }
        }

        return null;
    }
}
