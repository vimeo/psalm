<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ArithmeticOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Node\Expr\BinaryOp\VirtualMinus;
use Psalm\Node\Expr\BinaryOp\VirtualPlus;
use Psalm\Node\Expr\VirtualAssign;
use Psalm\Node\Scalar\VirtualInt;
use Psalm\Type;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

use function array_filter;
use function array_values;
use function is_numeric;
use function is_string;
use function usort;

/**
 * @internal
 */
final class IncDecExpressionAnalyzer
{
    /** Set on the addition or the subtraction `++` or `--` is analyzed as */
    public const INC_DEC_ATTRIBUTE = 'incDec';

    /**
     * @param PostInc|PostDec|PreInc|PreDec $stmt
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): bool {
        AssignmentAnalyzer::checkGlobalsWrite($statements_analyzer, $stmt->var);

        // PHP evaluates the keys and the object of the incremented item once, in source order
        $operands = self::getOperands($stmt->var);

        $was_inside_assignment = $context->inside_assignment;
        $was_inside_general_use = $context->inside_general_use;
        $context->inside_assignment = true;
        $context->inside_general_use = true;

        foreach ($operands as $operand) {
            if (ExpressionAnalyzer::analyze($statements_analyzer, $operand, $context) === false) {
                $context->inside_assignment = $was_inside_assignment;
                $context->inside_general_use = $was_inside_general_use;

                return false;
            }
        }

        $context->inside_assignment = $was_inside_assignment;
        $context->inside_general_use = $was_inside_general_use;

        $statements_analyzer->node_data->markEvaluated($operands);

        try {
            return self::analyzeAfterTheOperands($statements_analyzer, $stmt, $context);
        } finally {
            $statements_analyzer->node_data->unmarkEvaluated($operands);
        }
    }

    /**
     * @param PostInc|PostDec|PreInc|PreDec $stmt
     */
    private static function analyzeAfterTheOperands(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): bool {
        $was_inside_assignment = $context->inside_assignment;
        $context->inside_assignment = true;

        if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->var, $context) === false) {
            $context->inside_assignment = $was_inside_assignment;

            return false;
        }

        $context->inside_assignment = $was_inside_assignment;

        $stmt_var_type = $statements_analyzer->node_data->getType($stmt->var);

        // the missing item of an array is never, but PHP creates it as null; decrementing null leaves it null
        $is_missing_item = $stmt_var_type?->isNever()
            && ArithmeticOpAnalyzer::isMissingItem(
                $statements_analyzer,
                $statements_analyzer->node_data,
                $stmt->var,
                $context,
            );

        if ($stmt instanceof PostInc || $stmt instanceof PostDec) {
            $statements_analyzer->node_data->setType(
                $stmt,
                $is_missing_item ? Type::getNull() : $stmt_var_type ?? Type::getMixed(),
            );
        }

        if (($stmt instanceof PreDec || $stmt instanceof PostDec)
            && ($is_missing_item || $stmt_var_type?->isNull())
        ) {
            if (!$is_missing_item) {
                ArithmeticOpAnalyzer::reportNullOperand($statements_analyzer, $stmt->var, $stmt_var_type, 'Left');
            }

            $fake_right_expr = new VirtualInt(1, $stmt->getAttributes());
            $statements_analyzer->node_data->setType($fake_right_expr, Type::getInt());
            $statements_analyzer->node_data->setType($stmt, Type::getNull());

            BinaryOpAnalyzer::addDataFlow($statements_analyzer, $stmt, $stmt->var, $fake_right_expr, 'dec');

            // addDataFlow() set the type with its parent nodes on $stmt
            $result_type = $statements_analyzer->node_data->getType($stmt) ?? Type::getNull();

            if ($stmt instanceof PostDec) {
                $statements_analyzer->node_data->setType(
                    $stmt,
                    $is_missing_item || $stmt_var_type === null ? Type::getNull() : $stmt_var_type,
                );
            }

            $assigned_type = AssignmentAnalyzer::analyze(
                $statements_analyzer,
                $stmt->var,
                null,
                $result_type,
                $context,
                null,
                null,
                $stmt,
            );

            if ($assigned_type === null) {
                return false;
            }

            if ($stmt instanceof PreDec) {
                $statements_analyzer->node_data->setType($stmt, $assigned_type);
            }
        } elseif (($stmt_var_type = $statements_analyzer->node_data->getType($stmt->var))
            && $stmt_var_type->hasString()
            && ($stmt instanceof PostInc || $stmt instanceof PreInc || self::mayBeNonNumericString($stmt_var_type))
        ) {
            $return_type = null;

            $fake_right_expr = new VirtualInt(1, $stmt->getAttributes());
            $statements_analyzer->node_data->setType($fake_right_expr, Type::getInt());

            ArithmeticOpAnalyzer::analyze(
                $statements_analyzer,
                $statements_analyzer->node_data,
                $stmt->var,
                $fake_right_expr,
                $stmt,
                $return_type,
                $context,
            );

            $result_type = ArithmeticOpAnalyzer::withKindFromDocblock(
                $return_type ?? Type::getMixed(),
                $statements_analyzer->node_data,
                $stmt->var,
                $fake_right_expr,
                $stmt,
            );
            $statements_analyzer->node_data->setType($stmt, $result_type);

            BinaryOpAnalyzer::addDataFlow(
                $statements_analyzer,
                $stmt,
                $stmt->var,
                $fake_right_expr,
                $stmt instanceof PostInc || $stmt instanceof PreInc ? 'inc' : 'dec',
            );

            // addDataFlow() set the type with its parent nodes on $stmt
            $result_type = $statements_analyzer->node_data->getType($stmt) ?? $result_type;

            if ($stmt instanceof PostInc || $stmt instanceof PostDec) {
                $statements_analyzer->node_data->setType($stmt, $stmt_var_type);
            }

            $assigned_type = AssignmentAnalyzer::analyze(
                $statements_analyzer,
                $stmt->var,
                null,
                $result_type,
                $context,
                null,
                null,
                $stmt,
            );

            if ($assigned_type === null) {
                return false;
            }

            if ($stmt instanceof PreInc || $stmt instanceof PreDec) {
                $statements_analyzer->node_data->setType($stmt, $assigned_type);
            }
        } else {
            $fake_right_expr = new VirtualInt(1, $stmt->getAttributes());

            $operation = $stmt instanceof PostInc || $stmt instanceof PreInc
                ? new VirtualPlus(
                    $stmt->var,
                    $fake_right_expr,
                    $stmt->var->getAttributes(),
                )
                : new VirtualMinus(
                    $stmt->var,
                    $fake_right_expr,
                    $stmt->var->getAttributes(),
                );
            $operation->setAttribute(self::INC_DEC_ATTRIBUTE, true);

            $fake_assignment = new VirtualAssign(
                $stmt->var,
                $operation,
                $stmt->getAttributes(),
            );

            if (ExpressionAnalyzer::analyze($statements_analyzer, $fake_assignment, $context) === false) {
                return false;
            }

            if ($stmt instanceof PreInc || $stmt instanceof PreDec) {
                $statements_analyzer->node_data->setType(
                    $stmt,
                    $statements_analyzer->node_data->getType($fake_assignment) ?? Type::getMixed(),
                );
            }
        }

        self::markPreIncrementUsed($statements_analyzer, $stmt, $context);

        return true;
    }

    /**
     * The expressions an array item or a property is reached through, in source order.
     * A variable among them is only read when the item is written.
     *
     * @return list<PhpParser\Node\Expr>
     * @psalm-capabilities read-props
     */
    public static function getOperands(PhpParser\Node\Expr $var): array
    {
        $operands = [];

        if ($var instanceof ArrayDimFetch) {
            $operands = ArrayAssignmentAnalyzer::getOperands($var);
        } elseif ($var instanceof PropertyFetch) {
            $operands[] = $var->var;
        } elseif ($var instanceof StaticPropertyFetch && $var->class instanceof PhpParser\Node\Expr) {
            $operands[] = $var->class;
        }

        if (($var instanceof PropertyFetch || $var instanceof StaticPropertyFetch)
            && $var->name instanceof PhpParser\Node\Expr
        ) {
            $operands[] = $var->name;
        }

        $operands = array_values(array_filter(
            $operands,
            static fn(PhpParser\Node\Expr $operand): bool => !$operand instanceof PhpParser\Node\Expr\Variable
                || !is_string($operand->name),
        ));

        usort(
            $operands,
            static fn(PhpParser\Node\Expr $a, PhpParser\Node\Expr $b): int
                => (int) $a->getAttribute('startFilePos') <=> (int) $b->getAttribute('startFilePos'),
        );

        return $operands;
    }

    /**
     * Decrementing a numeric string is plain arithmetic, while ArithmeticOpAnalyzer reports the other strings
     *
     * @psalm-pure
     */
    private static function mayBeNonNumericString(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TString
                && !$atomic instanceof TNumericString
                && !($atomic instanceof TLiteralString && is_numeric($atomic->value))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The value of `++$i` (the new value of $i) is used where it is evaluated for its value only, like an array key
     */
    private static function markPreIncrementUsed(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): void {
        if (!$context->inside_general_use
            || !$statements_analyzer->data_flow_graph
            || !($stmt instanceof PreInc || $stmt instanceof PreDec)
        ) {
            return;
        }

        $stmt_type = $statements_analyzer->node_data->getType($stmt);

        foreach ($stmt_type->parent_nodes ?? [] as $parent_node) {
            $statements_analyzer->data_flow_graph->addPath(
                $parent_node,
                DataFlowNode::getForVariableUse(),
                'variable-use',
            );
        }
    }
}
