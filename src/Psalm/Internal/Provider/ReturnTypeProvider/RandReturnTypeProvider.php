<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser\Node\Arg;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Type\LoopTypeWidener;
use Psalm\NodeTypeProvider;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Union;

use function count;

/**
 * @internal
 */
final class RandReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['rand', 'mt_rand', 'random_int'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $call_args = $event->getCallArgs();
        if (count($call_args) === 0) {
            return Type::getIntRange(0, null);
        }

        if (count($call_args) !== 2) {
            return null;
        }

        $node_type_provider = $event->getStatementsSource()->getNodeTypeProvider();

        [$min_value, $highest_min] = self::getBounds(
            ArgumentsAnalyzer::getArgByPositionOrName($call_args, 0, 'min'),
            $node_type_provider,
        );
        [$lowest_max, $max_value] = self::getBounds(
            ArgumentsAnalyzer::getArgByPositionOrName($call_args, 1, 'max'),
            $node_type_provider,
        );

        // rand() accepts its bounds in either order
        if ($min_value !== null && $max_value !== null && $min_value >= $max_value) {
            return Type::getIntRange($lowest_max, $highest_min);
        }

        return Type::getIntRange($min_value, $max_value);
    }

    /**
     * @return array{?int, ?int}
     */
    private static function getBounds(?Arg $arg, NodeTypeProvider $node_type_provider): array
    {
        $type = $arg !== null ? $node_type_provider->getType($arg->value) : null;

        return ($type !== null && $type->isInt() ? LoopTypeWidener::getIntBounds($type) : null) ?? [null, null];
    }
}
