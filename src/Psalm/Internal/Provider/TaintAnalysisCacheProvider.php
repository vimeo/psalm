<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\Codebase\CliOutputCallGraph;
use Psalm\Internal\Codebase\TaintFlowGraph;
use UnexpectedValueException;

/**
 * @internal
 * @psalm-import-type Facts from CliOutputCallGraph
 */
final class TaintAnalysisCacheProvider
{
    /** @var Cache<TaintFlowGraph> */
    private readonly Cache $cache;

    /** @var Cache<Facts> */
    private readonly Cache $cli_facts;

    public function __construct(Config $config)
    {
        $this->cache = new Cache($config, 'taint_files', ['1']);
        $this->cli_facts = new Cache($config, 'cli_facts', ['1']);
    }

    /** @return Facts|null */
    public function getCliFacts(string $file, string $hash): ?array
    {
        $facts = $this->cli_facts->getItem($file, $hash);
        $this->cli_facts->evictItem($file);
        return $facts;
    }

    /** @param Facts $facts */
    public function saveCliFacts(string $file, string $hash, array $facts): void
    {
        $this->cli_facts->saveItem($file, $facts, $hash);
        $this->cli_facts->evictItem($file);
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
