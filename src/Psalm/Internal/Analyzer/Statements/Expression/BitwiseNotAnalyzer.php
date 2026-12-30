<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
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
use Psalm\Type\Atomic;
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

use function array_push;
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
        } elseif ($stmt_expr_type->isNever()) {
            $statements_analyzer->node_data->setType($stmt, CastAnalyzer::getNeverFrom($stmt_expr_type));
        } else {
            $acceptable_types = [];
            $unacceptable_type = null;

            foreach (self::getOperandParts($stmt_expr_type) as $type_part) {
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

                $result_part = self::getResultPart($statements_analyzer->codebase, $type_part);

                if ($result_part !== null) {
                    $acceptable_types[] = $result_part;
                } else {
                    $unacceptable_type ??= $type_part;
                }
            }

            if ($unacceptable_type || !$acceptable_types) {
                $message = 'Cannot negate a non-numeric non-string type ' . $unacceptable_type;
                if ($acceptable_types !== []) {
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
                    TypeCombiner::combine($acceptable_types, $statements_analyzer->codebase)->setProperties([
                        'kind_from_docblock' => ArithmeticOpAnalyzer::isKindFromDocblock($stmt->expr, $stmt_expr_type),
                        'excludes_by_docblock' => ProjectAnalyzer::tracksDocblockExclusions()
                            && $stmt_expr_type->excludes_by_docblock,
                    ]),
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

    /**
     * The type of `~` of an operand of this type, null if PHP can't negate it
     */
    public static function getResultType(Codebase $codebase, Union $operand_type): ?Union
    {
        $result_parts = [];

        foreach (self::getOperandParts($operand_type) as $type_part) {
            $result_part = self::getResultPart($codebase, $type_part);

            if ($result_part === null) {
                return null;
            }

            $result_parts[] = $result_part;
        }

        return TypeCombiner::combine($result_parts, $codebase);
    }

    /**
     * The types of the operand, with those a template or a type such as `scalar` stands for in its place
     *
     * @return non-empty-list<Atomic>
     * @psalm-pure
     */
    private static function getOperandParts(Union $operand_type): array
    {
        $operand_parts = [];
        $type_parts = array_values($operand_type->getAtomicTypes());

        for ($i = 0; isset($type_parts[$i]); $i++) {
            $type_part = $type_parts[$i];
            $inner_parts = $type_part instanceof TTemplateParam
                ? $type_part->as->getAtomicTypes()
                : AtomicParts::getKindParts($type_part);

            if ($inner_parts) {
                array_push($type_parts, ...array_values($inner_parts));
            } else {
                $operand_parts[] = $type_part;
            }
        }

        /** @var non-empty-list<Atomic> $operand_parts a type only stands for others that are in the list too */
        return $operand_parts;
    }

    private static function getResultPart(Codebase $codebase, Atomic $type_part): ?Atomic
    {
        if ($type_part instanceof TLiteralInt) {
            return new TLiteralInt(~$type_part->value);
        }

        if ($type_part instanceof TIntRange) {
            // ~$i is -$i - 1
            return new TIntRange(
                $type_part->max_bound === null ? null : ~$type_part->max_bound,
                $type_part->min_bound === null ? null : ~$type_part->min_bound,
            );
        }

        if ($type_part instanceof TInt) {
            return $type_part instanceof TNonspecificLiteralInt ? $type_part : new TInt();
        }

        if ($type_part instanceof TFloat) {
            $int = $type_part instanceof TLiteralFloat ? LiteralCast::toInt($type_part->value) : null;

            return $int === null ? new TInt() : new TLiteralInt(~$int);
        }

        if ($type_part instanceof TMixed) {
            // ~-1 is 0: what a non-empty-mixed gives may be falsy
            return new TMixed();
        }

        if ($type_part instanceof TLiteralString) {
            return Type::getAtomicStringFromLiteral(~$type_part->value);
        }

        if ($type_part instanceof TSingleLetter) {
            return $type_part;
        }

        if (!$type_part instanceof TString) {
            return null;
        }

        // every byte is flipped, only the length is kept
        $non_empty = AtomicTypeComparator::isContainedBy($codebase, $type_part, new TNonEmptyString());

        if ($type_part instanceof TNonspecificLiteralString) {
            return $non_empty ? new TNonEmptyNonspecificLiteralString() : new TNonspecificLiteralString();
        }

        return $non_empty ? new TNonEmptyString() : new TString();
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
                $input_taints = $statements_analyzer->codebase->getInputTaints();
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
