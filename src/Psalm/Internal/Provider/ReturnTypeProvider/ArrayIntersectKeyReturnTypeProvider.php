<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser\Node\Arg;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\NodeTypeProvider;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_intersect_key;
use function array_slice;
use function count;

/**
 * @internal
 */
final class ArrayIntersectKeyReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_intersect_key'];
    }

    /**
     * Only the keys the other arrays have can stay: a shape keeps those of its keys, and a sealed shape bounds the keys
     * of any other array
     */
    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        $type_provider = $statements_source->getNodeTypeProvider();

        if (count($call_args) < 2
            || !($array_arg_type = $type_provider->getType($call_args[0]->value))
            || !$array_arg_type->isSingleAtomic()
            || !$array_arg_type->hasArray()
            || !($array_type = ArrayType::infer($array_arg_type->getArray()))
        ) {
            return null;
        }

        if ($array_arg_type->getSingleAtomic() instanceof TKeyedArray) {
            return self::intersectShape($array_arg_type->getSingleAtomic(), $call_args, $type_provider);
        }

        $codebase = $statements_source->getCodebase();
        $key_type = $array_type->key;
        $narrowed = false;

        foreach (array_slice($call_args, 1) as $call_arg) {
            if ($call_arg->unpack
                || $call_arg->name
                || !($other_arg_type = $type_provider->getType($call_arg->value))
                || !$other_arg_type->isSingleAtomic()
            ) {
                return null;
            }

            $other = $other_arg_type->getSingleAtomic();

            if (!$other instanceof TKeyedArray || $other->fallback_params !== null) {
                continue;
            }

            $kept = [];

            foreach ($other->getGenericKeyType()->getAtomicTypes() as $other_key) {
                if (UnionTypeComparator::isContainedBy($codebase, new Union([$other_key]), $key_type)) {
                    $kept[] = $other_key;
                }
            }

            if ($kept === []) {
                return null;
            }

            $key_type = new Union($kept);
            $narrowed = true;
        }

        if (!$narrowed) {
            return null;
        }
        return new Union([new TArray([$key_type, $array_type->value])]);
    }

    /**
     * The shape with the keys every other array has, optional when one of them may not have the key
     *
     * @param list<Arg> $call_args
     */
    private static function intersectShape(
        TKeyedArray $array,
        array $call_args,
        NodeTypeProvider $type_provider,
    ): ?Union {
        $properties = $array->properties;
        $class_strings = $array->class_strings ?? [];
        $fallback_params = $array->fallback_params;
        $is_list = $array->is_list;
        $from_docblock = $array->from_docblock;

        foreach (array_slice($call_args, 1) as $call_arg) {
            if ($call_arg->unpack || $call_arg->name) {
                return null;
            }

            $other_arg_type = $type_provider->getType($call_arg->value);
            $other = $other_arg_type?->isSingleAtomic() ? $other_arg_type->getSingleAtomic() : null;
            $other_properties = $other instanceof TKeyedArray ? $other->properties : [];
            $other_rest_key = self::getRestKeyType($other);

            if ($other_rest_key === null && $fallback_params !== null) {
                foreach ($other_properties as $key => $_) {
                    if (!isset($properties[$key]) && MergedArray::canHoldKey($fallback_params[0], $key)) {
                        $properties[$key] = $fallback_params[1]->setPossiblyUndefined(true);
                    }
                }

                $class_strings += $other instanceof TKeyedArray ? $other->class_strings ?? [] : [];
                $fallback_params = null;
            }

            foreach ($properties as $key => $property) {
                if (isset($other_properties[$key])) {
                    $may_be_missing = ($other_properties[$key]->flags & Union::POSSIBLY_UNDEFINED) !== 0;
                } elseif ($other_rest_key !== null && MergedArray::canHoldKey($other_rest_key, $key)) {
                    $may_be_missing = true;
                } else {
                    unset($properties[$key]);
                    continue;
                }

                if ($may_be_missing) {
                    $properties[$key] = $property->setPossiblyUndefined(true);
                }
            }

            // the keys two lists share have no gap
            $is_list = $is_list && $other instanceof TKeyedArray && $other->is_list;
            $from_docblock = $from_docblock || $other?->from_docblock;
        }

        // the only known item of a `list<T>` is not known apart from the others once the list may have gaps
        if ($fallback_params !== null && ($properties === [] || (!$is_list && $array->isGenericList()))) {
            return new Union([new TArray($fallback_params, $from_docblock)]);
        }

        if ($properties === []) {
            return Type::getEmptyArray();
        }

        return new Union([TKeyedArray::make(
            $properties,
            array_intersect_key($class_strings, $properties) ?: null,
            $fallback_params,
            $is_list,
            $from_docblock,
        )]);
    }

    /**
     * The type of the keys an array may have besides the known keys of its shape, null when it has no others
     *
     * @psalm-pure
     */
    private static function getRestKeyType(?Atomic $array): ?Union
    {
        if ($array instanceof TKeyedArray) {
            return $array->fallback_params[0] ?? null;
        }

        if ($array instanceof TArray) {
            return $array->isEmptyArray() ? null : $array->type_params[0];
        }

        return Type::getArrayKey();
    }
}
