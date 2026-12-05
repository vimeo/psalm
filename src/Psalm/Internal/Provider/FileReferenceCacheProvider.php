<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\Codebase\MutationLevelResolver;

/**
 * Used to determine which files reference other files, necessary for using the --diff
 * option from the command line.
 *
 * @psalm-import-type FileMapType from Analyzer
 * @psalm-import-type IssueHandlerUses from Analyzer
 * @psalm-import-type MutationInfo from MutationLevelResolver
 * @psalm-type AnalysisSnapshot = array{
 *     project: array<string, string>,
 *     external: array<string, string>,
 *     declarations: string,
 *     storage_hash?: string,
 *     file_analysis_fingerprints?: array<string, array<string, string>>,
 *     taint_files?: array<string, string>,
 *     cli_methods?: array<string, true>,
 *     custom_taints?: array{count: int, custom: array<int, string>, map: array<string, int>},
 *     issue_handlers?: IssueHandlerUses,
 *     file_issue_handlers?: array<string, IssueHandlerUses>,
 * }
 * @internal
 */
final class FileReferenceCacheProvider
{
    private const REFERENCE_CACHE_NAME = 'references';
    private const CLASSLIKE_FILE_CACHE_NAME = 'classlike_files';
    private const ANALYZED_METHODS_CACHE_NAME = 'analyzed_methods';
    private const METHOD_DEPENDENCIES_CACHE_NAME = 'class_method_dependencies';
    private const ISSUES_CACHE_NAME = 'issues';
    private const ANALYZED_FILES_CACHE_NAME = 'analysis_snapshot';
    private const FILE_MAPS_CACHE_NAME = 'file_maps';
    private const TYPE_COVERAGE_CACHE_NAME = 'type_coverage';
    private const UNKNOWN_MEMBER_CACHE_NAME = 'unknown_member_references';
    private const METHOD_PARAM_USE_CACHE_NAME = 'method_param_uses';
    private const CODE_USE_GRAPH_CACHE_NAME = 'code_use_graph';
    // Every record must come from the completed generation named by the snapshot.
    private const SNAPSHOT_RECORDS = [
        self::REFERENCE_CACHE_NAME,
        self::CLASSLIKE_FILE_CACHE_NAME,
        self::ANALYZED_METHODS_CACHE_NAME,
        self::METHOD_DEPENDENCIES_CACHE_NAME,
        self::ISSUES_CACHE_NAME,
        self::FILE_MAPS_CACHE_NAME,
        self::TYPE_COVERAGE_CACHE_NAME,
        self::UNKNOWN_MEMBER_CACHE_NAME,
        self::METHOD_PARAM_USE_CACHE_NAME,
        self::CODE_USE_GRAPH_CACHE_NAME,
    ];

    private string $read_generation = '';

    /** @var Cache<array> */
    private readonly Cache $cache;

    public function __construct(
        Config $config,
        string $composerLock,
        CacheMode $mode = CacheMode::Persistent,
        private readonly ?string $write_generation = null,
    ) {
        $this->cache = new Cache($config, 'file_reference', [$composerLock], $mode);
    }

    public function consolidate(): void
    {
        $this->cache->consolidate();
    }

    /**
     * @return AnalysisSnapshot|null
     */
    public function getAnalysisSnapshot(): ?array
    {
        /** @var array{snapshot?: AnalysisSnapshot, generation?: string}|null $snapshot */
        $snapshot = $this->cache->getItem(self::ANALYZED_FILES_CACHE_NAME);

        $this->read_generation = $snapshot['generation'] ?? '';
        if ($this->write_generation !== null && $this->read_generation === '') {
            return null;
        }
        return $snapshot['snapshot'] ?? null;
    }

    /** @param AnalysisSnapshot $snapshot */
    public function setAnalysisSnapshot(array $snapshot): void
    {
        if ($this->write_generation !== null) {
            foreach (self::SNAPSHOT_RECORDS as $key) {
                if ($this->cache->getHash($key) !== $this->write_generation) {
                    return;
                }
            }
        }

        $this->cache->saveItem(self::ANALYZED_FILES_CACHE_NAME, [
            'snapshot' => $snapshot,
            'generation' => $this->write_generation ?? '',
        ]);
    }

    public function invalidateAnalysisSnapshot(): void
    {
        if ($this->cache->hasItem(self::ANALYZED_FILES_CACHE_NAME)) {
            $this->cache->saveItem(self::ANALYZED_FILES_CACHE_NAME, []);
        }
    }

    public function getCachedFileReferences(): ?array
    {
        return $this->cache->getItem(self::REFERENCE_CACHE_NAME, $this->read_generation);
    }

    public function getCachedClassLikeFiles(): ?array
    {
        return $this->cache->getItem(self::CLASSLIKE_FILE_CACHE_NAME, $this->read_generation);
    }

    public function getCachedMethodDependencies(): ?array
    {
        return $this->cache->getItem(self::METHOD_DEPENDENCIES_CACHE_NAME, $this->read_generation);
    }

    public function getCachedMixedMemberNameReferences(): ?array
    {
        return $this->cache->getItem(self::UNKNOWN_MEMBER_CACHE_NAME, $this->read_generation);
    }

    public function getCachedMethodParamUses(): ?array
    {
        return $this->cache->getItem(self::METHOD_PARAM_USE_CACHE_NAME, $this->read_generation);
    }

    public function getCachedIssues(): ?array
    {
        return $this->cache->getItem(self::ISSUES_CACHE_NAME, $this->read_generation);
    }

    /**
     * @return array{
     *     edges: array<string, array<string, string>>,
     *     node_files: array<string, string>,
     *     mutation_info: array<string, MutationInfo>,
     *     edges_recorded?: bool
     * }|null
     */
    public function getCachedCodeUseGraph(): ?array
    {
        /**
         * @var array{
         *     edges: array<string, array<string, string>>,
         *     node_files: array<string, string>,
         *     mutation_info: array<string, MutationInfo>,
         *     edges_recorded?: bool
         * }|null
         */
        return $this->cache->getItem(self::CODE_USE_GRAPH_CACHE_NAME, $this->read_generation);
    }

    public function setCachedFileReferences(array $file_references): void
    {
        $this->cache->saveItem(self::REFERENCE_CACHE_NAME, $file_references, $this->write_generation);
    }

    public function setCachedClassLikeFiles(array $file_references): void
    {
        $this->cache->saveItem(self::CLASSLIKE_FILE_CACHE_NAME, $file_references, $this->write_generation);
    }

    public function setCachedMethodDependencies(array $member_references): void
    {
        $this->cache->saveItem(self::METHOD_DEPENDENCIES_CACHE_NAME, $member_references, $this->write_generation);
    }

    public function setCachedMixedMemberNameReferences(array $references): void
    {
        $this->cache->saveItem(self::UNKNOWN_MEMBER_CACHE_NAME, $references, $this->write_generation);
    }

    public function setCachedMethodParamUses(array $uses): void
    {
        $this->cache->saveItem(self::METHOD_PARAM_USE_CACHE_NAME, $uses, $this->write_generation);
    }

    public function setCachedIssues(array $issues): void
    {
        $this->cache->saveItem(self::ISSUES_CACHE_NAME, $issues, $this->write_generation);
    }

    /**
     * @param array{
     *     edges: array<string, array<string, string>>,
     *     node_files: array<string, string>,
     *     mutation_info: array<string, MutationInfo>,
     *     edges_recorded?: bool
     * } $data
     */
    public function setCachedCodeUseGraph(array $data): void
    {
        $this->cache->saveItem(self::CODE_USE_GRAPH_CACHE_NAME, $data, $this->write_generation);
    }

    /**
     * @return array<string, array<string, int>>|false
     */
    public function getAnalyzedMethodCache(): array|false
    {
        /** @var null|array<string, array<string, int>> $cache_item */
        $cache_item = $this->cache->getItem(self::ANALYZED_METHODS_CACHE_NAME, $this->read_generation);

        return $cache_item ?? false;
    }

    /**
     * @param array<string, array<string, int>> $analyzed_methods
     */
    public function setAnalyzedMethodCache(array $analyzed_methods): void
    {
        $this->cache->saveItem(self::ANALYZED_METHODS_CACHE_NAME, $analyzed_methods, $this->write_generation);
    }

    /**
     * @return array<string, FileMapType>|false
     */
    public function getFileMapCache(): array|false
    {
        /** @var array<string, FileMapType>|null $cache_item */
        $cache_item = $this->cache->getItem(self::FILE_MAPS_CACHE_NAME, $this->read_generation);

        return $cache_item ?? false;
    }

    /**
     * @param array<string, FileMapType> $file_maps
     */
    public function setFileMapCache(array $file_maps): void
    {
        $this->cache->saveItem(self::FILE_MAPS_CACHE_NAME, $file_maps, $this->write_generation);
    }

    /**
     * @return array<string, array{int, int}>|false
     */
    public function getTypeCoverage(): array|false
    {
        /** @var array<string, array{int, int}>|null $cache_item */
        $cache_item = $this->cache->getItem(self::TYPE_COVERAGE_CACHE_NAME, $this->read_generation);

        return $cache_item ?? false;
    }

    /**
     * @param array<string, array{int, int}> $mixed_counts
     */
    public function setTypeCoverage(array $mixed_counts): void
    {
        $this->cache->saveItem(self::TYPE_COVERAGE_CACHE_NAME, $mixed_counts, $this->write_generation);
    }
}
