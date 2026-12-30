<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Node\Expr;
use PhpParser\Node\InterpolatedStringPart;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ConcatAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\Codebase\StringContext;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\StringRefinement;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\MixedOperand;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function count;
use function substr;

/**
 * @internal
 */
final class EncapsulatedStringAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Scalar\InterpolatedString $stmt,
        Context $context,
    ): bool {
        if (!self::analyzeParts($statements_analyzer, $stmt, $context)) {
            return false;
        }

        self::countNonMixed($statements_analyzer, $context, $stmt);

        return true;
    }

    private static function analyzeParts(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Scalar\InterpolatedString $stmt,
        Context $context,
    ): bool {
        $parent_nodes = [];

        $never_part_type = null;

        // those of the parts so far (see StringRefinement), null before the first one
        $refinements = null;
        $codebase = $statements_analyzer->codebase;

        // the literal strings the parts so far can start with (see ConcatAnalyzer::getLiteralPrefixes()), and whether
        // they are all literals, so what the next part starts with follows them
        $literal_prefixes = [''];
        $literal_prefixes_extendable = true;

        // those before the first part that may be something else than its type says, null if there is none
        $known_prefixes = null;

        // where the parts so far end, for the parts embedded after them (see StringContext)
        $tracks_contexts = $statements_analyzer->taint_flow_graph !== null;
        $string_context = null;

        $single_part_type = null;
        $last_offset = count($stmt->parts) - 1;

        foreach ($stmt->parts as $offset => $part) {
            // the literal strings the part can be, null if it can be any other
            $part_literals = null;

            if ($part instanceof InterpolatedStringPart) {
                $part_literals = [$part->value];

                if ($tracks_contexts) {
                    $string_context = $string_context === null
                        ? StringContext::getForLiterals($part_literals)
                        : $string_context->afterLiterals($part_literals);
                }

                $part_refinements = ConcatAnalyzer::getLiteralRefinements($part->value);
                $refinements = $refinements === null
                    ? $part_refinements
                    : StringRefinement::concat($refinements, $part_refinements);
            } else {
                self::checkDollarBraceInterpolation($statements_analyzer, $part);

                if (ExpressionAnalyzer::analyze($statements_analyzer, $part, $context) === false) {
                    return false;
                }

                $part_type = $statements_analyzer->node_data->getType($part);

                if ($part_type) {
                    self::reportMixedPart($statements_analyzer, $context, $part, $part_type);

                    $casted_part_type = CastAnalyzer::castStringAttempt(
                        $statements_analyzer,
                        $context,
                        $part_type,
                        $part,
                    );

                    // the value itself tells more than the string it converts to when it is an int that is never 0
                    $refinements = $refinements === null
                        ? ConcatAnalyzer::getRefinements($codebase, $part_type)
                            | ConcatAnalyzer::getRefinements($codebase, $casted_part_type)
                        : ConcatAnalyzer::concatRefinements($codebase, $refinements, $part_type, $casted_part_type);

                    // a part PHP guarantees to have no value outweighs one only a docblock says has none
                    if ($casted_part_type->isNever()
                        && ($never_part_type === null || ($casted_part_type->flags & Union::KIND_FROM_DOCBLOCK) === 0)
                    ) {
                        $never_part_type = $casted_part_type;
                    }

                    if ($graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
                        $parent_node = self::addPartFlow(
                            $statements_analyzer,
                            $graph,
                            $context,
                            $stmt,
                            $part,
                            $part_type,
                            $casted_part_type,
                            $known_prefixes ?? $literal_prefixes,
                            $known_prefixes === null && $literal_prefixes_extendable,
                            $string_context,
                            $offset === $last_offset,
                        );
                        $parent_nodes[$parent_node->id] = $parent_node;
                    }

                    if ($casted_part_type->isFromTypeVariable()) {
                        $known_prefixes ??= $literal_prefixes;
                    }

                    if ($casted_part_type->allStringLiterals()) {
                        $part_literals = ConcatAnalyzer::getLiteralValues($casted_part_type);
                    }

                    $single_part_type = $casted_part_type;
                } else {
                    $refinements = StringRefinement::concat($refinements ?? 0, 0);
                }

                if ($tracks_contexts) {
                    $string_context = $string_context === null
                        ? StringContext::getForExpression($statements_analyzer, $part)
                        : $string_context->afterExpression($statements_analyzer, $part);
                }
            }

            if ($literal_prefixes_extendable) {
                $extended_prefixes = $part_literals !== null
                    ? ConcatAnalyzer::concatLiterals($literal_prefixes, $part_literals)
                    : null;

                $literal_prefixes_extendable = $extended_prefixes !== null;
                $literal_prefixes = $extended_prefixes ?? $literal_prefixes;
            }
        }

        // only taints depend on what the string starts with and on the position of its parts
        if ($tracks_contexts) {
            $statements_analyzer->node_data->setLiteralPrefixes($stmt, $known_prefixes ?? $literal_prefixes);
            $statements_analyzer->node_data->setStringContext($stmt, $string_context ?? StringContext::getUnknown());
        }

        if ($never_part_type !== null) {
            $stmt_type = CastAnalyzer::getNeverFrom($never_part_type);
        } elseif (count($stmt->parts) === 1 && $single_part_type !== null) {
            // e.g. "$int" is the same string as (string) $int
            $stmt_type = $single_part_type->setParentNodes($parent_nodes);
        } elseif ($literal_prefixes_extendable && $literal_prefixes !== []) {
            // every part is a known literal string, so all of the string is
            $literal_types = [];

            foreach ($literal_prefixes as $literal_value) {
                $literal_types[] = Type::getAtomicStringFromLiteral($literal_value);
            }

            $stmt_type = new Union($literal_types, ['parent_nodes' => $parent_nodes]);
        } else {
            $stmt_type = ConcatAnalyzer::getTypeFromRefinements($refinements ?? 0)->setParentNodes($parent_nodes);
        }

        if ($known_prefixes !== null) {
            $stmt_type = $stmt_type->setFromTypeVariable(true);
        }

        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        return true;
    }

    /**
     * Makes the value of a part, converted to $casted_part_type, flow into the string, and returns the node it flows to
     *
     * @param list<string> $prefixes the literal strings the parts before it can start with
     * @param bool $complete whether $prefixes are all of the text before it
     * @param StringContext|null $string_context where that text ends, null for the first part or without a taint graph
     */
    private static function addPartFlow(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph|CombinedFlowGraph|VariableUseGraph $graph,
        Context $context,
        PhpParser\Node\Scalar\InterpolatedString $stmt,
        Expr $part,
        Union $part_type,
        Union $casted_part_type,
        array $prefixes,
        bool $complete,
        ?StringContext $string_context,
        bool $is_last,
    ): DataFlowNode {
        $location = new CodeLocation($statements_analyzer, $part);

        $new_parent_node = DataFlowNode::getForAssignment('concat', $location);
        $graph->addNode($new_parent_node);

        [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($stmt, $context);

        $taints = $added_taints & ~$removed_taints;
        if ($taints !== 0 && !$graph instanceof VariableUseGraph) {
            $graph->addSource($new_parent_node->setTaints($taints));
        }

        if (!$casted_part_type->parent_nodes) {
            return $new_parent_node;
        }

        $position_removed_taints = 0;
        $restored_taints = 0;

        if ($statements_analyzer->taint_flow_graph) {
            // After the start of a URL fixing its server, the part can't choose it. What the part's own
            // start fixed holds only if nothing is before it (see TaintShadows).
            $position_removed_taints = ConcatAnalyzer::getTaintsRemovedAfterUrlOrigins($prefixes);
            $restored_taints = TaintShadows::restoredBy($prefixes, $complete);

            // a value in a string literal (`"[@id='$id']"`) can only change an XPath query by ending it
            if ($complete && !$is_last && ConcatAnalyzer::isQuotedValue($statements_analyzer, $prefixes, $part)) {
                $removed_taints |= TaintKind::INPUT_XPATH;
            }
        }

        if ($string_context !== null) {
            $removed_taints |= $string_context->getRemovedTaints();
            $position_removed_taints |= $string_context->getPositionRemovedTaints();

            if ($string_context->getSinkTaints() !== 0) {
                ConcatAnalyzer::addPositionSinks(
                    $statements_analyzer,
                    [$string_context],
                    $casted_part_type->parent_nodes,
                    $part_type->getTaintsToRemove($statements_analyzer->codebase->getInputTaints()),
                    $location,
                );
            }
        }

        foreach ($casted_part_type->parent_nodes as $parent_node) {
            $graph->addPath(
                $parent_node,
                $new_parent_node,
                'concat',
                $added_taints,
                $removed_taints,
                $position_removed_taints,
                $restored_taints,
            );
        }

        return $new_parent_node;
    }

    /**
     * Report a part that may not convert to a string, as a concatenation with it does
     */
    private static function reportMixedPart(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Expr $part,
        Union $part_type,
    ): void {
        if ($part_type->hasMixed()) {
            ConcatAnalyzer::reportMixedOperand(
                $statements_analyzer,
                $context,
                $part,
                $part_type,
                'Interpolated value cannot be mixed',
            );

            return;
        }

        if (ConcatAnalyzer::hasNonStringTemplateParam($part_type)) {
            IssueBuffer::maybeAdd(
                new MixedOperand(
                    'Interpolated value cannot be a non-string template param',
                    new CodeLocation($statements_analyzer, $part),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * The interpolated values are counted once as not mixed, as a concatenation counts, unless one of them is mixed
     */
    private static function countNonMixed(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Scalar\InterpolatedString $stmt,
    ): void {
        $has_value = false;

        foreach ($stmt->parts as $part) {
            if (!$part instanceof Expr) {
                continue;
            }

            $part_type = $statements_analyzer->node_data->getType($part);

            if ($part_type === null) {
                continue;
            }

            if ($part_type->hasMixed()) {
                return;
            }

            $has_value = true;
        }

        if ($has_value) {
            $statements_analyzer->countMixed($context, false);
        }
    }

    /**
     * Reports `"${var}"` and `"${expr}"`, which PHP deprecates whatever PHP version is analysed
     */
    private static function checkDollarBraceInterpolation(StatementsAnalyzer $statements_analyzer, Expr $part): void
    {
        $start = (int) $part->getAttribute('startFilePos');
        $contents = $statements_analyzer->codebase->getFileContents($statements_analyzer->getFilePath());

        // `"{${expr}}"` is still allowed
        if (substr($contents, $start, 2) === '${' && ($start === 0 || $contents[$start - 1] !== '{')) {
            IssueBuffer::maybeAdd(
                new DeprecatedSyntax(
                    PhpDeprecations::getDeprecatedSinceMessage(
                        'Interpolating "${var}" in a string',
                        8_02_00,
                        '"{$var}"',
                    ),
                    new CodeLocation($statements_analyzer, $part),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }
}
