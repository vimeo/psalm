<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_fill_keys;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function count;
use function in_array;
use function is_int;
use function is_string;
use function str_starts_with;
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
 * them: a write of it, and one of a name known exactly that some subclass may not have, also goes into a node of
 * the class, which the reads through these flows of the class, its ancestors and its subclasses read. That node holds
 * them under their names, as an array does, each under its own when the name is one of several known exactly. The
 * property an annotation names (`$this->data`) is the one the class declares, if it declares one, and never goes
 * into that node.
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
        if ($flow->into_return) {
            $storage->taint_property_writes_into_return = true;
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
            $name = $storage->getParamOffset($flow->store_key);
            if ($name === null) {
                // reported as naming no parameter
                return;
            }
        }

        if ($flow->kind === TaintFlowAnnotation::PROPERTY_READ) {
            $storage->taint_property_reads[] = ['name' => $name, 'path_type' => $flow->path_type];

            return;
        }

        $params = self::getSourceParams($storage, $flow);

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
            $element = $storage->getParamOffset($flow->element_key);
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

        $params = self::getSourceParams($storage, $flow);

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
     * The offsets of the parameters whose values the flow sets
     *
     * @return list<int>
     * @psalm-pure
     */
    private static function getSourceParams(MethodStorage $storage, TaintFlowAnnotation $flow): array
    {
        $params = [];
        foreach ($flow->sources as $source_param) {
            $offset = $storage->getParamOffset($source_param);
            if ($offset !== null) {
                $params[] = $offset;
            }
        }

        return $params;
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

        $codebase = $statements_analyzer->codebase;
        if (!$codebase->classlike_storage_provider->has($receiver_class)) {
            return $return_type;
        }

        $class_storage = $codebase->classlike_storage_provider->get($receiver_class);

        // an unpacked or unknown named argument may be given to any parameter: any of them may be the value, and the
        // name may be any
        $args_by_param = TaintStore::getArgsByParam($storage, $args);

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

            // the element under a key the type of the property gives a type to has a value of that type, whichever
            // way what it holds was set
            $removed_taints = self::getReadElementTaintsToRemove(
                $statements_analyzer,
                $class_storage,
                $read,
                $args_by_param,
            );
            if ($removed_taints !== 0) {
                $element_node = DataFlowNode::getForAssignment(
                    '$this->' . $read['property'] . ' element read ' . $index,
                    $call_location,
                );
                $graph->addNode($element_node);
                $graph->addPath($read_node, $element_node, '=', 0, $removed_taints | TaintShadows::of($removed_taints));
                $read_node = $element_node;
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
                self::addRead($codebase, $graph, $class_storage, $names, $fetch_node);
            }

            $forwarding_methods = self::getForwardingMethods(
                $statements_analyzer,
                $storage,
                $class_storage,
                $context,
                $args_by_param,
                $var_id,
                $read,
            );
            if ($forwarding_methods !== null
                && self::isReturnedByEnclosingMethod($statements_analyzer, $call_location)
            ) {
                $forwarded_node = DataFlowNode::getForAssignment(
                    '$this->property forwarded read ' . $index,
                    $call_location,
                );
                $graph->addForwardedPath($read_node, $forwarded_node, '=', $forwarding_methods);
                $read_node = $forwarded_node;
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
                self::addKeyedRead($codebase, $graph, $class_storage, $read_node);
            }

            $return_type = $return_type->addParentNodes([$read_node->id => $read_node]);
        }

        $copy_node = null;
        if ($storage->taint_property_writes_into_return) {
            // the copy of the object the method returns: what the object holds, with the properties the call sets
            $copy_node = DataFlowNode::getForAssignment('returned copy with properties', $call_location);
            $graph->addNode($copy_node);

            foreach ($receiver_parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $copy_node, '=');
            }

            $return_type = $return_type->addParentNodes([$copy_node->id => $copy_node]);
        }

        self::taintWrites(
            $statements_analyzer,
            $graph,
            $storage,
            $class_storage,
            $args,
            $args_by_param,
            $var_id,
            $copy_node,
            $context,
            $call_location,
        );

        return $return_type;
    }

    /**
     * Whether $assignment, `$copy->data[$key] = $value` in the body of a method, is the write its `return->` flow
     * `($value) -> return->data[$key]` declares (see taintCall()): of the parameters the flow names, as given, into a
     * copy of `$this` that only the method's return gives out. Each call sets the value of the copy under the key it
     * is given then, so the write needs no path of its own, which would set it under any key. Every other write of the
     * body keeps its paths.
     *
     * @param Union $value_type the type of $value
     */
    public static function isDeclaredCopyElementWrite(
        StatementsAnalyzer $statements_analyzer,
        ArrayDimFetch $assignment,
        Expr $value,
        Union $value_type,
    ): bool {
        $source = $statements_analyzer->getSource();
        $copy = $assignment->var instanceof PropertyFetch ? $assignment->var->var : null;

        if (!$source instanceof MethodAnalyzer
            || !$copy instanceof Variable
            || !is_string($copy->name)
            || $copy->name === 'this'
            || !$assignment->var instanceof PropertyFetch
            || !$assignment->var->name instanceof Identifier
            || !$assignment->dim instanceof Variable
            || !is_string($assignment->dim->name)
            || !$value instanceof Variable
            || !is_string($value->name)
        ) {
            return false;
        }

        $storage = $source->getFunctionLikeStorage($statements_analyzer);
        $key_type = $statements_analyzer->node_data->getType($assignment->dim);

        if (!$storage->taint_property_writes_into_return
            || $key_type === null
            || !self::isParameterAsGiven($storage, $assignment->dim->name, $key_type)
            || !self::isParameterAsGiven($storage, $value->name, $value_type)
        ) {
            return false;
        }

        $key_offset = $storage->getParamOffset($assignment->dim->name);
        $value_offset = $storage->getParamOffset($value->name);
        $property = $assignment->var->name->name;

        foreach ($storage->taint_named_property_writes as $write) {
            if ($write['property'] === $property
                && $write['element'] === $key_offset
                && $write['path_type'] === 'arg'
                && in_array($value_offset, $write['params'], true)
            ) {
                return self::isReturnedCopyOfThis($source->getFunctionLikeNode()->getStmts() ?? [], $copy->name);
            }
        }

        return false;
    }

    /**
     * The methods whose calls apply the flow $flow passes on, if it does: $flow is a flow of a method called on `$this`
     * into or out of the property its parameter names (`($value) -> $this->$name`, `$this->$name -> return`), in the
     * body of a method declaring the same flow, given the parameters of that flow as the method was given them. Each
     * call of that method sets (gets) the property of the name it is given, by its own flow, so this call needs no
     * paths of its own, which would set (get) every property, its name being any name there (a read must also be what
     * the method returns, see isReturnedByEnclosingMethod()). The methods are that method and those it overrides, whose
     * calls may run its body: they must declare the flow too.
     *
     * A call through a callable applies no flow: the paths of the call are kept, but only used if one of these
     * methods is called through a callable somewhere (see TaintFlowGraph::addForwardedPath()). Any other call, a
     * parameter reassigned or changed, given by reference, or given to another parameter, and the objects whose
     * properties are kept per instance, which the body may read back from `$this`, keep the paths.
     *
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     * @param array{name: ?int, params?: list<int>, path_type: string} $flow
     * @return non-empty-list<string>|null
     */
    private static function getForwardingMethods(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        ClassLikeStorage $class_storage,
        ?Context $context,
        ?array $args_by_param,
        ?string $var_id,
        array $flow,
    ): ?array {
        $source = $statements_analyzer->getSource();
        if ($var_id !== '$this'
            || $args_by_param === null
            || $flow['name'] === null
            || $storage->taint_property_writes_into_return
            || $class_storage->specialize_instance
            || !$source instanceof MethodAnalyzer
        ) {
            return null;
        }

        $enclosing_storage = $source->getFunctionLikeStorage($statements_analyzer);
        if (!$enclosing_storage instanceof MethodStorage || $enclosing_storage->taint_property_writes_into_return) {
            return null;
        }

        $name = self::getForwardedParamOffset(
            $statements_analyzer,
            $enclosing_storage,
            $args_by_param[$flow['name']] ?? [],
        );
        if ($name === null) {
            return null;
        }

        $params = [];
        foreach ($flow['params'] ?? [] as $param) {
            $forwarded_param = self::getForwardedParamOffset(
                $statements_analyzer,
                $enclosing_storage,
                $args_by_param[$param] ?? [],
            );
            if ($forwarded_param === null) {
                return null;
            }

            $params[] = $forwarded_param;
        }

        $forwarded = ['name' => $name, 'params' => $params, 'path_type' => $flow['path_type']];
        if (!self::declaresFlow($enclosing_storage, $forwarded, isset($flow['params']))) {
            return null;
        }

        $codebase = $statements_analyzer->codebase;
        $method_id = $source->getMethodId($context?->self);
        $method_class_storage = $codebase->classlike_storage_provider->has($method_id->fq_class_name)
            ? $codebase->classlike_storage_provider->get($method_id->fq_class_name)
            : null;
        if ($method_class_storage === null) {
            return null;
        }

        $methods = [(string) ($codebase->methods->getDeclaringMethodId($method_id) ?? $method_id)];
        foreach ($method_class_storage->overridden_method_ids[$method_id->method_name] ?? [] as $overridden_id) {
            if (!$codebase->methods->hasStorage($overridden_id)
                || !self::declaresFlow(
                    $codebase->methods->getStorage($overridden_id),
                    $forwarded,
                    isset($flow['params']),
                )
            ) {
                return null;
            }

            $methods[] = (string) $overridden_id;
        }

        return $methods;
    }

    /**
     * The offset of the parameter of the method whose body is analysed that $args, the arguments given to a parameter
     * of a call, are: a single variable holding what the parameter was given (see isParameterAsGiven())
     *
     * @param list<Arg> $args
     * @psalm-capabilities read-props
     */
    private static function getForwardedParamOffset(
        StatementsAnalyzer $statements_analyzer,
        MethodStorage $enclosing_storage,
        array $args,
    ): ?int {
        if (count($args) !== 1 || $args[0]->unpack || $args[0]->byRef) {
            return null;
        }

        $value = $args[0]->value;
        $type = $statements_analyzer->node_data->getType($value);
        if (!$value instanceof Variable || !is_string($value->name) || $type === null) {
            return null;
        }

        $offset = $enclosing_storage->getParamOffset($value->name);
        $param = $offset === null ? null : $enclosing_storage->params[$offset];

        return $param !== null
            && !$param->by_ref
            && !$param->is_variadic
            && self::isParameterAsGiven($enclosing_storage, $value->name, $type)
            ? $offset
            : null;
    }

    /**
     * Whether the method declares the flow into the property its parameter at offset `name` names out of the
     * parameters `params`, or out of that property into what it returns if not $is_write, with the same path type
     *
     * @param array{name: int, params: list<int>, path_type: string} $flow
     * @psalm-mutation-free
     */
    private static function declaresFlow(FunctionLikeStorage $storage, array $flow, bool $is_write): bool
    {
        if (!$is_write) {
            foreach ($storage->taint_property_reads as $read) {
                if ($read['name'] === $flow['name'] && $read['path_type'] === $flow['path_type']) {
                    return true;
                }
            }

            return false;
        }

        if ($storage->taint_property_writes_into_return) {
            return false;
        }

        foreach ($storage->taint_property_writes as $write) {
            if ($write['name'] === $flow['name']
                && $write['path_type'] === $flow['path_type']
                && array_all($flow['params'], static fn(int $param): bool => in_array($param, $write['params'], true))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the call at $call_location is what a `return` of the method whose body is analysed returns, as it is:
     * what it reads goes nowhere else
     */
    private static function isReturnedByEnclosingMethod(
        StatementsAnalyzer $statements_analyzer,
        CodeLocation $call_location,
    ): bool {
        $source = $statements_analyzer->getSource();
        if (!$source instanceof MethodAnalyzer) {
            return false;
        }

        $returns = (new NodeFinder())->findInstanceOf($source->getFunctionLikeNode()->getStmts() ?? [], Return_::class);
        foreach ($returns as $return) {
            // the location of a method call is that of its name, that of a static call is the call's
            $located = match (true) {
                $return->expr instanceof MethodCall, $return->expr instanceof NullsafeMethodCall => $return->expr->name,
                $return->expr instanceof StaticCall => $return->expr,
                default => null,
            };

            if ($located !== null
                && $located->getStartFilePos() === $call_location->raw_file_start
                && $located->getEndFilePos() === $call_location->raw_file_end
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the variable $name holds what parameter $name was given: $type has only the node of the parameter
     *
     * @psalm-capabilities read-props
     */
    private static function isParameterAsGiven(FunctionLikeStorage $storage, string $name, Union $type): bool
    {
        $offset = $storage->getParamOffset($name);
        $location = $offset === null ? null : $storage->params[$offset]->location;

        return $location !== null
            && count($type->parent_nodes) === 1
            && DataFlowNode::mayHoldValueOf(
                $type->parent_nodes,
                DataFlowNode::getForAssignment('$' . $name, $location),
            );
    }

    /**
     * Whether the statements $stmts assign `clone $this` to the variable $name once, and use it otherwise only to set
     * its properties, or elements of them, and to return it: nothing else gets the copy, or replaces it
     *
     * @param array<Node> $stmts
     */
    private static function isReturnedCopyOfThis(array $stmts, string $name): bool
    {
        $finder = new NodeFinder();

        // what may read or replace a variable without naming it
        $hidden_access = $finder->findFirst(
            $stmts,
            static fn(Node $node): bool => ($node instanceof Variable && !is_string($node->name))
                || $node instanceof Eval_
                || $node instanceof Include_
                || ($node instanceof FuncCall
                    && $node->name instanceof Name
                    && in_array(
                        $node->name->toLowerString(),
                        ['compact', 'extract', 'get_defined_vars', 'parse_str'],
                        true,
                    )),
        );

        if ($hidden_access !== null) {
            return false;
        }

        $uses = 0;
        $assignments = 0;
        $writes = 0;
        $returns = 0;

        foreach ($finder->findInstanceOf($stmts, Node::class) as $node) {
            if ($node instanceof Variable && $node->name === $name) {
                $uses++;
            } elseif ($node instanceof Assign
                && $node->var instanceof Variable
                && $node->var->name === $name
            ) {
                if (!$node->expr instanceof Clone_
                    || !$node->expr->expr instanceof Variable
                    || $node->expr->expr->name !== 'this'
                ) {
                    return false;
                }

                $assignments++;
            } elseif (($node instanceof Assign || $node instanceof AssignOp)
                && self::isPropertyOf($node->var, $name)
            ) {
                $writes++;
            } elseif ($node instanceof Return_
                && $node->expr instanceof Variable
                && $node->expr->name === $name
            ) {
                $returns++;
            }
        }

        return $assignments === 1 && $returns > 0 && $uses === $assignments + $writes + $returns;
    }

    /**
     * Whether $target is a property of the variable $name, or an element of one
     *
     * @psalm-capabilities read-props
     */
    private static function isPropertyOf(Expr $target, string $name): bool
    {
        while ($target instanceof ArrayDimFetch) {
            $target = $target->var;
        }

        return $target instanceof PropertyFetch
            && $target->var instanceof Variable
            && $target->var->name === $name;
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

        $codebase = $statements_analyzer->codebase;
        if (!$codebase->classlike_storage_provider->has($class)) {
            return $object_type;
        }

        $class_storage = $codebase->classlike_storage_provider->get($class);
        $object_node = DataFlowNode::getForAssignment('new object with properties', $call_location);

        if (self::taintWrites(
            $statements_analyzer,
            $graph,
            $storage,
            $class_storage,
            $args,
            TaintStore::getArgsByParam($storage, $args),
            null,
            $object_node,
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
     * $object_node if given, else in $var_id, when their taints are kept per instance. Returns whether it sets any.
     *
     * @param array<array-key, Arg> $args
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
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
    ): bool {
        $codebase = $statements_analyzer->codebase;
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
            $write_node = DataFlowNode::getForAssignment('$this->property write ' . $index, $call_location);

            // `foreach ($values as $name => $value) $object->set($name, $value)`: each element of $values is set to
            // the property of its key, as `($values) -> $this->{key}` sets them
            $copied_array_nodes = $class_storage->specialize_instance
                ? null
                : self::getElementCopySource($statements_analyzer, $context, $args_by_param, $write);
            if ($copied_array_nodes !== null) {
                self::addCopiedArrays($graph, $copied_array_nodes, $write_node);
                self::addKeyedWrite($codebase, $graph, $class_storage, $write_node);

                continue;
            }

            $forwarding_methods = self::getForwardingMethods(
                $statements_analyzer,
                $storage,
                $class_storage,
                $context,
                $args_by_param,
                $var_id,
                $write,
            );
            $value_node = $forwarding_methods === null
                ? $write_node
                : DataFlowNode::getForAssignment('$this->property forwarded write ' . $index, $call_location);

            if (!self::addValuePaths(
                $statements_analyzer,
                $graph,
                $args,
                $args_by_param,
                $write['params'],
                $value_node,
                $call_location,
                [$write['path_type']],
            )) {
                continue;
            }

            if ($forwarding_methods !== null) {
                $graph->addForwardedPath($value_node, $write_node, '=', $forwarding_methods);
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
                self::addWrite($codebase, $graph, $class_storage, $names, $write_node, $call_location);
            }
        }

        foreach ($storage->taint_keyed_property_writes as $index => $params) {
            $write_node = DataFlowNode::getForAssignment('$this->properties write ' . $index, $call_location);

            if (!self::addValuePaths(
                $statements_analyzer,
                $graph,
                $args,
                $args_by_param,
                $params,
                $write_node,
                $call_location,
                [$class_storage->specialize_instance ? 'arrayvalue-fetch' : 'arg'],
            )) {
                continue;
            }

            $sets_any = true;

            if ($class_storage->specialize_instance) {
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
            } else {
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
        $codebase = $statements_analyzer->codebase;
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
            self::addCopiedArrays($graph, $copied_array_nodes, $write_node);
            self::addWrite($codebase, $graph, $class_storage, $names, $write_node, $call_location, is_named: true);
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
            self::addWrite($codebase, $graph, $class_storage, $names, $write_node, $call_location, is_named: true);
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
        $codebase = $statements_analyzer->codebase;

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

        $bag_names = self::getNames($statements_analyzer, $write['element'], $args_by_param);

        if (!$class_storage->specialize_instance) {
            self::addWrite($codebase, $graph, $class_storage, $bag_names, $element_node, $call_location, true);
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
        $codebase = $statements_analyzer->codebase;
        $names = self::getNames($statements_analyzer, $read['element'], $args_by_param);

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
        $ancestors = self::getAncestors($codebase, $class_storage);
        $subclasses = self::getSubclasses($codebase, $class_storage);

        $bag_names = [];
        foreach (self::getPropertyNames($codebase, $class_storage, $ancestors, $subclasses, $names, true) as $name) {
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
        return array_any(
            [
                $class_storage,
                ...self::getAncestors($codebase, $class_storage),
                ...self::getSubclasses($codebase, $class_storage),
            ],
            static fn(ClassLikeStorage $storage): bool => $storage->taint_property_bag === $property,
        );
    }

    /**
     * The taints of user input the element the read of a property by its name and the key of the element, $read, gets
     * can't hold, given the type of the property: what the types of the elements under each key it may be can't
     *
     * @param array{property: string, element: int|'*'|null, path_type: string} $read
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     */
    private static function getReadElementTaintsToRemove(
        StatementsAnalyzer $statements_analyzer,
        ClassLikeStorage $class_storage,
        array $read,
        ?array $args_by_param,
    ): int {
        if (!is_int($read['element'])) {
            return 0;
        }

        $codebase = $statements_analyzer->codebase;
        $input_taints = $codebase->getInputTaints();
        $removed_taints = $input_taints;
        foreach (self::getNames($statements_analyzer, $read['element'], $args_by_param) as [$is_exact, $key]) {
            $removed_taints &= $is_exact
                ? self::getElementTaintsToRemove($codebase, $class_storage, $read['property'], $key, $input_taints)
                : 0;
        }

        return $removed_taints;
    }

    /**
     * The taints of user input the element under $key of the array property $property of the objects of the class
     * can't hold, given the type the class, or a class it extends, declares the property of (`array{id: int, ...}`):
     * those the type of that element in each array type it may be can't
     *
     * @psalm-capabilities read-props
     */
    public static function getElementTaintsToRemove(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $property,
        string $key,
        int $input_taints,
    ): int {
        $property_storage = null;
        foreach ([$class_storage->name, ...$class_storage->parent_classes] as $class) {
            if ($codebase->classlike_storage_provider->has($class)) {
                $property_storage = $codebase->classlike_storage_provider->get($class)->properties[$property] ?? null;
                if ($property_storage !== null) {
                    break;
                }
            }
        }

        if ($property_storage?->type === null) {
            return 0;
        }

        $removed_taints = $input_taints;
        foreach ($property_storage->type->getAtomicTypes() as $atomic) {
            $element_type = match (true) {
                $atomic instanceof TKeyedArray => $atomic->properties[$key] ?? $atomic->fallback_params[1] ?? null,
                $atomic instanceof TArray => $atomic->type_params[1],
                default => null,
            };

            $removed_taints &= $element_type?->getTaintsToRemove($input_taints) ?? 0;
        }

        return $removed_taints;
    }

    /**
     * Whether an object of the class holds the property as a declared one, not in its property bag: one it declares,
     * unless it has a `@property` tag for its accesses from outside the class, where it isn't visible
     *
     * @psalm-capabilities read-props
     */
    public static function isHeldOutsideBag(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $prop_name,
    ): bool {
        $property = self::getDeclaredProperty($codebase, $class_storage, $prop_name);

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

        return self::getKeyPathTypes($kind, self::getNames($statements_analyzer, $element, $args_by_param));
    }

    /**
     * The paths into ($kind `assignment`) or out of ($kind `fetch`) an array under the keys the names can be
     *
     * @param 'assignment'|'fetch' $kind
     * @param list<array{bool, string}> $names
     * @return list<string>
     * @psalm-pure
     */
    public static function getKeyPathTypes(string $kind, array $names): array
    {
        $path_types = [];
        foreach ($names as [$is_exact, $known]) {
            $path_types[self::getKeyPathType($kind, $is_exact, $known)] = true;
        }

        return array_keys($path_types);
    }

    /**
     * @param 'assignment'|'fetch' $kind
     * @psalm-pure
     */
    private static function getKeyPathType(string $kind, bool $is_exact, string $known): string
    {
        return 'arrayvalue-' . $kind . match (true) {
            $is_exact => '-\'' . $known . '\'',
            $known !== '' => '-\'' . $known . '\'*',
            default => '',
        };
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
     * Makes $array_node hold the arrays getElementCopySource() returns
     *
     * @param array<string, DataFlowNode> $copied_array_nodes
     * @psalm-capabilities read-props|write-props
     */
    private static function addCopiedArrays(
        TaintFlowGraph $graph,
        array $copied_array_nodes,
        DataFlowNode $array_node,
    ): void {
        $graph->addNode($array_node);
        foreach ($copied_array_nodes as $copied_array_node) {
            $graph->addPath($copied_array_node, $array_node, '=');
        }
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
            self::addWrite($codebase, $graph, $class_storage, [[true, $name]], $write_node, $location);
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
    public static function getNamePathTypes(string $kind, array $names): array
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
        $path_types = self::getNamePathTypes('assignment', $names);

        if ($object_node !== null) {
            self::addPaths($graph, $write_node, $object_node, $path_types, $call_location);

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

        self::addPaths($graph, $write_node, $var_node, $path_types, $call_location);

        $context->vars_in_scope[$var_id] = $context->vars_in_scope[$var_id]->setParentNodes(
            [$var_node->id => $var_node],
        );

        return $var_node;
    }

    /**
     * What the analysis knows of the name given to the parameter at offset $name (see TaintStore::getNames()), nothing
     * for `*`
     *
     * @param int|'*'|null $name
     * @param array<int, list<Arg>>|null $args_by_param null when which arguments the parameters get is not known
     * @return list<array{bool, string}>
     */
    private static function getNames(
        StatementsAnalyzer $statements_analyzer,
        int|string|null $name,
        ?array $args_by_param,
    ): array {
        if (!is_int($name) || $args_by_param === null) {
            return [[false, '']];
        }

        return TaintStore::getNames($statements_analyzer, $args_by_param[$name][0]->value ?? null);
    }

    /**
     * @param list<array{bool, string}> $names
     * @param bool $of_bag whether what is set are elements of the property bag
     * @param bool $is_named whether the names are that of the property a flow names (`($value) -> $this->data`): in
     *                       the method, that is the property the class declares if it declares one
     * @psalm-capabilities read-props|write-props
     */
    private static function addWrite(
        Codebase $codebase,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $names,
        DataFlowNode $write_node,
        CodeLocation $location,
        bool $of_bag = false,
        bool $is_named = false,
    ): void {
        $ancestors = self::getAncestors($codebase, $class_storage);
        $subclasses = self::getSubclasses($codebase, $class_storage);

        self::addPropertyWrites(
            $codebase,
            $graph,
            $class_storage,
            $ancestors,
            $subclasses,
            self::getPropertyNames($codebase, $class_storage, $ancestors, $subclasses, $names, $of_bag),
            $write_node,
            false,
            $of_bag,
        );

        // a name not known exactly may be that of a property the class doesn't have, and so is one known exactly that
        // isn't one of its own (an object of a subclass without the property may hold it too), or that the property bag
        // of one of the classes holds although the class declares it
        $other_names = [];
        foreach ($names as $name) {
            // the property a flow names isn't set by name: it is never an element of the property bag
            if ($name[0]
                && (($is_named && self::isDeclared($class_storage, $ancestors, $name[1]))
                    || (self::isInheritedBySubclasses($codebase, $class_storage, $ancestors, $name[1])
                        && !self::isHeldBesidesBag($codebase, $class_storage, $ancestors, $subclasses, $name[1])))
            ) {
                continue;
            }

            $other_names[] = $name;
        }

        if ($other_names === []) {
            return;
        }

        // names known exactly each go under their own key, which only a read of that name gets
        self::addPaths(
            $graph,
            $write_node,
            self::getOtherPropertiesNode($graph, $class_storage),
            array_all($other_names, static fn(array $name): bool => $name[0])
                ? self::getKeyPathTypes('assignment', $other_names)
                : [self::getOtherPropertiesPathType('assignment', $other_names)],
            $location,
        );
    }

    /**
     * Whether every subclass has the instance property of that name too: one the class declares, unless it is private,
     * or one of a `@property` tag of the class or of a class or interface it extends
     *
     * @param list<ClassLikeStorage> $ancestors
     * @psalm-capabilities read-props
     */
    private static function isInheritedBySubclasses(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        array $ancestors,
        string $prop_name,
    ): bool {
        $property = self::getDeclaredProperty($codebase, $class_storage, $prop_name);
        if ($property !== null
            && !$property->is_static
            && $property->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
        ) {
            return true;
        }

        return array_any(
            [$class_storage, ...$ancestors],
            static fn(ClassLikeStorage $storage): bool => self::hasPropertyTag($storage, $prop_name),
        );
    }

    /**
     * The property of that name the class declares or inherits
     *
     * @psalm-capabilities read-props
     */
    private static function getDeclaredProperty(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $prop_name,
    ): ?PropertyStorage {
        $declaring_class = $class_storage->declaring_property_ids[$prop_name] ?? null;

        return $declaring_class !== null && $codebase->classlike_storage_provider->has($declaring_class)
            ? $codebase->classlike_storage_provider->get($declaring_class)->properties[$prop_name] ?? null
            : null;
    }

    /**
     * Whether the class, or a class it extends, declares the instance property, private ones included: the method of
     * the flow may be one of a parent class
     *
     * @param list<ClassLikeStorage> $ancestors
     * @psalm-mutation-free
     */
    private static function isDeclared(ClassLikeStorage $class_storage, array $ancestors, string $prop_name): bool
    {
        return array_any(
            [$class_storage, ...$ancestors],
            static fn(ClassLikeStorage $storage): bool => isset($storage->properties[$prop_name])
                && !$storage->properties[$prop_name]->is_static,
        );
    }

    /**
     * Whether a class with a property bag, or one it extends or one extending it, declares the property: what is set
     * by name may be either the declared property or the element of the property bag
     *
     * @param list<ClassLikeStorage> $ancestors
     * @param list<ClassLikeStorage> $subclasses
     * @psalm-capabilities read-props
     */
    private static function isHeldBesidesBag(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        array $ancestors,
        array $subclasses,
        string $prop_name,
    ): bool {
        $has_bag = false;
        $is_declared = false;
        foreach ([$class_storage, ...$ancestors, ...$subclasses] as $storage) {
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
        $subclasses = self::getSubclasses($codebase, $class_storage);

        self::addPropertyWrites(
            $codebase,
            $graph,
            $class_storage,
            $ancestors,
            $subclasses,
            self::getPropertyNames($codebase, $class_storage, $ancestors, $subclasses, [[false, '']], $of_bag),
            $write_node,
            true,
            $of_bag,
        );

        // the keys may name properties none of the classes has: the arrays are what they hold, under their names
        $graph->addPath($write_node, self::getOtherPropertiesNode($graph, $class_storage), '=');
    }

    /**
     * Sets each of the properties to what reaches $write_node, or with $keyed to what is under its name in the arrays
     * reaching it
     *
     * @param list<ClassLikeStorage> $ancestors
     * @param list<ClassLikeStorage> $subclasses
     * @param list<string> $prop_names
     * @psalm-capabilities read-props|write-props
     */
    private static function addPropertyWrites(
        Codebase $codebase,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $ancestors,
        array $subclasses,
        array $prop_names,
        DataFlowNode $write_node,
        bool $keyed,
        bool $of_bag,
    ): void {
        $subclasses_holding = self::getSubclassesHolding($class_storage, $subclasses, $prop_names);

        foreach ($prop_names as $prop_name) {
            $path_type = $keyed ? 'arrayvalue-fetch-\'' . $prop_name . '\'' : 'property-assignment';

            foreach ([$class_storage, ...$ancestors, ...$subclasses_holding[$prop_name] ?? []] as $storage) {
                if ($of_bag && self::isHeldOutsideBag($codebase, $storage, $prop_name)) {
                    continue;
                }

                $property_node = DataFlowNode::getForPropertyFetch($storage->name . '::$' . $prop_name);
                $graph->addNode($property_node);
                $graph->addPath($write_node, $property_node, $path_type);
            }

            // what the subclasses read of a property they inherit (see InstancePropertyAssignmentAnalyzer)
            if (!$class_storage->final && !($of_bag && self::isHeldOutsideBag($codebase, $class_storage, $prop_name))) {
                $inherited_property_node = DataFlowNode::getForInheritedProperty(
                    $class_storage->name . '::$' . $prop_name,
                );
                $graph->addNode($inherited_property_node);
                $graph->addPath($write_node, $inherited_property_node, $path_type);
            }
        }
    }

    /**
     * Makes $fetch_node get the properties the names can be, of the objects of the class
     *
     * @param list<array{bool, string}> $names
     * @param bool $of_bag whether what is read are elements of the property bag
     * @psalm-capabilities read-props|write-props
     */
    public static function addRead(
        Codebase $codebase,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $names,
        DataFlowNode $fetch_node,
        bool $of_bag = false,
    ): void {
        self::addPropertyReads(
            $codebase,
            $graph,
            $class_storage,
            $names,
            $fetch_node,
            'property-fetch',
            self::getOtherPropertiesPathType('fetch', $names),
            $of_bag,
        );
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

        $codebase = $statements_analyzer->codebase;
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

            self::addPropertyReads($codebase, $graph, $class_storage, [[false, '']], $read_node, '=', '=', false);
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
        self::addPropertyReads($codebase, $graph, $class_storage, [[false, '']], $read_node, null, '=', $of_bag);
    }

    /**
     * Makes $fetch_node get the properties the names can be through a path of $path_type, or of an array holding them
     * under their names if it is null, and those of other names (see getOtherPropertiesNode()) through one of
     * $other_path_type
     *
     * @param list<array{bool, string}> $names
     * @psalm-capabilities read-props|write-props
     */
    private static function addPropertyReads(
        Codebase $codebase,
        TaintFlowGraph $graph,
        ClassLikeStorage $class_storage,
        array $names,
        DataFlowNode $fetch_node,
        ?string $path_type,
        string $other_path_type,
        bool $of_bag,
    ): void {
        $ancestors = self::getAncestors($codebase, $class_storage);
        $subclasses = self::getSubclasses($codebase, $class_storage);
        $prop_names = self::getPropertyNames($codebase, $class_storage, $ancestors, $subclasses, $names, $of_bag);
        $subclasses_holding = self::getSubclassesHolding($class_storage, $subclasses, $prop_names);

        foreach ($prop_names as $prop_name) {
            $property_path_type = $path_type ?? 'arrayvalue-assignment-\'' . $prop_name . '\'';
            $property_storages = [$class_storage, ...$subclasses_holding[$prop_name] ?? []];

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
                $graph->addPath($property_node, $fetch_node, $property_path_type);

                // what is set to the objects of the class through its parent classes (see
                // AtomicPropertyFetchAnalyzer::processUnspecialTaints())
                foreach (InstancePropertyAssignmentAnalyzer::getPropertyAncestors(
                    $codebase,
                    $storage->name,
                    $prop_name,
                ) as $ancestor) {
                    $inherited_property_node = DataFlowNode::getForInheritedProperty($ancestor . '::$' . $prop_name);
                    $graph->addNode($inherited_property_node);
                    $graph->addPath($inherited_property_node, $fetch_node, $property_path_type);
                }
            }
        }

        // what is set under a name not known only goes to the class of the object written, so that it doesn't reach the
        // objects of the other classes extending the same ancestor: the object read may be one of a subclass, and may
        // have been written through an ancestor
        foreach ([$class_storage, ...$ancestors, ...$subclasses] as $storage) {
            $graph->addPath(self::getOtherPropertiesNode($graph, $storage), $fetch_node, $other_path_type);
        }
    }

    /**
     * The properties the names can be: one known exactly is that property, one whose start only is known is each
     * instance property starting with it of the class and of the classes extending it, or with $of_bag of those the
     * property bag may hold (see getKnownPropertyNames())
     *
     * @param list<ClassLikeStorage> $ancestors
     * @param list<ClassLikeStorage> $subclasses
     * @param list<array{bool, string}> $names
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private static function getPropertyNames(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        array $ancestors,
        array $subclasses,
        array $names,
        bool $of_bag,
    ): array {
        $property_names = [];
        $known_names = null;

        foreach ($names as [$is_exact, $known]) {
            if ($is_exact) {
                $property_names[$known] = true;

                continue;
            }

            $known_names ??= self::getKnownPropertyNames(
                $codebase,
                $class_storage,
                $ancestors,
                $subclasses,
                $of_bag,
            );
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
     * @param list<ClassLikeStorage> $ancestors
     * @param list<ClassLikeStorage> $subclasses
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getKnownPropertyNames(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        array $ancestors,
        array $subclasses,
        bool $of_bag,
    ): array {
        $names = [];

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

        foreach ([$class_storage, ...$subclasses, ...$ancestors] as $storage) {
            foreach ([...$storage->pseudo_property_get_types, ...$storage->pseudo_property_set_types] as $name => $_) {
                $names[substr($name, 1)] = true;
            }
        }

        return $names;
    }

    /**
     * The subclasses of the class whose objects hold each property without its node of the class (see
     * InstancePropertyAssignmentAnalyzer::taintInheritedProperty()): those with a `@property` tag of it, and those
     * declaring it when the class doesn't
     *
     * @param list<ClassLikeStorage> $subclasses
     * @param list<string> $prop_names
     * @return array<string, non-empty-list<ClassLikeStorage>>
     * @psalm-mutation-free
     */
    private static function getSubclassesHolding(
        ClassLikeStorage $class_storage,
        array $subclasses,
        array $prop_names,
    ): array {
        $undeclared = array_diff_key(array_fill_keys($prop_names, true), $class_storage->declaring_property_ids);

        $holding = [];
        foreach ($subclasses as $storage) {
            $held = array_intersect_key($undeclared, $storage->declaring_property_ids);

            if ($storage->pseudo_property_get_types !== [] || $storage->pseudo_property_set_types !== []) {
                foreach ($prop_names as $prop_name) {
                    if (self::hasPropertyTag($storage, $prop_name)) {
                        $held[$prop_name] = true;
                    }
                }
            }

            foreach ($held as $prop_name => $_) {
                $holding[$prop_name][] = $storage;
            }
        }

        return $holding;
    }

    /**
     * The classes and interfaces extending or implementing the class
     *
     * @return list<ClassLikeStorage>
     * @psalm-capabilities read-props
     */
    public static function getSubclasses(Codebase $codebase, ClassLikeStorage $class_storage): array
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
    public static function getAncestors(Codebase $codebase, ClassLikeStorage $class_storage): array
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
     * The node, added to the graph, of what is set through the class to properties whose names aren't known or that
     * it doesn't have, held under their names as in an array
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function getOtherPropertiesNode(TaintFlowGraph $graph, ClassLikeStorage $storage): DataFlowNode
    {
        $node = DataFlowNode::getForPropertyFetch($storage->name . '::$*');
        $graph->addNode($node);

        return $node;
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
        $codebase = $statements_analyzer->codebase;
        $copied_array_nodes = $value_arg === null ? null : self::getElementCopySource(
            $statements_analyzer,
            $context,
            [[$name_arg], [$value_arg]],
            ['name' => 0, 'params' => [1], 'path_type' => 'arg'],
        );

        if ($copied_array_nodes === null) {
            self::addWrite($codebase, $graph, $class_storage, $names, $write_node, $location);

            return;
        }

        $array_node = DataFlowNode::getForAssignment('$object->properties', $location);
        self::addCopiedArrays($graph, $copied_array_nodes, $array_node);
        self::addKeyedWrite($codebase, $graph, $class_storage, $array_node);
    }

    /**
     * The path into ($kind `assignment`) or out of ($kind `fetch`) the node of getOtherPropertiesNode() under the
     * names: the key of a name known exactly or by its start, any key else
     *
     * @param 'assignment'|'fetch' $kind
     * @param list<array{bool, string}> $names
     * @psalm-pure
     */
    private static function getOtherPropertiesPathType(string $kind, array $names): string
    {
        [$is_exact, $known] = count($names) === 1 ? $names[0] : [false, ''];

        return self::getKeyPathType($kind, $is_exact, $known);
    }
}
