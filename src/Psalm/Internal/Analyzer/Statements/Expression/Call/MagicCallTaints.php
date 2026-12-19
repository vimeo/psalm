<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\Codebase\TaintedCall;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Union;

use function array_values;
use function count;
use function max;
use function strtolower;

/**
 * A call that __call() or __callStatic() implements, which is analyzed as a call of something else (a `@method`, a
 * method the caller can't access, a method nothing declares, a method named by a value): its name is the first argument
 * of __call(), its arguments are elements of the array given as the second, and it returns what the body of __call()
 * returns.
 *
 * @internal
 */
final class MagicCallTaints
{
    /**
     * $type with the taints of what the call returns
     *
     * @param lowercase-string $magic_method_name
     * @param array<string, DataFlowNode> $receiver_nodes the nodes of the object the call is made on
     */
    public static function taintCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $stmt,
        string $fq_class_name,
        string $magic_method_name,
        ?Union $type,
        array $receiver_nodes,
    ): ?Union {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph === null || $stmt->isFirstClassCallable()) {
            return $type;
        }

        $codebase = $statements_analyzer->getCodebase();
        $location = new CodeLocation($statements_analyzer->getSource(), $stmt);
        $arguments_node = DataFlowNode::getForAssignment('arguments of ' . $magic_method_name, $location);
        $graph->addNode($arguments_node);

        $position = 0;

        foreach ($stmt->getArgs() as $arg) {
            $parent_nodes = $statements_analyzer->node_data->getType($arg->value)->parent_nodes ?? [];
            $path_type = 'arrayvalue-assignment';

            if ($arg->unpack) {
                // any of the following arguments
                $position = null;
                $element_node = DataFlowNode::getForAssignment(
                    'unpacked argument of ' . $magic_method_name,
                    new CodeLocation($statements_analyzer->getSource(), $arg->value),
                );
                $graph->addNode($element_node);

                foreach ($parent_nodes as $parent_node) {
                    $graph->addPath($parent_node, $element_node, 'arrayvalue-fetch');
                }

                $parent_nodes = [$element_node->id => $element_node];
            } elseif ($arg->name !== null) {
                $path_type .= '-\'' . $arg->name->name . '\'';
            } elseif ($position !== null) {
                $path_type .= '-\'' . $position++ . '\'';
            }

            foreach ($parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $arguments_node, $path_type);
            }
        }

        $name_type = $stmt->name instanceof PhpParser\Node\Identifier
            ? Type::getString($stmt->name->name)
            : $statements_analyzer->node_data->getType($stmt->name);

        foreach (self::getClasses($statements_analyzer, $fq_class_name, $magic_method_name) as $class_name) {
            $magic_method_id = $class_name . '::' . $magic_method_name;

            $receiver_node = $codebase->getTaintReceiverNode($statements_analyzer, $magic_method_id, $location);

            if ($receiver_node !== null) {
                $graph->addNode($receiver_node);

                foreach ($receiver_nodes as $node) {
                    $graph->addPath($node, $receiver_node, '=');
                }
            }

            $node = $codebase->addTaintedCall(
                $magic_method_id,
                [array_values($name_type->parent_nodes ?? []), [$arguments_node]],
                $name_type ? [0 => $name_type] : [],
                $location,
                $statements_analyzer,
            );

            if ($node !== null) {
                $type = ($type ?? Type::getMixed())->addParentNodes([$node->id => $node]);
            }
        }

        return $type;
    }

    /**
     * The node of what the call of $method_id returns, wired as Psalm wires a call of PHP code of it (see
     * TaintedCall::wire()), for the call of a `@method` that `__call()` or `__callStatic()` forwards to $method_id, the
     * method of a mixin. An argument goes to the parameter of $method_id taking it if that parameter has the offset,
     * the name and the variadic-ness of the `@method` parameter taking it; another goes nowhere, and no condition on
     * the parameter it is given to decides a conditional sink or escape. Nothing unless the mixin declares $method_id
     * public: the magic method forwarding the call can't call another.
     *
     * @return array<string, DataFlowNode>
     */
    public static function taintForwardedCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $stmt,
        MethodIdentifier $method_id,
        MethodStorage $pseudo_method_storage,
    ): array {
        $codebase = $statements_analyzer->getCodebase();
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);
        $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

        if ($graph === null || $declaring_method_id === null || $appearing_method_id === null) {
            return [];
        }

        $storage = $codebase->methods->getStorage($declaring_method_id);
        // the visibility a `use` adaptation gives to a trait method
        $visibility = $codebase->classlike_storage_provider->get($appearing_method_id->fq_class_name)
            ->trait_visibility_map[$appearing_method_id->method_name] ?? $storage->visibility;

        if ($visibility !== ClassLikeAnalyzer::VISIBILITY_PUBLIC) {
            return [];
        }

        $params = $storage->params;
        $pseudo_params = $pseudo_method_storage->params;
        $argument_nodes = [];
        $argument_types = [];
        $undecided_params = [];
        $position = 0;

        foreach ($stmt->getArgs() as $arg) {
            // it may fill any parameter from its position on
            if ($arg->unpack) {
                for ($offset = $position; $offset < count($params); $offset++) {
                    $undecided_params[$offset] = true;
                }

                continue;
            }

            if ($arg->name === null) {
                $key = $position++;
                $pseudo_offset = TaintedCall::getParameterOffset($pseudo_method_storage, $key);
                $offset = TaintedCall::getParameterOffset($storage, $key);
            } else {
                $pseudo_offset = TaintStore::getParamOffset($pseudo_method_storage, $arg->name->name);
                $offset = TaintStore::getParamOffset($storage, $arg->name->name);
                $key = $offset;

                // the variadic parameter takes it after the arguments before it
                if ($offset !== null && $params[$offset]->is_variadic) {
                    $key = max($position, $offset);
                    $position = $key + 1;
                }
            }

            if ($offset === null || $key === null) {
                continue;
            }

            $type = $statements_analyzer->node_data->getType($arg->value);
            $pseudo_param = $pseudo_offset !== null ? $pseudo_params[$pseudo_offset] : null;

            if ($type !== null
                && $pseudo_param !== null
                && $pseudo_offset === $offset
                && $pseudo_param->name === $params[$offset]->name
                && $pseudo_param->is_variadic === $params[$offset]->is_variadic
            ) {
                $argument_nodes[$key] = array_values($type->parent_nodes);
                $argument_types[$key] = $type;

                // an unpacked argument before it can't give this parameter another value
                if (!$params[$offset]->is_variadic) {
                    unset($undecided_params[$offset]);
                }
            } else {
                $undecided_params[$offset] = true;
            }
        }

        $node = TaintedCall::wire(
            $codebase,
            $graph,
            FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $method_id),
            $storage,
            $argument_nodes,
            $argument_types,
            new CodeLocation($statements_analyzer->getSource(), $stmt),
            $undecided_params,
            $method_id,
        );

        return [$node->id => $node];
    }

    /**
     * The classes whose magic method the call may run: the one it is called on, and those extending or implementing
     * it, which the object may be one of, that have another one
     *
     * @param lowercase-string $magic_method_name
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private static function getClasses(
        StatementsAnalyzer $statements_analyzer,
        string $fq_class_name,
        string $magic_method_name,
    ): array {
        $codebase = $statements_analyzer->getCodebase();

        if (!$codebase->classlike_storage_provider->has($fq_class_name)) {
            return [];
        }

        $class_names = [];
        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

        foreach ([strtolower($fq_class_name) => true] + $class_storage->dependent_classlikes as $name_lc => $_) {
            $appearing_method_id = $codebase->methods->getAppearingMethodId(
                new MethodIdentifier($name_lc, $magic_method_name),
            );

            if ($appearing_method_id !== null && $codebase->classlike_storage_provider->has($name_lc)) {
                $class_names[(string) $appearing_method_id] ??= $codebase->classlike_storage_provider
                    ->get($name_lc)
                    ->name;
            }
        }

        return array_values($class_names);
    }
}
