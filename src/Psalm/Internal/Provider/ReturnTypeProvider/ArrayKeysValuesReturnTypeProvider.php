<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

use function array_fill;
use function count;

/**
 * Keeps the size known from `count($array) === 2`; the stubs type the other calls
 *
 * @internal
 */
final class ArrayKeysValuesReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_keys', 'array_values'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $call_args = $event->getCallArgs();

        // array_keys() with a filter value only returns some of the keys
        if (count($call_args) !== 1 || $call_args[0]->unpack) {
            return null;
        }

        $statements_source = $event->getStatementsSource();
        $array_type = $statements_source->getNodeTypeProvider()->getType($call_args[0]->value);

        if (!$array_type
            || !$array_type->isSingleAtomic()
            || !($array = $array_type->getSingleAtomic()) instanceof TNonEmptyArray
            || $array->count === null
            || $array->count > $statements_source->getCodebase()->config->max_shaped_array_size
        ) {
            return null;
        }

        return new Union([TKeyedArray::make(
            array_fill(0, $array->count, $array->type_params[$event->getFunctionId() === 'array_keys' ? 0 : 1]),
            null,
            null,
            true,
        )]);
    }
}
