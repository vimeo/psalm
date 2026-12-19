<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Union;

use function strtotime;

/**
 * @internal
 */
final class StrtotimeReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['strtotime'];
    }

    /**
     * Whether a string parses doesn't depend on the clock or on the base timestamp.
     *
     * @psalm-capabilities read-props|time
     */
    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        if (!$source instanceof StatementsAnalyzer || !isset($call_args[0])) {
            return null;
        }

        $type = $source->node_data->getType($call_args[0]->value);
        if ($type !== null
            && $type->isSingleStringLiteral()
            && strtotime($type->getSingleStringLiteral()->value) !== false
        ) {
            return Type::getInt();
        }

        return null;
    }
}
