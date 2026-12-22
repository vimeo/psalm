<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;

use function in_array;

/**
 * Finds whether a function-like body calls func_get_args() or the like, which makes it take any number of arguments.
 * Closures, functions and classes declared in the body are skipped: they read their own arguments.
 *
 * @internal
 */
final class FuncGetArgsVisitor extends PhpParser\NodeVisitorAbstract
{
    public const FUNCTIONS = ['func_get_arg', 'func_get_args', 'func_num_args'];

    private bool $found = false;

    private function __construct()
    {
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     */
    public static function callsFuncGetArgs(array $stmts): bool
    {
        $visitor = new self();

        $traverser = new PhpParser\NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return $visitor->found;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($node instanceof PhpParser\Node\FunctionLike || $node instanceof PhpParser\Node\Stmt\ClassLike) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Expr\FuncCall
            && $node->name instanceof PhpParser\Node\Name
            && in_array($node->name->toLowerString(), self::FUNCTIONS, true)
        ) {
            $this->found = true;

            return self::STOP_TRAVERSAL;
        }

        return null;
    }
}
