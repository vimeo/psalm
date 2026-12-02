<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Union;

use function array_keys;
use function array_map;
use function array_pop;
use function count;
use function explode;
use function is_int;
use function is_string;
use function ltrim;
use function preg_match;
use function str_contains;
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
    ): Union {
        if ($storage->taint_property_writes === []
            && $storage->taint_property_reads === []
            && $storage->taint_keyed_property_writes === []
            && !$storage->taint_keyed_property_read
            && $storage->taint_named_property_writes === []
            && $storage->taint_named_property_reads === []
        ) {
            return $return_type;
        }

        $codebase = $statements_analyzer->getCodebase();
        if (!$codebase->classlike_storage_provider->has($receiver_class)) {
            return $return_type;
        }

        $class_storage = $codebase->classlike_storage_provider->get($receiver_class);

        // an unpacked or unknown named argument may be given to any parameter: any of them may be the value, and the
        // name may be any
        $args_by_param = TaintStore::getArgsByParam($storage, $args);

        // the object the call is on, when the properties of its class are tracked per object too
        $object_nodes = self::isTrackedPerObject($class_storage) ? $receiver_parent_nodes : [];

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

            $is_bag = self::isPropertyBag($codebase, $class_storage, $read['property']);

            if ($is_bag) {
                self::addBagRead(
                    $statements_analyzer,
                    $graph,
                    $class_storage,
                    $read,
                    $index,
                    $args_by_param,
                    $receiver_parent_nodes,
                    $object_nodes,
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
                if ($object_nodes !== []) {
                    // the property bag is the array of the properties
                    $graph->addPath(
                        self::getObjectFetchNode($graph, $object_nodes, $call_location),
                        $fetch_node,
                        $is_bag ? '=' : 'arrayvalue-fetch-\'' . $read['property'] . '\'',
                    );
                }

                self::addRead(
                    $codebase,
                    $graph,
                    $class_storage,
                    [[true, $read['property']]],
                    self::getClassReadNode($graph, $object_nodes, $fetch_node, $call_location),
                );
            }

            $return_type = $return_type->addParentNodes([$read_node->id => $read_node]);
        }

        foreach ($storage->taint_property_reads as $index => $read) {
            $fetch_node = DataFlowNode::getForAssignment('$this->property fetch ' . $index, $call_location);
            $read_node = DataFlowNode::getForAssignment('$this->property read ' . $index, $call_location);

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
                if ($object_nodes !== []) {
                    self::addPaths(
                        $graph,
                        self::getObjectFetchNode($graph, $object_nodes, $call_location),
                        $fetch_node,
                        self::getObjectPathTypes('fetch', $names),
                        $call_location,
                    );
                }

                self::addRead(
                    $codebase,
                    $graph,
                    $class_storage,
                    $names,
                    self::getClassReadNode($graph, $object_nodes, $fetch_node, $call_location),
                );
            }

            $return_type = $return_type->addParentNodes([$read_node->id => $read_node]);
        }

        if ($storage->taint_keyed_property_read) {
            $read_node = DataFlowNode::getForAssignment('$this->properties read', $call_location);
            $graph->addNode($read_node);

            if ($class_storage->specialize_instance) {
                $fetch_node = DataFlowNode::getForAssignment('$this->properties fetch', $call_location);
                $graph->addNode($fetch_node);
                $graph->addPath($fetch_node, $read_node, 'arrayvalue-assignment');

                foreach ($receiver_parent_nodes as $parent_node) {
                    $graph->addPath($parent_node, $fetch_node, 'property-fetch');
                }
            } else {
                if ($object_nodes !== []) {
                    $graph->addPath(self::getObjectFetchNode($graph, $object_nodes, $call_location), $read_node, '=');
                }

                self::addKeyedRead(
                    $codebase,
                    $graph,
                    $class_storage,
                    self::getClassReadNode($graph, $object_nodes, $read_node, $call_location),
                );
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
            $object_nodes,
            $context,
            $call_location,
        );

        return $return_type;
    }

    /**
     * Whether the properties of the objects of the class are tracked per object too: those of the classes whose
     * objects aren't tracked per instance (`@psalm-taint-specialize`). What is written to an object, from
     * outside of its methods (`$object->name = $value`, the flows of the methods setting its properties), goes into it
     * where it is constructed (see taintNewObject()), and a read of it from outside of its methods gets it from there,
     * rather than from what is written to every object of the class, when which objects it may be is known (see
     * TaintFlowGraph::linkObjects()). The object holds its properties as an array of them under their names, under the
     * property TaintFlowGraph::OBJECT_PROPERTIES, which its property bag is.
     *
     * In a method, `$this` holds the objects of the calls of the method (see tracksThis()). Which objects a node holds
     * is only known once the whole graph is built (see TaintFlowGraph::linkObjects()): neither the writes nor the
     * reads of an object that code the analysis doesn't see may get (see escape()) are tracked.
     *
     * @psalm-mutation-free
     */
    public static function isTrackedPerObject(ClassLikeStorage $class_storage): bool
    {
        return !$class_storage->is_enum && !$class_storage->specialize_instance;
    }

    /**
     * Whether the body of the method takes `$this` from the objects of the calls of the method, for objects of the
     * class $class_storage tracked per object (see isTrackedPerObject()): not a static method, nor one that PHP runs
     * on its own, through calls the analysis doesn't see (a magic method, a method of an interface of PHP:
     * `offsetGet()`, `getIterator()`, `jsonSerialize()`, ...).
     *
     * @psalm-mutation-free
     */
    public static function tracksThis(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        MethodStorage $method_storage,
    ): bool {
        if (!self::isTrackedPerObject($class_storage)
            || $method_storage->is_static
            || $method_storage->cased_name === null
        ) {
            return false;
        }

        $method_name = strtolower($method_storage->cased_name);

        if ($method_name !== '__construct' && str_starts_with($method_name, '__')) {
            return false;
        }

        foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $overridden_method_id) {
            if (!$codebase->classlike_storage_provider->has($overridden_method_id->fq_class_name)
                || !$codebase->classlike_storage_provider->get($overridden_method_id->fq_class_name)->user_defined
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The classes the objects of $class_storage are of, lowercase: its own and its parents
     *
     * @return list<string>
     * @psalm-mutation-free
     */
    public static function getObjectClasses(ClassLikeStorage $class_storage): array
    {
        return [strtolower($class_storage->name), ...array_keys($class_storage->parent_classes)];
    }

    /**
     * Records that code the analysis doesn't see may get what $type holds (see TaintFlowGraph::addObjectEscape()),
     * when it may hold an object: given to a function-like without a body analyzed, to a callable, ...
     *
     * @psalm-external-mutation-free
     */
    public static function escape(?TaintFlowGraph $graph, Union $type): void
    {
        if ($graph === null) {
            return;
        }

        // that code may call the function-like a literal callable names, with what it wants
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralString) {
                self::escapeCallable($graph, $atomic_type->value);
            } elseif ($atomic_type instanceof TKeyedArray
                && count($atomic_type->properties) === 2
                && isset($atomic_type->properties[0], $atomic_type->properties[1])
                && $atomic_type->properties[0]->isSingleStringLiteral()
                && $atomic_type->properties[1]->isSingleStringLiteral()
            ) {
                self::escapeCallable(
                    $graph,
                    $atomic_type->properties[0]->getSingleStringLiteral()->value
                        . '::' . $atomic_type->properties[1]->getSingleStringLiteral()->value,
                );
            }
        }

        if (!self::mayHoldObject($type, 0)) {
            return;
        }

        $nodes = [];
        self::collectParentNodes($type, $nodes, 0);

        $graph->addObjectEscape($nodes);
    }

    /**
     * Records that code the analysis doesn't see may call the function or static method $callable names, if any (see
     * TaintFlowGraph::addFunctionEntries())
     *
     * @psalm-external-mutation-free
     */
    private static function escapeCallable(TaintFlowGraph $graph, string $callable): void
    {
        $callable = strtolower(ltrim($callable, '\\'));

        if (!preg_match(
            '/^[a-z_\\x80-\\xff\\\\][a-z0-9_\\x80-\\xff\\\\]*(::[a-z_\\x80-\\xff][a-z0-9_\\x80-\\xff]*)?$/',
            $callable,
        )) {
            return;
        }

        $class = str_contains($callable, '::') ? explode('::', $callable, 2)[0] : null;
        $graph->addFunctionEntries($callable, $class, true, []);
    }

    /**
     * Whether a value of $type may be an object or hold one (in an array, a callable array, ...)
     *
     * @psalm-mutation-free
     */
    private static function mayHoldObject(Union $type, int $depth): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                foreach ($atomic_type->properties as $property_type) {
                    if (self::mayHoldObjectIn($property_type, $depth)) {
                        return true;
                    }
                }

                if ($atomic_type->fallback_params !== null
                    && self::mayHoldObjectIn($atomic_type->fallback_params[1], $depth)
                ) {
                    return true;
                }
            } elseif ($atomic_type instanceof TArray) {
                if (self::mayHoldObjectIn($atomic_type->type_params[1], $depth)) {
                    return true;
                }
            } elseif (!$atomic_type instanceof Scalar
                && !$atomic_type instanceof TNull
                && !$atomic_type instanceof TVoid
                && !$atomic_type instanceof TNever
                && !$atomic_type instanceof TResource
                && !$atomic_type instanceof TClosedResource
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Like mayHoldObject() for the type of an element of an array, assuming it may past a depth
     *
     * @psalm-mutation-free
     */
    private static function mayHoldObjectIn(Union $type, int $depth): bool
    {
        return $depth >= 8 || self::mayHoldObject($type, $depth + 1);
    }

    /**
     * Adds to $nodes the parent nodes of $type, and those of the array keys and values it holds without parent nodes
     * of their own (see TaintFlowGraph::addPathsFromNestedParentNodes())
     *
     * @param array<string, DataFlowNode> $nodes
     * @param-out array<string, DataFlowNode> $nodes
     * @psalm-mutation-free
     */
    private static function collectParentNodes(Union $type, array &$nodes, int $depth): void
    {
        if ($type->parent_nodes !== []) {
            $nodes += $type->parent_nodes;

            return;
        }

        if ($depth >= 8) {
            return;
        }

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                foreach ($atomic_type->properties as $property_type) {
                    self::collectParentNodes($property_type, $nodes, $depth + 1);
                }

                if ($atomic_type->fallback_params !== null) {
                    self::collectParentNodes($atomic_type->fallback_params[1], $nodes, $depth + 1);
                }
            } elseif ($atomic_type instanceof TArray) {
                self::collectParentNodes($atomic_type->type_params[1], $nodes, $depth + 1);
            }
        }
    }

    /**
     * The nodes of the object $var holds, when the properties of its class are tracked per object (see
     * isTrackedPerObject())
     *
     * @return array<string, DataFlowNode>
     */
    public static function getTrackedObjectNodes(
        StatementsAnalyzer $statements_analyzer,
        Expr $var,
        ?Context $context,
        ClassLikeStorage $class_storage,
    ): array {
        if ($statements_analyzer->taint_flow_graph === null || !self::isTrackedPerObject($class_storage)) {
            return [];
        }

        $var_id = ExpressionIdentifier::getExtendedVarId($var, null, $statements_analyzer);

        if ($var_id !== null && $context !== null && isset($context->vars_in_scope[$var_id])) {
            return $context->vars_in_scope[$var_id]->parent_nodes;
        }

        return $statements_analyzer->node_data->getType($var)?->parent_nodes ?? [];
    }

    /**
     * Writes what reaches $write_node to the property $name of the objects $object_nodes, tracked per object (see
     * isTrackedPerObject()), which $write_node writes through the class too
     *
     * @param array<string, DataFlowNode> $object_nodes
     * @psalm-capabilities read-props|write-props
     */
    public static function addObjectPropertyWrite(
        TaintFlowGraph $graph,
        array $object_nodes,
        string $name,
        DataFlowNode $write_node,
        CodeLocation $location,
        int $added_taints,
        int $removed_taints,
        ?DataFlowNode $this_exit_node,
    ): void {
        $properties_node = DataFlowNode::getForAssignment('object properties write', $location);
        $graph->addNode($properties_node);
        $graph->addPath(
            $write_node,
            $properties_node,
            'arrayvalue-assignment-\'' . $name . '\'',
            $added_taints,
            $removed_taints,
        );
        self::addObjectWrite($graph, $properties_node, [$write_node], $object_nodes, $this_exit_node);
    }

    /**
     * The label of the node through which what the body of a method writes to the properties of `$this` leaves its
     * calls (see getThisExitNode())
     */
    public const THIS_EXIT = '$this properties out of';

    /**
     * The node through which what the body being analyzed writes to the properties of the object $var holds leaves
     * each call of the method into the object of the call, as its return does (see
     * MethodCallReturnTypeFetcher::taintReceiver()), if $var is `$this` in a method taking it from its calls: rather
     * than into every object of every call
     */
    public static function getThisExitNode(StatementsAnalyzer $statements_analyzer, Expr $var): ?DataFlowNode
    {
        return $var instanceof Variable && $var->name === 'this'
            ? self::getBodyThisExitNode($statements_analyzer)
            : null;
    }

    /**
     * The node through which what the body being analyzed writes to the properties of `$this` leaves the calls of
     * its method, if the method takes `$this` from its calls (see getThisExitNode())
     *
     * @psalm-mutation-free
     */
    private static function getBodyThisExitNode(StatementsAnalyzer $statements_analyzer): ?DataFlowNode
    {
        $source = $statements_analyzer->getSource();

        return $source instanceof FunctionLikeAnalyzer ? $source->this_exit_node : null;
    }

    /**
     * Records the write of $properties_node to the objects $object_nodes (see TaintFlowGraph::addObjectWrite()): when
     * written to `$this`, it leaves the calls of the method through $this_exit_node (see getThisExitNode())
     *
     * @param list<DataFlowNode> $class_write_nodes
     * @param array<string, DataFlowNode> $object_nodes
     * @psalm-capabilities read-props|write-props
     */
    private static function addObjectWrite(
        TaintFlowGraph $graph,
        DataFlowNode $properties_node,
        array $class_write_nodes,
        array $object_nodes,
        ?DataFlowNode $this_exit_node,
    ): void {
        if ($this_exit_node !== null) {
            $graph->addNode($this_exit_node);
            $graph->addPath($properties_node, $this_exit_node, '=');
            $graph->addObjectWrite($properties_node, $class_write_nodes, $object_nodes, $this_exit_node);

            return;
        }

        // any call may read the object it is written to
        $graph->addSharedState($properties_node);
        $graph->addObjectWrite($properties_node, $class_write_nodes, $object_nodes);
    }

    /**
     * Makes $fetch_node get the property $name of the objects $object_nodes, tracked per object (see
     * isTrackedPerObject()), and returns the node it gets the property through the class from (see
     * getClassReadNode())
     *
     * @param array<string, DataFlowNode> $object_nodes
     * @psalm-capabilities read-props|write-props
     */
    public static function addObjectPropertyRead(
        TaintFlowGraph $graph,
        array $object_nodes,
        string $name,
        DataFlowNode $fetch_node,
        CodeLocation $location,
        int $added_taints,
        int $removed_taints,
    ): DataFlowNode {
        $graph->addPath(
            self::getObjectFetchNode($graph, $object_nodes, $location),
            $fetch_node,
            'arrayvalue-fetch-\'' . $name . '\'',
            $added_taints,
            $removed_taints,
        );

        return self::getClassReadNode($graph, $object_nodes, $fetch_node, $location);
    }

    /**
     * Makes a new object of a class whose properties are tracked per object (see isTrackedPerObject()) come from a
     * node of its own, where the search for which objects a node may hold stops (see TaintFlowGraph::addObjectOrigin())
     */
    public static function taintNewObject(
        Codebase $codebase,
        TaintFlowGraph $graph,
        string $class,
        CodeLocation $location,
        Union $object_type,
    ): Union {
        if (!$codebase->classlike_storage_provider->has($class)
            || !self::isTrackedPerObject($codebase->classlike_storage_provider->get($class))
        ) {
            return $object_type;
        }

        $origin_node = self::getNewObjectNode($location);
        $graph->addObjectOrigin(
            $origin_node,
            self::getObjectClasses($codebase->classlike_storage_provider->get($class)),
        );

        foreach ($object_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $origin_node, '=');
        }

        return $object_type->setParentNodes([$origin_node->id => $origin_node]);
    }

    /**
     * The node of the object a `new` expression at $location constructs, whose properties are tracked per instance or
     * per object
     *
     * @psalm-pure
     */
    private static function getNewObjectNode(CodeLocation $location): DataFlowNode
    {
        return DataFlowNode::getForAssignment('new object with properties', $location);
    }

    /**
     * The node of the array of the properties of the objects $object_nodes, tracked per object (see
     * isTrackedPerObject())
     *
     * @param array<string, DataFlowNode> $object_nodes
     * @psalm-capabilities read-props|write-props
     */
    private static function getObjectFetchNode(
        TaintFlowGraph $graph,
        array $object_nodes,
        CodeLocation $location,
    ): DataFlowNode {
        $fetch_node = DataFlowNode::getForAssignment('object properties fetch', $location);
        $graph->addNode($fetch_node);

        foreach ($object_nodes as $object_node) {
            $graph->addPath($object_node, $fetch_node, 'property-fetch-' . TaintFlowGraph::OBJECT_PROPERTIES);
        }

        return $fetch_node;
    }

    /**
     * The node $node gets the properties through the class from: itself, or, for the objects $object_nodes whose
     * properties are tracked per object (see isTrackedPerObject()), a node of its own, which only gets what isn't
     * written to known objects when which objects they may be is known (see TaintFlowGraph::addObjectRead())
     *
     * @param array<string, DataFlowNode> $object_nodes
     * @psalm-capabilities read-props|write-props
     */
    private static function getClassReadNode(
        TaintFlowGraph $graph,
        array $object_nodes,
        DataFlowNode $node,
        CodeLocation $location,
    ): DataFlowNode {
        if ($object_nodes === []) {
            return $node;
        }

        $class_read_node = DataFlowNode::getForAssignment($node->label . ' through the class', $location);
        $graph->addNode($class_read_node);
        $graph->addPath($class_read_node, $node, '=');
        $graph->addObjectRead($class_read_node, $object_nodes);

        return $class_read_node;
    }

    /**
     * The paths into ($kind `assignment`) or out of ($kind `fetch`) the properties the names can be in the array of
     * the properties of an object tracked per object (see isTrackedPerObject())
     *
     * @param 'assignment'|'fetch' $kind
     * @param list<array{bool, string}> $names
     * @return list<string>
     * @psalm-pure
     */
    private static function getObjectPathTypes(string $kind, array $names): array
    {
        $path_types = [];
        foreach ($names as [$is_exact, $known]) {
            $path_types['arrayvalue-' . $kind . ($is_exact ? '-\'' . $known . '\'' : '')] = true;
        }

        return array_keys($path_types);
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
        ) {
            return $object_type;
        }

        $codebase = $statements_analyzer->getCodebase();
        if (!$codebase->classlike_storage_provider->has($class)) {
            return $object_type;
        }

        $class_storage = $codebase->classlike_storage_provider->get($class);
        $object_node = self::getNewObjectNode($call_location);

        if (self::taintWrites(
            $statements_analyzer,
            $graph,
            $storage,
            $class_storage,
            $args,
            TaintStore::getArgsByParam($storage, $args),
            null,
            $object_node,
            // made by taintNewObject()
            self::isTrackedPerObject($class_storage) ? [$object_node->id => $object_node] : [],
            null,
            $call_location,
        ) && $class_storage->specialize_instance) {
            $graph->addNode($object_node);
            $object_type = $object_type->addParentNodes([$object_node->id => $object_node]);
        }

        return $object_type;
    }

    /**
     * Connects what a call sets to the properties of the object it is called on, or that it constructs: the object in
     * $var_id or $object_node, when their taints are kept per instance, and the object of the nodes $object_nodes,
     * when they are tracked per object (see isTrackedPerObject()). Returns whether it sets any.
     *
     * @param array<array-key, Arg> $args
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     * @param array<string, DataFlowNode> $object_nodes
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
        array $object_nodes,
        ?Context $context,
        CodeLocation $call_location,
    ): bool {
        $codebase = $statements_analyzer->getCodebase();
        $sets_any = false;

        // what the call writes to the array of the properties of the object, and the nodes writing it through the
        // class (see TaintFlowGraph::addObjectWrite())
        $properties_node = null;
        $class_write_nodes = [];

        if ($object_nodes !== []) {
            $properties_node = DataFlowNode::getForAssignment('object properties write', $call_location);
            $graph->addNode($properties_node);
        }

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
                $properties_node,
                $class_write_nodes,
                $context,
                $call_location,
            ) || $sets_any;
        }

        foreach ($storage->taint_property_writes as $index => $write) {
            $write_node = DataFlowNode::getForAssignment('$this->property write ' . $index, $call_location);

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

                if ($properties_node !== null) {
                    self::addPaths(
                        $graph,
                        $write_node,
                        $properties_node,
                        self::getObjectPathTypes('assignment', $names),
                        $call_location,
                    );
                    $class_write_nodes[] = $write_node;
                }
            }
        }

        foreach ($storage->taint_keyed_property_writes as $index => $params) {
            $write_node = DataFlowNode::getForAssignment('$this->properties write ' . $index, $call_location);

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

                if ($properties_node !== null) {
                    // the array of the properties under their names
                    $graph->addPath($write_node, $properties_node, '=');
                    $class_write_nodes[] = $write_node;
                }
            }
        }

        if ($properties_node !== null && $class_write_nodes !== []) {
            self::addObjectWrite(
                $graph,
                $properties_node,
                $class_write_nodes,
                $object_nodes,
                $var_id === '$this' ? self::getBodyThisExitNode($statements_analyzer) : null,
            );
        }

        return $sets_any;
    }

    /**
     * Connects what a call sets to a property its annotation names, or to an element of it (see taintWrites())
     *
     * @param array{property: string, element: int|'*'|null, params: list<int>, path_type: string} $write
     * @param array<array-key, Arg> $args
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     * @param ?DataFlowNode $properties_node what the call writes to the array of the properties of the object, when
     *                                       they are tracked per object (see taintWrites())
     * @param list<DataFlowNode> $class_write_nodes the nodes writing that through the class
     * @param-out list<DataFlowNode> $class_write_nodes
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
        ?DataFlowNode $properties_node,
        array &$class_write_nodes,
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

            if ($properties_node !== null) {
                // the property bag is the array of the properties
                $graph->addPath(
                    $write_node,
                    $properties_node,
                    $is_bag ? '=' : 'arrayvalue-assignment-\'' . $write['property'] . '\'',
                );
                $class_write_nodes[] = $write_node;
            }
        }

        if ($is_bag) {
            $bag_write_nodes = self::addBagWrite(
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

            if ($properties_node !== null) {
                $class_write_nodes = [...$class_write_nodes, ...$bag_write_nodes];
            }
        }

        return true;
    }

    /**
     * Sets the properties the write of a property bag, reaching $write_node, or of one of its elements may set, of the
     * object in $instance_node when their taints are kept per instance. Returns the nodes setting them through the
     * class.
     *
     * @param array{property: string, element: int|'*'|null, params: list<int>, path_type: string} $write
     * @param array<array-key, Arg> $args
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     * @return list<DataFlowNode>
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
    ): array {
        $codebase = $statements_analyzer->getCodebase();

        if ($write['element'] === null) {
            if (!$class_storage->specialize_instance) {
                return [self::addKeyedBagWrite($codebase, $graph, $class_storage, $write_node, $index, $call_location)];
            }

            if ($instance_node !== null) {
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

            return [];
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

            return [$element_node];
        }

        if ($instance_node !== null) {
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

        return [];
    }

    /**
     * Makes $read_node, or the array in $fetch_node, get the properties the read of a property bag or of one of its
     * elements may return
     *
     * @param array{property: string, element: int|'*'|null, path_type: string} $read
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     * @param array<string, DataFlowNode> $receiver_parent_nodes
     * @param array<string, DataFlowNode> $object_nodes the receiver, when its properties are tracked per object (see
     *                                                  getClassReadNode())
     */
    private static function addBagRead(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $read,
        int $index,
        ?array $args_by_param,
        array $receiver_parent_nodes,
        array $object_nodes,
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
                self::addRead(
                    $codebase,
                    $graph,
                    $class_storage,
                    $names,
                    self::getClassReadNode($graph, $object_nodes, $element_node, $call_location),
                    true,
                );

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

            self::addKeyedRead(
                $codebase,
                $graph,
                $class_storage,
                self::getClassReadNode($graph, $object_nodes, $array_node, $call_location),
                true,
            );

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
     * node of its own, which it returns, as there is only one path from a node to another: those into the array
     * property and its elements may go to the same one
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
    ): DataFlowNode {
        $array_node = DataFlowNode::getForAssignment('bag properties write ' . $index, $call_location);
        $graph->addNode($array_node);
        $graph->addPath($write_node, $array_node, '=');

        self::addKeyedWrite($codebase, $graph, $class_storage, $array_node, true);

        return $array_node;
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
            foreach ($arg_type?->parent_nodes ?? [] as $parent_node) {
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

        if ($other_names !== []) {
            $path_type = self::getOtherPropertiesPathType('assignment', $other_names);
            foreach (self::getOtherPropertiesNodes($graph, [$class_storage]) as $other_properties_node) {
                $graph->addPath($write_node, $other_properties_node, $path_type);
            }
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

        $path_type = self::getOtherPropertiesPathType('fetch', $names);
        foreach (self::getOtherPropertiesNodes(
            $graph,
            self::getOtherPropertiesClasses($codebase, $class_storage, $ancestors),
        ) as $other_properties_node) {
            $graph->addPath($other_properties_node, $fetch_node, $path_type);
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

                if (!($declaring_storage?->properties[$prop_name]->is_static ?? false)) {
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
