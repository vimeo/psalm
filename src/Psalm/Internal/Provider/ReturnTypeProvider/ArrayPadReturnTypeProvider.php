<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser\Node\Arg;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Type\ArrayType;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

use function abs;
use function array_any;
use function count;

/**
 * @internal
 */
final class ArrayPadReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_pad'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        // an unpacked argument may give several
        if (array_any($call_args, static fn(Arg $arg): bool => $arg->unpack)) {
            return null;
        }
        if (count($call_args) < 3) {
            return Type::getArray();
        }

        $type_provider = $statements_source->getNodeTypeProvider();
        $array_arg_type = $type_provider->getType($call_args[0]->value);
        $size_arg_type = $type_provider->getType($call_args[1]->value);
        $value_arg_type = $type_provider->getType($call_args[2]->value);

        // reached in the first pass over a loop, whose other passes give the argument a type
        foreach ([$array_arg_type, $size_arg_type, $value_arg_type] as $arg_type) {
            if (CastAnalyzer::cantExist($arg_type)) {
                return CastAnalyzer::getNeverFrom($arg_type);
            }
        }

        if ($array_arg_type
            && $size_arg_type
            && $value_arg_type
            && ($array_atomic = ArrayType::getOnlyArray($array_arg_type))
            && ($array_type = ArrayType::infer($array_atomic))
        ) {
            $codebase = $statements_source->getCodebase();
            $key_type = Type::combineUnionTypes($array_type->key, Type::getInt(), $codebase);
            $value_type = Type::combineUnionTypes($array_type->value, $value_arg_type, $codebase);
            $can_return_empty = (
                !$size_arg_type->isSingleIntLiteral()
                || $size_arg_type->getSingleIntLiteral()->value === 0
            );

            if ($array_atomic instanceof TKeyedArray
                && $array_atomic->is_list
                && $size_arg_type->isSingleIntLiteral()
                && ($padded_list = self::getPaddedList(
                    $codebase,
                    $array_atomic,
                    $size_arg_type->getSingleIntLiteral()->value,
                    $value_arg_type,
                ))
            ) {
                return new Union([$padded_list]);
            }

            return new Union([
                $array_type->is_list
                    ? (
                        $can_return_empty
                            ? Type::getListAtomic($value_type)
                            : Type::getNonEmptyListAtomic($value_type)
                    )
                    : (
                        $can_return_empty
                            ? new TArray([$key_type, $value_type])
                            : new TNonEmptyArray([$key_type, $value_type])
                    ),
            ]);
        }

        return Type::getArray();
    }

    /**
     * The list padded to abs($size) items: padded at the end for a positive $size and at the start for a negative
     * one, unchanged when it already has that many
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getPaddedList(
        Codebase $codebase,
        TKeyedArray $list,
        int $size,
        Union $pad,
    ): TKeyedArray|TArray|null {
        $length = abs($size);
        $min_count = $list->getMinCount();

        if ($min_count >= $length) {
            return $list;
        }

        if ($length > $codebase->config->max_shaped_array_size) {
            return null;
        }

        $item = $list->getGenericValueType();
        $max_count = $list->getMaxCount();
        $properties = [];

        for ($offset = 0; $offset < $length; $offset++) {
            if ($size > 0 && $offset < $min_count) {
                $properties[$offset] = $list->properties[$offset] ?? $item;
            } elseif ($size > 0 && isset($list->properties[$offset])) {
                $properties[$offset] = Type::combineUnionTypes(
                    $list->properties[$offset]->setPossiblyUndefined(false),
                    $pad,
                    $codebase,
                );
            } elseif ($size > 0 && $list->fallback_params === null) {
                $properties[$offset] = $pad;
            } elseif ($size > 0) {
                $properties[$offset] = Type::combineUnionTypes($item, $pad, $codebase);
            } else {
                // padded at the start, a list of $count items has its item $i at $i + $length - $count
                $possible_types = [];
                $count = $min_count;

                do {
                    $index = $offset - $length + $count;
                    $possible_types[] = $index < 0 ? $pad : ($list->properties[$index] ?? $item);
                    $count++;
                } while ($count < $length && ($max_count === null || $count <= $max_count));

                // a list of $length items or more is returned as it is
                if ($max_count === null || $max_count >= $length) {
                    $possible_types[] = $list->properties[$offset] ?? $item;
                }

                $properties[$offset] = Type::combineUnionTypeArray($possible_types, $codebase)
                    ->setPossiblyUndefined(false);
            }
        }

        return TKeyedArray::make(
            $properties,
            null,
            $max_count !== null && $max_count <= $length ? null : [Type::getListKey(), $item],
            true,
        );
    }
}
