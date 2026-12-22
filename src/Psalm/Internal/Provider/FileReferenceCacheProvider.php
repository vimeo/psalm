<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Codebase\Analyzer;
use Psalm\Internal\Codebase\MutationLevelResolver;
use Psalm\Internal\Overlay\ReferenceIndex;

/**
 * Used to determine which files reference other files, necessary for using the --diff
 * option from the command line.
 *
 * @psalm-import-type FileMapType from Analyzer
 * @psalm-import-type MutationInfo from MutationLevelResolver
 * @psalm-import-type Data from ReferenceIndex as ReferenceIndexData
 * @internal
 */
final class FileReferenceCacheProvider
{
    private const REFERENCE_CACHE_NAME = 'references';
    private const CLASSLIKE_FILE_CACHE_NAME = 'classlike_files';
    private const CLASSLIKE_ALIAS_CACHE_NAME = 'classlike_aliases';
    private const ANALYZED_METHODS_CACHE_NAME = 'analyzed_methods';
    private const METHOD_DEPENDENCIES_CACHE_NAME = 'class_method_dependencies';
    private const ISSUES_CACHE_NAME = 'issues';
    private const FILE_MAPS_CACHE_NAME = 'file_maps';
    private const TYPE_COVERAGE_CACHE_NAME = 'type_coverage';
    private const UNKNOWN_MEMBER_CACHE_NAME = 'unknown_member_references';
    private const METHOD_PARAM_USE_CACHE_NAME = 'method_param_use_files';
    private const CODE_USE_GRAPH_CACHE_NAME = 'code_use_graph';
    private const REFERENCE_INDEX_CACHE_NAME = 'reference_index';
    /** @var Cache<array> */
    private readonly Cache $cache;

    public function __construct(Config $config, string $composerLock, CacheMode $mode = CacheMode::Persistent)
    {
        // not left to the key of the storage caches, which can be in memory (--no-reflection-cache)
        $dependencies = $mode === CacheMode::Memory
            ? []
            : [$composerLock, ...$config->getPluginInputs()->getCacheDependencies()];
        $this->cache = new Cache($config, 'file_reference', $dependencies, $mode);
    }

    public function consolidate(): void
    {
        $this->cache->consolidate();
    }

    /** @see Cache::isCold() */
    public function isCold(): bool
    {
        return $this->cache->isCold();
    }

    public function getCachedFileReferences(): ?array
    {
        return $this->load(self::REFERENCE_CACHE_NAME);
    }

    public function getCachedClassLikeFiles(): ?array
    {
        return $this->load(self::CLASSLIKE_FILE_CACHE_NAME);
    }

    public function getCachedClassLikeAliases(): ?array
    {
        return $this->load(self::CLASSLIKE_ALIAS_CACHE_NAME);
    }

    public function getCachedMethodDependencies(): ?array
    {
        return $this->load(self::METHOD_DEPENDENCIES_CACHE_NAME);
    }

    public function getCachedMixedMemberNameReferences(): ?array
    {
        return $this->load(self::UNKNOWN_MEMBER_CACHE_NAME);
    }

    public function getCachedMethodParamUses(): ?array
    {
        return $this->load(self::METHOD_PARAM_USE_CACHE_NAME);
    }

    public function getCachedIssues(): ?array
    {
        return $this->load(self::ISSUES_CACHE_NAME);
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
        return $this->load(self::CODE_USE_GRAPH_CACHE_NAME);
    }

    /**
     * FileReferenceProvider::loadReferenceCache() reads each item once and keeps its own copy, which the analysis then
     * changes: only a reload reads the item again, from the disk or, without one, from its packed copy.
     *
     * The items are saved without a hash, so the latest record of each is read, not one of a consolidated cache.
     */
    private function load(string $key): ?array
    {
        $item = $this->cache->getItem($key, null);
        $this->cache->packItem($key);

        return $item;
    }

    public function setCachedFileReferences(array $file_references): void
    {
        $this->cache->saveItem(self::REFERENCE_CACHE_NAME, $file_references);
    }

    public function setCachedClassLikeFiles(array $file_references): void
    {
        $this->cache->saveItem(self::CLASSLIKE_FILE_CACHE_NAME, $file_references);
    }

    public function setCachedClassLikeAliases(array $aliases): void
    {
        $this->cache->saveItem(self::CLASSLIKE_ALIAS_CACHE_NAME, $aliases);
    }

    public function setCachedMethodDependencies(array $member_references): void
    {
        $this->cache->saveItem(self::METHOD_DEPENDENCIES_CACHE_NAME, $member_references);
    }

    public function setCachedMixedMemberNameReferences(array $references): void
    {
        $this->cache->saveItem(self::UNKNOWN_MEMBER_CACHE_NAME, $references);
    }

    public function setCachedMethodParamUses(array $uses): void
    {
        $this->cache->saveItem(self::METHOD_PARAM_USE_CACHE_NAME, $uses);
    }

    public function setCachedIssues(array $issues): void
    {
        $this->cache->saveItem(self::ISSUES_CACHE_NAME, $issues);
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
        $this->cache->saveItem(self::CODE_USE_GRAPH_CACHE_NAME, $data);
    }

    /**
     * @return ReferenceIndexData|null
     */
    public function getReferenceIndex(): ?array
    {
        /** @var ReferenceIndexData|null */
        return $this->cache->getItem(self::REFERENCE_INDEX_CACHE_NAME);
    }

    /**
     * @param ReferenceIndexData $index
     */
    public function setReferenceIndex(array $index): void
    {
        $this->cache->saveItem(self::REFERENCE_INDEX_CACHE_NAME, $index);
    }

    /**
     * @psalm-capabilities read-props
     */
    public function writesToDisk(): bool
    {
        return $this->cache->writesToDisk();
    }

    /**
     * @return array<string, array<string, int>>|false
     */
    public function getAnalyzedMethodCache(): array|false
    {
        /** @var null|array<string, array<string, int>> $cache_item */
        $cache_item = $this->load(self::ANALYZED_METHODS_CACHE_NAME);

        return $cache_item ?? false;
    }

    /**
     * @param array<string, array<string, int>> $analyzed_methods
     */
    public function setAnalyzedMethodCache(array $analyzed_methods): void
    {
        $this->cache->saveItem(self::ANALYZED_METHODS_CACHE_NAME, $analyzed_methods);
    }

    /**
     * @return array<string, FileMapType>|false
     */
    public function getFileMapCache(): array|false
    {
        /** @var array<string, FileMapType>|null $cache_item */
        $cache_item = $this->load(self::FILE_MAPS_CACHE_NAME);

        return $cache_item ?? false;
    }

    /**
     * @param array<string, FileMapType> $file_maps
     */
    public function setFileMapCache(array $file_maps): void
    {
        $this->cache->saveItem(self::FILE_MAPS_CACHE_NAME, $file_maps);
    }

    /**
     * @return array<string, array{int, int}>|false
     */
    public function getTypeCoverage(): array|false
    {
        /** @var array<string, array{int, int}>|null $cache_item */
        $cache_item = $this->load(self::TYPE_COVERAGE_CACHE_NAME);

        return $cache_item ?? false;
    }

    /**
     * @param array<string, array{int, int}> $mixed_counts
     */
    public function setTypeCoverage(array $mixed_counts): void
    {
        $this->cache->saveItem(self::TYPE_COVERAGE_CACHE_NAME, $mixed_counts);
    }
}
