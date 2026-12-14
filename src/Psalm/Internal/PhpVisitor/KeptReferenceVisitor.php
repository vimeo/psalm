<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;

use function count;
use function is_string;

/**
 * Finds whether a function-like body may store the reference of a by-reference parameter out of its local variables
 * (`$this->foo = &$foo`), or return something that holds it. What the functions it calls do with it is not known.
 *
 * @internal
 */
final class KeptReferenceVisitor extends PhpParser\NodeVisitorAbstract
{
    private bool $is_kept = false;

    /**
     * The variables bound to the same reference as the parameter (`$alias = &$foo`)
     *
     * @var array<string, true>
     */
    private array $aliases = [];

    /**
     * The local variables whose value holds the reference (`$items = [&$foo]`)
     *
     * @var array<string, true>
     */
    private array $holders = [];

    /**
     * The variables whose value outlives the call: globals, statics, other by-reference parameters and references to
     * a property
     *
     * @var array<string, true>
     */
    private array $outer_variables = ['GLOBALS' => true, 'this' => true];

    private int $closure_depth = 0;

    private function __construct()
    {
    }

    public static function mayKeepReference(PhpParser\Node\FunctionLike $stmt, PhpParser\Node\Param $param): bool
    {
        if (!$param->byRef || !$param->var instanceof Variable || !is_string($param->var->name)) {
            return false;
        }

        // a promoted property is a reference to the variable
        if ($param->flags !== 0) {
            return true;
        }

        $visitor = new self();

        if ($param->variadic) {
            $visitor->holders[$param->var->name] = true;
        } else {
            $visitor->aliases[$param->var->name] = true;
        }

        $outer_variables = $stmt instanceof Expr\Closure ? [...$stmt->params, ...$stmt->uses] : $stmt->getParams();

        foreach ($outer_variables as $outer_variable) {
            if ($outer_variable !== $param
                && $outer_variable->byRef
                && $outer_variable->var instanceof Variable
                && is_string($outer_variable->var->name)
            ) {
                $visitor->outer_variables[$outer_variable->var->name] = true;
            }
        }

        $traverser = new PhpParser\NodeTraverser();
        $traverser->addVisitor($visitor);

        // a loop may use a variable before the statement that binds it
        do {
            $known_count = $visitor->countKnownVariables();
            $traverser->traverse($stmt->getStmts() ?? []);
        } while (!$visitor->is_kept && $visitor->countKnownVariables() > $known_count);

        return $visitor->is_kept;
    }

    /**
     * @psalm-mutation-free
     */
    private function countKnownVariables(): int
    {
        return count($this->aliases) + count($this->holders) + count($this->outer_variables);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($node instanceof Expr\Closure) {
            ++$this->closure_depth;
        }

        if ($node instanceof PhpParser\Node\Stmt\ClassLike
            || ($node instanceof PhpParser\Node\FunctionLike
                && !($node instanceof Expr\Closure && $this->holdsReference($node)))
        ) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Stmt\Global_) {
            foreach ($node->vars as $var) {
                if ($var instanceof Variable && is_string($var->name)) {
                    $this->outer_variables[$var->name] = true;
                }
            }
        } elseif ($node instanceof PhpParser\Node\StaticVar) {
            if (is_string($node->var->name)) {
                $this->outer_variables[$node->var->name] = true;
            }
        } elseif ($node instanceof Expr\AssignRef) {
            if ($this->isAlias($node->expr)) {
                // binds the variable only, even a global or static one
                if ($node->var instanceof Variable) {
                    if (is_string($node->var->name)) {
                        $this->aliases[$node->var->name] = true;
                    }
                } else {
                    $this->storeIn($node->var);
                }
            } elseif ($this->holdsReference($node->expr)) {
                $this->storeIn($node->var);
            } elseif ($node->var instanceof Variable) {
                $this->bindTo($node->var, $node->expr);
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Foreach_) {
            if ($node->byRef && $node->valueVar instanceof Variable) {
                $this->bindTo($node->valueVar, $node->expr);
            }
        } elseif ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp\Coalesce) {
            if ($this->holdsReference($node->expr)) {
                $this->storeIn($node->var);
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Return_) {
            $this->is_kept = $this->closure_depth === 0
                && $node->expr !== null
                && $this->holdsReference($node->expr);
        } elseif ($node instanceof Expr\Yield_ || $node instanceof Expr\YieldFrom) {
            // the generator holds its parameters until it ends
            $this->is_kept = $this->closure_depth === 0;
        }

        return $this->is_kept ? self::STOP_TRAVERSAL : null;
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function leaveNode(PhpParser\Node $node): ?int
    {
        if ($node instanceof Expr\Closure) {
            --$this->closure_depth;
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function storeIn(Expr $target): void
    {
        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            return;
        }

        $local_variable = $this->getLocalVariable($target);

        if ($local_variable !== null) {
            $this->holders[$local_variable] = true;
        } else {
            $this->is_kept = true;
        }
    }

    /**
     * What is written to a variable bound by reference to a property is written to the property
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function bindTo(Variable $variable, Expr $referenced): void
    {
        if (is_string($variable->name) && $this->getLocalVariable($referenced) === null) {
            $this->outer_variables[$variable->name] = true;
        }
    }

    /**
     * The local variable $expr is, or is an item of
     *
     * @psalm-mutation-free
     */
    private function getLocalVariable(Expr $expr): ?string
    {
        while ($expr instanceof Expr\ArrayDimFetch) {
            $expr = $expr->var;
        }

        return $expr instanceof Variable && is_string($expr->name) && !isset($this->outer_variables[$expr->name])
            ? $expr->name
            : null;
    }

    /**
     * @psalm-mutation-free
     */
    private function isAlias(Expr $expr): bool
    {
        return $expr instanceof Variable && is_string($expr->name) && isset($this->aliases[$expr->name]);
    }

    /**
     * Whether the value of $expr holds the reference
     *
     * @psalm-mutation-free
     */
    private function holdsReference(Expr $expr): bool
    {
        if ($expr instanceof Variable) {
            return is_string($expr->name) && isset($this->holders[$expr->name]);
        }

        if ($expr instanceof Expr\Ternary) {
            return $this->holdsReference($expr->if ?? $expr->cond) || $this->holdsReference($expr->else);
        }

        if ($expr instanceof Expr\Assign || $expr instanceof Expr\Cast) {
            return $this->holdsReference($expr->expr);
        }

        if ($expr instanceof Expr\BinaryOp\Coalesce) {
            return $this->holdsReference($expr->left) || $this->holdsReference($expr->right);
        }

        if ($expr instanceof Expr\Closure) {
            foreach ($expr->uses as $use) {
                if (($use->byRef && $this->isAlias($use->var)) || $this->holdsReference($use->var)) {
                    return true;
                }
            }
        } elseif ($expr instanceof Expr\Array_) {
            foreach ($expr->items as $item) {
                if (($item->byRef && $this->isAlias($item->value)) || $this->holdsReference($item->value)) {
                    return true;
                }
            }
        } elseif ($expr instanceof Expr\Match_) {
            foreach ($expr->arms as $arm) {
                if ($this->holdsReference($arm->body)) {
                    return true;
                }
            }
        } elseif ($expr instanceof Expr\New_) {
            foreach ($expr->args as $arg) {
                if ($arg instanceof PhpParser\Node\Arg && $this->holdsReference($arg->value)) {
                    return true;
                }
            }
        }

        return false;
    }
}
