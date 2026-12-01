<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type\Union;

use function array_slice;
use function count;

/**
 * func_get_args() and func_get_arg() give the parameters of the function-like they are called in, as they are then, and
 * the arguments it was given after those.
 *
 * @internal
 */
final class FuncGetArgsTaints
{
    /**
     * The arguments of a call after the parameters of the function-like, if it calls func_get_args() or the like
     *
     * @param array<int, PhpParser\Node\Arg> $args
     */
    public static function taintArguments(
        StatementsAnalyzer $statements_analyzer,
        string $cased_body_id,
        FunctionLikeStorage $storage,
        array $args,
        ?CodeLocation $specialization_location,
        ?MethodIdentifier $method_id = null,
    ): void {
        $graph = $storage->variadic ? $statements_analyzer->getTaintFlowGraphWithSuppressed() : null;
        $param_count = count($storage->params);

        if ($graph === null || ($param_count > 0 && $storage->params[$param_count - 1]->is_variadic)) {
            return;
        }

        $has_unpacked_arg = false;

        foreach ($args as $offset => $arg) {
            $has_unpacked_arg = $has_unpacked_arg || $arg->unpack;

            if ($offset < $param_count && !$has_unpacked_arg) {
                continue;
            }

            $parent_nodes = $statements_analyzer->node_data->getType($arg->value)->parent_nodes ?? [];

            if ($parent_nodes === []) {
                continue;
            }

            $extra_node = self::getExtraNodeOfCall(
                $statements_analyzer,
                $cased_body_id,
                $storage,
                $specialization_location,
                $method_id,
            );
            $argument_node = DataFlowNode::getForAssignment(
                'argument after the parameters of ' . $cased_body_id,
                new CodeLocation($statements_analyzer->getSource(), $arg->value),
            );
            $graph->addNode($extra_node);
            $graph->addNode($argument_node);
            $graph->addPath($argument_node, $extra_node, 'arg');

            foreach ($parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $argument_node, $arg->unpack ? 'arrayvalue-fetch' : 'arg');
            }
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function getBodyId(
        StatementsAnalyzer $statements_analyzer,
        MethodIdentifier|string|null $function_id,
        FunctionLikeStorage $storage,
    ): ?string {
        return $function_id instanceof MethodIdentifier
            ? FunctionLikeAnalyzer::getCasedBodyMethodId($statements_analyzer->getCodebase(), $function_id)
            : $storage->cased_name;
    }

    /**
     * $type with what a call of func_get_args() or func_get_arg() gives
     */
    public static function taintResult(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        Context $context,
        Union $type,
    ): Union {
        $source = $statements_analyzer->getSource();

        if (($function_id !== 'func_get_args' && $function_id !== 'func_get_arg')
            || !$source instanceof FunctionLikeAnalyzer
            || $source->body_taint_id === null
            || ($graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()) === null
        ) {
            return $type;
        }

        $storage = $source->getFunctionLikeStorage($statements_analyzer);
        $node = DataFlowNode::getForAssignment($function_id, new CodeLocation($source, $stmt));
        $graph->addNode($node);

        $position = $function_id === 'func_get_arg' ? self::getPosition($statements_analyzer, $stmt) : null;
        $params = $position === null ? $storage->params : array_slice($storage->params, $position, 1, true);

        foreach ($params as $offset => $param) {
            foreach ($context->vars_in_scope['$' . $param->name]->parent_nodes ?? [] as $parent_node) {
                // the arguments of a variadic parameter are the values of the last one
                $path_type = match (true) {
                    $function_id === 'func_get_arg' => $param->is_variadic ? 'arrayvalue-fetch' : '=',
                    $param->is_variadic => '=',
                    default => 'arrayvalue-assignment-\'' . $offset . '\'',
                };

                $graph->addPath($parent_node, $node, $path_type);
            }
        }

        if ($position === null || !isset($storage->params[$position])) {
            $extra_node = self::getExtraNode($source->body_taint_id, $storage, null);
            $graph->addNode($extra_node);
            $graph->addPath(
                $extra_node,
                $node,
                $function_id === 'func_get_args' ? 'arrayvalue-assignment' : '=',
            );

            $last_param = $storage->params === [] ? null : $storage->params[count($storage->params) - 1];

            if ($position !== null && $last_param !== null && $last_param->is_variadic) {
                foreach ($context->vars_in_scope['$' . $last_param->name]->parent_nodes ?? [] as $parent_node) {
                    $graph->addPath($parent_node, $node, 'arrayvalue-fetch');
                }
            }
        }

        return $type->addParentNodes([$node->id => $node]);
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getPosition(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
    ): ?int {
        $arg = $stmt->getArgs()[0] ?? null;
        $type = $arg && !$arg->unpack ? $statements_analyzer->node_data->getType($arg->value) : null;

        return $type && $type->isSingleIntLiteral() ? $type->getSingleIntLiteral()->value : null;
    }

    /**
     * getExtraNode(), in the body of an inherited method analyzed for the class of the object, if it is (see
     * InheritedMethodTaints)
     */
    private static function getExtraNodeOfCall(
        StatementsAnalyzer $statements_analyzer,
        string $cased_body_id,
        FunctionLikeStorage $storage,
        ?CodeLocation $specialization_location,
        ?MethodIdentifier $method_id,
    ): DataFlowNode {
        $declaring_method_id = $method_id
            ? $statements_analyzer->getCodebase()->methods->getDeclaringMethodId($method_id)
            : null;

        if (!$method_id || !$declaring_method_id) {
            return self::getExtraNode($cased_body_id, $storage, $specialization_location);
        }

        return InheritedMethodTaints::withMethodSuffix(
            $declaring_method_id,
            InheritedMethodTaints::getBodySuffix(
                $statements_analyzer,
                $method_id->fq_class_name,
                $declaring_method_id,
            ),
            static fn(): DataFlowNode => self::getExtraNode($cased_body_id, $storage, $specialization_location),
        );
    }

    /**
     * The node of the arguments after the parameters, specialized to the call like the parameters
     *
     * @psalm-capabilities read-props
     */
    private static function getExtraNode(
        string $cased_body_id,
        FunctionLikeStorage $storage,
        ?CodeLocation $specialization_location,
    ): DataFlowNode {
        return DataFlowNode::getForVariadicArguments(
            DataFlowNode::getForMethodArgument(
                $cased_body_id,
                count($storage->params),
                $storage,
                $specialization_location,
            ),
        );
    }
}
