<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser\Node\Arg;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_any;
use function count;

/**
 * @internal
 */
final class ArrayFillKeysReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_fill_keys'];
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        // an unpacked argument may give several
        if (array_any($call_args, static fn(Arg $arg): bool => $arg->unpack)) {
            return null;
        }
        if (!$statements_source instanceof StatementsAnalyzer) {
            return Type::getMixed();
        }
        if (count($call_args) !== 2) {
            return Type::getNever();
        }

        $first_arg_type = $statements_source->node_data->getType($call_args[0]->value);
        $second_arg_type = $statements_source->node_data->getType($call_args[1]->value);

        if ($first_arg_type
            && $first_arg_type->isArray()
            && $second_arg_type
        ) {
            $array = $first_arg_type->getArray();
            if ($array instanceof TArray && $array->isEmptyArray()) {
                return $first_arg_type->setTypes([$array->setNextKey(null)]);
            }

            if ($array instanceof TKeyedArray && !$array->fallback_params) {
                $is_list = $array->is_list;
                $array = $array->properties;
            } else {
                return null;
            }
            $result = [];
            $prev_key = -1;
            $had_possibly_undefined = false;
            foreach ($array as $key_k) {
                if ($had_possibly_undefined && ($key_k->flags & Union::POSSIBLY_UNDEFINED) === 0) {
                    $is_list = false;
                }
                $had_possibly_undefined = $had_possibly_undefined || ($key_k->flags & Union::POSSIBLY_UNDEFINED) !== 0;

                if ($key_k->isSingleIntLiteral()) {
                    $key = $key_k->getSingleIntLiteral()->value;
                    if ($prev_key !== $key-1) {
                        $is_list = false;
                    }
                    $prev_key = $key;
                } elseif ($key_k->isSingleStringLiteral()) {
                    $key = $key_k->getSingleStringLiteral()->value;
                    $is_list = false;
                } else {
                    return null;
                }
                $result[$key] = $second_arg_type->setPossiblyUndefined(
                    ($key_k->flags & Union::POSSIBLY_UNDEFINED) !== 0,
                );
            }
            return new Union([TKeyedArray::make(
                $result,
                null,
                null,
                $is_list,
            )]);
        }

        return null;
    }
}
