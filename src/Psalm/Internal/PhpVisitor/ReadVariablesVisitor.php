<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use PhpParser\Node\Expr;

use function is_string;
use function spl_object_id;
use function strtolower;

/**
 * Collects the variables that a function reads, and those it writes, in its own scope
 *
 * @internal
 */
final class ReadVariablesVisitor extends PhpParser\NodeVisitorAbstract
{
    /** @var array<string, true> */
    public array $read_variables = [];

    /** @var array<string, true> */
    public array $written_variables = [];

    /** Whether `include`, `eval()`, `get_defined_vars()` or `$$name` may read any variable */
    public bool $reads_every_variable = false;

    /**
     * @param array<int, true> $written_nodes by object id
     */
    public function __construct(private array $written_nodes)
    {
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($node instanceof Expr\Closure) {
            foreach ($node->uses as $use) {
                $this->addVariable($use->var);
            }

            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Stmt\Function_
            || $node instanceof PhpParser\Node\Stmt\ClassLike
            // of an arrow function, which reads the variables of this scope
            || $node instanceof PhpParser\Node\Param
        ) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Stmt\Expression) {
            // `$i++;` reads `$i` only to write it
            if ($node->expr instanceof Expr\AssignOp
                || $node->expr instanceof Expr\PreInc
                || $node->expr instanceof Expr\PostInc
                || $node->expr instanceof Expr\PreDec
                || $node->expr instanceof Expr\PostDec
            ) {
                $this->written_nodes[spl_object_id($node->expr->var)] = true;
            }
        } elseif ($node instanceof Expr\Variable) {
            $this->addVariable($node);
        } elseif ($node instanceof Expr\Include_ || $node instanceof Expr\Eval_) {
            $this->reads_every_variable = true;
        } elseif ($node instanceof Expr\FuncCall && $node->name instanceof PhpParser\Node\Name) {
            $function_name = strtolower($node->name->getLast());

            if ($function_name === 'get_defined_vars') {
                $this->reads_every_variable = true;
            } elseif ($function_name === 'compact') {
                foreach ((new PhpParser\NodeFinder())->findInstanceOf(
                    $node->args,
                    PhpParser\Node\Scalar\String_::class,
                ) as $string) {
                    $this->read_variables['$' . $string->value] = true;
                }
            }
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addVariable(Expr\Variable $variable): void
    {
        if (!is_string($variable->name)) {
            $this->reads_every_variable = true;
        } elseif (isset($this->written_nodes[spl_object_id($variable)])) {
            $this->written_variables['$' . $variable->name] = true;
        } else {
            $this->read_variables['$' . $variable->name] = true;
        }
    }
}
