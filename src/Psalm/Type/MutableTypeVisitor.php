<?php

declare(strict_types=1);

namespace Psalm\Type;

/**
 * @api
 */
abstract class MutableTypeVisitor
{
    public const STOP_TRAVERSAL = 1;
    public const DONT_TRAVERSE_CHILDREN = 2;

    /**
     * @return self::STOP_TRAVERSAL|self::DONT_TRAVERSE_CHILDREN|null
     */
    abstract protected function enterNode(TypeNode &$type): ?int;

    /**
     * @template T as TypeNode
     * @param T $node
     * @param-out T $node
     * @psalm-suppress ReferenceConstraintViolation the visitors replace nodes by others of their kind
     * @psalm-suppress ArgumentTypeCoercion a node is of its own class
     */
    public function traverse(TypeNode &$node): bool
    {
        // what its aliases name holds nothing to replace
        if ($node instanceof Union && $node->getRecursiveParts() !== null) {
            return Union::visitMutable($this, $node, false);
        }

        $nodeOrig = $node;
        $result = $this->enterNode($node);

        if ($result === self::DONT_TRAVERSE_CHILDREN) {
            return true;
        }

        if ($result === self::STOP_TRAVERSAL) {
            return false;
        }

        return $node::visitMutable($this, $node, $node !== $nodeOrig);
    }

    /**
     * @template T as array<TypeNode>
     * @param T $nodes
     * @param-out T $nodes
     */
    public function traverseArray(array &$nodes): void
    {
        foreach ($nodes as &$node) {
            if ($this->traverse($node) === false) {
                return;
            }
        }
        unset($node);
    }
}
