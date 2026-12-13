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
     * The variables whose value outlives the call: globals, statics and other by-reference parameters
     *
     * @var array<string, true>
     */
    private array $outer_variables = ['GLOBALS' => true, 'this' => true];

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
            $known_count = count($visitor->aliases) + count($visitor->holders);
            $traverser->traverse($stmt->getStmts() ?? []);
        } while (!$visitor->is_kept && count($visitor->aliases) + count($visitor->holders) > $known_count);

        return $visitor->is_kept;
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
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
            }
        } elseif ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp\Coalesce) {
            if ($this->holdsReference($node->expr)) {
                $this->storeIn($node->var);
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Return_) {
            $this->is_kept = $node->expr !== null && $this->holdsReference($node->expr);
        } elseif ($node instanceof Expr\Yield_ || $node instanceof Expr\YieldFrom) {
            // the generator holds its parameters until it ends
            $this->is_kept = true;
        }

        return $this->is_kept ? self::STOP_TRAVERSAL : null;
    }

    private function storeIn(Expr $target): void
    {
        while ($target instanceof Expr\ArrayDimFetch) {
            $target = $target->var;
        }

        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            return;
        }

        if ($target instanceof Variable && is_string($target->name) && !isset($this->outer_variables[$target->name])) {
            $this->holders[$target->name] = true;
        } else {
            $this->is_kept = true;
        }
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
