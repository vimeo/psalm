<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ParamsProvider;

use Override;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\InvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\FunctionParamsProviderEvent;
use Psalm\Plugin\EventHandler\FunctionParamsProviderInterface;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

use function array_all;
use function array_keys;
use function in_array;
use function is_string;

use const SORT_ASC;
use const SORT_DESC;
use const SORT_FLAG_CASE;
use const SORT_NATURAL;
use const SORT_NUMERIC;
use const SORT_REGULAR;
use const SORT_STRING;

/**
 * @internal
 */
final class ArrayMultisortParamsProvider implements FunctionParamsProviderInterface
{
    /**
     * The value of `SORT_LOCALE_STRING`, which is deprecated since PHP 8.6: reading it would emit a deprecation.
     */
    private const SORT_LOCALE_STRING = 5;

    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return [
            'array_multisort',
        ];
    }

    /**
     * @return ?list<FunctionLikeParameter>
     */
    #[Override]
    public static function getFunctionParams(FunctionParamsProviderEvent $event): ?array
    {
        $call_args = $event->getCallArgs();
        if (!isset($call_args[0])) {
            return null;
        }

        $statements_source = $event->getStatementsSource();
        if (!($statements_source instanceof StatementsAnalyzer)) {
            // this is practically impossible
            // but the type in the caller is parent type StatementsSource
            // even though all callers provide StatementsAnalyzer
            return null;
        }

        return self::getArgumentParams($event, $statements_source, $call_args)
            ?? self::getFallbackParams($event, $statements_source, $call_args[0]);
    }

    /**
     * The type of an array once it is sorted: the values under integer keys are under others
     */
    private static function getSortedType(Union $type): Union
    {
        $sorted_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TKeyedArray) {
                $sorted_types[] = $atomic_type;

                continue;
            }

            if ($atomic_type->is_list) {
                $value_type = $atomic_type->getGenericValueType();
                $sorted_types[] = $atomic_type->isNonEmpty()
                    ? Type::getNonEmptyListAtomic($value_type)
                    : Type::getListAtomic($value_type);

                continue;
            }

            if (array_all(array_keys($atomic_type->properties), static fn(int|string $key): bool => is_string($key))) {
                $sorted_types[] = $atomic_type;

                continue;
            }

            $type_params = [
                Type::combineUnionTypes($atomic_type->getGenericKeyType(), Type::getInt()),
                $atomic_type->getGenericValueType(),
            ];
            $sorted_types[] = $atomic_type->isNonEmpty() ? new TNonEmptyArray($type_params) : new TArray($type_params);
        }

        return TypeCombiner::combine($sorted_types)->setParentNodes($type->parent_nodes);
    }

    /**
     * @param list<Arg> $call_args
     * @return ?list<FunctionLikeParameter> null when an argument cannot be told apart
     */
    private static function getArgumentParams(
        FunctionParamsProviderEvent $event,
        StatementsAnalyzer $statements_source,
        array $call_args,
    ): ?array {
        $code_location = $event->getCodeLocation();
        $params = [];
        $previous_param = false;
        $last_array_index = 0;
        $last_by_ref_index = -1;
        $first_non_ref_index_after_by_ref = -1;
        foreach ($call_args as $key => $call_arg) {
            if ($call_arg->unpack) {
                return null;
            }

            $param_type = SimpleTypeInferer::infer(
                $statements_source->getCodebase(),
                $statements_source->node_data,
                $call_arg->value,
                $statements_source->getAliases(),
                $statements_source,
            );

            if (!$param_type && $call_arg->value instanceof ConstFetch) {
                $param_type = ConstFetchAnalyzer::getConstType(
                    $statements_source,
                    $call_arg->value->name->toString(),
                    true,
                    $event->getContext(),
                );
            }

            // @todo currently assumes any function calls are for array types not for sort order/flags
            // actually need to check the return type
            // which isn't possible atm due to https://github.com/vimeo/psalm/issues/8905
            if (!$param_type && ($call_arg->value instanceof FuncCall || $call_arg->value instanceof MethodCall)) {
                if ($first_non_ref_index_after_by_ref < $last_by_ref_index) {
                    $first_non_ref_index_after_by_ref = $key;
                }

                $last_array_index = $key;
                $previous_param = 'array';
                $params[] = new FunctionLikeParameter(
                    'array' . ($last_array_index + 1),
                    // function calls will not be used by reference
                    false,
                    Type::getArray(),
                    $key === 0 ? Type::getArray() : null,
                );

                continue;
            }

            $extended_var_id = null;
            if (!$param_type) {
                $extended_var_id = ExpressionIdentifier::getExtendedVarId(
                    $call_arg->value,
                    null,
                    $statements_source,
                );

                if ($extended_var_id === null) {
                    return null;
                }

                $param_type = $event->getContext()->vars_in_scope[$extended_var_id] ?? null;
            }

            if (!$param_type) {
                return null;
            }

            if ($key === 0 && !$param_type->isArray()) {
                return null;
            }

            if ($param_type->isArray() && $extended_var_id) {
                $last_by_ref_index = $key;
                $last_array_index = $key;
                $previous_param = 'array';
                $param = new FunctionLikeParameter(
                    'array' . ($last_array_index + 1),
                    true,
                    $param_type,
                    $key === 0 ? Type::getArray() : null,
                );
                $param->out_type = self::getSortedType($param_type);
                $params[] = $param;

                continue;
            }

            if ($param_type->allIntLiterals()) {
                $sort_order = [
                    SORT_ASC,
                    SORT_DESC,
                ];

                $sort_flags = [
                    SORT_REGULAR,
                    SORT_NUMERIC,
                    SORT_STRING,
                    self::SORT_LOCALE_STRING,
                    SORT_NATURAL,
                    SORT_STRING|SORT_FLAG_CASE,
                    SORT_NATURAL|SORT_FLAG_CASE,
                ];

                $sort_param = false;
                foreach ($param_type->getLiteralInts() as $atomic) {
                    if (in_array($atomic->value, $sort_order, true)) {
                        if ($sort_param === 'sort_order_flags') {
                            continue;
                        }

                        if ($sort_param === 'sort_order') {
                            continue;
                        }

                        if ($sort_param === 'sort_flags') {
                            $sort_param = 'sort_order_flags';
                            continue;
                        }

                        $sort_param = 'sort_order';

                        continue;
                    }

                    if (in_array($atomic->value, $sort_flags, true)) {
                        if ($sort_param === 'sort_order_flags') {
                            continue;
                        }

                        if ($sort_param === 'sort_flags') {
                            continue;
                        }

                        if ($sort_param === 'sort_order') {
                            $sort_param = 'sort_order_flags';
                            continue;
                        }

                        $sort_param = 'sort_flags';

                        continue;
                    }

                    if ($code_location) {
                        IssueBuffer::maybeAdd(
                            new InvalidArgument(
                                'Argument ' . ( $key + 1 )
                                . ' of array_multisort sort order/flag contains an invalid value of ' . $atomic->value,
                                $code_location,
                                'array_multisort',
                            ),
                            $statements_source->getSuppressedIssues(),
                        );
                    }
                }

                if ($sort_param === false) {
                    return null;
                }

                if (($sort_param === 'sort_order' || $sort_param === 'sort_order_flags')
                    && $previous_param !== 'array') {
                    if ($code_location) {
                        IssueBuffer::maybeAdd(
                            new InvalidArgument(
                                'Argument ' . ( $key + 1 )
                                . ' of array_multisort contains sort order flags'
                                . ' and can only be used after an array parameter',
                                $code_location,
                                'array_multisort',
                            ),
                            $statements_source->getSuppressedIssues(),
                        );
                    }

                    return null;
                }

                if ($sort_param === 'sort_flags' && $previous_param !== 'array' && $previous_param !== 'sort_order') {
                    if ($code_location) {
                        IssueBuffer::maybeAdd(
                            new InvalidArgument(
                                'Argument ' . ( $key + 1 )
                                . ' of array_multisort are sort flags'
                                . ' and cannot be used after a parameter with sort flags',
                                $code_location,
                                'array_multisort',
                            ),
                            $statements_source->getSuppressedIssues(),
                        );
                    }

                    return null;
                }

                if ($sort_param === 'sort_order_flags') {
                    $previous_param = 'sort_order';
                } else {
                    $previous_param = $sort_param;
                }

                $params[] = new FunctionLikeParameter(
                    'array' . ($last_array_index + 1) . '_' . $previous_param,
                    false,
                    Type::getInt(),
                );

                continue;
            }

            if (!$param_type->isArray()) {
                // too complex for now
                return null;
            }

            if ($first_non_ref_index_after_by_ref < $last_by_ref_index) {
                $first_non_ref_index_after_by_ref = $key;
            }

            $last_array_index = $key;
            $previous_param = 'array';
            $params[] = new FunctionLikeParameter(
                'array' . ($last_array_index + 1),
                false,
                Type::getArray(),
            );
        }

        if ($code_location) {
            if ($last_by_ref_index === - 1) {
                IssueBuffer::maybeAdd(
                    new InvalidArgument(
                        'At least 1 array argument of array_multisort must be a variable,'
                        . ' since the sorting happens by reference and otherwise this function call does nothing',
                        $code_location,
                        'array_multisort',
                    ),
                    $statements_source->getSuppressedIssues(),
                );
            } elseif ($first_non_ref_index_after_by_ref > $last_by_ref_index) {
                IssueBuffer::maybeAdd(
                    new InvalidArgument(
                        'All arguments of array_multisort after argument ' . $first_non_ref_index_after_by_ref
                        . ', which are after the last by reference passed array argument and its flags,'
                        . ' are redundant and can be removed, since the sorting happens by reference',
                        $code_location,
                        'array_multisort',
                    ),
                    $statements_source->getSuppressedIssues(),
                );
            }
        }

        return $params;
    }

    /**
     * PHP's own signature, for the calls whose arguments cannot be told apart. Sorting keeps the type of the arrays,
     * so the first argument is only taken by reference when it is a variable known to hold an array: its type is then
     * the type written back.
     *
     * @return list<FunctionLikeParameter>
     */
    private static function getFallbackParams(
        FunctionParamsProviderEvent $event,
        StatementsAnalyzer $statements_source,
        Arg $first_arg,
    ): array {
        $first_var_id = $first_arg->unpack ? null : ExpressionIdentifier::getExtendedVarId(
            $first_arg->value,
            null,
            $statements_source,
        );
        $first_var_type = $first_var_id !== null ? $event->getContext()->vars_in_scope[$first_var_id] ?? null : null;
        $first_array_type = $first_var_type !== null && $first_var_type->isArray() ? $first_var_type : null;

        return [
            new FunctionLikeParameter(
                'array',
                $first_array_type !== null,
                $first_array_type ?? Type::getArray(),
                Type::getArray(),
                null,
                null,
                false,
            ),
            new FunctionLikeParameter(
                'rest',
                false,
                new Union([Type::getArrayAtomic(), new TInt()]),
                null,
                null,
                null,
                true,
                false,
                true,
            ),
        ];
    }
}
