<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Override;
use Psalm\CodeLocation;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\Path;
use Psalm\Internal\Perf;
use Psalm\Type\Union;

use function abs;
use function str_contains;
use function str_starts_with;

/**
 * @internal
 */
final class VariableUseGraph extends DataFlowGraph
{
    /**
     * The ids of the nodes only the taint graph needs: those of the closures (see ClosureAnalyzer) and of what calling
     * them gives (see FunctionCallAnalyzer), and the nodes only they flow into, which aren't variables
     *
     * @var array<string, true>
     */
    private array $taint_only_ids = [];

    /**
     * How many layers of the graph a walk from an assignment goes through. Each assignment is walked from, so
     * following all of a long chain would make the walks of a function quadratic in its length. Past those, the
     * value counts as used and its origins as unknown.
     */
    private const MAX_DEPTH = 200;

    /** @var array<string, array<string, true>> */
    private array $backward_edges = [];

    /** @var array<string, DataFlowNode> */
    private array $nodes = [];

    /** @var array<string, list<CodeLocation>> */
    private array $origin_locations_by_id = [];

    /**
     * @param ?TaintFlowGraph $taint_flow_graph The taint graph built alongside this one, if any: the
     *                                          speculative specializations of its nodes are removed
     *                                          here (see TaintFlowGraph::withoutSpeculativeSpecialization())
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly ?TaintFlowGraph $taint_flow_graph = null,
    ) {
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function addNode(DataFlowNode $node): void
    {
        $node = $this->taint_flow_graph?->withoutSpeculativeSpecialization($node) ?? $node;

        $this->nodes[$node->id] = $node;
    }

    /**
     * $source, a source of the taint graph only (see $taint_only_ids)
     *
     * @psalm-external-mutation-free
     */
    public function addTaintOnlySource(DataFlowNode $source): void
    {
        $source = $this->taint_flow_graph?->withoutSpeculativeSpecialization($source) ?? $source;

        if (!isset($this->backward_edges[$source->id])) {
            $this->taint_only_ids[$source->id] = true;
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function addPath(
        DataFlowNode $from,
        DataFlowNode $to,
        string $path_type,
        int $added_taints = 0,
        int $removed_taints = 0,
        int $position_removed_taints = 0,
        int $restored_taints = 0,
    ): void {
        if ($this->taint_flow_graph) {
            $from = $this->taint_flow_graph->withoutSpeculativeSpecialization($from);
            $to = $this->taint_flow_graph->withoutSpeculativeSpecialization($to);
        }

        $from_id = $from->id;
        $to_id = $to->id;

        if ($from_id === $to_id) {
            return;
        }

        // what only they flow into uses no variable: left out, it doesn't count towards the complexity of the function
        // (see StatementsAnalyzer::checkUnreferencedVars())
        if (isset($this->taint_only_ids[$from_id])) {
            if (!isset($this->backward_edges[$to_id]) && !str_starts_with($to_id, '$')) {
                $this->taint_only_ids[$to_id] = true;
            }

            return;
        }

        unset($this->taint_only_ids[$to_id]);

        $length = 0;

        if ($from->code_location
            && $to->code_location
            && $from->code_location->file_path === $to->code_location->file_path
        ) {
            $to_line = $to->code_location->getRawLineNumber();
            $from_line = $from->code_location->getRawLineNumber();
            $length = abs($to_line - $from_line);
        }

        $this->backward_edges[$to_id][$from_id] = true;
        $this->forward_edges[$from_id][$to_id] = new Path($path_type, $length);
    }

    /**
     * Whether the value assigned at $assignment_node is stored into an element of an array, which may itself be
     * unused: `$array['key'] = $value;`. Removing the assignment would leave that store without its value.
     *
     * @psalm-capabilities read-props
     */
    public function isStoredIntoArrayElement(DataFlowNode $assignment_node): bool
    {
        foreach ($this->forward_edges[$assignment_node->id] ?? [] as $to_id => $path) {
            // the array literal of `$y = [$x]` is a node of its own, the array of `$array[] = $x` a variable
            if (str_starts_with($path->type, 'arrayvalue-assignment') && str_starts_with($to_id, '$')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-capabilities read-props
     */
    public function isVariableUsed(DataFlowNode $assignment_node): bool
    {
        $visited_source_ids = [];

        $sources = [$this->taint_flow_graph?->withoutSpeculativeSpecialization($assignment_node) ?? $assignment_node];

        for ($depth = 0; $sources && $depth < self::MAX_DEPTH; $depth++) {
            $new_child_nodes = [];

            foreach ($sources as $source) {
                $visited_source_ids[$source->id] = true;

                if ($this->getChildNodes(
                    $new_child_nodes,
                    $source,
                    $visited_source_ids,
                )) {
                    return true;
                }
            }

            $sources = $new_child_nodes;
        }

        if ($sources !== []) {
            Perf\Collector::cap('variable_use_graph.depth');
        }

        return $sources !== [];
    }

    /**
     * The location a value of $type comes from, when it comes from a single place other than $location
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function getOriginLocation(Union $type, CodeLocation $location): ?CodeLocation
    {
        $origin_location = null;

        foreach ($type->parent_nodes as $parent_node) {
            foreach ($this->getOriginLocations($parent_node) as $parent_origin_location) {
                if ($origin_location !== null) {
                    return null;
                }

                $origin_location = $parent_origin_location;
            }
        }

        if ($origin_location && $origin_location->getHash() === $location->getHash()) {
            return null;
        }

        return $origin_location;
    }

    /**
     * @return list<CodeLocation>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function getOriginLocations(DataFlowNode $assignment_node): array
    {
        $assignment_node = $this->taint_flow_graph?->withoutSpeculativeSpecialization($assignment_node)
            ?? $assignment_node;

        if (isset($this->origin_locations_by_id[$assignment_node->id])) {
            return $this->origin_locations_by_id[$assignment_node->id];
        }

        $visited_child_ids = [];

        $origin_locations = [];

        $child_nodes = [$assignment_node];

        for ($depth = 0; $child_nodes && $depth < self::MAX_DEPTH; $depth++) {
            $new_parent_nodes = [];

            foreach ($child_nodes as $child_node) {
                $visited_child_ids[$child_node->id] = true;

                $had_parent_nodes = $this->getParentNodes(
                    $new_parent_nodes,
                    $child_node,
                    $visited_child_ids,
                );

                if (!$had_parent_nodes) {
                    if ($child_node->code_location) {
                        $origin_locations[] = $child_node->code_location;
                    }

                    continue;
                }
            }

            $child_nodes = $new_parent_nodes;
        }

        if ($child_nodes !== []) {
            $origin_locations = [];
            Perf\Collector::cap('variable_use_graph.depth');
        }

        $this->origin_locations_by_id[$assignment_node->id] = $origin_locations;

        return $origin_locations;
    }

    /**
     * @param array<string, bool> $visited_source_ids
     * @param array<string, DataFlowNode> $child_nodes
     * @param-out array<string, DataFlowNode> $child_nodes
     * @psalm-capabilities write-refs|read-props
     */
    private function getChildNodes(
        array &$child_nodes,
        DataFlowNode $generated_source,
        array $visited_source_ids,
    ): bool {
        if (!isset($this->forward_edges[$generated_source->id])) {
            return false;
        }

        foreach ($this->forward_edges[$generated_source->id] as $to_id => $path) {
            $path_type = $path->type;

            if ($path_type === 'variable-use'
                || $path_type === 'closure-use'
                || $path_type === 'global-use'
                || $path_type === 'use-inside-instance-property'
                || $path_type === 'use-inside-static-property'
                || $path_type === 'use-inside-call'
                || $path_type === 'use-inside-conditional'
                || $path_type === 'use-inside-isset'
                || $path_type === 'arg'
                || $path_type === 'comparison'
            ) {
                return true;
            }

            if (isset($visited_source_ids[$to_id])) {
                continue;
            }

            if (str_contains($path_type, '-fetch')
                && (self::shouldIgnoreFetch($path_type, 'arraykey', $generated_source->path_types)
                    || self::shouldIgnoreFetch($path_type, 'arrayvalue', $generated_source->path_types)
                    || self::shouldIgnoreFetch($path_type, 'property', $generated_source->path_types))
            ) {
                continue;
            }

            $path_types = $generated_source->path_types;

            // shouldIgnoreFetch() only looks for assignments and fetches in them
            if ($path_type !== '=') {
                $path_types[] = $path_type;
            }

            $new_destination = DataFlowNode::getForVariableUseDestination($to_id, $path_types);

            $child_nodes[$to_id] = $new_destination;
        }

        return false;
    }

    /**
     * @param array<string, bool> $visited_source_ids
     * @param array<string, DataFlowNode> $new_parent_nodes
     * @param-out array<string, DataFlowNode> $new_parent_nodes
     * @psalm-capabilities write-refs|read-props
     */
    private function getParentNodes(
        array &$new_parent_nodes,
        DataFlowNode $destination,
        array $visited_source_ids,
    ): bool {
        if (!isset($this->backward_edges[$destination->id])) {
            return false;
        }

        $had = false;
        foreach ($this->backward_edges[$destination->id] as $from_id => $_) {
            if (isset($visited_source_ids[$from_id])) {
                continue;
            }

            if (isset($this->nodes[$from_id])) {
                $new_parent_nodes[$from_id] = $this->nodes[$from_id];
                $had = true;
            }
        }

        return $had;
    }
}
