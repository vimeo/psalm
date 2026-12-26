<?php

declare(strict_types=1);

namespace Psalm\Plugin\EventHandler;

/**
 * For a handler that collects data while files are analysed: each worker process has its own static state
 *
 * @internal
 * @psalm-mutable
 */
interface WorkerDataInterface
{
    /**
     * Called in a worker once it has analysed its files. The data is serialized.
     */
    public static function getWorkerData(): array;

    /**
     * Called in the main process with the data of each worker, in no particular order
     */
    public static function mergeWorkerData(array $data): void;
}
