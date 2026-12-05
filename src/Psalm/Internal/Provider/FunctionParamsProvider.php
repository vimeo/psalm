<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Closure;
use PhpParser\Node\Arg;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Perf;
use Psalm\Internal\Provider\ParamsProvider\ArrayFilterParamsProvider;
use Psalm\Internal\Provider\ParamsProvider\ArrayKeyExistsParamsProvider;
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
    /**
     * @var array<
     *   lowercase-string,
     *   array<Closure(FunctionParamsProviderEvent): ?array<int, FunctionLikeParameter>>
     * >
     */
    private static array $handlers = [];

    public function __construct()
    {
        self::$handlers = [];

        $this->registerClass(ArrayFilterParamsProvider::class);
        $this->registerClass(ArrayKeyExistsParamsProvider::class);
        $this->registerClass(ArrayMultisortParamsProvider::class);
        $this->registerClass(ArrayUArrayParamsProvider::class);
        $this->registerClass(PregReplaceCallbackParamsProvider::class);
    }

    /**
     * @param class-string<FunctionParamsProviderInterface> $class
     */
    public function registerClass(string $class): void
    {
        $callable = $class::getFunctionParams(...);

        foreach ($class::getFunctionIds() as $function_id) {
            $this->registerClosure($function_id, $callable);
        }
    }

    /**
     * @param Closure(FunctionParamsProviderEvent): ?array<int, FunctionLikeParameter> $c
     */
    public function registerClosure(string $fq_classlike_name, Closure $c): void
    {
        self::$handlers[strtolower($fq_classlike_name)][] = Perf\Collector::$enabled
            ? Perf\Collector::wrap($c, 'FunctionParams')
            : $c;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function has(string $fq_classlike_name): bool
    {
        return isset(self::$handlers[strtolower($fq_classlike_name)]);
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

        foreach (self::$handlers[$function_id] ?? [] as $class_handler) {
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
