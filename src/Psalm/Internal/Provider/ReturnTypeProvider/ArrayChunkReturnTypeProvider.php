<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser\Node\Arg;
use Psalm\Internal\Type\ArrayType;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

use function array_any;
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
        // an unpacked argument may give several
        if (array_any($call_args, static fn(Arg $arg): bool => $arg->unpack)) {
            return null;
        }
        $statements_source = $event->getStatementsSource();
        if (count($call_args) >= 2
            && ($array_arg_type = $statements_source->getNodeTypeProvider()->getType($call_args[0]->value))
            && ($array = ArrayType::getOnlyArray($array_arg_type))
            && ($array_type = ArrayType::infer($array))
        ) {
            $preserve_keys_arg_type = isset($call_args[2])
                ? $statements_source->getNodeTypeProvider()->getType($call_args[2]->value)
                : null;

            if (!$preserve_keys_arg_type || $preserve_keys_arg_type->isAlwaysFalsy()) {
                $chunk_type = Type::getNonEmptyListAtomic($array_type->value);
            } elseif ($preserve_keys_arg_type->isAlwaysTruthy()) {
                $chunk_type = new TNonEmptyArray([$array_type->key, $array_type->value]);
            } else {
                // either a list or the original keys
                $chunk_type = new TNonEmptyArray([
                    Type::combineUnionTypes($array_type->key, Type::getListKey()),
                    $array_type->value,
                ]);
            }

            return $array instanceof TNonEmptyArray || ($array instanceof TKeyedArray && $array->isNonEmpty())
                ? new Union([Type::getNonEmptyListAtomic(new Union([$chunk_type]))])
                : Type::getList(new Union([$chunk_type]));
        }

        return new Union([Type::getListAtomic(Type::getArray())]);
    }
}
