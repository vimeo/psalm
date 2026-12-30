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
 * A float bound or a fractional step always gives floats. Between int bounds, a float step without fractional part
 * gives ints since PHP 8.3. The stub gives the type of the calls this doesn't decide.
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
        $start_type = self::getArgType($event, 0, 'start');
        $end_type = self::getArgType($event, 1, 'end');

        foreach ([$start_type, $end_type] as $bound_type) {
            if ($bound_type?->isFloat() === true) {
                return self::getListOf(new TFloat(($bound_type->flags & Union::FROM_DOCBLOCK) !== 0));
            }
        }

        $step_type = self::getArgType($event, 2, 'step');

        if ($start_type === null
            || $end_type === null
            || $step_type === null
            || !$step_type->allFloatLiterals()
            || $event->getStatementsSource()->getCodebase()->analysis_php_version_id < 8_03_00
        ) {
            return null;
        }

        $has_whole_step = false;
        $has_fractional_step = false;

        foreach ($step_type->getLiteralFloats() as $literal_step) {
            if (ArithmeticOpAnalyzer::isExactInt($literal_step->value)) {
                $has_whole_step = true;
            } else {
                $has_fractional_step = true;
            }
        }

        if (!$has_whole_step) {
            return self::getListOf(new TFloat(($step_type->flags & Union::FROM_DOCBLOCK) !== 0));
        }

        return !$has_fractional_step && $start_type->isInt() && $end_type->isInt()
            ? self::getListOf(new TInt(
                ($start_type->flags & Union::FROM_DOCBLOCK) !== 0 || ($end_type->flags & Union::FROM_DOCBLOCK) !== 0 || ($step_type->flags & Union::FROM_DOCBLOCK) !== 0,
            ))
            : null;
    }

    private static function getArgType(FunctionReturnTypeProviderEvent $event, int $position, string $name): ?Union
    {
        $arg = ArgumentsAnalyzer::getArgByPositionOrName($event->getCallArgs(), $position, $name);

        return $arg === null ? null : $event->getStatementsSource()->getNodeTypeProvider()->getType($arg->value);
    }

    /**
     * @psalm-pure
     */
    private static function getListOf(TInt|TFloat $item_type): Union
    {
        return Type::getNonEmptyList(new Union([$item_type]), $item_type->from_docblock);
    }
}
