<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;

/**
 * Finds whether a function-like body has a `return` with a value and a `return` without one, reachable or not.
 * Closures and classes declared in the body are skipped.
 *
 * @internal
 */
final class ReturnVisitor extends PhpParser\NodeVisitorAbstract
{
    public bool $returns_a_value = false;

    public bool $returns_without_value = false;

    private function __construct()
    {
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     */
    public static function visit(array $stmts): self
    {
        $visitor = new self();

        (new PhpParser\NodeTraverser($visitor))->traverse($stmts);

        return $visitor;
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($node instanceof PhpParser\Node\FunctionLike || $node instanceof PhpParser\Node\Stmt\ClassLike) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Stmt\Return_) {
            if ($node->expr !== null) {
                $this->returns_a_value = true;
            } else {
                $this->returns_without_value = true;
            }
        }

        return null;
    }
}
