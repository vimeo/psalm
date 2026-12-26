<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\BinaryOp;

use PhpParser;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\IntMask;
use Psalm\Type;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

/**
 * @internal
 */
final class NonComparisonOpAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
        Context $context,
    ): void {
        $stmt_left_type = $statements_analyzer->node_data->getType($stmt->left);
        $stmt_right_type = $statements_analyzer->node_data->getType($stmt->right);

        // a bool whatever the operands are
        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\LogicalXor) {
            $statements_analyzer->node_data->setType($stmt, Type::getBool());

            BinaryOpAnalyzer::addDataFlow(
                $statements_analyzer,
                $stmt,
                $stmt->left,
                $stmt->right,
                'xor',
            );

            return;
        }

        if (!$stmt_left_type || !$stmt_right_type) {
            return;
        }

        if (ArithmeticOpAnalyzer::isBitwiseOperator($stmt)
            && $stmt_left_type->isString(true)
            && $stmt_right_type->isString(true)
        ) {
            $stmt_type = ArithmeticOpAnalyzer::withKindFromDocblock(
                Type::getString(),
                $statements_analyzer->node_data,
                $stmt->left,
                $stmt->right,
                $stmt,
            );

            $statements_analyzer->node_data->setType($stmt, $stmt_type);
            BinaryOpAnalyzer::addDataFlow(
                $statements_analyzer,
                $stmt,
                $stmt->left,
                $stmt->right,
                'nondivop',
            );

            return;
        }

        if (BinaryOpAnalyzer::isArithmetic($stmt) && !$stmt instanceof PhpParser\Node\Expr\BinaryOp\Div) {
            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Pow) {
                ArithmeticOpAnalyzer::checkZeroToNegativePower(
                    $statements_analyzer,
                    $stmt_left_type,
                    $stmt_right_type,
                    $stmt,
                );
            }

            $int_mask_bits = IntMask::getBitwiseOpBits($stmt, $stmt_left_type, $stmt_right_type);

            $result_type = null;

            if ($int_mask_bits === null || !IntMask::isTooCostlyPairwise($stmt_left_type, $stmt_right_type)) {
                ArithmeticOpAnalyzer::analyze(
                    $statements_analyzer,
                    $statements_analyzer->node_data,
                    $stmt->left,
                    $stmt->right,
                    $stmt,
                    $result_type,
                    $context,
                );
            }

            if ($int_mask_bits !== null) {
                // also when the literals are not combined pair by pair, e.g. in loops
                $result_type = ($result_type && $result_type->allIntLiterals()
                    ? $result_type
                    : IntMask::getType($int_mask_bits)
                )->setProperties(['int_mask_bits' => $int_mask_bits]);
            }

            if (!$result_type) {
                // a bitwise, shift or modulo operation gives an int (a string for a bitwise one of two strings)
                // whatever the operands are
                if (ArithmeticOpAnalyzer::isBitwiseOperator($stmt)) {
                    $result_type = new Union(
                        $stmt_left_type->hasString() && $stmt_right_type->hasString()
                            ? [new TInt(), new TString()]
                            : [new TInt()],
                    );
                } elseif (ArithmeticOpAnalyzer::isIntegerOperator($stmt)) {
                    $result_type = new Union([new TInt()]);
                } else {
                    $result_type = new Union([new TInt(), new TFloat()]);
                }
            }

            // such as an array added to another one
            if ($stmt_left_type->isFromTypeVariable() || $stmt_right_type->isFromTypeVariable()) {
                $result_type = $result_type->setFromTypeVariable(true, false);
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Minus) {
                $result_type = self::bindToCountedList($statements_analyzer, $stmt, $result_type, $context);
            }

            $result_type = ArithmeticOpAnalyzer::withKindFromDocblock(
                $result_type,
                $statements_analyzer->node_data,
                $stmt->left,
                $stmt->right,
                $stmt,
            );

            $statements_analyzer->node_data->setType($stmt, $result_type);

            BinaryOpAnalyzer::addDataFlow(
                $statements_analyzer,
                $stmt,
                $stmt->left,
                $stmt->right,
                'nondivop',
            );

            return;
        }

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Div) {
            ArithmeticOpAnalyzer::analyze(
                $statements_analyzer,
                $statements_analyzer->node_data,
                $stmt->left,
                $stmt->right,
                $stmt,
                $result_type,
                $context,
            );

            if (!$result_type) {
                $result_type = new Union([new TInt(), new TFloat()]);
            }

            $result_type = ArithmeticOpAnalyzer::withKindFromDocblock(
                $result_type,
                $statements_analyzer->node_data,
                $stmt->left,
                $stmt->right,
                $stmt,
            );

            $statements_analyzer->node_data->setType($stmt, $result_type);

            BinaryOpAnalyzer::addDataFlow(
                $statements_analyzer,
                $stmt,
                $stmt->left,
                $stmt->right,
                'div',
            );

            return;
        }
    }

    /**
     * `count($list) - 1` is a key of the list when it is not negative: writing under it keeps it a list, also after a
     * check that it is not negative (`$last >= 0`), and when the count was taken into a variable before
     */
    private static function bindToCountedList(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp\Minus $stmt,
        Union $result_type,
        Context $context,
    ): Union {
        $key = $result_type->isSingleAtomic() ? $result_type->getSingleAtomic() : null;

        if (!$key instanceof TIntRange
            || !$stmt->right instanceof PhpParser\Node\Scalar\Int_
            || $stmt->right->value < 1
        ) {
            return $result_type;
        }

        $count_type = $statements_analyzer->node_data->getType($stmt->left);
        $count = $count_type !== null && $count_type->isSingleAtomic() ? $count_type->getSingleAtomic() : null;

        // the count of the list, also through a variable
        if ($count instanceof TIntRange && $count->dependent_list_count !== null) {
            $list_var_id = $count->dependent_list_count;
        } else {
            $counted_array = AssertionFinder::getCountedArray($stmt->left, $statements_analyzer);

            if ($counted_array === null) {
                return $result_type;
            }

            $list_var_id = ExpressionIdentifier::getExtendedVarId(
                $counted_array,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );
            $array_type = $statements_analyzer->node_data->getType($counted_array);

            if ($list_var_id === null
                || $array_type === null
                || !$array_type->isSingleAtomic()
                || !($list = $array_type->getSingleAtomic()) instanceof TKeyedArray
                || !$list->is_list
            ) {
                return $result_type;
            }
        }

        $context->list_key_bound_lists[$list_var_id] = true;

        return $result_type->setTypes([
            new TIntRange($key->min_bound, $key->max_bound, $key->from_docblock, $list_var_id),
        ]);
    }
}
