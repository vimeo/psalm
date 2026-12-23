<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use PhpParser;
use PhpParser\Node\Expr;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Issue\UnusedExpression;
use Psalm\IssueBuffer;
use Psalm\Node\Stmt\VirtualExpression;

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
            $type = $statements_analyzer->node_data->getType($expr->expr);

            return self::hasNoEffect($statements_analyzer, $expr->expr)
                && $type !== null
                && !ArgumentAnalyzer::mayBeObject($type);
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
            $var_type = $statements_analyzer->node_data->getType($expr->var);
            $dim_type = $expr->dim !== null ? $statements_analyzer->node_data->getType($expr->dim) : null;

            // offsetGet() of an ArrayAccess object
            return $expr->dim !== null
                && self::hasNoEffect($statements_analyzer, $expr->var)
                && self::hasNoEffect($statements_analyzer, $expr->dim)
                && $var_type !== null
                && $dim_type !== null
                && !ArgumentAnalyzer::mayBeObject($var_type)
                && !ArgumentAnalyzer::mayBeObject($dim_type);
        }

        if ($expr instanceof Expr\BinaryOp) {
            if ($expr instanceof Expr\BinaryOp\Pipe
                || !self::hasNoEffect($statements_analyzer, $expr->left)
                || !self::hasNoEffect($statements_analyzer, $expr->right)
            ) {
                return false;
            }

            $left_type = $statements_analyzer->node_data->getType($expr->left);
            $right_type = $statements_analyzer->node_data->getType($expr->right);

            // these never convert their operands, the others may convert the objects arrays hold too
            return $expr instanceof Expr\BinaryOp\Identical
                || $expr instanceof Expr\BinaryOp\NotIdentical
                || $expr instanceof Expr\BinaryOp\BooleanAnd
                || $expr instanceof Expr\BinaryOp\BooleanOr
                || $expr instanceof Expr\BinaryOp\LogicalAnd
                || $expr instanceof Expr\BinaryOp\LogicalOr
                || $expr instanceof Expr\BinaryOp\LogicalXor
                || $expr instanceof Expr\BinaryOp\Coalesce
                || ($left_type !== null
                    && $right_type !== null
                    && $left_type->holdsNoObject()
                    && $right_type->holdsNoObject());
        }

        return false;
    }
}
