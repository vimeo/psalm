<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\AtomicKind;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_key_first;
use function array_shift;
use function array_slice;
use function array_values;
use function count;

/**
 * @internal
 */
final class ArraySliceReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_slice'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();

        if (!$statements_source instanceof StatementsAnalyzer) {
            return Type::getMixed();
        }

        $first_arg = null;
        $offset_arg = null;
        $length_arg = null;
        $preserve_keys_arg = null;
        $has_unpacked_arg = false;

        foreach ($call_args as $i => $call_arg) {
            if ($call_arg->unpack) {
                // after an unpack only named arguments can follow, so keep mapping those
                $has_unpacked_arg = true;
                continue;
            }

            $param_name = $call_arg->name->name ?? ['array', 'offset', 'length', 'preserve_keys'][$i] ?? null;

            if ($param_name === 'array') {
                $first_arg = $call_arg->value;
            } elseif ($param_name === 'offset') {
                $offset_arg = $call_arg->value;
            } elseif ($param_name === 'length') {
                $length_arg = $call_arg->value;
            } elseif ($param_name === 'preserve_keys') {
                $preserve_keys_arg = $call_arg->value;
            }
        }

        if (!$first_arg) {
            return Type::getArray();
        }

        $first_arg_type = $statements_source->node_data->getType($first_arg);

        if (!$first_arg_type) {
            return Type::getArray();
        }

        if ($first_arg_type->isNever()) {
            // reached in the first pass over a loop, whose other passes give the argument a type
            return Type::getEmptyArray();
        }

        $node_data = $statements_source->node_data;

        $offset = $offset_arg ? self::getKnownInt($node_data->getType($offset_arg)) : null;

        $length_type = $length_arg ? $node_data->getType($length_arg) : null;
        $length = self::getKnownInt($length_type);
        $is_length_known = $length !== null || ($length_arg ? $length_type?->isNull() : !$has_unpacked_arg);

        $preserve_keys_type = $preserve_keys_arg ? $node_data->getType($preserve_keys_arg) : Type::getFalse();
        $dont_preserve_int_keys = $preserve_keys_type?->isFalse() ?? false;
        $preserve_int_keys = $preserve_keys_type?->isTrue() ?? false;

        $atomic_types = array_values($first_arg_type->getAtomicTypes());

        $return_atomic_types = [];

        while ($atomic_type = array_shift($atomic_types)) {
            if ($atomic_type instanceof TTemplateParam) {
                // bound atomics share keys such as "array", so append them as a list
                $atomic_types = [...$atomic_types, ...array_values($atomic_type->as->getAtomicTypes())];
                continue;
            }

            if ($atomic_type instanceof TKeyedArray) {
                if ($atomic_type->hasDisjointMembers() && !$atomic_type->from_type_variable) {
                    $atomic_types = [...$atomic_types, ...$atomic_type->getDisjointMembers()];
                    continue;
                }

                // a shape that is not a list doesn't fix the order of its keys
                if ($atomic_type->is_list
                    && !$atomic_type->from_type_variable
                    && $offset !== null
                    && $is_length_known
                ) {
                    $slice = self::sliceList(
                        $atomic_type,
                        $offset,
                        $length,
                        $dont_preserve_int_keys && ($preserve_keys_arg || !$has_unpacked_arg),
                        $preserve_int_keys,
                    );

                    if ($slice) {
                        $return_atomic_types[] = $slice;
                        continue;
                    }
                }

                $atomic_type = $atomic_type->getGenericArrayType();
            }

            if ($atomic_type instanceof TArray) {
                $return_atomic_types[] = $dont_preserve_int_keys && $atomic_type->type_params[0]->isInt()
                    ? Type::getListAtomic($atomic_type->type_params[1])
                    : new TArray([
                        self::getKeyTypeOfSlice(
                            $atomic_type->type_params[0],
                            $preserve_int_keys ?: ($dont_preserve_int_keys ? false : null),
                        ),
                        $atomic_type->type_params[1],
                    ]);
                continue;
            }

            if (!AtomicKind::isNeverArray($atomic_type)) {
                return Type::getArray();
            }

            // not an array: throws a TypeError, reported by the callmap signature
        }

        if ($return_atomic_types === []) {
            return Type::getArray();
        }

        return count($return_atomic_types) === 1
            ? new Union($return_atomic_types)
            : TypeCombiner::combine($return_atomic_types, $statements_source->getCodebase());
    }

    /**
     * @psalm-pure
     */
    private static function getKnownInt(?Union $type): ?int
    {
        return $type && $type->isSingleIntLiteral() && !$type->isFromTypeVariable()
            ? $type->getSingleIntLiteral()->value
            : null;
    }

    /**
     * The keys of the slice of a generic array: array_slice() numbers the int keys from 0 again, unless $preserve_keys
     * is true. null means it may be either.
     *
     * @psalm-external-mutation-free
     */
    private static function getKeyTypeOfSlice(Union $key_type, ?bool $preserve_keys): Union
    {
        if ($preserve_keys === true) {
            return $key_type;
        }

        $int_keys = [];
        $other_keys = [];
        foreach ($key_type->getAtomicTypes() as $key) {
            if ($key instanceof TInt) {
                $int_keys[] = $key;
            } else {
                $other_keys[] = $key;
            }
        }

        if ($int_keys === []) {
            return $key_type;
        }

        // a range from 0 has room for as many keys from 0 as it holds
        $renumbered_key = count($int_keys) === 1 && $int_keys[0] instanceof TIntRange && $int_keys[0]->min_bound === 0
            ? $int_keys[0]
            : new TIntRange(0, null);

        return TypeCombiner::combine([...$preserve_keys === null ? $int_keys : [], ...$other_keys, $renumbered_key]);
    }

    /**
     * Returns null when the elements of the slice, or their keys, depend on how many elements the list has
     * or on an unknown $preserve_keys.
     *
     * @psalm-capabilities read-props
     */
    private static function sliceList(
        TKeyedArray $list,
        int $offset,
        ?int $length,
        bool $dont_preserve_int_keys,
        bool $preserve_int_keys,
    ): TKeyedArray|TArray|null {
        if (($offset < 0 || ($length !== null && $length < 0))
            && ($list->fallback_params !== null || !$list->allShapeKeysAlwaysDefined())
        ) {
            return null;
        }

        $properties = array_slice($list->properties, $offset, $length, true);
        $fallback_params = $length === null || $length > count($properties) ? $list->fallback_params : null;

        if (!$properties && $fallback_params === null) {
            return Type::getEmptyArrayAtomic();
        }

        $is_list = $dont_preserve_int_keys || (array_key_first($properties) ?? $offset) === 0;

        if (!$is_list && !$preserve_int_keys) {
            return null;
        }

        if (!$properties) {
            return $is_list
                ? Type::getListAtomic($fallback_params[1], $list->from_docblock)
                : new TArray($fallback_params, $list->from_docblock);
        }

        return TKeyedArray::make(
            $is_list ? array_values($properties) : $properties,
            null,
            $fallback_params,
            $is_list,
            $list->from_docblock,
        );
    }
}
