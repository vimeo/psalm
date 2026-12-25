<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\ArgTypeInferer;
use Psalm\Plugin\DynamicFunctionStorage;
use Psalm\Plugin\DynamicTemplateProvider;
use Psalm\Plugin\EventHandler\DynamicFunctionStorageProviderInterface;
use Psalm\Plugin\EventHandler\Event\DynamicFunctionStorageProviderEvent;
use Psalm\Storage\FunctionStorage;

use function strtolower;

/**
 * For each function call analysis will be created individual FunctionStorage in plugin hook.
 * If it is created be aware, it shadows the FunctionStorage Psalm may generate during the scanning phase.
 *
 * @internal
 */
final class DynamicFunctionStorageProvider
{
    /** @use HookHandlersTrait<DynamicFunctionStorageProviderEvent, ?DynamicFunctionStorage> */
    use HookHandlersTrait;

    /** @var array<lowercase-string, ?FunctionStorage> */
    private array $dynamic_storages = [];

    /**
     * @param class-string<DynamicFunctionStorageProviderInterface> $class
     */
    public function registerClass(string $class): void
    {
        $this->registerHandler($class::getFunctionIds(), $class::getFunctionStorage(...));
    }

    public function getFunctionStorage(
        PhpParser\Node\Expr\FuncCall $stmt,
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        Context $context,
        CodeLocation $code_location,
    ): ?FunctionStorage {
        $function_id_lc = strtolower($function_id);

        if ($stmt->isFirstClassCallable() || !isset($this->handlers[$function_id_lc])) {
            return null;
        }

        $dynamic_storage_id = strtolower($statements_analyzer->getFilePath())
            . ':' . $stmt->getLine()
            . ':' . (int)$stmt->getAttribute('startFilePos')
            . ':dynamic-storage'
            . ':-:' . $function_id_lc;

        if (isset($this->dynamic_storages[$dynamic_storage_id])) {
            return $this->dynamic_storages[$dynamic_storage_id];
        }

        foreach ($this->handlers[$function_id_lc] as $class_handler) {
            $event = new DynamicFunctionStorageProviderEvent(
                new ArgTypeInferer($context, $statements_analyzer),
                new DynamicTemplateProvider('fn-' . $function_id_lc),
                $statements_analyzer,
                $function_id,
                $stmt,
                $context,
                $code_location,
            );

            $result = $class_handler($event);

            if ($result !== null) {
                return $this->dynamic_storages[$dynamic_storage_id] = $result->toFunctionStorage($function_id);
            }
        }

        return null;
    }
}
