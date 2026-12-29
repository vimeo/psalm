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
use function array_key_exists;
use function array_keys;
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

            if ($graph !== null && $body_graph !== null) {
                $known = self::getContents($graph);

                foreach (self::getContents($body_graph) as $name => $contents) {
                    $unknown = self::findUnknown($contents, $known[$name], $name);

                    if ($unknown !== null) {
                        $report($body_id . ': taint graph: ' . $unknown);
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
                if (!$property->isStatic() && (string) $property->getType() === 'array') {
                    $contents[$property->getName()] = (array) $property->getValue($graph);
                }
            }
        }

        return array_diff_key($contents, self::UNCHECKED);
    }

    /**
     * @psalm-pure
     */
    private static function findUnknown(mixed $contents, mixed $known, string $path): ?string
    {
        // a flow takes what any of the paths between two nodes lets through
        if ($contents instanceof Path
            && $known instanceof Path
            && (($contents->added_taints & ~$known->added_taints) !== 0
                || ($known->removed_taints & ~$contents->removed_taints) !== 0)
        ) {
            return $path . ' with other taints';
        }

        if (!is_array($contents) || !is_array($known)) {
            return null;
        }

        foreach (array_keys($contents) as $key) {
            $key_path = $path . '[' . $key . ']';
            $unknown = array_key_exists($key, $known)
                ? self::findUnknown($contents[$key], $known[$key], $key_path)
                : $key_path;

            if ($unknown !== null) {
                return $unknown;
            }
        }

        return null;
    }
}
