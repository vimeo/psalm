<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArrayFunctionArgumentsAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_any;
use function array_keys;
use function array_reverse;
use function array_values;
use function count;
use function is_int;

/**
 * @internal
 */
final class ArrayReverseReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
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

        $max_list_length = $statements_source->getCodebase()->config->max_shaped_array_size;

        if ($preserve_keys_false) {
            return self::reverseWithoutPreservingKeys($first_arg_array, $first_arg_type, $max_list_length);
        }

        if ($preserve_keys_true) {
            return self::reverseWithPreservingKeys($first_arg_array, $first_arg_type);
        }

        $without_preserved_keys = self::reverseWithoutPreservingKeys(
            $first_arg_array,
            $first_arg_type,
            $max_list_length,
        );
        $with_preserved_keys = self::reverseWithPreservingKeys($first_arg_array, $first_arg_type);

        $combined = TypeCombiner::combine([
            ...array_values($without_preserved_keys->getAtomicTypes()),
            ...array_values($with_preserved_keys->getAtomicTypes()),
        ]);

        $count = $first_arg_array instanceof TNonEmptyArray ? $first_arg_array->count : null;

        if ($count === null) {
            return $combined;
        }

        // TypeCombiner drops the exact count, but the array holds as many items either way
        $atomics = [];
        foreach ($combined->getAtomicTypes() as $atomic) {
            $atomics[] = $atomic instanceof TNonEmptyArray ? $atomic->setCount($count) : $atomic;
        }

        return new Union($atomics);
    }

    private static function reverseWithoutPreservingKeys(
        TArray|TKeyedArray $first_arg_array,
        Union $first_arg_type,
        int $max_list_length,
    ): Union {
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

            return new Union([
                $first_arg_array->setIsCallable(false)->setNextKey(null)->setProperties($reversed_array_items),
            ]);
        }

        $generic_array = $first_arg_array instanceof TKeyedArray
            ? $first_arg_array->getGenericArrayType()
            : $first_arg_array;

        [$key_type, $value_type] = $generic_array->type_params;

        if ($key_type->isInt(true)) {
            if ($first_arg_array instanceof TKeyedArray && $generic_array instanceof TNonEmptyArray) {
                $count = $first_arg_array->getMinCount();
                if ($count > 0 && $count === $first_arg_array->getMaxCount()) {
                    // a shape that is not a list fixes how many items there are, but not their order
                    $generic_array = $generic_array->setCount($count);
                }
            }

            return new Union([
                ArrayFunctionArgumentsAnalyzer::renumberIntKeys($generic_array, $max_list_length),
            ]);
        }

        $new_key_atomics = [new TIntRange(0, null)];
        $has_int = false;
        foreach ($key_type->getAtomicTypes() as $atomic_key) {
            if ($atomic_key instanceof TInt
                || ($atomic_key instanceof TTemplateParam && $atomic_key->as->isInt(true))
            ) {
                $has_int = true;
                continue;
            }

            if ($atomic_key instanceof TTemplateParam && $atomic_key->as->hasInt()) {
                // the template may still stand for string keys, which are kept
                $has_int = true;
            }

            $new_key_atomics[] = $atomic_key;
        }

        if (!$has_int) {
            // no key to renumber, or array-key, which already covers the new keys
            if ($first_arg_array instanceof TKeyedArray
                && array_any(array_keys($first_arg_array->properties), static fn(int|string $key): bool => is_int($key))
            ) {
                return new Union([$generic_array]);
            }

            return self::reverseWithPreservingKeys($first_arg_array, $first_arg_type);
        }

        $new_key_type = TypeCombiner::combine($new_key_atomics);

        return new Union([$generic_array->setTypeParams([$new_key_type, $value_type])]);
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

        if (array_any(
            $first_arg_array->getDisjointMembers(),
            static fn(Atomic $member): bool => $member instanceof TKeyedArray && $member->is_list,
        )) {
            // that list is no longer one
            $combined_shape = $first_arg_array->setDisjointShapes([]);

            return new Union([$first_arg_array->isNonEmpty() ? $combined_shape->setNonEmpty() : $combined_shape]);
        }

        // a shape that is not a list doesn't fix the order of its keys
        return new Union([$first_arg_array]);
    }
}
