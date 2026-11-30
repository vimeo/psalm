<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\ConditionalTaintSinks;
use Psalm\Internal\Codebase\InternalTaintSourceMap;
use Psalm\Internal\Codebase\ServerVariableTaints;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Union;

use function array_all;

use const INPUT_SERVER;

/**
 * filter_input() and filter_input_array() read the request, as the superglobals do, through the filters of
 * filter_var().
 * What they give instead of an invalid value (`['options' => ['default' => ...]]`) isn't filtered.
 *
 * @internal
 */
final class FilterInputTaints
{
    private const FUNCTIONS = [
        'filter_input' => ['type', 'var_name', 'filter', 'options'],
        'filter_input_array' => ['type', 'options', 'add_empty'],
        'filter_var' => ['value', 'filter', 'options'],
    ];

    public static function taintCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        Union $type,
        Context $context,
    ): Union {
        $params = self::FUNCTIONS[$function_id] ?? null;
        $graph = $params === null ? null : $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($params === null || $graph === null) {
            return $type;
        }

        $codebase = $statements_analyzer->getCodebase();
        $input_taints = $codebase->getInputTaints();
        $args = self::getArgTypes($statements_analyzer, $stmt->getArgs(), $params);

        if ($args === null) {
            // the flows of filter_var() then take the taints as they are (see its stub)
            if ($function_id === 'filter_var') {
                return $type;
            }

            return self::addSource(
                $graph,
                $statements_analyzer,
                $stmt,
                $function_id,
                $input_taints,
                $context,
                $type,
            );
        }

        $location = new CodeLocation($statements_analyzer->getSource(), $stmt);

        if ($function_id !== 'filter_input_array') {
            $type = self::addDefault($graph, $function_id, $location, $args['options'] ?? null, $type);
        }

        if ($function_id === 'filter_var') {
            return $type;
        }

        $is_server = isset($args['type'])
            && $args['type']->isSingleIntLiteral()
            && $args['type']->getSingleIntLiteral()->value === INPUT_SERVER;

        if ($function_id === 'filter_input') {
            $names = $args['var_name'] ?? null;

            if ($is_server
                && $names !== null
                && $names->allStringLiterals()
                && array_all(
                    $names->getLiteralStrings(),
                    static fn(TLiteralString $name): bool => !ServerVariableTaints::isUserControlled($name->value),
                )
            ) {
                return $type;
            }

            return self::addSource(
                $graph,
                $statements_analyzer,
                $stmt,
                $function_id,
                $input_taints & ~self::getRemovedTaints($codebase, $args['filter'] ?? null, $args['options'] ?? null),
                $context,
                $type,
            );
        }

        $filters = self::getFilters($args['options'] ?? null);

        $result = DataFlowNode::getForAssignment($function_id, $location);

        if ($filters === null) {
            $type = self::addDefaults($graph, $result, $location, $args['options'] ?? null, null, $type);

            // the same filter for all, unless an array
            return self::addSource(
                $graph,
                $statements_analyzer,
                $stmt,
                $function_id,
                $input_taints & ~self::getRemovedTaints($codebase, $args['options'] ?? null, null),
                $context,
                $type,
            );
        }

        $graph->addNode($result);

        foreach ($filters as $name => [$filter, $flags]) {
            $type = self::addDefaults($graph, $result, $location, $args['options'] ?? null, (string) $name, $type);

            if ($is_server && !ServerVariableTaints::isUserControlled((string) $name)) {
                continue;
            }

            $value = self::addSource(
                $graph,
                $statements_analyzer,
                $stmt,
                $function_id . '[\'' . $name . '\']',
                $input_taints & ~self::getRemovedTaints($codebase, $filter, $flags),
                $context,
                new Union([...$type->getAtomicTypes()]),
            );

            foreach ($value->parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $result, 'arrayvalue-assignment-\'' . $name . '\'');
            }
        }

        return $type->addParentNodes([$result->id => $result]);
    }

    /**
     * $type with what the options give as the default value
     */
    private static function addDefault(
        TaintFlowGraph $graph,
        string $id,
        CodeLocation $location,
        ?Union $options,
        Union $type,
    ): Union {
        if ($options === null || $options->parent_nodes === []) {
            return $type;
        }

        $options_node = DataFlowNode::getForAssignment($id . ' options', $location);
        $default_node = DataFlowNode::getForAssignment($id . ' default', $location);
        $graph->addNode($options_node);
        $graph->addNode($default_node);

        foreach ($options->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $options_node, 'arrayvalue-fetch-\'options\'');
        }

        $graph->addPath($options_node, $default_node, 'arrayvalue-fetch-\'default\'');

        return $type->addParentNodes([$default_node->id => $default_node]);
    }

    /**
     * $type with what the definition of filter_input_array() gives as the default value of the variable $name, or of
     * any of them
     */
    private static function addDefaults(
        TaintFlowGraph $graph,
        DataFlowNode $result,
        CodeLocation $location,
        ?Union $definition,
        ?string $name,
        Union $type,
    ): Union {
        if ($definition === null || $definition->parent_nodes === []) {
            return $type;
        }

        $key = $name === null ? '' : '-\'' . $name . '\'';
        $definition_node = DataFlowNode::getForAssignment('filter_input_array definition' . $key, $location);
        $graph->addNode($definition_node);

        foreach ($definition->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $definition_node, 'arrayvalue-fetch' . $key);
        }

        $defaults = self::addDefault(
            $graph,
            'filter_input_array' . $key,
            $location,
            $definition->setParentNodes([$definition_node->id => $definition_node]),
            $definition->setParentNodes([]),
        );

        $graph->addNode($result);
        foreach ($defaults->parent_nodes as $default_node) {
            $graph->addPath($default_node, $result, 'arrayvalue-assignment' . $key);
        }

        return $type->addParentNodes([$result->id => $result]);
    }

    /**
     * The types of the arguments by the names of the parameters, null if which parameters they are given to isn't known
     *
     * @param list<PhpParser\Node\Arg> $args
     * @param list<string> $params
     * @return array<string, Union>|null
     * @psalm-capabilities read-props
     */
    private static function getArgTypes(StatementsAnalyzer $statements_analyzer, array $args, array $params): ?array
    {
        $types = [];

        foreach ($args as $i => $arg) {
            $name = $arg->name->name ?? $params[$i] ?? null;
            $type = $statements_analyzer->node_data->getType($arg->value);

            if ($arg->unpack || $name === null || $type === null) {
                return null;
            }

            $types[$name] = $type;
        }

        return $types;
    }

    /**
     * The filters of the definition given to filter_input_array(), and their flags, by the names of the variables; null
     * if it isn't a known one
     *
     * @return array<array-key, array{Union|null, Union|null}>|null
     * @psalm-pure
     */
    private static function getFilters(?Union $definition): ?array
    {
        if ($definition === null || !$definition->isSingleAtomic()) {
            return null;
        }

        $array = $definition->getSingleAtomic();

        if (!$array instanceof TKeyedArray || $array->fallback_params !== null) {
            return null;
        }

        $filters = [];

        foreach ($array->properties as $name => $property) {
            $options = $property->isSingleAtomic() ? $property->getSingleAtomic() : null;

            if ($options instanceof TKeyedArray) {
                $filter = $options->properties['filter'] ?? null;
                $filters[$name] = [$filter, $options->properties['flags'] ?? null];
            } else {
                $filters[$name] = [$property, null];
            }
        }

        return $filters;
    }

    /**
     * What the filter removes, as filter_var() does (see its stub)
     */
    private static function getRemovedTaints(Codebase $codebase, ?Union $filter, ?Union $flags): int
    {
        if ($filter === null || $filter->possibly_undefined) {
            return 0;
        }

        $storage = $codebase->functions->getStorage(null, 'filter_var');
        $types_by_param = [1 => $filter];

        if ($flags !== null) {
            $types_by_param[2] = $flags;
        }

        return FunctionCallReturnTypeFetcher::getConditionallyRemovedTaints(
            $codebase,
            $storage,
            ConditionalTaintSinks::getTemplateResult($storage, $types_by_param),
        );
    }

    private static function addSource(
        TaintFlowGraph $graph,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $source_id,
        int $taints,
        Context $context,
        Union $type,
    ): Union {
        return $taints === 0
            ? $type
            : InternalTaintSourceMap::addSource(
                $graph,
                $statements_analyzer,
                $stmt,
                $source_id,
                $taints,
                $context,
                $type,
            );
    }
}
