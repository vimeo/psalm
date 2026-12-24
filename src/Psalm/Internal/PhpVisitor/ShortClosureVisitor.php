<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use PhpParser\Node\Expr;

use function is_string;

/**
 * Finds the variables of the enclosing scope an arrow function captures: those its expression names, apart from its
 * own parameters and the variables of the closures, arrow functions and classes in it. `$this` is not one of them.
 *
 * @internal
 */
final class ShortClosureVisitor extends PhpParser\NodeVisitorAbstract
{
    /**
     * @var array<string, true>
     */
    private array $used_variables = [];

    /**
     * @psalm-mutation-free
     */
    private function __construct()
    {
    }

    /**
     * @return array<string, true>
     */
    public static function getCapturedVariables(Expr\ArrowFunction $arrow_function): array
    {
        $visitor = new self();

        $traverser = new PhpParser\NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse([$arrow_function->expr]);

        $captured_variables = $visitor->used_variables;
        unset($captured_variables['$this']);

        foreach ($arrow_function->params as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                unset($captured_variables['$' . $param->var->name]);
            }
        }

        return $captured_variables;
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($node instanceof Expr\Variable && is_string($node->name)) {
            $this->used_variables['$' . $node->name] = true;
        } elseif ($node instanceof Expr\Closure) {
            foreach ($node->uses as $use) {
                if (is_string($use->var->name)) {
                    $this->used_variables['$' . $use->var->name] = true;
                }
            }

            return self::DONT_TRAVERSE_CHILDREN;
        } elseif ($node instanceof Expr\ArrowFunction) {
            $this->used_variables += self::getCapturedVariables($node);

            return self::DONT_TRAVERSE_CHILDREN;
        } elseif ($node instanceof PhpParser\Node\Stmt\ClassLike) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        return null;
    }
}
