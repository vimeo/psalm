<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_fill;
use function array_reverse;
use function array_values;
use function count;
use function is_int;

/**
 * @internal
 */
final class ArrayReverseReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    private const MAX_KNOWN_LIST_LENGTH = 16;

    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_reverse'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        if (!$statements_source instanceof StatementsAnalyzer) {
            return Type::getMixed();
        }

        $first_arg = $call_args[0]->value ?? null;
        $first_arg_type = null;

        $first_arg_array = $first_arg
            && ($first_arg_type = $statements_source->node_data->getType($first_arg))
            && (($array_atomic_type = ArrayType::getOnlyArray($first_arg_type)) instanceof TArray
                || $array_atomic_type instanceof TKeyedArray)
        ? $array_atomic_type
        : null;

        if ($first_arg_type?->isNever()) {
            // reached in the first pass over a loop, whose other passes give the argument a type
            return Type::getEmptyArray();
        }

        if (!$first_arg_array || !$first_arg_type) {
            return Type::getArray();
        }

        $second_arg = $call_args[1]->value ?? null;
        $second_arg_type = $second_arg
            ? $statements_source->node_data->getType($second_arg)
            : null;

        $preserve_keys_false = !$second_arg || ($second_arg_type && $second_arg_type->isAlwaysFalsy());
        $preserve_keys_true = $second_arg && $second_arg_type && $second_arg_type->isAlwaysTruthy();

        if ($preserve_keys_false) {
            return self::reverseWithoutPreservingKeys($first_arg_array);
        }

        if ($preserve_keys_true) {
            return self::reverseWithPreservingKeys($first_arg_array, $first_arg_type);
        }

        $without_preserved_keys = self::reverseWithoutPreservingKeys($first_arg_array);
        $with_preserved_keys = self::reverseWithPreservingKeys($first_arg_array, $first_arg_type);

        $combined = TypeCombiner::combine([
            ...array_values($without_preserved_keys->getAtomicTypes()),
            ...array_values($with_preserved_keys->getAtomicTypes()),
        ]);

        // TypeCombiner turns the smallest min_count into an exact count; the reversed array
        // has the same cardinality as the input, so restore that
        $count = null;
        $min_count = null;
        if ($first_arg_array instanceof TNonEmptyArray) {
            $count = $first_arg_array->count;
            $min_count = $first_arg_array->min_count;
        }

        $atomics = [];
        foreach ($combined->getAtomicTypes() as $atomic) {
            $atomics[] = $atomic instanceof TNonEmptyArray
                ? new TNonEmptyArray($atomic->type_params, $count, $min_count)
                : $atomic;
        }

        return new Union($atomics);
    }

    private static function reverseWithoutPreservingKeys(TArray|TKeyedArray $first_arg_array): Union
    {
        if ($first_arg_array instanceof TKeyedArray && $first_arg_array->is_list) {
            if ($first_arg_array->fallback_params) {
                return $first_arg_array->isNonEmpty()
                    ? Type::getNonEmptyList($first_arg_array->getGenericValueType())
                    : Type::getList($first_arg_array->getGenericValueType());
            }

            $reversed_array_items = [];
            $num_undefined = 0;
            $i = 0;
            foreach (array_reverse($first_arg_array->properties) as $array_item_type) {
                $reversed_array_items[] = $array_item_type;
                /** @var int<0,max> $j */
                $j = $i - $num_undefined;
                for (; $j < $i; ++$j) {
                    $reversed_array_items[$j] = TypeCombiner::combine([
                        ...array_values($reversed_array_items[$j]->getAtomicTypes()),
                        ...array_values($array_item_type->getAtomicTypes()),
                    ]);
                }
                if ($array_item_type->possibly_undefined) {
                    ++$num_undefined;
                }
                ++$i;
            }

            $max_len = count($reversed_array_items);
            /** @var int<0,max> $i */
            $i = $max_len - $num_undefined;
            for (; $i < $max_len; ++$i) {
                $reversed_array_items[$i] = $reversed_array_items[$i]->setPossiblyUndefined(true);
            }

            return new Union([$first_arg_array->setNextKey(null)->setProperties($reversed_array_items)]);
        }

        if ($first_arg_array instanceof TKeyedArray && !$first_arg_array->fallback_params) {
            $sealed_values = [];
            foreach ($first_arg_array->properties as $key => $property) {
                if (!is_int($key) || $property->possibly_undefined) {
                    $sealed_values = null;
                    break;
                }
                $sealed_values[] = $property;
            }

            if ($sealed_values !== null && $sealed_values !== []) {
                return new Union([TKeyedArray::make(array_reverse($sealed_values), null, null, true)]);
            }
        }

        $generic_array = $first_arg_array instanceof TKeyedArray
            ? $first_arg_array->getGenericArrayType()
            : $first_arg_array;

        [$key_type, $value_type] = $generic_array->type_params;

        if ($key_type->isNever()) {
            return new Union([$generic_array->setNextKey(null)]);
        }

        if ($key_type->isInt(true)) {
            if (!$generic_array instanceof TNonEmptyArray) {
                return Type::getList($value_type);
            }

            $known = $generic_array->count ?? $generic_array->min_count;
            if ($known === null || $known > self::MAX_KNOWN_LIST_LENGTH) {
                return Type::getNonEmptyList($value_type);
            }

            return new Union([TKeyedArray::make(
                array_fill(0, $known, $value_type),
                null,
                $generic_array->count !== null ? null : [Type::getListKey(), $value_type],
                true,
            )]);
        }

        $new_key_atomics = [new TIntRange(0, null)];
        $has_int = false;
        foreach ($key_type->getAtomicTypes() as $atomic_key) {
            if ($atomic_key instanceof TInt
                || ($atomic_key instanceof TTemplateParam && $atomic_key->as->isInt(true))
            ) {
                $has_int = true;
            } elseif ($atomic_key instanceof TArrayKey) {
                $has_int = true;
                $new_key_atomics[] = new TString();
            } else {
                $new_key_atomics[] = $atomic_key;
            }
        }

        if (!$has_int) {
            return new Union([$generic_array]);
        }

        $new_key_type = TypeCombiner::combine($new_key_atomics);

        if ($generic_array instanceof TNonEmptyArray) {
            return new Union([new TNonEmptyArray(
                [$new_key_type, $value_type],
                $generic_array->count,
                $generic_array->min_count,
            )]);
        }

        return new Union([new TArray([$new_key_type, $value_type])]);
    }

    private static function reverseWithPreservingKeys(
        TArray|TKeyedArray $first_arg_array,
        Union $first_arg_type,
    ): Union {
        if ($first_arg_array instanceof TArray) {
            $first_arg_array = $first_arg_array->setNextKey(null);

            return $first_arg_type->isSingleAtomic()
                ? $first_arg_type->setTypes([$first_arg_array])
                : new Union([$first_arg_array]);
        }

        if ($first_arg_array->is_list) {
            return new Union([TKeyedArray::make(
                $first_arg_array->properties,
                null,
                $first_arg_array->fallback_params,
                false,
            )]);
        }

        return new Union([$first_arg_array->getGenericArrayType()]);
    }
}
