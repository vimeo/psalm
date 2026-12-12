<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Union;

use function count;

/**
 * intval(), floatval() and boolval() cast their argument as (int), (float) and (bool) do: they give the same types, and
 * report what (int) and (float) report
 *
 * @internal
 */
final class ScalarCastFunctionReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['intval', 'floatval', 'doubleval', 'boolval'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $call_args = $event->getCallArgs();
        $statements_source = $event->getStatementsSource();
        if ($call_args === [] || $call_args[0]->unpack || !$statements_source instanceof StatementsAnalyzer) {
            return null;
        }

        $value_type = $statements_source->getNodeTypeProvider()->getType($call_args[0]->value);
        if ($value_type === null) {
            return null;
        }

        $value_type = TypeExpander::expandTemplateKeyOfAndValueOf($statements_source->getCodebase(), $value_type);

        $cast_type = $event->getFunctionId() === 'boolval'
            ? (CastAnalyzer::cantExist($value_type) ? Type::getNever() : CastAnalyzer::getBoolCastType($value_type))
            : CastAnalyzer::castNumericAttempt(
                $statements_source,
                $value_type,
                $call_args[0]->value,
                $event->getFunctionId() === 'intval' ? 'int' : 'float',
            );

        // the base of intval() changes what a string gives
        return count($call_args) === 1 ? $cast_type->setParentNodes([]) : null;
    }
}
