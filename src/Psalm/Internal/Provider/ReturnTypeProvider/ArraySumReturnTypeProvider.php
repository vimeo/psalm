<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

/**
 * The sum or the product of ints and floats is a float if one of them always is: the stubs have the other types
 *
 * @internal
 */
final class ArraySumReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_sum', 'array_product'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $arg = $event->getCallArgs()[0] ?? null;

        if (!$statements_source instanceof StatementsAnalyzer || $arg === null || $arg->unpack) {
            return null;
        }

        $arg_type = $statements_source->node_data->getType($arg->value);
        $array = $arg_type ? ArrayType::getOnlyArray($arg_type) : null;

        if (!$array instanceof TArray && !$array instanceof TKeyedArray) {
            return null;
        }

        $codebase = $statements_source->getCodebase();

        return self::hasFloat($codebase, $array) ? Type::getFloat() : null;
    }

    private static function hasFloat(Codebase $codebase, TArray|TKeyedArray $array): bool
    {
        $value_type = $array instanceof TKeyedArray ? $array->getGenericValueType() : $array->type_params[1];

        if (!UnionTypeComparator::isContainedBy($codebase, $value_type, new Union([new TInt(), new TFloat()]))) {
            return false;
        }

        if ($array instanceof TKeyedArray) {
            foreach ($array->properties as $property_type) {
                if (!$property_type->possibly_undefined && self::isFloat($codebase, $property_type)) {
                    return true;
                }
            }
        }

        return ($array instanceof TKeyedArray ? $array->isNonEmpty() : $array instanceof TNonEmptyArray)
            && self::isFloat($codebase, $value_type);
    }

    private static function isFloat(Codebase $codebase, Union $type): bool
    {
        return UnionTypeComparator::isContainedBy(
            $codebase,
            $type,
            Type::getFloat(),
            allow_float_int_equality: false,
        );
    }
}
