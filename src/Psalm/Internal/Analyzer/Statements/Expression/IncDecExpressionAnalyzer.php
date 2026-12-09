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
use Psalm\CodeLocation;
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
    /**
     * @param PostInc|PostDec|PreInc|PreDec $stmt
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): bool {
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

        if ($stmt instanceof PostInc || $stmt instanceof PostDec) {
            $statements_analyzer->node_data->setType($stmt, $stmt_var_type ?? Type::getMixed());
        }

        if (($stmt_var_type = $statements_analyzer->node_data->getType($stmt->var))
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

            $result_type = $return_type ?? Type::getMixed();
            $statements_analyzer->node_data->setType($stmt, $result_type);

            BinaryOpAnalyzer::addDataFlow(
                $statements_analyzer,
                $stmt,
                $stmt->var,
                $fake_right_expr,
                $stmt instanceof PostInc || $stmt instanceof PreInc ? 'inc' : 'dec',
            );

            $var_id = ExpressionIdentifier::getExtendedVarId($stmt->var, null);

            if ($var_id && isset($context->vars_in_scope[$var_id])) {
                $context->vars_in_scope[$var_id] = $result_type;
                if ($context->references_in_scope) {
                    ArrayAssignmentAnalyzer::updateArraysHoldingBoundItem(
                        $statements_analyzer,
                        $context,
                        $var_id,
                        new CodeLocation($statements_analyzer, $stmt->var),
                    );
                }

                $codebase = $statements_analyzer->getCodebase();

                if ($codebase->find_unused_variables && $stmt->var instanceof PhpParser\Node\Expr\Variable) {
                    $context->assigned_var_ids[$var_id] = (int) $stmt->var->getAttribute('startFilePos');
                    $context->possibly_assigned_var_ids[$var_id] = true;
                }

                // removes dependent vars from $context
                $context->removeDescendents(
                    $var_id,
                    $context->vars_in_scope[$var_id],
                    $return_type,
                    $statements_analyzer,
                );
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

            $fake_assignment = new VirtualAssign(
                $stmt->var,
                $operation,
                $stmt->getAttributes(),
            );

            // the operation reads the items again, which the read above counted
            for ($fetch = $stmt->var; $fetch instanceof ArrayDimFetch; $fetch = $fetch->var) {
                $fetch->setAttribute('incDecReadAgain', true);
            }

            try {
                $analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $fake_assignment, $context);
            } finally {
                for ($fetch = $stmt->var; $fetch instanceof ArrayDimFetch; $fetch = $fetch->var) {
                    $fetch->setAttribute('incDecReadAgain', false);
                }
            }

            if ($analyzed === false) {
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
     */
    private static function getOperands(PhpParser\Node\Expr $var): array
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
