<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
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

        $counts_the_items = true;

        // COUNT_RECURSIVE also counts the items of the nested arrays
        if (isset($call_args[1])) {
            $mode_type = $node_type_provider->getType($call_args[1]->value);
            if ($mode_type === null
                || !$mode_type->isSingleIntLiteral()
                || $mode_type->getSingleIntLiteral()->value !== COUNT_NORMAL
            ) {
                $max = null;
                $counts_the_items = false;
            }
        }

        if ($min === $max) {
            return new Union([new TLiteralInt($max)]);
        }

        $statements_source = $event->getStatementsSource();
        $list_var_id = $counts_the_items
            && $array_type instanceof TKeyedArray
            && $array_type->is_list
            && !$call_args[0]->unpack
            && $statements_source instanceof StatementsAnalyzer
            ? ExpressionIdentifier::getExtendedVarId(
                $call_args[0]->value,
                $statements_source->getFQCLN(),
                $statements_source,
            )
            : null;

        if ($list_var_id === null) {
            return Type::getIntRange($min, $max);
        }

        // the count of the list is the key an append to it takes, and is one more than its last key
        $event->getContext()->list_key_bound_lists[$list_var_id] = true;

        return new Union([new TIntRange($min, $max, dependent_list_count: $list_var_id)]);
    }
}
