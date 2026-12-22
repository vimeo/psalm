<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\MagicConst\Function_;
use PhpParser\Node\Scalar\MagicConst\Method;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\Reflector\StringStartScanner;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Union;

use function array_filter;
use function array_keys;
use function array_values;
use function count;
use function in_array;
use function is_string;
use function ltrim;
use function str_ends_with;
use function strlen;
use function strpos;
use function strstr;
use function strtolower;
use function substr;

/**
 * Keyed stores: what a call stores under a key (`@psalm-flow ($value) -> Store::$data[$key]`) flows into what the
 * reads of every key it can be return (`@psalm-flow Store::$data[$key] -> return`), wherever the code reading it is.
 * A store is named by a class and a property, which need not exist.
 *
 * The analysis may only know the start of a key (`'lock_' . $id`), or nothing of it: each name is exact (true) or only
 * known to start with what is given (false). Two names can be the same exactly when what is known of one starts with
 * what is known of the other, and each such write and read meet in one of these nodes:
 * - an exact write of X stores into E(X), and into U(p) ("stored under p") for each start p of X;
 * - a write of a name starting with Q stores into P(Q), and into U(p) for each start p of Q;
 * - an exact read of X returns E(X), and P(p) for each start p of X;
 * - a read of a name starting with R returns U(R), and P(p) for each start p of R shorter than R.
 *
 * @psalm-type Name = array{bool, string}
 * @internal
 */
final class TaintStore
{
    /**
     * Records a flow into a keyed store (`($value, $other) -> Store::$data[$key]`) or out of it
     * (`Store::$data[$key] -> return`), see TaintFlowAnnotation. Any other flow is not one of a keyed store.
     *
     * @param ?Aliases $aliases resolve the class of the store, else it is fully qualified
     * @param ?string $self_class the class `self` names, and `static` where the class of a call is not known
     */
    public static function addFlow(
        FunctionLikeStorage $storage,
        TaintFlowAnnotation $flow,
        ?Aliases $aliases = null,
        ?string $self_class = null,
    ): void {
        if ($flow->store_class === null || $flow->store_property === null) {
            return;
        }

        $class_name = $flow->store_class;

        // `static::$data`: the store of the class the method is called on
        $is_late_bound = $self_class !== null && strtolower($class_name) === 'static';

        if ($self_class !== null && in_array(strtolower($class_name), ['self', 'static'], true)) {
            $class_name = $self_class;
        } elseif ($aliases !== null) {
            // a leading backslash makes the class fully qualified
            $class_name = Type::getFQCLNFromString($class_name, $aliases);
        } else {
            $class_name = ltrim($class_name, '\\');
        }

        $store = $class_name . '::$' . $flow->store_property;

        $key = null;
        if ($flow->store_key !== null) {
            $key = $storage->getParamOffset($flow->store_key);
            if ($key === null) {
                return;
            }
        }

        if ($flow->kind === TaintFlowAnnotation::STORE_READ) {
            // `Store::$data[$key] -> $callback()`: what the callables given to the parameter are called with
            $callable_param = null;
            if ($flow->callable_param !== null) {
                $callable_param = $storage->getParamOffset($flow->callable_param);
                if ($callable_param === null) {
                    return;
                }
            }

            $storage->taint_store_reads[] = [
                'store' => $store,
                'key' => $key,
                'is_list' => $flow->store_key_is_list,
                'path_type' => $flow->path_type,
                'is_late_bound' => $is_late_bound,
                'callable_param' => $callable_param,
            ];

            return;
        }

        $params = [];
        $callable_params = [];
        foreach ($flow->sources as $source_param) {
            // what the callables given to the parameter return
            $is_callable = str_ends_with($source_param, '()');
            $offset = $storage->getParamOffset($is_callable ? substr($source_param, 0, -2) : $source_param);
            if ($offset === null) {
                continue;
            }

            if ($is_callable) {
                $callable_params[] = $offset;
            } else {
                $params[] = $offset;
            }
        }

        if ($params !== [] || $callable_params !== []) {
            $storage->taint_store_writes[] = [
                'store' => $store,
                'key' => $key,
                'is_list' => $flow->store_key_is_list,
                'params' => $params,
                'callable_params' => $callable_params,
                'path_type' => $flow->path_type,
                'is_late_bound' => $is_late_bound,
            ];
        }
    }

    /**
     * Connects what the call stores to the store, and returns $return_type holding what the call reads from it
     *
     * @param array<array-key, Arg> $args
     * @param ?string $cased_function_id the function-like called, whose callable parameters can be stored; null when
     *                                   the callables given to it aren't followed (a builtin)
     * @param ?MethodIdentifier $method_id the method called
     * @param ?CodeLocation $specialization_location the call, when the callables given to it are its own
     */
    public static function taintCall(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        FunctionLikeStorage $storage,
        array $args,
        CodeLocation $call_location,
        Union $return_type,
        ?string $cased_function_id = null,
        ?MethodIdentifier $method_id = null,
        ?CodeLocation $specialization_location = null,
    ): Union {
        if ($storage->taint_store_writes === [] && $storage->taint_store_reads === []) {
            return $return_type;
        }

        $args = self::getPossibleArgsByParam($storage, $args);

        foreach ($storage->taint_store_writes as $index => $write) {
            // a node for each flow of each method called (of the classes of a union): what `($a) -> Store::$data[$x]`
            // stores isn't under the key of another flow
            $write_node = DataFlowNode::getForAssignment(
                'store write ' . $write['store'] . ' by ' . ($cased_function_id ?? '') . ' ' . $index,
                $call_location,
                label: 'store write ' . $write['store'],
            );

            $has_value = false;
            foreach ($write['params'] as $offset) {
                foreach ($args[$offset] ?? [] as $arg) {
                    $arg_type = $statements_analyzer->node_data->getType($arg->value);
                    if ($arg_type === null || $arg_type->parent_nodes === []) {
                        continue;
                    }

                    $value_nodes = $arg_type->parent_nodes;
                    if ($arg->unpack) {
                        $item_node = DataFlowNode::getForAssignment(
                            'unpacked argument',
                            new CodeLocation($statements_analyzer, $arg->value),
                        );
                        $graph->addNode($item_node);
                        foreach ($value_nodes as $array_node) {
                            $graph->addPath($array_node, $item_node, 'arrayvalue-fetch');
                        }

                        $value_nodes = [$item_node];
                    }

                    foreach ($value_nodes as $value_node) {
                        $graph->addPath($value_node, $write_node, $write['path_type']);
                    }

                    $has_value = true;
                }
            }

            // what the callables given return, as the calls of the parameter in the body get it
            foreach ($write['callable_params'] as $offset) {
                if ($cased_function_id === null || !isset($args[$offset])) {
                    continue;
                }

                $callable_return_node = FunctionCallReturnTypeFetcher::getCallableParamReturnNode(
                    $statements_analyzer->codebase,
                    $storage,
                    $cased_function_id,
                    $method_id,
                    $offset,
                    $specialization_location,
                );
                $graph->addNode($callable_return_node);
                $graph->addPath($callable_return_node, $write_node, $write['path_type']);
                $has_value = true;
            }

            if (!$has_value) {
                continue;
            }

            $graph->addNode($write_node);

            $names = self::getKeyNames($statements_analyzer, $storage, $write['key'], $write['is_list'], $args);
            foreach (self::getStores($statements_analyzer->codebase, $write, $method_id, true) as $store) {
                // the paths into $write_node are already of the type of the flow
                self::addWrite($graph, $store, $names, $write_node, 'arg');
            }
        }

        foreach ($storage->taint_store_reads as $read) {
            if ($read['callable_param'] !== null) {
                // into the arguments the callables given to the parameter are called with (see
                // FunctionCallReturnTypeFetcher::getCallableArgumentSourceNodes()), when the call follows them
                if ($cased_function_id === null || !isset($args[$read['callable_param']])) {
                    continue;
                }

                $read_node = DataFlowNode::getForCallableParamStoreRead(
                    $method_id
                        ? FunctionLikeAnalyzer::getCasedBodyMethodId($statements_analyzer->codebase, $method_id)
                        : $cased_function_id,
                    $read['callable_param'],
                    $specialization_location,
                );
            } else {
                $read_node = DataFlowNode::getForAssignment(
                    'store read ' . $read['store'],
                    $call_location,
                );
            }
            $graph->addNode($read_node);

            $names = self::getKeyNames($statements_analyzer, $storage, $read['key'], $read['is_list'], $args);
            foreach (self::getStores($statements_analyzer->codebase, $read, $method_id, false) as $store) {
                self::addRead($graph, $store, $names, $read_node, $read['path_type']);
            }

            if ($read['callable_param'] === null) {
                $return_type = $return_type->addParentNodes([$read_node->id => $read_node]);
            }
        }

        return $return_type;
    }

    /**
     * The stores a call writes or reads: the one of the flow, or for `static::$data` the one of the class the method
     * is called on. An object of a class may be one of the classes extending it, and be read as one of their parent
     * classes and interfaces: a write is into the store of each of them, a read from the store of the class only.
     *
     * @param array{store: string, is_late_bound: bool, ...} $flow
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private static function getStores(
        Codebase $codebase,
        array $flow,
        ?MethodIdentifier $method_id,
        bool $is_write,
    ): array {
        if (!$flow['is_late_bound']
            || $method_id === null
            || !$codebase->classlike_storage_provider->has($method_id->fq_class_name)
        ) {
            return [$flow['store']];
        }

        $property = (string) strstr($flow['store'], '::$');
        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);

        if (!$is_write) {
            return [$class_storage->name . $property];
        }

        $stores = [];
        foreach ([$class_storage, ...ReceiverPropertyTaints::getSubclasses($codebase, $class_storage)] as $class) {
            $stores[$class->name . $property] = true;

            foreach (ReceiverPropertyTaints::getAncestors($codebase, $class) as $ancestor) {
                $stores[$ancestor->name . $property] = true;
            }
        }

        return array_keys($stores);
    }

    /**
     * @param list<Name> $names
     * @psalm-capabilities read-props|write-props
     */
    public static function addWrite(
        TaintFlowGraph $graph,
        string $store,
        array $names,
        DataFlowNode $write,
        string $path_type,
    ): void {
        foreach ($names as [$is_exact, $known]) {
            $graph->addPath($write, self::getNode($graph, $store, $is_exact ? 'E' : 'P', $known), $path_type);

            for ($length = 0; $length <= strlen($known); $length++) {
                $graph->addPath($write, self::getNode($graph, $store, 'U', substr($known, 0, $length)), $path_type);
            }
        }
    }

    /**
     * @param list<Name> $names
     * @psalm-capabilities read-props|write-props
     */
    public static function addRead(
        TaintFlowGraph $graph,
        string $store,
        array $names,
        DataFlowNode $read,
        string $path_type,
    ): void {
        foreach ($names as [$is_exact, $known]) {
            $graph->addPath(self::getNode($graph, $store, $is_exact ? 'E' : 'U', $known), $read, $path_type);

            $start_count = $is_exact ? strlen($known) + 1 : strlen($known);
            for ($length = 0; $length < $start_count; $length++) {
                $graph->addPath(self::getNode($graph, $store, 'P', substr($known, 0, $length)), $read, $path_type);
            }
        }
    }

    /**
     * The names the expression can be: exact for a type of literals or class names, else the start the analysis knows
     *
     * @return list<Name>
     */
    public static function getNames(StatementsAnalyzer $statements_analyzer, ?Expr $expr): array
    {
        if ($expr === null) {
            return [[false, '']];
        }

        $type = $statements_analyzer->node_data->getType($expr);
        $names = $type === null ? null : self::getExactNames($statements_analyzer->codebase, $type);

        return $names ?? [[false, self::getKnownStart($statements_analyzer, $expr) ?? '']];
    }

    /**
     * Records the start of the string assigned to the variable whose node is $var_node, for the reads it reaches
     */
    public static function recordAssignment(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        Expr $assigned,
        DataFlowNode $var_node,
    ): void {
        // for an array, the start of its items (of the keys a list of keys names)
        $type = $statements_analyzer->node_data->getType($assigned);
        if ($type === null || (!$type->hasString() && !$type->hasArray()) || $type->isSingleStringLiteral()) {
            return;
        }

        if ($assigned instanceof Array_ && $assigned->items === []) {
            $graph->addEmptyArray($var_node);

            return;
        }

        self::recordStart($graph, $var_node, self::getKnownStart($statements_analyzer, $assigned));
    }

    /**
     * Records what the items of an array start with once one is assigned (`$keys[] = 'lock_' . $id;`), for the array's
     * node after the assignment: what the assigned value and the items it held before start with
     *
     * @param array<string, DataFlowNode> $previous_nodes the nodes of the array before the assignment
     */
    public static function recordItemAssignment(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $previous_nodes,
        Expr $assigned,
        DataFlowNode $array_node,
    ): void {
        $start = self::getKnownStart($statements_analyzer, $assigned);

        // what `[]` was assigned to held no item
        $previous_nodes = array_filter(
            $previous_nodes,
            static fn(DataFlowNode $node): bool => !$graph->isEmptyArray($node->id),
        );
        if ($start !== null && $start !== '' && $previous_nodes !== []) {
            $previous_start = self::getStartOfNodes($statements_analyzer, $previous_nodes);
            $start = $previous_start === null ? null : StringStartScanner::getCommonStart($start, $previous_start);
        }

        self::recordStart($graph, $array_node, $start);
    }

    /**
     * Records the start of the string a variable a closure uses holds, as the code around the closure gives it, for
     * the variable's node in the closure
     */
    public static function recordClosureUse(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        Union $outer_type,
        DataFlowNode $use_node,
    ): void {
        if (!$outer_type->hasString() || $outer_type->isSingleStringLiteral() || $outer_type->parent_nodes === []) {
            return;
        }

        self::recordStart(
            $graph,
            $use_node,
            self::getStartOfNodes($statements_analyzer, $outer_type->parent_nodes),
        );
    }

    /**
     * Records the start of what $node holds. A loop analyzes an assignment again with more nodes reaching it: what was
     * recorded for it before may not hold anymore.
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function recordStart(TaintFlowGraph $graph, DataFlowNode $node, ?string $start): void
    {
        if ($start === null || $start === '') {
            $graph->removeStringStart($node);
        } else {
            $graph->addStringStart($node, $start);
        }
    }

    /**
     * The start of the string the expression is, as far as the analysis knows it
     */
    public static function getKnownStart(StatementsAnalyzer $statements_analyzer, Expr $expr): ?string
    {
        $type = $statements_analyzer->node_data->getType($expr);
        if ($type !== null && $type->isSingleStringLiteral()) {
            return $type->getSingleStringLiteral()->value;
        }

        // what all the assignments reaching the variable start with
        if ($expr instanceof Variable && $type !== null && $type->parent_nodes !== []) {
            return self::getStartOfNodes($statements_analyzer, $type->parent_nodes);
        }

        if ($expr instanceof Concat) {
            return self::getStartOfParts($statements_analyzer, [$expr->left, $expr->right]);
        }

        // the analysis knows the names of the methods and functions: one it doesn't know is a closure's
        if ($expr instanceof Method || $expr instanceof Function_) {
            return '{closure';
        }

        if ($expr instanceof InterpolatedString) {
            $parts = [];
            foreach ($expr->parts as $part) {
                $parts[] = $part instanceof InterpolatedStringPart ? $part->value : $part;
            }

            return self::getStartOfParts($statements_analyzer, $parts);
        }

        if ($expr instanceof FuncCall && $expr->name instanceof Name && !$expr->isFirstClassCallable()) {
            $function = self::getCalledFunctionId($statements_analyzer, $expr->name);
            if ($function === 'sprintf') {
                return self::getKnownStartOfSprintf($statements_analyzer, $expr->getArgs());
            }

            if ($function === 'implode' || $function === 'join') {
                return self::getKnownStartOfImplode($statements_analyzer, $expr->getArgs());
            }

            return self::getKnownStartOfFunctionCall($statements_analyzer, $function);
        }

        // a list of names: what they all start with
        if ($expr instanceof Array_ && $expr->items !== []) {
            $start = null;
            foreach ($expr->items as $item) {
                $item_start = $item->unpack
                    ? null
                    : self::getKnownStart($statements_analyzer, $item->value);
                if ($item_start === null) {
                    return null;
                }

                $start = $start === null ? $item_start : StringStartScanner::getCommonStart($start, $item_start);
            }

            return $start;
        }

        return self::getKnownStartOfMember($statements_analyzer, $expr);
    }

    /**
     * The arguments given to each parameter, null when that can't be told
     *
     * @param array<array-key, Arg> $args
     * @return array<int, list<Arg>>|null
     * @psalm-capabilities read-props
     */
    public static function getArgsByParam(FunctionLikeStorage $storage, array $args): ?array
    {
        $by_param = [];

        foreach (array_values($args) as $index => $arg) {
            if ($arg->unpack) {
                return null;
            }

            $offset = ArgumentsAnalyzer::getParamOffsetOfArg($storage->params, $arg, $index);

            if ($offset === null && $arg->name !== null) {
                return null;
            }

            $by_param[$offset ?? $index][] = $arg;
        }

        return $by_param;
    }

    /**
     * The arguments each parameter may be given: an unpacked one may give any of the parameters the arguments before it
     * don't
     *
     * @param array<array-key, Arg> $args
     * @return array<int, list<Arg>>
     * @psalm-capabilities read-props
     */
    private static function getPossibleArgsByParam(FunctionLikeStorage $storage, array $args): array
    {
        $by_param = [];
        $unpacked_offset = null;

        foreach (array_values($args) as $index => $arg) {
            // an array unpacked before may be empty
            $offset = $arg->unpack && $unpacked_offset !== null
                ? $unpacked_offset
                : ArgumentsAnalyzer::getParamOffsetOfArg($storage->params, $arg, $index);
            if ($offset === null) {
                continue;
            }

            if ($arg->name !== null && !$storage->params[$offset]->is_variadic) {
                // an array unpacked before can't give the parameter too
                $by_param[$offset] = [$arg];
                continue;
            }

            if (!$arg->unpack) {
                $by_param[$offset][] = $arg;
                continue;
            }

            $unpacked_offset = $offset;
            for ($param_count = count($storage->params); $offset < $param_count; $offset++) {
                $by_param[$offset][] = $arg;
            }
        }

        return $by_param;
    }

    /**
     * @param array<int, list<Arg>> $args
     * @return list<Name>
     */
    private static function getKeyNames(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        ?int $key,
        bool $is_list,
        array $args,
    ): array {
        if ($key === null || !isset($args[$key][0])) {
            return [[false, '']];
        }

        $param = $storage->params[$key];

        // an unpacked array may be too short to give the parameter anything else than its default
        if ($param->is_optional && !$param->is_variadic && $args[$key][0]->unpack) {
            return [[false, '']];
        }

        $names = [];
        foreach ($args[$key] as $arg) {
            // each argument of a variadic parameter is a key, or a list of keys
            $is_key_list = $is_list && (!$param->is_variadic
                || $statements_analyzer->node_data->getType($arg->value)?->hasArray() === true);

            $arg_names = match (true) {
                // a list of lists
                $arg->unpack && $is_list && !$param->is_variadic => [[false, '']],
                $arg->unpack || $is_key_list => self::getItemNames($statements_analyzer, $arg->value),
                default => self::getNames($statements_analyzer, $arg->value),
            };

            foreach ($arg_names as $name) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The names the items of a list can be: those of the items of a literal one, else those its type allows
     *
     * @return list<Name>
     */
    private static function getItemNames(StatementsAnalyzer $statements_analyzer, Expr $list): array
    {
        if ($list instanceof Array_) {
            $names = [];
            foreach ($list->items as $item) {
                if ($item->unpack) {
                    return [[false, '']];
                }

                foreach (self::getNames($statements_analyzer, $item->value) as $name) {
                    $names[] = $name;
                }
            }

            return $names;
        }

        $type = $statements_analyzer->node_data->getType($list);
        $names = [];
        foreach ($type?->getAtomicTypes() ?? [] as $atomic) {
            if ($atomic instanceof TNull) {
                continue;
            }

            // a parameter taking a list or a key may be given a key
            $atomic_names = self::getExactNames($statements_analyzer->codebase, match (true) {
                $atomic instanceof TKeyedArray => $atomic->getGenericValueType(),
                $atomic instanceof TArray => $atomic->type_params[1],
                default => new Union([$atomic]),
            });
            if ($atomic_names === null) {
                $names = [];
                break;
            }

            $names = [...$names, ...$atomic_names];
        }

        return $names === [] ? [[false, self::getKnownStart($statements_analyzer, $list) ?? '']] : $names;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isSingleLiteral(StatementsAnalyzer $statements_analyzer, Expr $expr): bool
    {
        return $statements_analyzer->node_data->getType($expr)?->isSingleStringLiteral() ?? false;
    }

    /**
     * What a string made of the parts (literals or expressions) one after another starts with: the parts up to the
     * first the analysis doesn't know all of, then what it knows of that one
     *
     * @param list<string|Expr> $parts
     */
    private static function getStartOfParts(StatementsAnalyzer $statements_analyzer, array $parts): ?string
    {
        $start = null;
        foreach ($parts as $part) {
            if (is_string($part)) {
                $start = ($start ?? '') . $part;
                continue;
            }

            $part_start = self::getKnownStart($statements_analyzer, $part);
            if ($part_start !== null) {
                $start = ($start ?? '') . $part_start;
            }

            if (!self::isSingleLiteral($statements_analyzer, $part)) {
                break;
            }
        }

        return $start;
    }

    /**
     * What all the assignments (and parameters) the nodes are start with
     *
     * @param array<string, DataFlowNode> $nodes
     */
    private static function getStartOfNodes(StatementsAnalyzer $statements_analyzer, array $nodes): ?string
    {
        $graph = $statements_analyzer->taint_flow_graph;
        $start = null;

        foreach ($nodes as $node_id => $_) {
            // an empty array has no item to start otherwise
            if ($graph !== null && $graph->isEmptyArray($node_id)) {
                continue;
            }

            $node_start = ($graph !== null ? $graph->getStringStart($node_id) : null)
                ?? self::getParameterStart($statements_analyzer, $node_id);
            if ($node_start === null) {
                return null;
            }

            $start = $start === null ? $node_start : StringStartScanner::getCommonStart($start, $node_start);
        }

        return $start;
    }

    /**
     * What the arguments of the parameter of the method analyzed whose node it is start with, as the scan recorded
     * them (see StringStartScanner), also in its closures
     */
    private static function getParameterStart(StatementsAnalyzer $statements_analyzer, string $node_id): ?string
    {
        $method = $statements_analyzer->getSource();
        for ($depth = 0; $depth < 8 && !$method instanceof MethodAnalyzer; $depth++) {
            $parent = $method->getSource();
            if ($parent === $method) {
                return null;
            }

            $method = $parent;
        }

        if (!$method instanceof MethodAnalyzer) {
            return null;
        }

        foreach ($method->getFunctionLikeStorage()->params as $offset => $param) {
            if ($param->location !== null
                && DataFlowNode::getForAssignment('$' . $param->name, $param->location)->id === $node_id
            ) {
                $method_id = $method->getMethodId();

                return StringStartScanner::getParameterStart(
                    $statements_analyzer->codebase,
                    $method_id->fq_class_name,
                    $method_id->method_name,
                    $offset,
                );
            }
        }

        return null;
    }

    /**
     * What the property of $this or the method of the class called returns starts with, as the scan recorded it (see
     * StringStartScanner)
     */
    private static function getKnownStartOfMember(StatementsAnalyzer $statements_analyzer, Expr $expr): ?string
    {
        $codebase = $statements_analyzer->codebase;
        $self = $statements_analyzer->getFQCLN();
        if ($self === null) {
            return null;
        }

        $property = StringStartScanner::getOwnPropertyName($expr);
        if ($property !== null) {
            $declaring_class = $codebase->properties->getDeclaringClassForProperty($self . '::$' . $property, true);

            return $declaring_class === null
                ? null
                : StringStartScanner::getPropertyStart($codebase, $declaring_class, $property);
        }

        $class = null;
        $method_name = null;
        // `$this->method()` and `static::method()` call what a class extending $self may override it with
        $late_bound = true;
        if ($expr instanceof StaticCall && $expr->class instanceof Name && $expr->name instanceof Identifier) {
            $late_bound = $expr->class->toLowerString() === 'static';
            $class = in_array($expr->class->toLowerString(), ['self', 'static'], true)
                ? $self
                : ClassLikeAnalyzer::getFQCLNFromNameObject($expr->class, $statements_analyzer->getAliases());
            $method_name = $expr->name->toLowerString();
        } elseif ($expr instanceof MethodCall
            && $expr->var instanceof Variable
            && $expr->var->name === 'this'
            && $expr->name instanceof Identifier
        ) {
            $class = $self;
            $method_name = $expr->name->toLowerString();
        }

        if ($class === null || $method_name === null || !$codebase->classOrInterfaceExists($class)) {
            return null;
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId(new MethodIdentifier($class, $method_name));

        return $declaring_method_id === null
            || ($late_bound && !StringStartScanner::isOwnMethodFinal($codebase, $class, $declaring_method_id))
            ? null
            : StringStartScanner::getMethodStart(
                $codebase,
                $declaring_method_id->fq_class_name,
                $declaring_method_id->method_name,
            );
    }

    /**
     * What the function of the project called returns starts with, as the scan recorded it (see StringStartScanner)
     *
     * @param non-empty-lowercase-string $function_id
     */
    private static function getKnownStartOfFunctionCall(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
    ): ?string {
        $codebase = $statements_analyzer->codebase;

        return self::hasFunctionStorage($statements_analyzer, $function_id)
            ? StringStartScanner::getFunctionStart(
                $codebase,
                $codebase->functions->getStorage($statements_analyzer, $function_id),
            )
            : null;
    }

    /**
     * The lowercase id of the function a call of $name calls: the function of the namespace, or the global one if the
     * namespace has none
     *
     * @return non-empty-lowercase-string
     */
    public static function getCalledFunctionId(StatementsAnalyzer $statements_analyzer, Name $name): string
    {
        if ($name instanceof FullyQualified) {
            return strtolower($name->toString());
        }

        $function_id = strtolower(
            $statements_analyzer->codebase->functions->getFullyQualifiedFunctionNameFromString(
                $name->toString(),
                $statements_analyzer,
            ),
        );

        return self::hasFunctionStorage($statements_analyzer, $function_id)
            ? $function_id
            : strtolower($name->toString());
    }

    /**
     * Whether the function is declared in the files the file includes, or registered globally (autoloaded files, ...)
     */
    private static function hasFunctionStorage(StatementsAnalyzer $statements_analyzer, string $function_id): bool
    {
        $codebase = $statements_analyzer->codebase;

        return isset($codebase->file_storage_provider->get($statements_analyzer->getRootFilePath())
                ->declaring_function_ids[$function_id])
            || $codebase->functions->hasStubbedFunction($function_id);
    }

    /**
     * The format up to its conversions, with what they put in: only `%s` puts its argument as it is
     *
     * @param array<array-key, Arg> $args
     */
    private static function getKnownStartOfSprintf(StatementsAnalyzer $statements_analyzer, array $args): ?string
    {
        $args = array_values($args);
        if (!isset($args[0]) || !self::isSingleLiteral($statements_analyzer, $args[0]->value)) {
            return null;
        }

        $format = (string) self::getKnownStart($statements_analyzer, $args[0]->value);
        $parts = [];
        for ($argument = 1; ($conversion = strpos($format, '%')) !== false; $argument++) {
            $parts[] = substr($format, 0, $conversion);
            if (substr($format, $conversion, 2) !== '%s' || !isset($args[$argument])) {
                return self::getStartOfParts($statements_analyzer, $parts);
            }

            $parts[] = $args[$argument]->value;
            $format = substr($format, $conversion + 2);
        }

        return self::getStartOfParts($statements_analyzer, [...$parts, $format]);
    }

    /**
     * The pieces of a list given as it is, joined by a literal separator
     *
     * @param array<array-key, Arg> $args
     */
    private static function getKnownStartOfImplode(StatementsAnalyzer $statements_analyzer, array $args): ?string
    {
        $args = array_values($args);
        if (!isset($args[0], $args[1])
            || !$args[1]->value instanceof Array_
            || !self::isSingleLiteral($statements_analyzer, $args[0]->value)
        ) {
            return null;
        }

        $separator = (string) self::getKnownStart($statements_analyzer, $args[0]->value);
        $parts = [];
        foreach ($args[1]->value->items as $index => $item) {
            // an unpacked array may be empty, and then has no separator before it
            if ($item->unpack || $item->key !== null) {
                break;
            }

            if ($index !== 0) {
                $parts[] = $separator;
            }

            $parts[] = $item->value;
        }

        return self::getStartOfParts($statements_analyzer, $parts);
    }

    /**
     * The exact names a type of literals or class names can be, null if it can be any other string
     *
     * @return non-empty-list<array{true, string}>|null
     */
    private static function getExactNames(Codebase $codebase, Union $type): ?array
    {
        $names = [];
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TLiteralClassString) {
                $atomic_names = self::getClassAndDescendants($codebase, $atomic->value, $atomic->definite_class);
            } elseif ($atomic instanceof TTemplateParamClass
                && ($bound_objects = $atomic->getBoundNamedObjects()) !== null
            ) {
                $atomic_names = [];
                foreach ($bound_objects as $bound_object) {
                    $part_names = self::getClassAndDescendants($codebase, $bound_object->value, false);
                    if ($part_names === null) {
                        $atomic_names = null;
                        break;
                    }
                    $atomic_names = [...$atomic_names, ...$part_names];
                }
            } elseif ($atomic instanceof TClassString && $atomic->as_type instanceof TNamedObject) {
                $atomic_names = self::getClassAndDescendants($codebase, $atomic->as_type->value, false);
            } elseif ($atomic instanceof TLiteralString || $atomic instanceof TLiteralInt) {
                $atomic_names = [(string) $atomic->value];
            } else {
                return null;
            }

            if ($atomic_names === null) {
                return null;
            }

            foreach ($atomic_names as $name) {
                $names[] = [true, $name];
            }
        }

        return $names === [] ? null : $names;
    }

    /**
     * The name of the class and, unless it is exactly that class, those of the classes extending it
     *
     * @return list<string>|null
     */
    private static function getClassAndDescendants(Codebase $codebase, string $class, bool $is_exact): ?array
    {
        if (!$codebase->classExists($class)) {
            return $is_exact ? [$class] : null;
        }

        $storage = $codebase->classlike_storage_provider->get($class);
        $names = [$storage->name];
        if ($is_exact || $storage->final) {
            return $names;
        }

        foreach (ReceiverPropertyTaints::getSubclasses($codebase, $storage) as $subclass) {
            $names[] = $subclass->name;
        }

        return $names;
    }

    /**
     * The node of what a store holds under keys of a kind: like a static property, it is shared by all the calls,
     * so what one specialized call leaves in it, another may read
     *
     * @param 'E'|'U'|'P' $kind
     * @psalm-capabilities read-props|write-props
     */
    private static function getNode(TaintFlowGraph $graph, string $store, string $kind, string $known): DataFlowNode
    {
        $node = DataFlowNode::getForPropertyFetch($store . '[' . $kind . ':' . $known . ']');
        $graph->addNode($node);
        $graph->addSharedState($node);

        return $node;
    }
}
