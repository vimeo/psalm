<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\Statements\Expression\Call\MethodCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\UnsetAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\Expr\VirtualPipeValue;
use Psalm\Node\Scalar\VirtualString;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualIdentifier;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_pop;
use function array_unique;
use function array_values;
use function count;
use function str_starts_with;

/**
 * Flows of the properties fetched and assigned under a name that isn't a literal (`$object->$name`): those of each
 * property the name can be. A magic `__get`, `__set`, `__isset` or `__unset` is called with the name too, as it can be
 * that of a property the object doesn't have.
 *
 * @internal
 */
final class DynamicPropertyTaints
{
    /**
     * What a fetch of $stmt, from an object of $object_type, gets
     */
    public static function getFetchedType(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Expr $name,
        Union $object_type,
        Context $context,
    ): Union {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph === null || $context->collect_initializations) {
            return Type::getMixed();
        }

        $codebase = $statements_analyzer->codebase;
        $names = TaintStore::getNames($statements_analyzer, $name);
        $fetch_node = DataFlowNode::getForAssignment(
            ExpressionIdentifier::getExtendedVarId($stmt, null, $statements_analyzer) ?? '$object->$property',
            new CodeLocation($statements_analyzer, $stmt),
        );
        $graph->addNode($fetch_node);
        $parent_nodes = [$fetch_node->id => $fetch_node];
        $name_args = [new VirtualArg($name)];
        $is_unset_target = $context->inside_unset && $stmt->getAttribute(UnsetAnalyzer::TARGET_ATTRIBUTE) === true;

        $event = new AddRemoveTaintsEvent($stmt, $context, $statements_analyzer, $codebase);
        $added_taints = $codebase->config->eventDispatcher->dispatchAddTaints($event);
        $removed_taints = $codebase->config->eventDispatcher->dispatchRemoveTaints($event);

        $object_path_types = [];
        $property_nodes = [];

        foreach (self::getObjectTypes($object_type) as $atomic) {
            $class_storage = self::getClassStorage($statements_analyzer, $atomic);

            if ($class_storage === null) {
                $object_path_types = [...$object_path_types, ...self::getElementPathTypes('fetch', $names)];

                if ($atomic instanceof TObjectWithProperties) {
                    foreach ($atomic->properties as $property_type) {
                        $property_nodes += $property_type->parent_nodes;
                    }
                }

                continue;
            }

            if ($class_storage->is_enum) {
                continue;
            }

            if ($class_storage->specialize_instance) {
                foreach ($names as [$is_exact, $known]) {
                    $object_path_types[] = $is_exact ? 'property-fetch-' . $known : 'property-fetch';
                }
            } else {
                $properties_node = $fetch_node;

                if ($added_taints !== 0 || $removed_taints !== 0) {
                    $properties_node = DataFlowNode::getForAssignment(
                        $class_storage->name . '::$property fetch',
                        new CodeLocation($statements_analyzer, $stmt),
                    );
                    $graph->addNode($properties_node);
                    $graph->addPath($properties_node, $fetch_node, '=', $added_taints, $removed_taints);
                }

                ReceiverPropertyTaints::addReadUnderNames(
                    $codebase,
                    $graph,
                    $class_storage,
                    $names,
                    $properties_node,
                );

                foreach (self::getPrivatePropertiesOfBody($statements_analyzer, $stmt, $context, $names) as $property) {
                    $graph->addNode($property);
                    $graph->addPath($property, $fetch_node, 'property-fetch', $added_taints, $removed_taints);
                }
            }

            // isset(), empty() and `??` ask __isset() whether to read the property
            if ($context->inside_isset && isset($class_storage->declaring_method_ids['__isset'])) {
                self::callMagicMethod($statements_analyzer, $stmt, $atomic, '__isset', $name_args, $context);
            }

            // unset() removes the property through __unset() without reading it
            if ($is_unset_target) {
                if (isset($class_storage->declaring_method_ids['__unset'])) {
                    self::callMagicMethod($statements_analyzer, $stmt, $atomic, '__unset', $name_args, $context);
                }
            } elseif (isset($class_storage->declaring_method_ids['__get'])) {
                $parent_nodes += self::callMagicMethod(
                    $statements_analyzer,
                    $stmt,
                    $atomic,
                    '__get',
                    $name_args,
                    $context,
                )->parent_nodes ?? [];
            }
        }

        foreach ($object_type->parent_nodes as $parent_node) {
            self::addPaths($graph, $parent_node, $fetch_node, $object_path_types, $added_taints, $removed_taints);
        }

        foreach ($property_nodes as $parent_node) {
            $graph->addPath($parent_node, $fetch_node, '=', $added_taints, $removed_taints);
        }

        $taints = $added_taints & ~$removed_taints;
        if ($taints !== 0) {
            $graph->addSource($fetch_node->setTaints($taints));
        }

        return Type::getMixed()->setParentNodes($parent_nodes);
    }

    /**
     * Sets the properties $stmt can be, of an object of $object_type, to a value of $value_type, that of $value
     * unless it is null
     */
    public static function taintAssignment(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Expr $name,
        Union $object_type,
        ?Expr $value,
        Union $value_type,
        Context $context,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph === null || $context->collect_initializations) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $object_types = self::getObjectTypes($object_type);

        if ($value !== null) {
            $args = [new VirtualArg($name), new VirtualArg($value)];

            foreach ($object_types as $atomic) {
                $class_storage = self::getClassStorage($statements_analyzer, $atomic);

                if ($class_storage !== null && isset($class_storage->declaring_method_ids['__set'])) {
                    self::callMagicMethod($statements_analyzer, $stmt, $atomic, '__set', $args, $context);
                }
            }
        }

        $location = new CodeLocation($statements_analyzer, $stmt);
        $write_node = DataFlowNode::getForAssignment(
            ExpressionIdentifier::getExtendedVarId($stmt, null, $statements_analyzer) ?? '$object->$property',
            $location,
        );
        $graph->addNode($write_node);

        $event = new AddRemoveTaintsEvent($stmt, $context, $statements_analyzer, $codebase);
        $added_taints = $codebase->config->eventDispatcher->dispatchAddTaints($event);
        $removed_taints = $codebase->config->eventDispatcher->dispatchRemoveTaints($event)
            | $value_type->getTaintsToRemove($codebase->getInputTaints());

        $taints = $added_taints & ~$removed_taints;
        if ($taints !== 0) {
            $graph->addSource($write_node->setTaints($taints));
        }

        foreach ($value_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $write_node, '=', $added_taints, $removed_taints);
        }

        $names = TaintStore::getNames($statements_analyzer, $name);
        $object_path_types = [];

        foreach ($object_types as $atomic) {
            $class_storage = self::getClassStorage($statements_analyzer, $atomic);

            if ($class_storage === null) {
                $object_path_types = [...$object_path_types, ...self::getElementPathTypes('assignment', $names)];
            } elseif ($class_storage->is_enum) {
                continue;
            } elseif ($class_storage->specialize_instance) {
                foreach ($names as [$is_exact, $known]) {
                    $object_path_types[] = $is_exact ? 'property-assignment-' . $known : 'property-assignment';
                }
            } else {
                ReceiverPropertyTaints::addWriteUnderNames(
                    $statements_analyzer,
                    $graph,
                    $class_storage,
                    new VirtualArg($name),
                    // what is added to the value assigned isn't in the array
                    $value !== null && $taints === 0 ? new VirtualArg($value) : null,
                    $names,
                    $write_node,
                    $context,
                    $location,
                );

                foreach (self::getPrivatePropertiesOfBody($statements_analyzer, $stmt, $context, $names) as $property) {
                    $graph->addNode($property);
                    $graph->addPath($write_node, $property, 'property-assignment');
                }
            }
        }

        $object_var_id = ExpressionIdentifier::getExtendedVarId($stmt->var, null, $statements_analyzer);

        if ($object_path_types === []
            || $object_var_id === null
            || !isset($context->vars_in_scope[$object_var_id])
        ) {
            return;
        }

        // the object holds the value from now on
        $object_node = DataFlowNode::getForAssignment($object_var_id . ' after write of a property', $location);
        $graph->addNode($object_node);

        foreach ($context->vars_in_scope[$object_var_id]->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $object_node, '=');
        }

        self::addPaths($graph, $write_node, $object_node, $object_path_types);

        $context->vars_in_scope[$object_var_id] = $context->vars_in_scope[$object_var_id]->setParentNodes(
            [$object_node->id => $object_node],
        );
    }

    /**
     * Adds a path of each type. Two nodes have one path: with several types, each path leads to a node of its own.
     *
     * @param list<string> $path_types
     */
    private static function addPaths(
        TaintFlowGraph $graph,
        DataFlowNode $from,
        DataFlowNode $to,
        array $path_types,
        int $added_taints = 0,
        int $removed_taints = 0,
    ): void {
        $path_types = array_values(array_unique($path_types));

        if (count($path_types) === 1) {
            $graph->addPath($from, $to, $path_types[0], $added_taints, $removed_taints);

            return;
        }

        foreach ($path_types as $path_type) {
            $variant_node = DataFlowNode::getForPathVariant($from->id, $from, $path_type);
            $graph->addNode($variant_node);
            $graph->addPath($from, $variant_node, $path_type);
            $graph->addPath($variant_node, $to, '=', $added_taints, $removed_taints);
        }
    }

    /**
     * Calls `__set` with a value that no expression gives as it is: that of `$object->name[] = $item`,
     * `[$object->name] = $values`, ...
     */
    public static function taintMagicAssignment(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        TNamedObject $object_type,
        string $prop_name,
        Union $value_type,
        Context $context,
    ): void {
        if ($statements_analyzer->getTaintFlowGraphWithSuppressed() === null || $context->collect_initializations) {
            return;
        }

        self::callMagicMethod(
            $statements_analyzer,
            $stmt,
            $object_type,
            '__set',
            [
                new VirtualArg(new VirtualString($prop_name, $stmt->name->getAttributes())),
                new VirtualArg(new VirtualPipeValue($value_type, $stmt->getAttributes())),
            ],
            $context,
        );
    }

    /**
     * The types of object $object_type can be, those of its templates and intersections too
     *
     * @return list<TMixed|TObject|TNamedObject>
     * @psalm-mutation-free
     */
    private static function getObjectTypes(Union $object_type): array
    {
        $object_types = [];
        $queue = array_values($object_type->getAtomicTypes());

        while (($atomic = array_pop($queue)) !== null) {
            if ($atomic instanceof TTemplateParam) {
                $queue = [...$queue, ...array_values($atomic->as->getAtomicTypes())];
            } elseif ($atomic instanceof TMixed
                || $atomic instanceof TObject
                || $atomic instanceof TNamedObject
            ) {
                $object_types[] = $atomic;
            }

            if ($atomic instanceof TNamedObject
                || $atomic instanceof TTemplateParam
                || $atomic instanceof TObjectWithProperties
            ) {
                $queue = [...$queue, ...array_values($atomic->getIntersectionTypes())];
            }
        }

        return $object_types;
    }

    /**
     * The class of an object, null for one whose properties it holds itself as an array does, whatever its class: a
     * stdClass, or an object of a class that isn't known
     *
     * @psalm-capabilities read-props
     */
    private static function getClassStorage(
        StatementsAnalyzer $statements_analyzer,
        TMixed|TObject|TNamedObject $atomic,
    ): ?ClassLikeStorage {
        $codebase = $statements_analyzer->codebase;

        if (!$atomic instanceof TNamedObject
            || !$codebase->classlike_storage_provider->has($atomic->value)
            || $codebase->classlikes->isUniversalObjectCrate($atomic->value)
        ) {
            return null;
        }

        return $codebase->classlike_storage_provider->get($atomic->value);
    }

    /**
     * The nodes of the private properties the names can be, of the class declaring the method whose body is analyzed
     * for a class inheriting it, where `$this` is an object of that class (see InheritedMethodTaints)
     *
     * @param list<array{bool, string}> $names
     * @return list<DataFlowNode>
     */
    private static function getPrivatePropertiesOfBody(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Context $context,
        array $names,
    ): array {
        $codebase = $statements_analyzer->codebase;

        if (DataFlowNode::$body_suffix === null
            || $context->self === null
            || !$stmt->var instanceof Variable
            || $stmt->var->name !== 'this'
            || !$codebase->classlike_storage_provider->has($context->self)
        ) {
            return [];
        }

        $nodes = [];
        $self_storage = $codebase->classlike_storage_provider->get($context->self);

        foreach ($self_storage->properties as $prop_name => $property) {
            // `$this->$name` is never a static property
            if ($property->is_static) {
                continue;
            }

            foreach ($names as [$is_exact, $known]) {
                if (($is_exact ? $prop_name === $known : str_starts_with($prop_name, $known))
                    && InheritedMethodTaints::isPrivateIn($codebase, $context->self, $prop_name)
                ) {
                    $nodes[] = DataFlowNode::getForPropertyFetch($self_storage->name . '::$' . $prop_name);
                }
            }
        }

        return $nodes;
    }

    /**
     * The paths into ($kind `assignment`) or out of ($kind `fetch`) an object holding its properties under their
     * names as an array does
     *
     * @param 'assignment'|'fetch' $kind
     * @param list<array{bool, string}> $names
     * @return list<string>
     * @psalm-pure
     */
    private static function getElementPathTypes(string $kind, array $names): array
    {
        $path_types = [];
        foreach ($names as [$is_exact, $known]) {
            $path_types[] = 'arrayvalue-' . $kind . match (true) {
                $is_exact => '-\'' . $known . '\'',
                $known !== '' => '-\'' . $known . '\'*',
                default => '',
            };
        }

        return $path_types;
    }

    /**
     * What a call of the magic method on the object of $stmt returns
     *
     * @param '__get'|'__set'|'__isset'|'__unset' $method
     * @param list<Arg> $args
     */
    private static function callMagicMethod(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        TMixed|TObject|TNamedObject $object_type,
        string $method,
        array $args,
        Context $context,
    ): ?Union {
        $node_data = $statements_analyzer->node_data;
        $node_data->startTrial();

        // it is called on this part of the type of the object only
        $node_data->setType(
            $stmt->var,
            $node_data->getType($stmt->var)?->setTypes([$object_type]) ?? new Union([$object_type]),
        );

        $call = new VirtualMethodCall(
            $stmt->var,
            new VirtualIdentifier($method, $stmt->name->getAttributes()),
            $args,
        );

        // the call is only one of those the name makes: what is wrong with it isn't reported
        $edits_before = IssueBuffer::startDiscardedRecording();

        // the user's code was counted already
        $analyzer = $statements_analyzer->codebase->analyzer;
        $file_path = $statements_analyzer->getFilePath();
        $original_mixed_counts = $analyzer->getMixedCountsForFile($file_path);

        try {
            MethodCallAnalyzer::analyze($statements_analyzer, $call, clone $context, false);
            $return_type = $statements_analyzer->node_data->getType($call);
        } finally {
            $analyzer->setMixedCountsForFile($file_path, $original_mixed_counts);
            IssueBuffer::stopDiscardedRecording($edits_before);
            $node_data->rollbackTrial();
        }

        return $return_type;
    }
}
