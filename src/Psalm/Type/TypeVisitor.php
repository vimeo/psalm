<?php

declare(strict_types=1);

namespace Psalm\Type;

/**
 * @api
 */
abstract class TypeVisitor
{
    public const STOP_TRAVERSAL = 1;
    public const DONT_TRAVERSE_CHILDREN = 2;

    /**
     * The recursive unions visited during the outermost one
     *
     * @var array<string, true>
     */
    private array $visited_recursive = [];

    /**
     * @psalm-external-mutation-free
     * @return self::STOP_TRAVERSAL|self::DONT_TRAVERSE_CHILDREN|null
     */
    abstract protected function enterNode(TypeNode $type): ?int;

    /** @psalm-external-mutation-free */
    public function traverse(TypeNode $node): bool
    {
        $result = $this->enterNode($node);

        if ($result === self::DONT_TRAVERSE_CHILDREN) {
            return true;
        }

        if ($result === self::STOP_TRAVERSAL) {
            return false;
        }

        if (!$node instanceof Union || $node->getRecursiveParts() === null) {
            return $node->visit($this);
        }

        $id = $node->getId();

        // each recursive union once
        if (isset($this->visited_recursive[$id])) {
            return true;
        }

        $is_outermost = $this->visited_recursive === [];
        $this->visited_recursive[$id] = true;

        foreach ($node->getAtomicTypes() as $type) {
            $result = $this->traverse($type);

            if (!$result) {
                break;
            }
        }

        if ($is_outermost) {
            $this->visited_recursive = [];
        }

        return $result !== false;
    }

    /**
     * @psalm-external-mutation-free
     * @param non-empty-array<TypeNode> $nodes
     */
    public function traverseArray(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($this->traverse($node) === false) {
                return;
            }
        }
    }
}
