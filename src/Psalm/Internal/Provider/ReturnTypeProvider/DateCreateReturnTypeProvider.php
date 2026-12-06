<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function date_create;
use function strtolower;

/**
 * @internal
 */
final class DateCreateReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['date_create', 'date_create_immutable'];
    }

    /**
     * Whether a string parses doesn't depend on the clock or on the timezone argument.
     *
     * @psalm-capabilities read-props|time
     */
    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        if (!$source instanceof StatementsAnalyzer) {
            return null;
        }

        $datetime_arg = null;
        $has_unpack = false;
        foreach ($call_args as $i => $call_arg) {
            if ($call_arg->unpack) {
                $has_unpack = true;
            } elseif ($call_arg->name !== null ? $call_arg->name->name === 'datetime' : $i === 0) {
                $datetime_arg = $call_arg;
            }
        }

        if ($datetime_arg === null && $has_unpack) {
            return null;
        }

        if ($datetime_arg !== null) {
            $type = $source->node_data->getType($datetime_arg->value);
            if ($type === null
                || !$type->isSingleStringLiteral()
                || date_create($type->getSingleStringLiteral()->value) === false
            ) {
                return null;
            }
        }

        return new Union([
            new TNamedObject(
                strtolower($event->getFunctionId()) === 'date_create' ? 'DateTime' : 'DateTimeImmutable',
            ),
        ]);
    }
}
