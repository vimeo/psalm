<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Union;

use function array_values;
use function date;
use function is_numeric;

/**
 * @internal
 */
final class DateReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['date', 'gmdate', 'date_format'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $source = $event->getStatementsSource();
        if (!$source instanceof StatementsAnalyzer) {
            return null;
        }

        $call_args = $event->getCallArgs();

        if ($event->getFunctionId() === 'date_format') {
            return isset($call_args[1])
                ? DateTimeFormatReturnTypeProvider::getFormattedType(
                    $source->node_data->getType($call_args[1]->value),
                    InternalCallMapHandler::getCallablesFromCallMap('date_format')[0]->return_type ?? null,
                    $source->getCodebase()->analysis_php_version_id,
                )
                : null;
        }

        $format_type = Type::getString();
        if (isset($call_args[0])) {
            $type = $source->node_data->getType($call_args[0]->value);
            if ($type !== null
                && $type->isSingleStringLiteral()
                && is_numeric(date($type->getSingleStringLiteral()->value))
            ) {
                $format_type = Type::getNumericString();
            }
        }

        if (!isset($call_args[1])) {
            return $format_type;
        }

        $type = $source->node_data->getType($call_args[1]->value);
        if ($type !== null && $type->isSingleAtomic()) {
            $atomic_type = array_values($type->getAtomicTypes())[0];
            if ($atomic_type instanceof Type\Atomic\TNumeric
                || $atomic_type instanceof Type\Atomic\TInt
                || $atomic_type instanceof TLiteralInt
                || ($atomic_type instanceof TLiteralString && is_numeric($atomic_type->value))
            ) {
                return $format_type;
            }
        }
        return $format_type;
    }
}
