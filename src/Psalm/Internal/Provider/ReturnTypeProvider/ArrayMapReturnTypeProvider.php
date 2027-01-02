<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\Call\MethodCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\RekeyedArrayTaints;
use Psalm\Internal\Analyzer\Statements\Expression\Call\StaticCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\GlobalStateAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\AtomicKind;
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
use Psalm\Storage\Assertion\IsType;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Union;

use function array_all;
use function array_diff;
use function array_fill;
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
use function preg_match;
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
     * The array arguments whose items are checked in a generated variable, by file and by the offset the variable is
     * named after: issue messages show the code of the argument instead
     *
     * @var array<string, array<int, PhpParser\Node\Expr>>
     */
    private static array $arrays = [];

    public static function recordArray(string $file_path, int $fake_var_discriminator, PhpParser\Node\Expr $array): void
    {
        self::$arrays[$file_path][$fake_var_discriminator] = $array;
    }

    /**
     * Forgets the arrays of the files analysed so far, whose statements are not kept
     */
    public static function clearArrays(): void
    {
        self::$arrays = [];
    }

    /**
     * The id of a variable as issue messages show it: the generated one of the items given to a callback is shown as
     * an item of the array argument
     */
    public static function getDisplayName(string $var_id, string $file_path): string
    {
        if (!str_contains($var_id, '$__fake_') || !preg_match(
            '/^(?:\$__fake_(?<array>\d+)_(?:item_var__|(?:array_var|padded_var_\d+)__\[\$__fake_\d+_offset_var__\])'
                . '|(?<array_id>.+?)\[\$__fake_\d+_offset_var__\])(?<suffix>.*)$/s',
            $var_id,
            $matches,
        )) {
            return $var_id;
        }

        if ($matches['array'] !== '') {
            $array = self::$arrays[$file_path][(int) $matches['array']] ?? null;

            if ($array === null) {
                return $var_id;
            }

            $array_name = ExpressionIdentifier::getNameForMessage(null, $array);
        } else {
            $array_name = $matches['array_id'];
        }

        return ($matches['suffix'] === '' ? '' : $matches['suffix'] . ' of ') . 'an item of ' . $array_name;
    }

    /**
     * The arrays an argument may be, as the callback is only called with the items of an array: null if it is never
     * one, the type itself if it is always one
     */
    public static function getArrays(StatementsAnalyzer $statements_source, Union $type): ?Union
    {
        if ($type->isArray()) {
            return $type;
        }

        $arrays = AssertionReconciler::reconcile(
            new IsType(Type::getArrayAtomic()),
            $type,
            null,
            $statements_source,
            false,
            [],
        );

        return $arrays->isNever() ? null : $arrays->setProperties([
            'parent_nodes' => $type->parent_nodes,
            'possibly_filled_by_include' => $type->possibly_filled_by_include,
        ]);
    }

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

            if ($call_args === []) {
                return Type::getNever();
            }

            return self::getZippedType($statements_source, $event->getStmt(), $call_args);
        }

        $array_arg = $call_args[1] ?? null;

        if (!$array_arg) {
            return Type::getArray();
        }

        $first_array_type = $statements_source->node_data->getType($array_arg->value);

        // the callback is not called without elements
        if ($first_array_type !== null && array_all(
            array_slice($call_args, 1),
            static fn(PhpParser\Node\Arg $arg): bool => !$arg->unpack
                && self::isKnownEmptyArray($statements_source->node_data->getType($arg->value)),
        )) {
            // the result for a single array is appended to at the same key as the array
            return count($call_args) === 2
                ? new Union([$first_array_type->getSingleAtomic()])
                : Type::getEmptyArray();
        }

        [$array_arg_atomic_type, $array_arg_type, $kept_key_type] = self::getArrayArgType(
            $statements_source,
            $array_arg,
            $call_args,
        );
        $mapping_return_type = null;

        if ($function_call_arg && $function_call_type) {
            // an invokable object maps through its __invoke, unless the arguments are yet to bind its return type
            if ($function_call_type->isSingleAtomic()
                && (($callback = $function_call_type->getSingleAtomic()) instanceof TNamedObject
                    || $callback instanceof TCallableObject
                    || $callback instanceof TObjectWithProperties)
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
                $closure_return_type = null;
                $closure_types = [];

                // a union of callbacks maps the elements with any of them
                foreach (ArrayReduceReturnTypeProvider::getCallbacks($function_call_type) as $callback) {
                    if (!$callback instanceof TClosure && !$callback instanceof TCallable) {
                        $callback_ids = CallAnalyzer::getFunctionIdsFromCallable(
                            $statements_source,
                            $function_call_arg->value,
                            new Union([$callback]),
                        );

                        if ($callback_ids !== []) {
                            $callback_return_type = self::getReturnTypeFromMappingIds(
                                $statements_source,
                                $callback_ids,
                                $context,
                                $function_call_arg,
                                array_slice($call_args, 1),
                            );
                            $closure_return_type = Type::combineUnionTypes(
                                $closure_return_type,
                                $callback_return_type->isVoid()
                                    ? Type::getNull()->addParentNodes($callback_return_type->parent_nodes)
                                    : $callback_return_type,
                                $statements_source->getCodebase(),
                            );

                            continue;
                        }
                    }

                    $closure_types[] = $callback;
                    $closure_atomic_type = CallableTypeComparator::getCallableFromAtomic(
                        $statements_source->getCodebase(),
                        $callback,
                        null,
                        $statements_source,
                        $context,
                    ) ?? new TCallable(null, Type::getMixed());

                    // a type computed from the templates of a function (`list<key-of<T>>`) is not known without the
                    // elements, so its closure `f(...)` maps like its name `'f'`: by a call with them
                    $computed_from_templates_id = null;

                    if ($closure_atomic_type instanceof TClosure
                        && $closure_atomic_type->callable_id !== null
                        && !str_contains($closure_atomic_type->callable_id, '::')
                        && $closure_atomic_type->return_type
                        && (new ContainsTemplateExpressionVisitor())->isIn($closure_atomic_type->return_type)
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
                    $callback_return_type = $computed_from_templates_id !== null
                        ? self::getReturnTypeFromMappingIds(
                            $statements_source,
                            [$computed_from_templates_id],
                            $context,
                            $function_call_arg,
                            array_slice($call_args, 1),
                        )
                        : ($closure_atomic_type->return_type ?: Type::getMixed());

                    if ($callback_return_type->isVoid()) {
                        $callback_return_type = Type::getNull()->addParentNodes($callback_return_type->parent_nodes);
                    }

                    $closure_return_type = Type::combineUnionTypes(
                        $closure_return_type,
                        $callback_return_type,
                        $statements_source->getCodebase(),
                    );
                }

                assert($closure_return_type !== null && $closure_types !== [], 'There is at least one callable');

                // the calls of the named callbacks gave their nodes already
                $mapping_return_type = $closure_return_type->addParentNodes(
                    self::getCallableReturnNodes(
                        $statements_source,
                        $event,
                        (new Union($closure_types))->setParentNodes($function_call_type->parent_nodes),
                    ),
                );
            } else {
                $mapping_function_ids = CallAnalyzer::getFunctionIdsFromCallable(
                    $statements_source,
                    $function_call_arg->value,
                    $function_call_type,
                );

                if ($mapping_function_ids !== []) {
                    $mapping_return_type = self::getReturnTypeFromMappingIds(
                        $statements_source,
                        $mapping_function_ids,
                        $context,
                        $function_call_arg,
                        array_slice($call_args, 1),
                    );
                } else {
                    $return_nodes = self::getCallableReturnNodes($statements_source, $event, $function_call_type);

                    if ($return_nodes !== []) {
                        $mapping_return_type = Type::getMixed()->addParentNodes($return_nodes);
                    }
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
                    foreach ($variable_type->getAtomicTypes() as $variable_atomic_type) {
                        if ($variable_atomic_type instanceof TTemplateParam
                            || $variable_atomic_type instanceof TTemplateParamClass
                        ) {
                            $mapping_return_type = self::executeFakeCall(
                                $statements_source,
                                new VirtualStaticCall(
                                    $function_call_arg->value->items[0]->value,
                                    $function_call_arg->value->items[1]->value->value,
                                    [],
                                ),
                                $context,
                            ) ?? $mapping_return_type;

                            break;
                        }
                    }
                }
            }
        }

        // no taint is followed through an unknown callback, not even those of the keys
        $key_nodes = $mapping_return_type === null
            ? []
            : self::getKeyNodes($statements_source, $event, $array_arg_type->key ?? null);
        $mapping_return_type ??= Type::getMixed();

        if ($mapping_return_type->isVoid()) {
            $mapping_return_type = Type::getNull()->addParentNodes($mapping_return_type->parent_nodes);
        }

        return ($kept_key_type === null
            ? self::getMappedListType($statements_source, $call_args, $mapping_return_type)
            : self::getMappedArrayType(
                $array_arg_atomic_type,
                $kept_key_type,
                $mapping_return_type,
                $statements_source->codebase,
            ))
            ->addParentNodes(self::getElementNodes($statements_source, $event, $mapping_return_type))
            ->addParentNodes($key_nodes);
    }

    /**
     * Without a callback, array_map() returns the elements of the arrays, side by side
     *
     * @param non-empty-list<PhpParser\Node\Arg> $call_args
     */
    private static function getZippedType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        array $call_args,
    ): Union {
        $array_nodes = [];
        $call_arg_types = [];

        foreach ($call_args as $call_arg) {
            $call_arg_type = $statements_analyzer->node_data->getType($call_arg->value);

            if (!$call_arg_type || $call_arg->unpack) {
                return Type::getArray()->addParentNodes(
                    RekeyedArrayTaints::getZippedNodes($statements_analyzer, $stmt, $call_args),
                );
            }

            $array_nodes += $call_arg_type->parent_nodes;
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
                && ($call_arg_atomic->is_list || $call_arg_atomic->allShapeKeysAlwaysDefined())
            ) {
                // a shape that is not a list doesn't fix the order of its keys
                $array_arg_types []= $call_arg_atomic->is_list
                    ? array_values($call_arg_atomic->properties)
                    : array_fill(0, count($call_arg_atomic->properties), $call_arg_atomic->getGenericValueType());
            } elseif ($call_arg_type->isSingleAtomic()
                && ($call_arg_atomic = $call_arg_type->getSingleAtomic()) instanceof TArray
                && $call_arg_atomic->isEmptyArray()
            ) {
                $array_arg_types []= [];
            } else {
                return self::getZippedListType($call_arg_types, $statements_analyzer->getCodebase())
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

        if ($zipped_types === []) {
            return Type::getEmptyArray();
        }

        return (new Union([TKeyedArray::make($zipped_types, null, null, true)]))->addParentNodes($array_nodes);
    }

    /**
     * The type of the first array the call is given, and the type of the keys of the array it returns if array_map()
     * keeps them, as it does given one array: null if it returns a list
     *
     * @param list<PhpParser\Node\Arg> $call_args
     * @return array{Atomic|null, ArrayType|null, Union|null}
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
            $unpacked_type = ArrayAnalyzer::getUnpackedType($statements_analyzer->codebase, $array_arg_union_type);
            $arg_types = $unpacked_type->getAtomicTypes();

            // a mixed, an iterable or a callable next to the array may be any array (`$mixed ?? ["a" => 1]`)
            $array_arg_atomic_type = ArrayType::getOnlyArray($unpacked_type);
            $array_arg_type = $array_arg_atomic_type !== null ? ArrayType::infer($array_arg_atomic_type) : null;
        }

        $call_arg_count = count($call_args);
        $unpacked_arg_count = count(array_filter($call_args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack));

        // an unpacked array may hold no array: the callback and two arrays make a list
        if ($unpacked_arg_count === 0 || $call_arg_count - $unpacked_arg_count > 2) {
            return [
                $array_arg_atomic_type,
                $array_arg_type,
                $call_arg_count === 2 ? $array_arg_type->key ?? Type::getArrayKey() : null,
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
            return [$array_arg_atomic_type, $array_arg_type, null];
        }

        return [
            null,
            $array_arg_type,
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
                    $array_non_empty = $array_non_empty && ArrayType::isNonEmpty($part);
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
            $edits_before = IssueBuffer::startDiscardedRecording();
            $return_nodes += self::getReturnTypeFromMappingIds(
                $statements_analyzer,
                [$builtin_id],
                clone $event->getContext(),
                $call_args[0],
                array_slice($call_args, 1),
            )->parent_nodes;
            IssueBuffer::stopDiscardedRecording($edits_before);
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
            (new Union($callables))->setParentNodes($callable_type->parent_nodes),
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

        $location = null;
        $fetched_keys_node = null;
        $array_node = null;

        foreach ($array_args as $array_arg) {
            $array_type = $statements_analyzer->node_data->getType($array_arg->value);
            if ($array_type === null || $array_type->parent_nodes === []) {
                continue;
            }

            $location ??= new CodeLocation($statements_analyzer, $event->getStmt());
            $fetched_keys_node ??= DataFlowNode::getForAssignment('array_map keys', $location);
            $graph->addNode($fetched_keys_node);

            if ($array_arg->unpack) {
                // the arrays are the elements of the unpacked one, whose keys name parameters
                $array_node ??= DataFlowNode::getForAssignment('array_map unpacked array', $location);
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
                : $key_type->getTaintsToRemove($statements_analyzer->codebase->getInputTaints());

            foreach ($array_type->parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $fetched_keys_node, 'arraykey-fetch', 0, $removed_taints);
            }
        }

        if ($location === null || $fetched_keys_node === null) {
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

        $array_type = $statements_analyzer->node_data->getType($array);

        if ($array_type === null || !ArrayAssignmentAnalyzer::hasElementsOfItsOwn($array_type)) {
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

            if ($captured_type !== null && !$captured_type->holdsNoObject()) {
                return null;
            }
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
     * @return array<string, string>
     */
    private static function getCapturedVarIds(
        PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction $callback,
    ): array {
        if ($callback instanceof PhpParser\Node\Expr\Closure) {
            $var_ids = [];

            foreach ($callback->uses as $use) {
                if (is_string($use->var->name)) {
                    $var_ids[$use->var->name] = '$' . $use->var->name;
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
                $var_ids[$var->name] = '$' . $var->name;
            }
        }

        return $var_ids;
    }

    /**
     * @param array<string, array<array<int, Assertion>>>|null $assertions
     */
    private static function executeFakeCall(
        StatementsAnalyzer $statements_analyzer,
        VirtualFuncCall|VirtualMethodCall|VirtualStaticCall $fake_call,
        Context $context,
        ?array &$assertions = null,
    ): ?Union {
        $suppressed_issues = array_diff(
            ['PossiblyInvalidMethodCall', 'MixedArrayOffset'],
            $statements_analyzer->getSuppressedIssues(),
        );
        $statements_analyzer->addSuppressedIssues($suppressed_issues);

        $was_inside_call = $context->inside_call;

        $context->inside_call = true;

        // the user's code was counted already
        $codebase = $statements_analyzer->codebase;
        $analyzer = $codebase->analyzer;
        $file_path = $statements_analyzer->getFilePath();
        $original_mixed_counts = $analyzer->getMixedCountsForFile($file_path);

        if ($fake_call instanceof VirtualStaticCall) {
            StaticCallAnalyzer::analyze(
                $statements_analyzer,
                $fake_call,
                $context,
            );
        } elseif ($fake_call instanceof VirtualMethodCall) {
            MethodCallAnalyzer::analyze(
                $statements_analyzer,
                $fake_call,
                $context,
            );
        } else {
            FunctionCallAnalyzer::analyze(
                $statements_analyzer,
                $fake_call,
                $context,
            );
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

        $statements_analyzer->removeSuppressedIssues($suppressed_issues);

        return $statements_analyzer->node_data->getType($fake_call);
    }

    /**
     * Given several arrays, array_map() returns a list as long as the longest one
     *
     * @param list<PhpParser\Node\Arg> $call_args
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getMappedListType(
        StatementsAnalyzer $statements_analyzer,
        array $call_args,
        Union $mapping_return_type,
    ): Union {
        foreach (array_slice($call_args, 1) as $array_arg) {
            $array_type = $array_arg->unpack ? null : $statements_analyzer->node_data->getType($array_arg->value);

            if ($array_type !== null
                && ($array = ArrayType::getOnlyArray(
                    ArrayAnalyzer::getUnpackedType($statements_analyzer->codebase, $array_type),
                )) !== null
                && ArrayType::isNonEmpty($array)
            ) {
                return Type::getNonEmptyList($mapping_return_type);
            }
        }

        return Type::getList($mapping_return_type);
    }

    /**
     * Given one array, array_map() returns one with its keys
     *
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getMappedArrayType(
        ?Atomic $array_arg_atomic_type,
        Union $key_type,
        Union $mapping_return_type,
        Codebase $codebase,
    ): Union {
        if ($array_arg_atomic_type instanceof TKeyedArray) {
            // each shape keeps its own keys, and the empty array stays empty
            return TypeCombiner::combine(array_map(
                static function (TKeyedArray|TArray $shape) use ($mapping_return_type): Atomic {
                    if ($shape instanceof TArray) {
                        return $shape;
                    }

                    $mapped = TKeyedArray::make(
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
                    );

                    return $mapped instanceof TKeyedArray && $shape->isNonEmpty() ? $mapped->setNonEmpty() : $mapped;
                },
                $array_arg_atomic_type->getDisjointMembers(),
            ), $codebase);
        }

        return new Union([
            $array_arg_atomic_type instanceof TNonEmptyArray
                ? new TNonEmptyArray([$key_type, $mapping_return_type])
                : new TArray([$key_type, $mapping_return_type]),
        ]);
    }

    /**
     * @param non-empty-array<int, string> $mapping_function_ids
     * @param list<PhpParser\Node\Arg> $array_args
     * @param list<array<string, array<array<int, Assertion>>>>|null $assertions Filled with what holds when each
     *                                                                           function returns true, of variables
     *                                                                           the caller removes with cleanContext().
     */
    public static function getReturnTypeFromMappingIds(
        StatementsAnalyzer $statements_source,
        array $mapping_function_ids,
        Context $context,
        PhpParser\Node\Arg $function_call_arg,
        array $array_args,
        ?array &$assertions = null,
    ): Union {
        $mapping_return_type = null;

        // Derived from the call's position, so that the names of the synthetic variables (and the ids of the taint
        // graph nodes built from them) are the same across runs and threads.
        $fake_var_discriminator = $function_call_arg->getStartFilePos();

        // an argument that may be something other than an array is stood in for by a variable holding its arrays
        $array_vars = [];
        $original_array_args = $array_args;

        foreach ($array_args as $i => $array_arg) {
            $array_type = $array_arg->unpack ? null : $statements_source->node_data->getType($array_arg->value);
            $arrays = $array_type ? self::getArrays($statements_source, $array_type) : null;

            if ($arrays === $array_type) {
                continue;
            }

            // the callback is not called on a value that is never an array
            if ($arrays === null) {
                return Type::getMixed();
            }

            $array_var_discriminator = $array_arg->value->getStartFilePos();
            $array_var_name = "__fake_{$array_var_discriminator}_array_var__";
            $array_vars['$' . $array_var_name] = $arrays;
            self::recordArray($statements_source->getFilePath(), $array_var_discriminator, $array_arg->value);

            $array_var = new VirtualVariable($array_var_name, $array_arg->value->getAttributes());
            // createFakeCall() pads an empty array with null
            $statements_source->node_data->setType($array_var, $arrays);
            $array_args[$i] = new VirtualArg($array_var, false, false, $array_arg->getAttributes());
        }

        // the callback is not called without elements
        if (array_all(
            $array_args,
            static fn(PhpParser\Node\Arg $arg): bool => !$arg->unpack
                && self::isKnownEmptyArray($statements_source->node_data->getType($arg->value)),
        )) {
            return Type::getNever();
        }

        $unpadded_array_args = $array_args;

        foreach ($array_args as $i => $array_arg) {
            $array_type = $statements_source->node_data->getType($array_arg->value);

            // createFakeCall() gives the null of an empty array
            if ($array_type === null
                || self::isKnownEmptyArray($array_type)
                || !self::isPadded($statements_source, $array_arg, $unpadded_array_args)
            ) {
                continue;
            }

            $array_var_discriminator = $array_arg->value->getStartFilePos();
            $array_var_name = "__fake_{$array_var_discriminator}_padded_var_{$i}__";
            $array_vars['$' . $array_var_name] = (new Union([new TArray([
                Type::getArrayKey(),
                Type::combineUnionTypes(
                    self::getElementType($array_type, $statements_source->codebase),
                    Type::getNull(),
                ),
            ])]))->setParentNodes($array_type->parent_nodes);
            self::recordArray(
                $statements_source->getFilePath(),
                $array_var_discriminator,
                $original_array_args[$i]->value,
            );
            $array_args[$i] = new VirtualArg(
                new VirtualVariable($array_var_name, $array_arg->value->getAttributes()),
                false,
                false,
                $array_arg->getAttributes(),
            );
        }

        $context->vars_in_scope += $array_vars;

        // PHP evaluates the arrays once, and they are analysed already
        $evaluated_arrays = [];

        foreach ($array_args as $array_arg) {
            // the call may have narrowed the type of a variable
            if (!self::isReadOfVariable($array_arg->value)) {
                $evaluated_arrays[] = $array_arg->value;
            }
        }

        $statements_source->node_data->markEvaluated($evaluated_arrays);

        try {
            foreach ($mapping_function_ids as $mapping_function_id) {
                $mapping_function_id_parts = explode('&', $mapping_function_id);

                // the methods of an intersection (`$Foo::m&Bar::m`) are all called on the same object
                if (str_starts_with($mapping_function_id, '$')) {
                    $mapping_function_id_parts = array_map(
                        static fn(string $part): string => str_starts_with($part, '$') ? $part : '$' . $part,
                        $mapping_function_id_parts,
                    );
                }

                // what a function asserts on its argument doesn't hold when another one is called instead
                self::cleanContext($context, $fake_var_discriminator, 'offset_var__');

                $function_assertions = $assertions === null ? null : [];

                foreach ($mapping_function_id_parts as $mapping_function_id_part) {
                    $call = self::createFakeCall(
                        $statements_source,
                        $context,
                        $mapping_function_id_part,
                        $function_call_arg,
                        $array_args,
                        $fake_var_discriminator,
                    );

                    $function_id_return_type = self::executeFakeCall(
                        $statements_source,
                        $call,
                        $context,
                        $function_assertions,
                    ) ?? Type::getMixed();
                }

                if ($assertions === null) {
                    self::cleanContext($context, $fake_var_discriminator);
                } else {
                    $assertions[] = $function_assertions ?? [];
                }

                $mapping_return_type = Type::combineUnionTypes(
                    $function_id_return_type,
                    $mapping_return_type,
                    $statements_source->codebase,
                );
            }
        } finally {
            $statements_source->node_data->unmarkEvaluated($evaluated_arrays);

            foreach ($array_vars as $array_var_id => $_) {
                unset($context->vars_in_scope[$array_var_id]);
            }
        }

        // The synthetic padding variables share the original arguments' source locations.
        $codebase = $statements_source->codebase;
        if ($codebase->store_node_types && !$context->collect_initializations) {
            foreach ($original_array_args as $i => $array_arg) {
                $array_type = $statements_source->node_data->getType($array_arg->value);
                if ($array_type !== null
                    && !$array_arg->unpack
                    && ($array_args[$i] !== $array_arg || self::isKnownEmptyArray($array_type))
                ) {
                    $codebase->analyzer->addNodeType(
                        $statements_source->getFilePath(),
                        $array_arg->value,
                        $array_type->getId(),
                    );
                }
            }
        }

        return $mapping_return_type;
    }

    /**
     * Whether an expression only reads a variable, a property or an item, so that analysing it again changes nothing
     *
     * @psalm-capabilities read-props
     */
    private static function isReadOfVariable(PhpParser\Node\Expr $expr): bool
    {
        while (($expr instanceof PhpParser\Node\Expr\PropertyFetch && $expr->name instanceof PhpParser\Node\Identifier)
            || ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch
                && ($expr->dim instanceof PhpParser\Node\Scalar\String_
                    || $expr->dim instanceof PhpParser\Node\Scalar\Int_
                    || ($expr->dim !== null && self::isReadOfVariable($expr->dim))))
        ) {
            $expr = $expr->var;
        }

        return ($expr instanceof PhpParser\Node\Expr\Variable && is_string($expr->name))
            || ($expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
                && $expr->class instanceof PhpParser\Node\Name
                && $expr->name instanceof PhpParser\Node\VarLikeIdentifier);
    }

    /**
     * @psalm-pure
     */
    private static function isKnownEmptyArray(?Union $array_type): bool
    {
        return $array_type !== null && $array_type->isEmptyArray() && !$array_type->possibly_filled_by_include;
    }

    /**
     * Whether array_map() gives null for the elements an array lacks: the number of its elements is known, and so is
     * that another of the arrays has or may have more
     *
     * @param array<int, PhpParser\Node\Arg> $array_args
     * @psalm-capabilities read-props
     */
    public static function isPadded(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $array_arg,
        array $array_args,
    ): bool {
        [$min_count, $max_count] = self::getCountRange($statements_analyzer, $array_arg);

        if ($max_count === null) {
            return false;
        }

        foreach ($array_args as $other_arg) {
            [$other_min_count, $other_max_count] = self::getCountRange($statements_analyzer, $other_arg);

            // optional keys may be set in both arrays or in none (`array_map($f, array_keys($shape), $shape)`), so
            // only the bounds of the same kind are compared
            if ($other_max_count === null
                ? $other_min_count > $max_count
                : $other_min_count > $min_count || $other_max_count > $max_count
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{int, int|null} the least and the most elements the array has, null if there is no known limit
     * @psalm-capabilities read-props
     */
    private static function getCountRange(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Arg $array_arg): array
    {
        $array_type = $array_arg->unpack ? null : $statements_analyzer->node_data->getType($array_arg->value);

        if (self::isKnownEmptyArray($array_type)) {
            return [0, 0];
        }

        $array = $array_type?->isSingleAtomic() ? $array_type->getSingleAtomic() : null;

        return match (true) {
            $array instanceof TKeyedArray => [$array->getMinCount(), $array->getMaxCount()],
            $array instanceof TNonEmptyArray => [$array->count ?? $array->min_count ?? 1, $array->count],
            default => [0, null],
        };
    }

    /**
     * The call array_map() makes of a function or method with an element of each array
     *
     * @param list<PhpParser\Node\Arg> $array_args
     */
    private static function createFakeCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $function_id,
        PhpParser\Node\Arg $function_call_arg,
        array $array_args,
        int $fake_var_discriminator,
    ): VirtualFuncCall|VirtualMethodCall|VirtualStaticCall {
        $offset_var_name = "__fake_{$fake_var_discriminator}_offset_var__";
        $context->vars_in_scope['$' . $offset_var_name] = Type::getMixed();
        $fake_args = [];

        foreach ($array_args as $i => $array_arg) {
            $attributes = $array_arg->value->getAttributes();

            if ($array_arg->unpack) {
                $value = new VirtualPipeValue(
                    self::getElementsOfUnpackedArrays($statements_analyzer, $array_arg),
                    $attributes,
                );
            } elseif (self::isKnownEmptyArray($statements_analyzer->node_data->getType($array_arg->value))) {
                // PHP pads the shorter arrays with null
                $null_var_name = "__fake_{$fake_var_discriminator}_null_var_{$i}__";
                $context->vars_in_scope['$' . $null_var_name] = Type::getNull();
                $value = new VirtualVariable($null_var_name, $attributes);
            } else {
                $value = new VirtualArrayDimFetch(
                    $array_arg->value,
                    new VirtualVariable($offset_var_name, $attributes),
                    $attributes,
                );
            }

            $fake_args[] = new VirtualArg(
                $value,
                false,
                $array_arg->unpack,
                $array_arg->getAttributes(),
            );
        }

        $attributes = $function_call_arg->getAttributes();

        if (!str_contains($function_id, '::')) {
            return new VirtualFuncCall(new VirtualFullyQualified($function_id, $attributes), $fake_args, $attributes);
        }

        [$class, $method] = explode('::', $function_id);
        $identifier = new VirtualIdentifier($method, $attributes);

        if (!str_starts_with($class, '$')) {
            return new VirtualStaticCall(
                new VirtualFullyQualified($class, $attributes),
                $identifier,
                $fake_args,
                $attributes,
            );
        }

        $class = substr($class, 1);
        $receiver = self::getMappedReceiverType($statements_analyzer, $function_call_arg->value, $class);

        return new VirtualMethodCall(
            new VirtualPipeValue($receiver ?? new Union([new TNamedObject($class)]), $attributes),
            $identifier,
            $fake_args,
            $attributes,
        );
    }

    /**
     * The array of the elements that array_map() takes together from the arrays an unpacked argument holds, to unpack
     * in the call of the callback
     */
    private static function getElementsOfUnpackedArrays(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $unpacked_arg,
    ): Union {
        $codebase = $statements_analyzer->codebase;
        $unpacked_type = $statements_analyzer->node_data->getType($unpacked_arg->value);
        $array_types = ArgumentsAnalyzer::getUnpackedValues($codebase, $unpacked_type);

        if ($array_types !== null && $array_types !== []) {
            $elements_type = new Union([TKeyedArray::make(
                array_map(
                    static fn(Union $array_type): Union => self::getElementType($array_type, $codebase)
                        ->setPossiblyUndefined($array_type->possibly_undefined),
                    $array_types,
                ),
                null,
                null,
                true,
            )]);
        } else {
            $elements_type = Type::getList(self::getElementType(
                $unpacked_type === null ? Type::getMixed() : self::getElementType($unpacked_type, $codebase),
                $codebase,
            ));
        }

        return GlobalStateAnalyzer::propagateToItem($elements_type, $unpacked_type)->addParentNodes(
            RekeyedArrayTaints::getArgumentNodesOfUnpacked($statements_analyzer, $unpacked_arg),
        );
    }

    /**
     * The type of the elements of an array or iterator, mixed if it may be something else that can be one
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function getElementType(Union $iterable_type, Codebase $codebase): Union
    {
        $element_type = null;

        foreach (ArrayAnalyzer::getUnpackedType($codebase, $iterable_type)->getAtomicTypes() as $atomic_type) {
            if ($atomic_type->isIterable($codebase)) {
                $element_type = Type::combineUnionTypes(
                    $element_type,
                    ArrayType::infer($atomic_type)->value
                        ?? $codebase->getKeyValueParamsForTraversableObject($atomic_type)[1],
                    $codebase,
                );
            } elseif (!AtomicKind::isNeverArray($atomic_type)) {
                return Type::getMixed();
            }
        }

        return $element_type ?? Type::getMixed();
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
