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
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Union;

use function array_all;
use function array_filter;
use function count;
use function intdiv;
use function max;
use function min;
use function strtolower;

use const ARRAY_FILTER_USE_KEY;
use const FILTER_FORCE_ARRAY;
use const FILTER_REQUIRE_ARRAY;
use const INPUT_SERVER;

/**
 * filter_input() and filter_input_array() read the request, as the superglobals do, through the filters of
 * filter_var().
 * What they give instead of an invalid value (`['options' => ['default' => ...]]`) isn't filtered, nor are the keys
 * of the arrays they give.
 *
 * @internal
 */
final class FilterInputTaints
{
    private const FUNCTIONS = [
        'filter_input' => ['type', 'var_name', 'filter', 'options'],
        'filter_input_array' => ['type', 'options', 'add_empty'],
        'filter_var' => ['value', 'filter', 'options'],
        'filter_var_array' => ['array', 'options', 'add_empty'],
    ];

    /** How many arrays in one another the keys are followed in */
    private const MAX_KEY_DEPTH = 3;

    /**
     * How many flows into the array filter_input_array() gives are kept apart: the taint resolution merges more (see
     * TaintFlowResolution), and takes them for those under another name
     */
    private const MAX_FLOWS = 12;

    public static function taintCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        Union $type,
        Context $context,
    ): Union {
        $function_id = strtolower($function_id);
        $params = self::FUNCTIONS[$function_id] ?? null;
        $graph = $params === null ? null : $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($params === null || $graph === null) {
            return $type;
        }

        $args = self::getArgTypes($statements_analyzer, $stmt->getArgs(), $params);

        if ($args === null) {
            // the flows of filter_var() and filter_var_array() then take the taints as they are (see its stub)
            return $function_id === 'filter_var' || $function_id === 'filter_var_array' ? $type : self::addSource(
                $graph,
                $statements_analyzer,
                $stmt,
                $function_id,
                $statements_analyzer->getCodebase()->getInputTaints(),
                $context,
                $type,
            );
        }

        return match ($function_id) {
            'filter_input' => self::taintInput($graph, $statements_analyzer, $stmt, $args, $context, $type),
            'filter_input_array' => self::taintInputArray($graph, $statements_analyzer, $stmt, $args, $context, $type),
            'filter_var_array' => self::taintVarArray($graph, $statements_analyzer, $stmt, $args, $type),
            default => self::taintVar($graph, $statements_analyzer, $stmt, $args, $type),
        };
    }

    /**
     * @param array<string, Union> $args
     */
    private static function taintVar(
        TaintFlowGraph $graph,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        array $args,
        Union $type,
    ): Union {
        $location = new CodeLocation($statements_analyzer->getSource(), $stmt);
        $options = $args['options'] ?? null;
        $type = self::addDefault($graph, 'filter_var', $location, $options, $type);
        $type = self::addCallback(
            $graph,
            $statements_analyzer,
            $location,
            'filter_var',
            $options,
            $args['value']->parent_nodes ?? [],
            $type,
        );

        return self::mayBeArray($args['options'] ?? null)
            ? self::addKeysOf($graph, $location, $args['value'] ?? null, $type)
            : $type;
    }

    /**
     * What filter_var_array() gives holds the values it is given through its `@psalm-flow`
     *
     * @param array<string, Union> $args
     */
    private static function taintVarArray(
        TaintFlowGraph $graph,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        array $args,
        Union $type,
    ): Union {
        $location = new CodeLocation($statements_analyzer->getSource(), $stmt);
        $definition = $args['options'] ?? null;
        $result = DataFlowNode::getForAssignment('filter_var_array', $location);
        $filters = self::getFilters($definition);

        if ($filters === null) {
            return self::addDefaults($graph, 'filter_var_array', $result, $location, $definition, null, $type);
        }

        foreach ($filters as $name => [, , , , $options]) {
            $type = self::addDefaults(
                $graph,
                'filter_var_array',
                $result,
                $location,
                $definition,
                (string) $name,
                $type,
            );

            $value_node = DataFlowNode::getForAssignment('filter_var_array[\'' . $name . '\']', $location);
            $graph->addNode($value_node);

            foreach ($args['array']->parent_nodes ?? [] as $parent_node) {
                $graph->addPath($parent_node, $value_node, 'arrayvalue-fetch-\'' . $name . '\'');
            }

            $value = self::addCallback(
                $graph,
                $statements_analyzer,
                $location,
                'filter_var_array[\'' . $name . '\']',
                $options,
                [$value_node->id => $value_node],
                $type->setParentNodes([]),
            );

            $type = self::addValue($graph, $value, $result, 'arrayvalue-assignment-\'' . $name . '\'', $type);
        }

        return $type;
    }

    /**
     * @param array<string, Union> $args
     */
    private static function taintInput(
        TaintFlowGraph $graph,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        array $args,
        Context $context,
        Union $type,
    ): Union {
        $codebase = $statements_analyzer->getCodebase();
        $input_taints = $codebase->getInputTaints();
        $location = new CodeLocation($statements_analyzer->getSource(), $stmt);
        $options = $args['options'] ?? null;

        $type = self::addDefault($graph, 'filter_input', $location, $options, $type);

        $names = $args['var_name'] ?? null;

        if (self::isServer($args)
            && $names !== null
            && $names->allStringLiterals()
            && array_all(
                $names->getLiteralStrings(),
                static fn(TLiteralString $name): bool => !ServerVariableTaints::isUserControlled($name->value),
            )
        ) {
            return $type;
        }

        if (self::mayBeArray($options)) {
            $type = self::addKeys(
                $graph,
                $statements_analyzer,
                $stmt,
                'filter_input',
                $input_taints,
                $context,
                $type,
                DataFlowNode::getForAssignment('filter_input', $location),
            );
        }

        $value = self::addSource(
            $graph,
            $statements_analyzer,
            $stmt,
            'filter_input',
            $input_taints & ~self::getRemovedTaints($codebase, $args['filter'] ?? null, $options),
            $context,
            $type->setParentNodes([]),
        );

        return self::addCallback(
            $graph,
            $statements_analyzer,
            $location,
            'filter_input',
            $options,
            $value->parent_nodes,
            $type->addParentNodes($value->parent_nodes),
        );
    }

    /**
     * @param array<string, Union> $args
     */
    private static function taintInputArray(
        TaintFlowGraph $graph,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        array $args,
        Context $context,
        Union $type,
    ): Union {
        $codebase = $statements_analyzer->getCodebase();
        $input_taints = $codebase->getInputTaints();
        $location = new CodeLocation($statements_analyzer->getSource(), $stmt);
        $definition = $args['options'] ?? null;
        $result = DataFlowNode::getForAssignment('filter_input_array', $location);
        $filters = self::getFilters($definition);

        if ($filters === null) {
            $type = self::addDefaults($graph, 'filter_input_array', $result, $location, $definition, null, $type);
            $type = self::addKeys(
                $graph,
                $statements_analyzer,
                $stmt,
                'filter_input_array',
                $input_taints,
                $context,
                $type,
                $result,
            );

            // the same filter for all, unless an array
            return self::addSource(
                $graph,
                $statements_analyzer,
                $stmt,
                'filter_input_array',
                $input_taints & ~self::getRemovedTaints($codebase, $definition, null),
                $context,
                $type,
            );
        }

        $graph->addNode($result);
        $sources = self::isServer($args)
            ? array_filter(
                $filters,
                static fn(int|string $name): bool => ServerVariableTaints::isUserControlled((string) $name),
                ARRAY_FILTER_USE_KEY,
            )
            : $filters;
        $key_depth = self::getKeyDepth($sources);
        $offset = 0;

        foreach ($filters as $name => [$filter, $flags, $is_flags_known, $may_be_array, $options]) {
            $type = self::addDefaults(
                $graph,
                'filter_input_array',
                $result,
                $location,
                $definition,
                (string) $name,
                $type,
            );

            if (!isset($sources[$name])) {
                continue;
            }

            // the ids of sources are lowercased, the names of variables are not
            $source_id = 'filter_input_array[\'' . $name . '\']#' . $offset++;
            $path_type = 'arrayvalue-assignment-\'' . $name . '\'';

            $value = self::addSource(
                $graph,
                $statements_analyzer,
                $stmt,
                $source_id,
                $input_taints & ~self::getRemovedTaints($codebase, $filter, $flags, $is_flags_known),
                $context,
                $type->setParentNodes([]),
            );

            $value = self::addCallback(
                $graph,
                $statements_analyzer,
                $location,
                $source_id,
                $options,
                $value->parent_nodes,
                $value,
            );

            $type = self::addValue($graph, $value, $result, $path_type, $type);

            if ($may_be_array) {
                $keys = DataFlowNode::getForAssignment($source_id, $location);
                self::addKeys(
                    $graph,
                    $statements_analyzer,
                    $stmt,
                    $source_id,
                    $input_taints,
                    $context,
                    $type,
                    $keys,
                    $key_depth,
                );
                $graph->addPath($keys, $result, $path_type);
            }
        }

        return $type->addParentNodes([$result->id => $result]);
    }

    /**
     * How many arrays in one another the keys are followed in, within MAX_FLOWS
     *
     * @param array<array-key, array{Union|null, Union|null, bool, bool, Union}> $filters
     * @psalm-pure
     */
    private static function getKeyDepth(array $filters): int
    {
        $arrays = 0;

        foreach ($filters as [, , , $may_be_array]) {
            if ($may_be_array) {
                $arrays++;
            }
        }

        return $arrays === 0
            ? self::MAX_KEY_DEPTH
            : max(1, min(self::MAX_KEY_DEPTH, intdiv(self::MAX_FLOWS - count($filters), $arrays)));
    }

    /**
     * @param array<string, Union> $args
     * @psalm-pure
     */
    private static function isServer(array $args): bool
    {
        return isset($args['type'])
            && $args['type']->isSingleIntLiteral()
            && $args['type']->getSingleIntLiteral()->value === INPUT_SERVER;
    }

    /**
     * Whether the options may have the filter give an array
     *
     * @psalm-pure
     */
    private static function mayBeArray(?Union $options): bool
    {
        foreach ($options?->getAtomicTypes() ?? [] as $atomic) {
            if ($atomic instanceof TLiteralInt) {
                if (($atomic->value & (FILTER_REQUIRE_ARRAY | FILTER_FORCE_ARRAY)) !== 0) {
                    return true;
                }
            } elseif ($atomic instanceof TKeyedArray) {
                if (isset($atomic->properties['flags'])
                    ? self::mayBeArray($atomic->properties['flags'])
                    : $atomic->fallback_params !== null
                ) {
                    return true;
                }
            } else {
                return true;
            }
        }

        return false;
    }

    /**
     * $type with sources of the keys of the array in $result, and of those in it
     */
    private static function addKeys(
        TaintFlowGraph $graph,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $source_id,
        int $taints,
        Context $context,
        Union $type,
        DataFlowNode $result,
        int $depth = self::MAX_KEY_DEPTH,
    ): Union {
        $keys = self::addSource(
            $graph,
            $statements_analyzer,
            $stmt,
            $source_id . ' keys',
            $taints,
            $context,
            $type->setParentNodes([]),
        );

        $graph->addNode($result);
        $location = new CodeLocation($statements_analyzer->getSource(), $stmt);

        foreach ($keys->parent_nodes as $key_node) {
            self::addKey($graph, $key_node, $source_id, $location, $result, $depth);
        }

        return $type->addParentNodes([$result->id => $result]);
    }

    /**
     * Makes $key a key of the array in $result, and of the arrays in it, up to $max_depth arrays in one another
     */
    private static function addKey(
        TaintFlowGraph $graph,
        DataFlowNode $key,
        string $id,
        CodeLocation $location,
        DataFlowNode $result,
        int $max_depth,
    ): void {
        $graph->addPath($key, $result, 'arraykey-assignment');

        $outer = $result;
        for ($depth = 2; $depth <= $max_depth; $depth++) {
            $inner = DataFlowNode::getForAssignment($id . ' keys at depth ' . $depth, $location);
            $graph->addNode($inner);
            $graph->addPath($key, $inner, 'arraykey-assignment');
            $graph->addPath($inner, $outer, 'arrayvalue-assignment');
            $outer = $inner;
        }
    }

    /**
     * $type with the keys of the array filtered
     */
    private static function addKeysOf(
        TaintFlowGraph $graph,
        CodeLocation $location,
        ?Union $value,
        Union $type,
    ): Union {
        if ($value === null || $value->parent_nodes === []) {
            return $type;
        }

        $key = DataFlowNode::getForAssignment('filter_var key', $location);
        $result = DataFlowNode::getForAssignment('filter_var keys', $location);
        $graph->addNode($key);
        $graph->addNode($result);

        foreach ($value->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $key, 'arraykey-fetch');
        }

        $outer_nodes = $value->parent_nodes;
        for ($depth = 2; $depth <= self::MAX_KEY_DEPTH; $depth++) {
            $inner = DataFlowNode::getForAssignment('filter_var value at depth ' . $depth, $location);
            $graph->addNode($inner);

            foreach ($outer_nodes as $outer_node) {
                $graph->addPath($outer_node, $inner, 'arrayvalue-fetch');
            }

            $graph->addPath($inner, $key, 'arraykey-fetch');
            $outer_nodes = [$inner];
        }

        self::addKey($graph, $key, 'filter_var', $location, $result, self::MAX_KEY_DEPTH);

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
     * $type with the values of $value under a key of the array in $result
     */
    private static function addValue(
        TaintFlowGraph $graph,
        Union $value,
        DataFlowNode $result,
        string $path_type,
        Union $type,
    ): Union {
        if ($value->parent_nodes === []) {
            return $type;
        }

        $graph->addNode($result);

        foreach ($value->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $result, $path_type);
        }

        return $type->addParentNodes([$result->id => $result]);
    }

    /**
     * $type with what the callback in the options (`['options' => $callback]`, for FILTER_CALLBACK) returns, which is
     * given the values in $value_nodes
     *
     * @param array<string, DataFlowNode> $value_nodes
     */
    private static function addCallback(
        TaintFlowGraph $graph,
        StatementsAnalyzer $statements_analyzer,
        CodeLocation $location,
        string $id,
        ?Union $options,
        array $value_nodes,
        Union $type,
    ): Union {
        foreach ($options?->getAtomicTypes() ?? [] as $atomic) {
            $callback = $atomic instanceof TKeyedArray ? $atomic->properties['options'] ?? null : null;

            if ($callback === null) {
                continue;
            }

            $values_node = DataFlowNode::getForAssignment($id . ' callback value', $location);
            $graph->addNode($values_node);

            foreach ($value_nodes as $value_node) {
                $graph->addPath($value_node, $values_node, '=');

                if (self::mayBeArray($options)) {
                    $graph->addPath($value_node, $values_node, 'arrayvalue-fetch');
                }
            }

            $type = $type->addParentNodes(FunctionCallReturnTypeFetcher::taintCallablesGiven(
                $statements_analyzer,
                $graph,
                $id . ' callback',
                $callback,
                $values_node,
                $location,
            ));
        }

        return $type;
    }

    /**
     * $type with what the definition of filter_input_array() or filter_var_array() gives as the default value of the
     * variable $name, or of any of them
     */
    private static function addDefaults(
        TaintFlowGraph $graph,
        string $id,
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
        $definition_node = DataFlowNode::getForAssignment($id . ' definition' . $key, $location);
        $graph->addNode($definition_node);

        foreach ($definition->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $definition_node, 'arrayvalue-fetch' . $key);
        }

        $defaults = self::addDefault(
            $graph,
            $id . $key,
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
     * The filters of the definition given to filter_input_array() or filter_var_array(), their flags, whether these
     * are known, whether they may have the filter give an array, and the whole of it, by the names of the variables;
     * null if it isn't a known one
     *
     * @return array<array-key, array{Union|null, Union|null, bool, bool, Union}>|null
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
                $flags = $options->properties['flags'] ?? null;
                $filters[$name] = [
                    $options->properties['filter'] ?? null,
                    $flags,
                    $flags !== null ? !$flags->possibly_undefined : $options->fallback_params === null,
                    self::mayBeArray($property),
                    $property,
                ];
            } else {
                $filters[$name] = [$property, null, true, !$property->allIntLiterals(), $property];
            }
        }

        return $filters;
    }

    /**
     * What the filter removes, as filter_var() does (see its stub)
     */
    private static function getRemovedTaints(
        Codebase $codebase,
        ?Union $filter,
        ?Union $flags,
        bool $is_flags_known = true,
    ): int {
        if ($filter === null || $filter->possibly_undefined) {
            return 0;
        }

        $storage = $codebase->functions->getStorage(null, 'filter_var');
        $types_by_param = [1 => $filter];

        if (!$is_flags_known) {
            $types_by_param[2] = null;
        } elseif ($flags !== null) {
            $types_by_param[2] = $flags;
        }

        return FunctionCallReturnTypeFetcher::getConditionallyRemovedTaints(
            $codebase,
            $storage,
            ConditionalTaintSinks::getTemplateResult($codebase, $storage, $types_by_param),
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
