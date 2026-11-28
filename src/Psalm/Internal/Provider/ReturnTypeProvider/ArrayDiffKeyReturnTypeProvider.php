<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_slice;
use function count;

/**
 * @internal
 */
final class ArrayDiffKeyReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_diff_key'];
    }

    /**
     * The shape of the first array without the keys the other arrays surely have, and with those they may have made
     * optional, when every other array is a sealed shape
     */
    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        $type_provider = $statements_source->getNodeTypeProvider();

        if (count($call_args) < 2
            || $call_args[0]->unpack
            || $call_args[0]->name
            || !($array_arg_type = $type_provider->getType($call_args[0]->value))
            || !$array_arg_type->isSingleAtomic()
            || !($array = $array_arg_type->getSingleAtomic()) instanceof TKeyedArray
            || $array->is_callable
        ) {
            return null;
        }

        $properties = $array->properties;

        foreach (array_slice($call_args, 1) as $call_arg) {
            if ($call_arg->unpack
                || $call_arg->name
                || !($other_arg_type = $type_provider->getType($call_arg->value))
                || !$other_arg_type->isSingleAtomic()
                || !($other = $other_arg_type->getSingleAtomic()) instanceof TKeyedArray
                || $other->fallback_params !== null
            ) {
                return null;
            }

            foreach ($other->properties as $key => $other_property) {
                if (!isset($properties[$key])) {
                    continue;
                }

                if ($other_property->possibly_undefined) {
                    $properties[$key] = $properties[$key]->setPossiblyUndefined(true);
                } else {
                    unset($properties[$key]);
                }
            }
        }

        if ($properties === []) {
            return $array->fallback_params === null
                ? Type::getEmptyArray()
                : new Union([new TArray($array->fallback_params)]);
        }

        // a list stays one where only its last keys may be left out, which make() checks; with values after the known
        // keys, leaving one out makes a gap
        $is_list = $array->is_list && ($array->fallback_params === null || $properties === $array->properties);

        return new Union([TKeyedArray::make($properties, null, $array->fallback_params, $is_list)]);
    }
}
