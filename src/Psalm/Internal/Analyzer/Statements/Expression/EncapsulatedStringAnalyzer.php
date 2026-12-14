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
use Psalm\Internal\Codebase\HardcodedSecrets;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\Codebase\StringContext;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\StringRefinement;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\MixedOperand;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Type;
use Psalm\Type\Union;

use function array_filter;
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

        $has_never_part = false;

        // those of the parts so far (see StringRefinement), null before the first one
        $refinements = null;
        $codebase = $statements_analyzer->getCodebase();

        $literal_string = "";

        // the literal strings the parts so far can start with (see ConcatAnalyzer::getLiteralPrefixes()), and whether
        // they are all literals, so what the next part starts with follows them
        $literal_prefixes = [''];
        $literal_prefixes_extendable = true;

        // where the parts so far end, for the parts embedded after them (see StringContext)
        $tracks_contexts = $statements_analyzer->taint_flow_graph !== null;
        $string_context = null;

        $single_part_type = null;
        $from_type_variable = false;

        // those that don't depend on a part that may be something else than its type says
        $known_prefixes = null;

        // a value written in the code interpolated with others that may not be isn't written in the code: the other
        // parts' types aren't known yet when a part's flow is added, so only one interpolated alone keeps it
        $joined_removed_taints = count(array_filter($stmt->parts, static fn($part): bool => $part instanceof Expr)) > 1
            ? HardcodedSecrets::removedFromJoined([null])
            : 0;

        foreach ($stmt->parts as $part) {
            if ($part instanceof Expr) {
                self::checkDollarBraceInterpolation($statements_analyzer, $part);

                if (ExpressionAnalyzer::analyze($statements_analyzer, $part, $context) === false) {
                    return false;
                }
            }

            if ($part instanceof InterpolatedStringPart) {
                if ($literal_string !== null) {
                    $literal_string .= $part->value;
                }
                if ($literal_prefixes_extendable) {
                    $literal_prefixes = ConcatAnalyzer::concatLiterals($literal_prefixes, [$part->value])
                        ?? $literal_prefixes;
                }
                if ($tracks_contexts) {
                    $string_context = $string_context === null
                        ? StringContext::getForLiterals([$part->value])
                        : $string_context->afterLiterals([$part->value]);
                }
                $part_refinements = ConcatAnalyzer::getLiteralRefinements($part->value);
                $refinements = $refinements === null
                    ? $part_refinements
                    : StringRefinement::concat($refinements, $part_refinements);
            } elseif ($part_type = $statements_analyzer->node_data->getType($part)) {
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
                $has_never_part = $has_never_part || $casted_part_type->isNever();
                $from_type_variable = $from_type_variable || $casted_part_type->isFromTypeVariable();

                if ($literal_string !== null) {
                    if ($casted_part_type->isSingleLiteral()) {
                        $literal_string .= $casted_part_type->getSingleLiteral()->value;
                    } else {
                        $literal_string = null;
                    }
                }

                if ($graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
                    $var_location = new CodeLocation($statements_analyzer, $part);

                    $new_parent_node = DataFlowNode::getForAssignment('concat', $var_location);
                    $graph->addNode($new_parent_node);

                    $parent_nodes[$new_parent_node->id] = $new_parent_node;

                    $event = new AddRemoveTaintsEvent($stmt, $context, $statements_analyzer, $codebase);

                    $added_taints = $codebase->config->eventDispatcher->dispatchAddTaints($event);
                    $removed_taints = $codebase->config->eventDispatcher->dispatchRemoveTaints($event);

                    $taints = $added_taints & ~$removed_taints;
                    if ($taints !== 0 && !$graph instanceof VariableUseGraph) {
                        $taint_source = $new_parent_node->setTaints($taints);
                        $graph->addSource($taint_source);
                    }

                    if ($casted_part_type->parent_nodes) {
                        // After the start of a URL fixing its server, the part can't choose it. What the part's own
                        // start fixed holds only if nothing is before it (see TaintShadows).
                        $position_removed_taints = ConcatAnalyzer::getTaintsRemovedAfterUrlOrigins(
                            $known_prefixes ?? $literal_prefixes,
                        );
                        $restored_taints = TaintShadows::restoredBy(
                            $known_prefixes ?? $literal_prefixes,
                            $known_prefixes === null && $literal_prefixes_extendable,
                        );

                        if ($string_context !== null) {
                            $removed_taints |= $string_context->getRemovedTaints();
                            $position_removed_taints |= $string_context->getPositionRemovedTaints();
                            ConcatAnalyzer::addPositionSinksForExpression($statements_analyzer, $string_context, $part);
                        }

                        foreach ($casted_part_type->parent_nodes as $parent_node) {
                            $graph->addPath(
                                $parent_node,
                                $new_parent_node,
                                'concat',
                                $added_taints,
                                $removed_taints
                                    | $joined_removed_taints
                                    | HardcodedSecrets::removedAfter($known_prefixes ?? $literal_prefixes),
                                $position_removed_taints,
                                $restored_taints,
                            );
                        }
                    }
                }

                if ($from_type_variable) {
                    $known_prefixes ??= $literal_prefixes;
                }

                if ($literal_prefixes_extendable) {
                    $extended_prefixes = $casted_part_type->allStringLiterals()
                        ? ConcatAnalyzer::concatLiterals(
                            $literal_prefixes,
                            ConcatAnalyzer::getLiteralValues($casted_part_type),
                        )
                        : null;

                    $literal_prefixes_extendable = $extended_prefixes !== null;
                    $literal_prefixes = $extended_prefixes ?? $literal_prefixes;
                }

                if ($tracks_contexts) {
                    $string_context = $string_context === null
                        ? StringContext::getForExpression($statements_analyzer, $part)
                        : $string_context->afterExpression($statements_analyzer, $part);
                }

                $single_part_type = $casted_part_type;
            } else {
                $refinements = StringRefinement::concat($refinements ?? 0, 0);
                $literal_string = null;
                $literal_prefixes_extendable = false;
            }
        }

        if ($statements_analyzer->getDataFlowGraphWithSuppressed()) {
            $statements_analyzer->node_data->setLiteralPrefixes($stmt, $known_prefixes ?? $literal_prefixes);
        }

        if ($tracks_contexts) {
            $statements_analyzer->node_data->setStringContext($stmt, $string_context ?? StringContext::getUnknown());
        }

        if ($has_never_part) {
            $stmt_type = Type::getNever();
        } elseif (count($stmt->parts) === 1 && $single_part_type !== null) {
            // e.g. "$int" is the same string as (string) $int
            $stmt_type = $single_part_type->setParentNodes($parent_nodes);
        } elseif ($literal_string !== null) {
            $stmt_type = new Union(
                [Type::getAtomicStringFromLiteral($literal_string)],
                ['parent_nodes' => $parent_nodes],
            );
        } elseif ($literal_prefixes_extendable && count($literal_prefixes) > 1) {
            // every part is a known literal string, so all of the string is
            $literal_types = [];

            foreach ($literal_prefixes as $literal_value) {
                $literal_types[] = Type::getAtomicStringFromLiteral($literal_value);
            }

            $stmt_type = new Union($literal_types, ['parent_nodes' => $parent_nodes]);
        } else {
            $stmt_type = ConcatAnalyzer::getTypeFromRefinements($refinements ?? 0)->setParentNodes($parent_nodes);
        }

        if ($from_type_variable) {
            $stmt_type = $stmt_type->setFromTypeVariable(true);
        }

        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        return true;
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
                    new CodeLocation($statements_analyzer->getSource(), $part),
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
        $contents = $statements_analyzer->getCodebase()->getFileContents($statements_analyzer->getFilePath());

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
