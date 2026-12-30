<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Node\Expr\UnaryMinus;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ArithmeticOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function is_int;
use function is_numeric;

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
            $statements_analyzer->node_data->setType($stmt, new Union([TMixed::number()]));
        } else {
            $acceptable_types = [];
            // -PHP_INT_MIN is a float, so negating an int that may be PHP_INT_MIN may overflow
            $may_overflow = false;

            foreach ($stmt_expr_type->getAtomicTypes() as $type_part) {
                self::addResultTypes($type_part, $stmt instanceof UnaryMinus, $may_overflow, $acceptable_types);
            }

            // an operand that may already be a float from an overflow stays one after the sign change
            $statements_analyzer->node_data->setType(
                $stmt,
                new Union(
                    $acceptable_types,
                    [
                        'from_calculation' => $stmt_expr_type->from_calculation || $may_overflow,
                        'kind_from_docblock' => ArithmeticOpAnalyzer::isKindFromDocblock($stmt->expr, $stmt_expr_type),
                        'excludes_by_docblock' => $stmt_expr_type->excludes_by_docblock,
                    ],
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

    /**
     * Adds the types of `-$x` or `+$x` for a type of `$x` to $result_types: PHP computes them as `$x * -1` and `$x * 1`
     *
     * @param list<Atomic> $result_types
     * @param-out non-empty-list<Atomic> $result_types
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function addResultTypes(
        Atomic $type_part,
        bool $is_minus,
        bool &$may_overflow,
        array &$result_types,
    ): void {
        if ($type_part instanceof TLiteralString && is_numeric($type_part->value)) {
            $number = $is_minus ? -$type_part->value : +$type_part->value;

            $result_types[] = is_int($number)
                ? new TLiteralInt($number, $type_part->from_docblock)
                : new TLiteralFloat($number, $type_part->from_docblock);
        } elseif ($type_part instanceof TInt || $type_part instanceof TFloat) {
            $result_types[] = $is_minus ? self::negate($type_part, $may_overflow) : $type_part;
        } elseif ($type_part instanceof TTemplateParam) {
            foreach ($type_part->as->getAtomicTypes() as $as_type_part) {
                self::addResultTypes($as_type_part, $is_minus, $may_overflow, $result_types);
            }
        } elseif ($type_part instanceof TNamedObject && ArithmeticOpAnalyzer::overloadsOperators($type_part->value)) {
            $result_types[] = new TNamedObject($type_part->value);
        } elseif ($type_part instanceof TMixed) {
            // as for a mixed operand: it may be an object that overloads the operator
            $result_types[] = TMixed::number();
        } elseif ($type_part instanceof Scalar && !$type_part instanceof TBool) {
            // a numeric string, or a scalar that may be a float
            $result_types[] = new TInt;
            $result_types[] = new TFloat;
        } else {
            $result_types[] = new TInt;
        }
    }

    /**
     * The type of the negation of an int or a float
     *
     * @param bool $may_overflow set when the operand may be PHP_INT_MIN, whose negation is a float
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function negate(TInt|TFloat $type_part, bool &$may_overflow): TInt|TFloat
    {
        if ($type_part instanceof TLiteralInt) {
            /** @var int|float $value */
            $value = -$type_part->value;

            return is_int($value) ? new TLiteralInt($value) : new TLiteralFloat($value);
        }

        if ($type_part instanceof TLiteralFloat) {
            return new TLiteralFloat(-$type_part->value);
        }

        if ($type_part instanceof TIntRange && $type_part->max_bound === PHP_INT_MIN) {
            // the range only holds PHP_INT_MIN, and -PHP_INT_MIN is a float
            return new TLiteralFloat(-(float) PHP_INT_MIN);
        }

        if ($type_part instanceof TIntRange) {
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

            return new TIntRange($new_min_bound, $new_max_bound);
        }

        if ($type_part::class === TInt::class || $type_part instanceof TNonspecificLiteralInt) {
            $may_overflow = true;
        }

        return $type_part;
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
                $input_taints = $statements_analyzer->codebase->getInputTaints();
                // the result is a number (or a number object, which is no different as a string) whatever the operand
                // is, as any other operand throws: it carries what a number can carry
                // (see BinaryOpAnalyzer::addDataFlow())
                $removed_taints = $result_type->getTaintsToRemove($input_taints)
                    | ($input_taints & ~TaintKind::NUMERIC_ONLY);

                foreach ($stmt_value_type->parent_nodes as $parent_node) {
                    $graph->addPath($parent_node, $new_parent_node, $type, 0, $removed_taints);
                }
            }
        }
    }
}
