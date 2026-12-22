<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ArithmeticOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Union;

/**
 * A float bound always gives floats. Between int bounds, a float step gives floats too, but ints since PHP 8.3 if it
 * has no fractional part. The stub gives the type of the calls this doesn't decide.
 *
 * @internal
 */
final class RangeReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['range'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $call_args = $event->getCallArgs();
        $start = ArgumentsAnalyzer::getArgByPositionOrName($call_args, 0, 'start');
        $end = ArgumentsAnalyzer::getArgByPositionOrName($call_args, 1, 'end');

        if ($start === null || $end === null) {
            return null;
        }

        $source = $event->getStatementsSource();
        $node_type_provider = $source->getNodeTypeProvider();
        $start_type = $node_type_provider->getType($start->value);
        $end_type = $node_type_provider->getType($end->value);

        if ($start_type === null
            || $end_type === null
            || !self::isIntOrFloat($start_type)
            || !self::isIntOrFloat($end_type)
        ) {
            return null;
        }

        if ($start_type->isFloat() || $end_type->isFloat()) {
            return Type::getNonEmptyList(Type::getFloat());
        }

        $step = ArgumentsAnalyzer::getArgByPositionOrName($call_args, 2, 'step');
        $step_type = $step === null ? null : $node_type_provider->getType($step->value);

        if ($step_type === null
            || !$step_type->allFloatLiterals()
            || $source->getCodebase()->analysis_php_version_id < 8_03_00
        ) {
            return null;
        }

        $has_whole_step = false;
        $has_other_step = false;

        foreach ($step_type->getLiteralFloats() as $literal_step) {
            if (ArithmeticOpAnalyzer::isExactInt($literal_step->value)) {
                $has_whole_step = true;
            } else {
                $has_other_step = true;
            }
        }

        if (!$has_whole_step) {
            return Type::getNonEmptyList(Type::getFloat());
        }

        return !$has_other_step && $start_type->isInt() && $end_type->isInt()
            ? Type::getNonEmptyList(Type::getInt())
            : null;
    }

    /**
     * @psalm-pure
     */
    private static function isIntOrFloat(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TInt && !$atomic_type instanceof TFloat) {
                return false;
            }
        }

        return true;
    }
}
