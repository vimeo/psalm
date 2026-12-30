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

use function array_intersect_key;
use function array_keys;
use function array_slice;
use function count;
use function is_int;
use function sort;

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
        /** @var array<array-key, true> $touched_keys the keys that are left out or possibly left out */
        $touched_keys = [];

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
                    // the rest of a list may have this key
                    if ($array->is_list && $array->fallback_params !== null && is_int($key) && $key >= 0) {
                        $touched_keys[$key] = true;
                    }

                    continue;
                }

                $touched_keys[$key] = true;

                if (($other_property->flags & Union::POSSIBLY_UNDEFINED) !== 0) {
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

        $class_strings = $array->class_strings === null ? [] : array_intersect_key($array->class_strings, $properties);

        return new Union([TKeyedArray::make(
            $properties,
            $class_strings ?: null,
            $array->fallback_params,
            self::staysAList($array, $properties, $touched_keys),
        )]);
    }

    /**
     * A list stays one when every key after the first one that is (possibly) left out is surely left out, and no
     * values follow its known keys: leaving out a key before them makes a gap
     *
     * @param array<array-key, Union> $properties
     * @param array<array-key, true> $touched_keys
     * @psalm-pure
     */
    private static function staysAList(TKeyedArray $array, array $properties, array $touched_keys): bool
    {
        if (!$array->is_list || $touched_keys === []) {
            return $array->is_list;
        }

        if ($array->fallback_params !== null) {
            return false;
        }

        $keys = array_keys($array->properties);
        sort($keys);

        $after_touched_key = false;

        foreach ($keys as $key) {
            if ($after_touched_key && isset($properties[$key])) {
                return false;
            }

            $after_touched_key = $after_touched_key || isset($touched_keys[$key]);
        }

        return true;
    }
}
