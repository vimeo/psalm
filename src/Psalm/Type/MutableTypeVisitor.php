<?php

declare(strict_types=1);

namespace Psalm\Type;

use Psalm\Type\Atomic\TTypeAlias;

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
        if ($node instanceof RecursiveUnion) {
            return $this->traverseRecursive($node);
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
     * @param-out Union $node
     */
    private function traverseRecursive(RecursiveUnion &$node): bool
    {
        $result = true;
        $changed = false;
        $parts = $node->getRecursiveParts();
        foreach ($parts as &$part) {
            // an alias can't hold a template, or anything else to replace: only the types next to it can
            if ($part instanceof TTypeAlias) {
                continue;
            }

            $part_orig = $part;
            $result = $this->traverse($part);
            $changed = $changed || $part_orig !== $part;
            if (!$result) {
                break;
            }
        }
        unset($part);

        if ($changed) {
            $node = $node->setRecursiveParts($parts);
        }

        return $result;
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
