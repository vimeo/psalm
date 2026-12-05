<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\Codebase\TaintFlowGraph;
use UnexpectedValueException;

/**
 * @internal
 */
final class TaintAnalysisCacheProvider
{
    /** @var Cache<TaintFlowGraph> */
    private readonly Cache $cache;

    public function __construct(Config $config)
    {
        $this->cache = new Cache($config, 'taint_files', ['3']);
    }

    public function save(string $file, string $version, TaintFlowGraph $graph): void
    {
        $this->cache->saveItem($file, $graph, $version);
        $this->cache->evictItem($file);
    }

    public function has(string $file, string $version): bool
    {
        return $this->cache->getHash($file) === $version;
    }

    public function load(string $file, string $version): TaintFlowGraph
    {
        $graph = $this->cache->getItem($file, $version);
        $this->cache->evictItem($file);
        if ($graph === null) {
            throw new UnexpectedValueException('Could not read a taint cache fragment for ' . $file);
        }
        return $graph;
    }
}
