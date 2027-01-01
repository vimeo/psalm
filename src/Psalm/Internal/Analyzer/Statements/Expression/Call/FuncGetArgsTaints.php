<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type\Union;

use function array_any;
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
     * The arguments of a call after the parameters of the function-like, and of the methods overriding it, that call
     * func_get_args() or the like
     *
     * @param MethodIdentifier|string|null $function_id the method called, or the cased id of the function
     * @param array<int, PhpParser\Node\Arg> $args
     */
    public static function taintArguments(
        StatementsAnalyzer $statements_analyzer,
        MethodIdentifier|string|null $function_id,
        FunctionLikeStorage $storage,
        array $args,
        ?CodeLocation $specialization_location,
    ): void {
        $graph = $args === [] ? null : $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph === null) {
            return;
        }

        $method_id = $function_id instanceof MethodIdentifier ? $function_id : null;
        $overrides = $method_id !== null && $method_id->method_name !== '__construct'
            ? self::getVariadicOverrides($statements_analyzer->codebase, $graph, $method_id, $args)
            : [];

        // almost no function-like calls func_get_args(): what follows isn't computed for the calls of the others
        if (($storage->flags & FunctionLikeStorage::VARIADIC) === 0 && $overrides === []) {
            return;
        }

        $cased_body_id = self::getBodyId($statements_analyzer, $function_id);

        if ($cased_body_id === null) {
            return;
        }

        if (($storage->flags & FunctionLikeStorage::VARIADIC) !== 0) {
            self::taintExtraArguments(
                $statements_analyzer,
                $graph,
                $cased_body_id,
                $storage,
                $args,
                self::getExtraNodeOfCall(
                    $statements_analyzer,
                    $cased_body_id,
                    $storage,
                    $specialization_location,
                    $method_id,
                ),
            );
        }

        self::taintArgumentsOfOverrides($statements_analyzer, $graph, $overrides, $args);
    }

    /**
     * @param array<int, PhpParser\Node\Arg> $args
     */
    private static function taintExtraArguments(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        string $cased_body_id,
        FunctionLikeStorage $storage,
        array $args,
        DataFlowNode $extra_node,
    ): void {
        $param_count = count($storage->params);

        if ($param_count > 0 && ($storage->params[$param_count - 1]->flags & FunctionLikeParameter::IS_VARIADIC) !== 0) {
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

            $argument_node = DataFlowNode::getForAssignment(
                'argument after the parameters of ' . $cased_body_id,
                new CodeLocation($statements_analyzer, $arg->value),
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
     * The overrides a virtual call may run (see ArgumentAnalyzer::getDispatchNodes())
     *
     * @param array<string, MethodStorage> $overrides see getVariadicOverrides()
     * @param array<int, PhpParser\Node\Arg> $args
     */
    private static function taintArgumentsOfOverrides(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $overrides,
        array $args,
    ): void {
        $codebase = $statements_analyzer->codebase;

        foreach ($overrides as $cased_body_id => $storage) {
            $specialization_location = $storage->location
                && TaintFlowGraph::isCallSpecialized($graph, $codebase, $storage, $storage->location)
                    ? $storage->location
                    : null;

            self::taintExtraArguments(
                $statements_analyzer,
                $graph,
                $cased_body_id,
                $storage,
                $args,
                self::getExtraNode($cased_body_id, $storage, $specialization_location),
            );
        }
    }

    /**
     * The methods calling func_get_args() or the like that a call may run instead of $method_id, by the id of their
     * body
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array<string, MethodStorage>
     */
    private static function getVariadicOverrides(
        Codebase $codebase,
        TaintFlowGraph $graph,
        MethodIdentifier $method_id,
        array $args,
    ): array {
        $overrides = $graph->getVariadicOverrides((string) $method_id);

        // a call naming its class (parent::, self::, A::) runs that method only
        if ($overrides === []
            || !$codebase->classlike_storage_provider->has($method_id->fq_class_name)
            || array_any(
                $args,
                static fn(PhpParser\Node\Arg $arg): bool
                    => $arg->value->getAttribute(ArgumentAnalyzer::NON_VIRTUAL_CALL_ATTRIBUTE) === true,
            )
        ) {
            return [];
        }

        if ($overrides !== null) {
            return $overrides;
        }

        $overrides = [];
        $appearing_method_id = (string) $codebase->methods->getAppearingMethodId($method_id);
        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);

        foreach ($class_storage->dependent_classlikes as $dependent_classlike_lc => $_) {
            $dependent_method_id = new MethodIdentifier($dependent_classlike_lc, $method_id->method_name);
            $declaring_method_id = $codebase->methods->getDeclaringMethodId($dependent_method_id);

            if ($declaring_method_id === null
                || !$codebase->methods->hasStorage($declaring_method_id)
                || (string) $codebase->methods->getAppearingMethodId($dependent_method_id) === $appearing_method_id
            ) {
                continue;
            }

            $storage = $codebase->methods->getStorage($declaring_method_id);

            if (($storage->flags & FunctionLikeStorage::VARIADIC) !== 0) {
                $overrides[FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $dependent_method_id)] ??= $storage;
            }
        }

        $graph->addVariadicOverrides((string) $method_id, $overrides);

        return $overrides;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getBodyId(
        StatementsAnalyzer $statements_analyzer,
        MethodIdentifier|string|null $function_id,
    ): ?string {
        if (!$function_id instanceof MethodIdentifier) {
            return $function_id;
        }

        $codebase = $statements_analyzer->codebase;

        // a method only a provider or an annotation declares has no body
        return $codebase->methods->getDeclaringMethodId($function_id) === null
            ? null
            : FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $function_id);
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
            if (($param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0) {
                self::addVariadicArguments($graph, $source->body_taint_id, $storage, $offset, $node, $function_id);

                continue;
            }

            foreach ($context->vars_in_scope['$' . $param->name]->parent_nodes ?? [] as $parent_node) {
                $graph->addPath(
                    $parent_node,
                    $node,
                    $function_id === 'func_get_arg' ? '=' : 'arrayvalue-assignment-\'' . $offset . '\'',
                );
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

            $last_offset = count($storage->params) - 1;

            if ($position !== null && $last_offset >= 0 && ($storage->params[$last_offset]->flags & FunctionLikeParameter::IS_VARIADIC) !== 0) {
                self::addVariadicArguments(
                    $graph,
                    $source->body_taint_id,
                    $storage,
                    $last_offset,
                    $node,
                    $function_id,
                );
            }
        }

        return $type->addParentNodes([$node->id => $node]);
    }

    /**
     * The arguments a variadic parameter was given, whatever it holds now
     */
    private static function addVariadicArguments(
        TaintFlowGraph $graph,
        string $cased_body_id,
        FunctionLikeStorage $storage,
        int $offset,
        DataFlowNode $node,
        string $function_id,
    ): void {
        $param_node = DataFlowNode::getForMethodArgument($cased_body_id, $offset, $storage);

        foreach ([$param_node, DataFlowNode::getForVariadicArguments($param_node)] as $arguments_node) {
            $graph->addNode($arguments_node);
            $graph->addPath(
                $arguments_node,
                $node,
                $function_id === 'func_get_args' ? 'arrayvalue-assignment' : '=',
            );
        }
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
            ? $statements_analyzer->codebase->methods->getDeclaringMethodId($method_id)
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
