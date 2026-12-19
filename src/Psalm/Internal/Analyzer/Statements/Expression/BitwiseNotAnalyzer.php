<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ArithmeticOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\ImplicitFloatToIntCast;
use Psalm\Issue\InvalidOperand;
use Psalm\Issue\PossiblyInvalidOperand;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TSingleLetter;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_values;

/**
 * @internal
 */
final class BitwiseNotAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BitwiseNot $stmt,
        Context $context,
    ): bool {
        if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context) === false) {
            return false;
        }

        if (!($stmt_expr_type = $statements_analyzer->node_data->getType($stmt->expr))) {
            $statements_analyzer->node_data->setType($stmt, new Union([new TInt(), new TString()]));
        } elseif ($stmt_expr_type->isMixed()) {
            $statements_analyzer->node_data->setType($stmt, Type::getMixed());
        } else {
            $acceptable_types = [];
            $unacceptable_type = null;
            $has_valid_operand = false;

            $type_parts = array_values($stmt_expr_type->getAtomicTypes());
            for ($i = 0; isset($type_parts[$i]); $i++) {
                $type_part = $type_parts[$i];
                if ($type_part instanceof TTemplateParam) {
                    foreach ($type_part->as->getAtomicTypes() as $bound_part) {
                        $type_parts[] = $bound_part;
                    }
                } elseif ($kind_parts = AtomicParts::getKindParts($type_part)) {
                    foreach ($kind_parts as $kind_part) {
                        $type_parts[] = $kind_part;
                    }
                } elseif ($type_part instanceof TInt || $type_part instanceof TString) {
                    if ($type_part instanceof TLiteralInt) {
                        $type_part = new TLiteralInt(~$type_part->value);
                    } elseif ($type_part instanceof TLiteralString) {
                        $type_part = Type::getAtomicStringFromLiteral(~$type_part->value);
                    } elseif ($type_part instanceof TIntRange) {
                        // ~$i is -$i - 1
                        $type_part = new TIntRange(
                            $type_part->max_bound === null ? null : ~$type_part->max_bound,
                            $type_part->min_bound === null ? null : ~$type_part->min_bound,
                        );
                    } elseif ($type_part instanceof TInt) {
                        if (!$type_part instanceof TNonspecificLiteralInt) {
                            $type_part = new TInt();
                        }
                    } elseif (!$type_part instanceof TSingleLetter) {
                        // every byte is flipped, only the length is kept
                        $non_empty = AtomicTypeComparator::isContainedBy(
                            $statements_analyzer->getCodebase(),
                            $type_part,
                            new TNonEmptyString(),
                        );

                        if ($type_part instanceof TNonspecificLiteralString) {
                            $type_part = $non_empty
                                ? new TNonEmptyNonspecificLiteralString()
                                : new TNonspecificLiteralString();
                        } else {
                            $type_part = $non_empty ? new TNonEmptyString() : new TString();
                        }
                    }

                    $acceptable_types[] = $type_part;
                    $has_valid_operand = true;
                } elseif ($type_part instanceof TFloat) {
                    if ($type_part instanceof TLiteralFloat && !ArithmeticOpAnalyzer::isExactInt($type_part->value)) {
                        IssueBuffer::maybeAdd(
                            new ImplicitFloatToIntCast(
                                'The operand of a bitwise operation is converted to an int, got '
                                    . $type_part->getId(),
                                new CodeLocation($statements_analyzer, $stmt->expr),
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }

                    $int = $type_part instanceof TLiteralFloat ? LiteralCast::toInt($type_part->value) : null;
                    $type_part = $int === null ? new TInt : new TLiteralInt(~$int);

                    $acceptable_types[] = $type_part;
                    $has_valid_operand = true;
                } elseif ($type_part instanceof TMixed) {
                    // ~-1 is 0: what a non-empty-mixed gives may be falsy
                    $acceptable_types[] = new TMixed();
                    $has_valid_operand = true;
                } elseif (!$unacceptable_type) {
                    $unacceptable_type = $type_part;
                }
            }

            if ($unacceptable_type || !$acceptable_types) {
                $message = 'Cannot negate a non-numeric non-string type ' . $unacceptable_type;
                if ($has_valid_operand) {
                    IssueBuffer::maybeAdd(
                        new PossiblyInvalidOperand(
                            $message,
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                } else {
                    IssueBuffer::maybeAdd(
                        new InvalidOperand(
                            $message,
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                $statements_analyzer->node_data->setType($stmt, Type::getMixed());
            } else {
                // a TString and a TNonEmptyString share a key, so they are combined rather than put in a Union
                $statements_analyzer->node_data->setType(
                    $stmt,
                    TypeCombiner::combine($acceptable_types, $statements_analyzer->getCodebase()),
                );
            }
        }

        // the value may be a string, whatever type the analysis knows
        $result_type = $statements_analyzer->node_data->getType($stmt);
        if ($result_type && $stmt_expr_type?->isFromTypeVariable()) {
            $statements_analyzer->node_data->setType($stmt, $result_type->setFromTypeVariable(true));
        }

        self::addDataFlow($statements_analyzer, $stmt, $stmt->expr);

        return true;
    }

    private static function addDataFlow(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        PhpParser\Node\Expr $value,
    ): void {
        $result_type = $statements_analyzer->node_data->getType($stmt);
        if (($graph = $statements_analyzer->data_flow_graph) && $result_type) {
            $var_location = new CodeLocation($statements_analyzer, $stmt);

            $stmt_value_type = $statements_analyzer->node_data->getType($value);

            $new_parent_node = DataFlowNode::getForAssignment('bitwisenot', $var_location);
            $graph->addNode($new_parent_node);
            $result_type = $result_type->setParentNodes([
                $new_parent_node->id => $new_parent_node,
            ]);
            $statements_analyzer->node_data->setType($stmt, $result_type);

            if ($stmt_value_type && $stmt_value_type->parent_nodes) {
                $input_taints = $statements_analyzer->getCodebase()->getInputTaints();
                // who chooses a string chooses the characters its ~ gives. The ~ of anything else is a number
                // (see BinaryOpAnalyzer::addDataFlow())
                $removed_taints = $result_type->getTaintsToRemove($input_taints);
                if (!$stmt_value_type->isFromTypeVariable() && !CastAnalyzer::mayBeString($stmt_value_type)) {
                    $removed_taints |= Type::getFloat()->getTaintsToRemove($input_taints);
                }

                foreach ($stmt_value_type->parent_nodes as $parent_node) {
                    $graph->addPath(
                        $parent_node,
                        $new_parent_node,
                        'bitwisenot',
                        0,
                        $removed_taints,
                        0,
                        TaintShadows::ALL,
                    );
                }
            }
        }
    }
}
