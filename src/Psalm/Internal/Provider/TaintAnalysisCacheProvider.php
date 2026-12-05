<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\Codebase\CliOutputCallGraph;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintResolutionReport;
use Psalm\IssueBuffer;
use UnexpectedValueException;

use function hash;
use function serialize;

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

    /** @var Cache<TaintResolutionReport> */
    private readonly Cache $resolution;

    public function __construct(Config $config)
    {
        $this->cache = new Cache($config, 'taint_files', ['1']);
        $this->cli_facts = new Cache($config, 'cli_facts', ['1']);
        $this->resolution = new Cache($config, 'taint_resolution', ['1']);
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
        return $this->cache->getPayloadFingerprint($file, $version) !== null;
    }

    /**
     * @param array<string, string> $fragments sorted in graph merge order
     * @param array<string, int> $mutation_levels
     * @param array<string, true> $reportable_files
     * @param array<int, string> $custom_taints
     */
    public function resolutionFingerprint(
        array $fragments,
        TaintFlowGraph $root_graph,
        array $mutation_levels,
        array $reportable_files,
        int $input_taints,
        array $custom_taints,
    ): ?string {
        $checksums = [];
        foreach ($fragments as $file => $version) {
            $checksum = $this->cache->getPayloadFingerprint($file, $version);
            if ($checksum === null) {
                return null;
            }
            $checksums[$file] = $checksum;
        }
        return hash('xxh128', serialize([
            $checksums,
            $root_graph,
            $mutation_levels,
            $reportable_files,
            $input_taints,
            $custom_taints,
        ]));
    }

    public function replayResolution(string $fingerprint, FileProvider $files): bool
    {
        $report = $this->resolution->getItem('report', $fingerprint);
        if ($report === null || !$report->matchesFiles($files)) {
            return false;
        }
        foreach ($report->issues as $issue) {
            IssueBuffer::maybeAdd($issue);
        }
        return true;
    }

    public function saveResolution(string $fingerprint, TaintResolutionReport $report): void
    {
        // The graph can stay the same while the files behind its trace locations change.
        $this->resolution->forgetItem('report');
        $this->resolution->saveItem('report', $report, $fingerprint);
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
