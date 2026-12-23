<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use PhpParser;
use PhpParser\Node\Expr;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Issue\UnusedExpression;
use Psalm\IssueBuffer;
use Psalm\Node\Stmt\VirtualExpression;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNull;

use function is_string;
use function strtolower;

/**
 * Reports a statement made of an expression that has no effect, as `$a + $b;`
 *
 * @internal
 */
final class UnusedExpressionAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Expression $stmt,
        Context $context,
    ): void {
        // `$a && $b;` is analysed as `if ($a) { $b; }`, which isn't the code to report
        if ($stmt instanceof VirtualExpression
            || !$statements_analyzer->codebase->find_unused_variables
            || $context->inside_conditional
            || !self::hasNoEffect($statements_analyzer, $stmt->expr)
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new UnusedExpression(
                'The expression has no effect, its result is not used',
                new CodeLocation($statements_analyzer, $stmt->expr),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Whether evaluating the expression can't call any code, write anything or emit anything: no calls, no
     * assignments, and no operand an operator may convert by calling a magic method of an object
     *
     * @psalm-capabilities read-props
     */
    private static function hasNoEffect(StatementsAnalyzer $statements_analyzer, Expr $expr): bool
    {
        if ($expr instanceof Expr\Variable) {
            return is_string($expr->name);
        }

        if ($expr instanceof PhpParser\Node\Scalar) {
            // an interpolated object is converted by __toString()
            return !$expr instanceof PhpParser\Node\Scalar\InterpolatedString;
        }

        if ($expr instanceof Expr\ConstFetch) {
            return true;
        }

        if ($expr instanceof Expr\ClassConstFetch) {
            // other class constants may load the class
            return $expr->class instanceof PhpParser\Node\Name
                && $expr->name instanceof PhpParser\Node\Identifier
                && strtolower($expr->name->name) === 'class';
        }

        if ($expr instanceof Expr\Array_) {
            foreach ($expr->items as $item) {
                if ($item->unpack
                    || $item->byRef
                    || ($item->key !== null && !self::hasNoEffect($statements_analyzer, $item->key))
                    || !self::hasNoEffect($statements_analyzer, $item->value)
                ) {
                    return false;
                }
            }

            return true;
        }

        if ($expr instanceof Expr\BooleanNot || $expr instanceof Expr\Empty_) {
            return self::hasNoEffect($statements_analyzer, $expr->expr);
        }

        if ($expr instanceof Expr\UnaryMinus
            || $expr instanceof Expr\UnaryPlus
            || $expr instanceof Expr\BitwiseNot
        ) {
            return self::hasNoEffect($statements_analyzer, $expr->expr)
                && self::cannotBeAnObject($statements_analyzer, $expr->expr);
        }

        if ($expr instanceof Expr\Isset_) {
            foreach ($expr->vars as $var) {
                if (!self::hasNoEffect($statements_analyzer, $var)) {
                    return false;
                }
            }

            return true;
        }

        if ($expr instanceof Expr\Instanceof_) {
            return $expr->class instanceof PhpParser\Node\Name
                && self::hasNoEffect($statements_analyzer, $expr->expr);
        }

        if ($expr instanceof Expr\Ternary) {
            return self::hasNoEffect($statements_analyzer, $expr->cond)
                && ($expr->if === null || self::hasNoEffect($statements_analyzer, $expr->if))
                && self::hasNoEffect($statements_analyzer, $expr->else);
        }

        if ($expr instanceof Expr\ArrayDimFetch) {
            // offsetGet() of an ArrayAccess object
            return $expr->dim !== null
                && self::hasNoEffect($statements_analyzer, $expr->var)
                && self::hasNoEffect($statements_analyzer, $expr->dim)
                && self::cannotBeAnObject($statements_analyzer, $expr->var)
                && self::cannotBeAnObject($statements_analyzer, $expr->dim);
        }

        if ($expr instanceof Expr\BinaryOp) {
            if ($expr instanceof Expr\BinaryOp\Pipe
                || !self::hasNoEffect($statements_analyzer, $expr->left)
                || !self::hasNoEffect($statements_analyzer, $expr->right)
            ) {
                return false;
            }

            // these never convert their operands
            return $expr instanceof Expr\BinaryOp\Identical
                || $expr instanceof Expr\BinaryOp\NotIdentical
                || $expr instanceof Expr\BinaryOp\BooleanAnd
                || $expr instanceof Expr\BinaryOp\BooleanOr
                || $expr instanceof Expr\BinaryOp\LogicalAnd
                || $expr instanceof Expr\BinaryOp\LogicalOr
                || $expr instanceof Expr\BinaryOp\LogicalXor
                || $expr instanceof Expr\BinaryOp\Coalesce
                || (self::cannotBeAnObject($statements_analyzer, $expr->left)
                    && self::cannotBeAnObject($statements_analyzer, $expr->right));
        }

        return false;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function cannotBeAnObject(StatementsAnalyzer $statements_analyzer, Expr $expr): bool
    {
        $type = $statements_analyzer->node_data->getType($expr);

        if ($type === null) {
            return false;
        }

        foreach ($type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof Scalar
                && !$atomic instanceof TNull
                && !$atomic instanceof TArray
                && !$atomic instanceof TKeyedArray
            ) {
                return false;
            }
        }

        return true;
    }
}
