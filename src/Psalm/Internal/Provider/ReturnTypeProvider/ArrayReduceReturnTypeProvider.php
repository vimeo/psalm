<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\PossiblyInvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function count;
use function explode;
use function in_array;
use function reset;
use function str_contains;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class ArrayReduceReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_reduce'];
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

        if (!isset($call_args[0]) || !isset($call_args[1])) {
            return Type::getMixed();
        }

        $codebase = $statements_source->getCodebase();

        $array_arg = $call_args[0]->value;
        $function_call_arg = $call_args[1]->value;

        $array_arg_type = $statements_source->node_data->getType($array_arg);
        $function_call_arg_type = $statements_source->node_data->getType($function_call_arg);

        if (!$array_arg_type || !$function_call_arg_type) {
            return Type::getMixed();
        }

        $array_arg_types = $array_arg_type->getAtomicTypes();

        $array_arg_atomic_type = null;
        $feeds_back = true;

        if (isset($array_arg_types['array'])
            && ($array_arg_types['array'] instanceof TArray
                || $array_arg_types['array'] instanceof TKeyedArray)
        ) {
            $array_arg_atomic_type = $array_arg_types['array'];

            // the callback is given what it returns only for an array that may have more than one element
            $feeds_back = !($array_arg_atomic_type instanceof TKeyedArray
                ? $array_arg_atomic_type->fallback_params === null && count($array_arg_atomic_type->properties) < 2
                : $array_arg_atomic_type->isEmptyArray()
                    || ($array_arg_atomic_type instanceof TNonEmptyArray && $array_arg_atomic_type->count === 1));

            if ($array_arg_atomic_type instanceof TKeyedArray) {
                $array_arg_atomic_type = $array_arg_atomic_type->getGenericArrayType();
            }
        }

        if (!isset($call_args[2])) {
            $reduce_return_type = new Union([new TNull()], [
                'ignore_nullable_issues' => true,
            ]);
        } else {
            $reduce_return_type = $statements_source->node_data->getType($call_args[2]->value);

            if (!$reduce_return_type) {
                return Type::getMixed();
            }

            if ($reduce_return_type->hasMixed()) {
                return Type::getMixed();
            }
        }

        $initial_type = $reduce_return_type;

        foreach ($function_call_arg_type->getAtomicTypes() as $callback) {
            if (($callback instanceof TClosure || $callback instanceof TCallable) && $callback->templates !== null) {
                return self::getGenericCallbacksReturnType(
                    $statements_source,
                    $function_call_arg_type,
                    $function_call_arg,
                    $initial_type,
                    $array_arg_atomic_type?->type_params[1],
                    $feeds_back,
                );
            }
        }

        $closure_types = $function_call_arg_type->getClosureTypes() ?: $function_call_arg_type->getCallableTypes();

        if ($closure_types) {
            $closure_atomic_type = reset($closure_types);

            $closure_return_type = $closure_atomic_type->return_type ?: Type::getMixed();

            if ($closure_return_type->isVoid()) {
                $closure_return_type = Type::getNull();
            }

            $reduce_return_type = Type::combineUnionTypes($closure_return_type, $reduce_return_type);

            if ($closure_atomic_type->params !== null) {
                if (count($closure_atomic_type->params) < 1) {
                    IssueBuffer::maybeAdd(
                        new InvalidArgument(
                            'The closure passed to array_reduce at least one parameter',
                            new CodeLocation($statements_source, $function_call_arg),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );

                    return Type::getMixed();
                }

                $carry_param = $closure_atomic_type->params[0];
                $item_param = $closure_atomic_type->params[1] ?? null;

                if ($carry_param->type
                    && (
                        !UnionTypeComparator::isContainedBy(
                            $codebase,
                            $initial_type,
                            $carry_param->type,
                        )
                        || (
                            !$reduce_return_type->hasMixed()
                                && !UnionTypeComparator::isContainedBy(
                                    $codebase,
                                    $reduce_return_type,
                                    $carry_param->type,
                                )
                            )
                        )
                ) {
                    IssueBuffer::maybeAdd(
                        new InvalidArgument(
                            'The first param of the closure passed to array_reduce must take '
                                . $reduce_return_type . ' but only accepts ' . $carry_param->type,
                            $carry_param->type_location
                                ?: new CodeLocation($statements_source, $function_call_arg),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );

                    return Type::getMixed();
                }

                if ($item_param
                    && $item_param->type
                    && $array_arg_atomic_type
                    && !$array_arg_atomic_type->type_params[1]->hasMixed()
                    && !UnionTypeComparator::isContainedBy(
                        $codebase,
                        $array_arg_atomic_type->type_params[1],
                        $item_param->type,
                    )
                ) {
                    IssueBuffer::maybeAdd(
                        new InvalidArgument(
                            'The second param of the closure passed to array_reduce must take '
                                . $array_arg_atomic_type->type_params[1] . ' but only accepts ' . $item_param->type,
                            $item_param->type_location
                                ?: new CodeLocation($statements_source, $function_call_arg),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );

                    return Type::getMixed();
                }
            }

            return $reduce_return_type;
        }

        if ($function_call_arg instanceof PhpParser\Node\Scalar\String_
            || $function_call_arg instanceof PhpParser\Node\Expr\Array_
            || $function_call_arg instanceof PhpParser\Node\Expr\BinaryOp\Concat
        ) {
            $mapping_function_ids = CallAnalyzer::getFunctionIdsFromCallableArg(
                $statements_source,
                $function_call_arg,
            );

            $call_map = InternalCallMapHandler::getCallMap();

            foreach ($mapping_function_ids as $mapping_function_id) {
                $mapping_function_id_parts = explode('&', $mapping_function_id);

                $part_match_found = false;

                foreach ($mapping_function_id_parts as $mapping_function_id_part) {
                    $call_map_return_type = $call_map[$mapping_function_id_part][0]
                        ?? $call_map[$mapping_function_id_part][-1]
                        ?? null;
                    if ($call_map_return_type !== null) {
                        if ($call_map_return_type) {
                            $mapped_function_return =
                                Type::parseString($call_map_return_type);

                            $reduce_return_type = Type::combineUnionTypes(
                                $reduce_return_type,
                                $mapped_function_return,
                            );

                            $part_match_found = true;
                        }
                    } elseif ($mapping_function_id_part) {
                        if (str_contains($mapping_function_id_part, '::')) {
                            if ($mapping_function_id_part[0] === '$') {
                                $mapping_function_id_part = substr($mapping_function_id_part, 1);
                            }

                            [$callable_fq_class_name, $method_name] = explode('::', $mapping_function_id_part);

                            if (in_array($callable_fq_class_name, ['self', 'static'], true)) {
                                $callable_fq_class_name = $statements_source->getFQCLN();
                                if ($callable_fq_class_name === null) {
                                    continue;
                                }
                            }

                            if ($callable_fq_class_name === 'parent') {
                                continue;
                            }

                            $method_id = new MethodIdentifier(
                                $callable_fq_class_name,
                                strtolower($method_name),
                            );

                            if (!$codebase->methodExists(
                                $method_id,
                                !$context->collect_initializations
                                    ? $context->calling_method_id
                                    : null,
                                $codebase->collect_locations
                                    ? new CodeLocation(
                                        $statements_source,
                                        $function_call_arg,
                                    ) : null,
                                null,
                                $statements_source->getFilePath(),
                            )) {
                                continue;
                            }

                            $part_match_found = true;

                            $self_class = 'self';

                            $return_type = $codebase->getMethodReturnType(
                                $method_id,
                                $self_class,
                            ) ?? Type::getMixed();
                        } else {
                            if (!$codebase->functions->functionExists(
                                $statements_source,
                                strtolower($mapping_function_id_part),
                            )
                            ) {
                                return Type::getMixed();
                            }

                            $part_match_found = true;

                            $function_storage = $codebase->functions->getStorage(
                                $statements_source,
                                strtolower($mapping_function_id_part),
                            );

                            $return_type = $function_storage->return_type ?: Type::getMixed();
                        }

                        $reduce_return_type = Type::combineUnionTypes($reduce_return_type, $return_type);
                    }
                }

                if ($part_match_found === false) {
                    return Type::getMixed();
                }
            }

            return $reduce_return_type;
        }

        return Type::getMixed();
    }

    /**
     * What array_reduce() returns when a callback it may be given is generic: what any of the callbacks it may be
     * given makes of the array, see reduce()
     */
    private static function getGenericCallbacksReturnType(
        StatementsAnalyzer $statements_source,
        Union $callback_type,
        PhpParser\Node\Expr $callback_arg,
        Union $initial_type,
        ?Union $element_type,
        bool $feeds_back,
    ): Union {
        $codebase = $statements_source->getCodebase();

        if ($element_type?->hasMixed()) {
            $element_type = null;
        }

        $reduce_return_type = null;
        $rejection = null;
        $rejections = 0;
        $callbacks = 0;

        foreach ($callback_type->getAtomicTypes() as $callback) {
            if (!$callback instanceof TClosure && !$callback instanceof TCallable) {
                continue;
            }

            $callbacks++;
            $callback_return_type = self::reduce($codebase, $callback, $initial_type, $element_type, $feeds_back);

            if ($callback_return_type instanceof Union) {
                $reduce_return_type = Type::combineUnionTypes($reduce_return_type, $callback_return_type);
            } else {
                $rejection ??= $callback_return_type;
                $rejections++;
            }
        }

        if ($rejection !== null) {
            $location = new CodeLocation($statements_source, $callback_arg);

            IssueBuffer::maybeAdd(
                $rejections === $callbacks
                    ? new InvalidArgument($rejection, $location)
                    : new PossiblyInvalidArgument($rejection, $location),
                $statements_source->getSuppressedIssues(),
            );
        }

        return $reduce_return_type ?? Type::getMixed();
    }

    /**
     * What array_reduce() returns with one callback, or why it can't be given it. The callback is called with the
     * initial value for the carry, then, if the array may have more elements, with what it returns too, until that
     * adds nothing to the carry. Past a budget of calls, the templates the carry infers stand for their bounds.
     */
    private static function reduce(
        Codebase $codebase,
        TClosure|TCallable $callback,
        Union $initial_type,
        ?Union $element_type,
        bool $feeds_back,
    ): Union|string {
        $carry_type = $initial_type;
        $return_type = Type::getNever();

        for ($call = 0; $call < 5; $call++) {
            $call_return_type = self::callCallback($codebase, $callback, $carry_type, $element_type);

            if (!$call_return_type instanceof Union) {
                return $call_return_type;
            }

            $return_type = Type::combineUnionTypes($return_type, $call_return_type);

            if (!$feeds_back || UnionTypeComparator::isContainedBy($codebase, $call_return_type, $carry_type)) {
                return Type::combineUnionTypes($initial_type, $return_type);
            }

            $carry_type = Type::combineUnionTypes($carry_type, $call_return_type);
        }

        // past the budget, the carry is any type the templates allow
        $instance = $callback;

        if ($callback->templates !== null) {
            $instance = CallableTemplates::instantiateAtBounds($codebase, $callback);
            $instance = CallableTemplates::instantiate(
                $codebase,
                $callback,
                [$instance->params[0]->type ?? null, $element_type],
            ) ?? $instance;
        }

        $bounds_return_type = self::getCallbackReturnType($instance);

        return Type::combineUnionTypes(
            $initial_type,
            UnionTypeComparator::isContainedBy($codebase, $return_type, $bounds_return_type)
                ? $bounds_return_type
                : Type::combineUnionTypes($return_type, $bounds_return_type),
        );
    }

    /**
     * What a callback of array_reduce() returns when it is called with a carry and an element of the given types, or
     * why it can't be
     */
    private static function callCallback(
        Codebase $codebase,
        TClosure|TCallable $callback,
        Union $carry_type,
        ?Union $element_type,
    ): Union|string {
        if ($callback->params === null) {
            return self::getCallbackReturnType($callback);
        }

        if (!isset($callback->params[0])) {
            return 'The closure passed to array_reduce at least one parameter';
        }

        $instance = $callback;

        if ($callback->templates === null) {
            $carry_param_type = $callback->params[0]->type;
            $element_param_type = $callback->params[1]->type ?? null;
            $accepts_carry = $carry_param_type === null
                || UnionTypeComparator::isContainedBy($codebase, $carry_type, $carry_param_type);
            $accepts_element = $element_type === null
                || $element_param_type === null
                || UnionTypeComparator::isContainedBy($codebase, $element_type, $element_param_type);
        } else {
            $instance = CallableTemplates::instantiate($codebase, $callback, [$carry_type, $element_type]);

            if ($instance !== null) {
                return self::getCallbackReturnType($instance);
            }

            $accepts_carry = CallableTemplates::instantiate($codebase, $callback, [$carry_type, null]) !== null;
            $accepts_element = false;
            $instance = CallableTemplates::instantiateAtBounds($codebase, $callback);
            $carry_param_type = $instance->params[0]->type ?? null;
            $element_param_type = $instance->params[1]->type ?? null;
        }

        if (!$accepts_carry) {
            return 'The first param of the closure passed to array_reduce must take ' . $carry_type->getId()
                . ' but only accepts ' . ($carry_param_type?->getId() ?? 'mixed');
        }

        if (!$accepts_element) {
            return 'The second param of the closure passed to array_reduce must take '
                . ($element_type?->getId() ?? 'mixed')
                . ' but only accepts ' . ($element_param_type?->getId() ?? 'mixed');
        }

        return self::getCallbackReturnType($instance);
    }

    /** @psalm-pure */
    private static function getCallbackReturnType(TClosure|TCallable $callback): Union
    {
        $return_type = $callback->return_type ?? Type::getMixed();

        return $return_type->isVoid() ? Type::getNull() : $return_type;
    }
}
