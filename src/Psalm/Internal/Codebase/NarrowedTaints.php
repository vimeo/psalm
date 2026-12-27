<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Expr\ArrayDimFetch;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function str_contains;
use function str_ends_with;
use function str_starts_with;

/**
 * The taints a check removed from a value (`preg_match('/^[0-9]+$/D', $a['k'])`), which the nodes of its type hold
 *
 * @internal
 */
final class NarrowedTaints
{
    /**
     * @param array<string, DataFlowNode> $nodes
     * @param int $narrowed_taints what the value can't carry
     * @param int $whole_narrowed_taints what it can't carry while it stays whole (see TaintShadows)
     * @return array<string, DataFlowNode> nodes standing for $nodes, that those taints don't go through
     */
    public static function narrow(
        DataFlowGraph $graph,
        array $nodes,
        int $narrowed_taints,
        int $whole_narrowed_taints,
    ): array {
        $narrowed_nodes = [];

        foreach ($nodes as $node) {
            // a node narrowed away while whole has an id of its own: its path keeps the shadows
            $narrowed_node = $narrowed_taints === TaintKind::ALL
                ? DataFlowNode::getForNarrowingToScalar($node)
                : DataFlowNode::getForNarrowingAway($node, $narrowed_taints | TaintShadows::of($whole_narrowed_taints));

            if ($narrowed_node->id !== $node->id) {
                $graph->addNode($narrowed_node);
                $graph->addPath($node, $narrowed_node, '=', 0, $narrowed_taints, $whole_narrowed_taints);
            }

            $narrowed_nodes[$narrowed_node->id] = $narrowed_node;
        }

        return $narrowed_nodes;
    }

    /**
     * Whether what is read at the key $key of the scope is an item of the array a variable holds, which takes its nodes
     * from the array at each read (see HeldChecks). What was checked of a property or the session isn't kept.
     *
     * @psalm-pure
     */
    public static function isItemOfVariable(string $key): bool
    {
        return str_ends_with($key, ']')
            && !str_contains($key, '->')
            && !str_contains($key, '::')
            && !str_starts_with($key, '$_SESSION[')
            && !str_starts_with($key, '$GLOBALS[');
    }

    /**
     * The taints as Union::$narrowed_taints holds them: those only a whole value can't carry are told by their shadows
     *
     * @psalm-pure
     */
    public static function encode(int $narrowed_taints, int $whole_narrowed_taints): int
    {
        return $narrowed_taints | TaintShadows::of($narrowed_taints | $whole_narrowed_taints);
    }

    /**
     * What is read from an array without the taints checks removed from it since it was written
     *
     * @param int $encoded_taints Union::$narrowed_taints of the type in scope
     * @param Union $array_type the type of what holds the item
     */
    public static function narrowRead(
        StatementsAnalyzer $statements_analyzer,
        Union $read_type,
        int $encoded_taints,
        string $key,
        ArrayDimFetch $read,
        Union $array_type,
    ): Union {
        if ($encoded_taints === 0
            || !HeldChecks::isNoObject($array_type)
            || !HeldChecks::holdAt($read, $key, $statements_analyzer)
            || !$graph = $statements_analyzer->getDataFlowGraphWithSuppressed()
        ) {
            return $read_type;
        }

        return $read_type->setParentNodes(self::narrow(
            $graph,
            $read_type->parent_nodes,
            $encoded_taints === TaintKind::ALL ? TaintKind::ALL : $encoded_taints & ~TaintShadows::ALL,
            TaintShadows::restore($encoded_taints & TaintShadows::ALL)
                & $statements_analyzer->codebase->getInputTaints()
                & ~$encoded_taints,
        ));
    }
}
