<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Type\ArrayType;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

use function count;

/**
 * @internal
 */
final class ArrayChunkReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_chunk'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $call_args = $event->getCallArgs();
        $statements_source = $event->getStatementsSource();
        if (count($call_args) >= 2
            && ($array_arg_type = $statements_source->getNodeTypeProvider()->getType($call_args[0]->value))
            && $array_arg_type->isSingleAtomic()
            && $array_arg_type->hasArray()
            && ($array_type = ArrayType::infer($array_arg_type->getArray()))
        ) {
            $preserve_keys_arg_type = isset($call_args[2])
                ? $statements_source->getNodeTypeProvider()->getType($call_args[2]->value)
                : null;

            $chunk_types = [];
            if (!$preserve_keys_arg_type || $preserve_keys_arg_type->isFalse()) {
                $chunk_types[] = Type::getNonEmptyListAtomic($array_type->value);
            } elseif ($preserve_keys_arg_type->isTrue()) {
                $chunk_types[] = new TNonEmptyArray([$array_type->key, $array_type->value]);
            } else {
                // $preserve_keys is not a known literal (e.g. a plain bool): either shape is possible
                // (a chunk is then either a list or keeps the original keys; the combination
                // of both is an array whose keys are the original ones or list indexes)
                $chunk_types[] = new TNonEmptyArray([
                    Type::combineUnionTypes($array_type->key, Type::getListKey()),
                    $array_type->value,
                ]);
            }

            return Type::getList(new Union($chunk_types));
        }

        return new Union([Type::getListAtomic(Type::getArray())]);
    }
}
