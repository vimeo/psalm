<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type\Union;
use UnexpectedValueException;

use function is_array;

/**
 * @internal
 */
final class FilterVarReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['filter_var'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_analyzer = $event->getStatementsSource();
        if (!$statements_analyzer instanceof StatementsAnalyzer) {
            throw new UnexpectedValueException();
        }

        $args = FilterUtils::getArgsByName($event->getCallArgs(), ['value', 'filter', 'options']);
        if ($args === null) {
            return null;
        }

        $function_id = $event->getFunctionId();
        $code_location = $event->getCodeLocation();
        $codebase = $statements_analyzer->codebase;

        if (!isset($args['value'])) {
            return FilterUtils::getInvalidArgType($codebase);
        }

        $filter = FilterUtils::getFilterFlagsAndOptions(
            $args['filter'] ?? null,
            $args['options'] ?? null,
            $statements_analyzer,
            $event->getContext(),
            $code_location,
            $function_id,
        );

        if (!is_array($filter)) {
            return $filter;
        }

        [$filter_int_used, $flags_int_used, $options] = $filter;

        return FilterUtils::getFilterVarReturnType(
            $filter_int_used,
            $flags_int_used,
            $options,
            $statements_analyzer->node_data->getType($args['value']->value),
            $statements_analyzer,
            $code_location,
            $codebase,
            $function_id,
        );
    }
}
