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
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\MismatchReasonPrinter;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\TypeMismatchReporter;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\MethodIdentifier;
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
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_fill;
use function array_filter;
use function array_map;
use function array_merge;
use function array_pop;
use function array_shift;
use function array_values;
use function assert;
use function count;
use function explode;
use function in_array;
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
            return $value_out_type->setPossiblyUndefined($type->possibly_undefined);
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
        bool $check_functions,
    ): void {
        $closure_index = $method_id === 'array_map' ? 0 : 1;

        $array_arg_types = [];
        $unpacked_arg_count = 0;

        foreach ($args as $i => $arg) {
            if ($i === 0 && $method_id === 'array_map') {
                continue;
            }

            // any number of arrays, the values of the unpacked one
            if ($arg->unpack && $method_id === 'array_map') {
                $unpacked_arg_count++;
                $array_arg_types[] = null;

                continue;
            }

            if ($i === 1 && in_array($method_id, ArgumentsAnalyzer::ARRAY_FILTERLIKE, true)) {
                break;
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

            $array_arg_types[] = $array_arg_type;
        }

        $closure_arg = $args[$closure_index] ?? null;

        $closure_arg_type = null;

        if ($closure_arg) {
            $closure_arg_type = $statements_analyzer->node_data->getType($closure_arg->value);
        }

        if ($closure_arg && $closure_arg_type) {
            $max_closure_param_count = $unpacked_arg_count > 0 ? PHP_INT_MAX : count($array_arg_types);
            $min_closure_param_count = count($array_arg_types) - $unpacked_arg_count;

            if ($method_id === 'array_filter') {
                $max_closure_param_count = count($args) > 2 ? 2 : 1;
            } elseif (in_array($method_id, ArgumentsAnalyzer::ARRAY_FILTERLIKE, true)) {
                $max_closure_param_count = 2;
            }

            $new = [];
            foreach ($closure_arg_type->getAtomicTypes() as $closure_type) {
                // a generic callback alone is called with the elements of one array, else with its templates at their
                // bounds
                if (($closure_type instanceof TClosure || $closure_type instanceof TCallable)
                    && $closure_type->templates !== null
                ) {
                    $closure_type = ($method_id === 'array_map'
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

                self::checkClosureType(
                    $statements_analyzer,
                    $context,
                    $method_id,
                    $closure_type,
                    $closure_arg,
                    $min_closure_param_count,
                    $max_closure_param_count,
                    $array_arg_types,
                    $check_functions,
                );
                $new []= $closure_type;
            }

            $statements_analyzer->node_data->setType(
                $closure_arg->value,
                $closure_arg_type->getBuilder()->setTypes($new)->freeze(),
            );
        }
    }

    /**
     * Returns the list after one argument of array_push() is appended to it, null when it stays empty
     */
    private static function appendToList(
        TKeyedArray|TArray|null $list,
        Union $arg_type,
        bool $unpack,
    ): TKeyedArray|TArray|null {
        $properties = $list instanceof TKeyedArray ? $list->properties : [];
        $fallback_type = $list instanceof TKeyedArray ? $list->fallback_params[1] ?? null : null;

        if ($unpack) {
            $value_types = [];

            foreach ($arg_type->getAtomicTypes() as $atomic_type) {
                if ($atomic_type instanceof TKeyedArray) {
                    $atomic_type = $atomic_type->getGenericArrayType();
                }

                $value_types[] = $atomic_type instanceof TArray ? $atomic_type->type_params[1] : Type::getMixed();
            }

            $value_type = $value_types[0];

            foreach ($value_types as $other_value_type) {
                $value_type = Type::combineUnionTypes($value_type, $other_value_type);
            }

            if ($value_type->isNever()) {
                return $list;
            }
        } else {
            $value_type = $arg_type;
        }

        // the first offset an added value can have: the one after the items the list surely has
        $offset = 0;

        while (isset($properties[$offset]) && !$properties[$offset]->possibly_undefined) {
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

        if ($type && !$type->possibly_undefined && !$type->possibly_undefined_from_try) {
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

        $unpacked_args = array_filter(
            $args,
            static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack,
        );

        if ($method_id === 'array_push' && !$unpacked_args) {
            $node_data = $statements_analyzer->node_data;
            $node_data->markWrittenByReference($array_arg);

            if (self::readUndefinedRootVariable($statements_analyzer, $array_arg, $context) === false) {
                return false;
            }

            // the array is read as it is before the call: unlike `$a[] = 1`, array_push() does not create it
            $was_inside_call = $context->inside_call;
            $context->inside_call = true;

            if (ExpressionAnalyzer::analyze($statements_analyzer, $array_arg, $context) === false) {
                $context->inside_call = $was_inside_call;

                return false;
            }

            $context->inside_call = $was_inside_call;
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

            // the arguments are checked with the array the call was given
            if ($array_arg_type_before_call) {
                $node_data->setType($array_arg, $array_arg_type_before_call);
            }

            return null;
        }

        $context->inside_call = true;

        if (ExpressionAnalyzer::analyze(
            $statements_analyzer,
            $array_arg,
            $context,
        ) === false) {
            return false;
        }

        for ($i = 1; $i < $nb_args; $i++) {
            if (ExpressionAnalyzer::analyze(
                $statements_analyzer,
                $args[$i]->value,
                $context,
            ) === false) {
                return false;
            }
        }

        if (($array_arg_type = $statements_analyzer->node_data->getType($array_arg))
            && $array_arg_type->hasArray()
        ) {
            $array_type = $array_arg_type->getArray();

            $objectlike_list = null;

            // array_unshift() renumbers the keys, array_push() uses the next one, which may make the array no list
            if ($method_id === 'array_unshift' && !$array_type instanceof TClassStringMap) {
                $array_type = $array_type->setNextKey(null);
            }

            if ($array_type instanceof TKeyedArray) {
                if ($array_type->is_list && $array_type->next_key === null) {
                    $objectlike_list = $array_type;
                }
            }

            $is_empty_array = $array_type instanceof TArray
                && $array_type->isEmptyArray()
                && $array_type->next_key === null;

            $by_ref_type = new Union([$array_type]);

            // single values added so far, in argument order
            $prepended_types = [];

            foreach ($args as $argument_offset => $arg) {
                if ($argument_offset === 0) {
                    continue;
                }

                $arg_value_type = $statements_analyzer->node_data->getType($arg->value);

                if ($arg_value_type && $arg->unpack) {
                    $arg_value_type = ArrayAnalyzer::getUnpackedType(
                        $statements_analyzer->codebase,
                        $arg_value_type,
                    );
                }

                // array_push() adds at the end of a list, so the items it already has keep their offsets
                if ($method_id === 'array_push' && ($objectlike_list || $is_empty_array)) {
                    $objectlike_list = self::appendToList(
                        $objectlike_list,
                        $arg_value_type ?? Type::getMixed(),
                        $arg->unpack,
                    );
                    $is_empty_array = !$objectlike_list;

                    if ($objectlike_list) {
                        $by_ref_type = new Union([$objectlike_list]);
                    }

                    continue;
                }

                if ($method_id === 'array_unshift' && $nb_args === 2 && !$unpacked_args) {
                    $new_offset_type = Type::getInt(false, 0);
                } else {
                    $new_offset_type = Type::getInt();
                }

                // a value of unknown type still goes to the front of a list, which stays a list
                if ((!$arg_value_type || $arg_value_type->hasMixed())
                    && !(($objectlike_list || ($is_empty_array && !$unpacked_args)) && !$arg->unpack)
                ) {
                    $by_ref_type = Type::combineUnionTypes(
                        $by_ref_type,
                        new Union([new TArray([$new_offset_type, Type::getMixed()])]),
                    );
                } elseif ($arg->unpack) {
                    $arg_value_type = $arg_value_type->getBuilder();

                    foreach ($arg_value_type->getAtomicTypes() as $arg_value_atomic_type) {
                        if ($arg_value_atomic_type instanceof TKeyedArray) {
                            $was_list = $arg_value_atomic_type->is_list;

                            $arg_value_atomic_type = $arg_value_atomic_type->getGenericArrayType();

                            if ($was_list) {
                                if ($arg_value_atomic_type instanceof TNonEmptyArray) {
                                    $arg_value_atomic_type = Type::getNonEmptyListAtomic(
                                        $arg_value_atomic_type->type_params[1],
                                    );
                                } else {
                                    $arg_value_atomic_type = Type::getListAtomic(
                                        $arg_value_atomic_type->type_params[1],
                                    );
                                }
                            }

                            $arg_value_type->addType($arg_value_atomic_type);
                        }

                        // the values unpacked are added with int keys: an internal function takes no unknown named
                        // argument, so the keys of the unpacked array are never kept
                        if ($arg_value_atomic_type instanceof TArray
                            && !$arg_value_atomic_type->type_params[0]->isInt()
                        ) {
                            $arg_value_type->addType(
                                $arg_value_atomic_type->setTypeParams([
                                    $new_offset_type,
                                    $arg_value_atomic_type->type_params[1],
                                ]),
                            );
                        }
                    }
                    $arg_value_type = $arg_value_type->freeze();

                    $by_ref_type = Type::combineUnionTypes(
                        $by_ref_type,
                        $arg_value_type,
                    );
                } else {
                    if ($objectlike_list instanceof TKeyedArray) {
                        $prepended_types[] = $arg_value_type ?? Type::getMixed();

                        $by_ref_type = new Union([$objectlike_list->setProperties(
                            array_merge($prepended_types, $objectlike_list->properties),
                        )]);
                    } elseif ($is_empty_array) {
                        $prepended_types[] = $arg_value_type ?? Type::getMixed();

                        $by_ref_type = new Union([TKeyedArray::make($prepended_types, null, null, true)]);
                    } else {
                        $by_ref_type = Type::combineUnionTypes(
                            $by_ref_type,
                            new Union(
                                [
                                    new TNonEmptyArray(
                                        [
                                            $new_offset_type,
                                            $arg_value_type ?? Type::getMixed(),
                                        ],
                                    ),
                                ],
                            ),
                            null,
                            true,
                        );
                    }
                }
            }

            if ($method_id === 'array_unshift') {
                $by_ref_type = new Union(
                    array_map(
                        static fn(Atomic $atomic): Atomic => self::renumberIntKeys(
                            $atomic,
                            $statements_analyzer->codebase->config->max_shaped_array_size,
                        ),
                        $by_ref_type->getAtomicTypes(),
                    ),
                    ['parent_nodes' => $by_ref_type->parent_nodes],
                );
            }

            // the array now holds the values added to it too
            foreach ($args as $argument_offset => $arg) {
                if ($argument_offset !== 0
                    && ($arg_value_type = $statements_analyzer->node_data->getType($arg->value))
                ) {
                    $by_ref_type = $by_ref_type->addParentNodes($arg_value_type->parent_nodes);
                }
            }

            AssignmentAnalyzer::assignByRefParam(
                $statements_analyzer,
                $array_arg,
                $by_ref_type,
                $by_ref_type,
                $context,
                false,
            );
        }

        $context->inside_call = false;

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
        $array_arg = $args[0]->value;

        if (ExpressionAnalyzer::analyze(
            $statements_analyzer,
            $array_arg,
            $context,
        ) === false) {
            return false;
        }

        $array_size = null;

        $array_arg_type = $statements_analyzer->node_data->getType($array_arg);
        $array_type = $array_arg_type ? ArrayType::getOnlyArray($array_arg_type) : null;

        if ($array_type) {
            if ($generic_array_type = ArrayType::infer($array_type)) {
                $array_size = $generic_array_type->count;
            }

            if ($array_type instanceof TKeyedArray) {
                if ($array_type->is_list && isset($args[3])) {
                    $array_type = Type::getNonEmptyListAtomic($array_type->getGenericValueType());
                } else {
                    $array_type = $array_type->getGenericArrayType();
                }
            }

            if ($array_type instanceof TArray
                && $array_type->type_params[0]->hasInt()
                && !$array_type->type_params[0]->hasString()
            ) {
                if ($array_type instanceof TNonEmptyArray && isset($args[3])) {
                    $array_type = Type::getNonEmptyListAtomic($array_type->type_params[1]);
                } else {
                    $array_type = Type::getListAtomic($array_type->type_params[1]);
                }
            } elseif ($array_type instanceof TNonEmptyArray) {
                $array_type = isset($args[3])
                    ? new TNonEmptyArray($array_type->type_params)
                    // removing elements can leave none
                    : new TArray($array_type->type_params);
            }
        }
        // the array of a loop's first pass is not known yet: what it becomes is not an array of unknown items
        $unknown_array_type = $array_arg_type?->isNever() ? Type::getNever() : Type::getArray();
        $offset_arg = $args[1]->value;

        if (ExpressionAnalyzer::analyze(
            $statements_analyzer,
            $offset_arg,
            $context,
        ) === false) {
            return false;
        }

        $offset_arg_is_zero = false;

        if (($offset_arg_type = $statements_analyzer->node_data->getType($offset_arg))
            && $offset_arg_type->hasLiteralValue() && $offset_arg_type->isSingleLiteral()
        ) {
            $offset_literal_value = $offset_arg_type->getSingleLiteral()->value;
            $offset_arg_is_zero = is_numeric($offset_literal_value) && LiteralCast::toInt($offset_literal_value) === 0;
        }

        if (!isset($args[2])) {
            $spliced_type = $offset_arg_is_zero
                ? Type::getEmptyArray()
                : ($array_type ? new Union([$array_type]) : $unknown_array_type);

            AssignmentAnalyzer::assignByRefParam(
                $statements_analyzer,
                $array_arg,
                $spliced_type,
                $spliced_type,
                $context,
                false,
            );

            return null;
        }

        $length_arg = $args[2]->value;

        if (ExpressionAnalyzer::analyze(
            $statements_analyzer,
            $length_arg,
            $context,
        ) === false) {
            return false;
        }

        $cover_whole_arr = false;
        if ($offset_arg_is_zero && is_numeric($array_size)) {
            if (($length_arg_type = $statements_analyzer->node_data->getType($length_arg))
                && $length_arg_type->hasLiteralValue()
            ) {
                $length_min = null;
                if ($length_arg_type->isSingleLiteral()) {
                    $length_literal =  $length_arg_type->getSingleLiteral();
                    if ($length_literal->isNumericType()) {
                        $length_min = LiteralCast::toInt($length_literal->value);
                    }
                } else {
                    foreach ([
                        ...$length_arg_type->getLiteralStrings(),
                        ...$length_arg_type->getLiteralInts(),
                        ...$length_arg_type->getLiteralFloats(),
                    ] as $literal) {
                        if ($literal->isNumericType()
                            && ($literal_val = LiteralCast::toInt($literal->value)) !== null
                            && ((isset($length_min) && $length_min> $literal_val) || !isset($length_min))) {
                            $length_min = $literal_val;
                        }
                    }
                }
                $cover_whole_arr = isset($length_min) && $length_min>= $array_size;
            } elseif ($length_arg_type&& $length_arg_type->isNull()) {
                $cover_whole_arr = true;
            }
        }

        if (!isset($args[3])) {
            $spliced_type = $cover_whole_arr
                ? Type::getEmptyArray()
                : ($array_type ? new Union([$array_type]) : $unknown_array_type);

            AssignmentAnalyzer::assignByRefParam(
                $statements_analyzer,
                $array_arg,
                $spliced_type,
                $spliced_type,
                $context,
                false,
            );

            return null;
        }

        $replacement_arg = $args[3]->value;

        if (ExpressionAnalyzer::analyze(
            $statements_analyzer,
            $replacement_arg,
            $context,
        ) === false) {
            return false;
        }

        $context->inside_call = false;

        $replacement_arg_type = $statements_analyzer->node_data->getType($replacement_arg);

        if ($replacement_arg_type
            && $replacement_arg_type->hasString()
            && array_all(
                $replacement_arg_type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TString,
            )
        ) {
            $replacement_arg_type = new Union([
                new TArray([Type::getInt(), $replacement_arg_type]),
            ], ['parent_nodes' => $replacement_arg_type->parent_nodes]);

            $statements_analyzer->node_data->setType($replacement_arg, $replacement_arg_type);
        }

        if ($array_type
            && $replacement_arg_type
            && $replacement_arg_type->hasArray()
        ) {
            $replacement_array_type = $replacement_arg_type->getArray();

            if (($replacement_array_type_generic = ArrayType::infer($replacement_array_type))
                && $replacement_array_type_generic->count === 0
                && $cover_whole_arr) {
                $empty_array_type = Type::getEmptyArray();
                AssignmentAnalyzer::assignByRefParam(
                    $statements_analyzer,
                    $array_arg,
                    $empty_array_type,
                    $empty_array_type,
                    $context,
                    false,
                );

                return null;
            }

            if ($replacement_array_type instanceof TKeyedArray) {
                $replacement_array_type = $replacement_array_type->getGenericArrayType();
            }

            // the replacement values are inserted with new int keys
            if ($replacement_array_type instanceof TArray && !$replacement_array_type->isEmptyArray()) {
                $replacement_array_type = $replacement_array_type instanceof TNonEmptyArray
                    ? Type::getNonEmptyListAtomic($replacement_array_type->type_params[1])
                    : Type::getListAtomic($replacement_array_type->type_params[1]);
            }

            if ($replacement_array_type instanceof TClassStringMap) {
                $replacement_array_type = Type::getListAtomic(
                    ClassStringMapBoundReplacer::getValueType($replacement_array_type),
                );
            }

            // the array now holds the replacement values too
            $by_ref_type = TypeCombiner::combine([$array_type, $replacement_array_type]);

            if (($replacement_array_type instanceof TKeyedArray && $replacement_array_type->isNonEmpty())
                || $replacement_array_type instanceof TNonEmptyArray
            ) {
                $by_ref_type = new Union(array_map(
                    static fn(Atomic $atomic): Atomic => $atomic instanceof TArray
                        && !$atomic instanceof TNonEmptyArray
                        && !$atomic->isEmptyArray()
                            ? new TNonEmptyArray($atomic->type_params)
                            : $atomic,
                    $by_ref_type->getAtomicTypes(),
                ));
            }

            $by_ref_type = $by_ref_type->addParentNodes($replacement_arg_type->parent_nodes);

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

        $replacement_parent_nodes = $replacement_arg_type->parent_nodes ?? [];

        if ($array_type) {
            AssignmentAnalyzer::assignByRefParam(
                $statements_analyzer,
                $array_arg,
                new Union([$array_type]),
                new Union([$array_type], ['parent_nodes' => $replacement_parent_nodes]),
                $context,
                false,
            );
        } else {
            $default_array_type = $unknown_array_type;
            AssignmentAnalyzer::assignByRefParam(
                $statements_analyzer,
                $array_arg,
                $default_array_type,
                $default_array_type->setParentNodes($replacement_parent_nodes),
                $context,
                false,
            );
        }

        return null;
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
     * array_shift() and array_unshift() renumber the int keys, so an array with only int keys becomes a list of as
     * many items
     *
     * @psalm-pure
     */
    private static function renumberIntKeys(Atomic $type, int $max_shaped_array_size): Atomic
    {
        if (!$type instanceof TArray || !$type->type_params[0]->isInt(true)) {
            return $type;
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

                    if (!$array_properties) {
                        $array_atomic_types []= $array_atomic_type->fallback_params
                            ? Type::getListAtomic($array_atomic_type->fallback_params[1])
                            : Type::getEmptyArrayAtomic();
                    } else {
                        // the keys are renumbered
                        $array_atomic_types []= $array_atomic_type->setNextKey(null)->setProperties($array_properties);
                    }
                    continue;
                } elseif (!$is_array_shift && $array_atomic_type->is_list
                    && !$array_atomic_type->fallback_params
                    && !$context->inside_loop
                ) {
                    $array_properties = $array_atomic_type->properties;

                    array_pop($array_properties);

                    if (!$array_properties) {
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
                    if ($array_atomic_type->count === 1) {
                        $array_atomic_type = new TArray(
                            [
                                Type::getNever(),
                                Type::getNever(),
                            ],
                        );
                    } else {
                        $array_atomic_type = $array_atomic_type->setCount($array_atomic_type->count-1);
                    }
                } else {
                    $array_atomic_type = new TArray($array_atomic_type->type_params);
                }

                $array_atomic_types[] = $array_atomic_type;
            } elseif ($array_atomic_type instanceof TKeyedArray && $array_atomic_type->is_list) {
                if (!$context->inside_loop
                    && ($prop_count = $array_atomic_type->getMaxCount())
                    && $prop_count === $array_atomic_type->getMinCount()
                ) {
                    if ($prop_count === 1) {
                        $array_atomic_type = new TArray(
                            [
                                Type::getNever(),
                                Type::getNever(),
                            ],
                        );
                    } else {
                        $properties = $array_atomic_type->properties;
                        unset($properties[$prop_count-1]);
                        assert($properties !== []);
                        $array_atomic_type = $array_atomic_type->setProperties($properties);
                    }
                } else {
                    $array_atomic_type = Type::getListAtomic($array_atomic_type->getGenericValueType());
                }

                $array_atomic_types[] = $array_atomic_type;
            } else {
                $array_atomic_types[] = $array_atomic_type;
            }
        }

        if (!$array_atomic_types) {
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
        // several atomics may be arrays, which a Union would index by the same key
        return TypeCombiner::combine($array_atomic_types, $codebase);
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

            if ($item_type === null || $item_type->possibly_undefined) {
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
     */
    private static function checkClosureType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $method_id,
        Atomic &$closure_type,
        PhpParser\Node\Arg $closure_arg,
        int $min_closure_param_count,
        int $max_closure_param_count,
        array $array_arg_types,
        bool $check_functions,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if (!$closure_type instanceof TClosure) {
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

                return;
            }

            if (!$closure_arg->value instanceof PhpParser\Node\Scalar\String_
                && !$closure_arg->value instanceof PhpParser\Node\Expr\Array_
                && !$closure_arg->value instanceof PhpParser\Node\Expr\BinaryOp\Concat
            ) {
                return;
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

                        switch ($callable_fq_class_name) {
                            case 'self':
                            case 'static':
                            case 'parent':
                                $container_class = $statements_analyzer->getFQCLN();

                                if ($callable_fq_class_name === 'parent') {
                                    $container_class = $statements_analyzer->getParentFQCLN();
                                }

                                if (!$container_class) {
                                    continue 2;
                                }

                                $callable_fq_class_name = $container_class;
                        }

                        if (!$codebase->classOrInterfaceExists($callable_fq_class_name, null, $context)) {
                            return;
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
                    if (!$check_functions) {
                        continue;
                    }

                    if (!$codebase->functions->functionExists($statements_analyzer, $function_id)) {
                        continue;
                    }

                    if (InternalCallMapHandler::inCallMap($function_id)) {
                        $callmap_callables = InternalCallMapHandler::getCallablesFromCallMap($function_id);

                        if ($callmap_callables === null) {
                            throw new UnexpectedValueException('This should not happen');
                        }

                        $passing_callmap_callables = [];

                        foreach ($callmap_callables as $callmap_callable) {
                            $required_param_count = 0;

                            assert($callmap_callable->params !== null);

                            foreach ($callmap_callable->params as $i => $param) {
                                if (!$param->is_optional && !$param->is_variadic) {
                                    $required_param_count = $i + 1;
                                }
                            }

                            if ($required_param_count <= $max_closure_param_count) {
                                $passing_callmap_callables[] = $callmap_callable;
                            }
                        }

                        if ($passing_callmap_callables) {
                            foreach ($passing_callmap_callables as $passing_callmap_callable) {
                                $closure_types[] = $passing_callmap_callable;
                            }
                        } else {
                            $closure_types[] = $callmap_callables[0];
                        }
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
        } else {
            $closure_types = [&$closure_type];
        }

        foreach ($closure_types as &$closure_type) {
            if ($closure_type->params === null) {
                continue;
            }

            self::checkClosureTypeArgs(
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
        unset($closure_type);
    }

    /**
     * @param  TClosure|TCallable $closure_type
     * @param  array<int, TArray|null> $array_arg_types
     */
    private static function checkClosureTypeArgs(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $method_id,
        Atomic &$closure_type,
        PhpParser\Node\Arg $closure_arg,
        int $min_closure_param_count,
        int $max_closure_param_count,
        array $array_arg_types,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $closure_params = $closure_type->params;

        if ($closure_params === null) {
            throw new UnexpectedValueException('Closure params should not be null here');
        }

        $required_param_count = 0;

        foreach ($closure_params as $i => $param) {
            if (!$param->is_optional && !$param->is_variadic) {
                $required_param_count = $i + 1;
            }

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

        // a variadic parameter, or func_get_args(), takes any number of arguments
        $accepts_any_count = false;

        foreach ($closure_params as $param) {
            if ($param->is_variadic) {
                $accepts_any_count = true;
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

            return;
        }

        if ($required_param_count > $max_closure_param_count) {
            $argument_text = $max_closure_param_count === 1 ? 'one argument' : $max_closure_param_count . ' arguments';

            IssueBuffer::maybeAdd(
                new TooFewArguments(
                    'The callable passed to ' . $method_id . ' will be called with ' . $argument_text . ', expecting '
                        . $required_param_count,
                    new CodeLocation($statements_analyzer, $closure_arg),
                    $method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return;
        }

        // abandon attempt to validate closure params if we have an extra arg for ARRAY_FILTER
        if ($method_id === 'array_filter' && $max_closure_param_count > 1) {
            return;
        }

        $last_closure_param = $closure_params ? $closure_params[count($closure_params) - 1] : null;

        foreach ($array_arg_types as $i => $array_arg_type) {
            // every array beyond the parameters is passed to the variadic one
            $closure_param = $closure_params[$i]
                ?? ($last_closure_param !== null && $last_closure_param->is_variadic ? $last_closure_param : null);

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

            $params = $callable->params;
            $last_param = $params ? $params[count($params) - 1] : null;

            foreach ($input_types as $i => $input_type) {
                $param = $params[$i] ?? ($last_param !== null && $last_param->is_variadic ? $last_param : null);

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
            $first_type = $other_type = $any_type;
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

        return CallableTypeComparator::getCallableFromAtomic(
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
            $input_type->ignore_nullable_issues,
            $input_type->ignore_falsable_issues,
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
            $input_type->ignore_nullable_issues,
            $input_type->ignore_falsable_issues,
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
