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
        $this->registerClass(ArrayFilterParamsProvider::class);
        $this->registerClass(ArrayMultisortParamsProvider::class);
        $this->registerClass(ArrayUArrayParamsProvider::class);
        $this->registerClass(PregReplaceCallbackParamsProvider::class);

        $this->markHandlersAsOwn();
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

        foreach ($this->handlers[$function_id] ?? [] as $class_handler) {
            $event = new FunctionParamsProviderEvent(
                $statements_source,
                $function_id,
                $call_args,
                $context,
                $code_location,
            );
            $result = $class_handler($event);

            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }
}
