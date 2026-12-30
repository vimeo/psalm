<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_all;
use function array_any;

/**
 * The sum or the product of ints and floats is a float if one of them always is. The stubs handle every other case.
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

        return $arg_type !== null
            && self::alwaysHasFloat(TypeVariableResolver::resolveInArrays($arg_type, $statements_source->getCodebase()))
            ? Type::getFloat()->setFromDocblock()
            : null;
    }

    /**
     * @psalm-mutation-free
     */
    private static function alwaysHasFloat(Union $array_type): bool
    {
        return array_all(
            $array_type->getAtomicTypes(),
            static fn(Atomic $atomic_type): bool => match (true) {
                $atomic_type instanceof TTemplateParam => self::alwaysHasFloat($atomic_type->as),
                $atomic_type instanceof TKeyedArray => self::isNumber($atomic_type->getGenericValueType())
                    && (array_any(
                        $atomic_type->properties,
                        static fn(Union $property_type): bool
                            => ($property_type->flags & Union::POSSIBLY_UNDEFINED) === 0 && self::isFloat($property_type),
                    ) || ($atomic_type->isNonEmpty() && self::isFloat($atomic_type->getGenericValueType()))),
                $atomic_type instanceof TNonEmptyArray => self::isFloat($atomic_type->type_params[1]),
                default => false,
            },
        );
    }

    /**
     * @psalm-mutation-free
     */
    private static function isNumber(Union $type): bool
    {
        return array_all(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic_type): bool => $atomic_type instanceof TInt
                || $atomic_type instanceof TFloat
                || ($atomic_type instanceof TTemplateParam && self::isNumber($atomic_type->as)),
        );
    }

    /**
     * @psalm-mutation-free
     */
    private static function isFloat(Union $type): bool
    {
        return array_all(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic_type): bool => $atomic_type instanceof TFloat
                || ($atomic_type instanceof TTemplateParam && self::isFloat($atomic_type->as)),
        );
    }
}
