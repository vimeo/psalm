<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintResolutionReport;
use Psalm\IssueBuffer;
use UnexpectedValueException;

use function hash;
use function serialize;

/**
 * @internal
 */
final class TaintAnalysisCacheProvider
{
    /** @var Cache<TaintFlowGraph> */
    private readonly Cache $cache;

    /** @var Cache<TaintResolutionReport> */
    private readonly Cache $resolution;

    public function __construct(Config $config)
    {
        $this->cache = new Cache($config, 'taint_files', ['3']);
        $this->resolution = new Cache($config, 'taint_resolution', ['1']);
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
     * @param array<lowercase-string, true> $cli_only_methods
     * @param array<int, string> $custom_taints
     */
    public function resolutionFingerprint(
        array $fragments,
        TaintFlowGraph $root_graph,
        array $mutation_levels,
        array $reportable_files,
        array $cli_only_methods,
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
            $cli_only_methods,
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
