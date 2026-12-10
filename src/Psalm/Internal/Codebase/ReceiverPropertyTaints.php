<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Issue\InvalidDocblock;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function array_diff;
use function array_keys;
use function array_map;
use function array_pop;
use function count;
use function is_int;
use function is_string;
use function str_starts_with;
use function strtolower;
use function strval;
use function substr;

/**
 * Flows into and out of the properties of the object a method is called on, for objects whose properties are set and
 * got by name (models of ORMs, property bags): `@psalm-flow ($value) -> $this->$name` sets the property named by what
 * is given to `$name`, as `$object->name = $value` does, and `@psalm-flow $this->$name -> return` returns it, as
 * `$object->name` does. `$this->*` is any property. `@psalm-flow ($values) -> $this->{key}` sets each property to what
 * is under its name in the array given to `$values`, and `@psalm-flow $this->{key} -> return[key]` returns an array of
 * the properties under their names: the paths of the keys (`arrayvalue-fetch-'name'`, `arrayvalue-assignment-'name'`)
 * keep what is under one key from the others. `@psalm-flow ($value) -> $this->data` sets the property the annotation
 * names, and `@psalm-flow ($value) -> $this->data[$key]` the element of that array property under the key given to
 * `$key`, as `$object->data[$key] = $value` does (`$this->data[*]` under any key), and the flows out of them into
 * `return` return them. A constructor sets them on the object it constructs.
 *
 * A literal string names that property. A name the analysis only knows the start of is each property starting with
 * it, and one it knows nothing of is each property: those declared and those of `@property` tags, of the class of the
 * object and of the classes extending it, which the object may be one of. Such a name may also be one of none of
 * them: a write of it, and one of a name known exactly that is none of them, also goes into a node of the class and
 * of the classes and interfaces it extends, which every read through these flows reads. That node holds them under
 * their names, as an array does.
 *
 * The property bag of a class (see PropertyBagTaints) holds the properties its objects don't declare: the flows into
 * and out of it and its elements (`$this->properties[$key]`) are also those of these properties, those of `@property`
 * tags for a key not known, and never of those declared. The array property itself holds the other ones, under their
 * names.
 *
 * What is set is set through the class as `$object->name = $value` sets it, and through its parent classes and
 * interfaces: what reads the property through them gets it. A read gets what is set through the class and what an
 * object of a subclass gets set as one of its parent classes. A property of `@property` tags isn't inherited the way
 * declared properties are: a write also sets it in the subclasses with the tag, and a read also gets what is set
 * through them and through the parent classes with the tag.
 *
 * The properties of an object whose taints are kept per instance (`@psalm-taint-specialize`) are that object's: what
 * is set goes into the variable holding it, and what is read comes from it. Their flows by key are those of any
 * property: the names a property of the object may have aren't known.
 *
 * @internal
 */
final class ReceiverPropertyTaints
{
    /**
     * Records a flow into a property of `$this` (`($value) -> $this->$name`) or out of it (`$this->$name -> return`)
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function addFlow(MethodStorage $storage, TaintFlowAnnotation $flow): void
    {
        if ($flow->getter !== null) {
            $getter = strtolower($flow->getter);
            if (!isset($storage->taint_getter_property_flows[$getter])) {
                $getter_flows = new MethodStorage();
                $getter_flows->setParams($storage->params);
                $storage->taint_getter_property_flows[$getter] = $getter_flows;
            }

            self::addFlow($storage->taint_getter_property_flows[$getter], $flow->withoutGetter());

            return;
        }

        if ($flow->property !== null) {
            self::addNamedPropertyFlow($storage, $flow, $flow->property);

            return;
        }

        if ($flow->property_by_key && $flow->kind === TaintFlowAnnotation::PROPERTY_READ) {
            $storage->taint_keyed_property_read = true;

            return;
        }

        $name = null;
        if ($flow->store_key !== null) {
            $name = TaintStore::getParamOffset($storage, $flow->store_key);
            if ($name === null) {
                // reported as naming no parameter
                return;
            }
        }

        if ($flow->kind === TaintFlowAnnotation::PROPERTY_READ) {
            $storage->taint_property_reads[] = ['name' => $name, 'path_type' => $flow->path_type];

            return;
        }

        $params = [];
        foreach ($flow->sources as $source_param) {
            $offset = TaintStore::getParamOffset($storage, $source_param);
            if ($offset !== null) {
                $params[] = $offset;
            }
        }

        if ($params === []) {
            return;
        }

        if ($flow->property_by_key) {
            $storage->taint_keyed_property_writes[] = $params;
        } else {
            $storage->taint_property_writes[] = ['name' => $name, 'params' => $params, 'path_type' => $flow->path_type];
        }
    }

    /**
     * Records a flow into or out of a property the annotation names (`$this->data`), or an element of it
     * (`$this->data[$key]`, `$this->data[*]`)
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function addNamedPropertyFlow(
        MethodStorage $storage,
        TaintFlowAnnotation $flow,
        string $property,
    ): void {
        $element = $flow->any_element ? '*' : null;
        if ($flow->element_key !== null) {
            $element = TaintStore::getParamOffset($storage, $flow->element_key);
            if ($element === null) {
                // reported as naming no parameter
                return;
            }
        }

        if ($flow->kind === TaintFlowAnnotation::PROPERTY_READ) {
            $storage->taint_named_property_reads[] = [
                'property' => $property,
                'element' => $element,
                'path_type' => $flow->path_type,
            ];

            return;
        }

        $params = [];
        foreach ($flow->sources as $source_param) {
            $offset = TaintStore::getParamOffset($storage, $source_param);
            if ($offset !== null) {
                $params[] = $offset;
            }
        }

        if ($params !== []) {
            $storage->taint_named_property_writes[] = [
                'property' => $property,
                'element' => $element,
                'params' => $params,
                'path_type' => $flow->path_type,
            ];
        }
    }

    /**
     * Connects what the call of a method sets to the properties of the object it is called on, and returns
     * $return_type holding what the call reads from them
     *
     * @param array<array-key, Arg> $args
     * @param string $receiver_class the class the method is called on
     * @param array<string, DataFlowNode> $receiver_parent_nodes the nodes of the object the method is called on
     * @param ?string $var_id the variable holding the object, whose taints the call changes when they are kept per
     *                        instance
     * @param ?Expr $receiver_expr the object the method is called on, null for `$this` in `parent::set()`
     * @param bool $is_returned whether the call is what the function-like whose body is analyzed returns
     */
    public static function taintCall(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        FunctionLikeStorage $storage,
        array $args,
        string $receiver_class,
        array $receiver_parent_nodes,
        ?string $var_id,
        Context $context,
        CodeLocation $call_location,
        Union $return_type,
        ?Expr $receiver_expr = null,
        bool $is_returned = false,
    ): Union {
        if (!self::hasFlows($storage)) {
            return $return_type;
        }

        // an unpacked or unknown named argument may be given to any parameter: any of them may be the value, and the
        // name may be any
        $args_by_param = TaintStore::getArgsByParam($storage, $args);

        // a method of `$this`, or of the objects a getter of `$this` returns, called in the body of a method declaring
        // flows into and out of their properties
        $receiver_getter = self::getReceiverGetter($var_id, $receiver_expr);
        $forwarded_params = $receiver_getter === false
            ? []
            : self::getForwardedParams($statements_analyzer, $args_by_param);
        $enclosing_flows = $receiver_getter === false || $forwarded_params === []
            ? null
            : self::getEnclosingFlows($statements_analyzer, $receiver_getter);

        $return_type = self::taintCallOf(
            $statements_analyzer,
            $graph,
            $storage,
            $args,
            $args_by_param,
            $receiver_class,
            $receiver_parent_nodes,
            $var_id,
            $context,
            $call_location,
            $return_type,
            $enclosing_flows,
            $forwarded_params,
            $is_returned,
            '',
        );

        // the flows of the objects the getters of the object return: the properties of the classes the getters return
        foreach ($storage->taint_getter_property_flows as $getter => $getter_flows) {
            foreach (self::getGetterClasses($statements_analyzer, $receiver_class, $getter, $call_location) as $class) {
                $return_type = self::taintCallOf(
                    $statements_analyzer,
                    $graph,
                    $getter_flows,
                    $args,
                    $args_by_param,
                    $class,
                    [],
                    null,
                    $context,
                    $call_location,
                    $return_type,
                    $receiver_getter === null
                        ? self::getEnclosingFlows($statements_analyzer, $getter)
                        : null,
                    $forwarded_params,
                    $is_returned,
                    $getter . '()->',
                );
            }
        }

        return $return_type;
    }

    /**
     * Whether a method declares flows into or out of properties
     *
     * @psalm-mutation-free
     */
    private static function hasFlows(FunctionLikeStorage $storage): bool
    {
        return $storage->taint_property_writes !== []
            || $storage->taint_property_reads !== []
            || $storage->taint_keyed_property_writes !== []
            || $storage->taint_keyed_property_read
            || $storage->taint_named_property_writes !== []
            || $storage->taint_named_property_reads !== []
            || $storage->taint_getter_property_flows !== [];
    }

    /**
     * See taintCall(): $enclosing_flows are the flows of the method whose body is analyzed into and out of the
     * properties of the object the call is on, and $forwarded_params the offsets of its parameters by those of the
     * parameters of the method called they are given unchanged. A flow of the call they cover is left to the calls of
     * that method (see isForwardedWrite()). $via is what the labels of the nodes of the flows of a getter start with.
     *
     * @param array<array-key, Arg> $args
     * @param array<int, list<Arg>>|null $args_by_param
     * @param array<string, DataFlowNode> $receiver_parent_nodes
     * @param array<int, int> $forwarded_params
     */
    private static function taintCallOf(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        FunctionLikeStorage $storage,
        array $args,
        ?array $args_by_param,
        string $receiver_class,
        array $receiver_parent_nodes,
        ?string $var_id,
        Context $context,
        CodeLocation $call_location,
        Union $return_type,
        ?FunctionLikeStorage $enclosing_flows,
        array $forwarded_params,
        bool $is_returned,
        string $via,
    ): Union {
        $codebase = $statements_analyzer->getCodebase();
        if (!$codebase->classlike_storage_provider->has($receiver_class)) {
            return $return_type;
        }

        $class_storage = $codebase->classlike_storage_provider->get($receiver_class);

        foreach ($storage->taint_named_property_reads as $index => $read) {
            $fetch_node = DataFlowNode::getForAssignment(
                '$this->' . $read['property'] . ' fetch ' . $index,
                $call_location,
            );
            $read_node = DataFlowNode::getForAssignment(
                '$this->' . $read['property'] . ' read ' . $index,
                $call_location,
            );

            $graph->addNode($fetch_node);
            $graph->addNode($read_node);

            if (self::isPropertyBag($codebase, $class_storage, $read['property'])) {
                self::addBagRead(
                    $statements_analyzer,
                    $graph,
                    $class_storage,
                    $read,
                    $index,
                    $args_by_param,
                    $receiver_parent_nodes,
                    $fetch_node,
                    $read_node,
                    $call_location,
                );
            }

            self::addPaths(
                $graph,
                $fetch_node,
                $read_node,
                self::getElementPathTypes(
                    $statements_analyzer,
                    'fetch',
                    $read['element'],
                    $read['path_type'],
                    $args_by_param,
                ),
                $call_location,
            );

            if ($class_storage->specialize_instance) {
                foreach ($receiver_parent_nodes as $parent_node) {
                    $graph->addPath($parent_node, $fetch_node, 'property-fetch-' . $read['property']);
                }
            } else {
                self::addRead($codebase, $graph, $class_storage, [[true, $read['property']]], $fetch_node);
            }

            $return_type = $return_type->addParentNodes([$read_node->id => $read_node]);
        }

        foreach ($storage->taint_property_reads as $index => $read) {
            if ($is_returned
                && $enclosing_flows !== null
                && self::isForwardedRead($enclosing_flows, $read, $forwarded_params)
            ) {
                continue;
            }

            $fetch_node = DataFlowNode::getForAssignment('$this->' . $via . 'property fetch ' . $index, $call_location);
            $read_node = DataFlowNode::getForAssignment('$this->' . $via . 'property read ' . $index, $call_location);

            $graph->addNode($fetch_node);
            $graph->addNode($read_node);
            $graph->addPath($fetch_node, $read_node, $read['path_type']);

            $names = self::getNames($statements_analyzer, $read['name'], $args_by_param);

            if ($class_storage->specialize_instance) {
                // what the object holds: the property of a name known exactly, any of them else
                foreach ($receiver_parent_nodes as $parent_node) {
                    self::addPaths(
                        $graph,
                        $parent_node,
                        $fetch_node,
                        self::getNamePathTypes('fetch', $names),
                        $call_location,
                    );
                }
            } else {
                self::addRead($codebase, $graph, $class_storage, $names, $fetch_node);
            }

            $return_type = $return_type->addParentNodes([$read_node->id => $read_node]);
        }

        if ($storage->taint_keyed_property_read
            && !($is_returned && $enclosing_flows !== null && $enclosing_flows->taint_keyed_property_read)
        ) {
            $read_node = DataFlowNode::getForAssignment('$this->' . $via . 'properties read', $call_location);
            $graph->addNode($read_node);

            if ($class_storage->specialize_instance) {
                $fetch_node = DataFlowNode::getForAssignment('$this->' . $via . 'properties fetch', $call_location);
                $graph->addNode($fetch_node);
                $graph->addPath($fetch_node, $read_node, 'arrayvalue-assignment');

                foreach ($receiver_parent_nodes as $parent_node) {
                    $graph->addPath($parent_node, $fetch_node, 'property-fetch');
                }
            } else {
                self::addKeyedRead($codebase, $graph, $class_storage, $read_node);
            }

            $return_type = $return_type->addParentNodes([$read_node->id => $read_node]);
        }

        self::taintWrites(
            $statements_analyzer,
            $graph,
            $storage,
            $class_storage,
            $args,
            $args_by_param,
            $var_id,
            null,
            $context,
            $call_location,
            $enclosing_flows,
            $forwarded_params,
            $via,
        );

        return $return_type;
    }

    /**
     * What a call is on: `$this` (null), the objects a getter of `$this` returns (its lowercase name), or else false
     *
     * @return lowercase-string|false|null
     * @psalm-mutation-free
     */
    private static function getReceiverGetter(?string $var_id, ?Expr $receiver_expr): string|false|null
    {
        if ($var_id === '$this') {
            return null;
        }

        if ($receiver_expr instanceof MethodCall
            && $receiver_expr->var instanceof Variable
            && $receiver_expr->var->name === 'this'
            && $receiver_expr->name instanceof Identifier
            && $receiver_expr->getArgs() === []
            && !$receiver_expr->isFirstClassCallable()
        ) {
            return strtolower($receiver_expr->name->name);
        }

        return false;
    }

    /**
     * The offsets of the parameters of the method whose body is analyzed by those of the parameters of the method it
     * calls that are given them unchanged: the variable of the parameter, not assigned since (a check narrowing its
     * type keeps its value)
     *
     * @param array<int, list<Arg>>|null $args_by_param
     * @return array<int, int>
     */
    private static function getForwardedParams(StatementsAnalyzer $statements_analyzer, ?array $args_by_param): array
    {
        if ($args_by_param === null) {
            return [];
        }

        $forwarded = [];
        foreach ($args_by_param as $offset => $param_args) {
            $enclosing_offset = count($param_args) === 1
                ? self::getUnchangedParamOffset($statements_analyzer, $param_args[0]->value)
                : null;

            if ($enclosing_offset !== null) {
                $forwarded[$offset] = $enclosing_offset;
            }
        }

        return $forwarded;
    }

    /**
     * The offset of the parameter of the method whose body is analyzed that $expr is, unchanged: the variable of the
     * parameter, not assigned since (a check narrowing it to a scalar leaves it the value it was given, with fewer
     * taints), or null. The key of an array assignment has no type of its own: its variable in $context has it.
     */
    public static function getUnchangedParamOffset(
        StatementsAnalyzer $statements_analyzer,
        Expr $expr,
        ?Context $context = null,
    ): ?int {
        $source = $statements_analyzer->getSource();
        if (!$expr instanceof Variable
            || !is_string($expr->name)
            || !$source instanceof FunctionLikeAnalyzer
            || $source instanceof ClosureAnalyzer
        ) {
            return null;
        }

        foreach ($source->getFunctionLikeStorage($statements_analyzer)->params as $offset => $param) {
            if ($param->name !== $expr->name || $param->location === null || $param->by_ref) {
                continue;
            }

            $param_node_id = DataFlowNode::getForAssignment('$' . $param->name, $param->location)->id;
            $parent_nodes = ($context?->vars_in_scope['$' . $param->name] ?? null)?->parent_nodes
                ?? $statements_analyzer->node_data->getType($expr)->parent_nodes
                ?? [];

            $is_param = $parent_nodes !== [];
            foreach ($parent_nodes as $parent_node) {
                $is_param = $is_param && ($parent_node->getNarrowedNodeId() ?? $parent_node->id) === $param_node_id;
            }

            return $is_param ? $offset : null;
        }

        return null;
    }

    /**
     * The flows the method whose body is analyzed declares into and out of the properties of `$this` ($getter null),
     * or of the objects the getter of `$this` returns
     *
     * @param lowercase-string|null $getter
     */
    public static function getEnclosingFlows(StatementsAnalyzer $statements_analyzer, ?string $getter): ?MethodStorage
    {
        $source = $statements_analyzer->getSource();
        if (!$source instanceof MethodAnalyzer) {
            return null;
        }

        $enclosing_storage = $source->getFunctionLikeStorage($statements_analyzer);
        if (!$enclosing_storage instanceof MethodStorage) {
            return null;
        }

        return $getter === null ? $enclosing_storage : $enclosing_storage->taint_getter_property_flows[$getter] ?? null;
    }

    /**
     * Whether a write by name of a method called in the body of another forwards the parameters of that one which it
     * declares a write of: `__set($name, $value) { parent::__set($name, $value); }` with
     * `@psalm-flow ($value) -> $this->$name`. The calls of the other method set what it declares; in its body, the name
     * would be any.
     *
     * @param array{name: ?int, params: list<int>, path_type: string} $write
     * @param array<int, int> $forwarded_params
     * @psalm-mutation-free
     */
    private static function isForwardedWrite(
        FunctionLikeStorage $enclosing_flows,
        array $write,
        array $forwarded_params,
    ): bool {
        $name = $write['name'] === null ? null : ($forwarded_params[$write['name']] ?? false);
        $params = [];
        foreach ($write['params'] as $param) {
            if (!isset($forwarded_params[$param])) {
                return false;
            }

            $params[] = $forwarded_params[$param];
        }

        if ($name === false) {
            return false;
        }

        foreach ($enclosing_flows->taint_property_writes as $declared) {
            if (($declared['name'] === null || $declared['name'] === $name)
                && $declared['path_type'] === $write['path_type']
                && array_diff($params, $declared['params']) === []
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a write by key of a method called in the body of another forwards the arrays that one declares a write
     * by key of (see isForwardedWrite())
     *
     * @param list<int> $params
     * @param array<int, int> $forwarded_params
     * @psalm-mutation-free
     */
    private static function isForwardedKeyedWrite(
        FunctionLikeStorage $enclosing_flows,
        array $params,
        array $forwarded_params,
    ): bool {
        $enclosing_params = [];
        foreach ($params as $param) {
            if (!isset($forwarded_params[$param])) {
                return false;
            }

            $enclosing_params[] = $forwarded_params[$param];
        }

        foreach ($enclosing_flows->taint_keyed_property_writes as $declared) {
            if (array_diff($enclosing_params, $declared) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a read by name of a method called in the body of another, and returned by it, forwards the name that
     * one declares a read of: `__get($name) { return parent::__get($name); }` with
     * `@psalm-flow $this->$name -> return` (see isForwardedWrite())
     *
     * @param array{name: ?int, path_type: string} $read
     * @param array<int, int> $forwarded_params
     * @psalm-mutation-free
     */
    private static function isForwardedRead(
        FunctionLikeStorage $enclosing_flows,
        array $read,
        array $forwarded_params,
    ): bool {
        $name = $read['name'] === null ? null : ($forwarded_params[$read['name']] ?? false);
        if ($name === false) {
            return false;
        }

        foreach ($enclosing_flows->taint_property_reads as $declared) {
            if (($declared['name'] === null || $declared['name'] === $name)
                && $declared['path_type'] === $read['path_type']
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The classes of the objects the getter of the objects of $class returns, whose properties the flows of the getter
     * set and return. Reported if it returns no objects of a class whose properties are shared by its objects.
     *
     * @param lowercase-string $getter
     * @return list<string>
     */
    private static function getGetterClasses(
        StatementsAnalyzer $statements_analyzer,
        string $class,
        string $getter,
        CodeLocation $call_location,
    ): array {
        $codebase = $statements_analyzer->getCodebase();
        $method_id = new MethodIdentifier($class, $getter);
        $classes = [];

        if ($codebase->methods->methodExists($codebase, $method_id)) {
            $self_class = null;
            $return_type = $codebase->methods->getMethodReturnType($codebase, $method_id, $self_class);

            foreach ($return_type?->getAtomicTypes() ?? [] as $atomic) {
                if ($atomic instanceof TNull) {
                    continue;
                }

                if (!$atomic instanceof TNamedObject
                    || !$codebase->classlike_storage_provider->has($atomic->value)
                    || $codebase->classlike_storage_provider->get($atomic->value)->specialize_instance
                ) {
                    $classes = [];
                    break;
                }

                $classes[] = $atomic->value;
            }
        }

        if ($classes === []) {
            IssueBuffer::maybeAdd(
                new InvalidDocblock(
                    '@psalm-flow names the properties of what ' . $class . '::' . $getter . '() returns, which'
                        . ' is not an object of a class whose objects share their taints, or nothing',
                    $call_location,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        return $classes;
    }

    /**
     * Connects what a constructor sets to the properties of the object it constructs (see taintCall()), and returns
     * $object_type holding what is set, when the taints of the properties of the class are kept per instance
     *
     * @param array<array-key, Arg> $args
     */
    public static function taintConstruction(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        MethodStorage $storage,
        array $args,
        string $class,
        CodeLocation $call_location,
        Union $object_type,
    ): Union {
        if ($storage->taint_property_writes === []
            && $storage->taint_keyed_property_writes === []
            && $storage->taint_named_property_writes === []
            && $storage->taint_getter_property_flows === []
        ) {
            return $object_type;
        }

        $codebase = $statements_analyzer->getCodebase();
        if (!$codebase->classlike_storage_provider->has($class)) {
            return $object_type;
        }

        $class_storage = $codebase->classlike_storage_provider->get($class);
        $object_node = DataFlowNode::getForAssignment('new object with properties', $call_location);
        $args_by_param = TaintStore::getArgsByParam($storage, $args);

        if (self::taintWrites(
            $statements_analyzer,
            $graph,
            $storage,
            $class_storage,
            $args,
            $args_by_param,
            null,
            $object_node,
            null,
            $call_location,
        ) && $class_storage->specialize_instance) {
            $graph->addNode($object_node);
            $object_type = $object_type->addParentNodes([$object_node->id => $object_node]);
        }

        foreach ($storage->taint_getter_property_flows as $getter => $getter_flows) {
            foreach (self::getGetterClasses($statements_analyzer, $class, $getter, $call_location) as $getter_class) {
                self::taintWrites(
                    $statements_analyzer,
                    $graph,
                    $getter_flows,
                    $codebase->classlike_storage_provider->get($getter_class),
                    $args,
                    $args_by_param,
                    null,
                    null,
                    null,
                    $call_location,
                    null,
                    [],
                    $getter . '()->',
                );
            }
        }

        return $object_type;
    }

    /**
     * Connects what a call sets to the properties of the object it is called on, or that it constructs: the object in
     * $var_id or $object_node, when their taints are kept per instance. Returns whether it sets any.
     *
     * @param array<array-key, Arg> $args
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     * @param array<int, int> $forwarded_params see taintCallOf()
     */
    private static function taintWrites(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        FunctionLikeStorage $storage,
        ClassLikeStorage $class_storage,
        array $args,
        ?array $args_by_param,
        ?string $var_id,
        ?DataFlowNode $object_node,
        ?Context $context,
        CodeLocation $call_location,
        ?FunctionLikeStorage $enclosing_flows = null,
        array $forwarded_params = [],
        string $via = '',
    ): bool {
        $codebase = $statements_analyzer->getCodebase();
        $sets_any = false;

        foreach ($storage->taint_named_property_writes as $index => $write) {
            $sets_any = self::taintNamedWrite(
                $statements_analyzer,
                $graph,
                $class_storage,
                $write,
                $index,
                $args,
                $args_by_param,
                $var_id,
                $object_node,
                $context,
                $call_location,
            ) || $sets_any;
        }

        foreach ($storage->taint_property_writes as $index => $write) {
            if ($enclosing_flows !== null && self::isForwardedWrite($enclosing_flows, $write, $forwarded_params)) {
                continue;
            }

            $write_node = DataFlowNode::getForAssignment('$this->' . $via . 'property write ' . $index, $call_location);

            // `foreach ($values as $name => $value) $object->set($name, $value)`: each element of $values is set to
            // the property of its key, as `($values) -> $this->{key}` sets them
            $copied_array_nodes = $class_storage->specialize_instance
                ? null
                : self::getElementCopySource($statements_analyzer, $context, $args_by_param, $write);
            if ($copied_array_nodes !== null) {
                $graph->addNode($write_node);
                foreach ($copied_array_nodes as $array_node) {
                    $graph->addPath($array_node, $write_node, '=');
                }

                self::addKeyedWrite($codebase, $graph, $class_storage, $write_node);

                continue;
            }

            if (!self::addValuePaths(
                $statements_analyzer,
                $graph,
                $args,
                $args_by_param,
                $write['params'],
                $write_node,
                $call_location,
                [$write['path_type']],
            )) {
                continue;
            }

            $sets_any = true;
            $names = self::getNames($statements_analyzer, $write['name'], $args_by_param);

            if ($class_storage->specialize_instance) {
                self::addInstanceWrite(
                    $graph,
                    $context,
                    $var_id,
                    $object_node,
                    'property write ' . $index,
                    $names,
                    $write_node,
                    $call_location,
                );
            } else {
                self::addWrite($codebase, $graph, $class_storage, $names, $write_node);
            }
        }

        foreach ($storage->taint_keyed_property_writes as $index => $params) {
            if ($enclosing_flows !== null
                && self::isForwardedKeyedWrite($enclosing_flows, $params, $forwarded_params)
            ) {
                continue;
            }

            $write_node = DataFlowNode::getForAssignment(
                '$this->' . $via . 'properties write ' . $index,
                $call_location,
            );

            if ($class_storage->specialize_instance) {
                if (self::addValuePaths(
                    $statements_analyzer,
                    $graph,
                    $args,
                    $args_by_param,
                    $params,
                    $write_node,
                    $call_location,
                    ['arrayvalue-fetch'],
                )) {
                    $sets_any = true;
                    self::addInstanceWrite(
                        $graph,
                        $context,
                        $var_id,
                        $object_node,
                        'properties write ' . $index,
                        [[false, '']],
                        $write_node,
                        $call_location,
                    );
                }
            } elseif (self::addValuePaths(
                $statements_analyzer,
                $graph,
                $args,
                $args_by_param,
                $params,
                $write_node,
                $call_location,
            )) {
                $sets_any = true;
                self::addKeyedWrite($codebase, $graph, $class_storage, $write_node);
            }
        }

        return $sets_any;
    }

    /**
     * Connects what a call sets to a property its annotation names, or to an element of it (see taintWrites())
     *
     * @param array{property: string, element: int|'*'|null, params: list<int>, path_type: string} $write
     * @param array<array-key, Arg> $args
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     */
    private static function taintNamedWrite(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $write,
        int $index,
        array $args,
        ?array $args_by_param,
        ?string $var_id,
        ?DataFlowNode $object_node,
        ?Context $context,
        CodeLocation $call_location,
    ): bool {
        $codebase = $statements_analyzer->getCodebase();
        $write_node = DataFlowNode::getForAssignment(
            '$this->' . $write['property'] . ' write ' . $index,
            $call_location,
        );

        $names = [[true, $write['property']]];
        $is_bag = self::isPropertyBag($codebase, $class_storage, $write['property']);

        // `foreach ($values as $name => $value) $object->set($name, $value)` (see taintWrites())
        $copied_array_nodes = $is_bag && is_int($write['element']) && !$class_storage->specialize_instance
            ? self::getElementCopySource(
                $statements_analyzer,
                $context,
                $args_by_param,
                ['name' => $write['element'], 'params' => $write['params'], 'path_type' => $write['path_type']],
            )
            : null;
        if ($copied_array_nodes !== null) {
            $graph->addNode($write_node);
            foreach ($copied_array_nodes as $array_node) {
                $graph->addPath($array_node, $write_node, '=');
            }

            self::addWrite($codebase, $graph, $class_storage, $names, $write_node);
            self::addKeyedBagWrite($codebase, $graph, $class_storage, $write_node, $index, $call_location);

            return false;
        }

        if (!self::addValuePaths(
            $statements_analyzer,
            $graph,
            $args,
            $args_by_param,
            $write['params'],
            $write_node,
            $call_location,
            self::getElementPathTypes(
                $statements_analyzer,
                'assignment',
                $write['element'],
                $write['path_type'],
                $args_by_param,
            ),
        )) {
            return false;
        }

        $instance_node = null;

        if ($class_storage->specialize_instance) {
            $instance_node = self::addInstanceWrite(
                $graph,
                $context,
                $var_id,
                $object_node,
                '$this->' . $write['property'] . ' write ' . $index,
                $names,
                $write_node,
                $call_location,
            );
        } else {
            self::addWrite($codebase, $graph, $class_storage, $names, $write_node);
        }

        if ($is_bag) {
            self::addBagWrite(
                $statements_analyzer,
                $graph,
                $class_storage,
                $write,
                $index,
                $args,
                $args_by_param,
                $write_node,
                $instance_node,
                $call_location,
            );
        }

        return true;
    }

    /**
     * Sets the properties the write of a property bag, reaching $write_node, or of one of its elements may set, of the
     * object in $instance_node when their taints are kept per instance
     *
     * @param array{property: string, element: int|'*'|null, params: list<int>, path_type: string} $write
     * @param array<array-key, Arg> $args
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     */
    private static function addBagWrite(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $write,
        int $index,
        array $args,
        ?array $args_by_param,
        DataFlowNode $write_node,
        ?DataFlowNode $instance_node,
        CodeLocation $call_location,
    ): void {
        $codebase = $statements_analyzer->getCodebase();

        if ($write['element'] === null) {
            if (!$class_storage->specialize_instance) {
                self::addKeyedBagWrite($codebase, $graph, $class_storage, $write_node, $index, $call_location);
            } elseif ($instance_node !== null) {
                foreach (self::getInstanceBagNames($codebase, $class_storage, [[false, '']]) as [, $name]) {
                    $element_node = DataFlowNode::getForAssignment(
                        '$this->' . $name . ' bag write ' . $index,
                        $call_location,
                    );
                    $graph->addNode($element_node);
                    $graph->addPath($write_node, $element_node, 'arrayvalue-fetch-\'' . $name . '\'');
                    $graph->addPath($element_node, $instance_node, 'property-assignment-' . $name);
                }
            }

            return;
        }

        $element_node = DataFlowNode::getForAssignment('bag property write ' . $index, $call_location);
        self::addValuePaths(
            $statements_analyzer,
            $graph,
            $args,
            $args_by_param,
            $write['params'],
            $element_node,
            $call_location,
        );

        $bag_names = $write['element'] === '*'
            ? [[false, '']]
            : self::getNames($statements_analyzer, $write['element'], $args_by_param);

        if (!$class_storage->specialize_instance) {
            self::addWrite($codebase, $graph, $class_storage, $bag_names, $element_node, true);
        } elseif ($instance_node !== null) {
            self::addPaths(
                $graph,
                $element_node,
                $instance_node,
                self::getNamePathTypes(
                    'assignment',
                    self::getInstanceBagNames($codebase, $class_storage, $bag_names),
                ),
                $call_location,
            );
        }
    }

    /**
     * Makes $read_node, or the array in $fetch_node, get the properties the read of a property bag or of one of its
     * elements may return
     *
     * @param array{property: string, element: int|'*'|null, path_type: string} $read
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     * @param array<string, DataFlowNode> $receiver_parent_nodes
     */
    private static function addBagRead(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $read,
        int $index,
        ?array $args_by_param,
        array $receiver_parent_nodes,
        DataFlowNode $fetch_node,
        DataFlowNode $read_node,
        CodeLocation $call_location,
    ): void {
        $codebase = $statements_analyzer->getCodebase();
        $names = $read['element'] === null || $read['element'] === '*'
            ? [[false, '']]
            : self::getNames($statements_analyzer, $read['element'], $args_by_param);

        if ($read['element'] !== null) {
            $element_node = DataFlowNode::getForAssignment('bag property fetch ' . $index, $call_location);
            $graph->addNode($element_node);
            $graph->addPath($element_node, $read_node, $read['path_type']);

            if (!$class_storage->specialize_instance) {
                self::addRead($codebase, $graph, $class_storage, $names, $element_node, true);

                return;
            }

            $path_types = self::getNamePathTypes(
                'fetch',
                self::getInstanceBagNames($codebase, $class_storage, $names),
            );
            foreach ($receiver_parent_nodes as $parent_node) {
                self::addPaths($graph, $parent_node, $element_node, $path_types, $call_location);
            }

            return;
        }

        if (!$class_storage->specialize_instance) {
            // a node of its own, as there is only one path from a node to another: those of the array property and of
            // its elements may come from the same one
            $array_node = DataFlowNode::getForAssignment('bag properties fetch ' . $index, $call_location);
            $graph->addNode($array_node);
            $graph->addPath($array_node, $fetch_node, '=');

            self::addKeyedRead($codebase, $graph, $class_storage, $array_node, true);

            return;
        }

        foreach (self::getInstanceBagNames($codebase, $class_storage, $names) as [, $name]) {
            $element_node = DataFlowNode::getForAssignment('$this->' . $name . ' bag fetch ' . $index, $call_location);
            $graph->addNode($element_node);
            $graph->addPath($element_node, $fetch_node, 'arrayvalue-assignment-\'' . $name . '\'');

            foreach ($receiver_parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $element_node, 'property-fetch-' . $name);
            }
        }
    }

    /**
     * Sets each property of the property bag to what is under its name in the arrays reaching $write_node, through a
     * node of its own, as there is only one path from a node to another: those into the array property and its elements
     * may go to the same one
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function addKeyedBagWrite(
        Codebase $codebase,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        DataFlowNode $write_node,
        int $index,
        CodeLocation $call_location,
    ): void {
        $array_node = DataFlowNode::getForAssignment('bag properties write ' . $index, $call_location);
        $graph->addNode($array_node);
        $graph->addPath($write_node, $array_node, '=');

        self::addKeyedWrite($codebase, $graph, $class_storage, $array_node, true);
    }

    /**
     * The properties an object whose taints are kept per instance holds in its property bag, of those the names can be
     *
     * @param list<array{bool, string}> $names
     * @return list<array{true, string}>
     * @psalm-capabilities read-props
     */
    private static function getInstanceBagNames(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        array $names,
    ): array {
        $bag_names = [];
        foreach (self::getPropertyNames($codebase, $class_storage, $names, true) as $name) {
            if (!self::isHeldOutsideBag($codebase, $class_storage, $name)) {
                $bag_names[] = [true, $name];
            }
        }

        return $bag_names;
    }

    /**
     * Whether the property is the property bag of the class, or of the classes and interfaces it extends or the
     * classes extending it, which the object may be one of
     *
     * @psalm-capabilities read-props
     */
    private static function isPropertyBag(Codebase $codebase, ClassLikeStorage $class_storage, string $property): bool
    {
        foreach ([
            $class_storage,
            ...self::getAncestors($codebase, $class_storage),
            ...self::getSubclasses($codebase, $class_storage),
        ] as $storage) {
            if ($storage->taint_property_bag === $property) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an object of the class holds the property as a declared one, not in its property bag: one it declares,
     * unless it has a `@property` tag for its accesses from outside the class, where it isn't visible
     *
     * @psalm-capabilities read-props
     */
    private static function isHeldOutsideBag(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $prop_name,
    ): bool {
        $declaring_class = $class_storage->declaring_property_ids[$prop_name] ?? null;
        $property = $declaring_class !== null && $codebase->classlike_storage_provider->has($declaring_class)
            ? $codebase->classlike_storage_provider->get($declaring_class)->properties[$prop_name] ?? null
            : null;

        return $property !== null
            && !$property->is_static
            && ($property->visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC
                || !self::hasPropertyTag($class_storage, $prop_name));
    }

    /**
     * @psalm-mutation-free
     */
    private static function hasPropertyTag(ClassLikeStorage $storage, string $prop_name): bool
    {
        return isset($storage->pseudo_property_get_types['$' . $prop_name])
            || isset($storage->pseudo_property_set_types['$' . $prop_name]);
    }

    /**
     * The paths into ($kind `assignment`) or out of ($kind `fetch`) a property under $element: the key of the element
     * given to the parameter at that offset, as the analysis knows it, any key for `*`, and $path_type for the
     * property itself
     *
     * @param 'assignment'|'fetch' $kind
     * @param int|'*'|null $element
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     * @return list<string>
     */
    private static function getElementPathTypes(
        StatementsAnalyzer $statements_analyzer,
        string $kind,
        int|string|null $element,
        string $path_type,
        ?array $args_by_param,
    ): array {
        if ($element === null) {
            return [$path_type];
        }

        $path_types = [];
        $names = $element === '*' ? [[false, '']] : self::getNames($statements_analyzer, $element, $args_by_param);
        foreach ($names as [$is_exact, $known]) {
            $path_types['arrayvalue-' . $kind . match (true) {
                $is_exact => '-\'' . $known . '\'',
                $known !== '' => '-\'' . $known . '\'*',
                default => '',
            }] = true;
        }

        return array_keys($path_types);
    }

    /**
     * The parent nodes of the array whose elements the write of a property by name $write copies under their own key,
     * if it does: the call is in the body of a foreach loop over the array, and given its key variable as the name and
     * its value variable as the value, not reassigned since (see Context::$foreach_element_copies and
     * ArrayAssignmentAnalyzer::getElementCopySource())
     *
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     * @param array{name: ?int, params: list<int>, path_type: string} $write
     * @return array<string, DataFlowNode>|null
     * @psalm-capabilities read-props
     */
    private static function getElementCopySource(
        StatementsAnalyzer $statements_analyzer,
        ?Context $context,
        ?array $args_by_param,
        array $write,
    ): ?array {
        if ($write['name'] === null
            || $context === null
            || $args_by_param === null
            || $write['path_type'] !== 'arg'
            || count($write['params']) !== 1
        ) {
            return null;
        }

        $name_args = $args_by_param[$write['name']] ?? [];
        $value_args = $args_by_param[$write['params'][0]] ?? [];
        if (count($name_args) !== 1 || count($value_args) !== 1) {
            return null;
        }

        $name = $name_args[0]->value;
        $value = $value_args[0]->value;
        if (!$name instanceof Variable
            || !is_string($name->name)
            || !$value instanceof Variable
            || !is_string($value->name)
            || !isset($context->foreach_element_copies['$' . $value->name])
        ) {
            return null;
        }

        [$key_var_id, $key_node_ids, $value_node_ids, $array_nodes] =
            $context->foreach_element_copies['$' . $value->name];

        $value_type = $statements_analyzer->node_data->getType($value);

        // what the fetch of the element holds that the array doesn't (see ArrayAssignmentAnalyzer)
        foreach ($value_type->parent_nodes ?? [] as $value_node) {
            if ($statements_analyzer->taint_flow_graph?->isSource($value_node)) {
                return null;
            }
        }

        $name_type = $statements_analyzer->node_data->getType($name);

        return $key_var_id === '$' . $name->name
            && ArrayAssignmentAnalyzer::getValueNodeIds($name_type) === $key_node_ids
            && ArrayAssignmentAnalyzer::getValueNodeIds($value_type) === $value_node_ids
            ? $array_nodes
            : null;
    }

    /**
     * Sets the property $name of `$this`, in a method of $class, to what reaches $write_node, as `$this->name = $value`
     * does through these flows
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function addWriteOfThis(
        Codebase $codebase,
        TaintFlowGraph $graph,
        string $class,
        string $name,
        DataFlowNode $write_node,
        Context $context,
        CodeLocation $location,
    ): void {
        if (!$codebase->classlike_storage_provider->has($class)) {
            return;
        }

        $class_storage = $codebase->classlike_storage_provider->get($class);
        $graph->addNode($write_node);

        if ($class_storage->specialize_instance) {
            self::addInstanceWrite(
                $graph,
                $context,
                '$this',
                null,
                'property bag write',
                [[true, $name]],
                $write_node,
                $location,
            );
        } else {
            self::addWrite($codebase, $graph, $class_storage, [[true, $name]], $write_node);
        }
    }

    /**
     * Makes $read_node the array of the properties the property bag of `$this` holds, under their names: what
     * `$this->properties` holds in a method of the class
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function addKeyedBagReadOfThis(
        Codebase $codebase,
        TaintFlowGraph $graph,
        string $class,
        DataFlowNode $read_node,
        Context $context,
    ): void {
        if (!$codebase->classlike_storage_provider->has($class)) {
            return;
        }

        $class_storage = $codebase->classlike_storage_provider->get($class);
        $graph->addNode($read_node);

        if ($class_storage->specialize_instance) {
            foreach ($context->vars_in_scope['$this']->parent_nodes ?? [] as $parent_node) {
                $graph->addPath($parent_node, $read_node, 'property-fetch');
            }
        } else {
            self::addKeyedRead($codebase, $graph, $class_storage, $read_node, true);
        }
    }

    /**
     * Makes $fetch_node get the property $name of `$this`, in a method of $class, as `$this->name` does through these
     * flows
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function addReadOfThis(
        Codebase $codebase,
        TaintFlowGraph $graph,
        string $class,
        string $name,
        DataFlowNode $fetch_node,
        Context $context,
    ): void {
        if (!$codebase->classlike_storage_provider->has($class)) {
            return;
        }

        $class_storage = $codebase->classlike_storage_provider->get($class);
        $graph->addNode($fetch_node);

        if ($class_storage->specialize_instance) {
            foreach ($context->vars_in_scope['$this']->parent_nodes ?? [] as $parent_node) {
                $graph->addPath($parent_node, $fetch_node, 'property-fetch-' . $name);
            }
        } else {
            self::addRead($codebase, $graph, $class_storage, [[true, $name]], $fetch_node);
        }
    }

    /**
     * Adds a path of each of the types from $from to $to: several go through nodes of their own, as there is only one
     * path from a node to another
     *
     * @param list<string> $path_types
     * @psalm-capabilities read-props|write-props
     */
    private static function addPaths(
        TaintFlowGraph $graph,
        DataFlowNode $from,
        DataFlowNode $to,
        array $path_types,
        CodeLocation $location,
    ): void {
        if (count($path_types) === 1) {
            $graph->addPath($from, $to, $path_types[0]);

            return;
        }

        foreach ($path_types as $path_type) {
            $path_node = DataFlowNode::getForAssignment($to->label . ' ' . $path_type, $location);
            $graph->addNode($path_node);
            $graph->addPath($from, $path_node, '=');
            $graph->addPath($path_node, $to, $path_type);
        }
    }

    /**
     * The paths into ($kind `assignment`) or out of ($kind `fetch`) the properties the names can be of an object whose
     * taints are kept per instance
     *
     * @param 'assignment'|'fetch' $kind
     * @param list<array{bool, string}> $names
     * @return list<string>
     * @psalm-pure
     */
    private static function getNamePathTypes(string $kind, array $names): array
    {
        $path_types = [];
        foreach ($names as [$is_exact, $known]) {
            $path_types['property-' . $kind . ($is_exact ? '-' . $known : '')] = true;
        }

        return array_keys($path_types);
    }

    /**
     * Adds paths from the arguments given to the parameters at the offsets $params into $write_node, and $write_node
     * if there are any
     *
     * @param array<array-key, Arg> $args
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     * @param list<int> $params
     * @param list<string> $path_types
     * @psalm-capabilities read-props|write-props
     */
    private static function addValuePaths(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        array $args,
        ?array $args_by_param,
        array $params,
        DataFlowNode $write_node,
        CodeLocation $call_location,
        array $path_types = ['arg'],
    ): bool {
        $value_args = $args;
        if ($args_by_param !== null) {
            $value_args = [];
            foreach ($params as $offset) {
                $value_args = [...$value_args, ...($args_by_param[$offset] ?? [])];
            }
        }

        $has_value = false;
        foreach ($value_args as $arg) {
            $arg_type = $statements_analyzer->node_data->getType($arg->value);
            foreach ($arg_type->parent_nodes ?? [] as $parent_node) {
                self::addPaths($graph, $parent_node, $write_node, $path_types, $call_location);
                $has_value = true;
            }
        }

        if ($has_value) {
            $graph->addNode($write_node);
        }

        return $has_value;
    }

    /**
     * Sets the properties the names can be of the object in $var_id, or of $object_node, whose taints are kept per
     * instance, to what reaches $write_node: the object holds it from now on, as an assignment to its property makes
     * it. Returns the node of the object.
     *
     * @param list<array{bool, string}> $names
     * @psalm-capabilities read-props|write-props
     */
    private static function addInstanceWrite(
        TaintFlowGraph $graph,
        ?Context $context,
        ?string $var_id,
        ?DataFlowNode $object_node,
        string $write_label,
        array $names,
        DataFlowNode $write_node,
        CodeLocation $call_location,
    ): ?DataFlowNode {
        if ($object_node !== null) {
            self::addPaths(
                $graph,
                $write_node,
                $object_node,
                self::getNamePathTypes('assignment', $names),
                $call_location,
            );

            return $object_node;
        }

        if ($var_id === null || $context === null || !isset($context->vars_in_scope[$var_id])) {
            return null;
        }

        $var_node = DataFlowNode::getForAssignment($var_id . ' after ' . $write_label, $call_location);
        $graph->addNode($var_node);

        foreach ($context->vars_in_scope[$var_id]->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $var_node, '=');
        }

        self::addPaths($graph, $write_node, $var_node, self::getNamePathTypes('assignment', $names), $call_location);

        $context->vars_in_scope[$var_id] = $context->vars_in_scope[$var_id]->setParentNodes(
            [$var_node->id => $var_node],
        );

        return $var_node;
    }

    /**
     * What the analysis knows of the name given to the parameter at offset $name (see TaintStore::getNames())
     *
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     * @return list<array{bool, string}>
     */
    private static function getNames(StatementsAnalyzer $statements_analyzer, ?int $name, ?array $args_by_param): array
    {
        if ($name === null || $args_by_param === null) {
            return [[false, '']];
        }

        return TaintStore::getNames($statements_analyzer, $args_by_param[$name][0]->value ?? null);
    }

    /**
     * @param list<array{bool, string}> $names
     * @param bool $of_bag whether what is set are elements of the property bag
     * @psalm-capabilities read-props|write-props
     */
    private static function addWrite(
        Codebase $codebase,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $names,
        DataFlowNode $write_node,
        bool $of_bag = false,
    ): void {
        $ancestors = self::getAncestors($codebase, $class_storage);

        foreach (self::getPropertyNames($codebase, $class_storage, $names, $of_bag) as $prop_name) {
            self::addPropertyWrite(
                $codebase,
                $graph,
                $class_storage,
                $ancestors,
                $prop_name,
                $write_node,
                'property-assignment',
                $of_bag,
            );
        }

        // a name not known exactly may be that of a property none of the classes has, and so is one known exactly
        // that isn't one of theirs, or that the property bag of one holds although the class declares it
        $other_names = [];
        $known_names = null;
        foreach ($names as $name) {
            if ($name[0]) {
                $known_names ??= self::getKnownPropertyNames($codebase, $class_storage);
                if (isset($known_names[$name[1]])
                    && !self::isHeldBesidesBag($codebase, $class_storage, $ancestors, $name[1])
                ) {
                    continue;
                }
            }

            $other_names[] = $name;
        }

        foreach (self::getOtherPropertiesNodes($graph, [$class_storage]) as $other_properties_node) {
            self::addOtherPropertiesPaths($graph, $write_node, $other_properties_node, 'assignment', $other_names);
        }
    }

    /**
     * Whether a class with a property bag, or one it extends or one extending it, declares the property: what is set
     * by name may be either the declared property or the element of the property bag
     *
     * @param list<ClassLikeStorage> $ancestors
     * @psalm-capabilities read-props
     */
    private static function isHeldBesidesBag(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        array $ancestors,
        string $prop_name,
    ): bool {
        $has_bag = false;
        $is_declared = false;
        foreach ([$class_storage, ...$ancestors, ...self::getSubclasses($codebase, $class_storage)] as $storage) {
            $has_bag = $has_bag || $storage->taint_property_bag !== null;
            $is_declared = $is_declared || self::isHeldOutsideBag($codebase, $storage, $prop_name);
        }

        return $has_bag && $is_declared;
    }

    /**
     * Sets each property to what is under its name in the arrays reaching $write_node, only those the property bag
     * holds with $of_bag
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function addKeyedWrite(
        Codebase $codebase,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        DataFlowNode $write_node,
        bool $of_bag = false,
    ): void {
        $ancestors = self::getAncestors($codebase, $class_storage);

        foreach (self::getKnownPropertyNames($codebase, $class_storage, $of_bag) as $prop_name => $_) {
            self::addPropertyWrite(
                $codebase,
                $graph,
                $class_storage,
                $ancestors,
                $prop_name,
                $write_node,
                'arrayvalue-fetch-\'' . $prop_name . '\'',
                $of_bag,
            );
        }

        // the keys may name properties none of the classes has: the arrays are what they hold, under their names
        foreach (self::getOtherPropertiesNodes($graph, [$class_storage]) as $other_properties_node) {
            $graph->addPath($write_node, $other_properties_node, '=');
        }
    }

    /**
     * @param list<ClassLikeStorage> $ancestors
     * @psalm-capabilities read-props|write-props
     */
    private static function addPropertyWrite(
        Codebase $codebase,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $ancestors,
        string $prop_name,
        DataFlowNode $write_node,
        string $path_type,
        bool $of_bag,
    ): void {
        $property_storages = [
            $class_storage,
            ...$ancestors,
            ...self::getSubclassesHolding($codebase, $class_storage, $prop_name),
        ];

        foreach ($property_storages as $storage) {
            if ($of_bag && self::isHeldOutsideBag($codebase, $storage, $prop_name)) {
                continue;
            }

            $property_node = DataFlowNode::getForPropertyFetch($storage->name . '::$' . $prop_name);
            $graph->addNode($property_node);
            $graph->addPath($write_node, $property_node, $path_type);
        }

        // what the subclasses read of a property they inherit (see InstancePropertyAssignmentAnalyzer)
        if (!$class_storage->final && !($of_bag && self::isHeldOutsideBag($codebase, $class_storage, $prop_name))) {
            $inherited_property_node = DataFlowNode::getForInheritedProperty($class_storage->name . '::$' . $prop_name);
            $graph->addNode($inherited_property_node);
            $graph->addPath($write_node, $inherited_property_node, $path_type);
        }
    }

    /**
     * @param list<array{bool, string}> $names
     * @param bool $of_bag whether what is read are elements of the property bag
     * @psalm-capabilities read-props|write-props
     */
    private static function addRead(
        Codebase $codebase,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $names,
        DataFlowNode $fetch_node,
        bool $of_bag = false,
    ): void {
        $ancestors = self::getAncestors($codebase, $class_storage);

        foreach (self::getPropertyNames($codebase, $class_storage, $names, $of_bag) as $prop_name) {
            self::addPropertyRead(
                $codebase,
                $graph,
                $class_storage,
                $ancestors,
                $prop_name,
                $fetch_node,
                'property-fetch',
                $of_bag,
            );
        }

        foreach (self::getOtherPropertiesNodes(
            $graph,
            self::getOtherPropertiesClasses($codebase, $class_storage, $ancestors),
        ) as $other_properties_node) {
            self::addOtherPropertiesPaths($graph, $other_properties_node, $fetch_node, 'fetch', $names);
        }
    }

    /**
     * The node of the array of the properties of the objects of $object_type (get_object_vars(), `(array)`): under
     * their names if $keyed, else under any key, as a cast names those that aren't public otherwise
     */
    public static function readAsArray(
        StatementsAnalyzer $statements_analyzer,
        Union $object_type,
        CodeLocation $location,
        bool $keyed,
    ): ?DataFlowNode {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph === null) {
            return null;
        }

        $codebase = $statements_analyzer->getCodebase();
        $read_node = null;

        foreach ($object_type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TNamedObject || !$codebase->classlike_storage_provider->has($atomic->value)) {
                continue;
            }

            $class_storage = $codebase->classlike_storage_provider->get($atomic->value);

            if ($class_storage->is_enum) {
                continue;
            }

            $read_node ??= DataFlowNode::getForAssignment('properties of the object', $location);
            $graph->addNode($read_node);

            if ($keyed) {
                self::addKeyedRead($codebase, $graph, $class_storage, $read_node);

                continue;
            }

            $ancestors = self::getAncestors($codebase, $class_storage);

            foreach (self::getKnownPropertyNames($codebase, $class_storage, false) as $prop_name => $_) {
                self::addPropertyRead(
                    $codebase,
                    $graph,
                    $class_storage,
                    $ancestors,
                    $prop_name,
                    $read_node,
                    '=',
                    false,
                );
            }

            foreach (self::getOtherPropertiesNodes(
                $graph,
                self::getOtherPropertiesClasses($codebase, $class_storage, $ancestors),
            ) as $other_properties_node) {
                $graph->addPath($other_properties_node, $read_node, '=');
            }
        }

        return $read_node;
    }

    /**
     * Makes $read_node an array of the properties under their names, of those the property bag holds with $of_bag
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function addKeyedRead(
        Codebase $codebase,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        DataFlowNode $read_node,
        bool $of_bag = false,
    ): void {
        $ancestors = self::getAncestors($codebase, $class_storage);

        foreach (self::getKnownPropertyNames($codebase, $class_storage, $of_bag) as $prop_name => $_) {
            self::addPropertyRead(
                $codebase,
                $graph,
                $class_storage,
                $ancestors,
                $prop_name,
                $read_node,
                'arrayvalue-assignment-\'' . $prop_name . '\'',
                $of_bag,
            );
        }

        foreach (self::getOtherPropertiesNodes(
            $graph,
            self::getOtherPropertiesClasses($codebase, $class_storage, $ancestors),
        ) as $other_properties_node) {
            $graph->addPath($other_properties_node, $read_node, '=');
        }
    }

    /**
     * @param list<ClassLikeStorage> $ancestors
     * @psalm-capabilities read-props|write-props
     */
    private static function addPropertyRead(
        Codebase $codebase,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $ancestors,
        string $prop_name,
        DataFlowNode $fetch_node,
        string $path_type,
        bool $of_bag,
    ): void {
        $property_storages = [$class_storage, ...self::getSubclassesHolding($codebase, $class_storage, $prop_name)];

        // a property of `@property` tags of the parent classes, which they set without the subclasses
        foreach ($ancestors as $ancestor) {
            if (self::hasPropertyTag($ancestor, $prop_name)) {
                $property_storages[] = $ancestor;
            }
        }

        foreach ($property_storages as $storage) {
            if ($of_bag && self::isHeldOutsideBag($codebase, $storage, $prop_name)) {
                continue;
            }

            $property_node = DataFlowNode::getForPropertyFetch($storage->name . '::$' . $prop_name);
            $graph->addNode($property_node);
            $graph->addPath($property_node, $fetch_node, $path_type);

            // what is set to the objects of the class through its parent classes (see
            // AtomicPropertyFetchAnalyzer::processUnspecialTaints())
            foreach (InstancePropertyAssignmentAnalyzer::getPropertyAncestors(
                $codebase,
                $storage->name,
                $prop_name,
            ) as $ancestor) {
                $inherited_property_node = DataFlowNode::getForInheritedProperty($ancestor . '::$' . $prop_name);
                $graph->addNode($inherited_property_node);
                $graph->addPath($inherited_property_node, $fetch_node, $path_type);
            }
        }
    }

    /**
     * The properties the names can be: one known exactly is that property, one whose start only is known is each
     * instance property starting with it of the class and of the classes extending it, or with $of_bag of those the
     * property bag may hold (see getKnownPropertyNames())
     *
     * @param list<array{bool, string}> $names
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private static function getPropertyNames(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        array $names,
        bool $of_bag = false,
    ): array {
        $property_names = [];
        $known_names = null;

        foreach ($names as [$is_exact, $known]) {
            if ($is_exact) {
                $property_names[$known] = true;

                continue;
            }

            $known_names ??= self::getKnownPropertyNames($codebase, $class_storage, $of_bag);
            foreach ($known_names as $prop_name => $_) {
                if (str_starts_with($prop_name, $known)) {
                    $property_names[$prop_name] = true;
                }
            }
        }

        // the keys of names like '0' are ints
        return array_map(strval(...), array_keys($property_names));
    }

    /**
     * The names of the instance properties of the class and of the classes extending it, declared or of `@property`
     * tags, and those of `@property` tags of the classes and interfaces it extends; with $of_bag only those of
     * `@property` tags (one without a tag is set and got through __set() and __get(), which access the array property)
     *
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getKnownPropertyNames(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        bool $of_bag = false,
    ): array {
        $names = [];
        $subclasses = self::getSubclasses($codebase, $class_storage);

        foreach ($of_bag ? [] : [$class_storage, ...$subclasses] as $storage) {
            foreach ($storage->declaring_property_ids as $prop_name => $declaring_class) {
                $declaring_storage = $codebase->classlike_storage_provider->has($declaring_class)
                    ? $codebase->classlike_storage_provider->get($declaring_class)
                    : null;

                if (!($declaring_storage->properties[$prop_name]->is_static ?? false)) {
                    $names[$prop_name] = true;
                }
            }
        }

        foreach ([$class_storage, ...$subclasses, ...self::getAncestors($codebase, $class_storage)] as $storage) {
            foreach ([...$storage->pseudo_property_get_types, ...$storage->pseudo_property_set_types] as $name => $_) {
                $names[substr($name, 1)] = true;
            }
        }

        return $names;
    }

    /**
     * The subclasses of the class whose objects hold the property without its node of the class (see
     * InstancePropertyAssignmentAnalyzer::taintInheritedProperty()): those with a `@property` tag of it, and those
     * declaring it when the class doesn't
     *
     * @return list<ClassLikeStorage>
     * @psalm-capabilities read-props
     */
    private static function getSubclassesHolding(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $prop_name,
    ): array {
        $declared = isset($class_storage->declaring_property_ids[$prop_name]);

        $subclasses = [];
        foreach (self::getSubclasses($codebase, $class_storage) as $storage) {
            if (self::hasPropertyTag($storage, $prop_name)
                || (!$declared && isset($storage->declaring_property_ids[$prop_name]))
            ) {
                $subclasses[] = $storage;
            }
        }

        return $subclasses;
    }

    /**
     * The classes and interfaces extending or implementing the class
     *
     * @return list<ClassLikeStorage>
     * @psalm-capabilities read-props
     */
    private static function getSubclasses(Codebase $codebase, ClassLikeStorage $class_storage): array
    {
        $subclasses = [];
        foreach ($class_storage->dependent_classlikes as $dependent_classlike => $_) {
            if ($codebase->classlike_storage_provider->has($dependent_classlike)) {
                $subclasses[] = $codebase->classlike_storage_provider->get($dependent_classlike);
            }
        }

        return $subclasses;
    }

    /**
     * The classes and interfaces the class extends or implements
     *
     * @return list<ClassLikeStorage>
     * @psalm-capabilities read-props
     */
    private static function getAncestors(Codebase $codebase, ClassLikeStorage $class_storage): array
    {
        $ancestors = [];
        foreach ([
            ...$class_storage->parent_classes,
            ...$class_storage->parent_interfaces,
            ...$class_storage->class_implements,
        ] as $ancestor_lc => $_) {
            if ($codebase->classlike_storage_provider->has($ancestor_lc)) {
                $ancestors[] = $codebase->classlike_storage_provider->get($ancestor_lc);
            }
        }

        return $ancestors;
    }

    /**
     * The classes whose objects an object read through the class may be, or whose type a write of it may have been
     * made through: the class, its ancestors and the classes extending or implementing it, at any depth. What is set
     * under a name not known only goes to the class of the object written, so that it doesn't reach the objects of
     * the other classes extending the same ancestor
     *
     * @param list<ClassLikeStorage> $ancestors
     * @return list<ClassLikeStorage>
     * @psalm-capabilities read-props
     */
    private static function getOtherPropertiesClasses(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        array $ancestors,
    ): array {
        $classes = [$class_storage, ...$ancestors];
        $seen = [strtolower($class_storage->name) => true];
        $queue = [$class_storage];
        while (($storage = array_pop($queue)) !== null) {
            foreach ($storage->dependent_classlikes as $dependent_classlike => $_) {
                if (!isset($seen[$dependent_classlike])
                    && $codebase->classlike_storage_provider->has($dependent_classlike)
                ) {
                    $seen[$dependent_classlike] = true;
                    $descendant = $codebase->classlike_storage_provider->get($dependent_classlike);
                    $classes[] = $descendant;
                    $queue[] = $descendant;
                }
            }
        }

        return $classes;
    }

    /**
     * The nodes, added to the graph, of what is set through the classes to properties whose names aren't known or
     * that they don't have, held under their names as in an array
     *
     * @param list<ClassLikeStorage> $storages
     * @return list<DataFlowNode>
     * @psalm-capabilities read-props|write-props
     */
    private static function getOtherPropertiesNodes(TaintFlowGraph $graph, array $storages): array
    {
        $nodes = [];
        foreach ($storages as $storage) {
            $node = DataFlowNode::getForPropertyFetch($storage->name . '::$*');
            $graph->addNode($node);
            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * Sets the properties the names can be, of the objects of the class, to what reaches $write_node. In the body of a
     * foreach loop, `$object->$name = $value` sets each of them to the element under its name of the array iterated
     * over, if those arguments are the variables of the loop (see getElementCopySource()).
     *
     * @param list<array{bool, string}> $names
     */
    public static function addWriteUnderNames(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        Arg $name_arg,
        ?Arg $value_arg,
        array $names,
        DataFlowNode $write_node,
        Context $context,
        CodeLocation $location,
    ): void {
        $codebase = $statements_analyzer->getCodebase();
        $copied_array_nodes = $value_arg === null ? null : self::getElementCopySource(
            $statements_analyzer,
            $context,
            [[$name_arg], [$value_arg]],
            ['name' => 0, 'params' => [1], 'path_type' => 'arg'],
        );

        if ($copied_array_nodes === null) {
            self::addWrite($codebase, $graph, $class_storage, $names, $write_node);

            return;
        }

        $array_node = DataFlowNode::getForAssignment('$object->properties', $location);
        $graph->addNode($array_node);

        foreach ($copied_array_nodes as $copied_array_node) {
            $graph->addPath($copied_array_node, $array_node, '=');
        }

        self::addKeyedWrite($codebase, $graph, $class_storage, $array_node);
    }

    /**
     * Makes $fetch_node get the properties the names can be, of the objects of the class
     *
     * @param list<array{bool, string}> $names
     * @psalm-capabilities read-props|write-props
     */
    public static function addReadUnderNames(
        Codebase $codebase,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $names,
        DataFlowNode $fetch_node,
    ): void {
        self::addRead($codebase, $graph, $class_storage, $names, $fetch_node);
    }

    /**
     * Adds the paths from $from into ($kind `assignment`) or out of ($kind `fetch`) a node of
     * getOtherPropertiesNodes() to $to under the names. A graph has one path between two nodes: each of several names
     * known exactly or by its start takes its own, through a node of its own, so that the value is set and got under
     * those keys only, not any.
     *
     * @param 'assignment'|'fetch' $kind
     * @param list<array{bool, string}> $names
     * @psalm-capabilities read-props|write-props
     */
    private static function addOtherPropertiesPaths(
        TaintFlowGraph $graph,
        DataFlowNode $from,
        DataFlowNode $to,
        string $kind,
        array $names,
    ): void {
        $outer = $kind === 'assignment' ? $from : $to;
        $location = $outer->code_location;
        $is_each_known = count($names) > 1;
        foreach ($names as [, $known]) {
            $is_each_known = $is_each_known && $known !== '';
        }

        if (!$is_each_known || $location === null) {
            if ($names !== []) {
                $graph->addPath($from, $to, self::getOtherPropertiesPathType($kind, $names));
            }

            return;
        }

        foreach ($names as $name) {
            $name_node = DataFlowNode::getForAssignment(
                $outer->label . ' as ' . ($name[0] ? $name[1] : $name[1] . '*'),
                $location,
            );
            $graph->addNode($name_node);

            $path_type = self::getOtherPropertiesPathType($kind, [$name]);
            if ($kind === 'assignment') {
                $graph->addPath($from, $name_node, '=');
                $graph->addPath($name_node, $to, $path_type);
            } else {
                $graph->addPath($from, $name_node, $path_type);
                $graph->addPath($name_node, $to, '=');
            }
        }
    }

    /**
     * The path into ($kind `assignment`) or out of ($kind `fetch`) the nodes of getOtherPropertiesNodes() under the
     * names: the key of a name known exactly or by its start, any key else
     *
     * @param 'assignment'|'fetch' $kind
     * @param list<array{bool, string}> $names
     * @psalm-pure
     */
    private static function getOtherPropertiesPathType(string $kind, array $names): string
    {
        if (count($names) === 1) {
            [$is_exact, $known] = $names[0];

            if ($is_exact) {
                return 'arrayvalue-' . $kind . '-\'' . $known . '\'';
            }

            if ($known !== '') {
                return 'arrayvalue-' . $kind . '-\'' . $known . '\'*';
            }
        }

        return 'arrayvalue-' . $kind;
    }
}
