<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Algebra;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\Call\MethodCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\RekeyedArrayTaints;
use Psalm\Internal\Analyzer\Statements\Expression\Call\StaticCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\TypeVisitor\ContainsTemplateExpressionVisitor;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualArrayDimFetch;
use Psalm\Node\Expr\VirtualFuncCall;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\Expr\VirtualPipeValue;
use Psalm\Node\Expr\VirtualStaticCall;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\Name\VirtualFullyQualified;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualIdentifier;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Storage\Assertion;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_filter;
use function array_map;
use function array_shift;
use function array_slice;
use function array_values;
use function assert;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_string;
use function ltrim;
use function max;
use function reset;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class ArrayMapReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_map'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        $context = $event->getContext();
        if (!$statements_source instanceof StatementsAnalyzer) {
            return Type::getMixed();
        }

        $function_call_arg = $call_args[0] ?? null;

        $function_call_type = $function_call_arg
            ? $statements_source->node_data->getType($function_call_arg->value)
            : null;

        if ($function_call_type && $function_call_type->isNull()) {
            array_shift($call_args);

            if (!$call_args) {
                return Type::getNever();
            }

            // without a callback, it returns the elements of the arrays
            $array_nodes = [];
            foreach ($call_args as $call_arg) {
                $array_nodes += $statements_source->node_data->getType($call_arg->value)->parent_nodes ?? [];
            }

            $call_arg_types = [];

            foreach ($call_args as $call_arg) {
                $call_arg_type = $statements_source->node_data->getType($call_arg->value);

                if (!$call_arg_type || $call_arg->unpack) {
                    return Type::getArray()->addParentNodes(
                        RekeyedArrayTaints::getZippedNodes($statements_source, $event->getStmt(), $call_args),
                    );
                }

                $call_arg_types []= $call_arg_type;
            }

            // a single array comes back as it is
            if (count($call_arg_types) === 1) {
                return $call_arg_types[0]->isArray() ? $call_arg_types[0] : Type::getArray();
            }

            $array_arg_types = [];

            foreach ($call_arg_types as $call_arg_type) {
                // the n-th element of an array is known only when the keys before it are all set
                if ($call_arg_type->isSingleAtomic()
                    && ($call_arg_atomic = $call_arg_type->getSingleAtomic()) instanceof TKeyedArray
                    && $call_arg_atomic->fallback_params === null
                    && ($call_arg_atomic->is_list || !array_filter(
                        $call_arg_atomic->properties,
                        static fn(Union $property): bool => $property->possibly_undefined,
                    ))
                ) {
                    $array_arg_types []= array_values($call_arg_atomic->properties);
                } elseif ($call_arg_type->isSingleAtomic()
                    && ($call_arg_atomic = $call_arg_type->getSingleAtomic()) instanceof TArray
                    && $call_arg_atomic->isEmptyArray()
                ) {
                    $array_arg_types []= [];
                } else {
                    return self::getZippedListType($call_arg_types, $statements_source->getCodebase())
                        ->addParentNodes($array_nodes);
                }
            }

            $null = Type::getNull();
            $zipped_types = [];

            // an element is null where its array is shorter, and the row is there if one of its arrays reaches it
            $row_count = max(array_map(count(...), $array_arg_types));

            for ($i = 0; $i < $row_count; $i++) {
                $row_possibly_undefined = true;
                $columns = [];

                foreach ($array_arg_types as $array_arg_type) {
                    $column = $array_arg_type[$i] ?? null;

                    if ($column === null) {
                        $columns []= $null;
                    } elseif ($column->possibly_undefined) {
                        $columns []= Type::combineUnionTypes($column->setPossiblyUndefined(false), $null);
                    } else {
                        $columns []= $column;
                        $row_possibly_undefined = false;
                    }
                }

                $zipped_types []= (new Union([TKeyedArray::make($columns, null, null, true)]))
                    ->setPossiblyUndefined($row_possibly_undefined);
            }

            if (!$zipped_types) {
                return Type::getEmptyArray();
            }

            return (new Union([TKeyedArray::make($zipped_types, null, null, true)]))->addParentNodes($array_nodes);
        }

        $array_arg = $call_args[1] ?? null;

        if (!$array_arg) {
            return Type::getArray();
        }

        [$array_arg_atomic_type, $array_arg_type, $call_arg_count, $generic_key_type] = self::getArrayArgType(
            $statements_source,
            $array_arg,
            $call_args,
        );
        $mapping_return_type = null;
        $element_nodes = [];

        if ($function_call_arg && $function_call_type) {
            // an invokable object maps through its __invoke, unless the arguments are yet to bind its return type
            if ($function_call_type->isSingleAtomic()
                && (($callback = $function_call_type->getSingleAtomic()) instanceof TNamedObject
                    || $callback instanceof TCallableObject)
                && !$callback instanceof TClosure
                && ($invoke = CallableTypeComparator::getCallableFromAtomic(
                    $statements_source->getCodebase(),
                    $callback,
                    null,
                    $statements_source,
                    $context,
                ))
                && $invoke->return_type?->getTemplateTypes() === []
            ) {
                $function_call_type = new Union([$invoke]);
            }

            if ($function_call_type->hasCallableType()) {
                $closure_types = $function_call_type->getClosureTypes() ?: $function_call_type->getCallableTypes();
                $closure_atomic_type = reset($closure_types);
                assert($closure_atomic_type !== false);

                $template_expression_visitor = new ContainsTemplateExpressionVisitor();

                if ($closure_atomic_type->return_type) {
                    $template_expression_visitor->traverse($closure_atomic_type->return_type);
                }

                // a type computed from the templates of a function (`list<key-of<T>>`) is not known without the
                // elements, so its closure `f(...)` maps like its name `'f'`: by a call with them
                $computed_from_templates_id = null;

                if ($closure_atomic_type instanceof TClosure
                    && $template_expression_visitor->matches()
                    && $closure_atomic_type->callable_id !== null
                    && !str_contains($closure_atomic_type->callable_id, '::')
                    && $statements_source->getCodebase()->functions->functionExists(
                        $statements_source,
                        $closure_atomic_type->callable_id,
                    )
                ) {
                    $computed_from_templates_id = $statements_source->getCodebase()->functions
                        ->getStorage($statements_source, $closure_atomic_type->callable_id)
                        ->cased_name ?? $closure_atomic_type->callable_id;
                }

                $closure_atomic_type = CallableTemplates::atBounds(
                    $statements_source->getCodebase(),
                    $closure_atomic_type,
                );
                $closure_return_type = $computed_from_templates_id !== null
                    ? self::getReturnTypeFromMappingIds(
                        $statements_source,
                        [$computed_from_templates_id],
                        $context,
                        $function_call_arg,
                        array_slice($call_args, 1),
                    )
                    : ($closure_atomic_type->return_type ?: Type::getMixed());

                if ($closure_return_type->isVoid()) {
                    $closure_return_type = Type::getNull();
                }

                $mapping_return_type = $closure_return_type->addParentNodes(
                    self::getCallableReturnNodes($statements_source, $event, $function_call_type),
                );
            } elseif ($function_call_arg->value instanceof PhpParser\Node\Scalar\String_
                || $function_call_arg->value instanceof PhpParser\Node\Expr\Array_
                || $function_call_arg->value instanceof PhpParser\Node\Expr\BinaryOp\Concat
            ) {
                $mapping_function_ids = CallAnalyzer::getFunctionIdsFromCallableArg(
                    $statements_source,
                    $function_call_arg->value,
                );

                if ($mapping_function_ids) {
                    $mapping_return_type = self::getReturnTypeFromMappingIds(
                        $statements_source,
                        $mapping_function_ids,
                        $context,
                        $function_call_arg,
                        array_slice($call_args, 1),
                    );
                }

                if ($function_call_arg->value instanceof PhpParser\Node\Expr\Array_
                    && isset($function_call_arg->value->items[0])
                    && isset($function_call_arg->value->items[1])
                    && $function_call_arg->value->items[1]->value instanceof PhpParser\Node\Scalar\String_
                    && $function_call_arg->value->items[1]->value->value !== ''
                    && $function_call_arg->value->items[0]->value instanceof PhpParser\Node\Expr\Variable
                    && ($variable_type
                        = $statements_source->node_data->getType($function_call_arg->value->items[0]->value))
                ) {
                    $fake_method_call = null;

                    foreach ($variable_type->getAtomicTypes() as $variable_atomic_type) {
                        if ($variable_atomic_type instanceof TTemplateParam
                            || $variable_atomic_type instanceof TTemplateParamClass
                        ) {
                            $fake_method_call = new VirtualStaticCall(
                                $function_call_arg->value->items[0]->value,
                                $function_call_arg->value->items[1]->value->value,
                                [],
                            );
                        }
                    }

                    if ($fake_method_call) {
                        $fake_method_return_type = self::executeFakeCall(
                            $statements_source,
                            $fake_method_call,
                            $context,
                        );

                        if ($fake_method_return_type) {
                            $mapping_return_type = $fake_method_return_type;
                        }
                    }
                }
            } else {
                $element_nodes = self::getCallableReturnNodes($statements_source, $event, $function_call_type);
            }
        }

        if ($mapping_return_type) {
            return self::getMappedArrayType(
                $array_arg_atomic_type,
                $call_arg_count,
                $generic_key_type,
                $mapping_return_type,
                $statements_source->getCodebase(),
            )->addParentNodes(self::getElementNodes($statements_source, $event, $mapping_return_type))
                ->addParentNodes(self::getKeyNodes($statements_source, $event, $array_arg_type->key ?? null));
        }

        $mapped_array_type = $call_arg_count === 2 && !($array_arg_type->is_list ?? false)
            ? new Union([
                new TArray([
                    $generic_key_type,
                    Type::getMixed(),
                ]),
            ])
            : Type::getList();

        if ($element_nodes === []) {
            return $mapped_array_type;
        }

        return $mapped_array_type
            ->addParentNodes(
                self::getElementNodes($statements_source, $event, Type::getMixed()->addParentNodes($element_nodes)),
            )
            ->addParentNodes(self::getKeyNodes($statements_source, $event, $array_arg_type->key ?? null));
    }

    /**
     * The type of the first array the call is given, the number of arguments that tells whether array_map() keeps its
     * keys (2, the callback and one array), and the type of the keys of the array it returns
     *
     * @param list<PhpParser\Node\Arg> $call_args
     * @return array{Atomic|null, ArrayType|null, int, Union}
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getArrayArgType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $array_arg,
        array $call_args,
    ): array {
        $array_arg_atomic_type = null;
        $array_arg_type = null;
        $arg_types = [];

        if ($array_arg_union_type = $statements_analyzer->node_data->getType($array_arg->value)) {
            // a template stands for its bound, which may overlap an atomic of the union (`array<string, int>|T`)
            $expanded_arg_type = null;

            foreach ($array_arg_union_type->getAtomicTypes() as $arg_atomic_type) {
                $arg_type_part = $arg_atomic_type instanceof TTemplateParam
                    ? $arg_atomic_type->as
                    : new Union([$arg_atomic_type]);

                $expanded_arg_type = $expanded_arg_type === null
                    ? $arg_type_part
                    : Type::combineUnionTypes($expanded_arg_type, $arg_type_part, $statements_analyzer->getCodebase());
            }

            $arg_types = $expanded_arg_type->getAtomicTypes();

            if (isset($arg_types['array'])) {
                $array_arg_atomic_type = $arg_types['array'];

                $array_arg_type = ArrayType::infer($array_arg_atomic_type);
            }
        }

        $call_arg_count = count($call_args);
        $unpacked_arg_count = count(array_filter($call_args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack));

        // an unpacked array may hold no array: the callback and two arrays make a list
        if ($unpacked_arg_count === 0 || $call_arg_count - $unpacked_arg_count > 2) {
            return [
                $array_arg_atomic_type,
                $array_arg_type,
                $call_arg_count,
                $call_arg_count === 2 ? $array_arg_type->key ?? Type::getArrayKey() : Type::getInt(),
            ];
        }

        // the arrays are the elements of the unpacked ones; there may be only one, whose keys are kept
        if ($array_arg->unpack) {
            $element_types = $call_arg_count === 2 && count($arg_types) === 1
                ? $array_arg_type?->value->getAtomicTypes() ?? []
                : [];
            $array_arg_type = count($element_types) === 1 ? ArrayType::infer(reset($element_types)) : null;
            $array_arg_atomic_type = null;
        }

        if ($array_arg_type?->is_list) {
            return [$array_arg_atomic_type, $array_arg_type, 3, Type::getInt()];
        }

        return [
            null,
            $array_arg_type,
            2,
            Type::combineUnionTypes($array_arg_type->key ?? Type::getArrayKey(), Type::getInt()),
        ];
    }

    /**
     * The list array_map(null, ...) makes of arrays whose elements aren't all known: an element of an array may be
     * null in a row, as another array may be longer
     *
     * @param non-empty-list<Union> $array_types
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getZippedListType(array $array_types, Codebase $codebase): Union
    {
        $null = Type::getNull();
        $columns = [];
        $non_empty = false;

        foreach ($array_types as $array_type) {
            $value_type = null;
            $array_non_empty = true;

            foreach ($array_type->getAtomicTypes() as $atomic) {
                foreach ($atomic instanceof TTemplateParam ? $atomic->as->getAtomicTypes() : [$atomic] as $part) {
                    $array = ArrayType::infer($part);

                    if ($array === null) {
                        return Type::getArray();
                    }

                    $value_type = Type::combineUnionTypes($array->value, $value_type, $codebase);
                    $array_non_empty = $array_non_empty
                        && ($part instanceof TNonEmptyArray
                            || ($part instanceof TKeyedArray && $part->isNonEmpty()));
                }
            }

            $columns []= Type::combineUnionTypes($value_type->setPossiblyUndefined(false), $null, $codebase);
            $non_empty = $non_empty || $array_non_empty;
        }

        $row_type = new Union([TKeyedArray::make($columns, null, null, true)]);

        return $non_empty ? Type::getNonEmptyList($row_type) : Type::getList($row_type);
    }

    /**
     * The array holds what the callback returns as its elements, so a fetch of an element gets the whole of what the
     * callback returned, keys included, and what takes the whole array (implode(), ...) takes its taints
     *
     * @return array<string, DataFlowNode>
     */
    private static function getElementNodes(
        StatementsAnalyzer $statements_analyzer,
        FunctionReturnTypeProviderEvent $event,
        Union $mapping_return_type,
    ): array {
        $graph = $statements_analyzer->getDataFlowGraphWithSuppressed();

        if ($graph === null || $mapping_return_type->parent_nodes === []) {
            return [];
        }

        $element_node = DataFlowNode::getForAssignment(
            'array_map elements',
            new CodeLocation($statements_analyzer, $event->getStmt()),
        );

        $graph->addNode($element_node);

        $element_marker = self::getElementMarker($statements_analyzer, $event->getContext(), $event->getCallArgs());
        $taint_graph = $graph instanceof CombinedFlowGraph ? $graph->taint_flow_graph : $graph;

        foreach ($mapping_return_type->parent_nodes as $parent_node) {
            if ($element_marker !== null && $taint_graph instanceof TaintFlowGraph) {
                // what the closure returns for an element, under the key of the element
                $taint_graph->addPath($parent_node, $element_node, 'arrayvalue-assignment@' . $element_marker);

                if ($graph instanceof CombinedFlowGraph) {
                    $graph->variable_use_graph->addPath($parent_node, $element_node, 'arrayvalue-assignment');
                }
            } else {
                $graph->addPath($parent_node, $element_node, 'arrayvalue-assignment');
            }
        }

        return [$element_node->id => $element_node];
    }

    /**
     * What the functions and methods that closures of them (`f(...)`) and names in variables call return, given the
     * elements of the arrays: a closure or a name written in the call takes them in its own analysis
     *
     * @return array<string, DataFlowNode>
     */
    private static function getCallableReturnNodes(
        StatementsAnalyzer $statements_analyzer,
        FunctionReturnTypeProviderEvent $event,
        Union $callable_type,
    ): array {
        $call_args = $event->getCallArgs();
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph === null
            || !isset($call_args[0])
            || $call_args[0]->value instanceof PhpParser\Node\Expr\Closure
            || $call_args[0]->value instanceof PhpParser\Node\Expr\ArrowFunction
        ) {
            return [];
        }

        $return_nodes = [];
        $callables = [];
        foreach ($callable_type->getAtomicTypes() as $atomic_type) {
            $builtin_id = match (true) {
                $atomic_type instanceof TClosure => $atomic_type->callable_id,
                $atomic_type instanceof TLiteralString => strtolower(ltrim($atomic_type->value, '\\')),
                default => null,
            };

            if ($builtin_id === null || !InternalCallMapHandler::inCallMap($builtin_id)) {
                $callables[] = $atomic_type;

                continue;
            }

            // the issues of the call are those of the closure and of its type
            IssueBuffer::startRecording();
            $return_nodes += self::getReturnTypeFromMappingIds(
                $statements_analyzer,
                [$builtin_id],
                clone $event->getContext(),
                $call_args[0],
                array_slice($call_args, 1),
            )->parent_nodes;
            IssueBuffer::clearRecordingLevel();
            IssueBuffer::stopRecording();
        }

        if ($callables === []) {
            return $return_nodes;
        }

        $location = new CodeLocation($statements_analyzer, $event->getStmt());
        $elements_node = DataFlowNode::getForAssignment('array_map arguments', $location);
        $graph->addNode($elements_node);

        foreach (array_slice($call_args, 1) as $call_arg) {
            foreach ($statements_analyzer->node_data->getType($call_arg->value)->parent_nodes ?? [] as $parent_node) {
                $graph->addPath($parent_node, $elements_node, 'arrayvalue-fetch');
            }
        }

        return $return_nodes + FunctionCallReturnTypeFetcher::taintCallablesGiven(
            $statements_analyzer,
            $graph,
            'array_map',
            new Union($callables),
            $elements_node,
            $location,
        );
    }

    /**
     * Given one array, the array it returns keeps its keys: their taints, without those of its values
     *
     * @return array<string, DataFlowNode>
     */
    private static function getKeyNodes(
        StatementsAnalyzer $statements_analyzer,
        FunctionReturnTypeProviderEvent $event,
        ?Union $key_type,
    ): array {
        $array_args = array_slice($event->getCallArgs(), 1);
        // the arguments that may give the only array: an unpacked one may hold none or one
        $required_args = array_filter($array_args, static fn(PhpParser\Node\Arg $arg): bool => !$arg->unpack);
        if (count($required_args) === 1) {
            $array_args = $required_args;
        } elseif ($required_args !== []) {
            return [];
        }

        $graph = $statements_analyzer->getDataFlowGraphWithSuppressed();
        if ($graph === null) {
            return [];
        }

        $location = new CodeLocation($statements_analyzer, $event->getStmt());
        $fetched_keys_node = DataFlowNode::getForAssignment('array_map keys', $location);
        $array_node = DataFlowNode::getForAssignment('array_map unpacked array', $location);
        $has_keys = false;

        foreach ($array_args as $array_arg) {
            $array_type = $statements_analyzer->node_data->getType($array_arg->value);
            if ($array_type === null || $array_type->parent_nodes === []) {
                continue;
            }

            $has_keys = true;
            $graph->addNode($fetched_keys_node);

            if ($array_arg->unpack) {
                // the arrays are the elements of the unpacked one, whose keys name parameters
                $graph->addNode($array_node);

                foreach ($array_type->parent_nodes as $parent_node) {
                    $graph->addPath($parent_node, $array_node, 'arrayvalue-fetch');
                }

                $graph->addPath($array_node, $fetched_keys_node, 'arraykey-fetch');

                continue;
            }

            // what the keys cannot hold, given their type
            $removed_taints = $key_type === null || $array_type->containsFromTypeVariable()
                ? 0
                : $key_type->getTaintsToRemove($statements_analyzer->getCodebase()->getInputTaints());

            foreach ($array_type->parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $fetched_keys_node, 'arraykey-fetch', 0, $removed_taints);
            }
        }

        if (!$has_keys) {
            return [];
        }

        $keys_node = DataFlowNode::getForAssignment('array_map elements by key', $location);
        $graph->addNode($keys_node);
        $graph->addPath($fetched_keys_node, $keys_node, 'arraykey-assignment');

        return [$keys_node->id => $keys_node];
    }

    /**
     * The marker (see ForeachAnalyzer::getForeachMarker()) of the iteration of the array_map() call with arguments
     * $args over the elements of its array, if the array it returns keeps their keys (it is given one array) and
     * its callback is a closure, whose body the marker bounds: the closure takes each element with its key (see
     * ArgumentsAnalyzer::taintClosureParamWithArrayElements()) and what it returns for it goes back under that key
     * (see getElementNodes()). A closure with something another call of it sees may return what it took for
     * another element: it has no marker. That is a by-reference use, a static or global variable, `$this`, and any
     * captured value that isn't plainly a value (an object, or what may hold one): the closure may keep what it took
     * in it (`$acc[] = $value`) and return it for the next element.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     */
    public static function getElementMarker(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $args,
    ): ?string {
        if (count($args) !== 2
            || !isset($args[0], $args[1])
            || $args[0]->unpack
            || $args[1]->unpack
            || $args[0]->name !== null
            || $args[1]->name !== null
            || $statements_analyzer->getTaintFlowGraphWithSuppressed() === null
        ) {
            return null;
        }

        $callback = $args[0]->value;
        $array = $args[1]->value;

        if (!$callback instanceof PhpParser\Node\Expr\ArrowFunction
            && (!$callback instanceof PhpParser\Node\Expr\Closure
                || array_filter($callback->uses, static fn(PhpParser\Node\ClosureUse $use): bool => $use->byRef))
        ) {
            return null;
        }

        // the variables of a call of the closure are its own, unless static or global, and so are the values it
        // captured, unless they are objects (or may hold some), which every call sees, as `$this` and $GLOBALS
        if ((new NodeFinder())->findFirst(
            $callback,
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Stmt\Static_
                || $node instanceof PhpParser\Node\Stmt\Global_
                || ($node instanceof PhpParser\Node\Expr\Variable
                    && ($node->name === 'this' || $node->name === 'GLOBALS' || !is_string($node->name))),
        ) !== null) {
            return null;
        }

        foreach (self::getCapturedVarIds($callback) as $var_id) {
            $captured_type = $context->vars_in_scope[$var_id] ?? null;

            if ($captured_type !== null && !self::isPlainValue($captured_type)) {
                return null;
            }
        }

        $array_type = $statements_analyzer->node_data->getType($array);

        if ($array_type === null || !ArrayAssignmentAnalyzer::hasElementsOfItsOwn($array_type)) {
            return null;
        }

        $source = $statements_analyzer->getSource();
        $function_location = $source instanceof FunctionLikeAnalyzer
            ? $source->getFunctionLikeStorage($statements_analyzer)->stmt_location
            : null;

        return implode(':', [
            $function_location->raw_file_start ?? $callback->getStartFilePos(),
            $function_location->raw_file_end ?? $array->getEndFilePos(),
            $callback->getStartFilePos(),
            $array->getEndFilePos(),
            // no variable of the body of a loop: one of a call of the closure isn't seen by the next one
            $array->getEndFilePos() + 1,
            $statements_analyzer->getFilePath(),
        ]);
    }

    /**
     * The variables of the enclosing scope closure $callback captures: those it uses, and for an arrow function
     * those of its body that aren't its parameters (the others aren't in the enclosing scope)
     *
     * @return list<string>
     */
    private static function getCapturedVarIds(
        PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction $callback,
    ): array {
        if ($callback instanceof PhpParser\Node\Expr\Closure) {
            $var_ids = [];

            foreach ($callback->uses as $use) {
                if (is_string($use->var->name)) {
                    $var_ids[] = '$' . $use->var->name;
                }
            }

            return $var_ids;
        }

        $param_ids = [];

        foreach ($callback->params as $param) {
            if ($param->var instanceof PhpParser\Node\Expr\Variable && is_string($param->var->name)) {
                $param_ids['$' . $param->var->name] = true;
            }
        }

        $var_ids = [];

        foreach ((new NodeFinder())->findInstanceOf($callback->expr, PhpParser\Node\Expr\Variable::class) as $var) {
            if (is_string($var->name) && !isset($param_ids['$' . $var->name])) {
                $var_ids[] = '$' . $var->name;
            }
        }

        return $var_ids;
    }

    /**
     * Whether a value of type $type is plainly a value, which a closure can't keep anything in for another call of
     * it: scalars, and arrays of them
     *
     * @psalm-pure
     */
    private static function isPlainValue(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof Scalar || $atomic_type instanceof TNull) {
                continue;
            }

            if ($atomic_type instanceof TArray) {
                if (!self::isPlainValue($atomic_type->type_params[1])) {
                    return false;
                }

                continue;
            }

            if ($atomic_type instanceof TKeyedArray) {
                foreach ($atomic_type->properties as $property_type) {
                    if (!self::isPlainValue($property_type)) {
                        return false;
                    }
                }

                if ($atomic_type->fallback_params !== null && !self::isPlainValue($atomic_type->fallback_params[1])) {
                    return false;
                }

                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * @param array<string, array<array<int, Assertion>>>|null $assertions
     */
    private static function executeFakeCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $fake_call,
        Context $context,
        ?array &$assertions = null,
    ): ?Union {
        $suppressed_issues = $statements_analyzer->getSuppressedIssues();

        if (!isset($suppressed_issues['PossiblyInvalidMethodCall'])) {
            $statements_analyzer->addSuppressedIssues(['PossiblyInvalidMethodCall']);
        }

        if (!isset($suppressed_issues['MixedArrayOffset'])) {
            $statements_analyzer->addSuppressedIssues(['MixedArrayOffset']);
        }

        $was_inside_call = $context->inside_call;

        $context->inside_call = true;

        // the user's code was counted already
        $codebase = $statements_analyzer->getCodebase();
        $analyzer = $codebase->analyzer;
        $file_path = $statements_analyzer->getFilePath();
        $original_mixed_counts = $analyzer->getMixedCountsForFile($file_path);

        if ($fake_call instanceof PhpParser\Node\Expr\StaticCall) {
            StaticCallAnalyzer::analyze(
                $statements_analyzer,
                $fake_call,
                $context,
            );
        } elseif ($fake_call instanceof PhpParser\Node\Expr\MethodCall) {
            MethodCallAnalyzer::analyze(
                $statements_analyzer,
                $fake_call,
                $context,
            );
        } elseif ($fake_call instanceof PhpParser\Node\Expr\FuncCall) {
            FunctionCallAnalyzer::analyze(
                $statements_analyzer,
                $fake_call,
                $context,
            );
        } else {
            throw new UnexpectedValueException('UnrecognizedCall');
        }

        $analyzer->setMixedCountsForFile($file_path, $original_mixed_counts);

        if ($assertions !== null) {
            $anded_assertions = AssertionFinder::scrapeAssertions(
                $fake_call,
                null,
                $statements_analyzer,
                $codebase,
            );

            $assertions = $anded_assertions[0] ?? [];
        }

        $context->inside_call = $was_inside_call;

        if (!isset($suppressed_issues['PossiblyInvalidMethodCall'])) {
            $statements_analyzer->removeSuppressedIssues(['PossiblyInvalidMethodCall']);
        }

        if (!isset($suppressed_issues['MixedArrayOffset'])) {
            $statements_analyzer->removeSuppressedIssues(['MixedArrayOffset']);
        }

        $return_type = $statements_analyzer->node_data->getType($fake_call) ?? null;

        return $return_type;
    }

    /**
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getMappedArrayType(
        ?Atomic $array_arg_atomic_type,
        int $call_arg_count,
        Union $generic_key_type,
        Union $mapping_return_type,
        Codebase $codebase,
    ): Union {
        if ($array_arg_atomic_type instanceof TKeyedArray && $call_arg_count === 2) {
            // the keys are kept, so each shape keeps its own, and the empty array stays empty
            return TypeCombiner::combine(array_map(
                static fn(TKeyedArray|TArray $shape): Atomic => $shape instanceof TArray
                    ? $shape
                    : TKeyedArray::make(
                        array_map(
                            static fn(Union $in): Union => $mapping_return_type->setPossiblyUndefined(
                                $in->possibly_undefined,
                            ),
                            $shape->properties,
                        ),
                        null,
                        $shape->fallback_params === null
                            ? null
                            : [$shape->fallback_params[0], $mapping_return_type],
                        $shape->is_list,
                    ),
                $array_arg_atomic_type->getDisjointMembers(),
            ), $codebase);
        }

        if (($array_arg_atomic_type instanceof TKeyedArray && $array_arg_atomic_type->is_list)
            || $call_arg_count !== 2
        ) {
            if ($array_arg_atomic_type instanceof TKeyedArray && $array_arg_atomic_type->isNonEmpty()) {
                return Type::getNonEmptyList(
                    $mapping_return_type,
                );
            }

            return Type::getList(
                $mapping_return_type,
            );
        }

        if ($array_arg_atomic_type instanceof TNonEmptyArray) {
            return new Union([
                new TNonEmptyArray([
                    $generic_key_type,
                    $mapping_return_type,
                ]),
            ]);
        }

        return new Union([
            new TArray([
                $generic_key_type,
                $mapping_return_type,
            ]),
        ]);
    }

    /**
     * @param non-empty-array<int, string> $mapping_function_ids
     * @param list<PhpParser\Node\Arg> $array_args
     * @param int|null $fake_var_discriminator Set the fake variable id to a known value with the discriminator
     *                                         as a substring, and don't clear it from the context.
     * @param array<string, array<array<int, Assertion>>>|null $assertions Set to what holds when any of the functions
     *                                                                     returns true.
     */
    public static function getReturnTypeFromMappingIds(
        StatementsAnalyzer $statements_source,
        array $mapping_function_ids,
        Context $context,
        PhpParser\Node\Arg $function_call_arg,
        array $array_args,
        ?array &$assertions = null,
        ?int $fake_var_discriminator = null,
    ): Union {
        $mapping_return_type = null;

        $codebase = $statements_source->getCodebase();

        $clean_context = false;
        $previous_assertions = null;

        foreach ($mapping_function_ids as $mapping_function_id) {
            $mapping_function_id_parts = explode('&', $mapping_function_id);

            // the methods of an intersection (`$Foo::m&Bar::m`) are all called on the same object
            if (str_starts_with($mapping_function_id, '$')) {
                $mapping_function_id_parts = array_map(
                    static fn(string $part): string => str_starts_with($part, '$') ? $part : '$' . $part,
                    $mapping_function_id_parts,
                );
            }

            if ($fake_var_discriminator === null) {
                // Derive the discriminator deterministically from the call's position instead of mt_rand(),
                // so the synthetic variable names (and therefore the taint-graph node ids built from them)
                // are identical across runs and threads. A random value here made the taint graph — and thus
                // the set of reported taint issues — non-deterministic, especially once analysis is reused
                // from cache or split across worker processes.
                $fake_var_discriminator = $function_call_arg->getStartFilePos();
                $clean_context = true;
            }

            // what a function asserts on its argument doesn't hold when another one is called instead
            self::cleanContext($context, $fake_var_discriminator, 'offset_var__');

            foreach ($mapping_function_id_parts as $mapping_function_id_part) {
                $fake_args = [];

                foreach ($array_args as $array_arg) {
                    $fake_args[] = new VirtualArg(
                        new VirtualArrayDimFetch(
                            $array_arg->value,
                            new VirtualVariable(
                                "__fake_{$fake_var_discriminator}_offset_var__",
                                $array_arg->value->getAttributes(),
                            ),
                            $array_arg->value->getAttributes(),
                        ),
                        false,
                        false,
                        $array_arg->getAttributes(),
                    );
                }

                $attributes = $function_call_arg->getAttributes();
                if (str_contains($mapping_function_id_part, '::')) {
                    $is_instance = $mapping_function_id_part[0] === '$';
                    $parts = explode('::', $mapping_function_id_part);
                    assert(isset($parts[1]));
                    [$class, $method] = $parts;
                    $identifier = new VirtualIdentifier($method, $attributes);

                    if ($is_instance) {
                        $class = substr($class, 1);
                        $receiver = self::getMappedReceiverType($statements_source, $function_call_arg->value, $class);
                        $call = new VirtualMethodCall(
                            new VirtualPipeValue($receiver ?? new Union([new TNamedObject($class)]), $attributes),
                            $identifier,
                            $fake_args,
                            $attributes,
                        );
                    } else {
                        $call = new VirtualStaticCall(
                            new VirtualFullyQualified($class, $attributes),
                            $identifier,
                            $fake_args,
                            $attributes,
                        );
                    }
                } else {
                    $call = new VirtualFuncCall(
                        new VirtualFullyQualified($mapping_function_id_part, $attributes),
                        $fake_args,
                        $attributes,
                    );
                }

                $context->vars_in_scope["\$__fake_{$fake_var_discriminator}_offset_var__"] = Type::getMixed();
                $function_id_return_type = self::executeFakeCall($statements_source, $call, $context, $assertions)
                    ?? Type::getMixed();
            }

            if ($clean_context) {
                self::cleanContext($context, $fake_var_discriminator);
            }

            if ($assertions !== null) {
                if ($previous_assertions !== null) {
                    $assertions = self::combineOredAssertions($previous_assertions, $assertions);
                }

                $previous_assertions = $assertions;
            }

            $mapping_return_type = Type::combineUnionTypes(
                $function_id_return_type,
                $mapping_return_type,
                $codebase,
            );
        }

        return $mapping_return_type;
    }

    /**
     * @param array<string, array<array<int, Assertion>>> $left
     * @param array<string, array<array<int, Assertion>>> $right
     * @return array<string, list<list<Assertion>>>
     * @psalm-pure
     */
    private static function combineOredAssertions(array $left, array $right): array
    {
        $combined = [];

        foreach ($left as $var_id => $left_clauses) {
            $clauses = Algebra::combineOredClauses(
                self::getClauses($var_id, $left_clauses),
                self::getClauses($var_id, $right[$var_id] ?? []),
                0,
            );

            foreach ($clauses as $clause) {
                if (isset($clause->possibilities[$var_id])) {
                    $combined[$var_id][] = array_values($clause->possibilities[$var_id]);
                }
            }
        }

        return $combined;
    }

    /**
     * @param array<array<int, Assertion>> $assertions
     * @return list<Clause>
     * @psalm-pure
     */
    private static function getClauses(string $var_id, array $assertions): array
    {
        $clauses = [];

        foreach ($assertions as $ored_assertions) {
            $possibilities = [];

            foreach ($ored_assertions as $assertion) {
                $possibilities[(string) $assertion] = $assertion;
            }

            if ($possibilities !== []) {
                $clauses[] = new Clause([$var_id => $possibilities], 0, 0);
            }
        }

        return $clauses;
    }

    /**
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getMappedReceiverType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $callback,
        string $receiver_class,
    ): ?Union {
        if ($callback instanceof PhpParser\Node\Expr\MethodCall && $callback->isFirstClassCallable()) {
            $receiver_type = $statements_analyzer->node_data->getType($callback->var);
        } else {
            $receiver_type = null;
            $callable_type = $statements_analyzer->node_data->getType($callback);
            foreach ($callable_type?->getAtomicTypes() ?? [] as $atomic_type) {
                if ($atomic_type instanceof TKeyedArray
                    && count($atomic_type->properties) === 2
                    && isset($atomic_type->properties[0])
                ) {
                    $receiver_type = Type::combineUnionTypes($receiver_type, $atomic_type->properties[0]);
                }
            }
        }

        if ($receiver_type === null) {
            return null;
        }

        $receiver_types = array_filter(
            $receiver_type->getAtomicTypes(),
            static fn(Atomic $type): bool => $type instanceof TNamedObject
                && ($type->value === $receiver_class
                    || in_array(
                        $receiver_class,
                        CallableTypeComparator::getIntersectionClassNames($type->extra_types),
                        true,
                    )),
        );

        return $receiver_types === [] ? $receiver_type : $receiver_type->setTypes($receiver_types);
    }

    public static function cleanContext(
        Context $context,
        int $fake_var_discriminator,
        string $fake_var_suffix = '',
    ): void {
        foreach ($context->vars_in_scope as $var_in_scope => $_) {
            if (str_contains($var_in_scope, "__fake_{$fake_var_discriminator}_{$fake_var_suffix}")) {
                unset($context->vars_in_scope[$var_in_scope]);
            }
        }
    }
}
