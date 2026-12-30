<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\IssueBuffer;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_any;
use function array_combine;
use function array_reverse;
use function array_slice;
use function count;
use function in_array;
use function is_int;
use function ksort;
use function strtolower;

/**
 * The builtins that put the values and the keys of arrays under other keys: the taints go with them. The other flows of
 * these builtins keep the keys.
 *
 * @internal
 */
final class RekeyedArrayTaints
{
    private const VALUES = 'arrayvalue-fetch';
    private const KEYS = 'arraykey-fetch';
    private const VALUES_UNDER_INTEGERS = 'arrayvalue-fetch-' . DataFlowGraph::INTEGER_KEY;

    private const AS_VALUES = 'arrayvalue-assignment';
    private const AS_KEYS = 'arraykey-assignment';
    private const AS_VALUES_UNDER_INTEGERS = 'arrayvalue-assignment-' . DataFlowGraph::INTEGER_KEY;

    /** The values under integer keys get other ones */
    private const RENUMBER = [self::VALUES_UNDER_INTEGERS, self::AS_VALUES_UNDER_INTEGERS];

    /** All values get integer keys */
    private const LIST = [self::VALUES, self::AS_VALUES_UNDER_INTEGERS];

    /**
     * What the builtins return: the arguments (the parameter, or all of them from it on with a null length) and the
     * paths from them
     */
    private const RETURNS = [
        'array_change_key_case' => [[0, 1, [self::VALUES, self::AS_VALUES]]],
        'array_chunk' => [
            [0, 1, [self::VALUES, self::AS_VALUES_UNDER_INTEGERS, self::AS_VALUES_UNDER_INTEGERS]],
        ],
        'array_combine' => [[0, 1, [self::VALUES, self::AS_KEYS]], [1, 1, [self::VALUES, self::AS_VALUES]]],
        'array_count_values' => [[0, 1, [self::VALUES, self::AS_KEYS]]],
        'array_fill_keys' => [[0, 1, [self::VALUES, self::AS_KEYS]]],
        'array_flip' => [[0, 1, [self::KEYS, self::AS_VALUES]], [0, 1, [self::VALUES, self::AS_KEYS]]],
        'array_merge' => [[0, null, self::RENUMBER]],
        'array_merge_recursive' => [[0, null, self::RENUMBER]],
        'array_pad' => [[0, 1, self::RENUMBER], [2, 1, [self::AS_VALUES_UNDER_INTEGERS]]],
        'array_reverse' => [[0, 1, self::RENUMBER]],
        'array_slice' => [[0, 1, self::RENUMBER]],
        'array_splice' => [[0, 1, self::RENUMBER]],
        'array_values' => [[0, 1, self::LIST]],
        'iterator_to_array' => [[0, 1, self::LIST]],
    ];

    /** What the builtins leave in their first parameter, taken by reference */
    private const CHANGES = [
        'array_multisort' => [[0, 1, self::RENUMBER]],
        'array_shift' => [[0, 1, self::RENUMBER]],
        'array_splice' => [[0, 1, self::RENUMBER]],
        'array_unshift' => [[0, 1, self::RENUMBER]],
        'rsort' => [[0, 1, self::LIST]],
        'shuffle' => [[0, 1, self::LIST]],
        'sort' => [[0, 1, self::LIST]],
        'usort' => [[0, 1, self::LIST]],
    ];

    /** The parameter telling whether the keys are kept, and the name of it */
    private const PRESERVE_KEYS = [
        'array_chunk' => [2, 'preserve_keys', false],
        'array_reverse' => [1, 'preserve_keys', false],
        'array_slice' => [3, 'preserve_keys', false],
        'iterator_to_array' => [1, 'preserve_keys', true],
    ];

    public static function taintCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        Context $context,
        Union $stmt_type,
    ): Union {
        $function_id = strtolower($function_id);

        if ((!isset(self::RETURNS[$function_id]) && !isset(self::CHANGES[$function_id]))
            || $stmt->isFirstClassCallable()
            || !$graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()
        ) {
            return $stmt_type;
        }

        $args = $stmt->getArgs();
        $rekeys_returned = isset(self::RETURNS[$function_id])
            && !self::keepsKeys($statements_analyzer, $function_id, $args);

        if (!$rekeys_returned && !isset(self::CHANGES[$function_id])) {
            return $stmt_type;
        }

        $location = new CodeLocation($statements_analyzer, $stmt);

        if ($rekeys_returned) {
            $args_by_param = self::getArgsByParam($function_id, $args);
            $positions = $args_by_param === null
                ? null
                : self::getPositions($statements_analyzer, $function_id, $args_by_param);
            $stmt_type = $stmt_type->addParentNodes(
                $positions === null || $args_by_param === null
                    ? self::getNodes(
                        $statements_analyzer,
                        $graph,
                        $function_id,
                        $function_id,
                        self::RETURNS[$function_id],
                        $args,
                        $location,
                    )
                    : self::getNodesOfPositions(
                        $statements_analyzer,
                        $graph,
                        $function_id,
                        $positions,
                        $args_by_param,
                        $location,
                    ),
            );
        }

        if (isset(self::CHANGES[$function_id])) {
            // array_multisort() sorts all of its arguments
            foreach ($args as $i => $arg) {
                $offset = self::getParamOffset($function_id, $i, $arg);

                if ($arg->unpack || ($offset !== 0 && $function_id !== 'array_multisort')) {
                    continue;
                }

                self::addNodesToArgument(
                    $statements_analyzer,
                    $arg->value,
                    self::getNodes(
                        $statements_analyzer,
                        $graph,
                        $function_id,
                        $function_id . '(&' . $i . ')',
                        self::CHANGES[$function_id],
                        $function_id === 'array_multisort' ? [$arg] : $args,
                        $location,
                    ),
                    $context,
                );
            }
        }

        return $stmt_type;
    }

    /**
     * The arguments by the offset of the parameter each is given to, or null if it isn't known for one that is unpacked
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array<int, PhpParser\Node\Arg>|null
     */
    private static function getArgsByParam(string $function_id, array $args): ?array
    {
        $args_by_param = [];

        foreach ($args as $i => $arg) {
            if ($arg->unpack) {
                return null;
            }

            $offset = self::getParamOffset($function_id, $i, $arg);

            if ($offset !== null) {
                $args_by_param[$offset] = $arg;
            }
        }

        ksort($args_by_param);

        return $args_by_param;
    }

    /**
     * The offset of the parameter the argument at $position is given to, if the function has it
     */
    private static function getParamOffset(string $function_id, int $position, PhpParser\Node\Arg $arg): ?int
    {
        if ($arg->name === null) {
            return $position;
        }

        foreach (InternalCallMapHandler::getCallablesFromCallMap($function_id)[0]->params ?? [] as $offset => $param) {
            if ($param->name === $arg->name->name) {
                return $offset;
            }
        }

        return null;
    }

    /**
     * @param array<string, DataFlowNode> $nodes
     */
    private static function addNodesToArgument(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        array $nodes,
        Context $context,
    ): void {
        $var_id = $nodes === []
            ? null
            : ExpressionIdentifier::getExtendedVarId($expr, $statements_analyzer->getFQCLN(), $statements_analyzer);

        if ($var_id === null || !isset($context->vars_in_scope[$var_id])) {
            return;
        }

        $type = $context->vars_in_scope[$var_id]->addParentNodes($nodes);
        $context->vars_in_scope[$var_id] = $type;

        if ($expr instanceof PhpParser\Node\Expr\PropertyFetch
            || $expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            // the call reports what is wrong with the property
            $edits_before = IssueBuffer::startDiscardedRecording();
            AssignmentAnalyzer::assignByRefParam($statements_analyzer, $expr, $type, $type, $context);
            IssueBuffer::stopDiscardedRecording($edits_before);
        }
    }

    /**
     * What array_map(null, ...) returns given unpacked arrays: rows of the values of the arrays, or the array itself
     * if there is only one
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array<string, DataFlowNode>
     */
    public static function getZippedNodes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        array $args,
    ): array {
        if (!$graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()) {
            return [];
        }

        return self::getNodes(
            $statements_analyzer,
            $graph,
            'array_map',
            'array_map',
            [
                [0, null, ['=']],
                [0, null, [self::VALUES, self::AS_VALUES_UNDER_INTEGERS, self::AS_VALUES_UNDER_INTEGERS]],
            ],
            $args,
            new CodeLocation($statements_analyzer, $stmt),
        );
    }

    /**
     * The values of the arrays of an unpacked argument
     *
     * @return array<string, DataFlowNode>
     */
    public static function getElementNodesOfUnpacked(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $arg,
    ): array {
        return self::getNodesOfUnpacked($statements_analyzer, $arg, [self::VALUES, self::VALUES]);
    }

    /**
     * The nodes of an array of the values of the arrays of an unpacked argument, which any parameter may take
     *
     * @return array<string, DataFlowNode>
     */
    public static function getArgumentNodesOfUnpacked(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $arg,
    ): array {
        return self::getNodesOfUnpacked(
            $statements_analyzer,
            $arg,
            [self::VALUES, self::VALUES, self::AS_VALUES_UNDER_INTEGERS],
        );
    }

    /**
     * @param list<string> $path_types
     * @return array<string, DataFlowNode>
     */
    private static function getNodesOfUnpacked(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $arg,
        array $path_types,
    ): array {
        if (!$graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()) {
            return [];
        }

        return self::getNodeOfPaths(
            $graph,
            'array_map element of an unpacked array',
            $statements_analyzer->node_data->getType($arg->value)->parent_nodes ?? [],
            $path_types,
            new CodeLocation($statements_analyzer, $arg),
        );
    }

    /**
     * @param array<int, PhpParser\Node\Arg> $args
     * @psalm-capabilities read-props
     */
    private static function keepsKeys(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        array $args,
    ): bool {
        if (!isset(self::PRESERVE_KEYS[$function_id])) {
            return false;
        }

        [$offset, $name, $default] = self::PRESERVE_KEYS[$function_id];

        foreach ($args as $i => $arg) {
            if ($arg->unpack) {
                return false;
            }

            if ($arg->name === null ? $i === $offset : $arg->name->name === $name) {
                $type = $statements_analyzer->node_data->getType($arg->value);

                return $type !== null && $type->isTrue();
            }
        }

        return $default;
    }

    /**
     * @param list<array{int, int|null, list<string>}> $rules
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array<string, DataFlowNode>
     */
    private static function getNodes(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        string $function_id,
        string $label,
        array $rules,
        array $args,
        CodeLocation $location,
    ): array {
        $nodes = [];

        foreach ($rules as $rule => [$offset, $length, $path_types]) {
            $parent_nodes = [];
            $unpacked_parent_nodes = [];

            $unpacked_from = null;

            foreach ($args as $position => $arg) {
                if ($arg->unpack) {
                    // it may give any parameter from the first unpacked argument on, as those may be empty
                    $unpacked_from ??= $position;
                    $is_given = $length === null || $unpacked_from < $offset + $length;
                } else {
                    $param_offset = self::getParamOffset($function_id, $position, $arg);
                    $is_given = $param_offset !== null
                        && $param_offset >= $offset
                        && ($length === null || $param_offset < $offset + $length);
                }

                if (!$is_given) {
                    continue;
                }

                $arg_nodes = $statements_analyzer->node_data->getType($arg->value)->parent_nodes ?? [];

                if ($arg->unpack) {
                    $unpacked_parent_nodes += $arg_nodes;
                } else {
                    $parent_nodes += $arg_nodes;
                }
            }

            if ($unpacked_parent_nodes !== []) {
                // the arguments are the values of the unpacked array
                $unpacked_node = DataFlowNode::getForAssignment($label . ' unpacked ' . $rule, $location);
                $graph->addNode($unpacked_node);

                foreach ($unpacked_parent_nodes as $parent_node) {
                    $graph->addPath($parent_node, $unpacked_node, self::VALUES);
                }

                $parent_nodes[$unpacked_node->id] = $unpacked_node;
            }

            $nodes += self::getNodeOfPaths($graph, $label . ' ' . $rule, $parent_nodes, $path_types, $location);
        }

        return $nodes;
    }

    /**
     * The node at the end of a chain of paths from $parent_nodes
     *
     * @param array<string, DataFlowNode> $parent_nodes
     * @param list<string> $path_types
     * @return array<string, DataFlowNode>
     */
    private static function getNodeOfPaths(
        TaintFlowGraph $graph,
        string $label,
        array $parent_nodes,
        array $path_types,
        CodeLocation $location,
    ): array {
        if ($parent_nodes === []) {
            return [];
        }

        foreach ($path_types as $i => $path_type) {
            $node = DataFlowNode::getForAssignment($label . ' ' . $i, $location);
            $graph->addNode($node);

            foreach ($parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $node, $path_type);
            }

            $parent_nodes = [$node->id => $node];
        }

        return $parent_nodes;
    }

    /**
     * The keys of the array returned, with the argument and the key its value comes from, if the keys of the arguments
     * are known
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array<array-key, array{int, array-key}>|null
     * @psalm-capabilities read-props
     */
    private static function getPositions(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        array $args,
    ): ?array {
        if (!in_array($function_id, ['array_values', 'array_reverse', 'array_merge'], true)) {
            return $function_id === 'array_combine'
                ? self::getPositionsOfCombine($statements_analyzer, $args)
                : null;
        }

        $positions = [];
        $next = 0;

        foreach ($args as $i => $arg) {
            if ($i > 0 && $function_id !== 'array_merge') {
                break;
            }

            $keys = self::getKnownKeys($statements_analyzer, $arg);

            if ($keys === null) {
                return null;
            }

            foreach ($function_id === 'array_reverse' ? array_reverse($keys) : $keys as $key) {
                $positions[$function_id === 'array_values' || is_int($key) ? $next++ : $key] = [$i, $key];
            }
        }

        return $positions;
    }

    /**
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array<array-key, array{int, array-key}>|null
     * @psalm-capabilities read-props
     */
    private static function getPositionsOfCombine(StatementsAnalyzer $statements_analyzer, array $args): ?array
    {
        $value_keys = isset($args[1]) ? self::getKnownKeys($statements_analyzer, $args[1]) : null;
        $keys_type = isset($args[0]) && self::getKnownKeys($statements_analyzer, $args[0]) !== null
            ? $statements_analyzer->node_data->getType($args[0]->value)
            : null;

        if ($value_keys === null || $keys_type === null) {
            return null;
        }

        $keys = [];
        $keys_array = $keys_type->getSingleAtomic();

        foreach ($keys_array instanceof TKeyedArray ? $keys_array->properties : [] as $key_type) {
            if ($key_type->isSingleStringLiteral()) {
                $keys[] = $key_type->getSingleStringLiteral()->value;
            } elseif ($key_type->isSingleIntLiteral()) {
                $keys[] = $key_type->getSingleIntLiteral()->value;
            } else {
                return null;
            }
        }

        if (count($keys) !== count($value_keys)) {
            return null;
        }

        $positions = [];

        foreach (array_combine($keys, $value_keys) as $key => $value_key) {
            $positions[$key] = [1, $value_key];
        }

        return $positions;
    }

    /**
     * The keys of the array given, in their order, if it has no others: the order of those of a list, and of an array
     * written in the call, is known
     *
     * @return list<array-key>|null
     * @psalm-capabilities read-props
     */
    private static function getKnownKeys(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Arg $arg): ?array
    {
        $type = $statements_analyzer->node_data->getType($arg->value);

        if ($type === null
            || $arg->unpack
            || !$type->isSingleAtomic()
            || $type->containsFromTypeVariable()
            || !($array = $type->getSingleAtomic()) instanceof TKeyedArray
            || (!$array->is_list
                && (!$arg->value instanceof PhpParser\Node\Expr\Array_
                    || array_any(
                        $arg->value->items,
                        static fn(PhpParser\Node\ArrayItem $item): bool => $item->unpack,
                    )))
            || $array->fallback_params !== null
            || array_any($array->properties, static fn(Union $property): bool => ($property->flags & Union::POSSIBLY_UNDEFINED) !== 0)
        ) {
            return null;
        }

        $keys = [];

        foreach ($array->properties as $key => $_) {
            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * @param array<array-key, array{int, array-key}> $positions
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array<string, DataFlowNode>
     */
    private static function getNodesOfPositions(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        string $function_id,
        array $positions,
        array $args,
        CodeLocation $location,
    ): array {
        $nodes = [];

        foreach ($positions as $key => [$arg_offset, $arg_key]) {
            if ($key === $arg_key && $function_id !== 'array_combine') {
                continue;
            }

            $nodes += self::getNodeOfPaths(
                $graph,
                $function_id . ' \'' . $key . '\'',
                $statements_analyzer->node_data->getType($args[$arg_offset]->value)->parent_nodes ?? [],
                [self::VALUES . '-\'' . $arg_key . '\'', self::AS_VALUES . '-\'' . $key . '\''],
                $location,
            );
        }

        if ($function_id === 'array_combine') {
            $nodes += self::getNodes(
                $statements_analyzer,
                $graph,
                $function_id,
                $function_id,
                array_slice(self::RETURNS[$function_id], 0, 1),
                $args,
                $location,
            );
        }

        return $nodes;
    }
}
