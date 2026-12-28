<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use PhpParser\Node\Arg;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Provider\ParamsProvider\FfiPreferRefParamsProvider;
use Psalm\Internal\Provider\ReturnTypeProvider\PdoStatementSetFetchMode;
use Psalm\Plugin\EventHandler\Event\MethodParamsProviderEvent;
use Psalm\Plugin\EventHandler\MethodParamsProviderInterface;
use Psalm\StatementsSource;
use Psalm\Storage\FunctionLikeParameter;

use function array_values;
use function is_subclass_of;
use function strtolower;

/**
 * @internal
 */
final class MethodParamsProvider
{
    /** @use HookHandlersTrait<MethodParamsProviderEvent, ?array<int, FunctionLikeParameter>> */
    use HookHandlersTrait;

    public function __construct()
    {
        foreach ([
            PdoStatementSetFetchMode::class,
            FfiPreferRefParamsProvider::class,
        ] as $class) {
            $this->registerOwnHandler($class::getClassLikeNames(), $class::getMethodParams(...));
        }
    }

    /**
     * @param class-string $class
     */
    public function registerClass(string $class): void
    {
        if (is_subclass_of($class, MethodParamsProviderInterface::class, true)) {
            $this->registerHandler($class::getClassLikeNames(), $class::getMethodParams(...));
        }
    }

    /**
     * @param ?list<Arg>  $call_args
     * @return  ?list<FunctionLikeParameter>
     */
    public function getMethodParams(
        string $fq_classlike_name,
        string $method_name_lowercase,
        ?array $call_args = null,
        ?StatementsSource $statements_source = null,
        ?Context $context = null,
        ?CodeLocation $code_location = null,
    ): ?array {
        if (!$this->has($fq_classlike_name)) {
            return null;
        }

        $class_name = strtolower($fq_classlike_name);
        $event = new MethodParamsProviderEvent(
            $fq_classlike_name,
            $method_name_lowercase,
            $call_args,
            $statements_source,
            $context,
            $code_location,
        );

        $params = $this->ask($this->handlers[$class_name] ?? [], $event)
            ?? $this->ask($this->own_handlers[$class_name] ?? [], $event)
            ?? $this->ask($this->meta_handlers[$class_name] ?? [], $event);

        return $params === null ? null : array_values($params);
    }
}
