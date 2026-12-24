<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ParamsProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Plugin\EventHandler\Event\FunctionParamsProviderEvent;
use Psalm\Plugin\EventHandler\FunctionParamsProviderInterface;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;

use function array_fill;
use function assert;
use function count;
use function max;

/**
 * @internal
 */
final class ArrayUArrayParamsProvider implements FunctionParamsProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ArgumentsAnalyzer::ARRAY_USER_COMPARE;
    }

    /**
     * @return ?list<FunctionLikeParameter>
     */
    #[Override]
    public static function getFunctionParams(FunctionParamsProviderEvent $event): ?array
    {
        $callables = InternalCallMapHandler::getCallablesFromCallMap('array_udiff_uassoc');
        assert($callables !== null);
        $params = $callables[0]->params;
        assert(isset($params[2], $params[3]));
        $value_callback = $params[2];
        $key_callback = $params[3];

        $callbacks = match ($event->getFunctionId()) {
            'array_diff_ukey', 'array_diff_uassoc', 'array_intersect_ukey', 'array_intersect_uassoc' => [
                $key_callback,
            ],
            'array_udiff_uassoc', 'array_uintersect_uassoc' => [$value_callback, $key_callback],
            default => [$value_callback],
        };

        $array = new FunctionLikeParameter('array', false, Type::getArray(), is_optional: false);
        $array_count = max(count($event->getCallArgs()) - count($callbacks), 1);

        return [...array_fill(0, $array_count, $array), ...$callbacks];
    }
}
