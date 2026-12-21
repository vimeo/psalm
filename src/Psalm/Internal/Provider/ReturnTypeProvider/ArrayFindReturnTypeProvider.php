<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

/**
 * @internal
 */
final class ArrayFindReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_find', 'array_find_key'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();

        if (!$statements_source instanceof StatementsAnalyzer) {
            return null;
        }

        $array_arg = null;
        $callback_arg = null;

        foreach ($event->getCallArgs() as $i => $arg) {
            if ($arg->unpack) {
                break;
            }

            if (($arg->name === null && $i === 0) || $arg->name?->name === 'array') {
                $array_arg = $arg;
            } elseif (($arg->name === null && $i === 1) || $arg->name?->name === 'callback') {
                $callback_arg = $arg;
            }
        }

        $array_type = $array_arg ? $statements_source->node_data->getType($array_arg->value) : null;

        if (!$array_type) {
            return null;
        }

        $is_key = $event->getFunctionId() === 'array_find_key';
        $found_type = Type::getNever();

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TArray) {
                $part = $atomic_type->type_params[$is_key ? 0 : 1];
            } elseif ($atomic_type instanceof TKeyedArray) {
                $part = $is_key ? $atomic_type->getGenericKeyType() : $atomic_type->getGenericValueType();
            } else {
                return null;
            }

            $found_type = Type::combineUnionTypes($found_type, $part);
        }

        $from_docblock = $found_type->from_docblock;

        if ($callback_arg) {
            // the callback takes the value, then the key
            $found_type = ArrayFilterReturnTypeProvider::narrowByPredicate(
                $statements_source,
                $event->getContext(),
                $callback_arg,
                $is_key ? ArrayAnalyzer::getReadKeyType($found_type) : $found_type,
                $is_key ? 1 : 0,
                !$is_key,
                false,
            );
        }

        // no element may satisfy the callback
        $found_type = $found_type->isNever()
            ? Type::getNull($from_docblock)->getBuilder()
            : $found_type->getBuilder()->addType(new TNull);

        if ($statements_source->getCodebase()->config->ignore_internal_nullable_issues) {
            $found_type->ignore_nullable_issues = true;
        }

        return $found_type->freeze();
    }
}
