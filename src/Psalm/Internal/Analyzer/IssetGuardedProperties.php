<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Empty_;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\While_;

use function in_array;
use function is_array;
use function strtolower;

/**
 * The properties of a class that its methods (other than the constructor) only read where an `isset()` of the
 * property holds: `if (isset($this->p)) { $this->p->f(); }`, `isset($this->p) && $this->p->f()`,
 * `isset($this->p) ? $this->p : null`, `$this->p ?? null`, and the same with `!empty()`, with a negated condition or
 * after `if (!isset($this->p)) { return; }`. Such a property may be left uninitialised on purpose.
 *
 * @internal
 */
final class IssetGuardedProperties
{
    /** @var array<string, true> */
    private array $checked = [];

    /** @var array<string, true> */
    private array $read_unguarded = [];

    /**
     * @param array<Node\Stmt> $class_stmts
     * @return array<string, true>
     */
    public static function find(array $class_stmts): array
    {
        $finder = new self();

        foreach ($class_stmts as $stmt) {
            $finder->walk($stmt, []);
        }

        $guarded = [];

        foreach ($finder->checked as $property => $_) {
            if (!isset($finder->read_unguarded[$property])) {
                $guarded[$property] = true;
            }
        }

        return $guarded;
    }

    /**
     * @param array<string, true> $guarded the properties an `isset()` holds for here
     */
    private function walk(Node $node, array $guarded): void
    {
        if ($node instanceof ClassMethod && strtolower($node->name->name) === '__construct') {
            return;
        }

        if ($node instanceof Isset_) {
            foreach ($node->vars as $var) {
                $this->walkCheckedOperand($var, $guarded);
            }

            return;
        }

        if ($node instanceof Empty_) {
            $this->walkCheckedOperand($node->expr, $guarded);

            return;
        }

        if ($node instanceof Coalesce) {
            $this->walkCheckedOperand($node->left, $guarded);
            $this->walk($node->right, $guarded);

            return;
        }

        // `$this->p->q ??= 1` fetches `$this->p` to write into it, so it reads it as usual
        if ($node instanceof AssignOp\Coalesce && self::getThisProperty($node->var) !== null) {
            $this->walkCheckedOperand($node->var, $guarded);
            $this->walk($node->expr, $guarded);

            return;
        }

        if ($node instanceof Assign) {
            // writing is no read
            if (self::getThisProperty($node->var) === null) {
                $this->walk($node->var, $guarded);
            }

            $this->walk($node->expr, $guarded);

            return;
        }

        if ($node instanceof BooleanAnd || $node instanceof LogicalAnd) {
            $this->walk($node->left, $guarded);
            $this->walk($node->right, $guarded + self::getIssetProperties($node->left, true));

            return;
        }

        if ($node instanceof BooleanOr || $node instanceof LogicalOr) {
            $this->walk($node->left, $guarded);
            $this->walk($node->right, $guarded + self::getIssetProperties($node->left, false));

            return;
        }

        if ($node instanceof Ternary) {
            $this->walk($node->cond, $guarded);

            if ($node->if !== null) {
                $this->walk($node->if, $guarded + self::getIssetProperties($node->cond, true));
            }

            $this->walk($node->else, $guarded + self::getIssetProperties($node->cond, false));

            return;
        }

        if ($node instanceof If_) {
            foreach ([$node, ...$node->elseifs] as $branch) {
                $this->walk($branch->cond, $guarded);
                $this->walkList($branch->stmts, $guarded + self::getIssetProperties($branch->cond, true));

                // the next branch runs where the condition of this one doesn't hold
                $guarded += self::getIssetProperties($branch->cond, false);
            }

            if ($node->else !== null) {
                $this->walkList($node->else->stmts, $guarded);
            }

            return;
        }

        if ($node instanceof While_) {
            $this->walk($node->cond, $guarded);
            $this->walkList($node->stmts, $guarded + self::getIssetProperties($node->cond, true));

            return;
        }

        $property = self::getThisProperty($node);

        if ($property !== null && !isset($guarded[$property])) {
            $this->read_unguarded[$property] = true;
        }

        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed $child a sub node, a list of them or a scalar */
            $child = $node->{$name};

            if ($child instanceof Node) {
                $this->walk($child, $guarded);
            } elseif (is_array($child)) {
                $this->walkList($child, $guarded);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $nodes
     * @param array<string, true> $guarded
     */
    private function walkList(array $nodes, array $guarded): void
    {
        /** @var mixed $node */
        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }

            $this->walk($node, $guarded);

            // `if (!isset($this->p)) { return; }`: what follows only runs where the condition doesn't hold
            if ($node instanceof If_
                && !in_array(
                    ScopeAnalyzer::ACTION_NONE,
                    ScopeAnalyzer::getControlActions($node->stmts, null, []),
                    true,
                )
            ) {
                $guarded += self::getIssetProperties($node->cond, false);
            }
        }
    }

    /**
     * @param array<string, true> $guarded
     */
    private function walkCheckedOperand(Node $node, array $guarded): void
    {
        $property = self::getThisProperty($node);

        if ($property !== null) {
            $this->checked[$property] = true;
        }

        $this->walkChecked($node, $guarded);
    }

    /**
     * An operand of `isset()`, `empty()` or `??`, or the target of `$this->p ??=`: only the fetches along it
     * (`$this->p`, `$this->p->q`, `$this->p['k']`) are checked, whatever else it is made of (an index, a call) is
     * read as usual
     *
     * @param array<string, true> $guarded
     */
    private function walkChecked(Node $node, array $guarded): void
    {
        if (self::getThisProperty($node) !== null) {
            return;
        }

        if ($node instanceof PropertyFetch || $node instanceof NullsafePropertyFetch) {
            $this->walkChecked($node->var, $guarded);

            if (!$node->name instanceof Identifier) {
                $this->walk($node->name, $guarded);
            }

            return;
        }

        if ($node instanceof ArrayDimFetch) {
            $this->walkChecked($node->var, $guarded);

            if ($node->dim !== null) {
                $this->walk($node->dim, $guarded);
            }

            return;
        }

        $this->walk($node, $guarded);
    }

    /**
     * The properties that are set where the condition is $holds
     *
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getIssetProperties(Node $condition, bool $holds): array
    {
        if ($condition instanceof BooleanNot) {
            return self::getIssetProperties($condition->expr, !$holds);
        }

        if ($condition instanceof BinaryOp
            && ($holds
                ? $condition instanceof BooleanAnd || $condition instanceof LogicalAnd
                : $condition instanceof BooleanOr || $condition instanceof LogicalOr)
        ) {
            return self::getIssetProperties($condition->left, $holds)
                + self::getIssetProperties($condition->right, $holds);
        }

        $checked = match (true) {
            $holds && $condition instanceof Isset_ => $condition->vars,
            !$holds && $condition instanceof Empty_ => [$condition->expr],
            default => [],
        };
        $properties = [];

        foreach ($checked as $var) {
            $property = self::getThisProperty($var);

            if ($property !== null) {
                $properties[$property] = true;
            }
        }

        return $properties;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getThisProperty(Node $node): ?string
    {
        return $node instanceof PropertyFetch
            && $node->var instanceof Variable
            && $node->var->name === 'this'
            && $node->name instanceof Identifier
            ? $node->name->name
            : null;
    }
}
