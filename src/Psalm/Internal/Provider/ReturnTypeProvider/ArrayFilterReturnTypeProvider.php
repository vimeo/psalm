<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Exception\ComplicatedExpressionException;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\InvalidReturnType;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\VirtualArg;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_any;
use function array_filter;
use function array_map;
use function array_slice;
use function count;
use function is_int;
use function is_string;
use function reset;
use function spl_object_id;

use const ARRAY_FILTER_USE_BOTH;
use const ARRAY_FILTER_USE_KEY;

/**
 * @internal
 */
final class ArrayFilterReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_filter'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        $context = $event->getContext();
        if (!$statements_source instanceof StatementsAnalyzer
            || !$call_args
        ) {
            return Type::getMixed();
        }

        $fallback = Type::getArrayAtomic();
        $array_arg = $call_args[0]->value ?? null;
        if (!$array_arg) {
            $first_arg_array = $fallback;
        } else {
            $first_arg_type = $statements_source->node_data->getType($array_arg);
            if (!$first_arg_type || $first_arg_type->hasMixed()) {
                $first_arg_array = $fallback;
            } else {
                $first_arg_array = $first_arg_type->hasType('array')
                                   && (($array_atomic_type = $first_arg_type->getArray()) instanceof TArray
                                       || $array_atomic_type instanceof TKeyedArray)
                    ? $array_atomic_type
                    : $fallback;
            }
        }

        if ($first_arg_array instanceof TArray) {
            $inner_type = $first_arg_array->type_params[1];
            $key_type = $first_arg_array->type_params[0];
        } else {
            $inner_type = $first_arg_array->getGenericValueType();
            $key_type = $first_arg_array->getGenericKeyType();

            if (!isset($call_args[1]) && $first_arg_array->fallback_params === null) {
                $filtered_shapes = [];

                // each shape keeps its own keys
                foreach ($first_arg_array->getDisjointShapes() as $shape) {
                    $new_properties = array_filter(
                        array_map(
                            static function ($keyed_type) use ($statements_source, $context) {
                                $prev_keyed_type = $keyed_type;

                                $keyed_type = AssertionReconciler::reconcile(
                                    new Truthy(),
                                    $keyed_type,
                                    '',
                                    $statements_source,
                                    $context->inside_loop,
                                    [],
                                    null,
                                    $statements_source->getSuppressedIssues(),
                                );

                                return $keyed_type->setPossiblyUndefined(!$prev_keyed_type->isAlwaysTruthy());
                            },
                            $shape->properties,
                        ),
                        static fn($keyed_type) => !$keyed_type->isNever(),
                    );

                    $filtered_shapes[] = $new_properties
                        ? TKeyedArray::make(
                            $new_properties,
                            null,
                            $shape->fallback_params,
                            $shape->is_list && count($shape->properties) === 1,
                        )
                        : Type::getEmptyArrayAtomic();
                }

                return TypeCombiner::combine($filtered_shapes, $statements_source->getCodebase());
            }
        }

        if (!isset($call_args[1])) {
            $inner_type = AssertionReconciler::reconcile(
                new Truthy(),
                $inner_type,
                '',
                $statements_source,
                $context->inside_loop,
                [],
                null,
                $statements_source->getSuppressedIssues(),
            );

            if ($first_arg_array instanceof TKeyedArray
                && $first_arg_array->is_list
                && $key_type->isSingleIntLiteral()
                && $key_type->getSingleIntLiteral()->value === 0
            ) {
                return Type::getList(
                    $inner_type,
                );
            }

            if ($key_type->getLiteralStrings()) {
                $key_type = $key_type->getBuilder()->addType(new TString)->freeze();
            }

            if ($key_type->getLiteralInts()) {
                $key_type = $key_type->getBuilder()->addType(new TInt)->freeze();
            }

            if ($inner_type->isUnionEmpty()) {
                return Type::getEmptyArray();
            }

            return new Union([
                new TArray([
                    $key_type,
                    $inner_type,
                ]),
            ]);
        }

        if (!isset($call_args[2])) {
            $function_call_arg = $call_args[1];

            $mapping_function_ids = self::getPredicateFunctionIds($statements_source, $context, $function_call_arg);

            if ($mapping_function_ids !== null) {
                if ($array_arg && $mapping_function_ids) {
                    $assertions = [];

                    // Deterministic discriminator (see ArrayMapReturnTypeProvider) so the synthetic offset
                    // variable — and the taint-graph nodes derived from it — stay stable across runs/threads.
                    $fake_var_discriminator = $function_call_arg->getStartFilePos();
                    $extended_var_id = ExpressionIdentifier::getExtendedVarId(
                        $array_arg,
                        null,
                        $statements_source,
                    );

                    $fake_array_args = array_slice($call_args, 0, 1);

                    // an array that is not a variable (a call) is stood in for by one, so its offsets can be asserted
                    $array_arg_type = $statements_source->node_data->getType($array_arg);

                    if ($extended_var_id === null && $array_arg_type) {
                        $fake_array_var_name = "__fake_{$fake_var_discriminator}_array_var__";
                        $context->vars_in_scope['$' . $fake_array_var_name] = $array_arg_type;
                        $fake_array_args = [new VirtualArg(
                            new VirtualVariable($fake_array_var_name, $array_arg->getAttributes()),
                            false,
                            false,
                            $call_args[0]->getAttributes(),
                        )];
                        $extended_var_id = '$' . $fake_array_var_name;
                    }

                    ArrayMapReturnTypeProvider::getReturnTypeFromMappingIds(
                        $statements_source,
                        $mapping_function_ids,
                        $context,
                        $function_call_arg,
                        $fake_array_args,
                        $assertions,
                        $fake_var_discriminator,
                    );

                    $assertion_id = $extended_var_id . "[\$__fake_{$fake_var_discriminator}_offset_var__]";

                    $inner_type = self::narrowByAssertions(
                        $statements_source,
                        self::getPredicateAssertions(
                            $statements_source,
                            $function_call_arg,
                            $mapping_function_ids,
                            $assertions ?? [],
                            $assertion_id,
                        ),
                        '$inner_type',
                        $inner_type,
                        new CodeLocation($statements_source, $function_call_arg->value),
                    );

                    ArrayMapReturnTypeProvider::cleanContext($context, $fake_var_discriminator);
                }
            } elseif (($function_call_arg->value instanceof PhpParser\Node\Expr\Closure
                    || $function_call_arg->value instanceof PhpParser\Node\Expr\ArrowFunction)
                && ($second_arg_type = $statements_source->node_data->getType($function_call_arg->value))
                && ($closure_types = $second_arg_type->getClosureTypes())
            ) {
                $closure_atomic_type = reset($closure_types);
                $closure_return_type = $closure_atomic_type->return_type ?: Type::getMixed();

                if ($closure_return_type->isVoid()) {
                    IssueBuffer::maybeAdd(
                        new InvalidReturnType(
                            'No return type could be found in the closure passed to array_filter',
                            $event->getCodeLocation(),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );

                    return Type::getArray();
                }

                $inner_type = self::narrowByPredicate(
                    $statements_source,
                    $context,
                    $function_call_arg,
                    $inner_type,
                    0,
                    false,
                    true,
                );
            }

            return new Union([
                new TArray([
                    $key_type,
                    $inner_type,
                ]),
            ]);
        }

        $mode_type = $statements_source->node_data->getType($call_args[2]->value);
        $mode = $mode_type && $mode_type->isSingleIntLiteral() ? $mode_type->getSingleIntLiteral()->value : null;

        if ($mode === ARRAY_FILTER_USE_KEY) {
            $key_type = self::narrowKeyByPredicate($statements_source, $context, $call_args[1], $key_type, 0, true);

            // the values of the keys of a shape the callback rejects are not in the result
            if ($first_arg_array instanceof TKeyedArray && $first_arg_array->fallback_params === null) {
                $kept_value_types = [];

                foreach ($first_arg_array->properties as $key => $property_type) {
                    $key_atomic = is_int($key) ? new TLiteralInt($key) : Type::getAtomicStringFromLiteral($key);

                    if (UnionTypeComparator::isContainedBy(
                        $statements_source->getCodebase(),
                        new Union([$key_atomic]),
                        $key_type,
                    )) {
                        $kept_value_types[] = $property_type->setPossiblyUndefined(false);
                    }
                }

                $inner_type = $kept_value_types
                    ? Type::combineUnionTypeArray($kept_value_types, $statements_source->getCodebase())
                    : Type::getNever();
            }
        } elseif ($mode === ARRAY_FILTER_USE_BOTH) {
            $callback = $call_args[1];
            $inner_type = self::narrowByPredicate(
                $statements_source,
                $context,
                $callback,
                $inner_type,
                0,
                false,
                false,
            );
            $key_type = self::narrowKeyByPredicate($statements_source, $context, $callback, $key_type, 1, false);
        }

        if ($inner_type->isUnionEmpty() || $inner_type->isNever() || $key_type->isNever()) {
            return Type::getEmptyArray();
        }

        return new Union([
            new TArray([
                $key_type,
                $inner_type,
            ]),
        ]);
    }

    /**
     * The functions a callback names (`'is_int'`, `is_int(...)`, a variable holding such names), an empty list when
     * they can't be known, and null when the callback is of another kind
     *
     * @return list<string>|null
     */
    private static function getPredicateFunctionIds(
        StatementsAnalyzer $statements_source,
        Context $context,
        PhpParser\Node\Arg $function_call_arg,
    ): ?array {
        $callable_extended_var_id = ExpressionIdentifier::getExtendedVarId(
            $function_call_arg->value,
            null,
            $statements_source,
        );

        $mapping_function_ids = [];
        if ($callable_extended_var_id) {
            $possibly_function_ids = $context->vars_in_scope[$callable_extended_var_id] ?? null;
            // @todo for array callables
            if ($possibly_function_ids && $possibly_function_ids->allStringLiterals()) {
                foreach ($possibly_function_ids->getLiteralStrings() as $atomic) {
                    $mapping_function_ids[] = $atomic->value;
                }
            }
        }

        if ($function_call_arg->value instanceof PhpParser\Node\Expr\CallLike
            && $function_call_arg->value->isFirstClassCallable()
        ) {
            $mapping_function_ids = CallAnalyzer::getFunctionIdsFromFirstClassCallable(
                $statements_source,
                $function_call_arg->value,
            );
        }

        if (!$function_call_arg->value instanceof PhpParser\Node\Scalar\String_
            && !$function_call_arg->value instanceof PhpParser\Node\Expr\Array_
            && !$function_call_arg->value instanceof PhpParser\Node\Expr\BinaryOp\Concat
            && $mapping_function_ids === []
        ) {
            return null;
        }

        if ($mapping_function_ids === []) {
            $mapping_function_ids = CallAnalyzer::getFunctionIdsFromCallableArg(
                $statements_source,
                $function_call_arg->value,
            );
        }

        return $mapping_function_ids;
    }

    /**
     * What each function the callback may be asserts on its argument, null for one that asserts nothing
     *
     * @param list<string> $mapping_function_ids
     * @param list<array<string, array<array<int, Assertion>>>> $assertions
     * @return list<array<array<int, Assertion>>|null>
     * @psalm-capabilities read-props
     */
    private static function getPredicateAssertions(
        StatementsAnalyzer $statements_source,
        PhpParser\Node\Arg $function_call_arg,
        array $mapping_function_ids,
        array $assertions,
        string $assertion_id,
    ): array {
        $predicate_assertions = [];

        foreach ($assertions as $function_assertions) {
            $predicate_assertions[] = $function_assertions[$assertion_id] ?? null;
        }

        $receiver = null;

        if ($function_call_arg->value instanceof PhpParser\Node\Expr\MethodCall) {
            $receiver = $function_call_arg->value->var;
        } elseif ($function_call_arg->value instanceof PhpParser\Node\Expr\Array_) {
            $receiver = $function_call_arg->value->items[0]->value ?? null;
        }

        $receiver_type = $receiver ? $statements_source->node_data->getType($receiver) : null;

        $receiver_types = $receiver_type
            ? array_filter($receiver_type->getAtomicTypes(), static fn(Atomic $type): bool => !$type instanceof TNull)
            : [];

        // the method of a template or of an `object` has no id, so what it asserts is not known
        if (count($mapping_function_ids) < count($receiver_types)) {
            $predicate_assertions[] = null;
        }

        return $predicate_assertions;
    }

    /**
     * The type of the values at least one of the predicates can accept
     *
     * @param list<array<array<int, Assertion>>|null> $predicate_assertions
     * @param CodeLocation|null $location where to report predicates that accept no value, or a single one that
     *                                    accepts them all
     */
    private static function narrowByAssertions(
        StatementsAnalyzer $statements_source,
        array $predicate_assertions,
        string $var_id,
        Union $type,
        ?CodeLocation $location,
    ): Union {
        $codebase = $statements_source->getCodebase();
        $narrowed_type = null;
        $last_assertions = [];

        foreach ($predicate_assertions as $assertions) {
            if ($assertions === null) {
                return $type;
            }

            $last_assertions = $assertions;
        }

        if (count($predicate_assertions) > 1) {
            foreach ($predicate_assertions as $assertions) {
                $predicate_type = self::reconcile($statements_source, $assertions ?? [], $var_id, $type, null);

                // a predicate that can't hold gives the type it asserts, which is none of the values
                if (!$predicate_type->isNever()
                    && UnionTypeComparator::canExpressionTypesBeIdentical(
                        $codebase,
                        $predicate_type,
                        ArrayAnalyzer::addHiddenIntKey($type),
                    )
                ) {
                    $narrowed_type = Type::combineUnionTypes($narrowed_type, $predicate_type, $codebase);
                }
            }
        }

        return $narrowed_type ?? self::reconcile($statements_source, $last_assertions, $var_id, $type, $location);
    }

    /**
     * @param array<array<int, Assertion>> $assertions
     */
    private static function reconcile(
        StatementsAnalyzer $statements_source,
        array $assertions,
        string $var_id,
        Union $type,
        ?CodeLocation $location,
    ): Union {
        $changed_var_ids = [];
        $keyed_assertions = [$var_id => $assertions];

        [$reconciled_types, $_] = Reconciler::reconcileKeyedTypes(
            $keyed_assertions,
            $keyed_assertions,
            [$var_id => $type],
            [],
            $changed_var_ids,
            [$var_id => true],
            $statements_source,
            $statements_source->getTemplateTypeMap() ?: [],
            false,
            $location,
        );

        return $reconciled_types[$var_id] ?? $type;
    }

    /**
     * The type of the keys narrowed to those for which the callback can return true. A string key type also stands for
     * the ints it may hide: it is kept when the callback accepts them.
     */
    private static function narrowKeyByPredicate(
        StatementsAnalyzer $statements_source,
        Context $context,
        PhpParser\Node\Arg $function_call_arg,
        Union $key_type,
        int $param_offset,
        bool $allow_function_ids,
    ): Union {
        $read_key_type = ArrayAnalyzer::getReadKeyType($key_type);
        $narrowed_type = self::narrowByPredicate(
            $statements_source,
            $context,
            $function_call_arg,
            $read_key_type,
            $param_offset,
            $allow_function_ids,
            false,
        );

        return $read_key_type->from_array_key && $narrowed_type->hasInt() ? $key_type : $narrowed_type;
    }

    /**
     * The type narrowed to the values for which the callback, given them at the parameter offset, can return true;
     * impossible or redundant conditions are reported only when asked
     */
    public static function narrowByPredicate(
        StatementsAnalyzer $statements_source,
        Context $context,
        PhpParser\Node\Arg $function_call_arg,
        Union $type,
        int $param_offset,
        bool $allow_function_ids,
        bool $report_issues,
    ): Union {
        $predicate_assertions = [null];
        $location = new CodeLocation($statements_source, $function_call_arg->value);

        $mapping_function_ids = $allow_function_ids
            ? self::getPredicateFunctionIds($statements_source, $context, $function_call_arg)
            : null;

        if ($mapping_function_ids !== null && $mapping_function_ids !== []) {
            // the values are stood in for by an array holding them, whose offsets the callback is asserted on
            $fake_var_discriminator = $function_call_arg->getStartFilePos();
            $fake_array_var_name = "__fake_{$fake_var_discriminator}_array_var__";
            $context->vars_in_scope['$' . $fake_array_var_name] = new Union([
                new TArray([Type::getArrayKey(), $type]),
            ]);

            $mapping_assertions = [];

            // the call only provides the assertions, the issues of the real call are reported separately
            IssueBuffer::startRecording();
            ArrayMapReturnTypeProvider::getReturnTypeFromMappingIds(
                $statements_source,
                $mapping_function_ids,
                $context,
                $function_call_arg,
                [new VirtualArg(
                    new VirtualVariable($fake_array_var_name, $function_call_arg->getAttributes()),
                    false,
                    false,
                    $function_call_arg->getAttributes(),
                )],
                $mapping_assertions,
                $fake_var_discriminator,
            );
            IssueBuffer::clearRecordingLevel();
            IssueBuffer::stopRecording();

            $predicate_assertions = self::getPredicateAssertions(
                $statements_source,
                $function_call_arg,
                $mapping_function_ids,
                $mapping_assertions ?? [],
                '$' . $fake_array_var_name . "[\$__fake_{$fake_var_discriminator}_offset_var__]",
            );

            ArrayMapReturnTypeProvider::cleanContext($context, $fake_var_discriminator);
        } elseif ($function_call_arg->value instanceof PhpParser\Node\Expr\Closure
            || $function_call_arg->value instanceof PhpParser\Node\Expr\ArrowFunction
        ) {
            /** @var list<PhpParser\Node\Stmt> */
            $function_call_stmts = $function_call_arg->value->getStmts();
            $param = $function_call_arg->value->params[$param_offset] ?? null;
            $stmt = $function_call_stmts[0] ?? null;

            if (count($function_call_stmts) === 1
                && $param !== null
                && !$param->variadic
                && $param->var instanceof PhpParser\Node\Expr\Variable
                && is_string($param->var->name)
                && $stmt instanceof PhpParser\Node\Stmt\Return_
                && $stmt->expr
                && !self::isVariableWritten($statements_source, $stmt->expr, $param->var->name)
            ) {
                $cond_object_id = spl_object_id($stmt->expr);

                try {
                    $filter_clauses = FormulaGenerator::getFormula(
                        $cond_object_id,
                        $cond_object_id,
                        $stmt->expr,
                        $context->self,
                        $statements_source,
                        $statements_source->getCodebase(),
                    );
                } catch (ComplicatedExpressionException) {
                    $filter_clauses = [];
                }

                $predicate_assertions = [
                    Algebra::getTruthsFromFormula($filter_clauses, $cond_object_id)
                        ['$' . $param->var->name] ?? null,
                ];
                $location = new CodeLocation($statements_source, $stmt);
            }
        }

        return self::narrowByAssertions(
            $statements_source,
            $predicate_assertions,
            '$filtered',
            $type,
            $report_issues ? $location : null,
        );
    }

    /**
     * Whether evaluating the expression can change the variable, which then no longer holds what the callback was given
     */
    private static function isVariableWritten(
        StatementsAnalyzer $statements_source,
        PhpParser\Node\Expr $expr,
        string $var_name,
    ): bool {
        return array_any(
            FormulaGenerator::getWrittenExprs([$expr], false, $statements_source->node_data),
            static fn(PhpParser\Node\Expr|string $written): bool => $written instanceof PhpParser\Node\Expr\Variable
                && $written->name === $var_name,
        );
    }
}
