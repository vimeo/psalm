<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

use function count;

use const COUNT_NORMAL;

/**
 * @internal
 */
final class CountReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['count', 'sizeof'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $call_args = $event->getCallArgs();
        if ($call_args === []) {
            return null;
        }

        $node_type_provider = $event->getStatementsSource()->getNodeTypeProvider();

        $first_arg_type = $node_type_provider->getType($call_args[0]->value);
        if (!$first_arg_type) {
            return null;
        }

        $atomic_types = $first_arg_type->getAtomicTypes();
        if (count($atomic_types) !== 1 || !isset($atomic_types['array'])) {
            return null;
        }

        $array_type = $atomic_types['array'];

        if ($array_type instanceof TArray && $array_type->isEmptyArray()) {
            return Type::getInt(false, 0);
        }

        if ($array_type instanceof TNonEmptyArray) {
            $min = $array_type->count ?? 1;
            $max = $array_type->count;
        } elseif ($array_type instanceof TKeyedArray) {
            $min = $array_type->is_callable ? 2 : $array_type->getMinCount();
            $max = $array_type->is_callable ? 2 : $array_type->getMaxCount();
        } else {
            return new Union([new TIntRange(0, null)]);
        }

        // COUNT_RECURSIVE also counts the items of the nested arrays
        if (isset($call_args[1])) {
            $mode_type = $node_type_provider->getType($call_args[1]->value);
            if ($mode_type === null
                || !$mode_type->isSingleIntLiteral()
                || $mode_type->getSingleIntLiteral()->value !== COUNT_NORMAL
            ) {
                $max = null;
            }
        }

        if ($min === $max) {
            return new Union([new TLiteralInt($max)]);
        }

        return Type::getIntRange($min, $max);
    }
}
