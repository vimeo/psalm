<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;

use function in_array;
use function is_string;

/**
 * Tells whether a closure tests or uses a variable it captures by reference, and finds the nodes that may write the
 * variable between the creation of the closure and a call of it: those of the scope of the variable that run after the
 * creation, and those of the other closures sharing the variable, which may be called at any time. A call that is
 * passed the variable is one of them, as it may take it by reference.
 *
 * @internal
 */
final class SharedVariableVisitor extends PhpParser\NodeVisitorAbstract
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
     * How many functions with their own copy of the variable the current node is in: they use it, but don't write it
     */
    private int $copy_depth = 0;

    /**
     * The copy_depth at which a copy was written: it no longer holds the value of the variable
     */
    private ?int $written_copy_depth = null;

    /**
     * Where the operands of `unset()` start: `unset($x['k'])` is no error on null
     *
     * @var list<int>
     */
    private array $unset_starts = [];

    /**
     * Where the variable is first used in a way that is an error on null
     */
    private ?int $first_use = null;

    /**
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly string $var_name,
        private readonly int $closure_start,
        private readonly int $closure_end,
    ) {
    }

    /**
     * Whether the closure, or one in it, tests the variable: what it holds then decides what runs
     */
    public static function isTested(Expr\Closure $closure, string $var_name): bool
    {
        return (new PhpParser\NodeFinder())->findFirst(
            $closure->stmts,
            static function (PhpParser\Node $node) use ($var_name): bool {
                foreach (self::getTestedExpressions($node) as $expr) {
                    // `is_string($x)`, `count($x)`
                    $args = $expr instanceof Expr\CallLike && !$expr->isFirstClassCallable() ? $expr->getArgs() : [];

                    foreach ($args === [] ? [$expr] : $args as $tested) {
                        $tested = $tested instanceof PhpParser\Node\Arg ? $tested->value : $tested;

                        while ($tested instanceof Expr\ArrayDimFetch || $tested instanceof Expr\PropertyFetch) {
                            $tested = $tested->var;
                        }

                        if ($tested instanceof Expr\Variable && $tested->name === $var_name) {
                            return true;
                        }
                    }
                }

                return false;
            },
        ) !== null;
    }

    /**
     * Where the closure, or a function in it, first does with the variable what is an error on null: call it, take a
     * member or an offset of it, iterate over it, clone it. `$x::f()` isn't there, as it is reported the same way when
     * the variable is only possibly null.
     */
    public static function getFirstUse(Expr\Closure $closure, string $var_name): ?int
    {
        return self::visit($closure->stmts, $var_name, $closure)->first_use;
    }

    /**
     * @return array<Expr>
     * @psalm-mutation-free
     */
    private static function getTestedExpressions(PhpParser\Node $node): array
    {
        if ($node instanceof Expr\BinaryOp) {
            return BinaryOpAnalyzer::isComparison($node)
                || $node instanceof Expr\BinaryOp\Coalesce
                || $node instanceof Expr\BinaryOp\BooleanAnd
                || $node instanceof Expr\BinaryOp\BooleanOr
                || $node instanceof Expr\BinaryOp\LogicalAnd
                || $node instanceof Expr\BinaryOp\LogicalOr
                || $node instanceof Expr\BinaryOp\LogicalXor
                    ? [$node->left, $node->right]
                    : [];
        }

        if ($node instanceof Stmt\If_
            || $node instanceof Stmt\ElseIf_
            || $node instanceof Stmt\While_
            || $node instanceof Stmt\Do_
            || $node instanceof Stmt\Switch_
            || $node instanceof Expr\Ternary
            || $node instanceof Expr\Match_
        ) {
            return [$node->cond];
        }

        if ($node instanceof Stmt\For_) {
            return $node->cond;
        }

        if ($node instanceof PhpParser\Node\MatchArm) {
            return $node->conds ?? [];
        }

        if ($node instanceof Stmt\Case_) {
            return $node->cond !== null ? [$node->cond] : [];
        }

        // `assert(is_string($x))`
        if ($node instanceof Expr\FuncCall
            && $node->name instanceof PhpParser\Node\Name
            && $node->name->toLowerString() === 'assert'
            && !$node->isFirstClassCallable()
            && isset($node->getArgs()[0])
        ) {
            return [$node->getArgs()[0]->value];
        }

        if ($node instanceof Expr\BooleanNot || $node instanceof Expr\Instanceof_ || $node instanceof Expr\Empty_) {
            return [$node->expr];
        }

        if ($node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\NullsafePropertyFetch) {
            return [$node->var];
        }

        return $node instanceof Expr\Isset_ ? $node->vars : [];
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts the statements of the scope of the variable
     * @return list<PhpParser\Node>
     */
    public static function getWrites(array $stmts, string $var_name, Expr\Closure $closure): array
    {
        return self::visit($stmts, $var_name, $closure)->writes;
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     */
    private static function visit(array $stmts, string $var_name, Expr\Closure $closure): self
    {
        $visitor = new self($var_name, $closure->getStartFilePos(), $closure->getEndFilePos());

        $traverser = new PhpParser\NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return $visitor;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if ($this->hasCopy($node)) {
            ++$this->copy_depth;
        } elseif ($node instanceof Stmt\ClassLike
            || ($node instanceof PhpParser\Node\FunctionLike && !$this->isOtherClosureSharingTheVariable($node))
        ) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($this->isRepeated($node)) {
            ++$this->repeated_depth;
        }

        if ($node instanceof Stmt\Unset_) {
            foreach ($node->vars as $var) {
                $this->unset_starts[] = $var->getStartFilePos();
            }
        }

        $used = match (true) {
            $node instanceof Expr\FuncCall => $node->name,
            $node instanceof Expr\MethodCall, $node instanceof Expr\PropertyFetch => $node->var,
            $node instanceof Expr\ArrayDimFetch => in_array($node->getStartFilePos(), $this->unset_starts, true)
                ? null
                : $node->var,
            $node instanceof Expr\StaticPropertyFetch => $node->class,
            $node instanceof Stmt\Foreach_, $node instanceof Expr\Clone_ => $node->expr,
            default => null,
        };

        if ($this->written_copy_depth === null
            && $used instanceof Expr\Variable
            && $used->name === $this->var_name
        ) {
            $this->first_use ??= $node->getStartFilePos();
        }

        if ($this->copy_depth > 0) {
            if ($this->isWrite($node)) {
                $this->written_copy_depth ??= $this->copy_depth;
            }
        } elseif ($this->isReferenceTo($node)
            || ($this->isWrite($node) && ($this->repeated_depth > 0 || $this->runsAfterTheClosureIsMade($node)))
        ) {
            $this->writes[] = $node;
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function leaveNode(PhpParser\Node $node): ?int
    {
        if ($this->hasCopy($node)) {
            if ($this->written_copy_depth === $this->copy_depth) {
                $this->written_copy_depth = null;
            }

            --$this->copy_depth;
        }

        if ($this->isRepeated($node)) {
            --$this->repeated_depth;
        }

        return null;
    }

    /**
     * An assignment whose value contains the closure (`$x = run(function () use (&$x) {})`) writes the variable once
     * the closure is made, a catch before its body runs
     *
     * @psalm-capabilities read-props
     */
    private function runsAfterTheClosureIsMade(PhpParser\Node $node): bool
    {
        return ($node instanceof Stmt\Catch_ ? $node->getStartFilePos() : $node->getEndFilePos())
            > $this->closure_start;
    }

    /**
     * @psalm-capabilities read-props
     */
    private function isRepeated(PhpParser\Node $node): bool
    {
        if ($node instanceof Stmt\For_
            || $node instanceof Stmt\Foreach_
            || $node instanceof Stmt\While_
            || $node instanceof Stmt\Do_
        ) {
            return $node->getStartFilePos() <= $this->closure_start && $node->getEndFilePos() >= $this->closure_end;
        }

        return $this->isOtherClosureSharingTheVariable($node);
    }

    /**
     * Whether the node is a function that gets the value of the variable when it is made
     *
     * @psalm-mutation-free
     */
    private function hasCopy(PhpParser\Node $node): bool
    {
        if ($node instanceof Expr\ArrowFunction) {
            foreach ($node->params as $param) {
                if ($this->isVariable($param->var)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof Expr\Closure) {
            foreach ($node->uses as $use) {
                if (!$use->byRef && $this->isVariable($use->var)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @psalm-capabilities read-props
     */
    private function isOtherClosureSharingTheVariable(PhpParser\Node $node): bool
    {
        // the body of the closure itself is analysed with what it writes
        if (!$node instanceof Expr\Closure || $node->getStartFilePos() === $this->closure_start) {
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
     * Whether a node that getWrites() found gives an offset of the variable a value, or a reference to it: the variable
     * is then an array that isn't empty
     *
     * @psalm-capabilities read-props
     */
    public static function writesAnOffset(PhpParser\Node $write, string $var_name): bool
    {
        foreach (self::getTargets($write) as $target) {
            if ($target instanceof Expr\ArrayDimFetch) {
                $root = self::getArray($target);

                if ($root instanceof Expr\Variable && $root->name === $var_name) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a node that getWrites() found only may write the variable: a call that is given it, or what may write any
     * variable (`include`, `$$name = 1`)
     *
     * @psalm-capabilities read-props
     */
    public static function isPossibleWrite(PhpParser\Node $write): bool
    {
        if ($write instanceof Expr\CallLike || ExpressionIdentifier::mayWriteAnyVariable($write)) {
            return true;
        }

        foreach (self::getTargets($write) as $target) {
            $root = $target !== null ? self::getArray($target) : null;

            if ($root instanceof Expr\Variable && !is_string($root->name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<Expr|null>
     * @psalm-capabilities read-props
     */
    private static function getTargets(PhpParser\Node $write): array
    {
        return match (true) {
            $write instanceof Expr\AssignRef => [$write->var, $write->expr],
            ExpressionIdentifier::isVarWrite($write) => [$write->var],
            $write instanceof PhpParser\Node\ArrayItem => [$write->value],
            $write instanceof Stmt\Foreach_ => [$write->valueVar, $write->keyVar],
            default => [],
        };
    }

    /**
     * @psalm-mutation-free
     */
    private function isWrite(PhpParser\Node $node): bool
    {
        // a `$$name` that is only read writes nothing
        if (!$node instanceof Expr\Variable && ExpressionIdentifier::mayWriteAnyVariable($node)) {
            return true;
        }

        // `[&$item] = $x` creates the item
        if ($node instanceof Expr\Assign
            && FormulaGenerator::bindsItemByReference($node->var)
            && $this->isVariableOrOffset($node->expr)
        ) {
            return true;
        }

        if ($node instanceof Expr\Assign
            || $node instanceof Expr\AssignOp
            || $node instanceof Expr\AssignRef
            || $node instanceof Expr\PreInc
            || $node instanceof Expr\PostInc
        ) {
            return $this->isTarget($node->var);
        }

        // decrementing null leaves it null
        if ($node instanceof Expr\PreDec || $node instanceof Expr\PostDec) {
            return $node->var instanceof Expr\ArrayDimFetch && $this->isTarget($node->var);
        }

        if ($node instanceof Stmt\Catch_) {
            return $this->isVariable($node->var);
        }

        if ($node instanceof Stmt\Foreach_) {
            return $this->isTarget($node->valueVar)
                || ($node->keyVar !== null && $this->isTarget($node->keyVar));
        }

        if ($node instanceof Expr\CallLike && !$node->isFirstClassCallable()) {
            foreach ($node->getArgs() as $arg) {
                if ($this->isVariableOrOffset($arg->value)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * `$alias = &$x`, `[&$x]`, `$alias = &$x['k']`: the variable can then be written through something else, whenever
     * it is bound
     *
     * @psalm-mutation-free
     */
    private function isReferenceTo(PhpParser\Node $node): bool
    {
        return ($node instanceof Expr\AssignRef && $this->isVariableOrOffset($node->expr))
            || ($node instanceof PhpParser\Node\ArrayItem
                && $node->byRef
                && $this->isVariableOrOffset($node->value));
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

        return $this->isVariableOrOffset($target);
    }

    /**
     * @psalm-mutation-free
     */
    private function isVariableOrOffset(Expr $expr): bool
    {
        return $this->isVariable(self::getArray($expr));
    }

    /**
     * What an offset, at any depth, is one of
     *
     * @psalm-capabilities read-props
     */
    private static function getArray(Expr $expr): Expr
    {
        while ($expr instanceof Expr\ArrayDimFetch) {
            $expr = $expr->var;
        }

        return $expr;
    }

    /**
     * Whether the expression is the variable, or may be it (`$$name`)
     *
     * @psalm-mutation-free
     */
    private function isVariable(?Expr $expr): bool
    {
        return $expr instanceof Expr\Variable && ($expr->name === $this->var_name || !is_string($expr->name));
    }
}
