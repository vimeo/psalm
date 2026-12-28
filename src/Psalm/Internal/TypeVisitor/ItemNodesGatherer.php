<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\CodeLocation;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_keys;
use function count;
use function hash;
use function implode;

/**
 * Makes the data flow nodes of the items of an array flow into a single one where there are many: the type of the
 * items has those of every value written, and each write to the array makes a new type
 *
 * @internal
 */
final class ItemNodesGatherer extends MutableTypeVisitor
{
    private const LABEL = 'array items';
    private const MAX_NODES = 16;

    public function __construct(
        private readonly DataFlowGraph $graph,
        private readonly CodeLocation $location,
    ) {
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof Union && self::hasManyNodes($type)) {
            $node = DataFlowNode::getForAssignment(
                self::LABEL . ' ' . hash('xxh128', implode("\n", array_keys($type->parent_nodes))),
                $this->location,
                label: self::LABEL,
            );
            $this->graph->addNode($node);

            foreach ($type->parent_nodes as $parent_node) {
                $this->graph->addPath($parent_node, $node, '=');
            }

            $type = $type->setParentNodes([$node->id => $node]);
        }

        return null;
    }

    /**
     * After `if (...) { $a[] = ...; }`, the items have both the nodes gathered in the block and the one they flow into:
     * the limit doubles with each of these, or every block would make all the nodes flow into another one
     *
     * @psalm-mutation-free
     */
    private static function hasManyNodes(Union $type): bool
    {
        $count = count($type->parent_nodes);
        if ($count <= self::MAX_NODES) {
            return false;
        }

        $limit = self::MAX_NODES;
        foreach ($type->parent_nodes as $node) {
            if ($node->label === self::LABEL) {
                $limit *= 2;
                if ($count <= $limit) {
                    return false;
                }
            }
        }

        return true;
    }
}
