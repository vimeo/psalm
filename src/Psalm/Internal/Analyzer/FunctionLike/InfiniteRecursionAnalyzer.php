<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\FunctionLike;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\FunctionAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Issue\InfiniteRecursion;
use Psalm\IssueBuffer;

use function in_array;
use function is_array;

/**
 * Reports a call of a function or method to itself that runs on every path through it, before it can return
 *
 * @internal
 */
final class InfiniteRecursionAnalyzer
{
    /**
     * @param FunctionLikeAnalyzer<*> $source
     * @param list<Stmt> $stmts
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeAnalyzer $source,
        array $stmts,
        ?string $context_self,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $storage = $source->getFunctionLikeStorage($statements_analyzer);

        if ($storage->has_yield) {
            // a call of a generator only creates it
            return;
        }

        if ($source instanceof MethodAnalyzer) {
            $method_id = $source->getMethodId($context_self);
            $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id;
            $own_id = (string) $declaring_method_id;
            $name = 'Method ' . $codebase->methods->getCasedMethodId($declaring_method_id);
        } elseif ($source instanceof FunctionAnalyzer) {
            $own_id = $source->getFunctionId();
            $name = 'Function ' . (string) $storage->cased_name;
        } else {
            return;
        }

        $call = self::findCall($statements_analyzer, $stmts, $own_id, $context_self);

        if ($call !== null) {
            IssueBuffer::maybeAdd(
                new InfiniteRecursion(
                    $name . '() calls itself on every path through it, so it never returns',
                    new CodeLocation($statements_analyzer, $call),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * @param array<Stmt> $stmts
     */
    private static function findCall(
        StatementsAnalyzer $statements_analyzer,
        array $stmts,
        string $own_id,
        ?string $context_self,
    ): ?Expr {
        foreach ($stmts as $stmt) {
            $call = match (true) {
                $stmt instanceof Stmt\Block
                    => self::findCall($statements_analyzer, $stmt->stmts, $own_id, $context_self),
                $stmt instanceof Stmt\TryCatch
                    => self::findCall($statements_analyzer, $stmt->stmts, $own_id, $context_self)
                        ?? ($stmt->finally !== null && !self::mayStopBeforeFinally($statements_analyzer, $stmt)
                            ? self::findCall($statements_analyzer, $stmt->finally->stmts, $own_id, $context_self)
                            : null),
                default => self::findCallInExprs(
                    $statements_analyzer,
                    self::getEvaluatedExprs($stmt),
                    $own_id,
                    $context_self,
                ),
            };

            if ($call !== null) {
                return $call;
            }

            if (ScopeAnalyzer::getControlActions([$stmt], $statements_analyzer->node_data, [])
                !== [ScopeAnalyzer::ACTION_NONE]
            ) {
                return null;
            }
        }

        return null;
    }

    /**
     * Whether the try or a catch may end without running the finally: by exiting, looping forever or calling code
     * that never returns. A foreach over an array ends: it goes through a copy, unless it takes the items by reference
     */
    private static function mayStopBeforeFinally(StatementsAnalyzer $statements_analyzer, Stmt\TryCatch $stmt): bool
    {
        $stmts = $stmt->stmts;

        foreach ($stmt->catches as $catch) {
            $stmts = [...$stmts, ...$catch->stmts];
        }

        return (new NodeFinder())->findFirst(
            $stmts,
            static fn(Node $node): bool => $node instanceof Expr\Exit_
                || $node instanceof Stmt\While_
                || $node instanceof Stmt\Do_
                || $node instanceof Stmt\For_
                || ($node instanceof Stmt\Foreach_
                    && ($node->byRef
                        || $statements_analyzer->node_data->getType($node->expr)?->isArray() !== true))
                || $node instanceof Stmt\Goto_
                || ($node instanceof Expr\CallLike
                    && $statements_analyzer->node_data->getType($node)?->isNever() === true),
        ) !== null;
    }

    /**
     * The expressions of a statement that run whenever the statement does
     *
     * @return list<Expr>
     * @psalm-capabilities read-props
     */
    private static function getEvaluatedExprs(Stmt $stmt): array
    {
        return match (true) {
            $stmt instanceof Stmt\Expression => [$stmt->expr],
            $stmt instanceof Stmt\Return_ => $stmt->expr !== null ? [$stmt->expr] : [],
            $stmt instanceof Stmt\Echo_ => $stmt->exprs,
            $stmt instanceof Stmt\If_,
            $stmt instanceof Stmt\While_,
            $stmt instanceof Stmt\Switch_ => [$stmt->cond],
            $stmt instanceof Stmt\Foreach_ => [$stmt->expr],
            $stmt instanceof Stmt\For_ => [...$stmt->init, ...$stmt->cond],
            default => [],
        };
    }

    /**
     * @param array<Expr> $exprs
     */
    private static function findCallInExprs(
        StatementsAnalyzer $statements_analyzer,
        array $exprs,
        string $own_id,
        ?string $context_self,
    ): ?Expr {
        foreach ($exprs as $expr) {
            if (self::callsItself($statements_analyzer, $expr, $own_id, $context_self)) {
                return $expr;
            }

            $call = self::findCallInExprs(
                $statements_analyzer,
                self::getEvaluatedSubExprs($expr),
                $own_id,
                $context_self,
            );

            if ($call !== null) {
                return $call;
            }
        }

        return null;
    }

    /**
     * The parts of an expression that run whenever it does: not the branches of a condition, nor a closure body
     *
     * @return list<Expr>
     */
    private static function getEvaluatedSubExprs(Expr $expr): array
    {
        if ($expr instanceof Expr\Ternary
            || $expr instanceof Expr\Match_
        ) {
            return [$expr->cond];
        }

        if ($expr instanceof Expr\BinaryOp\BooleanAnd
            || $expr instanceof Expr\BinaryOp\BooleanOr
            || $expr instanceof Expr\BinaryOp\LogicalAnd
            || $expr instanceof Expr\BinaryOp\LogicalOr
            || $expr instanceof Expr\BinaryOp\Coalesce
        ) {
            return [$expr->left];
        }

        if ($expr instanceof Expr\NullsafeMethodCall
            || $expr instanceof Expr\NullsafePropertyFetch
            || $expr instanceof Expr\AssignOp\Coalesce
        ) {
            return [$expr->var];
        }

        if ($expr instanceof Expr\Closure
            || $expr instanceof Expr\ArrowFunction
            || $expr instanceof Expr\Isset_
        ) {
            return [];
        }

        $sub_exprs = [];

        foreach ($expr->getSubNodeNames() as $name) {
            /** @var mixed $sub_node */
            $sub_node = $expr->$name;

            /** @var mixed $node */
            foreach ($sub_node instanceof Node ? [$sub_node] : (is_array($sub_node) ? $sub_node : []) as $node) {
                if ($node instanceof Expr) {
                    $sub_exprs[] = $node;
                } elseif ($node instanceof Node\Arg || $node instanceof Node\ArrayItem) {
                    $sub_exprs[] = $node->value;

                    if ($node instanceof Node\ArrayItem && $node->key !== null) {
                        $sub_exprs[] = $node->key;
                    }
                }
            }
        }

        return $sub_exprs;
    }

    private static function callsItself(
        StatementsAnalyzer $statements_analyzer,
        Expr $expr,
        string $own_id,
        ?string $context_self,
    ): bool {
        if ($expr instanceof Expr\CallLike && $expr->isFirstClassCallable()) {
            return false;
        }

        if ($expr instanceof Expr\FuncCall) {
            return $expr->name instanceof Node\Name
                && $statements_analyzer->codebase->functions->getCalledFunctionId($expr->name, $statements_analyzer)
                    === $own_id;
        }

        if ($context_self === null) {
            return false;
        }

        if ($expr instanceof Expr\MethodCall) {
            $runs_on_this = $expr->var instanceof Expr\Variable && $expr->var->name === 'this';
        } elseif ($expr instanceof Expr\StaticCall) {
            $runs_on_this = $expr->class instanceof Node\Name
                && in_array($expr->class->toLowerString(), ['self', 'static'], true);
        } else {
            return false;
        }

        if (!$runs_on_this || !$expr->name instanceof Node\Identifier) {
            return false;
        }

        $codebase = $statements_analyzer->codebase;
        $method_id = new MethodIdentifier($context_self, $expr->name->toLowerString());

        return (string) ($codebase->methods->getDeclaringMethodId($method_id) ?? $method_id) === $own_id;
    }
}
