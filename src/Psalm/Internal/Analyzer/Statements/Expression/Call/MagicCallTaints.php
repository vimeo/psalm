<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Type;
use Psalm\Type\Union;

/**
 * A call that __call() or __callStatic() implements, which is analyzed as a call of something else (a `@method`, a
 * method the caller can't access, a method nothing declares): its arguments are elements of the array given to
 * __call(), and it returns what the body of __call() returns.
 *
 * @internal
 */
final class MagicCallTaints
{
    /**
     * $type with the taints of what the call returns
     *
     * @param lowercase-string $magic_method_name
     */
    public static function taintCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $stmt,
        string $fq_class_name,
        string $magic_method_name,
        ?Union $type,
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

        $name_type = $stmt->name instanceof PhpParser\Node\Identifier ? Type::getString($stmt->name->name) : null;

        foreach (self::getClasses($statements_analyzer, $fq_class_name, $magic_method_name) as $class_name) {
            $node = $codebase->addTaintedCall(
                $class_name . '::' . $magic_method_name,
                [[], [$arguments_node]],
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
     * The class the magic method is called on, and those extending it that override it, which the object may be one of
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

        if (!$codebase->classlike_storage_provider->has($fq_class_name)
            || !$codebase->methods->getDeclaringMethodId(new MethodIdentifier($fq_class_name, $magic_method_name))
        ) {
            return [];
        }

        $class_names = [$fq_class_name];

        foreach ($codebase->classlike_storage_provider->get($fq_class_name)->dependent_classlikes as $name_lc => $_) {
            $storage = $codebase->classlike_storage_provider->has($name_lc)
                ? $codebase->classlike_storage_provider->get($name_lc)
                : null;

            if ($storage && isset($storage->methods[$magic_method_name])) {
                $class_names[] = $storage->name;
            }
        }

        return $class_names;
    }
}
