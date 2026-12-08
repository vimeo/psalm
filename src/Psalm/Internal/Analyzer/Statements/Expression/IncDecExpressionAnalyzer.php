<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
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

use function is_numeric;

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
        $was_inside_assignment = $context->inside_assignment;
        $context->inside_assignment = true;

        if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->var, $context) === false) {
            $context->inside_assignment = $was_inside_assignment;

            return false;
        }

        $context->inside_assignment = $was_inside_assignment;

        // the keys of an array item are evaluated once, here, and not again when the new value is written back
        $keys = $stmt->var instanceof PhpParser\Node\Expr\ArrayDimFetch
            ? AssignmentAnalyzer::getKeysEvaluatedFirst($stmt->var)
            : [];

        $statements_analyzer->node_data->markEvaluated($keys);

        try {
            return self::analyzeAfterTheVar($statements_analyzer, $stmt, $context);
        } finally {
            $statements_analyzer->node_data->unmarkEvaluated($keys);
        }
    }

    /**
     * @param PostInc|PostDec|PreInc|PreDec $stmt
     */
    private static function analyzeAfterTheVar(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): bool {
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

            $codebase = $statements_analyzer->getCodebase();

            if (!$stmt->var instanceof PhpParser\Node\Expr\Variable) {
                // an array item or a property is written like by `+= 1`: the array holding it changes, and the
                // property checks its new type
                $assigned = AssignmentAnalyzer::analyze(
                    $statements_analyzer,
                    $stmt->var,
                    null,
                    $result_type,
                    $context,
                    null,
                );

                if ($assigned === null) {
                    return false;
                }
            } elseif ($var_id && isset($context->vars_in_scope[$var_id])) {
                $context->vars_in_scope[$var_id] = $result_type;
                if ($context->references_in_scope) {
                    ArrayAssignmentAnalyzer::updateArraysHoldingBoundItem(
                        $statements_analyzer,
                        $context,
                        $var_id,
                        new CodeLocation($statements_analyzer, $stmt->var),
                    );
                }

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
