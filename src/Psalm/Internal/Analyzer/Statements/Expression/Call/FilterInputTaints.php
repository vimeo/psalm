<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\ConditionalTaintSinks;
use Psalm\Internal\Codebase\InternalTaintSourceMap;
use Psalm\Internal\Codebase\ServerVariableTaints;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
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

    /**
     * @param array<string, Union> $args the types of the arguments, by the names of the parameters
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly TaintFlowGraph $graph,
        private readonly StatementsAnalyzer $statements_analyzer,
        private readonly PhpParser\Node\Expr\FuncCall $stmt,
        private readonly Context $context,
        private readonly CodeLocation $location,
        private readonly int $input_taints,
        private readonly array $args,
    ) {
    }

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

        $call = new self(
            $graph,
            $statements_analyzer,
            $stmt,
            $context,
            new CodeLocation($statements_analyzer, $stmt),
            $statements_analyzer->codebase->getInputTaints(),
            $args ?? [],
        );

        if ($args === null) {
            // the flows of filter_var() and filter_var_array() then take the taints as they are (see its stub)
            return $function_id === 'filter_var' || $function_id === 'filter_var_array'
                ? $type
                : $type->addParentNodes($call->addSource($function_id, $call->input_taints));
        }

        return $type->addParentNodes(match ($function_id) {
            'filter_input' => $call->taintInput(),
            'filter_input_array' => $call->taintInputArray(),
            'filter_var_array' => $call->taintVarArray($type),
            default => $call->taintVar(),
        });
    }

    /**
     * Whether taintCall() gives the values filter_var_array() returns the taints the filters leave, which
     * dictionaries/InternalTaintFlowMap.php would give it as they are
     *
     * @param list<PhpParser\Node\Arg> $args
     * @psalm-capabilities read-props
     */
    public static function filtersVarArray(StatementsAnalyzer $statements_analyzer, array $args): bool
    {
        $types = self::getArgTypes($statements_analyzer, $args, self::FUNCTIONS['filter_var_array']);
        $definition = $types['options'] ?? null;

        return $definition !== null
            && ($definition->allIntLiterals() || self::getDefinedVariables($definition) !== null);
    }

    /**
     * @return array<string, DataFlowNode>
     */
    private function taintVar(): array
    {
        $options = $this->args['options'] ?? null;
        $value_nodes = $this->args['value']->parent_nodes ?? [];

        return $this->addDefault('filter_var', $options->parent_nodes ?? [])
            + $this->addCallback('filter_var', $options, $value_nodes)
            + (self::mayBeArray($options) ? $this->addKeysOf('filter_var', $value_nodes, self::MAX_KEY_DEPTH) : []);
    }

    /**
     * @return array<string, DataFlowNode>
     */
    private function taintInput(): array
    {
        $options = $this->args['options'] ?? null;
        $default_nodes = $this->addDefault('filter_input', $options->parent_nodes ?? []);
        $names = $this->args['var_name'] ?? null;

        if ($this->isServer()
            && $names !== null
            && $names->allStringLiterals()
            && array_all(
                $names->getLiteralStrings(),
                static fn(TLiteralString $name): bool => !ServerVariableTaints::isUserControlled($name->value),
            )
        ) {
            return $default_nodes;
        }

        $key_nodes = self::mayBeArray($options) ? $this->addKeys('filter_input', self::MAX_KEY_DEPTH) : [];
        $value_nodes = $this->addSource(
            'filter_input',
            $this->input_taints & ~$this->getRemovedTaints($this->args['filter'] ?? null, $options),
        );

        return $default_nodes
            + $key_nodes
            + $value_nodes
            + $this->addCallback('filter_input', $options, $value_nodes);
    }

    /**
     * @return array<string, DataFlowNode>
     */
    private function taintInputArray(): array
    {
        $definition = $this->args['options'] ?? null;
        $result = $this->addNode('filter_input_array');
        $variables = self::getDefinedVariables($definition);

        if ($variables === null) {
            $this->addDefaults('filter_input_array', $definition, '', $result);

            // the same filter for all, unless an array
            return $this->addKeys('filter_input_array', self::MAX_KEY_DEPTH) + $this->addSource(
                'filter_input_array',
                $this->input_taints & ~$this->getRemovedTaints($definition, null),
            );
        }

        $sources = $this->isServer()
            ? array_filter(
                $variables,
                static fn(int|string $name): bool => ServerVariableTaints::isUserControlled((string) $name),
                ARRAY_FILTER_USE_KEY,
            )
            : $variables;
        $key_depth = self::getKeyDepth($sources);
        $offset = 0;

        foreach ($variables as $name => $filter) {
            $this->addDefaults('filter_input_array', $definition, '-\'' . $name . '\'', $result);

            if (!isset($sources[$name])) {
                continue;
            }

            // the ids of sources are lowercased, the names of variables are not
            $id = 'filter_input_array[\'' . $name . '\']#' . $offset++;
            $value_nodes = $this->addSource($id, $this->input_taints & ~$this->getTaintsRemovedBy($filter));

            $this->addVariable(
                $result,
                $name,
                $value_nodes
                    + $this->addCallback($id, $filter, $value_nodes)
                    + (self::mayGiveArray($filter) ? $this->addKeys($id, $key_depth) : []),
            );
        }

        return [$result->id => $result];
    }

    /**
     * The values are those of the array given, without what the filters remove (see filtersVarArray())
     *
     * @return array<string, DataFlowNode>
     */
    private function taintVarArray(Union $type): array
    {
        $definition = $this->args['options'] ?? null;
        $given = $this->args['array'] ?? null;
        $given_nodes = $given->parent_nodes ?? [];
        // what the types can't hold
        $removed_taints = $type->getTaintsToRemove($this->input_taints)
            | ($given?->getTaintsToRemove($this->input_taints) ?? 0);
        $result = $this->addNode('filter_var_array');
        $variables = self::getDefinedVariables($definition);

        if ($variables === null) {
            $this->addDefaults('filter_var_array', $definition, '', $result);

            return [$result->id => $result] + ($definition !== null && $definition->allIntLiterals()
                ? $this->addFiltered(
                    'filter_var_array',
                    $given_nodes,
                    '=',
                    $removed_taints,
                    $this->getRemovedTaints($definition, null),
                    self::MAX_KEY_DEPTH,
                )
                : []);
        }

        $key_depth = self::getKeyDepth($variables);

        foreach ($variables as $name => $filter) {
            $this->addDefaults('filter_var_array', $definition, '-\'' . $name . '\'', $result);

            $id = 'filter_var_array[\'' . $name . '\']';
            $value_nodes = $this->addFiltered(
                $id,
                $given_nodes,
                'arrayvalue-fetch-\'' . $name . '\'',
                $removed_taints,
                $this->getTaintsRemovedBy($filter),
                self::mayGiveArray($filter) ? $key_depth : 0,
            );

            $this->addVariable($result, $name, $value_nodes + $this->addCallback($id, $filter, $value_nodes));
        }

        return [$result->id => $result];
    }

    /**
     * What $path_type gets from $given_nodes, without $filtered_taints but for the keys of the arrays in it, followed
     * in $key_depth arrays in one another
     *
     * @param array<string, DataFlowNode> $given_nodes
     * @return array<string, DataFlowNode>
     */
    private function addFiltered(
        string $id,
        array $given_nodes,
        string $path_type,
        int $removed_taints,
        int $filtered_taints,
        int $key_depth,
    ): array {
        if ($given_nodes === []) {
            return [];
        }

        $value = $this->addNode($id . ' value');

        foreach ($given_nodes as $given_node) {
            $this->graph->addPath($given_node, $value, $path_type, 0, $removed_taints);
        }

        if ($filtered_taints === 0) {
            return [$value->id => $value];
        }

        $filtered = $this->addNode($id . ' filtered');
        $this->graph->addPath($value, $filtered, '=', 0, $filtered_taints);

        return [$filtered->id => $filtered]
            + ($key_depth === 0 ? [] : $this->addKeysOf($id, [$value->id => $value], $key_depth));
    }

    /**
     * How many arrays in one another the keys are followed in, within MAX_FLOWS
     *
     * @param array<array-key, Union> $variables
     * @psalm-pure
     */
    private static function getKeyDepth(array $variables): int
    {
        $arrays = count(array_filter($variables, self::mayGiveArray(...)));

        return $arrays === 0
            ? self::MAX_KEY_DEPTH
            : max(1, min(self::MAX_KEY_DEPTH, intdiv(self::MAX_FLOWS - count($variables), $arrays)));
    }

    /**
     * @psalm-mutation-free
     */
    private function isServer(): bool
    {
        $type = $this->args['type'] ?? null;

        return $type !== null
            && $type->isSingleIntLiteral()
            && $type->getSingleIntLiteral()->value === INPUT_SERVER;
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
            } elseif (!$atomic instanceof TArray || !$atomic->isEmptyArray()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether what the definition gives for a variable may have the filter give an array: an int is a filter, not
     * flags
     *
     * @psalm-pure
     */
    private static function mayGiveArray(Union $filter): bool
    {
        return !$filter->isInt() && self::mayBeArray($filter);
    }

    /**
     * Sources of the keys of the array $id gives, and of those in it
     *
     * @return array<string, DataFlowNode>
     */
    private function addKeys(string $id, int $depth): array
    {
        $result = $this->addNode($id);

        foreach ($this->addSource($id . ' keys', $this->input_taints) as $key_node) {
            $this->addKey($key_node, $id, $result, $depth);
        }

        return [$result->id => $result];
    }

    /**
     * Makes $key a key of the array in $result, and of the arrays in it, up to $max_depth arrays in one another
     */
    private function addKey(DataFlowNode $key, string $id, DataFlowNode $result, int $max_depth): void
    {
        $this->graph->addPath($key, $result, 'arraykey-assignment');

        $outer = $result;
        for ($depth = 2; $depth <= $max_depth; $depth++) {
            $inner = $this->addNode($id . ' keys at depth ' . $depth);
            $this->graph->addPath($key, $inner, 'arraykey-assignment');
            $this->graph->addPath($inner, $outer, 'arrayvalue-assignment');
            $outer = $inner;
        }
    }

    /**
     * The keys of the array in $value_nodes, and of the arrays in it, up to $max_depth arrays in one another
     *
     * @param array<string, DataFlowNode> $value_nodes
     * @return array<string, DataFlowNode>
     */
    private function addKeysOf(string $id, array $value_nodes, int $max_depth): array
    {
        if ($value_nodes === []) {
            return [];
        }

        $key = $this->addNode($id . ' key');
        $result = $this->addNode($id . ' keys');

        foreach ($value_nodes as $value_node) {
            $this->graph->addPath($value_node, $key, 'arraykey-fetch');
        }

        $outer_nodes = $value_nodes;
        for ($depth = 2; $depth <= $max_depth; $depth++) {
            $inner = $this->addNode($id . ' value at depth ' . $depth);

            foreach ($outer_nodes as $outer_node) {
                $this->graph->addPath($outer_node, $inner, 'arrayvalue-fetch');
            }

            $this->graph->addPath($inner, $key, 'arraykey-fetch');
            $outer_nodes = [$inner];
        }

        $this->addKey($key, $id, $result, $max_depth);

        return [$result->id => $result];
    }

    /**
     * What the options give as the default value
     *
     * @param array<string, DataFlowNode> $given_nodes the nodes of the options
     * @return array<string, DataFlowNode>
     */
    private function addDefault(string $id, array $given_nodes): array
    {
        if ($given_nodes === []) {
            return [];
        }

        $options_node = $this->addNode($id . ' options');
        $default_node = $this->addNode($id . ' default');

        foreach ($given_nodes as $given_node) {
            $this->graph->addPath($given_node, $options_node, 'arrayvalue-fetch-\'options\'');
        }

        $this->graph->addPath($options_node, $default_node, 'arrayvalue-fetch-\'default\'');

        return [$default_node->id => $default_node];
    }

    /**
     * Puts in $result what the definition of filter_input_array() or filter_var_array() gives as the default value of
     * the variable whose name ends the types of the paths ($key), or of any of them
     */
    private function addDefaults(string $function_id, ?Union $definition, string $key, DataFlowNode $result): void
    {
        if ($definition === null || $definition->parent_nodes === []) {
            return;
        }

        $definition_node = $this->addNode($function_id . ' definition' . $key);

        foreach ($definition->parent_nodes as $parent_node) {
            $this->graph->addPath($parent_node, $definition_node, 'arrayvalue-fetch' . $key);
        }

        $default_nodes = $this->addDefault($function_id . $key, [$definition_node->id => $definition_node]);

        foreach ($default_nodes as $default_node) {
            $this->graph->addPath($default_node, $result, 'arrayvalue-assignment' . $key);
        }
    }

    /**
     * Puts $value_nodes under the name of a variable in the array in $result
     *
     * @param array<string, DataFlowNode> $value_nodes
     */
    private function addVariable(DataFlowNode $result, int|string $name, array $value_nodes): void
    {
        foreach ($value_nodes as $value_node) {
            $this->graph->addPath($value_node, $result, 'arrayvalue-assignment-\'' . $name . '\'');
        }
    }

    /**
     * What the callback in the options (`['options' => $callback]`, for FILTER_CALLBACK) returns, which is given the
     * values in $value_nodes
     *
     * @param array<string, DataFlowNode> $value_nodes
     * @return array<string, DataFlowNode>
     */
    private function addCallback(string $id, ?Union $options, array $value_nodes): array
    {
        $return_nodes = [];
        $path_type = self::mayBeArray($options) ? 'arrayvalue-fetch' : '=';

        foreach ($options?->getAtomicTypes() ?? [] as $atomic) {
            $callback = $atomic instanceof TKeyedArray ? $atomic->properties['options'] ?? null : null;

            if ($callback === null) {
                continue;
            }

            $values_node = $this->addNode($id . ' callback value');

            foreach ($value_nodes as $value_node) {
                $this->graph->addPath($value_node, $values_node, $path_type);
            }

            $return_nodes += FunctionCallReturnTypeFetcher::taintCallablesGiven(
                $this->statements_analyzer,
                $this->graph,
                $id . ' callback',
                $callback,
                $values_node,
                $this->location,
            );
        }

        return $return_nodes;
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
     * What the definition given to filter_input_array() or filter_var_array() gives for the variables (a filter, or an
     * array with it, its flags and its options), by their names; null if it isn't a known one
     *
     * @return array<array-key, Union>|null
     * @psalm-pure
     */
    private static function getDefinedVariables(?Union $definition): ?array
    {
        $array = $definition !== null && $definition->isSingleAtomic() ? $definition->getSingleAtomic() : null;

        return $array instanceof TKeyedArray && $array->fallback_params === null ? $array->properties : null;
    }

    /**
     * What the filter the definition gives for a variable removes
     */
    private function getTaintsRemovedBy(Union $filter): int
    {
        $options = $filter->isSingleAtomic() ? $filter->getSingleAtomic() : null;

        if (!$options instanceof TKeyedArray) {
            // a variable the definition may lack isn't in the array
            return $this->getRemovedTaints($filter->setPossiblyUndefined(false), null);
        }

        $flags = $options->properties['flags'] ?? null;

        return $this->getRemovedTaints(
            $options->properties['filter'] ?? null,
            $flags,
            $flags !== null ? !$flags->possibly_undefined : $options->fallback_params === null,
        );
    }

    /**
     * What the filter removes, as filter_var() does (see its stub)
     */
    private function getRemovedTaints(?Union $filter, ?Union $flags, bool $is_flags_known = true): int
    {
        if ($filter === null || $filter->possibly_undefined) {
            return 0;
        }

        $codebase = $this->statements_analyzer->codebase;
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
            ConditionalTaintSinks::getTemplateResult($storage, $types_by_param),
        );
    }

    private function addNode(string $id): DataFlowNode
    {
        $node = DataFlowNode::getForAssignment($id, $this->location);
        $this->graph->addNode($node);

        return $node;
    }

    /**
     * @return array<string, DataFlowNode>
     */
    private function addSource(string $id, int $taints): array
    {
        return $taints === 0 ? [] : InternalTaintSourceMap::addSource(
            $this->graph,
            $this->statements_analyzer,
            $this->stmt,
            $id,
            $taints,
            $this->context,
            Type::getMixed(),
        )->parent_nodes;
    }
}
