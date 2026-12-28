<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use PhpParser\Node\Arg;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Provider\ParamsProvider\ArrayFilterParamsProvider;
use Psalm\Internal\Provider\ParamsProvider\ArrayMultisortParamsProvider;
use Psalm\Internal\Provider\ParamsProvider\ArrayUArrayParamsProvider;
use Psalm\Internal\Provider\ParamsProvider\PregReplaceCallbackParamsProvider;
use Psalm\Plugin\EventHandler\Event\FunctionParamsProviderEvent;
use Psalm\Plugin\EventHandler\FunctionParamsProviderInterface;
use Psalm\StatementsSource;
use Psalm\Storage\FunctionLikeParameter;

use function strtolower;

/**
 * @internal
 */
final class FunctionParamsProvider
{
    /** @use HookHandlersTrait<FunctionParamsProviderEvent, ?array<int, FunctionLikeParameter>> */
    use HookHandlersTrait;

    public function __construct()
    {
        foreach ([
            ArrayFilterParamsProvider::class,
            ArrayMultisortParamsProvider::class,
            ArrayUArrayParamsProvider::class,
            PregReplaceCallbackParamsProvider::class,
        ] as $class) {
            $this->registerOwnHandler($class::getFunctionIds(), $class::getFunctionParams(...));
        }
    }

    /**
     * @param class-string<FunctionParamsProviderInterface> $class
     */
    public function registerClass(string $class): void
    {
        $this->registerHandler($class::getFunctionIds(), $class::getFunctionParams(...));
    }

    /**
     * @param list<Arg> $call_args
     * @return  ?array<int, FunctionLikeParameter>
     */
    public function getFunctionParams(
        StatementsSource $statements_source,
        string $function_id,
        array $call_args,
        ?Context $context = null,
        ?CodeLocation $code_location = null,
    ): ?array {
        $function_id = strtolower($function_id);

        $event = new FunctionParamsProviderEvent(
            $statements_source,
            $function_id,
            $call_args,
            $context,
            $code_location,
        );

        // Psalm's own provider also checks the arguments, whoever gives the parameters
        $own_params = $this->ask($this->own_handlers[$function_id] ?? [], $event);

        return $this->ask($this->handlers[$function_id] ?? [], $event)
            ?? $own_params
            ?? $this->ask($this->meta_handlers[$function_id] ?? [], $event);
    }
}
