<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Union;

use function in_array;

/**
 * @internal
 */
final class ArrayPointerAdjustmentReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * These functions are already handled by the CoreGenericFunctions stub
     */
    public const IGNORE_FUNCTION_IDS_FOR_FALSE_RETURN_TYPE = [
        'reset',
        'end',
        'current',
    ];

    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['current', 'next', 'prev', 'reset', 'end'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        $function_id = $event->getFunctionId();
        if (!$statements_source instanceof StatementsAnalyzer) {
            return Type::getMixed();
        }

        $first_arg = $call_args[0]->value ?? null;

        if (!$first_arg) {
            return Type::getMixed();
        }

        $first_arg_type = $statements_source->node_data->getType($first_arg);

        if (!$first_arg_type) {
            return Type::getMixed();
        }

        $codebase = $statements_source->getCodebase();
        $value_type = ArrayFirstLastReturnTypeProvider::getElementType(
            $codebase,
            $first_arg_type,
            true,
            ordered: false,
            is_pointer_function: true,
        );

        if ($value_type === null) {
            return Type::getMixed();
        }

        if (self::isFunctionAlreadyHandledByStub($function_id)) {
            // next() and prev() may move past the last value, whatever the array
            $value_type = ArrayFirstLastReturnTypeProvider::addEmptyValue($codebase, $value_type, true);
        }

        $temp = Type::getMixed();
        ArrayFetchAnalyzer::taintArrayFetch(
            $statements_source,
            $first_arg,
            null,
            $value_type,
            $temp,
        );

        return $value_type;
    }

    /**
     * @psalm-pure
     */
    private static function isFunctionAlreadyHandledByStub(string $function_id): bool
    {
        return !in_array($function_id, self::IGNORE_FUNCTION_IDS_FOR_FALSE_RETURN_TYPE, true);
    }
}
