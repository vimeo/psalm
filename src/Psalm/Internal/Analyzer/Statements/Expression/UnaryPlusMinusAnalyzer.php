<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Node\Expr\UnaryMinus;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

use function is_int;

use const PHP_INT_MIN;

/**
 * @internal
 */
final class UnaryPlusMinusAnalyzer
{
    /**
     * @param PhpParser\Node\Expr\UnaryMinus|PhpParser\Node\Expr\UnaryPlus $stmt
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): bool {
        if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context) === false) {
            return false;
        }

        if (!($stmt_expr_type = $statements_analyzer->node_data->getType($stmt->expr))) {
            $statements_analyzer->node_data->setType($stmt, new Union([new TInt, new TFloat]));
        } elseif ($stmt_expr_type->isMixed()) {
            $statements_analyzer->node_data->setType($stmt, Type::getMixed());
        } else {
            $acceptable_types = [];
            // -PHP_INT_MIN is a float, so negating an int that may be PHP_INT_MIN may overflow
            $may_overflow = false;

            foreach ($stmt_expr_type->getAtomicTypes() as $type_part) {
                if ($type_part instanceof TInt || $type_part instanceof TFloat) {
                    if (!$stmt instanceof PhpParser\Node\Expr\UnaryMinus) {
                        $acceptable_types []= $type_part;
                        continue;
                    }
                    if ($type_part instanceof TLiteralInt) {
                        /** @var int|float $value */
                        $value = -$type_part->value;
                        $type_part = is_int($value) ? new TLiteralInt($value) : new TLiteralFloat($value);
                    } elseif ($type_part instanceof TLiteralFloat) {
                        $type_part = new TLiteralFloat(-$type_part->value);
                    } elseif ($type_part instanceof TIntRange && $type_part->max_bound === PHP_INT_MIN) {
                        // the range only holds PHP_INT_MIN, and -PHP_INT_MIN is a float
                        $type_part = new TLiteralFloat(-(float) PHP_INT_MIN);
                    } elseif ($type_part instanceof TIntRange) {
                        //we'll have to inverse min and max bound and negate any literal
                        $old_min_bound = $type_part->min_bound;
                        $old_max_bound = $type_part->max_bound;
                        if ($old_min_bound === null || $old_min_bound === PHP_INT_MIN) {
                            //min bound is null, max bound will be null
                            $new_max_bound = null;
                            $may_overflow = true;
                        } elseif ($old_min_bound === 0) {
                            $new_max_bound = 0;
                        } else {
                            $new_max_bound = -$old_min_bound;
                        }

                        if ($old_max_bound === null) {
                            //max bound is null, min bound will be null
                            $new_min_bound = null;
                        } elseif ($old_max_bound === 0) {
                            $new_min_bound = 0;
                        } else {
                            $new_min_bound = -$old_max_bound;
                        }

                        $type_part = new TIntRange($new_min_bound, $new_max_bound);
                    } elseif ($type_part::class === TInt::class
                        || $type_part instanceof TNonspecificLiteralInt
                    ) {
                        $may_overflow = true;
                    }

                    $acceptable_types[] = $type_part;
                } elseif ($type_part instanceof TString) {
                    $acceptable_types[] = new TInt;
                    $acceptable_types[] = new TFloat;
                } else {
                    $acceptable_types[] = new TInt;
                }
            }


            // an operand that may already be a float from an overflow stays one after the sign change
            $statements_analyzer->node_data->setType(
                $stmt,
                new Union(
                    $acceptable_types,
                    ['from_calculation' => $stmt_expr_type->from_calculation || $may_overflow],
                ),
            );
        }

        self::addDataFlow(
            $statements_analyzer,
            $stmt,
            $stmt->expr,
            $stmt instanceof UnaryMinus ? 'unary-minus' : 'unary-plus',
        );

        return true;
    }

    private static function addDataFlow(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        PhpParser\Node\Expr $value,
        string $type,
    ): void {
        $result_type = $statements_analyzer->node_data->getType($stmt);
        if (($graph = $statements_analyzer->data_flow_graph) && $result_type) {
            $var_location = new CodeLocation($statements_analyzer, $stmt);

            $stmt_value_type = $statements_analyzer->node_data->getType($value);

            $new_parent_node = DataFlowNode::getForAssignment($type, $var_location);
            $graph->addNode($new_parent_node);
            $statements_analyzer->node_data->setType(
                $stmt,
                $result_type->setParentNodes([
                    $new_parent_node->id => $new_parent_node,
                ]),
            );

            if ($stmt_value_type && $stmt_value_type->parent_nodes) {
                foreach ($stmt_value_type->parent_nodes as $parent_node) {
                    // what a number can carry (see BinaryOpAnalyzer::addDataFlow())
                    $graph->addPath(
                        $parent_node,
                        $new_parent_node,
                        $type,
                        0,
                        $result_type->getTaintsToRemove($statements_analyzer->getCodebase()->getInputTaints()),
                    );
                }
            }
        }
    }
}
