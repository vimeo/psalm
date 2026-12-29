<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArrayFunctionArgumentsAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\ArrayType;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

/**
 * @internal
 */
final class ArraySpliceReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_splice'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        if (!$statements_source instanceof StatementsAnalyzer) {
            return Type::getMixed();
        }

        $first_arg = $call_args[0]->value ?? null;

        $first_arg_type = $first_arg ? $statements_source->node_data->getType($first_arg) : null;

        if ($first_arg_type?->isNever()) {
            // reached in the first pass over a loop, whose other passes give the argument a type
            return Type::getEmptyArray();
        }

        $array_type = $first_arg_type ? ArrayType::getOnlyArray($first_arg_type) : null;

        if ($array_type instanceof TKeyedArray) {
            $array_type = $array_type->getGenericArrayType();
        }

        if (!$array_type instanceof TArray) {
            return Type::getArray();
        }

        if ($array_type instanceof TNonEmptyArray) {
            // possibly nothing is removed
            $array_type = new TArray($array_type->type_params, $array_type->from_docblock);
        }

        return new Union([ArrayFunctionArgumentsAnalyzer::renumberIntKeys(
            $array_type,
            $statements_source->getCodebase()->config->max_shaped_array_size,
        )]);
    }
}
