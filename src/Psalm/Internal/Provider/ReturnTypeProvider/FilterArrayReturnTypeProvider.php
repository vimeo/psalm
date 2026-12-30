<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;
use UnexpectedValueException;

use function in_array;
use function is_string;

use const FILTER_CALLBACK;
use const FILTER_DEFAULT;
use const FILTER_FLAG_NONE;
use const INPUT_COOKIE;
use const INPUT_GET;
use const INPUT_POST;

/**
 * The shape filter_var_array() and filter_input_array() give for a definition whose keys are known
 *
 * @internal
 */
final class FilterArrayReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    private const PARAMS = [
        'filter_var_array' => ['array', 'options', 'add_empty'],
        'filter_input_array' => ['type', 'options', 'add_empty'],
    ];

    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['filter_var_array', 'filter_input_array'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_analyzer = $event->getStatementsSource();
        if (!$statements_analyzer instanceof StatementsAnalyzer) {
            throw new UnexpectedValueException();
        }

        $function_id = $event->getFunctionId();
        $args = [];
        foreach ($event->getCallArgs() as $i => $arg) {
            $name = $arg->name->name ?? self::PARAMS[$function_id][$i] ?? null;

            // which parameters it gives isn't known
            if ($arg->unpack || $name === null) {
                return null;
            }

            $args[$name] = $statements_analyzer->node_data->getType($arg->value) ?? Type::getMixed();
        }

        $is_input = $function_id === 'filter_input_array';

        // the strings of the request as they are, whatever the arrays nesting them; the filter also makes strings of
        // the ints and arrays $_SERVER and $_ENV may hold
        if ($is_input && self::isDefaultFilter($args['options'] ?? null)) {
            $type = $args['type'] ?? null;

            return $type !== null
                && $type->isSingleIntLiteral()
                && in_array($type->getSingleIntLiteral()->value, [INPUT_GET, INPUT_POST, INPUT_COOKIE], true)
                    ? Type::combineUnionTypes(self::getInputType($statements_analyzer, $type), Type::getNull())
                    : null;
        }

        $definition = isset($args['options']) && $args['options']->isSingleAtomic()
            ? $args['options']->getSingleAtomic()
            : null;

        if ($definition instanceof TArray && $definition->isEmptyArray()) {
            $filters = [];
        } elseif ($definition instanceof TKeyedArray && $definition->fallback_params === null) {
            $filters = $definition->properties;
        } else {
            return null;
        }

        $values = $is_input
            ? self::getInputType($statements_analyzer, $args['type'] ?? null)
            : $args['array'] ?? Type::getMixed();
        $add_empty = $args['add_empty'] ?? Type::getTrue();

        $properties = [];
        foreach ($filters as $key => $filter) {
            // an error
            if (!is_string($key) || $key === '') {
                return null;
            }

            $value = self::getValueType($values, $key);
            $type = $value === null ? null : self::getFilteredType(
                $filter,
                $value->setPossiblyUndefined(false),
                $statements_analyzer,
                $event->getCodeLocation(),
                $function_id,
            );
            $may_be_missing = $value === null || ($value->flags & Union::POSSIBLY_UNDEFINED) !== 0;

            if ($type !== null && $type->isNever() && !$may_be_missing && ($filter->flags & Union::POSSIBLY_UNDEFINED) === 0) {
                // throws, unless there is no such input at all
                return $is_input ? Type::getNull() : $type;
            }

            if ($may_be_missing && !$add_empty->isFalse()) {
                $type = Type::combineUnionTypes($type, Type::getNull());
            }

            if ($type !== null) {
                $properties[$key] = $type->setPossiblyUndefined(
                    ($filter->flags & Union::POSSIBLY_UNDEFINED) !== 0 || ($may_be_missing && !$add_empty->isTrue()),
                );
            }
        }

        $result = $properties === []
            ? Type::getEmptyArrayAtomic()
            : TKeyedArray::make($properties, $definition instanceof TKeyedArray ? $definition->class_strings : null);

        // null if there is no such input at all
        return new Union($is_input ? [$result, new TNull()] : [$result]);
    }

    /**
     * @psalm-pure
     */
    private static function isDefaultFilter(?Union $options): bool
    {
        return $options === null
            || ($options->isSingleIntLiteral() && $options->getSingleIntLiteral()->value === FILTER_DEFAULT);
    }

    private static function getInputType(StatementsAnalyzer $statements_analyzer, ?Union $type): Union
    {
        $global_name = $type !== null && $type->isSingleIntLiteral()
            ? FilterUtils::INPUT_GLOBALS[$type->getSingleIntLiteral()->value] ?? null
            : null;

        return $global_name === null ? Type::getMixed() : VariableFetchAnalyzer::getGlobalType(
            $global_name,
            $statements_analyzer->codebase->analysis_php_version_id,
        );
    }

    /**
     * The type of the value under $key, null if there is none
     *
     * @psalm-pure
     */
    private static function getValueType(Union $values, string $key): ?Union
    {
        $array = $values->isArray() ? $values->getArray() : null;

        if ($array instanceof TKeyedArray) {
            if (isset($array->properties[$key])) {
                return $array->properties[$key];
            }

            return $array->fallback_params === null ? null : $array->fallback_params[1]->setPossiblyUndefined(true);
        }

        if ($array instanceof TArray) {
            return $array->isEmptyArray() ? null : $array->type_params[1]->setPossiblyUndefined(true);
        }

        return Type::getMixed()->setPossiblyUndefined(true);
    }

    /**
     * What the filter, or the array with it, its flags and its options, gives for $value: mixed if it isn't known
     */
    private static function getFilteredType(
        Union $definition,
        Union $value,
        StatementsAnalyzer $statements_analyzer,
        CodeLocation $code_location,
        string $function_id,
    ): Union {
        $filter = $definition;
        $flags = null;
        $options = null;

        if ($definition->isArray()) {
            $array = $definition->getArray();

            if (!$array instanceof TKeyedArray || $array->fallback_params !== null) {
                return Type::getMixed();
            }

            $filter = $array->properties['filter'] ?? Type::getInt(false, FILTER_DEFAULT);
            $flags = $array->properties['flags'] ?? null;

            if (isset($array->properties['options'])) {
                $options_type = $array->properties['options'];
                $options = $options_type->isArray() ? $options_type->getArray() : null;

                if (!$options instanceof TKeyedArray
                    || $options->fallback_params !== null
                    || ($options_type->flags & Union::POSSIBLY_UNDEFINED) !== 0
                ) {
                    return Type::getMixed();
                }
            }
        }

        if (!$filter->isSingleIntLiteral()
            || ($filter !== $definition && ($filter->flags & Union::POSSIBLY_UNDEFINED) !== 0)
            || ($flags !== null && (!$flags->isSingleIntLiteral() || ($flags->flags & Union::POSSIBLY_UNDEFINED) !== 0))
        ) {
            return Type::getMixed();
        }

        $codebase = $statements_analyzer->codebase;
        $filter_id = $filter->getSingleIntLiteral()->value;

        // what a callback returns isn't known
        if ($filter_id === FILTER_CALLBACK || !isset(FilterUtils::getFilters($codebase)[$filter_id])) {
            return Type::getMixed();
        }

        $type = FilterUtils::getFilterVarReturnType(
            $filter_id,
            $flags === null ? FILTER_FLAG_NONE : $flags->getSingleIntLiteral()->value,
            $options,
            $value,
            $statements_analyzer,
            $code_location,
            $codebase,
            $function_id,
        );

        // the taints are those of the whole array
        return $type?->setParentNodes([]) ?? Type::getMixed();
    }
}
