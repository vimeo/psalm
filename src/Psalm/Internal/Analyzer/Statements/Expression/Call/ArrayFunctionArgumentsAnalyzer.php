<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use AssertionError;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\MismatchReasonPrinter;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\TypeMismatchReporter;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayMapReturnTypeProvider;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\AtomicKind;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\ClassStringMapBoundReplacer;
use Psalm\Internal\TypeVisitor\ContainsStaticVisitor;
use Psalm\Issue\ArgumentTypeCoercion;
use Psalm\Issue\CallableByReferenceMismatch;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\InvalidScalarArgument;
use Psalm\Issue\MixedArgumentTypeCoercion;
use Psalm\Issue\PossiblyInvalidArgument;
use Psalm\Issue\TooFewArguments;
use Psalm\Issue\TooManyArguments;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualArrayDimFetch;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_fill;
use function array_filter;
use function array_find;
use function array_map;
use function array_merge;
use function array_pop;
use function array_shift;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function min;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function substr;

use const PHP_INT_MAX;

/**
 * @internal
 */
final class ArrayFunctionArgumentsAnalyzer
{
    public static function getArrayWalkOutType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Union $array_type,
        Union $callback_type,
        bool $recursive,
    ): ?Union {
        if (!$array_type->isArray()) {
            return null;
        }

        $codebase = $statements_analyzer->codebase;
        $out_type = null;

        foreach ($callback_type->getAtomicTypes() as $callback_atomic) {
            $callable = self::getArrayWalkCallable($statements_analyzer, $context, $callback_atomic);

            // Any alternative that cannot be analysed makes the whole result unknown: skipping it
            // would claim a narrower type than the callback can leave behind. Returning null makes
            // the caller keep the default by-reference output type.
            if ($callable === null || $callable->params === null) {
                return null;
            }

            $value_param = $callable->params[0] ?? null;
            $walked_type = $array_type;

            if ($value_param?->by_ref) {
                $value_out_type = TypeExpander::expandUnion(
                    $codebase,
                    $value_param->out_type ?? $value_param->type ?? Type::getMixed(),
                    null,
                    null,
                    null,
                );
                if ($value_param->is_variadic
                    || $value_out_type->getTemplateTypes()
                    || (new ContainsStaticVisitor(true))->isIn($value_out_type)
                ) {
                    return null;
                }

                $walked_type = self::getArrayWalkType($array_type, $value_out_type, $codebase, $recursive);

                if ($walked_type === null) {
                    return null;
                }
            }

            $out_type = Type::combineUnionTypes($out_type, $walked_type, $codebase);
        }

        return $out_type;
    }

    /**
     * @psalm-external-mutation-free
     */
    private static function getArrayWalkType(
        Union $type,
        Union $value_out_type,
        Codebase $codebase,
        bool $recursive,
        bool $is_value = false,
    ): ?Union {
        // the arrays of a recursive type hold the new values at every depth, which no alias names
        if ($recursive && $type->getRecursiveParts() !== null) {
            return null;
        }

        if ($type->isNever()) {
            return $type;
        }

        if ($is_value && !$recursive) {
            return $value_out_type->setPossiblyUndefined($type->hasFlag(Union::POSSIBLY_UNDEFINED));
        }

        $types = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TArray) {
                $value_type = self::getArrayWalkType(
                    $atomic->type_params[1],
                    $value_out_type,
                    $codebase,
                    $recursive,
                    true,
                );

                if ($value_type === null) {
                    return null;
                }

                $types[] = $atomic->setTypeParams([$atomic->type_params[0], $value_type]);
            } elseif ($atomic instanceof TKeyedArray) {
                $properties = [];

                foreach ($atomic->properties as $key => $property_type) {
                    $property_type = self::getArrayWalkType(
                        $property_type,
                        $value_out_type,
                        $codebase,
                        $recursive,
                        true,
                    );

                    if ($property_type === null) {
                        return null;
                    }

                    $properties[$key] = $property_type;
                }

                $fallback_params = $atomic->fallback_params;

                if ($fallback_params !== null) {
                    $fallback_value_type = self::getArrayWalkType(
                        $fallback_params[1],
                        $value_out_type,
                        $codebase,
                        $recursive,
                        true,
                    );

                    if ($fallback_value_type === null) {
                        return null;
                    }

                    $fallback_params[1] = $fallback_value_type;
                }

                $types[] = TKeyedArray::make(
                    $properties,
                    $atomic->class_strings,
                    $fallback_params,
                    $atomic->is_list,
                    $atomic->from_docblock,
                );
            } elseif (AtomicKind::isNeverArray($atomic)) {
                $types = [...$types, ...array_values($value_out_type->getAtomicTypes())];
            } else {
                // An unresolved value may contain arrays that the recursive walk would descend into.
                return null;
            }
        }

        return $type->setTypes(array_values(TypeCombiner::combine($types, $codebase)->getAtomicTypes()));
    }

    /**
     * @param   array<int, PhpParser\Node\Arg> $args
     */
    public static function checkArgumentsMatch(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $args,
        string $method_id,
    ): void {
        $is_array_map = $method_id === 'array_map';
        $closure_arg = $args[$is_array_map ? 0 : 1] ?? null;
        $closure_arg_type = $closure_arg ? $statements_analyzer->node_data->getType($closure_arg->value) : null;

        if (!$closure_arg || !$closure_arg_type) {
            return;
        }

        $array_arg_types = [];
        $unpacked_arg_count = 0;

        $array_args = $is_array_map ? array_slice($args, 1) : array_slice($args, 0, 1);

        foreach ($array_args as $arg) {
            // any number of arrays, the values of the unpacked one
            if ($arg->unpack && $is_array_map) {
                $unpacked_arg_count++;
                $array_arg_types[] = null;

                continue;
            }

            $array_arg_type = ($arg_value_type = $statements_analyzer->node_data->getType($arg->value))
                    && $arg_value_type->hasArray()
                ? $arg_value_type->getArray()
                : null;

            if ($array_arg_type instanceof TKeyedArray) {
                $array_arg_type = $array_arg_type->getGenericArrayType();
            } elseif ($array_arg_type instanceof TClassStringMap) {
                // the callback is called with the objects of every class the map may hold
                $array_arg_type = new TArray([
                    ClassStringMapBoundReplacer::getKeyType($array_arg_type),
                    ClassStringMapBoundReplacer::getValueType($array_arg_type),
                ]);
            }

            if ($array_arg_type !== null
                && $is_array_map
                && ArrayMapReturnTypeProvider::isPadded($statements_analyzer, $arg, $array_args)
            ) {
                $array_arg_type = new TArray([
                    $array_arg_type->type_params[0],
                    Type::combineUnionTypes($array_arg_type->type_params[1], Type::getNull()),
                ]);
            }

            $array_arg_types[] = $array_arg_type;
        }

        $min_closure_param_count = count($array_arg_types) - $unpacked_arg_count;
        $max_closure_param_count = match ($method_id) {
            'array_map' => $unpacked_arg_count > 0 ? PHP_INT_MAX : count($array_arg_types),
            'array_filter' => count($args) > 2 ? 2 : 1,
            default => 2,
        };

        $new = [];
        foreach ($closure_arg_type->getAtomicTypes() as $closure_type) {
            // a generic callback alone is called with the elements of one array, else with its templates at their
            // bounds
            if (($closure_type instanceof TClosure || $closure_type instanceof TCallable)
                && $closure_type->templates !== null
            ) {
                $closure_type = ($is_array_map
                    && count($array_arg_types) === 1
                    && $unpacked_arg_count === 0
                    && $closure_arg_type->isSingleAtomic()
                    ? CallableTemplates::instantiate(
                        $statements_analyzer->codebase,
                        $closure_type,
                        [$array_arg_types[0]?->type_params[1]],
                    )
                    : null) ?? CallableTemplates::atBounds($statements_analyzer->codebase, $closure_type);
            }

            $new[] = self::checkClosureType(
                $statements_analyzer,
                $context,
                $method_id,
                $closure_type,
                $closure_arg,
                $min_closure_param_count,
                $max_closure_param_count,
                $array_arg_types,
            );
        }

        $statements_analyzer->node_data->setType(
            $closure_arg->value,
            $closure_arg_type->getBuilder()->setTypes($new)->freeze(),
        );
    }

    /**
     * The type of the values `...` passes to a function from an argument of this type
     */
    public static function getUnpackedValueType(Codebase $codebase, Union $arg_type): Union
    {
        $value_type = null;

        foreach ($arg_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                $atomic_type = $atomic_type->getGenericArrayType();
            }

            $value_type = Type::combineUnionTypes($value_type, match (true) {
                $atomic_type instanceof TArray => $atomic_type->type_params[1],
                $atomic_type instanceof TClassStringMap => ClassStringMapBoundReplacer::getValueType($atomic_type),
                $atomic_type->isIterable($codebase)
                    => $codebase->getKeyValueParamsForTraversableObject($atomic_type)[1],
                default => Type::getMixed(),
            });
        }

        return $value_type;
    }

    /**
     * Returns the list after a value is appended to it, or, when unpacked, any number of values of this type, null when
     * it stays empty
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function appendToList(
        TKeyedArray|TArray|null $list,
        Union $value_type,
        bool $unpack,
    ): TKeyedArray|TArray|null {
        if ($unpack && $value_type->isNever()) {
            return $list;
        }

        $properties = $list instanceof TKeyedArray ? $list->properties : [];
        $fallback_type = $list instanceof TKeyedArray ? $list->fallback_params[1] ?? null : null;

        // the first offset an added value can have: the one after the items the list surely has
        $offset = 0;

        while (isset($properties[$offset]) && !$properties[$offset]->hasFlag(Union::POSSIBLY_UNDEFINED)) {
            $offset++;
        }

        // a single value always fills that offset, unpacked values may be none at all
        if (!$unpack) {
            $previous_type = $properties[$offset] ?? $fallback_type;
            $properties[$offset] = ($previous_type
                ? Type::combineUnionTypes($previous_type, $value_type)
                : $value_type
            )->setPossiblyUndefined(false);
        }

        // it can also land on any later offset
        for ($i = $unpack ? $offset : $offset + 1; isset($properties[$i]); $i++) {
            $properties[$i] = Type::combineUnionTypes($properties[$i], $value_type)->setPossiblyUndefined(true);
        }

        // an optional item before it may be missing, which moves the value one offset further than the known items
        if (!$unpack && $list instanceof TKeyedArray && $offset < count($list->properties)) {
            // an unpacked value may already be at the new offset
            $properties[count($list->properties)] = ($fallback_type
                ? Type::combineUnionTypes($fallback_type, $value_type)
                : $value_type
            )->setPossiblyUndefined(true);
        }

        if ($unpack || $fallback_type) {
            $fallback_type = $fallback_type
                ? Type::combineUnionTypes($fallback_type, $value_type)
                : $value_type;
        }

        if (!$properties) {
            return $fallback_type ? Type::getListAtomic($fallback_type) : null;
        }

        return TKeyedArray::make(
            $properties,
            null,
            $fallback_type ? [Type::getListKey(), $fallback_type] : null,
            true,
        );
    }

    /**
     * Returns the list $list with its items after those of $start, null when both are empty
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function prependToList(
        TKeyedArray|TArray|null $start,
        ?TKeyedArray $list,
    ): TKeyedArray|TArray|null {
        if (!$list || !$start instanceof TKeyedArray) {
            return $list ?? $start;
        }

        // only single values were added before: they move the items by a known offset
        if ($start->isSealed()) {
            return $list->setProperties(array_merge($start->properties, $list->properties));
        }

        $min_count = 0;

        foreach ($list->properties as $property) {
            if ($property->hasFlag(Union::POSSIBLY_UNDEFINED)) {
                break;
            }

            $start = self::appendToList($start, $property, false);
            $min_count++;
        }

        return $list->isSealed() && $min_count === count($list->properties)
            ? $start
            : self::appendToList($start, $list->getGenericValueType(), true);
    }

    /**
     * Returns the array, not a list, after values are added to it with new int keys
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function addValues(
        Atomic $array_type,
        Union $added_type,
        bool $surely_adds,
        bool $renumbers_keys,
        int $max_shaped_array_size,
    ): Union {
        // the key added follows the greatest one, which may be negative
        $key_type = !$renumbers_keys && array_any(
            ArrayType::infer($array_type)?->key->getAtomicTypes() ?? [],
            static fn(Atomic $key): bool => ($key instanceof TLiteralInt && $key->value < 0)
                || ($key instanceof TIntRange && ($key->min_bound === null || $key->min_bound < 0)),
        ) ? Type::getInt() : Type::getListKey();

        $properties = [];

        foreach ($array_type instanceof TKeyedArray ? $array_type->properties : [] as $key => $property) {
            if (is_int($key) && $renumbers_keys) {
                $added_type = Type::combineUnionTypes($added_type, $property->setPossiblyUndefined(false));
            } elseif (is_int($key) && $property->hasFlag(Union::POSSIBLY_UNDEFINED)) {
                $properties[$key] = Type::combineUnionTypes($property, $added_type)->setPossiblyUndefined(true);
            } else {
                $properties[$key] = $property;
            }
        }

        if ($array_type instanceof TKeyedArray && $properties) {
            $shape = TKeyedArray::make(
                $properties,
                $array_type->class_strings,
                [
                    Type::combineUnionTypes($key_type, $array_type->fallback_params[0] ?? null),
                    Type::combineUnionTypes($added_type, $array_type->fallback_params[1] ?? null),
                ],
                false,
                $array_type->from_docblock,
            );

            return new Union([
                $shape instanceof TKeyedArray && ($surely_adds || $array_type->isNonEmpty())
                    ? $shape->setNonEmpty()
                    : $shape,
            ]);
        }

        $type = Type::combineUnionTypes(
            new Union([$array_type]),
            new Union([
                $surely_adds
                    ? new TNonEmptyArray([$key_type, $added_type])
                    : new TArray([$key_type, $added_type]),
            ]),
            null,
            true,
        );

        return $renumbers_keys
            ? $type->setTypes(array_map(
                static fn(Atomic $atomic): Atomic => self::renumberIntKeys($atomic, $max_shaped_array_size),
                $type->getAtomicTypes(),
            ))
            : $type;
    }

    /**
     * Reports the variable holding the array given to array_push() when it may be undefined: unlike `$a[] = 1`,
     * array_push() does not create the array, it throws
     *
     * @return  false|null
     */
    private static function readUndefinedRootVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $array_arg,
        Context $context,
    ): ?bool {
        while ($array_arg instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $array_arg = $array_arg->var;
        }

        if (!$array_arg instanceof PhpParser\Node\Expr\Variable || !is_string($array_arg->name)) {
            return null;
        }

        $var_id = '$' . $array_arg->name;

        // a superglobal is always defined, and the variables that aren't checked may come from elsewhere (extract())
        if (!$context->check_variables || VariableFetchAnalyzer::isSuperGlobal($var_id)) {
            return null;
        }

        $type = $context->vars_in_scope[$var_id] ?? null;

        if ($type && !$type->hasFlag(Union::POSSIBLY_UNDEFINED) && !$type->hasFlag(Union::POSSIBLY_UNDEFINED_FROM_TRY)) {
            return null;
        }

        if (ExpressionAnalyzer::analyze($statements_analyzer, $array_arg, $context) === false) {
            return false;
        }

        if ($type) {
            // the call only returns where the variable is defined
            $context->vars_in_scope[$var_id] = $type->setPossiblyUndefined(false, false);
        }

        return null;
    }

    /**
     * @param   list<PhpParser\Node\Arg>          $args
     * @return  false|null
     */
    public static function handleAddition(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        Context $context,
        string $method_id,
    ): ?bool {
        $array_arg = $args[0]->value;
        $nb_args = count($args);

        if ($method_id === 'array_push'
            && !array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack)
        ) {
            $node_data = $statements_analyzer->node_data;
            $node_data->markWrittenByReference($array_arg);

            if (self::readUndefinedRootVariable($statements_analyzer, $array_arg, $context) === false) {
                return false;
            }

            // the array is read as it is before the call: unlike `$a[] = 1`, array_push() does not create it
            $was_inside_call = $context->inside_call;
            $context->inside_call = true;

            $is_analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $array_arg, $context) !== false;
            $context->inside_call = $was_inside_call;

            if (!$is_analyzed) {
                return false;
            }

            $array_arg_type_before_call = $node_data->getType($array_arg);

            // the keys of an item pushed to are evaluated by the read above
            $evaluated_operands = $array_arg instanceof PhpParser\Node\Expr\ArrayDimFetch
                ? ArrayAssignmentAnalyzer::getOperands($array_arg)
                : [];
            $node_data->markEvaluated($evaluated_operands);

            try {
                for ($i = 1; $i < $nb_args; $i++) {
                    $was_inside_assignment = $context->inside_assignment;

                    $context->inside_assignment = true;

                    if (ExpressionAnalyzer::analyze(
                        $statements_analyzer,
                        $args[$i]->value,
                        $context,
                    ) === false) {
                        $context->inside_assignment = $was_inside_assignment;

                        return false;
                    }

                    $context->inside_assignment = $was_inside_assignment;

                    ArrayAssignmentAnalyzer::analyze(
                        $statements_analyzer,
                        new VirtualArrayDimFetch(
                            $array_arg,
                            null,
                            $args[$i]->value->getAttributes(),
                        ),
                        $context,
                        $args[$i]->value,
                        $statements_analyzer->node_data->getType($args[$i]->value) ?? Type::getMixed(),
                    );
                }
            } finally {
                $node_data->unmarkEvaluated($evaluated_operands);
            }

            ArrayAssignmentAnalyzer::forgetClausesOfWrittenLocation($statements_analyzer, $array_arg, $context);

            // the arguments are checked with the array the call was given
            if ($array_arg_type_before_call) {
                $node_data->setType($array_arg, $array_arg_type_before_call);
            }

            return null;
        }

        $context->inside_call = true;

        foreach ($args as $arg) {
            if (ExpressionAnalyzer::analyze($statements_analyzer, $arg->value, $context) === false) {
                return false;
            }
        }

        $codebase = $statements_analyzer->codebase;
        $array_arg_type = $statements_analyzer->node_data->getType($array_arg);

        // once a value is added, the array is no longer of the template type, only of its bound
        if ($array_arg_type) {
            $array_arg_type = ArrayAnalyzer::getUnpackedType($codebase, $array_arg_type);
        }

        if (!$array_arg_type?->hasArray()) {
            return null;
        }

        $array_type = $array_arg_type->getArray();

        // array_unshift() renumbers the keys, array_push() uses the next one, which may make the array no list
        if ($method_id === 'array_unshift' && !$array_type instanceof TClassStringMap) {
            $array_type = $array_type->setNextKey(null);
        }

        $list = $array_type instanceof TKeyedArray && $array_type->is_list && $array_type->next_key === null
            ? $array_type
            : null;
        $is_list = $list
            || ($array_type instanceof TArray && $array_type->isEmptyArray() && $array_type->next_key === null);

        // array_push() adds the values at the end of the list, array_unshift() makes them the start of a new one
        $new_list = $method_id === 'array_push' ? $list : null;
        $added_type = null;
        $surely_adds = false;
        $parent_nodes = [];

        foreach (array_slice($args, 1) as $arg) {
            $value_type = $statements_analyzer->node_data->getType($arg->value) ?? Type::getMixed();
            $parent_nodes += $value_type->parent_nodes;

            if ($arg->unpack) {
                $unpacked_type = ArrayAnalyzer::getUnpackedType($codebase, $value_type);
                $value_type = self::getUnpackedValueType($codebase, $unpacked_type);
                $surely_adds = $surely_adds || array_all(
                    $unpacked_type->getAtomicTypes(),
                    ArrayType::isNonEmpty(...),
                );
            } else {
                $surely_adds = true;
            }

            if ($is_list) {
                $new_list = self::appendToList($new_list, $value_type, $arg->unpack);
            } else {
                $added_type = Type::combineUnionTypes($added_type, $value_type, $codebase);
            }
        }

        if ($is_list) {
            if ($method_id === 'array_unshift') {
                $new_list = self::prependToList($new_list, $list);
            }

            $by_ref_type = new Union([
                $surely_adds && $new_list instanceof TKeyedArray
                    ? $new_list->setNonEmpty()
                    : $new_list ?? $array_type,
            ]);
        } elseif ($added_type && !$added_type->isNever()) {
            // an internal function takes no unknown named argument, so the keys of an unpacked array are never kept
            $by_ref_type = self::addValues(
                $array_type,
                $added_type,
                $surely_adds,
                $method_id === 'array_unshift',
                $codebase->config->max_shaped_array_size,
            );
        } else {
            $by_ref_type = new Union([$array_type]);
        }

        // the array now holds the values added to it too
        $by_ref_type = $by_ref_type->addParentNodes($parent_nodes);

        AssignmentAnalyzer::assignByRefParam(
            $statements_analyzer,
            $array_arg,
            $by_ref_type,
            $by_ref_type,
            $context,
            false,
        );

        return null;
    }

    /**
     * @param   list<PhpParser\Node\Arg>          $args
     * @return  false|null
     */
    public static function handleSplice(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        Context $context,
    ): ?bool {
        $context->inside_call = true;

        foreach ($args as $arg) {
            if (ExpressionAnalyzer::analyze($statements_analyzer, $arg->value, $context) === false) {
                return false;
            }
        }

        $array_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 0, 'array')?->value;

        if (!$array_arg) {
            return null;
        }

        $by_ref_type = self::getSplicedType(
            $statements_analyzer,
            $args,
            $statements_analyzer->node_data->getType($array_arg),
        );

        AssignmentAnalyzer::assignByRefParam(
            $statements_analyzer,
            $array_arg,
            $by_ref_type,
            $by_ref_type,
            $context,
            false,
        );

        return null;
    }

    /**
     * What array_splice() leaves in its array
     *
     * @param   list<PhpParser\Node\Arg>          $args
     */
    private static function getSplicedType(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        ?Union $array_arg_type,
    ): Union {
        $node_data = $statements_analyzer->node_data;
        $codebase = $statements_analyzer->codebase;
        // once spliced, the array is no longer of the template type, only of its bound
        $array_type = $array_arg_type
            ? ArrayType::getOnlyArray(ArrayAnalyzer::getUnpackedType($codebase, $array_arg_type))
            : null;
        $removes_all = self::splicesWholeArray($statements_analyzer, $args, $array_type);
        $stays_filled = $array_type
            && ArrayType::isNonEmpty($array_type)
            && self::spliceKeepsAnItem($statements_analyzer, $args);

        if ($array_type instanceof TKeyedArray) {
            $array_type = $array_type->getGenericArrayType();
        }

        if ($array_type instanceof TArray) {
            // removing elements can leave none, and the next append uses the key after the last item
            $array_type = $array_type->isEmptyArray()
                ? $array_type->setNextKey(null)
                : self::renumberIntKeys(
                    new TArray($array_type->type_params),
                    $codebase->config->max_shaped_array_size,
                );
        }

        $spliced_type = match (true) {
            $array_type !== null => new Union([$array_type]),
            // the array of a loop's first pass is not known yet: what it becomes is not an array of unknown items
            $array_arg_type?->isNever() === true => CastAnalyzer::getNeverFrom($array_arg_type),
            default => Type::getArray(),
        };

        // it may be named after an unpacked argument
        $replacement_arg = (ArgumentsAnalyzer::getArgByPositionOrName($args, 3, 'replacement') ?? array_find(
            $args,
            static fn(PhpParser\Node\Arg $arg): bool => $arg->name?->name === 'replacement',
        ))?->value;
        $replacement_type = $replacement_arg ? $node_data->getType($replacement_arg) : null;
        $surely_adds = false;

        if ($replacement_arg && $replacement_type) {
            if ($replacement_type->isString()) {
                $node_data->setType($replacement_arg, new Union([
                    new TArray([Type::getInt(), $replacement_type]),
                ], ['parent_nodes' => $replacement_type->parent_nodes]));
            }

            $surely_adds = array_all($replacement_type->getAtomicTypes(), ArrayType::isNonEmpty(...));
        } else {
            // an unpacked argument may hold the replacement
            foreach ($args as $arg) {
                if ($arg->unpack && ($unpacked_type = $node_data->getType($arg->value))) {
                    $replacement_type = Type::combineUnionTypes(
                        $replacement_type,
                        self::getUnpackedValueType(
                            $codebase,
                            ArrayAnalyzer::getUnpackedType($codebase, $unpacked_type),
                        )->addParentNodes($unpacked_type->parent_nodes),
                    );
                }
            }
        }

        if ($removes_all
            && (!$replacement_type || array_all(
                $replacement_type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TArray && $atomic->isEmptyArray(),
            ))
        ) {
            return Type::getEmptyArray();
        }

        $value_type = $replacement_type ? self::getReplacementValueType($codebase, $replacement_type) : null;

        // the replacement values are inserted with new int keys
        if ($array_type && $value_type) {
            $spliced_type = TypeCombiner::combine([$array_type, Type::getListAtomic($value_type)]);
        }

        if ($stays_filled || ($array_type && $surely_adds)) {
            $spliced_type = $spliced_type->setTypes(array_map(
                static fn(Atomic $atomic): Atomic => match (true) {
                    $atomic instanceof TKeyedArray => $atomic->setNonEmpty(),
                    $atomic instanceof TArray && !$atomic->isEmptyArray() => new TNonEmptyArray($atomic->type_params),
                    default => $atomic,
                },
                $spliced_type->getAtomicTypes(),
            ));
        }

        // the array now holds the replacement values too
        return $replacement_type ? $spliced_type->addParentNodes($replacement_type->parent_nodes) : $spliced_type;
    }

    /**
     * The type of the values array_splice() inserts for a replacement of this type, null if there are none or if they
     * aren't known
     */
    private static function getReplacementValueType(Codebase $codebase, Union $replacement_type): ?Union
    {
        $value_type = null;

        foreach (ArrayAnalyzer::getUnpackedType($codebase, $replacement_type)->getAtomicTypes() as $atomic) {
            $atomic_value_type = match (true) {
                $atomic instanceof TString => new Union([$atomic]),
                $atomic instanceof TArray,
                $atomic instanceof TKeyedArray,
                $atomic instanceof TClassStringMap => self::getUnpackedValueType($codebase, new Union([$atomic])),
                default => null,
            };

            if ($atomic_value_type && !$atomic_value_type->isNever()) {
                $value_type = Type::combineUnionTypes($value_type, $atomic_value_type);
            }
        }

        return $value_type;
    }

    /**
     * Whether array_splice() surely keeps an element of an array that has some: it starts after the first one, or
     * removes none
     *
     * @param   list<PhpParser\Node\Arg>          $args
     * @psalm-capabilities read-props
     */
    private static function spliceKeepsAnItem(StatementsAnalyzer $statements_analyzer, array $args): bool
    {
        $offset_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 1, 'offset');
        $offset_type = $offset_arg ? $statements_analyzer->node_data->getType($offset_arg->value) : null;
        $length_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 2, 'length');
        $length_type = $length_arg ? $statements_analyzer->node_data->getType($length_arg->value) : null;

        return ($offset_type && array_all(
            $offset_type->getAtomicTypes(),
            static fn(Atomic $offset): bool => (self::getLiteralInt($offset) ?? 0) > 0,
        )) || ($length_type && array_all(
            $length_type->getAtomicTypes(),
            static fn(Atomic $length): bool => self::getLiteralInt($length) === 0,
        ));
    }

    /**
     * Whether array_splice() removes every element of the array: from the offset 0, to the end or as many as it has
     *
     * @param   list<PhpParser\Node\Arg>          $args
     * @psalm-capabilities read-props
     */
    private static function splicesWholeArray(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        ?Atomic $array_type,
    ): bool {
        // an unpacked argument may hold any of the others
        if (array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack)) {
            return false;
        }

        $offset_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 1, 'offset');
        $offset_type = $offset_arg ? $statements_analyzer->node_data->getType($offset_arg->value) : null;

        if (!$offset_type
            || !array_all(
                $offset_type->getAtomicTypes(),
                static fn(Atomic $offset): bool => self::getLiteralInt($offset) === 0,
            )
        ) {
            return false;
        }

        $length_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 2, 'length');

        if (!$length_arg) {
            return true;
        }

        $length_type = $statements_analyzer->node_data->getType($length_arg->value);
        $array_size = $array_type ? ArrayType::infer($array_type)?->count : null;

        // before PHP 8.0, null is converted to 0
        $null_is_no_length = $statements_analyzer->codebase->analysis_php_version_id >= 8_00_00;

        return $length_type && array_all(
            $length_type->getAtomicTypes(),
            static fn(Atomic $length): bool => ($length instanceof TNull && $null_is_no_length)
                || ($array_size !== null
                    && ($literal_length = self::getLiteralInt($length)) !== null
                    && $literal_length >= $array_size),
        );
    }

    /**
     * The int an int parameter gets from this literal, null if it isn't one or can't be converted
     *
     * @psalm-pure
     */
    private static function getLiteralInt(Atomic $type): ?int
    {
        return ($type instanceof TLiteralInt || $type instanceof TLiteralFloat || $type instanceof TLiteralString)
            && is_numeric($type->value)
                ? LiteralCast::toInt($type->value)
                : null;
    }

    public static function handleByRefArrayAdjustment(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $arg,
        Context $context,
        bool $is_array_shift,
    ): void {
        $statements_analyzer->node_data->markWrittenByReference($arg->value);

        $var_id = ExpressionIdentifier::getExtendedVarId(
            $arg->value,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        if ($var_id) {
            $context->releaseKeysBoundToList($var_id);
            $context->removeVarFromConflictingClauses($var_id, null, $statements_analyzer);

            if (isset($context->vars_in_scope[$var_id])) {
                // the array of each shape the item is of loses an element of its own
                $parent_of_items = $arg->value instanceof PhpParser\Node\Expr\ArrayDimFetch
                    ? self::removeAnElementOfTheItemOfEachShape(
                        $statements_analyzer,
                        $arg->value,
                        $context,
                        $is_array_shift,
                    )
                    : null;

                $array_type = $parent_of_items[2] ?? self::removeAnElement(
                    $context->vars_in_scope[$var_id],
                    $context,
                    $is_array_shift,
                    $statements_analyzer->codebase,
                );
                $context->removeDescendents($var_id, $array_type);
                $context->vars_in_scope[$var_id] = $array_type;
                $context->possibly_assigned_var_ids[$var_id] = true;

                $parent_type = $parent_of_items !== null && isset($context->vars_in_scope[$parent_of_items[0]])
                    ? $parent_of_items[1]->setParentNodes($context->vars_in_scope[$parent_of_items[0]]->parent_nodes)
                    : null;

                if ($arg->value instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                    $parent = $arg->value->var;

                    // an array of disjoint shapes is written whole: writing the item would mix up the shapes
                    if ($parent_type !== null && $parent instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                        AssignmentAnalyzer::assignArrayItemByRef($statements_analyzer, $parent, $parent_type, $context);
                    } elseif ($parent_type !== null
                        && ($parent instanceof PhpParser\Node\Expr\PropertyFetch
                            || $parent instanceof PhpParser\Node\Expr\StaticPropertyFetch)
                    ) {
                        AssignmentAnalyzer::assignByRefParam(
                            $statements_analyzer,
                            $parent,
                            $parent_type,
                            $parent_type,
                            $context,
                        );
                    } else {
                        AssignmentAnalyzer::assignArrayItemByRef(
                            $statements_analyzer,
                            $arg->value,
                            $array_type,
                            $context,
                        );

                        if ($parent_type !== null && $parent_of_items !== null) {
                            $context->vars_in_scope[$parent_of_items[0]] = $parent_type;
                        }
                    }
                }
            }
        }
    }

    /**
     * array_shift(), array_unshift() and array_splice() renumber the int keys, so an array with only int keys becomes a
     * list of as many items
     *
     * @psalm-external-mutation-free
     */
    public static function renumberIntKeys(Atomic $type, int $max_shaped_array_size): Atomic
    {
        if (!$type instanceof TArray) {
            return $type;
        }

        $key_type = $type->type_params[0];

        if (!$key_type->isInt(true)) {
            $other_key_types = array_filter(
                $key_type->getAtomicTypes(),
                // an int key that can only be 0 stays 0
                static fn(Atomic $key): bool => !$key instanceof TInt
                    || ($key instanceof TLiteralInt && $key->value === 0),
            );

            return count($other_key_types) === count($key_type->getAtomicTypes())
                ? $type
                : $type->setTypeParams([
                    TypeCombiner::combine([
                        ...array_values($other_key_types),
                        ...array_values(Type::getListKey()->getAtomicTypes()),
                    ]),
                    $type->type_params[1],
                ]);
        }

        $value_type = $type->type_params[1];

        if (!$type instanceof TNonEmptyArray) {
            return Type::getListAtomic($value_type);
        }

        $known_count = $type->count ?? $type->min_count;
        if ($known_count === null) {
            return Type::getNonEmptyListAtomic($value_type);
        }

        $shape_count = min($known_count, max(1, $max_shaped_array_size));

        return TKeyedArray::make(
            array_fill(0, $shape_count, $value_type),
            null,
            $type->count === $shape_count ? null : [Type::getListKey(), $value_type],
            true,
        );
    }

    /**
     * The array without the element array_pop() or array_shift() removes
     */
    private static function removeAnElement(
        Union $array_type,
        Context $context,
        bool $is_array_shift,
        Codebase $codebase,
    ): Union {
        $array_atomic_types = [];
        $var_atomic_types = array_values($array_type->getAtomicTypes());

        while ($array_atomic_type = array_shift($var_atomic_types)) {
            // once an element is removed, the array is no longer of the template type, only of its bound
            if ($array_atomic_type instanceof TTemplateParam
                && !$array_atomic_type->as->isMixed()
                && !$array_atomic_type->as->isEmptyArray()
            ) {
                $var_atomic_types = [
                    ...$var_atomic_types,
                    ...array_values($array_atomic_type->as->getAtomicTypes()),
                ];
                continue;
            }

            if ($array_atomic_type instanceof TKeyedArray) {
                if ($is_array_shift && $array_atomic_type->is_list
                    && !$context->inside_loop
                ) {
                    $array_properties = $array_atomic_type->properties;

                    array_shift($array_properties);

                    if ($array_properties === []) {
                        $array_atomic_types []= $array_atomic_type->fallback_params
                            ? Type::getListAtomic($array_atomic_type->fallback_params[1])
                            : Type::getEmptyArrayAtomic();
                    } else {
                        // the keys are renumbered
                        $array_atomic_types []= $array_atomic_type->setNextKey(null)->setProperties($array_properties);
                    }
                    continue;
                }

                if (!$is_array_shift && $array_atomic_type->is_list
                    && !$array_atomic_type->fallback_params
                    && !$context->inside_loop
                ) {
                    $array_properties = $array_atomic_type->properties;

                    array_pop($array_properties);

                    if ($array_properties === []) {
                        $array_atomic_types []= Type::getEmptyArrayAtomic()->setNextKey($array_atomic_type->next_key);
                    } else {
                        // if the popped element was optional, an earlier one may have been removed instead
                        $min_count = $array_atomic_type->getMinCount() - 1;
                        foreach ($array_properties as $offset => $property) {
                            if ($offset >= $min_count) {
                                $array_properties[$offset] = $property->setPossiblyUndefined(true);
                            }
                        }

                        $array_atomic_types []= $array_atomic_type->setProperties($array_properties);
                    }
                    continue;
                }

                $array_atomic_type = $array_atomic_type->is_list
                    ? Type::getListAtomic($array_atomic_type->getGenericValueType())
                    : $array_atomic_type->getGenericArrayType();
            }

            if ($array_atomic_type instanceof TNonEmptyArray) {
                if (!$context->inside_loop && $array_atomic_type->count !== null) {
                    $array_atomic_type = $array_atomic_type->count === 1
                        ? Type::getEmptyArrayAtomic()
                        : $array_atomic_type->setCount($array_atomic_type->count - 1);
                } else {
                    $array_atomic_type = new TArray($array_atomic_type->type_params);
                }
            }

            $array_atomic_types[] = $array_atomic_type;
        }

        if ($array_atomic_types === []) {
            throw new AssertionError("We must have some types here!");
        }

        if ($is_array_shift) {
            foreach ($array_atomic_types as $offset => $array_atomic_type) {
                $array_atomic_types[$offset] = self::renumberIntKeys(
                    $array_atomic_type,
                    $codebase->config->max_shaped_array_size,
                );
            }
        }
        // several atomics may be arrays, which a Union would index by the same key. The null or false of a function
        // whose null or false return is ignored are still ignored
        return TypeCombiner::combine($array_atomic_types, $codebase)->setProperties([
            'ignore_nullable_issues' => $array_type->hasFlag(Union::IGNORE_NULLABLE_ISSUES),
            'ignore_falsable_issues' => $array_type->hasFlag(Union::IGNORE_FALSABLE_ISSUES),
        ]);
    }

    /**
     * The variable, its new type and that of the item, when the item is that of a key of several disjoint shapes of
     * the variable
     *
     * @return array{string, Union, Union}|null
     */
    private static function removeAnElementOfTheItemOfEachShape(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrayDimFetch $item,
        Context $context,
        bool $is_array_shift,
    ): ?array {
        if (!($item->dim instanceof PhpParser\Node\Scalar\String_
                || $item->dim instanceof PhpParser\Node\Scalar\Int_)
            || ($parent_id = ExpressionIdentifier::getExtendedVarId(
                $item->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            )) === null
            || !($parent_type = $context->vars_in_scope[$parent_id] ?? null)
            || !$parent_type->isSingleAtomic()
            || !($parent_shape = $parent_type->getSingleAtomic()) instanceof TKeyedArray
            || $parent_shape->disjoint_shapes === null
        ) {
            return null;
        }

        $key = $item->dim->value;
        $codebase = $statements_analyzer->codebase;
        $shapes = [];
        $item_types = [];

        foreach ($parent_shape->disjoint_shapes as $shape) {
            $item_type = $shape->properties[$key] ?? null;

            if ($item_type === null || $item_type->hasFlag(Union::POSSIBLY_UNDEFINED)) {
                return null;
            }

            $item_types[] = $item_type = self::removeAnElement($item_type, $context, $is_array_shift, $codebase);
            $shapes[] = $shape->setProperties([...$shape->properties, $key => $item_type]);
        }

        return [
            $parent_id,
            TypeCombiner::combine($shapes, $codebase),
            Type::combineUnionTypeArray($item_types, $codebase),
        ];
    }

    /**
     * @param  array<int, TArray|null> $array_arg_types
     * @return Atomic the type of the callback, with the templates of its parameters bound to the elements
     */
    private static function checkClosureType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $method_id,
        Atomic $closure_type,
        PhpParser\Node\Arg $closure_arg,
        int $min_closure_param_count,
        int $max_closure_param_count,
        array $array_arg_types,
    ): Atomic {
        if ($closure_type instanceof TClosure) {
            return $closure_type->params === null ? $closure_type : self::checkClosureTypeArgs(
                $statements_analyzer,
                $context,
                $method_id,
                $closure_type,
                $closure_arg,
                $min_closure_param_count,
                $max_closure_param_count,
                $array_arg_types,
            );
        }

        $codebase = $statements_analyzer->codebase;

        if ($method_id === 'array_map') {
            // array_map() has no callable type the callback is compared with: a callable type and an invokable
            // object are checked as a closure is (a function name or a method array is called with the elements)
            if ($closure_type instanceof TCallable || $closure_type instanceof TNamedObject) {
                $callable = self::getArrayWalkCallable($statements_analyzer, $context, $closure_type);

                if ($callable !== null && $callable->params !== null) {
                    self::checkClosureTypeArgs(
                        $statements_analyzer,
                        $context,
                        $method_id,
                        $callable,
                        $closure_arg,
                        $min_closure_param_count,
                        $max_closure_param_count,
                        $array_arg_types,
                    );
                }
            }

            return $closure_type;
        }

        if (!$closure_arg->value instanceof PhpParser\Node\Scalar\String_
            && !$closure_arg->value instanceof PhpParser\Node\Expr\Array_
            && !$closure_arg->value instanceof PhpParser\Node\Expr\BinaryOp\Concat
        ) {
            return $closure_type;
        }

        $function_ids = CallAnalyzer::getFunctionIdsFromCallableArg(
            $statements_analyzer,
            $closure_arg->value,
        );

        $closure_types = [];

        foreach ($function_ids as $function_id) {
            $function_id = strtolower($function_id);

            if (str_contains($function_id, '::')) {
                if ($function_id[0] === '$') {
                    $function_id = substr($function_id, 1);
                }

                $function_id_parts = explode('&', $function_id);

                foreach ($function_id_parts as $function_id_part) {
                    [$callable_fq_class_name, $method_name] = explode('::', $function_id_part);

                    $callable_fq_class_name = CallableStringResolver::getClassInScope(
                        $codebase,
                        $callable_fq_class_name,
                        $context->self,
                    );

                    if ($callable_fq_class_name === null) {
                        continue;
                    }

                    if (!$codebase->classOrInterfaceExists($callable_fq_class_name, null, $context)) {
                        return $closure_type;
                    }

                    $function_id_part = new MethodIdentifier(
                        $callable_fq_class_name,
                        strtolower($method_name),
                    );

                    try {
                        $method_storage = $codebase->methods->getStorage($function_id_part);
                    } catch (UnexpectedValueException) {
                        // the method may not exist, but we're suppressing that issue
                        continue;
                    }

                    $closure_types[] = new TClosure(
                        $method_storage->params,
                        $method_storage->return_type ?: Type::getMixed(),
                    );
                }
            } else {
                if (!$context->check_functions) {
                    continue;
                }

                if (!$codebase->functions->functionExists($statements_analyzer, $function_id)) {
                    continue;
                }

                $callmap_callables = InternalCallMapHandler::getCallablesFromCallMap($function_id);

                if ($callmap_callables !== null) {
                    $passing_callmap_callables = array_filter(
                        $callmap_callables,
                        static fn(TCallable $callable): bool => self::getRequiredParamCount($callable->params ?? [])
                            <= $max_closure_param_count,
                    );

                    $closure_types = [
                        ...$closure_types,
                        ...array_values($passing_callmap_callables ?: [$callmap_callables[0]]),
                    ];
                } else {
                    $function_storage = $codebase->functions->getStorage(
                        $statements_analyzer,
                        $function_id,
                    );

                    $closure_types[] = new TClosure(
                        $function_storage->params,
                        $function_storage->return_type ?: Type::getMixed(),
                    );
                }
            }
        }

        foreach ($closure_types as $checked_type) {
            if ($checked_type->params !== null) {
                self::checkClosureTypeArgs(
                    $statements_analyzer,
                    $context,
                    $method_id,
                    $checked_type,
                    $closure_arg,
                    $min_closure_param_count,
                    $max_closure_param_count,
                    $array_arg_types,
                );
            }
        }

        return $closure_type;
    }

    /**
     * @param list<FunctionLikeParameter> $params
     * @return int<0, max>
     * @psalm-capabilities read-props
     */
    private static function getRequiredParamCount(array $params): int
    {
        $required_param_count = 0;

        foreach ($params as $i => $param) {
            if (!$param->is_optional && !$param->is_variadic) {
                $required_param_count = $i + 1;
            }
        }

        return $required_param_count;
    }

    /**
     * The count for the signature requiring the fewest arguments, when a builtin function has several
     *
     * @return int<0, max>
     */
    private static function getRequiredParamCountOfCallable(TClosure|TCallable $callable): int
    {
        $required_param_count = self::getRequiredParamCount($callable->params ?? []);

        if ($callable->callable_id !== null) {
            foreach (InternalCallMapHandler::getCallablesFromCallMap($callable->callable_id) ?? [] as $signature) {
                $required_param_count = min(
                    $required_param_count,
                    self::getRequiredParamCount($signature->params ?? []),
                );
            }
        }

        return $required_param_count;
    }

    /**
     * @param  array<int, TArray|null> $array_arg_types
     */
    private static function checkClosureTypeArgs(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $method_id,
        TClosure|TCallable $closure_type,
        PhpParser\Node\Arg $closure_arg,
        int $min_closure_param_count,
        int $max_closure_param_count,
        array $array_arg_types,
    ): TClosure|TCallable {
        $codebase = $statements_analyzer->codebase;

        $closure_params = $closure_type->params;

        if ($closure_params === null) {
            throw new UnexpectedValueException('Closure params should not be null here');
        }

        $required_param_count = self::getRequiredParamCountOfCallable($closure_type);
        // a variadic parameter, or func_get_args(), takes any number of arguments
        $accepts_any_count = false;

        foreach ($closure_params as $i => $param) {
            $accepts_any_count = $accepts_any_count || $param->is_variadic;

            // array_map() has no callable type to compare the callback with, as the other functions do: it calls the
            // callback with values
            if ($param->by_ref && $i < $max_closure_param_count && $method_id === 'array_map') {
                IssueBuffer::maybeAdd(
                    new CallableByReferenceMismatch(
                        'The callback of ' . $method_id . ' takes parameter ' . ($i + 1) . ' by reference, but it is'
                            . ' called with a value',
                        new CodeLocation($statements_analyzer, $closure_arg->value),
                        $method_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        if (!$accepts_any_count && $closure_type instanceof TClosure && $closure_type->callable_id !== null) {
            $accepts_any_count = FunctionCallReturnTypeFetcher::getClosureStorage(
                $statements_analyzer,
                $closure_type->callable_id,
            )?->variadic === true;
        }

        if (!$accepts_any_count && count($closure_params) < $min_closure_param_count) {
            $argument_text = $min_closure_param_count === 1 ? 'one argument' : $min_closure_param_count . ' arguments';

            IssueBuffer::maybeAdd(
                new TooManyArguments(
                    'The callable passed to ' . $method_id . ' will be called with ' . $argument_text . ', expecting '
                        . $required_param_count,
                    new CodeLocation($statements_analyzer, $closure_arg),
                    $method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return $closure_type;
        }

        if (!self::checkRequiredParamCount(
            $statements_analyzer,
            $method_id,
            $closure_arg,
            $required_param_count,
            $max_closure_param_count,
        )) {
            return $closure_type;
        }

        // abandon attempt to validate closure params if we have an extra arg for ARRAY_FILTER
        if ($method_id === 'array_filter' && $max_closure_param_count > 1) {
            return $closure_type;
        }

        foreach ($array_arg_types as $i => $array_arg_type) {
            // every array beyond the parameters is passed to the variadic one
            $closure_param = CallableTemplates::getParamAt($closure_params, $i);

            if ($closure_param === null || $array_arg_type === null) {
                continue;
            }

            $input_type = $array_arg_type->type_params[1];

            if ($input_type->hasMixed()) {
                continue;
            }

            $closure_param_type = $closure_param->type;

            if (!$closure_param_type) {
                continue;
            }

            if ($method_id === 'array_map'
                && $i === 0
                && $closure_type->return_type
                && $closure_param_type->getTemplateTypes()
            ) {
                $template_result = new TemplateResult(
                    [],
                    [],
                );

                foreach ($closure_param_type->getTemplateTypes() as $template_type) {
                    $template_result->template_types[$template_type->param_name] = [
                        ($template_type->defining_class) => $template_type->as,
                    ];
                }

                $closure_param_type = TemplateStandinTypeReplacer::replace(
                    $closure_param_type,
                    $template_result,
                    $codebase,
                    $statements_analyzer,
                    $input_type,
                    $i,
                    $context->self,
                    $context->calling_method_id ?: $context->calling_function_id,
                );

                $closure_type = $closure_type->replaceTemplateTypesWithArgTypes(
                    $template_result,
                    $codebase,
                );
            }

            self::checkClosureParamType(
                $statements_analyzer,
                $context,
                $method_id,
                $closure_arg,
                $i,
                $input_type,
                $closure_param_type,
            );
        }

        return $closure_type;
    }

    /**
     * @return bool Whether the callback requires no more arguments than the function calls it with
     */
    private static function checkRequiredParamCount(
        StatementsAnalyzer $statements_analyzer,
        string $method_id,
        PhpParser\Node\Arg $closure_arg,
        int $required_param_count,
        int $argument_count,
    ): bool {
        if ($required_param_count <= $argument_count) {
            return true;
        }

        $argument_text = $argument_count === 1 ? 'one argument' : $argument_count . ' arguments';

        IssueBuffer::maybeAdd(
            new TooFewArguments(
                'The callable passed to ' . $method_id . ' will be called with ' . $argument_text . ', expecting '
                    . $required_param_count,
                new CodeLocation($statements_analyzer, $closure_arg),
                $method_id,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );

        return false;
    }

    /**
     * Checks the parameters of the callback of array_walk() and array_walk_recursive() against the value, the key and
     * the extra argument it is called with
     */
    public static function checkArrayWalkCallback(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $method_id,
        Union $array_type,
        PhpParser\Node\Arg $callback_arg,
        Union $callback_type,
        ?Union $extra_arg_type,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $element_types = self::getArrayWalkElementTypes(
            $array_type,
            $codebase,
            $method_id === 'array_walk_recursive',
        );

        if ($element_types === null) {
            return;
        }

        $input_types = [$element_types[1], $element_types[0]];

        if ($extra_arg_type !== null) {
            $input_types[] = $extra_arg_type;
        }

        foreach ($callback_type->getAtomicTypes() as $callback_atomic) {
            $callable = self::getArrayWalkCallable($statements_analyzer, $context, $callback_atomic);

            if ($callable === null || $callable->params === null) {
                continue;
            }

            // the callback is never called for an empty array
            if (!$element_types[1]->isNever() && !self::checkRequiredParamCount(
                $statements_analyzer,
                $method_id,
                $callback_arg,
                self::getRequiredParamCountOfCallable($callable),
                count($input_types),
            )) {
                continue;
            }

            foreach ($input_types as $i => $input_type) {
                $param = CallableTemplates::getParamAt($callable->params, $i);

                if ($param === null
                    || $param->type === null
                    || $param->type->hasTemplate()
                    || $input_type->hasMixed()
                ) {
                    continue;
                }

                self::checkClosureParamType(
                    $statements_analyzer,
                    $context,
                    $method_id,
                    $callback_arg,
                    $i,
                    $input_type,
                    $param->type,
                );
            }
        }
    }

    /**
     * The key and value types a callback called with each entry of the array takes, or, when recursive as
     * array_walk_recursive(), the keys and the values of the entries that are not arrays, at any depth. Null when the
     * callback is never called, or when some value may hold arrays that can't be resolved.
     *
     * @return array{Union, Union}|null
     */
    public static function getArrayWalkElementTypes(Union $array_type, Codebase $codebase, bool $recursive): ?array
    {
        $element_types = self::collectArrayWalkElementTypes($array_type, $recursive);

        if ($element_types === null || $element_types[0] === [] || $element_types[1] === []) {
            return null;
        }

        return [
            ArrayAnalyzer::getReadKeyType(TypeCombiner::combine($element_types[0], $codebase)),
            TypeCombiner::combine($element_types[1], $codebase),
        ];
    }

    /**
     * The callback at this offset as a function of ArgumentsAnalyzer::ARRAY_USER_COMPARE calls it, or null when what
     * the arrays hold is not known. Both parameters take the values, or the keys, of any of the arrays, as PHP sorts
     * each array with the callback. The functions matching the entries by key don't sort the values: they pass a value
     * of the first array, then one of another array.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     */
    public static function getUserCompareCallable(
        StatementsAnalyzer $statements_analyzer,
        string $method_id,
        array $args,
        int $argument_offset,
    ): ?TCallable {
        $compares_values = str_starts_with($method_id, 'array_u');
        $compares_keys = str_ends_with($method_id, '_ukey') || str_ends_with($method_id, '_uassoc');
        $array_count = count($args) - (int) $compares_values - (int) $compares_keys;

        if ($argument_offset < $array_count) {
            return null;
        }

        // the key callback comes last
        $is_key_callback = $compares_keys && $argument_offset === count($args) - 1;
        $codebase = $statements_analyzer->codebase;
        $first_type = null;
        $other_type = null;

        for ($i = 0; $i < $array_count; ++$i) {
            $array_type = !isset($args[$i]) || $args[$i]->unpack || $args[$i]->name !== null
                ? null
                : $statements_analyzer->node_data->getType($args[$i]->value);
            $element_types = $array_type ? self::getArrayWalkElementTypes($array_type, $codebase, false) : null;

            if ($element_types === null) {
                return null;
            }

            $element_type = $element_types[$is_key_callback ? 0 : 1];

            if ($i === 0) {
                $first_type = $element_type;
            } else {
                $other_type = Type::combineUnionTypes($other_type, $element_type, $codebase);
            }
        }

        if ($first_type === null) {
            return null;
        }

        $any_type = Type::combineUnionTypes($first_type, $other_type, $codebase);

        if ($any_type->isNever()) {
            return null;
        }

        if ($is_key_callback
            || !str_ends_with($method_id, 'assoc')
            || $first_type->isNever()
            || $other_type === null
            || $other_type->isNever()
        ) {
            $first_type = $any_type;
            $other_type = $any_type;
        }

        return new TCallable([
            new FunctionLikeParameter('a', false, $first_type, is_optional: false),
            new FunctionLikeParameter('b', false, $other_type, is_optional: false),
        ], Type::getInt());
    }

    /**
     * The callbacks of a function of ArgumentsAnalyzer::ARRAY_USER_COMPARE may also take only what the arrays hold
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params
     * @return array<int, FunctionLikeParameter>
     */
    public static function acceptUserCompareCallables(
        StatementsAnalyzer $statements_analyzer,
        string $method_id,
        array $args,
        array $function_params,
    ): array {
        foreach ($function_params as $offset => $param) {
            $callable = self::getUserCompareCallable($statements_analyzer, $method_id, $args, $offset);

            if ($callable !== null && $param->type !== null) {
                $function_params[$offset] = $param->setType(
                    Type::combineUnionTypes($param->type, new Union([$callable])),
                );
            }
        }

        return $function_params;
    }

    /**
     * @return array{list<Atomic>, list<Atomic>}|null
     */
    private static function collectArrayWalkElementTypes(
        Union $array_type,
        bool $recursive,
        array &$seen = [],
    ): ?array {
        $key_types = [];
        $value_types = [];

        foreach ($array_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray && !$recursive) {
                $atomic = $atomic->getGenericArrayType();
            }

            if ($atomic instanceof TArray) {
                $entries = [[$atomic->type_params[0], $atomic->type_params[1]]];
            } elseif ($atomic instanceof TKeyedArray) {
                // each entry separately, as only the entries that aren't arrays pass their key to the callback
                $entries = [];

                foreach ($atomic->properties as $key => $property_type) {
                    if (is_int($key)) {
                        $key_type = new TLiteralInt($key);
                    } elseif (isset($atomic->class_strings[$key])) {
                        $key_type = new TLiteralClassString($key);
                    } else {
                        $key_type = Type::getAtomicStringFromLiteral($key);
                    }

                    $entries[] = [new Union([$key_type]), $property_type];
                }

                if ($atomic->fallback_params !== null) {
                    $entries[] = [$atomic->fallback_params[0], $atomic->fallback_params[1]];
                }
            } else {
                return null;
            }

            foreach ($entries as [$entry_key_type, $entry_value_type]) {
                $passes_key = !$recursive;

                if ($recursive && $entry_value_type->getRecursiveParts() !== null) {
                    $entry_id = $entry_key_type->getId() . ' ' . $entry_value_type->getId();

                    if (isset($seen[$entry_id])) {
                        continue;
                    }

                    $seen[$entry_id] = true;
                }

                foreach ($entry_value_type->getAtomicTypes() as $value_atomic) {
                    if (!$recursive) {
                        $value_types[] = $value_atomic;
                    } elseif ($value_atomic instanceof TNever) {
                        continue;
                    } elseif ($value_atomic instanceof TArray || $value_atomic instanceof TKeyedArray) {
                        $nested_types = self::collectArrayWalkElementTypes(
                            new Union([$value_atomic]),
                            true,
                            $seen,
                        );

                        if ($nested_types === null) {
                            return null;
                        }

                        $key_types = [...$key_types, ...$nested_types[0]];
                        $value_types = [...$value_types, ...$nested_types[1]];
                    } elseif (AtomicKind::isNeverArray($value_atomic)) {
                        $value_types[] = $value_atomic;
                        $passes_key = true;
                    } else {
                        return null;
                    }
                }

                if ($passes_key) {
                    $key_types = [...$key_types, ...array_values($entry_key_type->getAtomicTypes())];
                }
            }
        }

        return [$key_types, $value_types];
    }

    private static function getArrayWalkCallable(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Atomic $callback_atomic,
    ): TClosure|TCallable|null {
        // The method-callable path also resolves self/static in output parameter types.
        if ($callback_atomic instanceof TNamedObject
            && !$callback_atomic instanceof TClosure
            && $callback_atomic->value !== 'Closure'
        ) {
            $callback_atomic = TKeyedArray::make([
                new Union([$callback_atomic]),
                Type::getString('__invoke'),
            ]);
        }

        return CallableTypeComparator::getRelativeCallable(
            $statements_analyzer->codebase,
            $callback_atomic,
            null,
            $context->self,
        ) ?? CallableTypeComparator::getCallableFromAtomic(
            $statements_analyzer->codebase,
            $callback_atomic,
            null,
            $statements_analyzer,
            $context,
            true,
        );
    }

    private static function checkClosureParamType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $method_id,
        PhpParser\Node\Arg $closure_arg,
        int $param_offset,
        Union $input_type,
        Union $closure_param_type,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $closure_param_type = TypeExpander::expandUnion(
            $codebase,
            $closure_param_type,
            $context->self,
            null,
            $statements_analyzer->getParentFQCLN(),
        );

        $union_comparison_results = new TypeComparisonResult();

        $type_match_found = UnionTypeComparator::isContainedBy(
            $codebase,
            $input_type,
            $closure_param_type,
            $input_type->hasFlag(Union::IGNORE_NULLABLE_ISSUES),
            $input_type->hasFlag(Union::IGNORE_FALSABLE_ISSUES),
            $union_comparison_results,
        );

        if ($type_match_found && !$union_comparison_results->type_coerced) {
            return;
        }

        $parameter = 'Parameter ' . ($param_offset + 1) . ' of closure passed to function ' . $method_id
            . ' expects ' . $closure_param_type->getId();
        $explanation = MismatchReasonPrinter::explain(
            $codebase,
            $input_type,
            $closure_param_type,
            $input_type->hasFlag(Union::IGNORE_NULLABLE_ISSUES),
            $input_type->hasFlag(Union::IGNORE_FALSABLE_ISSUES),
        );
        $location = new CodeLocation($statements_analyzer, $closure_arg);

        if ($union_comparison_results->type_coerced) {
            $before = $parameter . ', but parent type ';
            $message = $before . $input_type->getId() . ' provided' . $explanation->lines;
            $issue = $union_comparison_results->type_coerced_from_mixed
                ? new MixedArgumentTypeCoercion($message, $location, $method_id)
                : new ArgumentTypeCoercion($message, $location, $method_id);
        } elseif ($union_comparison_results->scalar_type_match_found) {
            $before = $parameter . ', but ';
            $issue = new InvalidScalarArgument(
                $before . $input_type->getId() . ' provided' . $explanation->lines,
                $location,
                $method_id,
            );
        } elseif (UnionTypeComparator::canBeContainedBy(
            $codebase,
            $input_type,
            $closure_param_type,
            true,
            true,
            coerced_parts_match: true,
        )) {
            $before = $parameter . ', but possibly different type ';
            $issue = new PossiblyInvalidArgument(
                $before . $input_type->getId() . ' provided' . $explanation->lines,
                $location,
                $method_id,
            );
        } else {
            $before = $parameter . ', but ';
            $issue = new InvalidArgument(
                $before . $input_type->getId() . ' provided' . $explanation->lines,
                $location,
                $method_id,
            );
        }

        IssueBuffer::maybeAdd(
            TypeMismatchReporter::explained($issue, $explanation, $before, ' provided'),
            $statements_analyzer->getSuppressedIssues(),
        );
    }
}
