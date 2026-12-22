<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Union;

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
            $codebase = $source->getCodebase();
            $formatted_type = isset($call_args[1])
                ? DateTimeFormatReturnTypeProvider::getFormattedType(
                    $source->node_data->getType($call_args[1]->value),
                    InternalCallMapHandler::getCallablesFromCallMap('date_format')[0]->return_type ?? null,
                    $codebase->analysis_php_version_id,
                )
                : null;

            return $formatted_type !== null && $formatted_type->isFalsable()
                ? $formatted_type->setProperties([
                    'ignore_falsable_issues' => $codebase->config->ignore_internal_falsable_issues,
                ])
                : $formatted_type;
        }

        $format_type = isset($call_args[0])
            ? DateTimeFormatReturnTypeProvider::getFormattedType(
                $source->node_data->getType($call_args[0]->value),
                null,
                $source->getCodebase()->analysis_php_version_id,
            )
            : null;

        return $format_type ?? Type::getString();
    }
}
