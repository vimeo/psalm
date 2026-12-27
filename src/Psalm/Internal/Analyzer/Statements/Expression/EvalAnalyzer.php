<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\NarrowedTaints;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Issue\ForbiddenCode;
use Psalm\Issue\ImpureFunctionCall;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Psalm\Type\TaintKind;

/**
 * @internal
 */
final class EvalAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Eval_ $stmt,
        Context $context,
    ): void {
        $was_inside_call = $context->inside_call;
        $context->inside_call = true;
        ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context);
        $context->inside_call = $was_inside_call;

        $codebase = $statements_analyzer->codebase;

        $expr_type = $statements_analyzer->node_data->getType($stmt->expr);

        if ($expr_type && $expr_type->parent_nodes && $statements_analyzer->taint_flow_graph) {
            $statements_analyzer->addValueSink(
                $stmt,
                $context,
                $expr_type,
                DataFlowNode::getForCallableArg(
                    'builtin',
                    'eval',
                    0,
                    new CodeLocation($statements_analyzer, $stmt->expr),
                    TaintKind::INPUT_EVAL,
                ),
                'arg',
            );
        }

        if (isset($codebase->config->forbidden_functions['eval'])) {
            IssueBuffer::maybeAdd(
                new ForbiddenCode(
                    $codebase->config->forbidden_function_messages['eval']
                        ?? 'You have forbidden the use of eval',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $statements_analyzer->signalMutation(
            Capabilities::ALL,
            $context,
            'eval',
            ImpureFunctionCall::class,
            $stmt,
        );

        $context->check_classes = false;
        $context->check_variables = false;

        // the evaluated code can write any variable
        NarrowedTaints::forgetAll($context);
    }
}
