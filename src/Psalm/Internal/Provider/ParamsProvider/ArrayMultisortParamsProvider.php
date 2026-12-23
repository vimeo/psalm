<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ParamsProvider;

use Override;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use Psalm\CodeLocation;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArrayFunctionArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\OverloadSelector;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\InvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\FunctionParamsProviderEvent;
use Psalm\Plugin\EventHandler\FunctionParamsProviderInterface;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_all;
use function array_any;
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

    private const SORT_ORDERS = [
        SORT_ASC,
        SORT_DESC,
    ];

    private const SORT_FLAGS = [
        SORT_REGULAR,
        SORT_NUMERIC,
        SORT_STRING,
        self::SORT_LOCALE_STRING,
        SORT_NATURAL,
        SORT_STRING|SORT_FLAG_CASE,
        SORT_NATURAL|SORT_FLAG_CASE,
    ];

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
        $statements_source = $event->getStatementsSource();
        $context = $event->getContext();

        if ($call_args === [] || !$statements_source instanceof StatementsAnalyzer || $context === null) {
            return null;
        }

        $code_location = $event->getCodeLocation();
        $params = [];
        $has_unknown_arg = false;
        $has_by_ref_array = false;
        $first_redundant_key = null;
        // the kinds of sort arguments given since the last array
        $has_sort_order = false;
        $has_sort_flags = false;

        foreach ($call_args as $key => $call_arg) {
            if ($call_arg->unpack) {
                if ($key === 0) {
                    $params[] = self::getArrayParam($key);
                }

                $params[] = new FunctionLikeParameter(
                    'rest',
                    false,
                    self::getArrayOrIntType(),
                    is_variadic: true,
                );

                return $params;
            }

            $expr = $call_arg->value;
            $arg_type = SimpleTypeInferer::inferWithConstFallback($statements_source, $expr, $context);
            $variable_type = null;

            if ($arg_type === null) {
                // the type in scope for a call is the one memoized for it
                $is_call = $expr instanceof CallLike;
                $variable_type = $is_call ? null : self::getVariableType($statements_source, $expr, $context);
                $arg_type = $variable_type
                    ?? OverloadSelector::getArgTypes($statements_source, [$call_arg], $context)[0]
                    ?? null;

                if ($variable_type === null && !$is_call) {
                    $has_unknown_arg = true;
                }
            }

            if ($arg_type !== null && $arg_type->isArray()) {
                $has_sort_order = false;
                $has_sort_flags = false;

                if ($variable_type !== null) {
                    $has_by_ref_array = true;
                    $first_redundant_key = null;
                } else {
                    $first_redundant_key ??= $key;
                }

                $params[] = self::getArrayParam($key, $variable_type);

                continue;
            }

            if ($key === 0 || $arg_type === null || !$arg_type->isInt()) {
                $has_unknown_arg = true;
                $has_sort_order = false;
                $has_sort_flags = false;
                $params[] = $key === 0
                    ? self::getArrayParam($key)
                    : new FunctionLikeParameter('array' . ($key + 1), false, self::getArrayOrIntType());

                continue;
            }

            $params[] = new FunctionLikeParameter('array' . ($key + 1), false, Type::getInt());

            [$is_sort_order, $is_sort_flags] = self::getSortArgumentKinds(
                $statements_source,
                $code_location,
                $key,
                $arg_type,
            );

            if ($is_sort_order && $has_sort_order) {
                self::report(
                    $statements_source,
                    $code_location,
                    'Argument ' . ($key + 1)
                    . ' of array_multisort contains sort order flags'
                    . ' and can only be used after an array parameter',
                );
            } elseif ($is_sort_flags && $has_sort_flags) {
                self::report(
                    $statements_source,
                    $code_location,
                    'Argument ' . ($key + 1)
                    . ' of array_multisort are sort flags'
                    . ' and cannot be used after a parameter with sort flags',
                );
            }

            $has_sort_order = $has_sort_order || $is_sort_order;
            $has_sort_flags = $has_sort_flags || $is_sort_flags;
        }

        if ($has_unknown_arg) {
            return $params;
        }

        if (!$has_by_ref_array) {
            self::report(
                $statements_source,
                $code_location,
                'At least 1 array argument of array_multisort must be a variable,'
                . ' since the sorting happens by reference and otherwise this function call does nothing',
            );
        } elseif ($first_redundant_key !== null) {
            self::report(
                $statements_source,
                $code_location,
                'All arguments of array_multisort after argument ' . $first_redundant_key
                . ', which are after the last by reference passed array argument and its flags,'
                . ' are redundant and can be removed, since the sorting happens by reference',
            );
        }

        return $params;
    }

    /**
     * Whether an integer argument may be a sort order, and whether it may be sort flags: neither if its value isn't
     * known
     *
     * @return array{bool, bool}
     */
    private static function getSortArgumentKinds(
        StatementsAnalyzer $statements_source,
        ?CodeLocation $code_location,
        int $key,
        Union $arg_type,
    ): array {
        $is_sort_order = false;
        $is_sort_flags = false;

        foreach ($arg_type->allIntLiterals() ? $arg_type->getLiteralInts() : [] as $atomic) {
            if (in_array($atomic->value, self::SORT_ORDERS, true)) {
                $is_sort_order = true;
            } elseif (in_array($atomic->value, self::SORT_FLAGS, true)) {
                $is_sort_flags = true;
            } else {
                self::report(
                    $statements_source,
                    $code_location,
                    'Argument ' . ($key + 1)
                    . ' of array_multisort sort order/flag contains an invalid value of ' . $atomic->value,
                );
            }
        }

        return [$is_sort_order, $is_sort_flags];
    }

    /**
     * The type in scope of the variable an argument is, or null if it is not a variable or its type is not known
     */
    private static function getVariableType(
        StatementsAnalyzer $statements_analyzer,
        Expr $expr,
        Context $context,
    ): ?Union {
        $var_id = ExpressionIdentifier::getExtendedVarId($expr, null, $statements_analyzer);

        return $var_id !== null ? $context->vars_in_scope[$var_id] ?? null : null;
    }

    /**
     * @param ?Union $variable_type the type of the variable sorted by reference, if the argument is one
     */
    private static function getArrayParam(int $key, ?Union $variable_type = null): FunctionLikeParameter
    {
        $param = new FunctionLikeParameter(
            'array' . ($key + 1),
            $variable_type !== null,
            $variable_type ?? Type::getArray(),
            $key === 0 ? Type::getArray() : null,
        );

        if ($variable_type !== null) {
            $param->out_type = self::getSortedType(
                $variable_type,
                Config::getInstance()->max_shaped_array_size,
            );
        }

        return $param;
    }

    /** @psalm-pure */
    private static function getArrayOrIntType(): Union
    {
        return new Union([Type::getArrayAtomic(), new TInt()]);
    }

    /**
     * The type of an array once it is sorted: the values under integer keys are under others
     */
    private static function getSortedType(Union $type, int $max_shaped_array_size): Union
    {
        $sorted_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TKeyedArray) {
                $sorted_types[] = ArrayFunctionArgumentsAnalyzer::renumberIntKeys($atomic_type, $max_shaped_array_size);

                continue;
            }

            if ($atomic_type->is_list) {
                $value_type = $atomic_type->getGenericValueType();
                $sorted_types[] = $atomic_type->isNonEmpty()
                    ? Type::getNonEmptyListAtomic($value_type)
                    : Type::getListAtomic($value_type);

                continue;
            }

            $has_only_string_keys = array_all(
                array_keys($atomic_type->properties),
                static fn(int|string $key): bool => is_string($key),
            );
            $sorted_types[] = $has_only_string_keys
                ? self::renumberFallbackKeys($atomic_type)
                : ArrayFunctionArgumentsAnalyzer::renumberIntKeys(
                    $atomic_type->getGenericArrayType(),
                    $max_shaped_array_size,
                );
        }

        return TypeCombiner::combine($sorted_types)->setParentNodes($type->parent_nodes);
    }

    /**
     * A shape whose known keys are strings, once sorted: the integer keys are among the others
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function renumberFallbackKeys(TKeyedArray $shape): Atomic
    {
        if ($shape->fallback_params === null
            || !array_any(
                $shape->fallback_params[0]->getAtomicTypes(),
                static fn(Atomic $key): bool => $key instanceof TInt,
            )
        ) {
            return $shape;
        }

        [$key_type, $value_type] = $shape->fallback_params;
        $sorted_shape = TKeyedArray::make(
            $shape->properties,
            $shape->class_strings,
            [Type::combineUnionTypes($key_type, Type::getListKey()), $value_type],
            false,
            $shape->from_docblock,
        );

        return $sorted_shape instanceof TKeyedArray ? $sorted_shape->keepFlagsOf($shape) : $sorted_shape;
    }

    private static function report(
        StatementsAnalyzer $statements_source,
        ?CodeLocation $code_location,
        string $message,
    ): void {
        if ($code_location) {
            IssueBuffer::maybeAdd(
                new InvalidArgument($message, $code_location, 'array_multisort'),
                $statements_source->getSuppressedIssues(),
            );
        }
    }
}
