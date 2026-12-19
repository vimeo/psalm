<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Finds the nodes that may write a variable between the creation of a closure that captures it by reference and a
 * call of that closure: those of the scope of the variable that run after the closure is created, and those of the
 * other closures sharing the variable, which may be called at any time.
 *
 * @internal
 */
final class SharedVariableWritesVisitor extends PhpParser\NodeVisitorAbstract
{
    /**
     * @var list<PhpParser\Node>
     */
    private array $writes = [];

    /**
     * How many of the loops and closures sharing the variable the current node is in may run after the closure is
     * created, wherever the node is in them
     */
    private int $repeated_depth = 0;

    /**
     * @psalm-mutation-free
     */
    private function __construct(private readonly string $var_name, private readonly Expr\Closure $closure)
    {
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts the statements of the scope of the variable
     * @return list<PhpParser\Node>
     */
    public static function getWrites(array $stmts, string $var_name, Expr\Closure $closure): array
    {
        $visitor = new self($var_name, $closure);

        $traverser = new PhpParser\NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return $visitor->writes;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($node instanceof Stmt\ClassLike
            || ($node instanceof PhpParser\Node\FunctionLike && !$this->isOtherClosureSharingTheVariable($node))
        ) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($this->isRepeated($node)) {
            ++$this->repeated_depth;
        }

        if (($this->repeated_depth > 0 || $node->getStartFilePos() > $this->closure->getStartFilePos())
            && $this->isWrite($node)
        ) {
            $this->writes[] = $node;
        }

        return null;
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function leaveNode(PhpParser\Node $node): ?int
    {
        if ($this->isRepeated($node)) {
            --$this->repeated_depth;
        }

        return null;
    }

    /**
     * @psalm-mutation-free
     */
    private function isRepeated(PhpParser\Node $node): bool
    {
        if ($node instanceof Stmt\For_
            || $node instanceof Stmt\Foreach_
            || $node instanceof Stmt\While_
            || $node instanceof Stmt\Do_
        ) {
            return $node->getStartFilePos() <= $this->closure->getStartFilePos()
                && $node->getEndFilePos() >= $this->closure->getEndFilePos();
        }

        return $this->isOtherClosureSharingTheVariable($node);
    }

    /**
     * @psalm-mutation-free
     */
    private function isOtherClosureSharingTheVariable(PhpParser\Node $node): bool
    {
        // the body of the closure itself is analysed with what it writes
        if (!$node instanceof Expr\Closure || $node->getStartFilePos() === $this->closure->getStartFilePos()) {
            return false;
        }

        foreach ($node->uses as $use) {
            if ($use->byRef && $this->isVariable($use->var)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    private function isWrite(PhpParser\Node $node): bool
    {
        if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp) {
            return $this->isTarget($node->var);
        }

        if ($node instanceof Expr\AssignRef) {
            return $this->isTarget($node->var) || $this->isVariable($node->expr);
        }

        if ($node instanceof Expr\PreInc
            || $node instanceof Expr\PostInc
            || $node instanceof Expr\PreDec
            || $node instanceof Expr\PostDec
            || $node instanceof Stmt\Catch_
        ) {
            return $this->isVariable($node->var);
        }

        if ($node instanceof Stmt\Foreach_) {
            return $this->isTarget($node->valueVar) || $this->isVariable($node->keyVar);
        }

        // `[&$x]`: what is written to the item is written to the variable
        return $node instanceof PhpParser\Node\ArrayItem && $node->byRef && $this->isVariable($node->value);
    }

    /**
     * Whether an assignment to the expression writes the variable, as a whole or an offset of it
     *
     * @psalm-mutation-free
     */
    private function isTarget(Expr $target): bool
    {
        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null && $this->isTarget($item->value)) {
                    return true;
                }
            }

            return false;
        }

        while ($target instanceof Expr\ArrayDimFetch) {
            $target = $target->var;
        }

        return $this->isVariable($target);
    }

    /**
     * @psalm-mutation-free
     */
    private function isVariable(?Expr $expr): bool
    {
        return $expr instanceof Expr\Variable && $expr->name === $this->var_name;
    }
}
