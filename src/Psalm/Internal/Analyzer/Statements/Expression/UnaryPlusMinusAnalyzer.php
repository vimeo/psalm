<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Node\Expr\UnaryMinus;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ArithmeticOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Issue\InvalidOperand;
use Psalm\Issue\PossiblyInvalidOperand;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function is_int;
use function is_numeric;
use function strtolower;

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
            $unacceptable_type = null;
            // -PHP_INT_MIN is a float, so negating an int that may be PHP_INT_MIN may overflow
            $may_overflow = false;

            foreach ($stmt_expr_type->getAtomicTypes() as $type_part) {
                self::addResultTypes(
                    $statements_analyzer->codebase,
                    $type_part,
                    $stmt instanceof UnaryMinus,
                    $may_overflow,
                    $acceptable_types,
                    $unacceptable_type,
                );
            }

            if ($unacceptable_type !== null) {
                $message = 'Cannot perform unary ' . ($stmt instanceof UnaryMinus ? '-' : '+')
                    . ' with a non-numeric type ' . $unacceptable_type->getId();
                $location = new CodeLocation($statements_analyzer, $stmt);

                IssueBuffer::maybeAdd(
                    $acceptable_types === []
                        ? new InvalidOperand($message, $location)
                        : new PossiblyInvalidOperand($message, $location),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            // an operand that may already be a float from an overflow stays one after the sign change
            $statements_analyzer->node_data->setType(
                $stmt,
                $acceptable_types === [] ? Type::getMixed() : new Union(
                    $acceptable_types,
                    [
                        'from_calculation' => $stmt_expr_type->from_calculation || $may_overflow,
                        'kind_from_docblock' => ArithmeticOpAnalyzer::isKindFromDocblock($stmt->expr, $stmt_expr_type),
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
     * @param ?Atomic $unacceptable_type set to the first type PHP always throws for, which adds no result
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function addResultTypes(
        Codebase $codebase,
        Atomic $type_part,
        bool $is_minus,
        bool &$may_overflow,
        array &$result_types,
        ?Atomic &$unacceptable_type = null,
    ): void {
        if ($type_part instanceof TLiteralString && is_numeric($type_part->value)) {
            $number = $is_minus ? -$type_part->value : +$type_part->value;

            $result_types[] = is_int($number)
                ? new TLiteralInt($number, $type_part->from_docblock)
                : new TLiteralFloat($number, $type_part->from_docblock);
        } elseif ($type_part instanceof TInt || $type_part instanceof TFloat) {
            $result_types[] = $is_minus ? self::negate($type_part, $may_overflow) : $type_part;
        } elseif ($type_part instanceof TTemplateParam) {
            $unacceptable_bound_type = null;

            foreach ($type_part->as->getAtomicTypes() as $as_type_part) {
                self::addResultTypes(
                    $codebase,
                    $as_type_part,
                    $is_minus,
                    $may_overflow,
                    $result_types,
                    $unacceptable_bound_type,
                );
            }

            if ($unacceptable_bound_type !== null && $type_part->getIntersectionTypes()) {
                // the other parts of the intersection may leave out this type of the bound
                $result_types[] = new TInt;
            } else {
                $unacceptable_type ??= $unacceptable_bound_type;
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
        } elseif ($type_part instanceof TArray
            || $type_part instanceof TKeyedArray
            || $type_part instanceof TClassStringMap
            || $type_part instanceof TResource
            || $type_part instanceof TClosedResource
            || ($type_part instanceof TNamedObject && self::isPlainObject($codebase, $type_part))
        ) {
            $unacceptable_type ??= $type_part;
        } else {
            $result_types[] = new TInt;
        }
    }

    /**
     * Whether PHP can't compute with any object of the class. Some of its own classes, such as SimpleXMLElement and
     * tidy, are read as numbers, so only a class that surely is none of them and has none as an ancestor counts.
     *
     * @psalm-mutation-free
     */
    private static function isPlainObject(Codebase $codebase, TNamedObject $type_part): bool
    {
        if ($type_part->getIntersectionTypes()) {
            return false;
        }

        $class_lc = strtolower($type_part->value);

        if ($class_lc === 'stdclass' || $class_lc === 'closure') {
            return true;
        }

        $storage = $codebase->classlikes->getStorageFor($type_part->value);

        if ($storage === null || !$storage->user_defined || $storage->is_interface || $storage->is_trait) {
            return false;
        }

        foreach ($storage->parent_classes as $parent_class) {
            if (!$codebase->classlikes->getStorageFor($parent_class)?->user_defined) {
                return false;
            }
        }

        return true;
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
