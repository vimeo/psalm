<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Union;

/**
 * @internal
 */
final class InArrayReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['in_array'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        $call_args = $event->getCallArgs();
        $bool = Type::getBool();

        if (!isset($call_args[0]) || !isset($call_args[1])) {
            return $bool;
        }

        $needle_type = $event->getStatementsSource()->getNodeTypeProvider()->getType($call_args[0]->value);
        $haystack_type = $event->getStatementsSource()->getNodeTypeProvider()->getType($call_args[1]->value);

        if ($needle_type === null || $haystack_type === null) {
            return $bool;
        }

        $false = Type::getFalse();
        /** @psalm-suppress InaccessibleProperty We just created these types */
        $from_docblock = ($needle_type->flags | $haystack_type->flags) & Union::FROM_DOCBLOCK;
        $bool->flags = $bool->flags & ~Union::FROM_DOCBLOCK | $from_docblock;
        $false->flags = $false->flags & ~Union::FROM_DOCBLOCK | $from_docblock;

        if (!isset($call_args[2])) {
            return $bool;
        }

        $strict_type = $event->getStatementsSource()->getNodeTypeProvider()->getType($call_args[2]->value);

        if ($strict_type === null || !$strict_type->isTrue()) {
            return $bool;
        }

        $haystack_array = ArrayType::getOnlyArray($haystack_type);
        $haystack_item_type = $haystack_array ? ArrayType::infer($haystack_array)?->value : null;

        if (!$haystack_item_type) {
            return $bool;
        }

        if (UnionTypeComparator::canExpressionTypesBeIdentical(
            $event->getStatementsSource()->getCodebase(),
            ArrayAnalyzer::addHiddenIntKey($needle_type),
            ArrayAnalyzer::addHiddenIntKey($haystack_item_type),
        )) {
            return $bool;
        }

        return $false;
    }
}
